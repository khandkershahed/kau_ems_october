<?php

namespace App\Console\Commands;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Services\BudgetCalculationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class BudgetBulkGradeUpgrade extends Command
{
    protected $signature = 'budget:bulk-grade-upgrade
        {--fiscal-year= : Required fiscal year code (e.g. 2026-27)}
        {--exclude= : Comma-separated employee codes to skip (e.g. 20070,30036,30043,30073,30075)}
        {--grades= : Comma-separated source grades to process (e.g. 18,19; default: all configured grades)}
        {--hra-jul-dec-mode=default : Jul–Dec HRA mode: default|preserve|fixed (default: 8757 for G10, preserve for G11/13/16/18/19/20)}
        {--allow-decrease : Allow HRA to decrease below existing rate (default: false, safety floor enabled)}
        {--include-overridden : Include target Grade 10/11/13/16/18/19/20 rows that already have is_overridden=true}
        {--apply : Commit updates inside DB::transaction() and write pre-change JSON snapshot}
        {--rollback= : Restore exact pre-change row states from a snapshot JSON file}';

    protected $description = 'Dry-run-first, reversible bulk Grade 10→9, 11→10, 13→11, 16→14, 18→16, 19→17, 20→18 budget projection updater for FY 2026-27';

    private const FIXED_JUL_DEC_HRA_RATE = 8757.0;

    /**
     * Grade-specific projection parameters effective Jan 2027 (6 months Jan–Jun).
     *
     * @var array<int, array{rule: string, target_grade: int, jan_jun_basic: float, default_jul_dec_hra: ?float, jan_jun_hra: float}>
     */
    private const GRADE_RULES = [
        10 => [
            'rule' => 'bulk_grade_10_to_9_jan_2027',
            'target_grade' => 9,
            'jan_jun_basic' => 37400.0,
            'default_jul_dec_hra' => 8757.0,
            'jan_jun_hra' => 9900.0,
        ],
        11 => [
            'rule' => 'bulk_grade_11_to_10_jan_2027',
            'target_grade' => 10,
            'jan_jun_basic' => 32000.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 8000.0,
        ],
        13 => [
            'rule' => 'bulk_grade_13_to_11_jan_2027',
            'target_grade' => 11,
            'jan_jun_basic' => 24875.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 6370.0,
        ],
        16 => [
            'rule' => 'bulk_grade_16_to_14_jan_2027',
            'target_grade' => 14,
            'jan_jun_basic' => 24000.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 6500.0,
        ],
        18 => [
            'rule' => 'bulk_grade_18_to_16_jan_2027',
            'target_grade' => 16,
            'jan_jun_basic' => 24475.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 6242.0,
        ],
        19 => [
            'rule' => 'bulk_grade_19_to_17_jan_2027',
            'target_grade' => 17,
            'jan_jun_basic' => 24450.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 6045.0,
        ],
        20 => [
            'rule' => 'bulk_grade_20_to_18_jan_2027',
            'target_grade' => 18,
            'jan_jun_basic' => 23350.0,
            'default_jul_dec_hra' => null,
            'jan_jun_hra' => 6000.0,
        ],
    ];

    /**
     * Columns snapshotted before --apply and restored verbatim on --rollback.
     *
     * @var list<string>
     */
    private const SNAPSHOT_COLUMNS = [
        'basic_slice_1_months',
        'basic_slice_1_rate',
        'basic_slice_2_months',
        'basic_slice_2_rate',
        'basic_slice_3_months',
        'basic_slice_3_rate',
        'annual_basic_total',
        'basic_slices_json',
        'house_rent_allowance',
        'festival_bonus',
        'recreation_allowance',
        'bangla_new_year_allowance',
        'allowance_overrides_json',
        'total_allowances',
        'grand_total',
        'is_overridden',
        'override_note',
        'override_audit_json',
    ];

    private const PRIORITY_SAMPLE_CODES = ['20026', '20033', '30002', '30005', '30007', '30018', '30121'];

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

