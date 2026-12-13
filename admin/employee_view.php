<?php
/**
 * Admin Employee Detail View
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$empId = (int)($_GET['id'] ?? 0);
$emp = getEmployeeById($pdo, $empId);
if (!$emp) {
    setFlash('danger', 'Employee record not found.');
    redirect('admin/employees.php');
}

$pageTitle = $emp['full_name'];
$pageSubtitle = 'Employee Profile · ' . $emp['employee_code'];

$shift = getEmployeeShift($pdo, $empId);
$leaveBalances = getEmployeeLeaveBalances($pdo, $empId);

$attStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? ORDER BY attendance_date DESC LIMIT 10');
$attStmt->execute([$empId]);
$recentAttendance = $attStmt->fetchAll();

$slipStmt = $pdo->prepare('SELECT * FROM payslips WHERE employee_id = ? ORDER BY payroll_year DESC, payroll_month DESC LIMIT 6');
$slipStmt->execute([$empId]);
$payslips = $slipStmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="mb-3">
  <a href="<?= e(url('admin/employees.php')) ?>" class="btn btn-luxe-outline btn-sm">
    <i class="bi bi-arrow-left me-1"></i> Back to Directory
  </a>
</div>

<div class="row g-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Personal &amp; Employment Details</h5>
        <span class="badge-luxe <?= e(statusBadgeClass($emp['employment_status'])) ?>"><?= e($emp['employment_status']) ?></span>
      </div>
      <div class="luxe-card-body">
        <dl class="row mb-0 gy-2">
          <dt class="col-5">Employee ID</dt><dd class="col-7 fw-bold"><?= e($emp['employee_code']) ?></dd>
          <dt class="col-5">Email</dt><dd class="col-7"><?= e($emp['email']) ?></dd>
          <dt class="col-5">System Role</dt><dd class="col-7 text-uppercase fw-semibold"><?= e($emp['role']) ?></dd>
          <dt class="col-5">Phone</dt><dd class="col-7"><?= e($emp['phone'] ?: '—') ?></dd>
          <dt class="col-5">Gender</dt><dd class="col-7"><?= e($emp['gender'] ?: '—') ?></dd>
          <dt class="col-5">Date of Birth</dt><dd class="col-7"><?= e(formatDate($emp['date_of_birth'])) ?></dd>
          <dt class="col-5">Department</dt><dd class="col-7"><?= e($emp['department_name'] ?: 'Unassigned') ?></dd>
          <dt class="col-5">Designation</dt><dd class="col-7"><?= e($emp['designation'] ?: '—') ?></dd>
          <dt class="col-5">Reporting Manager</dt><dd class="col-7"><?= e($emp['manager_name'] ?: '—') ?></dd>
          <dt class="col-5">Joining Date</dt><dd class="col-7"><?= e(formatDate($emp['joining_date'])) ?></dd>
          <dt class="col-5">Basic Salary</dt><dd class="col-7 fw-bold"><?= e(formatMoney($emp['basic_salary'])) ?></dd>
          <dt class="col-5">Assigned Shift</dt>
          <dd class="col-7">
            <?= $shift ? e($shift['name'] . ' (' . formatTime($shift['start_time']) . ' – ' . formatTime($shift['end_time']) . ')') : 'Not assigned' ?>
          </dd>
          <dt class="col-5">Address</dt><dd class="col-7"><?= e($emp['address'] ?: '—') ?></dd>
        </dl>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card mb-4">
      <div class="luxe-card-header">
        <h5 class="mb-0">Annual Leave Balance (<?= date('Y') ?>)</h5>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Leave Type</th><th>Allowance</th><th>Used</th><th>Pending</th><th>Remaining</th></tr></thead>
          <tbody>
            <?php foreach ($leaveBalances as $lb): ?>
              <tr>
                <td class="fw-semibold"><?= e($lb['name']) ?> <?= (int)$lb['is_paid'] === 0 ? '<span class="badge-luxe badge-luxe-gold">Unpaid</span>' : '' ?></td>
                <td><?= (int)$lb['annual_allowance'] ?></td>
                <td><?= e($lb['used_days']) ?></td>
                <td><?= e($lb['pending_days']) ?></td>
                <td class="fw-bold"><?= e($lb['remaining_days']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="luxe-card">
      <div class="luxe-card-header">
        <h5 class="mb-0">Recent Payslips</h5>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Payslip #</th><th>Period</th><th>Gross</th><th>Net</th><th class="text-end">Action</th></tr></thead>
          <tbody>
            <?php if (empty($payslips)): ?>
              <tr><td colspan="5" class="text-center py-3">No payslips generated yet.</td></tr>
            <?php else: ?>
              <?php foreach ($payslips as $ps): ?>
                <tr>
                  <td class="fw-semibold"><?= e($ps['payslip_number']) ?></td>
                  <td><?= e(monthName((int)$ps['payroll_month']) . ' ' . (int)$ps['payroll_year']) ?></td>
                  <td><?= e(formatMoney($ps['gross_salary'])) ?></td>
                  <td class="fw-bold"><?= e(formatMoney($ps['net_salary'])) ?></td>
                  <td class="text-end">
                    <a href="<?= e(url('admin/payslip_view.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-outline">View</a>
                    <a href="<?= e(url('admin/payslip_pdf.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-primary">PDF</a>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card mt-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">Recent Attendance History</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Date</th><th>Check In</th><th>Check Out</th><th>Hours</th><th>Status</th><th>Remarks</th></tr></thead>
      <tbody>
        <?php if (empty($recentAttendance)): ?>
          <tr><td colspan="6" class="text-center py-3">No attendance records yet.</td></tr>
        <?php else: ?>
          <?php foreach ($recentAttendance as $att): ?>
            <tr>
              <td class="fw-semibold"><?= e(formatDate($att['attendance_date'])) ?></td>
              <td><?= e(formatDateTime($att['check_in_time'], 'h:i A')) ?></td>
              <td><?= e(formatDateTime($att['check_out_time'], 'h:i A')) ?></td>
              <td><?= number_format((float)$att['working_hours'], 2) ?> hrs</td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($att['status'])) ?>"><?= e($att['status']) ?></span></td>
              <td class="small"><?= e($att['remarks'] ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
