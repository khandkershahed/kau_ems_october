<?php

namespace Tests\Feature;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use App\Models\BudgetVacantPost;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class BudgetWorkspaceControllerTest extends TestCase
{
    private User $admin;
    private BudgetFiscalYear $fy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->buildSchema();
        (require database_path('migrations/2026_12_19_000001_create_budget_tables.php'))->up();
        (require database_path('migrations/2026_12_20_000001_upgrade_budget_dynamic_slices_and_policy.php'))->up();
        $this->seedFixtures();

        $this->admin = User::findOrFail(1);
        $this->fy = BudgetFiscalYear::create([
            'code' => '2026-27',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'draft',
        ]);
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
        Schema::create('department_offices', function (Blueprint $t) {
            $t->id();
            $t->string('name');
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
        Schema::create('payroll_component_types', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('gender')->nullable();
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
        Schema::create('bids', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->date('date_of_birth')->nullable();
            $t->timestamps();
        });
        Schema::create('religions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('religion')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('department_office_id')->nullable();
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
            $t->string('grade')->default('');
            $t->string('monthId', 4);
            $t->unsignedSmallInteger('salaryGenerationYear');
            $t->longText('salaryAllowanceCalcObject')->nullable();
            $t->longText('salaryDeductionCalcObject')->nullable();
            $t->timestamps();
        });
        Schema::create('salary_fixations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedTinyInteger('grade_number');
            $t->decimal('old_basic', 14, 2);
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

    private function seedFixtures(): void
    {
        DB::table('pay_scales')->insert(['id' => 1, 'scale_name' => 'Govt. Pay Scale 2026']);
        DB::table('grades')->insert(['id' => 1, 'pay_scale_id' => 1, 'grade_name' => 'Grade 6']);
        DB::table('payroll_group_types')->insert(['id' => 1, 'group_name' => 'Assistant Professor']);
        DB::table('payroll_groups')->insert(['id' => 1, 'grade_id' => 1, 'payroll_group_type_id' => 1]);
        DB::table('department_offices')->insert(['id' => 1, 'name' => 'Agronomy']);
        DB::table('user_categories')->insert(['id' => 1, 'name' => 'Teacher']);
        DB::table('payroll_component_types')->insert([
            ['id' => 1, 'name' => 'Basic Pay'],
            ['id' => 2, 'name' => 'House Rent Allowance'],
            ['id' => 3, 'name' => 'Medical Allowance'],
            ['id' => 4, 'name' => 'Special Benefit'],
        ]);

        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Dr. Existing Teacher',
            'email' => 'teacher@example.test',
            'gender' => 'Male',
            'isActive' => 1,
        ]);
        DB::table('user_user_categories')->insert(['user_id' => 1, 'user_category_id' => 1]);
        $jdId = DB::table('joining_dates')->insertGetId(['user_id' => 1, 'joining_date' => '2021-01-01']);
        DB::table('bids')->insert(['user_id' => 1, 'date_of_birth' => '1988-05-10']);
        DB::table('religions')->insert(['user_id' => 1, 'religion' => 'Islam']);
        DB::table('employee_infos')->insert([
            'user_id' => 1,
            'department_office_id' => 1,
            'joining_date_id' => $jdId,
            'pay_scale_id' => 1,
            'payroll_group_id' => 1,
            'employeeCode' => '10001',
            'jobStatus' => 'permanent',
            'holdIncrement' => 0,
            'additionObjects' => json_encode([]),
            'substractionObjects' => json_encode([]),
        ]);

        $fixId = DB::table('salary_fixations')->insertGetId([
            'user_id' => 1,
            'grade_number' => 6,
            'old_basic' => 35500,
            'status' => 'approved',
        ]);
        DB::table('salary_fixation_pay_schedules')->insert([
            ['salary_fixation_id' => $fixId, 'user_id' => 1, 'effective_date' => '2026-07-01', 'payable_basic' => 48000, 'grade_number' => 6],
            ['salary_fixation_id' => $fixId, 'user_id' => 1, 'effective_date' => '2027-01-01', 'payable_basic' => 50400, 'grade_number' => 6],
        ]);

        DB::table('salary_generates')->insert([
            'user_id' => 1,
            'grade' => 'Grade 6',
            'salaryGenerationYear' => 2026,
            'monthId' => '11',
            'salaryAllowanceCalcObject' => json_encode([
                ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 48000, 'arrear_amount' => 0, 'calculated_amount' => 48000],
                ['payroll_component_type_id' => 2, 'name' => 'House Rent Allowance', 'current_amount' => 20000, 'arrear_amount' => 0, 'calculated_amount' => 20000],
            ]),
            'salaryDeductionCalcObject' => json_encode([]),
        ]);
    }

    public function test_budget_workspace_override_recalculate_and_vacant_posts_isolation(): void
    {
        // 1) Initial recalculate
        $this->actingAs($this->admin)
            ->postJson(route('budget.recalculate'), ['fy' => '2026-27'])
            ->assertOk()
            ->assertJsonPath('result.created', 1);

        $line = BudgetEmployeeLine::where('user_id', 1)->firstOrFail();

        // 2) Add a vacant post — MUST NOT affect Top Table totals
        $vacantRes = $this->actingAs($this->admin)
            ->postJson(route('budget.vacant-posts.store'), [
                'fy' => '2026-27',
                'category' => 'Teacher',
                'sub_category' => 'Lecturer',
                'designation' => 'Lecturer (Proposed)',
                'grade_number' => 9,
                'starting_basic' => 22000,
                'post_count' => 2,
                'months' => 12,
                'special_benefit_total' => 0,
                'allowance_totals_json' => ['house_rent_allowance' => 100000],
            ])
            ->assertCreated();

        $postId = (int) $vacantRes->json('post.id');
        $this->assertSame(628000.0, (float) $vacantRes->json('post.grand_total'));

        // 3) GET /dashboard/budget renders Budget/Index and Top Table excludes vacant post
        $this->actingAs($this->admin)
            ->get(route('budget.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Budget/Index')
                ->where('summary.total_employees', 1)
                ->where('topTableSummary.grand_total.count', 1)
                ->has('vacantPosts', 1)
            );

        // 4) PATCH dynamic 4-slice Basic Pay (decimal months: 3 + 2.5 + 0.5 + 6 = 12) & multi-slice allowances
        $this->actingAs($this->admin)
            ->patchJson(route('budget.lines.update', $line->id), [
                'present_post_joining_date' => '2024-07-01',
                'appointment_type' => 'Direct',
                'promotion_count' => 1,
                'upgradation_count' => 0,
                'basic_slices' => [
                    ['label' => 'Jul–Sep 2026', 'months' => 3, 'rate' => 35500],
                    ['label' => 'Oct–mid Dec', 'months' => 2.5, 'rate' => 40000],
                    ['label' => 'Late Dec', 'months' => 0.5, 'rate' => 48000],
                    ['label' => 'Jan–Jun 2027', 'months' => 6, 'rate' => 50400],
                ],
                'special_benefit_slices' => [
                    ['label' => 'Jul–Nov 2026', 'months' => 5, 'rate' => 3550],
                ],
                'allowance_overrides' => [
                    'others_allowance' => [
                        'kind' => 'monthly',
                        'slices' => [
                            ['label' => 'Jul–Dec', 'months' => 6, 'rate' => 1000],
                            ['label' => 'Jan–Jun', 'months' => 6, 'rate' => 1500],
                        ],
                    ],
                    'festival_bonus' => [
                        'kind' => 'multiplier',
                        'count' => 2,
                        'base' => 35500,
                    ],
                    'bangla_new_year_allowance' => [
                        'kind' => 'percentage',
                        'percent' => 20,
                        'base' => 35500,
                    ],
                ],
                'override_note' => '4-slice mid-year study leave return',
            ])
            ->assertOk();

        // 3×35500 + 2.5×40000 + 0.5×48000 + 6×50400 = 106500 + 100000 + 24000 + 302400 = 532900
        $line->refresh();
        $this->assertTrue($line->is_overridden);
        $this->assertCount(4, $line->basic_slices_json);
        $this->assertSame(532900.0, $line->annual_basic_total);
        $this->assertSame(17750.0, $line->special_benefit_total);
        $this->assertSame(15000.0, $line->others_allowance); // 6×1000 + 6×1500
        $this->assertNotNull($line->override_audit_json);
        $this->assertSame($this->admin->id, $line->override_audit_json['updated_by']);
        // 532900 < 12×48000 (576000) => UNDER_BUDGET_BASIC bilingual warning emitted
        $codes = array_column($line->warnings_json ?? [], 'code');
        $this->assertContains('UNDER_BUDGET_BASIC', $codes);

        $expectedAf = round($line->house_rent_allowance + 71000.0 + 7100.0 + $line->recreation_allowance + 15000.0, 2);
        $this->assertSame($expectedAf, $line->total_allowances);
        $this->assertSame(round(532900.0 + 17750.0 + $expectedAf, 2), $line->grand_total);

        // 5) Recalculate WITHOUT reset_overrides preserves overridden row
        $this->actingAs($this->admin)
            ->postJson(route('budget.recalculate'), ['fiscal_year' => '2026-27', 'reset_overrides' => false])
            ->assertOk()
            ->assertJsonPath('result.skipped_overridden', 1);

        $this->assertSame(532900.0, BudgetEmployeeLine::findOrFail($line->id)->annual_basic_total);

        // 6) DB-driven FY creation & switching without corrupting 2026-27
        $this->actingAs($this->admin)
            ->postJson(route('budget.fiscal-years.store'), [
                'code' => '2027-28',
                'start_date' => '2027-07-01',
                'end_date' => '2028-06-30',
                'notes' => 'Draft next FY',
            ])
            ->assertCreated()
            ->assertJsonPath('fiscalYear.code', '2027-28');

        $this->actingAs($this->admin)
            ->get(route('budget.index', ['fiscal_year' => '2027-28']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Budget/Index')
                ->where('fiscalYear.code', '2027-28')
                ->has('fiscalYears', 2)
                ->where('summary.total_employees', 0)
            );

        // 2026-27 remains completely untouched
        $this->assertSame(532900.0, BudgetEmployeeLine::where('budget_fiscal_year_id', $this->fy->id)->where('user_id', 1)->firstOrFail()->annual_basic_total);

        // 7) Update & Delete vacant post cleanly
        $this->actingAs($this->admin)
            ->patchJson(route('budget.vacant-posts.update', $postId), [
                'category' => 'Teacher',
                'sub_category' => 'Lecturer',
                'designation' => 'Lecturer (Updated)',
                'grade_number' => 9,
                'starting_basic' => 22000,
                'post_count' => 1,
                'months' => 12,
                'special_benefit_total' => 0,
                'allowance_totals_json' => [],
            ])
            ->assertOk()
            ->assertJsonPath('post.designation', 'Lecturer (Updated)');

        $this->actingAs($this->admin)
            ->deleteJson(route('budget.vacant-posts.destroy', $postId))
            ->assertOk();

        $this->assertSame(0, BudgetVacantPost::count());
    }

    public function test_bulk_update_saves_multiple_rows_transactionally_and_preserves_untouched(): void
    {
        // Add second and third active employees
        foreach ([2 => '10002', 3 => '10003'] as $uid => $code) {
            DB::table('users')->insert([
                'id' => $uid,
                'name' => "Employee {$uid}",
                'email' => "emp{$uid}@example.test",
                'gender' => 'Male',
                'isActive' => 1,
            ]);
            DB::table('user_user_categories')->insert(['user_id' => $uid, 'user_category_id' => 1]);
            $jdId = DB::table('joining_dates')->insertGetId(['user_id' => $uid, 'joining_date' => '2022-01-01']);
            DB::table('bids')->insert(['user_id' => $uid, 'date_of_birth' => '1990-01-01']);
            DB::table('employee_infos')->insert([
                'user_id' => $uid,
                'department_office_id' => 1,
                'joining_date_id' => $jdId,
                'pay_scale_id' => 1,
                'payroll_group_id' => 1,
                'employeeCode' => $code,
                'jobStatus' => 'permanent',
                'holdIncrement' => 0,
                'additionObjects' => json_encode([]),
                'substractionObjects' => json_encode([]),
            ]);
            DB::table('salary_generates')->insert([
                'user_id' => $uid,
                'grade' => 'Grade 6',
                'salaryGenerationYear' => 2026,
                'monthId' => '11',
                'salaryAllowanceCalcObject' => json_encode([
                    ['payroll_component_type_id' => 1, 'name' => 'Basic Pay', 'current_amount' => 40000, 'arrear_amount' => 0, 'calculated_amount' => 40000],
                ]),
                'salaryDeductionCalcObject' => json_encode([]),
            ]);
        }

        $this->actingAs($this->admin)
            ->postJson(route('budget.recalculate'), ['fiscal_year' => '2026-27'])
            ->assertOk()
            ->assertJsonPath('result.created', 3);

        $line1 = BudgetEmployeeLine::where('user_id', 1)->firstOrFail();
        $line2 = BudgetEmployeeLine::where('user_id', 2)->firstOrFail();
        $line3 = BudgetEmployeeLine::where('user_id', 3)->firstOrFail();
        $untouchedTotal = $line3->grand_total;

        // Bulk update ONLY lines 1 and 2 via Sheet View endpoint
        $this->actingAs($this->admin)
            ->postJson(route('budget.lines.bulk-update'), [
                'fiscal_year' => '2026-27',
                'lines' => [
                    [
                        'id' => $line1->id,
                        'annual_basic_total' => 600000,
                        'special_benefit_total' => 0,
                        'others_allowance' => 5000,
                    ],
                    [
                        'id' => $line2->id,
                        'annual_basic_total' => 480000,
                        'special_benefit_total' => 12000,
                        'medical_allowance' => 24000,
                        'others_allowance' => 3000,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('updated_count', 2);

        $line1->refresh();
        $line2->refresh();
        $line3->refresh();

        $this->assertTrue($line1->is_overridden);
        $this->assertSame(600000.0, $line1->annual_basic_total);
        $this->assertSame(5000.0, $line1->others_allowance);
        $this->assertSame('sheet_view_bulk', $line1->override_audit_json['source']);

        $this->assertTrue($line2->is_overridden);
        $this->assertSame(480000.0, $line2->annual_basic_total);
        $this->assertSame(12000.0, $line2->special_benefit_total);
        $this->assertSame(24000.0, $line2->medical_allowance);
        $this->assertSame(3000.0, $line2->others_allowance);
        $this->assertSame(round($line2->annual_basic_total + $line2->special_benefit_total + $line2->total_allowances, 2), $line2->grand_total);
        $this->assertSame('sheet_view_bulk', $line2->override_audit_json['source']);

        // Line 3 remains untouched and not overridden
        $this->assertFalse($line3->is_overridden);
        $this->assertSame($untouchedTotal, $line3->grand_total);
    }
}
