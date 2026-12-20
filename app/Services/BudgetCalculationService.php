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
 * FY 2026-27+ Revised Budget calculation engine.
 * Strictly read-only against payroll, fixation, and salary_generates tables.
 * Persists calculated projections ONLY to budget_employee_lines.
 */
final class BudgetCalculationService
{
    public const MONTHLY_ALLOWANCE_COLUMNS = [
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
        'others_allowance',
    ];

    public const NON_MONTHLY_ALLOWANCE_COLUMNS = [
        'festival_bonus',
        'recreation_allowance',
        'bangla_new_year_allowance',
    ];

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

    /**
     * Default policy configuration matching verified FY 2026-27 rules.
     *
     * @return array<string, int|float>
     */
    public static function defaultPolicyConfig(): array
    {
        return [
            'source_payroll_year' => 2026,
            'source_payroll_month' => 11,
            'bonus_base_year' => 2026,
            'bonus_base_month' => 6,
            'boishakhi_percent' => 20,
            'festival_bonus_count' => 2,
            'recreation_cycle_years' => 3,
            'special_benefit_grade_1_9_pct' => 10,
            'special_benefit_grade_10_20_pct' => 15,
        ];
    }

    /**
     * Resolve effective FY policy by merging DB policy_config_json with defaults.
     *
     * @return array<string, int|float>
     */
    public static function resolvePolicy(BudgetFiscalYear $fy): array
    {
        $defaults = self::defaultPolicyConfig();
        $raw = is_array($fy->policy_config_json) ? $fy->policy_config_json : [];

        return [
            'source_payroll_year' => (int) ($raw['source_payroll_year'] ?? $defaults['source_payroll_year']),
            'source_payroll_month' => (int) ($raw['source_payroll_month'] ?? $defaults['source_payroll_month']),
            'bonus_base_year' => (int) ($raw['bonus_base_year'] ?? $defaults['bonus_base_year']),
            'bonus_base_month' => (int) ($raw['bonus_base_month'] ?? $defaults['bonus_base_month']),
            'boishakhi_percent' => (float) ($raw['boishakhi_percent'] ?? $defaults['boishakhi_percent']),
            'festival_bonus_count' => (float) ($raw['festival_bonus_count'] ?? $defaults['festival_bonus_count']),
            'recreation_cycle_years' => max(1, (int) ($raw['recreation_cycle_years'] ?? $defaults['recreation_cycle_years'])),
            'special_benefit_grade_1_9_pct' => (float) ($raw['special_benefit_grade_1_9_pct'] ?? $defaults['special_benefit_grade_1_9_pct']),
            'special_benefit_grade_10_20_pct' => (float) ($raw['special_benefit_grade_10_20_pct'] ?? $defaults['special_benefit_grade_10_20_pct']),
        ];
    }

    /**
     * Build a structured bilingual warning entry.
     *
     * @return array{code: string, en: string, bn: string, severity: string}
     */
    public static function makeWarning(string $code, string $en, string $bn, string $severity = 'warning'): array
    {
        return [
            'code' => $code,
            'en' => $en,
            'bn' => $bn,
            'severity' => $severity,
        ];
    }

    public function __construct(
        private readonly ApprovedFixationResolver $fixationResolver,
        private readonly MonthlySalarySetupService $setupService
    ) {
    }