        $fiscalYearCode = trim((string) ($this->option('fiscal-year') ?? ''));
        if ($fiscalYearCode === '') {
            $this->error('Refusing to run without --fiscal-year (e.g. --fiscal-year=2026-27).');

            return self::FAILURE;
        }

        $hraMode = strtolower(trim((string) ($this->option('hra-jul-dec-mode') ?? 'default')));
        if (!in_array($hraMode, ['default', 'preserve', 'fixed'], true)) {
            $this->error("Invalid --hra-jul-dec-mode='{$hraMode}'. Allowed values: default, preserve, fixed.");

            return self::FAILURE;
        }

        /** @var BudgetFiscalYear|null $fy */
        $fy = BudgetFiscalYear::query()->where('code', $fiscalYearCode)->first();
        if (!$fy) {
            $this->error("Fiscal year '{$fiscalYearCode}' not found in budget_fiscal_years.");

            return self::FAILURE;
        }

        $includeOverridden = (bool) $this->option('include-overridden');
        $allowDecrease = (bool) $this->option('allow-decrease');
        $excludeCodes = $this->parseExcludeCodes((string) ($this->option('exclude') ?? ''));
        $targetGrades = $this->parseTargetGrades((string) ($this->option('grades') ?? ''));
        if ($targetGrades === null) {
            return self::FAILURE;
        }

        $this->info(sprintf(
            '[%s] budget:bulk-grade-upgrade | FY=%s | grades=%s | hra-jul-dec-mode=%s | allow-decrease=%s | include-overridden=%s | exclude=%s',
            $apply ? 'APPLY' : 'DRY-RUN',
            $fy->code,
            implode(',', $targetGrades),
            $hraMode,
            $allowDecrease ? 'yes' : 'no',
            $includeOverridden ? 'yes' : 'no',
            $excludeCodes !== [] ? implode(',', $excludeCodes) : '(none)'
        ));

        if (!$apply) {
            $this->warn('DRY-RUN MODE: No database writes will be performed. Pass --apply to commit.');
        }

        $candidates = $this->loadTargetGradeLines($fy, $targetGrades);

        $counts = [];
        foreach ($targetGrades as $g) {
            $counts[$g] = ['matched' => 0, 'excluded' => 0, 'skipped_overridden' => 0, 'included_overridden' => 0, 'updated' => 0];
        }

        $skippedOverriddenList = [];
        $includedOverriddenList = [];
        $floorProtectedList = [];
        $plans = [];
        $timestamp = now()->toIso8601String();

        $beforeTotals = $this->emptyMetricTotals();
        $afterTotals = $this->emptyMetricTotals();

        foreach ($candidates as $candidate) {
            $grade = (int) $candidate['grade_number'];
            if (!isset(self::GRADE_RULES[$grade]) || !isset($counts[$grade])) {
                continue;
            }

            /** @var BudgetEmployeeLine $line */
            $line = $candidate['line'];
            $empCode = (string) $candidate['employee_code'];
            $empName = (string) $candidate['employee_name'];

            $counts[$grade]['matched']++;

            if ($empCode !== '' && in_array($empCode, $excludeCodes, true)) {
                $counts[$grade]['excluded']++;
                continue;
            }

            $wasOverridden = (bool) $line->is_overridden;
            if ($wasOverridden && !$includeOverridden) {
                $counts[$grade]['skipped_overridden']++;
                $skippedOverriddenList[] = [
                    'code' => $empCode !== '' ? $empCode : ('user#' . $line->user_id),
                    'name' => $empName,
                    'grade' => $grade,
                    'grand_total' => (float) $line->grand_total,
                ];
                continue;
            }

            if ($wasOverridden && $includeOverridden) {
                $counts[$grade]['included_overridden']++;
                $includedOverriddenList[] = [
                    'code' => $empCode !== '' ? $empCode : ('user#' . $line->user_id),
                    'name' => $empName,
                    'grade' => $grade,
                    'grand_total' => (float) $line->grand_total,
                ];
            }

            $plan = $this->buildLineUpdatePlan($line, $grade, $empCode, $empName, $hraMode, $allowDecrease, $timestamp);
            $plans[] = $plan;
            $counts[$grade]['updated']++;

            if ($plan['hra_floor_events'] !== []) {
                $floorProtectedList[] = [
                    'code' => $empCode !== '' ? $empCode : ('user#' . $line->user_id),
                    'name' => $empName,
                    'grade' => $grade,
                    'events' => $plan['hra_floor_events'],
                ];
            }

            foreach ($this->emptyMetricTotals() as $metric => $_) {
                $beforeTotals[$metric] = round($beforeTotals[$metric] + $plan['before'][$metric], 2);
                $afterTotals[$metric] = round($afterTotals[$metric] + $plan['after'][$metric], 2);
            }
        }

