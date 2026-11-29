<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MonthlySalarySetupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ReportFactoryProvisionalBankAdviceTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->seedFixtures();
        $this->admin = User::findOrFail(1);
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
        Schema::create('department_office_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_office_id');
            $t->timestamps();
        });
        Schema::create('user_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('user_user_categories', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('user_category_id');
            $t->timestamps();
        });
        Schema::create('bonus_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('payroll_component_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->text('component_description')->nullable();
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
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_office_id')->nullable();
            $t->unsignedBigInteger('pay_scale_id')->nullable();
            $t->unsignedBigInteger('payroll_group_id')->nullable();
            $t->unsignedBigInteger('bonus_group_id')->nullable();
            $t->unsignedBigInteger('bank_account_id')->nullable();
            $t->string('employeeCode');
            $t->string('jobStatus')->default('permanent');
            $t->boolean('holdIncrement')->default(false);
            $t->longText('additionObjects')->nullable();
            $t->longText('substractionObjects')->nullable();
            $t->timestamps();
        });
        Schema::create('joining_dates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->date('joining_date');
            $t->timestamps();
        });
        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('account_no')->nullable();
            $t->string('routing_no')->nullable();
            $t->string('bank_name')->nullable();
            $t->string('address')->nullable();
            $t->boolean('isSalaryAccount')->default(false);
            $t->timestamps();
        });
        Schema::create('phone_numbers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('phoneNumber')->nullable();
            $t->timestamps();
        });
        Schema::create('phone_number_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('phone_number_id');
            $t->timestamps();
        });
        Schema::create('religions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('religion')->nullable();
            $t->timestamps();
        });
        Schema::create('ages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->integer('age')->nullable();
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
        Schema::create('bonus_generates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedTinyInteger('monthId');
            $t->unsignedSmallInteger('bonusGenerationYear');
            $t->timestamps();
        });
        Schema::create('general_provident_funds', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedTinyInteger('month');
            $t->unsignedSmallInteger('year');
            $t->decimal('openingBalance', 12, 2)->default(0);
            $t->decimal('interestAmount', 12, 2)->default(0);
            $t->decimal('netDeposit', 12, 2)->default(0);
            $t->decimal('closingAmount', 12, 2)->default(0);
            $t->boolean('isSettled')->default(false);
            $t->timestamps();
        });
        Schema::create('general_provident_fund_users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('general_provident_fund_id');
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
            ['id' => 1, 'scale_name' => 'Govt. Pay Scale 2015', 'isActive' => 1],
        ]);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 1, 'grade_name' => 'Grade 6', 'min' => 35500, 'isActive' => 1],
        ]);
        DB::table('payroll_group_types')->insert([
            ['id' => 1, 'group_name' => 'Associate Professor'],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 1, 'payroll_group_type_id' => 1],
        ]);
        DB::table('department_offices')->insert([
            ['id' => 1, 'name' => 'Agronomy', 'type' => 'department', 'isActive' => 1],
        ]);
        DB::table('user_categories')->insert([
            ['id' => 1, 'name' => 'Teacher'],
        ]);
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'House Rent Allowance'],
            ['id' => 3, 'name' => 'Medical Allowance'],
            ['id' => 4, 'name' => 'GPF Deduction'],
            ['id' => 5, 'name' => 'Revenue Stamp'],
        ]);

        // Admin user (id=1)
        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Admin User',
            'email' => 'admin@kau.ac.bd',
            'isActive' => 1,
        ]);
        DB::table('user_roles')->insert([
            'user_id' => 1,
            'role_id' => 1,
        ]);

        $additions = json_encode([
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'amount' => 35500, 'calcType' => 'fixed'],
            ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'amount' => 15975, 'calcType' => 'fixed'],
            ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'amount' => 1500, 'calcType' => 'fixed'],
        ]);
        $deductions = json_encode([
            ['payroll_component_type_id' => 4, 'name' => 'GPF Deduction', 'amount' => 10, 'calcType' => 'percentage', 'fromBasic' => true],
        ]);

        // Employee 10: Active eligible employee with valid linked salary bank account
        DB::table('users')->insert([
            'id' => 10,
            'name' => 'Dr. Active Eligible',
            'email' => 'active@kau.ac.bd',
            'isActive' => 1,
        ]);
        DB::table('user_roles')->insert(['user_id' => 10, 'role_id' => 2]);
        DB::table('bank_accounts')->insert([
            'id' => 100,
            'user_id' => 10,
            'account_no' => '1234567890123',
            'routing_no' => '200471234',
            'bank_name' => 'Sonali Bank PLC',
            'address' => 'KAU Campus Branch, Khulna',
            'isSalaryAccount' => 1,
        ]);
        DB::table('employee_infos')->insert([
            'user_id' => 10,
            'department_office_id' => 1,
            'pay_scale_id' => 1,
            'payroll_group_id' => 1,
            'bank_account_id' => 100,
            'employeeCode' => 'EMP-010',
            'additionObjects' => $additions,
            'substractionObjects' => $deductions,
        ]);
        DB::table('joining_dates')->insert(['user_id' => 10, 'joining_date' => '2024-01-15']);

        // Employee 11: Inactive employee (isActive = 0) - must NOT appear in live preview fallback
        DB::table('users')->insert([
            'id' => 11,
            'name' => 'Inactive Staff',
            'email' => 'inactive@kau.ac.bd',
            'isActive' => 0,
        ]);
        DB::table('user_roles')->insert(['user_id' => 11, 'role_id' => 2]);
        DB::table('bank_accounts')->insert([
            'id' => 101,
            'user_id' => 11,
            'account_no' => '9876543210123',
            'routing_no' => '200471234',
            'address' => 'KAU Campus Branch, Khulna',
            'isSalaryAccount' => 1,
        ]);
        DB::table('employee_infos')->insert([
            'user_id' => 11,
            'department_office_id' => 1,
            'pay_scale_id' => 1,
            'payroll_group_id' => 1,
            'bank_account_id' => 101,
            'employeeCode' => 'EMP-011',
            'additionObjects' => $additions,
            'substractionObjects' => $deductions,
        ]);
        DB::table('joining_dates')->insert(['user_id' => 11, 'joining_date' => '2024-01-15']);

        // Employee 12: Active but pre-joining for November 2026 (joined 2026-12-01)
        DB::table('users')->insert([
            'id' => 12,
            'name' => 'Future Joiner',
            'email' => 'future@kau.ac.bd',
            'isActive' => 1,
        ]);
        DB::table('user_roles')->insert(['user_id' => 12, 'role_id' => 2]);
        DB::table('bank_accounts')->insert([
            'id' => 102,
            'user_id' => 12,
            'account_no' => '5555555555555',
            'routing_no' => '200471234',
            'address' => 'KAU Campus Branch, Khulna',
            'isSalaryAccount' => 1,
        ]);
        DB::table('employee_infos')->insert([
            'user_id' => 12,
            'department_office_id' => 1,
            'pay_scale_id' => 1,
            'payroll_group_id' => 1,
            'bank_account_id' => 102,
            'employeeCode' => 'EMP-012',
            'additionObjects' => $additions,
            'substractionObjects' => $deductions,
        ]);
        DB::table('joining_dates')->insert(['user_id' => 12, 'joining_date' => '2026-12-01']);
    }

    public function test_november_2026_provisional_bank_advice_falls_back_to_live_setup_preview_when_no_saved_rows_exist(): void
    {
        $expectedSetup = app(MonthlySalarySetupService::class)->getSummariesForUsers([10], 2026, 11)[10];

        $response = $this->actingAs($this->admin)->getJson(
            '/dashboard/reports/salary-reports?reportType=Provisional+Bank+Advice&monthId=11&salaryGenerationYear=2026&all=true'
        );

        $response->assertOk();
        $rows = $response->json('data');

        $this->assertCount(1, $rows);
        $row = $rows[0];

        $this->assertSame(10, $row['user_id']);
        $this->assertSame('EMP-010', $row['employee_code']);
        $this->assertSame('Dr. Active Eligible', $row['name']);
        $this->assertSame('Associate Professor', $row['designation']);
        $this->assertSame('Agronomy', $row['department']);
        $this->assertSame('1234567890123', $row['bank_account_no']);
        $this->assertSame('KAU Campus Branch, Khulna', $row['bank_address']);
        $this->assertSame('200471234', $row['bank_routing_no']);
        $this->assertTrue($row['provisional']);
        $this->assertSame('monthly_setup_preview', $row['calculation_status']);
        $this->assertNull($row['calculation_version_id']);
        $this->assertEqualsWithDelta(round((float) $expectedSetup['net_payable'], 2), (float) $row['salary_total'], 0.01);
        $this->assertEqualsWithDelta(round((float) $expectedSetup['total_allowances'], 2), (float) $row['total_allowance'], 0.01);
        $this->assertEqualsWithDelta(round((float) $expectedSetup['total_deductions'], 2), (float) $row['total_deduction'], 0.01);
        $this->assertSame(1, $response->json('summary.payable_bill_count'));
        $this->assertEqualsWithDelta(round((float) $expectedSetup['net_payable'], 2), (float) $response->json('summary.total_net'), 0.01);
    }

    public function test_october_2026_provisional_bank_advice_remains_untouched_with_no_live_fallback(): void
    {
        $response = $this->actingAs($this->admin)->getJson(
            '/dashboard/reports/salary-reports?reportType=Provisional+Bank+Advice&monthId=10&salaryGenerationYear=2026&all=true'
        );

        $response->assertOk();
        $this->assertSame([], $response->json('data'));
        $this->assertSame(0, $response->json('total'));
    }

    public function test_november_2026_provisional_bank_advice_keeps_saved_snapshot_behavior_when_snapshots_exist(): void
    {
        DB::table('salary_calculation_versions')->insert([
            'id' => 501,
            'user_id' => 10,
            'salary_year' => 2026,
            'salary_month' => 11,
            'version' => 1,
            'status' => 'reviewed',
            'calculated_result' => json_encode([
                'basic' => 35500,
                'total_deduction' => 3560,
                'gpf_deduction' => 3550,
                'net_salary' => 45000.25,
            ]),
            'arrear_snapshot' => json_encode([
                'net_arrear' => 1000.50,
                'known_deduction' => 0,
                'unknown_lines' => [],
            ]),
        ]);

        $response = $this->actingAs($this->admin)->getJson(
            '/dashboard/reports/salary-reports?reportType=Provisional+Bank+Advice&monthId=11&salaryGenerationYear=2026&all=true'
        );

        $response->assertOk();
        $rows = $response->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame(501, $rows[0]['calculation_version_id']);
        $this->assertSame('reviewed', $rows[0]['calculation_status']);
        $this->assertEqualsWithDelta(46000.75, (float) $rows[0]['salary_total'], 0.01);
    }

    public function test_november_2026_provisional_bank_advice_does_not_fallback_when_salary_generates_exist(): void
    {
        DB::table('salary_generates')->insert([
            'user_id' => 10,
            'employeeCode' => 'EMP-010',
            'name' => 'Dr. Active Eligible',
            'monthId' => 11,
            'salaryGenerationYear' => 2026,
            'totalAllowance' => 52975,
            'totalDeduction' => 3560,
            'salaryTotal' => 49415,
            'bankAccountNo' => '1234567890123',
            'bankAddress' => 'KAU Campus Branch, Khulna',
        ]);

        $response = $this->actingAs($this->admin)->getJson(
            '/dashboard/reports/salary-reports?reportType=Provisional+Bank+Advice&monthId=11&salaryGenerationYear=2026&all=true'
        );

        $response->assertOk();
        $this->assertSame([], $response->json('data'));
        $this->assertSame(0, $response->json('total'));
    }
}
