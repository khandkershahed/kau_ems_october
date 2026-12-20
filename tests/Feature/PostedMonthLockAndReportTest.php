<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MonthlySalarySetupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PostedMonthLockAndReportTest extends TestCase
{
    private User $admin;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->seedFixtures();
        $this->admin = User::findOrFail(1);
        $this->employee = User::findOrFail(2);
    }

    public function test_posted_november_2026_is_locked_rejects_edits_and_ignores_december_recurring_changes(): void
    {
        // 1. Mutate employee_infos via December 2026 (ungenerated, mutable) recurring default + arrear
        $decShow = $this->actingAs($this->admin)
            ->getJson(route('monthly-salary-setup.show', ['user' => $this->employee->id]) . '?year=2026&month=12');
        $decShow->assertOk()
            ->assertJsonPath('is_generated', false)
            ->assertJsonPath('is_locked', false);

        $decRecurring = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-recurring', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    ['payroll_component_type_id' => 1, 'current_amount' => 60000.00], // Basic raised
                    ['payroll_component_type_id' => 2, 'current_amount' => 18000.00], // HRA raised
                    ['payroll_component_type_id' => 3, 'current_amount' => 1500.00],  // Medical
                    ['payroll_component_type_id' => 4, 'current_amount' => 6000.00],  // GPF
                    ['payroll_component_type_id' => 5, 'current_amount' => 10.00],    // Revenue Stamp
                ],
                'monthly_components' => [
                    ['payroll_component_type_id' => 1, 'arrear_amount' => 2500.00, 'rule_override' => false, 'comment' => 'Dec arrear'],
                ],
            ]);
        $decRecurring->assertOk()
            ->assertJsonPath('is_locked', false)
            ->assertJsonPath('is_generated', false);
        $this->assertEqualsWithDelta(75990.00, (float) $decRecurring->json('net_payable'), 0.01);

        // 2. Posted November 2026 MUST remain locked and show exact posted snapshot (67,507.20), NOT mutated recurring default
        $novShow = $this->actingAs($this->admin)
            ->getJson(route('monthly-salary-setup.show', ['user' => $this->employee->id]) . '?year=2026&month=11');
        $novShow->assertOk()
            ->assertJsonPath('is_generated', true)
            ->assertJsonPath('is_locked', true);
        $this->assertStringContainsString('already generated and locked', (string) $novShow->json('lock_reason'));
        $this->assertEqualsWithDelta(67507.20, (float) $novShow->json('net_payable'), 0.01);
        $this->assertEqualsWithDelta(73000.00, (float) $novShow->json('total_allowances'), 0.01);
        $this->assertEqualsWithDelta(5492.80, (float) $novShow->json('total_deductions'), 0.01);

        // 3. Posted November 2026 MUST reject save-month and save-recurring with HTTP 422
        $novSaveMonth = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-month', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 11,
                'components' => [
                    ['payroll_component_type_id' => 1, 'arrear_amount' => 100.00, 'rule_override' => false],
                ],
            ]);
        $novSaveMonth->assertStatus(422)
            ->assertJsonPath('is_locked', true)
            ->assertJsonPath('is_generated', true);

        $novSaveRecurring = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-recurring', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 11,
                'components' => [
                    ['payroll_component_type_id' => 1, 'current_amount' => 55000.00],
                ],
            ]);
        $novSaveRecurring->assertStatus(422)
            ->assertJsonPath('is_locked', true)
            ->assertJsonPath('is_generated', true);

        // 4. Workspace summary batch helper MUST also return posted snapshot for November 2026
        $service = app(MonthlySalarySetupService::class);
        $novSummaries = $service->getSummariesForUsers([$this->employee->id], 2026, 11);
        $this->assertTrue($novSummaries[$this->employee->id]['is_generated']);
        $this->assertTrue($novSummaries[$this->employee->id]['is_locked']);
        $this->assertEqualsWithDelta(67507.20, $novSummaries[$this->employee->id]['net_payable'], 0.01);
        $this->assertEqualsWithDelta(54928.00, $novSummaries[$this->employee->id]['basic_pay'], 0.01);
    }

    public function test_historical_october_2026_remains_immutable_and_renders_posted_snapshot(): void
    {
        // Mutate employee_infos first
        DB::table('employee_infos')->where('user_id', $this->employee->id)->update([
            'additionObjects' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => 99999.00, 'recurring_default' => true],
            ]),
        ]);

        $octShow = $this->actingAs($this->admin)
            ->getJson(route('monthly-salary-setup.show', ['user' => $this->employee->id]) . '?year=2026&month=10');
        $octShow->assertOk()
            ->assertJsonPath('is_generated', true)
            ->assertJsonPath('is_locked', true);
        $this->assertEqualsWithDelta(60000.00, (float) $octShow->json('net_payable'), 0.01);

        $octSave = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-month', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 10,
                'components' => [
                    ['payroll_component_type_id' => 1, 'arrear_amount' => 500.00, 'rule_override' => false],
                ],
            ]);
        $octSave->assertStatus(422)
            ->assertJsonPath('is_locked', true);
    }

    public function test_report_factory_salary_certificate_for_november_2026_renders_from_posted_bill_without_versions(): void
    {
        // Verify salary_calculation_versions is completely empty for 2026-11
        $this->assertSame(
            0,
            DB::table('salary_calculation_versions')
                ->where('salary_year', 2026)
                ->where('salary_month', 11)
                ->count()
        );

        $resp = $this->actingAs($this->admin)->postJson(route('reports.salary-certificates.export'), [
            'ids' => [$this->employee->id],
            'month' => 11,
            'year' => 2026,
            'format' => 'json',
        ]);

        $resp->assertOk()
            ->assertJsonPath('ready', 1)
            ->assertJsonPath('rejections', [])
            ->assertJsonPath('certificates.0.source_type', 'POSTED_SALARY_BILL')
            ->assertJsonPath('certificates.0.employee_code', '10023')
            ->assertJsonPath('certificates.0.net_paisa', 6750720)
            ->assertJsonPath('certificates.0.approved_basic', '54,928.00');
    }

    public function test_workspace_defaults_to_next_month_after_latest_posted_and_flags_generated_month(): void
    {
        // Without query params: 2026-11 is posted, so workspace must default to 2026-12
        $defaultResp = $this->actingAs($this->admin)
            ->get('/dashboard/salary/estimation');

        $defaultResp->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Salary/Estimation/Workspace')
                ->where('year', 2026)
                ->where('month', 12)
                ->where('isLocked', false)
                ->where('isPeriodFullyGenerated', false)
                ->where('postedBillCount', 0)
                ->where('defaultPeriod.year', 2026)
                ->where('defaultPeriod.month', 12)
                ->where('defaultPeriod.label', 'December 2026')
            );

        // Explicit ?year=2026&month=11: fully generated posted month
        $novResp = $this->actingAs($this->admin)
            ->get('/dashboard/salary/estimation?year=2026&month=11');

        $novResp->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Salary/Estimation/Workspace')
                ->where('year', 2026)
                ->where('month', 11)
                ->where('isLocked', false)
                ->where('isPeriodFullyGenerated', true)
                ->where('postedBillCount', 1)
                ->where('defaultPeriod.year', 2026)
                ->where('defaultPeriod.month', 12)
                ->where('defaultPeriod.label', 'December 2026')
            );

        // Explicit ?year=2026&month=10: historical locked month
        $octResp = $this->actingAs($this->admin)
            ->get('/dashboard/salary/estimation?year=2026&month=10');

        $octResp->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Salary/Estimation/Workspace')
                ->where('year', 2026)
                ->where('month', 10)
                ->where('isLocked', true)
                ->where('isPeriodFullyGenerated', true)
                ->where('postedBillCount', 1)
                ->where('defaultPeriod.year', 2026)
                ->where('defaultPeriod.month', 12)
                ->where('defaultPeriod.label', 'December 2026')
            );
    }

    private function buildSchema(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('role_name');
            $t->timestamps();
        });
        Schema::create('user_roles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('role_id');
            $t->timestamps();
        });
        Schema::create('pay_scales', function (Blueprint $t) {
            $t->id();
            $t->string('scale_name');
            $t->boolean('isActive')->default(true);
            $t->timestamps();
        });
        Schema::create('grades', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('pay_scale_id');
            $t->string('grade_name');
            $t->unsignedInteger('grade_number')->default(6);
            $t->decimal('min', 12, 2)->default(0);
            $t->boolean('isActive')->default(true);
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
        Schema::create('department_offices', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('type')->default('department');
            $t->boolean('isActive')->default(true);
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
            $t->string('gender')->nullable();
            $t->boolean('isActive')->default(true);
            $t->timestamps();
        });
        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('account_no')->nullable();
            $t->string('address')->nullable();
            $t->boolean('isSalaryAccount')->default(false);
            $t->timestamps();
        });
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_office_id')->nullable();
            $t->unsignedBigInteger('pay_scale_id')->nullable();
            $t->unsignedBigInteger('payroll_group_id')->nullable();
            $t->unsignedBigInteger('bank_account_id')->nullable();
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
            $t->string('employeeCode')->nullable();
            $t->string('name')->nullable();
            $t->string('designation')->nullable();
            $t->string('grade')->nullable();
            $t->string('payScale')->nullable();
            $t->string('bankAccountNo')->nullable();
            $t->string('bankAddress')->nullable();
            $t->unsignedTinyInteger('monthId');
            $t->unsignedSmallInteger('salaryGenerationYear');
            $t->date('salaryGenerationDate')->nullable();
            $t->decimal('totalAllowance', 12, 2)->default(0);
            $t->decimal('totalDeduction', 12, 2)->default(0);
            $t->decimal('taxDeduction', 12, 2)->default(0);
            $t->decimal('gpfDeduction', 12, 2)->default(0);
            $t->decimal('salaryTotal', 12, 2)->default(0);
            $t->longText('salaryAllowanceCalcObject')->nullable();
            $t->longText('salaryDeductionCalcObject')->nullable();
            $t->string('reviewStatus')->default('approved');
            $t->timestamps();
        });
        Schema::create('salary_monthly_component_adjustments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            $t->unsignedBigInteger('payroll_component_type_id');
            $t->decimal('arrear_amount', 12, 2)->default(0.00);
            $t->boolean('rule_override')->default(false);
            $t->decimal('override_current_amount', 12, 2)->nullable();
            $t->text('comment')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('salary_calculation_versions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedSmallInteger('salary_year');
            $t->unsignedTinyInteger('salary_month');
            $t->unsignedInteger('version')->default(1);
            $t->string('status')->default('draft');
            $t->longText('calculated_result')->nullable();
            $t->longText('arrear_snapshot')->nullable();
            $t->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::table('roles')->insert([
            ['id' => 1, 'role_name' => 'admin'],
            ['id' => 2, 'role_name' => 'user'],
        ]);
        DB::table('pay_scales')->insert([
            ['id' => 1, 'scale_name' => 'Govt. Pay Scale 2026', 'isActive' => 1],
        ]);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 1, 'grade_name' => 'Grade 6', 'grade_number' => 6, 'min' => 35500, 'isActive' => 1],
        ]);
        DB::table('payroll_group_types')->insert([
            ['id' => 1, 'group_name' => 'Assistant Professor'],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 1, 'payroll_group_type_id' => 1],
        ]);
        DB::table('department_offices')->insert([
            ['id' => 1, 'name' => 'Agronomy', 'type' => 'department', 'isActive' => 1],
        ]);
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'House Rent Allowance'],
            ['id' => 3, 'name' => 'Medical Allowance'],
            ['id' => 4, 'name' => 'General Provident Fund'],
            ['id' => 5, 'name' => 'Revenue Stamp'],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'email' => 'admin@kau.ac.bd', 'gender' => 'male', 'isActive' => 1],
            ['id' => 2, 'name' => 'Teacher 10023', 'email' => '10023@kau.ac.bd', 'gender' => 'male', 'isActive' => 1],
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => 1, 'role_id' => 1],
            ['user_id' => 2, 'role_id' => 2],
        ]);
        $bankId = DB::table('bank_accounts')->insertGetId([
            'user_id' => 2,
            'account_no' => '0123456789',
            'address' => 'Sonali Bank KAU Branch',
            'isSalaryAccount' => 1,
        ]);
        DB::table('employee_infos')->insert([
            'user_id' => 2,
            'department_office_id' => 1,
            'pay_scale_id' => 1,
            'payroll_group_id' => 1,
            'bank_account_id' => $bankId,
            'employeeCode' => '10023',
            'jobStatus' => 'permanent',
            'additionObjects' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => 54928.00],
                ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'calcType' => 'fixed', 'amount' => 16572.00],
                ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'calcType' => 'fixed', 'amount' => 1500.00],
            ]),
            'substractionObjects' => json_encode([
                ['payroll_component_type_id' => 4, 'name' => 'General Provident Fund', 'calcType' => 'fixed', 'amount' => 5482.80],
                ['payroll_component_type_id' => 5, 'name' => 'Revenue Stamp', 'calcType' => 'fixed', 'amount' => 10.00],
            ]),
        ]);

        // Posted October 2026 historical bill (immutable, net = 60,000.00)
        DB::table('salary_generates')->insert([
            'user_id' => 2,
            'employeeCode' => '10023',
            'name' => 'Teacher 10023',
            'designation' => 'Assistant Professor',
            'grade' => 'Grade 6',
            'payScale' => 'Govt. Pay Scale 2015',
            'bankAccountNo' => '0123456789',
            'bankAddress' => 'Sonali Bank KAU Branch',
            'monthId' => 10,
            'salaryGenerationYear' => 2026,
            'totalAllowance' => 65000.00,
            'totalDeduction' => 5000.00,
            'gpfDeduction' => 4990.00,
            'salaryTotal' => 60000.00,
            'salaryAllowanceCalcObject' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calculated_amount' => 50000.00],
                ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'calculated_amount' => 13500.00],
                ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'calculated_amount' => 1500.00],
            ]),
            'salaryDeductionCalcObject' => json_encode([
                ['payroll_component_type_id' => 4, 'name' => 'General Provident Fund', 'calculated_amount' => 4990.00],
                ['payroll_component_type_id' => 5, 'name' => 'Revenue Stamp', 'calculated_amount' => 10.00],
            ]),
        ]);

        // Posted November 2026 bill (net = 67,507.20, zero salary_calculation_versions rows)
        DB::table('salary_generates')->insert([
            'user_id' => 2,
            'employeeCode' => '10023',
            'name' => 'Teacher 10023',
            'designation' => 'Assistant Professor',
            'grade' => 'Grade 6',
            'payScale' => 'Govt. Pay Scale 2026',
            'bankAccountNo' => '0123456789',
            'bankAddress' => 'Sonali Bank KAU Branch',
            'monthId' => 11,
            'salaryGenerationYear' => 2026,
            'totalAllowance' => 73000.00,
            'totalDeduction' => 5492.80,
            'gpfDeduction' => 5482.80,
            'salaryTotal' => 67507.20,
            'salaryAllowanceCalcObject' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 54928.00, 'arrear_amount' => 0.00, 'calculated_amount' => 54928.00],
                ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'current_amount' => 16572.00, 'arrear_amount' => 0.00, 'calculated_amount' => 16572.00],
                ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'current_amount' => 1500.00, 'arrear_amount' => 0.00, 'calculated_amount' => 1500.00],
            ]),
            'salaryDeductionCalcObject' => json_encode([
                ['payroll_component_type_id' => 4, 'name' => 'General Provident Fund', 'current_amount' => 5482.80, 'arrear_amount' => 0.00, 'calculated_amount' => 5482.80],
                ['payroll_component_type_id' => 5, 'name' => 'Revenue Stamp', 'current_amount' => 10.00, 'arrear_amount' => 0.00, 'calculated_amount' => 10.00],
            ]),
        ]);
    }
}
