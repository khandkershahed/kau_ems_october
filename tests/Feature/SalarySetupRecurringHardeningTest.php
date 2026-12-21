<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MonthlySalarySetupService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SalarySetupRecurringHardeningTest extends TestCase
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

    public function test_save_recurring_only_stamps_rule_override_rows_and_never_copies_arrears(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-recurring', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    ['payroll_component_type_id' => 1, 'current_amount' => 55000.00, 'rule_override' => false],
                    ['payroll_component_type_id' => 2, 'current_amount' => 22000.00, 'rule_override' => false],
                    ['payroll_component_type_id' => 3, 'current_amount' => 1500.00, 'rule_override' => false],
                    [
                        'payroll_component_type_id' => 6,
                        'current_amount' => 3000.00,
                        'arrear_amount' => 900.00,
                        'rule_override' => true,
                        'override_current_amount' => 3000.00,
                        'recurring_note' => 'Approved Dean charge allowance',
                    ],
                ],
                'monthly_components' => [
                    [
                        'payroll_component_type_id' => 6,
                        'arrear_amount' => 900.00,
                        'rule_override' => true,
                        'override_current_amount' => 3000.00,
                        'comment' => 'Approved Dean charge allowance',
                    ],
                ],
            ]);

        $response->assertOk();

        $profile = DB::table('employee_infos')->where('user_id', $this->employee->id)->first();
        $adds = json_decode((string) $profile->additionObjects, true);
        $byId = collect($adds)->keyBy('payroll_component_type_id');

        // Untouched core rows MUST NOT gain recurring_default: true
        $this->assertArrayNotHasKey('recurring_default', $byId[1]);
        $this->assertArrayNotHasKey('recurring_default', $byId[2]);
        $this->assertArrayNotHasKey('recurring_default', $byId[3]);

        // Only the explicitly checked rule_override row gets recurring_default + recurring_note, without arrear_amount
        $this->assertTrue($byId[6]['recurring_default']);
        $this->assertSame('Approved Dean charge allowance', $byId[6]['recurring_note']);
        $this->assertEqualsWithDelta(3000.00, (float) $byId[6]['amount'], 0.01);
        $this->assertArrayNotHasKey('arrear_amount', $byId[6]);

        // Audit event MUST be written with before/after JSON snapshots
        $audit = DB::table('salary_setup_default_audit_events')
            ->where('user_id', $this->employee->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->admin->id, (int) $audit->actor_id);
        $after = json_decode((string) $audit->after_components, true);
        $this->assertNotEmpty($after['additions']);

        // Next month (2027-01) exposes the saved recurring_note even when no 2027-01 adjustment exists
        $jan = app(MonthlySalarySetupService::class)->getSetupForEmployee($this->employee, 2027, 1);
        $janCharge = collect($jan['allowances'])->firstWhere('payroll_component_type_id', 6);
        $this->assertNotNull($janCharge);
        $this->assertEqualsWithDelta(3000.00, (float) $janCharge['auto_current_amount'], 0.01);
        $this->assertSame('Approved Dean charge allowance', $janCharge['recurring_note']);
        $this->assertTrue($janCharge['has_recurring_default']);
        $this->assertEqualsWithDelta(0.00, (float) $janCharge['arrear_amount'], 0.01);
    }

    public function test_mandatory_comment_validation_returns_422_on_save_month_and_save_recurring(): void
    {
        // save-month: rule_override missing comment
        $res1 = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-month', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    [
                        'payroll_component_type_id' => 2,
                        'rule_override' => true,
                        'override_current_amount' => 18000.00,
                        'comment' => 'no',
                    ],
                ],
            ]);
        $res1->assertStatus(422)
            ->assertJsonValidationErrors(['components.0.comment']);
        $this->assertStringContainsString('House Rent Allowance', (string) $res1->json('errors')['components.0.comment'][0]);

        // save-month: non-zero arrear missing comment
        $res2 = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-month', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    [
                        'payroll_component_type_id' => 3,
                        'arrear_amount' => 500.00,
                        'rule_override' => false,
                        'comment' => '',
                    ],
                ],
            ]);
        $res2->assertStatus(422)
            ->assertJsonValidationErrors(['components.0.comment']);
        $this->assertStringContainsString('Medical Allowance', (string) $res2->json('errors')['components.0.comment'][0]);

        // save-recurring: rule_override missing note
        $res3 = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-recurring', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    [
                        'payroll_component_type_id' => 6,
                        'current_amount' => 2500.00,
                        'rule_override' => true,
                        'override_current_amount' => 2500.00,
                        'recurring_note' => '  ',
                    ],
                ],
            ]);
        $res3->assertStatus(422)
            ->assertJsonValidationErrors(['components.0.comment']);
        $this->assertStringContainsString('Charge Allowance', (string) $res3->json('errors')['components.0.comment'][0]);

        // save-recurring: non-zero arrear in monthly_components missing comment
        $res4 = $this->actingAs($this->admin)
            ->postJson(route('monthly-salary-setup.save-recurring', ['user' => $this->employee->id]), [
                'year' => 2026,
                'month' => 12,
                'components' => [
                    ['payroll_component_type_id' => 1, 'current_amount' => 50000.00, 'rule_override' => false],
                ],
                'monthly_components' => [
                    [
                        'payroll_component_type_id' => 4,
                        'arrear_amount' => -300.00,
                        'rule_override' => false,
                        'comment' => 'x',
                    ],
                ],
            ]);
        $res4->assertStatus(422)
            ->assertJsonValidationErrors(['monthly_components.0.comment']);
        $this->assertStringContainsString('General Provident Fund', (string) $res4->json('errors')['monthly_components.0.comment'][0]);
    }

    public function test_clean_accidental_recurring_command_dry_run_apply_and_rollback(): void
    {
        $pollutedJson = json_encode([
            ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => 50000.00, 'recurring_default' => true],
            ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'calcType' => 'fixed', 'amount' => 20000.00, 'recurring_default' => true],
            ['payroll_component_type_id' => 6, 'name' => 'Charge Allowance', 'calcType' => 'fixed', 'amount' => 2000.00, 'recurring_default' => true],
        ]);
        $protectedJson = json_encode([
            ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'calcType' => 'fixed', 'amount' => 16444.00, 'recurring_default' => true],
        ]);

        DB::table('employee_infos')->insert([
            [
                'user_id' => 10,
                'pay_scale_id' => 2,
                'payroll_group_id' => 1,
                'employeeCode' => '20083',
                'jobStatus' => 'permanent',
                'additionObjects' => $pollutedJson,
                'substractionObjects' => json_encode([]),
                'updated_at' => '2026-12-20 22:00:00',
            ],
            [
                'user_id' => 11,
                'pay_scale_id' => 2,
                'payroll_group_id' => 1,
                'employeeCode' => '10023',
                'jobStatus' => 'permanent',
                'additionObjects' => $protectedJson,
                'substractionObjects' => json_encode([]),
                'updated_at' => '2026-12-20 22:05:00',
            ],
        ]);

        $snapshotPath = storage_path('app/payroll_snapshots/test_clean_accidental_recurring.json');
        if (File::exists($snapshotPath)) {
            File::delete($snapshotPath);
        }

        // 1. Dry-run MUST make zero DB writes
        $this->artisan('payroll:clean-accidental-recurring')
            ->assertExitCode(0);
        $afterDryRun = json_decode((string) DB::table('employee_infos')->where('employeeCode', '20083')->value('additionObjects'), true);
        $this->assertTrue($afterDryRun[0]['recurring_default']);
        $this->assertTrue($afterDryRun[1]['recurring_default']);

        // 2. --apply cleans Basic Pay & HRA on 20083, keeps Charge Allowance & 10023 intact, writes snapshot
        $this->artisan('payroll:clean-accidental-recurring', [
            '--apply' => true,
            '--snapshot' => $snapshotPath,
        ])->assertExitCode(0);
        $this->assertFileExists($snapshotPath);

        $afterApply = json_decode((string) DB::table('employee_infos')->where('employeeCode', '20083')->value('additionObjects'), true);
        $this->assertArrayNotHasKey('recurring_default', $afterApply[0]); // Basic Pay cleaned
        $this->assertArrayNotHasKey('recurring_default', $afterApply[1]); // HRA cleaned
        $this->assertTrue($afterApply[2]['recurring_default']);            // Charge Allowance preserved

        $afterProtected = json_decode((string) DB::table('employee_infos')->where('employeeCode', '10023')->value('additionObjects'), true);
        $this->assertTrue($afterProtected[0]['recurring_default']);        // 10023 preserved

        // 3. --rollback restores exact original state
        $this->artisan('payroll:clean-accidental-recurring', [
            '--rollback' => $snapshotPath,
        ])->assertExitCode(0);

        $afterRollback = json_decode((string) DB::table('employee_infos')->where('employeeCode', '20083')->value('additionObjects'), true);
        $this->assertTrue($afterRollback[0]['recurring_default']);
        $this->assertTrue($afterRollback[1]['recurring_default']);

        File::delete($snapshotPath);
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
        Schema::create('user_roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
        });
        Schema::create('pay_scales', function (Blueprint $table): void {
            $table->id();
            $table->string('scale_name');
            $table->boolean('isActive')->default(true);
        });
        Schema::create('grades', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('pay_scale_id')->nullable();
            $table->string('grade_name');
            $table->unsignedInteger('grade_number')->nullable();
        });
        Schema::create('payroll_groups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('grade_id')->nullable();
        });
        Schema::create('payroll_component_types', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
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
        Schema::create('salary_setup_default_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->json('before_components');
            $table->json('after_components');
            $table->string('reason', 500);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    private function seedFixtures(): void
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
            ['id' => 6, 'name' => 'Charge Allowance'],
        ]);
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'email' => 'admin@kau.ac.bd', 'gender' => 'male', 'isActive' => 1],
            ['id' => 2, 'name' => 'Employee 10050', 'email' => '10050@kau.ac.bd', 'gender' => 'male', 'isActive' => 1],
        ]);
        DB::table('user_roles')->insert([
            ['user_id' => 1, 'role_id' => 1],
            ['user_id' => 2, 'role_id' => 2],
        ]);
        DB::table('employee_infos')->insert([
            'user_id' => 2,
            'pay_scale_id' => 2,
            'payroll_group_id' => 1,
            'employeeCode' => '10050',
            'jobStatus' => 'permanent',
            'gpf_exempt' => 0,
            'holdIncrement' => 0,
            'additionObjects' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'calcType' => 'fixed', 'amount' => 50000.00],
                ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'calcType' => 'percentage', 'amount' => 40.0],
                ['payroll_component_type_id' => 3, 'name' => 'Medical Allowance', 'calcType' => 'fixed', 'amount' => 1500.00],
            ]),
            'substractionObjects' => json_encode([
                ['payroll_component_type_id' => 4, 'name' => 'General Provident Fund', 'calcType' => 'percentage', 'amount' => 10.0],
                ['payroll_component_type_id' => 5, 'name' => 'Revenue Stamp', 'calcType' => 'fixed', 'amount' => 10.00],
            ]),
            'updated_at' => '2026-12-01 10:00:00',
        ]);
    }
}
