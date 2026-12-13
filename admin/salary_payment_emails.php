<?php
/**
 * Admin-Only Salary Payment Email Management
 * Preview, dispatch via PHPMailer SMTP, prevent accidental duplicates, and retry failed deliveries.
 * Managers, HR users, and Employees are strictly denied access (403).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/Mailer.php';

requireRole('admin');

$me = currentUser();
$pageTitle = 'Salary Payment Email Management';
$pageSubtitle = 'Admin-controlled preview, SMTP email dispatch, duplicate protection & retry logs';

$paymentMethods = ['NEFT', 'RTGS', 'IMPS', 'UPI', 'Bank Transfer', 'Other'];
$paymentStatuses = ['Pending', 'Processing', 'Paid', 'Failed'];

$employeesWithPay = $pdo->query(
    "SELECT DISTINCT e.id, e.employee_code, e.full_name, u.email
     FROM payroll p
     JOIN employees e ON e.id = p.employee_id
     JOIN users u ON u.id = e.user_id
     WHERE p.status IN ('Finalized', 'Paid')
     ORDER BY e.full_name ASC"
)->fetchAll();

$allFinalized = $pdo->query(
    "SELECT p.*, e.employee_code, e.full_name, e.designation, d.name AS department_name, u.email AS emp_email,
            sp.payment_date AS sp_date, sp.payment_method AS sp_method, sp.transaction_reference AS sp_ref,
            sp.payment_status AS sp_status, sp.payment_remarks AS sp_remarks
     FROM payroll p
     JOIN employees e ON e.id = p.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     JOIN users u ON u.id = e.user_id
     LEFT JOIN salary_payments sp ON sp.payroll_id = p.id
     WHERE p.status IN ('Finalized', 'Paid')
     ORDER BY p.payroll_year DESC, p.payroll_month DESC, e.full_name ASC"
)->fetchAll();

$payrollById = [];
foreach ($allFinalized as $row) {
    $payrollById[(int)$row['id']] = $row;
}

$selectedPayrollId = (int)($_POST['payroll_id'] ?? ($_GET['payroll_id'] ?? 0));
$selectedEmpId = (int)($_POST['employee_id'] ?? ($_GET['employee_id'] ?? 0));

if ($selectedPayrollId > 0 && isset($payrollById[$selectedPayrollId])) {
    $selectedEmpId = (int)$payrollById[$selectedPayrollId]['employee_id'];
} elseif ($selectedEmpId > 0) {
    foreach ($allFinalized as $row) {
        if ((int)$row['employee_id'] === $selectedEmpId) {
            $selectedPayrollId = (int)$row['id'];
            break;
        }
    }
}

if ($selectedPayrollId <= 0 && !empty($allFinalized)) {
    $selectedPayrollId = (int)$allFinalized[0]['id'];
    $selectedEmpId = (int)$allFinalized[0]['employee_id'];
}

$selectedPayroll = $payrollById[$selectedPayrollId] ?? null;

$empPayrolls = [];
if ($selectedEmpId > 0) {
    foreach ($allFinalized as $row) {
        if ((int)$row['employee_id'] === $selectedEmpId) {
            $empPayrolls[] = $row;
        }
    }
}

// Form defaults from existing salary_payment or payroll
$formInput = [
    'payment_date'          => $selectedPayroll['sp_date'] ?? ($selectedPayroll['payment_date'] ?? date('Y-m-d')),
    'payment_method'        => $selectedPayroll['sp_method'] ?? 'NEFT',
    'transaction_reference' => $selectedPayroll['sp_ref'] ?? ($selectedPayroll['payment_reference'] ?? ''),
    'payment_status'        => $selectedPayroll['sp_status'] ?? (($selectedPayroll['status'] ?? '') === 'Paid' ? 'Paid' : 'Pending'),
    'payment_remarks'       => $selectedPayroll['sp_remarks'] ?? '',
];

$emailPreview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'test_smtp_connection') {
        $testRes = testSmtpConnection($companySettings);
        logAudit(
            $pdo,
            (int)$me['id'],
            $testRes['ok'] ? 'SMTP_CONNECTION_TEST_PASSED' : 'SMTP_CONNECTION_TEST_FAILED',
            'company_settings',
            (int)$companySettings['id'],
            $testRes['ok'] ? $testRes['message'] : $testRes['error']
        );
        setFlash($testRes['ok'] ? 'success' : 'danger', $testRes['ok'] ? $testRes['message'] : $testRes['error']);
        redirect('admin/salary_payment_emails.php' . ($selectedPayrollId > 0 ? '?payroll_id=' . $selectedPayrollId : ''));
    }

    if ($action === 'retry_email') {
        $logId = (int)($_POST['email_log_id'] ?? 0);
        $lStmt = $pdo->prepare('SELECT * FROM salary_payment_emails WHERE id = ? LIMIT 1');
        $lStmt->execute([$logId]);
        $oldLog = $lStmt->fetch();

        if (!$oldLog || $oldLog['delivery_status'] !== 'Failed') {
            setFlash('danger', 'Only Failed email log entries can be retried.');
            redirect('admin/salary_payment_emails.php');
        }
        $targetPayroll = $payrollById[(int)$oldLog['payroll_id']] ?? null;
        if (!$targetPayroll) {
            setFlash('danger', 'Associated finalized payroll record was not found.');
            redirect('admin/salary_payment_emails.php');
        }

        $retryInput = [
            'payment_date'          => $oldLog['payment_date'],
            'payment_method'        => $oldLog['payment_method'],
            'transaction_reference' => $oldLog['transaction_reference'] ?? '',
            'payment_status'        => $oldLog['payment_status'],
            'payment_remarks'       => $oldLog['payment_remarks'] ?? '',
        ];
        $res = sendSalaryPaymentEmail(
            $pdo,
            $targetPayroll,
            $retryInput,
            $companySettings,
            (int)$me['id'],
            bin2hex(random_bytes(16)),
            $logId
        );
        setFlash($res['ok'] ? 'success' : 'danger', $res['ok'] ? $res['message'] : $res['error']);
        redirect('admin/salary_payment_emails.php?payroll_id=' . (int)$oldLog['payroll_id']);
    }

    if (in_array($action, ['preview_email', 'send_email'], true)) {
        if (!$selectedPayroll) {
            setFlash('danger', 'Please select a valid finalized payroll.');
            redirect('admin/salary_payment_emails.php');
        }

        $pDateRaw = trim((string)($_POST['payment_date'] ?? ''));
        $formInput = [
            'payment_date'          => preg_match('/^\d{4}-\d{2}-\d{2}$/', $pDateRaw) ? $pDateRaw : date('Y-m-d'),
            'payment_method'        => in_array($_POST['payment_method'] ?? '', $paymentMethods, true) ? (string)$_POST['payment_method'] : 'NEFT',
            'transaction_reference' => trim((string)($_POST['transaction_reference'] ?? '')),
            'payment_status'        => in_array($_POST['payment_status'] ?? '', $paymentStatuses, true) ? (string)$_POST['payment_status'] : 'Pending',
            'payment_remarks'       => trim((string)($_POST['payment_remarks'] ?? '')),
        ];

        if ($action === 'preview_email') {
            $emailPreview = buildSalaryPaymentEmailData($selectedPayroll, $formInput, $companySettings);
        } elseif ($action === 'send_email') {
            $reqToken = trim((string)($_POST['request_token'] ?? ''));
            $res = sendSalaryPaymentEmail(
                $pdo,
                $selectedPayroll,
                $formInput,
                $companySettings,
                (int)$me['id'],
                $reqToken
            );
            setFlash($res['ok'] ? 'success' : 'danger', $res['ok'] ? $res['message'] : $res['error']);
            redirect('admin/salary_payment_emails.php?payroll_id=' . (int)$selectedPayroll['id']);
        }
    }
}

if ($selectedPayroll && $emailPreview === null) {
    $emailPreview = buildSalaryPaymentEmailData($selectedPayroll, $formInput, $companySettings);
}

$requestToken = bin2hex(random_bytes(16));

$emailLogs = $pdo->query(
    "SELECT spe.*, e.employee_code, e.full_name, p.payroll_month, p.payroll_year, u.email AS sent_by_email
     FROM salary_payment_emails spe
     JOIN employees e ON e.id = spe.employee_id
     JOIN payroll p ON p.id = spe.payroll_id
     LEFT JOIN users u ON u.id = spe.sent_by
     ORDER BY spe.sent_at DESC, spe.id DESC
     LIMIT 60"
)->fetchAll();

$smtpCfg = getSmtpConfig($companySettings);
$smtpCheck = validateSmtpConfiguration($smtpCfg);
$smtpReady = $smtpCheck['ok'];

include __DIR__ . '/../includes/header.php';
?>

<div class="alert alert-luxe mb-4 d-flex flex-wrap justify-content-between align-items-center gap-2" style="background: var(--warm-white); border: 1px solid var(--muted-gold);">
  <div class="small">
    <i class="bi bi-shield-lock-fill me-1 text-accent"></i>
    <strong>Admin-Only Control &amp; Payment Separation:</strong> Sending an email communicates salary payment details to the employee's registered email address. It does <strong>not</strong> confirm or alter actual payment transfer status.
  </div>
  <div class="d-flex flex-wrap gap-2 align-items-center">
    <span class="badge-luxe <?= $smtpReady ? 'badge-luxe-success' : 'badge-luxe-gold' ?>">
      <?= $smtpReady ? 'SMTP Configured (' . e($smtpCfg['source']) . ')' : 'SMTP Setup Incomplete' ?>
    </span>
    <form method="post" class="d-inline">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="test_smtp_connection">
      <button type="submit" class="btn btn-sm btn-luxe-outline">
        <i class="bi bi-plug-fill me-1"></i> Test Email Configuration
      </button>
    </form>
  </div>
</div>

<div class="row g-4 mb-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person-lines-fill me-2 text-accent"></i>1. Select Employee &amp; Finalized Month</span>
        <a href="<?= e(url('admin/settings.php#smtp-settings')) ?>" class="btn btn-sm btn-luxe-outline">SMTP Settings</a>
      </div>
      <div class="card-body">
        <?php if (empty($allFinalized)): ?>
          <p class="text-muted mb-0">No finalized payrolls available. Finalize a payroll first in Payroll Management.</p>
        <?php else: ?>
          <form method="get" class="row g-3 mb-3">
            <div class="col-12">
              <label class="form-label">Employee</label>
              <select name="employee_id" class="form-select" onchange="this.form.submit()">
                <?php foreach ($employeesWithPay as $empOpt): ?>
                  <option value="<?= (int)$empOpt['id'] ?>" <?= (int)$empOpt['id'] === $selectedEmpId ? 'selected' : '' ?>>
                    <?= e($empOpt['full_name'] . ' (' . $empOpt['employee_code'] . ')') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label">Finalized Payroll Month</label>
              <select name="payroll_id" class="form-select" onchange="this.form.submit()">
                <?php foreach ($empPayrolls as $ep): ?>
                  <option value="<?= (int)$ep['id'] ?>" <?= (int)$ep['id'] === $selectedPayrollId ? 'selected' : '' ?>>
                    <?= e(monthName((int)$ep['payroll_month']) . ' ' . (int)$ep['payroll_year'] . ' — Net: ' . formatMoney($ep['net_salary']) . ' (' . $ep['status'] . ')') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </form>

          <?php if ($selectedPayroll): ?>
            <div class="p-3 rounded-3 mb-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
              <div class="small text-uppercase text-muted">Registered Recipient Email</div>
              <div class="fw-bold mb-2"><?= e($selectedPayroll['emp_email']) ?></div>
              <div class="row g-2 small">
                <div class="col-4"><span class="text-muted d-block">Gross</span><strong><?= e(formatMoney($selectedPayroll['gross_salary'])) ?></strong></div>
                <div class="col-4"><span class="text-muted d-block">Deductions</span><strong class="text-danger"><?= e(formatMoney($selectedPayroll['total_deductions'])) ?></strong></div>
                <div class="col-4"><span class="text-muted d-block">Net Payable</span><strong class="text-success"><?= e(formatMoney($selectedPayroll['net_salary'])) ?></strong></div>
              </div>
              <hr class="my-2">
              <div class="small">
                <div>Basic: <?= e(formatMoney($selectedPayroll['basic_salary'])) ?> &bull; Allowances: <?= e(formatMoney($selectedPayroll['allowances'])) ?> &bull; Bonus: <?= e(formatMoney($selectedPayroll['bonus'])) ?></div>
                <div>Income Tax: <?= e(formatMoney($selectedPayroll['tax_deduction'])) ?> &bull; PF: <?= e(formatMoney($selectedPayroll['provident_fund'] ?? 0)) ?> &bull; PT: <?= e(formatMoney($selectedPayroll['professional_tax'] ?? 0)) ?></div>
              </div>
            </div>

            <?php if ((float)($selectedPayroll['gst_amount'] ?? 0) > 0): ?>
              <div class="p-3 rounded-3 small" style="background: #FFFFFF; border: 1px solid var(--muted-gold);">
                <strong class="d-block mb-1 text-uppercase">Separate Applicable GST Details</strong>
                <div>Item: <strong><?= e($selectedPayroll['gst_taxable_item']) ?></strong></div>
                <div>Taxable Amount: <?= e(formatMoney($selectedPayroll['gst_taxable_amount'])) ?> &bull; Rate: <?= number_format((float)$selectedPayroll['gst_rate'], 2) ?>% &bull; GST: <strong><?= e(formatMoney($selectedPayroll['gst_amount'])) ?></strong></div>
              </div>
            <?php else: ?>
              <div class="small text-muted">GST Information: Not applicable (0% / omitted from email).</div>
            <?php endif; ?>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="card-header">
        <i class="bi bi-envelope-paper-fill me-2 text-accent"></i>2. Compose Payment Details, Preview &amp; Send
      </div>
      <div class="card-body">
        <?php if (!$selectedPayroll): ?>
          <p class="text-muted mb-0">Select a finalized payroll record to compose and preview its salary payment email.</p>
        <?php else: ?>
          <form method="post" class="row g-3" id="paymentEmailForm">
            <?= csrfField() ?>
            <input type="hidden" name="employee_id" value="<?= $selectedEmpId ?>">
            <input type="hidden" name="payroll_id" value="<?= $selectedPayrollId ?>">
            <input type="hidden" name="request_token" value="<?= e($requestToken) ?>">

            <div class="col-md-4">
              <label class="form-label">Payment Date *</label>
              <input type="date" name="payment_date" class="form-control" value="<?= e($formInput['payment_date']) ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Payment Method *</label>
              <select name="payment_method" class="form-select" required>
                <?php foreach ($paymentMethods as $pm): ?>
                  <option value="<?= e($pm) ?>" <?= $formInput['payment_method'] === $pm ? 'selected' : '' ?>><?= e($pm) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Payment Status *</label>
              <select name="payment_status" class="form-select" required>
                <?php foreach ($paymentStatuses as $ps): ?>
                  <option value="<?= e($ps) ?>" <?= $formInput['payment_status'] === $ps ? 'selected' : '' ?>><?= e($ps) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="col-md-6">
              <label class="form-label">Transaction / Reference Number</label>
              <input type="text" name="transaction_reference" class="form-control" value="<?= e($formInput['transaction_reference']) ?>" maxlength="120" placeholder="e.g. UTR98234122">
            </div>
            <div class="col-md-6">
              <label class="form-label">Payment Remarks</label>
              <input type="text" name="payment_remarks" class="form-control" value="<?= e($formInput['payment_remarks']) ?>" maxlength="255" placeholder="Optional note for recipient">
            </div>

            <div class="col-12 d-flex flex-wrap justify-content-end gap-2">
              <button type="submit" name="action" value="preview_email" class="btn btn-luxe-outline">
                <i class="bi bi-eye me-1"></i> Preview Email
              </button>
              <button type="submit" name="action" value="send_email" id="btnSendPaymentEmail" class="btn btn-luxe-primary">
                <i class="bi bi-send-fill me-1"></i> Send Payment Email
              </button>
            </div>
          </form>

          <?php if ($emailPreview): ?>
            <hr class="my-3">
            <div class="p-3 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
              <div class="small mb-1"><strong>To:</strong> <?= e($selectedPayroll['emp_email']) ?></div>
              <div class="small mb-2"><strong>Subject:</strong> <?= e($emailPreview['subject']) ?></div>
              <pre class="mb-0 p-3 bg-white border rounded small" style="white-space: pre-wrap; font-family: inherit; color: var(--text-primary);"><?= e($emailPreview['body']) ?></pre>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span><i class="bi bi-journal-text me-2 text-accent"></i>Salary Payment Email History &amp; Delivery Logs</span>
    <span class="badge-luxe badge-luxe-sage"><?= count($emailLogs) ?> Records</span>
  </div>
  <div class="table-responsive">
    <table class="table luxe-table align-middle mb-0">
      <thead>
        <tr>
          <th>Sent Date</th>
          <th>Employee &amp; Recipient</th>
          <th>Payroll Period</th>
          <th>Subject &amp; Payment Ref</th>
          <th>Delivery Status</th>
          <th>Error / Retries</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($emailLogs)): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No salary payment emails dispatched yet.</td></tr>
        <?php else: ?>
          <?php foreach ($emailLogs as $log): ?>
            <tr>
              <td class="small"><?= e(formatDateTime($log['sent_at'])) ?></td>
              <td>
                <div class="fw-semibold"><?= e($log['full_name']) ?> (<?= e($log['employee_code']) ?>)</div>
                <div class="small text-muted"><?= e($log['recipient_email']) ?></div>
              </td>
              <td><?= e(monthName((int)$log['payroll_month']) . ' ' . (int)$log['payroll_year']) ?></td>
              <td class="small">
                <div class="fw-semibold"><?= e($log['subject']) ?></div>
                <span class="badge <?= e(statusBadgeClass($log['payment_status'])) ?>"><?= e($log['payment_status']) ?></span>
                <span><?= e($log['payment_method']) ?><?= !empty($log['transaction_reference']) ? ' &bull; ' . e($log['transaction_reference']) : '' ?></span>
              </td>
              <td><span class="badge <?= e(statusBadgeClass($log['delivery_status'])) ?>"><?= e($log['delivery_status']) ?></span></td>
              <td class="small">
                <?php if (!empty($log['error_message'])): ?>
                  <span class="text-danger"><?= e($log['error_message']) ?></span>
                <?php else: ?>
                  <span class="text-muted">OK</span>
                <?php endif; ?>
                <?php if ((int)$log['retry_count'] > 0): ?>
                  <div class="text-muted">Retry #<?= (int)$log['retry_count'] ?></div>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap">
                <button type="button" class="btn btn-sm btn-luxe-outline view-email-body-btn"
                        data-subject="<?= e($log['subject']) ?>"
                        data-recipient="<?= e($log['recipient_email']) ?>"
                        data-body="<?= e($log['body_text']) ?>"
                        data-bs-toggle="modal" data-bs-target="#viewEmailModal">
                  <i class="bi bi-eye"></i>
                </button>
                <?php if ($log['delivery_status'] === 'Failed'): ?>
                  <form method="post" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="retry_email">
                    <input type="hidden" name="email_log_id" value="<?= (int)$log['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-luxe-gold">
                      <i class="bi bi-arrow-repeat me-1"></i>Retry
                    </button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- View Logged Email Body Modal -->
<div class="modal fade" id="viewEmailModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title" id="vem_subject">Email Content</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="small mb-2"><strong>Recipient:</strong> <span id="vem_recipient"></span></div>
        <pre class="p-3 bg-light border rounded small mb-0" id="vem_body" style="white-space: pre-wrap; font-family: inherit;"></pre>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-primary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const form = document.getElementById("paymentEmailForm");
  let sendingClicked = false;
  if (form) {
    form.addEventListener("submit", function(ev) {
      const subBtn = ev.submitter;
      if (subBtn && subBtn.value === "send_email") {
        if (sendingClicked) {
          ev.preventDefault();
          return;
        }
        sendingClicked = true;
        subBtn.disabled = true;
        subBtn.innerHTML = "<i class=\"bi bi-hourglass-split me-1\"></i> Sending...";
      }
    });
  }
  document.querySelectorAll(".view-email-body-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      document.getElementById("vem_subject").textContent = this.dataset.subject;
      document.getElementById("vem_recipient").textContent = this.dataset.recipient;
      document.getElementById("vem_body").textContent = this.dataset.body;
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
