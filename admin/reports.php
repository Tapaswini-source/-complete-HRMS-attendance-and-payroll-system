<?php
/**
 * Admin Reports & Analytics (Printable + CSV Export)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$reportType = (string)($_GET['report_type'] ?? 'monthly_attendance');
$startDate  = trim((string)($_GET['start_date'] ?? date('Y-m-01')));
$endDate    = trim((string)($_GET['end_date'] ?? date('Y-m-d')));
$deptId     = (int)($_GET['department_id'] ?? 0);
$empId      = (int)($_GET['employee_id'] ?? 0);
$month      = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$year       = max(2020, min(2040, (int)($_GET['year'] ?? date('Y'))));
$exportCsv  = ($_GET['export'] ?? '') === 'csv';

$reportTitles = [
    'daily_attendance'     => 'Daily Attendance Report',
    'monthly_attendance'   => 'Monthly Attendance Report',
    'employee_attendance'  => 'Employee-wise Attendance Summary',
    'department_attendance'=> 'Department-wise Attendance Summary',
    'leave_report'         => 'Leave Applications & Utilization Report',
    'monthly_payroll'      => 'Monthly Payroll Report',
    'employee_salary'      => 'Employee Compensation & Salary Report',
];

if (!isset($reportTitles[$reportType])) {
    $reportType = 'monthly_attendance';
}

$headers = [];
$rows = [];
$chartLabels = [];
$chartValues = [];

if ($reportType === 'daily_attendance') {
    $headers = ['Date', 'Employee ID', 'Employee Name', 'Department', 'Shift', 'Check In', 'Check Out', 'Hours', 'Status'];
    $where = ['a.attendance_date = ?'];
    $params = [$endDate];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
    if ($empId > 0) { $where[] = 'a.employee_id = ?'; $params[] = $empId; }

    $stmt = $pdo->prepare(
        'SELECT a.attendance_date, e.employee_code, e.full_name, d.name AS dept_name, s.name AS shift_name,
                a.check_in_time, a.check_out_time, a.working_hours, a.status
         FROM attendance a
         JOIN employees e ON e.id = a.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN shifts s ON s.id = a.shift_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY e.full_name ASC'
    );
    $stmt->execute($params);
    $statusTotals = ['Present' => 0, 'Late' => 0, 'Half-day' => 0, 'Absent' => 0];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['attendance_date'], $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned',
            $r['shift_name'] ?: 'Default', formatDateTime($r['check_in_time'], 'h:i A'),
            formatDateTime($r['check_out_time'], 'h:i A'), number_format((float)$r['working_hours'], 2), $r['status']
        ];
        if (isset($statusTotals[$r['status']])) { $statusTotals[$r['status']]++; }
    }
    $chartLabels = array_keys($statusTotals);
    $chartValues = array_values($statusTotals);
} elseif ($reportType === 'monthly_attendance') {
    $headers = ['Date', 'Employee ID', 'Employee Name', 'Department', 'Check In', 'Check Out', 'Hours', 'Status'];
    $where = ['MONTH(a.attendance_date) = ?', 'YEAR(a.attendance_date) = ?'];
    $params = [$month, $year];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
    if ($empId > 0) { $where[] = 'a.employee_id = ?'; $params[] = $empId; }

    $stmt = $pdo->prepare(
        'SELECT a.attendance_date, e.employee_code, e.full_name, d.name AS dept_name,
                a.check_in_time, a.check_out_time, a.working_hours, a.status
         FROM attendance a
         JOIN employees e ON e.id = a.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY a.attendance_date DESC, e.full_name ASC'
    );
    $stmt->execute($params);
    $statusTotals = ['Present' => 0, 'Late' => 0, 'Half-day' => 0, 'Absent' => 0];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['attendance_date'], $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned',
            formatDateTime($r['check_in_time'], 'h:i A'), formatDateTime($r['check_out_time'], 'h:i A'),
            number_format((float)$r['working_hours'], 2), $r['status']
        ];
        if (isset($statusTotals[$r['status']])) { $statusTotals[$r['status']]++; }
    }
    $chartLabels = array_keys($statusTotals);
    $chartValues = array_values($statusTotals);
} elseif ($reportType === 'employee_attendance') {
    $headers = ['Employee ID', 'Employee Name', 'Department', 'Present', 'Late', 'Half-day', 'Absent', 'Total Hours'];
    $where = ['a.attendance_date BETWEEN ? AND ?'];
    $params = [$startDate, $endDate];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
    if ($empId > 0) { $where[] = 'e.id = ?'; $params[] = $empId; }

    $stmt = $pdo->prepare(
        "SELECT e.employee_code, e.full_name, d.name AS dept_name,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS p_cnt,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS l_cnt,
                SUM(CASE WHEN a.status = 'Half-day' THEN 1 ELSE 0 END) AS h_cnt,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS ab_cnt,
                COALESCE(SUM(a.working_hours), 0) AS hrs
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         JOIN attendance a ON a.employee_id = e.id
         WHERE " . implode(' AND ', $where) . '
         GROUP BY e.id, e.employee_code, e.full_name, d.name
         ORDER BY e.full_name ASC'
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned',
            (int)$r['p_cnt'], (int)$r['l_cnt'], (int)$r['h_cnt'], (int)$r['ab_cnt'], number_format((float)$r['hrs'], 2)
        ];
        $chartLabels[] = $r['full_name'];
        $chartValues[] = round((float)$r['hrs'], 2);
    }
} elseif ($reportType === 'department_attendance') {
    $headers = ['Department', 'Active Staff', 'Present Logs', 'Late Logs', 'Half-day Logs', 'Absent Logs', 'Total Hours'];
    $where = ['a.attendance_date BETWEEN ? AND ?'];
    $params = [$startDate, $endDate];
    if ($deptId > 0) { $where[] = 'd.id = ?'; $params[] = $deptId; }

    $stmt = $pdo->prepare(
        "SELECT COALESCE(d.name, 'Unassigned') AS dept_name,
                COUNT(DISTINCT e.id) AS staff_cnt,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS p_cnt,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS l_cnt,
                SUM(CASE WHEN a.status = 'Half-day' THEN 1 ELSE 0 END) AS h_cnt,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS ab_cnt,
                COALESCE(SUM(a.working_hours), 0) AS hrs
         FROM attendance a
         JOIN employees e ON e.id = a.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE " . implode(' AND ', $where) . '
         GROUP BY d.id, d.name
         ORDER BY dept_name ASC'
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['dept_name'], (int)$r['staff_cnt'], (int)$r['p_cnt'], (int)$r['l_cnt'],
            (int)$r['h_cnt'], (int)$r['ab_cnt'], number_format((float)$r['hrs'], 2)
        ];
        $chartLabels[] = $r['dept_name'];
        $chartValues[] = round((float)$r['hrs'], 2);
    }
} elseif ($reportType === 'leave_report') {
    $headers = ['Employee ID', 'Employee Name', 'Department', 'Leave Type', 'Start Date', 'End Date', 'Days', 'Manager Status', 'HR Status', 'Final Status'];
    $where = ['lr.start_date <= ?', 'lr.end_date >= ?'];
    $params = [$endDate, $startDate];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
    if ($empId > 0) { $where[] = 'lr.employee_id = ?'; $params[] = $empId; }

    $stmt = $pdo->prepare(
        'SELECT e.employee_code, e.full_name, d.name AS dept_name, lt.name AS leave_type,
                lr.start_date, lr.end_date, lr.num_days, lr.manager_status, lr.hr_status, lr.current_status
         FROM leave_requests lr
         JOIN employees e ON e.id = lr.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         JOIN leave_types lt ON lt.id = lr.leave_type_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY lr.start_date DESC'
    );
    $stmt->execute($params);
    $typeTotals = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned', $r['leave_type'],
            $r['start_date'], $r['end_date'], $r['num_days'], $r['manager_status'], $r['hr_status'], $r['current_status']
        ];
        $typeTotals[$r['leave_type']] = ($typeTotals[$r['leave_type']] ?? 0) + (float)$r['num_days'];
    }
    $chartLabels = array_keys($typeTotals);
    $chartValues = array_values($typeTotals);
} elseif ($reportType === 'monthly_payroll') {
    $headers = ['Period', 'Employee ID', 'Employee Name', 'Department', 'Basic', 'Allowances', 'Bonus', 'Tax', 'Other + Leave Ded.', 'Gross', 'Net Salary', 'Status'];
    $where = ['p.payroll_month = ?', 'p.payroll_year = ?'];
    $params = [$month, $year];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $params[] = $deptId; }
    if ($empId > 0) { $where[] = 'p.employee_id = ?'; $params[] = $empId; }

    $stmt = $pdo->prepare(
        'SELECT p.*, e.employee_code, e.full_name, d.name AS dept_name
         FROM payroll p
         JOIN employees e ON e.id = p.employee_id
         LEFT JOIN departments d ON d.id = e.department_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY e.full_name ASC'
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            monthName((int)$r['payroll_month']) . ' ' . (int)$r['payroll_year'],
            $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned',
            number_format((float)$r['basic_salary'], 2), number_format((float)$r['allowances'], 2),
            number_format((float)$r['bonus'], 2), number_format((float)$r['tax_deduction'], 2),
            number_format((float)$r['other_deductions'] + (float)$r['unpaid_leave_deduction'], 2),
            number_format((float)$r['gross_salary'], 2), number_format((float)$r['net_salary'], 2), $r['status']
        ];
        $chartLabels[] = $r['full_name'];
        $chartValues[] = round((float)$r['net_salary'], 2);
    }
} else {
    $headers = ['Employee ID', 'Employee Name', 'Department', 'Designation', 'Status', 'Current Basic Salary', 'YTD Gross Paid', 'YTD Net Paid'];
    $where = ['1=1'];
    $execParams = [$year, $year];
    if ($deptId > 0) { $where[] = 'e.department_id = ?'; $execParams[] = $deptId; }
    if ($empId > 0) { $where[] = 'e.id = ?'; $execParams[] = $empId; }

    $stmt = $pdo->prepare(
        'SELECT e.employee_code, e.full_name, d.name AS dept_name, e.designation, e.employment_status, e.basic_salary,
                COALESCE(SUM(CASE WHEN p.payroll_year = ? THEN p.gross_salary ELSE 0 END), 0) AS ytd_gross,
                COALESCE(SUM(CASE WHEN p.payroll_year = ? THEN p.net_salary ELSE 0 END), 0) AS ytd_net
         FROM employees e
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN payroll p ON p.employee_id = e.id
         WHERE ' . implode(' AND ', $where) . '
         GROUP BY e.id, e.employee_code, e.full_name, d.name, e.designation, e.employment_status, e.basic_salary
         ORDER BY e.basic_salary DESC'
    );
    $stmt->execute($execParams);

    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            $r['employee_code'], $r['full_name'], $r['dept_name'] ?: 'Unassigned', $r['designation'] ?: 'Staff',
            $r['employment_status'], number_format((float)$r['basic_salary'], 2),
            number_format((float)$r['ytd_gross'], 2), number_format((float)$r['ytd_net'], 2)
        ];
        $chartLabels[] = $r['full_name'];
        $chartValues[] = round((float)$r['basic_salary'], 2);
    }
}

if ($exportCsv) {
    $filename = $reportType . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

$pageTitle = 'Reports & Analytics';
$pageSubtitle = $reportTitles[$reportType];
$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC')->fetchAll();
$employees = $pdo->query('SELECT id, employee_code, full_name FROM employees ORDER BY full_name ASC')->fetchAll();

$extraHead = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>';
include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4 no-print">
  <div class="luxe-card-body">
    <form method="get" class="row g-3 align-items-end">
      <div class="col-md-3">
        <label class="form-label">Report Type</label>
        <select class="form-select" name="report_type">
          <?php foreach ($reportTitles as $key => $lbl): ?>
            <option value="<?= e($key) ?>" <?= $reportType === $key ? 'selected' : '' ?>><?= e($lbl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label">Start Date</label>
        <input type="date" class="form-control" name="start_date" value="<?= e($startDate) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label">End Date</label>
        <input type="date" class="form-control" name="end_date" value="<?= e($endDate) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label">Month / Year</label>
        <div class="input-group">
          <select class="form-select" name="month">
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= e(substr(monthName($m), 0, 3)) ?></option>
            <?php endfor; ?>
          </select>
          <input type="number" class="form-control" name="year" value="<?= $year ?>" style="max-width: 82px;">
        </div>
      </div>
      <div class="col-md-3">
        <label class="form-label">Department</label>
        <select class="form-select" name="department_id">
          <option value="">All Departments</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= $deptId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">Employee</label>
        <select class="form-select" name="employee_id">
          <option value="">All Employees</option>
          <?php foreach ($employees as $em): ?>
            <option value="<?= (int)$em['id'] ?>" <?= $empId === (int)$em['id'] ? 'selected' : '' ?>><?= e($em['full_name']) ?> (<?= e($em['employee_code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-8 d-flex flex-wrap justify-content-end gap-2">
        <button type="submit" class="btn btn-luxe-primary"><i class="bi bi-bar-chart me-1"></i> Generate Report</button>
        <button type="submit" name="export" value="csv" class="btn btn-luxe-gold"><i class="bi bi-filetype-csv me-1"></i> Export CSV</button>
        <button type="button" onclick="window.print()" class="btn btn-luxe-secondary"><i class="bi bi-printer me-1"></i> Print Report</button>
      </div>
    </form>
  </div>
</div>

<?php if (!empty($chartLabels)): ?>
  <div class="luxe-card mb-4">
    <div class="luxe-card-header">
      <h5 class="mb-0"><?= e($reportTitles[$reportType]) ?> · Visual Summary</h5>
      <span class="badge-luxe badge-luxe-sage"><?= count($rows) ?> Records</span>
    </div>
    <div class="luxe-card-body">
      <canvas id="reportChart" height="90"></canvas>
    </div>
  </div>
<?php endif; ?>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0"><?= e($reportTitles[$reportType]) ?></h5>
    <span class="small" style="color: var(--text-secondary);">Generated <?= e(date('M d, Y h:i A')) ?></span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <?php foreach ($headers as $h): ?>
            <th><?= e($h) ?></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($rows)): ?>
          <tr><td colspan="<?= count($headers) ?>" class="text-center py-4">No records matched your selected report filters.</td></tr>
        <?php else: ?>
          <?php foreach ($rows as $row): ?>
            <tr>
              <?php foreach ($row as $cell): ?>
                <td><?= e((string)$cell) ?></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php
if (!empty($chartLabels)) {
    $extraScripts = '<script>
    document.addEventListener("DOMContentLoaded", function() {
      const p = window.FOREST_LUXE_PALETTE;
      new Chart(document.getElementById("reportChart"), {
        type: "bar",
        data: {
          labels: ' . json_encode($chartLabels) . ',
          datasets: [{
            label: ' . json_encode($reportTitles[$reportType]) . ',
            data: ' . json_encode($chartValues) . ',
            backgroundColor: [p.forestGreen, p.mutedGold, p.sageGreen, p.champagne, p.darkForest],
            borderRadius: 6
          }]
        },
        options: {
          responsive: true,
          plugins: { legend: { display: false } },
          scales: { y: { beginAtZero: true } }
        }
      });
    });
    </script>';
}
include __DIR__ . '/../includes/footer.php';
?>
