<?php
/**
 * Employee Dashboard (Upgraded with Personal, Attendance Chart, Salary, Payslip & Leave Summary)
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

$pageTitle = 'Employee Dashboard';
$pageSubtitle = 'Welcome back, ' . $emp['full_name'];

$workdayCtx = resolveWorkdayForCheckIn($pdo, $empId);
$workday = $workdayCtx['workday'];
$assignedShift = $workdayCtx['shift'];

$openRecord = findOpenAttendanceRecord($pdo, $empId);
$todayStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
$todayStmt->execute([$empId, $workday]);
$todayRecord = $todayStmt->fetch() ?: null;

$leaveTodayStmt = $pdo->prepare("SELECT id FROM leave_requests WHERE employee_id = ? AND current_status = 'Approved' AND ? BETWEEN start_date AND end_date LIMIT 1");
$leaveTodayStmt->execute([$empId, $workday]);
$isOnLeaveToday = (bool)$leaveTodayStmt->fetch();

// Monthly attendance summary (current month)
$curMonth = (int)date('n');
$curYear  = (int)date('Y');
$pStart   = sprintf('%04d-%02d-01', $curYear, $curMonth);
$pEnd     = (new DateTimeImmutable($pStart))->modify('last day of this month')->format('Y-m-d');

$monStmt = $pdo->prepare(
    "SELECT
        SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) AS p_cnt,
        SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) AS l_cnt,
        SUM(CASE WHEN status = 'Half-day' THEN 1 ELSE 0 END) AS h_cnt,
        SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) AS a_cnt,
        COALESCE(SUM(working_hours), 0) AS total_hrs
     FROM attendance
     WHERE employee_id = ? AND MONTH(attendance_date) = ? AND YEAR(attendance_date) = ?"
);
$monStmt->execute([$empId, $curMonth, $curYear]);
$monSummary = $monStmt->fetch() ?: [];

$presentDays = (int)($monSummary['p_cnt'] ?? 0);
$lateDays    = (int)($monSummary['l_cnt'] ?? 0);
$halfDays    = (int)($monSummary['h_cnt'] ?? 0);
$absentDays  = (int)($monSummary['a_cnt'] ?? 0);

// Approved leave days in current month
$lvMonStmt = $pdo->prepare("SELECT start_date, end_date FROM leave_requests WHERE employee_id = ? AND current_status = 'Approved' AND start_date <= ? AND end_date >= ?");
$lvMonStmt->execute([$empId, $pEnd, $pStart]);
$approvedLeaveDaysMonth = 0;
while ($lr = $lvMonStmt->fetch()) {
    $s = max(new DateTimeImmutable($pStart), new DateTimeImmutable($lr['start_date']));
    $eDt = min(new DateTimeImmutable($pEnd), new DateTimeImmutable($lr['end_date']));
    if ($eDt >= $s) {
        $approvedLeaveDaysMonth += ($s->diff($eDt)->days + 1);
    }
}

// Leave counts & balances
$leaveBalances = getEmployeeLeaveBalances($pdo, $empId);
$totalRemainingPaidLeave = 0.0;
foreach ($leaveBalances as $lb) {
    if ((int)$lb['is_paid'] === 1) {
        $totalRemainingPaidLeave += (float)$lb['remaining_days'];
    }
}

$lvCountsStmt = $pdo->prepare(
    "SELECT
        SUM(CASE WHEN current_status IN ('Pending Manager','Pending HR') THEN 1 ELSE 0 END) AS pending_cnt,
        SUM(CASE WHEN current_status = 'Approved' THEN 1 ELSE 0 END) AS approved_cnt,
        SUM(CASE WHEN current_status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_cnt
     FROM leave_requests WHERE employee_id = ?"
);
$lvCountsStmt->execute([$empId]);
$lvCounts = $lvCountsStmt->fetch() ?: [];

$leaveTypes = $pdo->query('SELECT * FROM leave_types ORDER BY id ASC')->fetchAll();

// Latest finalized payroll & payslip
$latestPayStmt = $pdo->prepare(
    'SELECT p.*, ps.id AS payslip_id, ps.payslip_number
     FROM payroll p
     LEFT JOIN payslips ps ON ps.payroll_id = p.id
     WHERE p.employee_id = ?
     ORDER BY p.payroll_year DESC, p.payroll_month DESC, p.id DESC
     LIMIT 1'
);
$latestPayStmt->execute([$empId]);
$latestPayroll = $latestPayStmt->fetch() ?: null;

$prevSlipsStmt = $pdo->prepare(
    'SELECT ps.*, p.status AS payroll_status
     FROM payslips ps
     JOIN payroll p ON p.id = ps.payroll_id
     WHERE ps.employee_id = ?
     ORDER BY ps.payroll_year DESC, ps.payroll_month DESC, ps.id DESC
     LIMIT 4'
);
$prevSlipsStmt->execute([$empId]);
$recentPayslips = $prevSlipsStmt->fetchAll();

$myPayHistStmt = $pdo->prepare(
    "SELECT p.id AS payroll_id, p.payroll_month, p.payroll_year, p.gross_salary, p.total_deductions, p.net_salary,
            p.status AS payroll_status, p.payment_date AS payroll_payment_date, p.payment_reference AS payroll_payment_ref,
            ps.id AS payslip_id,
            sp.payment_id, sp.payment_date AS sp_payment_date, sp.payment_method, sp.transaction_reference, sp.payment_status,
            pr.id AS receipt_id, pr.receipt_number
     FROM payroll p
     LEFT JOIN payslips ps ON ps.payroll_id = p.id AND ps.employee_id = p.employee_id
     LEFT JOIN salary_payments sp ON sp.payroll_id = p.id AND sp.employee_id = p.employee_id
     LEFT JOIN payment_receipts pr ON pr.payment_id = sp.payment_id AND pr.employee_id = p.employee_id
     WHERE p.employee_id = ? AND p.status IN ('Finalized', 'Paid')
     ORDER BY p.payroll_year DESC, p.payroll_month DESC, p.id DESC
     LIMIT 6"
);
$myPayHistStmt->execute([$empId]);
$mySalaryPayments = $myPayHistStmt->fetchAll();

$recentLeavesStmt = $pdo->prepare(
    'SELECT lr.*, lt.name AS leave_type_name
     FROM leave_requests lr
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE lr.employee_id = ?
     ORDER BY lr.applied_at DESC
     LIMIT 4'
);
$recentLeavesStmt->execute([$empId]);
$recentLeaves = $recentLeavesStmt->fetchAll();

$extraHead = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>';
include __DIR__ . '/../includes/header.php';
?>

<!-- Personal Info & Today's Attendance Hero -->
<div class="luxe-card mb-4 overflow-hidden">
  <div class="p-4" style="background: linear-gradient(135deg, var(--dark-forest) 0%, var(--deep-black) 100%); color: var(--warm-white); border-bottom: 3px solid var(--muted-gold);">
    <div class="row align-items-center g-3">
      <div class="col-lg-7">
        <span class="badge-luxe badge-luxe-gold mb-2"><?= e($emp['employee_code']) ?> &bull; <?= e($emp['department_name'] ?: 'Unassigned') ?></span>
        <h2 class="text-white mb-1"><?= e($emp['full_name']) ?></h2>
        <div class="small" style="color: var(--champagne);">
          <?= e($emp['designation'] ?: 'Team Member') ?> &bull;
          Joined: <strong><?= e(formatDate($emp['joining_date'])) ?></strong> &bull;
          Manager: <strong><?= e($emp['manager_name'] ?: 'HR Direct') ?></strong>
        </div>
        <?php if ($assignedShift): ?>
          <div class="small mt-1" style="color: var(--sage-green);">
            <i class="bi bi-clock me-1"></i>Shift: <?= e($assignedShift['name']) ?> (<?= e(formatTime($assignedShift['start_time'])) ?> – <?= e(formatTime($assignedShift['end_time'])) ?>)
          </div>
        <?php endif; ?>
      </div>

      <div class="col-lg-5 text-lg-end">
        <div class="p-3 rounded-3 d-inline-block text-start w-100" style="background: rgba(11,15,13,0.45); border: 1px solid rgba(217,199,163,0.28);">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="small text-uppercase" style="color: var(--champagne);">Today's Attendance</span>
            <?php if ($openRecord): ?>
              <span class="badge-luxe <?= e(statusBadgeClass($openRecord['status'])) ?>"><?= e($openRecord['status']) ?> (Active)</span>
            <?php elseif ($todayRecord): ?>
              <span class="badge-luxe <?= e(statusBadgeClass($todayRecord['status'])) ?>"><?= e($todayRecord['status'] === 'Half-day' ? 'Half Day' : $todayRecord['status']) ?></span>
            <?php elseif ($isOnLeaveToday): ?>
              <span class="badge-luxe badge-luxe-gold">On Leave</span>
            <?php else: ?>
              <span class="badge-luxe badge-luxe-champagne">Not Checked In</span>
            <?php endif; ?>
          </div>
          <div class="row g-2 small mb-3" style="color: var(--warm-white);">
            <div class="col-4">In: <strong><?= e(formatDateTime($openRecord['check_in_time'] ?? ($todayRecord['check_in_time'] ?? null), 'h:i A')) ?></strong></div>
            <div class="col-4">Out: <strong><?= e(formatDateTime($todayRecord['check_out_time'] ?? null, 'h:i A')) ?></strong></div>
            <div class="col-4">Hrs: <strong><?= number_format((float)($todayRecord['working_hours'] ?? 0), 2) ?>h</strong></div>
          </div>
          <div class="d-flex gap-2">
            <form method="post" action="<?= e(url('employee/attendance.php')) ?>" class="flex-grow-1">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="check_in">
              <button type="submit" class="btn btn-luxe-primary btn-sm w-100" <?= ($openRecord || $todayRecord || $isOnLeaveToday) ? 'disabled' : '' ?>>
                <i class="bi bi-fingerprint me-1"></i> Check In
              </button>
            </form>
            <form method="post" action="<?= e(url('employee/attendance.php')) ?>" class="flex-grow-1">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="check_out">
              <button type="submit" class="btn btn-luxe-gold btn-sm w-100" <?= !$openRecord ? 'disabled' : '' ?>>
                <i class="bi bi-box-arrow-right me-1"></i> Check Out
              </button>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Monthly Attendance + Salary + Leave Summary Cards -->
<div class="row g-3 mb-4">
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-primary">
      <div class="stat-label">Monthly Attendance (<?= e(date('M Y')) ?>)</div>
      <div class="stat-value"><?= $presentDays + $lateDays ?> <span class="fs-6 fw-normal">Days</span></div>
      <div class="stat-meta">Present: <?= $presentDays ?> &bull; Late: <?= $lateDays ?> &bull; Half: <?= $halfDays ?> &bull; Absent: <?= $absentDays ?> &bull; Leave: <?= $approvedLeaveDaysMonth ?></div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-sage">
      <div class="stat-label">Current Basic Salary</div>
      <div class="stat-value"><?= e(formatMoney($emp['basic_salary'])) ?></div>
      <div class="stat-meta">Monthly Base Compensation</div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-gold">
      <div class="stat-label">Latest Net Salary</div>
      <div class="stat-value"><?= $latestPayroll ? e(formatMoney($latestPayroll['net_salary'])) : '—' ?></div>
      <div class="stat-meta">
        <?php if ($latestPayroll): ?>
          <?= e(monthName((int)$latestPayroll['payroll_month']) . ' ' . (int)$latestPayroll['payroll_year']) ?> &bull; <?= e($latestPayroll['status']) ?>
        <?php else: ?>
          No payroll processed yet
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-champagne">
      <div class="stat-label">Remaining Leave Balance</div>
      <div class="stat-value"><?= e($totalRemainingPaidLeave) ?> <span class="fs-6 fw-normal">Days</span></div>
      <div class="stat-meta">
        Pending: <?= (int)($lvCounts['pending_cnt'] ?? 0) ?> &bull;
        Approved: <?= (int)($lvCounts['approved_cnt'] ?? 0) ?> &bull;
        Rejected: <?= (int)($lvCounts['rejected_cnt'] ?? 0) ?>
      </div>
    </div>
  </div>
</div>

<!-- Chart + Detailed Salary & Payslip Section -->
<div class="row g-4 mb-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Monthly Attendance Summary</h5>
        <a href="<?= e(url('employee/attendance.php')) ?>" class="btn btn-sm btn-luxe-outline">Full Logs</a>
      </div>
      <div class="luxe-card-body">
        <canvas id="dashAttChart" height="200"></canvas>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Latest Salary &amp; Payslip Information</h5>
        <a href="<?= e(url('employee/payslips.php')) ?>" class="btn btn-sm btn-luxe-outline">View Previous Payslips</a>
      </div>
      <div class="luxe-card-body">
        <?php if (!$latestPayroll): ?>
          <p class="mb-0">No salary slip has been generated yet.</p>
        <?php else: ?>
          <div class="row g-3 mb-3 p-3 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payroll Month</div><div class="fw-bold"><?= e(monthName((int)$latestPayroll['payroll_month']) . ' ' . (int)$latestPayroll['payroll_year']) ?></div></div>
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payment Status</div><div><span class="badge-luxe <?= e(statusBadgeClass($latestPayroll['status'])) ?>"><?= e($latestPayroll['status']) ?></span></div></div>
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payment Date</div><div class="fw-semibold"><?= e(formatDate($latestPayroll['payment_date'])) ?></div></div>
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Gross Salary</div><div class="fw-bold"><?= e(formatMoney($latestPayroll['gross_salary'])) ?></div></div>
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Total Deductions</div><div class="fw-bold"><?= e(formatMoney($latestPayroll['total_deductions'])) ?></div></div>
            <div class="col-6 col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Net Salary</div><div class="fs-5 fw-bold" style="color: var(--forest-green);"><?= e(formatMoney($latestPayroll['net_salary'])) ?></div></div>
          </div>

          <?php if (!empty($latestPayroll['payslip_id'])): ?>
            <div class="d-flex flex-wrap gap-2 mb-3">
              <a href="<?= e(url('employee/payslip_view.php?id=' . (int)$latestPayroll['payslip_id'])) ?>" class="btn btn-luxe-secondary btn-sm">
                <i class="bi bi-eye me-1"></i> View Latest Payslip
              </a>
              <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$latestPayroll['payslip_id'])) ?>" class="btn btn-luxe-primary btn-sm">
                <i class="bi bi-file-earmark-pdf me-1"></i> Download PDF
              </a>
            </div>
          <?php endif; ?>

          <?php if (!empty($recentPayslips)): ?>
            <div class="small fw-bold mb-2">Previous Payslips</div>
            <div class="table-responsive">
              <table class="table table-luxe table-sm">
                <thead><tr><th>Payslip #</th><th>Period</th><th>Net Pay</th><th class="text-end">Action</th></tr></thead>
                <tbody>
                  <?php foreach ($recentPayslips as $ps): ?>
                    <tr>
                      <td class="fw-semibold"><?= e($ps['payslip_number']) ?></td>
                      <td><?= e(monthName((int)$ps['payroll_month']) . ' ' . (int)$ps['payroll_year']) ?></td>
                      <td class="fw-bold"><?= e(formatMoney($ps['net_salary'])) ?></td>
                      <td class="text-end">
                        <a href="<?= e(url('employee/payslip_view.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-outline py-0 px-2">View</a>
                        <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$ps['id'])) ?>" class="btn btn-sm btn-luxe-primary py-0 px-2">PDF</a>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- My Salary Details Section -->
<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-cash-coin me-2"></i>My Salary Details</h5>
    <?php if ($latestPayroll): ?>
      <span class="badge-luxe badge-luxe-gold"><?= e(monthName((int)$latestPayroll['payroll_month']) . ' ' . (int)$latestPayroll['payroll_year']) ?></span>
    <?php endif; ?>
  </div>
  <div class="luxe-card-body">
    <?php if (!$latestPayroll): ?>
      <div class="row g-3 text-center">
        <div class="col-6 col-md-2"><div class="small text-muted">Basic Salary</div><div class="fw-bold"><?= e(formatMoney($emp['basic_salary'])) ?></div></div>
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
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($latestPayroll['basic_salary'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-2">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Allowances</div>
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($latestPayroll['allowances'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-2">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Bonus</div>
            <div class="fs-6 fw-bold mt-1"><?= e(formatMoney($latestPayroll['bonus'])) ?></div>
          </div>
        </div>
        <div class="col-6 col-md-3">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Gross Salary</div>
            <div class="fs-5 fw-bold mt-1" style="color: var(--forest-green);"><?= e(formatMoney($latestPayroll['gross_salary'])) ?></div>
          </div>
        </div>
        <div class="col-12 col-md-3">
          <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="small text-uppercase" style="color: var(--text-secondary);">Income Tax</div>
            <div class="fs-5 fw-bold text-danger mt-1"><?= e(formatMoney($latestPayroll['tax_deduction'])) ?></div>
          </div>
        </div>
      </div>
      <?php if ((float)($latestPayroll['gst_amount'] ?? 0) > 0): ?>
        <div class="alert alert-luxe small mt-3 mb-0" style="background: var(--warm-white); border: 1px solid var(--muted-gold);">
          <strong>Separate GST Information:</strong> <?= e($latestPayroll['gst_taxable_item']) ?> &bull; Taxable Base: <?= e(formatMoney($latestPayroll['gst_taxable_amount'])) ?> &bull; Rate: <?= number_format((float)$latestPayroll['gst_rate'], 2) ?>% &bull; GST Amount: <strong><?= e(formatMoney($latestPayroll['gst_amount'])) ?></strong> (Not deducted from net salary).
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<!-- My Salary Payments Section -->
<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-wallet2 me-2"></i>My Salary Payments</h5>
    <a href="<?= e(url('employee/payments.php')) ?>" class="btn btn-sm btn-luxe-outline">View All Payments</a>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe align-middle mb-0">
      <thead>
        <tr>
          <th>Payroll Month</th>
          <th>Gross Salary</th>
          <th>Total Deductions</th>
          <th>Net Salary</th>
          <th>Payment Date</th>
          <th>Method</th>
          <th>Status</th>
          <th>Transaction Ref</th>
          <th class="text-end">Receipts &amp; Payslips</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($mySalaryPayments)): ?>
          <tr><td colspan="9" class="text-center py-4 text-muted">No finalized salary payment records found yet.</td></tr>
        <?php else: ?>
          <?php foreach ($mySalaryPayments as $mp): ?>
            <?php
              $mpStatus = $mp['payment_status'] ?: ($mp['payroll_status'] === 'Paid' ? 'Paid' : 'Pending');
              $mpDate   = $mp['sp_payment_date'] ?: $mp['payroll_payment_date'];
              $mpMethod = $mp['payment_method'] ?: 'Bank Transfer';
              $mpRef    = $mp['transaction_reference'] ?: ($mp['payroll_payment_ref'] ?: '');
            ?>
            <tr>
              <td class="fw-semibold"><?= e(monthName((int)$mp['payroll_month']) . ' ' . (int)$mp['payroll_year']) ?></td>
              <td><?= e(formatMoney($mp['gross_salary'])) ?></td>
              <td><?= e(formatMoney($mp['total_deductions'])) ?></td>
              <td class="fw-bold"><?= e(formatMoney($mp['net_salary'])) ?></td>
              <td><?= e($mpStatus === 'Paid' || $mp['sp_payment_date'] ? formatDate($mpDate) : '—') ?></td>
              <td><?= e($mpMethod) ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass((string)$mpStatus)) ?>"><?= e($mpStatus) ?></span></td>
              <td><code><?= e($mpRef !== '' ? maskTransactionReference($mpRef) : '—') ?></code></td>
              <td class="text-end">
                <div class="d-flex justify-content-end flex-wrap gap-1">
                  <?php if (!empty($mp['receipt_id'])): ?>
                    <a href="<?= e(url('employee/receipt_pdf.php?id=' . (int)$mp['receipt_id'])) ?>" class="btn btn-sm btn-luxe-secondary py-0 px-2">Download Receipt</a>
                  <?php endif; ?>
                  <?php if (!empty($mp['payslip_id'])): ?>
                    <a href="<?= e(url('employee/payslip_pdf.php?id=' . (int)$mp['payslip_id'])) ?>" class="btn btn-sm btn-luxe-primary py-0 px-2">Download Payslip</a>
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

<!-- Leave Balances & Applications -->
<div class="row g-4">
  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">My Leave Balances (<?= date('Y') ?>)</h5>
        <button type="button" class="btn btn-sm btn-luxe-primary" data-bs-toggle="modal" data-bs-target="#quickApplyLeaveModal">
          <i class="bi bi-plus-circle me-1"></i> Apply for Leave
        </button>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Leave Type</th><th>Allowance</th><th>Used</th><th>Pending</th><th>Available</th></tr></thead>
          <tbody>
            <?php foreach ($leaveBalances as $lb): ?>
              <tr>
                <td class="fw-semibold"><?= e($lb['name']) ?></td>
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
  </div>

  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Recent Leave Applications</h5>
        <a href="<?= e(url('employee/leave_history.php')) ?>" class="btn btn-sm btn-luxe-outline">Full History</a>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Type</th><th>Dates</th><th>Days</th><th>Status</th></tr></thead>
          <tbody>
            <?php if (empty($recentLeaves)): ?>
              <tr><td colspan="4" class="text-center py-4">No leave applications submitted yet.</td></tr>
            <?php else: ?>
              <?php foreach ($recentLeaves as $rl): ?>
                <tr>
                  <td class="fw-semibold"><?= e($rl['leave_type_name']) ?></td>
                  <td class="small"><?= e(formatDate($rl['start_date'])) ?> – <?= e(formatDate($rl['end_date'])) ?></td>
                  <td><?= e($rl['num_days']) ?></td>
                  <td><span class="badge-luxe <?= e(statusBadgeClass($rl['current_status'])) ?>"><?= e($rl['current_status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Direct Dashboard Apply Leave Modal -->
<div class="modal fade" id="quickApplyLeaveModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" action="<?= e(url('employee/apply_leave.php')) ?>" class="modal-content">
      <?= csrfField() ?>
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Apply for Leave</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2 mb-3 small p-2 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
          <div class="col-6">Employee: <strong><?= e($emp['full_name']) ?></strong></div>
          <div class="col-6">ID: <strong><?= e($emp['employee_code']) ?></strong></div>
          <div class="col-6">Manager: <strong><?= e($emp['manager_name'] ?: 'HR Direct') ?></strong></div>
          <div class="col-6">Applied Date: <strong><?= e(date('M d, Y')) ?></strong></div>
        </div>
        <div class="mb-3">
          <label class="form-label">Leave Type *</label>
          <select class="form-select" name="leave_type_id" required>
            <?php foreach ($leaveTypes as $lt): ?>
              <option value="<?= (int)$lt['id'] ?>"><?= e($lt['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Start Date *</label>
            <input type="date" class="form-control" name="start_date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label">End Date *</label>
            <input type="date" class="form-control" name="end_date" value="<?= date('Y-m-d') ?>" required>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Reason *</label>
          <textarea class="form-control" name="reason" rows="3" required placeholder="Reason for leave request"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Submit Leave Request</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const p = window.FOREST_LUXE_PALETTE;
  new Chart(document.getElementById("dashAttChart"), {
    type: "bar",
    data: {
      labels: ["Present", "Late", "Half Day", "Absent", "On Leave"],
      datasets: [{
        label: "Days",
        data: [' . $presentDays . ', ' . $lateDays . ', ' . $halfDays . ', ' . $absentDays . ', ' . $approvedLeaveDaysMonth . '],
        backgroundColor: [p.forestGreen, p.mutedGold, p.sageGreen, "#8E352E", p.champagne],
        borderRadius: 6
      }]
    },
    options: {
      responsive: true,
      plugins: { legend: { display: false } },
      scales: { y: { beginAtZero: true, ticks: { precision: 0 } } }
    }
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