    /**
     * Extract pure CURRENT (non-arrear) monthly allowance amounts from a
     * salary_generates.salaryAllowanceCalcObject payload.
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
        $policy = self::resolvePolicy($fy);
        $fyStart = CarbonImmutable::parse($fy->start_date)->startOfDay();
        $fyEnd = CarbonImmutable::parse($fy->end_date)->startOfDay();

        $srcYear = (int) $policy['source_payroll_year'];
        $srcMonth = (int) $policy['source_payroll_month'];
        $baseYear = (int) $policy['bonus_base_year'];
        $baseMonth = (int) $policy['bonus_base_month'];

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

        $novBills = $this->loadBillsByUser($userIds, $srcYear, (string) $srcMonth);
        $juneBills = $this->loadBillsByUser($userIds, $baseYear, (string) $baseMonth);

        $missingNovIds = array_values(array_filter(
            $userIds,
            static fn (int $uid): bool => !isset($novBills[$uid])
        ));
        $setupFallbacks = $missingNovIds !== []
            ? $this->setupService->getSummariesForUsers($missingNovIds, $srcYear, $srcMonth)
            : [];

        $jul2026Fixations = Schema::hasTable('salary_fixation_pay_schedules') && Schema::hasTable('salary_fixations')
            ? $this->fixationResolver->forUsers($userIds, $fyStart->year, $fyStart->month)
            : [];
        $jan2027Fixations = Schema::hasTable('salary_fixation_pay_schedules') && Schema::hasTable('salary_fixations')
            ? $this->fixationResolver->forUsers($userIds, $fyStart->year + 1, 1)
            : [];
        $approvedOldBasics = $this->loadApprovedOldBasics($userIds);

        $created = 0;
        $updated = 0;
        $skippedOverridden = 0;
        $warningsCount = 0;

        DB::transaction(function () use (
            $fy,
            $policy,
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
                    $policy,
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
                        $attributes['override_audit_json'] = null;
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
     * Compute a single active employee's FY budget line attributes with pre-populated dynamic slices.
     *
     * @param array<string, int|float> $policy
     * @param array<int, string> $typeNamesById
     * @param array<string, mixed>|null $setupFallback
     * @param array<string, mixed>|null $jul26Fix
     * @param array<string, mixed>|null $jan27Fix
     * @return array<string, mixed>
     */
    private function computeEmployeeLine(
        object $emp,
        array $policy,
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

        $srcPeriod = sprintf('%04d-%02d', $policy['source_payroll_year'], $policy['source_payroll_month']);
        $bonusPeriod = sprintf('%04d-%02d', $policy['bonus_base_year'], $policy['bonus_base_month']);
        $fyStartYear = $fyStart->year;
        $fyEndYear = $fyEnd->year;

        $deptName = trim((string) ($emp->department_name ?? ''));
        if ($deptName !== '' && in_array(strtolower($deptName), ['invalid', 'n/a', 'unknown'], true)) {
            $warnings[] = self::makeWarning(
                'INVALID_DEPARTMENT',
                sprintf('Department is marked "%s". Please verify employee profile.', $deptName),
                sprintf('বিভাগ/দপ্তরের নাম "%s" হিসেবে আছে। অনুগ্রহ করে কর্মচারীর প্রোফাইল যাচাই করুন।', $deptName),
                'warning'
            );
        }

        $normalizedJobStatus = strtolower(str_replace(['-', ' ', '_'], '', (string) ($emp->job_status ?? '')));
        $isHoldIncrement = (bool) ($emp->hold_increment ?? false);
        $isAdHoc = str_contains($normalizedJobStatus, 'adhoc');
        $isStudyLeaveWithPay = in_array($normalizedJobStatus, ['studyleavewithpay', 'leavewithpay'], true);
        $isFrozenBasic = $isHoldIncrement || $isAdHoc || $isStudyLeaveWithPay;

        // 1) Pure CURRENT extraction for source payroll month (default 2026-11)
        if ($novBill !== null) {
            $novCurrent = $this->extractCurrentAllowanceAmounts(
                $novBill->salaryAllowanceCalcObject,
                $typeNamesById
            );
            $sourceLabel = $srcPeriod . ' Current';
        } elseif ($setupFallback !== null) {
            $warnings[] = self::makeWarning(
                'MISSING_NOV_BILL_FALLBACK',
                sprintf('Missing %s salary bill; used MonthlySalarySetupService current_amount fallback.', $srcPeriod),
                sprintf('%s মাসের বেতন বিল পাওয়া যায়নি; MonthlySalarySetupService থেকে বর্তমান পরিমাণ নেওয়া হয়েছে।', $srcPeriod),
                'warning'
            );
            $novCurrent = $this->extractCurrentAllowanceAmounts(
                $setupFallback['allowances'] ?? [],
                $typeNamesById
            );
            $sourceLabel = $srcPeriod . ' Setup Fallback';
        } else {
            $warnings[] = self::makeWarning(
                'MISSING_NOV_BILL_AND_FALLBACK',
                sprintf('Missing %s salary bill and setup fallback; monthly rates defaulted to 0.', $srcPeriod),
                sprintf('%s মাসের বেতন বিল ও সেটআপ ফলব্যাক উভয়ই অনুপস্থিত; মাসিক হার ০ ধরা হয়েছে।', $srcPeriod),
                'error'
            );
            $novCurrent = $this->extractCurrentAllowanceAmounts([], $typeNamesById);
            $sourceLabel = 'Missing ' . $srcPeriod;
        }

        $novCurrentBasic = round((float) ($novCurrent['basic'] ?? 0.0), 2);
        $novCurrentSB = round((float) ($novCurrent['special_benefit'] ?? 0.0), 2);

        // 2) Resolve Grade Number (1-20)
        $gradeNumber = $this->resolveGradeNumber(
            $jul26Fix['grade_number'] ?? null,
            $emp->grade_name ?? null,
            $novBill?->grade ?? null
        );

        // 3) Dynamic Basic Pay Slices (pre-populated with 3 slices by default)
        $jul26Basic = $jul26Fix !== null ? round((float) $jul26Fix['basic'], 2) : null;
        $jan27Basic = $jan27Fix !== null ? round((float) $jan27Fix['basic'], 2) : null;

        if ($isFrozenBasic) {
            $basicSlices = [
                ['label' => "Jul {$fyStartYear}–Jun {$fyEndYear}", 'months' => 12.0, 'rate' => $novCurrentBasic],
                ['label' => 'Custom Slice 2', 'months' => 0.0, 'rate' => 0.0],
                ['label' => 'Custom Slice 3', 'months' => 0.0, 'rate' => 0.0],
            ];
        } else {
            $slice1Rate = $jul26Basic ?? $novCurrentBasic;
            $slice2Rate = $jan27Basic ?? $slice1Rate;

            if ($jul26Basic === null) {
                $warnings[] = self::makeWarning(
                    'MISSING_JUL_FIXATION',
                    sprintf('Missing approved %d-07-01 fixation basic; used %s current basic for Slice 1.', $fyStartYear, $srcPeriod),
                    sprintf('%d-07-01 অনুমোদিত ফিক্সেশন মূল বেতন পাওয়া যায়নি; স্লাইস ১-এ %s-এর বর্তমান মূল বেতন ব্যবহার করা হয়েছে।', $fyStartYear, $srcPeriod),
                    'warning'
                );
            }
            if ($jan27Basic === null) {
                $warnings[] = self::makeWarning(
                    'MISSING_JAN_FIXATION',
                    sprintf('Missing approved %d-01-01 fixation basic; reused Slice 1 rate for Slice 2.', $fyEndYear),
                    sprintf('%d-01-01 অনুমোদিত ফিক্সেশন মূল বেতন পাওয়া যায়নি; স্লাইস ২-এ স্লাইস ১-এর হার পুনর্ব্যবহার করা হয়েছে।', $fyEndYear),
                    'warning'
                );
            }

            $basicSlices = [
                ['label' => "Jul–Dec {$fyStartYear}", 'months' => 6.0, 'rate' => $slice1Rate],
                ['label' => "Jan–Jun {$fyEndYear}", 'months' => 6.0, 'rate' => $slice2Rate],
                ['label' => 'Custom Slice 3', 'months' => 0.0, 'rate' => 0.0],
            ];
        }

        $slice1Months = (float) $basicSlices[0]['months'];
        $slice1Rate = (float) $basicSlices[0]['rate'];
        $slice2Months = (float) $basicSlices[1]['months'];
        $slice2Rate = (float) $basicSlices[1]['rate'];
        $slice3Months = (float) $basicSlices[2]['months'];
        $slice3Rate = (float) $basicSlices[2]['rate'];

        $annualBasicTotal = round(array_reduce(
            $basicSlices,
            static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
            0.0
        ), 2);

        $basicMonthsSum = array_reduce($basicSlices, static fn (float $sum, array $s): float => $sum + (float) $s['months'], 0.0);
        if (abs($basicMonthsSum - 12.0) > 0.001) {
            $warnings[] = self::makeWarning(
                'BASIC_MONTHS_NOT_12',
                sprintf('Basic Pay slice months sum to %s (expected 12).', rtrim(rtrim(number_format($basicMonthsSum, 2, '.', ''), '0'), '.')),
                sprintf('মূল বেতনের স্লাইস মাসের যোগফল %s (প্রত্যাশিত ১২ মাস)।', rtrim(rtrim(number_format($basicMonthsSum, 2, '.', ''), '0'), '.')),
                'warning'
            );
        }

        if ($novCurrentBasic > 0.0 && $annualBasicTotal + 0.01 < round($novCurrentBasic * 12, 2)) {
            $warnings[] = self::makeWarning(
                'UNDER_BUDGET_BASIC',
                sprintf(
                    'Annual Basic (%.2f) is below 12 × %s current basic (%.2f). Check for under-budgeting.',
                    $annualBasicTotal,
                    $srcPeriod,
                    round($novCurrentBasic * 12, 2)
                ),
                sprintf(
                    'বার্ষিক মূল বেতন (%.2f) %s-এর বর্তমান মূল বেতনের ১২ গুণের (%.2f) চেয়ে কম। কম বাজেটিং যাচাই করুন।',
                    $annualBasicTotal,
                    $srcPeriod,
                    round($novCurrentBasic * 12, 2)
                ),
                'error'
            );
        }

        // 4) Dynamic Special Benefit Slices (Col P)
        $sbMonths = 0.0;
        $sbRate = 0.0;
        $sbEligible = $isStudyLeaveWithPay || ($isAdHoc && $novCurrentSB > 0.0);

        $pct1to9 = ((float) $policy['special_benefit_grade_1_9_pct']) / 100.0;
        $pct10to20 = ((float) $policy['special_benefit_grade_10_20_pct']) / 100.0;

        if ($sbEligible) {
            $sbMonths = 12.0;
            $expectedPct = ($gradeNumber !== null && $gradeNumber >= 1 && $gradeNumber <= 9)
                ? $pct1to9
                : (($gradeNumber !== null && $gradeNumber >= 10 && $gradeNumber <= 20) ? $pct10to20 : null);

            if ($novCurrentSB > 0.0) {
                $sbRate = $novCurrentSB;
                if ($expectedPct !== null && $novCurrentBasic > 0.0) {
                    $statutory = round($novCurrentBasic * $expectedPct, 2);
                    if (abs($novCurrentSB - $statutory) > 0.01) {
                        $pctDisplay = (int) round($expectedPct * 100);
                        $warnings[] = self::makeWarning(
                            'SPECIAL_BENEFIT_MISMATCH',
                            sprintf(
                                'Special Benefit mismatch for user %d: %s current %.2f vs statutory %.2f (%d%% of %.2f).',
                                $uid,
                                $srcPeriod,
                                $novCurrentSB,
                                $statutory,
                                $pctDisplay,
                                $novCurrentBasic
                            ),
                            sprintf(
                                'বিশেষ সুবিধার অমিল: %s-এর বর্তমান %.2f বনাম বিধি অনুযায়ী %.2f (মূল বেতন %.2f-এর %d%%)।',
                                $srcPeriod,
                                $novCurrentSB,
                                $statutory,
                                $novCurrentBasic,
                                $pctDisplay
                            ),
                            'warning'
                        );
                    }
                }
            } elseif ($isStudyLeaveWithPay && $expectedPct !== null && $novCurrentBasic > 0.0) {
                $sbRate = round($novCurrentBasic * $expectedPct, 2);
                $pctDisplay = (int) round($expectedPct * 100);
                $warnings[] = self::makeWarning(
                    'MISSING_SB_STATUTORY_FALLBACK',
                    sprintf(
                        'Missing %s Special Benefit for study_leave_with_pay; computed statutory %d%% (%.2f).',
                        $srcPeriod,
                        $pctDisplay,
                        $sbRate
                    ),
                    sprintf(
                        'শিক্ষা ছুটির (সবেতন) জন্য %s বিশেষ সুবিধা অনুপস্থিত; বিধি অনুযায়ী %d%% (%.2f) ধরা হয়েছে।',
                        $srcPeriod,
                        $pctDisplay,
                        $sbRate
                    ),
                    'warning'
                );
            }
        }

        $specialBenefitSlices = [
            [
                'label' => "Jul {$fyStartYear}–Jun {$fyEndYear}",
                'months' => $sbMonths,
                'rate' => $sbRate,
            ],
        ];
        $specialBenefitTotal = round($sbMonths * $sbRate, 2);

        // 5) Bonus Base Basic (default June 2026)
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
                $warnings[] = self::makeWarning(
                    'MISSING_JUNE_BILL_FALLBACK',
                    sprintf('Missing %s salary bill regular basic; fell back to approved salary_fixations.old_basic.', $bonusPeriod),
                    sprintf('%s মাসের নিয়মিত মূল বেতন পাওয়া যায়নি; অনুমোদিত ফিক্সেশনের old_basic ব্যবহার করা হয়েছে।', $bonusPeriod),
                    'warning'
                );
            } else {
                $warnings[] = self::makeWarning(
                    'MISSING_JUNE_AND_OLD_BASIC',
                    sprintf('Missing both %s regular basic and approved salary_fixations.old_basic; bonuses defaulted to 0.', $bonusPeriod),
                    sprintf('%s মাসের মূল বেতন এবং অনুমোদিত old_basic উভয়ই অনুপস্থিত; বোনাস ০ ধরা হয়েছে।', $bonusPeriod),
                    'error'
                );
            }
        }

        // 6) Pre-populate ALL 15 allowances with transparent structured breakdown
        $festivalCount = (float) $policy['festival_bonus_count'];
        $boishakhiPercent = (float) $policy['boishakhi_percent'];
        $recreationCycleYears = (int) $policy['recreation_cycle_years'];

        $recreationDetails = $this->computeRecreationDetails(
            $emp->joining_date ?? null,
            $fyStart,
            $fyEnd,
            $slice1Rate,
            (int) round($slice2Months),
            $slice2Rate,
            $recreationCycleYears
        );

        $allowanceBreakdowns = [];
        $allowances = [];

        foreach (self::MONTHLY_ALLOWANCE_COLUMNS as $col) {
            $monthlyRate = round((float) ($novCurrent[$col] ?? 0.0), 2);
            $annual = round($monthlyRate * 12, 2);
            $allowances[$col] = $annual;
            $allowanceBreakdowns[$col] = [
                'kind' => 'monthly',
                'slices' => [
                    [
                        'label' => 'Jul–Jun',
                        'months' => 12.0,
                        'rate' => $monthlyRate,
                    ],
                ],
                'source' => $sourceLabel,
            ];
        }

        $festivalAmount = round($june2026Basic * $festivalCount, 2);
        $allowances['festival_bonus'] = $festivalAmount;
        $allowanceBreakdowns['festival_bonus'] = [
            'kind' => 'multiplier',
            'count' => $festivalCount,
            'base' => $june2026Basic,
            'source' => sprintf('June %d Basic × %s', $policy['bonus_base_year'], rtrim(rtrim(number_format($festivalCount, 2, '.', ''), '0'), '.')),
        ];

        $boishakhiAmount = round($june2026Basic * ($boishakhiPercent / 100.0), 2);
        $allowances['bangla_new_year_allowance'] = $boishakhiAmount;
        $allowanceBreakdowns['bangla_new_year_allowance'] = [
            'kind' => 'percentage',
            'percent' => $boishakhiPercent,
            'base' => $june2026Basic,
            'source' => sprintf('June %d Basic × %s%%', $policy['bonus_base_year'], rtrim(rtrim(number_format($boishakhiPercent, 2, '.', ''), '0'), '.')),
        ];

        $allowances['recreation_allowance'] = $recreationDetails['amount'];
        $allowanceBreakdowns['recreation_allowance'] = [
            'kind' => 'recreation',
            'count' => $recreationDetails['count'],
            'base' => $recreationDetails['base'],
            'source' => sprintf('%d-yr anniversary', $recreationCycleYears),
        ];

        $totalAllowances = round(array_sum($allowances), 2);
        $grandTotal = round($annualBasicTotal + $specialBenefitTotal + $totalAllowances, 2);

        return array_merge([
            'present_post_joining_date' => $emp->joining_date ? substr((string) $emp->joining_date, 0, 10) : null,
            'appointment_type' => $emp->job_status ?: null,
            'promotion_count' => 0,
            'upgradation_count' => 0,
            'basic_slice_1_months' => (int) round($slice1Months),
            'basic_slice_1_rate' => $slice1Rate,
            'basic_slice_2_months' => (int) round($slice2Months),
            'basic_slice_2_rate' => $slice2Rate,
            'basic_slice_3_months' => (int) round($slice3Months),
            'basic_slice_3_rate' => $slice3Rate,
            'annual_basic_total' => $annualBasicTotal,
            'basic_slices_json' => $basicSlices,
            'special_benefit_months' => (int) round($sbMonths),
            'special_benefit_rate' => $sbRate,
            'special_benefit_total' => $specialBenefitTotal,
            'special_benefit_slices_json' => $specialBenefitSlices,
            'allowance_overrides_json' => $allowanceBreakdowns,
            'total_allowances' => $totalAllowances,
            'grand_total' => $grandTotal,
            'june_2026_basic' => $june2026Basic,
            'nov_2026_current_basic' => $novCurrentBasic,
            'warnings_json' => $warnings !== [] ? $warnings : null,
        ], $allowances);
    }

    /**
     * Recreation Allowance (শ্রান্তি বিনোদন ভাতা) details.
     *
     * @return array{count: int, base: float, amount: float}
     */
    public function computeRecreationDetails(
        ?string $joiningDate,
        CarbonImmutable $fyStart,
        CarbonImmutable $fyEnd,
        float $slice1Rate,
        int $slice2Months,
        float $slice2Rate,
        int $cycleYears = 3
    ): array {
        if ($joiningDate === null || trim($joiningDate) === '') {
            return ['count' => 0, 'base' => 0.0, 'amount' => 0.0];
        }

        try {
            $joined = CarbonImmutable::parse(substr(trim($joiningDate), 0, 10))->startOfDay();
        } catch (\Throwable) {
            return ['count' => 0, 'base' => 0.0, 'amount' => 0.0];
        }

        if ($joined->greaterThanOrEqualTo($fyEnd)) {
            return ['count' => 0, 'base' => 0.0, 'amount' => 0.0];
        }

        $cycle = max(1, $cycleYears);
        $yearsDiff = max($cycle, (int) $joined->diffInYears($fyEnd) + $cycle);
        for ($n = 1; ($n * $cycle) <= $yearsDiff; $n++) {
            $anniversary = $joined->addYearsNoOverflow($n * $cycle);
            if ($anniversary->betweenIncluded($fyStart, $fyEnd)) {
                $isSecondHalf = $anniversary->year > $fyStart->year
                    || ($anniversary->year === $fyStart->year && $anniversary->month >= 1 && $anniversary->month < $fyStart->month);

                $base = ($isSecondHalf && $slice2Months > 0 && $slice2Rate > 0.0)
                    ? round($slice2Rate, 2)
                    : round($slice1Rate, 2);

                return ['count' => 1, 'base' => $base, 'amount' => $base];
            }
        }

        return ['count' => 0, 'base' => 0.0, 'amount' => 0.0];
    }

    /**
     * Backward-compatible wrapper returning the Recreation Allowance amount.
     */
    public function computeRecreationAllowance(
        ?string $joiningDate,
        CarbonImmutable $fyStart,
        CarbonImmutable $fyEnd,
        float $slice1Rate,
        int $slice2Months,
        float $slice2Rate
    ): float {
        return $this->computeRecreationDetails($joiningDate, $fyStart, $fyEnd, $slice1Rate, $slice2Months, $slice2Rate)['amount'];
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

        if (Schema::hasTable('department_offices')) {
            $query->leftJoin('department_offices as dep', 'dep.id', '=', 'ei.department_office_id');
            $select[] = 'dep.name as department_name';
        } else {
            $select[] = DB::raw('NULL as department_name');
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
