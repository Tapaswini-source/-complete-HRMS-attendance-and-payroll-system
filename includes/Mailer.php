<?php
/**
 * Payslip & Salary Payment Email Delivery Service (PHPMailer + SMTP)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/mail.php';
require_once __DIR__ . '/PdfGenerator.php';

function ensurePhpmailerLoaded(): array
{
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return ['ok' => false, 'error' => 'PHPMailer dependencies are missing (vendor/autoload.php not found). Run composer install in the project root.'];
    }
    require_once $autoload;
    if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
        return ['ok' => false, 'error' => 'PHPMailer class was not found in vendor/. Run composer install to restore dependencies.'];
    }
    return ['ok' => true, 'error' => ''];
}

function configurePhpmailerSmtp(\PHPMailer\PHPMailer\PHPMailer $mail, array $smtp, int $timeoutSec = 15): void
{
    $mail->isSMTP();
    $mail->Host       = $smtp['host'];
    $mail->Port       = (int)$smtp['port'];
    $mail->SMTPAuth   = true;
    $mail->Username   = $smtp['username'];
    $mail->Password   = $smtp['password'];
    $mail->Timeout    = $timeoutSec;
    $mail->CharSet    = 'UTF-8';

    if ($smtp['encryption'] === 'ssl') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    } elseif ($smtp['encryption'] === 'tls') {
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure = '';
        $mail->SMTPAutoTLS = false;
    }

    $fromEmail = filter_var($smtp['from_email'], FILTER_VALIDATE_EMAIL) ? $smtp['from_email'] : $smtp['username'];
    $mail->setFrom($fromEmail, $smtp['from_name']);
}

function classifySmtpException(Throwable $e, array $smtp): string
{
    $sanitized = redactSensitiveSmtpText($e->getMessage(), $smtp);
    error_log('Verdant HRMS SMTP diagnostic [' . $smtp['host'] . ':' . $smtp['port'] . ']: ' . $sanitized);

    $lower = strtolower($sanitized);
    if (str_contains($lower, 'pdf')) {
        return $sanitized;
    }
    if (
        str_contains($lower, 'could not authenticate')
        || str_contains($lower, 'authentication failed')
        || str_contains($lower, 'username and password not accepted')
        || str_contains($lower, '535')
        || str_contains($lower, '534')
    ) {
        return "SMTP authentication failed for '{$smtp['username']}'. Verify your SMTP username and password (or Gmail App Password) in .env or Admin Settings.";
    }
    if (
        str_contains($lower, 'starttls')
        || str_contains($lower, 'tls')
        || str_contains($lower, 'ssl')
        || str_contains($lower, 'crypto')
        || str_contains($lower, 'certificate')
        || str_contains($lower, 'handshake')
    ) {
        return "TLS/SSL encryption negotiation failed on {$smtp['host']}:{$smtp['port']} (" . strtoupper((string)$smtp['encryption']) . "). Ensure port 587 uses TLS or port 465 uses SSL.";
    }
    if (
        str_contains($lower, 'failed to connect to server')
        || str_contains($lower, 'could not connect to smtp host')
        || str_contains($lower, 'connection refused')
        || str_contains($lower, 'timed out')
        || str_contains($lower, 'php_network_getaddresses')
        || str_contains($lower, 'no such host')
    ) {
        return "Unable to connect to SMTP server '{$smtp['host']}' on port {$smtp['port']}. Check the host name, port number, and outbound firewall/network rules.";
    }

    return 'SMTP operation failed: ' . $sanitized;
}

function testSmtpConnection(array $companySettings): array
{
    $smtp = getSmtpConfig($companySettings);
    $val = validateSmtpConfiguration($smtp);
    if (!$val['ok']) {
        return ['ok' => false, 'error' => $val['error'], 'source' => $smtp['source']];
    }

    $pmCheck = ensurePhpmailerLoaded();
    if (!$pmCheck['ok']) {
        return ['ok' => false, 'error' => $pmCheck['error'], 'source' => $smtp['source']];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        configurePhpmailerSmtp($mail, $smtp, 10);

        $connected = $mail->smtpConnect();
        if (!$connected) {
            throw new RuntimeException($mail->ErrorInfo ?: 'Unable to establish SMTP connection.');
        }
        $mail->smtpClose();

        return [
            'ok'      => true,
            'message' => "SMTP connection and authentication succeeded ({$smtp['host']}:{$smtp['port']} via " . strtoupper($smtp['encryption']) . ").",
            'source'  => $smtp['source'],
        ];
    } catch (Throwable $e) {
        return [
            'ok'     => false,
            'error'  => classifySmtpException($e, $smtp),
            'source' => $smtp['source'],
        ];
    }
}

function buildPayslipEmailBody(array $payslip, array $companySettings): string
{
    $currency = (string)($companySettings['currency_symbol'] ?? '$');
    $fmt = static fn($v): string => $currency . number_format((float)$v, 2);

    $periodLabel  = monthName((int)$payslip['payroll_month']) . ' ' . (int)$payslip['payroll_year'];
    $employeeName = (string)($payslip['employee_name_snapshot'] ?: ($payslip['current_emp_name'] ?? 'Employee'));
    $employeeCode = (string)($payslip['employee_code_snapshot'] ?: ($payslip['current_emp_code'] ?? ''));

    $hra     = (float)($payslip['hra_allowance'] ?? 0);
    $travel  = (float)($payslip['travel_allowance'] ?? 0);
    $medical = (float)($payslip['medical_allowance'] ?? 0);
    $otherAl = (float)($payslip['other_allowances'] ?? 0);
    $totalAl = (float)($payslip['allowances'] ?? 0);
    if ($hra == 0.0 && $travel == 0.0 && $medical == 0.0 && $otherAl == 0.0 && $totalAl > 0.0) {
        $otherAl = $totalAl;
    }

    $pf         = (float)($payslip['provident_fund'] ?? 0);
    $pt         = (float)($payslip['professional_tax'] ?? 0);
    $empAppDed  = (float)($payslip['employee_approved_deductions'] ?? 0);
    $otherDed   = (float)($payslip['other_deductions'] ?? 0) + $empAppDed;

    $payDate   = (string)($payslip['sp_payment_date'] ?: ($payslip['payment_date'] ?? date('Y-m-d')));
    $payMethod = (string)($payslip['sp_payment_method'] ?: 'Bank Transfer / Payroll');
    $payRef    = trim((string)($payslip['sp_tx_ref'] ?: ($payslip['payment_reference'] ?: ($payslip['payment_reference_snapshot'] ?? '')))) ?: 'Not Recorded';
    $payStatus = (string)($payslip['sp_payment_status'] ?: ($payslip['payment_status_snapshot'] ?: ($payslip['payroll_status'] ?? 'Finalized')));

    $lines = [
        "Dear {$employeeName},",
        '',
        "Your salary for {$periodLabel} has been processed. Please find your official payslip PDF attached to this email.",
        '',
        'EMPLOYEE DETAILS:',
        '- Employee Name: ' . $employeeName,
        '- Employee ID: ' . $employeeCode,
        '- Payroll Month: ' . $periodLabel,
        '',
        'SALARY BREAKDOWN:',
        'Earnings:',
        '- Basic Salary: ' . $fmt($payslip['basic_salary'] ?? 0),
        '- House Rent Allowance (HRA): ' . $fmt($hra),
        '- Travel Allowance: ' . $fmt($travel),
        '- Medical Allowance: ' . $fmt($medical),
        '- Other Allowances: ' . $fmt($otherAl),
        '- Bonus: ' . $fmt($payslip['bonus'] ?? 0),
        '- Overtime: ' . $fmt($payslip['overtime_pay'] ?? 0),
        '- Total Earnings (Gross Salary): ' . $fmt($payslip['gross_salary'] ?? 0),
        '',
        'Deductions:',
        '- Income Tax: ' . $fmt($payslip['tax_deduction'] ?? 0),
        '- Provident Fund: ' . $fmt($pf),
        '- Professional Tax: ' . $fmt($pt),
        '- Unpaid Leave Deduction: ' . $fmt($payslip['unpaid_leave_deduction'] ?? 0),
        '- Other Deductions: ' . $fmt($otherDed),
        '- Total Deductions: ' . $fmt($payslip['total_deductions'] ?? 0),
    ];

    $gstAmount = (float)($payslip['gst_amount'] ?? 0);
    if ($gstAmount > 0.0) {
        $lines[] = '';
        $lines[] = 'GST INFORMATION (Displayed Separately; Not Deducted From Net Salary):';
        $lines[] = '- Applicable Taxable Item: ' . (string)($payslip['gst_taxable_item'] ?: 'Configured Taxable Item');
        $lines[] = '- Taxable Amount: ' . $fmt($payslip['gst_taxable_amount'] ?? 0);
        $lines[] = '- GST Rate: ' . number_format((float)($payslip['gst_rate'] ?? 0), 2) . '%';
        $lines[] = '- GST Amount: ' . $fmt($gstAmount);
    }

    $lines = array_merge($lines, [
        '',
        'PAYMENT SUMMARY:',
        '- Net Payable Amount: ' . $fmt($payslip['net_salary'] ?? 0),
        '- Payment Date: ' . $payDate,
        '- Payment Method: ' . $payMethod,
        '- Payment Reference: ' . $payRef,
        '- Payment Status: ' . $payStatus,
        '',
        'You can also log in to your Verdant HRMS employee dashboard to view or download your payslip.',
        '',
        'Regards,',
        'HR Department',
        'Verdant Technologies',
    ]);

    return implode("\n", $lines);
}

function sendPayslipEmailToEmployee(PDO $pdo, int $payslipId, array $companySettings, int $adminUserId, bool $isRetry = false): array
{
    return ['ok' => false, 'error' => 'Direct payslip email sending has been disabled.'];
}

function recordEmailLog(
    PDO $pdo,
    array $payslip,
    string $recipientEmail,
    string $subject,
    string $status,
    ?string $errorMessage,
    int $sentBy,
    int $retryCount
): void {
    $ins = $pdo->prepare(
        'INSERT INTO payroll_email_logs (payslip_id, payroll_id, employee_id, recipient_email, subject, delivery_status, error_message, sent_by, sent_at, retry_count)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)'
    );
    $ins->execute([
        (int)$payslip['id'],
        (int)$payslip['payroll_id'],
        (int)$payslip['employee_id'],
        $recipientEmail,
        $subject,
        $status,
        $errorMessage,
        $sentBy,
        $retryCount,
    ]);
}

function buildSalaryPaymentEmailData(array $payrollRow, array $paymentInput, array $companySettings): array
{
    $currency = (string)($companySettings['currency_symbol'] ?? '$');
    $fmt = static fn($v): string => $currency . number_format((float)$v, 2);

    $periodLabel = monthName((int)$payrollRow['payroll_month']) . ' ' . (int)$payrollRow['payroll_year'];
    $empName     = (string)($payrollRow['full_name'] ?? 'Employee');
    $empCode     = (string)($payrollRow['employee_code'] ?? '');
    $deptName    = (string)($payrollRow['department_name'] ?: 'Unassigned');
    $designation = (string)($payrollRow['designation'] ?: 'Staff');

    $hra     = (float)($payrollRow['hra_allowance'] ?? 0);
    $travel  = (float)($payrollRow['travel_allowance'] ?? 0);
    $medical = (float)($payrollRow['medical_allowance'] ?? 0);
    $otherAl = (float)($payrollRow['other_allowances'] ?? 0);
    $totalAl = (float)($payrollRow['allowances'] ?? 0);
    if ($hra == 0.0 && $travel == 0.0 && $medical == 0.0 && $otherAl == 0.0 && $totalAl > 0.0) {
        $otherAl = $totalAl;
    }

    $pf    = (float)($payrollRow['provident_fund'] ?? 0);
    $pt    = (float)($payrollRow['professional_tax'] ?? 0);
    $otherDed = (float)($payrollRow['other_deductions'] ?? 0) + (float)($payrollRow['employee_approved_deductions'] ?? 0);

    $payDate   = trim((string)($paymentInput['payment_date'] ?? '')) ?: date('Y-m-d');
    $payMethod = trim((string)($paymentInput['payment_method'] ?? '')) ?: 'Bank Transfer';
    $txRef     = trim((string)($paymentInput['transaction_reference'] ?? '')) ?: 'Not Recorded';
    $payStatus = trim((string)($paymentInput['payment_status'] ?? '')) ?: 'Pending';
    $remarks   = trim((string)($paymentInput['payment_remarks'] ?? '')) ?: 'None';

    $subject = 'Salary Payment Details – ' . $periodLabel . ' – Verdant HRMS';

    $lines = [
        "Dear {$empName},",
        '',
        "Your salary details for {$periodLabel} are provided below.",
        '',
        'EMPLOYEE DETAILS:',
        '- Employee Name: ' . $empName,
        '- Employee ID: ' . $empCode,
        '- Department: ' . $deptName,
        '- Designation: ' . $designation,
        '- Payroll Month: ' . $periodLabel,
        '',
        'SALARY BREAKDOWN:',
        '',
        'Earnings:',
        '- Basic Salary: ' . $fmt($payrollRow['basic_salary'] ?? 0),
        '- House Rent Allowance: ' . $fmt($hra),
        '- Travel Allowance: ' . $fmt($travel),
        '- Medical Allowance: ' . $fmt($medical),
        '- Other Allowances: ' . $fmt($otherAl),
        '- Bonus: ' . $fmt($payrollRow['bonus'] ?? 0),
        '- Overtime: ' . $fmt($payrollRow['overtime_pay'] ?? 0),
        '- Gross Salary: ' . $fmt($payrollRow['gross_salary'] ?? 0),
        '',
        'Deductions:',
        '- Income Tax: ' . $fmt($payrollRow['tax_deduction'] ?? 0),
        '- Provident Fund: ' . $fmt($pf),
        '- Professional Tax: ' . $fmt($pt),
        '- Unpaid Leave Deduction: ' . $fmt($payrollRow['unpaid_leave_deduction'] ?? 0),
        '- Other Deductions: ' . $fmt($otherDed),
        '- Total Deductions: ' . $fmt($payrollRow['total_deductions'] ?? 0),
    ];

    $gstAmount = (float)($payrollRow['gst_amount'] ?? 0);
    if ($gstAmount > 0.0) {
        $lines[] = '';
        $lines[] = 'GST INFORMATION:';
        $lines[] = '- Applicable Taxable Item: ' . (string)($payrollRow['gst_taxable_item'] ?: 'Configured Taxable Item');
        $lines[] = '- Taxable Amount: ' . $fmt($payrollRow['gst_taxable_amount'] ?? 0);
        $lines[] = '- GST Rate: ' . number_format((float)($payrollRow['gst_rate'] ?? 0), 2) . '%';
        $lines[] = '- GST Amount: ' . $fmt($gstAmount) . ' (Displayed separately; not deducted from net salary)';
    }

    $lines = array_merge($lines, [
        '',
        'PAYMENT DETAILS:',
        '- Net Salary Payable: ' . $fmt($payrollRow['net_salary'] ?? 0),
        '- Payment Date: ' . $payDate,
        '- Payment Method: ' . $payMethod,
        '- Transaction Reference Number: ' . $txRef,
        '- Payment Status: ' . $payStatus,
        '- Payment Remarks: ' . $remarks,
        '',
        'Regards,',
        'HR Department',
        'Verdant Technologies',
    ]);

    return [
        'subject' => $subject,
        'body'    => implode("\n", $lines),
    ];
}

function sendSalaryPaymentEmail(
    PDO $pdo,
    array $payrollRow,
    array $paymentInput,
    array $companySettings,
    int $adminUserId,
    string $requestToken = '',
    ?int $retryOfId = null
): array {
    $payrollId = (int)$payrollRow['id'];
    $employeeId = (int)$payrollRow['employee_id'];
    $recipientEmail = trim((string)($payrollRow['emp_email'] ?? ''));

    if (($payrollRow['status'] ?? '') === 'Draft') {
        return ['ok' => false, 'error' => 'Cannot send salary payment email for a Draft payroll. Finalize it first.'];
    }
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Employee does not have a valid registered email address in the database.'];
    }

    $payDate   = trim((string)($paymentInput['payment_date'] ?? '')) ?: date('Y-m-d');
    $payMethod = trim((string)($paymentInput['payment_method'] ?? '')) ?: 'NEFT';
    $txRef     = trim((string)($paymentInput['transaction_reference'] ?? ''));
    $payStatus = trim((string)($paymentInput['payment_status'] ?? '')) ?: 'Pending';
    $remarks   = trim((string)($paymentInput['payment_remarks'] ?? ''));

    if ($requestToken !== '') {
        $tokStmt = $pdo->prepare('SELECT id FROM salary_payment_emails WHERE request_token = ? LIMIT 1');
        $tokStmt->execute([$requestToken]);
        if ($tokStmt->fetch()) {
            return ['ok' => false, 'error' => 'Duplicate submission prevented: this email request was already processed.'];
        }
    }

    if ($retryOfId === null) {
        $recentDup = $pdo->prepare(
            "SELECT id, sent_at FROM salary_payment_emails
             WHERE payroll_id = ? AND delivery_status = 'Sent'
               AND payment_date = ? AND payment_method = ?
               AND COALESCE(transaction_reference, '') = ? AND payment_status = ?
               AND sent_at >= DATE_SUB(NOW(), INTERVAL 120 SECOND)
             LIMIT 1"
        );
        $recentDup->execute([$payrollId, $payDate, $payMethod, $txRef, $payStatus]);
        if ($dupRow = $recentDup->fetch()) {
            return ['ok' => false, 'error' => 'Duplicate email prevented: an identical payment email was already sent at ' . $dupRow['sent_at'] . '.'];
        }
    }

    $retryCount = 0;
    if ($retryOfId !== null) {
        $rcStmt = $pdo->prepare('SELECT COALESCE(retry_count, 0) FROM salary_payment_emails WHERE id = ? LIMIT 1');
        $rcStmt->execute([$retryOfId]);
        $retryCount = ((int)$rcStmt->fetchColumn()) + 1;
    }

    $emailData = buildSalaryPaymentEmailData($payrollRow, $paymentInput, $companySettings);
    $subject = $emailData['subject'];
    $bodyText = $emailData['body'];
    $tokenToSave = $requestToken !== '' ? $requestToken : bin2hex(random_bytes(16));

    $recordLog = static function (string $status, ?string $err) use (
        $pdo, $payrollId, $employeeId, $recipientEmail, $subject, $bodyText,
        $payDate, $payMethod, $txRef, $payStatus, $remarks, $retryOfId, $retryCount, $tokenToSave, $adminUserId
    ): int {
        $ins = $pdo->prepare(
            'INSERT INTO salary_payment_emails
             (payroll_id, employee_id, recipient_email, subject, body_text,
              payment_date, payment_method, transaction_reference, payment_status, payment_remarks,
              delivery_status, error_message, retry_of_id, retry_count, request_token, sent_by, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $ins->execute([
            $payrollId, $employeeId, $recipientEmail, $subject, $bodyText,
            $payDate, $payMethod, $txRef !== '' ? $txRef : null, $payStatus, $remarks !== '' ? $remarks : null,
            $status, $err, $retryOfId, $retryCount, $tokenToSave, $adminUserId,
        ]);
        return (int)$pdo->lastInsertId();
    };

    $pmCheck = ensurePhpmailerLoaded();
    if (!$pmCheck['ok']) {
        $err = $pmCheck['error'];
        $logId = $recordLog('Failed', $err);
        logAudit($pdo, $adminUserId, 'SALARY_PAYMENT_EMAIL_FAILED', 'salary_payment_emails', $logId, "Failed to email $recipientEmail: $err");
        return ['ok' => false, 'error' => $err, 'log_id' => $logId];
    }

    $smtp = getSmtpConfig($companySettings);
    $cfgCheck = validateSmtpConfiguration($smtp);
    if (!$cfgCheck['ok']) {
        $err = $cfgCheck['error'];
        $logId = $recordLog('Failed', $err);
        logAudit($pdo, $adminUserId, 'SALARY_PAYMENT_EMAIL_FAILED', 'salary_payment_emails', $logId, "Failed to email $recipientEmail: $err");
        return ['ok' => false, 'error' => $err, 'log_id' => $logId];
    }

    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        configurePhpmailerSmtp($mail, $smtp, 15);
        $mail->addAddress($recipientEmail, (string)($payrollRow['full_name'] ?? 'Employee'));
        $mail->Subject = $subject;
        $mail->Body    = $bodyText;
        $mail->AltBody = $bodyText;
        $mail->isHTML(false);

        $mail->send();

        $logId = $recordLog('Sent', null);
        logAudit($pdo, $adminUserId, 'SALARY_PAYMENT_EMAIL_SENT', 'salary_payment_emails', $logId, "Sent salary payment email to {$recipientEmail} (Payroll #{$payrollId}, Status reported: {$payStatus})");
        return ['ok' => true, 'message' => "Salary payment details email submitted via SMTP to {$recipientEmail}.", 'log_id' => $logId];
    } catch (Throwable $e) {
        $err = classifySmtpException($e, $smtp);
        $logId = $recordLog('Failed', $err);
        logAudit($pdo, $adminUserId, 'SALARY_PAYMENT_EMAIL_FAILED', 'salary_payment_emails', $logId, "SMTP failure for {$recipientEmail}: {$err}");
        return ['ok' => false, 'error' => $err, 'log_id' => $logId];
    }
}
