<?php

namespace Tests\Feature;

use App\Exceptions\HistoricalSalaryImmutableException;
use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Services\BudgetCalculationService;
use App\Services\SalaryGenerationGuards;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class BudgetCalculationServiceTest extends TestCase
{
    private BudgetFiscalYear $fy;
    private BudgetCalculationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->buildSchema();
        (require database_path('migrations/2026_12_19_000001_create_budget_tables.php'))->up();
        (require database_path('migrations/2026_12_20_000001_upgrade_budget_dynamic_slices_and_policy.php'))->up();
        $this->seedBaseFixtures();

        $this->fy = BudgetFiscalYear::create([
            'code' => '2026-27',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'draft',
        ]);

        $this->service = app(BudgetCalculationService::class);
    }

    private function buildSchema(): void
    {
        Schema::create('pay_scales', function (Blueprint $t) {
            $t->id();
            $t->string('scale_name');
            $t->timestamps();
        });
        Schema::create('grades', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('pay_scale_id');
            $t->string('grade_name');
            $t->timestamps();
        });
        Schema::create('payroll_group_types', function (Blueprint $t) {
            $t->id();
            $t->string('group_name');
            $t->timestamps();
        });
        Schema::create('payroll_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('grade_id');
            $t->unsignedBigInteger('payroll_group_type_id')->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_component_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->boolean('isActive')->default(true);
            $t->timestamps();
        });
        Schema::create('joining_dates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->date('joining_date');
            $t->timestamps();
        });
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('joining_date_id')->nullable();
            $t->unsignedBigInteger('pay_scale_id')->nullable();
            $t->unsignedBigInteger('payroll_group_id')->nullable();
            $t->string('employeeCode');
            $t->string('jobStatus')->default('permanent');
            $t->boolean('holdIncrement')->default(false);
            $t->boolean('gpf_exempt')->default(false);
            $t->longText('additionObjects')->nullable();
            $t->longText('substractionObjects')->nullable();
            $t->timestamps();
        });
        Schema::create('salary_generates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('reviewStatus')->default('pending');
            $t->string('name')->default('');
            $t->string('age')->default('N/A');
            $t->string('gender')->default('N/A');
            $t->string('payScale')->default('');
            $t->string('grade')->default('');
            $t->string('designation')->default('');
            $t->string('employeeCode')->default('');
            $t->string('bankAccountNo')->default('');
            $t->string('bankAddress')->default('');
            $t->string('employeePhoneNumber')->default('');
            $t->date('joiningDate')->nullable();
            $t->date('salaryGenerationDate')->nullable();
            $t->string('monthId', 4);
            $t->unsignedSmallInteger('salaryGenerationYear');
            $t->longText('salaryAllowanceCalcObject')->nullable();
            $t->longText('salaryDeductionCalcObject')->nullable();
            $t->decimal('totalAllowance', 12, 2)->default(0);
            $t->decimal('totalDeduction', 12, 2)->default(0);
            $t->decimal('taxDeduction', 12, 2)->default(0);
            $t->decimal('gpfDeduction', 12, 2)->default(0);
            $t->decimal('salaryTotal', 12, 2)->default(0);
            $t->longText('bonusAllowanceCalcObject')->nullable();
            $t->longText('bonusDeductionCalcObject')->nullable();
            $t->decimal('bonusAllowance', 12, 2)->default(0);
            $t->decimal('bonusDeduction', 12, 2)->default(0);
            $t->decimal('bonusTaxDeduction', 12, 2)->default(0);
            $t->decimal('bonusTotal', 12, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('salary_fixations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('prepared_by')->default(1);
            $t->string('pay_scale_reference')->default('2026-SRO-347');
            $t->date('effective_date')->default('2026-07-01');
            $t->unsignedTinyInteger('grade_number');
            $t->string('source_type')->default('june_2026');
            $t->string('source_sha256')->default('hash');
            $t->decimal('old_basic', 14, 2);
            $t->decimal('personal_pay', 14, 2)->default(0);
            $t->json('calculation')->default('{}');
            $t->string('status')->default('approved');
            $t->timestamps();
        });
        Schema::create('salary_fixation_pay_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('salary_fixation_id');
            $t->unsignedBigInteger('user_id');
            $t->date('effective_date');
            $t->decimal('payable_basic', 14, 2);
            $t->unsignedTinyInteger('grade_number');
            $t->timestamps();
        });
    }

    private function seedBaseFixtures(): void
    {
        DB::table('pay_scales')->insert([
            ['id' => 1, 'scale_name' => 'Govt. Pay Scale 2015'],
            ['id' => 2, 'scale_name' => 'Govt. Pay Scale 2026'],
        ]);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 2, 'grade_name' => 'Grade 6'],
            ['id' => 2, 'pay_scale_id' => 1, 'grade_name' => 'Grade 12'],
        ]);
        DB::table('payroll_group_types')->insert([
            ['id' => 1, 'group_name' => 'Assistant Professor'],
            ['id' => 2, 'group_name' => 'Office Assistant'],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 1, 'payroll_group_type_id' => 1],
            ['id' => 2, 'grade_id' => 2, 'payroll_group_type_id' => 2],
        ]);
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'House Rent Allowance'],
            ['id' => 3, 'name' => 'Medical Allowance'],
            ['id' => 4, 'name' => 'Special Benefit'],
            ['id' => 5, 'name' => 'Education Allowance'],
            ['id' => 6, 'name' => 'Custom Research Allowance'],
        ]);
    }

    private function insertEmployee(
        int $userId,
        string $code,
        string $name,
        bool $isActive,
        int $payrollGroupId,
        string $jobStatus,
        bool $holdIncrement,
        ?string $joiningDate
    ): void {
        DB::table('users')->insert([
            'id' => $userId,
            'name' => $name,
            'email' => "emp_{$userId}@example.test",
            'isActive' => $isActive ? 1 : 0,
        ]);

        $jdId = null;
        if ($joiningDate !== null) {
            $jdId = DB::table('joining_dates')->insertGetId([
                'user_id' => $userId,
                'joining_date' => $joiningDate,
            ]);
        }

        DB::table('employee_infos')->insert([
            'user_id' => $userId,
            'joining_date_id' => $jdId,
            'pay_scale_id' => 2,
            'payroll_group_id' => $payrollGroupId,
            'employeeCode' => $code,
            'jobStatus' => $jobStatus,
            'holdIncrement' => $holdIncrement ? 1 : 0,
            'gpf_exempt' => $jobStatus === 'ad_hoc' ? 1 : 0,
            'additionObjects' => json_encode([]),
            'substractionObjects' => json_encode([]),
        ]);
    }

    private function insertFixation(int $userId, int $grade, float $oldBasic, float $jul26, float $jan27): void
    {
        $fixId = DB::table('salary_fixations')->insertGetId([
            'user_id' => $userId,
            'grade_number' => $grade,
            'old_basic' => $oldBasic,
            'status' => 'approved',
        ]);
        DB::table('salary_fixation_pay_schedules')->insert([
            [
                'salary_fixation_id' => $fixId,
                'user_id' => $userId,
                'effective_date' => '2026-07-01',
                'payable_basic' => $jul26,
                'grade_number' => $grade,
            ],
            [
                'salary_fixation_id' => $fixId,
                'user_id' => $userId,
                'effective_date' => '2027-01-01',
                'payable_basic' => $jan27,
                'grade_number' => $grade,
            ],
        ]);
    }

    private function insertSalaryBill(int $userId, int $year, string $month, string $grade, array $allowances): void
    {
        DB::table('salary_generates')->insert([
            'user_id' => $userId,
            'grade' => $grade,
            'salaryGenerationYear' => $year,
            'monthId' => $month,
            'salaryAllowanceCalcObject' => json_encode($allowances),
            'salaryDeductionCalcObject' => json_encode([]),
        ]);
    }

    public function test_extracts_pure_current_amount_from_workspace_and_posting_formats(): void
    {
        $typeNames = [
            1 => 'Basic Pay',
            2 => 'House Rent Allowance',
            3 => 'Medical Allowance',
            4 => 'Special Benefit',
            6 => 'Custom Research Allowance',
        ];

        // Shekhore-style workspace writer row: current_amount = 2646, arrear_amount = 2646, calculated_amount = 5292
        $workspacePayload = [
            [
                'payroll_component_type_id' => 1,
                'name' => 'Basic Pay',
                'calcType' => 'fixed',
                'amount' => 45000,
                'current_amount' => 45000,
                'arrear_amount' => 3000,
                'calculated_amount' => 48000,
                'component_type' => 'allowance',
            ],
            [
                'payroll_component_type_id' => 2,
                'name' => 'House Rent Allowance',
                'calcType' => 'fixed',
                'amount' => 20000,
                'current_amount' => 20000,
                'arrear_amount' => 2000,
                'calculated_amount' => 22000,
                'component_type' => 'allowance',
            ],
            [
                'payroll_component_type_id' => 4,
                'name' => 'Special Benefit',
                'calcType' => 'fixed',
                'amount' => 2646,
                'current_amount' => 2646,
                'arrear_amount' => 2646,
                'calculated_amount' => 5292,
                'component_type' => 'allowance',
            ],
        ];

        $workspaceExtracted = $this->service->extractCurrentAllowanceAmounts($workspacePayload, $typeNames);
        $this->assertSame(45000.0, $workspaceExtracted['basic']);
        $this->assertSame(20000.0, $workspaceExtracted['house_rent_allowance']);
        $this->assertSame(2646.0, $workspaceExtracted['special_benefit']);

        // Posting writer format: separate arrear row with arrear_monthly_adjustment = true
        $postingPayload = [
            [
                'payroll_component_type_id' => 1,
                'name' => 'Basic Pay',
                'calcType' => 'fixed',
                'amount' => 45000,
                'calculated_amount' => 45000,
            ],
            [
                'payroll_component_type_id' => 1,
                'name' => 'Basic Pay (Arrear)',
                'calcType' => 'fixed',
                'amount' => 3000,
                'calculated_amount' => 3000,
                'arrear_monthly_adjustment' => true,
                'monthly_adjustment_id' => 99,
            ],
            [
                'payroll_component_type_id' => 2,
                'name' => 'House Rent Allowance',
                'calcType' => 'fixed',
                'amount' => 20000,
                'calculated_amount' => 20000,
            ],
            [
                'payroll_component_type_id' => 2,
                'name' => 'House Rent Allowance (Arrear)',
                'calcType' => 'fixed',
                'amount' => 1500,
                'calculated_amount' => 1500,
                'arrear_phase5' => true,
            ],
        ];

        $postingExtracted = $this->service->extractCurrentAllowanceAmounts($postingPayload, $typeNames);
        $this->assertSame(45000.0, $postingExtracted['basic']);
        $this->assertSame(20000.0, $postingExtracted['house_rent_allowance']);
    }

    public function test_standard_employee_and_others_allowance_totals_and_inactive_excluded(): void
    {
        // Active standard employee (ID 101) — Recreation eligible in Aug 2026 (2020-08-15 + 6y = 2026-08-15 -> Slice 1 rate)
        $this->insertEmployee(101, '10001', 'Standard Teacher', true, 1, 'permanent', false, '2020-08-15');
        $this->insertFixation(101, 6, 35500, 48000, 50400);
        $this->insertSalaryBill(101, 2026, '6', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 35500, 'arrear_amount' => 0, 'calculated_amount' => 35500],
        ]);
        $this->insertSalaryBill(101, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 48000, 'arrear_amount' => 10000, 'calculated_amount' => 58000],
            ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'current_amount' => 20000, 'arrear_amount' => 5000, 'calculated_amount' => 25000],
            ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'current_amount' => 1500, 'arrear_amount' => 0, 'calculated_amount' => 1500],
            ['payroll_component_type_id' => 6, 'name' => 'Custom Research Allowance', 'current_amount' => 1000, 'arrear_amount' => 500, 'calculated_amount' => 1500],
        ]);

        // Inactive user with approved fixation (e.g. 30235 Tanvir Ahmed) — MUST be excluded
        $this->insertEmployee(30235, '30235', 'Tanvir Ahmed', false, 2, 'permanent', false, '2021-01-10');
        $this->insertFixation(30235, 12, 17640, 26000, 27300);

        $summary = $this->service->recalculateForFiscalYear($this->fy);
        $this->assertSame(1, $summary['processed']);
        $this->assertSame(1, $summary['created']);
        $this->assertNull(BudgetEmployeeLine::where('user_id', 30235)->first());

        $line = BudgetEmployeeLine::where('user_id', 101)->firstOrFail();
        // 6 × 48000 + 6 × 50400 = 288000 + 302400 = 590400
        $this->assertSame(6, $line->basic_slice_1_months);
        $this->assertSame(48000.0, $line->basic_slice_1_rate);
        $this->assertSame(6, $line->basic_slice_2_months);
        $this->assertSame(50400.0, $line->basic_slice_2_rate);
        $this->assertSame(0, $line->basic_slice_3_months);
        $this->assertSame(590400.0, $line->annual_basic_total);

        // No special benefit for standard 2026-scale employee
        $this->assertSame(0.0, $line->special_benefit_total);

        // 12 × pure current Nov rates
        $this->assertSame(240000.0, $line->house_rent_allowance);
        $this->assertSame(18000.0, $line->medical_allowance);
        $this->assertSame(12000.0, $line->others_allowance);

        // June 2026 Basic-based items: Festival = 2 × 35500, Boishakhi = 20% × 35500
        $this->assertSame(35500.0, $line->june_2026_basic);
        $this->assertSame(71000.0, $line->festival_bonus);
        $this->assertSame(7100.0, $line->bangla_new_year_allowance);

        // Recreation in Aug 2026 -> Slice 1 rate (48000)
        $this->assertSame(48000.0, $line->recreation_allowance);

        // Col AF includes others_allowance: 240000 + 18000 + 12000 + 71000 + 7100 + 48000 = 396100
        $this->assertSame(396100.0, $line->total_allowances);
        // Col AG = 590400 + 0 + 396100 = 986500
        $this->assertSame(986500.0, $line->grand_total);

        // Pre-populated dynamic breakdowns & bilingual warnings
        $this->assertCount(3, $line->basic_slices_json);
        $this->assertCount(1, $line->special_benefit_slices_json);
        $this->assertCount(15, $line->allowance_overrides_json);
        $this->assertSame('monthly', $line->allowance_overrides_json['house_rent_allowance']['kind']);
        $this->assertSame(12.0, (float) $line->allowance_overrides_json['house_rent_allowance']['slices'][0]['months']);
        $this->assertSame(20000.0, (float) $line->allowance_overrides_json['house_rent_allowance']['slices'][0]['rate']);
        $this->assertSame('multiplier', $line->allowance_overrides_json['festival_bonus']['kind']);
        $this->assertSame('percentage', $line->allowance_overrides_json['bangla_new_year_allowance']['kind']);
        $this->assertSame('recreation', $line->allowance_overrides_json['recreation_allowance']['kind']);
    }

    public function test_custom_policy_config_and_bilingual_warnings(): void
    {
        $customFy = BudgetFiscalYear::create([
            'code' => '2026-27-ALT',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'draft',
            'policy_config_json' => [
                'boishakhi_percent' => 50,
                'festival_bonus_count' => 3,
            ],
        ]);

        $this->insertEmployee(501, '10009', 'Policy Test Teacher', true, 1, 'study_leave_with_pay', false, '2020-02-10');
        $this->insertSalaryBill(501, 2026, '6', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 30000, 'arrear_amount' => 0, 'calculated_amount' => 30000],
        ]);
        $this->insertSalaryBill(501, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 30000, 'arrear_amount' => 0, 'calculated_amount' => 30000],
        ]);

        $this->service->recalculateForFiscalYear($customFy);
        $line = BudgetEmployeeLine::where('budget_fiscal_year_id', $customFy->id)
            ->where('user_id', 501)->firstOrFail();

        $this->assertSame(90000.0, $line->festival_bonus); // 3 × 30000
        $this->assertSame(15000.0, $line->bangla_new_year_allowance); // 50% × 30000
        $this->assertNotEmpty($line->warnings_json);
        $this->assertArrayHasKey('code', $line->warnings_json[0]);
        $this->assertArrayHasKey('en', $line->warnings_json[0]);
        $this->assertArrayHasKey('bn', $line->warnings_json[0]);
        $this->assertArrayHasKey('severity', $line->warnings_json[0]);
    }

    public function test_hold_increment_adhoc_with_sb_and_study_leave_with_pay_rules(): void
    {
        // 1) holdIncrement employee (ID 201) — Slice 1 = 12 × Nov current basic, no SB
        $this->insertEmployee(201, '20001', 'Held Increment Officer', true, 1, 'permanent', true, '2023-03-01');
        $this->insertFixation(201, 6, 40000, 52000, 54600);
        $this->insertSalaryBill(201, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 40000, 'arrear_amount' => 0, 'calculated_amount' => 40000],
            ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'current_amount' => 18000, 'arrear_amount' => 0, 'calculated_amount' => 18000],
        ]);

        // 2) ad_hoc employee with Special Benefit > 0 in Nov (ID 202, Grade 12 -> 15% of 17640 = 2646)
        $this->insertEmployee(202, '30001', 'Ad Hoc Staff', true, 2, 'ad_hoc', false, '2024-02-01');
        $this->insertSalaryBill(202, 2026, '6', 'Grade 12', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 17640, 'arrear_amount' => 0, 'calculated_amount' => 17640],
        ]);
        $this->insertSalaryBill(202, 2026, '11', 'Grade 12', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 17640, 'arrear_amount' => 0, 'calculated_amount' => 17640],
            ['payroll_component_type_id' => 4, 'name' => 'Special Benefit', 'current_amount' => 2646, 'arrear_amount' => 2646, 'calculated_amount' => 5292],
        ]);

        // 3) study_leave_with_pay (ID 203, Grade 6 -> statutory 10% of 35500 = 3550, missing in Nov -> fallback + warning)
        $this->insertEmployee(203, '10002', 'Study Leave Teacher', true, 1, 'study_leave_with_pay', false, '2020-02-10');
        $this->insertSalaryBill(203, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 35500, 'arrear_amount' => 0, 'calculated_amount' => 35500],
        ]);

        $this->service->recalculateForFiscalYear($this->fy);

        $holdLine = BudgetEmployeeLine::where('user_id', 201)->firstOrFail();
        $this->assertSame(12, $holdLine->basic_slice_1_months);
        $this->assertSame(40000.0, $holdLine->basic_slice_1_rate);
        $this->assertSame(0, $holdLine->basic_slice_2_months);
        $this->assertSame(480000.0, $holdLine->annual_basic_total);
        $this->assertSame(0.0, $holdLine->special_benefit_total);

        $adHocLine = BudgetEmployeeLine::where('user_id', 202)->firstOrFail();
        $this->assertSame(12, $adHocLine->basic_slice_1_months);
        $this->assertSame(17640.0, $adHocLine->basic_slice_1_rate);
        $this->assertSame(211680.0, $adHocLine->annual_basic_total);
        $this->assertSame(12, $adHocLine->special_benefit_months);
        $this->assertSame(2646.0, $adHocLine->special_benefit_rate); // NOT 5292
        $this->assertSame(31752.0, $adHocLine->special_benefit_total);

        $slLine = BudgetEmployeeLine::where('user_id', 203)->firstOrFail();
        $this->assertSame(12, $slLine->basic_slice_1_months);
        $this->assertSame(35500.0, $slLine->basic_slice_1_rate);
        $this->assertSame(12, $slLine->special_benefit_months);
        $this->assertSame(3550.0, $slLine->special_benefit_rate);
        $this->assertSame(42600.0, $slLine->special_benefit_total);
        $this->assertNotEmpty($slLine->warnings_json);
    }

    public function test_recreation_allowance_cycle_and_half_year_basic_rate(): void
    {
        // Joined 2021-03-10 -> +6y = 2027-03-10 (Jan-Jun 2027 -> Slice 2 rate)
        $this->insertEmployee(301, '10003', 'Second Half Recreation', true, 1, 'permanent', false, '2021-03-10');
        $this->insertFixation(301, 6, 35500, 48000, 50400);
        $this->insertSalaryBill(301, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 48000, 'arrear_amount' => 0, 'calculated_amount' => 48000],
        ]);

        // Joined 2022-03-10 -> +3y = 2025-03-10, +6y = 2028-03-10 -> NOT eligible in FY 2026-27
        $this->insertEmployee(302, '10004', 'Not Eligible Recreation', true, 1, 'permanent', false, '2022-03-10');
        $this->insertFixation(302, 6, 35500, 48000, 50400);
        $this->insertSalaryBill(302, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 48000, 'arrear_amount' => 0, 'calculated_amount' => 48000],
        ]);

        $this->service->recalculateForFiscalYear($this->fy);

        $this->assertSame(50400.0, BudgetEmployeeLine::where('user_id', 301)->firstOrFail()->recreation_allowance);
        $this->assertSame(0.0, BudgetEmployeeLine::where('user_id', 302)->firstOrFail()->recreation_allowance);
    }

    public function test_fy_override_preserved_on_recalculate_and_historical_guard_intact(): void
    {
        $this->insertEmployee(401, '10005', 'Override Teacher', true, 1, 'permanent', false, '2022-01-01');
        $this->insertFixation(401, 6, 35500, 48000, 50400);
        $this->insertSalaryBill(401, 2026, '11', 'Grade 6', [
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 48000, 'arrear_amount' => 0, 'calculated_amount' => 48000],
        ]);

        $this->service->recalculateForFiscalYear($this->fy);
        $line = BudgetEmployeeLine::where('user_id', 401)->firstOrFail();
        $line->update([
            'is_overridden' => true,
            'override_note' => 'Approved manual correction',
            'others_allowance' => 9999.00,
        ]);

        $res = $this->service->recalculateForFiscalYear($this->fy, false);
        $this->assertSame(1, $res['skipped_overridden']);
        $this->assertSame(9999.0, BudgetEmployeeLine::where('user_id', 401)->firstOrFail()->others_allowance);

        $resReset = $this->service->recalculateForFiscalYear($this->fy, true);
        $this->assertSame(0, $resReset['skipped_overridden']);
        $this->assertSame(0.0, BudgetEmployeeLine::where('user_id', 401)->firstOrFail()->others_allowance);

        // Historical <= 2026-10 immutability guard remains intact
        $this->assertTrue(SalaryGenerationGuards::isMonthLocked(2026, 10));
        $this->expectException(HistoricalSalaryImmutableException::class);
        SalaryGenerationGuards::assertMonthMutable(2026, 10, 'modified');
    }
}
