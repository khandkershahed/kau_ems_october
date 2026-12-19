<?php

namespace App\Services;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Models\PayrollComponentType;
use App\Models\SalaryFixation;
use App\Models\SalaryGenerate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FY 2026-27 Revised Budget calculation engine.
 * Strictly read-only against payroll, fixation, and salary_generates tables.
 * Persists calculated projections ONLY to budget_employee_lines.
 */
final class BudgetCalculationService
{
    public const ALLOWANCE_COLUMNS = [
        'charge_allowance',
        'conveyance_allowance',
        'education_allowance',
        'hill_allowance',
        'house_rent_allowance',
        'medical_allowance',
        'mobile_allowance',
        'telephone_allowance',
        'tiffin_allowance',
        'washing_allowance',
        'intern_allowance',
        'festival_bonus',
        'recreation_allowance',
        'bangla_new_year_allowance',
        'others_allowance',
    ];

    public function __construct(
        private readonly ApprovedFixationResolver $fixationResolver,
        private readonly MonthlySalarySetupService $setupService
    ) {
    }

    /**
     * Extract pure CURRENT (non-arrear) monthly allowance amounts from a
     * salary_generates.salaryAllowanceCalcObject payload.
     *
     * Supports both writers:
     * 1) Workspace writer: stores current_amount & arrear_amount separately
     *    while calculated_amount is the merged total (current + arrear).
     * 2) Phase 5 posting writer: appends separate arrear rows flagged by
     *    arrear_phase5 / arrear_snapshot_id / arrear_monthly_adjustment /
     *    monthly_adjustment_id / "(Arrear)" in name.
     *
     * Matches each item by payroll_component_type_id first, then case-insensitive name.
     *
     * @param mixed $payload JSON string or decoded array
     * @param array<int, string> $typeNamesById Map of payroll_component_type_id => name
     * @return array<string, float> Bucketed monthly current amounts keyed by budget key
     */
    public function extractCurrentAllowanceAmounts(mixed $payload, array $typeNamesById = []): array
    {
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($payload)) {
            return [];
        }

        $buckets = [
            'basic' => 0.0,
            'special_benefit' => 0.0,
            'charge_allowance' => 0.0,
            'conveyance_allowance' => 0.0,
            'education_allowance' => 0.0,
            'hill_allowance' => 0.0,
            'house_rent_allowance' => 0.0,
            'medical_allowance' => 0.0,
            'mobile_allowance' => 0.0,
            'telephone_allowance' => 0.0,
            'tiffin_allowance' => 0.0,
            'washing_allowance' => 0.0,
            'intern_allowance' => 0.0,
            'others_allowance' => 0.0,
        ];

        foreach ($payload as $item) {
            if (!is_array($item)) {
                continue;
            }

            $typeId = (int) ($item['payroll_component_type_id'] ?? $item['payroll_component_type']['id'] ?? 0);
            $rawName = trim((string) ($item['name'] ?? $item['payroll_component_type']['name'] ?? ''));
            $resolvedName = ($typeId > 0 && isset($typeNamesById[$typeId]))
                ? $typeNamesById[$typeId]
                : $rawName;

            if ($resolvedName === '') {
                continue;
            }

            $hasSplit = array_key_exists('current_amount', $item)
                && array_key_exists('arrear_amount', $item)
                && $item['current_amount'] !== null
                && is_numeric($item['current_amount']);

            if ($hasSplit) {
                $amount = round((float) $item['current_amount'], 2);
            } else {
                $isArrear = !empty($item['arrear_phase5'])
                    || !empty($item['arrear_snapshot_id'])
                    || !empty($item['arrear_monthly_adjustment'])
                    || !empty($item['monthly_adjustment_id'])
                    || !empty($item['arrear_rule_id'])
                    || !empty($item['manual_adjustment_id'])
                    || stripos($rawName, 'arrear') !== false;

                if ($isArrear) {
                    continue;
                }

                $rawAmount = $item['calculated_amount']
                    ?? (strtolower((string) ($item['calcType'] ?? 'fixed')) === 'fixed' ? ($item['amount'] ?? null) : null);

                if (!is_numeric($rawAmount) || !is_finite((float) $rawAmount)) {
                    continue;
                }
                $amount = round((float) $rawAmount, 2);
            }

            if (abs($amount) < 0.005) {
                continue;
            }

            $bucket = self::classifyAllowanceBucket($resolvedName);
            $buckets[$bucket] = round($buckets[$bucket] + $amount, 2);
        }

