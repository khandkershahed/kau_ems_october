<?php

namespace App\Services;

use App\Models\EmployeeInfo;
use App\Models\PayrollComponentType;
use App\Models\SalaryGenerate;
use App\Models\SalaryMonthlyComponentAdjustment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Computes and persists the 19-component monthly payroll breakdown per employee and (year, month).
 * Monthly arrears and rule overrides are strictly month-scoped (non-carry-forward) and never mutate
 * recurring employee_infos defaults unless saveAsRecurringDefault() is explicitly called.
 */
final class MonthlySalarySetupService
{
    public static function classifyDirection(string $name): string
    {
        $lower = strtolower(trim($name));
        if (
            str_contains($lower, 'deduction')
            || str_contains($lower, 'gpf')
            || str_contains($lower, 'provident')
            || str_contains($lower, 'tax')
            || str_contains($lower, 'revenue stamp')
        ) {
            return 'deduction';
        }

        return 'allowance';
    }

    public static function isBasicPay(string $name): bool
    {
        return preg_match('/\bbasic(?:\s+pay|\s+salary)?\b/i', $name) === 1;
    }

    public static function isSpecialBenefit(string $name): bool
    {
        return str_contains(strtolower($name), 'special benefit');
    }

    public static function isRevenueStamp(string $name): bool
    {
        return str_contains(strtolower($name), 'revenue stamp');
    }

    /**
     * Check whether a posted salary_generates bill already exists for (user_id, year, month).
     */
    public function hasPostedBill(int $userId, int $year, int $month): bool
    {
        if ($userId <= 0 || !Schema::hasTable('salary_generates')) {
            return false;
        }

        return SalaryGenerate::query()
            ->where('user_id', $userId)
            ->where('salaryGenerationYear', $year)
            ->where('monthId', $month)
            ->exists();
    }

    /**
     * Build a clear, human-readable lock reason for locked historical or already-generated months.
     */
    public function buildLockReason(int $year, int $month, bool $isGenerated, bool $isHistoricalLocked): ?string
    {
        if (!$isGenerated && !$isHistoricalLocked) {
            return null;
        }

        $monthLabel = date('F Y', mktime(0, 0, 0, $month, 1, $year));

        if ($isGenerated) {
            return sprintf(
                'Salary bill for %s is already generated and locked. Switch to an ungenerated month (e.g., December 2026) to enter arrears or recurring changes.',
                $monthLabel
            );
        }

        return sprintf(
            '%s is a locked historical payroll month (finalized through October 2026). All fields are strictly read-only.',
            $monthLabel
        );
    }

