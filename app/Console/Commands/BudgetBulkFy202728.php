<?php

namespace App\Console\Commands;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Services\ApprovedFixationResolver;
use App\Services\BudgetCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

class BudgetBulkFy202728 extends Command
{
    protected $signature = 'budget:bulk-fy2027-28
        {--apply : Commit changes inside DB::transaction() and write pre-change JSON snapshot}
        {--rollback= : Restore exact pre-run state from a snapshot JSON file}
        {--exclude= : Comma-separated employee codes to skip}
        {--include-overridden : Include already-overridden rows in Step 2 bulk rules}
        {--allow-decrease : Allow Basic, HRA, and allowances to decrease below existing values (default: false)}
        {--reinit : Re-run Step 1 baseline initialization even if FY 2027-28 lines already exist}';

    protected $description = 'Dry-run-first, FY-isolated initializer and 10-rule bulk updater for FY 2027-28 (2027-07-01 to 2028-06-30) budget lines';

    private const FY_CODE = '2027-28';
    private const FY_START = '2027-07-01';
    private const FY_END = '2028-06-30';
    private const SOURCE_FY_CODE = '2026-27';
    private const GAZETTE_EFFECTIVE_DATE = '2028-01-01';
    private const LECTURER_JOINING_CUTOFF = '2025-01-01';

    /**
     * Statutory HRA percentage by grade (effective Jan 2028 / FY 2027-28).
     *
     * @var array<int, float>
     */
    private const STATUTORY_HRA_PCT_BY_GRADE = [
        1 => 0.30, 2 => 0.30, 3 => 0.30, 4 => 0.30, 5 => 0.30,
        6 => 0.35, 7 => 0.35, 8 => 0.35, 9 => 0.35,
        10 => 0.40, 11 => 0.40, 12 => 0.40, 13 => 0.40, 14 => 0.40, 15 => 0.40,
        16 => 0.50, 17 => 0.50, 18 => 0.50, 19 => 0.50, 20 => 0.50,
    ];

    /**
     * Priority 1-10 FY 2027-28 bulk rules. Evaluated strictly in array order so
     * specific employeeCode rules (1-2) and Lecturer rule (3) are never
     * overwritten by grade-level rules (4-10).
     *
     * @var list<array{
     *     priority: int,
     *     key: string,
     *     label: string,
     *     type: string,
     *     employee_codes?: list<string>,
     *     source_grade?: int,
     *     target_grade: int,
     *     target_basic: float,
     *     target_hra_jul_dec: float,
     *     target_hra_pct: float
     * }>
     */
    private const BULK_RULES = [
        [
            'priority' => 1,
            'key' => 'fy2728_r1_8_officers_to_g4',
            'label' => 'R1: 8 Officers → Grade 4',
            'type' => 'employee_codes',
            'employee_codes' => ['10026', '10027', '10028', '10029', '10030', '10053', '10072', '20002'],
            'target_grade' => 4,
            'target_basic' => 103500.0,
            'target_hra_jul_dec' => 20800.0,
            'target_hra_pct' => 0.30,
        ],
        [
            'priority' => 2,
            'key' => 'fy2728_r2_g7_officers',
            'label' => 'R2: Grade 7 Officers (13 codes)',
            'type' => 'employee_codes',
            'employee_codes' => ['20010', '20039', '20040', '20041', '20042', '20043', '20044', '20045', '20046', '20047', '20048', '20049', '20050'],
            'target_grade' => 7,
            'target_basic' => 86000.0,
            'target_hra_jul_dec' => 13050.0,
            'target_hra_pct' => 0.35,
        ],
        [
            'priority' => 3,
            'key' => 'fy2728_r3_lecturers_pre2025_to_g6',
            'label' => 'R3: Lecturers (<2025-01-01) → Grade 6',
            'type' => 'lecturer_pre2025',
            'target_grade' => 6,
            'target_basic' => 78300.0,
            'target_hra_jul_dec' => 20800.0,
            'target_hra_pct' => 0.35,
        ],
        [
            'priority' => 4,
            'key' => 'fy2728_r4_g10_to_g9',
            'label' => 'R4: Grade 10 → Grade 9',
            'type' => 'grade',
            'source_grade' => 10,
            'target_grade' => 9,
            'target_basic' => 46200.0,
            'target_hra_jul_dec' => 9900.0,
            'target_hra_pct' => 0.35,
        ],
        [
            'priority' => 5,
            'key' => 'fy2728_r5_g11_to_g10',
            'label' => 'R5: Grade 11 → Grade 10',
            'type' => 'grade',
            'source_grade' => 11,
            'target_grade' => 10,
            'target_basic' => 33600.0,
            'target_hra_jul_dec' => 8000.0,
            'target_hra_pct' => 0.40,
        ],
        [
            'priority' => 6,
            'key' => 'fy2728_r6_g13_to_g11',
            'label' => 'R6: Grade 13 → Grade 11',
            'type' => 'grade',
            'source_grade' => 13,
            'target_grade' => 11,
            'target_basic' => 29000.0,
            'target_hra_jul_dec' => 6370.0,
            'target_hra_pct' => 0.40,
        ],
        [
            'priority' => 7,
            'key' => 'fy2728_r7_g16_to_g14',
            'label' => 'R7: Grade 16 → Grade 14',
            'type' => 'grade',
            'source_grade' => 16,
            'target_grade' => 14,
            'target_basic' => 26000.0,
            'target_hra_jul_dec' => 7100.0,
            'target_hra_pct' => 0.40,
        ],
        [
            'priority' => 8,
            'key' => 'fy2728_r8_g18_to_g16',
            'label' => 'R8: Grade 18 → Grade 16',
            'type' => 'grade',
            'source_grade' => 18,
            'target_grade' => 16,
            'target_basic' => 25400.0,
            'target_hra_jul_dec' => 6242.0,
            'target_hra_pct' => 0.50,
        ],
        [
            'priority' => 9,
            'key' => 'fy2728_r9_g19_to_g17',
            'label' => 'R9: Grade 19 → Grade 17',
            'type' => 'grade',
            'source_grade' => 19,
            'target_grade' => 17,
            'target_basic' => 25600.0,
            'target_hra_jul_dec' => 6045.0,
            'target_hra_pct' => 0.50,
        ],
        [
            'priority' => 10,
            'key' => 'fy2728_r10_g20_to_g18',
            'label' => 'R10: Grade 20 → Grade 18',
            'type' => 'grade',
            'source_grade' => 20,
            'target_grade' => 18,
            'target_basic' => 24400.0,
            'target_hra_jul_dec' => 6000.0,
            'target_hra_pct' => 0.50,
        ],
    ];

    /**
     * Columns snapshotted before --apply and restored verbatim on --rollback.
     *
     * @var list<string>
     */
    private const SNAPSHOT_COLUMNS = [
        'present_post_joining_date',
        'basic_slice_1_months',
        'basic_slice_1_rate',
        'basic_slice_2_months',
        'basic_slice_2_rate',
        'basic_slice_3_months',
        'basic_slice_3_rate',
        'annual_basic_total',
        'basic_slices_json',
        'special_benefit_months',
        'special_benefit_rate',
        'special_benefit_total',
        'special_benefit_slices_json',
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
        'allowance_overrides_json',
        'total_allowances',
        'grand_total',
        'is_overridden',
        'override_note',
        'override_audit_json',
    ];

    private const OTHER_ALLOWANCE_COLUMNS = [
        'charge_allowance',
        'conveyance_allowance',
        'education_allowance',
        'hill_allowance',
        'mobile_allowance',
        'telephone_allowance',
        'washing_allowance',
        'intern_allowance',
        'others_allowance',
    ];

