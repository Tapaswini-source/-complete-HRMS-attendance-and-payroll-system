<?php
/**
 * Manager Dashboard (Strictly Scoped to Assigned Team)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('manager');

$user = currentUser();
$managerEmpId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'Manager Dashboard';
$pageSubtitle = 'Team presence, shift schedules, and leave approval queue';

$teamCountStmt = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE manager_id = ? AND employment_status IN ('Active','On Leave')");
$teamCountStmt->execute([$managerEmpId]);
$totalTeam = (int)$teamCountStmt->fetchColumn();

$presStmt = $pdo->prepare(
    "SELECT COUNT(DISTINCT a.employee_id)
     FROM attendance a
     JOIN employees e ON e.id = a.employee_id
     WHERE e.manager_id = ? AND a.attendance_date = CURDATE() AND a.status IN ('Present','Late','Half-day')"
);
$presStmt->execute([$managerEmpId]);
$presentTeam = (int)$presStmt->fetchColumn();

$lvTodayStmt = $pdo->prepare(
    "SELECT COUNT(DISTINCT lr.employee_id)
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     WHERE e.manager_id = ? AND lr.current_status = 'Approved' AND CURDATE() BETWEEN lr.start_date AND lr.end_date"
);
$lvTodayStmt->execute([$managerEmpId]);
$onLeaveTeam = (int)$lvTodayStmt->fetchColumn();

$expAbsStmt = $pdo->prepare(
    "SELECT COUNT(DISTINCT a.employee_id)
     FROM attendance a
     JOIN employees e ON e.id = a.employee_id
     WHERE e.manager_id = ? AND a.attendance_date = CURDATE() AND a.status = 'Absent'"
);
$expAbsStmt->execute([$managerEmpId]);
$explicitAbs = (int)$expAbsStmt->fetchColumn();
$absentTeam = $explicitAbs + max(0, $totalTeam - $presentTeam - $onLeaveTeam - $explicitAbs);

$pendStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     WHERE e.manager_id = ? AND lr.current_status = 'Pending Manager'"
);
$pendStmt->execute([$managerEmpId]);
$pendingLeaveCount = (int)$pendStmt->fetchColumn();

$teamStmt = $pdo->prepare(
    "SELECT e.id, e.employee_code, e.full_name, e.designation, e.employment_status,
            d.name AS department_name,
            s.name AS shift_name, s.start_time, s.end_time,
            a.status AS today_status, a.check_in_time, a.check_out_time
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN employee_shifts es ON es.employee_id = e.id AND es.is_active = 1
     LEFT JOIN shifts s ON s.id = es.shift_id
     LEFT JOIN attendance a ON a.employee_id = e.id AND a.attendance_date = CURDATE()
     WHERE e.manager_id = ?
     ORDER BY e.full_name ASC"
);
$teamStmt->execute([$managerEmpId]);
$teamMembers = $teamStmt->fetchAll();

$pendListStmt = $pdo->prepare(
    "SELECT lr.*, e.full_name, e.employee_code, lt.name AS leave_type_name
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE e.manager_id = ? AND lr.current_status = 'Pending Manager'
     ORDER BY lr.applied_at ASC
     LIMIT 6"
);
$pendListStmt->execute([$managerEmpId]);
$pendingLeaves = $pendListStmt->fetchAll();

$mgrEmpProfile = $managerEmpId > 0 ? getEmployeeById($pdo, $managerEmpId) : null;

// Manager's own salary & payment records (treated as employee for personal payroll/payments)
$mgrPayStmt = $pdo->prepare(
    'SELECT p.payroll_month, p.payroll_year, p.basic_salary, p.allowances, p.bonus, p.tax_deduction,
            p.gross_salary, p.total_deductions, p.net_salary, p.status AS payroll_status,
            p.gst_taxable_item, p.gst_taxable_amount, p.gst_rate, p.gst_amount,
            sp.payment_date, sp.payment_method, sp.payment_status, sp.transaction_reference,
            ps.id AS payslip_id, pr.id AS receipt_id
     FROM payroll p
     LEFT JOIN salary_payments sp ON sp.payroll_id = p.id
     LEFT JOIN payslips ps ON ps.payroll_id = p.id
     LEFT JOIN payment_receipts pr ON pr.payroll_id = p.id
     WHERE p.employee_id = ?
     ORDER BY p.payroll_year DESC, p.payroll_month DESC
     LIMIT 5'
);
$mgrPayStmt->execute([$managerEmpId]);
$mgrPayments = $mgrPayStmt->fetchAll();
$mgrLatestSalary = $mgrPayments[0] ?? null;

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/self_attendance_card.php';
?>

<div class="row g-3 mb-4">
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-primary">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Assigned Team</div>
          <div class="stat-value"><?= $totalTeam ?></div>
          <div class="stat-meta">Direct Reports</div>
        </div>
        <div class="stat-icon"><i class="bi bi-people-fill"></i></div>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-sage">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Present Today</div>
          <div class="stat-value"><?= $presentTeam ?></div>
          <div class="stat-meta">Checked in today</div>
        </div>
        <div class="stat-icon"><i class="bi bi-person-check-fill"></i></div>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-champagne">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Absent / On Leave</div>
          <div class="stat-value"><?= $absentTeam ?> / <?= $onLeaveTeam ?></div>
          <div class="stat-meta">Absent &bull; Approved Leave</div>
        </div>
        <div class="stat-icon"><i class="bi bi-calendar-x-fill"></i></div>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-gold">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Pending Leave Requests</div>
          <div class="stat-value"><?= $pendingLeaveCount ?></div>
          <div class="stat-meta"><a href="<?= e(url('manager/leave_approval.php')) ?>" class="fw-semibold">Review Queue &rarr;</a></div>
        </div>
        <div class="stat-icon"><i class="bi bi-check2-square"></i></div>
      </div>
    </div>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Team Today &amp; Shift Schedule</h5>
        <a href="<?= e(url('manager/attendance.php')) ?>" class="btn btn-sm btn-luxe-outline">Attendance Report</a>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Member</th><th>Shift</th><th>Today Status</th><th>Check-in</th></tr></thead>
          <tbody>
            <?php if (empty($teamMembers)): ?>
              <tr><td colspan="4" class="text-center py-4">No team members are currently assigned to you.</td></tr>
            <?php else: ?>
              <?php foreach ($teamMembers as $tm): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= e($tm['full_name']) ?></div>
                    <div class="small" style="color: var(--text-secondary);"><?= e($tm['employee_code']) ?> &bull; <?= e($tm['designation'] ?: 'Staff') ?></div>
                  </td>
                  <td class="small">
                    <?= $tm['shift_name'] ? e($tm['shift_name'] . ' (' . formatTime($tm['start_time']) . '–' . formatTime($tm['end_time']) . ')') : 'Default' ?>
                  </td>
                  <td>
                    <?php if (!empty($tm['today_status'])): ?>
                      <span class="badge-luxe <?= e(statusBadgeClass($tm['today_status'])) ?>"><?= e($tm['today_status']) ?></span>
                    <?php else: ?>
                      <span class="badge-luxe badge-luxe-champagne">Not Checked In</span>
                    <?php endif; ?>
                  </td>
                  <td class="small"><?= e(formatDateTime($tm['check_in_time'], 'h:i A')) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Awaiting Your Leave Review</h5>
        <a href="<?= e(url('manager/leave_approval.php')) ?>" class="btn btn-sm btn-luxe-primary">Open Queue</a>
      </div>
      <div class="luxe-card-body">
        <?php if (empty($pendingLeaves)): ?>
          <div class="text-center py-4" style="color: var(--text-secondary);">
            <i class="bi bi-check-circle fs-2 d-block mb-2" style="color: var(--forest-green);"></i>
            All team leave requests have been reviewed.
          </div>
        <?php else: ?>
          <?php foreach ($pendingLeaves as $pl): ?>
            <div class="p-3 mb-2 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
              <div class="d-flex justify-content-between align-items-start">
                <div>
                  <div class="fw-bold"><?= e($pl['full_name']) ?> <span class="small fw-normal">(<?= e($pl['employee_code']) ?>)</span></div>
                  <div class="small" style="color: var(--text-secondary);">
                    <?= e($pl['leave_type_name']) ?> &bull; <?= e(formatDate($pl['start_date'])) ?> to <?= e(formatDate($pl['end_date'])) ?> (<strong><?= e($pl['num_days']) ?>d</strong>)
                  </div>
                </div>
                <span class="badge-luxe badge-luxe-gold">Pending</span>
              </div>
              <div class="small mt-2"><?= e($pl['reason']) ?></div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- MY SALARY DETAILS -->
<div class="luxe-card mt-4">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-cash-coin me-2"></i>My Salary Details</h5>
    <?php if ($mgrLatestSalary): ?>
      <span class="badge-luxe badge-luxe-gold"><?= e(monthName((int)$mgrLatestSalary['payroll_month']) . ' ' . (int)$mgrLatestSalary['payroll_year']) ?></span>
    <?php endif; ?>
  </div>
  <div class="luxe-card-body">
    <?php if (!$mgrLatestSalary): ?>
      <div class="row g-3 text-center">
        <div class="col-6 col-md-2"><div class="small text-muted">Basic Salary</div><div class="fw-bold"><?= e(formatMoney($mgrEmpProfile['basic_salary'] ?? 0)) ?></div></div>
        <div class="col-6 col-md-2"><div class="small text-muted">Allowances</div><div class="fw-bold">—</div></div>
        <div class="col-6 col-md-2"><div class="small text-muted">Bonus</div><div class="fw-bold">—</div></div>
        <div class="col-6 col-md-3"><div class="small text-muted">Gross Salary</div><div class="fw-bold">—</div></div>
        <div class="col-6 col-md-3"><div class="small text-muted">Income Tax</div><div class="fw-bold">—</div></div>
      </div>
    <?php else: ?>
      <div class="row g-3">
        <div class="col-6 col-md-2">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Basic Salary</div>
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($mgrLatestSalary['basic_salary'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-2">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Allowances</div>
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($mgrLatestSalary['allowances'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-2">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Bonus</div>
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($mgrLatestSalary['bonus'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-3">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Gross Salary</div>
            <div class="fs-5 fw-bold mt-1" style="color: var(--forest-green);"><?= e(formatMoney($mgrLatestSalary['gross_salary'])) ?></div>
          </div>
        </div>
        <div class="col-12 col-md-3">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Income Tax</div>
            <div class="fs-5 fw-bold text-danger mt-1"><?= e(formatMoney($mgrLatestSalary['tax_deduction'])) ?></div>
          </div>
        </div>
      </div>
      <?php if ((float)($mgrLatestSalary['gst_amount'] ?? 0) > 0): ?>
        <div class="alert alert-luxe small mt-3 mb-0" style="background: var(--warm-white); border: 1px solid var(--muted-gold);">
          <strong>Separate GST Information:</strong> <?= e($mgrLatestSalary['gst_taxable_item']) ?> &bull; Taxable Base: <?= e(formatMoney($mgrLatestSalary['gst_taxable_amount'])) ?> &bull; Rate: <?= number_format((float)$mgrLatestSalary['gst_rate'], 2) ?>% &bull; GST Amount: <strong><?= e(formatMoney($mgrLatestSalary['gst_amount'])) ?></strong> (Not deducted from net salary).
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<!-- MY SALARY PAYMENTS -->
<div class="luxe-card mt-4">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-cash-stack me-2"></i>My Salary Payments</h5>
    <a href="<?= e(url('employee/payments.php')) ?>" class="btn btn-sm btn-luxe-outline">View All Payments</a>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Payroll Month</th>
          <th>Gross Salary</th>
          <th>Deductions</th>
          <th>Net Salary</th>
          <th>Payment Date</th>
          <th>Method</th>
          <th>Status</th>
          <th>Ref</th>
          <th class="text-end">Documents</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($mgrPayments)): ?>
          <tr><td colspan="9" class="text-center py-4">No salary or payment records available yet.</td></tr>
        <?php else: ?>
          <?php foreach ($mgrPayments as $mp): ?>
            <?php $st = $mp['payment_status'] ?: $mp['payroll_status']; ?>
            <tr>
              <td class="fw-semibold"><?= e(monthName((int)$mp['payroll_month']) . ' ' . (int)$mp['payroll_year']) ?></td>
              <td><?= e(formatMoney($mp['gross_salary'])) ?></td>
              <td><?= e(formatMoney($mp['total_deductions'])) ?></td>
              <td class="fw-bold"><?= e(formatMoney($mp['net_salary'])) ?></td>
              <td><?= e(formatDate($mp['payment_date'])) ?></td>
              <td><?= e($mp['payment_method'] ?: '—') ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($st)) ?>"><?= e($st) ?></span></td>
              <td class="small"><?= e(maskTransactionReference($mp['transaction_reference'] ?? null)) ?></td>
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