        // 1. Counts summary table
        $this->newLine();
        $this->line('<fg=cyan;options=bold>Matched / Filtered Counts</>');
        $countRows = [];
        $totals = ['matched' => 0, 'excluded' => 0, 'skipped_overridden' => 0, 'included_overridden' => 0, 'updated' => 0];
        foreach ($targetGrades as $g) {
            $cfg = self::GRADE_RULES[$g];
            $c = $counts[$g];
            $countRows[] = [
                sprintf('Grade %d (→ %d)', $g, $cfg['target_grade']),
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
            ['Grade Bucket', 'Matched', 'Excluded', 'Skipped (Overridden)', 'Included (Overridden)', $apply ? 'Updated' : 'Would Update'],
            $countRows
        );

        // 2. Always print overridden rows skipped vs included
        if ($skippedOverriddenList !== []) {
            $this->warn(sprintf('Skipped %d already-overridden target grade row(s) (pass --include-overridden to include):', count($skippedOverriddenList)));
            $this->table(
                ['Code', 'Name', 'Grade', 'Current Grand Total (BDT)'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    'Grade ' . $r['grade'],
                    number_format($r['grand_total'], 2),
                ], $skippedOverriddenList)
            );
        }

        if ($includedOverriddenList !== []) {
            $this->warn(sprintf('Including %d already-overridden target grade row(s) via --include-overridden:', count($includedOverriddenList)));
            $this->table(
                ['Code', 'Name', 'Grade', 'Pre-Change Grand Total (BDT)'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    'Grade ' . $r['grade'],
                    number_format($r['grand_total'], 2),
                ], $includedOverriddenList)
            );
        }

        // 2b. Print rows where the max(existing, target) HRA safety floor prevented a decrease
        if ($floorProtectedList !== []) {
            $this->warn(sprintf('HRA safety floor max(existing, target) prevented downward reduction on %d row(s):', count($floorProtectedList)));
            $this->table(
                ['Code', 'Name', 'Grade', 'Floor Protection Details'],
                array_map(static fn (array $r): array => [
                    $r['code'],
                    $r['name'],
                    'Grade ' . $r['grade'],
                    implode('; ', $r['events']),
                ], $floorProtectedList)
            );
        }

        // 3. Before / After / Delta BDT table
        $this->newLine();
        $this->line('<fg=cyan;options=bold>Financial Impact Summary (Affected Rows Only — BDT)</>');
        $metricLabels = [
            'annual_basic_total' => 'Basic (Col O)',
            'house_rent_allowance' => 'HRA (Col U)',
            'festival_bonus' => 'Festival (Col AB)',
            'recreation_allowance' => 'Recreation (Col AC)',
            'bangla_new_year_allowance' => 'Boishakh (Col AD)',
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

        // 4. Sample affected employee rows showing Slice 1 & Slice 2 math
        if ($plans !== []) {
            $this->newLine();
            $this->line('<fg=cyan;options=bold>Sample Affected Employee Rows (Slice 1 & Slice 2 Math)</>');
            $samplePlans = $this->selectSamplePlans($plans, 10);
            $this->table(
                ['Code', 'Name', 'Grade', 'Basic Slice 1 + Slice 2', 'HRA Slice 1 + Slice 2', 'Recr.', 'Before AG', 'After AG', 'Delta'],
                array_map(static function (array $p): array {
                    $delta = round($p['after']['grand_total'] - $p['before']['grand_total'], 2);

                    return [
                        $p['employee_code'] !== '' ? $p['employee_code'] : ('user#' . $p['user_id']),
                        mb_strimwidth($p['employee_name'], 0, 24, '...'),
                        sprintf('%d→%d', $p['grade'], $p['target_grade']),
                        sprintf('6×%s + 6×%s', number_format($p['basic_s1_rate'], 2), number_format($p['basic_s2_rate'], 2)),
                        sprintf('6×%s + 6×%s', number_format($p['hra_s1_rate'], 2), number_format($p['hra_s2_rate'], 2)),
                        number_format($p['after']['recreation_allowance'], 2),
                        number_format($p['before']['grand_total'], 2),
                        number_format($p['after']['grand_total'], 2),
                        ($delta >= 0 ? '+' : '') . number_format($delta, 2),
                    ];
                }, $samplePlans)
            );
        }

        if (!$apply) {
            $this->info(sprintf('Dry-run complete. %d row(s) would be updated. Zero database writes made.', count($plans)));

            return self::SUCCESS;
        }

        if ($plans === []) {
            $this->warn('No rows matched for update. Skipping snapshot and DB transaction.');

            return self::SUCCESS;
        }

        // Write pre-change snapshot before committing
        $snapshotPath = $this->writeSnapshot($fy, $targetGrades, $hraMode, $allowDecrease, $excludeCodes, $includeOverridden, $plans, $beforeTotals, $afterTotals);

        DB::transaction(function () use ($plans): void {
            foreach ($plans as $plan) {
                /** @var BudgetEmployeeLine $line */
                $line = $plan['line'];
                $line->fill($plan['attributes']);
                $line->save();
            }
        });

        $this->newLine();
        $this->info(sprintf('Applied bulk grade upgrade to %d row(s) inside DB::transaction().', count($plans)));
        $this->info('Pre-change snapshot saved to: ' . $snapshotPath);
        $this->line('To rollback: php artisan budget:bulk-grade-upgrade --rollback="' . $snapshotPath . '"');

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

        $requestedFy = trim((string) ($this->option('fiscal-year') ?? ''));
        $snapshotFy = (string) ($decoded['fiscal_year_code'] ?? '');
        if ($requestedFy !== '' && $snapshotFy !== '' && $requestedFy !== $snapshotFy) {
            $this->error("Snapshot fiscal year '{$snapshotFy}' does not match --fiscal-year='{$requestedFy}'.");

            return self::FAILURE;
        }

        $rows = $decoded['rows'];
        $restoredCount = 0;
        $beforeRollbackTotal = 0.0;
        $afterRollbackTotal = 0.0;

        DB::transaction(function () use ($rows, &$restoredCount, &$beforeRollbackTotal, &$afterRollbackTotal): void {
            foreach ($rows as $rowSnapshot) {
                $lineId = (int) ($rowSnapshot['id'] ?? 0);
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
            'Rollback complete from %s: restored %d row(s). Grand Total (affected rows): %s → %s (Delta %s).',
            $resolvedPath,
            $restoredCount,
            number_format($beforeRollbackTotal, 2),
            number_format($afterRollbackTotal, 2),
            number_format(round($afterRollbackTotal - $beforeRollbackTotal, 2), 2)
        ));

        return self::SUCCESS;
    }

    /**
     * Load active employees in the fiscal year whose current grade is in $targetGrades.
     *
     * @param  list<int>  $targetGrades
     * @return list<array{line: BudgetEmployeeLine, grade_number: int, employee_code: string, employee_name: string}>
     */
    private function loadTargetGradeLines(BudgetFiscalYear $fy, array $targetGrades): array
    {
        if (!Schema::hasTable('employee_infos') || !Schema::hasTable('payroll_groups') || !Schema::hasTable('grades')) {
            return [];
        }

        $latestProfiles = DB::table('employee_infos')
            ->selectRaw('user_id, MAX(id) as profile_id')
            ->groupBy('user_id');

        $metaRows = DB::table('budget_employee_lines as bel')
            ->join('users as u', 'u.id', '=', 'bel.user_id')
            ->leftJoinSub($latestProfiles, 'ep', 'ep.user_id', '=', 'bel.user_id')
            ->leftJoin('employee_infos as ei', 'ei.id', '=', 'ep.profile_id')
            ->leftJoin('payroll_groups as pg', 'pg.id', '=', 'ei.payroll_group_id')
            ->leftJoin('grades as gr', 'gr.id', '=', 'pg.grade_id')
            ->where('bel.budget_fiscal_year_id', $fy->id)
            ->where('u.isActive', 1)
            ->orderBy('ei.employeeCode')
            ->orderBy('bel.user_id')
            ->get([
                'bel.id as line_id',
                'u.name as employee_name',
                'ei.employeeCode as employee_code',
                'gr.grade_name',
            ]);

        $matchedMeta = [];
        $lineIds = [];
        foreach ($metaRows as $r) {
            $gradeNumber = $this->parseGradeNumber($r->grade_name ?? null);
            if ($gradeNumber !== null && isset(self::GRADE_RULES[$gradeNumber]) && in_array($gradeNumber, $targetGrades, true)) {
                $id = (int) $r->line_id;
                $lineIds[] = $id;
                $matchedMeta[$id] = [
                    'grade_number' => $gradeNumber,
                    'employee_code' => trim((string) ($r->employee_code ?? '')),
                    'employee_name' => (string) ($r->employee_name ?? ''),
                ];
            }
        }

        if ($lineIds === []) {
            return [];
        }

        $linesById = BudgetEmployeeLine::query()
            ->whereIn('id', $lineIds)
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($lineIds as $id) {
            $line = $linesById->get($id);
            if (!$line) {
                continue;
            }
            $result[] = [
                'line' => $line,
                'grade_number' => $matchedMeta[$id]['grade_number'],
                'employee_code' => $matchedMeta[$id]['employee_code'],
                'employee_name' => $matchedMeta[$id]['employee_name'],
            ];
        }

        return $result;
    }

    /**
     * Build the exact before/after projection plan for a single target grade row.
     *
     * @return array<string, mixed>
     */
    private function buildLineUpdatePlan(
        BudgetEmployeeLine $line,
        int $grade,
        string $empCode,
        string $empName,
        string $hraMode,
        bool $allowDecrease,
        string $timestamp
    ): array {
        $ruleCfg = self::GRADE_RULES[$grade];
        $ruleName = $ruleCfg['rule'];
        $janJunBasic = $ruleCfg['jan_jun_basic'];
        $ruleJanJunHra = $ruleCfg['jan_jun_hra'];

        // 1. Basic Pay: keep Slice 1 (Jul–Dec, 6 months × existing rate), set Slice 2 (Jan–Jun, 6 months × upgraded rate)
        $julDecBasicRate = $this->extractJulDecBasicRate($line);
        $newBasicSlices = [
            ['label' => 'Jul–Dec', 'months' => 6.0, 'rate' => $julDecBasicRate],
            ['label' => 'Jan–Jun', 'months' => 6.0, 'rate' => $janJunBasic],
        ];
        $newAnnualBasic = round((6.0 * $julDecBasicRate) + (6.0 * $janJunBasic), 2);

        // 2. House Rent Allowance with per-grade Jul–Dec rule and max(existing, target) safety floor
        $existingHra = $this->extractExistingHraRates($line);
        $existingJulDecHra = $existingHra['jul_dec'];
        $existingJanJunHra = $existingHra['jan_jun'];

        $targetJulDecHra = match ($hraMode) {
            'fixed' => self::FIXED_JUL_DEC_HRA_RATE,
            'preserve' => $existingJulDecHra,
            default => $ruleCfg['default_jul_dec_hra'] ?? $existingJulDecHra,
        };
        $targetJanJunHra = $ruleJanJunHra;

        $hraFloorEvents = [];
        if (!$allowDecrease && $targetJulDecHra < $existingJulDecHra) {
            $julDecHraRate = $existingJulDecHra;
            $hraFloorEvents[] = sprintf(
                'Jul–Dec HRA floor kept %s (prevented drop to %s)',
                number_format($existingJulDecHra, 2),
                number_format($targetJulDecHra, 2)
            );
        } else {
            $julDecHraRate = $targetJulDecHra;
        }

        if (!$allowDecrease && $targetJanJunHra < $existingJanJunHra) {
            $janJunHraRate = $existingJanJunHra;
            $hraFloorEvents[] = sprintf(
                'Jan–Jun HRA floor kept %s (prevented drop to %s)',
                number_format($existingJanJunHra, 2),
                number_format($targetJanJunHra, 2)
            );
        } else {
            $janJunHraRate = $targetJanJunHra;
        }

        $newHra = round((6.0 * $julDecHraRate) + (6.0 * $janJunHraRate), 2);

        // 3. Festival Bonus: 2 × Jan–Jun basic
        $newFestival = round(2.0 * $janJunBasic, 2);

        // 4. Recreation Allowance: ONLY if current > 0, set 1 × Jan–Jun basic; leave 0 rows at 0
        $currentRecreation = round((float) $line->recreation_allowance, 2);
        $recreationUpdated = $currentRecreation > 0.0;
        $newRecreation = $recreationUpdated ? round(1.0 * $janJunBasic, 2) : 0.0;

        // 5. Bangla New Year (Boishakh) Allowance: 20% of Jan–Jun basic
        $newBoishakh = round($janJunBasic * 0.20, 2);

        // Update allowance_overrides_json
        $overrides = is_array($line->allowance_overrides_json) ? $line->allowance_overrides_json : [];
        $overrides['house_rent_allowance'] = [
            'kind' => 'monthly',
            'slices' => [
                ['label' => 'Jul–Dec', 'months' => 6.0, 'rate' => $julDecHraRate],
                ['label' => 'Jan–Jun', 'months' => 6.0, 'rate' => $janJunHraRate],
            ],
            'source' => $ruleName,
        ];
        $overrides['festival_bonus'] = [
            'kind' => 'multiplier',
            'count' => 2.0,
            'base' => $janJunBasic,
            'source' => $ruleName,
        ];
        if ($recreationUpdated) {
            $overrides['recreation_allowance'] = [
                'kind' => 'recreation',
                'count' => 1.0,
                'base' => $janJunBasic,
                'source' => $ruleName,
            ];
        }
        $overrides['bangla_new_year_allowance'] = [
            'kind' => 'percentage',
            'percent' => 20.0,
            'base' => $janJunBasic,
            'source' => $ruleName,
        ];

        // Recompute Col AF (sum of all 15 allowances) and Col AG (basic + sb + AF)
        $updatedAllowances = [];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $updatedAllowances[$col] = round((float) $line->{$col}, 2);
        }
        $updatedAllowances['house_rent_allowance'] = $newHra;
        $updatedAllowances['festival_bonus'] = $newFestival;
        $updatedAllowances['recreation_allowance'] = $newRecreation;
        $updatedAllowances['bangla_new_year_allowance'] = $newBoishakh;

        $newTotalAllowances = round(array_sum($updatedAllowances), 2);
        $specialBenefit = round((float) $line->special_benefit_total, 2);
        $newGrandTotal = round($newAnnualBasic + $specialBenefit + $newTotalAllowances, 2);

        $before = [
            'annual_basic_total' => round((float) $line->annual_basic_total, 2),
            'house_rent_allowance' => round((float) $line->house_rent_allowance, 2),
            'festival_bonus' => round((float) $line->festival_bonus, 2),
            'recreation_allowance' => $currentRecreation,
            'bangla_new_year_allowance' => round((float) $line->bangla_new_year_allowance, 2),
            'total_allowances' => round((float) $line->total_allowances, 2),
            'grand_total' => round((float) $line->grand_total, 2),
        ];

        $after = [
            'annual_basic_total' => $newAnnualBasic,
            'house_rent_allowance' => $newHra,
            'festival_bonus' => $newFestival,
            'recreation_allowance' => $newRecreation,
            'bangla_new_year_allowance' => $newBoishakh,
            'total_allowances' => $newTotalAllowances,
            'grand_total' => $newGrandTotal,
        ];

        // Append entry to override_audit_json without discarding prior entries
        $auditEntry = [
            'rule' => $ruleName,
            'command' => 'budget:bulk-grade-upgrade',
            'timestamp' => $timestamp,
            'hra_jul_dec_mode' => $hraMode,
            'allow_decrease' => $allowDecrease,
            'hra_floor_events' => $hraFloorEvents,
            'before' => $before,
            'after' => $after,
        ];
        $newAudit = $this->appendAuditEntry($line->override_audit_json, $auditEntry);

        $attributes = [
            'basic_slice_1_months' => 6,
            'basic_slice_1_rate' => $julDecBasicRate,
            'basic_slice_2_months' => 6,
            'basic_slice_2_rate' => $janJunBasic,
            'basic_slice_3_months' => 0,
            'basic_slice_3_rate' => 0.0,
            'annual_basic_total' => $newAnnualBasic,
            'basic_slices_json' => $newBasicSlices,
            'house_rent_allowance' => $newHra,
            'festival_bonus' => $newFestival,
            'recreation_allowance' => $newRecreation,
            'bangla_new_year_allowance' => $newBoishakh,
            'allowance_overrides_json' => $overrides,
            'total_allowances' => $newTotalAllowances,
            'grand_total' => $newGrandTotal,
            'is_overridden' => true,
            'override_audit_json' => $newAudit,
        ];

        return [
            'line' => $line,
            'line_id' => (int) $line->id,
            'user_id' => (int) $line->user_id,
            'employee_code' => $empCode,
            'employee_name' => $empName,
            'grade' => $grade,
            'target_grade' => $ruleCfg['target_grade'],
            'rule' => $ruleName,
            'basic_s1_rate' => $julDecBasicRate,
            'basic_s2_rate' => $janJunBasic,
            'hra_s1_rate' => $julDecHraRate,
            'hra_s2_rate' => $janJunHraRate,
            'hra_floor_events' => $hraFloorEvents,
            'before' => $before,
            'after' => $after,
            'attributes' => $attributes,
            'original_snapshot' => $this->extractSnapshotColumns($line),
        ];
    }

    private function extractJulDecBasicRate(BudgetEmployeeLine $line): float
    {
        $slices = $line->basic_slices_json;
        if (is_array($slices) && isset($slices[0]) && is_array($slices[0]) && isset($slices[0]['rate']) && is_numeric($slices[0]['rate'])) {
            return round((float) $slices[0]['rate'], 2);
        }

        return round((float) $line->basic_slice_1_rate, 2);
    }

    /**
     * Extract existing Jul–Dec and Jan–Jun monthly HRA rates for preservation and safety-floor checks.
     *
     * @return array{jul_dec: float, jan_jun: float}
     */
    private function extractExistingHraRates(BudgetEmployeeLine $line): array
    {
        $overrides = $line->allowance_overrides_json;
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

        $avg = round(((float) $line->house_rent_allowance) / 12.0, 2);

        return ['jul_dec' => $avg, 'jan_jun' => $avg];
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
     * @param  list<int>  $targetGrades
     * @param  list<string>  $excludeCodes
     * @param  list<array<string, mixed>>  $plans
     * @param  array<string, float>  $beforeTotals
     * @param  array<string, float>  $afterTotals
     */
    private function writeSnapshot(
        BudgetFiscalYear $fy,
        array $targetGrades,
        string $hraMode,
        bool $allowDecrease,
        array $excludeCodes,
        bool $includeOverridden,
        array $plans,
        array $beforeTotals,
        array $afterTotals
    ): string {
        $dir = storage_path('app/budget-snapshots');
        File::ensureDirectoryExists($dir);

        $safeFy = preg_replace('/[^A-Za-z0-9_-]/', '_', $fy->code);
        $filename = sprintf('bulk-grade-upgrade-%s-%s.json', $safeFy, now()->format('Ymd_His'));
        $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;

        // Avoid collision if run twice within the same second (e.g. automated tests)
        if (File::exists($fullPath)) {
            $filename = sprintf('bulk-grade-upgrade-%s-%s-%s.json', $safeFy, now()->format('Ymd_His'), substr(uniqid('', true), -6));
            $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;
        }

        $payload = [
            'command' => 'budget:bulk-grade-upgrade',
            'created_at' => now()->toIso8601String(),
            'fiscal_year_id' => (int) $fy->id,
            'fiscal_year_code' => $fy->code,
            'options' => [
                'grades' => $targetGrades,
                'hra_jul_dec_mode' => $hraMode,
                'allow_decrease' => $allowDecrease,
                'exclude' => $excludeCodes,
                'include_overridden' => $includeOverridden,
            ],
            'totals' => [
                'before' => $beforeTotals,
                'after' => $afterTotals,
            ],
            'rows' => array_map(static fn (array $p): array => [
                'id' => $p['line_id'],
                'user_id' => $p['user_id'],
                'employee_code' => $p['employee_code'],
                'employee_name' => $p['employee_name'],
                'grade' => $p['grade'],
                'rule' => $p['rule'],
                'original' => $p['original_snapshot'],
            ], $plans),
        ];

        File::put($fullPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $fullPath;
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

    /**
     * @return list<int>|null
     */
    private function parseTargetGrades(string $raw): ?array
    {
        $configuredGrades = array_keys(self::GRADE_RULES);
        if (trim($raw) === '') {
            return $configuredGrades;
        }

        $tokens = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $t): bool => $t !== ''
        ));

        if ($tokens === []) {
            return $configuredGrades;
        }

        $selected = [];
        foreach ($tokens as $token) {
            if (!ctype_digit($token)) {
                $this->error(sprintf(
                    "Invalid --grades value '%s'. Allowed grades: %s.",
                    $token,
                    implode(', ', $configuredGrades)
                ));

                return null;
            }
            $grade = (int) $token;
            if (!isset(self::GRADE_RULES[$grade])) {
                $this->error(sprintf(
                    "Unsupported grade '%d' in --grades. Allowed grades: %s.",
                    $grade,
                    implode(', ', $configuredGrades)
                ));

                return null;
            }
            $selected[$grade] = true;
        }

        return array_values(array_filter(
            $configuredGrades,
            static fn (int $g): bool => isset($selected[$g])
        ));
    }

    private function parseGradeNumber(?string $gradeName): ?int
    {
        if ($gradeName === null || trim($gradeName) === '') {
            return null;
        }

        if (preg_match('/(\d+)/', $gradeName, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * @return array<string, float>
     */
    private function emptyMetricTotals(): array
    {
        return [
            'annual_basic_total' => 0.0,
            'house_rent_allowance' => 0.0,
            'festival_bonus' => 0.0,
            'recreation_allowance' => 0.0,
            'bangla_new_year_allowance' => 0.0,
            'total_allowances' => 0.0,
            'grand_total' => 0.0,
        ];
    }

    /**
     * Prioritize requested sample employee codes (20026, 20033, 30002), then fill up to $limit
     * with a mix of Grade 10 and Grade 11 rows.
     *
     * @param  list<array<string, mixed>>  $plans
     * @return list<array<string, mixed>>
     */
    private function selectSamplePlans(array $plans, int $limit): array
    {
        $selected = [];
        $seen = [];

        foreach (self::PRIORITY_SAMPLE_CODES as $code) {
            foreach ($plans as $p) {
                if ($p['employee_code'] === $code && !isset($seen[$p['line_id']])) {
                    $selected[] = $p;
                    $seen[$p['line_id']] = true;
                }
            }
        }

        // Ensure all target grades appear in the sample if available
        foreach (array_keys(self::GRADE_RULES) as $g) {
            $addedForGrade = 0;
            foreach ($plans as $p) {
                if (count($selected) >= $limit) {
                    break;
                }
                if ($p['grade'] === $g && !isset($seen[$p['line_id']]) && $addedForGrade < 2) {
                    $selected[] = $p;
                    $seen[$p['line_id']] = true;
                    $addedForGrade++;
                }
            }
        }

        foreach ($plans as $p) {
            if (count($selected) >= $limit) {
                break;
            }
            if (!isset($seen[$p['line_id']])) {
                $selected[] = $p;
                $seen[$p['line_id']] = true;
            }
        }

        return $selected;
    }
}