    /**
     * Load posted salary_generates bills for a set of users in a specific (year, month).
     *
     * @param array<int, int> $userIds
     * @return Collection<int, SalaryGenerate>
     */
    private function postedBillsByUser(array $userIds, int $year, int $month): Collection
    {
        if ($userIds === [] || !Schema::hasTable('salary_generates')) {
            return collect();
        }

        return SalaryGenerate::query()
            ->whereIn('user_id', $userIds)
            ->where('salaryGenerationYear', $year)
            ->where('monthId', $month)
            ->orderByDesc('id')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($bills) => $bills->first());
    }

    /**
     * Build an immutable 19-component setup payload strictly from a posted salary_generates bill.
     * NEVER evaluates current employee_infos.additionObjects or salary_fixation_pay_schedules.
     *
     * @param \Illuminate\Support\Collection<int, PayrollComponentType> $types
     * @return array<string, mixed>
     */
    private function buildSetupFromPostedBill(
        SalaryGenerate $bill,
        ?EmployeeInfo $profile,
        $types,
        int $year,
        int $month
    ): array {
        $rawAdds = self::decodePostedComponentRows($bill->salaryAllowanceCalcObject);
        $rawDeds = self::decodePostedComponentRows($bill->salaryDeductionCalcObject);

        $parseSide = function (array $rawRows, string $direction) use ($types): array {
            $buckets = []; // key => ['type_id', 'name', 'current_cents', 'arrear_cents', 'comment']
            $extras = [];

            $findType = function (array $item) use ($types): ?PayrollComponentType {
                $tid = (int) ($item['payroll_component_type_id'] ?? $item['payroll_component_type']['id'] ?? 0);
                if ($tid > 0) {
                    foreach ($types as $t) {
                        if ((int) $t->id === $tid) {
                            return $t;
                        }
                    }
                }
                $rawName = trim((string) ($item['name'] ?? $item['payroll_component_type']['name'] ?? ''));
                if ($rawName !== '') {
                    foreach ($types as $t) {
                        if (strcasecmp(trim((string) $t->name), $rawName) === 0) {
                            return $t;
                        }
                    }
                }
                return null;
            };

            foreach ($rawRows as $item) {
                $rawName = trim((string) ($item['name'] ?? $item['payroll_component_type']['name'] ?? ''));
                $matchedType = $findType($item);

                $hasSplit = array_key_exists('current_amount', $item)
                    && array_key_exists('arrear_amount', $item)
                    && $item['current_amount'] !== null
                    && is_numeric($item['current_amount'])
                    && is_numeric($item['arrear_amount']);

                if ($hasSplit) {
                    $currentVal = round((float) $item['current_amount'], 2);
                    $arrearVal = round((float) $item['arrear_amount'], 2);
                } else {
                    $isArrear = !empty($item['arrear_phase5'])
                        || !empty($item['arrear_snapshot_id'])
                        || !empty($item['arrear_monthly_adjustment'])
                        || !empty($item['monthly_adjustment_id'])
                        || !empty($item['arrear_rule_id'])
                        || !empty($item['manual_adjustment_id'])
                        || stripos($rawName, 'arrear') !== false;

                    $rawAmount = $item['calculated_amount']
                        ?? (strtolower((string) ($item['calcType'] ?? 'fixed')) === 'percentage'
                            ? null
                            : ($item['amount'] ?? null));
                    $amountVal = is_numeric($rawAmount) && is_finite((float) $rawAmount)
                        ? round((float) $rawAmount, 2)
                        : 0.0;

                    $currentVal = $isArrear ? 0.0 : $amountVal;
                    $arrearVal = $isArrear ? $amountVal : 0.0;
                }

                $currentCents = $this->toCents($currentVal);
                $arrearCents = $this->toCents($arrearVal);
                $comment = isset($item['comment']) && trim((string) $item['comment']) !== ''
                    ? trim((string) $item['comment'])
                    : null;

                if ($matchedType && self::classifyDirection((string) $matchedType->name) === $direction) {
                    $id = (int) $matchedType->id;
                    if (!isset($buckets[$id])) {
                        $buckets[$id] = [
                            'current_cents' => 0,
                            'arrear_cents' => 0,
                            'comment' => $comment,
                        ];
                    }
                    $buckets[$id]['current_cents'] += $currentCents;
                    $buckets[$id]['arrear_cents'] += $arrearCents;
                    if ($buckets[$id]['comment'] === null && $comment !== null) {
                        $buckets[$id]['comment'] = $comment;
                    }
                } elseif (abs($currentCents) > 0 || abs($arrearCents) > 0) {
                    $extras[] = [
                        'payroll_component_type_id' => (int) ($item['payroll_component_type_id'] ?? 0),
                        'name' => $rawName !== '' ? $rawName : ($direction === 'allowance' ? 'Other Allowance' : 'Other Deduction'),
                        'direction' => $direction,
                        'auto_current_amount' => $currentCents / 100,
                        'current_amount' => $currentCents / 100,
                        'arrear_amount' => $arrearCents / 100,
                        'total_amount' => ($currentCents + $arrearCents) / 100,
                        'can_override_current' => false,
                        'rule_override' => false,
                        'override_current_amount' => null,
                        'comment' => $comment,
                    ];
                }
            }

            $rows = [];
            $regularCents = 0;
            $arrearCents = 0;

            foreach ($types as $type) {
                $name = (string) $type->name;
                if (self::classifyDirection($name) !== $direction) {
                    continue;
                }
                $id = (int) $type->id;
                $cCents = $buckets[$id]['current_cents'] ?? 0;
                $aCents = $buckets[$id]['arrear_cents'] ?? 0;
                $comment = $buckets[$id]['comment'] ?? null;

                $rows[] = [
                    'payroll_component_type_id' => $id,
                    'name' => $name,
                    'direction' => $direction,
                    'auto_current_amount' => $cCents / 100,
                    'current_amount' => $cCents / 100,
                    'arrear_amount' => $aCents / 100,
                    'total_amount' => ($cCents + $aCents) / 100,
                    'can_override_current' => false,
                    'rule_override' => false,
                    'override_current_amount' => null,
                    'comment' => $comment,
                    'recurring_note' => null,
                    'has_recurring_default' => false,
                ];
                $regularCents += $cCents;
                $arrearCents += $aCents;
            }

            foreach ($extras as $extra) {
                $rows[] = $extra;
                $regularCents += $this->toCents((float) $extra['current_amount']);
                $arrearCents += $this->toCents((float) $extra['arrear_amount']);
            }

            return [$rows, $regularCents, $arrearCents];
        };

        [$allowances, $regAllowCents, $arrAllowCents] = $parseSide($rawAdds, 'allowance');
        [$deductions, $regDedCents, $arrDedCents] = $parseSide($rawDeds, 'deduction');

        $totalAllowCents = $this->toCents((float) $bill->totalAllowance);
        $totalDedCents = $this->toCents((float) $bill->totalDeduction);
        $netPayableCents = $this->toCents((float) $bill->salaryTotal);

        // Preserve exact posted totals from salary_generates header columns.
        if ($regAllowCents + $arrAllowCents !== $totalAllowCents && $arrAllowCents === 0) {
            $regAllowCents = $totalAllowCents;
        }
        if ($regDedCents + $arrDedCents !== $totalDedCents && $arrDedCents === 0) {
            $regDedCents = $totalDedCents;
        }

        $regularNetCents = $regAllowCents - $regDedCents;
        $netArrearCents = $arrAllowCents - $arrDedCents;
        $isHistoricalLocked = SalaryGenerationGuards::isMonthLocked($year, $month);

        return [
            'user_id' => (int) $bill->user_id,
            'year' => $year,
            'month' => $month,
            'pay_scale' => $bill->payScale !== null && $bill->payScale !== '' ? (string) $bill->payScale : ($profile?->payScale?->scale_name ?? null),
            'grade' => $bill->grade !== null && $bill->grade !== '' ? (string) $bill->grade : ($profile?->payrollGroup?->grade?->grade_name ?? null),
            'hold_increment' => (bool) ($profile?->holdIncrement ?? false),
            'is_generated' => true,
            'is_locked' => true,
            'lock_reason' => $this->buildLockReason($year, $month, true, $isHistoricalLocked),
            'allowances' => $allowances,
            'deductions' => $deductions,
            'regular_allowances' => $regAllowCents / 100,
            'arrear_allowances' => $arrAllowCents / 100,
            'total_allowances' => $totalAllowCents / 100,
            'regular_deductions' => $regDedCents / 100,
            'arrear_deductions' => $arrDedCents / 100,
            'total_deductions' => $totalDedCents / 100,
            'regular_net' => $regularNetCents / 100,
            'net_arrear' => $netArrearCents / 100,
            'net_payable' => $netPayableCents / 100,
        ];
    }

    /**
     * Read the full 19-component breakdown for an employee in a specific (year, month).
     *
     * @return array<string, mixed>
     */
    public function getSetupForEmployee(User $user, int $year, int $month): array
    {
        $this->assertValidPeriod($year, $month);

        $profile = $this->loadProfile($user);
        $types = PayrollComponentType::query()->orderBy('id')->get();
        $userId = (int) $user->id;

        $postedBill = $this->postedBillsByUser([$userId], $year, $month)->get($userId);
        if ($postedBill) {
            return $this->buildSetupFromPostedBill($postedBill, $profile, $types, $year, $month);
        }

        $adjustments = Schema::hasTable('salary_monthly_component_adjustments')
            ? SalaryMonthlyComponentAdjustment::query()
                ->where('user_id', $user->id)
                ->where('year', $year)
                ->where('month', $month)
                ->get()
                ->keyBy('payroll_component_type_id')
            : collect();

        $octoberBill = $this->octoberBillsForHouseRentFreeze([$userId], $year, $month)->get($userId);
        $novemberBill = $this->novemberBillsForHouseRentFreeze([$userId], $year, $month)->get($userId);

        return $this->computeSetupFromLoaded($userId, $profile, $types, $adjustments, $year, $month, $octoberBill, $novemberBill);
    }

    /**
     * Batch-compute monthly payroll summaries for multiple employees in a single (year, month).
     * Shares the exact same calculation logic as getSetupForEmployee() with minimal DB queries.
     *
     * @param array<int, int> $userIds
     * @return array<int, array<string, mixed>> Keyed by user_id
     */
    public function getSummariesForUsers(array $userIds, int $year, int $month): array
    {
        $this->assertValidPeriod($year, $month);
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }

        $relations = $this->profileRelations();
        $profileQuery = EmployeeInfo::query()->whereIn('user_id', $userIds)->orderBy('id');
        if ($relations !== []) {
            $profileQuery->with($relations);
        }
        $profilesByUser = [];
        foreach ($profileQuery->get() as $profile) {
            $uid = (int) $profile->user_id;
            if (!isset($profilesByUser[$uid])) {
                $profilesByUser[$uid] = $profile;
            }
        }

        $types = PayrollComponentType::query()->orderBy('id')->get();
        $adjustmentsByUser = Schema::hasTable('salary_monthly_component_adjustments')
            ? SalaryMonthlyComponentAdjustment::query()
                ->whereIn('user_id', $userIds)
                ->where('year', $year)
                ->where('month', $month)
                ->get()
                ->groupBy('user_id')
            : collect();

        $postedBills = $this->postedBillsByUser($userIds, $year, $month);
        $octoberBills = $this->octoberBillsForHouseRentFreeze(array_keys($profilesByUser), $year, $month);
        $novemberBills = $this->novemberBillsForHouseRentFreeze(array_keys($profilesByUser), $year, $month);
        $results = [];
        foreach ($userIds as $uid) {
            if (!isset($profilesByUser[$uid])) {
                continue;
            }
            $postedBill = $postedBills->get($uid);
            if ($postedBill) {
                $setup = $this->buildSetupFromPostedBill($postedBill, $profilesByUser[$uid], $types, $year, $month);
            } else {
                $userAdjustments = ($adjustmentsByUser->get($uid) ?? collect())->keyBy('payroll_component_type_id');
                $setup = $this->computeSetupFromLoaded(
                    $uid,
                    $profilesByUser[$uid],
                    $types,
                    $userAdjustments,
                    $year,
                    $month,
                    $octoberBills->get($uid),
                    $novemberBills->get($uid)
                );
            }

            $basicPay = 0.0;
            foreach ($setup['allowances'] as $row) {
                if (self::isBasicPay((string) $row['name'])) {
                    $basicPay = (float) $row['current_amount'];
                    break;
                }
            }

            $results[$uid] = [
                'user_id' => $uid,
                'pay_scale' => $setup['pay_scale'],
                'grade' => $setup['grade'],
                'hold_increment' => $setup['hold_increment'],
                'is_generated' => (bool) ($setup['is_generated'] ?? false),
                'is_locked' => (bool) ($setup['is_locked'] ?? false),
                'lock_reason' => $setup['lock_reason'] ?? null,
                'basic_pay' => $basicPay,
                'regular_allowances' => $setup['regular_allowances'],
                'arrear_allowances' => $setup['arrear_allowances'],
                'total_allowances' => $setup['total_allowances'],
                'regular_deductions' => $setup['regular_deductions'],
                'arrear_deductions' => $setup['arrear_deductions'],
                'total_deductions' => $setup['total_deductions'],
                'regular_net' => $setup['regular_net'],
                'net_arrear' => $setup['net_arrear'],
                'net_payable' => $setup['net_payable'],
                'allowances' => $setup['allowances'],
                'deductions' => $setup['deductions'],
            ];
        }

        return $results;
    }

    /**
     * @param \Illuminate\Support\Collection<int, PayrollComponentType> $types
     * @param \Illuminate\Support\Collection<int, SalaryMonthlyComponentAdjustment> $adjustments
     * @return array<string, mixed>
     */
    private function computeSetupFromLoaded(
        int $userId,
        EmployeeInfo $profile,
        $types,
        $adjustments,
        int $year,
        int $month,
        ?SalaryGenerate $octoberBill,
        ?SalaryGenerate $novemberBill = null
    ): array {
        $retainedOn2015Scale = $this->isRetainedOn2015Scale($profile);
        $fixation = $retainedOn2015Scale ? null : $this->resolveFixation($userId, $year, $month);

        $rawProfileScale = (string) ($profile->payScale?->scale_name ?? '');
        $scaleName = $fixation !== null
            ? 'Govt. Pay Scale 2026'
            : ($retainedOn2015Scale && ($rawProfileScale === '' || str_contains($rawProfileScale, '2026'))
                ? 'Govt. Pay Scale 2015'
                : $rawProfileScale);
        $gradeName = $fixation['grade'] ?? ($profile->payrollGroup?->grade?->grade_name ?? null);
        $is2026Scale = !$retainedOn2015Scale && ($fixation !== null || str_contains($scaleName, '2026'));
        $is2015Scale = $retainedOn2015Scale || (!$is2026Scale && str_contains($scaleName, '2015'));

        $profileAdds = self::safeNormalizeRows($profile->additionObjects);
        $profileDeds = self::safeNormalizeRows($profile->substractionObjects);
        $isMutableMonth = !SalaryGenerationGuards::isMonthLocked($year, $month);

        $isHouseRentFreezeMonth = self::isHouseRentFreezeMonth($year, $month);
        $octoberAdds = $isHouseRentFreezeMonth && $octoberBill && $is2026Scale
            ? self::octoberRegularRows($octoberBill->salaryAllowanceCalcObject)
            : [];

        // Pass 1: resolve effective Basic Pay so percentage components, SB, and GPF use it.
        $profileBasicRow = $this->findBasicRow($profileAdds);
        $hasRecurringBasic = $isMutableMonth && ($profileBasicRow['recurring_default'] ?? false) === true;
        $autoBasic = $fixation !== null && !$hasRecurringBasic
            ? round((float) $fixation['basic'], 2)
            : round((float) ($profileBasicRow['amount'] ?? 0.0), 2);

        $effectiveBasic = $autoBasic;
        foreach ($types as $type) {
            if (self::isBasicPay((string) $type->name)) {
                $adj = $adjustments->get($type->id);
                if ($adj && $adj->rule_override && $adj->override_current_amount !== null) {
                    $effectiveBasic = round((float) $adj->override_current_amount, 2);
                }
                break;
            }
        }

        // Pass 2: build all master components split into allowances (14) and deductions (5).
        $allowances = [];
        $deductions = [];

        $regularAllowancesCents = 0;
        $arrearAllowancesCents = 0;
        $regularDeductionsCents = 0;
        $arrearDeductionsCents = 0;

        foreach ($types as $type) {
            $typeId = (int) $type->id;
            $name = (string) $type->name;
            $direction = self::classifyDirection($name);
            $sourceRows = $direction === 'allowance' ? $profileAdds : $profileDeds;
            $profileRow = self::matchProfileRow($sourceRows, $typeId, $name);
            $canOverrideCurrent = $isMutableMonth && !self::isRevenueStamp($name);
            $hasRecurringDefault = $isMutableMonth && ($profileRow['recurring_default'] ?? false) === true;
            $autoCurrent = $hasRecurringDefault && self::isSpecialBenefit($name)
                ? $this->evaluateProfileRow($profileRow, $effectiveBasic)
                : $this->computeAutoCurrentAmount(
                    $name,
                    $profile,
                    $profileRow,
                    $effectiveBasic,
                    $is2015Scale,
                    $is2026Scale,
                    $gradeName,
                    $year,
                    $month
                );

            if ($isHouseRentFreezeMonth && $is2026Scale && !$hasRecurringDefault && strcasecmp($name, 'House Rent Allowance') === 0) {
                $octoberRow = self::matchProfileRow($octoberAdds, $typeId, $name);
                $octoberAmount = isset($octoberRow['amount']) && is_numeric($octoberRow['amount'])
                    ? round((float) $octoberRow['amount'], 2)
                    : 0.0;
                if ($octoberAmount > 0.0) {
                    $autoCurrent = $octoberAmount;
                } elseif ($novemberBill !== null) {
                    $novemberAmount = self::extractPostedRegularAmount(
                        $novemberBill->salaryAllowanceCalcObject,
                        $typeId,
                        $name
                    );
                    if ($novemberAmount !== null) {
                        $autoCurrent = $novemberAmount;
                    }
                }
            }

            $adj = $adjustments->get($typeId);
            $ruleOverride = (!$isMutableMonth || $canOverrideCurrent) && (bool) ($adj?->rule_override ?? false);
            $overrideAmount = ($ruleOverride && $adj?->override_current_amount !== null)
                ? round((float) $adj->override_current_amount, 2)
                : null;
            $currentAmount = $overrideAmount ?? $autoCurrent;
            $arrearAmount = round((float) ($adj?->arrear_amount ?? 0.0), 2);
            $totalAmount = round($currentAmount + $arrearAmount, 2);
            $comment = $adj?->comment;
            $recurringNote = isset($profileRow['recurring_note']) && trim((string) $profileRow['recurring_note']) !== ''
                ? trim((string) $profileRow['recurring_note'])
                : null;

            $row = [
                'payroll_component_type_id' => $typeId,
                'name' => $name,
                'direction' => $direction,
                'auto_current_amount' => $autoCurrent,
                'current_amount' => $currentAmount,
                'arrear_amount' => $arrearAmount,
                'total_amount' => $totalAmount,
                'can_override_current' => $canOverrideCurrent,
                'rule_override' => $ruleOverride,
                'override_current_amount' => $overrideAmount,
                'comment' => $comment,
                'recurring_note' => $recurringNote,
                'has_recurring_default' => ($profileRow['recurring_default'] ?? false) === true,
            ];

            $currentCents = $this->toCents($currentAmount);
            $arrearCents = $this->toCents($arrearAmount);

            if ($direction === 'allowance') {
                $allowances[] = $row;
                $regularAllowancesCents += $currentCents;
                $arrearAllowancesCents += $arrearCents;
            } else {
                $deductions[] = $row;
                $regularDeductionsCents += $currentCents;
                $arrearDeductionsCents += $arrearCents;
            }
        }

        $totalAllowancesCents = $regularAllowancesCents + $arrearAllowancesCents;
        $totalDeductionsCents = $regularDeductionsCents + $arrearDeductionsCents;
        $regularNetCents = $regularAllowancesCents - $regularDeductionsCents;
        $netArrearCents = $arrearAllowancesCents - $arrearDeductionsCents;
        $netPayableCents = $totalAllowancesCents - $totalDeductionsCents;

        $isHistoricalLocked = SalaryGenerationGuards::isMonthLocked($year, $month);

        return [
            'user_id' => $userId,
            'year' => $year,
            'month' => $month,
            'pay_scale' => $scaleName !== '' ? $scaleName : null,
            'grade' => $gradeName,
            'hold_increment' => (bool) $profile->holdIncrement,
            'is_generated' => false,
            'is_locked' => $isHistoricalLocked,
            'lock_reason' => $this->buildLockReason($year, $month, false, $isHistoricalLocked),
            'allowances' => $allowances,
            'deductions' => $deductions,
            'regular_allowances' => $regularAllowancesCents / 100,
            'arrear_allowances' => $arrearAllowancesCents / 100,
            'total_allowances' => $totalAllowancesCents / 100,
            'regular_deductions' => $regularDeductionsCents / 100,
            'arrear_deductions' => $arrearDeductionsCents / 100,
            'total_deductions' => $totalDeductionsCents / 100,
            'regular_net' => $regularNetCents / 100,
            'net_arrear' => $netArrearCents / 100,
            'net_payable' => $netPayableCents / 100,
        ];
    }

    private static function isHouseRentFreezeMonth(int $year, int $month): bool
    {
        return ($year === 2026 && $month >= 11) || ($year === 2027 && $month >= 1 && $month <= 12);
    }

    private function octoberBillsForHouseRentFreeze(array $userIds, int $year, int $month): Collection
    {
        if (!self::isHouseRentFreezeMonth($year, $month) || $userIds === [] || !Schema::hasTable('salary_generates')) {
            return collect();
        }

        return SalaryGenerate::query()
            ->whereIn('user_id', $userIds)
            ->where('salaryGenerationYear', 2026)
            ->where('monthId', 10)
            ->get()
            ->groupBy('user_id')
            ->filter(fn ($bills) => $bills->count() === 1)
            ->map(fn ($bills) => $bills->first());
    }

    private function novemberBillsForHouseRentFreeze(array $userIds, int $year, int $month): Collection
    {
        if (!self::isHouseRentFreezeMonth($year, $month)
            || ($year === 2026 && $month === 11)
            || $userIds === []
            || !Schema::hasTable('salary_generates')) {
            return collect();
        }

        return SalaryGenerate::query()
            ->whereIn('user_id', $userIds)
            ->where('salaryGenerationYear', 2026)
            ->where('monthId', 11)
            ->get()
            ->groupBy('user_id')
            ->filter(fn ($bills) => $bills->count() === 1)
            ->map(fn ($bills) => $bills->first());
    }

    private static function extractPostedRegularAmount(mixed $payload, int $typeId, string $name): ?float
    {
        foreach (self::decodePostedComponentRows($payload) as $row) {
            $rowTypeId = (int) ($row['payroll_component_type_id'] ?? $row['payroll_component_type']['id'] ?? 0);
            $rowName = trim((string) ($row['name'] ?? $row['payroll_component_type']['name'] ?? ''));
            $matches = ($rowTypeId > 0 && $rowTypeId === $typeId)
                || ($rowName !== '' && strcasecmp($rowName, trim($name)) === 0);
            if (!$matches) {
                continue;
            }

            if (array_key_exists('current_amount', $row)
                && $row['current_amount'] !== null
                && is_numeric($row['current_amount'])
                && is_finite((float) $row['current_amount'])) {
                $val = round((float) $row['current_amount'], 2);
                return $val > 0.0 ? $val : null;
            }

            if (!empty($row['arrear_phase5'])
                || !empty($row['arrear_snapshot_id'])
                || !empty($row['arrear_monthly_adjustment'])
                || !empty($row['monthly_adjustment_id'])
                || !empty($row['arrear_rule_id'])
                || !empty($row['manual_adjustment_id'])
                || stripos($rowName, 'arrear') !== false) {
                continue;
            }

            $rawAmount = $row['calculated_amount']
                ?? (strtolower((string) ($row['calcType'] ?? 'fixed')) === 'percentage'
                    ? null
                    : ($row['amount'] ?? null));
            if (is_numeric($rawAmount) && is_finite((float) $rawAmount)) {
                $val = round((float) $rawAmount, 2);
                return $val > 0.0 ? $val : null;
            }
        }

        return null;
    }

    public static function octoberRegularRows(mixed $payload): array
    {
        $regular = [];
        foreach (self::safeNormalizeRows($payload) as $row) {
            if (!empty($row['arrear_phase5']) || !empty($row['arrear_snapshot_id'])
                || !empty($row['arrear_rule_id']) || !empty($row['manual_adjustment_id'])
                || stripos($row['name'], 'arrear') !== false) {
                continue;
            }

            $amount = $row['calculated_amount'] ?? ($row['calcType'] === 'fixed' ? $row['amount'] : null);
            if (is_numeric($amount) && is_finite((float) $amount) && $amount >= 0) {
                $row['amount'] = round((float) $amount, 2);
                $regular[] = $row;
            }
        }

        return $regular;
    }

    public static function requiresComment(bool $ruleOverride, float $arrearAmount): bool
    {
        return $ruleOverride || abs($arrearAmount) >= 0.005;
    }

    public static function isValidComment(?string $comment): bool
    {
        return mb_strlen(trim((string) $comment)) >= 3;
    }

    /**
     * Persist month-scoped arrears and/or rule overrides for a single (year, month).
     * Never mutates recurring employee_infos defaults.
     *
     * @param array<int, array<string, mixed>> $components
     * @return array<string, mixed>
     */
    public function saveForMonth(
        User $user,
        int $year,
        int $month,
        array $components,
        ?int $updatedBy = null
    ): array {
        $this->assertValidPeriod($year, $month);
        SalaryGenerationGuards::assertMonthMutable($year, $month, 'adjusted');
        if ($this->hasPostedBill((int) $user->id, $year, $month)) {
            throw new DomainException($this->buildLockReason($year, $month, true, false));
        }

        $typeNames = PayrollComponentType::query()->pluck('name', 'id')->all();
        $validated = [];

        foreach ($components as $item) {
            if (!is_array($item)) {
                throw new DomainException('Invalid monthly component adjustment payload.');
            }
            $typeId = (int) ($item['payroll_component_type_id'] ?? 0);
            if ($typeId <= 0 || !isset($typeNames[$typeId])) {
                throw new DomainException('Unknown payroll_component_type_id: ' . $typeId);
            }
            $typeName = (string) $typeNames[$typeId];

            $rawArrear = $item['arrear_amount'] ?? 0.0;
            if (!is_numeric($rawArrear) || !is_finite((float) $rawArrear)) {
                throw new DomainException('Invalid arrear_amount for ' . $typeName);
            }
            $arrearAmount = round((float) $rawArrear, 2);

            $ruleOverride = !self::isRevenueStamp($typeName) && (bool) ($item['rule_override'] ?? false);
            $overrideCurrent = null;
            if ($ruleOverride) {
                $rawOverride = $item['override_current_amount'] ?? $item['current_amount'] ?? null;
                if (!is_numeric($rawOverride) || !is_finite((float) $rawOverride) || (float) $rawOverride < 0) {
                    throw new DomainException('Valid non-negative override_current_amount is required when rule_override is enabled for ' . $typeName);
                }
                $overrideCurrent = round((float) $rawOverride, 2);
                if (self::isBasicPay($typeName) && $overrideCurrent <= 0) {
                    throw new DomainException('Basic Pay override_current_amount must be greater than zero.');
                }
            }

            $comment = isset($item['comment']) ? trim((string) $item['comment']) : null;
            if ($comment === '') {
                $comment = null;
            }

            if (self::requiresComment($ruleOverride, $arrearAmount) && !self::isValidComment($comment)) {
                $reasonLabel = $ruleOverride ? 'rule override' : 'arrear amount';
                throw new DomainException("A comment of at least 3 characters is required for {$typeName} ({$reasonLabel}).");
            }

            $validated[$typeId] = [
                'payroll_component_type_id' => $typeId,
                'arrear_amount' => $arrearAmount,
                'rule_override' => $ruleOverride,
                'override_current_amount' => $overrideCurrent,
                'comment' => $comment,
            ];
        }

        DB::transaction(function () use ($user, $year, $month, $validated, $updatedBy): void {
            foreach ($validated as $typeId => $row) {
                $isEmpty = abs($row['arrear_amount']) < 0.005
                    && !$row['rule_override']
                    && $row['comment'] === null;

                $existing = SalaryMonthlyComponentAdjustment::query()
                    ->where('user_id', $user->id)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->where('payroll_component_type_id', $typeId)
                    ->first();

                if ($isEmpty) {
                    if ($existing) {
                        $existing->delete();
                    }
                    continue;
                }

                if ($existing) {
                    $existing->fill([
                        'arrear_amount' => $row['arrear_amount'],
                        'rule_override' => $row['rule_override'],
                        'override_current_amount' => $row['override_current_amount'],
                        'comment' => $row['comment'],
                        'updated_by' => $updatedBy,
                    ]);
                    $existing->save();
                } else {
                    SalaryMonthlyComponentAdjustment::create([
                        'user_id' => $user->id,
                        'year' => $year,
                        'month' => $month,
                        'payroll_component_type_id' => $typeId,
                        'arrear_amount' => $row['arrear_amount'],
                        'rule_override' => $row['rule_override'],
                        'override_current_amount' => $row['override_current_amount'],
                        'comment' => $row['comment'],
                        'updated_by' => $updatedBy,
                    ]);
                }
            }
        });

        return $this->getSetupForEmployee($user, $year, $month);
    }

    /**
     * Scoped update of recurring employee_infos JSON defaults.
     * ONLY components explicitly flagged with rule_override === true are stamped with recurring_default: true.
     * Previously recurring components explicitly sent with rule_override === false have their recurring flags cleared.
     * Untouched components are preserved verbatim. NEVER copies arrear_amount.
     * Always writes a before/after audit record to salary_setup_default_audit_events when the table exists.
     *
     * @param array<int, array<string, mixed>> $components
     */
    public function saveAsRecurringDefault(
        User $user,
        array $components,
        ?int $actorId = null,
        ?string $auditReason = null
    ): EmployeeInfo {
        $profile = $this->loadProfile($user);
        $typeNames = PayrollComponentType::query()->pluck('name', 'id')->all();

        $existingAdds = self::safeNormalizeRows($profile->additionObjects);
        $existingDeds = self::safeNormalizeRows($profile->substractionObjects);
        $beforeComponents = [
            'additions' => $existingAdds,
            'deductions' => $existingDeds,
        ];

        $updatedAdds = $existingAdds;
        $updatedDeds = $existingDeds;
        $changedSummaries = [];

        foreach ($components as $item) {
            if (!is_array($item)) {
                throw new DomainException('Invalid recurring component payload.');
            }
            $typeId = (int) ($item['payroll_component_type_id'] ?? 0);
            if ($typeId <= 0 || !isset($typeNames[$typeId])) {
                throw new DomainException('Unknown payroll_component_type_id: ' . $typeId);
            }

            $name = (string) $typeNames[$typeId];
            $direction = self::classifyDirection($name);
            $hasRuleOverrideKey = array_key_exists('rule_override', $item);
            $isRuleOverride = (bool) ($item['rule_override'] ?? false);

            // Never persist arrears into recurring defaults.
            $rawArrear = $item['arrear_amount'] ?? 0.0;
            $arrearAmount = is_numeric($rawArrear) && is_finite((float) $rawArrear)
                ? round((float) $rawArrear, 2)
                : 0.0;

            $rawNote = $item['recurring_note'] ?? $item['comment'] ?? $item['comments'] ?? null;
            $note = $rawNote !== null ? trim((string) $rawNote) : '';

            if (self::requiresComment($isRuleOverride, $arrearAmount) && !self::isValidComment($note)) {
                $reasonLabel = $isRuleOverride ? 'rule override' : 'arrear amount';
                throw new DomainException("A comment of at least 3 characters is required for {$name} ({$reasonLabel}).");
            }

            $targetList = &$updatedAdds;
            if ($direction !== 'allowance') {
                $targetList = &$updatedDeds;
            }
            $existingIdx = self::findRowIndex($targetList, $typeId, $name);
            $existingRow = $existingIdx !== null ? $targetList[$existingIdx] : null;

            if ($isRuleOverride) {
                if (self::isStatutoryDeduction($name)) {
                    unset($targetList);
                    continue;
                }

                $calcType = strtolower((string) ($item['calcType'] ?? ($existingRow['calcType'] ?? 'fixed')));
                if (!in_array($calcType, ['fixed', 'percentage'], true)) {
                    throw new DomainException('Invalid calcType for ' . $name);
                }

                $rawAmount = $item['override_current_amount'] ?? $item['amount'] ?? $item['current_amount'] ?? null;
                if (!is_numeric($rawAmount) || !is_finite((float) $rawAmount) || (float) $rawAmount < 0) {
                    throw new DomainException('Invalid recurring amount for ' . $name);
                }
                $amount = round((float) $rawAmount, 2);

                if (self::isBasicPay($name) && $amount <= 0.0) {
                    throw new DomainException('Basic Pay override amount must be greater than zero.');
                }

                $entry = [
                    'payroll_component_type_id' => $typeId,
                    'name' => $name,
                    'calcType' => $calcType,
                    'amount' => $amount,
                    'recurring_default' => true,
                    'recurring_note' => $note,
                ];

                if ($existingIdx !== null) {
                    $targetList[$existingIdx] = $entry;
                } else {
                    $targetList[] = $entry;
                }
                $changedSummaries[] = "{$name} ({$amount})";
            } elseif ($hasRuleOverrideKey && $existingIdx !== null && ($existingRow['recurring_default'] ?? false) === true) {
                // Explicitly unchecked a previously recurring component: clear recurring flags.
                unset($targetList[$existingIdx]['recurring_default'], $targetList[$existingIdx]['recurring_note']);
                $keepZero = self::isBasicPay($name)
                    || self::isSpecialBenefit($name)
                    || strcasecmp($name, 'House Rent Allowance') === 0;
                if (!$keepZero && abs((float) ($targetList[$existingIdx]['amount'] ?? 0.0)) < 0.005) {
                    array_splice($targetList, $existingIdx, 1);
                }
                $changedSummaries[] = "Cleared {$name}";
            }

            unset($targetList);
        }

        $afterComponents = [
            'additions' => array_values($updatedAdds),
            'deductions' => array_values($updatedDeds),
        ];

        $profile->additionObjects = $afterComponents['additions'];
        $profile->substractionObjects = $afterComponents['deductions'];
        $profile->save();

        if (Schema::hasTable('salary_setup_default_audit_events')) {
            $reasonText = $auditReason !== null && trim($auditReason) !== ''
                ? trim($auditReason)
                : ($changedSummaries !== []
                    ? 'Scoped recurring update: ' . implode(', ', $changedSummaries)
                    : 'Scoped recurring default save (no recurring flags changed)');

            DB::table('salary_setup_default_audit_events')->insert([
                'user_id' => (int) $user->id,
                'actor_id' => $actorId,
                'before_components' => json_encode($beforeComponents),
                'after_components' => json_encode($afterComponents),
                'reason' => mb_substr($reasonText, 0, 500),
                'created_at' => now(),
            ]);
        }

        return $profile->fresh();
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function findRowIndex(array $rows, int $typeId, string $name): ?int
    {
        foreach ($rows as $idx => $row) {
            $rowTypeId = (int) ($row['payroll_component_type_id'] ?? $row['payroll_component_type']['id'] ?? 0);
            if ($rowTypeId > 0 && $rowTypeId === $typeId) {
                return (int) $idx;
            }
        }
        foreach ($rows as $idx => $row) {
            if (strcasecmp(trim((string) ($row['name'] ?? '')), trim($name)) === 0) {
                return (int) $idx;
            }
        }

        return null;
    }

    private static function isStatutoryDeduction(string $name): bool
    {
        return self::isRevenueStamp($name) || SalaryCalculationService::isGpf(['name' => $name]);
    }

    private function computeAutoCurrentAmount(
        string $name,
        EmployeeInfo $profile,
        ?array $profileRow,
        float $effectiveBasic,
        bool $is2015Scale,
        bool $is2026Scale,
        ?string $gradeName,
        int $year,
        int $month
    ): float {
        if (self::isBasicPay($name)) {
            return $effectiveBasic;
        }

        if (self::isSpecialBenefit($name)) {
            if ($is2026Scale) {
                return 0.00;
            }
            if ($is2015Scale && $gradeName !== null && preg_match('/\b(\d{1,2})\b/', $gradeName, $m)) {
                $gradeNum = (int) $m[1];
                if ($gradeNum >= 1 && $gradeNum <= 9) {
                    return round($effectiveBasic * 0.10, 2);
                }
                if ($gradeNum >= 10 && $gradeNum <= 20) {
                    return round($effectiveBasic * 0.15, 2);
                }
            }
            return $this->evaluateProfileRow($profileRow, $effectiveBasic);
        }

        if (SalaryCalculationService::isGpf(['name' => $name])) {
            $historicalGpfRow = SalaryGenerationGuards::isMonthLocked($year, $month) ? $profileRow : null;
            if ($this->isGpfExempt($profile, $historicalGpfRow)) {
                return 0.00;
            }
            return SalaryCalculationService::gpfAmount($effectiveBasic * 0.10, $year, $month);
        }

        if (self::isRevenueStamp($name)) {
            return 10.00;
        }

        return $this->evaluateProfileRow($profileRow, $effectiveBasic);
    }

    private function isGpfExempt(EmployeeInfo $profile, ?array $historicalGpfRow = null): bool
    {
        if ((bool) $profile->gpf_exempt) {
            return true;
        }

        $jobStatus = strtolower(str_replace(['-', ' ', '_'], '', (string) $profile->jobStatus));
        if (str_contains($jobStatus, 'adhoc')) {
            return true;
        }

        return $historicalGpfRow !== null
            && strtolower((string) ($historicalGpfRow['calcType'] ?? 'fixed')) === 'fixed'
            && abs((float) ($historicalGpfRow['amount'] ?? -1)) < 0.005;
    }

    private function evaluateProfileRow(?array $row, float $basic): float
    {
        if ($row === null) {
            return 0.00;
        }
        $calcType = strtolower((string) ($row['calcType'] ?? 'fixed'));
        $amount = (float) ($row['amount'] ?? 0.0);

        return $calcType === 'percentage'
            ? round($basic * $amount / 100, 2)
            : round($amount, 2);
    }

    /** @param array<int, array<string, mixed>> $rows */
    public static function matchProfileRow(array $rows, int $typeId, string $name): ?array
    {
        foreach ($rows as $row) {
            $rowTypeId = (int) ($row['payroll_component_type_id'] ?? $row['payroll_component_type']['id'] ?? 0);
            if ($rowTypeId > 0 && $rowTypeId === $typeId) {
                return $row;
            }
        }
        foreach ($rows as $row) {
            if (strcasecmp(trim((string) ($row['name'] ?? '')), trim($name)) === 0) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function findBasicRow(array $rows): ?array
    {
        foreach ($rows as $row) {
            if (self::isBasicPay((string) ($row['name'] ?? ''))) {
                return $row;
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> */
    private static function safeNormalizeRows(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        return SalaryComponentNormalizer::rows($value);
    }

    /**
     * Decode posted salary_generates component JSON without rejecting rows that carry
     * calculated_amount / current_amount / arrear_amount instead of a legacy amount field.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function decodePostedComponentRows(mixed $value): array
    {
        for ($attempt = 0; $attempt < 4 && is_string($value); $attempt++) {
            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [];
            }
            $value = $decoded;
        }
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn ($row): bool => is_array($row)));
    }

    /** @return array<int, string> */
    private function profileRelations(): array
    {
        $relations = [];
        if (Schema::hasTable('pay_scales')) {
            $relations[] = 'payScale';
        }
        if (Schema::hasTable('payroll_groups') && Schema::hasTable('grades')) {
            $relations[] = 'payrollGroup.grade';
        }
        return $relations;
    }

    private function loadProfile(User $user): EmployeeInfo
    {
        $relations = $this->profileRelations();

        $query = EmployeeInfo::query()->where('user_id', $user->id);
        if ($relations !== []) {
            $query->with($relations);
        }

        $profile = $query->first();
        if (!$profile) {
            throw new DomainException('Employee payroll profile not found for user ID ' . $user->id);
        }

        return $profile;
    }

    /**
     * Leave-With-Pay-Without-Increment / 2015-retained employees stay on their
     * 2015 June Basic from employee_infos and receive 2015 Special Benefit
     * (10% Grades 1-9, 15% Grades 10-20), even if a 2026 fixation schedule exists.
     */
    private function isRetainedOn2015Scale(EmployeeInfo $profile): bool
    {
        $normalizedJobStatus = strtolower(str_replace(['-', ' ', '_'], '', (string) $profile->jobStatus));
        return in_array($normalizedJobStatus, ['studyleavewithpay', 'leavewithpay'], true);
    }

    /** @return array<string, mixed>|null */
    private function resolveFixation(int $userId, int $year, int $month): ?array
    {
        if (!Schema::hasTable('salary_fixation_pay_schedules') || !Schema::hasTable('salary_fixations')) {
            return null;
        }

        return app(ApprovedFixationResolver::class)->forUser($userId, $year, $month);
    }

    private function assertValidPeriod(int $year, int $month): void
    {
        if ($year < 2020 || $year > 2100 || $month < 1 || $month > 12) {
            throw new DomainException('Invalid salary year or month.');
        }
    }

    private function toCents(float $amount): int
    {
        return (int) round($amount * 100, 0, PHP_ROUND_HALF_UP);
    }
}
