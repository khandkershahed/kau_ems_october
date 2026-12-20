<?php

namespace Tests\Feature;

use App\Models\BudgetEmployeeLine;
use App\Models\BudgetFiscalYear;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class BudgetBulkFy202728Test extends TestCase
{
    private BudgetFiscalYear $fy2627;

    /** @var list<string> */
    private array $snapshotsBeforeTest = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->buildSchema();
        (require database_path('migrations/2026_12_19_000001_create_budget_tables.php'))->up();
        (require database_path('migrations/2026_12_20_000001_upgrade_budget_dynamic_slices_and_policy.php'))->up();

        $this->fy2627 = BudgetFiscalYear::create([
            'code' => '2026-27',
            'start_date' => '2026-07-01',
            'end_date' => '2027-06-30',
            'status' => 'draft',
        ]);

        $this->seedFixtures();

        $snapshotDir = storage_path('app/budget-snapshots');
        $this->snapshotsBeforeTest = File::isDirectory($snapshotDir)
            ? array_map(static fn ($f): string => $f->getPathname(), File::files($snapshotDir))
            : [];
    }

    protected function tearDown(): void
    {
        $snapshotDir = storage_path('app/budget-snapshots');
        if (File::isDirectory($snapshotDir)) {
            foreach (File::files($snapshotDir) as $file) {
                $path = $file->getPathname();
                if (!in_array($path, $this->snapshotsBeforeTest, true)) {
                    File::delete($path);
                }
            }
        }

        parent::tearDown();
    }

    public function test_dry_run_makes_zero_database_writes_and_warns_about_null_date_lecturer(): void
    {
        $fyCountBefore = BudgetFiscalYear::query()->count();
        $lineCountBefore = BudgetEmployeeLine::query()->count();
        $fy2627SumBefore = (float) BudgetEmployeeLine::query()
            ->where('budget_fiscal_year_id', $this->fy2627->id)
            ->sum('grand_total');

        $exitCode = Artisan::call('budget:bulk-fy2027-28');

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('DRY-RUN MODE', $output);
        $this->assertStringContainsString('Zero database writes made', $output);
        $this->assertStringContainsString('R1: 8 Officers', $output);
        $this->assertStringContainsString('R2: Grade 7 Officers', $output);
        $this->assertStringContainsString('R3: Lecturers (<2025-01-01)', $output);
        $this->assertStringContainsString('R4: Grade 10', $output);
        $this->assertStringContainsString('R10: Grade 20', $output);
        // Warning for Lecturer with NULL joining_date (code 10099)
        $this->assertStringContainsString('NULL or invalid joining_date', $output);
        $this->assertStringContainsString('10099', $output);

        // Zero DB writes (FY 2027-28 row was NOT even created during dry-run)
        $this->assertSame($fyCountBefore, BudgetFiscalYear::query()->count());
        $this->assertSame($lineCountBefore, BudgetEmployeeLine::query()->count());
        $this->assertNull(BudgetFiscalYear::query()->where('code', '2027-28')->first());
        $this->assertEqualsWithDelta(
            $fy2627SumBefore,
            (float) BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $this->fy2627->id)->sum('grand_total'),
            0.001
        );
    }

    public function test_apply_initializes_fy2027_28_applies_priority_rules_leaves_fy2026_27_untouched_and_rollbacks(): void
    {
        $fy2627SnapshotBefore = BudgetEmployeeLine::query()
            ->where('budget_fiscal_year_id', $this->fy2627->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (BudgetEmployeeLine $l): array => $l->toArray())
            ->all();

        $exitCode = Artisan::call('budget:bulk-fy2027-28', [
            '--apply' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/Pre-change snapshot saved to:\s*(.+\.json)/', $output);
        preg_match('/Pre-change snapshot saved to:\s*(.+\.json)/', $output, $m);
        $snapshotPath = trim($m[1]);
        $this->assertFileExists($snapshotPath);

        /** @var BudgetFiscalYear $fy2728 */
        $fy2728 = BudgetFiscalYear::query()->where('code', '2027-28')->firstOrFail();
        $this->assertSame('2027-07-01', $fy2728->start_date->format('Y-m-d'));
        $this->assertSame('2028-06-30', $fy2728->end_date->format('Y-m-d'));

        // Verify FY 2026-27 is byte-for-byte untouched
        $fy2627SnapshotAfter = BudgetEmployeeLine::query()
            ->where('budget_fiscal_year_id', $this->fy2627->id)
            ->orderBy('id')
            ->get()
            ->map(static fn (BudgetEmployeeLine $l): array => $l->toArray())
            ->all();
        $this->assertSame($fy2627SnapshotBefore, $fy2627SnapshotAfter);

        // 1. Rule 1 Officer 10026 (even though grade is 10, R1 beats R4!)
        // Basic: 12 * 103500 = 1,242,000
        // HRA: 6 * 20800 + 6 * 31050 = 124800 + 186300 = 311,100
        // Medical (age >= 50 on 2028-01-01): 6 * 1500 + 6 * 4000 = 33,000
        // Festival: 207,000 | Recr (baseline > 0): 103,500 | Boishakh (20%): 20,700
        // Mobile preserved: 12,000
        $line10026 = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 1)->firstOrFail();
        $this->assertTrue($line10026->is_overridden);
        $this->assertEqualsWithDelta(1242000.00, $line10026->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(311100.00, $line10026->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(33000.00, $line10026->medical_allowance, 0.001);
        $this->assertEqualsWithDelta(207000.00, $line10026->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(103500.00, $line10026->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(20700.00, $line10026->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(12000.00, $line10026->mobile_allowance, 0.001);
        $this->assertSame('fy2728_r1_8_officers_to_g4', $line10026->override_audit_json[count($line10026->override_audit_json) - 1]['rule']);

        // 2. Rule 2 Grade 7 Officer 20010 (even though grade is 10, R2 beats R4!)
        // Basic: 12 * 86000 = 1,032,000
        // HRA: 6 * 13050 + 6 * 30100 = 78300 + 180600 = 258,900
        // Medical (age < 50 on 2028-01-01): 6 * 1500 + 6 * 3000 = 27,000
        // Festival: 172,000 | Recr (0 in baseline, no 3-yr anniversary): 0 | Boishakh: 17,200
        $line20010 = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 2)->firstOrFail();
        $this->assertEqualsWithDelta(1032000.00, $line20010->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(258900.00, $line20010->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(27000.00, $line20010->medical_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line20010->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(172000.00, $line20010->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(17200.00, $line20010->bangla_new_year_allowance, 0.001);
        $this->assertSame('fy2728_r2_g7_officers', $line20010->override_audit_json[count($line20010->override_audit_json) - 1]['rule']);

        // 3. Rule 3 Lecturer joined 2022-03-10 (< 2025-01-01) -> Grade 6 (beats Grade 10 if applicable)
        // Basic: 12 * 78300 = 939,600 | HRA: 6 * 20800 + 6 * 27405 = 289,230
        // Also hits 6-year anniversary on 2028-03-10 (inside 2027-07-01..2028-06-30) => Recreation = 78,300
        $lineLectPre = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 3)->firstOrFail();
        $this->assertEqualsWithDelta(939600.00, $lineLectPre->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(289230.00, $lineLectPre->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(78300.00, $lineLectPre->recreation_allowance, 0.001);
        $this->assertSame('fy2728_r3_lecturers_pre2025_to_g6', $lineLectPre->override_audit_json[count($lineLectPre->override_audit_json) - 1]['rule']);

        // 4. Lecturer joined 2025-06-01 (>= 2025-01-01) -> NOT matched by Rule 3 (stays Grade 9 baseline)
        // July 2027 approved fixation basic = 50,000 (overrides fy2627 basic 42,000)
        $lineLectPost = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 4)->firstOrFail();
        $this->assertFalse($lineLectPost->is_overridden);
        $this->assertEqualsWithDelta(600000.00, $lineLectPost->annual_basic_total, 0.001); // 12 * 50000

        // 5. Lecturer with NULL joining_date (code 10099) -> NOT matched by Rule 3
        $lineLectNull = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 5)->firstOrFail();
        $this->assertFalse($lineLectNull->is_overridden);

        // 6. Regular Grade 10 (user 6) -> Rule 4 (Basic 46,200, HRA 9,900 / 35%=16,170)
        $lineG10 = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 6)->firstOrFail();
        $this->assertEqualsWithDelta(554400.00, $lineG10->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(156420.00, $lineG10->house_rent_allowance, 0.001); // 6*9900 + 6*16170
        $this->assertSame('fy2728_r4_g10_to_g9', $lineG10->override_audit_json[count($lineG10->override_audit_json) - 1]['rule']);

        // 7. Regular Grade 20 (user 7) -> Rule 10 (Basic 24,400, HRA 6,000 / 50%=12,200)
        // Tiffin (Grades 11-20): 6 * (2400/12=200) + 6 * 500 = 1200 + 3000 = 4,200
        $lineG20 = BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->where('user_id', 7)->firstOrFail();
        $this->assertEqualsWithDelta(292800.00, $lineG20->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(109200.00, $lineG20->house_rent_allowance, 0.001); // 6*6000 + 6*12200
        $this->assertEqualsWithDelta(4200.00, $lineG20->tiffin_allowance, 0.001);
        $this->assertSame('fy2728_r10_g20_to_g18', $lineG20->override_audit_json[count($lineG20->override_audit_json) - 1]['rule']);

        // Rollback removes all newly created FY 2027-28 lines cleanly
        $rbCode = Artisan::call('budget:bulk-fy2027-28', [
            '--rollback' => $snapshotPath,
        ]);
        $this->assertSame(0, $rbCode);
        $this->assertSame(0, BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $fy2728->id)->count());
    }

    public function test_floor_protection_prevents_downward_cuts_and_rollback_restores_exact_totals(): void
    {
        $fy2728 = BudgetFiscalYear::create([
            'code' => '2027-28',
            'start_date' => '2027-07-01',
            'end_date' => '2028-06-30',
            'status' => 'draft',
        ]);

        // Seed existing FY 2027-28 line for Grade 20 user 7 with higher Basic (28,000 > 24,400)
        // and higher Jul-Dec HRA (7,000 > 6,000) and Jan-Jun HRA (15,000 > 14,000)
        $existingLine = BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $fy2728->id,
            'user_id' => 7,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 28000,
            'annual_basic_total' => 336000,
            'basic_slices_json' => [['label' => 'Jul 2027–Jun 2028', 'months' => 12, 'rate' => 28000]],
            'house_rent_allowance' => 132000, // 6*7000 + 6*15000
            'medical_allowance' => 27000,
            'tiffin_allowance' => 4200,
            'festival_bonus' => 56000,
            'recreation_allowance' => 28000,
            'bangla_new_year_allowance' => 5600,
            'allowance_overrides_json' => [
                'house_rent_allowance' => [
                    'kind' => 'monthly',
                    'slices' => [
                        ['label' => 'Jul–Dec 2027', 'months' => 6, 'rate' => 7000],
                        ['label' => 'Jan–Jun 2028', 'months' => 6, 'rate' => 15000],
                    ],
                ],
            ],
            'total_allowances' => 252800,
            'grand_total' => 588800,
            'is_overridden' => false,
        ]);

        $preRunTotal = (float) $existingLine->grand_total;

        // Default (--allow-decrease=false): floor MUST keep Basic 28,000 and HRA 7,000/15,000
        $exitCode = Artisan::call('budget:bulk-fy2027-28', ['--apply' => true]);
        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('Floor Protection Events', $output);
        preg_match('/Pre-change snapshot saved to:\s*(.+\.json)/', $output, $m);
        $snapshotPath = trim($m[1]);

        $after = $existingLine->fresh();
        $this->assertEqualsWithDelta(336000.00, $after->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(132000.00, $after->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta($preRunTotal, $after->grand_total, 0.001);

        // Now test --allow-decrease with --include-overridden
        $exitCodeDec = Artisan::call('budget:bulk-fy2027-28', [
            '--allow-decrease' => true,
            '--include-overridden' => true,
            '--apply' => true,
        ]);
        $this->assertSame(0, $exitCodeDec);
        $afterDec = $existingLine->fresh();
        $this->assertEqualsWithDelta(292800.00, $afterDec->annual_basic_total, 0.001); // 12 * 24400
        $this->assertEqualsWithDelta(109200.00, $afterDec->house_rent_allowance, 0.001); // 6*6000 + 6*12200

        // Rollback first snapshot restores exact original state
        Artisan::call('budget:bulk-fy2027-28', ['--rollback' => $snapshotPath]);
        $restored = $existingLine->fresh();
        $this->assertEqualsWithDelta($preRunTotal, $restored->grand_total, 0.001);
        $this->assertFalse($restored->is_overridden);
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
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->boolean('isActive')->default(true);
            $t->timestamps();
        });
        Schema::create('joining_dates', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('joining_date')->nullable();
            $t->timestamps();
        });
        Schema::create('bids', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('date_of_birth')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('payroll_group_id')->nullable();
            $t->unsignedBigInteger('joining_date_id')->nullable();
            $t->string('employeeCode');
            $t->timestamps();
        });
        Schema::create('salary_fixations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('approved');
            $t->timestamps();
        });
        Schema::create('salary_fixation_pay_schedules', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('salary_fixation_id');
            $t->unsignedBigInteger('user_id');
            $t->date('effective_date');
            $t->unsignedInteger('grade_number');
            $t->decimal('payable_basic', 12, 2);
            $t->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::table('pay_scales')->insert(['id' => 1, 'scale_name' => 'Govt. Pay Scale']);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 1, 'grade_name' => 'Grade 9'],
            ['id' => 2, 'pay_scale_id' => 1, 'grade_name' => 'Grade 10'],
            ['id' => 3, 'pay_scale_id' => 1, 'grade_name' => 'Grade 20'],
        ]);
        DB::table('payroll_group_types')->insert([
            ['id' => 1, 'group_name' => 'Deputy Registrar'],
            ['id' => 2, 'group_name' => 'Lecturer'],
            ['id' => 3, 'group_name' => 'Assistant Officer'],
            ['id' => 4, 'group_name' => 'Office Assistant'],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 2, 'payroll_group_type_id' => 1], // Grade 10 Officer
            ['id' => 2, 'grade_id' => 1, 'payroll_group_type_id' => 2], // Grade 9 Lecturer
            ['id' => 3, 'grade_id' => 2, 'payroll_group_type_id' => 3], // Grade 10 Assistant Officer
            ['id' => 4, 'grade_id' => 3, 'payroll_group_type_id' => 4], // Grade 20 Office Assistant
        ]);

        $employees = [
            ['id' => 1, 'code' => '10026', 'name' => 'Officer R1',          'pg' => 1, 'jd' => '2018-01-01', 'dob' => '1975-01-01', 'basic26' => 40000, 'hra26' => 15000, 'recr26' => 40000, 'tiffin26' => 0,    'mobile26' => 12000],
            ['id' => 2, 'code' => '20010', 'name' => 'Officer R2',          'pg' => 1, 'jd' => '2026-01-01', 'dob' => '1990-01-01', 'basic26' => 38000, 'hra26' => 12000, 'recr26' => 0,     'tiffin26' => 0,    'mobile26' => 0],
            ['id' => 3, 'code' => '10088', 'name' => 'Lecturer Pre2025',    'pg' => 2, 'jd' => '2022-03-10', 'dob' => '1993-05-01', 'basic26' => 42000, 'hra26' => 16000, 'recr26' => 0,     'tiffin26' => 0,    'mobile26' => 0],
            ['id' => 4, 'code' => '10089', 'name' => 'Lecturer Post2025',   'pg' => 2, 'jd' => '2025-06-01', 'dob' => '1996-05-01', 'basic26' => 42000, 'hra26' => 16000, 'recr26' => 0,     'tiffin26' => 0,    'mobile26' => 0],
            ['id' => 5, 'code' => '10099', 'name' => 'Lecturer NullDate',   'pg' => 2, 'jd' => null,         'dob' => '1994-05-01', 'basic26' => 42000, 'hra26' => 16000, 'recr26' => 0,     'tiffin26' => 0,    'mobile26' => 0],
            ['id' => 6, 'code' => '20090', 'name' => 'Regular Grade 10',    'pg' => 3, 'jd' => '2020-01-01', 'dob' => '1988-01-01', 'basic26' => 37400, 'hra26' => 9900,  'recr26' => 0,     'tiffin26' => 0,    'mobile26' => 0],
            ['id' => 7, 'code' => '40001', 'name' => 'Regular Grade 20',    'pg' => 4, 'jd' => '2020-01-01', 'dob' => '1988-01-01', 'basic26' => 23350, 'hra26' => 6000,  'recr26' => 0,     'tiffin26' => 2400, 'mobile26' => 0],
        ];

        foreach ($employees as $e) {
            DB::table('users')->insert(['id' => $e['id'], 'name' => $e['name'], 'isActive' => 1]);
            $jdId = DB::table('joining_dates')->insertGetId(['user_id' => $e['id'], 'joining_date' => $e['jd']]);
            DB::table('bids')->insert(['user_id' => $e['id'], 'date_of_birth' => $e['dob']]);
            DB::table('employee_infos')->insert([
                'user_id' => $e['id'],
                'payroll_group_id' => $e['pg'],
                'joining_date_id' => $jdId,
                'employeeCode' => $e['code'],
            ]);

            BudgetEmployeeLine::create([
                'budget_fiscal_year_id' => $this->fy2627->id,
                'user_id' => $e['id'],
                'basic_slice_1_months' => 6,
                'basic_slice_1_rate' => $e['basic26'] - 2000,
                'basic_slice_2_months' => 6,
                'basic_slice_2_rate' => $e['basic26'],
                'annual_basic_total' => 6 * ($e['basic26'] - 2000) + 6 * $e['basic26'],
                'basic_slices_json' => [
                    ['label' => 'Jul–Dec', 'months' => 6, 'rate' => $e['basic26'] - 2000],
                    ['label' => 'Jan–Jun', 'months' => 6, 'rate' => $e['basic26']],
                ],
                'house_rent_allowance' => 12 * $e['hra26'],
                'medical_allowance' => 18000, // 1500/mo
                'tiffin_allowance' => $e['tiffin26'],
                'mobile_allowance' => $e['mobile26'],
                'festival_bonus' => 2 * $e['basic26'],
                'recreation_allowance' => $e['recr26'],
                'bangla_new_year_allowance' => round($e['basic26'] * 0.20, 2),
                'allowance_overrides_json' => [
                    'house_rent_allowance' => [
                        'kind' => 'monthly',
                        'slices' => [
                            ['label' => 'Jul–Dec', 'months' => 6, 'rate' => $e['hra26']],
                            ['label' => 'Jan–Jun', 'months' => 6, 'rate' => $e['hra26']],
                        ],
                    ],
                ],
                'total_allowances' => 12 * $e['hra26'] + 18000 + $e['tiffin26'] + $e['mobile26'] + 2 * $e['basic26'] + $e['recr26'] + round($e['basic26'] * 0.20, 2),
                'grand_total' => 6 * ($e['basic26'] - 2000) + 6 * $e['basic26'] + 12 * $e['hra26'] + 18000 + $e['tiffin26'] + $e['mobile26'] + 2 * $e['basic26'] + $e['recr26'] + round($e['basic26'] * 0.20, 2),
                'is_overridden' => false,
            ]);
        }

        // Approved July 1, 2027 fixation for Lecturer Post2025 (user 4): basic 50,000
        $fixId = DB::table('salary_fixations')->insertGetId(['user_id' => 4, 'status' => 'approved']);
        DB::table('salary_fixation_pay_schedules')->insert([
            'salary_fixation_id' => $fixId,
            'user_id' => 4,
            'effective_date' => '2027-07-01',
            'grade_number' => 9,
            'payable_basic' => 50000.00,
        ]);
    }
}
