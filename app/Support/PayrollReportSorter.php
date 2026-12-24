<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Shared protocol ordering for Horizontal Bill and Bank Advice reports.
 *
 * Keeps display order identical across server endpoints, previews, PDF, and Excel:
 *  0. Vice Chancellor (strict match; excludes PA/PS/Acting/Assistant/Deputy/Pro-VC)
 *  1. Treasurer (strict match)
 *  2. All other employees
 *
 * Within each protocol tier:
 *  - Numeric grade ascending (missing/unparseable grades sort last as 999)
 *  - Employee code ascending (natural case-insensitive)
 *  - Name ascending, then user_id/id ascending
 *
 * Pure display-only sorting: never mutates employee grades, pay scales, or financial values.
 */
final class PayrollReportSorter
{
    public const PRIORITY_VICE_CHANCELLOR = 0;

    public const PRIORITY_TREASURER = 1;

    public const PRIORITY_OTHER = 2;

    public const MISSING_GRADE_RANK = 999;

    /**
     * Normalize a designation string for strict protocol matching.
     */
    public static function normalizeDesignation(?string $designation): string
    {
        if ($designation === null) {
            return '';
        }

        $normalized = strtolower(trim($designation));
        $normalized = preg_replace('/[^a-z0-9]+/u', ' ', $normalized) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? '');
    }

    /**
     * Return protocol priority rank for a designation:
     *  - 0: Vice Chancellor (exact/strict match only)
     *  - 1: Treasurer (exact/strict match only)
     *  - 2: All other employees (including PA to VC, PS to VC, Acting, Assistant, Deputy, etc.)
     */
    public static function protocolPriority(?string $designation): int
    {
        $normalized = self::normalizeDesignation($designation);
        if ($normalized === '') {
            return self::PRIORITY_OTHER;
        }

        if (preg_match('/^(?:vice\s+chancellor|v\s+c|vc)$/', $normalized) === 1) {
            return self::PRIORITY_VICE_CHANCELLOR;
        }

        if (preg_match('/^treasurer$/', $normalized) === 1) {
            return self::PRIORITY_TREASURER;
        }

        return self::PRIORITY_OTHER;
    }

    /**
     * Safely extract the numeric grade as a positive integer.
     * Missing or unparseable grades sort last as 999.
     */
    public static function extractGradeNumber(mixed $grade): int
    {
        if (is_int($grade)) {
            return $grade > 0 ? $grade : self::MISSING_GRADE_RANK;
        }

        if (is_float($grade) && is_finite($grade)) {
            $intVal = (int) $grade;

            return $intVal > 0 ? $intVal : self::MISSING_GRADE_RANK;
        }

        $raw = trim((string) ($grade ?? ''));
        if ($raw === '' || preg_match('/\d+/', $raw, $match) !== 1) {
            return self::MISSING_GRADE_RANK;
        }

        $number = (int) $match[0];

        return $number > 0 ? $number : self::MISSING_GRADE_RANK;
    }

    /**
     * Build the deterministic protocol sort key for a report row.
     *
     * @param  array<string, mixed>|object  $row
     * @return array{0: int, 1: int, 2: string, 3: string, 4: int|string}
     */
    public static function sortKey(array|object $row): array
    {
        $designation = (string) (self::extractField($row, ['designation', 'group_name']) ?? '');
        $grade = self::extractField($row, ['grade', 'grade_name', 'grade_number']);
        $employeeCode = trim((string) (self::extractField($row, ['employee_code', 'employeeCode']) ?? ''));
        $name = strtolower(trim((string) (self::extractField($row, ['name']) ?? '')));
        $id = self::extractField($row, ['user_id', 'id']) ?? 0;

        return [
            self::protocolPriority($designation),
            self::extractGradeNumber($grade),
            strtolower($employeeCode),
            $name,
            is_numeric($id) ? (int) $id : (string) $id,
        ];
    }

    /**
     * Compare two report rows using protocol priority, numeric grade, and natural tie-breakers.
     *
     * @param  array<string, mixed>|object  $a
     * @param  array<string, mixed>|object  $b
     */
    public static function compare(array|object $a, array|object $b): int
    {
        $ka = self::sortKey($a);
        $kb = self::sortKey($b);

        return ($ka[0] <=> $kb[0])
            ?: ($ka[1] <=> $kb[1])
            ?: strnatcasecmp($ka[2], $kb[2])
            ?: strcasecmp($ka[3], $kb[3])
            ?: ($ka[4] <=> $kb[4]);
    }

    /**
     * Sort a Collection of report rows and re-index SL numbers starting from 1 when present.
     */
    public static function sort(Collection $rows): Collection
    {
        $sorted = $rows->all();
        usort($sorted, [self::class, 'compare']);

        return collect(self::reindexSerialNumbers($sorted))->values();
    }

    /**
     * Sort a plain array of report rows and re-index SL numbers starting from 1 when present.
     *
     * @param  array<int, array<string, mixed>|object>  $rows
     * @return array<int, array<string, mixed>|object>
     */
    public static function sortArray(array $rows): array
    {
        $sorted = array_values($rows);
        usort($sorted, [self::class, 'compare']);

        return self::reindexSerialNumbers($sorted);
    }

    /**
     * Re-index 'sl' starting from 1 on rows that already carry a serial number field.
     *
     * @param  array<int, array<string, mixed>|object>  $rows
     * @return array<int, array<string, mixed>|object>
     */
    private static function reindexSerialNumbers(array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && array_key_exists('sl', $row)) {
                $rows[$index]['sl'] = $index + 1;
            } elseif (is_object($row) && property_exists($row, 'sl')) {
                $row->sl = $index + 1;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|object  $row
     * @param  list<string>  $keys
     */
    private static function extractField(array|object $row, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (is_array($row) && array_key_exists($key, $row)) {
                return $row[$key];
            }
            if (is_object($row) && isset($row->{$key})) {
                return $row->{$key};
            }
        }

        return null;
    }
}
