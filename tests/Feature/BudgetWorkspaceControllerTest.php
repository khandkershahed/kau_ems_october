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

        // 4) PATCH FY-scoped 3-slice override: 5×35500 + 1×48000 + 6×50400 = 527900, 5×3550 SB = 17750
        $this->actingAs($this->admin)
            ->patchJson(route('budget.lines.update', $line->id), [
                'present_post_joining_date' => '2024-07-01',
                'appointment_type' => 'Direct',
                'promotion_count' => 1,
                'upgradation_count' => 0,
                'basic_slice_1_months' => 5,
                'basic_slice_1_rate' => 35500,
                'basic_slice_2_months' => 1,
                'basic_slice_2_rate' => 48000,
                'basic_slice_3_months' => 6,
                'basic_slice_3_rate' => 50400,
                'special_benefit_months' => 5,
                'special_benefit_rate' => 3550,
                'allowance_overrides_json' => [
                    'others_allowance' => ['months' => 12, 'monthly_rate' => 1000],
                ],
                'override_note' => 'Mid-year study leave return',
            ])
            ->assertOk();

        $line->refresh();
        $this->assertTrue($line->is_overridden);
        $this->assertSame(527900.0, $line->annual_basic_total);
        $this->assertSame(17750.0, $line->special_benefit_total);
        $this->assertSame(12000.0, $line->others_allowance);
        $expectedAf = round($line->house_rent_allowance + $line->festival_bonus + $line->bangla_new_year_allowance + $line->recreation_allowance + 12000.0, 2);
        $this->assertSame($expectedAf, $line->total_allowances);
        $this->assertSame(round(527900.0 + 17750.0 + $expectedAf, 2), $line->grand_total);

        // 5) Recalculate WITHOUT reset_overrides preserves overridden row
        $this->actingAs($this->admin)
            ->postJson(route('budget.recalculate'), ['fy' => '2026-27', 'reset_overrides' => false])
            ->assertOk()
            ->assertJsonPath('result.skipped_overridden', 1);

        $this->assertSame(527900.0, BudgetEmployeeLine::findOrFail($line->id)->annual_basic_total);

        // 6) Update & Delete vacant post cleanly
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
}
