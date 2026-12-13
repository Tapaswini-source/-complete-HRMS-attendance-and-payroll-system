<?php
/**
 * Reusable Self-Attendance Card for Admin, HR & Manager Dashboards
 * Verdant HRMS
 */

declare(strict_types=1);

$selfUser = currentUser();
$selfEmpId = (int)($selfUser['employee_id'] ?? 0);

if ($selfEmpId > 0):
    $selfCtx = resolveWorkdayForCheckIn($pdo, $selfEmpId);
    $selfWorkday = $selfCtx['workday'];
    $selfShift = $selfCtx['shift'];
    $selfOpen = findOpenAttendanceRecord($pdo, $selfEmpId);

    $selfTodayStmt = $pdo->prepare('SELECT * FROM attendance WHERE employee_id = ? AND attendance_date = ? LIMIT 1');
    $selfTodayStmt->execute([$selfEmpId, $selfWorkday]);
    $selfToday = $selfTodayStmt->fetch() ?: null;

    $selfLeaveStmt = $pdo->prepare("SELECT id FROM leave_requests WHERE employee_id = ? AND current_status = 'Approved' AND ? BETWEEN start_date AND end_date LIMIT 1");
    $selfLeaveStmt->execute([$selfEmpId, $selfWorkday]);
    $selfOnLeave = (bool)$selfLeaveStmt->fetch();

    $returnPath = match ($selfUser['role'] ?? 'employee') {
        'admin'   => 'admin/dashboard.php',
        'hr'      => 'hr/dashboard.php',
        'manager' => 'manager/dashboard.php',
        default   => 'employee/dashboard.php',
    };
?>
<div class="luxe-card mb-4 overflow-hidden">
  <div class="p-3 px-4 d-flex flex-wrap justify-content-between align-items-center gap-3" style="background: linear-gradient(135deg, var(--dark-forest) 0%, var(--deep-black) 100%); color: var(--warm-white); border-bottom: 2px solid var(--muted-gold);">
    <div>
      <div class="small text-uppercase" style="color: var(--champagne); letter-spacing: 0.06em;">
        My Daily Attendance (<?= e(ucfirst($selfUser['role'])) ?>) &bull; <?= e(formatDate($selfWorkday)) ?>
        <?= $selfShift ? ' &bull; ' . e($selfShift['name']) : '' ?>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-3 mt-1 small">
        <span>Status:
          <?php if ($selfOpen): ?>
            <span class="badge-luxe <?= e(statusBadgeClass($selfOpen['status'])) ?>"><?= e($selfOpen['status']) ?> (Active)</span>
          <?php elseif ($selfToday): ?>
            <span class="badge-luxe <?= e(statusBadgeClass($selfToday['status'])) ?>"><?= e($selfToday['status'] === 'Half-day' ? 'Half Day' : $selfToday['status']) ?></span>
          <?php elseif ($selfOnLeave): ?>
            <span class="badge-luxe badge-luxe-gold">On Leave</span>
          <?php else: ?>
            <span class="badge-luxe badge-luxe-champagne">Not Checked In</span>
          <?php endif; ?>
        </span>
        <span>In: <strong><?= e(formatDateTime($selfOpen['check_in_time'] ?? ($selfToday['check_in_time'] ?? null), 'h:i A')) ?></strong></span>
        <span>Out: <strong><?= e(formatDateTime($selfToday['check_out_time'] ?? null, 'h:i A')) ?></strong></span>
        <span>Hours: <strong><?= number_format((float)($selfToday['working_hours'] ?? 0), 2) ?>h</strong></span>
      </div>
    </div>

    <div class="d-flex flex-wrap align-items-center gap-2">
      <form method="post" action="<?= e(url('employee/attendance.php')) ?>" class="d-inline">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="check_in">
        <input type="hidden" name="return_to" value="<?= e($returnPath) ?>">
        <button type="submit" class="btn btn-luxe-primary btn-sm" <?= ($selfOpen || $selfToday || $selfOnLeave) ? 'disabled' : '' ?>>
          <i class="bi bi-fingerprint me-1"></i> Check In
        </button>
      </form>
      <form method="post" action="<?= e(url('employee/attendance.php')) ?>" class="d-inline">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="check_out">
        <input type="hidden" name="return_to" value="<?= e($returnPath) ?>">
        <button type="submit" class="btn btn-luxe-gold btn-sm" <?= !$selfOpen ? 'disabled' : '' ?>>
          <i class="bi bi-box-arrow-right me-1"></i> Check Out
        </button>
      </form>
      <a href="<?= e(url('employee/attendance.php')) ?>" class="btn btn-luxe-secondary btn-sm">
        <i class="bi bi-clock-history me-1"></i> My History
      </a>
    </div>
  </div>
</div>
<?php endif; ?>