    public function handle(): int
    {
        $rollbackPath = trim((string) ($this->option('rollback') ?? ''));
        $apply = (bool) $this->option('apply');

        if ($rollbackPath !== '' && $apply) {
            $this->error('Cannot combine --apply and --rollback in the same invocation.');

            return self::FAILURE;
        }

        if ($rollbackPath !== '') {
            return $this->handleRollback($rollbackPath);
        }

        $includeOverridden = (bool) $this->option('include-overridden');
        $allowDecrease = (bool) $this->option('allow-decrease');
        $reinit = (bool) $this->option('reinit');
        $excludeCodes = $this->parseExcludeCodes((string) ($this->option('exclude') ?? ''));

        $this->info(sprintf(
            '[%s] budget:bulk-fy2027-28 | FY=%s (%s..%s) | reinit=%s | allow-decrease=%s | include-overridden=%s | exclude=%s',
            $apply ? 'APPLY' : 'DRY-RUN',
            self::FY_CODE,
            self::FY_START,
            self::FY_END,
            $reinit ? 'yes' : 'no',
            $allowDecrease ? 'yes' : 'no',
            $includeOverridden ? 'yes' : 'no',
            $excludeCodes !== [] ? implode(',', $excludeCodes) : '(none)'
        ));

        if (!$apply) {
            $this->warn('DRY-RUN MODE: No database writes will be performed. Pass --apply to commit.');
        }

        /** @var BudgetFiscalYear|null $fy2728 */
        $fy2728 = BudgetFiscalYear::query()->where('code', self::FY_CODE)->first();
        /** @var BudgetFiscalYear|null $fy2627 */
        $fy2627 = BudgetFiscalYear::query()->where('code', self::SOURCE_FY_CODE)->first();

        $existingCount = $fy2728
            ? BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->count()
            : 0;

        $needsInit = ($existingCount === 0) || $reinit;
        $timestamp = now()->toIso8601String();

        $roster = $this->loadActiveRoster();
        $userIds = array_map(static fn (object $r): int => (int) $r->user_id, $roster);

        $existing2728ByUser = $fy2728
            ? BudgetEmployeeLine::query()
                ->where('budget_fiscal_year_id', $fy2728->id)
                ->get()
                ->keyBy('user_id')
            : collect();

        $baseline2627ByUser = $fy2627
            ? BudgetEmployeeLine::query()
                ->where('budget_fiscal_year_id', $fy2627->id)
                ->get()
                ->keyBy('user_id')
            : collect();

        $july2027Fixations = $this->loadJuly2027Fixations($userIds);

        // Build working state per active employee (in memory; zero DB writes during dry-run)
        $records = [];
        $initializedCount = 0;

        foreach ($roster as $emp) {
            $uid = (int) $emp->user_id;
            $empCode = trim((string) ($emp->employee_code ?? ''));
            $empName = (string) ($emp->name ?? '');
            $gradeNumber = $this->parseGradeNumber($emp->grade_name ?? null);
            $designation = trim((string) ($emp->designation_name ?? ''));
            $joiningDateRaw = $emp->joining_date ?? null;
            $dobRaw = $emp->date_of_birth ?? null;

            /** @var BudgetEmployeeLine|null $existingLine */
            $existingLine = $existing2728ByUser->get($uid);
            /** @var BudgetEmployeeLine|null $sourceLine */
            $sourceLine = $baseline2627ByUser->get($uid);

            $snapshotBefore = $existingLine ? $this->extractSnapshotColumns($existingLine) : null;
            $originalMetrics = $existingLine
                ? $this->metricsFromArray($existingLine->toArray())
                : $this->emptyMetricTotals();

            $working = $existingLine ? $this->extractSnapshotColumns($existingLine) : $this->blankLineAttributes();
            $working['is_overridden'] = (bool) ($existingLine?->is_overridden ?? false);

            $floorEvents = [];
            $step1Touched = false;
            $step2Touched = false;
            $matchedRuleKey = null;

            // Step 1: Baseline Initialization (when FY 2027-28 lines do not exist yet, or --reinit is passed)
            if ($needsInit) {
                $initResult = $this->buildStep1Baseline(
                    $existingLine,
                    $sourceLine,
                    $july2027Fixations[$uid]['basic'] ?? 0.0,
                    $gradeNumber,
                    $joiningDateRaw,
                    $dobRaw,
                    $allowDecrease,
                    $timestamp
                );
                $working = $initResult['attributes'];
                $floorEvents = array_merge($floorEvents, $initResult['floor_events']);
                $step1Touched = true;
                $initializedCount++;
            }

            $records[$uid] = [
                'user_id' => $uid,
                'employee_code' => $empCode,
                'employee_name' => $empName,
                'grade_number' => $gradeNumber,
                'designation' => $designation,
                'joining_date_raw' => $joiningDateRaw,
                'dob_raw' => $dobRaw,
                'existing_line' => $existingLine,
                'existed_before' => $existingLine !== null,
                'snapshot_before' => $snapshotBefore,
                'before_metrics' => $originalMetrics,
                'working' => $working,
                'floor_events' => $floorEvents,
                'step1_touched' => $step1Touched,
                'step2_touched' => $step2Touched,
                'matched_rule_key' => $matchedRuleKey,
            ];
        }

        // Step 2: Apply 10 targeted FY 2027-28 bulk rules in strict priority order (1 -> 10)
        $ruleCounts = [];
        foreach (self::BULK_RULES as $rule) {
            $ruleCounts[$rule['key']] = [
                'label' => $rule['label'],
                'matched' => 0,
                'excluded' => 0,
                'skipped_overridden' => 0,
                'included_overridden' => 0,
                'updated' => 0,
            ];
        }

        $skippedOverriddenList = [];
        $includedOverriddenList = [];
        $invalidDateLecturers = [];
        $floorProtectedList = [];
        $affectedRecords = [];

        foreach ($records as $uid => &$rec) {
            $empCode = $rec['employee_code'];
            $designation = $rec['designation'];

            // Check invalid/NULL joining_date on any Lecturer so none are silently skipped
            $isLecturer = $designation !== '' && stripos($designation, 'lecturer') !== false;
            $parsedJoiningDate = $this->parseDate($rec['joining_date_raw']);
            if ($isLecturer && $parsedJoiningDate === null) {
                $invalidDateLecturers[] = [
                    'code' => $empCode !== '' ? $empCode : ('user#' . $uid),
                    'name' => $rec['employee_name'],
                    'designation' => $designation,
                    'joining_date' => $rec['joining_date_raw'] === null || trim((string) $rec['joining_date_raw']) === ''
                        ? '(NULL)'
                        : (string) $rec['joining_date_raw'],
                ];
            }

            $matchedRule = $this->matchRule($rec, $parsedJoiningDate);
            if ($matchedRule !== null) {
                $rk = $matchedRule['key'];
                $ruleCounts[$rk]['matched']++;

                if ($empCode !== '' && in_array($empCode, $excludeCodes, true)) {
                    $ruleCounts[$rk]['excluded']++;
                } else {
                    $wasOverridden = (bool) ($rec['existing_line']?->is_overridden ?? false);
                    if ($wasOverridden && !$includeOverridden) {
                        $ruleCounts[$rk]['skipped_overridden']++;
                        $skippedOverriddenList[] = [
                            'code' => $empCode !== '' ? $empCode : ('user#' . $uid),
                            'name' => $rec['employee_name'],
                            'rule' => $matchedRule['label'],
                            'grand_total' => (float) ($rec['existing_line']?->grand_total ?? 0.0),
                        ];
                    } else {
                        if ($wasOverridden && $includeOverridden) {
                            $ruleCounts[$rk]['included_overridden']++;
                            $includedOverriddenList[] = [
                                'code' => $empCode !== '' ? $empCode : ('user#' . $uid),
                                'name' => $rec['employee_name'],
                                'rule' => $matchedRule['label'],
                                'grand_total' => (float) ($rec['existing_line']?->grand_total ?? 0.0),
                            ];
                        }

                        $ruleResult = $this->applyBulkRule(
                            $rec['working'],
                            $matchedRule,
                            $allowDecrease,
                            $timestamp
                        );
                        $rec['working'] = $ruleResult['attributes'];
                        $rec['floor_events'] = array_merge($rec['floor_events'], $ruleResult['floor_events']);
                        $rec['step2_touched'] = true;
                        $rec['matched_rule_key'] = $rk;
                        $rec['matched_rule_label'] = $matchedRule['label'];
                        $rec['target_grade'] = $matchedRule['target_grade'];
                        $rec['hra_s1_rate'] = $ruleResult['hra_s1_rate'];
                        $rec['hra_s2_rate'] = $ruleResult['hra_s2_rate'];
                        $rec['effective_basic'] = $ruleResult['effective_basic'];
                        $ruleCounts[$rk]['updated']++;
                    }
                }
            }

            if ($rec['floor_events'] !== []) {
                $floorProtectedList[] = [
                    'code' => $empCode !== '' ? $empCode : ('user#' . $uid),
                    'name' => $rec['employee_name'],
                    'grade' => $rec['grade_number'] !== null ? 'Grade ' . $rec['grade_number'] : 'N/A',
                    'events' => $rec['floor_events'],
                ];
            }

            if ($rec['step1_touched'] || $rec['step2_touched']) {
                $rec['after_metrics'] = $this->metricsFromArray($rec['working']);
                $affectedRecords[] = $rec;
            }
        }
        unset($rec);

        // Totals across affected records
        $beforeTotals = $this->emptyMetricTotals();
        $afterTotals = $this->emptyMetricTotals();
        foreach ($affectedRecords as $rec) {
            foreach ($this->emptyMetricTotals() as $metric => $_) {
                $beforeTotals[$metric] = round($beforeTotals[$metric] + $rec['before_metrics'][$metric], 2);
                $afterTotals[$metric] = round($afterTotals[$metric] + $rec['after_metrics'][$metric], 2);
            }
        }

        // --- CLI Output ---
        $this->newLine();
        $this->line(sprintf(
            '<fg=cyan;options=bold>Step 1 — Baseline Initialization:</> %s (%d employee(s))',
            $needsInit ? 'EXECUTED' : 'SKIPPED (FY 2027-28 lines already exist; pass --reinit to rebuild)',
            $initializedCount
        ));

        // Rule counts table (1-10)
        $this->newLine();
        $this->line('<fg=cyan;options=bold>Step 2 — Rule Matched / Filtered Counts (Priority 1 → 10)</>');
        $countRows = [];
        $totals = ['matched' => 0, 'excluded' => 0, 'skipped_overridden' => 0, 'included_overridden' => 0, 'updated' => 0];
        foreach ($ruleCounts as $c) {
            $countRows[] = [
                $c['label'],
                $c['matched'],
                $c['excluded'],
                $c['skipped_overridden'],
                $c['included_overridden'],
                $c['updated'],
            ];
            foreach ($totals as $k => $_) {
                $totals[$k] += $c[$k];
            }
        }
        $countRows[] = [
            'TOTAL',
            $totals['matched'],
            $totals['excluded'],
            $totals['skipped_overridden'],
            $totals['included_overridden'],
            $totals['updated'],
        ];
        $this->table(
            ['Rule', 'Matched', 'Excluded', 'Skipped (Overridden)', 'Included (Overridden)', $apply ? 'Updated' : 'Would Update'],
            $countRows
        );

        // Missing / invalid joining_date Lecturers warning
        if ($invalidDateLecturers !== []) {
            $this->warn(sprintf(
                'WARNING: Found %d Lecturer(s) with NULL or invalid joining_date (not matched by Rule 3 — please verify manually):',
                count($invalidDateLecturers)
            ));
            $this->table(
                ['Code', 'Name', 'Designation', 'joining_date'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    $r['designation'],
                    $r['joining_date'],
                ], $invalidDateLecturers)
            );
        }

