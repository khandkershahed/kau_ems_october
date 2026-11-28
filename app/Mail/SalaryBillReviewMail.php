<?php

namespace App\Mail;

use App\Models\SalaryGenerate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SalaryBillReviewMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable, SerializesModels;

    private ?int $deliveryLogId = null;

    private bool $queuedForDelivery = false;

    public const DEFAULT_INTRO_TEMPLATE = "Dear {employee_name},\n\nPlease find below your salary bill for the month of {month_year}. If you have any queries or discrepancies regarding this bill, please contact the Finance & Accounts Office within 3 (three) working days.\n\nRegards,\nFinance & Accounts Office\nKhulna Agricultural University";

    public function __construct(
        public ?SalaryGenerate $salaryGenerate,
        private ?array $workspaceBill = null,
        public ?string $customSubject = null,
        public ?string $customBody = null,
    ) {
    }

    public function reuseDeliveryLog(int $id): void
    {
        $this->deliveryLogId = $id;
    }

    public function queue(QueueFactory $queue)
    {
        if (isset($this->delay)) {
            return $this->later($this->delay, $queue);
        }

        try {
            return parent::queue($queue);
        } catch (Throwable $e) {
            $this->failed($e);
            throw $e;
        }
    }

    public function later($delay, QueueFactory $queue)
    {
        try {
            return parent::later($delay, $queue);
        } catch (Throwable $e) {
            $this->failed($e);
            throw $e;
        }
    }

    protected function newQueuedJob()
    {
        $this->queuedForDelivery = true;
        $this->recordDelivery();

        return parent::newQueuedJob();
    }

    public function send($mailer)
    {
        try {
            $this->recordDelivery();
            $sent = parent::send($mailer);
            if ($sent === null && $this->deliveryLogId !== null) {
                throw new RuntimeException('The mailer did not send the salary bill email.');
            }

            return $sent;
        } catch (Throwable $e) {
            if (! $this->queuedForDelivery) {
                $this->failed($e);
            }
            throw $e;
        }
    }

    public function buildViewData()
    {
        return parent::buildViewData() + ['salaryBillDeliveryLogId' => $this->deliveryLogId];
    }

    // SendQueuedMailable calls this when the worker permanently fails the job.
    public function failed(Throwable $e): void
    {
        if ($this->deliveryLogId !== null) {
            DB::table('salary_bill_email_logs')->where('id', $this->deliveryLogId)->where('status', 'queued')->update([
                'status' => 'failed',
                'failed_at' => now(),
                'error_message' => Str::limit($e->getMessage(), 500),
                'updated_at' => now(),
            ]);
        }
    }

    private function recordDelivery(): void
    {
        $recipient = $this->to[0]['address'] ?? null;
        $userId = $this->workspaceBill['user_id'] ?? $this->salaryGenerate?->user_id;
        if ($this->deliveryLogId !== null || $recipient === null || $userId === null) {
            return;
        }

        $bill = $this->normalizedBillData();
        $subjectTemplate = $this->resolvedSubjectTemplate();
        $bodyTemplate = $this->customBody ?? ($this->workspaceBill['custom_body'] ?? null);
        $now = now();

        $this->deliveryLogId = DB::table('salary_bill_email_logs')->insertGetId([
            'user_id' => $userId,
            'employee_code' => in_array($bill['employee_code'], ['', 'N/A'], true) ? null : $bill['employee_code'],
            'employee_name' => $bill['name'],
            'recipient_email' => $recipient,
            'salary_year' => $bill['year'],
            'month_id' => $bill['month'],
            'status' => 'queued',
            'subject' => Str::substr($this->envelope()->subject, 0, 255),
            'retry_templates' => $subjectTemplate !== null || $bodyTemplate !== null
                ? Crypt::encrypt(['subject' => $subjectTemplate, 'body' => $bodyTemplate])
                : null,
            'queued_at' => $this->queuedForDelivery ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function middleware(): array
    {
        if ($this->queue !== 'salary-bill-emails') {
            return [];
        }

        return [
            // Serialize the limiter's check and increment across queue workers.
            (new WithoutOverlapping('salary-bill-emails'))->releaseAfter(120)->expireAfter(120),
            'salary-bill-email.rate-limiter',
        ];
    }

    public function retryUntil(): ?Carbon
    {
        return $this->queue === 'salary-bill-emails' ? now()->addDay() : null;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $bill = $this->normalizedBillData();
        $subjectTemplate = $this->resolvedSubjectTemplate();

        if ($subjectTemplate !== null) {
            return new Envelope(
                subject: $this->interpolatePlaceholders($subjectTemplate, $bill['name'], $bill['month_year']),
            );
        }

        return new Envelope(
            subject: "Salary bill for the month of {$bill['month_year']}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        $bill = $this->normalizedBillData();
        $bodyTemplate = $this->resolvedBodyTemplate();
        $introBody = $this->interpolatePlaceholders($bodyTemplate, $bill['name'], $bill['month_year']);

        return new Content(
            view: 'emails.salary-bill-review',
            with: [
                'bill' => $bill,
                'introBody' => $introBody,
                'logoUrl' => asset('logo.png'),
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }

    private function resolvedSubjectTemplate(): ?string
    {
        $raw = $this->customSubject ?? ($this->workspaceBill['subject'] ?? null);
        $trimmed = is_string($raw) ? trim($raw) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    private function resolvedBodyTemplate(): string
    {
        $raw = $this->customBody ?? ($this->workspaceBill['custom_body'] ?? null);
        $trimmed = is_string($raw) ? trim($raw) : '';

        return $trimmed !== '' ? $trimmed : self::DEFAULT_INTRO_TEMPLATE;
    }

    private function interpolatePlaceholders(string $text, string $employeeName, string $monthYear): string
    {
        return str_replace(
            ['{employee_name}', '{month_year}'],
            [$employeeName, $monthYear],
            $text
        );
    }

    /**
     * Normalize either a workspace bill payload or a legacy SalaryGenerate model
     * into a unified structure for the official KAU Salary Bill Blade template.
     *
     * @return array<string, mixed>
     */
    private function normalizedBillData(): array
    {
        if ($this->workspaceBill !== null) {
            $b = $this->workspaceBill;
            $year = (int) ($b['year'] ?? date('Y'));
            $month = (int) ($b['month'] ?? date('n'));
            $monthName = date('F', mktime(0, 0, 0, max(1, min(12, $month)), 10));

            $allowances = $this->filterNonZeroLines($b['allowances'] ?? []);
            $deductions = $this->filterNonZeroLines($b['deductions'] ?? []);

            $gross = (float) ($b['gross'] ?? 0.0);
            $totalDeductions = (float) ($b['total_deductions'] ?? 0.0);
            $net = (float) ($b['net'] ?? ($gross - $totalDeductions));

            return [
                'name' => (string) ($b['name'] ?? ''),
                'employee_code' => (string) ($b['employeeCode'] ?? $b['employee_code'] ?? 'N/A'),
                'designation' => (string) ($b['designation'] ?? 'N/A'),
                'department' => (string) ($b['department'] ?? 'N/A'),
                'pay_scale' => (string) ($b['pay_scale'] ?? 'N/A'),
                'basic' => isset($b['basic']) && $b['basic'] !== null ? (float) $b['basic'] : $this->extractBasic($allowances),
                'increment_date' => (string) ($b['increment_date'] ?? 'N/A'),
                'bank_account_number' => (string) ($b['bank_account_number'] ?? $b['bank_account_no'] ?? 'N/A'),
                'year' => $year,
                'month' => $month,
                'month_name' => $monthName,
                'month_year' => "{$monthName}, {$year}",
                'month_code' => sprintf('%04d-%02d', $year, $month),
                'posted' => (bool) ($b['posted'] ?? false),
                'allowances' => $allowances,
                'deductions' => $deductions,
                'gross_current' => $this->sumColumn($allowances, 'current'),
                'gross_arrear' => $this->sumColumn($allowances, 'arrear'),
                'gross' => $gross,
                'deductions_current' => $this->sumColumn($deductions, 'current'),
                'deductions_arrear' => $this->sumColumn($deductions, 'arrear'),
                'total_deductions' => $totalDeductions,
                'net' => $net,
                'amount_in_words' => (string) ($b['amount_in_words'] ?? self::numberToWords($net)),
            ];
        }

        $sg = $this->salaryGenerate;
        $year = (int) ($sg?->salaryGenerationYear ?? date('Y'));
        $month = (int) ($sg?->monthId ?? date('n'));
        $monthName = date('F', mktime(0, 0, 0, max(1, min(12, $month)), 10));

        $rawAllowances = $sg
            ? (is_array($sg->salaryAllowanceCalcObject) ? $sg->salaryAllowanceCalcObject : (json_decode((string) $sg->salaryAllowanceCalcObject, true) ?: []))
            : [];
        $rawDeductions = $sg
            ? (is_array($sg->salaryDeductionCalcObject) ? $sg->salaryDeductionCalcObject : (json_decode((string) $sg->salaryDeductionCalcObject, true) ?: []))
            : [];

        $normalizeLegacy = static function (array $items): array {
            $out = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $current = (float) ($item['current_amount'] ?? $item['amount'] ?? 0.0);
                $arrear = (float) ($item['arrear_amount'] ?? $item['arrear'] ?? 0.0);
                $total = isset($item['total_amount'])
                    ? (float) $item['total_amount']
                    : (isset($item['calculated_amount']) ? (float) $item['calculated_amount'] : ($current + $arrear));
                $out[] = [
                    'title' => (string) ($item['name'] ?? $item['title'] ?? 'Component'),
                    'current' => $current,
                    'arrear' => $arrear,
                    'total' => $total,
                ];
            }

            return $out;
        };

        $allowances = $this->filterNonZeroLines($normalizeLegacy($rawAllowances));
        $deductions = $this->filterNonZeroLines($normalizeLegacy($rawDeductions));
        $gross = (float) ($sg?->totalAllowance ?? 0.0);
        $totalDeductions = (float) ($sg?->totalDeduction ?? 0.0);
        $net = (float) ($sg?->salaryTotal ?? ($gross - $totalDeductions));

        return [
            'name' => (string) ($sg?->name ?? ''),
            'employee_code' => (string) ($sg?->employeeCode ?? 'N/A'),
            'designation' => (string) ($sg?->designation ?? 'N/A'),
            'department' => (string) ($sg?->user?->employeeInfo?->departmentOffice?->name ?? 'N/A'),
            'pay_scale' => (string) ($sg?->payScale ?? 'N/A'),
            'basic' => $this->extractBasic($allowances),
            'increment_date' => (string) ($sg?->user?->employeeInfo?->incrementDate ?? 'N/A'),
            'bank_account_number' => (string) ($sg?->bankAccountNo ?? 'N/A'),
            'year' => $year,
            'month' => $month,
            'month_name' => $monthName,
            'month_year' => "{$monthName}, {$year}",
            'month_code' => sprintf('%04d-%02d', $year, $month),
            'posted' => true,
            'allowances' => $allowances,
            'deductions' => $deductions,
            'gross_current' => $this->sumColumn($allowances, 'current'),
            'gross_arrear' => $this->sumColumn($allowances, 'arrear'),
            'gross' => $gross,
            'deductions_current' => $this->sumColumn($deductions, 'current'),
            'deductions_arrear' => $this->sumColumn($deductions, 'arrear'),
            'total_deductions' => $totalDeductions,
            'net' => $net,
            'amount_in_words' => self::numberToWords($net),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array<string, mixed>>
     */
    private function filterNonZeroLines(array $lines): array
    {
        $filtered = [];
        foreach ($lines as $line) {
            $current = $line['current'] ?? null;
            $arrear = $line['arrear'] ?? null;
            $total = $line['total'] ?? null;
            if (
                $total !== null && (float) $total === 0.0
                && ($current === null || (float) $current === 0.0)
                && ($arrear === null || (float) $arrear === 0.0)
            ) {
                continue;
            }
            $filtered[] = [
                'title' => (string) ($line['title'] ?? $line['name'] ?? 'Component'),
                'current' => $current === null ? null : (float) $current,
                'arrear' => $arrear === null ? null : (float) $arrear,
                'total' => $total === null ? null : (float) $total,
            ];
        }

        return $filtered;
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     */
    private function sumColumn(array $lines, string $column): ?float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            if ($line[$column] === null) {
                return null;
            }
            $sum += (float) $line[$column];
        }

        return round($sum, 2);
    }

    /**
     * @param array<int, array<string, mixed>> $allowances
     */
    private function extractBasic(array $allowances): ?float
    {
        foreach ($allowances as $line) {
            if (preg_match('/\bbasic(?:\s+pay|\s+salary|\s+wage)?\b/i', (string) ($line['title'] ?? '')) === 1) {
                return $line['current'] !== null ? (float) $line['current'] : ($line['total'] !== null ? (float) $line['total'] : null);
            }
        }

        return null;
    }

    /**
     * Convert a numeric Taka amount to English words using Bangladeshi/South Asian grouping (Crore, Lakh, Thousand).
     */
    public static function numberToWords(float $amount): string
    {
        $abs = abs($amount);
        $whole = (int) floor($abs);
        $paisa = (int) round(($abs - $whole) * 100);
        if ($paisa === 100) {
            $whole++;
            $paisa = 0;
        }

        if ($whole === 0 && $paisa === 0) {
            return 'Zero';
        }

        $underThousand = static function (int $n): string {
            $ones = [
                '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
                'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
                'Seventeen', 'Eighteen', 'Nineteen',
            ];
            $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

            $parts = [];
            if ($n >= 100) {
                $parts[] = $ones[intdiv($n, 100)] . ' Hundred';
                $n %= 100;
            }
            if ($n >= 20) {
                $parts[] = $tens[intdiv($n, 10)];
                $n %= 10;
            }
            if ($n > 0) {
                $parts[] = $ones[$n];
            }

            return implode(' ', $parts);
        };

        $parts = [];
        $crore = intdiv($whole, 10000000);
        $lakh = intdiv($whole % 10000000, 100000);
        $thousand = intdiv($whole % 100000, 1000);
        $rest = $whole % 1000;

        if ($crore > 0) {
            $parts[] = $underThousand($crore) . ' Crore';
        }
        if ($lakh > 0) {
            $parts[] = $underThousand($lakh) . ' Lakh';
        }
        if ($thousand > 0) {
            $parts[] = $underThousand($thousand) . ' Thousand';
        }
        if ($rest > 0) {
            $parts[] = $underThousand($rest);
        }

        $text = $parts !== [] ? implode(' ', $parts) : 'Zero';
        if ($paisa > 0) {
            $text .= ' and Paisa ' . $underThousand($paisa);
        }

        return $text;
    }
}
