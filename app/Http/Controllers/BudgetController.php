<?php

namespace App\Http\Controllers;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Models\BudgetVacantPost;
use App\Services\BudgetCalculationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

final class BudgetController extends Controller
{
    public const CATEGORY_BUCKETS = [
        'Teacher' => ['Professor', 'Associate Professor', 'Assistant Professor', 'Lecturer'],
        'Officer' => ['Grade 1-9', 'Grade 10'],
        'Class 3' => ['Grade 11-16'],
        'Class 4' => ['Grade 17-20'],
    ];

    public function index(Request $request): Response
    {
        $code = trim((string) ($request->query('fiscal_year') ?? $request->query('fy') ?? '2026-27'));
        $fy = $this->resolveFiscalYear($code);

        $lines = $this->loadEnrichedLines($fy);
        $topTableSummary = $this->buildTopTableSummary($lines);

        $vacantPosts = BudgetVacantPost::query()
            ->where('budget_fiscal_year_id', $fy->id)
            ->orderBy('category')
            ->orderBy('grade_number')
            ->orderBy('id')
            ->get()
            ->map(static fn (BudgetVacantPost $post): array => [
                'id' => $post->id,
                'budget_fiscal_year_id' => $post->budget_fiscal_year_id,
                'category' => $post->category,
                'sub_category' => $post->sub_category,
                'designation' => $post->designation,
                'grade_number' => (int) $post->grade_number,
                'memo_no' => $post->memo_no,
                'ad_date_source' => $post->ad_date_source,
                'expected_joining_date' => $post->expected_joining_date?->format('Y-m-d'),
                'pay_scale_label' => $post->pay_scale_label,
                'starting_basic' => (float) $post->starting_basic,
                'post_count' => (int) $post->post_count,
                'annual_basic_total' => (float) $post->annual_basic_total,
                'special_benefit_total' => (float) $post->special_benefit_total,
                'allowance_totals_json' => $post->allowance_totals_json ?? [],
                'grand_total' => (float) $post->grand_total,
            ])
            ->values()
            ->all();

        $warningCount = 0;
        $annualBasic = 0.0;
        $specialBenefit = 0.0;
        $totalAllowances = 0.0;
        $grandTotal = 0.0;

        foreach ($lines as $line) {
            if (!empty($line['warnings_json'])) {
                $warningCount++;
            }
            $annualBasic += (float) $line['annual_basic_total'];
            $specialBenefit += (float) $line['special_benefit_total'];
            $totalAllowances += (float) $line['total_allowances'];
            $grandTotal += (float) $line['grand_total'];
        }

        $fiscalYears = BudgetFiscalYear::query()
            ->orderByDesc('code')
            ->get(['id', 'code', 'start_date', 'end_date', 'status', 'notes', 'policy_config_json'])
            ->map(static fn (BudgetFiscalYear $item): array => [
                'id' => $item->id,
                'code' => $item->code,
                'start_date' => $item->start_date?->format('Y-m-d'),
                'end_date' => $item->end_date?->format('Y-m-d'),
                'status' => $item->status,
                'notes' => $item->notes,
                'policy_config_json' => BudgetCalculationService::resolvePolicy($item),
            ])
            ->values()
            ->all();

        return Inertia::render('Budget/Index', [
            'fiscalYear' => [
                'id' => $fy->id,
                'code' => $fy->code,
                'start_date' => $fy->start_date?->format('Y-m-d'),
                'end_date' => $fy->end_date?->format('Y-m-d'),
                'status' => $fy->status,
                'notes' => $fy->notes,
                'policy_config_json' => BudgetCalculationService::resolvePolicy($fy),
            ],
            'fiscalYears' => $fiscalYears,
            'availableFiscalYears' => $fiscalYears,
            'lines' => $lines,
            'topTableSummary' => $topTableSummary,
            'vacantPosts' => $vacantPosts,
            'warningCount' => $warningCount,
            'summary' => [
                'total_employees' => count($lines),
                'annual_basic' => round($annualBasic, 2),
                'special_benefit' => round($specialBenefit, 2),
                'total_allowances' => round($totalAllowances, 2),
                'grand_total' => round($grandTotal, 2),
            ],
        ]);
    }

