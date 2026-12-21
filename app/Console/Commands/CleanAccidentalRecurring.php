<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * Dry-run-first cleanup command for accidental recurring_default: true flags written
 * during 2026-12-20/21 full-modal saves. Never touches salary_generates or <= 2026-10 history.
 */
final class CleanAccidentalRecurring extends Command
{
    protected $signature = 'payroll:clean-accidental-recurring
        {--apply : Persist changes and write a JSON rollback snapshot (default is dry-run)}
        {--rollback= : Restore employee_infos from a previously written JSON snapshot}
        {--since=2026-12-20 21:00:00 : Inspect employee_infos updated at or after this timestamp}
        {--snapshot= : Optional path for the rollback JSON snapshot file when using --apply}';

    protected $description = 'Remove accidental recurring_default flags lacking a matching 2026-12 rule_override (dry-run by default)';

    /** Employees whose intentional recurring overrides must never be touched. */
    private const PROTECTED_EMPLOYEE_CODES = ['10023', '10040', '20074'];

    /** Intentional allowance/deduction override families that stay intact. */
    private const PROTECTED_COMPONENT_PATTERN = '/\b(charge|tax|mobile|education)\b/i';

    public function handle(): int
    {
        $rollbackPath = (string) ($this->option('rollback') ?? '');
        if ($rollbackPath !== '') {
            return $this->handleRollback($rollbackPath);
        }

        foreach (['employee_infos', 'salary_monthly_component_adjustments', 'payroll_component_types'] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Required table missing: {$table}");
                return self::FAILURE;
            }
        }

        $apply = (bool) $this->option('apply');
        $since = (string) ($this->option('since') ?: '2026-12-20 21:00:00');

        $typeIdByName = [];
        foreach (DB::table('payroll_component_types')->get(['id', 'name']) as $type) {
            $typeIdByName[strtolower(trim((string) $type->name))] = (int) $type->id;
        }

        $overrideMap = [];
        $overrideRows = DB::table('salary_monthly_component_adjustments')
            ->where('year', 2026)
            ->where('month', 12)
            ->where('rule_override', 1)
            ->get(['user_id', 'payroll_component_type_id']);
        foreach ($overrideRows as $row) {
            $overrideMap[(int) $row->user_id][(int) $row->payroll_component_type_id] = true;
        }

        $profiles = DB::table('employee_infos')
            ->where('updated_at', '>=', $since)
            ->orderBy('id')
            ->get(['id', 'user_id', 'employeeCode', 'additionObjects', 'substractionObjects', 'updated_at']);

        $plan = [];
        $snapshotEntries = [];
        $removedFlagsCount = 0;

        foreach ($profiles as $profile) {
            $code = trim((string) ($profile->employeeCode ?? ''));
            if (in_array($code, self::PROTECTED_EMPLOYEE_CODES, true)) {
                continue;
            }

            $userOverrides = $overrideMap[(int) $profile->user_id] ?? [];
            [$newAdds, $removedAdds] = $this->cleanRows($profile->additionObjects, $userOverrides, $typeIdByName);
            [$newDeds, $removedDeds] = $this->cleanRows($profile->substractionObjects, $userOverrides, $typeIdByName);

            $removed = array_merge($removedAdds, $removedDeds);
            if ($removed === []) {
                continue;
            }

            $removedFlagsCount += count($removed);
            $plan[] = [
                'employee_info_id' => (int) $profile->id,
                'user_id' => (int) $profile->user_id,
                'employee_code' => $code,
                'removed' => $removed,
                'new_additions' => $newAdds,
                'new_deductions' => $newDeds,
            ];
            $snapshotEntries[] = [
                'employee_info_id' => (int) $profile->id,
                'user_id' => (int) $profile->user_id,
                'employee_code' => $code,
                'additionObjects' => $profile->additionObjects,
                'substractionObjects' => $profile->substractionObjects,
            ];
        }

        $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info("[{$modeLabel}] Scanned {$profiles->count()} employee_infos updated >= {$since}.");

        if ($plan === []) {
            $this->info('No accidental recurring_default flags found.');
            return self::SUCCESS;
        }

