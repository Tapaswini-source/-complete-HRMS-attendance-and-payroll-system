<?php
/**
 * Employee Payslips List (Strictly Restricted to Logged-In Employee's Own Payslips)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'hr', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'My Payslips';
$pageSubtitle = 'View, print, and download PDF copies of your monthly salary slips';

$stmt = $pdo->prepare(
    'SELECT * FROM payslips WHERE employee_id = ? ORDER BY payroll_year DESC, payroll_month DESC, id DESC'
);
$stmt->execute([$empId]);
$payslips = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">My Salary Slips (<?= count($payslips) ?>)</h5>
    <span class="badge-luxe badge-luxe-gold">Immutable Payroll Snapshots</span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Payslip #</th>
          <th>Payroll Period</th>
          <th>Basic Salary</th>
          <th>Allowances + Bonus</th>
          <th>Gross Salary</th>
          <th>Deductions</th>
          <th>Net Salary</th>
          <th>Payment Date</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($payslips)): ?>
          <tr><td colspan="9" class="text-center py-4">No payslips have been issued for your account yet.</td></tr>
        <?php else: ?>
          <?php foreach ($payslips as $ps): ?>
            <tr>
              <td class="fw-bold"><?= e($ps['payslip_number']) ?></td>
              <td class="fw-semibold"><?= e(monthName((int)$ps['payroll_month']) . ' ' . (int)$ps['payroll_year']) ?></td>
              <td><?= e(formatMoney($ps['basic_salary'])) ?></td>
              <td><?= e(formatMoney((float)$ps['allowances'] + (float)$ps['bonus'])) ?></td>
              <td class="fw-semibold"><?= e(formatMoney($ps['gross_salary'])) ?></td>
              <td><?= e(formatMoney($ps['total_deductions'])) ?></td>
              <td class="fw-bold"><?= e(formatMoney($ps['net_salary'])) ?></td>
              <td><?= e(formatDate($ps['payment_date'])) ?></td>
              <td class="text-end text-nowrap">
                <a href="<?= e(url('employee/payslip_view.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-outline">
                  <i class="bi bi-eye"></i> View
                </a>
                <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-primary">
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

<?php include __DIR__ . '/../includes/footer.php'; ?>