        // Skipped / Included overridden warnings
        if ($skippedOverriddenList !== []) {
            $this->warn(sprintf('Skipped %d already-overridden row(s) (pass --include-overridden to include):', count($skippedOverriddenList)));
            $this->table(
                ['Code', 'Name', 'Rule', 'Current Grand Total (BDT)'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    $r['rule'],
                    number_format($r['grand_total'], 2),
                ], $skippedOverriddenList)
            );
        }

        if ($includedOverriddenList !== []) {
            $this->warn(sprintf('Including %d already-overridden row(s) via --include-overridden:', count($includedOverriddenList)));
            $this->table(
                ['Code', 'Name', 'Rule', 'Pre-Change Grand Total (BDT)'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    $r['rule'],
                    number_format($r['grand_total'], 2),
                ], $includedOverriddenList)
            );
        }

        // Floor Protection Events table
        if ($floorProtectedList !== []) {
            $this->warn(sprintf('Floor Protection Events — max(existing, target) prevented downward reduction on %d row(s):', count($floorProtectedList)));
            $this->table(
                ['Code', 'Name', 'Grade', 'Floor Protection Events'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    $r['grade'],
                    implode('; ', $r['events']),
                ], $floorProtectedList)
            );
        }

        // Financial Impact Summary
        $this->newLine();
        $this->line('<fg=cyan;options=bold>Financial Impact Summary (FY 2027-28 Affected Rows — BDT)</>');
        $metricLabels = [
            'annual_basic_total' => 'Basic (Col O)',
            'house_rent_allowance' => 'HRA (Col U)',
            'medical_allowance' => 'Medical',
            'tiffin_allowance' => 'Tiffin',
            'festival_bonus' => 'Festival Bonus',
            'recreation_allowance' => 'Recreation Allowance',
            'bangla_new_year_allowance' => 'Boishakh (20%)',
            'total_allowances' => 'Total Allowances (Col AF)',
            'grand_total' => 'Grand Total (Col AG)',
        ];
        $metricRows = [];
        foreach ($metricLabels as $key => $label) {
            $before = $beforeTotals[$key];
            $after = $afterTotals[$key];
            $delta = round($after - $before, 2);
            $metricRows[] = [
                $label,
                number_format($before, 2),
                number_format($after, 2),
                ($delta >= 0 ? '+' : '') . number_format($delta, 2),
            ];
        }
        $this->table(['Component', 'Before (BDT)', 'After (BDT)', 'Delta (BDT)'], $metricRows);

        // Sample affected rows
        if ($affectedRecords !== []) {
            $this->newLine();
            $this->line('<fg=cyan;options=bold>Sample Affected Rows</>');
            $sample = array_slice($affectedRecords, 0, 12);
            $this->table(
                ['Code', 'Name', 'Rule', 'Basic (Annual)', 'HRA (Annual)', 'Recr.', 'Before AG', 'After AG', 'Delta'],
                array_map(static function (array $r): array {
                    $delta = round($r['after_metrics']['grand_total'] - $r['before_metrics']['grand_total'], 2);

                    return [
                        $r['employee_code'] !== '' ? $r['employee_code'] : ('user#' . $r['user_id']),
                        mb_strimwidth($r['employee_name'], 0, 22, '...'),
                        $r['matched_rule_label'] ?? ($r['step1_touched'] ? 'Step 1 Baseline' : '-'),
                        number_format($r['after_metrics']['annual_basic_total'], 2),
                        number_format($r['after_metrics']['house_rent_allowance'], 2),
                        number_format($r['after_metrics']['recreation_allowance'], 2),
                        number_format($r['before_metrics']['grand_total'], 2),
                        number_format($r['after_metrics']['grand_total'], 2),
                        ($delta >= 0 ? '+' : '') . number_format($delta, 2),
                    ];
                }, $sample)
            );
        }

        if (!$apply) {
            $this->info(sprintf(
                'Dry-run complete. %d row(s) would be created/updated for FY %s. Zero database writes made.',
                count($affectedRecords),
                self::FY_CODE
            ));

            return self::SUCCESS;
        }

        if ($affectedRecords === [] && $fy2728 !== null) {
            $this->warn('No rows matched for initialization or update. Skipping snapshot and DB transaction.');

            return self::SUCCESS;
        }

        // Write pre-change snapshot before DB::transaction()
        $snapshotPath = $this->writeSnapshot(
            $fy2728,
            $needsInit,
            $reinit,
            $allowDecrease,
            $excludeCodes,
            $includeOverridden,
            $affectedRecords,
            $beforeTotals,
            $afterTotals
        );

        $createdIds = [];
        DB::transaction(function () use (&$fy2728, $affectedRecords, &$createdIds): void {
            if (!$fy2728) {
                $fy2728 = BudgetFiscalYear::query()->firstOrCreate(
                    ['code' => self::FY_CODE],
                    [
                        'start_date' => self::FY_START,
                        'end_date' => self::FY_END,
                        'status' => 'draft',
                    ]
                );
            }

            foreach ($affectedRecords as $rec) {
                /** @var BudgetEmployeeLine|null $line */
                $line = $rec['existing_line'];
                if ($line) {
                    $line->fill($rec['working']);
                    $line->save();
                } else {
                    $attrs = array_merge($rec['working'], [
                        'budget_fiscal_year_id' => $fy2728->id,
                        'user_id' => $rec['user_id'],
                    ]);
                    $newLine = BudgetEmployeeLine::query()->create($attrs);
                    $createdIds[$rec['user_id']] = (int) $newLine->id;
                }
            }
        });

        // Backfill newly created line IDs into snapshot so --rollback can remove them cleanly
        if ($createdIds !== []) {
            $this->updateSnapshotCreatedIds($snapshotPath, $createdIds, (int) $fy2728->id);
        }

        $this->newLine();
        $this->info(sprintf('Applied FY %s bulk initialization/update to %d row(s) inside DB::transaction().', self::FY_CODE, count($affectedRecords)));
        $this->info('Pre-change snapshot saved to: ' . $snapshotPath);
        $this->line('To rollback: php artisan budget:bulk-fy2027-28 --rollback="' . $snapshotPath . '"');

        return self::SUCCESS;
    }

    private function handleRollback(string $rollbackPath): int
    {
        $resolvedPath = $this->resolveSnapshotPath($rollbackPath);
        if ($resolvedPath === null || !File::exists($resolvedPath)) {
            $this->error("Snapshot file not found: {$rollbackPath}");

            return self::FAILURE;
        }

        $decoded = json_decode((string) File::get($resolvedPath), true);
        if (!is_array($decoded) || !isset($decoded['rows']) || !is_array($decoded['rows'])) {
            $this->error("Invalid snapshot JSON format in: {$resolvedPath}");

            return self::FAILURE;
        }

        $snapshotFy = (string) ($decoded['fiscal_year_code'] ?? '');
        if ($snapshotFy !== '' && $snapshotFy !== self::FY_CODE) {
            $this->error("Refusing rollback: snapshot fiscal year '{$snapshotFy}' does not match '" . self::FY_CODE . "'.");

            return self::FAILURE;
        }

        $rows = $decoded['rows'];
        $restoredCount = 0;
        $deletedCount = 0;
        $beforeRollbackTotal = 0.0;
        $afterRollbackTotal = 0.0;

        DB::transaction(function () use ($rows, &$restoredCount, &$deletedCount, &$beforeRollbackTotal, &$afterRollbackTotal): void {
            foreach ($rows as $rowSnapshot) {
                $existedBefore = (bool) ($rowSnapshot['existed_before'] ?? true);
                $lineId = (int) ($rowSnapshot['id'] ?? 0);

                if (!$existedBefore) {
                    if ($lineId > 0) {
                        $line = BudgetEmployeeLine::query()->find($lineId);
                        if ($line) {
                            $beforeRollbackTotal = round($beforeRollbackTotal + (float) $line->grand_total, 2);
                            $line->delete();
                            $deletedCount++;
                        }
                    }
                    continue;
                }

                $original = $rowSnapshot['original'] ?? null;
                if ($lineId <= 0 || !is_array($original)) {
                    continue;
                }

                /** @var BudgetEmployeeLine|null $line */
                $line = BudgetEmployeeLine::query()->find($lineId);
                if (!$line) {
                    continue;
                }

                $beforeRollbackTotal = round($beforeRollbackTotal + (float) $line->grand_total, 2);

                $restoreAttrs = [];
                foreach (self::SNAPSHOT_COLUMNS as $col) {
                    if (array_key_exists($col, $original)) {
                        $restoreAttrs[$col] = $original[$col];
                    }
                }

                $line->fill($restoreAttrs);
                $line->save();

                $afterRollbackTotal = round($afterRollbackTotal + (float) $line->grand_total, 2);
                $restoredCount++;
            }
        });

        $this->info(sprintf(
            'Rollback complete from %s: restored %d row(s), deleted %d newly-created row(s). Grand Total (affected rows): %s → %s (Delta %s).',
            $resolvedPath,
            $restoredCount,
            $deletedCount,
            number_format($beforeRollbackTotal, 2),
            number_format($afterRollbackTotal, 2),
            number_format(round($afterRollbackTotal - $beforeRollbackTotal, 2), 2)
        ));

        return self::SUCCESS;
    }

    /**
     * Step 1 baseline builder for a single employee in FY 2027-28.
     *
     * @return array{attributes: array<string, mixed>, floor_events: list<string>}
     */
    private function buildStep1Baseline(
        ?BudgetEmployeeLine $existingLine,
        ?BudgetEmployeeLine $sourceLine,
        float $july2027Basic,
        ?int $gradeNumber,
        ?string $joiningDateRaw,
        ?string $dobRaw,
        bool $allowDecrease,
        string $timestamp
    ): array {
        $floorEvents = [];

        $fy2627JanJunBasic = $sourceLine ? $this->extractJanJunBasicRate($sourceLine) : 0.0;
        $existingMonthlyBasic = $existingLine ? $this->extractEffectiveMonthlyBasic($existingLine) : 0.0;

        $targetBasic = max($july2027Basic, $fy2627JanJunBasic);
        if (!$allowDecrease && $existingMonthlyBasic > $targetBasic) {
            $floorEvents[] = sprintf(
                'Step1 Basic floor kept %s/mo (prevented drop to %s/mo)',
                number_format($existingMonthlyBasic, 2),
                number_format($targetBasic, 2)
            );
            $effectiveBasic = $existingMonthlyBasic;
        } else {
            $effectiveBasic = $targetBasic;
        }
        $effectiveBasic = round($effectiveBasic, 2);
        $annualBasic = round(12.0 * $effectiveBasic, 2);

        // HRA split-year slices
        $fy2627JanJunHra = $sourceLine ? $this->extractExistingHraRates($sourceLine)['jan_jun'] : 0.0;
        $existingHraRates = $existingLine ? $this->extractExistingHraRates($existingLine) : ['jul_dec' => 0.0, 'jan_jun' => 0.0];
        $existingJulDecHra = $existingHraRates['jul_dec'];
        $existingJanJunHra = $existingHraRates['jan_jun'];

        $hraSlice1 = round(max($fy2627JanJunHra, $existingJulDecHra), 2);
        $statutoryPct = ($gradeNumber !== null && isset(self::STATUTORY_HRA_PCT_BY_GRADE[$gradeNumber]))
            ? self::STATUTORY_HRA_PCT_BY_GRADE[$gradeNumber]
            : 0.35;
        $statutoryHraJanJun = round($july2027Basic * $statutoryPct, 2);
        $hraSlice2 = round(max($hraSlice1, $statutoryHraJanJun), 2);

        if (!$allowDecrease && $existingJanJunHra > $hraSlice2) {
            $floorEvents[] = sprintf(
                'Step1 Jan–Jun HRA floor kept %s/mo (prevented drop to %s/mo)',
                number_format($existingJanJunHra, 2),
                number_format($hraSlice2, 2)
            );
            $hraSlice2 = $existingJanJunHra;
        }
        $annualHra = round((6.0 * $hraSlice1) + (6.0 * $hraSlice2), 2);

        // Medical Allowance (Gazette 2026 from Jan 2028: 3,000/mo, or 4,000/mo if age >= 50 on 2028-01-01)
        $existingMedicalAnnual = round((float) ($existingLine?->medical_allowance ?? $sourceLine?->medical_allowance ?? 0.0), 2);
        $existingMedicalMonthly = round($existingMedicalAnnual / 12.0, 2);
        $ageOnGazetteDate = $this->calculateAgeOn($dobRaw, self::GAZETTE_EFFECTIVE_DATE);
        $gazetteMedicalMonthly = ($ageOnGazetteDate !== null && $ageOnGazetteDate >= 50) ? 4000.0 : 3000.0;
        $computedMedical = round((6.0 * $existingMedicalMonthly) + (6.0 * $gazetteMedicalMonthly), 2);
        if (!$allowDecrease && $existingMedicalAnnual > $computedMedical) {
            $floorEvents[] = sprintf(
                'Step1 Medical floor kept %s/yr (prevented drop to %s/yr)',
                number_format($existingMedicalAnnual, 2),
                number_format($computedMedical, 2)
            );
            $medicalAnnual = $existingMedicalAnnual;
        } else {
            $medicalAnnual = max($existingMedicalAnnual, $computedMedical);
        }

        // Tiffin Allowance (Grades 11-20: max(existing_annual, 6 * existing_monthly + 6 * 500))
        $existingTiffinAnnual = round((float) ($existingLine?->tiffin_allowance ?? $sourceLine?->tiffin_allowance ?? 0.0), 2);
        $existingTiffinMonthly = round($existingTiffinAnnual / 12.0, 2);
        if ($gradeNumber !== null && $gradeNumber >= 11 && $gradeNumber <= 20) {
            $computedTiffin = round((6.0 * $existingTiffinMonthly) + (6.0 * 500.0), 2);
            if (!$allowDecrease && $existingTiffinAnnual > $computedTiffin) {
                $floorEvents[] = sprintf(
                    'Step1 Tiffin floor kept %s/yr (prevented drop to %s/yr)',
                    number_format($existingTiffinAnnual, 2),
                    number_format($computedTiffin, 2)
                );
                $tiffinAnnual = $existingTiffinAnnual;
            } else {
                $tiffinAnnual = max($existingTiffinAnnual, $computedTiffin);
            }
        } else {
            $tiffinAnnual = $existingTiffinAnnual;
        }

        // Other allowances: preserve max(existing, current/source)
        $otherAllowances = [];
        foreach (self::OTHER_ALLOWANCE_COLUMNS as $col) {
            $eVal = round((float) ($existingLine?->{$col} ?? 0.0), 2);
            $sVal = round((float) ($sourceLine?->{$col} ?? 0.0), 2);
            $otherAllowances[$col] = max($eVal, $sVal);
        }

        // Festival Bonus: 2 * monthly_basic
        $targetFestival = round(2.0 * $effectiveBasic, 2);
        $existingFestival = round((float) ($existingLine?->festival_bonus ?? 0.0), 2);
        if (!$allowDecrease && $existingFestival > $targetFestival) {
            $floorEvents[] = sprintf(
                'Step1 Festival floor kept %s (prevented drop to %s)',
                number_format($existingFestival, 2),
                number_format($targetFestival, 2)
            );
            $festivalBonus = $existingFestival;
        } else {
            $festivalBonus = $targetFestival;
        }

        // Bangla New Year (Boishakh): 20% upper-bound
        $targetBoishakh = round($effectiveBasic * 0.20, 2);
        $existingBoishakh = round((float) ($existingLine?->bangla_new_year_allowance ?? 0.0), 2);
        if (!$allowDecrease && $existingBoishakh > $targetBoishakh) {
            $floorEvents[] = sprintf(
                'Step1 Boishakh floor kept %s (prevented drop to %s)',
                number_format($existingBoishakh, 2),
                number_format($targetBoishakh, 2)
            );
            $boishakh = $existingBoishakh;
        } else {
            $boishakh = $targetBoishakh;
        }

        // Recreation Allowance: 3-yr anniversary in FY 2027-28 OR already > 0 in baseline
        $hitsAnniversary = $this->hitsThreeYearAnniversary($joiningDateRaw, self::FY_START, self::FY_END);
        $baselineRecr = max(
            round((float) ($existingLine?->recreation_allowance ?? 0.0), 2),
            round((float) ($sourceLine?->recreation_allowance ?? 0.0), 2)
        );
        $recreationEligible = $hitsAnniversary || ($baselineRecr > 0.0);
        $targetRecr = $recreationEligible ? round(1.0 * $effectiveBasic, 2) : 0.0;
        $existingRecr = round((float) ($existingLine?->recreation_allowance ?? 0.0), 2);
        if (!$allowDecrease && $existingRecr > $targetRecr) {
            $floorEvents[] = sprintf(
                'Step1 Recreation floor kept %s (prevented drop to %s)',
                number_format($existingRecr, 2),
                number_format($targetRecr, 2)
            );
            $recreation = $existingRecr;
        } else {
            $recreation = $targetRecr;
        }

        $specialBenefit = round((float) ($existingLine?->special_benefit_total ?? 0.0), 2);

        $allowanceOverrides = is_array($existingLine?->allowance_overrides_json) ? $existingLine->allowance_overrides_json : [];
        $allowanceOverrides['house_rent_allowance'] = [
            'kind' => 'monthly',
            'slices' => [
                ['label' => 'Jul–Dec 2027', 'months' => 6.0, 'rate' => $hraSlice1],
                ['label' => 'Jan–Jun 2028', 'months' => 6.0, 'rate' => $hraSlice2],
            ],
            'source' => 'fy2027_28_baseline_init',
        ];
        $allowanceOverrides['medical_allowance'] = [
            'kind' => 'monthly',
            'slices' => [
                ['label' => 'Jul–Dec 2027', 'months' => 6.0, 'rate' => $existingMedicalMonthly],
                ['label' => 'Jan–Jun 2028', 'months' => 6.0, 'rate' => $gazetteMedicalMonthly],
            ],
            'source' => 'fy2027_28_baseline_init',
        ];
        if ($gradeNumber !== null && $gradeNumber >= 11 && $gradeNumber <= 20) {
            $allowanceOverrides['tiffin_allowance'] = [
                'kind' => 'monthly',
                'slices' => [
                    ['label' => 'Jul–Dec 2027', 'months' => 6.0, 'rate' => $existingTiffinMonthly],
                    ['label' => 'Jan–Jun 2028', 'months' => 6.0, 'rate' => 500.0],
                ],
                'source' => 'fy2027_28_baseline_init',
            ];
        }
        $allowanceOverrides['festival_bonus'] = [
            'kind' => 'multiplier',
            'count' => 2.0,
            'base' => $effectiveBasic,
            'source' => 'fy2027_28_baseline_init',
        ];
        $allowanceOverrides['bangla_new_year_allowance'] = [
            'kind' => 'percentage',
            'percent' => 20.0,
            'base' => $effectiveBasic,
            'source' => 'fy2027_28_baseline_init',
        ];
        if ($recreationEligible) {
            $allowanceOverrides['recreation_allowance'] = [
                'kind' => 'recreation',
                'count' => 1.0,
                'base' => $effectiveBasic,
                'source' => 'fy2027_28_baseline_init',
            ];
        }

        $attributes = array_merge($this->blankLineAttributes(), $otherAllowances, [
            'present_post_joining_date' => $this->parseDate($joiningDateRaw)?->format('Y-m-d')
                ?? ($existingLine?->present_post_joining_date?->format('Y-m-d')),
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => $effectiveBasic,
            'basic_slice_2_months' => 0,
            'basic_slice_2_rate' => 0.0,
            'basic_slice_3_months' => 0,
            'basic_slice_3_rate' => 0.0,
            'annual_basic_total' => $annualBasic,
            'basic_slices_json' => [
                ['label' => 'Jul 2027–Jun 2028', 'months' => 12.0, 'rate' => $effectiveBasic],
            ],
            'special_benefit_months' => (int) ($existingLine?->special_benefit_months ?? 0),
            'special_benefit_rate' => round((float) ($existingLine?->special_benefit_rate ?? 0.0), 2),
            'special_benefit_total' => $specialBenefit,
            'special_benefit_slices_json' => $existingLine?->special_benefit_slices_json,
            'house_rent_allowance' => $annualHra,
            'medical_allowance' => $medicalAnnual,
            'tiffin_allowance' => $tiffinAnnual,
            'festival_bonus' => $festivalBonus,
            'recreation_allowance' => $recreation,
            'bangla_new_year_allowance' => $boishakh,
            'allowance_overrides_json' => $allowanceOverrides,
            'is_overridden' => (bool) ($existingLine?->is_overridden ?? false),
            'override_note' => $existingLine?->override_note,
            'override_audit_json' => $existingLine?->override_audit_json,
        ]);

        $totals = $this->recomputeTotals($attributes);
        $attributes['total_allowances'] = $totals['total_allowances'];
        $attributes['grand_total'] = $totals['grand_total'];

        $auditEntry = [
            'rule' => 'fy2027_28_baseline_init',
            'command' => 'budget:bulk-fy2027-28',
            'timestamp' => $timestamp,
            'allow_decrease' => $allowDecrease,
            'floor_events' => $floorEvents,
            'after' => $this->metricsFromArray($attributes),
        ];
        $attributes['override_audit_json'] = $this->appendAuditEntry($existingLine?->override_audit_json, $auditEntry);

        return [
            'attributes' => $attributes,
            'floor_events' => $floorEvents,
        ];
    }

    /**
     * Match a single employee record against Rules 1-10 in strict priority order.
     *
     * @param  array<string, mixed>  $rec
     * @return array<string, mixed>|null
     */
    private function matchRule(array $rec, ?CarbonImmutable $parsedJoiningDate): ?array
    {
        $empCode = (string) $rec['employee_code'];
        $designation = (string) $rec['designation'];
        $grade = $rec['grade_number'];

        foreach (self::BULK_RULES as $rule) {
            if ($rule['type'] === 'employee_codes') {
                if ($empCode !== '' && in_array($empCode, $rule['employee_codes'], true)) {
                    return $rule;
                }
                continue;
            }

            if ($rule['type'] === 'lecturer_pre2025') {
                if ($designation !== '' && stripos($designation, 'lecturer') !== false && $parsedJoiningDate !== null) {
                    if ($parsedJoiningDate->format('Y-m-d') < self::LECTURER_JOINING_CUTOFF) {
                        return $rule;
                    }
                }
                continue;
            }

            if ($rule['type'] === 'grade') {
                if ($grade !== null && (int) $grade === (int) $rule['source_grade']) {
                    return $rule;
                }
            }
        }

        return null;
    }

    /**
     * Apply a single Step 2 rule to the working attributes with safety-floor enforcement.
     *
     * @param  array<string, mixed>  $working
     * @param  array<string, mixed>  $rule
     * @return array{attributes: array<string, mixed>, floor_events: list<string>, effective_basic: float, hra_s1_rate: float, hra_s2_rate: float}
     */
    private function applyBulkRule(array $working, array $rule, bool $allowDecrease, string $timestamp): array
    {
        $ruleKey = (string) $rule['key'];
        $targetBasic = (float) $rule['target_basic'];
        $targetHraJulDec = (float) $rule['target_hra_jul_dec'];
        $targetHraPct = (float) $rule['target_hra_pct'];

        $before = $this->metricsFromArray($working);
        $floorEvents = [];

        // 1. Basic (12 * effective_basic)
        $existingBasicMonthly = $this->extractEffectiveMonthlyBasicFromArray($working);
        if (!$allowDecrease && $targetBasic < $existingBasicMonthly) {
            $effectiveBasic = $existingBasicMonthly;
            $floorEvents[] = sprintf(
                '[%s] Basic floor kept %s/mo (prevented drop to %s/mo)',
                $ruleKey,
                number_format($existingBasicMonthly, 2),
                number_format($targetBasic, 2)
            );
        } else {
            $effectiveBasic = $targetBasic;
        }
        $effectiveBasic = round($effectiveBasic, 2);
        $annualBasic = round(12.0 * $effectiveBasic, 2);

        // 2. HRA Slice 1 (Jul-Dec 2027) and Slice 2 (Jan-Jun 2028)
        $existingHra = $this->extractExistingHraRatesFromArray($working);
        $existingS1 = $existingHra['jul_dec'];
        $existingS2 = $existingHra['jan_jun'];

        if (!$allowDecrease && $targetHraJulDec < $existingS1) {
            $hraS1 = $existingS1;
            $floorEvents[] = sprintf(
                '[%s] Jul–Dec HRA floor kept %s/mo (prevented drop to %s/mo)',
                $ruleKey,
                number_format($existingS1, 2),
                number_format($targetHraJulDec, 2)
            );
        } else {
            $hraS1 = $targetHraJulDec;
        }

        $targetHraJanJun = round($effectiveBasic * $targetHraPct, 2);
        if (!$allowDecrease && $targetHraJanJun < $existingS2) {
            $hraS2 = $existingS2;
            $floorEvents[] = sprintf(
                '[%s] Jan–Jun HRA floor kept %s/mo (prevented drop to %s/mo)',
                $ruleKey,
                number_format($existingS2, 2),
                number_format($targetHraJanJun, 2)
            );
        } else {
            $hraS2 = $targetHraJanJun;
        }

        $annualHra = round((6.0 * $hraS1) + (6.0 * $hraS2), 2);

        // 3. Festival Bonus (2 * effective_basic)
        $targetFestival = round(2.0 * $effectiveBasic, 2);
        $existingFestival = round((float) ($working['festival_bonus'] ?? 0.0), 2);
        if (!$allowDecrease && $targetFestival < $existingFestival) {
            $festival = $existingFestival;
            $floorEvents[] = sprintf(
                '[%s] Festival floor kept %s (prevented drop to %s)',
                $ruleKey,
                number_format($existingFestival, 2),
                number_format($targetFestival, 2)
            );
        } else {
            $festival = $targetFestival;
        }

        // 4. Recreation Allowance (1 * effective_basic ONLY if current > 0)
        $currentRecr = round((float) ($working['recreation_allowance'] ?? 0.0), 2);
        if ($currentRecr > 0.0) {
            $targetRecr = round(1.0 * $effectiveBasic, 2);
            if (!$allowDecrease && $targetRecr < $currentRecr) {
                $recreation = $currentRecr;
                $floorEvents[] = sprintf(
                    '[%s] Recreation floor kept %s (prevented drop to %s)',
                    $ruleKey,
                    number_format($currentRecr, 2),
                    number_format($targetRecr, 2)
                );
            } else {
                $recreation = $targetRecr;
            }
        } else {
            $recreation = 0.0;
        }

        // 5. Bangla New Year (20% of effective_basic)
        $targetBoishakh = round($effectiveBasic * 0.20, 2);
        $existingBoishakh = round((float) ($working['bangla_new_year_allowance'] ?? 0.0), 2);
        if (!$allowDecrease && $targetBoishakh < $existingBoishakh) {
            $boishakh = $existingBoishakh;
            $floorEvents[] = sprintf(
                '[%s] Boishakh floor kept %s (prevented drop to %s)',
                $ruleKey,
                number_format($existingBoishakh, 2),
                number_format($targetBoishakh, 2)
            );
        } else {
            $boishakh = $targetBoishakh;
        }

        $overrides = is_array($working['allowance_overrides_json'] ?? null) ? $working['allowance_overrides_json'] : [];
        $overrides['house_rent_allowance'] = [
            'kind' => 'monthly',
            'slices' => [
                ['label' => 'Jul–Dec 2027', 'months' => 6.0, 'rate' => $hraS1],
                ['label' => 'Jan–Jun 2028', 'months' => 6.0, 'rate' => $hraS2],
            ],
            'source' => $ruleKey,
        ];
        $overrides['festival_bonus'] = [
            'kind' => 'multiplier',
            'count' => 2.0,
            'base' => $effectiveBasic,
            'source' => $ruleKey,
        ];
        if ($currentRecr > 0.0) {
            $overrides['recreation_allowance'] = [
                'kind' => 'recreation',
                'count' => 1.0,
                'base' => $effectiveBasic,
                'source' => $ruleKey,
            ];
        }
        $overrides['bangla_new_year_allowance'] = [
            'kind' => 'percentage',
            'percent' => 20.0,
            'base' => $effectiveBasic,
            'source' => $ruleKey,
        ];

        $working['basic_slice_1_months'] = 12;
        $working['basic_slice_1_rate'] = $effectiveBasic;
        $working['basic_slice_2_months'] = 0;
        $working['basic_slice_2_rate'] = 0.0;
        $working['basic_slice_3_months'] = 0;
        $working['basic_slice_3_rate'] = 0.0;
        $working['annual_basic_total'] = $annualBasic;
        $working['basic_slices_json'] = [
            ['label' => 'Jul 2027–Jun 2028', 'months' => 12.0, 'rate' => $effectiveBasic],
        ];
        $working['house_rent_allowance'] = $annualHra;
        $working['festival_bonus'] = $festival;
        $working['recreation_allowance'] = $recreation;
        $working['bangla_new_year_allowance'] = $boishakh;
        $working['allowance_overrides_json'] = $overrides;

        $totals = $this->recomputeTotals($working);
        $working['total_allowances'] = $totals['total_allowances'];
        $working['grand_total'] = $totals['grand_total'];
        $working['is_overridden'] = true;

        $after = $this->metricsFromArray($working);
        $auditEntry = [
            'rule' => $ruleKey,
            'priority' => $rule['priority'],
            'command' => 'budget:bulk-fy2027-28',
            'timestamp' => $timestamp,
            'allow_decrease' => $allowDecrease,
            'floor_events' => $floorEvents,
            'before' => $before,
            'after' => $after,
        ];
        $working['override_audit_json'] = $this->appendAuditEntry($working['override_audit_json'] ?? null, $auditEntry);

        return [
            'attributes' => $working,
            'floor_events' => $floorEvents,
            'effective_basic' => $effectiveBasic,
            'hra_s1_rate' => $hraS1,
            'hra_s2_rate' => $hraS2,
        ];
    }

    /**
     * Load deduplicated active employee roster (users.isActive = 1, MIN(employee_infos.id)).
     *
     * @return list<object>
     */
    private function loadActiveRoster(): array
    {
        if (!Schema::hasTable('employee_infos') || !Schema::hasTable('users')) {
            return [];
        }

        $profiles = DB::table('employee_infos')
            ->select('user_id')
            ->selectRaw('MIN(id) as profile_id')
            ->groupBy('user_id');

        $query = DB::query()->fromSub($profiles, 'ep')
            ->join('users as u', 'u.id', '=', 'ep.user_id')
            ->where('u.isActive', 1)
            ->leftJoin('employee_infos as ei', 'ei.id', '=', 'ep.profile_id');

        $select = [
            'ep.user_id',
            'ei.employeeCode as employee_code',
            'u.name',
        ];

        $hasPg = Schema::hasTable('payroll_groups');
        if ($hasPg) {
            $query->leftJoin('payroll_groups as pg', 'pg.id', '=', 'ei.payroll_group_id');
        }

        if ($hasPg && Schema::hasTable('grades')) {
            $query->leftJoin('grades as gr', 'gr.id', '=', 'pg.grade_id');
            $select[] = 'gr.grade_name';
        } else {
            $select[] = DB::raw('NULL as grade_name');
        }

        if ($hasPg && Schema::hasTable('payroll_group_types')) {
            $query->leftJoin('payroll_group_types as pgt', 'pgt.id', '=', 'pg.payroll_group_type_id');
            $select[] = 'pgt.group_name as designation_name';
        } else {
            $select[] = DB::raw('NULL as designation_name');
        }

        if (Schema::hasTable('joining_dates')) {
            $query->leftJoin('joining_dates as jd', 'jd.id', '=', 'ei.joining_date_id');
            $select[] = 'jd.joining_date';
        } else {
            $select[] = DB::raw('NULL as joining_date');
        }

        if (Schema::hasTable('bids')) {
            $latestBids = DB::table('bids')
                ->selectRaw('user_id, MAX(id) as bid_id')
                ->groupBy('user_id');
            $query->leftJoinSub($latestBids, 'lb', 'lb.user_id', '=', 'u.id')
                ->leftJoin('bids as bid', 'bid.id', '=', 'lb.bid_id');
            $select[] = 'bid.date_of_birth';
        } else {
            $select[] = DB::raw('NULL as date_of_birth');
        }

        return $query->select($select)
            ->orderBy('ei.employeeCode')
            ->orderBy('ep.user_id')
            ->get()
            ->all();
    }

    /**
     * Resolve July 1, 2027 approved fixation basics via ApprovedFixationResolver.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<string, mixed>>
     */
    private function loadJuly2027Fixations(array $userIds): array
    {
        if (
            $userIds === []
            || !Schema::hasTable('salary_fixation_pay_schedules')
            || !Schema::hasTable('salary_fixations')
        ) {
            return [];
        }

        /** @var ApprovedFixationResolver $resolver */
        $resolver = app(ApprovedFixationResolver::class);

        return $resolver->forUsers($userIds, 2027, 7);
    }

    private function extractJanJunBasicRate(BudgetEmployeeLine $line): float
    {
        $slices = $line->basic_slices_json;
        if (is_array($slices) && $slices !== []) {
            $last = end($slices);
            if (is_array($last) && isset($last['rate']) && is_numeric($last['rate'])) {
                return round((float) $last['rate'], 2);
            }
        }

        if ((int) $line->basic_slice_2_months > 0 && (float) $line->basic_slice_2_rate > 0) {
            return round((float) $line->basic_slice_2_rate, 2);
        }

        return round((float) $line->basic_slice_1_rate, 2);
    }

    private function extractEffectiveMonthlyBasic(BudgetEmployeeLine $line): float
    {
        return $this->extractEffectiveMonthlyBasicFromArray($line->toArray());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractEffectiveMonthlyBasicFromArray(array $data): float
    {
        $slices = $data['basic_slices_json'] ?? null;
        if (is_array($slices) && $slices !== []) {
            $last = end($slices);
            if (is_array($last) && isset($last['rate']) && is_numeric($last['rate'])) {
                return round((float) $last['rate'], 2);
            }
        }

        if ((float) ($data['basic_slice_2_months'] ?? 0) > 0 && (float) ($data['basic_slice_2_rate'] ?? 0) > 0) {
            return round((float) $data['basic_slice_2_rate'], 2);
        }

        if ((float) ($data['basic_slice_1_rate'] ?? 0) > 0) {
            return round((float) $data['basic_slice_1_rate'], 2);
        }

        return round(((float) ($data['annual_basic_total'] ?? 0)) / 12.0, 2);
    }

    /**
     * @return array{jul_dec: float, jan_jun: float}
     */
    private function extractExistingHraRates(BudgetEmployeeLine $line): array
    {
        return $this->extractExistingHraRatesFromArray($line->toArray());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{jul_dec: float, jan_jun: float}
     */
    private function extractExistingHraRatesFromArray(array $data): array
    {
        $overrides = $data['allowance_overrides_json'] ?? null;
        if (is_array($overrides) && isset($overrides['house_rent_allowance']) && is_array($overrides['house_rent_allowance'])) {
            $hraMeta = $overrides['house_rent_allowance'];
            if (
                isset($hraMeta['slices'][0])
                && is_array($hraMeta['slices'][0])
                && isset($hraMeta['slices'][0]['rate'])
                && is_numeric($hraMeta['slices'][0]['rate'])
            ) {
                $s1 = round((float) $hraMeta['slices'][0]['rate'], 2);
                $s2 = (
                    isset($hraMeta['slices'][1])
                    && is_array($hraMeta['slices'][1])
                    && isset($hraMeta['slices'][1]['rate'])
                    && is_numeric($hraMeta['slices'][1]['rate'])
                )
                    ? round((float) $hraMeta['slices'][1]['rate'], 2)
                    : $s1;

                return ['jul_dec' => $s1, 'jan_jun' => $s2];
            }
            if (isset($hraMeta['monthly_rate']) && is_numeric($hraMeta['monthly_rate'])) {
                $rate = round((float) $hraMeta['monthly_rate'], 2);

                return ['jul_dec' => $rate, 'jan_jun' => $rate];
            }
        }

        $avg = round(((float) ($data['house_rent_allowance'] ?? 0.0)) / 12.0, 2);

        return ['jul_dec' => $avg, 'jan_jun' => $avg];
    }

    /**
     * Recompute Col AF (sum of all 15 allowances) and Col AG (basic + special benefit + AF).
     *
     * @param  array<string, mixed>  $attrs
     * @return array{total_allowances: float, grand_total: float}
     */
    private function recomputeTotals(array $attrs): array
    {
        $sumAllowances = 0.0;
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $sumAllowances += round((float) ($attrs[$col] ?? 0.0), 2);
        }
        $totalAllowances = round($sumAllowances, 2);
        $grandTotal = round(
            round((float) ($attrs['annual_basic_total'] ?? 0.0), 2)
            + round((float) ($attrs['special_benefit_total'] ?? 0.0), 2)
            + $totalAllowances,
            2
        );

        return [
            'total_allowances' => $totalAllowances,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function blankLineAttributes(): array
    {
        return [
            'present_post_joining_date' => null,
            'basic_slice_1_months' => 0,
            'basic_slice_1_rate' => 0.0,
            'basic_slice_2_months' => 0,
            'basic_slice_2_rate' => 0.0,
            'basic_slice_3_months' => 0,
            'basic_slice_3_rate' => 0.0,
            'annual_basic_total' => 0.0,
            'basic_slices_json' => null,
            'special_benefit_months' => 0,
            'special_benefit_rate' => 0.0,
            'special_benefit_total' => 0.0,
            'special_benefit_slices_json' => null,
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
            'festival_bonus' => 0.0,
            'recreation_allowance' => 0.0,
            'bangla_new_year_allowance' => 0.0,
            'others_allowance' => 0.0,
            'allowance_overrides_json' => null,
            'total_allowances' => 0.0,
            'grand_total' => 0.0,
            'is_overridden' => false,
            'override_note' => null,
            'override_audit_json' => null,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function emptyMetricTotals(): array
    {
        return [
            'annual_basic_total' => 0.0,
            'house_rent_allowance' => 0.0,
            'medical_allowance' => 0.0,
            'tiffin_allowance' => 0.0,
            'festival_bonus' => 0.0,
            'recreation_allowance' => 0.0,
            'bangla_new_year_allowance' => 0.0,
            'total_allowances' => 0.0,
            'grand_total' => 0.0,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, float>
     */
    private function metricsFromArray(array $data): array
    {
        $metrics = $this->emptyMetricTotals();
        foreach (array_keys($metrics) as $k) {
            $metrics[$k] = round((float) ($data[$k] ?? 0.0), 2);
        }

        return $metrics;
    }

    private function parseDate(?string $raw): ?CarbonImmutable
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || $trimmed === '0000-00-00' || str_starts_with($trimmed, '0000-')) {
            return null;
        }

        try {
            $dt = CarbonImmutable::parse($trimmed)->startOfDay();
            if ($dt->year < 1950 || $dt->year > 2100) {
                return null;
            }

            return $dt;
        } catch (Throwable) {
            return null;
        }
    }

    private function calculateAgeOn(?string $dobRaw, string $asOfDate): ?int
    {
        $dob = $this->parseDate($dobRaw);
        if ($dob === null) {
            return null;
        }
        $asOf = CarbonImmutable::parse($asOfDate)->startOfDay();

        return (int) $dob->diffInYears($asOf);
    }

    private function hitsThreeYearAnniversary(?string $joiningDateRaw, string $fyStart, string $fyEnd): bool
    {
        $joined = $this->parseDate($joiningDateRaw);
        if ($joined === null) {
            return false;
        }
        $start = CarbonImmutable::parse($fyStart)->startOfDay();
        $end = CarbonImmutable::parse($fyEnd)->startOfDay();

        for ($years = 3; $years <= 60; $years += 3) {
            $anniversary = $joined->addYears($years);
            if ($anniversary->greaterThan($end)) {
                break;
            }
            if ($anniversary->greaterThanOrEqualTo($start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $existing
     * @param  array<string, mixed>  $entry
     * @return list<array<string, mixed>>
     */
    private function appendAuditEntry(mixed $existing, array $entry): array
    {
        if (!is_array($existing) || $existing === []) {
            return [$entry];
        }

        if (array_is_list($existing)) {
            $existing[] = $entry;

            return $existing;
        }

        return [$existing, $entry];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractSnapshotColumns(BudgetEmployeeLine $line): array
    {
        $data = [];
        foreach (self::SNAPSHOT_COLUMNS as $col) {
            $data[$col] = $line->{$col};
        }

        return $data;
    }

    /**
     * @param  list<string>  $excludeCodes
     * @param  list<array<string, mixed>>  $affectedRecords
     * @param  array<string, float>  $beforeTotals
     * @param  array<string, float>  $afterTotals
     */
    private function writeSnapshot(
        ?BudgetFiscalYear $fy,
        bool $needsInit,
        bool $reinit,
        bool $allowDecrease,
        array $excludeCodes,
        bool $includeOverridden,
        array $affectedRecords,
        array $beforeTotals,
        array $afterTotals
    ): string {
        $dir = storage_path('app/budget-snapshots');
        File::ensureDirectoryExists($dir);

        $filename = sprintf('bulk-fy2027-28-%s.json', now()->format('Ymd_His'));
        $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;

        if (File::exists($fullPath)) {
            $filename = sprintf('bulk-fy2027-28-%s-%s.json', now()->format('Ymd_His'), substr(uniqid('', true), -6));
            $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;
        }

        $payload = [
            'command' => 'budget:bulk-fy2027-28',
            'created_at' => now()->toIso8601String(),
            'fiscal_year_id' => $fy ? (int) $fy->id : null,
            'fiscal_year_code' => self::FY_CODE,
            'options' => [
                'needs_init' => $needsInit,
                'reinit' => $reinit,
                'allow_decrease' => $allowDecrease,
                'exclude' => $excludeCodes,
                'include_overridden' => $includeOverridden,
            ],
            'totals' => [
                'before' => $beforeTotals,
                'after' => $afterTotals,
            ],
            'rows' => array_map(static fn (array $r): array => [
                'id' => $r['existing_line'] ? (int) $r['existing_line']->id : null,
                'user_id' => $r['user_id'],
                'employee_code' => $r['employee_code'],
                'employee_name' => $r['employee_name'],
                'existed_before' => $r['existed_before'],
                'rule' => $r['matched_rule_key'] ?? ($r['step1_touched'] ? 'fy2027_28_baseline_init' : null),
                'original' => $r['snapshot_before'],
            ], $affectedRecords),
        ];

        File::put($fullPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $fullPath;
    }

    /**
     * @param  array<int, int>  $createdIdsByUser
     */
    private function updateSnapshotCreatedIds(string $snapshotPath, array $createdIdsByUser, int $fyId): void
    {
        $decoded = json_decode((string) File::get($snapshotPath), true);
        if (!is_array($decoded) || !isset($decoded['rows']) || !is_array($decoded['rows'])) {
            return;
        }

        $decoded['fiscal_year_id'] = $fyId;
        foreach ($decoded['rows'] as &$row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if (!($row['existed_before'] ?? true) && isset($createdIdsByUser[$uid])) {
                $row['id'] = $createdIdsByUser[$uid];
            }
        }
        unset($row);

        File::put($snapshotPath, json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function resolveSnapshotPath(string $input): ?string
    {
        if (File::exists($input)) {
            return $input;
        }

        $fromBase = base_path($input);
        if (File::exists($fromBase)) {
            return $fromBase;
        }

        $fromSnapshots = storage_path('app/budget-snapshots/' . ltrim($input, '/\\'));
        if (File::exists($fromSnapshots)) {
            return $fromSnapshots;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseExcludeCodes(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $c): bool => $c !== ''
        )));
    }

    private function parseGradeNumber(?string $gradeName): ?int
    {
        if ($gradeName === null || trim($gradeName) === '') {
            return null;
        }

        if (preg_match('/(\d+)/', $gradeName, $m) === 1) {
            $num = (int) $m[1];

            return ($num >= 1 && $num <= 20) ? $num : null;
        }

        return null;
    }
}
