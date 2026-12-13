<?php
/**
 * Admin Attendance Monitoring, Anomaly Detection, Correction Requests & Audit History
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'hr']);
requirePermission('can_manage_attendance');

$pageTitle = 'Attendance Monitoring & Corrections';
$pageSubtitle = 'Real-time presence, anomaly detection, employee correction requests, and audited adjustments';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_correction' || $action === 'add_record') {
        $attId   = (int)($_POST['attendance_id'] ?? 0);
        $empId   = (int)($_POST['employee_id'] ?? 0);
        $attDate = trim((string)($_POST['attendance_date'] ?? ''));
        $inRaw   = trim((string)($_POST['check_in_time'] ?? ''));
        $outRaw  = trim((string)($_POST['check_out_time'] ?? ''));
        $status  = in_array($_POST['status'] ?? '', ['Present', 'Absent', 'Late', 'Half-day', 'On Leave'], true) ? (string)$_POST['status'] : 'Present';
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        if ($attDate === '' || $remarks === '') {
            setFlash('danger', 'Attendance date and audit reason/remarks are required.');
            redirect('admin/attendance.php');
        }

        $checkInDt = $inRaw !== '' ? str_replace('T', ' ', $inRaw) . (strlen($inRaw) === 16 ? ':00' : '') : null;
        $checkOutDt = $outRaw !== '' ? str_replace('T', ' ', $outRaw) . (strlen($outRaw) === 16 ? ':00' : '') : null;

        if ($checkOutDt !== null && $checkInDt === null) {
            setFlash('danger', 'Cannot record a check-out time without a check-in time.');
            redirect('admin/attendance.php');
        }

        $workingHours = 0.00;
        $lateMinutes = 0;
        $earlyMinutes = 0;

        if ($checkInDt !== null && $checkOutDt !== null) {
            if (strtotime($checkOutDt) < strtotime($checkInDt)) {
                setFlash('danger', 'Check-out timestamp cannot be earlier than check-in timestamp.');
                redirect('admin/attendance.php');
            }
            $workingHours = calculateWorkingHours($checkInDt, $checkOutDt);
        }

        $pdo->beginTransaction();
        try {
            if ($action === 'add_record') {
                if ((currentUser()['role'] ?? '') === 'hr' && $empId === (int)(currentUser()['employee_id'] ?? 0)) {
                    throw new RuntimeException('HR users cannot manually add or modify their own attendance records.');
                }
                if ($empId <= 0) {
                    throw new RuntimeException('Please select an employee.');
                }
                $dup = $pdo->prepare('SELECT id FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
                $dup->execute([$empId, $attDate]);
                if ($dup->fetch()) {
                    throw new RuntimeException('An attendance record already exists for this employee on ' . $attDate . '. Use Edit on that row instead.');
                }

                $shift = getEmployeeShift($pdo, $empId, $attDate);
                if ($checkInDt !== null) {
                    $lateMinutes = calculateLateMinutes(new DateTimeImmutable($checkInDt), $shift, $attDate);
                }
                if ($checkOutDt !== null) {
                    $earlyMinutes = calculateEarlyDepartureMinutes(new DateTimeImmutable($checkOutDt), $shift, $attDate);
                }

                $ins = $pdo->prepare(
                    'INSERT INTO attendance (employee_id, shift_id, attendance_date, check_in_time, check_out_time, working_hours, early_departure_minutes, late_minutes, status, remarks, corrected_by, corrected_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
                );
                $ins->execute([$empId, $shift['id'] ?? null, $attDate, $checkInDt, $checkOutDt, $workingHours, $earlyMinutes, $lateMinutes, $status, $remarks, (int)$_SESSION['user_id']]);
                $newId = (int)$pdo->lastInsertId();

                $newSnap = json_encode(['check_in' => $checkInDt, 'check_out' => $checkOutDt, 'status' => $status, 'hours' => $workingHours, 'remarks' => $remarks]);
                $pdo->prepare(
                    "INSERT INTO attendance_corrections (attendance_id, employee_id, request_type, attendance_date, new_check_in, new_check_out, new_status, new_remarks, reason, status, corrected_by, reviewed_at)
                     VALUES (?, ?, 'admin_correction', ?, ?, ?, ?, ?, ?, 'Applied', ?, NOW())"
                )->execute([$newId, $empId, $attDate, $checkInDt, $checkOutDt, $status, $remarks, $remarks, (int)$_SESSION['user_id']]);

                logAudit(
                    $pdo,
                    (int)$_SESSION['user_id'],
                    'ATTENDANCE_ADMIN_CREATED',
                    'attendance',
                    $newId,
                    "Admin created attendance ($status) on $attDate for employee #$empId",
                    null,
                    $newSnap
                );

                $emp = getEmployeeById($pdo, $empId);
                if ($emp) {
                    addNotification($pdo, (int)$emp['user_id'], 'Attendance Recorded by HR', "HR recorded your attendance for $attDate as $status.", 'employee/attendance.php');
                }
                $pdo->commit();
                setFlash('success', 'Attendance record added with audit trail.');
            } else {
                $existing = $pdo->prepare('SELECT a.*, e.user_id AS emp_user_id, e.full_name, e.employee_code FROM attendance a JOIN employees e ON e.id = a.employee_id WHERE a.id = ? FOR UPDATE');
                $existing->execute([$attId]);
                $old = $existing->fetch();
                if (!$old) {
                    throw new RuntimeException('Attendance record not found.');
                }
                if ((currentUser()['role'] ?? '') === 'hr' && (int)$old['employee_id'] === (int)(currentUser()['employee_id'] ?? 0)) {
                    throw new RuntimeException('HR users cannot manually correct their own attendance records.');
                }

                $shift = getEmployeeShift($pdo, (int)$old['employee_id'], $old['attendance_date']);
                if ($checkInDt !== null) {
                    $lateMinutes = calculateLateMinutes(new DateTimeImmutable($checkInDt), $shift, $old['attendance_date']);
                }
                if ($checkOutDt !== null) {
                    $earlyMinutes = calculateEarlyDepartureMinutes(new DateTimeImmutable($checkOutDt), $shift, $old['attendance_date']);
                }

                $upd = $pdo->prepare(
                    'UPDATE attendance
                     SET check_in_time = ?, check_out_time = ?, working_hours = ?, early_departure_minutes = ?, late_minutes = ?, status = ?, remarks = ?, corrected_by = ?, corrected_at = NOW()
                     WHERE id = ?'
                );
                $upd->execute([$checkInDt, $checkOutDt, $workingHours, $earlyMinutes, $lateMinutes, $status, $remarks, (int)$_SESSION['user_id'], $attId]);

                $prevSnap = json_encode([
                    'check_in' => $old['check_in_time'],
                    'check_out' => $old['check_out_time'],
                    'status' => $old['status'],
                    'hours' => $old['working_hours'],
                    'remarks' => $old['remarks'],
                ]);
                $newSnap = json_encode([
                    'check_in' => $checkInDt,
                    'check_out' => $checkOutDt,
                    'status' => $status,
                    'hours' => $workingHours,
                    'remarks' => $remarks,
                ]);

                $pdo->prepare(
                    "INSERT INTO attendance_corrections
                     (attendance_id, employee_id, request_type, attendance_date, previous_check_in, previous_check_out, previous_status, previous_remarks, new_check_in, new_check_out, new_status, new_remarks, reason, status, corrected_by, reviewed_at)
                     VALUES (?, ?, 'admin_correction', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Applied', ?, NOW())"
                )->execute([
                    $attId, (int)$old['employee_id'], $old['attendance_date'],
                    $old['check_in_time'], $old['check_out_time'], $old['status'], $old['remarks'],
                    $checkInDt, $checkOutDt, $status, $remarks, $remarks, (int)$_SESSION['user_id']
                ]);

                logAudit(
                    $pdo,
                    (int)$_SESSION['user_id'],
                    'ATTENDANCE_CORRECTED',
                    'attendance',
                    $attId,
                    "Corrected {$old['attendance_date']} for {$old['full_name']} ({$old['employee_code']}): {$old['status']} -> $status",
                    $prevSnap,
                    $newSnap
                );

                addNotification(
                    $pdo,
                    (int)$old['emp_user_id'],
                    'Attendance Corrected by Admin',
                    "Your attendance for {$old['attendance_date']} was updated to $status ($remarks).",
                    'employee/attendance.php'
                );

                $pdo->commit();
                setFlash('success', 'Attendance corrected. Previous values and audit record saved.');
            }
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/attendance.php?month=' . substr($attDate, 5, 2) . '&year=' . substr($attDate, 0, 4));
    }

    if ($action === 'review_correction_request') {
        $corrId = (int)($_POST['correction_id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');
        $adminNote = trim((string)($_POST['admin_note'] ?? ''));

        if ($corrId <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
            setFlash('danger', 'Invalid correction review request.');
            redirect('admin/attendance.php');
        }

        $pdo->beginTransaction();
        try {
            $cStmt = $pdo->prepare(
                "SELECT ac.*, e.user_id AS emp_user_id, e.full_name, e.employee_code
                 FROM attendance_corrections ac
                 JOIN employees e ON e.id = ac.employee_id
                 WHERE ac.id = ? AND ac.status = 'Pending' FOR UPDATE"
            );
            $cStmt->execute([$corrId]);
            $req = $cStmt->fetch();
            if (!$req) {
                throw new RuntimeException('Pending correction request not found.');
            }
            if ((currentUser()['role'] ?? '') === 'hr' && (int)$req['employee_id'] === (int)(currentUser()['employee_id'] ?? 0)) {
                throw new RuntimeException('HR users cannot approve or reject their own attendance correction requests.');
            }

            if ($decision === 'Approved') {
                $empId = (int)$req['employee_id'];
                $attDate = $req['attendance_date'];
                $inDt = $req['new_check_in'];
                $outDt = $req['new_check_out'];
                $newStatus = $req['new_status'] ?: 'Present';
                $hrs = ($inDt && $outDt) ? calculateWorkingHours($inDt, $outDt) : 0.00;
                $shift = getEmployeeShift($pdo, $empId, $attDate);
                $lateM = $inDt ? calculateLateMinutes(new DateTimeImmutable($inDt), $shift, $attDate) : 0;
                $earlyM = $outDt ? calculateEarlyDepartureMinutes(new DateTimeImmutable($outDt), $shift, $attDate) : 0;

                $existingAtt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
                $existingAtt->execute([$empId, $attDate]);
                $oldAtt = $existingAtt->fetch();

                $prevJson = $oldAtt ? json_encode([
                    'check_in' => $oldAtt['check_in_time'], 'check_out' => $oldAtt['check_out_time'], 'status' => $oldAtt['status']
                ]) : null;
                $newJson = json_encode(['check_in' => $inDt, 'check_out' => $outDt, 'status' => $newStatus, 'hours' => $hrs]);

                if ($oldAtt) {
                    $pdo->prepare(
                        'UPDATE attendance SET check_in_time = ?, check_out_time = ?, working_hours = ?, early_departure_minutes = ?, late_minutes = ?, status = ?, remarks = ?, corrected_by = ?, corrected_at = NOW() WHERE id = ?'
                    )->execute([$inDt, $outDt, $hrs, $earlyM, $lateM, $newStatus, $req['reason'] . ($adminNote ? " | HR: $adminNote" : ''), (int)$_SESSION['user_id'], (int)$oldAtt['id']]);
                    $attId = (int)$oldAtt['id'];
                } else {
                    $pdo->prepare(
                        'INSERT INTO attendance (employee_id, shift_id, attendance_date, check_in_time, check_out_time, working_hours, early_departure_minutes, late_minutes, status, remarks, corrected_by, corrected_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
                    )->execute([$empId, $shift['id'] ?? null, $attDate, $inDt, $outDt, $hrs, $earlyM, $lateM, $newStatus, $req['reason'], (int)$_SESSION['user_id']]);
                    $attId = (int)$pdo->lastInsertId();
                }

                $pdo->prepare("UPDATE attendance_corrections SET attendance_id = ?, status = 'Approved', corrected_by = ?, reviewed_at = NOW(), new_remarks = ? WHERE id = ?")
                    ->execute([$attId, (int)$_SESSION['user_id'], $adminNote ?: 'Approved', $corrId]);

                logAudit($pdo, (int)$_SESSION['user_id'], 'ATTENDANCE_CORRECTION_APPROVED', 'attendance', $attId, "Approved employee correction #$corrId for {$req['full_name']} ($attDate)", $prevJson, $newJson);
                addNotification($pdo, (int)$req['emp_user_id'], 'Attendance Correction Approved', "Your attendance correction request for $attDate was approved and applied.", 'employee/attendance.php');
            } else {
                $pdo->prepare("UPDATE attendance_corrections SET status = 'Rejected', corrected_by = ?, reviewed_at = NOW(), new_remarks = ? WHERE id = ?")
                    ->execute([(int)$_SESSION['user_id'], $adminNote ?: 'Rejected by HR', $corrId]);
                logAudit($pdo, (int)$_SESSION['user_id'], 'ATTENDANCE_CORRECTION_REJECTED', 'attendance_corrections', $corrId, "Rejected correction #$corrId: $adminNote");
                addNotification($pdo, (int)$req['emp_user_id'], 'Attendance Correction Rejected', "Your attendance correction request for {$req['attendance_date']} was rejected" . ($adminNote ? ": $adminNote" : '.'), 'employee/attendance.php');
            }

            $pdo->commit();
            setFlash('success', "Attendance correction request #$corrId marked as $decision.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/attendance.php');
    }
}

// Filters
$search       = trim((string)($_GET['q'] ?? ''));
$filterDate   = trim((string)($_GET['date'] ?? ''));
$filterMonth  = (int)($_GET['month'] ?? date('n'));
$filterYear   = (int)($_GET['year'] ?? date('Y'));
$filterDept   = (int)($_GET['department_id'] ?? 0);
$filterEmp    = (int)($_GET['employee_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? ''));
$monitorView  = trim((string)($_GET['view'] ?? 'all'));

$where = [];
$params = [];

if ($monitorView === 'checked_in') {
    $where[] = 'a.check_in_time IS NOT NULL AND a.check_out_time IS NULL AND a.attendance_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)';
} elseif ($filterDate !== '') {
    $where[] = 'a.attendance_date = ?';
    $params[] = $filterDate;
} else {
    $where[] = 'MONTH(a.attendance_date) = ? AND YEAR(a.attendance_date) = ?';
    $params[] = $filterMonth;
    $params[] = $filterYear;
}

if ($monitorView === 'late') {
    $where[] = "(a.status = 'Late' OR a.late_minutes > 0)";
} elseif ($monitorView === 'early') {
    $where[] = 'a.early_departure_minutes > 0';
} elseif ($monitorView === 'incomplete') {
    $where[] = 'a.check_in_time IS NOT NULL AND a.check_out_time IS NULL';
} elseif ($monitorView === 'absent') {
    $where[] = "a.status = 'Absent'";
}

if ($search !== '') {
    $where[] = '(e.full_name LIKE ? OR e.employee_code LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($filterDept > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $filterDept;
}
if ($filterEmp > 0) {
    $where[] = 'a.employee_id = ?';
    $params[] = $filterEmp;
}
if ($filterStatus !== '') {
    $where[] = 'a.status = ?';
    $params[] = $filterStatus;
}

$sql = 'SELECT a.*, e.id AS emp_pk, e.employee_code, e.full_name, d.name AS department_name,
               s.name AS shift_name, s.start_time AS shift_start, s.end_time AS shift_end, cu.email AS corrector_email
        FROM attendance a
        JOIN employees e ON e.id = a.employee_id
        LEFT JOIN departments d ON d.id = e.department_id
        LEFT JOIN shifts s ON s.id = a.shift_id
        LEFT JOIN users cu ON cu.id = a.corrected_by
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY a.attendance_date DESC, a.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

// Live Today Monitoring KPIs
$checkedInNow = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE check_in_time IS NOT NULL AND check_out_time IS NULL AND attendance_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)")->fetchColumn();
$lateTodayCount = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE() AND (status = 'Late' OR late_minutes > 0)")->fetchColumn();
$earlyTodayCount = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE() AND early_departure_minutes > 0")->fetchColumn();
$incompleteCount = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE check_in_time IS NOT NULL AND check_out_time IS NULL AND attendance_date < CURDATE()")->fetchColumn();

// Active employees not checked in today and not on approved leave today
$absentTodayList = $pdo->query(
    "SELECT e.id, e.employee_code, e.full_name, d.name AS department_name
     FROM employees e
     LEFT JOIN departments d ON d.id = e.department_id
     WHERE e.employment_status = 'Active'
       AND NOT EXISTS (SELECT 1 FROM attendance a WHERE a.employee_id = e.id AND a.attendance_date = CURDATE() AND a.status != 'Absent')
       AND NOT EXISTS (SELECT 1 FROM leave_requests lr WHERE lr.employee_id = e.id AND lr.current_status = 'Approved' AND CURDATE() BETWEEN lr.start_date AND lr.end_date)
     ORDER BY e.full_name ASC"
)->fetchAll();

// Pending employee correction requests
$pendingCorrections = $pdo->query(
    "SELECT ac.*, e.employee_code, e.full_name, d.name AS department_name
     FROM attendance_corrections ac
     JOIN employees e ON e.id = ac.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     WHERE ac.status = 'Pending'
     ORDER BY ac.created_at ASC"
)->fetchAll();

// Correction history
$correctionHistory = $pdo->query(
    "SELECT ac.*, e.employee_code, e.full_name, cu.email AS corrector_email
     FROM attendance_corrections ac
     JOIN employees e ON e.id = ac.employee_id
     LEFT JOIN users cu ON cu.id = ac.corrected_by
     ORDER BY ac.created_at DESC
     LIMIT 25"
)->fetchAll();

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC')->fetchAll();
$employees = $pdo->query("SELECT id, employee_code, full_name FROM employees WHERE employment_status IN ('Active','On Leave') ORDER BY full_name ASC")->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<!-- Monitoring KPI Cards -->
<div class="row g-3 mb-4">
  <div class="col-6 col-xl">
    <a href="<?= e(url('admin/attendance.php?view=checked_in')) ?>" class="text-decoration-none">
      <div class="stat-card stat-card-primary">
        <div class="stat-label">Checked In Now</div>
        <div class="stat-value"><?= $checkedInNow ?></div>
        <div class="stat-meta">Active shifts</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-xl">
    <a href="<?= e(url('admin/attendance.php?view=late')) ?>" class="text-decoration-none">
      <div class="stat-card stat-card-gold">
        <div class="stat-label">Late Today</div>
        <div class="stat-value"><?= $lateTodayCount ?></div>
        <div class="stat-meta">After grace window</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-xl">
    <a href="<?= e(url('admin/attendance.php?view=early')) ?>" class="text-decoration-none">
      <div class="stat-card stat-card-champagne">
        <div class="stat-label">Early Departures</div>
        <div class="stat-value"><?= $earlyTodayCount ?></div>
        <div class="stat-meta">Left before shift end</div>
      </div>
    </a>
  </div>
  <div class="col-6 col-xl">
    <a href="<?= e(url('admin/attendance.php?view=incomplete')) ?>" class="text-decoration-none">
      <div class="stat-card stat-card-sage">
        <div class="stat-label">Incomplete Past</div>
        <div class="stat-value"><?= $incompleteCount ?></div>
        <div class="stat-meta">Missing check-out</div>
      </div>
    </a>
  </div>
  <div class="col-12 col-xl">
    <div class="stat-card stat-card-champagne">
      <div class="stat-label">Absent Today</div>
      <div class="stat-value"><?= count($absentTodayList) ?></div>
      <div class="stat-meta">Not checked in / no leave</div>
    </div>
  </div>
</div>

<!-- Filter & Search Bar -->
<div class="luxe-card mb-4">
  <div class="luxe-card-body">
    <div class="d-flex flex-wrap gap-2 mb-3">
      <?php
        $views = [
            'all' => 'All Logs',
            'checked_in' => 'Currently Checked In (' . $checkedInNow . ')',
            'late' => 'Late Arrivals',
            'early' => 'Early Departures',
            'incomplete' => 'Incomplete Records',
            'absent' => 'Absent Logs',
        ];
        foreach ($views as $vk => $vl):
      ?>
        <a href="<?= e(url('admin/attendance.php?view=' . $vk)) ?>"
           class="btn btn-sm <?= $monitorView === $vk ? 'btn-luxe-primary' : 'btn-luxe-outline' ?>">
          <?= e($vl) ?>
        </a>
      <?php endforeach; ?>
    </div>

    <form method="get" class="row g-3 align-items-end">
      <input type="hidden" name="view" value="<?= e($monitorView) ?>">
      <div class="col-md-3">
        <label class="form-label">Search Name / ID</label>
        <input type="text" class="form-control" name="q" value="<?= e($search) ?>" placeholder="Name or EMP-0001">
      </div>
      <div class="col-md-2">
        <label class="form-label">Specific Date</label>
        <input type="date" class="form-control" name="date" value="<?= e($filterDate) ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label">Month / Year</label>
        <div class="input-group">
          <select class="form-select" name="month">
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <option value="<?= $m ?>" <?= $filterMonth === $m ? 'selected' : '' ?>><?= e(substr(monthName($m), 0, 3)) ?></option>
            <?php endfor; ?>
          </select>
          <input type="number" class="form-control" name="year" value="<?= $filterYear ?>" style="max-width: 78px;">
        </div>
      </div>
      <div class="col-md-2">
        <label class="form-label">Department</label>
        <select class="form-select" name="department_id">
          <option value="">All</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= $filterDept === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3 d-flex gap-2">
        <button type="submit" class="btn btn-luxe-primary flex-grow-1"><i class="bi bi-funnel me-1"></i> Filter</button>
        <a href="<?= e(url('admin/attendance.php')) ?>" class="btn btn-luxe-outline">Reset</a>
        <button type="button" class="btn btn-luxe-gold" data-bs-toggle="modal" data-bs-target="#addAttendanceModal">
          <i class="bi bi-plus-lg"></i> Record
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Pending Employee Attendance Correction Requests -->
<?php if (!empty($pendingCorrections)): ?>
  <div class="luxe-card mb-4" style="border-color: var(--muted-gold);">
    <div class="luxe-card-header" style="background: var(--gold-tint);">
      <h5 class="mb-0"><i class="bi bi-exclamation-circle-fill me-2" style="color: var(--muted-gold);"></i>Employee Attendance Correction Requests (<?= count($pendingCorrections) ?>)</h5>
    </div>
    <div class="table-responsive">
      <table class="table table-luxe">
        <thead><tr><th>Employee</th><th>Date</th><th>Requested Times &amp; Status</th><th>Reason</th><th class="text-end">Action</th></tr></thead>
        <tbody>
          <?php foreach ($pendingCorrections as $pc): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($pc['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($pc['employee_code']) ?> &bull; <?= e($pc['department_name'] ?: '—') ?></div>
              </td>
              <td class="fw-semibold"><?= e(formatDate($pc['attendance_date'])) ?></td>
              <td class="small">
                In: <strong><?= e(formatDateTime($pc['new_check_in'], 'h:i A')) ?></strong> &bull;
                Out: <strong><?= e(formatDateTime($pc['new_check_out'], 'h:i A')) ?></strong> &bull;
                Status: <span class="badge-luxe <?= e(statusBadgeClass($pc['new_status'] ?: 'Present')) ?>"><?= e($pc['new_status'] ?: 'Present') ?></span>
              </td>
              <td class="small"><?= e($pc['reason']) ?></td>
              <td class="text-end text-nowrap">
                <form method="post" class="d-inline">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="review_correction_request">
                  <input type="hidden" name="correction_id" value="<?= (int)$pc['id'] ?>">
                  <input type="hidden" name="decision" value="Approved">
                  <button type="submit" class="btn btn-sm btn-luxe-primary"><i class="bi bi-check-lg"></i> Approve &amp; Apply</button>
                </form>
                <form method="post" class="d-inline">
                  <?= csrfField() ?>
                  <input type="hidden" name="action" value="review_correction_request">
                  <input type="hidden" name="correction_id" value="<?= (int)$pc['id'] ?>">
                  <input type="hidden" name="decision" value="Rejected">
                  <input type="hidden" name="admin_note" value="Declined by HR Admin">
                  <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i> Reject</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<!-- Main Attendance Table -->
<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">Attendance Logs (<?= count($records) ?>)</h5>
    <span class="badge-luxe badge-luxe-sage">All manual edits recorded in audit_logs</span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Employee ID</th>
          <th>Employee Name</th>
          <th>Department</th>
          <th>Date</th>
          <th>Check-in</th>
          <th>Check-out</th>
          <th>Working Hours</th>
          <th>Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($records)): ?>
          <tr><td colspan="9" class="text-center py-4">No attendance records matched the selected filters.</td></tr>
        <?php else: ?>
          <?php foreach ($records as $r): ?>
            <tr>
              <td class="fw-bold"><?= e($r['employee_code']) ?></td>
              <td>
                <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);">
                  <?= e($r['shift_name'] ?: 'Default Shift') ?>
                  <?php if ((int)$r['late_minutes'] > 0): ?>
                    &bull; <span class="text-warning fw-semibold">Late <?= (int)$r['late_minutes'] ?>m</span>
                  <?php endif; ?>
                  <?php if ((int)$r['early_departure_minutes'] > 0): ?>
                    &bull; <span class="text-danger fw-semibold">Early -<?= (int)$r['early_departure_minutes'] ?>m</span>
                  <?php endif; ?>
                </div>
              </td>
              <td><?= e($r['department_name'] ?: 'Unassigned') ?></td>
              <td class="fw-semibold"><?= e(formatDate($r['attendance_date'])) ?></td>
              <td><?= e(formatDateTime($r['check_in_time'], 'M d, h:i A')) ?></td>
              <td>
                <?php if (!empty($r['check_out_time'])): ?>
                  <?= e(formatDateTime($r['check_out_time'], 'M d, h:i A')) ?>
                <?php elseif (!empty($r['check_in_time'])): ?>
                  <span class="badge-luxe badge-luxe-gold">Active / Incomplete</span>
                <?php else: ?>
                  —
                <?php endif; ?>
              </td>
              <td class="fw-semibold"><?= number_format((float)$r['working_hours'], 2) ?> hrs</td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['status'])) ?>"><?= e($r['status']) ?></span></td>
              <td class="text-end text-nowrap">
                <a href="<?= e(url('admin/employee_view.php?id=' . (int)$r['emp_pk'])) ?>" class="btn btn-sm btn-luxe-outline" title="View Employee Details">
                  <i class="bi bi-eye"></i> View Details
                </a>
                <button type="button" class="btn btn-sm btn-luxe-secondary edit-att-btn"
                        data-att='<?= e(json_encode([
                            'id' => (int)$r['id'],
                            'employee_name' => $r['full_name'] . ' (' . $r['employee_code'] . ')',
                            'attendance_date' => $r['attendance_date'],
                            'check_in_time' => $r['check_in_time'] ? str_replace(' ', 'T', substr($r['check_in_time'], 0, 16)) : '',
                            'check_out_time' => $r['check_out_time'] ? str_replace(' ', 'T', substr($r['check_out_time'], 0, 16)) : '',
                            'prev_in_disp' => formatDateTime($r['check_in_time']),
                            'prev_out_disp' => formatDateTime($r['check_out_time']),
                            'status' => $r['status'],
                            'remarks' => $r['remarks'] ?? '',
                        ])) ?>'
                        data-bs-toggle="modal" data-bs-target="#correctAttendanceModal">
                  <i class="bi bi-pencil-square"></i> Correct
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Employees Not Checked In Today + Attendance Correction History -->
<div class="row g-4">
  <div class="col-lg-4">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0">Absent / Not Checked In Today (<?= count($absentTodayList) ?>)</h5>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Employee</th><th>Department</th></tr></thead>
          <tbody>
            <?php if (empty($absentTodayList)): ?>
              <tr><td colspan="2" class="text-center py-3">All active staff are accounted for today.</td></tr>
            <?php else: ?>
              <?php foreach ($absentTodayList as $ab): ?>
                <tr>
                  <td>
                    <a href="<?= e(url('admin/employee_view.php?id=' . (int)$ab['id'])) ?>" class="fw-semibold"><?= e($ab['full_name']) ?></a>
                    <div class="small" style="color: var(--text-secondary);"><?= e($ab['employee_code']) ?></div>
                  </td>
                  <td class="small"><?= e($ab['department_name'] ?: 'Unassigned') ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Attendance Correction Audit History</h5>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead><tr><th>Date</th><th>Employee</th><th>Previous &rarr; Updated</th><th>Reason</th><th>Actor</th><th>Status</th></tr></thead>
          <tbody>
            <?php if (empty($correctionHistory)): ?>
              <tr><td colspan="6" class="text-center py-4">No attendance corrections recorded yet.</td></tr>
            <?php else: ?>
              <?php foreach ($correctionHistory as $ch): ?>
                <tr>
                  <td class="small fw-semibold"><?= e(formatDate($ch['attendance_date'])) ?></td>
                  <td class="small">
                    <div class="fw-semibold"><?= e($ch['full_name']) ?></div>
                    <div style="color: var(--text-secondary);"><?= e($ch['employee_code']) ?></div>
                  </td>
                  <td class="small">
                    <div><span class="text-muted">Prev:</span> <?= e($ch['previous_status'] ?: 'None') ?> (<?= e(formatDateTime($ch['previous_check_in'], 'h:i A')) ?>–<?= e(formatDateTime($ch['previous_check_out'], 'h:i A')) ?>)</div>
                    <div><span class="fw-semibold">New:</span> <?= e($ch['new_status'] ?: '—') ?> (<?= e(formatDateTime($ch['new_check_in'], 'h:i A')) ?>–<?= e(formatDateTime($ch['new_check_out'], 'h:i A')) ?>)</div>
                  </td>
                  <td class="small"><?= e($ch['reason']) ?></td>
                  <td class="small">
                    <?= e($ch['corrector_email'] ?: 'Pending') ?>
                    <div style="font-size: 0.7rem; color: var(--text-secondary);"><?= e(formatDateTime($ch['reviewed_at'] ?: $ch['created_at'])) ?></div>
                  </td>
                  <td><span class="badge-luxe <?= e(statusBadgeClass($ch['status'])) ?>"><?= e($ch['status']) ?></span></td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- Add Attendance Record Modal -->
<div class="modal fade" id="addAttendanceModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="add_record">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Record Attendance Entry</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Employee *</label>
          <select class="form-select" name="employee_id" required>
            <option value="">Select Employee</option>
            <?php foreach ($employees as $em): ?>
              <option value="<?= (int)$em['id'] ?>"><?= e($em['full_name']) ?> (<?= e($em['employee_code']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Workday Date *</label>
            <input type="date" class="form-control" name="attendance_date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-6">
            <label class="form-label">Status *</label>
            <select class="form-select" name="status">
              <option value="Present">Present</option>
              <option value="Late">Late</option>
              <option value="Half-day">Half-day</option>
              <option value="Absent">Absent</option>
              <option value="On Leave">On Leave</option>
            </select>
          </div>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Check-in Timestamp</label>
            <input type="datetime-local" class="form-control" name="check_in_time">
          </div>
          <div class="col-6">
            <label class="form-label">Check-out Timestamp</label>
            <input type="datetime-local" class="form-control" name="check_out_time">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Audit Remarks *</label>
          <input type="text" class="form-control" name="remarks" required placeholder="Reason for manual attendance entry">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Save Entry</button>
      </div>
    </form>
  </div>
</div>

<!-- Correct Attendance Modal (Shows Previous Values) -->
<div class="modal fade" id="correctAttendanceModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_correction">
      <input type="hidden" name="attendance_id" id="corr_att_id">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Correct Attendance Record</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-2 fw-bold" id="corr_emp_label"></div>
        <div class="p-2 mb-3 rounded-3 small" style="background: var(--warm-white); border: 1px solid var(--border-color);">
          <div class="fw-semibold" style="color: var(--text-secondary);">Previous Recorded Values</div>
          <div>Status: <strong id="corr_prev_status"></strong> &bull; In: <strong id="corr_prev_in"></strong> &bull; Out: <strong id="corr_prev_out"></strong></div>
        </div>
        <div class="mb-3">
          <label class="form-label">Workday Date</label>
          <input type="date" class="form-control" name="attendance_date" id="corr_date" readonly>
        </div>
        <div class="mb-3">
          <label class="form-label">Updated Status *</label>
          <select class="form-select" name="status" id="corr_status">
            <option value="Present">Present</option>
            <option value="Late">Late</option>
            <option value="Half-day">Half-day</option>
            <option value="Absent">Absent</option>
            <option value="On Leave">On Leave</option>
          </select>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Updated Check-in</label>
            <input type="datetime-local" class="form-control" name="check_in_time" id="corr_in">
          </div>
          <div class="col-6">
            <label class="form-label">Updated Check-out</label>
            <input type="datetime-local" class="form-control" name="check_out_time" id="corr_out">
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Correction Audit Reason *</label>
          <input type="text" class="form-control" name="remarks" id="corr_remarks" required placeholder="Document reason for adjustment">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Save Audited Correction</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll(".edit-att-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const a = JSON.parse(this.dataset.att);
      document.getElementById("corr_att_id").value = a.id;
      document.getElementById("corr_emp_label").textContent = a.employee_name;
      document.getElementById("corr_prev_status").textContent = a.status;
      document.getElementById("corr_prev_in").textContent = a.prev_in_disp;
      document.getElementById("corr_prev_out").textContent = a.prev_out_disp;
      document.getElementById("corr_date").value = a.attendance_date;
      document.getElementById("corr_status").value = a.status;
      document.getElementById("corr_in").value = a.check_in_time;
      document.getElementById("corr_out").value = a.check_out_time;
      document.getElementById("corr_remarks").value = a.remarks;
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
