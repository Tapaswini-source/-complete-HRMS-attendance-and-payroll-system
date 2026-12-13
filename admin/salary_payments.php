<?php
/**
 * Admin & Authorized HR Salary Payment Management Module
 * Verdant HRMS (Bank-free; supports transparent separate GST details)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'hr']);
requirePermission('can_prepare_payments');

$me = currentUser();
$isAdmin = ($me['role'] ?? '') === 'admin';
$canGenerateReceipts = $isAdmin || hasHrPermission('can_generate_receipts');

$pageTitle = 'Salary Payment Management';
$pageSubtitle = 'Review finalized payrolls, record payment transaction references, and issue PDF payment receipts';

$paymentMethods = ['NEFT', 'RTGS', 'IMPS', 'UPI', 'Bank Transfer', 'Other'];
$paymentStatuses = ['Pending', 'Processing', 'Paid', 'Failed'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'record_payment' || $action === 'update_payment') {
        $payrollId   = (int)($_POST['payroll_id'] ?? 0);
        $paymentId   = (int)($_POST['payment_id'] ?? 0);
        $payDate     = trim((string)($_POST['payment_date'] ?? ''));
        $payMethod   = in_array($_POST['payment_method'] ?? '', $paymentMethods, true) ? (string)$_POST['payment_method'] : 'Bank Transfer';
        $txRef       = trim((string)($_POST['transaction_reference'] ?? ''));
        $payStatus   = in_array($_POST['payment_status'] ?? '', $paymentStatuses, true) ? (string)$_POST['payment_status'] : 'Pending';
        $remarks     = trim((string)($_POST['payment_remarks'] ?? ''));
        $confirmPaid = isset($_POST['confirm_payment']) && $_POST['confirm_payment'] === '1';

        if ($payrollId <= 0 && $paymentId <= 0) {
            setFlash('danger', 'Please select a finalized payroll record.');
            redirect('admin/salary_payments.php');
        }

        if ($payDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) {
            $payDate = date('Y-m-d');
        }

        if ($payStatus === 'Paid') {
            if (!$canGenerateReceipts) {
                setFlash('danger', 'Your HR permissions allow preparing payments, but confirming Paid status and generating payment receipts requires receipt generation permission or Admin.');
                redirect('admin/salary_payments.php?payroll_id=' . $payrollId);
            }
            if (!$confirmPaid) {
                setFlash('danger', 'Payment cannot be marked as Paid without checking the explicit payment confirmation box.');
                redirect('admin/salary_payments.php?payroll_id=' . $payrollId);
            }
            if (strlen($txRef) < 4) {
                setFlash('danger', 'A valid Transaction / Reference Number (at least 4 characters) is required before marking a payment as Paid.');
                redirect('admin/salary_payments.php?payroll_id=' . $payrollId);
            }
        }

        $pdo->beginTransaction();
        try {
            if ($paymentId > 0 && $action === 'update_payment') {
                $spLock = $pdo->prepare('SELECT * FROM salary_payments WHERE payment_id = ? FOR UPDATE');
                $spLock->execute([$paymentId]);
                $existingSp = $spLock->fetch();
                if (!$existingSp) {
                    throw new RuntimeException('Payment record not found.');
                }
                if ($existingSp['payment_status'] === 'Paid') {
                    throw new RuntimeException('Duplicate or post-completion modification prevented: this payment is already marked Paid and locked.');
                }
                $payrollId = (int)$existingSp['payroll_id'];
            } else {
                $existingSp = null;
            }

            $pStmt = $pdo->prepare(
                'SELECT p.*, e.user_id AS emp_user_id, e.full_name, e.employee_code, e.designation,
                        d.name AS department_name, u.email AS emp_email
                 FROM payroll p
                 JOIN employees e ON e.id = p.employee_id
                 LEFT JOIN departments d ON d.id = e.department_id
                 JOIN users u ON u.id = e.user_id
                 WHERE p.id = ? FOR UPDATE'
            );
            $pStmt->execute([$payrollId]);
            $pRow = $pStmt->fetch();
            if (!$pRow) {
                throw new RuntimeException('Selected payroll record does not exist.');
            }
            if ($pRow['status'] === 'Draft') {
                throw new RuntimeException('Draft payrolls cannot be paid. Finalize the payroll first in Payroll Management.');
            }
            if (!$isAdmin && (int)$pRow['employee_id'] === (int)($me['employee_id'] ?? 0)) {
                throw new RuntimeException('HR users cannot process or confirm salary payments for their own payroll record.');
            }

            if ($action === 'record_payment') {
                $dupStmt = $pdo->prepare('SELECT payment_id, payment_status, payment_receipt_number FROM salary_payments WHERE payroll_id = ? FOR UPDATE');
                $dupStmt->execute([$payrollId]);
                $dupRow = $dupStmt->fetch();
                if ($dupRow) {
                    throw new RuntimeException(
                        'Duplicate payment prevented: a payment record (#' . (int)$dupRow['payment_id'] . ' - ' . $dupRow['payment_status'] . ') already exists for this payroll. Update the pending record below if needed.'
                    );
                }
            }

            $periodLabel = monthName((int)$pRow['payroll_month']) . ' ' . (int)$pRow['payroll_year'];
            $receiptNumber = $existingSp['payment_receipt_number'] ?? null;
            if (empty($receiptNumber)) {
                $receiptNumber = generateNextPaymentReceiptNumber($pdo, (int)$pRow['payroll_month'], (int)$pRow['payroll_year'], (int)$pRow['employee_id']);
            }

            if ($action === 'update_payment' && $existingSp) {
                $updSp = $pdo->prepare(
                    'UPDATE salary_payments
                     SET payment_receipt_number = ?, amount = ?, payment_date = ?, payment_method = ?,
                         transaction_reference = ?, payment_status = ?, payment_remarks = ?, processed_by = ?
                     WHERE payment_id = ?'
                );
                $updSp->execute([
                    $receiptNumber,
                    $pRow['net_salary'],
                    $payDate,
                    $payMethod,
                    $txRef !== '' ? $txRef : null,
                    $payStatus,
                    $remarks !== '' ? $remarks : null,
                    (int)$me['id'],
                    (int)$existingSp['payment_id'],
                ]);
                $savedPaymentId = (int)$existingSp['payment_id'];
            } else {
                $insSp = $pdo->prepare(
                    'INSERT INTO salary_payments
                     (payroll_id, employee_id, payment_receipt_number, amount, payment_date, payment_method,
                      transaction_reference, payment_status, payment_remarks, processed_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insSp->execute([
                    $payrollId,
                    (int)$pRow['employee_id'],
                    $receiptNumber,
                    $pRow['net_salary'],
                    $payDate,
                    $payMethod,
                    $txRef !== '' ? $txRef : null,
                    $payStatus,
                    $remarks !== '' ? $remarks : null,
                    (int)$me['id'],
                ]);
                $savedPaymentId = (int)$pdo->lastInsertId();
            }

            if ($payStatus === 'Paid') {
                $pdo->prepare("UPDATE payroll SET status = 'Paid', payment_date = ?, payment_reference = ? WHERE id = ?")
                    ->execute([$payDate, $txRef, $payrollId]);
                $pdo->prepare("UPDATE payslips SET payment_date = ?, payment_status_snapshot = 'Paid', payment_reference_snapshot = ? WHERE payroll_id = ?")
                    ->execute([$payDate, $txRef, $payrollId]);

                $otherDedSnap = round(max(0.0, (float)$pRow['total_deductions'] - (float)$pRow['tax_deduction']), 2);
                $companyContactSnap = trim((string)($companySettings['company_email'] ?? '') . ' | ' . (string)($companySettings['company_phone'] ?? ''), ' |');

                $rcCheck = $pdo->prepare('SELECT id FROM payment_receipts WHERE payment_id = ? LIMIT 1');
                $rcCheck->execute([$savedPaymentId]);
                $existingReceiptId = (int)$rcCheck->fetchColumn();

                if ($existingReceiptId === 0) {
                    $insRc = $pdo->prepare(
                        'INSERT INTO payment_receipts
                         (payment_id, payroll_id, employee_id, receipt_number,
                          company_name_snapshot, company_address_snapshot, company_contact_snapshot,
                          employee_name_snapshot, employee_code_snapshot, department_snapshot, designation_snapshot, email_snapshot,
                          payroll_month, payroll_year, payment_date, payment_method, transaction_reference, payment_status,
                          basic_salary, allowances, bonus, overtime_pay, gross_salary, income_tax, other_deductions, total_deductions, net_salary_paid,
                          gst_taxable_item, gst_taxable_amount, gst_rate, gst_amount, generated_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $insRc->execute([
                        $savedPaymentId,
                        $payrollId,
                        (int)$pRow['employee_id'],
                        $receiptNumber,
                        (string)($companySettings['company_name'] ?? 'Verdant Luxe Enterprises'),
                        (string)($companySettings['company_address'] ?? ''),
                        $companyContactSnap,
                        $pRow['full_name'],
                        $pRow['employee_code'],
                        $pRow['department_name'] ?? 'Unassigned',
                        $pRow['designation'] ?? 'Staff',
                        $pRow['emp_email'],
                        (int)$pRow['payroll_month'],
                        (int)$pRow['payroll_year'],
                        $payDate,
                        $payMethod,
                        $txRef,
                        'Paid',
                        $pRow['basic_salary'],
                        $pRow['allowances'],
                        $pRow['bonus'],
                        $pRow['overtime_pay'] ?? 0,
                        $pRow['gross_salary'],
                        $pRow['tax_deduction'],
                        $otherDedSnap,
                        $pRow['total_deductions'],
                        $pRow['net_salary'],
                        $pRow['gst_taxable_item'] ?? null,
                        (float)($pRow['gst_taxable_amount'] ?? 0),
                        (float)($pRow['gst_rate'] ?? 0),
                        (float)($pRow['gst_amount'] ?? 0),
                        (int)$me['id'],
                    ]);
                    $receiptId = (int)$pdo->lastInsertId();
                } else {
                    $receiptId = $existingReceiptId;
                }

                addNotification(
                    $pdo,
                    (int)$pRow['emp_user_id'],
                    'Payment Successfully Recorded',
                    "Your salary of " . formatMoney($pRow['net_salary']) . " for $periodLabel was paid via $payMethod on $payDate (Ref: $txRef).",
                    'employee/payments.php'
                );
                addNotification(
                    $pdo,
                    (int)$pRow['emp_user_id'],
                    'New Payment Receipt Available',
                    "Payment receipt $receiptNumber for $periodLabel is ready to view and download as PDF.",
                    'employee/receipt_view.php?id=' . $receiptId
                );

                logAudit(
                    $pdo,
                    (int)$me['id'],
                    'SALARY_PAYMENT_PAID_AND_RECEIPT_ISSUED',
                    'salary_payments',
                    $savedPaymentId,
                    "Recorded Paid salary payment for {$pRow['full_name']} ({$pRow['employee_code']}) [$periodLabel], Method: $payMethod, Ref: $txRef, Receipt: $receiptNumber"
                );
                setFlash('success', "Salary payment confirmed as Paid for {$pRow['full_name']} ($periodLabel) and payment receipt $receiptNumber generated.");
            } elseif ($payStatus === 'Failed') {
                addNotification(
                    $pdo,
                    (int)$pRow['emp_user_id'],
                    'Salary Payment Failed',
                    "Your salary payment attempt for $periodLabel failed ($payMethod). HR/Admin is reviewing and will retry.",
                    'employee/payments.php'
                );
                notifyHrAndAdmins(
                    $pdo,
                    'Salary Payment Failed',
                    "Salary payment #{$savedPaymentId} for {$pRow['full_name']} ({$pRow['employee_code']}, $periodLabel) was marked Failed.",
                    'admin/salary_payments.php?payroll_id=' . $payrollId,
                    'can_prepare_payments'
                );
                logAudit(
                    $pdo,
                    (int)$me['id'],
                    'SALARY_PAYMENT_FAILED',
                    'salary_payments',
                    $savedPaymentId,
                    "Marked salary payment as Failed for {$pRow['full_name']} [$periodLabel]. Remarks: $remarks"
                );
                setFlash('warning', "Salary payment for {$pRow['full_name']} recorded with status Failed. Notifications sent.");
            } else {
                logAudit(
                    $pdo,
                    (int)$me['id'],
                    'SALARY_PAYMENT_PREPARED',
                    'salary_payments',
                    $savedPaymentId,
                    "Saved $payStatus salary payment record for {$pRow['full_name']} [$periodLabel] via $payMethod."
                );
                setFlash('success', "Salary payment record saved as $payStatus for {$pRow['full_name']}. Receipt will be generated once marked Paid.");
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/salary_payments.php?payroll_id=' . $payrollId);
    }
}

$filterMonth  = (int)($_GET['month'] ?? 0);
$filterEmp    = (int)($_GET['employee_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? ''));

$finalizedPayrolls = $pdo->query(
    "SELECT p.id, p.employee_id, p.payroll_month, p.payroll_year, p.gross_salary, p.total_deductions, p.net_salary, p.status AS payroll_status,
            e.employee_code, e.full_name, d.name AS department_name,
            sp.payment_id, sp.payment_status, sp.payment_receipt_number,
            pr.id AS receipt_id
     FROM payroll p
     JOIN employees e ON e.id = p.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN salary_payments sp ON sp.payroll_id = p.id
     LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id
     WHERE p.status IN ('Finalized', 'Paid')
     ORDER BY (sp.payment_status IS NULL OR sp.payment_status != 'Paid') DESC, p.payroll_year DESC, p.payroll_month DESC, e.full_name ASC"
)->fetchAll();

$selectedPayrollId = (int)($_GET['payroll_id'] ?? 0);
if ($selectedPayrollId <= 0 && !empty($finalizedPayrolls)) {
    foreach ($finalizedPayrolls as $fp) {
        if (($fp['payment_status'] ?? '') !== 'Paid') {
            $selectedPayrollId = (int)$fp['id'];
            break;
        }
    }
    if ($selectedPayrollId <= 0) {
        $selectedPayrollId = (int)$finalizedPayrolls[0]['id'];
    }
}

$selectedPayroll = null;
$existingPayment = null;
if ($selectedPayrollId > 0) {
    $selStmt = $pdo->prepare(
        "SELECT p.*, e.employee_code, e.full_name, e.designation, d.name AS department_name, u.email AS emp_email,
                ps.id AS payslip_id, ps.payslip_number
         FROM payroll p
         JOIN employees e ON e.id = p.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         JOIN users u ON u.id = e.user_id
         LEFT JOIN payslips ps ON ps.payroll_id = p.id
         WHERE p.id = ? AND p.status IN ('Finalized', 'Paid') LIMIT 1"
    );
    $selStmt->execute([$selectedPayrollId]);
    $selectedPayroll = $selStmt->fetch();

    if ($selectedPayroll) {
        $spStmt = $pdo->prepare('SELECT sp.*, pr.id AS receipt_id FROM salary_payments sp LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id WHERE sp.payroll_id = ? LIMIT 1');
        $spStmt->execute([$selectedPayrollId]);
        $existingPayment = $spStmt->fetch() ?: null;
    }
}

$histWhere = [];
$histParams = [];
if ($filterMonth > 0) {
    $histWhere[] = 'p.payroll_month = ?';
    $histParams[] = $filterMonth;
}
if ($filterEmp > 0) {
    $histWhere[] = 'sp.employee_id = ?';
    $histParams[] = $filterEmp;
}
if ($filterStatus !== '' && in_array($filterStatus, $paymentStatuses, true)) {
    $histWhere[] = 'sp.payment_status = ?';
    $histParams[] = $filterStatus;
}
$histSqlWhere = $histWhere ? ('WHERE ' . implode(' AND ', $histWhere)) : '';

$histStmt = $pdo->prepare(
    "SELECT sp.*, p.payroll_month, p.payroll_year, p.gross_salary, p.total_deductions, p.net_salary,
            e.employee_code, e.full_name, d.name AS department_name,
            pr.id AS receipt_id, ps.id AS payslip_id
     FROM salary_payments sp
     JOIN payroll p ON p.id = sp.payroll_id
     JOIN employees e ON e.id = sp.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id
     LEFT JOIN payslips ps ON ps.payroll_id = p.id
     $histSqlWhere
     ORDER BY sp.updated_at DESC, sp.payment_id DESC"
);
$histStmt->execute($histParams);
$paymentHistory = $histStmt->fetchAll();

$empFilterList = $pdo->query('SELECT id, employee_code, full_name FROM employees ORDER BY full_name ASC')->fetchAll();

$summaryRow = $pdo->query(
    "SELECT
        SUM(CASE WHEN payment_status = 'Paid' THEN 1 ELSE 0 END) AS paid_cnt,
        SUM(CASE WHEN payment_status IN ('Pending','Processing') THEN 1 ELSE 0 END) AS open_cnt,
        SUM(CASE WHEN payment_status = 'Failed' THEN 1 ELSE 0 END) AS failed_cnt,
        COALESCE(SUM(CASE WHEN payment_status = 'Paid' THEN amount ELSE 0 END), 0) AS total_disbursed
     FROM salary_payments"
)->fetch();

$awaitingPayCount = 0;
foreach ($finalizedPayrolls as $fp) {
    if (($fp['payment_status'] ?? '') !== 'Paid') {
        $awaitingPayCount++;
    }
}

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 mb-4">
  <div class="col-6 col-xl-3">
    <div class="stat-card card-accent-green">
      <div class="stat-label">Awaiting / Open Payrolls</div>
      <div class="stat-value"><?= $awaitingPayCount ?></div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card card-accent-sage">
      <div class="stat-label">Completed Payments</div>
      <div class="stat-value"><?= (int)($summaryRow['paid_cnt'] ?? 0) ?></div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card card-accent-gold">
      <div class="stat-label">Total Disbursed</div>
      <div class="stat-value"><?= e(formatMoney($summaryRow['total_disbursed'] ?? 0)) ?></div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card card-accent-champagne">
      <div class="stat-label">Failed Attempts</div>
      <div class="stat-value"><?= (int)($summaryRow['failed_cnt'] ?? 0) ?></div>
    </div>
  </div>
</div>

<div class="row g-4 mb-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="card-header">
        <i class="bi bi-file-earmark-check me-2 text-accent"></i>1. Select Finalized Payroll
      </div>
      <div class="card-body">
        <form method="get" class="mb-3">
          <label class="form-label">Finalized Payroll Record</label>
          <select name="payroll_id" class="form-select" onchange="this.form.submit()">
            <?php if (!$finalizedPayrolls): ?>
              <option value="0">No finalized payrolls available</option>
            <?php endif; ?>
            <?php foreach ($finalizedPayrolls as $fp): ?>
              <?php
                $pState = $fp['payment_status'] ? ('Payment: ' . $fp['payment_status']) : 'Unpaid / Awaiting Confirmation';
                $label = $fp['full_name'] . ' (' . $fp['employee_code'] . ') — ' . monthName((int)$fp['payroll_month']) . ' ' . (int)$fp['payroll_year'] . ' [' . formatMoney($fp['net_salary']) . ' | ' . $pState . ']';
              ?>
              <option value="<?= (int)$fp['id'] ?>" <?= (int)$fp['id'] === $selectedPayrollId ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </form>

        <?php if ($selectedPayroll): ?>
          <div class="p-3 rounded-3 mb-3" style="background:var(--warm-white);border:1px solid var(--border-color);">
            <div class="d-flex justify-content-between align-items-start mb-2">
              <div>
                <div class="fw-bold"><?= e($selectedPayroll['full_name']) ?></div>
                <div class="small text-secondary-luxe"><?= e($selectedPayroll['employee_code']) ?> &bull; <?= e($selectedPayroll['department_name'] ?? 'Unassigned') ?> &bull; <?= e($selectedPayroll['designation'] ?? 'Staff') ?></div>
                <div class="small text-muted"><?= e($selectedPayroll['emp_email']) ?></div>
              </div>
              <span class="badge <?= e(statusBadgeClass((string)$selectedPayroll['status'])) ?>"><?= e($selectedPayroll['status']) ?></span>
            </div>
            <hr class="my-2">
            <div class="row g-2 small">
              <div class="col-4">
                <span class="text-muted d-block">Gross Salary</span>
                <strong><?= e(formatMoney($selectedPayroll['gross_salary'])) ?></strong>
              </div>
              <div class="col-4">
                <span class="text-muted d-block">Deductions</span>
                <strong class="text-danger"><?= e(formatMoney($selectedPayroll['total_deductions'])) ?></strong>
              </div>
              <div class="col-4">
                <span class="text-muted d-block">Net Payable</span>
                <strong class="text-success fs-6"><?= e(formatMoney($selectedPayroll['net_salary'])) ?></strong>
              </div>
            </div>
          </div>

          <?php if ((float)($selectedPayroll['gst_amount'] ?? 0) > 0): ?>
            <div class="p-3 rounded-3 small" style="background:#FFFFFF;border:1px solid var(--border-color);">
              <strong class="text-uppercase d-block mb-1"><i class="bi bi-receipt me-1 text-accent"></i>Separate Applicable GST Details</strong>
              <div><strong>Taxable Item:</strong> <?= e($selectedPayroll['gst_taxable_item']) ?></div>
              <div><strong>Taxable Base:</strong> <?= e(formatMoney($selectedPayroll['gst_taxable_amount'])) ?> @ <?= number_format((float)$selectedPayroll['gst_rate'], 2) ?>%</div>
              <div><strong>GST Amount:</strong> <?= e(formatMoney($selectedPayroll['gst_amount'])) ?> <span class="text-muted">(Not deducted from employee net salary)</span></div>
            </div>
          <?php endif; ?>

          <?php if ($isAdmin): ?>
            <div class="mt-3">
              <a href="<?= e(url('admin/salary_payment_emails.php?payroll_id=' . (int)$selectedPayroll['id'])) ?>" class="btn btn-sm btn-luxe-gold w-100">
                <i class="bi bi-envelope-paper-fill me-1"></i> Open in Salary Payment Email Management
              </a>
            </div>
          <?php endif; ?>
        <?php else: ?>
          <div class="text-muted py-4 text-center">No finalized payrolls available. Finalize a payroll first.</div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-credit-card-2-front me-2 text-accent"></i>2. Record &amp; Confirm Salary Payment</span>
        <?php if ($existingPayment): ?>
          <span class="badge <?= e(statusBadgeClass((string)$existingPayment['payment_status'])) ?>">Existing: <?= e($existingPayment['payment_status']) ?></span>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!$selectedPayroll): ?>
          <p class="text-muted mb-0">Select a finalized payroll on the left to prepare or confirm salary payment.</p>
        <?php elseif (!$isAdmin && (int)$selectedPayroll['employee_id'] === (int)($me['employee_id'] ?? 0)): ?>
          <div class="alert alert-warning mb-0">
            <i class="bi bi-shield-exclamation me-1"></i> For separation of duties, HR users cannot process or confirm their own salary payment. An Admin must process this payment.
          </div>
        <?php elseif ($existingPayment && $existingPayment['payment_status'] === 'Paid'): ?>
          <div class="alert alert-success border-luxe mb-3">
            <h6 class="fw-bold mb-1"><i class="bi bi-check-circle-fill me-1"></i> Payment Completed &amp; Locked</h6>
            <div class="small">
              Receipt Number: <strong><?= e($existingPayment['payment_receipt_number']) ?></strong><br>
              Amount Paid: <strong><?= e(formatMoney($existingPayment['amount'])) ?></strong> on <?= e(formatDate($existingPayment['payment_date'])) ?> via <?= e($existingPayment['payment_method']) ?><br>
              Transaction Reference: <code><?= e($existingPayment['transaction_reference']) ?></code>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2">
            <?php if (!empty($existingPayment['receipt_id'])): ?>
              <a href="<?= e(url('admin/receipt_view.php?id=' . (int)$existingPayment['receipt_id'])) ?>" class="btn btn-luxe-primary">
                <i class="bi bi-receipt me-1"></i> View Payment Receipt
              </a>
              <a href="<?= e(url('admin/receipt_pdf.php?id=' . (int)$existingPayment['receipt_id'])) ?>" class="btn btn-luxe-secondary">
                <i class="bi bi-file-earmark-pdf me-1"></i> Download Receipt PDF
              </a>
            <?php endif; ?>
            <?php if (!empty($selectedPayroll['payslip_id'])): ?>
              <a href="<?= e(url('admin/payslip_view.php?id=' . (int)$selectedPayroll['payslip_id'])) ?>" class="btn btn-luxe-outline">
                <i class="bi bi-file-text me-1"></i> View Payslip
              </a>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <?php
            $isUpdateMode = $existingPayment !== null;
            $curDate = $existingPayment['payment_date'] ?? date('Y-m-d');
            $curMethod = $existingPayment['payment_method'] ?? 'NEFT';
            $curRef = $existingPayment['transaction_reference'] ?? '';
            $curStatus = $existingPayment['payment_status'] ?? 'Pending';
            $curRemarks = $existingPayment['payment_remarks'] ?? '';
          ?>
          <form method="post" class="row g-3" id="salaryPaymentForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $isUpdateMode ? 'update_payment' : 'record_payment' ?>">
            <input type="hidden" name="payroll_id" value="<?= (int)$selectedPayroll['id'] ?>">
            <?php if ($isUpdateMode): ?>
              <input type="hidden" name="payment_id" value="<?= (int)$existingPayment['payment_id'] ?>">
            <?php endif; ?>

            <div class="col-md-4">
              <label class="form-label">Payable Amount</label>
              <input type="text" class="form-control fw-bold" value="<?= e(formatMoney($selectedPayroll['net_salary'])) ?>" readonly>
            </div>
            <div class="col-md-4">
              <label class="form-label">Payment Date <span class="text-danger">*</span></label>
              <input type="date" name="payment_date" class="form-control" value="<?= e($curDate) ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Payment Method <span class="text-danger">*</span></label>
              <select name="payment_method" class="form-select" required>
                <?php foreach ($paymentMethods as $pm): ?>
                  <option value="<?= e($pm) ?>" <?= $curMethod === $pm ? 'selected' : '' ?>><?= e($pm) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label">Transaction / Reference Number</label>
              <input type="text" name="transaction_reference" id="txRefInput" class="form-control" value="<?= e($curRef) ?>" maxlength="120" placeholder="Required before marking Paid (e.g. UTR98234122)">
            </div>
            <div class="col-md-6">
              <label class="form-label">Payment Status <span class="text-danger">*</span></label>
              <select name="payment_status" id="paymentStatusSelect" class="form-select" required>
                <?php foreach ($paymentStatuses as $ps): ?>
                  <?php if ($ps === 'Paid' && !$canGenerateReceipts) continue; ?>
                  <option value="<?= e($ps) ?>" <?= $curStatus === $ps ? 'selected' : '' ?>><?= e($ps) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-12">
              <label class="form-label">Payment Remarks</label>
              <textarea name="payment_remarks" class="form-control" rows="2" placeholder="Payment batch ID, settlement notes, or failure reason..."><?= e($curRemarks) ?></textarea>
            </div>

            <?php if ($canGenerateReceipts): ?>
              <div class="col-12">
                <div class="form-check p-3 rounded-3" style="background:var(--warm-white);border:1px solid var(--border-color);">
                  <input class="form-check-input ms-0 me-2" type="checkbox" name="confirm_payment" value="1" id="confirmPaidChk">
                  <label class="form-check-label fw-semibold" for="confirmPaidChk">
                    I confirm the payment transfer has been completed and the transaction reference above is accurate (required to mark status as Paid &amp; issue Receipt PDF).
                  </label>
                </div>
              </div>
            <?php endif; ?>

            <div class="col-12 d-flex justify-content-end gap-2">
              <button type="submit" class="btn btn-luxe-primary">
                <i class="bi bi-check2-circle me-1"></i> <?= $isUpdateMode ? 'Update Payment & Generate Receipt' : 'Save Payment Record' ?>
              </button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span><i class="bi bi-clock-history me-2 text-accent"></i>Salary Payment History &amp; Receipts</span>
    <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
      <select name="employee_id" class="form-select form-select-sm" style="width:auto;">
        <option value="0">All Employees</option>
        <?php foreach ($empFilterList as $ef): ?>
          <option value="<?= (int)$ef['id'] ?>" <?= $filterEmp === (int)$ef['id'] ? 'selected' : '' ?>><?= e($ef['full_name']) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="month" class="form-select form-select-sm" style="width:auto;">
        <option value="0">All Months</option>
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= $filterMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
        <?php endfor; ?>
      </select>
      <select name="status" class="form-select form-select-sm" style="width:auto;">
        <option value="">All Statuses</option>
        <?php foreach ($paymentStatuses as $ps): ?>
          <option value="<?= e($ps) ?>" <?= $filterStatus === $ps ? 'selected' : '' ?>><?= e($ps) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-sm btn-luxe-outline" type="submit">Filter</button>
    </form>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table luxe-table align-middle mb-0">
        <thead>
          <tr>
            <th>Receipt #</th>
            <th>Employee</th>
            <th>Payroll Period</th>
            <th>Net Salary</th>
            <th>Method</th>
            <th>Payment Date</th>
            <th>Transaction Ref</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$paymentHistory): ?>
            <tr><td colspan="9" class="text-center text-muted py-4">No salary payment records found.</td></tr>
          <?php else: ?>
            <?php foreach ($paymentHistory as $ph): ?>
              <tr>
                <td><strong><?= e($ph['payment_receipt_number'] ?: '—') ?></strong></td>
                <td>
                  <strong><?= e($ph['full_name']) ?></strong>
                  <div class="small text-muted"><?= e($ph['employee_code']) ?> &bull; <?= e($ph['department_name'] ?? 'Unassigned') ?></div>
                </td>
                <td><?= e(monthName((int)$ph['payroll_month']) . ' ' . (int)$ph['payroll_year']) ?></td>
                <td class="fw-bold text-success"><?= e(formatMoney($ph['amount'])) ?></td>
                <td><span class="badge badge-luxe-champagne"><?= e($ph['payment_method']) ?></span></td>
                <td><?= e(formatDate($ph['payment_date'])) ?></td>
                <td><code><?= e($ph['transaction_reference'] ?: '—') ?></code></td>
                <td><span class="badge <?= e(statusBadgeClass((string)$ph['payment_status'])) ?>"><?= e($ph['payment_status']) ?></span></td>
                <td>
                  <div class="d-flex gap-1">
                    <?php if (!empty($ph['receipt_id'])): ?>
                      <a href="<?= e(url('admin/receipt_view.php?id=' . (int)$ph['receipt_id'])) ?>" class="btn btn-sm btn-luxe-outline" title="View Receipt"><i class="bi bi-eye"></i></a>
                      <a href="<?= e(url('admin/receipt_pdf.php?id=' . (int)$ph['receipt_id'])) ?>" class="btn btn-sm btn-luxe-secondary" title="Download PDF"><i class="bi bi-file-earmark-pdf"></i></a>
                    <?php else: ?>
                      <a href="<?= e(url('admin/salary_payments.php?payroll_id=' . (int)$ph['payroll_id'])) ?>" class="btn btn-sm btn-luxe-primary">Manage</a>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
