<?php
/**
 * Admin Dashboard
 * Forest Luxe HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$pageTitle = 'Admin Dashboard';
$pageSubtitle = 'Executive workforce, attendance, leave & payroll overview';

$curMonth = (int)date('n');
$curYear = (int)date('Y');

$totalEmployees = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE employment_status IN ('Active','On Leave')")->fetchColumn();
$presentToday = (int)$pdo->query("SELECT COUNT(DISTINCT employee_id) FROM attendance WHERE attendance_date = CURDATE() AND status IN ('Present','Late','Half-day')")->fetchColumn();
$onLeaveToday = (int)$pdo->query("SELECT COUNT(DISTINCT employee_id) FROM leave_requests WHERE current_status = 'Approved' AND CURDATE() BETWEEN start_date AND end_date")->fetchColumn();
$explicitAbsentToday = (int)$pdo->query("SELECT COUNT(DISTINCT employee_id) FROM attendance WHERE attendance_date = CURDATE() AND status = 'Absent'")->fetchColumn();
$unaccountedAbsent = max(0, $totalEmployees - $presentToday - $onLeaveToday - $explicitAbsentToday);
$absentToday = $explicitAbsentToday + $unaccountedAbsent;

$totalDepartments = (int)$pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn();
$pendingLeavesCount = (int)$pdo->query("SELECT COUNT(*) FROM leave_requests WHERE current_status IN ('Pending Manager','Pending HR')")->fetchColumn();

$curPayStmt = $pdo->prepare('SELECT COALESCE(SUM(net_salary), 0) FROM payroll WHERE payroll_month = ? AND payroll_year = ?');
$curPayStmt->execute([$curMonth, $curYear]);
$monthlyPayrollAmount = (float)$curPayStmt->fetchColumn();
$payrollPeriodLabel = monthName($curMonth) . ' ' . $curYear;

if ($monthlyPayrollAmount <= 0) {
    $latestPay = $pdo->query('SELECT payroll_month, payroll_year, SUM(net_salary) AS total_net FROM payroll GROUP BY payroll_year, payroll_month ORDER BY payroll_year DESC, payroll_month DESC LIMIT 1')->fetch();
    if ($latestPay) {
        $monthlyPayrollAmount = (float)$latestPay['total_net'];
        $payrollPeriodLabel = monthName((int)$latestPay['payroll_month']) . ' ' . (int)$latestPay['payroll_year'] . ' (Latest)';
    }
}

$attLabels = [];
$attPresent = [];
$attLate = [];
$attHalf = [];
$attAbsent = [];

for ($i = 6; $i >= 0; $i--) {
    $d = (new DateTimeImmutable("-$i days"))->format('Y-m-d');
    $attLabels[] = (new DateTimeImmutable($d))->format('M d');

    $st = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) AS p_cnt,
            SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) AS l_cnt,
            SUM(CASE WHEN status = 'Half-day' THEN 1 ELSE 0 END) AS h_cnt,
            SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) AS a_cnt
         FROM attendance WHERE attendance_date = ?"
    );
    $st->execute([$d]);
    $row = $st->fetch() ?: [];
    $attPresent[] = (int)($row['p_cnt'] ?? 0);
    $attLate[] = (int)($row['l_cnt'] ?? 0);
    $attHalf[] = (int)($row['h_cnt'] ?? 0);
    $attAbsent[] = (int)($row['a_cnt'] ?? 0);
}

$payLabels = [];
$payGross = [];
$payNet = [];
for ($i = 5; $i >= 0; $i--) {
    $dt = (new DateTimeImmutable('first day of this month'))->modify("-$i months");
    $m = (int)$dt->format('n');
    $y = (int)$dt->format('Y');
    $payLabels[] = $dt->format('M Y');

    $ps = $pdo->prepare('SELECT COALESCE(SUM(gross_salary), 0) AS g, COALESCE(SUM(net_salary), 0) AS n FROM payroll WHERE payroll_month = ? AND payroll_year = ?');
    $ps->execute([$m, $y]);
    $prow = $ps->fetch() ?: [];
    $payGross[] = round((float)($prow['g'] ?? 0), 2);
    $payNet[] = round((float)($prow['n'] ?? 0), 2);
}

$recentEmployees = $pdo->query(
    'SELECT e.id, e.employee_code, e.full_name, e.designation, e.joining_date, e.employment_status, d.name AS department_name
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     ORDER BY e.created_at DESC, e.id DESC
     LIMIT 6'
)->fetchAll();

$recentLeaves = $pdo->query(
    'SELECT lr.id, lr.start_date, lr.end_date, lr.num_days, lr.current_status, lr.applied_at,
            e.full_name, e.employee_code, lt.name AS leave_type_name
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     ORDER BY lr.applied_at DESC, lr.id DESC
     LIMIT 6'
)->fetchAll();

$extraHead = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>';

include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/self_attendance_card.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body py-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
    <div>
      <span class="badge-luxe badge-luxe-gold me-2"><i class="bi bi-stars"></i> Executive Control</span>
      <span class="fw-semibold" style="color: var(--text-primary);">Today: <?= e(date('l, F j, Y')) ?></span>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a href="<?= e(url('admin/employees.php?action=add')) ?>" class="btn btn-luxe-primary btn-sm">
        <i class="bi bi-person-plus-fill me-1"></i> Add Employee
      </a>
      <a href="<?= e(url('admin/attendance.php')) ?>" class="btn btn-luxe-secondary btn-sm">
        <i class="bi bi-calendar-check me-1"></i> Attendance Logs
      </a>
      <a href="<?= e(url('admin/leaves.php')) ?>" class="btn btn-luxe-outline btn-sm">
        <i class="bi bi-check2-circle me-1"></i> Review Leaves (<?= $pendingLeavesCount ?>)
      </a>
      <a href="<?= e(url('admin/payroll.php')) ?>" class="btn btn-luxe-gold btn-sm">
        <i class="bi bi-wallet2 me-1"></i> Run Payroll
      </a>
      <a href="<?= e(url('admin/salary_payments.php')) ?>" class="btn btn-luxe-primary btn-sm">
        <i class="bi bi-credit-card-2-front me-1"></i> Salary Payments
      </a>
      <a href="<?= e(url('admin/salary_payment_emails.php')) ?>" class="btn btn-luxe-gold btn-sm">
        <i class="bi bi-envelope-paper-fill me-1"></i> Payment Emails
      </a>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-primary">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Total Active Employees</div>
          <div class="stat-value"><?= $totalEmployees ?></div>
          <div class="stat-meta"><?= $totalDepartments ?> Departments</div>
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
          <div class="stat-value"><?= $presentToday ?></div>
          <div class="stat-meta">Absent: <?= $absentToday ?> &bull; On Leave: <?= $onLeaveToday ?></div>
        </div>
        <div class="stat-icon"><i class="bi bi-person-check-fill"></i></div>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-gold">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Monthly Payroll</div>
          <div class="stat-value"><?= e(formatMoney($monthlyPayrollAmount)) ?></div>
          <div class="stat-meta"><?= e($payrollPeriodLabel) ?></div>
        </div>
        <div class="stat-icon"><i class="bi bi-currency-dollar"></i></div>
      </div>
    </div>
  </div>

  <div class="col-sm-6 col-xl-3">
    <div class="stat-card stat-card-champagne">
      <div class="d-flex justify-content-between align-items-start">
        <div>
          <div class="stat-label">Pending Leaves</div>
          <div class="stat-value"><?= $pendingLeavesCount ?></div>
          <div class="stat-meta">Awaiting Manager / HR</div>
        </div>
        <div class="stat-icon"><i class="bi bi-calendar2-week-fill"></i></div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-md-4">
    <div class="luxe-card p-3 d-flex align-items-center justify-content-between">
      <div>
        <div class="stat-label">Absent Employees Today</div>
        <div class="fs-4 fw-bold" style="color: var(--text-primary);"><?= $absentToday ?></div>
      </div>
      <span class="badge-luxe badge-luxe-danger">Not Checked In</span>
    </div>
  </div>
  <div class="col-md-4">
    <div class="luxe-card p-3 d-flex align-items-center justify-content-between">
      <div>
        <div class="stat-label">Employees on Approved Leave</div>
        <div class="fs-4 fw-bold" style="color: var(--text-primary);"><?= $onLeaveToday ?></div>
      </div>
      <span class="badge-luxe badge-luxe-gold">Scheduled Leave</span>
    </div>
  </div>
  <div class="col-md-4">
    <div class="luxe-card p-3 d-flex align-items-center justify-content-between">
      <div>
        <div class="stat-label">Active Departments</div>
        <div class="fs-4 fw-bold" style="color: var(--text-primary);"><?= $totalDepartments ?></div>
      </div>
      <a href="<?= e(url('admin/departments.php')) ?>" class="btn btn-sm btn-luxe-outline">Manage</a>
    </div>
  </div>
</div>

<div class="row g-4 mb-4">
  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">7-Day Attendance Overview</h5>
        <span class="badge-luxe badge-luxe-sage">Daily Logs</span>
      </div>
      <div class="luxe-card-body">
        <canvas id="attendanceOverviewChart" height="220"></canvas>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Monthly Payroll Trend (6 Months)</h5>
        <span class="badge-luxe badge-luxe-gold">Gross vs Net</span>
      </div>
      <div class="luxe-card-body">
        <canvas id="monthlyPayrollChart" height="220"></canvas>
      </div>
    </div>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Recent Employee Registrations</h5>
        <a href="<?= e(url('admin/employees.php')) ?>" class="btn btn-sm btn-luxe-outline">View All</a>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead>
            <tr>
              <th>Employee</th>
              <th>Department</th>
              <th>Joined</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($recentEmployees)): ?>
              <tr><td colspan="4" class="text-center py-4">No employees found.</td></tr>
            <?php else: ?>
              <?php foreach ($recentEmployees as $emp): ?>
                <tr>
                  <td>
                    <a href="<?= e(url('admin/employee_view.php?id=' . (int)$emp['id'])) ?>" class="fw-semibold">
                      <?= e($emp['full_name']) ?>
                    </a>
                    <div class="small" style="color: var(--text-secondary);"><?= e($emp['employee_code']) ?> &bull; <?= e($emp['designation'] ?: 'Staff') ?></div>
                  </td>
                  <td><?= e($emp['department_name'] ?: 'Unassigned') ?></td>
                  <td><?= e(formatDate($emp['joining_date'])) ?></td>
                  <td><span class="badge-luxe <?= e(statusBadgeClass($emp['employment_status'])) ?>"><?= e($emp['employment_status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Recent Leave Applications</h5>
        <a href="<?= e(url('admin/leaves.php')) ?>" class="btn btn-sm btn-luxe-outline">Manage Leaves</a>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead>
            <tr>
              <th>Employee</th>
              <th>Leave Type</th>
              <th>Dates</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($recentLeaves)): ?>
              <tr><td colspan="4" class="text-center py-4">No leave applications yet.</td></tr>
            <?php else: ?>
              <?php foreach ($recentLeaves as $lv): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= e($lv['full_name']) ?></div>
                    <div class="small" style="color: var(--text-secondary);"><?= e($lv['employee_code']) ?></div>
                  </td>
                  <td><?= e($lv['leave_type_name']) ?> (<?= e($lv['num_days']) ?>d)</td>
                  <td class="small"><?= e(formatDate($lv['start_date'])) ?> – <?= e(formatDate($lv['end_date'])) ?></td>
                  <td><span class="badge-luxe <?= e(statusBadgeClass($lv['current_status'])) ?>"><?= e($lv['current_status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const p = window.FOREST_LUXE_PALETTE;

  new Chart(document.getElementById("attendanceOverviewChart"), {
    type: "bar",
    data: {
      labels: ' . json_encode($attLabels) . ',
      datasets: [
        { label: "Present", data: ' . json_encode($attPresent) . ', backgroundColor: p.forestGreen, borderRadius: 5 },
        { label: "Late", data: ' . json_encode($attLate) . ', backgroundColor: p.mutedGold, borderRadius: 5 },
        { label: "Half-day", data: ' . json_encode($attHalf) . ', backgroundColor: p.sageGreen, borderRadius: 5 },
        { label: "Absent", data: ' . json_encode($attAbsent) . ', backgroundColor: p.champagne, borderRadius: 5 }
      ]
    },
    options: {
      responsive: true,
      plugins: { legend: { position: "bottom" } },
      scales: {
        x: { grid: { display: false } },
        y: { beginAtZero: true, ticks: { precision: 0 } }
      }
    }
  });

  new Chart(document.getElementById("monthlyPayrollChart"), {
    type: "bar",
    data: {
      labels: ' . json_encode($payLabels) . ',
      datasets: [
        { label: "Gross Salary", data: ' . json_encode($payGross) . ', backgroundColor: p.champagne, borderColor: p.mutedGold, borderWidth: 1, borderRadius: 6 },
        { label: "Net Salary", data: ' . json_encode($payNet) . ', backgroundColor: p.forestGreen, borderRadius: 6 }
      ]
    },
    options: {
      responsive: true,
      plugins: { legend: { position: "bottom" } },
      scales: {
        x: { grid: { display: false } },
        y: { beginAtZero: true }
      }
    }
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
