<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Salary Bill - Khulna Agricultural University</title>
</head>
<body style="margin:0;padding:16px;background-color:#f4f4f4;font-family:Arial,Helvetica,sans-serif;font-size:13px;line-height:1.45;color:#111111;">
    @php
        $money = static fn ($val) => $val === null ? '—' : number_format((float) $val, 2);
        $clean = static fn ($val) => trim((string) ($val ?? '')) !== '' ? trim((string) $val) : 'N/A';
        $amountWords = trim((string) ($bill['amount_in_words'] ?? ''));
        $inWordLine = preg_match('/^taka\b/i', $amountWords)
            ? $amountWords
            : 'Taka ' . ($amountWords !== '' ? $amountWords : 'Zero') . ' only.';
    @endphp

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;background-color:#f4f4f4;">
        <tr>
            <td align="center" style="padding:8px;">
                <table role="presentation" width="680" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:680px;border-collapse:collapse;background-color:#ffffff;border:1px solid #d1d5db;">
                    <!-- Customizable Intro / Message Body -->
                    <tr>
                        <td style="padding:18px 22px 14px 22px;border-bottom:1px solid #e5e7eb;font-size:13px;line-height:1.55;color:#222222;">
                            {!! nl2br(e($introBody)) !!}
                        </td>
                    </tr>

                    <!-- Official KAU Salary Bill Sheet -->
                    <tr>
                        <td style="padding:20px 22px 22px 22px;">
                            <!-- Official Header -->
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;margin-bottom:14px;">
                                <tr>
                                    <td align="center" style="padding-bottom:6px;">
                                        @if(!empty($logoUrl))
                                            <img src="{{ $logoUrl }}" alt="KAU Logo" width="56" height="56" style="display:block;margin:0 auto 6px auto;height:56px;width:auto;border:0;">
                                        @endif
                                        <div style="font-size:18px;font-weight:700;color:#111111;letter-spacing:0.2px;">
                                            Khulna Agricultural University
                                        </div>
                                        <div style="font-size:11.5px;font-style:italic;color:#333333;margin-top:2px;">
                                            Temporary Office: 327, Jessore Road, North Mujgunni, Khalishpur, Khulna-9000
                                        </div>
                                        <div style="font-size:15px;font-weight:700;color:#111111;margin-top:8px;text-transform:uppercase;letter-spacing:0.5px;">
                                            Salary Bill
                                        </div>
                                        @if(empty($bill['posted']))
                                            <div style="font-size:11.5px;font-style:italic;color:#9a3412;margin-top:2px;">
                                                Draft Bill for Verification
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            </table>

                            <!-- 2-Column Employee Metadata Block -->
                            <table width="100%" cellpadding="5" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;margin-bottom:12px;font-size:12px;color:#111111;">
                                <tr>
                                    <td width="16%" style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Name</td>
                                    <td width="38%" style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['name'] ?? '') }}</td>
                                    <td width="20%" style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Service ID</td>
                                    <td width="26%" style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['employee_code'] ?? '') }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Designation</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['designation'] ?? '') }}</td>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Basic</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $bill['basic'] !== null ? number_format((float) $bill['basic'], 2) : 'N/A' }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Department</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['department'] ?? '') }}</td>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Increment Date</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['increment_date'] ?? '') }}</td>
                                </tr>
                                <tr>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Pay Scale</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['pay_scale'] ?? '') }}</td>
                                    <td style="padding:4px 6px;font-weight:700;vertical-align:top;white-space:nowrap;">Month</td>
                                    <td style="padding:4px 6px;vertical-align:top;">: {{ $clean($bill['month_code'] ?? '') }}</td>
                                </tr>
                            </table>

                            <!-- Official Bordered Salary Bill Table -->
                            <table width="100%" cellpadding="6" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;border:1px solid #222;font-size:12px;color:#111111;">
                                <!-- Allowances Section -->
                                <tr>
                                    <td colspan="5" style="border:1px solid #222;background-color:#f3f4f6;padding:6px 8px;font-weight:700;text-align:left;">
                                        Allowances
                                    </td>
                                </tr>
                                <tr>
                                    <th width="8%" style="border:1px solid #222;background-color:#fafafa;padding:6px 6px;text-align:center;font-weight:700;">Sl.No</th>
                                    <th width="44%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:left;font-weight:700;">Particulars</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Current</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Arrear</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Total</th>
                                </tr>
                                @forelse($bill['allowances'] as $idx => $line)
                                    <tr>
                                        <td style="border:1px solid #222;padding:5px 6px;text-align:center;">{{ $idx + 1 }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:left;">{{ $line['title'] }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['current']) }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['arrear']) }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['total']) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" style="border:1px solid #222;padding:6px 8px;text-align:center;color:#555555;">No allowances recorded.</td>
                                    </tr>
                                @endforelse
                                <tr>
                                    <td colspan="2" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Gross Salary</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['gross_current']) }}</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['gross_arrear']) }}</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['gross']) }}</td>
                                </tr>

                                <!-- Deductions Section -->
                                <tr>
                                    <td colspan="5" style="border:1px solid #222;background-color:#f3f4f6;padding:6px 8px;font-weight:700;text-align:left;">
                                        Deductions
                                    </td>
                                </tr>
                                <tr>
                                    <th width="8%" style="border:1px solid #222;background-color:#fafafa;padding:6px 6px;text-align:center;font-weight:700;">Sl.No</th>
                                    <th width="44%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:left;font-weight:700;">Particulars</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Current</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Arrear</th>
                                    <th width="16%" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Total</th>
                                </tr>
                                @forelse($bill['deductions'] as $idx => $line)
                                    <tr>
                                        <td style="border:1px solid #222;padding:5px 6px;text-align:center;">{{ $idx + 1 }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:left;">{{ $line['title'] }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['current']) }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['arrear']) }}</td>
                                        <td style="border:1px solid #222;padding:5px 8px;text-align:right;">{{ $money($line['total']) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" style="border:1px solid #222;padding:6px 8px;text-align:center;color:#555555;">No deductions recorded.</td>
                                    </tr>
                                @endforelse
                                <tr>
                                    <td colspan="2" style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">Total Deductions</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['deductions_current']) }}</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['deductions_arrear']) }}</td>
                                    <td style="border:1px solid #222;background-color:#fafafa;padding:6px 8px;text-align:right;font-weight:700;">{{ $money($bill['total_deductions']) }}</td>
                                </tr>

                                <!-- Net Payable Row -->
                                <tr>
                                    <td colspan="4" style="border:1px solid #222;background-color:#f3f4f6;padding:7px 8px;text-align:right;font-weight:700;font-size:13px;">
                                        Net Payable
                                    </td>
                                    <td style="border:1px solid #222;background-color:#f3f4f6;padding:7px 8px;text-align:right;font-weight:700;font-size:13px;">
                                        {{ $money($bill['net']) }}
                                    </td>
                                </tr>

                                <!-- In Word Row -->
                                <tr>
                                    <td colspan="5" style="border:1px solid #222;padding:7px 8px;text-align:left;font-size:12px;">
                                        <strong>In word:</strong> {{ $inWordLine }}
                                    </td>
                                </tr>

                                <!-- Bottom Row: Bank A/C | STAMP | Signature of Employee -->
                                <tr>
                                    <td colspan="5" style="border:1px solid #222;padding:0;">
                                        <table role="presentation" width="100%" cellpadding="8" cellspacing="0" border="0" style="width:100%;border-collapse:collapse;font-size:12px;">
                                            <tr>
                                                <td width="42%" style="padding:10px 8px;border-right:1px solid #222;vertical-align:bottom;">
                                                    <strong>Bank A/C:</strong> {{ $clean($bill['bank_account_number'] ?? '') }}
                                                </td>
                                                <td width="22%" align="center" style="padding:10px 8px;border-right:1px solid #222;vertical-align:middle;font-weight:700;letter-spacing:1px;color:#444444;">
                                                    STAMP
                                                </td>
                                                <td width="36%" align="center" style="padding:26px 8px 8px 8px;vertical-align:bottom;font-weight:700;">
                                                    Signature of Employee
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