    public function storeFiscalYear(Request $request): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', 'unique:budget_fiscal_years,code'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'policy_config_json' => ['nullable', 'array'],
        ]);

        $policy = array_merge(
            BudgetCalculationService::defaultPolicyConfig(),
            is_array($data['policy_config_json'] ?? null) ? $data['policy_config_json'] : []
        );

        $fy = BudgetFiscalYear::create([
            'code' => trim($data['code']),
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'status' => 'draft',
            'notes' => $data['notes'] ?? null,
            'policy_config_json' => $policy,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 201,
                'fiscalYear' => $fy,
                'message' => sprintf('Fiscal year %s created.', $fy->code),
            ], 201);
        }

        return redirect()
            ->route('budget.index', ['fiscal_year' => $fy->code])
            ->with('success', sprintf('Fiscal year %s created.', $fy->code));
    }

    public function recalculate(Request $request, BudgetCalculationService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'fiscal_year' => ['nullable', 'string', 'max:32'],
            'fy' => ['nullable', 'string', 'max:32'],
            'reset_overrides' => ['nullable', 'boolean'],
        ]);

        $fy = $this->resolveFiscalYear((string) ($data['fiscal_year'] ?? $data['fy'] ?? '2026-27'));
        $resetOverrides = (bool) ($data['reset_overrides'] ?? false);

        $result = $service->recalculateForFiscalYear($fy, $resetOverrides);

        $message = sprintf(
            'Budget recalculated: %d processed (%d created, %d updated, %d overridden preserved).',
            $result['processed'],
            $result['created'],
            $result['updated'],
            $result['skipped_overridden']
        );

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 200,
                'result' => $result,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    public function bulkUpdateLines(Request $request): JsonResponse|RedirectResponse
    {
        $rules = [
            'fiscal_year' => ['nullable', 'string', 'max:32'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.present_post_joining_date' => ['nullable', 'date'],
            'lines.*.appointment_type' => ['nullable', 'string', 'max:100'],
            'lines.*.promotion_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'lines.*.upgradation_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'lines.*.annual_basic_total' => ['nullable', 'numeric', 'min:0'],
            'lines.*.special_benefit_total' => ['nullable', 'numeric', 'min:0'],
            'lines.*.basic_slices' => ['nullable', 'array'],
            'lines.*.special_benefit_slices' => ['nullable', 'array'],
            'lines.*.allowance_overrides' => ['nullable', 'array'],
            'lines.*.override_note' => ['nullable', 'string', 'max:2000'],
        ];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $rules["lines.*.{$col}"] = ['nullable', 'numeric', 'min:0'];
        }
        $validated = $request->validate($rules);

        $fy = $this->resolveFiscalYear((string) ($validated['fiscal_year'] ?? '2026-27'));
        $incomingLines = $validated['lines'];
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $incomingLines)));

        $existingById = BudgetEmployeeLine::query()
            ->where('budget_fiscal_year_id', $fy->id)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($existingById->count() !== count($ids)) {
            $missing = array_values(array_diff($ids, $existingById->keys()->map(fn ($k) => (int) $k)->all()));
            return response()->json([
                'status' => 422,
                'message' => 'One or more budget line IDs do not belong to the active fiscal year.',
                'missing_ids' => $missing,
            ], 422);
        }

        $rowErrors = [];
        foreach ($incomingLines as $idx => $item) {
            foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
                if (array_key_exists($col, $item) && $item[$col] !== null && (!is_numeric($item[$col]) || (float) $item[$col] < 0)) {
                    $rowErrors[(int) $item['id']][] = sprintf('Invalid %s value on row %d.', $col, $idx + 1);
                }
            }
        }
        if ($rowErrors !== []) {
            return response()->json([
                'status' => 422,
                'message' => 'Validation failed for one or more edited rows.',
                'row_errors' => $rowErrors,
            ], 422);
        }

        $updatedLines = [];

        DB::transaction(function () use ($incomingLines, $existingById, $request, &$updatedLines): void {
            foreach ($incomingLines as $item) {
                /** @var BudgetEmployeeLine $line */
                $line = $existingById->get((int) $item['id']);
                $previousGrandTotal = (float) $line->grand_total;

                // Basic Pay: explicit slices take priority; else flat annual_basic_total if changed
                $basicSlices = is_array($line->basic_slices_json) && $line->basic_slices_json !== []
                    ? $line->basic_slices_json
                    : [
                        ['label' => 'Slice 1', 'months' => (float) $line->basic_slice_1_months, 'rate' => (float) $line->basic_slice_1_rate],
                        ['label' => 'Slice 2', 'months' => (float) $line->basic_slice_2_months, 'rate' => (float) $line->basic_slice_2_rate],
                        ['label' => 'Slice 3', 'months' => (float) $line->basic_slice_3_months, 'rate' => (float) $line->basic_slice_3_rate],
                    ];

                if (!empty($item['basic_slices']) && is_array($item['basic_slices'])) {
                    $basicSlices = array_values(array_map(static fn (array $s, int $i): array => [
                        'label' => trim((string) ($s['label'] ?? ('Slice ' . ($i + 1)))) ?: ('Slice ' . ($i + 1)),
                        'months' => round((float) ($s['months'] ?? 0), 4),
                        'rate' => round((float) ($s['rate'] ?? 0), 2),
                    ], $item['basic_slices'], array_keys($item['basic_slices'])));
                    $annualBasicTotal = round(array_reduce(
                        $basicSlices,
                        static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
                        0.0
                    ), 2);
                } elseif (array_key_exists('annual_basic_total', $item) && $item['annual_basic_total'] !== null) {
                    $annualBasicTotal = round((float) $item['annual_basic_total'], 2);
                    $basicSlices = [[
                        'label' => 'Sheet View Override',
                        'months' => 12.0,
                        'rate' => round($annualBasicTotal / 12, 2),
                    ]];
                } else {
                    $annualBasicTotal = (float) $line->annual_basic_total;
                }

                $basicMonthsSum = array_reduce($basicSlices, static fn (float $sum, array $s): float => $sum + (float) $s['months'], 0.0);

                // Special Benefit
                $sbSlices = is_array($line->special_benefit_slices_json) && $line->special_benefit_slices_json !== []
                    ? $line->special_benefit_slices_json
                    : [['label' => 'Jul–Jun', 'months' => (float) $line->special_benefit_months, 'rate' => (float) $line->special_benefit_rate]];

                if (!empty($item['special_benefit_slices']) && is_array($item['special_benefit_slices'])) {
                    $sbSlices = array_values(array_map(static fn (array $s, int $i): array => [
                        'label' => trim((string) ($s['label'] ?? ('SB Slice ' . ($i + 1)))) ?: ('SB Slice ' . ($i + 1)),
                        'months' => round((float) ($s['months'] ?? 0), 4),
                        'rate' => round((float) ($s['rate'] ?? 0), 2),
                    ], $item['special_benefit_slices'], array_keys($item['special_benefit_slices'])));
                    $specialBenefitTotal = round(array_reduce(
                        $sbSlices,
                        static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
                        0.0
                    ), 2);
                } elseif (array_key_exists('special_benefit_total', $item) && $item['special_benefit_total'] !== null) {
                    $specialBenefitTotal = round((float) $item['special_benefit_total'], 2);
                    $sbSlices = [[
                        'label' => 'Sheet View Override',
                        'months' => $specialBenefitTotal > 0 ? 12.0 : 0.0,
                        'rate' => $specialBenefitTotal > 0 ? round($specialBenefitTotal / 12, 2) : 0.0,
                    ]];
                } else {
                    $specialBenefitTotal = (float) $line->special_benefit_total;
                }

                // Allowances (all 15 columns)
                $overridesMeta = is_array($line->allowance_overrides_json) ? $line->allowance_overrides_json : [];
                $computedAllowances = [];
                foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
                    if (array_key_exists($col, $item) && $item[$col] !== null) {
                        $val = round((float) $item[$col], 2);
                        $computedAllowances[$col] = $val;
                        if (abs($val - (float) $line->{$col}) > 0.005) {
                            $overridesMeta[$col] = [
                                'override_total' => $val,
                                'source' => 'Sheet View Override',
                            ];
                        }
                    } else {
                        $computedAllowances[$col] = round((float) $line->{$col}, 2);
                    }
                }

                $totalAllowances = round(array_sum($computedAllowances), 2);
                $grandTotal = round($annualBasicTotal + $specialBenefitTotal + $totalAllowances, 2);

                $existingWarnings = array_map(
                    fn ($w) => $this->normalizeWarning($w),
                    is_array($line->warnings_json) ? $line->warnings_json : []
                );
                $warnings = array_values(array_filter(
                    $existingWarnings,
                    static fn (array $w): bool => !in_array($w['code'], ['BASIC_MONTHS_NOT_12', 'UNDER_BUDGET_BASIC'], true)
                ));
                if (abs($basicMonthsSum - 12.0) > 0.001) {
                    $mStr = rtrim(rtrim(number_format($basicMonthsSum, 2, '.', ''), '0'), '.');
                    $warnings[] = BudgetCalculationService::makeWarning(
                        'BASIC_MONTHS_NOT_12',
                        sprintf('Basic Pay slice months sum to %s (expected 12).', $mStr),
                        sprintf('মূল বেতনের স্লাইস মাসের যোগফল %s (প্রত্যাশিত ১২ মাস)।', $mStr),
                        'warning'
                    );
                }
                $novCurrentBasic = (float) $line->nov_2026_current_basic;
                if ($novCurrentBasic > 0.0 && $annualBasicTotal + 0.01 < round($novCurrentBasic * 12, 2)) {
                    $warnings[] = BudgetCalculationService::makeWarning(
                        'UNDER_BUDGET_BASIC',
                        sprintf(
                            'Annual Basic (%.2f) is below 12 × Nov 2026 current basic (%.2f). Check for under-budgeting.',
                            $annualBasicTotal,
                            round($novCurrentBasic * 12, 2)
                        ),
                        sprintf(
                            'বার্ষিক মূল বেতন (%.2f) নভেম্বর ২০২৬-এর বর্তমান মূল বেতনের ১২ গুণের (%.2f) চেয়ে কম। কম বাজেটিং যাচাই করুন।',
                            $annualBasicTotal,
                            round($novCurrentBasic * 12, 2)
                        ),
                        'error'
                    );
                }

                $line->fill(array_merge($computedAllowances, [
                    'present_post_joining_date' => array_key_exists('present_post_joining_date', $item)
                        ? $item['present_post_joining_date']
                        : $line->present_post_joining_date,
                    'appointment_type' => array_key_exists('appointment_type', $item)
                        ? $item['appointment_type']
                        : $line->appointment_type,
                    'promotion_count' => isset($item['promotion_count']) ? (int) $item['promotion_count'] : $line->promotion_count,
                    'upgradation_count' => isset($item['upgradation_count']) ? (int) $item['upgradation_count'] : $line->upgradation_count,
                    'basic_slice_1_months' => (int) round((float) ($basicSlices[0]['months'] ?? 0)),
                    'basic_slice_1_rate' => (float) ($basicSlices[0]['rate'] ?? 0),
                    'basic_slice_2_months' => (int) round((float) ($basicSlices[1]['months'] ?? 0)),
                    'basic_slice_2_rate' => (float) ($basicSlices[1]['rate'] ?? 0),
                    'basic_slice_3_months' => (int) round((float) ($basicSlices[2]['months'] ?? 0)),
                    'basic_slice_3_rate' => (float) ($basicSlices[2]['rate'] ?? 0),
                    'annual_basic_total' => $annualBasicTotal,
                    'basic_slices_json' => $basicSlices,
                    'special_benefit_months' => (int) round(array_reduce($sbSlices, static fn (float $sum, array $s): float => $sum + (float) $s['months'], 0.0)),
                    'special_benefit_rate' => (float) ($sbSlices[0]['rate'] ?? 0),
                    'special_benefit_total' => $specialBenefitTotal,
                    'special_benefit_slices_json' => $sbSlices,
                    'allowance_overrides_json' => $overridesMeta !== [] ? $overridesMeta : null,
                    'total_allowances' => $totalAllowances,
                    'grand_total' => $grandTotal,
                    'warnings_json' => $warnings !== [] ? $warnings : null,
                    'is_overridden' => true,
                    'override_note' => $item['override_note'] ?? $line->override_note,
                    'override_audit_json' => [
                        'updated_by' => $request->user()?->id,
                        'updated_by_name' => $request->user()?->name,
                        'updated_at' => now()->toIso8601String(),
                        'previous_grand_total' => $previousGrandTotal,
                        'new_grand_total' => $grandTotal,
                        'source' => 'sheet_view_bulk',
                    ],
                ]));
                $line->save();
                $updatedLines[] = $line->fresh();
            }
        });

        $message = sprintf('Saved %d modified budget line(s).', count($updatedLines));

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 200,
                'updated_count' => count($updatedLines),
                'lines' => $updatedLines,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    public function updateLine(Request $request, BudgetEmployeeLine $line): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'present_post_joining_date' => ['nullable', 'date'],
            'appointment_type' => ['nullable', 'string', 'max:100'],
            'promotion_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'upgradation_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'basic_slices' => ['nullable', 'array', 'min:1'],
            'basic_slices.*.label' => ['nullable', 'string', 'max:100'],
            'basic_slices.*.months' => ['required_with:basic_slices', 'numeric', 'min:0', 'max:24'],
            'basic_slices.*.rate' => ['required_with:basic_slices', 'numeric', 'min:0'],
            'basic_slice_1_months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'basic_slice_1_rate' => ['nullable', 'numeric', 'min:0'],
            'basic_slice_2_months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'basic_slice_2_rate' => ['nullable', 'numeric', 'min:0'],
            'basic_slice_3_months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'basic_slice_3_rate' => ['nullable', 'numeric', 'min:0'],
            'special_benefit_slices' => ['nullable', 'array'],
            'special_benefit_slices.*.label' => ['nullable', 'string', 'max:100'],
            'special_benefit_slices.*.months' => ['required_with:special_benefit_slices', 'numeric', 'min:0', 'max:24'],
            'special_benefit_slices.*.rate' => ['required_with:special_benefit_slices', 'numeric', 'min:0'],
            'special_benefit_months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'special_benefit_rate' => ['nullable', 'numeric', 'min:0'],
            'allowance_overrides' => ['nullable', 'array'],
            'allowance_overrides_json' => ['nullable', 'array'],
            'override_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $allowanceRules = [];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $allowanceRules[$col] = ['nullable', 'numeric', 'min:0'];
        }
        $allowanceValues = $request->validate($allowanceRules);

        $previousGrandTotal = (float) $line->grand_total;

        // 1) Dynamic Basic Pay Slices (sync first 3 into legacy columns)
        if (!empty($validated['basic_slices']) && is_array($validated['basic_slices'])) {
            $basicSlices = array_values(array_map(static fn (array $s, int $i): array => [
                'label' => trim((string) ($s['label'] ?? ('Slice ' . ($i + 1)))) ?: ('Slice ' . ($i + 1)),
                'months' => round((float) ($s['months'] ?? 0), 4),
                'rate' => round((float) ($s['rate'] ?? 0), 2),
            ], $validated['basic_slices'], array_keys($validated['basic_slices'])));
        } else {
            $basicSlices = [
                [
                    'label' => 'Slice 1',
                    'months' => round((float) ($validated['basic_slice_1_months'] ?? $line->basic_slice_1_months), 4),
                    'rate' => round((float) ($validated['basic_slice_1_rate'] ?? $line->basic_slice_1_rate), 2),
                ],
                [
                    'label' => 'Slice 2',
                    'months' => round((float) ($validated['basic_slice_2_months'] ?? $line->basic_slice_2_months), 4),
                    'rate' => round((float) ($validated['basic_slice_2_rate'] ?? $line->basic_slice_2_rate), 2),
                ],
                [
                    'label' => 'Slice 3',
                    'months' => round((float) ($validated['basic_slice_3_months'] ?? $line->basic_slice_3_months), 4),
                    'rate' => round((float) ($validated['basic_slice_3_rate'] ?? $line->basic_slice_3_rate), 2),
                ],
            ];
        }

        $slice1Months = (int) round((float) ($basicSlices[0]['months'] ?? 0));
        $slice1Rate = (float) ($basicSlices[0]['rate'] ?? 0);
        $slice2Months = (int) round((float) ($basicSlices[1]['months'] ?? 0));
        $slice2Rate = (float) ($basicSlices[1]['rate'] ?? 0);
        $slice3Months = (int) round((float) ($basicSlices[2]['months'] ?? 0));
        $slice3Rate = (float) ($basicSlices[2]['rate'] ?? 0);

        $annualBasicTotal = round(array_reduce(
            $basicSlices,
            static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
            0.0
        ), 2);
        $basicMonthsSum = array_reduce($basicSlices, static fn (float $sum, array $s): float => $sum + (float) $s['months'], 0.0);

        // 2) Dynamic Special Benefit Slices
        if (array_key_exists('special_benefit_slices', $validated) && is_array($validated['special_benefit_slices'])) {
            $sbSlices = array_values(array_map(static fn (array $s, int $i): array => [
                'label' => trim((string) ($s['label'] ?? ('SB Slice ' . ($i + 1)))) ?: ('SB Slice ' . ($i + 1)),
                'months' => round((float) ($s['months'] ?? 0), 4),
                'rate' => round((float) ($s['rate'] ?? 0), 2),
            ], $validated['special_benefit_slices'], array_keys($validated['special_benefit_slices'])));
        } else {
            $sbSlices = [[
                'label' => 'Jul–Jun',
                'months' => round((float) ($validated['special_benefit_months'] ?? $line->special_benefit_months), 4),
                'rate' => round((float) ($validated['special_benefit_rate'] ?? $line->special_benefit_rate), 2),
            ]];
        }

        $sbMonthsSync = (int) round(array_reduce($sbSlices, static fn (float $sum, array $s): float => $sum + (float) $s['months'], 0.0));
        $sbRateSync = (float) ($sbSlices[0]['rate'] ?? 0.0);
        $specialBenefitTotal = round(array_reduce(
            $sbSlices,
            static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
            0.0
        ), 2);

        // 3) Structured Allowance Overrides (all 15 columns)
        $incomingOverrides = $validated['allowance_overrides']
            ?? $validated['allowance_overrides_json']
            ?? ($line->allowance_overrides_json ?? []);
        $overridesMeta = is_array($line->allowance_overrides_json) ? $line->allowance_overrides_json : [];

        $computedAllowances = [];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $meta = is_array($incomingOverrides[$col] ?? null) ? $incomingOverrides[$col] : null;
            if ($meta !== null) {
                $kind = (string) ($meta['kind'] ?? '');
                if ($kind === 'monthly' && isset($meta['slices']) && is_array($meta['slices'])) {
                    $cleanSlices = array_values(array_map(static fn (array $s, int $i): array => [
                        'label' => trim((string) ($s['label'] ?? ('Slice ' . ($i + 1)))) ?: ('Slice ' . ($i + 1)),
                        'months' => round((float) ($s['months'] ?? 0), 4),
                        'rate' => round((float) ($s['rate'] ?? 0), 2),
                    ], $meta['slices'], array_keys($meta['slices'])));
                    $computedAllowances[$col] = round(array_reduce(
                        $cleanSlices,
                        static fn (float $sum, array $s): float => $sum + ((float) $s['months'] * (float) $s['rate']),
                        0.0
                    ), 2);
                    $overridesMeta[$col] = [
                        'kind' => 'monthly',
                        'slices' => $cleanSlices,
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ];
                } elseif ($kind === 'multiplier') {
                    $count = round((float) ($meta['count'] ?? 0), 4);
                    $base = round((float) ($meta['base'] ?? 0), 2);
                    $computedAllowances[$col] = round($count * $base, 2);
                    $overridesMeta[$col] = [
                        'kind' => 'multiplier',
                        'count' => $count,
                        'base' => $base,
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ];
                } elseif ($kind === 'percentage') {
                    $percent = round((float) ($meta['percent'] ?? 0), 4);
                    $base = round((float) ($meta['base'] ?? 0), 2);
                    $computedAllowances[$col] = round($base * ($percent / 100.0), 2);
                    $overridesMeta[$col] = [
                        'kind' => 'percentage',
                        'percent' => $percent,
                        'base' => $base,
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ];
                } elseif ($kind === 'recreation') {
                    $count = round((float) ($meta['count'] ?? 0), 4);
                    $base = round((float) ($meta['base'] ?? 0), 2);
                    $computedAllowances[$col] = round($count * $base, 2);
                    $overridesMeta[$col] = [
                        'kind' => 'recreation',
                        'count' => $count,
                        'base' => $base,
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ];
                } elseif (isset($meta['override_total']) && $meta['override_total'] !== '' && $meta['override_total'] !== null) {
                    $total = round((float) $meta['override_total'], 2);
                    $computedAllowances[$col] = $total;
                    $overridesMeta[$col] = array_merge($overridesMeta[$col] ?? [], [
                        'override_total' => $total,
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ]);
                } elseif (
                    isset($meta['months'], $meta['monthly_rate'])
                    && $meta['months'] !== '' && $meta['monthly_rate'] !== ''
                    && $meta['months'] !== null && $meta['monthly_rate'] !== null
                ) {
                    $m = round((float) $meta['months'], 4);
                    $r = round((float) $meta['monthly_rate'], 2);
                    $computedAllowances[$col] = round($m * $r, 2);
                    $overridesMeta[$col] = [
                        'kind' => 'monthly',
                        'slices' => [['label' => 'Override', 'months' => $m, 'rate' => $r]],
                        'source' => (string) ($meta['source'] ?? 'Manual Override'),
                    ];
                } elseif (array_key_exists($col, $allowanceValues) && $allowanceValues[$col] !== null) {
                    $computedAllowances[$col] = round((float) $allowanceValues[$col], 2);
                } else {
                    $computedAllowances[$col] = round((float) $line->{$col}, 2);
                }
            } elseif (array_key_exists($col, $allowanceValues) && $allowanceValues[$col] !== null) {
                $computedAllowances[$col] = round((float) $allowanceValues[$col], 2);
            } else {
                $computedAllowances[$col] = round((float) $line->{$col}, 2);
            }
        }

        // Col AF = sum of ALL 15 allowance columns (explicitly including others_allowance)
        $totalAllowances = round(array_sum($computedAllowances), 2);
        // Col AG = Basic + Special Benefit + Total Allowances
        $grandTotal = round($annualBasicTotal + $specialBenefitTotal + $totalAllowances, 2);

        // Rebuild override-sensitive warnings while preserving unrelated source warnings
        $existingWarnings = array_map(
            fn ($w) => $this->normalizeWarning($w),
            is_array($line->warnings_json) ? $line->warnings_json : []
        );
        $warnings = array_values(array_filter(
            $existingWarnings,
            static fn (array $w): bool => !in_array($w['code'], ['BASIC_MONTHS_NOT_12', 'UNDER_BUDGET_BASIC'], true)
        ));

        if (abs($basicMonthsSum - 12.0) > 0.001) {
            $mStr = rtrim(rtrim(number_format($basicMonthsSum, 2, '.', ''), '0'), '.');
            $warnings[] = BudgetCalculationService::makeWarning(
                'BASIC_MONTHS_NOT_12',
                sprintf('Basic Pay slice months sum to %s (expected 12).', $mStr),
                sprintf('মূল বেতনের স্লাইস মাসের যোগফল %s (প্রত্যাশিত ১২ মাস)।', $mStr),
                'warning'
            );
        }

        $novCurrentBasic = (float) $line->nov_2026_current_basic;
        if ($novCurrentBasic > 0.0 && $annualBasicTotal + 0.01 < round($novCurrentBasic * 12, 2)) {
            $warnings[] = BudgetCalculationService::makeWarning(
                'UNDER_BUDGET_BASIC',
                sprintf(
                    'Annual Basic (%.2f) is below 12 × Nov 2026 current basic (%.2f). Check for under-budgeting.',
                    $annualBasicTotal,
                    round($novCurrentBasic * 12, 2)
                ),
                sprintf(
                    'বার্ষিক মূল বেতন (%.2f) নভেম্বর ২০২৬-এর বর্তমান মূল বেতনের ১২ গুণের (%.2f) চেয়ে কম। কম বাজেটিং যাচাই করুন।',
                    $annualBasicTotal,
                    round($novCurrentBasic * 12, 2)
                ),
                'error'
            );
        }

        $audit = [
            'updated_by' => $request->user()?->id,
            'updated_by_name' => $request->user()?->name,
            'updated_at' => now()->toIso8601String(),
            'previous_grand_total' => $previousGrandTotal,
            'new_grand_total' => $grandTotal,
        ];

        $line->fill(array_merge($computedAllowances, [
            'present_post_joining_date' => $validated['present_post_joining_date'] ?? $line->present_post_joining_date,
            'appointment_type' => $validated['appointment_type'] ?? $line->appointment_type,
            'promotion_count' => isset($validated['promotion_count']) ? (int) $validated['promotion_count'] : $line->promotion_count,
            'upgradation_count' => isset($validated['upgradation_count']) ? (int) $validated['upgradation_count'] : $line->upgradation_count,
            'basic_slice_1_months' => $slice1Months,
            'basic_slice_1_rate' => $slice1Rate,
            'basic_slice_2_months' => $slice2Months,
            'basic_slice_2_rate' => $slice2Rate,
            'basic_slice_3_months' => $slice3Months,
            'basic_slice_3_rate' => $slice3Rate,
            'annual_basic_total' => $annualBasicTotal,
            'basic_slices_json' => $basicSlices,
            'special_benefit_months' => $sbMonthsSync,
            'special_benefit_rate' => $sbRateSync,
            'special_benefit_total' => $specialBenefitTotal,
            'special_benefit_slices_json' => $sbSlices,
            'allowance_overrides_json' => $overridesMeta !== [] ? $overridesMeta : null,
            'total_allowances' => $totalAllowances,
            'grand_total' => $grandTotal,
            'warnings_json' => $warnings !== [] ? $warnings : null,
            'is_overridden' => true,
            'override_note' => $validated['override_note'] ?? $line->override_note,
            'override_audit_json' => $audit,
        ]));
        $line->save();

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 200,
                'line' => $line->fresh(),
                'warning_slice_months' => abs($basicMonthsSum - 12.0) > 0.001 ? $basicMonthsSum : null,
                'message' => 'Budget line override saved.',
            ]);
        }

        return back()->with('success', 'Budget line override saved.');
    }

    public function storeVacantPost(Request $request): JsonResponse|RedirectResponse
    {
        $data = $this->validateVacantPost($request);
        $fy = $this->resolveFiscalYear((string) ($data['fiscal_year'] ?? $data['fy'] ?? '2026-27'));
        $totals = $this->computeVacantPostTotals($data);

        $post = BudgetVacantPost::create(array_merge($totals, [
            'budget_fiscal_year_id' => $fy->id,
            'category' => $data['category'],
            'sub_category' => $data['sub_category'],
            'designation' => $data['designation'],
            'grade_number' => (int) $data['grade_number'],
            'memo_no' => $data['memo_no'] ?? null,
            'ad_date_source' => $data['ad_date_source'] ?? null,
            'expected_joining_date' => $data['expected_joining_date'] ?? null,
            'pay_scale_label' => $data['pay_scale_label'] ?? null,
            'starting_basic' => round((float) $data['starting_basic'], 2),
            'post_count' => (int) $data['post_count'],
        ]));

        if ($request->expectsJson()) {
            return response()->json(['status' => 201, 'post' => $post, 'message' => 'Vacant post added.'], 201);
        }

        return back()->with('success', 'Vacant post added.');
    }

    public function updateVacantPost(Request $request, BudgetVacantPost $post): JsonResponse|RedirectResponse
    {
        $data = $this->validateVacantPost($request);
        $totals = $this->computeVacantPostTotals($data);

        $post->fill(array_merge($totals, [
            'category' => $data['category'],
            'sub_category' => $data['sub_category'],
            'designation' => $data['designation'],
            'grade_number' => (int) $data['grade_number'],
            'memo_no' => $data['memo_no'] ?? null,
            'ad_date_source' => $data['ad_date_source'] ?? null,
            'expected_joining_date' => $data['expected_joining_date'] ?? null,
            'pay_scale_label' => $data['pay_scale_label'] ?? null,
            'starting_basic' => round((float) $data['starting_basic'], 2),
            'post_count' => (int) $data['post_count'],
        ]));
        $post->save();

        if ($request->expectsJson()) {
            return response()->json(['status' => 200, 'post' => $post->fresh(), 'message' => 'Vacant post updated.']);
        }

        return back()->with('success', 'Vacant post updated.');
    }

    public function destroyVacantPost(Request $request, BudgetVacantPost $post): JsonResponse|RedirectResponse
    {
        $post->delete();

        if ($request->expectsJson()) {
            return response()->json(['status' => 200, 'message' => 'Vacant post deleted.']);
        }

        return back()->with('success', 'Vacant post deleted.');
    }

    private function resolveFiscalYear(string $code): BudgetFiscalYear
    {
        return BudgetFiscalYear::query()->firstOrCreate(
            ['code' => $code !== '' ? $code : '2026-27'],
            [
                'start_date' => '2026-07-01',
                'end_date' => '2027-06-30',
                'status' => 'draft',
                'policy_config_json' => BudgetCalculationService::defaultPolicyConfig(),
            ]
        );
    }

    /**
     * Normalize either legacy string warnings or structured bilingual warnings.
     *
     * @return array{code: string, en: string, bn: string, severity: string}
     */
    private function normalizeWarning(mixed $warning): array
    {
        if (is_array($warning) && isset($warning['en'])) {
            return [
                'code' => (string) ($warning['code'] ?? 'WARNING'),
                'en' => (string) $warning['en'],
                'bn' => (string) ($warning['bn'] ?? $warning['en']),
                'severity' => (string) ($warning['severity'] ?? 'warning'),
            ];
        }

        $text = (string) $warning;
        return BudgetCalculationService::makeWarning('LEGACY_WARNING', $text, $text, 'warning');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadEnrichedLines(BudgetFiscalYear $fy): array
    {
        $profiles = DB::table('employee_infos')
            ->select('user_id')
            ->selectRaw('MIN(id) as profile_id')
            ->groupBy('user_id');

        $query = DB::table('budget_employee_lines as bel')
            ->join('users as u', 'u.id', '=', 'bel.user_id')
            ->where('bel.budget_fiscal_year_id', $fy->id)
            ->where('u.isActive', 1)
            ->leftJoinSub($profiles, 'ep', 'ep.user_id', '=', 'bel.user_id')
            ->leftJoin('employee_infos as ei', 'ei.id', '=', 'ep.profile_id');

        $select = [
            'bel.*',
            'u.name as employee_name',
            'u.email as employee_email',
            'u.gender',
            'ei.employeeCode as employee_code',
            'ei.jobStatus as job_status',
            'ei.holdIncrement as hold_increment',
        ];

        if (Schema::hasTable('payroll_groups') && Schema::hasTable('grades')) {
            $query->leftJoin('payroll_groups as pg', 'pg.id', '=', 'ei.payroll_group_id')
                ->leftJoin('grades as gr', 'gr.id', '=', 'pg.grade_id');
            $select[] = 'gr.grade_name';
            $select[] = 'gr.min as grade_min';
            $select[] = 'gr.max as grade_max';
        } else {
            $select[] = DB::raw('NULL as grade_name');
            $select[] = DB::raw('NULL as grade_min');
            $select[] = DB::raw('NULL as grade_max');
        }

        if (Schema::hasTable('payroll_groups') && Schema::hasTable('payroll_group_types')) {
            $query->leftJoin('payroll_group_types as pgt', 'pgt.id', '=', 'pg.payroll_group_type_id');
            $select[] = 'pgt.group_name as designation_name';
        } else {
            $select[] = DB::raw('NULL as designation_name');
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

        if (Schema::hasTable('bids')) {
            $query->leftJoin('bids as bid', 'bid.user_id', '=', 'u.id');
            $select[] = 'bid.date_of_birth';
        } else {
            $select[] = DB::raw('NULL as date_of_birth');
        }

        if (Schema::hasTable('religions')) {
            $query->leftJoin('religions as rel', 'rel.user_id', '=', 'u.id');
            $select[] = 'rel.religion';
        } else {
            $select[] = DB::raw('NULL as religion');
        }

        $rows = $query->select($select)
            ->orderBy('ei.employeeCode')
            ->orderBy('bel.user_id')
            ->get();

        $categoryMap = [];
        $userIds = $rows->pluck('user_id')->map(static fn ($id): int => (int) $id)->all();
        if ($userIds !== [] && Schema::hasTable('user_user_categories') && Schema::hasTable('user_categories')) {
            $catRows = DB::table('user_user_categories as uc')
                ->join('user_categories as cat', 'cat.id', '=', 'uc.user_category_id')
                ->whereIn('uc.user_id', $userIds)
                ->orderBy('cat.name')
                ->get(['uc.user_id', 'cat.name']);
            foreach ($catRows as $cr) {
                $categoryMap[(int) $cr->user_id][] = (string) $cr->name;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            $rawCats = $categoryMap[$uid] ?? [];
            $gradeNumber = $this->parseGradeNumber($r->grade_name ?? null);
            [$bucketCategory, $bucketSubCategory] = $this->classifyEmployeeBucket(
                implode(', ', $rawCats),
                (string) ($r->designation_name ?? ''),
                $gradeNumber
            );

            $rawWarnings = json_decode((string) ($r->warnings_json ?? '[]'), true);
            $warnings = array_map(
                fn ($w) => $this->normalizeWarning($w),
                is_array($rawWarnings) ? $rawWarnings : []
            );
            if (empty($r->date_of_birth)) {
                $warnings[] = BudgetCalculationService::makeWarning(
                    'MISSING_DOB',
                    'Date of Birth is missing in employee profile (bids.date_of_birth).',
                    'কর্মচারীর প্রোফাইলে জন্ম তারিখ (bids.date_of_birth) অনুপস্থিত।',
                    'warning'
                );
            }

            $overridesMeta = json_decode((string) ($r->allowance_overrides_json ?? 'null'), true);
            $basicSlices = json_decode((string) ($r->basic_slices_json ?? 'null'), true);
            if (!is_array($basicSlices) || $basicSlices === []) {
                $basicSlices = [
                    ['label' => 'Slice 1', 'months' => (float) $r->basic_slice_1_months, 'rate' => (float) $r->basic_slice_1_rate],
                    ['label' => 'Slice 2', 'months' => (float) $r->basic_slice_2_months, 'rate' => (float) $r->basic_slice_2_rate],
                    ['label' => 'Slice 3', 'months' => (float) $r->basic_slice_3_months, 'rate' => (float) $r->basic_slice_3_rate],
                ];
            }

            $sbSlices = json_decode((string) ($r->special_benefit_slices_json ?? 'null'), true);
            if (!is_array($sbSlices) || $sbSlices === []) {
                $sbSlices = [
                    ['label' => 'Jul–Jun', 'months' => (float) $r->special_benefit_months, 'rate' => (float) $r->special_benefit_rate],
                ];
            }

            $overrideAudit = json_decode((string) ($r->override_audit_json ?? 'null'), true);

            $gradeMin = isset($r->grade_min) ? (float) $r->grade_min : 0.0;
            $gradeMax = isset($r->grade_max) ? (float) $r->grade_max : 0.0;
            $payScaleLabel = ($gradeMin > 0 || $gradeMax > 0)
                ? sprintf('%s-%s', number_format($gradeMin, 0), number_format($gradeMax, 0))
                : null;

            $row = [
                'id' => (int) $r->id,
                'budget_fiscal_year_id' => (int) $r->budget_fiscal_year_id,
                'user_id' => $uid,
                'employee_code' => (string) ($r->employee_code ?? ''),
                'employee_name' => (string) ($r->employee_name ?? ''),
                'employee_email' => $r->employee_email,
                'gender' => $r->gender,
                'religion' => $r->religion,
                'date_of_birth' => $r->date_of_birth ? substr((string) $r->date_of_birth, 0, 10) : null,
                'joining_date' => $r->joining_date ? substr((string) $r->joining_date, 0, 10) : null,
                'department_name' => $r->department_name,
                'designation_name' => $r->designation_name,
                'grade_name' => $r->grade_name,
                'grade_number' => $gradeNumber,
                'pay_scale_label' => $payScaleLabel,
                'raw_categories' => implode(', ', array_unique($rawCats)),
                'category_bucket' => $bucketCategory,
                'sub_category_bucket' => $bucketSubCategory,
                'job_status' => $r->job_status,
                'hold_increment' => (bool) ($r->hold_increment ?? false),
                'present_post_joining_date' => $r->present_post_joining_date ? substr((string) $r->present_post_joining_date, 0, 10) : null,
                'appointment_type' => $r->appointment_type,
                'promotion_count' => (int) $r->promotion_count,
                'upgradation_count' => (int) $r->upgradation_count,
                'basic_slice_1_months' => (int) $r->basic_slice_1_months,
                'basic_slice_1_rate' => (float) $r->basic_slice_1_rate,
                'basic_slice_2_months' => (int) $r->basic_slice_2_months,
                'basic_slice_2_rate' => (float) $r->basic_slice_2_rate,
                'basic_slice_3_months' => (int) $r->basic_slice_3_months,
                'basic_slice_3_rate' => (float) $r->basic_slice_3_rate,
                'annual_basic_total' => (float) $r->annual_basic_total,
                'basic_slices_json' => $basicSlices,
                'special_benefit_months' => (int) $r->special_benefit_months,
                'special_benefit_rate' => (float) $r->special_benefit_rate,
                'special_benefit_total' => (float) $r->special_benefit_total,
                'special_benefit_slices_json' => $sbSlices,
                'allowance_overrides_json' => is_array($overridesMeta) ? $overridesMeta : [],
                'total_allowances' => (float) $r->total_allowances,
                'grand_total' => (float) $r->grand_total,
                'june_2026_basic' => (float) $r->june_2026_basic,
                'nov_2026_current_basic' => (float) $r->nov_2026_current_basic,
                'warnings_json' => $warnings,
                'is_overridden' => (bool) $r->is_overridden,
                'override_note' => $r->override_note,
                'override_audit_json' => is_array($overrideAudit) ? $overrideAudit : null,
            ];

            foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
                $row[$col] = (float) $r->{$col};
            }

            $out[] = $row;
        }

        return $out;
    }

    /**
     * Build Top Table (ছক-০৩) strictly from existing active employee lines.
     * Vacant/proposed posts are NEVER mixed into Top Table.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function buildTopTableSummary(array $lines): array
    {
        $groups = [];
        foreach (self::CATEGORY_BUCKETS as $cat => $subCats) {
            $subRows = [];
            foreach ($subCats as $sub) {
                $subRows[$sub] = [
                    'category' => $cat,
                    'sub_category' => $sub,
                    'count' => 0,
                    'annual_basic' => 0.0,
                    'special_benefit' => 0.0,
                    'total_allowances' => 0.0,
                    'grand_total' => 0.0,
                ];
            }
            $groups[$cat] = [
                'category' => $cat,
                'rows' => $subRows,
                'subtotal' => [
                    'count' => 0,
                    'annual_basic' => 0.0,
                    'special_benefit' => 0.0,
                    'total_allowances' => 0.0,
                    'grand_total' => 0.0,
                ],
            ];
        }

        $grand = [
            'count' => 0,
            'annual_basic' => 0.0,
            'special_benefit' => 0.0,
            'total_allowances' => 0.0,
            'grand_total' => 0.0,
        ];

        foreach ($lines as $line) {
            $cat = $line['category_bucket'];
            $sub = $line['sub_category_bucket'];
            if (!isset($groups[$cat]['rows'][$sub])) {
                continue;
            }

            $groups[$cat]['rows'][$sub]['count']++;
            $groups[$cat]['rows'][$sub]['annual_basic'] = round($groups[$cat]['rows'][$sub]['annual_basic'] + $line['annual_basic_total'], 2);
            $groups[$cat]['rows'][$sub]['special_benefit'] = round($groups[$cat]['rows'][$sub]['special_benefit'] + $line['special_benefit_total'], 2);
            $groups[$cat]['rows'][$sub]['total_allowances'] = round($groups[$cat]['rows'][$sub]['total_allowances'] + $line['total_allowances'], 2);
            $groups[$cat]['rows'][$sub]['grand_total'] = round($groups[$cat]['rows'][$sub]['grand_total'] + $line['grand_total'], 2);

            $groups[$cat]['subtotal']['count']++;
            $groups[$cat]['subtotal']['annual_basic'] = round($groups[$cat]['subtotal']['annual_basic'] + $line['annual_basic_total'], 2);
            $groups[$cat]['subtotal']['special_benefit'] = round($groups[$cat]['subtotal']['special_benefit'] + $line['special_benefit_total'], 2);
            $groups[$cat]['subtotal']['total_allowances'] = round($groups[$cat]['subtotal']['total_allowances'] + $line['total_allowances'], 2);
            $groups[$cat]['subtotal']['grand_total'] = round($groups[$cat]['subtotal']['grand_total'] + $line['grand_total'], 2);

            $grand['count']++;
            $grand['annual_basic'] = round($grand['annual_basic'] + $line['annual_basic_total'], 2);
            $grand['special_benefit'] = round($grand['special_benefit'] + $line['special_benefit_total'], 2);
            $grand['total_allowances'] = round($grand['total_allowances'] + $line['total_allowances'], 2);
            $grand['grand_total'] = round($grand['grand_total'] + $line['grand_total'], 2);
        }

        $formattedGroups = [];
        foreach ($groups as $g) {
            $formattedGroups[] = [
                'category' => $g['category'],
                'rows' => array_values($g['rows']),
                'subtotal' => $g['subtotal'],
            ];
        }

        return [
            'groups' => $formattedGroups,
            'grand_total' => $grand,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyEmployeeBucket(string $categories, string $designation, ?int $gradeNumber): array
    {
        $catLower = strtolower($categories);
        $desigLower = strtolower($designation);

        $isTeacher = str_contains($catLower, 'teacher')
            || str_contains($catLower, 'faculty')
            || str_contains($desigLower, 'professor')
            || str_contains($desigLower, 'lecturer');

        if ($isTeacher) {
            if (str_contains($desigLower, 'associate professor')) {
                return ['Teacher', 'Associate Professor'];
            }
            if (str_contains($desigLower, 'assistant professor')) {
                return ['Teacher', 'Assistant Professor'];
            }
            if (str_contains($desigLower, 'lecturer')) {
                return ['Teacher', 'Lecturer'];
            }
            return ['Teacher', 'Professor'];
        }

        if ($gradeNumber !== null) {
            if ($gradeNumber >= 1 && $gradeNumber <= 9) {
                return ['Officer', 'Grade 1-9'];
            }
            if ($gradeNumber === 10) {
                return ['Officer', 'Grade 10'];
            }
            if ($gradeNumber >= 11 && $gradeNumber <= 16) {
                return ['Class 3', 'Grade 11-16'];
            }
            if ($gradeNumber >= 17 && $gradeNumber <= 20) {
                return ['Class 4', 'Grade 17-20'];
            }
        }

        if (str_contains($catLower, 'class 4') || str_contains($catLower, '17-20')) {
            return ['Class 4', 'Grade 17-20'];
        }
        if (str_contains($catLower, 'class 3') || str_contains($catLower, '11-16')) {
            return ['Class 3', 'Grade 11-16'];
        }

        return ['Officer', 'Grade 1-9'];
    }

    private function parseGradeNumber(?string $gradeName): ?int
    {
        if ($gradeName !== null && preg_match('/\b(\d{1,2})\b/', $gradeName, $m) === 1) {
            $num = (int) $m[1];
            return ($num >= 1 && $num <= 20) ? $num : null;
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateVacantPost(Request $request): array
    {
        return $request->validate([
            'fiscal_year' => ['nullable', 'string', 'max:32'],
            'fy' => ['nullable', 'string', 'max:32'],
            'category' => ['required', 'in:Teacher,Officer,Class 3,Class 4'],
            'sub_category' => ['required', 'string', 'max:120'],
            'designation' => ['required', 'string', 'max:160'],
            'grade_number' => ['required', 'integer', 'min:1', 'max:20'],
            'memo_no' => ['nullable', 'string', 'max:160'],
            'ad_date_source' => ['nullable', 'string', 'max:255'],
            'expected_joining_date' => ['nullable', 'date'],
            'pay_scale_label' => ['nullable', 'string', 'max:120'],
            'starting_basic' => ['required', 'numeric', 'min:0'],
            'post_count' => ['required', 'integer', 'min:1', 'max:500'],
            'months' => ['nullable', 'integer', 'min:0', 'max:12'],
            'special_benefit_total' => ['nullable', 'numeric', 'min:0'],
            'allowance_totals_json' => ['nullable', 'array'],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function computeVacantPostTotals(array $data): array
    {
        $startingBasic = round((float) $data['starting_basic'], 2);
        $postCount = (int) $data['post_count'];
        $months = isset($data['months']) ? (int) $data['months'] : 12;

        $annualBasic = round($startingBasic * $months * $postCount, 2);
        $specialBenefit = round((float) ($data['special_benefit_total'] ?? 0.0), 2);

        $allowanceTotals = is_array($data['allowance_totals_json'] ?? null)
            ? array_map(static fn ($v): float => round((float) $v, 2), array_filter($data['allowance_totals_json'], 'is_numeric'))
            : [];

        $allowancesSum = round(array_sum($allowanceTotals), 2);
        $grandTotal = round($annualBasic + $specialBenefit + $allowancesSum, 2);

        return [
            'annual_basic_total' => $annualBasic,
            'special_benefit_total' => $specialBenefit,
            'allowance_totals_json' => $allowanceTotals !== [] ? $allowanceTotals : null,
            'grand_total' => $grandTotal,
        ];
    }
}
