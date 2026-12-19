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
        $code = trim((string) $request->query('fy', '2026-27'));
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

        $availableFiscalYears = BudgetFiscalYear::query()
            ->orderByDesc('code')
            ->get(['id', 'code', 'start_date', 'end_date', 'status']);

        return Inertia::render('Budget/Index', [
            'fiscalYear' => [
                'id' => $fy->id,
                'code' => $fy->code,
                'start_date' => $fy->start_date?->format('Y-m-d'),
                'end_date' => $fy->end_date?->format('Y-m-d'),
                'status' => $fy->status,
                'notes' => $fy->notes,
            ],
            'availableFiscalYears' => $availableFiscalYears,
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

    public function recalculate(Request $request, BudgetCalculationService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'fy' => ['nullable', 'string', 'max:32'],
            'reset_overrides' => ['nullable', 'boolean'],
        ]);

        $fy = $this->resolveFiscalYear($data['fy'] ?? '2026-27');
        $resetOverrides = (bool) ($data['reset_overrides'] ?? false);

        $result = $service->recalculateForFiscalYear($fy, $resetOverrides);

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 200,
                'result' => $result,
                'message' => sprintf(
                    'Budget recalculated: %d processed (%d created, %d updated, %d overridden preserved).',
                    $result['processed'],
                    $result['created'],
                    $result['updated'],
                    $result['skipped_overridden']
                ),
            ]);
        }

        return back()->with('success', sprintf(
            'Budget recalculated: %d processed (%d created, %d updated, %d overridden preserved).',
            $result['processed'],
            $result['created'],
            $result['updated'],
            $result['skipped_overridden']
        ));
    }

    public function updateLine(Request $request, BudgetEmployeeLine $line): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'present_post_joining_date' => ['nullable', 'date'],
            'appointment_type' => ['nullable', 'string', 'max:100'],
            'promotion_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'upgradation_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'basic_slice_1_months' => ['required', 'integer', 'min:0', 'max:24'],
            'basic_slice_1_rate' => ['required', 'numeric', 'min:0'],
            'basic_slice_2_months' => ['required', 'integer', 'min:0', 'max:24'],
            'basic_slice_2_rate' => ['required', 'numeric', 'min:0'],
            'basic_slice_3_months' => ['required', 'integer', 'min:0', 'max:24'],
            'basic_slice_3_rate' => ['required', 'numeric', 'min:0'],
            'special_benefit_months' => ['required', 'integer', 'min:0', 'max:24'],
            'special_benefit_rate' => ['required', 'numeric', 'min:0'],
            'allowance_overrides_json' => ['nullable', 'array'],
            'allowance_overrides_json.*.months' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'allowance_overrides_json.*.monthly_rate' => ['nullable', 'numeric', 'min:0'],
            'allowance_overrides_json.*.override_total' => ['nullable', 'numeric', 'min:0'],
            'override_note' => ['nullable', 'string', 'max:2000'],
        ]);

        // Allow direct numeric overrides for any of the 15 allowance columns
        $allowanceRules = [];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $allowanceRules[$col] = ['nullable', 'numeric', 'min:0'];
        }
        $allowanceValues = $request->validate($allowanceRules);

        $slice1Months = (int) $validated['basic_slice_1_months'];
        $slice2Months = (int) $validated['basic_slice_2_months'];
        $slice3Months = (int) $validated['basic_slice_3_months'];
        $slice1Rate = round((float) $validated['basic_slice_1_rate'], 2);
        $slice2Rate = round((float) $validated['basic_slice_2_rate'], 2);
        $slice3Rate = round((float) $validated['basic_slice_3_rate'], 2);

        $annualBasicTotal = round(
            ($slice1Months * $slice1Rate)
            + ($slice2Months * $slice2Rate)
            + ($slice3Months * $slice3Rate),
            2
        );

        $sbMonths = (int) $validated['special_benefit_months'];
        $sbRate = round((float) $validated['special_benefit_rate'], 2);
        $specialBenefitTotal = round($sbMonths * $sbRate, 2);

        $overridesMeta = is_array($validated['allowance_overrides_json'] ?? null)
            ? $validated['allowance_overrides_json']
            : ($line->allowance_overrides_json ?? []);

        $computedAllowances = [];
        foreach (BudgetCalculationService::ALLOWANCE_COLUMNS as $col) {
            $meta = $overridesMeta[$col] ?? null;
            if (is_array($meta) && isset($meta['override_total']) && $meta['override_total'] !== '' && $meta['override_total'] !== null) {
                $computedAllowances[$col] = round((float) $meta['override_total'], 2);
            } elseif (
                is_array($meta)
                && isset($meta['months'], $meta['monthly_rate'])
                && $meta['months'] !== '' && $meta['monthly_rate'] !== ''
                && $meta['months'] !== null && $meta['monthly_rate'] !== null
            ) {
                $computedAllowances[$col] = round(((float) $meta['months']) * ((float) $meta['monthly_rate']), 2);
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

        $warnings = array_values(array_filter(
            is_array($line->warnings_json) ? $line->warnings_json : [],
            static fn ($w): bool => !str_contains((string) $w, 'Basic Pay slice months sum to')
        ));

        $totalMonths = $slice1Months + $slice2Months + $slice3Months;
        if ($totalMonths !== 12) {
            $warnings[] = sprintf('Basic Pay slice months sum to %d (expected 12).', $totalMonths);
        }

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
            'special_benefit_months' => $sbMonths,
            'special_benefit_rate' => $sbRate,
            'special_benefit_total' => $specialBenefitTotal,
            'allowance_overrides_json' => $overridesMeta !== [] ? $overridesMeta : null,
            'total_allowances' => $totalAllowances,
            'grand_total' => $grandTotal,
            'warnings_json' => $warnings !== [] ? $warnings : null,
            'is_overridden' => true,
            'override_note' => $validated['override_note'] ?? $line->override_note,
        ]));
        $line->save();

        if ($request->expectsJson()) {
            return response()->json([
                'status' => 200,
                'line' => $line->fresh(),
                'warning_slice_months' => $totalMonths !== 12 ? $totalMonths : null,
                'message' => 'Budget line override saved.',
            ]);
        }

        return back()->with('success', 'Budget line override saved.');
    }

    public function storeVacantPost(Request $request): JsonResponse|RedirectResponse
    {
        $data = $this->validateVacantPost($request);
        $fy = $this->resolveFiscalYear($data['fy'] ?? '2026-27');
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
            ]
        );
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
        } else {
            $select[] = DB::raw('NULL as grade_name');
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

            $warnings = json_decode((string) ($r->warnings_json ?? '[]'), true);
            $warnings = is_array($warnings) ? $warnings : [];
            if (empty($r->date_of_birth)) {
                $warnings[] = 'Missing DOB (bids.date_of_birth).';
            }

            $overridesMeta = json_decode((string) ($r->allowance_overrides_json ?? 'null'), true);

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
                'special_benefit_months' => (int) $r->special_benefit_months,
                'special_benefit_rate' => (float) $r->special_benefit_rate,
                'special_benefit_total' => (float) $r->special_benefit_total,
                'allowance_overrides_json' => is_array($overridesMeta) ? $overridesMeta : [],
                'total_allowances' => (float) $r->total_allowances,
                'grand_total' => (float) $r->grand_total,
                'june_2026_basic' => (float) $r->june_2026_basic,
                'nov_2026_current_basic' => (float) $r->nov_2026_current_basic,
                'warnings_json' => $warnings,
                'is_overridden' => (bool) $r->is_overridden,
                'override_note' => $r->override_note,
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
