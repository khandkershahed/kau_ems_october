<?php

namespace App\Mail;

use App\Models\SalaryGenerate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class SalaryBillReviewMail extends Mailable implements ShouldBeEncrypted
{
    use Queueable, SerializesModels;

    public function __construct(
        public ?SalaryGenerate $salaryGenerate,
        private ?array $workspaceBill = null,
    ) {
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
        if ($this->workspaceBill !== null) {
            return new Envelope(subject: $this->workspaceHeading().' - Khulna Agricultural University');
        }

        $monthName = date('F', mktime(0, 0, 0, (int) $this->salaryGenerate->monthId, 10));
        $year = $this->salaryGenerate->salaryGenerationYear;

        return new Envelope(
            subject: "Salary Bill Review - {$monthName} {$year} - Khulna Agricultural University",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        if ($this->workspaceBill !== null) {
            return new Content(htmlString: $this->renderWorkspaceBill());
        }

        return new Content(
            view: 'emails.salary-bill-review',
        );
    }

    private function workspaceHeading(): string
    {
        $bill = $this->workspaceBill;
        $label = $bill['posted'] ? 'Posted Salary Bill' : 'Draft Bill for Verification';
        $month = date('F', mktime(0, 0, 0, $bill['month'], 10));

        return "{$label} - {$month} {$bill['year']}";
    }

    private function renderWorkspaceBill(): string
    {
        $bill = $this->workspaceBill;
        $showArrears = $bill['year'] === 2026 && $bill['month'] === 11;
        $money = static fn ($amount) => $amount === null ? 'Unavailable' : number_format((float) $amount, 2);
        $html = '<h1>Khulna Agricultural University</h1><h2>'.e($this->workspaceHeading()).'</h2>'
            .'<p>Dear '.e($bill['name']).',</p>';

        foreach (['allowances' => 'Earnings', 'deductions' => 'Deductions'] as $key => $label) {
            $html .= "<h3>{$label}</h3><table cellpadding=\"6\"><thead><tr><th scope=\"col\">Component</th>";
            if ($showArrears) {
                $html .= '<th scope="col">Current (BDT)</th><th scope="col">Arrear (BDT)</th>';
            }
            $html .= '<th scope="col">Total (BDT)</th></tr></thead><tbody>';
            foreach ($bill[$key] as $line) {
                if ($line['total'] === 0.0 && $line['current'] === 0.0 && $line['arrear'] === 0.0) {
                    continue;
                }
                $html .= '<tr><th scope="row" align="left">'.e($line['title']).'</th>';
                if ($showArrears) {
                    $html .= '<td align="right">'.$money($line['current']).'</td><td align="right">'.$money($line['arrear']).'</td>';
                }
                $html .= '<td align="right">'.$money($line['total']).'</td></tr>';
            }
            $total = $key === 'allowances' ? $bill['gross'] : $bill['total_deductions'];
            $colspan = $showArrears ? 3 : 1;
            $html .= "</tbody><tfoot><tr><th colspan=\"{$colspan}\" scope=\"row\">Total {$label}</th>"
                .'<td align="right">'.$money($total).'</td></tr></tfoot></table>';
        }

        return $html.'<p><strong>Net Payable (BDT) '.$money($bill['net']).'</strong></p>';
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
}
