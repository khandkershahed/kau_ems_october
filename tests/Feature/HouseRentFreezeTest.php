<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MonthlySalarySetupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class HouseRentFreezeTest extends TestCase
{
    private MonthlySalarySetupService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->seedBaseFixtures();
        $this->service = app(MonthlySalarySetupService::class);
    }

    public function test_december_2026_and_january_2027_freeze_hra_at_october_2026_amount_over_percentage_rule(): void
    {
        $user = $this->createEmployee(10, '10010', 'percentage', 45.0, false, 60000.00);
        $this->insertPostedBill(10, '10010', 2026, 10, 50000.00, 20000.00, 0.00);

        // 45% of 60,000 would be 27,000; freeze must hold October's 20,000.
        foreach ([[2026, 12], [2027, 1], [2027, 12]] as [$year, $month]) {
            $setup = $this->service->getSetupForEmployee($user, $year, $month);
            $hra = $this->findAllowance($setup, 'House Rent Allowance');

            $this->assertEqualsWithDelta(20000.00, $hra['auto_current_amount'], 0.01, "Failed auto_current for {$year}-{$month}");
            $this->assertEqualsWithDelta(20000.00, $hra['current_amount'], 0.01, "Failed current for {$year}-{$month}");
            $this->assertFalse($hra['rule_override']);

            $summaries = $this->service->getSummariesForUsers([$user->id], $year, $month);
            $summaryHra = $this->findAllowance($summaries[$user->id], 'House Rent Allowance');
            $this->assertEqualsWithDelta(20000.00, $summaryHra['current_amount'], 0.01);
        }

        // Outside freeze window (2028-01), percentage rule applies again (45% of 60,000 = 27,000).
        $jan2028 = $this->service->getSetupForEmployee($user, 2028, 1);
        $hra2028 = $this->findAllowance($jan2028, 'House Rent Allowance');
        $this->assertEqualsWithDelta(27000.00, $hra2028['auto_current_amount'], 0.01);
        $this->assertEqualsWithDelta(27000.00, $hra2028['current_amount'], 0.01);
    }

    public function test_recurring_default_true_keeps_custom_hra_during_freeze_window(): void
    {
        $user = $this->createEmployee(11, '10011', 'fixed', 25500.00, true, 60000.00);
        $this->insertPostedBill(11, '10011', 2026, 10, 50000.00, 20000.00, 0.00);

        $dec = $this->service->getSetupForEmployee($user, 2026, 12);
        $hraDec = $this->findAllowance($dec, 'House Rent Allowance');
        $this->assertEqualsWithDelta(25500.00, $hraDec['auto_current_amount'], 0.01);
        $this->assertEqualsWithDelta(25500.00, $hraDec['current_amount'], 0.01);

        $jan = $this->service->getSetupForEmployee($user, 2027, 1);
        $hraJan = $this->findAllowance($jan, 'House Rent Allowance');
        $this->assertEqualsWithDelta(25500.00, $hraJan['auto_current_amount'], 0.01);
        $this->assertEqualsWithDelta(25500.00, $hraJan['current_amount'], 0.01);
    }

    public function test_month_scoped_rule_override_overrides_frozen_hra_for_that_month_only(): void
    {
        $user = $this->createEmployee(12, '10023', 'percentage', 45.0, false, 60000.00);
        $this->insertPostedBill(12, '10023', 2026, 10, 50000.00, 18000.00, 0.00);

        DB::table('salary_monthly_component_adjustments')->insert([
            'user_id' => 12,
            'year' => 2026,
            'month' => 12,
            'payroll_component_type_id' => 2,
            'arrear_amount' => 0.00,
            'rule_override' => 1,
            'override_current_amount' => 16444.00,
            'comment' => 'Manual December HRA override',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $dec = $this->service->getSetupForEmployee($user, 2026, 12);
        $hraDec = $this->findAllowance($dec, 'House Rent Allowance');
        $this->assertEqualsWithDelta(18000.00, $hraDec['auto_current_amount'], 0.01);
        $this->assertEqualsWithDelta(16444.00, $hraDec['current_amount'], 0.01);
        $this->assertTrue($hraDec['rule_override']);

        // Next month has no override, so it reverts to frozen October amount.
        $jan = $this->service->getSetupForEmployee($user, 2027, 1);
        $hraJan = $this->findAllowance($jan, 'House Rent Allowance');
        $this->assertEqualsWithDelta(18000.00, $hraJan['auto_current_amount'], 0.01);
        $this->assertEqualsWithDelta(18000.00, $hraJan['current_amount'], 0.01);
        $this->assertFalse($hraJan['rule_override']);
    }

    public function test_october_2026_and_posted_november_2026_remain_untouched(): void
    {
        $user = $this->createEmployee(13, '10013', 'percentage', 45.0, false, 60000.00);
        $this->insertPostedBill(13, '10013', 2026, 10, 50000.00, 17500.00, 0.00);
        $this->insertPostedBill(13, '10013', 2026, 11, 60000.00, 16444.00, 1200.00);

        $oct = $this->service->getSetupForEmployee($user, 2026, 10);
        $this->assertTrue($oct['is_generated']);
        $this->assertTrue($oct['is_locked']);
        $this->assertEqualsWithDelta(17500.00, $this->findAllowance($oct, 'House Rent Allowance')['current_amount'], 0.01);

        $nov = $this->service->getSetupForEmployee($user, 2026, 11);
        $this->assertTrue($nov['is_generated']);
        $this->assertTrue($nov['is_locked']);
        $novHra = $this->findAllowance($nov, 'House Rent Allowance');
        $this->assertEqualsWithDelta(16444.00, $novHra['current_amount'], 0.01);
        $this->assertEqualsWithDelta(1200.00, $novHra['arrear_amount'], 0.01);
    }

    public function test_falls_back_to_november_2026_pure_current_amount_when_october_absent_or_zero(): void
    {
        // Case A: October absent, November has pure current_amount 15,000 + arrear 2,500
        $userAbsent = $this->createEmployee(14, '10014', 'percentage', 45.0, false, 60000.00);
        $this->insertPostedBill(14, '10014', 2026, 11, 60000.00, 15000.00, 2500.00);

        $decAbsent = $this->service->getSetupForEmployee($userAbsent, 2026, 12);
        $this->assertEqualsWithDelta(15000.00, $this->findAllowance($decAbsent, 'House Rent Allowance')['auto_current_amount'], 0.01);

        // Case B: October HRA is 0.00, November has pure current_amount 14,500
        $userZero = $this->createEmployee(15, '10015', 'percentage', 45.0, false, 60000.00);
        $this->insertPostedBill(15, '10015', 2026, 10, 50000.00, 0.00, 0.00);
        $this->insertPostedBill(15, '10015', 2026, 11, 60000.00, 14500.00, 500.00);

        $janZero = $this->service->getSetupForEmployee($userZero, 2027, 1);
        $this->assertEqualsWithDelta(14500.00, $this->findAllowance($janZero, 'House Rent Allowance')['auto_current_amount'], 0.01);

        // Case C: Neither October nor November exists -> falls back to evaluateProfileRow (45% of 60,000 = 27,000)
        $userNeither = $this->createEmployee(16, '10016', 'percentage', 45.0, false, 60000.00);
        $decNeither = $this->service->getSetupForEmployee($userNeither, 2026, 12);
        $this->assertEqualsWithDelta(27000.00, $this->findAllowance($decNeither, 'House Rent Allowance')['auto_current_amount'], 0.01);
    }

    /** @return array<string, mixed> */
    private function findAllowance(array $setup, string $name): array
    {
        foreach ($setup['allowances'] as $row) {
            if (strcasecmp((string) $row['name'], $name) === 0) {
                return $row;
            }
        }

        $this->fail("Allowance {$name} not found in setup payload.");
    }

    private function createEmployee(
        int $userId,
        string $code,
        string $hraCalcType,
        float $hraAmount,
        bool $hraRecurringDefault,
        float $basicAmount
    ): User {
        DB::table('users')->insert([
            'id' => $userId,
            'name' => "Employee {$code}",
            'email' => "{$code}@kau.ac.bd",
            'gender' => 'male',
            'isActive' => 1,
        ]);

        $hraRow = [
            'payroll_component_type_id' => 2,
            'name' => 'House Rent Allowance',
            'calcType' => $hraCalcType,
            'amount' => $hraAmount,
        ];
        if ($hraRecurringDefault) {
            $hraRow['recurring_default'] = true;
        }

        DB::table('employee_infos')->insert([
            'user_id' => $userId,
            'pay_scale_id' => 2,
            'payroll_group_id' => 1,
            'employeeCode' => $code,
            'jobStatus' => 'permanent',
            'gpf_exempt' => 0,
            'holdIncrement' => 0,
            'additionObjects' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => $basicAmount],
                $hraRow,
                ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'calcType' => 'fixed', 'amount' => 1500.00],
            ]),
            'substractionObjects' => json_encode([
                ['payroll_component_type_id' => 4, 'name' => 'General Provident Fund', 'calcType' => 'percentage', 'amount' => 10.0],
                ['payroll_component_type_id' => 5, 'name' => 'Revenue Stamp', 'calcType' => 'fixed', 'amount' => 10.00],
            ]),
        ]);

        return User::findOrFail($userId);
    }

    private function insertPostedBill(
        int $userId,
        string $code,
        int $year,
        int $month,
        float $basic,
        float $hraCurrent,
        float $hraArrear
    ): void {
        $totalAllowance = $basic + $hraCurrent + $hraArrear + 1500.00;
        $gpf = round($basic * 0.10, 2);
        $totalDeduction = $gpf + 10.00;

        DB::table('salary_generates')->insert([
            'user_id' => $userId,
            'employeeCode' => $code,
            'name' => "Employee {$code}",
            'grade' => 'Grade 6',
            'payScale' => $year === 2026 && $month === 10 ? 'Govt. Pay Scale 2015' : 'Govt. Pay Scale 2026',
            'monthId' => $month,
            'salaryGenerationYear' => $year,
            'totalAllowance' => $totalAllowance,
            'totalDeduction' => $totalDeduction,
            'gpfDeduction' => $gpf,
            'salaryTotal' => $totalAllowance - $totalDeduction,
            'salaryAllowanceCalcObject' => json_encode([
                [
                    'payroll_component_type_id' => 1,
                    'name' => 'Basic Pay',
                    'calcType' => 'fixed',
                    'amount' => $basic,
                    'current_amount' => $basic,
                    'arrear_amount' => 0.00,
                    'calculated_amount' => $basic,
                ],
                [
                    'payroll_component_type_id' => 2,
                    'name' => 'House Rent Allowance',
                    'calcType' => 'fixed',
                    'amount' => $hraCurrent,
                    'current_amount' => $hraCurrent,
                    'arrear_amount' => $hraArrear,
                    'calculated_amount' => $hraCurrent + $hraArrear,
                ],
                [
                    'payroll_component_type_id' => 3,
                    'name' => 'Medical Allowance',
                    'calcType' => 'fixed',
                    'amount' => 1500.00,
                    'current_amount' => 1500.00,
                    'arrear_amount' => 0.00,
                    'calculated_amount' => 1500.00,
                ],
            ]),
            'salaryDeductionCalcObject' => json_encode([
                [
                    'payroll_component_type_id' => 4,
                    'name' => 'General Provident Fund',
                    'calcType' => 'percentage',
                    'amount' => 10.0,
                    'current_amount' => $gpf,
                    'arrear_amount' => 0.00,
                    'calculated_amount' => $gpf,
                ],
                [
                    'payroll_component_type_id' => 5,
                    'name' => 'Revenue Stamp',
                    'calcType' => 'fixed',
                    'amount' => 10.00,
                    'current_amount' => 10.00,
                    'arrear_amount' => 0.00,
                    'calculated_amount' => 10.00,
                ],
            ]),
        ]);
    }

    private function buildSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('gender')->nullable();
            $table->boolean('isActive')->default(true);
            $table->timestamps();
        });

        Schema::create('pay_scales', function (Blueprint $table): void {
            $table->id();
            $table->string('scale_name');
            $table->boolean('isActive')->default(true);
            $table->timestamps();
        });

        Schema::create('grades', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('pay_scale_id')->nullable();
            $table->string('grade_name');
            $table->unsignedInteger('grade_number')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('grade_id')->nullable();
            $table->timestamps();
        });

        Schema::create('payroll_component_types', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('employee_infos', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('pay_scale_id')->nullable();
            $table->unsignedBigInteger('payroll_group_id')->nullable();
            $table->string('employeeCode')->nullable();
            $table->string('jobStatus')->nullable();
            $table->boolean('gpf_exempt')->default(false);
            $table->boolean('holdIncrement')->default(false);
            $table->longText('additionObjects')->nullable();
            $table->longText('substractionObjects')->nullable();
            $table->timestamps();
        });

        Schema::create('salary_monthly_component_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('year');
            $table->unsignedInteger('month');
            $table->unsignedBigInteger('payroll_component_type_id');
            $table->decimal('arrear_amount', 12, 2)->default(0);
            $table->boolean('rule_override')->default(false);
            $table->decimal('override_current_amount', 12, 2)->nullable();
            $table->text('comment')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('salary_generates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('employeeCode')->nullable();
            $table->string('name')->nullable();
            $table->string('grade')->nullable();
            $table->string('payScale')->nullable();
            $table->unsignedInteger('monthId');
            $table->unsignedInteger('salaryGenerationYear');
            $table->decimal('totalAllowance', 14, 2)->default(0);
            $table->decimal('totalDeduction', 14, 2)->default(0);
            $table->decimal('gpfDeduction', 14, 2)->default(0);
            $table->decimal('salaryTotal', 14, 2)->default(0);
            $table->longText('salaryAllowanceCalcObject')->nullable();
            $table->longText('salaryDeductionCalcObject')->nullable();
            $table->timestamps();
        });
    }

    private function seedBaseFixtures(): void
    {
        DB::table('pay_scales')->insert([
            ['id' => 1, 'scale_name' => 'Govt. Pay Scale 2015', 'isActive' => 1],
            ['id' => 2, 'scale_name' => 'Govt. Pay Scale 2026', 'isActive' => 1],
        ]);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 2, 'grade_name' => 'Grade 6', 'grade_number' => 6],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 1],
        ]);
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'House Rent Allowance'],
            ['id' => 3, 'name' => 'Medical Allowance'],
            ['id' => 4, 'name' => 'General Provident Fund'],
            ['id' => 5, 'name' => 'Revenue Stamp'],
        ]);
    }
}
