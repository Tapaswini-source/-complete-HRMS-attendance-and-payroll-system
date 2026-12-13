<?php
/**
 * Self-Attendance System (Admin, HR, Manager & Employee)
 * Server-side timestamps, duplicate prevention, overnight support, monthly chart & correction requests.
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
    setFlash('danger', 'No employee profile is linked to your account for attendance tracking.');
    redirect(roleDashboardUrl((string)$user['role']));
}

$pageTitle = 'My Attendance';
$pageSubtitle = 'Daily check-in/out, monthly summary chart, and attendance history';

$allowedReturns = [
    'employee/attendance.php',
    'employee/dashboard.php',
    'manager/dashboard.php',
    'hr/dashboard.php',
    'admin/dashboard.php',
];
$returnTo = in_array($_POST['return_to'] ?? '', $allowedReturns, true)
    ? (string)$_POST['return_to']
    : 'employee/attendance.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');
    $now = new DateTimeImmutable('now');
    $nowStr = $now->format('Y-m-d H:i:s');

    if ($action === 'check_in') {
        $open = findOpenAttendanceRecord($pdo, $empId);
        if ($open) {
            setFlash('danger', 'You already have an active check-in from ' . formatDateTime($open['check_in_time']) . '. Please check out first.');
            redirect($returnTo);
        }

        $ctx = resolveWorkdayForCheckIn($pdo, $empId, $now);
        $workday = $ctx['workday'];
        $shift = $ctx['shift'];

        $dupStmt = $pdo->prepare('SELECT id, status FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
        $dupStmt->execute([$empId, $workday]);
        if ($existing = $dupStmt->fetch()) {
            setFlash('danger', 'Attendance for workday ' . formatDate($workday) . ' is already recorded (' . $existing['status'] . '). Duplicate check-in is not permitted.');
            redirect($returnTo);
        }

        $status = calculateAttendanceStatusOnCheckIn($now, $shift, $workday);
        $lateMins = calculateLateMinutes($now, $shift, $workday);

        $ins = $pdo->prepare(
            'INSERT INTO attendance (employee_id, user_id, shift_id, attendance_date, check_in_time, late_minutes, status, remarks)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $empId,
            (int)$user['id'],
            $shift['id'] ?? null,
            $workday,
            $nowStr,
            $lateMins,
            $status,
            'Self check-in (' . ($shift['name'] ?? 'Default') . ')'
        ]);

        logAudit($pdo, (int)$user['id'], 'ATTENDANCE_CHECK_IN', 'attendance', (int)$pdo->lastInsertId(), "Checked in at $nowStr ($status)");
        setFlash('success', "Checked in successfully at " . $now->format('h:i A') . " (Status: $status).");
        redirect($returnTo);
    }

    if ($action === 'check_out') {
        $open = findOpenAttendanceRecord($pdo, $empId);
        if (!$open) {
            setFlash('danger', 'Cannot check out without an active check-in record.');
            redirect($returnTo);
        }
        if (!empty($open['check_out_time'])) {
            setFlash('danger', 'This workday attendance is already completed.');
            redirect($returnTo);
        }

        $hours = calculateWorkingHours((string)$open['check_in_time'], $nowStr);
        $halfDayThreshold = (float)($companySettings['half_day_hours'] ?? 4.0);
        $finalStatus = $open['status'];
        if ($hours < $halfDayThreshold) {
            $finalStatus = 'Half-day';
        }

        $shift = !empty($open['shift_id'])
            ? ['start_time' => $open['start_time'], 'end_time' => $open['end_time'], 'is_overnight' => $open['is_overnight']]
            : getEmployeeShift($pdo, $empId, $open['attendance_date']);
        $earlyMins = calculateEarlyDepartureMinutes($now, $shift, (string)$open['attendance_date']);

        $upd = $pdo->prepare('UPDATE attendance SET check_out_time = ?, working_hours = ?, early_departure_minutes = ?, status = ? WHERE id = ? AND employee_id = ?');
        $upd->execute([$nowStr, $hours, $earlyMins, $finalStatus, (int)$open['id'], $empId]);

        logAudit($pdo, (int)$user['id'], 'ATTENDANCE_CHECK_OUT', 'attendance', (int)$open['id'], "Checked out at $nowStr ($hours hrs, $finalStatus)");
        setFlash('success', "Checked out at " . $now->format('h:i A') . ". Total working hours: " . number_format($hours, 2) . " hrs.");
        redirect($returnTo);
    }

    if ($action === 'request_correction') {
        $attDate = trim((string)($_POST['attendance_date'] ?? ''));
        $inRaw   = trim((string)($_POST['requested_check_in'] ?? ''));
        $outRaw  = trim((string)($_POST['requested_check_out'] ?? ''));
        $reqStat = in_array($_POST['requested_status'] ?? '', ['Present', 'Late', 'Half-day'], true) ? (string)$_POST['requested_status'] : 'Present';
        $reason  = trim((string)($_POST['reason'] ?? ''));

        if ($attDate === '' || $inRaw === '' || $reason === '') {
            setFlash('danger', 'Date, requested check-in time, and reason are required.');
            redirect('employee/attendance.php');
        }

        $inDt = str_replace('T', ' ', $inRaw) . (strlen($inRaw) === 16 ? ':00' : '');
        $outDt = $outRaw !== '' ? str_replace('T', ' ', $outRaw) . (strlen($outRaw) === 16 ? ':00' : '') : null;

        if ($outDt !== null && strtotime($outDt) < strtotime($inDt)) {
            setFlash('danger', 'Requested check-out cannot be earlier than check-in.');
            redirect('employee/attendance.php');
        }

        $exStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
        $exStmt->execute([$empId, $attDate]);
        $old = $exStmt->fetch();

        $ins = $pdo->prepare(
            "INSERT INTO attendance_corrections
             (attendance_id, employee_id, request_type, attendance_date, previous_check_in, previous_check_out, previous_status, previous_remarks, new_check_in, new_check_out, new_status, reason, status, requested_by)
             VALUES (?, ?, 'employee_request', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)"
        );
        $ins->execute([
            $old['id'] ?? null,
            $empId,
            $attDate,
            $old['check_in_time'] ?? null,
            $old['check_out_time'] ?? null,
            $old['status'] ?? null,
            $old['remarks'] ?? null,
            $inDt,
            $outDt,
            $reqStat,
            $reason,
            (int)$user['id']
        ]);
        $reqId = (int)$pdo->lastInsertId();

        notifyHrAndAdmins(
            $pdo,
            'Attendance Correction Request',
            "{$emp['full_name']} ({$emp['employee_code']}) requested an attendance correction for $attDate.",
            'admin/attendance.php',
            'can_manage_attendance'
        );
        logAudit($pdo, (int)$user['id'], 'ATTENDANCE_CORRECTION_REQUESTED', 'attendance_corrections', $reqId, "Requested correction for $attDate: $reason");

        setFlash('success', 'Your attendance correction request has been submitted for HR/Admin approval.');
        redirect('employee/attendance.php');
    }
}

$ctx = resolveWorkdayForCheckIn($pdo, $empId);
$workday = $ctx['workday'];
$shift = $ctx['shift'];
$openRecord = findOpenAttendanceRecord($pdo, $empId);

$todayStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
$todayStmt->execute([$empId, $workday]);
$todayRecord = $todayStmt->fetch() ?: null;

$leaveTodayStmt = $pdo->prepare("SELECT id FROM leave_requests WHERE employee_id = ? AND current_status = 'Approved' AND ? BETWEEN start_date AND end_date LIMIT 1");
$leaveTodayStmt->execute([$empId, $workday]);
$isOnApprovedLeaveToday = (bool)$leaveTodayStmt->fetch();

$filterMonth = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$filterYear  = max(2020, min(2040, (int)($_GET['year'] ?? date('Y'))));

$histStmt = $pdo->prepare(
    'SELECT a.*, s.name AS shift_name
     FROM attendance a
     LEFT JOIN shifts s ON s.id = a.shift_id
     WHERE a.employee_id = ? AND MONTH(a.attendance_date) = ? AND YEAR(a.attendance_date) = ?
     ORDER BY a.attendance_date DESC'
);
$histStmt->execute([$empId, $filterMonth, $filterYear]);
$history = $histStmt->fetchAll();

$pStart = sprintf('%04d-%02d-01', $filterYear, $filterMonth);
$pEnd = (new DateTimeImmutable($pStart))->modify('last day of this month')->format('Y-m-d');
$lvMonStmt = $pdo->prepare("SELECT start_date, end_date FROM leave_requests WHERE employee_id = ? AND current_status = 'Approved' AND start_date <= ? AND end_date >= ?");
$lvMonStmt->execute([$empId, $pEnd, $pStart]);
$approvedLeaveDays = 0;
while ($lr = $lvMonStmt->fetch()) {
    $s = max(new DateTimeImmutable($pStart), new DateTimeImmutable($lr['start_date']));
    $eDt = min(new DateTimeImmutable($pEnd), new DateTimeImmutable($lr['end_date']));
    if ($eDt >= $s) {
        $approvedLeaveDays += ($s->diff($eDt)->days + 1);
    }
}

$totalHours = 0.0;
$presentCnt = 0;
$lateCnt = 0;
$halfCnt = 0;
$absentCnt = 0;
foreach ($history as $h) {
    $totalHours += (float)$h['working_hours'];
    if ($h['status'] === 'Present') $presentCnt++;
    if ($h['status'] === 'Late') $lateCnt++;
    if ($h['status'] === 'Half-day') $halfCnt++;
    if ($h['status'] === 'Absent') $absentCnt++;
}

$myCorrectionsStmt = $pdo->prepare('SELECT * FROM attendance_corrections WHERE employee_id = ? ORDER BY created_at DESC LIMIT 10');
$myCorrectionsStmt->execute([$empId]);
$myCorrections = $myCorrectionsStmt->fetchAll();

$extraHead = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>';
include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div>
      <div class="small text-uppercase fw-semibold" style="color: var(--text-secondary);">
        Workday: <?= e(formatDate($workday)) ?> &bull; Timezone: <?= e($companySettings['timezone'] ?? 'Asia/Kolkata') ?> &bull; Shift: <?= e($shift ? $shift['name'] . ' (' . formatTime($shift['start_time']) . '–' . formatTime($shift['end_time']) . ')' : 'Default') ?>
      </div>
      <?php if ($openRecord): ?>
        <h4 class="mb-0 mt-1">Checked in since <?= e(formatDateTime($openRecord['check_in_time'], 'M d, h:i A')) ?> <span class="badge-luxe <?= e(statusBadgeClass($openRecord['status'])) ?> ms-2"><?= e($openRecord['status']) ?></span></h4>
      <?php elseif ($todayRecord && !empty($todayRecord['check_out_time'])): ?>
        <h4 class="mb-0 mt-1">Completed Workday (<?= number_format((float)$todayRecord['working_hours'], 2) ?> hrs) <span class="badge-luxe <?= e(statusBadgeClass($todayRecord['status'])) ?> ms-2"><?= e($todayRecord['status'] === 'Half-day' ? 'Half Day' : $todayRecord['status']) ?></span></h4>
      <?php elseif ($isOnApprovedLeaveToday): ?>
        <h4 class="mb-0 mt-1">Approved Leave Today <span class="badge-luxe badge-luxe-gold ms-2">On Leave</span></h4>
      <?php else: ?>
        <h4 class="mb-0 mt-1">Ready to Check In</h4>
      <?php endif; ?>
    </div>

    <div class="d-flex flex-wrap gap-2">
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="check_in">
        <button type="submit" class="btn btn-luxe-primary" <?= ($openRecord || $todayRecord || $isOnApprovedLeaveToday) ? 'disabled' : '' ?>>
          <i class="bi bi-fingerprint me-1"></i> Check In
        </button>
      </form>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="check_out">
        <button type="submit" class="btn btn-luxe-gold" <?= !$openRecord ? 'disabled' : '' ?>>
          <i class="bi bi-box-arrow-right me-1"></i> Check Out
        </button>
      </form>
      <button type="button" class="btn btn-luxe-outline" data-bs-toggle="modal" data-bs-target="#reqCorrectionModal">
        <i class="bi bi-pencil-square me-1"></i> Request Correction
      </button>
    </div>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-primary"><div class="stat-label">Present</div><div class="stat-value"><?= $presentCnt ?></div></div></div>
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-gold"><div class="stat-label">Late</div><div class="stat-value"><?= $lateCnt ?></div></div></div>
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-sage"><div class="stat-label">Half Day</div><div class="stat-value"><?= $halfCnt ?></div></div></div>
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-champagne"><div class="stat-label">Absent</div><div class="stat-value"><?= $absentCnt ?></div></div></div>
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-gold"><div class="stat-label">On Leave</div><div class="stat-value"><?= $approvedLeaveDays ?></div></div></div>
  <div class="col-6 col-md-4 col-xl-2"><div class="stat-card stat-card-sage"><div class="stat-label">Total Hours</div><div class="stat-value"><?= number_format($totalHours, 1) ?>h</div></div></div>
</div>

<div class="row g-4 mb-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Monthly Attendance Chart</h5>
        <span class="badge-luxe badge-luxe-sage"><?= e(monthName($filterMonth) . ' ' . $filterYear) ?></span>
      </div>
      <div class="luxe-card-body d-flex align-items-center justify-content-center">
        <canvas id="empMonthlyAttChart" height="220"></canvas>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">My Correction Requests</h5>
        <button type="button" class="btn btn-sm btn-luxe-outline" data-bs-toggle="modal" data-bs-target="#reqCorrectionModal">New Request</button>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Date</th><th>Requested Time</th><th>Reason</th><th>Status</th></tr></thead>
          <tbody>
            <?php if (empty($myCorrections)): ?>
              <tr><td colspan="4" class="text-center py-4">No attendance correction requests submitted.</td></tr>
            <?php else: ?>
              <?php foreach ($myCorrections as $mc): ?>
                <tr>
                  <td class="fw-semibold"><?= e(formatDate($mc['attendance_date'])) ?></td>
                  <td class="small"><?= e(formatDateTime($mc['new_check_in'], 'h:i A')) ?> – <?= e(formatDateTime($mc['new_check_out'], 'h:i A')) ?> (<?= e($mc['new_status']) ?>)</td>
                  <td class="small"><?= e($mc['reason']) ?></td>
                  <td><span class="badge-luxe <?= e(statusBadgeClass($mc['status'])) ?>"><?= e($mc['status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header flex-wrap">
    <h5 class="mb-0">Attendance History · <?= e(monthName($filterMonth) . ' ' . $filterYear) ?></h5>
    <form method="get" class="d-flex gap-2">
      <select class="form-select form-select-sm" name="month">
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= $filterMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
        <?php endfor; ?>
      </select>
      <input type="number" class="form-control form-control-sm" name="year" value="<?= $filterYear ?>" style="width: 90px;">
      <button type="submit" class="btn btn-sm btn-luxe-primary">View</button>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Date</th><th>Shift</th><th>Check-in</th><th>Check-out</th><th>Working Hours</th><th>Status</th><th>Remarks</th></tr></thead>
      <tbody>
        <?php if (empty($history)): ?>
          <tr><td colspan="7" class="text-center py-4">No attendance entries for <?= e(monthName($filterMonth) . ' ' . $filterYear) ?>.</td></tr>
        <?php else: ?>
          <?php foreach ($history as $row): ?>
            <tr>
              <td class="fw-semibold"><?= e(formatDate($row['attendance_date'])) ?></td>
              <td><?= e($row['shift_name'] ?: 'Default') ?></td>
              <td><?= e(formatDateTime($row['check_in_time'], 'M d, h:i A')) ?></td>
              <td><?= e(formatDateTime($row['check_out_time'], 'M d, h:i A')) ?></td>
              <td class="fw-semibold"><?= number_format((float)$row['working_hours'], 2) ?> hrs</td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($row['status'])) ?>"><?= e($row['status'] === 'Half-day' ? 'Half Day' : $row['status']) ?></span></td>
              <td class="small"><?= e($row['remarks'] ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Request Attendance Correction Modal -->
<div class="modal fade" id="reqCorrectionModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="request_correction">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Request Attendance Correction</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Workday Date *</label>
            <input type="date" class="form-control" name="attendance_date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label">Requested Status *</label>
            <select class="form-select" name="requested_status">
              <option value="Present">Present</option>
              <option value="Late">Late</option>
              <option value="Half-day">Half Day</option>
            </select>
          </div>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Check-in Time *</label>
            <input type="datetime-local" class="form-control" name="requested_check_in" required>
          </div>
          <div class="col-6">
            <label class="form-label">Check-out Time</label>
            <input type="datetime-local" class="form-control" name="requested_check_out">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Reason *</label>
          <textarea class="form-control" name="reason" rows="2" required placeholder="Explain missed punch or timing discrepancy"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Submit Request</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const p = window.FOREST_LUXE_PALETTE;
  new Chart(document.getElementById("empMonthlyAttChart"), {
    type: "doughnut",
    data: {
      labels: ["Present", "Late", "Half Day", "Absent", "On Leave"],
      datasets: [{
        data: [' . $presentCnt . ', ' . $lateCnt . ', ' . $halfCnt . ', ' . $absentCnt . ', ' . $approvedLeaveDays . '],
        backgroundColor: [p.forestGreen, p.mutedGold, p.sageGreen, "#8E352E", p.champagne],
        borderColor: "#FFFFFF",
        borderWidth: 2
      }]
    },
    options: {
      responsive: true,
      plugins: { legend: { position: "bottom" } }
    }
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
