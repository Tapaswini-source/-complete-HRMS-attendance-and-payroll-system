<?php
/**
 * Admin Payslip Management & Email Delivery Console
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/Mailer.php';

requireRole(['admin', 'hr']);
requirePermission('can_view_payroll');

$me = currentUser();
$isAdmin = ($me['role'] ?? '') === 'admin';

$pageTitle = 'Payslip Management';
$pageSubtitle = 'View, print, and export official PDF salary slips';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $postAction = (string)($_POST['action'] ?? '');
    if ($postAction === 'test_smtp_connection') {
        if (!$isAdmin) {
            http_response_code(403);
            exit('403 Forbidden: Only administrators can test the SMTP email configuration.');
        }
        $testRes = testSmtpConnection($companySettings);
        logAudit(
            $pdo,
            (int)$_SESSION['user_id'],
            $testRes['ok'] ? 'SMTP_CONNECTION_TEST_PASSED' : 'SMTP_CONNECTION_TEST_FAILED',
            'company_settings',
            (int)$companySettings['id'],
            $testRes['ok'] ? $testRes['message'] : $testRes['error']
        );
        setFlash($testRes['ok'] ? 'success' : 'danger', $testRes['ok'] ? $testRes['message'] : $testRes['error']);
        redirect('admin/payslips.php');
    }
    if ($postAction === 'send_payslip_email') {
        http_response_code(403);
        exit('403 Forbidden: Sending payslips directly from Payslip Management has been disabled.');
    }
}

$smtpStatus = validateSmtpConfiguration(getSmtpConfig($companySettings));

$filterMonth = (int)($_GET['month'] ?? 0);
$filterYear  = (int)($_GET['year'] ?? 0);
$filterEmp   = (int)($_GET['employee_id'] ?? 0);

$where = [];
$params = [];
if ($filterMonth > 0) {
    $where[] = 'ps.payroll_month = ?';
    $params[] = $filterMonth;
}
if ($filterYear > 0) {
    $where[] = 'ps.payroll_year = ?';
    $params[] = $filterYear;
}
if ($filterEmp > 0) {
    $where[] = 'ps.employee_id = ?';
    $params[] = $filterEmp;
}

$sql = "SELECT ps.*, p.status AS payroll_status, p.payment_reference,
               COALESCE(ps.employee_email_snapshot, u.email) AS emp_email,
               (SELECT pel.delivery_status FROM payroll_email_logs pel WHERE pel.payslip_id = ps.id ORDER BY pel.sent_at DESC, pel.id DESC LIMIT 1) AS last_email_status,
               (SELECT pel.sent_at FROM payroll_email_logs pel WHERE pel.payslip_id = ps.id ORDER BY pel.sent_at DESC, pel.id DESC LIMIT 1) AS last_email_at,
               (SELECT pel.error_message FROM payroll_email_logs pel WHERE pel.payslip_id = ps.id ORDER BY pel.sent_at DESC, pel.id DESC LIMIT 1) AS last_email_err
        FROM payslips ps
        JOIN payroll p ON p.id = ps.payroll_id
        JOIN employees e ON e.id = ps.employee_id
        JOIN users u ON u.id = e.user_id";
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY ps.payroll_year DESC, ps.payroll_month DESC, ps.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payslips = $stmt->fetchAll();

$emailLogs = $pdo->query(
    'SELECT pel.*, ps.payslip_number, e.full_name, e.employee_code, su.email AS sender_email
     FROM payroll_email_logs pel
     JOIN payslips ps ON ps.id = pel.payslip_id
     JOIN employees e ON e.id = pel.employee_id
     LEFT JOIN users su ON su.id = pel.sent_by
     ORDER BY pel.sent_at DESC, pel.id DESC
     LIMIT 30'
)->fetchAll();

$employees = $pdo->query('SELECT id, employee_code, full_name FROM employees ORDER BY full_name ASC')->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body">
    <form method="get" class="row g-3 align-items-end">
      <div class="col-md-4">
        <label class="form-label">Employee</label>
        <select class="form-select" name="employee_id">
          <option value="">All Employees</option>
          <?php foreach ($employees as $em): ?>
            <option value="<?= (int)$em['id'] ?>" <?= $filterEmp === (int)$em['id'] ? 'selected' : '' ?>><?= e($em['full_name']) ?> (<?= e($em['employee_code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label">Month</label>
        <select class="form-select" name="month">
          <option value="">All Months</option>
          <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>" <?= $filterMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label">Year</label>
        <input type="number" class="form-control" name="year" value="<?= $filterYear > 0 ? $filterYear : '' ?>" placeholder="All">
      </div>
      <div class="col-md-3 d-flex gap-2">
        <button type="submit" class="btn btn-luxe-primary flex-grow-1"><i class="bi bi-funnel me-1"></i> Filter</button>
        <a href="<?= e(url('admin/payslips.php')) ?>" class="btn btn-luxe-outline">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">Issued Payslips (<?= count($payslips) ?>)</h5>
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <span class="badge-luxe <?= $smtpStatus['ok'] ? 'badge-luxe-success' : 'badge-luxe-gold' ?>">
        <?= $smtpStatus['ok'] ? 'SMTP Ready' : 'SMTP Setup Required' ?>
      </span>
      <?php if ($isAdmin): ?>
        <form method="post" class="d-inline">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="test_smtp_connection">
          <button type="submit" class="btn btn-sm btn-luxe-outline">
            <i class="bi bi-plug-fill me-1"></i> Test Email Configuration
          </button>
        </form>
        <a href="<?= e(url('admin/settings.php#smtp-settings')) ?>" class="btn btn-sm btn-luxe-outline"><i class="bi bi-envelope-gear me-1"></i> SMTP Settings</a>
        <a href="<?= e(url('admin/payroll.php')) ?>" class="btn btn-sm btn-luxe-gold"><i class="bi bi-plus-circle me-1"></i> Generate Payroll</a>
      <?php endif; ?>
    </div>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Payslip #</th>
          <th>Employee (Snapshot)</th>
          <th>Period</th>
          <th>Net Salary</th>
          <th>Payment</th>
          <th>Email Delivery</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($payslips)): ?>
          <tr><td colspan="7" class="text-center py-4">No payslips match the selected filters.</td></tr>
        <?php else: ?>
          <?php foreach ($payslips as $ps): ?>
            <tr>
              <td class="fw-bold"><?= e($ps['payslip_number']) ?></td>
              <td>
                <div class="fw-semibold"><?= e($ps['employee_name_snapshot']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($ps['employee_code_snapshot']) ?> &bull; <?= e($ps['emp_email']) ?></div>
              </td>
              <td><?= e(monthName((int)$ps['payroll_month']) . ' ' . (int)$ps['payroll_year']) ?></td>
              <td class="fw-bold"><?= e(formatMoney($ps['net_salary'])) ?></td>
              <td>
                <span class="badge-luxe <?= e(statusBadgeClass($ps['payroll_status'])) ?>"><?= e($ps['payroll_status']) ?></span>
                <div class="small" style="color: var(--text-secondary);"><?= e(formatDate($ps['payment_date'])) ?></div>
              </td>
              <td>
                <?php if (!empty($ps['last_email_status'])): ?>
                  <span class="badge-luxe <?= e(statusBadgeClass($ps['last_email_status'])) ?>" title="<?= e($ps['last_email_err'] ?? '') ?>">
                    <?= e($ps['last_email_status']) ?>
                  </span>
                  <div class="small" style="color: var(--text-secondary);"><?= e(formatDateTime($ps['last_email_at'])) ?></div>
                <?php else: ?>
                  <span class="badge-luxe badge-luxe-champagne">Not Sent</span>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap">
                <a href="<?= e(url('admin/payslip_view.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-outline">
                  <i class="bi bi-eye"></i> View
                </a>
                <a href="<?= e(url('admin/payslip_pdf.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-primary">
                  <i class="bi bi-file-earmark-pdf"></i> PDF
                </a>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Email Delivery Log -->
<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-envelope-check me-2"></i>Payslip Email Delivery Log</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Sent At</th><th>Payslip #</th><th>Recipient</th><th>Subject</th><th>Status</th><th>Retries</th><th>Details / Error</th></tr></thead>
      <tbody>
        <?php if (empty($emailLogs)): ?>
          <tr><td colspan="7" class="text-center py-4">No payslip emails dispatched yet.</td></tr>
        <?php else: ?>
          <?php foreach ($emailLogs as $el): ?>
            <tr>
              <td class="small"><?= e(formatDateTime($el['sent_at'])) ?></td>
              <td class="fw-semibold"><?= e($el['payslip_number']) ?></td>
              <td class="small">
                <div class="fw-semibold"><?= e($el['full_name']) ?></div>
                <div style="color: var(--text-secondary);"><?= e($el['recipient_email']) ?></div>
              </td>
              <td class="small"><?= e($el['subject']) ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($el['delivery_status'])) ?>"><?= e($el['delivery_status']) ?></span></td>
              <td><?= (int)$el['retry_count'] ?></td>
              <td class="small text-danger"><?= e($el['error_message'] ?: 'Delivered via SMTP') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
