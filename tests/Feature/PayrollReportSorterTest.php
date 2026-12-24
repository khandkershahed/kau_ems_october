<?php

namespace Tests\Feature;

use App\Support\PayrollReportSorter;
use Tests\TestCase;

final class PayrollReportSorterTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private function sampleRows(): array
    {
        return [
            ['sl' => 1, 'user_id' => 101, 'employee_code' => '30010', 'name' => 'Support A', 'designation' => 'P. A. To Vc', 'grade' => 'Grade 10'],
            ['sl' => 2, 'user_id' => 102, 'employee_code' => '30005', 'name' => 'Support B', 'designation' => 'PS TO VC', 'grade' => 'Grade 9'],
            ['sl' => 3, 'user_id' => 103, 'employee_code' => '10050', 'name' => 'Professor X', 'designation' => 'Professor', 'grade' => 'Grade 3'],
            ['sl' => 4, 'user_id' => 104, 'employee_code' => '10002', 'name' => 'Treasurer User', 'designation' => 'Treasurer', 'grade' => 'Grade 1'],
            ['sl' => 5, 'user_id' => 105, 'employee_code' => '20001', 'name' => 'No Grade', 'designation' => 'Officer', 'grade' => 'N/A'],
            ['sl' => 6, 'user_id' => 106, 'employee_code' => '10010', 'name' => 'Acting VC', 'designation' => 'Acting Vice Chancellor', 'grade' => 'Grade 3'],
            ['sl' => 7, 'user_id' => 107, 'employee_code' => '10099', 'name' => 'VC User', 'designation' => 'Vice Chancellor', 'grade' => 'Grade 2'],
            ['sl' => 8, 'user_id' => 108, 'employee_code' => '10009', 'name' => 'Assistant VC', 'designation' => 'Assistant Vice Chancellor', 'grade' => 'Grade 5'],
            ['sl' => 9, 'user_id' => 109, 'employee_code' => '10008', 'name' => 'Deputy VC', 'designation' => 'Deputy Vice Chancellor', 'grade' => 'Grade 4'],
            ['sl' => 10, 'user_id' => 110, 'employee_code' => '10003', 'name' => 'Dean User', 'designation' => 'Dean', 'grade' => 'Grade 1'],
            ['sl' => 11, 'user_id' => 111, 'employee_code' => '10012', 'name' => 'PA to VC 2', 'designation' => 'PA to VC', 'grade' => 'Grade 10'],
        ];
    }

    public function test_vice_chancellor_grade_2_sorts_before_treasurer_grade_1_and_others(): void
    {
        $sorted = PayrollReportSorter::sortArray($this->sampleRows());

        $this->assertSame('Vice Chancellor', $sorted[0]['designation']);
        $this->assertSame(1, $sorted[0]['sl']);
        $this->assertSame('Treasurer', $sorted[1]['designation']);
        $this->assertSame(2, $sorted[1]['sl']);
        $this->assertSame('Dean', $sorted[2]['designation']);
        $this->assertSame(3, $sorted[2]['sl']);

        $expectedSl = range(1, count($sorted));
        $this->assertSame($expectedSl, array_column($sorted, 'sl'));
    }

    public function test_support_and_modified_vc_roles_stay_in_normal_grade_positions(): void
    {
        $sorted = PayrollReportSorter::sortArray($this->sampleRows());
        $designations = array_column($sorted, 'designation');

        $this->assertSame(
            [
                'Vice Chancellor',           // Priority 0 (Grade 2)
                'Treasurer',                 // Priority 1 (Grade 1)
                'Dean',                      // Priority 2 (Grade 1)
                'Acting Vice Chancellor',    // Priority 2 (Grade 3, 10010)
                'Professor',                 // Priority 2 (Grade 3, 10050)
                'Deputy Vice Chancellor',    // Priority 2 (Grade 4)
                'Assistant Vice Chancellor', // Priority 2 (Grade 5)
                'PS TO VC',                  // Priority 2 (Grade 9)
                'PA to VC',                  // Priority 2 (Grade 10, 10012)
                'P. A. To Vc',               // Priority 2 (Grade 10, 30010)
                'Officer',                   // Priority 2 (Missing grade -> 999)
            ],
            $designations
        );
    }

    public function test_horizontal_bill_and_bank_advice_share_exact_same_order(): void
    {
        $rows = $this->sampleRows();

        $horizontalOrder = array_column(PayrollReportSorter::sortArray($rows), 'user_id');
        $bankAdviceOrder = PayrollReportSorter::sort(collect($rows))->pluck('user_id')->all();

        $this->assertSame($horizontalOrder, $bankAdviceOrder);
    }

    public function test_strict_protocol_priority_and_grade_extraction(): void
    {
        $this->assertSame(0, PayrollReportSorter::protocolPriority('Vice Chancellor'));
        $this->assertSame(0, PayrollReportSorter::protocolPriority('Vice-Chancellor'));
        $this->assertSame(0, PayrollReportSorter::protocolPriority('  vice   chancellor '));
        $this->assertSame(0, PayrollReportSorter::protocolPriority('V.C.'));
        $this->assertSame(0, PayrollReportSorter::protocolPriority('VC'));

        $this->assertSame(2, PayrollReportSorter::protocolPriority('P. A. To Vc'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('PA to VC'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('PS TO VC'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Private Secretary to Vice Chancellor'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Acting Vice Chancellor'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Assistant Vice Chancellor'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Deputy Vice Chancellor'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Pro-Vice Chancellor'));

        $this->assertSame(1, PayrollReportSorter::protocolPriority('Treasurer'));
        $this->assertSame(1, PayrollReportSorter::protocolPriority('  treasurer '));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('Assistant Treasurer'));
        $this->assertSame(2, PayrollReportSorter::protocolPriority('P. A. To Treasurer'));

        $this->assertSame(1, PayrollReportSorter::extractGradeNumber('Grade 1'));
        $this->assertSame(2, PayrollReportSorter::extractGradeNumber('Grade-02'));
        $this->assertSame(10, PayrollReportSorter::extractGradeNumber('Grade 10'));
        $this->assertSame(999, PayrollReportSorter::extractGradeNumber('N/A'));
        $this->assertSame(999, PayrollReportSorter::extractGradeNumber(null));
        $this->assertSame(999, PayrollReportSorter::extractGradeNumber(''));
    }

    public function test_report_controllers_reuse_shared_payroll_report_sorter(): void
    {
        $controllers = [
            app_path('Http/Controllers/SalaryOfficialReportController.php'),
            app_path('Http/Controllers/SalaryProvisionalHorizontalBatchController.php'),
            app_path('Http/Controllers/SalaryReportController.php'),
        ];

        foreach ($controllers as $controller) {
            $source = file_get_contents($controller);
            $this->assertNotFalse($source, "Unable to read {$controller}");
            $this->assertStringContainsString('PayrollReportSorter::', $source, "{$controller} must reuse PayrollReportSorter.");
        }
    }
}
