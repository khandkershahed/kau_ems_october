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

final class BudgetBulkGradeUpgradeTest extends TestCase
{
    private BudgetFiscalYear $fy2627;
    private BudgetFiscalYear $fy2728;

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

        $this->fy2728 = BudgetFiscalYear::create([
            'code' => '2027-28',
            'start_date' => '2027-07-01',
            'end_date' => '2028-06-30',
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

    public function test_refuses_to_run_without_fiscal_year(): void
    {
        $exitCode = Artisan::call('budget:bulk-grade-upgrade');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('--fiscal-year', Artisan::output());
    }

    public function test_dry_run_makes_zero_database_writes_and_reports_floor_protection(): void
    {
        $beforeSum = (float) BudgetEmployeeLine::query()->sum('grand_total');
        $beforeOverriddenCount = BudgetEmployeeLine::query()->where('is_overridden', true)->count();

        $exitCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--fiscal-year' => '2026-27',
            '--exclude' => '20070,30036',
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('DRY-RUN MODE', $output);
        $this->assertStringContainsString('Zero database writes made', $output);
        $this->assertStringContainsString('Grade 10 (→ 9)', $output);
        $this->assertStringContainsString('Grade 11 (→ 10)', $output);
        $this->assertStringContainsString('Grade 13 (→ 11)', $output);
        $this->assertStringContainsString('Grade 16 (→ 14)', $output);
        $this->assertStringContainsString('Grade 18 (→ 16)', $output);
        $this->assertStringContainsString('Grade 19 (→ 17)', $output);
        $this->assertStringContainsString('Grade 20 (→ 18)', $output);
        $this->assertStringContainsString('20099', $output); // skipped overridden
        $this->assertStringContainsString('HRA safety floor max(existing, target) prevented downward reduction', $output);
        $this->assertStringContainsString('20033', $output);
        $this->assertStringContainsString('30121', $output);
        $this->assertStringContainsString('30018', $output);
        $this->assertStringContainsString('40003', $output);
        $this->assertStringContainsString('40005', $output);
        $this->assertStringContainsString('40024', $output);

        $this->assertEqualsWithDelta($beforeSum, (float) BudgetEmployeeLine::query()->sum('grand_total'), 0.001);
        $this->assertSame($beforeOverriddenCount, BudgetEmployeeLine::query()->where('is_overridden', true)->count());
    }

    public function test_apply_updates_grades_10_11_13_16_with_default_hra_and_safety_floor_and_rollback_restores_exact_totals(): void
    {
        $initialTotalAll = round((float) BudgetEmployeeLine::query()->sum('grand_total'), 2);
        $initialFy2627Total = round((float) BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $this->fy2627->id)->sum('grand_total'), 2);

        $line20026Before = BudgetEmployeeLine::query()->where('user_id', 1)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $line40001Before = BudgetEmployeeLine::query()->where('user_id', 12)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $line40024Before = BudgetEmployeeLine::query()->where('user_id', 13)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $lineGrade6Before = BudgetEmployeeLine::query()->where('user_id', 7)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $lineOtherFyBefore = BudgetEmployeeLine::query()->where('user_id', 1)->where('budget_fiscal_year_id', $this->fy2728->id)->firstOrFail();

        $exitCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--fiscal-year' => '2026-27',
            '--exclude' => '20070,30036',
            '--apply' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/Pre-change snapshot saved to:\s*(.+\.json)/', $output);
        preg_match('/Pre-change snapshot saved to:\s*(.+\.json)/', $output, $m);
        $snapshotPath = trim($m[1]);
        $this->assertFileExists($snapshotPath);

        // 1. Grade 10 (20026, existing HRA 8000 < 8757, recreation > 0):
        // Basic: 6 * 22000 + 6 * 37400 = 356400
        // HRA (default G10=8757 Jul–Dec, 9900 Jan–Jun): 6 * 8757 + 6 * 9900 = 111942
        // Festival: 74800, Recreation: 37400, Boishakh: 7480, Medical: 18000
        // AF = 111942 + 18000 + 74800 + 37400 + 7480 = 249622
        // AG = 356400 + 24000 (SB) + 249622 = 630022
        $line20026 = BudgetEmployeeLine::query()->where('user_id', 1)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line20026->is_overridden);
        $this->assertEqualsWithDelta(356400.00, $line20026->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(111942.00, $line20026->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(74800.00, $line20026->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(37400.00, $line20026->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(7480.00, $line20026->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(249622.00, $line20026->total_allowances, 0.001);
        $this->assertEqualsWithDelta(630022.00, $line20026->grand_total, 0.001);
        $this->assertSame('bulk_grade_10_to_9_jan_2027', $line20026->override_audit_json[0]['rule']);

        // 2. Grade 10 (20033, existing HRA 9200 > 8757, recreation = 0):
        // Floor prevents Jul–Dec drop from 9200 to 8757 -> 6 * 9200 + 6 * 9900 = 114600
        // Recreation remains 0
        $line20033 = BudgetEmployeeLine::query()->where('user_id', 2)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line20033->is_overridden);
        $this->assertEqualsWithDelta(114600.00, $line20033->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line20033->recreation_allowance, 0.001);
        $this->assertNotEmpty($line20033->override_audit_json[0]['hra_floor_events']);

        // 3. Grade 11 (30002, existing HRA 6750, recreation > 0):
        // Default G11 preserves Jul–Dec 6750, Jan–Jun 8000 -> 6 * 6750 + 6 * 8000 = 88500
        // Basic: 6 * 15000 + 6 * 32000 = 282000; Festival: 64000; Recr: 32000; Boishakh: 6400
        $line30002 = BudgetEmployeeLine::query()->where('user_id', 3)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(282000.00, $line30002->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(88500.00, $line30002->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(64000.00, $line30002->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(32000.00, $line30002->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(6400.00, $line30002->bangla_new_year_allowance, 0.001);
        $this->assertSame('bulk_grade_11_to_10_jan_2027', $line30002->override_audit_json[0]['rule']);

        // 4. Grade 13 (30005, existing HRA 6000, recreation > 0):
        // Basic: 6 * 13000 + 6 * 24875 = 78000 + 149250 = 227250
        // HRA (preserve Jul–Dec 6000, Jan–Jun 6370): 6 * 6000 + 6 * 6370 = 36000 + 38220 = 74220
        // Festival: 49750; Recreation: 24875; Boishakh: 4975; Medical: 18000
        // AF = 74220 + 18000 + 49750 + 24875 + 4975 = 171820
        // AG = 227250 + 18000 + 171820 = 417070
        $line30005 = BudgetEmployeeLine::query()->where('user_id', 8)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line30005->is_overridden);
        $this->assertEqualsWithDelta(227250.00, $line30005->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(74220.00, $line30005->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(49750.00, $line30005->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(24875.00, $line30005->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4975.00, $line30005->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(171820.00, $line30005->total_allowances, 0.001);
        $this->assertEqualsWithDelta(417070.00, $line30005->grand_total, 0.001);
        $this->assertSame('bulk_grade_13_to_11_jan_2027', $line30005->override_audit_json[0]['rule']);

        // 5. Grade 13 (30121, existing HRA 7000 > 6370, recreation = 0):
        // Floor keeps Jan–Jun HRA at 7000 (prevents drop to 6370) -> 6 * 7000 + 6 * 7000 = 84000
        $line30121 = BudgetEmployeeLine::query()->where('user_id', 9)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(84000.00, $line30121->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line30121->recreation_allowance, 0.001);
        $this->assertNotEmpty($line30121->override_audit_json[0]['hra_floor_events']);

        // 6. Grade 16 (30007, existing HRA 5500, recreation > 0):
        // Basic: 6 * 11000 + 6 * 24000 = 66000 + 144000 = 210000
        // HRA (preserve Jul–Dec 5500, Jan–Jun 6500): 6 * 5500 + 6 * 6500 = 72000
        // Festival: 48000; Recreation: 24000; Boishakh: 4800; Medical: 18000
        // AF = 72000 + 18000 + 48000 + 24000 + 4800 = 166800
        // AG = 210000 + 18000 + 166800 = 394800
        $line30007 = BudgetEmployeeLine::query()->where('user_id', 10)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line30007->is_overridden);
        $this->assertEqualsWithDelta(210000.00, $line30007->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(72000.00, $line30007->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(48000.00, $line30007->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(24000.00, $line30007->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4800.00, $line30007->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(166800.00, $line30007->total_allowances, 0.001);
        $this->assertEqualsWithDelta(394800.00, $line30007->grand_total, 0.001);
        $this->assertSame('bulk_grade_16_to_14_jan_2027', $line30007->override_audit_json[0]['rule']);

        // 7. Grade 16 (30018, existing HRA 6800 > 6500, recreation = 0):
        // Floor keeps Jan–Jun HRA at 6800 (prevents drop to 6500) -> 6 * 6800 + 6 * 6800 = 81600
        $line30018 = BudgetEmployeeLine::query()->where('user_id', 11)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(81600.00, $line30018->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line30018->recreation_allowance, 0.001);
        $this->assertNotEmpty($line30018->override_audit_json[0]['hra_floor_events']);

        // 8. Grade 20 (40001, existing HRA 5000 < 6000, recreation > 0):
        // Basic: 6 * 10000 + 6 * 23350 = 60000 + 140100 = 200100
        // HRA (preserve Jul–Dec 5000, Jan–Jun 6000): 6 * 5000 + 6 * 6000 = 66000
        // Festival: 2 * 23350 = 46700; Recreation: 1 * 23350 = 23350; Boishakh: 23350 * 0.20 = 4670; Medical: 18000
        // AF = 66000 + 18000 + 46700 + 23350 + 4670 = 158720
        // AG = 200100 + 18000 + 158720 = 376820
        $line40001 = BudgetEmployeeLine::query()->where('user_id', 12)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40001->is_overridden);
        $this->assertEqualsWithDelta(200100.00, $line40001->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(66000.00, $line40001->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(46700.00, $line40001->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(23350.00, $line40001->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4670.00, $line40001->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(158720.00, $line40001->total_allowances, 0.001);
        $this->assertEqualsWithDelta(376820.00, $line40001->grand_total, 0.001);
        $this->assertSame('bulk_grade_20_to_18_jan_2027', $line40001->override_audit_json[0]['rule']);

        // 9. Grade 20 (40024, existing HRA 6654 > 6000, recreation = 0):
        // Basic: 6 * 11000 + 6 * 23350 = 66000 + 140100 = 206100
        // Floor keeps Jan–Jun HRA at 6654 (prevents drop to 6000) -> 6 * 6654 + 6 * 6654 = 79848
        // Festival: 46700; Recreation: 0 (preserved); Boishakh: 4670; Medical: 18000
        // AF = 79848 + 18000 + 46700 + 0 + 4670 = 149218
        // AG = 206100 + 18000 + 149218 = 373318
        $line40024 = BudgetEmployeeLine::query()->where('user_id', 13)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40024->is_overridden);
        $this->assertEqualsWithDelta(206100.00, $line40024->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(79848.00, $line40024->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(46700.00, $line40024->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(0.00, $line40024->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4670.00, $line40024->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(149218.00, $line40024->total_allowances, 0.001);
        $this->assertEqualsWithDelta(373318.00, $line40024->grand_total, 0.001);
        $this->assertSame('bulk_grade_20_to_18_jan_2027', $line40024->override_audit_json[0]['rule']);
        $this->assertNotEmpty($line40024->override_audit_json[0]['hra_floor_events']);

        // 10. Excluded, skipped-overridden, unrelated Grade 6, and other FY untouched
        $this->assertFalse(BudgetEmployeeLine::query()->where('user_id', 4)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail()->is_overridden);
        $this->assertFalse(BudgetEmployeeLine::query()->where('user_id', 5)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail()->is_overridden);
        $this->assertEqualsWithDelta(300000.00, BudgetEmployeeLine::query()->where('user_id', 6)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail()->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta($lineGrade6Before->grand_total, BudgetEmployeeLine::query()->where('user_id', 7)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail()->grand_total, 0.001);
        $this->assertEqualsWithDelta($lineOtherFyBefore->grand_total, BudgetEmployeeLine::query()->where('user_id', 1)->where('budget_fiscal_year_id', $this->fy2728->id)->firstOrFail()->grand_total, 0.001);

        // 11. Rollback restores exact pre-change totals across all configured grades
        $rbCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--rollback' => $snapshotPath,
        ]);
        $this->assertSame(0, $rbCode);

        $this->assertEqualsWithDelta($initialTotalAll, round((float) BudgetEmployeeLine::query()->sum('grand_total'), 2), 0.001);
        $this->assertEqualsWithDelta($initialFy2627Total, round((float) BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $this->fy2627->id)->sum('grand_total'), 2), 0.001);

        $line20026Restored = BudgetEmployeeLine::query()->where('user_id', 1)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertFalse($line20026Restored->is_overridden);
        $this->assertEqualsWithDelta($line20026Before->grand_total, $line20026Restored->grand_total, 0.001);
        $this->assertNull($line20026Restored->override_audit_json);

        $line40001Restored = BudgetEmployeeLine::query()->where('user_id', 12)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertFalse($line40001Restored->is_overridden);
        $this->assertEqualsWithDelta($line40001Before->grand_total, $line40001Restored->grand_total, 0.001);
        $this->assertNull($line40001Restored->override_audit_json);

        $line40024Restored = BudgetEmployeeLine::query()->where('user_id', 13)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertFalse($line40024Restored->is_overridden);
        $this->assertEqualsWithDelta($line40024Before->grand_total, $line40024Restored->grand_total, 0.001);
        $this->assertNull($line40024Restored->override_audit_json);
    }

    public function test_allow_decrease_and_include_overridden_and_preserve_mode(): void
    {
        $exitCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--fiscal-year' => '2026-27',
            '--exclude' => '20070,30036',
            '--allow-decrease' => true,
            '--include-overridden' => true,
            '--apply' => true,
        ]);

        $this->assertSame(0, $exitCode);

        // With --allow-decrease, Grade 10 (20033, existing 9200) drops Jul–Dec to 8757 -> 6*8757 + 6*9900 = 111942
        $line20033 = BudgetEmployeeLine::query()->where('user_id', 2)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(111942.00, $line20033->house_rent_allowance, 0.001);

        // Grade 13 (30121, existing 7000) drops Jan–Jun to 6370 -> 6*7000 + 6*6370 = 80220
        $line30121 = BudgetEmployeeLine::query()->where('user_id', 9)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(80220.00, $line30121->house_rent_allowance, 0.001);

        // Grade 16 (30018, existing 6800) drops Jan–Jun to 6500 -> 6*6800 + 6*6500 = 79800
        $line30018 = BudgetEmployeeLine::query()->where('user_id', 11)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(79800.00, $line30018->house_rent_allowance, 0.001);

        // Grade 20 (40024, existing 6654) drops Jan–Jun to 6000 -> 6*6654 + 6*6000 = 75924
        $line40024 = BudgetEmployeeLine::query()->where('user_id', 13)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(75924.00, $line40024->house_rent_allowance, 0.001);

        // Already-overridden Grade 10 (20099) IS updated and preserves previous audit entry
        $line20099 = BudgetEmployeeLine::query()->where('user_id', 6)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertCount(2, $line20099->override_audit_json);
        $this->assertSame('manual_sheet_edit', $line20099->override_audit_json[0]['source']);
        $this->assertSame('bulk_grade_10_to_9_jan_2027', $line20099->override_audit_json[1]['rule']);

        // Unrelated Grade 6 overridden row still untouched
        $lineGrade6 = BudgetEmployeeLine::query()->where('user_id', 7)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertEqualsWithDelta(500000.00, $lineGrade6->annual_basic_total, 0.001);
    }

    public function test_grades_filter_updates_only_grades_18_and_19_and_rolls_back_cleanly(): void
    {
        $initialTotalAll = round((float) BudgetEmployeeLine::query()->sum('grand_total'), 2);
        $initialFy2627Total = round((float) BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $this->fy2627->id)->sum('grand_total'), 2);

        $line40002Before = BudgetEmployeeLine::query()->where('user_id', 14)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $line40003Before = BudgetEmployeeLine::query()->where('user_id', 15)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $line40004Before = BudgetEmployeeLine::query()->where('user_id', 16)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $line40005Before = BudgetEmployeeLine::query()->where('user_id', 17)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();

        $exitCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--fiscal-year' => '2026-27',
            '--grades' => '18,19',
            '--apply' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('Grade 18 (→ 16)', $output);
        $this->assertStringContainsString('Grade 19 (→ 17)', $output);
        $this->assertStringNotContainsString('Grade 10 (→ 9)', $output);
        $this->assertStringNotContainsString('Grade 20 (→ 18)', $output);
        $this->assertMatchesRegularExpression('/Pre-change snapshot saved to:\s*(.+\.json)/', $output);
        preg_match('/Pre-change snapshot saved to:\s*(.+\.json)/', $output, $m);
        $snapshotPath = trim($m[1]);
        $this->assertFileExists($snapshotPath);

        $snapshot = json_decode((string) File::get($snapshotPath), true);
        $this->assertSame([18, 19], $snapshot['options']['grades']);
        $this->assertCount(4, $snapshot['rows']);

        // Grade 18 (40002, existing HRA 5500 < 6242, recreation > 0):
        // Basic: 6*12000 + 6*24475 = 218850; HRA: 6*5500 + 6*6242 = 70452
        // Festival: 48950; Recr: 24475; Boishakh: 4895; Medical: 18000; AF: 166772; AG: 403622
        $line40002 = BudgetEmployeeLine::query()->where('user_id', 14)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40002->is_overridden);
        $this->assertEqualsWithDelta(218850.00, $line40002->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(70452.00, $line40002->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(48950.00, $line40002->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(24475.00, $line40002->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4895.00, $line40002->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(166772.00, $line40002->total_allowances, 0.001);
        $this->assertEqualsWithDelta(403622.00, $line40002->grand_total, 0.001);
        $this->assertSame('bulk_grade_18_to_16_jan_2027', $line40002->override_audit_json[0]['rule']);

        // Grade 18 (40003, existing HRA 6500 > 6242 -> floor, recreation = 0):
        // Basic: 6*12500 + 6*24475 = 221850; HRA: 6*6500 + 6*6500 = 78000
        // Festival: 48950; Recr: 0; Boishakh: 4895; Medical: 18000; AF: 149845; AG: 389695
        $line40003 = BudgetEmployeeLine::query()->where('user_id', 15)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40003->is_overridden);
        $this->assertEqualsWithDelta(221850.00, $line40003->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(78000.00, $line40003->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line40003->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(389695.00, $line40003->grand_total, 0.001);
        $this->assertNotEmpty($line40003->override_audit_json[0]['hra_floor_events']);

        // Grade 19 (40004, existing HRA 5200 < 6045, recreation > 0):
        // Basic: 6*11500 + 6*24450 = 215700; HRA: 6*5200 + 6*6045 = 67470
        // Festival: 48900; Recr: 24450; Boishakh: 4890; Medical: 18000; AF: 163710; AG: 397410
        $line40004 = BudgetEmployeeLine::query()->where('user_id', 16)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40004->is_overridden);
        $this->assertEqualsWithDelta(215700.00, $line40004->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(67470.00, $line40004->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(48900.00, $line40004->festival_bonus, 0.001);
        $this->assertEqualsWithDelta(24450.00, $line40004->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(4890.00, $line40004->bangla_new_year_allowance, 0.001);
        $this->assertEqualsWithDelta(163710.00, $line40004->total_allowances, 0.001);
        $this->assertEqualsWithDelta(397410.00, $line40004->grand_total, 0.001);
        $this->assertSame('bulk_grade_19_to_17_jan_2027', $line40004->override_audit_json[0]['rule']);

        // Grade 19 (40005, existing HRA 6300 > 6045 -> floor, recreation = 0):
        // Basic: 6*11800 + 6*24450 = 217500; HRA: 6*6300 + 6*6300 = 75600
        // Festival: 48900; Recr: 0; Boishakh: 4890; Medical: 18000; AF: 147390; AG: 382890
        $line40005 = BudgetEmployeeLine::query()->where('user_id', 17)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
        $this->assertTrue($line40005->is_overridden);
        $this->assertEqualsWithDelta(217500.00, $line40005->annual_basic_total, 0.001);
        $this->assertEqualsWithDelta(75600.00, $line40005->house_rent_allowance, 0.001);
        $this->assertEqualsWithDelta(0.00, $line40005->recreation_allowance, 0.001);
        $this->assertEqualsWithDelta(382890.00, $line40005->grand_total, 0.001);
        $this->assertNotEmpty($line40005->override_audit_json[0]['hra_floor_events']);

        // Non-selected grades (10, 11, 13, 16, 20) remain completely untouched
        foreach ([1, 2, 3, 8, 9, 10, 11, 12, 13] as $untouchedUserId) {
            $untouched = BudgetEmployeeLine::query()->where('user_id', $untouchedUserId)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
            $this->assertFalse($untouched->is_overridden, "User {$untouchedUserId} should not be touched by --grades=18,19");
        }

        // Exact rollback restores totals and clears overrides on all 4 rows
        $rbCode = Artisan::call('budget:bulk-grade-upgrade', [
            '--rollback' => $snapshotPath,
        ]);
        $this->assertSame(0, $rbCode);

        $this->assertEqualsWithDelta($initialTotalAll, round((float) BudgetEmployeeLine::query()->sum('grand_total'), 2), 0.001);
        $this->assertEqualsWithDelta($initialFy2627Total, round((float) BudgetEmployeeLine::query()->where('budget_fiscal_year_id', $this->fy2627->id)->sum('grand_total'), 2), 0.001);

        foreach ([
            14 => $line40002Before,
            15 => $line40003Before,
            16 => $line40004Before,
            17 => $line40005Before,
        ] as $userId => $before) {
            $restored = BudgetEmployeeLine::query()->where('user_id', $userId)->where('budget_fiscal_year_id', $this->fy2627->id)->firstOrFail();
            $this->assertFalse($restored->is_overridden);
            $this->assertEqualsWithDelta($before->grand_total, $restored->grand_total, 0.001);
            $this->assertNull($restored->override_audit_json);
        }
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
        Schema::create('payroll_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('grade_id');
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->boolean('isActive')->default(true);
            $t->timestamps();
        });
        Schema::create('employee_infos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('payroll_group_id')->nullable();
            $t->string('employeeCode');
            $t->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        DB::table('pay_scales')->insert(['id' => 1, 'scale_name' => 'Govt. Pay Scale']);
        DB::table('grades')->insert([
            ['id' => 1, 'pay_scale_id' => 1, 'grade_name' => 'Grade 6'],
            ['id' => 2, 'pay_scale_id' => 1, 'grade_name' => 'Grade 10'],
            ['id' => 3, 'pay_scale_id' => 1, 'grade_name' => 'Grade 11'],
            ['id' => 4, 'pay_scale_id' => 1, 'grade_name' => 'Grade 13'],
            ['id' => 5, 'pay_scale_id' => 1, 'grade_name' => 'Grade 16'],
            ['id' => 6, 'pay_scale_id' => 1, 'grade_name' => 'Grade 20'],
            ['id' => 7, 'pay_scale_id' => 1, 'grade_name' => 'Grade 18'],
            ['id' => 8, 'pay_scale_id' => 1, 'grade_name' => 'Grade 19'],
        ]);
        DB::table('payroll_groups')->insert([
            ['id' => 1, 'grade_id' => 1], // Grade 6
            ['id' => 2, 'grade_id' => 2], // Grade 10
            ['id' => 3, 'grade_id' => 3], // Grade 11
            ['id' => 4, 'grade_id' => 4], // Grade 13
            ['id' => 5, 'grade_id' => 5], // Grade 16
            ['id' => 6, 'grade_id' => 6], // Grade 20
            ['id' => 7, 'grade_id' => 7], // Grade 18
            ['id' => 8, 'grade_id' => 8], // Grade 19
        ]);

        $users = [
            ['id' => 1,  'name' => 'Officer 20026', 'code' => '20026', 'pg' => 2], // G10 (HRA 8000 < 8757)
            ['id' => 2,  'name' => 'Officer 20033', 'code' => '20033', 'pg' => 2], // G10 (HRA 9200 > 8757, floor)
            ['id' => 3,  'name' => 'Staff 30002',   'code' => '30002', 'pg' => 3], // G11 (HRA 6750)
            ['id' => 4,  'name' => 'Officer 20070', 'code' => '20070', 'pg' => 2], // G10 (excluded)
            ['id' => 5,  'name' => 'Staff 30036',   'code' => '30036', 'pg' => 3], // G11 (excluded)
            ['id' => 6,  'name' => 'Officer 20099', 'code' => '20099', 'pg' => 2], // G10 (already overridden)
            ['id' => 7,  'name' => 'Teacher 10001', 'code' => '10001', 'pg' => 1], // G6 (unrelated overridden)
            ['id' => 8,  'name' => 'Staff 30005',   'code' => '30005', 'pg' => 4], // G13 (HRA 6000)
            ['id' => 9,  'name' => 'Staff 30121',   'code' => '30121', 'pg' => 4], // G13 (HRA 7000 > 6370, floor)
            ['id' => 10, 'name' => 'Staff 30007',   'code' => '30007', 'pg' => 5], // G16 (HRA 5500)
            ['id' => 11, 'name' => 'Staff 30018',   'code' => '30018', 'pg' => 5], // G16 (HRA 6800 > 6500, floor)
            ['id' => 12, 'name' => 'Staff 40001',   'code' => '40001', 'pg' => 6], // G20 (HRA 5000 < 6000)
            ['id' => 13, 'name' => 'Staff 40024',   'code' => '40024', 'pg' => 6], // G20 (HRA 6654 > 6000, floor)
            ['id' => 14, 'name' => 'Staff 40002',   'code' => '40002', 'pg' => 7], // G18 (HRA 5500 < 6242)
            ['id' => 15, 'name' => 'Staff 40003',   'code' => '40003', 'pg' => 7], // G18 (HRA 6500 > 6242, floor, recr=0)
            ['id' => 16, 'name' => 'Staff 40004',   'code' => '40004', 'pg' => 8], // G19 (HRA 5200 < 6045)
            ['id' => 17, 'name' => 'Staff 40005',   'code' => '40005', 'pg' => 8], // G19 (HRA 6300 > 6045, floor, recr=0)
        ];

        foreach ($users as $u) {
            DB::table('users')->insert(['id' => $u['id'], 'name' => $u['name'], 'isActive' => 1]);
            DB::table('employee_infos')->insert([
                'user_id' => $u['id'],
                'payroll_group_id' => $u['pg'],
                'employeeCode' => $u['code'],
            ]);
        }

        // User 1 (20026, Grade 10, HRA 8000/mo < 8757, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 1,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 22000,
            'annual_basic_total' => 264000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 22000]],
            'special_benefit_months' => 12,
            'special_benefit_rate' => 2000,
            'special_benefit_total' => 24000,
            'house_rent_allowance' => 96000, // 8000/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 44000,
            'recreation_allowance' => 22000,
            'bangla_new_year_allowance' => 4400,
            'total_allowances' => 184400,
            'grand_total' => 472400,
            'is_overridden' => false,
        ]);

        // User 2 (20033, Grade 10, HRA 9200/mo > 8757 -> floor protects Jul–Dec, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 2,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 21000,
            'annual_basic_total' => 252000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 21000]],
            'special_benefit_months' => 12,
            'special_benefit_rate' => 2000,
            'special_benefit_total' => 24000,
            'house_rent_allowance' => 110400, // 9200/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 42000,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 4200,
            'total_allowances' => 174600,
            'grand_total' => 450600,
            'is_overridden' => false,
        ]);

        // User 3 (30002, Grade 11, HRA 6750/mo, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 3,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 15000,
            'annual_basic_total' => 180000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 15000]],
            'special_benefit_months' => 12,
            'special_benefit_rate' => 1500,
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 81000, // 6750/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 30000,
            'recreation_allowance' => 15000,
            'bangla_new_year_allowance' => 3000,
            'total_allowances' => 147000,
            'grand_total' => 345000,
            'is_overridden' => false,
        ]);

        // User 4 (20070, Grade 10 — excluded)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 4,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 22000,
            'annual_basic_total' => 264000,
            'special_benefit_total' => 24000,
            'house_rent_allowance' => 108000,
            'total_allowances' => 108000,
            'grand_total' => 396000,
            'is_overridden' => false,
        ]);

        // User 5 (30036, Grade 11 — excluded)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 5,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 15000,
            'annual_basic_total' => 180000,
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 81000,
            'total_allowances' => 81000,
            'grand_total' => 279000,
            'is_overridden' => false,
        ]);

        // User 6 (20099, Grade 10 — already overridden)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 6,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 25000,
            'annual_basic_total' => 300000,
            'basic_slices_json' => [['label' => 'Manual', 'months' => 12, 'rate' => 25000]],
            'special_benefit_total' => 24000,
            'house_rent_allowance' => 114000,
            'total_allowances' => 114000,
            'grand_total' => 438000,
            'is_overridden' => true,
            'override_note' => 'Prior manual override',
            'override_audit_json' => ['source' => 'manual_sheet_edit', 'previous_grand_total' => 400000],
        ]);

        // User 7 (10001, Grade 6 — unrelated overridden row)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 7,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 41666.67,
            'annual_basic_total' => 500000,
            'special_benefit_total' => 50000,
            'house_rent_allowance' => 225000,
            'total_allowances' => 225000,
            'grand_total' => 775000,
            'is_overridden' => true,
            'override_note' => 'Professor manual override',
        ]);

        // User 8 (30005, Grade 13, HRA 6000/mo < 6370, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 8,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 13000,
            'annual_basic_total' => 156000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 13000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 72000, // 6000/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 26000,
            'recreation_allowance' => 13000,
            'bangla_new_year_allowance' => 2600,
            'total_allowances' => 131600,
            'grand_total' => 305600,
            'is_overridden' => false,
        ]);