        return $buckets;
    }

    /**
     * Map a payroll component type name to a budget allowance bucket key.
     */
    public static function classifyAllowanceBucket(string $name): string
    {
        $lower = strtolower(trim($name));

        if (MonthlySalarySetupService::isBasicPay($name)) {
            return 'basic';
        }
        if (MonthlySalarySetupService::isSpecialBenefit($name)) {
            return 'special_benefit';
        }
        if (str_contains($lower, 'house rent') || preg_match('/\bhra\b/', $lower) === 1) {
            return 'house_rent_allowance';
        }
        if (str_contains($lower, 'medical')) {
            return 'medical_allowance';
        }
        if (str_contains($lower, 'education')) {
            return 'education_allowance';
        }
        if (str_contains($lower, 'charge')) {
            return 'charge_allowance';
        }
        if (str_contains($lower, 'mobile')) {
            return 'mobile_allowance';
        }
        if (str_contains($lower, 'telephone') || preg_match('/\btel\.?\b/', $lower) === 1) {
            return 'telephone_allowance';
        }
        if (str_contains($lower, 'tiffin')) {
            return 'tiffin_allowance';
        }
        if (str_contains($lower, 'conveyance') || str_contains($lower, 'travel')) {
            return 'conveyance_allowance';
        }
        if (str_contains($lower, 'washing')) {
            return 'washing_allowance';
        }
        if (str_contains($lower, 'hill')) {
            return 'hill_allowance';
        }
        if (str_contains($lower, 'intern')) {
            return 'intern_allowance';
        }

        return 'others_allowance';
    }

    /**
     * Recalculate and persist budget_employee_lines for all active employees.
     * Existing rows with is_overridden = true are preserved unless $resetOverrides = true.
     *
     * @return array{processed: int, created: int, updated: int, skipped_overridden: int, warnings_count: int}
     */
    public function recalculateForFiscalYear(BudgetFiscalYear $fy, bool $resetOverrides = false): array
    {
        $fyStart = CarbonImmutable::parse($fy->start_date)->startOfDay();
        $fyEnd = CarbonImmutable::parse($fy->end_date)->startOfDay();

        $roster = $this->loadActiveRoster();
        $userIds = array_map(static fn ($row): int => (int) $row->user_id, $roster);

        if ($userIds === []) {
            return [
                'processed' => 0,
                'created' => 0,
                'updated' => 0,
                'skipped_overridden' => 0,
                'warnings_count' => 0,
            ];
        }

        $typeNamesById = Schema::hasTable('payroll_component_types')
            ? PayrollComponentType::query()->pluck('name', 'id')->map(fn ($v) => (string) $v)->all()
            : [];

        $existingLines = BudgetEmployeeLine::query()
            ->where('budget_fiscal_year_id', $fy->id)
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy('user_id');

        $novBills = $this->loadBillsByUser($userIds, 2026, '11');
        $juneBills = $this->loadBillsByUser($userIds, 2026, '6');

        // Fallback via MonthlySalarySetupService ONLY for active employees lacking a 2026-11 bill
        $missingNovIds = array_values(array_filter(
            $userIds,
            static fn (int $uid): bool => !isset($novBills[$uid])
        ));
        $setupFallbacks = $missingNovIds !== []
            ? $this->setupService->getSummariesForUsers($missingNovIds, 2026, 11)
            : [];

        $jul2026Fixations = Schema::hasTable('salary_fixation_pay_schedules') && Schema::hasTable('salary_fixations')
            ? $this->fixationResolver->forUsers($userIds, 2026, 7)
            : [];
        $jan2027Fixations = Schema::hasTable('salary_fixation_pay_schedules') && Schema::hasTable('salary_fixations')
            ? $this->fixationResolver->forUsers($userIds, 2027, 1)
            : [];
        $approvedOldBasics = $this->loadApprovedOldBasics($userIds);

        $created = 0;
        $updated = 0;
        $skippedOverridden = 0;
        $warningsCount = 0;

        DB::transaction(function () use (
            $fy,
            $fyStart,
            $fyEnd,
            $roster,
            $typeNamesById,
            $existingLines,
            $novBills,
            $juneBills,
            $setupFallbacks,
            $jul2026Fixations,
            $jan2027Fixations,
            $approvedOldBasics,
            $resetOverrides,
            &$created,
            &$updated,
            &$skippedOverridden,
            &$warningsCount
        ): void {
            foreach ($roster as $emp) {
                $uid = (int) $emp->user_id;
                $existing = $existingLines->get($uid);

                if ($existing && $existing->is_overridden && !$resetOverrides) {
                    $skippedOverridden++;
                    continue;
                }

                $computed = $this->computeEmployeeLine(
                    $emp,
                    $fyStart,
                    $fyEnd,
                    $typeNamesById,
                    $novBills[$uid] ?? null,
                    $juneBills[$uid] ?? null,
                    $setupFallbacks[$uid] ?? null,
                    $jul2026Fixations[$uid] ?? null,
                    $jan2027Fixations[$uid] ?? null,
                    $approvedOldBasics[$uid] ?? null
                );

                $warningsCount += count($computed['warnings_json'] ?? []);

                $attributes = array_merge($computed, [
                    'budget_fiscal_year_id' => $fy->id,
                    'user_id' => $uid,
                    'is_overridden' => false,
                ]);

                if ($existing) {
                    if ($resetOverrides) {
                        $attributes['override_note'] = null;
                        $attributes['allowance_overrides_json'] = null;
                    }
                    $existing->fill($attributes);
                    $existing->save();
                    $updated++;
                } else {
                    BudgetEmployeeLine::create($attributes);
                    $created++;
                }
            }
        });

        return [
            'processed' => count($roster),
            'created' => $created,
            'updated' => $updated,
            'skipped_overridden' => $skippedOverridden,
            'warnings_count' => $warningsCount,
        ];
    }

    /**
     * Compute a single active employee's FY budget line attributes.
     *
     * @param array<int, string> $typeNamesById
     * @param array<string, mixed>|null $setupFallback
     * @param array<string, mixed>|null $jul26Fix
     * @param array<string, mixed>|null $jan27Fix
     * @return array<string, mixed>
     */
    private function computeEmployeeLine(
        object $emp,
        CarbonImmutable $fyStart,
        CarbonImmutable $fyEnd,
        array $typeNamesById,
        ?SalaryGenerate $novBill,
        ?SalaryGenerate $juneBill,
        ?array $setupFallback,
        ?array $jul26Fix,
        ?array $jan27Fix,
        ?float $approvedOldBasic
    ): array {
        $warnings = [];
        $uid = (int) $emp->user_id;

        $normalizedJobStatus = strtolower(str_replace(['-', ' ', '_'], '', (string) ($emp->job_status ?? '')));
        $isHoldIncrement = (bool) ($emp->hold_increment ?? false);
        $isAdHoc = str_contains($normalizedJobStatus, 'adhoc');
        $isStudyLeaveWithPay = in_array($normalizedJobStatus, ['studyleavewithpay', 'leavewithpay'], true);
        $isFrozenBasic = $isHoldIncrement || $isAdHoc || $isStudyLeaveWithPay;

        // 1) Pure CURRENT extraction for 2026-11
        if ($novBill !== null) {
            $novCurrent = $this->extractCurrentAllowanceAmounts(
                $novBill->salaryAllowanceCalcObject,
                $typeNamesById
            );
        } elseif ($setupFallback !== null) {
            $warnings[] = 'Missing 2026-11 salary_generates row; used MonthlySalarySetupService current_amount fallback.';
            $novCurrent = $this->extractCurrentAllowanceAmounts(
                $setupFallback['allowances'] ?? [],
                $typeNamesById
            );
        } else {
            $warnings[] = 'Missing 2026-11 salary_generates row and MonthlySalarySetupService fallback.';
            $novCurrent = $this->extractCurrentAllowanceAmounts([], $typeNamesById);
        }

        $novCurrentBasic = round((float) ($novCurrent['basic'] ?? 0.0), 2);
        $novCurrentSB = round((float) ($novCurrent['special_benefit'] ?? 0.0), 2);

        // 2) Resolve Grade Number (1-20)
        $gradeNumber = $this->resolveGradeNumber(
            $jul26Fix['grade_number'] ?? null,
            $emp->grade_name ?? null,
            $novBill?->grade ?? null
        );

        // 3) 3-slice Basic Pay (Col O)
        $jul26Basic = $jul26Fix !== null ? round((float) $jul26Fix['basic'], 2) : null;
        $jan27Basic = $jan27Fix !== null ? round((float) $jan27Fix['basic'], 2) : null;

        if ($isFrozenBasic) {
            $slice1Months = 12;
            $slice1Rate = $novCurrentBasic;
            $slice2Months = 0;
            $slice2Rate = 0.0;
            $slice3Months = 0;
            $slice3Rate = 0.0;
        } else {
            $slice1Months = 6;
            $slice1Rate = $jul26Basic ?? $novCurrentBasic;
            $slice2Months = 6;
            $slice2Rate = $jan27Basic ?? $slice1Rate;
            $slice3Months = 0;
            $slice3Rate = 0.0;

            if ($jul26Basic === null) {
                $warnings[] = 'Missing approved 2026-07-01 fixation basic; used 2026-11 current basic for Slice 1.';
            }
            if ($jan27Basic === null) {
                $warnings[] = 'Missing approved 2027-01-01 fixation basic; reused Slice 1 rate for Slice 2.';
            }
        }

        $annualBasicTotal = round(
            ($slice1Months * $slice1Rate)
            + ($slice2Months * $slice2Rate)
            + ($slice3Months * $slice3Rate),
            2
        );

        // 4) Special Benefit (Col P)
        $sbMonths = 0;
        $sbRate = 0.0;
        $sbEligible = $isStudyLeaveWithPay || ($isAdHoc && $novCurrentSB > 0.0);

        if ($sbEligible) {
            $sbMonths = 12;
            $expectedPct = ($gradeNumber !== null && $gradeNumber >= 1 && $gradeNumber <= 9)
                ? 0.10
                : (($gradeNumber !== null && $gradeNumber >= 10 && $gradeNumber <= 20) ? 0.15 : null);

            if ($novCurrentSB > 0.0) {
                $sbRate = $novCurrentSB;
                if ($expectedPct !== null && $novCurrentBasic > 0.0) {
                    $statutory = round($novCurrentBasic * $expectedPct, 2);
                    if (abs($novCurrentSB - $statutory) > 0.01) {
                        $warnings[] = sprintf(
                            'Special Benefit mismatch for user %d: Nov current %.2f vs statutory %.2f (%.0f%% of %.2f).',
                            $uid,
                            $novCurrentSB,
                            $statutory,
                            $expectedPct * 100,
                            $novCurrentBasic
                        );
                    }
                }
            } elseif ($isStudyLeaveWithPay && $expectedPct !== null && $novCurrentBasic > 0.0) {
                $sbRate = round($novCurrentBasic * $expectedPct, 2);
                $warnings[] = sprintf(
                    'Missing Nov 2026 Special Benefit for study_leave_with_pay; computed statutory %.0f%% (%.2f).',
                    $expectedPct * 100,
                    $sbRate
                );
            }
        }

        $specialBenefitTotal = round($sbMonths * $sbRate, 2);

        // 5) June 2026 Basic (for Festival Bonus & Bangla New Year Allowance)
        $june2026Basic = 0.0;
        if ($juneBill !== null) {
            $juneCurrent = $this->extractCurrentAllowanceAmounts(
                $juneBill->salaryAllowanceCalcObject,
                $typeNamesById
            );
            $june2026Basic = round((float) ($juneCurrent['basic'] ?? 0.0), 2);
        }

        if ($june2026Basic <= 0.0) {
            if ($approvedOldBasic !== null && $approvedOldBasic > 0.0) {
                $june2026Basic = round($approvedOldBasic, 2);
                $warnings[] = 'Missing 2026-06 salary_generates regular basic; fell back to approved salary_fixations.old_basic.';
            } else {
                $warnings[] = 'Missing both 2026-06 salary_generates regular basic and approved salary_fixations.old_basic.';
            }
        }

        // 6) House Rent & Regular Annualized Allowances (12 × pure current Nov 2026 rate)
        $allowances = [
            'charge_allowance' => round(((float) ($novCurrent['charge_allowance'] ?? 0.0)) * 12, 2),
            'conveyance_allowance' => round(((float) ($novCurrent['conveyance_allowance'] ?? 0.0)) * 12, 2),
            'education_allowance' => round(((float) ($novCurrent['education_allowance'] ?? 0.0)) * 12, 2),
            'hill_allowance' => round(((float) ($novCurrent['hill_allowance'] ?? 0.0)) * 12, 2),
            'house_rent_allowance' => round(((float) ($novCurrent['house_rent_allowance'] ?? 0.0)) * 12, 2),
            'medical_allowance' => round(((float) ($novCurrent['medical_allowance'] ?? 0.0)) * 12, 2),
            'mobile_allowance' => round(((float) ($novCurrent['mobile_allowance'] ?? 0.0)) * 12, 2),
            'telephone_allowance' => round(((float) ($novCurrent['telephone_allowance'] ?? 0.0)) * 12, 2),
            'tiffin_allowance' => round(((float) ($novCurrent['tiffin_allowance'] ?? 0.0)) * 12, 2),
            'washing_allowance' => round(((float) ($novCurrent['washing_allowance'] ?? 0.0)) * 12, 2),
            'intern_allowance' => round(((float) ($novCurrent['intern_allowance'] ?? 0.0)) * 12, 2),
            'festival_bonus' => round($june2026Basic * 2, 2),
            'recreation_allowance' => $this->computeRecreationAllowance(
                $emp->joining_date ?? null,
                $fyStart,
                $fyEnd,
                $slice1Rate,
                $slice2Months,
                $slice2Rate
            ),
            'bangla_new_year_allowance' => round($june2026Basic * 0.20, 2),
            'others_allowance' => round(((float) ($novCurrent['others_allowance'] ?? 0.0)) * 12, 2),
        ];

        $totalAllowances = round(array_sum($allowances), 2);
        $grandTotal = round($annualBasicTotal + $specialBenefitTotal + $totalAllowances, 2);

        return array_merge([
            'present_post_joining_date' => $emp->joining_date ? substr((string) $emp->joining_date, 0, 10) : null,
            'appointment_type' => $emp->job_status ?: null,
            'promotion_count' => 0,
            'upgradation_count' => 0,
            'basic_slice_1_months' => $slice1Months,
            'basic_slice_1_rate' => $slice1Rate,
            'basic_slice_2_months' => $slice2Months,
            'basic_slice_2_rate' => $slice2Rate,
            'basic_slice_3_months' => $slice3Months,
            'basic_slice_3_rate' => $slice3Rate,
            'annual_basic_total' => $annualBasicTotal,
            'special_benefit_months' => $sbMonths,
            'special_benefit_rate' => $sbRate,
            'special_benefit_total' => $specialBenefitTotal,
            'total_allowances' => $totalAllowances,
            'grand_total' => $grandTotal,
            'june_2026_basic' => $june2026Basic,
            'nov_2026_current_basic' => $novCurrentBasic,
            'warnings_json' => $warnings !== [] ? $warnings : null,
        ], $allowances);
    }

    /**
     * Recreation Allowance (শ্রান্তি বিনোদন ভাতা):
     * Eligible if any 3-year cycle anniversary (joining_date + 3n years, n >= 1)
     * falls within [fyStart, fyEnd]. Uses active Basic Pay in that anniversary month:
     * Slice 1 rate for Jul-Dec 2026; Slice 2 rate for Jan-Jun 2027 if Slice 2 > 0, else Slice 1.
     */
    public function computeRecreationAllowance(
        ?string $joiningDate,
        CarbonImmutable $fyStart,
        CarbonImmutable $fyEnd,
        float $slice1Rate,
        int $slice2Months,
        float $slice2Rate
    ): float {
        if ($joiningDate === null || trim($joiningDate) === '') {
            return 0.0;
        }

        try {
            $joined = CarbonImmutable::parse(substr(trim($joiningDate), 0, 10))->startOfDay();
        } catch (\Throwable) {
            return 0.0;
        }

        if ($joined->greaterThanOrEqualTo($fyEnd)) {
            return 0.0;
        }

        $yearsDiff = max(3, (int) $joined->diffInYears($fyEnd) + 3);
        for ($n = 1; ($n * 3) <= $yearsDiff; $n++) {
            $anniversary = $joined->addYearsNoOverflow($n * 3);
            if ($anniversary->betweenIncluded($fyStart, $fyEnd)) {
                $isSecondHalf = $anniversary->year > $fyStart->year
                    || ($anniversary->year === $fyStart->year && $anniversary->month >= 1 && $anniversary->month < $fyStart->month);

                if ($isSecondHalf && $slice2Months > 0 && $slice2Rate > 0.0) {
                    return round($slice2Rate, 2);
                }

                return round($slice1Rate, 2);
            }
        }

        return 0.0;
    }

    /**
     * Deduplicated active employee roster mirroring SalaryEstimationWorkspaceController::directoryQuery().
     * Strictly filtered to users.isActive = 1.
     *
     * @return array<int, object>
     */
    private function loadActiveRoster(): array
    {
        $profiles = DB::table('employee_infos')
            ->select('user_id')
            ->selectRaw('MIN(id) as profile_id, COUNT(*) as profile_count')
            ->groupBy('user_id');

        $query = DB::query()->fromSub($profiles, 'ep')
            ->join('users as u', 'u.id', '=', 'ep.user_id')
            ->where('u.isActive', 1)
            ->leftJoin('employee_infos as ei', 'ei.id', '=', 'ep.profile_id');

        $select = [
            'ep.user_id',
            'ei.employeeCode as employee_code',
            'ei.jobStatus as job_status',
            'ei.holdIncrement as hold_increment',
            'u.name',
        ];

        if (Schema::hasTable('payroll_groups') && Schema::hasTable('grades')) {
            $query->leftJoin('payroll_groups as pg_info', 'pg_info.id', '=', 'ei.payroll_group_id')
                ->leftJoin('grades as gr', 'gr.id', '=', 'pg_info.grade_id');
            $select[] = 'gr.grade_name';
        } else {
            $select[] = DB::raw('NULL as grade_name');
        }

        if (Schema::hasTable('joining_dates')) {
            $query->leftJoin('joining_dates as jd', 'jd.id', '=', 'ei.joining_date_id');
            $select[] = 'jd.joining_date';
        } else {
            $select[] = DB::raw('NULL as joining_date');
        }

        return $query->select($select)
            ->orderBy('ep.user_id')
            ->get()
            ->all();
    }

    /**
     * @param array<int, int> $userIds
     * @return array<int, SalaryGenerate>
     */
    private function loadBillsByUser(array $userIds, int $year, string $month): array
    {
        if (!Schema::hasTable('salary_generates') || $userIds === []) {
            return [];
        }

        $bills = SalaryGenerate::query()
            ->whereIn('user_id', $userIds)
            ->where('salaryGenerationYear', $year)
            ->where('monthId', $month)
            ->orderByDesc('id')
            ->get();

        $byUser = [];
        foreach ($bills as $bill) {
            $uid = (int) $bill->user_id;
            if (!isset($byUser[$uid])) {
                $byUser[$uid] = $bill;
            }
        }

        return $byUser;
    }

    /**
     * @param array<int, int> $userIds
     * @return array<int, float>
     */
    private function loadApprovedOldBasics(array $userIds): array
    {
        if (!Schema::hasTable('salary_fixations') || $userIds === []) {
            return [];
        }

        $rows = SalaryFixation::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'approved')
            ->orderByDesc('id')
            ->get(['user_id', 'old_basic']);

        $out = [];
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if (!isset($out[$uid]) && $row->old_basic !== null) {
                $out[$uid] = (float) $row->old_basic;
            }
        }

        return $out;
    }

    private function resolveGradeNumber(?int $fixationGrade, ?string $profileGradeName, ?string $billGradeName): ?int
    {
        if ($fixationGrade !== null && $fixationGrade >= 1 && $fixationGrade <= 20) {
            return $fixationGrade;
        }

        foreach ([$profileGradeName, $billGradeName] as $raw) {
            if ($raw !== null && preg_match('/\b(\d{1,2})\b/', $raw, $m) === 1) {
                $num = (int) $m[1];
                if ($num >= 1 && $num <= 20) {
                    return $num;
                }
            }
        }

        return null;
    }
}
