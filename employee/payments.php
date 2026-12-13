<?php
/**
 * Employee / Manager / HR Personal Salary Payment History
 * Strictly scoped to logged-in user's own employee_id.
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'hr', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);
$emp = $empId > 0 ? getEmployeeById($pdo, $empId) : null;

if (!$emp) {
    setFlash('danger', 'No employee profile is linked to your account.');
    redirect('logout.php');
}

$pageTitle = 'My Salary Payments';
$pageSubtitle = 'View your finalized payrolls, payment status, salary payslips, and official payment receipts';

$stmt = $pdo->prepare(
    "SELECT p.id AS payroll_id, p.payroll_month, p.payroll_year, p.gross_salary, p.total_deductions, p.net_salary,
            p.status AS payroll_status, p.payment_date AS payroll_payment_date, p.payment_reference AS payroll_payment_ref,
            p.gst_taxable_item, p.gst_taxable_amount, p.gst_rate, p.gst_amount,
            ps.id AS payslip_id, ps.payslip_number,
            sp.payment_id, sp.payment_receipt_number, sp.amount AS paid_amount, sp.payment_date AS sp_payment_date,
            sp.payment_method, sp.transaction_reference, sp.payment_status, sp.payment_remarks,
            pr.id AS receipt_id, pr.receipt_number
     FROM payroll p
     LEFT JOIN payslips ps ON ps.payroll_id = p.id AND ps.employee_id = p.employee_id
     LEFT JOIN salary_payments sp ON sp.payroll_id = p.id AND sp.employee_id = p.employee_id
     LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id AND pr.employee_id = p.employee_id
     WHERE p.employee_id = ? AND p.status IN ('Finalized', 'Paid')
     ORDER BY p.payroll_year DESC, p.payroll_month DESC, p.id DESC"
);
$stmt->execute([$empId]);
$payments = $stmt->fetchAll();

$paidCount = 0;
$totalReceived = 0.0;
foreach ($payments as $row) {
    $effectiveStatus = $row['payment_status'] ?: ($row['payroll_status'] === 'Paid' ? 'Paid' : 'Pending');
    if ($effectiveStatus === 'Paid') {
        $paidCount++;
        $totalReceived += (float)($row['paid_amount'] ?? $row['net_salary']);
    }
}
$latestPayRow = $payments[0] ?? null;
$latestPayStatus = $latestPayRow ? ($latestPayRow['payment_status'] ?: ($latestPayRow['payroll_status'] === 'Paid' ? 'Paid' : 'Pending')) : '—';

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 mb-4">
  <div class="col-md-4">
    <div class="stat-card card-accent-green">
      <div class="stat-label">Current Basic Salary</div>
      <div class="stat-value"><?= e(formatMoney($emp['basic_salary'])) ?></div>
      <div class="stat-meta"><?= e($emp['employee_code']) ?> &bull; <?= e($emp['department_name'] ?? 'Unassigned') ?></div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="stat-card card-accent-gold">
      <div class="stat-label">Completed Salary Payments</div>
      <div class="stat-value"><?= $paidCount ?></div>
      <div class="stat-meta">Total Credited: <?= e(formatMoney($totalReceived)) ?></div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="stat-card card-accent-sage">
      <div class="stat-label">Latest Payroll Status</div>
      <div class="stat-value fs-4 mt-1">
        <?= $latestPayRow ? e(formatMoney($latestPayRow['net_salary'])) : '—' ?>
      </div>
      <div class="stat-meta">
        <?php if ($latestPayRow): ?>
          <?= e(monthName((int)$latestPayRow['payroll_month']) . ' ' . (int)$latestPayRow['payroll_year']) ?> &bull;
          <span class="badge <?= e(statusBadgeClass((string)$latestPayStatus)) ?>"><?= e($latestPayStatus) ?></span>
        <?php else: ?>
          No finalized payroll yet
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span><i class="bi bi-wallet2 me-2 text-accent"></i>My Salary Payments &amp; Receipts (<?= count($payments) ?>)</span>
    <a href="<?= e(url('employee/payslips.php')) ?>" class="btn btn-sm btn-luxe-outline">
      <i class="bi bi-file-earmark-text me-1"></i> View My Payslips
    </a>
  </div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table luxe-table align-middle mb-0">
        <thead>
          <tr>
            <th>Payroll Month</th>
            <th>Gross Salary</th>
            <th>Total Deductions</th>
            <th>Net Salary</th>
            <th>Payment Date</th>
            <th>Method</th>
            <th>Payment Status</th>
            <th>Transaction Ref</th>
            <th class="text-end">Documents</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$payments): ?>
            <tr><td colspan="9" class="text-center text-muted py-4">No finalized payroll or salary payment records found yet.</td></tr>
          <?php else: ?>
            <?php foreach ($payments as $row): ?>
              <?php
                $effStatus = $row['payment_status'] ?: ($row['payroll_status'] === 'Paid' ? 'Paid' : 'Pending');
                $effDate   = $row['sp_payment_date'] ?: $row['payroll_payment_date'];
                $effMethod = $row['payment_method'] ?: 'Bank Transfer';
                $effRef    = $row['transaction_reference'] ?: ($row['payroll_payment_ref'] ?: '');
              ?>
              <tr>
                <td class="fw-semibold"><?= e(monthName((int)$row['payroll_month']) . ' ' . (int)$row['payroll_year']) ?></td>
                <td><?= e(formatMoney($row['gross_salary'])) ?></td>
                <td class="text-danger"><?= e(formatMoney($row['total_deductions'])) ?></td>
                <td class="fw-bold text-success"><?= e(formatMoney($row['net_salary'])) ?></td>
                <td><?= e($effStatus === 'Paid' || $row['sp_payment_date'] ? formatDate($effDate) : '—') ?></td>
                <td><span class="badge badge-luxe-champagne"><?= e($effMethod) ?></span></td>
                <td><span class="badge <?= e(statusBadgeClass((string)$effStatus)) ?>"><?= e($effStatus) ?></span></td>
                <td><code><?= e($effRef !== '' ? maskTransactionReference($effRef) : '—') ?></code></td>
                <td class="text-end">
                  <div class="d-flex justify-content-end flex-wrap gap-1">
                    <?php if (!empty($row['receipt_id'])): ?>
                      <a href="<?= e(url('employee/receipt_view.php?id=' . (int)$row['receipt_id'])) ?>" class="btn btn-sm btn-luxe-outline" title="View Receipt">
                        <i class="bi bi-receipt"></i>
                      </a>
                      <a href="<?= e(url('employee/receipt_pdf.php?id=' . (int)$row['receipt_id'])) ?>" class="btn btn-sm btn-luxe-secondary">
                        <i class="bi bi-file-earmark-pdf me-1"></i>Receipt PDF
                      </a>
                    <?php endif; ?>
                    <?php if (!empty($row['payslip_id'])): ?>
                      <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$row['payslip_id'])) ?>" class="btn btn-sm btn-luxe-primary">
                        <i class="bi bi-download me-1"></i>Payslip PDF
                      </a>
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