        // User 9 (30121, Grade 13, HRA 7000/mo > 6370 -> floor protects Jan–Jun, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 9,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 14000,
            'annual_basic_total' => 168000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 14000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 84000, // 7000/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 28000,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 2800,
            'total_allowances' => 132800,
            'grand_total' => 318800,
            'is_overridden' => false,
        ]);

        // User 10 (30007, Grade 16, HRA 5500/mo < 6500, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 10,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 11000,
            'annual_basic_total' => 132000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 11000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 66000, // 5500/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 22000,
            'recreation_allowance' => 11000,
            'bangla_new_year_allowance' => 2200,
            'total_allowances' => 119200,
            'grand_total' => 269200,
            'is_overridden' => false,
        ]);

        // User 11 (30018, Grade 16, HRA 6800/mo > 6500 -> floor protects Jan–Jun, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 11,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 12000,
            'annual_basic_total' => 144000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 12000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 81600, // 6800/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 24000,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 2400,
            'total_allowances' => 126000,
            'grand_total' => 288000,
            'is_overridden' => false,
        ]);

        // User 12 (40001, Grade 20, HRA 5000/mo < 6000, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 12,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 10000,
            'annual_basic_total' => 120000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 10000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 60000, // 5000/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 20000,
            'recreation_allowance' => 10000,
            'bangla_new_year_allowance' => 2000,
            'total_allowances' => 110000,
            'grand_total' => 248000,
            'is_overridden' => false,
        ]);

        // User 13 (40024, Grade 20, HRA 6654/mo > 6000 -> floor protects Jan–Jun, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 13,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 11000,
            'annual_basic_total' => 132000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 11000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 79848, // 6654/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 22000,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 2200,
            'total_allowances' => 122048,
            'grand_total' => 272048,
            'is_overridden' => false,
        ]);

        // User 14 (40002, Grade 18, HRA 5500/mo < 6242, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 14,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 12000,
            'annual_basic_total' => 144000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 12000]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 66000, // 5500/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 24000,
            'recreation_allowance' => 12000,
            'bangla_new_year_allowance' => 2400,
            'total_allowances' => 122400,
            'grand_total' => 284400,
            'is_overridden' => false,
        ]);

        // User 15 (40003, Grade 18, HRA 6500/mo > 6242 -> floor, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 15,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 12500,
            'annual_basic_total' => 150000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 12500]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 78000, // 6500/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 25000,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 2500,
            'total_allowances' => 123500,
            'grand_total' => 291500,
            'is_overridden' => false,
        ]);

        // User 16 (40004, Grade 19, HRA 5200/mo < 6045, recreation > 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 16,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 11500,
            'annual_basic_total' => 138000,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 11500]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 62400, // 5200/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 23000,
            'recreation_allowance' => 11500,
            'bangla_new_year_allowance' => 2300,
            'total_allowances' => 117200,
            'grand_total' => 273200,
            'is_overridden' => false,
        ]);

        // User 17 (40005, Grade 19, HRA 6300/mo > 6045 -> floor, recreation = 0)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2627->id,
            'user_id' => 17,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 11800,
            'annual_basic_total' => 141600,
            'basic_slices_json' => [['label' => 'Jul–Jun', 'months' => 12, 'rate' => 11800]],
            'special_benefit_total' => 18000,
            'house_rent_allowance' => 75600, // 6300/mo
            'medical_allowance' => 18000,
            'festival_bonus' => 23600,
            'recreation_allowance' => 0,
            'bangla_new_year_allowance' => 2360,
            'total_allowances' => 119560,
            'grand_total' => 279160,
            'is_overridden' => false,
        ]);

        // User 1 in FY 2027-28 (different fiscal year — untouched)
        BudgetEmployeeLine::create([
            'budget_fiscal_year_id' => $this->fy2728->id,
            'user_id' => 1,
            'basic_slice_1_months' => 12,
            'basic_slice_1_rate' => 23100,
            'annual_basic_total' => 277200,
            'special_benefit_total' => 24000,
            'house_rent_allowance' => 110000,
            'total_allowances' => 110000,
            'grand_total' => 411200,
            'is_overridden' => false,
        ]);
    }
}