        $tableRows = array_map(
            static fn (array $item): array => [
                $item['employee_code'] !== '' ? $item['employee_code'] : ('user:' . $item['user_id']),
                count($item['removed']),
                implode(', ', $item['removed']),
            ],
            $plan
        );
        $this->table(['Employee Code', 'Removed Flags', 'Components'], $tableRows);

        if (!$apply) {
            $this->warn("Dry-run complete: {$removedFlagsCount} accidental recurring_default flag(s) across " . count($plan) . ' profile(s) would be removed. Re-run with --apply to persist.');
            return self::SUCCESS;
        }

        $snapshotOption = (string) ($this->option('snapshot') ?? '');
        $snapshotPath = $snapshotOption !== ''
            ? $snapshotOption
            : storage_path('app/payroll_snapshots/clean_accidental_recurring_' . date('Ymd_His') . '.json');

        File::ensureDirectoryExists(dirname($snapshotPath));
        $snapshotPayload = [
            'created_at' => now()->toIso8601String(),
            'since' => $since,
            'count' => count($snapshotEntries),
            'entries' => $snapshotEntries,
        ];
        File::put($snapshotPath, json_encode($snapshotPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        DB::transaction(function () use ($plan): void {
            foreach ($plan as $item) {
                DB::table('employee_infos')
                    ->where('id', $item['employee_info_id'])
                    ->update([
                        'additionObjects' => json_encode($item['new_additions'], JSON_UNESCAPED_UNICODE),
                        'substractionObjects' => json_encode($item['new_deductions'], JSON_UNESCAPED_UNICODE),
                    ]);
            }
        });

        $this->info("Applied cleanup: removed {$removedFlagsCount} flag(s) across " . count($plan) . ' profile(s).');
        $this->info("Rollback snapshot saved to: {$snapshotPath}");

        return self::SUCCESS;
    }

    private function handleRollback(string $path): int
    {
        if (!File::exists($path)) {
            $this->error("Snapshot file not found: {$path}");
            return self::FAILURE;
        }

        $decoded = json_decode((string) File::get($path), true);
        if (!is_array($decoded) || !isset($decoded['entries']) || !is_array($decoded['entries'])) {
            $this->error("Invalid snapshot format: {$path}");
            return self::FAILURE;
        }

        $restored = 0;
        DB::transaction(function () use ($decoded, &$restored): void {
            foreach ($decoded['entries'] as $entry) {
                if (!is_array($entry) || !isset($entry['employee_info_id'])) {
                    continue;
                }
                DB::table('employee_infos')
                    ->where('id', (int) $entry['employee_info_id'])
                    ->update([
                        'additionObjects' => $entry['additionObjects'] ?? null,
                        'substractionObjects' => $entry['substractionObjects'] ?? null,
                    ]);
                $restored++;
            }
        });

        $this->info("Rollback complete: restored {$restored} employee_infos profile(s) from {$path}.");
        return self::SUCCESS;
    }

    /**
     * @param array<int, bool> $userOverrides
     * @param array<string, int> $typeIdByName
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
     */
    private function cleanRows(mixed $raw, array $userOverrides, array $typeIdByName): array
    {
        $rows = $this->decodeRows($raw);
        $removed = [];

        foreach ($rows as &$row) {
            if (!is_array($row) || ($row['recurring_default'] ?? false) !== true) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? $row['payroll_component_type']['name'] ?? ''));
            if ($name !== '' && preg_match(self::PROTECTED_COMPONENT_PATTERN, $name) === 1) {
                continue;
            }

            $typeId = (int) ($row['payroll_component_type_id'] ?? $row['payroll_component_type']['id'] ?? 0);
            if ($typeId <= 0 && $name !== '') {
                $typeId = $typeIdByName[strtolower($name)] ?? 0;
            }

            if ($typeId > 0 && !empty($userOverrides[$typeId])) {
                continue;
            }

            unset($row['recurring_default']);
            $removed[] = $name !== '' ? $name : "component#{$typeId}";
        }
        unset($row);

        return [$rows, $removed];
    }

    /** @return array<int, array<string, mixed>> */
    private function decodeRows(mixed $value): array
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

        return array_values(array_filter($value, static fn ($r): bool => is_array($r)));
    }
}
