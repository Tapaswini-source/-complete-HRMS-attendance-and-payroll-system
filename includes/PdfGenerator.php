<?php
/**
 * Payslip PDF Generator (Dompdf Primary + Pure-PHP PDF 1.4 Fallback)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

function renderPayslipHtml(array $payslip, array $company): string
{
    $companyName    = e($company['company_name'] ?? 'Verdant Luxe Enterprises');
    $companyAddress = e($company['company_address'] ?? '');
    $companyEmail   = e($company['company_email'] ?? '');
    $companyPhone   = e($company['company_phone'] ?? '');
    $period         = monthName((int)$payslip['payroll_month']) . ' ' . (int)$payslip['payroll_year'];
    $currency       = (string)($company['currency_symbol'] ?? '$');

    $fmt = static fn($v): string => $currency . number_format((float)$v, 2);

    $hra     = (float)($payslip['hra_allowance'] ?? 0);
    $travel  = (float)($payslip['travel_allowance'] ?? 0);
    $medical = (float)($payslip['medical_allowance'] ?? 0);
    $otherAl = (float)($payslip['other_allowances'] ?? 0);
    $totalAl = (float)($payslip['allowances'] ?? 0);
    if ($hra == 0.0 && $travel == 0.0 && $medical == 0.0 && $otherAl == 0.0 && $totalAl > 0.0) {
        $otherAl = $totalAl;
    }

    $overtimePay = (float)($payslip['overtime_pay'] ?? 0);
    $pf          = (float)($payslip['provident_fund'] ?? 0);
    $pt          = (float)($payslip['professional_tax'] ?? 0);
    $empApproved = (float)($payslip['employee_approved_deductions'] ?? 0);
    $payStatus   = (string)($payslip['payment_status_snapshot'] ?? ($payslip['payroll_status'] ?? 'Finalized'));
    $payRef      = (string)($payslip['payment_reference_snapshot'] ?? ($payslip['payment_reference'] ?? ''));
    $empEmail    = (string)($payslip['employee_email_snapshot'] ?? ($payslip['registered_email'] ?? ''));
    $policyVer   = (string)($payslip['tax_policy_version'] ?? '');

    $logoDataUri = '';
    $logoPath = APP_ROOT . '/' . ltrim((string)($company['company_logo'] ?? 'assets/images/logo.svg'), '/');
    if (is_file($logoPath)) {
        $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
        $mime = $ext === 'svg' ? 'image/svg+xml' : ('image/' . ($ext === 'jpg' ? 'jpeg' : $ext));
        $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($logoPath));
    }

    $logoImg = $logoDataUri !== ''
        ? '<img src="' . $logoDataUri . '" alt="Logo" style="width:52px;height:52px;border-radius:10px;border:1px solid #B08D57;">'
        : '';

    $gstAmount   = (float)($payslip['gst_amount'] ?? 0);
    $gstHtmlBlock = '';
    if ($gstAmount > 0.0) {
        $gstItem = e((string)($payslip['gst_taxable_item'] ?? 'Taxable Item'));
        $gstBase = e($fmt((float)($payslip['gst_taxable_amount'] ?? 0)));
        $gstRate = number_format((float)($payslip['gst_rate'] ?? 0), 2);
        $gstAmtStr = e($fmt($gstAmount));
        $gstHtmlBlock = '<div style="margin:0 0 12px 0;padding:10px 14px;background:#F5F4EF;border:1px solid #B08D57;border-radius:8px;">
          <div style="font-size:10px;font-weight:bold;color:#1F2A1F;text-transform:uppercase;margin-bottom:4px;">Separate GST Information (Not Deducted From Net Salary)</div>
          <div style="font-size:10.5px;color:#3E5A3F;">
            <strong>Applicable Taxable Item:</strong> ' . $gstItem . ' &bull;
            <strong>Taxable Amount:</strong> ' . $gstBase . ' &bull;
            <strong>GST Rate:</strong> ' . $gstRate . '% &bull;
            <strong>GST Amount:</strong> ' . $gstAmtStr . '
          </div>
        </div>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Payslip ' . e($payslip['payslip_number']) . '</title>
<style>
  @page { margin: 26px; }
  body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; color: #1F2A1F; background: #FFFFFF; font-size: 11.5px; margin: 0; }
  .header-band { background: #1F2A1F; color: #F5F4EF; padding: 20px 24px; border-bottom: 4px solid #B08D57; border-radius: 10px 10px 0 0; }
  .header-table { width: 100%; border-collapse: collapse; }
  .company-title { font-size: 19px; font-weight: bold; color: #F5F4EF; margin: 0 0 4px 0; }
  .company-meta { font-size: 10px; color: #D9C7A3; line-height: 1.45; }
  .slip-badge { background: #3E5A3F; color: #F5F4EF; border: 1px solid #B08D57; padding: 8px 14px; border-radius: 8px; text-align: right; }
  .slip-badge .lbl { font-size: 8.5px; letter-spacing: 1px; text-transform: uppercase; color: #D9C7A3; }
  .slip-badge .val { font-size: 13.5px; font-weight: bold; color: #FFFFFF; margin-top: 2px; }
  .body-wrap { border: 1px solid #D9C7A3; border-top: none; border-radius: 0 0 10px 10px; padding: 20px 24px; background: #FFFFFF; }
  .info-grid { width: 100%; border-collapse: collapse; background: #F5F4EF; border: 1px solid #D9C7A3; margin-bottom: 18px; }
  .info-grid td { padding: 8px 12px; width: 50%; vertical-align: top; border-bottom: 1px solid #E8DFC9; }
  .info-label { font-size: 9.5px; text-transform: uppercase; color: #3E5A3F; letter-spacing: 0.5px; }
  .info-val { font-size: 12px; font-weight: bold; color: #1F2A1F; margin-top: 2px; }
  .cols-table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
  .cols-table td.col { width: 49%; vertical-align: top; }
  .cols-table td.spacer { width: 2%; }
  .fin-table { width: 100%; border-collapse: collapse; border: 1px solid #D9C7A3; }
  .fin-table th { background: #1F2A1F; color: #F5F4EF; text-align: left; padding: 8px 10px; font-size: 10.5px; letter-spacing: 0.5px; text-transform: uppercase; }
  .fin-table th.amt, .fin-table td.amt { text-align: right; }
  .fin-table td { padding: 7px 10px; border-bottom: 1px solid #EFE8D8; color: #1F2A1F; font-size: 11px; }
  .fin-table tr.total-row td { background: #F5F4EF; font-weight: bold; border-top: 2px solid #D9C7A3; color: #1F2A1F; }
  .net-box { background: #3E5A3F; color: #FFFFFF; border-radius: 8px; padding: 14px 18px; border: 1.5px solid #B08D57; margin-top: 6px; }
  .net-table { width: 100%; border-collapse: collapse; }
  .net-label { font-size: 10.5px; text-transform: uppercase; letter-spacing: 1px; color: #D9C7A3; }
  .net-sub { font-size: 10px; color: #F5F4EF; margin-top: 4px; }
  .net-amount { font-size: 22px; font-weight: bold; color: #FFFFFF; text-align: right; }
  .footer-note { margin-top: 16px; padding-top: 10px; border-top: 1px solid #D9C7A3; font-size: 9.5px; color: #3E5A3F; text-align: center; }
</style>
</head>
<body>
  <div class="header-band">
    <table class="header-table">
      <tr>
        <td style="width:62px;vertical-align:middle;">' . $logoImg . '</td>
        <td style="vertical-align:middle;">
          <div class="company-title">' . $companyName . '</div>
          <div class="company-meta">' . $companyAddress . '<br>' . $companyEmail . ($companyPhone !== '' ? ' &bull; ' . $companyPhone : '') . '</div>
        </td>
        <td style="width:195px;vertical-align:middle;">
          <div class="slip-badge">
            <div class="lbl">Official Salary Payslip</div>
            <div class="val">' . e($payslip['payslip_number']) . '</div>
          </div>
        </td>
      </tr>
    </table>
  </div>

  <div class="body-wrap">
    <table class="info-grid">
      <tr>
        <td><div class="info-label">Employee Name</div><div class="info-val">' . e($payslip['employee_name_snapshot']) . '</div></td>
        <td><div class="info-label">Employee ID</div><div class="info-val">' . e($payslip['employee_code_snapshot']) . '</div></td>
      </tr>
      <tr>
        <td><div class="info-label">Department</div><div class="info-val">' . e($payslip['department_snapshot'] ?: 'Unassigned') . '</div></td>
        <td><div class="info-label">Designation</div><div class="info-val">' . e($payslip['designation_snapshot'] ?: 'Staff') . '</div></td>
      </tr>
      <tr>
        <td><div class="info-label">Email Address</div><div class="info-val">' . e($empEmail ?: '—') . '</div></td>
        <td><div class="info-label">Payroll Month</div><div class="info-val">' . e($period) . '</div></td>
      </tr>
      <tr>
        <td style="border-bottom:none;"><div class="info-label">Payment Date</div><div class="info-val">' . e(formatDate($payslip['payment_date'])) . '</div></td>
        <td style="border-bottom:none;"><div class="info-label">Payment Status</div><div class="info-val">' . e($payStatus) . ($payRef !== '' ? ' (' . e($payRef) . ')' : '') . '</div></td>
      </tr>
    </table>

    <table class="cols-table">
      <tr>
        <td class="col">
          <table class="fin-table">
            <thead><tr><th>Earnings</th><th class="amt">Amount</th></tr></thead>
            <tbody>
              <tr><td>Basic Salary</td><td class="amt">' . e($fmt($payslip['basic_salary'])) . '</td></tr>
              <tr><td>House Rent Allowance (HRA)</td><td class="amt">' . e($fmt($hra)) . '</td></tr>
              <tr><td>Travel Allowance</td><td class="amt">' . e($fmt($travel)) . '</td></tr>
              <tr><td>Medical Allowance</td><td class="amt">' . e($fmt($medical)) . '</td></tr>
              <tr><td>Other Allowances</td><td class="amt">' . e($fmt($otherAl)) . '</td></tr>
              <tr><td>Bonus</td><td class="amt">' . e($fmt($payslip['bonus'])) . '</td></tr>
              <tr><td>Overtime Payment</td><td class="amt">' . e($fmt($overtimePay)) . '</td></tr>
              <tr class="total-row"><td>Gross Salary</td><td class="amt">' . e($fmt($payslip['gross_salary'])) . '</td></tr>
            </tbody>
          </table>
        </td>
        <td class="spacer"></td>
        <td class="col">
          <table class="fin-table">
            <thead><tr><th>Deductions</th><th class="amt">Amount</th></tr></thead>
            <tbody>
              <tr><td>Income Tax (TDS)</td><td class="amt">' . e($fmt($payslip['tax_deduction'])) . '</td></tr>
              <tr><td>Provident Fund (PF)</td><td class="amt">' . e($fmt($pf)) . '</td></tr>
              <tr><td>Professional Tax</td><td class="amt">' . e($fmt($pt)) . '</td></tr>
              <tr><td>Employee-Approved Deductions</td><td class="amt">' . e($fmt($empApproved)) . '</td></tr>
              <tr><td>Unpaid Leave / Absence</td><td class="amt">' . e($fmt($payslip['unpaid_leave_deduction'])) . '</td></tr>
              <tr><td>Other Configurable Deductions</td><td class="amt">' . e($fmt($payslip['other_deductions'])) . '</td></tr>
              <tr><td>&nbsp;</td><td class="amt">&nbsp;</td></tr>
              <tr class="total-row"><td>Total Deductions</td><td class="amt">' . e($fmt($payslip['total_deductions'])) . '</td></tr>
            </tbody>
          </table>
        </td>
      </tr>
    </table>

    ' . $gstHtmlBlock . '

    <div class="net-box">
      <table class="net-table">
        <tr>
          <td>
            <div class="net-label">Net Payable Salary</div>
            <div class="net-sub">Gross (' . e($fmt($payslip['gross_salary'])) . ') &minus; Deductions (' . e($fmt($payslip['total_deductions'])) . ')' . ($policyVer !== '' ? ' &bull; Policy: ' . e($policyVer) : '') . '</div>
          </td>
          <td class="net-amount">' . e($fmt($payslip['net_salary'])) . '</td>
        </tr>
      </table>
    </div>

    <div class="footer-note">
      Computer-generated official payslip snapshot from ' . $companyName . ' (' . e($payslip['payslip_number']) . '). Generated on ' . e(formatDateTime($payslip['generated_at'])) . '.
    </div>
  </div>
</body>
</html>';
}

function generatePayslipPdfBinary(array $payslip, array $company): string
{
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        if (class_exists(\Dompdf\Dompdf::class)) {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml(renderPayslipHtml($payslip, $company));
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            return (string)$dompdf->output();
        }
    }

    return buildForestLuxePayslipPdfBinary($payslip, $company);
}

function streamPayslipPdf(array $payslip, array $company): void
{
    $filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$payslip['payslip_number']) . '.pdf';
    $pdfBinary = generatePayslipPdfBinary($payslip, $company);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBinary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdfBinary;
    exit;
}

function buildForestLuxePayslipPdfBinary(array $payslip, array $company): string
{
    $esc = static function (string $text): string {
        $map = ['₹' => 'INR ', '€' => 'EUR ', '£' => 'GBP ', '¥' => 'JPY '];
        $clean = strtr($text, $map);
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $clean) ?? $clean;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    };

    $currency = (string)($company['currency_symbol'] ?? '$');
    $fmt = static fn($v): string => $currency . number_format((float)$v, 2);
    $period = monthName((int)$payslip['payroll_month']) . ' ' . (int)$payslip['payroll_year'];

    $lines = [];
    $rect = static function (float $x, float $y, float $w, float $h, string $fillHex, ?string $strokeHex = null, float $lw = 1.0) use (&$lines): void {
        $rgb = static function (string $hex): string {
            $hex = ltrim($hex, '#');
            $r = hexdec(substr($hex, 0, 2)) / 255;
            $g = hexdec(substr($hex, 2, 2)) / 255;
            $b = hexdec(substr($hex, 4, 2)) / 255;
            return sprintf('%.3F %.3F %.3F', $r, $g, $b);
        };
        $lines[] = sprintf('q %.2F w %s rg', $lw, $rgb($fillHex));
        if ($strokeHex !== null) {
            $lines[] = sprintf('%s RG %.2F %.2F %.2F %.2F re B Q', $rgb($strokeHex), $x, $y, $w, $h);
        } else {
            $lines[] = sprintf('%.2F %.2F %.2F %.2F re f Q', $x, $y, $w, $h);
        }
    };

    $text = static function (float $x, float $y, string $str, string $font = 'F1', float $size = 10.0, string $hex = '1F2A1F') use (&$lines, $esc): void {
        $hex = ltrim($hex, '#');
        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;
        $lines[] = sprintf('BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET', $font, $size, $r, $g, $b, $x, $y, $esc($str));
    };

    $textRight = static function (float $rightX, float $y, string $str, string $font = 'F1', float $size = 10.0, string $hex = '1F2A1F') use ($text): void {
        $approxWidth = strlen($str) * ($size * 0.51);
        $text(max(40.0, $rightX - $approxWidth), $y, $str, $font, $size, $hex);
    };

    $rect(36, 48, 523, 746, 'FFFFFF', 'D9C7A3', 1.2);
    $rect(36, 704, 523, 90, '1F2A1F');
    $rect(36, 701, 523, 3, 'B08D57');
    $text(56, 762, (string)($company['company_name'] ?? 'Verdant Luxe Enterprises'), 'F2', 18, 'F5F4EF');
    $text(56, 742, (string)($company['company_address'] ?? ''), 'F1', 9.5, 'D9C7A3');
    $rect(402, 720, 140, 56, '3E5A3F', 'B08D57', 1.0);
    $text(414, 756, 'OFFICIAL PAYSLIP', 'F2', 8.5, 'D9C7A3');
    $text(414, 736, (string)$payslip['payslip_number'], 'F2', 12, 'FFFFFF');

    $rect(54, 578, 487, 104, 'F5F4EF', 'D9C7A3', 0.9);
    $text(70, 652, (string)$payslip['employee_name_snapshot'] . ' (' . (string)$payslip['employee_code_snapshot'] . ')', 'F2', 11.5, '1F2A1F');
    $text(70, 630, (string)($payslip['department_snapshot'] ?: 'Unassigned') . ' - ' . (string)($payslip['designation_snapshot'] ?: 'Staff'), 'F1', 10, '3E5A3F');
    $text(70, 608, 'PAYROLL MONTH: ' . $period, 'F2', 9.5, '1F2A1F');
    $text(310, 608, 'PAYMENT DATE: ' . formatDate($payslip['payment_date']), 'F2', 9.5, '1F2A1F');

    $rect(54, 532, 236, 26, '1F2A1F');
    $text(66, 541, 'EARNINGS', 'F2', 10, 'F5F4EF');
    $textRight(278, 541, 'AMOUNT', 'F2', 10, 'F5F4EF');
    $rect(54, 412, 236, 120, 'FFFFFF', 'D9C7A3', 0.8);
    $text(66, 510, 'Basic Salary', 'F1', 9.5, '1F2A1F');
    $textRight(278, 510, $fmt($payslip['basic_salary']), 'F1', 9.5, '1F2A1F');
    $text(66, 488, 'Total Allowances', 'F1', 9.5, '1F2A1F');
    $textRight(278, 488, $fmt($payslip['allowances']), 'F1', 9.5, '1F2A1F');
    $text(66, 466, 'Bonus & Overtime', 'F1', 9.5, '1F2A1F');
    $textRight(278, 466, $fmt((float)$payslip['bonus'] + (float)($payslip['overtime_pay'] ?? 0)), 'F1', 9.5, '1F2A1F');
    $rect(54, 412, 236, 30, 'F5F4EF', 'D9C7A3', 0.8);
    $text(66, 423, 'Gross Salary', 'F2', 10, '1F2A1F');
    $textRight(278, 423, $fmt($payslip['gross_salary']), 'F2', 10, '1F2A1F');

    $rect(305, 532, 236, 26, '1F2A1F');
    $text(317, 541, 'DEDUCTIONS', 'F2', 10, 'F5F4EF');
    $textRight(529, 541, 'AMOUNT', 'F2', 10, 'F5F4EF');
    $rect(305, 412, 236, 120, 'FFFFFF', 'D9C7A3', 0.8);
    $text(317, 510, 'Income Tax (TDS)', 'F1', 9.5, '1F2A1F');
    $textRight(529, 510, $fmt($payslip['tax_deduction']), 'F1', 9.5, '1F2A1F');
    $text(317, 488, 'PF & Professional Tax', 'F1', 9.5, '1F2A1F');
    $textRight(529, 488, $fmt((float)($payslip['provident_fund'] ?? 0) + (float)($payslip['professional_tax'] ?? 0)), 'F1', 9.5, '1F2A1F');
    $text(317, 466, 'Other & Leave Deductions', 'F1', 9.5, '1F2A1F');
    $textRight(529, 466, $fmt((float)$payslip['other_deductions'] + (float)($payslip['employee_approved_deductions'] ?? 0) + (float)$payslip['unpaid_leave_deduction']), 'F1', 9.5, '1F2A1F');
    $rect(305, 412, 236, 30, 'F5F4EF', 'D9C7A3', 0.8);
    $text(317, 423, 'Total Deductions', 'F2', 10, '1F2A1F');
    $textRight(529, 423, $fmt($payslip['total_deductions']), 'F2', 10, '1F2A1F');

    $rect(54, 326, 487, 64, '3E5A3F', 'B08D57', 1.4);
    $text(72, 366, 'NET PAYABLE SALARY', 'F2', 10, 'D9C7A3');
    $textRight(524, 349, $fmt($payslip['net_salary']), 'F2', 20, 'FFFFFF');

    $stream = implode("\n", $lines);
    $objects = [
        1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        2 => "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        3 => "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>\nendobj\n",
        4 => "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        5 => "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n",
        6 => "6 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $idx => $obj) {
        $offsets[$idx] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";
    return $pdf;
}

function renderPaymentReceiptHtml(array $receipt, array $company): string
{
    $companyName    = e((string)($receipt['company_name_snapshot'] ?: ($company['company_name'] ?? 'Verdant Luxe Enterprises')));
    $companyAddress = e((string)($receipt['company_address_snapshot'] ?: ($company['company_address'] ?? '')));
    $companyContact = e((string)($receipt['company_contact_snapshot'] ?: trim((string)($company['company_email'] ?? '') . ' | ' . (string)($company['company_phone'] ?? ''), ' |')));
    $period         = monthName((int)$receipt['payroll_month']) . ' ' . (int)$receipt['payroll_year'];
    $currency       = (string)($company['currency_symbol'] ?? '$');
    $fmt            = static fn($v): string => $currency . number_format((float)$v, 2);

    $logoDataUri = '';
    $logoPath = APP_ROOT . '/' . ltrim((string)($company['company_logo'] ?? 'assets/images/logo.svg'), '/');
    if (is_file($logoPath)) {
        $ext = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
        $mime = $ext === 'svg' ? 'image/svg+xml' : ('image/' . ($ext === 'jpg' ? 'jpeg' : $ext));
        $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($logoPath));
    }

    $logoImg = $logoDataUri !== ''
        ? '<img src="' . $logoDataUri . '" alt="Company Logo" style="width:52px;height:52px;border-radius:10px;border:1px solid #B08D57;">'
        : '';

    $sealSvg = '<div style="width:68px;height:68px;border:2px dashed #B08D57;border-radius:50%;text-align:center;line-height:1.15;padding-top:16px;font-size:8px;font-weight:bold;color:#3E5A3F;margin:0 auto;">VERDANT<br>OFFICIAL<br>SEAL</div>';

    $overtime = (float)($receipt['overtime_pay'] ?? 0);
    $bonusTotal = (float)$receipt['bonus'] + $overtime;
    $gstAmount = (float)($receipt['gst_amount'] ?? 0);
    $gstReceiptHtml = '';
    if ($gstAmount > 0.0) {
        $gstReceiptHtml = '<div style="margin-bottom:14px;padding:10px 12px;background:#F5F4EF;border:1px solid #B08D57;border-radius:8px;">
          <div style="font-size:9.5px;font-weight:bold;text-transform:uppercase;color:#1F2A1F;margin-bottom:4px;">Separate GST Information (Not Deducted From Net Salary Payable)</div>
          <div style="font-size:10px;color:#3E5A3F;">
            <strong>Taxable Item:</strong> ' . e((string)($receipt['gst_taxable_item'] ?? 'Taxable Item')) . ' &bull;
            <strong>Taxable Amount:</strong> ' . e($fmt((float)($receipt['gst_taxable_amount'] ?? 0))) . ' &bull;
            <strong>GST Rate:</strong> ' . number_format((float)($receipt['gst_rate'] ?? 0), 2) . '% &bull;
            <strong>GST Amount:</strong> ' . e($fmt($gstAmount)) . '
          </div>
        </div>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Payment Receipt ' . e($receipt['receipt_number']) . '</title>
<style>
  @page { margin: 24px; }
  body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; color: #1F2A1F; background: #FFFFFF; font-size: 11px; margin: 0; }
  .header-band { background: #1F2A1F; color: #F5F4EF; padding: 18px 22px; border-bottom: 4px solid #B08D57; border-radius: 10px 10px 0 0; }
  .header-table { width: 100%; border-collapse: collapse; }
  .company-title { font-size: 18px; font-weight: bold; color: #F5F4EF; margin: 0 0 3px 0; }
  .company-meta { font-size: 9.5px; color: #D9C7A3; line-height: 1.4; }
  .receipt-badge { background: #3E5A3F; color: #F5F4EF; border: 1px solid #B08D57; padding: 8px 12px; border-radius: 8px; text-align: right; }
  .receipt-badge .lbl { font-size: 8px; letter-spacing: 1px; text-transform: uppercase; color: #D9C7A3; }
  .receipt-badge .val { font-size: 12.5px; font-weight: bold; color: #FFFFFF; margin-top: 2px; }
  .body-wrap { border: 1px solid #D9C7A3; border-top: none; border-radius: 0 0 10px 10px; padding: 18px 22px; background: #FFFFFF; }
  .section-title { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8px; color: #3E5A3F; border-bottom: 1px solid #D9C7A3; padding-bottom: 4px; margin: 0 0 8px 0; }
  .info-grid { width: 100%; border-collapse: collapse; background: #F5F4EF; border: 1px solid #D9C7A3; margin-bottom: 14px; }
  .info-grid td { padding: 7px 10px; width: 50%; vertical-align: top; border-bottom: 1px solid #E8DFC9; }
  .info-label { font-size: 8.8px; text-transform: uppercase; color: #3E5A3F; letter-spacing: 0.4px; }
  .info-val { font-size: 11px; font-weight: bold; color: #1F2A1F; margin-top: 2px; }
  .cols-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
  .cols-table td.col { width: 49%; vertical-align: top; }
  .cols-table td.spacer { width: 2%; }
  .fin-table { width: 100%; border-collapse: collapse; border: 1px solid #D9C7A3; }
  .fin-table th { background: #1F2A1F; color: #F5F4EF; text-align: left; padding: 7px 10px; font-size: 10px; letter-spacing: 0.4px; text-transform: uppercase; }
  .fin-table th.amt, .fin-table td.amt { text-align: right; }
  .fin-table td { padding: 6.5px 10px; border-bottom: 1px solid #EFE8D8; color: #1F2A1F; font-size: 10.5px; }
  .fin-table tr.total-row td { background: #F5F4EF; font-weight: bold; border-top: 2px solid #D9C7A3; color: #1F2A1F; }
  .net-box { background: #3E5A3F; color: #FFFFFF; border-radius: 8px; padding: 13px 18px; border: 1.5px solid #B08D57; margin-bottom: 16px; }
  .net-table { width: 100%; border-collapse: collapse; }
  .net-label { font-size: 10px; text-transform: uppercase; letter-spacing: 1px; color: #D9C7A3; }
  .net-sub { font-size: 9.5px; color: #F5F4EF; margin-top: 3px; }
  .net-amount { font-size: 21px; font-weight: bold; color: #FFFFFF; text-align: right; }
  .auth-table { width: 100%; border-collapse: collapse; margin-top: 12px; border-top: 1px solid #D9C7A3; padding-top: 10px; }
  .auth-table td { vertical-align: bottom; padding-top: 10px; }
  .sig-line { border-top: 1px solid #1F2A1F; width: 190px; margin-left: auto; padding-top: 4px; font-size: 9.5px; color: #1F2A1F; text-align: center; }
  .footer-note { margin-top: 12px; font-size: 9px; color: #3E5A3F; text-align: center; }
</style>
</head>
<body>
  <div class="header-band">
    <table class="header-table">
      <tr>
        <td style="width:62px;vertical-align:middle;">' . $logoImg . '</td>
        <td style="vertical-align:middle;">
          <div class="company-title">' . $companyName . '</div>
          <div class="company-meta">' . $companyAddress . '<br>' . $companyContact . '</div>
        </td>
        <td style="width:210px;vertical-align:middle;">
          <div class="receipt-badge">
            <div class="lbl">Salary Payment Receipt</div>
            <div class="val">' . e($receipt['receipt_number']) . '</div>
          </div>
        </td>
      </tr>
    </table>
  </div>

  <div class="body-wrap">
    <div class="section-title">Employee Details</div>
    <table class="info-grid">
      <tr>
        <td><div class="info-label">Employee Name</div><div class="info-val">' . e($receipt['employee_name_snapshot']) . '</div></td>
        <td><div class="info-label">Employee ID</div><div class="info-val">' . e($receipt['employee_code_snapshot']) . '</div></td>
      </tr>
      <tr>
        <td style="border-bottom:none;"><div class="info-label">Department &amp; Designation</div><div class="info-val">' . e(($receipt['department_snapshot'] ?: 'Unassigned') . ' — ' . ($receipt['designation_snapshot'] ?: 'Staff')) . '</div></td>
        <td style="border-bottom:none;"><div class="info-label">Registered Email</div><div class="info-val">' . e($receipt['email_snapshot'] ?: '—') . '</div></td>
      </tr>
    </table>

    <div class="section-title">Payment Transaction Details</div>
    <table class="info-grid">
      <tr>
        <td><div class="info-label">Payment Receipt Number</div><div class="info-val">' . e($receipt['receipt_number']) . '</div></td>
        <td><div class="info-label">Payroll Month</div><div class="info-val">' . e($period) . '</div></td>
      </tr>
      <tr>
        <td><div class="info-label">Payment Date</div><div class="info-val">' . e(formatDate($receipt['payment_date'])) . '</div></td>
        <td><div class="info-label">Payment Method</div><div class="info-val">' . e($receipt['payment_method']) . '</div></td>
      </tr>
      <tr>
        <td style="border-bottom:none;"><div class="info-label">Transaction Reference Number</div><div class="info-val">' . e($receipt['transaction_reference']) . '</div></td>
        <td style="border-bottom:none;"><div class="info-label">Payment Status</div><div class="info-val">' . e($receipt['payment_status']) . '</div></td>
      </tr>
    </table>

    <table class="cols-table">
      <tr>
        <td class="col">
          <table class="fin-table">
            <thead><tr><th>Salary Earnings</th><th class="amt">Amount</th></tr></thead>
            <tbody>
              <tr><td>Basic Salary</td><td class="amt">' . e($fmt($receipt['basic_salary'])) . '</td></tr>
              <tr><td>Allowances</td><td class="amt">' . e($fmt($receipt['allowances'])) . '</td></tr>
              <tr><td>Bonus' . ($overtime > 0 ? ' &amp; Overtime' : '') . '</td><td class="amt">' . e($fmt($bonusTotal)) . '</td></tr>
              <tr class="total-row"><td>Gross Salary</td><td class="amt">' . e($fmt($receipt['gross_salary'])) . '</td></tr>
            </tbody>
          </table>
        </td>
        <td class="spacer"></td>
        <td class="col">
          <table class="fin-table">
            <thead><tr><th>Deductions</th><th class="amt">Amount</th></tr></thead>
            <tbody>
              <tr><td>Income Tax</td><td class="amt">' . e($fmt($receipt['income_tax'])) . '</td></tr>
              <tr><td>Other Deductions</td><td class="amt">' . e($fmt($receipt['other_deductions'])) . '</td></tr>
              <tr><td>&nbsp;</td><td class="amt">&nbsp;</td></tr>
              <tr class="total-row"><td>Total Deductions</td><td class="amt">' . e($fmt($receipt['total_deductions'])) . '</td></tr>
            </tbody>
          </table>
        </td>
      </tr>
    </table>

    ' . $gstReceiptHtml . '

    <div class="net-box">
      <table class="net-table">
        <tr>
          <td>
            <div class="net-label">Net Salary Paid</div>
            <div class="net-sub">Disbursed via ' . e($receipt['payment_method']) . ' &bull; Ref: ' . e($receipt['transaction_reference']) . '</div>
          </td>
          <td class="net-amount">' . e($fmt($receipt['net_salary_paid'])) . '</td>
        </tr>
      </table>
    </div>

    <table class="auth-table">
      <tr>
        <td style="width:45%;font-size:9.5px;color:#3E5A3F;">
          <strong>Receipt Generation Date:</strong><br>' . e(formatDateTime($receipt['generated_at'])) . '<br>
          <strong>Unique Receipt ID:</strong> ' . e($receipt['receipt_number']) . '
        </td>
        <td style="width:20%;text-align:center;">' . $sealSvg . '</td>
        <td style="width:35%;text-align:right;">
          <div style="height:32px;font-family:DejaVu Sans,sans-serif;font-style:italic;color:#3E5A3F;font-size:12px;">Authorized Digitally</div>
          <div class="sig-line">Authorized Company Signatory<br><span style="color:#3E5A3F;font-size:8.5px;">' . $companyName . '</span></div>
        </td>
      </tr>
    </table>

    <div class="footer-note">
      This is an official computer-generated salary payment receipt from ' . $companyName . '.
    </div>
  </div>
</body>
</html>';
}

function generatePaymentReceiptPdfBinary(array $receipt, array $company): string
{
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        if (class_exists(\Dompdf\Dompdf::class)) {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');

            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml(renderPaymentReceiptHtml($receipt, $company));
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            return (string)$dompdf->output();
        }
    }

    return buildForestLuxePaymentReceiptPdfBinary($receipt, $company);
}

function streamPaymentReceiptPdf(array $receipt, array $company): void
{
    $filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$receipt['receipt_number']) . '.pdf';
    $pdfBinary = generatePaymentReceiptPdfBinary($receipt, $company);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBinary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdfBinary;
    exit;
}

function buildForestLuxePaymentReceiptPdfBinary(array $receipt, array $company): string
{
    $esc = static function (string $text): string {
        $map = ['₹' => 'INR ', '€' => 'EUR ', '£' => 'GBP ', '¥' => 'JPY '];
        $clean = strtr($text, $map);
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $clean) ?? $clean;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    };

    $currency = (string)($company['currency_symbol'] ?? '$');
    $fmt = static fn($v): string => $currency . number_format((float)$v, 2);
    $period = monthName((int)$receipt['payroll_month']) . ' ' . (int)$receipt['payroll_year'];

    $lines = [];
    $rect = static function (float $x, float $y, float $w, float $h, string $fillHex, ?string $strokeHex = null, float $lw = 1.0) use (&$lines): void {
        $rgb = static function (string $hex): string {
            $hex = ltrim($hex, '#');
            return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
        };
        $lines[] = sprintf('q %.2F w %s rg', $lw, $rgb($fillHex));
        if ($strokeHex !== null) {
            $lines[] = sprintf('%s RG %.2F %.2F %.2F %.2F re B Q', $rgb($strokeHex), $x, $y, $w, $h);
        } else {
            $lines[] = sprintf('%.2F %.2F %.2F %.2F re f Q', $x, $y, $w, $h);
        }
    };
    $text = static function (float $x, float $y, string $str, string $font = 'F1', float $size = 10.0, string $hex = '1F2A1F') use (&$lines, $esc): void {
        $hex = ltrim($hex, '#');
        $lines[] = sprintf('BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET', $font, $size, hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255, $x, $y, $esc($str));
    };

    $rect(36, 48, 523, 746, 'FFFFFF', 'D9C7A3', 1.2);
    $rect(36, 704, 523, 90, '1F2A1F');
    $rect(36, 701, 523, 3, 'B08D57');
    $text(54, 756, (string)($receipt['company_name_snapshot'] ?: 'Verdant Luxe Enterprises'), 'F2', 17, 'F5F4EF');
    $text(54, 736, 'SALARY PAYMENT RECEIPT: ' . (string)$receipt['receipt_number'], 'F2', 10, 'D9C7A3');
    $text(54, 668, 'Employee: ' . (string)$receipt['employee_name_snapshot'] . ' (' . (string)$receipt['employee_code_snapshot'] . ')', 'F2', 11, '1F2A1F');
    $text(54, 648, 'Department: ' . (string)($receipt['department_snapshot'] ?: 'Unassigned') . ' | Email: ' . (string)($receipt['email_snapshot'] ?: '-'), 'F1', 9.5, '3E5A3F');
    $text(54, 624, 'Period: ' . $period . ' | Date: ' . formatDate($receipt['payment_date']) . ' | Method: ' . (string)$receipt['payment_method'], 'F1', 9.5, '1F2A1F');
    $text(54, 604, 'Transaction Ref: ' . (string)$receipt['transaction_reference'] . ' | Status: ' . (string)$receipt['payment_status'], 'F2', 9.5, '1F2A1F');
    $text(54, 560, 'Gross Salary: ' . $fmt($receipt['gross_salary']) . ' | Total Deductions: ' . $fmt($receipt['total_deductions']), 'F1', 10, '1F2A1F');
    $rect(54, 490, 487, 48, '3E5A3F', 'B08D57', 1.2);
    $text(70, 510, 'NET SALARY PAID: ' . $fmt($receipt['net_salary_paid']), 'F2', 14, 'FFFFFF');
    $text(54, 120, 'Generated: ' . formatDateTime($receipt['generated_at']) . ' | Authorized Company Signatory', 'F1', 9, '3E5A3F');

    $stream = implode("\n", $lines);
    $objects = [
        1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        2 => "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        3 => "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>\nendobj\n",
        4 => "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        5 => "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n",
        6 => "6 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream\nendobj\n",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $idx => $obj) {
        $offsets[$idx] = strlen($pdf);
        $pdf .= $obj;
    }
    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";
    return $pdf;
}
