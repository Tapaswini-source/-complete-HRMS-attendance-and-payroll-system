<?php
/**
 * HR Portal Dashboard (Self-Attendance + Permission-Gated HR Operations + Own Salary Payments)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('hr');

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'HR Dashboard';
$pageSubtitle = 'Human Resources operations, attendance oversight, salary disbursements & personal portal';

$pendingLeaves = (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE current_status IN ('Pending Manager','Pending HR')")->fetchColumn();
$activeEmployeesCnt = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE employment_status IN ('Active','On Leave')")->fetchColumn();
$pendingAttCorrections = (int)$pdo->query("SELECT COUNT(*) FROM attendance_corrections WHERE status = 'Pending'")->fetchColumn();
$unpaidFinalizedPayroll = (int)$pdo->query("SELECT COUNT(*) FROM payroll WHERE status = 'Finalized'")->fetchColumn();

// Own salary payments
$myPayStmt = $pdo->prepare(
    'SELECT sp.*, p.payroll_month, p.payroll_year, p.gross_salary, p.total_deductions,
            ps.id AS payslip_id, pr.id AS receipt_id
     FROM salary_payments sp
     JOIN payroll p ON p.id = sp.payroll_id
     LEFT JOIN payslips ps ON ps.payroll_id = p.id
     LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id
     WHERE sp.employee_id = ?
     ORDER BY p.payroll_year DESC, p.payroll_month DESC
     LIMIT 5'
);
$myPayStmt->execute([$empId]);
$myPayments = $myPayStmt->fetchAll();

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/self_attendance_card.php';
?>

<div class="row g-3 mb-4">
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-primary">
      <div class="stat-label">Pending Leave Reviews</div>
      <div class="stat-value"><?= $pendingLeaves ?></div>
      <div class="stat-meta"><a href="<?= e(url('admin/leaves.php')) ?>" class="text-white text-decoration-underline">Review Leaves &rarr;</a></div>
    </div>
  </div>
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-gold">
      <div class="stat-label">Active Employees</div>
      <div class="stat-value"><?= $activeEmployeesCnt ?></div>
      <div class="stat-meta">Current workforce headcount</div>
    </div>
  </div>
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-sage">
      <div class="stat-label">Attendance Corrections</div>
      <div class="stat-value"><?= $pendingAttCorrections ?></div>
      <div class="stat-meta">
        <?php if (hasHrPermission('can_manage_attendance')): ?>
          <a href="<?= e(url('admin/attendance.php')) ?>" class="fw-semibold">Attendance Console &rarr;</a>
        <?php else: ?>
          Permission not assigned
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-champagne">
      <div class="stat-label">Finalized Awaiting Payment</div>
      <div class="stat-value"><?= $unpaidFinalizedPayroll ?></div>
      <div class="stat-meta">
        <?php if (hasHrPermission('can_prepare_payments')): ?>
          <a href="<?= e(url('admin/salary_payments.php')) ?>" class="fw-semibold">Prepare Payments &rarr;</a>
        <?php else: ?>
          Permission not assigned
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">My Assigned HR Permissions</h5>
    <span class="badge-luxe badge-luxe-gold">Role: HR</span>
  </div>
  <div class="luxe-card-body d-flex flex-wrap gap-2">
    <?php
      $permLabels = [
          'can_manage_attendance' => 'Manage Attendance',
          'can_view_payroll'      => 'View Payroll Records',
          'can_prepare_payments'  => 'Prepare Salary Payments',
          'can_generate_receipts' => 'Generate Payment Receipts',
      ];
      foreach ($permLabels as $pk => $pl):
        $granted = hasHrPermission($pk);
    ?>
      <span class="badge-luxe <?= $granted ? 'badge-luxe-success' : 'badge-luxe-champagne' ?>">
        <i class="bi <?= $granted ? 'bi-check-circle-fill' : 'bi-lock' ?>"></i> <?= e($pl) ?>
      </span>
    <?php endforeach; ?>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">My Salary Payments</h5>
    <a href="<?= e(url('employee/payments.php')) ?>" class="btn btn-sm btn-luxe-outline">View All</a>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Payroll Month</th><th>Net Salary</th><th>Payment Date</th><th>Method</th><th>Status</th><th class="text-end">Documents</th></tr></thead>
      <tbody>
        <?php if (empty($myPayments)): ?>
          <tr><td colspan="6" class="text-center py-4">No salary payments recorded for your account yet.</td></tr>
        <?php else: ?>
          <?php foreach ($myPayments as $mp): ?>
            <tr>
              <td class="fw-semibold"><?= e(monthName((int)$mp['payroll_month']) . ' ' . (int)$mp['payroll_year']) ?></td>
              <td class="fw-bold"><?= e(formatMoney($mp['net_salary'])) ?></td>
              <td><?= e(formatDate($mp['payment_date'])) ?></td>
              <td><?= e($mp['payment_method']) ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($mp['payment_status'])) ?>"><?= e($mp['payment_status']) ?></span></td>
              <td class="text-end text-nowrap">
                <?php if (!empty($mp['receipt_id'])): ?>
                  <a href="<?= e(url('employee/receipt_pdf.php?id=' . (int)$mp['receipt_id'])) ?>" class="btn btn-sm btn-luxe-gold">Receipt PDF</a>
                <?php endif; ?>
                <?php if (!empty($mp['payslip_id'])): ?>
                  <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$mp['payslip_id'])) ?>" class="btn btn-sm btn-luxe-primary">Payslip PDF</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
