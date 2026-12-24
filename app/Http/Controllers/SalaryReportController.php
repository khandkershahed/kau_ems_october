<?php

namespace App\Http\Controllers;

use App\Models\DepartmentOffice;
use App\Models\EmployeeInfo;
use App\Models\Grade;
use App\Models\PayrollGroup;
use App\Models\PayrollGroupType;
use App\Models\PayScale;
use App\Models\SalaryGenerate;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\MonthlySalarySetupService;
use App\Services\SalaryGenerationGuards;
use App\Support\PayrollReportSorter;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SalaryReportController extends Controller
{
    /**
     * Display the Salary Reports page or return JSON report data.
     */
    public function index(Request $request)
    {
        if ($request->wantsJson()) {
            $monthId = (int) $request->input('monthId', date('n'));
            $year = (int) $request->input('salaryGenerationYear', date('Y'));
            $reportType = $request->input('reportType', 'Bank Advice');
            $salaryGeneratedStatus = $request->input('salaryGeneratedStatus', 'all');

            // Optional report-only bounds. These never modify posted financial values.
            $amountFilters = $request->validate([
                'basicMin' => 'nullable|numeric|between:-999999999,999999999',
                'basicMax' => 'nullable|numeric|between:-999999999,999999999',
                'grossMin' => 'nullable|numeric|between:-999999999,999999999',
                'grossMax' => 'nullable|numeric|between:-999999999,999999999',
                'netMin' => 'nullable|numeric|between:-999999999,999999999',
                'netMax' => 'nullable|numeric|between:-999999999,999999999',
            ]);
            foreach (['basic', 'gross', 'net'] as $amountType) {
                $minimum = $amountFilters[$amountType.'Min'] ?? null;
                $maximum = $amountFilters[$amountType.'Max'] ?? null;
                if ($minimum !== null && $maximum !== null && (float) $minimum > (float) $maximum) {
                    abort(422, 'Report amount minimum must not exceed its maximum.');
                }
            }

            $useProvisionalSetupPreview = $this->shouldUseProvisionalSetupPreview($reportType, $year, $monthId);
            $query = $this->buildReportQuery($request, $monthId, $year, $reportType, $useProvisionalSetupPreview);

            // Eager load relational data
            $query->with([
                'employeeInfo.payScale',
                'employeeInfo.payrollGroup.grade',
                'employeeInfo.payrollGroup.payrollGroupType',
                'employeeInfo.departmentOffice',
                'employeeInfo.bonusGroup',
                'departmentOffices',
                'userCategories',
                'joiningDate',
                'bankAccounts',
                'phoneNumbers',
                'religion',
                'age',
                'salaryGenerates' => function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year);
                },
                'bonusGenerates' => function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('bonusGenerationYear', $year);
                },
                'generalProvidentFunds' => function ($q) use ($monthId, $year) {
                    $q->where('month', $monthId)->where('year', $year);
                },
            ]);

            // Sorting
            $sortField = $request->input('sortField', 'id');
            $sortDirection = $request->input('sortDirection', 'asc');
            $allowedSort = ['id', 'name', 'created_at'];

            if (in_array($sortField, $allowedSort)) {
                $query->orderBy($sortField, $sortDirection === 'desc' ? 'desc' : 'asc');
            } else {
                $query->orderBy('id', 'asc');
            }

            $isExportAll = filter_var($request->input('all', false), FILTER_VALIDATE_BOOLEAN);

            // Apply report eligibility before counting or paginating. A directory
            // match is not necessarily a report-ready financial payment row.
            $matchedUsers = $query->get();
            $exclusions = [];
            $reportRows = $this->transformUsers($matchedUsers, $monthId, $year, $reportType, $exclusions, $useProvisionalSetupPreview);
            $filteredRows = $this->filterReportAmounts($reportRows, $amountFilters);
            if (in_array($reportType, ['Bank Advice', 'Provisional Bank Advice', 'Bonus Bank Advice'], true)) {
                $filteredRows = PayrollReportSorter::sort($filteredRows);
            }
            $counts = [
                'matching_employees' => $matchedUsers->count(),
                'report_ready_employees' => $filteredRows->count(),
                'excluded_employees' => count($exclusions),
                'filtered_by_amount' => $reportRows->count() - $filteredRows->count(),
                'exclusions' => $exclusions,
            ];
            $summary = $this->calculateSummary($filteredRows);
            $ranges = $this->reportAmountRanges($reportRows);

            if ($isExportAll) {
                return response()->json(array_merge([
                    'data' => $filteredRows,
                    'total' => $filteredRows->count(),
                    'summary' => $summary,
                    'amount_ranges' => $ranges,
                ], $counts));
            }

            $perPage = max(1, min(100, (int) $request->input('perPage', 15)));
            $page = max(1, (int) $request->input('page', 1));
            $total = $filteredRows->count();
            return response()->json(array_merge([
                'data' => $filteredRows->slice(($page - 1) * $perPage, $perPage)->values(),
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
                'summary' => $summary,
                'amount_ranges' => $ranges,
            ], $counts));
        }

        // Return Inertia page with reference data for dropdowns
        return Inertia::render('Reports/SalaryReports/Index', [
            'reportTypes' => [
                'Bank Advice',
                'Provisional Bank Advice',
                'Salary Certificate',
                'Salary Bill',
                'Salary Fixation Report',
                'Arrear & Deduction Statement',
                'Salary Summary',
                'Bonus Bill',
                'Bonus Bank Advice',
                // 'Earn Deduction',
                // 'GPF Personal Statement',
                // 'GPF Financial Personal Balance',
                // 'GPF Financial Statement',
                // 'GPF Summary',
            ],
            'payScales' => PayScale::select('id', 'scale_name')->where('isActive', true)->orderBy('scale_name')->get(),
            'grades' => Grade::with('payScale:id,scale_name')->where('isActive', true)->orderBy('grade_name')->get(),
            'payrollGroupTypes' => PayrollGroupType::select('id', 'group_name')->orderBy('group_name')->get(),
            'userCategories' => UserCategory::select('id', 'name')->orderBy('name')->get(),
            'departmentOffices' => DepartmentOffice::select('id', 'name', 'type')->where('isActive', true)->orderBy('name')->get(),
            'currentMonth' => (int) date('n'),
            'currentYear' => (int) date('Y'),
            'officialPdfReady' => filled(config('kau_official_reports.chromium_binary')),
            'genders' => [
                ['value' => 'male', 'label' => 'Male'],
                ['value' => 'female', 'label' => 'Female'],
                ['value' => 'other', 'label' => 'Other'],
            ],
            'jobStatuses' => [
                'permanent',
                'contract',
                'ad_hoc',
                'temporary',
                'others',

            ],
        ]);
    }

    /**
     * For mutable months (2026-11+), fall back to live MonthlySalarySetupService
     * previews in Provisional Bank Advice only when no saved calculator snapshots
     * or posted salary_generates rows exist yet for the selected (year, month).
     */
    private function shouldUseProvisionalSetupPreview(string $reportType, int $year, int $monthId): bool
    {
        if ($reportType !== 'Provisional Bank Advice' || SalaryGenerationGuards::isMonthLocked($year, $monthId)) {
            return false;
        }

        $hasSavedSnapshots = \Illuminate\Support\Facades\Schema::hasTable('salary_calculation_versions')
            && \Illuminate\Support\Facades\DB::table('salary_calculation_versions')
                ->where('salary_year', $year)
                ->where('salary_month', $monthId)
                ->exists();

        if ($hasSavedSnapshots) {
            return false;
        }

        return !SalaryGenerate::where('salaryGenerationYear', $year)
            ->where('monthId', $monthId)
            ->exists();
    }

    /**
     * Build query with all filters.
     */
    private function buildReportQuery(Request $request, int $monthId, int $year, string $reportType = 'Bank Advice', bool $useProvisionalSetupPreview = false)
    {
        $isBonusReport = in_array(strtolower(trim($reportType)), ['bonus bill', 'bonus report', 'bonus repot', 'bonus bank advice'], true);

        // Original signed Fixation Statements can include any employee with an
        // EmployeeInfo profile; older Report Factory types keep their legacy
        // role scoping without modification.
        $query = User::whereHas('employeeInfo');
        if ($reportType === 'Salary Certificate') {
            $query->where('users.isActive', true);
        }
        if ($reportType !== 'Salary Fixation Report') {
            $query->whereHas('roles', function ($q) {
                $q->where('role_name', 'user');
            });
        }


        // Bill / Bonus Generation Status
        $status = $request->input('salaryGeneratedStatus', 'all');
        if ($isBonusReport) {
            if ($status === 'not_generated' || $status === 'not_generate') {
                $query->whereDoesntHave('bonusGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('bonusGenerationYear', $year);
                });
            } else {
                // For Bonus report, default to showing employees who have generated bonus bills
                $query->whereHas('bonusGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('bonusGenerationYear', $year);
                });
            }
        } else {
            // Bank Advice is a payment instruction, never a payroll estimate.
            // Only employees with a saved bill for the EXACT requested month/year
            // may appear, regardless of the client's 'all' filter.
            if ($reportType === 'Provisional Bank Advice') {
                if ($useProvisionalSetupPreview) {
                    $query->where('users.isActive', true);
                } else {
                    $query->whereIn('users.id', \Illuminate\Support\Facades\DB::table('salary_calculation_versions')
                        ->select('user_id')->where('salary_year', $year)->where('salary_month', $monthId));
                }
            } elseif ($reportType === 'Bank Advice') {
                $query->whereHas('salaryGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year);
                });
            } elseif ($status === 'generated') {
                $query->whereHas('salaryGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year);
                });
            } elseif ($status === 'not_generated' || $status === 'not_generate') {
                $query->whereDoesntHave('salaryGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year);
                });
            }
        }

        // Employee subset explicitly selected on the Salary Fixation page.
        // This only narrows Report Factory data; never grants new access.
        if ($reportType === 'Salary Fixation Report' && $request->filled('fixationUserIds')) {
            $rawIds = explode(',', (string) $request->input('fixationUserIds'));
            if (count($rawIds) > 500 || count($rawIds) !== count(array_unique($rawIds))
                || !collect($rawIds)->every(fn ($id) => ctype_digit(trim($id)) && (int)$id > 0)) {
                abort(422, 'Invalid or duplicate fixation employee selection (maximum 500).');
            }
            $query->whereIn('users.id', array_map('intval', $rawIds));
        }

        // Exact Employee Code
        if ($request->filled('employeeCode')) {
            $code = $request->input('employeeCode');
            $query->whereHas('employeeInfo', function ($q) use ($code) {
                $q->where('employeeCode', 'like', "%{$code}%");
            });
        }

        // Department / Office
        if ($request->filled('department_office_id')) {
            $deptId = $request->input('department_office_id');
            $deptIds = is_array($deptId) ? $deptId : [$deptId];
            $query->where(function ($q) use ($deptIds) {
                $q->whereHas('departmentOffices', function ($sub) use ($deptIds) {
                    $sub->whereIn('department_offices.id', $deptIds);
                })->orWhereHas('employeeInfo', function ($sub) use ($deptIds) {
                    $sub->whereIn('department_office_id', $deptIds);
                });
            });
        }

        // Employee Category
        if ($request->filled('user_category_id')) {
            $catId = $request->input('user_category_id');
            $catIds = is_array($catId) ? $catId : [$catId];
            $query->whereHas('userCategories', function ($q) use ($catIds) {
                $q->whereIn('user_categories.id', $catIds);
            });
        }

        // Pay Scale
        if ($request->filled('pay_scale_id')) {
            $scaleId = $request->input('pay_scale_id');
            $query->whereHas('employeeInfo', function ($q) use ($scaleId) {
                $q->where('pay_scale_id', $scaleId);
            });
        }

        // Grade
        if ($request->filled('grade_id')) {
            $gradeId = $request->input('grade_id');
            $query->whereHas('employeeInfo.payrollGroup', function ($q) use ($gradeId) {
                $q->where('grade_id', $gradeId);
            });
        }

        // Designation / Payroll Group Type
        if ($request->filled('payroll_group_type_id')) {
            $groupTypeId = $request->input('payroll_group_type_id');
            $query->whereHas('employeeInfo.payrollGroup', function ($q) use ($groupTypeId) {
                $q->where('payroll_group_type_id', $groupTypeId);
            });
        }

        // Profile Status (isActive)
        if ($request->filled('isActive')) {
            $isActive = filter_var($request->input('isActive'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isActive !== null) {
                $query->where('isActive', $isActive);
            }
        }

        // Job Status
        if ($request->filled('jobStatus')) {
            $jobStatus = $request->input('jobStatus');
            $query->whereHas('employeeInfo', function ($q) use ($jobStatus) {
                $q->where('jobStatus', $jobStatus);
            });
        }

        // Gender
        if ($request->filled('gender')) {
            $query->where('gender', $request->input('gender'));
        }

        // Bank Account filter
        if ($request->filled('bankAccountFilter')) {
            $bankFilter = $request->input('bankAccountFilter');
            if ($bankFilter === 'has_account') {
                $query->whereHas('bankAccounts', function ($q) {
                    $q->whereNotNull('account_no')->where('account_no', '!=', '');
                });
            } elseif ($bankFilter === 'no_account') {
                $query->whereDoesntHave('bankAccounts', function ($q) {
                    $q->whereNotNull('account_no')->where('account_no', '!=', '');
                });
            }
        }

        // Contact / Phone filter
        if ($request->filled('phoneFilter')) {
            $phoneFilter = $request->input('phoneFilter');
            if ($phoneFilter === 'has_phone') {
                $query->whereHas('phoneNumbers', function ($q) {
                    $q->whereNotNull('phoneNumber')->where('phoneNumber', '!=', '');
                });
            } elseif ($phoneFilter === 'no_phone') {
                $query->whereDoesntHave('phoneNumbers', function ($q) {
                    $q->whereNotNull('phoneNumber')->where('phoneNumber', '!=', '');
                });
            }
        }

        // Tax filter
        if ($request->filled('taxFilter')) {
            $taxFilter = $request->input('taxFilter');
            if ($taxFilter === 'has_tax') {
                if ($isBonusReport) {
                    $query->whereHas('bonusGenerates', function ($q) use ($monthId, $year) {
                        $q->where('monthId', $monthId)->where('bonusGenerationYear', $year)->where('taxDeduction', '>', 0);
                    });
                } else {
                    $query->whereHas('salaryGenerates', function ($q) use ($monthId, $year) {
                        $q->where('monthId', $monthId)->where('salaryGenerationYear', $year)->where('taxDeduction', '>', 0);
                    });
                }
            } elseif ($taxFilter === 'no_tax') {
                if ($isBonusReport) {
                    $query->whereDoesntHave('bonusGenerates', function ($q) use ($monthId, $year) {
                        $q->where('monthId', $monthId)->where('bonusGenerationYear', $year)->where('taxDeduction', '>', 0);
                    });
                } else {
                    $query->whereDoesntHave('salaryGenerates', function ($q) use ($monthId, $year) {
                        $q->where('monthId', $monthId)->where('salaryGenerationYear', $year)->where('taxDeduction', '>', 0);
                    });
                }
            }
        }

        // GPF deduction filter
        if ($request->filled('gpfFilter')) {
            $gpfFilter = $request->input('gpfFilter');
            if ($gpfFilter === 'has_gpf') {
                $query->whereHas('salaryGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year)->where('gpfDeduction', '>', 0);
                });
            } elseif ($gpfFilter === 'no_gpf') {
                $query->whereDoesntHave('salaryGenerates', function ($q) use ($monthId, $year) {
                    $q->where('monthId', $monthId)->where('salaryGenerationYear', $year)->where('gpfDeduction', '>', 0);
                });
            }
        }

        // Universal search (Supports comma-separated and multiline multi-user search)
        if ($request->filled('search')) {
            $rawSearch = $request->input('search');
            $trimmed = trim($rawSearch);
            if (preg_match('/^\d+(\s+\d+)+$/', $trimmed)) {
                $terms = preg_split('/\s+/', $trimmed);
            } else {
                $terms = preg_split('/[,\n\r;\t]+/', $rawSearch);
            }

            $terms = array_values(array_filter(array_map('trim', $terms), function ($t) {
                return $t !== '';
            }));

            if (!empty($terms)) {
                $query->where(function ($q) use ($terms) {
                    foreach ($terms as $term) {
                        $q->orWhere(function ($subQ) use ($term) {
                            if (ctype_digit($term)) {
                                $subQ->where('users.id', $term)
                                    ->orWhereHas('employeeInfo', function ($sq) use ($term) {
                                        $sq->where('employeeCode', $term);
                                    });

                                if (strlen($term) >= 8) {
                                    $subQ->orWhereHas('phoneNumbers', function ($sq) use ($term) {
                                        $sq->where('phoneNumber', 'like', "%{$term}%");
                                    })
                                        ->orWhereHas('bankAccounts', function ($sq) use ($term) {
                                            $sq->where('account_no', 'like', "%{$term}%");
                                        })
                                        ->orWhereHas('nid', function ($sq) use ($term) {
                                            $sq->where('nid_no', 'like', "%{$term}%");
                                        })
                                        ->orWhereHas('tin', function ($sq) use ($term) {
                                            $sq->where('tin_no', 'like', "%{$term}%");
                                        });
                                }
                            } else {
                                $subQ->where('name', 'like', "%{$term}%")
                                    ->orWhere('email', 'like', "%{$term}%")
                                    ->orWhereHas('employeeInfo', function ($sq) use ($term) {
                                        $sq->where('employeeCode', 'like', "%{$term}%");
                                    })
                                    ->orWhereHas('phoneNumbers', function ($sq) use ($term) {
                                        $sq->where('phoneNumber', 'like', "%{$term}%");
                                    })
                                    ->orWhereHas('bankAccounts', function ($sq) use ($term) {
                                        $sq->where('account_no', 'like', "%{$term}%");
                                    })
                                    ->orWhereHas('nid', function ($sq) use ($term) {
                                        $sq->where('nid_no', 'like', "%{$term}%");
                                    })
                                    ->orWhereHas('tin', function ($sq) use ($term) {
                                        $sq->where('tin_no', 'like', "%{$term}%");
                                    });
                            }
                        });
                    }
                });
            }
        }

        return $query;
    }

    /**
     * Transform user collection into structured report items.
     */
    private function transformUsers($users, int $monthId, int $year, string $reportType = 'Bank Advice', ?array &$exclusions = null, bool $useProvisionalSetupPreview = false)
    {
        $isBonusReport = in_array(strtolower(trim($reportType)), ['bonus bill', 'bonus report', 'bonus repot', 'bonus bank advice'], true);
        $isNov2026Plus = !SalaryGenerationGuards::isMonthLocked($year, $monthId);

        $novSummarySetups = [];
        if (!$isBonusReport && $isNov2026Plus && ($reportType === 'Salary Summary' || $useProvisionalSetupPreview)) {
            $ungeneratedIds = [];
            foreach ($users as $u) {
                if (SalaryGenerationGuards::joinedAfterPeriodEnd($u->joiningDate?->joining_date, $year, $monthId)) {
                    continue;
                }
                if (!$u->salaryGenerates->count()) {
                    $ungeneratedIds[] = (int) $u->id;
                }
            }
            if ($ungeneratedIds !== []) {
                $novSummarySetups = app(MonthlySalarySetupService::class)
                    ->getSummariesForUsers($ungeneratedIds, $year, $monthId);
            }
        }

        return $users->values()->map(function ($user, $index) use ($monthId, $year, $isBonusReport, $reportType, $isNov2026Plus, $novSummarySetups, $useProvisionalSetupPreview, &$exclusions) {
            if ($useProvisionalSetupPreview && SalaryGenerationGuards::joinedAfterPeriodEnd($user->joiningDate?->joining_date, $year, $monthId)) {
                return null;
            }
            $employeeInfo = $user->employeeInfo;
            $dept = $employeeInfo?->departmentOffice?->name
                ?? $user->departmentOffices->first()?->name
                ?? 'N/A';
            $category = $user->userCategories->first()?->name ?? 'General';
            $designation = $employeeInfo?->payrollGroup?->payrollGroupType?->group_name ?? 'N/A';
            $scaleName = $employeeInfo?->payScale?->scale_name ?? 'N/A';
            $gradeName = $employeeInfo?->payrollGroup?->grade?->grade_name ?? 'N/A';

            // Match SalaryGenerateController: prefer the explicit employee-linked
            // owned bank account, not the first salary-flagged import row.
            $bankSelection = \App\Services\SalaryBankAccountResolver::resolve(
                (int) $user->id,
                $employeeInfo?->bank_account_id === null ? null : (int) $employeeInfo->bank_account_id,
                $user->bankAccounts->all()
            );
            $bankAccount = $user->bankAccounts->firstWhere('id', $bankSelection['selected_id']);
            if ($reportType === 'Provisional Bank Advice' && $bankSelection['errors']) {
                return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                    'BANK_ACCOUNT_LINK_INVALID', 'employee_infos.bank_account_id',
                    implode(', ', $bankSelection['errors']), 'Review employee-linked bank account');
            }
            $bankAccountNo = $bankAccount?->account_no ?? 'N/A';
            $bankAddress = $bankAccount?->address ?? ($bankAccount?->bank_name ?? 'N/A');
            $phone = $user->phoneNumbers->first()?->phoneNumber ?? 'N/A';

            // Extract basic pay from employeeInfo or grade min
            $basicPay = 0.0;
            if ($employeeInfo) {
                $rawAdditions = is_string($employeeInfo->additionObjects)
                    ? json_decode($employeeInfo->additionObjects, true)
                    : ($employeeInfo->additionObjects ?? []);
                if (is_array($rawAdditions)) {
                    foreach ($rawAdditions as $item) {
                        $name = strtolower($item['name'] ?? $item['payroll_component_type']['name'] ?? '');
                        if (str_contains($name, 'basic')) {
                            $basicPay = (float) ($item['amount'] ?? 0);
                        }
                    }
                }
            }
            if ($basicPay == 0 && $employeeInfo?->payrollGroup?->grade) {
                $basicPay = (float) ($employeeInfo->payrollGroup->grade->min ?? 0);
            }

            // Bonus Report transformation
            if ($isBonusReport) {
                $bonusRecord = $user->bonusGenerates->first();
                $isGenerated = !is_null($bonusRecord);

                $allowances = [];
                $deductions = [];
                $totalAllowance = 0.0;
                $totalDeduction = 0.0;
                $taxDeduction = 0.0;
                $netBonus = 0.0;
                $bonusTitle = $bonusRecord?->bonus_title
                    ?: ($employeeInfo?->bonusGroup?->name ?: 'Festival Bonus');

                if ($isGenerated) {
                    $totalAllowance = (float) $bonusRecord->totalAllowance;
                    $totalDeduction = (float) $bonusRecord->totalDeduction;
                    $taxDeduction = (float) $bonusRecord->taxDeduction;
                    $netBonus = (float) $bonusRecord->netBonus;

                    $rawAllowances = is_string($bonusRecord->bonusAllowanceCalcObject)
                        ? json_decode($bonusRecord->bonusAllowanceCalcObject, true)
                        : ($bonusRecord->bonusAllowanceCalcObject ?? []);
                    $rawDeductions = is_string($bonusRecord->bonusDeductionCalcObject)
                        ? json_decode($bonusRecord->bonusDeductionCalcObject, true)
                        : ($bonusRecord->bonusDeductionCalcObject ?? []);

                    $allowances = is_array($rawAllowances) ? $rawAllowances : [];
                    $deductions = is_array($rawDeductions) ? $rawDeductions : [];
                } else {
                    if ($employeeInfo) {
                        $rawAdditions = is_string($employeeInfo->bonusAdditionObjects)
                            ? json_decode($employeeInfo->bonusAdditionObjects, true)
                            : ($employeeInfo->bonusAdditionObjects ?? []);
                        $rawSubtractions = is_string($employeeInfo->bonusSubstractionObjects)
                            ? json_decode($employeeInfo->bonusSubstractionObjects, true)
                            : ($employeeInfo->bonusSubstractionObjects ?? []);

                        if (empty($rawAdditions) && empty($rawSubtractions) && $employeeInfo->bonusGroup) {
                            $rawAdditions = $employeeInfo->bonusGroup->bonusAllowanceObjects ?: [];
                            $rawSubtractions = $employeeInfo->bonusGroup->bonusDeductionObjects ?: [];
                        }

                        $allowances = is_array($rawAdditions) ? $rawAdditions : [];
                        $deductions = is_array($rawSubtractions) ? $rawSubtractions : [];

                        foreach ($allowances as $item) {
                            $calcType = strtolower($item['calcType'] ?? 'fixed');
                            $fromBasic = !empty($item['fromBasic']);
                            $rawAmt = (float) ($item['amount'] ?? 0);
                            $amt = ($calcType === 'percentage' && $fromBasic)
                                ? ($basicPay * ($rawAmt / 100.0))
                                : (($calcType === 'percentage') ? ($basicPay * ($rawAmt / 100.0)) : $rawAmt);
                            $totalAllowance += $amt;
                        }

                        foreach ($deductions as $item) {
                            $calcType = strtolower($item['calcType'] ?? 'fixed');
                            $fromBasic = !empty($item['fromBasic']);
                            $rawAmt = (float) ($item['amount'] ?? 0);
                            $amt = ($calcType === 'percentage' && $fromBasic)
                                ? ($basicPay * ($rawAmt / 100.0))
                                : (($calcType === 'percentage') ? ($basicPay * ($rawAmt / 100.0)) : $rawAmt);
                            $totalDeduction += $amt;
                            $name = strtolower($item['name'] ?? $item['display_name'] ?? '');
                            if (str_contains($name, 'tax') || !empty($item['isTaxable'])) {
                                $taxDeduction += $amt;
                            }
                        }
                    }
                    $netBonus = $totalAllowance - $totalDeduction;
                }

                if (empty($allowances) && $totalAllowance > 0) {
                    $allowances = [
                        [
                            'name' => $bonusTitle,
                            'amount' => $totalAllowance,
                            'calculated_amount' => $totalAllowance,
                        ]
                    ];
                }

                return [
                    'sl' => $index + 1,
                    'user_id' => $user->id,
                    'bonus_generate_id' => $bonusRecord?->id,
                    'employee_code' => $bonusRecord?->employeeCode ?? $employeeInfo?->employeeCode ?? (string) (10000 + $user->id),
                    'name' => $bonusRecord?->name ?? $user->name,
                    'email' => $user->email,
                    'gender' => $bonusRecord?->gender ?? $user->gender,
                    'religion' => $bonusRecord?->religion ?? $user->religion?->religion ?? 'N/A',
                    'designation' => $bonusRecord?->designation ?? $designation,
                    'department' => $dept,
                    'user_category' => $category,
                    'pay_scale' => $bonusRecord?->payScale ?? $scaleName,
                    'grade' => $bonusRecord?->grade ?? $gradeName,
                    'bank_account_no' => $bonusRecord?->bankAccountNo ?? $bankAccountNo,
                    'bank_address' => $bonusRecord?->bankAddress ?? $bankAddress,
                    'phone' => $bonusRecord?->employeePhoneNumber ?? $phone,
                    'joining_date' => $bonusRecord?->joiningDate?->format('Y-m-d') ?? $user->joiningDate?->joining_date ?? 'N/A',
                    'month_id' => $monthId,
                    'year' => $year,
                    'is_generated' => $isGenerated,
                    'bill_status' => $isGenerated ? 'generated' : 'not generated',
                    'review_status' => $bonusRecord?->reviewStatus ?? 'pending',
                    'bonus_title' => $bonusTitle,
                    'bonus_group' => $employeeInfo?->bonusGroup?->name ?? 'Unassigned',
                    'basic_pay' => $basicPay,
                    'total_allowance' => $totalAllowance,
                    'total_deduction' => $totalDeduction,
                    'tax_deduction' => $taxDeduction,
                    'gpf_deduction' => 0.0,
                    'salary_total' => $netBonus,
                    'net_bonus' => $netBonus,
                    'bonus_generation_date' => $bonusRecord?->bonusGenerationDate?->format('Y-m-d'),
                    'allowance_items' => $allowances,
                    'deduction_items' => $deductions,
                    'remarks' => $bonusRecord?->remarks,
                ];
            }

            // November 2026+ Salary Summary excludes pre-joining staff and reads
            // ungenerated previews from MonthlySalarySetupService (including Revenue Stamp).
            if ($reportType === 'Salary Summary' && $isNov2026Plus) {
                if (SalaryGenerationGuards::joinedAfterPeriodEnd($user->joiningDate?->joining_date, $year, $monthId)) {
                    return null;
                }
                if (!$user->salaryGenerates->count() && isset($novSummarySetups[$user->id])) {
                    $setup = $novSummarySetups[$user->id];
                    $allowances = [];
                    $deductions = [];
                    $taxDed = 0.0;
                    $gpfDed = 0.0;

                    foreach (($setup['allowances'] ?? []) as $a) {
                        $curAmt = round((float) ($a['current_amount'] ?? 0.0), 2);
                        $arrAmt = round((float) ($a['arrear_amount'] ?? 0.0), 2);
                        if (abs($curAmt) >= 0.005) {
                            $allowances[] = [
                                'name' => (string) ($a['name'] ?? 'Allowance'),
                                'amount' => $curAmt,
                                'calculated_amount' => $curAmt,
                            ];
                        }
                        if (abs($arrAmt) >= 0.005) {
                            $allowances[] = [
                                'name' => (string) ($a['name'] ?? 'Allowance').' (Arrear)',
                                'amount' => $arrAmt,
                                'calculated_amount' => $arrAmt,
                                'arrear_phase5' => true,
                            ];
                        }
                    }
                    foreach (($setup['deductions'] ?? []) as $d) {
                        $name = (string) ($d['name'] ?? 'Deduction');
                        $curAmt = round((float) ($d['current_amount'] ?? 0.0), 2);
                        $arrAmt = round((float) ($d['arrear_amount'] ?? 0.0), 2);
                        if (abs($curAmt) >= 0.005) {
                            $deductions[] = [
                                'name' => $name,
                                'amount' => $curAmt,
                                'calculated_amount' => $curAmt,
                            ];
                            $lower = strtolower($name);
                            if (str_contains($lower, 'tax')) {
                                $taxDed = round($taxDed + $curAmt, 2);
                            } elseif (str_contains($lower, 'gpf') || str_contains($lower, 'provident')) {
                                $gpfDed = round($gpfDed + $curAmt, 2);
                            }
                        }
                        if (abs($arrAmt) >= 0.005) {
                            $deductions[] = [
                                'name' => $name.' (Arrear)',
                                'amount' => $arrAmt,
                                'calculated_amount' => $arrAmt,
                                'arrear_phase5' => true,
                            ];
                        }
                    }

                    return [
                        'sl' => $index + 1,
                        'user_id' => $user->id,
                        'employee_code' => $employeeInfo?->employeeCode ?? (string) (10000 + $user->id),
                        'name' => $user->name,
                        'designation' => $designation,
                        'department' => $dept,
                        'user_category' => $category,
                        'pay_scale' => (string) ($setup['pay_scale'] ?? $scaleName),
                        'grade' => (string) ($setup['grade'] ?? $gradeName),
                        'bank_account_no' => $bankAccountNo,
                        'bank_address' => $bankAddress,
                        'month_id' => $monthId,
                        'year' => $year,
                        'is_generated' => false,
                        'bill_status' => 'not generated',
                        'basic_pay' => round((float) ($setup['basic_pay'] ?? 0.0), 2),
                        'total_allowance' => round((float) ($setup['total_allowances'] ?? 0.0), 2),
                        'total_deduction' => round((float) ($setup['total_deductions'] ?? 0.0), 2),
                        'tax_deduction' => $taxDed,
                        'gpf_deduction' => $gpfDed,
                        'salary_total' => round((float) ($setup['net_payable'] ?? 0.0), 2),
                        'allowance_items' => $allowances,
                        'deduction_items' => $deductions,
                        'arrear_unresolved' => false,
                        'calculation_version_id' => null,
                        'calculation_status' => 'monthly_setup_preview',
                    ];
                }
            }

            // October review reports must use persisted monthly calculator amounts,
            // not the employee profile's unrelated designation defaults.
            if (in_array($reportType, ['Salary Summary', 'Salary Certificate'], true) && !$user->salaryGenerates->count()) {
                $snapshot = \Illuminate\Support\Facades\DB::table('salary_calculation_versions')
                    ->where('user_id', $user->id)->where('salary_year', $year)
                    ->where('salary_month', $monthId)->orderByDesc('version')->orderByDesc('id')->first();
                if ($snapshot) {
                    $result = json_decode((string) $snapshot->calculated_result, true) ?: [];
                    $arrear = json_decode((string) $snapshot->arrear_snapshot, true) ?: [];
                    $adds = is_array($result['allowances'] ?? null) ? $result['allowances'] : [];
                    $deds = is_array($result['deductions'] ?? null) ? $result['deductions'] : [];
                    $allowances = [];
                    $deductions = [];
                    foreach ($adds as $a) {
                        $allowances[] = ['name' => (string)($a['name'] ?? 'Allowance'),
                            'amount' => (float)($a['calculated_amount'] ?? 0),
                            'calculated_amount' => (float)($a['calculated_amount'] ?? 0)];
                    }
                    foreach ($deds as $d) {
                        $deductions[] = ['name' => (string)($d['name'] ?? 'Deduction'),
                            'amount' => (float)($d['calculated_amount'] ?? 0),
                            'calculated_amount' => (float)($d['calculated_amount'] ?? 0)];
                    }
                    $unknownArrear = !empty($arrear['unknown_lines']) || !is_numeric($arrear['net_arrear'] ?? null);
                    foreach (($arrear['rows'] ?? []) as $r) {
                        if (!is_array($r)) continue;
                        $value = $r['final_amount'] ?? null;
                        if (!is_numeric($value)) { $unknownArrear = true; continue; }
                        $code = (string)($r['code'] ?? '');
                        $title = trim((string)($r['title'] ?? $r['name'] ?? $code));
                        $titles = [
                            'BASIC_ARREAR_GROSS' => 'Bokeya Prapyo / Basic Arrear',
                            'BASIC_INCREMENT_ADJUSTMENT' => 'Basic Difference / Old Increment',
                            'SPECIAL_BENEFIT_RECOVERY' => 'Special Benefit Recovery',
                            'HOUSE_RENT_RECOVERY' => 'House Rent Difference',
                            'ADDITIONAL_GPF' => 'Additional Provident Fund',
                        ];
                        $title = $titles[$code] ?? ($title ?: 'Arrear component');
                        $item = ['name'=>$title, 'amount'=>(float)$value,
                            'calculated_amount'=>(float)$value,'arrear_phase5'=>true,
                            'arrear_code'=>$code];
                        if (($r['direction'] ?? '') === 'payable') $allowances[] = $item;
                        else $deductions[] = $item;
                    }
                    $regularGross = (float)($result['total_allowance'] ?? 0);
                    $regularDed = (float)($result['total_deduction'] ?? 0);
                    return [
                        'sl'=>$index+1,'user_id'=>$user->id,
                        'employee_code'=>$employeeInfo?->employeeCode ?? (string)(10000+$user->id),
                        'name'=>$user->name,'designation'=>$designation,'department'=>$dept,
                        'bank_account_no'=>$bankAccountNo,'bank_address'=>$bankAddress,
                        'month_id'=>$monthId,'year'=>$year,'is_generated'=>false,
                        'bill_status'=>'not generated','basic_pay'=>(float)($result['basic'] ?? 0),
                        'total_allowance'=>$regularGross + (float)($arrear['known_payable'] ?? 0),
                        'total_deduction'=>$regularDed + (float)($arrear['known_deduction'] ?? 0),
                        'salary_total'=>$unknownArrear ? null : round($regularGross-$regularDed+(float)$arrear['net_arrear'],2),
                        'allowance_items'=>$allowances,'deduction_items'=>$deductions,
                        'arrear_unresolved'=>$unknownArrear,'calculation_version_id'=>$snapshot->id,
                        'calculation_status'=>$snapshot->status,
                    ];
                }
            }

            if ($reportType === 'Salary Certificate' && !$user->salaryGenerates->count()) {
                return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                    'MISSING_SAVED_CALCULATION', 'salary_calculation_versions',
                    'Salary Certificate requires a saved salary calculation for the selected month.',
                    'Save the calculation in Salary Calculator');
            }

            // Regular Salary Report transformation
            // A Bank Advice line must correspond to exactly one frozen bill.
            // Never show estimated/profile salary for an ungenerated employee.
            if ($reportType === 'Bank Advice' && $user->salaryGenerates->count() !== 1) {
                abort(422, 'Bank Advice requires exactly one saved bill for employee '.$user->id.' in '.$year.'-'.$monthId.'.');
            }
            $provisionalVersion = null;
            $provisionalResult = null;
            $provisionalArrear = null;
            if ($reportType === 'Provisional Bank Advice' && !$useProvisionalSetupPreview) {
                $provisionalVersion = \Illuminate\Support\Facades\DB::table('salary_calculation_versions')
                    ->where('user_id', $user->id)->where('salary_year', $year)->where('salary_month', $monthId)
                    ->orderByDesc('version')->orderByDesc('id')->first();
                if (!$provisionalVersion) {
                    return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                        'MISSING_SAVED_CALCULATION', 'salary_calculation_versions',
                        'No saved monthly calculation was found.', 'Review saved salary calculation');
                }
                $provisionalResult = json_decode((string) ($provisionalVersion->calculated_result ?? ''), true);
                $provisionalArrear = json_decode((string) ($provisionalVersion->arrear_snapshot ?? ''), true);
            }
            $salaryRecord = $user->salaryGenerates->first();
            $isGenerated = !is_null($salaryRecord);
            if ($isGenerated) {
                // Bank Advice must use the exact frozen bank account on the bill,
                // not the first account currently flagged as salary after posting.
                $bankAccountNo = (string) $salaryRecord->bankAccountNo;
                $bankAddress = (string) $salaryRecord->bankAddress;
                $scaleName = (string) $salaryRecord->payScale;
                $gradeName = (string) $salaryRecord->grade;
                if ($reportType === 'Bank Advice') {
                    if (in_array(strtoupper(trim($bankAccountNo)), ['', 'N/A', 'STAMP'], true)) {
                        abort(422, 'Missing/placeholder bank account in saved bill for employee '.$user->id.'.');
                    }
                    foreach (['totalAllowance', 'totalDeduction', 'salaryTotal'] as $moneyField) {
                        if (!is_numeric($salaryRecord->{$moneyField})
                            || !is_finite((float) $salaryRecord->{$moneyField})) {
                            abort(422, 'Invalid saved bank-advice amount for employee '.$user->id.'.');
                        }
                    }
                    if (abs((float) $salaryRecord->totalAllowance - (float) $salaryRecord->totalDeduction
                        - (float) $salaryRecord->salaryTotal) > 0.011) {
                        abort(422, 'Saved gross/deductions/net mismatch for employee '.$user->id.'.');
                    }
                }
            }

            // Allowances & Deductions
            $allowances = [];
            $deductions = [];
            $totalAllowance = 0.0;
            $totalDeduction = 0.0;
            $taxDeduction = 0.0;
            $gpfDeduction = 0.0;
            $basicPay = 0.0;

            if ($isGenerated) {
                $totalAllowance = (float) $salaryRecord->totalAllowance;
                $totalDeduction = (float) $salaryRecord->totalDeduction;
                $taxDeduction = (float) $salaryRecord->taxDeduction;
                $gpfDeduction = (float) $salaryRecord->gpfDeduction;
                $salaryTotal = (float) $salaryRecord->salaryTotal;

                $rawAllowances = is_string($salaryRecord->salaryAllowanceCalcObject)
                    ? json_decode($salaryRecord->salaryAllowanceCalcObject, true)
                    : ($salaryRecord->salaryAllowanceCalcObject ?? []);
                $rawDeductions = is_string($salaryRecord->salaryDeductionCalcObject)
                    ? json_decode($salaryRecord->salaryDeductionCalcObject, true)
                    : ($salaryRecord->salaryDeductionCalcObject ?? []);

                $allowances = is_array($rawAllowances) ? $rawAllowances : [];
                $deductions = is_array($rawDeductions) ? $rawDeductions : [];

                if ($isNov2026Plus && $reportType === 'Salary Summary') {
                    $allowances = $this->summaryComponentRows($allowances);
                    $deductions = $this->summaryComponentRows($deductions);
                }

                // Historical reports may only show the frozen saved Basic.
                // A percentage rate is not a Basic amount; do not recompute from
                // today's employee profile or a current Grade minimum.
                $basicPay = null;
                foreach ($allowances as $item) {
                    $name = strtolower((string) ($item['name'] ?? $item['payroll_component_type']['name'] ?? ''));
                    // Canonical Basic Pay identity: matches "basic" but never an
                    // arrear/difference/increment component (Step 3B-FIX).
                    if (preg_match('/\bbasic\b/i', $name)
                        && !preg_match('/\barrear\b|\bdifference\b|\bold increment\b/i', $name)) {
                        $raw = $item['calculated_amount'] ?? (strtolower((string)($item['calcType'] ?? 'fixed')) === 'percentage'
                            ? null : ($item['amount'] ?? null));
                        if (is_numeric($raw)) $basicPay = (float) $raw;
                    }
                }
            } else {
                // Parse estimated components from employeeInfo
                if ($employeeInfo) {
                    $rawAdditions = is_string($employeeInfo->additionObjects)
                        ? json_decode($employeeInfo->additionObjects, true)
                        : ($employeeInfo->additionObjects ?? []);
                    $rawSubtractions = is_string($employeeInfo->substractionObjects)
                        ? json_decode($employeeInfo->substractionObjects, true)
                        : ($employeeInfo->substractionObjects ?? []);

                    $allowances = is_array($rawAdditions) ? $rawAdditions : [];
                    $deductions = is_array($rawSubtractions) ? $rawSubtractions : [];

                    foreach ($allowances as $item) {
                        $amt = (float) ($item['amount'] ?? 0);
                        $totalAllowance += $amt;
                        $name = strtolower($item['name'] ?? $item['payroll_component_type']['name'] ?? '');
                        if (str_contains($name, 'basic')) {
                            $basicPay = $amt;
                        }
                    }

                    foreach ($deductions as $item) {
                        $amt = (float) ($item['amount'] ?? 0);
                        $totalDeduction += $amt;
                        $name = strtolower($item['name'] ?? $item['payroll_component_type']['name'] ?? '');
                        if (str_contains($name, 'tax')) {
                            $taxDeduction += $amt;
                        } elseif (str_contains($name, 'gpf') || str_contains($name, 'provident')) {
                            $gpfDeduction += $amt;
                        }
                    }
                }
                $salaryTotal = $totalAllowance - $totalDeduction;
            }

            if (!$isGenerated && $basicPay == 0 && $employeeInfo?->payrollGroup?->grade) {
                $basicPay = (float) ($employeeInfo->payrollGroup->grade->min ?? 0);
            }

            // Provisional advice uses SAVED calculations when available. For mutable months
            // (2026-11+) with zero saved snapshots and zero posted salary_generates rows,
            // fall back to live MonthlySalarySetupService estimation previews.
            if ($reportType === 'Provisional Bank Advice') {
                if ($useProvisionalSetupPreview) {
                    $setup = $novSummarySetups[$user->id] ?? null;
                    if (!is_array($setup)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'MISSING_SETUP_PREVIEW', 'monthly_salary_setup',
                            'No live monthly salary setup preview was found.', 'Review monthly salary setup');
                    }
                    if (!$bankAccountNo || in_array(strtoupper(trim((string) $bankAccountNo)), ['N/A', 'STAMP', 'PENDING ACCOUNT'], true)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_SALARY_BANK_ACCOUNT', 'employee_infos.bank_account_id',
                            'The linked salary bank account is missing or a placeholder.', 'Review employee-linked bank account');
                    }
                    $netPayable = $setup['net_payable'] ?? null;
                    if (!is_numeric($netPayable) || !is_finite((float) $netPayable) || (float) $netPayable < 0) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_FINAL_NET', 'monthly_salary_setup.net_payable',
                            'Preview net payable salary is missing, negative, or invalid.', 'Review monthly salary setup');
                    }

                    $allowances = [];
                    $deductions = [];
                    $taxDeduction = 0.0;
                    $gpfDeduction = 0.0;
                    foreach (($setup['allowances'] ?? []) as $a) {
                        $curAmt = round((float) ($a['current_amount'] ?? 0.0), 2);
                        $arrAmt = round((float) ($a['arrear_amount'] ?? 0.0), 2);
                        if (abs($curAmt) >= 0.005) {
                            $allowances[] = [
                                'name' => (string) ($a['name'] ?? 'Allowance'),
                                'amount' => $curAmt,
                                'calculated_amount' => $curAmt,
                            ];
                        }
                        if (abs($arrAmt) >= 0.005) {
                            $allowances[] = [
                                'name' => (string) ($a['name'] ?? 'Allowance').' (Arrear)',
                                'amount' => $arrAmt,
                                'calculated_amount' => $arrAmt,
                                'monthly_arrear' => true,
                            ];
                        }
                    }
                    foreach (($setup['deductions'] ?? []) as $d) {
                        $name = (string) ($d['name'] ?? 'Deduction');
                        $curAmt = round((float) ($d['current_amount'] ?? 0.0), 2);
                        $arrAmt = round((float) ($d['arrear_amount'] ?? 0.0), 2);
                        if (abs($curAmt) >= 0.005) {
                            $deductions[] = [
                                'name' => $name,
                                'amount' => $curAmt,
                                'calculated_amount' => $curAmt,
                            ];
                            $lower = strtolower($name);
                            if (str_contains($lower, 'tax')) {
                                $taxDeduction = round($taxDeduction + $curAmt, 2);
                            } elseif (str_contains($lower, 'gpf') || str_contains($lower, 'provident')) {
                                $gpfDeduction = round($gpfDeduction + $curAmt, 2);
                            }
                        }
                        if (abs($arrAmt) >= 0.005) {
                            $deductions[] = [
                                'name' => $name.' (Arrear)',
                                'amount' => $arrAmt,
                                'calculated_amount' => $arrAmt,
                                'monthly_arrear' => true,
                            ];
                        }
                    }

                    $scaleName = (string) ($setup['pay_scale'] ?? $scaleName);
                    $gradeName = (string) ($setup['grade'] ?? $gradeName);
                    $basicPay = round((float) ($setup['basic_pay'] ?? 0.0), 2);
                    $totalAllowance = round((float) ($setup['total_allowances'] ?? 0.0), 2);
                    $totalDeduction = round((float) ($setup['total_deductions'] ?? 0.0), 2);
                    $salaryTotal = round((float) $netPayable, 2);
                } else {
                    $regularNet = $provisionalResult['net_salary'] ?? null;
                    $arrearNet = $provisionalArrear['net_arrear'] ?? null;
                    if (!empty($provisionalArrear['unknown_lines'])) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'UNVERIFIED_ARREAR', 'salary_calculation_versions.arrear_snapshot.unknown_lines',
                            'Arrear has unresolved source entries.', 'Review arrear source in Salary Calculator');
                    }
                    if (!is_numeric($regularNet) || !is_finite((float) $regularNet)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_REGULAR_NET', 'salary_calculation_versions.calculated_result.net_salary',
                            'Saved regular net salary is missing or invalid.', 'Review saved salary calculation');
                    }
                    if (!is_numeric($arrearNet) || !is_finite((float) $arrearNet)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_ARREAR_NET', 'salary_calculation_versions.arrear_snapshot.net_arrear',
                            'Saved net arrear is missing or invalid.', 'Review arrear source in Salary Calculator');
                    }
                    if (!$bankAccountNo || in_array(strtoupper(trim((string) $bankAccountNo)), ['N/A', 'STAMP', 'PENDING ACCOUNT'], true)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_SALARY_BANK_ACCOUNT', 'employee_infos.bank_account_id',
                            'The linked salary bank account is missing or a placeholder.', 'Review employee-linked bank account');
                    }
                    $salaryTotal = round((float) $regularNet + (float) $arrearNet, 2);
                    if ($salaryTotal < 0 || !is_finite($salaryTotal)) {
                        return $this->excludeProvisionalRow($user, $employeeInfo, $exclusions,
                            'INVALID_FINAL_NET', 'calculated_result.net_salary + arrear_snapshot.net_arrear',
                            'Final net salary is negative or invalid.', 'Review salary calculation');
                    }
                    $totalDeduction = (float) ($provisionalResult['total_deduction'] ?? 0)
                        + (float) ($provisionalArrear['known_deduction'] ?? 0);
                    $totalAllowance = $salaryTotal + $totalDeduction;
                    $basicPay = (float) ($provisionalResult['basic'] ?? 0);
                    $gpfDeduction = (float) ($provisionalResult['gpf_deduction'] ?? 0);
                }
            }

            // Arrear components are embedded in the posted salary bill. Keep the
            // regular and supplemental GPF ledgers distinct in reporting.
            $isArrear = static fn ($item) => isset($item['arrear_snapshot_id'])
                || !empty($item['arrear_phase5']) || !empty($item['monthly_arrear']);
            $arrearAllowances = array_values(array_filter($allowances, $isArrear));
            $arrearDeductions = array_values(array_filter($deductions, $isArrear));
            $arrearAddTotal = array_sum(array_map(fn ($item) => (float) ($item['calculated_amount'] ?? 0), $arrearAllowances));
            $arrearDedTotal = array_sum(array_map(fn ($item) => (float) ($item['calculated_amount'] ?? 0), $arrearDeductions));
            $arrearGpfTotal = array_sum(array_map(fn ($item) => strtolower((string)($item['arrear_code'] ?? '')) === 'additional_gpf'
                ? (($item['component_type'] ?? '') === 'deduction' ? 1 : -1) * (float) ($item['calculated_amount'] ?? 0) : 0,
                array_merge($arrearAllowances, $arrearDeductions)));
            $gpfRecord = $user->generalProvidentFunds->first();
            $gpfClosing = $gpfRecord ? (float) $gpfRecord->closingAmount : $gpfDeduction;
            $gpfOpening = $gpfRecord ? (float) $gpfRecord->openingBalance : 0.0;
            $gpfInterest = $gpfRecord ? (float) $gpfRecord->interestAmount : 0.0;
            $gpfNet = $gpfRecord ? (float) $gpfRecord->netDeposit : $gpfDeduction;
            $fixationData=null;
            if (!$isBonusReport && $reportType === 'Salary Fixation Report') {
                // Prefer immutable approved evidence; otherwise report a clearly
                // provisional saved/current calculation. Reporting never approves,
                // saves or posts any salary/arrear/GPF transactions.
                $fix = \Illuminate\Support\Facades\DB::table('salary_fixations')
                    ->where('user_id', $user->id)->orderByDesc('id')->first();
                $approved = $fix && $fix->status === 'approved' && $fix->approved_at !== null;
                $prepared = $fix ? json_decode((string) ($fix->prepared_data ?? ''), true) : null;
                $prepared = is_array($prepared) && $prepared ? $prepared : null;
                if (!$prepared) {
                    // A rejected/stale snapshot should never silently become a new
                    // approved financial value. Fresh estimates are unverified.
                    try {
                        $prepared = app(\App\Services\SalaryFixationService::class)->prepare($user);
                    } catch (\Throwable $error) {
                        \Illuminate\Support\Facades\Log::warning('Fixation report preparation failed',
                            ['user_id'=>$user->id, 'error'=>$error->getMessage()]);
                        $prepared = [];
                    }
                }
                $calc = is_array($prepared['calculation'] ?? null) ? $prepared['calculation'] : [];
                $gradeNumber = (int) ($approved ? ($fix->grade_number ?? 0) : ($prepared['grade'] ?? 0));
                $scale = config('kau_fixation_2026.'.$gradeNumber, []);
                $schedules = [];
                if ($approved) {
                    $schedules = \Illuminate\Support\Facades\DB::table('salary_fixation_pay_schedules')
                        ->where('salary_fixation_id', $fix->id)->orderBy('effective_date')
                        ->get(['effective_date','payable_basic','grade_number'])
                        ->map(fn ($v)=>['effective_date'=>$v->effective_date,'basic'=>(float)$v->payable_basic,
                            'grade'=>(int)$v->grade_number])->all();
                } elseif ($calc) {
                    foreach (['2026-07-01'=>'phase_2026_07', '2027-01-01'=>'phase_2027_01',
                        '2027-07-01'=>'phase_2027_07'] as $date=>$key) {
                        if (isset($calc[$key]) && is_numeric($calc[$key])) {
                            $schedules[] = ['effective_date'=>$date,'basic'=>(float)$calc[$key],
                                'grade'=>$gradeNumber];
                        }
                    }
                }
                $fixationData = [
                    'id'=>$fix->id ?? null,
                    'old_basic'=>isset($prepared['basic']) && is_numeric($prepared['basic'])
                        ? (float)$prepared['basic'] : ($approved && isset($fix->old_basic) ? (float)$fix->old_basic : null),
                    'grade'=>$gradeNumber ?: null,
                    'status'=>$approved ? 'approved' : 'provisional',
                    'ready'=>$approved && (bool)($prepared['ready'] ?? false),
                    'source_status'=>$fix->status ?? 'unsaved',
                    'approved_at'=>$approved ? $fix->approved_at : null,
                    'stages'=>$schedules,
                    'original_pdf_url'=>$fix && is_array(json_decode((string)($fix->prepared_data ?? ''), true))
                        ? route('salary-fixation.admin-print', ['salaryFixation'=>$fix->id])
                        : route('salary-fixation.preview', ['user'=>$user->id]),
                    'old_scale_min'=>$scale['init2015'] ?? null,
                    'old_scale_max'=>$scale['max2015'] ?? null,
                    'new_scale_min'=>$scale['init2026'] ?? null,
                    'new_scale_max'=>$scale['max2026'] ?? null,
                    'fitment_basic'=>$calc['fitment_basic'] ?? null,
                    'increment_2026'=>$calc['increment_2026'] ?? null,
                    'increment_2027'=>$calc['increment_2027'] ?? null,
                    'first_stage_basic'=>$calc['phase_2027_07_before_increment'] ?? null,
                    'rate_2026'=>$calc['rate_2026'] ?? null,
                    'rate_2027'=>$calc['rate_2027'] ?? null,
                    'source_sha256'=>$approved ? ($fix->source_sha256 ?? null) : ($prepared['source_sha256'] ?? null),
                    'warnings'=>$prepared['warnings'] ?? [],
                    'blockers'=>$prepared['blockers'] ?? [],
                ];
            }
            $phase5SupplementaryGpf = 0.0;
            if ($isGenerated && \Illuminate\Support\Facades\Schema::hasTable('salary_bill_arrear_gpf_entries')) {
                $phase5SupplementaryGpf = (float)\Illuminate\Support\Facades\DB::table('salary_bill_arrear_gpf_entries')
                    ->where('salary_generate_id',$salaryRecord->id)->whereNull('reverses_entry_id')
                    ->sum('signed_amount');
            }

            return [
                'sl' => $index + 1,
                'user_id' => $user->id,
                'employee_code' => $employeeInfo?->employeeCode ?? (string) (10000 + $user->id),
                'name' => $user->name,
                'email' => $user->email,
                'gender' => $user->gender,
                'religion' => $user->religion?->religion ?? 'N/A',
                'designation' => $designation,
                'department' => $dept,
                'user_category' => $category,
                'pay_scale' => $scaleName,
                'grade' => $gradeName,
                'bank_account_no' => $bankAccountNo,
                'bank_address' => $bankAddress,
                'bank_routing_no' => $bankAccount?->routing_no ?? null,
                'bank_warnings' => $bankSelection['warnings'],
                'phone' => $phone,
                'joining_date' => $user->joiningDate?->joining_date ?? 'N/A',
                'month_id' => $monthId,
                'year' => $year,
                'is_generated' => $isGenerated,
                'bill_status' => $isGenerated ? 'generated' : 'not generated',
                'review_status' => $salaryRecord?->reviewStatus ?? 'pending',
                'basic_pay' => $basicPay,
                'total_allowance' => $totalAllowance,
                'total_deduction' => $totalDeduction,
                'tax_deduction' => $taxDeduction,
                'gpf_deduction' => $gpfDeduction,
                'regular_gpf_deduction' => round($gpfDeduction, 2),
                'arrear_gpf_adjustment' => round($arrearGpfTotal, 2),
                'arrear_additions' => round($arrearAddTotal, 2),
                'arrear_deductions' => round($arrearDedTotal, 2),
                'arrear_net' => round($arrearAddTotal - $arrearDedTotal, 2),
                'gpf_closing_balance' => $gpfClosing,
                'phase5_supplementary_gpf_journal' => $phase5SupplementaryGpf,
                'fixation_report' => $fixationData,
                'gpf_opening_balance' => $gpfOpening,
                'gpf_interest_amount' => $gpfInterest,
                'gpf_net_deposit' => $gpfNet,
                'gpf_is_settled' => (bool) ($gpfRecord?->isSettled ?? false),
                'salary_total' => $salaryTotal,
                'provisional' => $reportType === 'Provisional Bank Advice',
                'calculation_version_id' => $provisionalVersion->id ?? null,
                'calculation_status' => $useProvisionalSetupPreview ? 'monthly_setup_preview' : ($provisionalVersion->status ?? null),
                'salary_generation_date' => $salaryRecord?->salaryGenerationDate?->format('Y-m-d'),
                'allowance_items' => $allowances,
                'deduction_items' => $deductions,
            ];
        })->filter(fn ($row) => $row !== null)->values();
    }


    /** Present saved monthly splits in the same row format as the Summary preview. */
    private function summaryComponentRows(array $items): array
    {
        $rows = [];
        foreach ($items as $item) {
            if (!isset($item['current_amount'], $item['arrear_amount'])) {
                $rows[] = $item;
                continue;
            }

            $name = $item['name'] ?? $item['payroll_component_type']['name'] ?? 'Component';
            $current = $item['current_amount'];
            $arrear = $item['arrear_amount'];
            if (abs($current) >= 0.005) {
                $rows[] = ['name' => $name, 'amount' => $current, 'calculated_amount' => $current];
            }
            if (abs($arrear) >= 0.005) {
                $rows[] = [
                    'name' => $name.' (Arrear)',
                    'amount' => $arrear,
                    'calculated_amount' => $arrear,
                    'monthly_arrear' => true,
                ];
            }
        }

        return $rows;
    }

    /** Store a readable exclusion without inventing any missing salary amount. */
    private function excludeProvisionalRow($user, $employeeInfo, ?array &$exclusions,
        string $code, string $field, string $reason, string $action): ?array
    {
        $exclusions[] = [
            'user_id' => (int) $user->id,
            'employee_code' => (string) ($employeeInfo?->employeeCode ?? ''),
            'name' => (string) $user->name,
            'reason_code' => $code,
            'source_field' => $field,
            'reason' => $reason,
            'correction_action' => $action,
            'correction_url' => str_starts_with($code, 'INVALID_SALARY_BANK') || $code === 'BANK_ACCOUNT_LINK_INVALID'
                ? route('employees.edit', ['search' => (string) ($employeeInfo?->employeeCode ?? '')])
                : route('salary-calculator.show', ['user' => $user->id]),
        ];
        return null;
    }

    /**
     * Bound the values already used by the report templates, not profile defaults.
     * Missing/unknown monetary values are excluded rather than treated as zero.
     */
    private function reportAmountRanges($rows): array
    {
        $fields = ['basic' => 'basic_pay', 'gross' => 'total_allowance', 'net' => 'salary_total'];
        $ranges = [];
        foreach ($fields as $label => $field) {
            $values = $rows->pluck($field)->filter(fn ($value) => is_numeric($value)
                && is_finite((float) $value))->map(fn ($value) => (float) $value);
            $ranges[$label] = [
                'min' => $values->isEmpty() ? 0 : $values->min(),
                'max' => $values->isEmpty() ? 0 : $values->max(),
                'available' => $values->count(),
            ];
        }
        return $ranges;
    }

    /** Inclusive server-side amount filtering for page totals and all exports. */
    private function filterReportAmounts($rows, array $amountFilters)
    {
        if (!$amountFilters) return $rows;
        $fields = ['basic' => 'basic_pay', 'gross' => 'total_allowance', 'net' => 'salary_total'];
        return $rows->filter(function ($row) use ($fields, $amountFilters) {
            foreach ($fields as $label => $field) {
                $min = $amountFilters[$label.'Min'] ?? null;
                $max = $amountFilters[$label.'Max'] ?? null;
                if ($min === null && $max === null) continue;
                $value = $row[$field] ?? null;
                if (!is_numeric($value) || !is_finite((float) $value)) return false;
                if ($min !== null && (float) $value < (float) $min) return false;
                if ($max !== null && (float) $value > (float) $max) return false;
            }
            return true;
        })->values();
    }

    /**
     * Calculate summary aggregates for report, including exact 2-decimal
     * totals and Revenue Stamp count vs. payable salary bill count.
     */
    private function calculateSummary($items)
    {
        $totalRecords = $items->count();
        $totalAllowance = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $totalTax = 0.0;
        $totalGpf = 0.0;
        $payableBillCount = 0;
        $revenueStampCount = 0;
        $revenueStampAmount = 0.0;

        foreach ($items as $item) {
            $totalAllowance += (float) ($item['total_allowance'] ?? 0);
            $totalDeduction += (float) ($item['total_deduction'] ?? 0);
            $net = $item['salary_total'] ?? null;
            if (is_numeric($net) && is_finite((float) $net)) {
                $totalNet += (float) $net;
                if ((float) $net > 0.0) {
                    $payableBillCount++;
                }
            }
            $totalTax += (float) ($item['tax_deduction'] ?? 0);
            $totalGpf += (float) ($item['gpf_deduction'] ?? 0);

            $regularStampForBill = 0.0;
            foreach (($item['deduction_items'] ?? []) as $ded) {
                if (!is_array($ded)) {
                    continue;
                }
                if (!empty($ded['arrear_phase5']) || !empty($ded['arrear_snapshot_id'])) {
                    continue;
                }
                $name = strtolower(trim((string) ($ded['name'] ?? $ded['payroll_component_type']['name'] ?? '')));
                if (str_contains($name, 'arrear') || str_contains($name, 'difference')) {
                    continue;
                }
                if (str_contains($name, 'revenue stamp') || preg_match('/\bstamp\b/i', $name)) {
                    $rawAmt = $ded['calculated_amount'] ?? $ded['amount'] ?? 0;
                    if (is_numeric($rawAmt) && (float) $rawAmt > 0.0) {
                        $regularStampForBill += (float) $rawAmt;
                    }
                }
            }
            if ($regularStampForBill > 0.0) {
                $revenueStampCount++;
                $revenueStampAmount += $regularStampForBill;
            }
        }

        $totalAllowance = round($totalAllowance, 2);
        $totalDeduction = round($totalDeduction, 2);
        $totalNet = round($totalNet, 2);
        $totalTax = round($totalTax, 2);
        $totalGpf = round($totalGpf, 2);
        $revenueStampAmount = round($revenueStampAmount, 2);

        return [
            'total_records' => $totalRecords,
            'payable_bill_count' => $payableBillCount,
            'revenue_stamp_count' => $revenueStampCount,
            'revenue_stamp_amount' => $revenueStampAmount,
            'revenue_stamp_amount_formatted' => number_format($revenueStampAmount, 2, '.', ''),
            'revenue_stamp_matches_payable_bills' => $revenueStampCount === $payableBillCount,
            'total_allowance' => $totalAllowance,
            'total_allowance_formatted' => number_format($totalAllowance, 2, '.', ''),
            'total_deduction' => $totalDeduction,
            'total_deduction_formatted' => number_format($totalDeduction, 2, '.', ''),
            'total_net' => $totalNet,
            'total_net_formatted' => number_format($totalNet, 2, '.', ''),
            'total_tax' => $totalTax,
            'total_tax_formatted' => number_format($totalTax, 2, '.', ''),
            'total_gpf' => $totalGpf,
            'total_gpf_formatted' => number_format($totalGpf, 2, '.', ''),
        ];
    }
}
