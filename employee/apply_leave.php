<?php
/**
 * Employee Leave Application Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);
$emp = getEmployeeById($pdo, $empId);
if (!$emp) {
    setFlash('danger', 'Employee record not found.');
    redirect('logout.php');
}

$pageTitle = 'Apply for Leave';
$pageSubtitle = 'Submit leave requests through Manager & HR multi-level approval';

$leaveTypes = $pdo->query('SELECT * FROM leave_types ORDER BY id ASC')->fetchAll();
$balances = getEmployeeLeaveBalances($pdo, $empId);
$balanceMap = [];
foreach ($balances as $b) {
    $balanceMap[(int)$b['id']] = $b;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $leaveTypeId = (int)($_POST['leave_type_id'] ?? 0);
    $startDate   = trim((string)($_POST['start_date'] ?? ''));
    $endDate     = trim((string)($_POST['end_date'] ?? ''));
    $reason      = trim((string)($_POST['reason'] ?? ''));

    $ltStmt = $pdo->prepare('SELECT * FROM leave_types WHERE id = ? LIMIT 1');
    $ltStmt->execute([$leaveTypeId]);
    $leaveType = $ltStmt->fetch();

    if (!$leaveType || $startDate === '' || $endDate === '' || $reason === '') {
        setFlash('danger', 'Please complete all leave application fields.');
        redirect('employee/apply_leave.php');
    }

    $days = calculateLeaveDays($startDate, $endDate);
    if ($days <= 0) {
        setFlash('danger', 'End date must be on or after the start date.');
        redirect('employee/apply_leave.php');
    }

    // Check remaining balance for paid leave types
    if ((int)$leaveType['is_paid'] === 1) {
        $yr = (int)substr($startDate, 0, 4);
        $yrBalances = getEmployeeLeaveBalances($pdo, $empId, $yr);
        foreach ($yrBalances as $yb) {
            if ((int)$yb['id'] === $leaveTypeId && ($yb['remaining_days'] - $yb['pending_days']) < $days) {
                setFlash('danger', "Insufficient {$leaveType['name']} balance for $yr. Available (excluding pending): " . max(0, $yb['remaining_days'] - $yb['pending_days']) . " days.");
                redirect('employee/apply_leave.php');
            }
        }
    }

    // Prevent overlapping pending or approved leave requests
    $overlapStmt = $pdo->prepare(
        "SELECT id, start_date, end_date, current_status FROM leave_requests
         WHERE employee_id = ?
           AND current_status IN ('Pending Manager', 'Pending HR', 'Approved')
           AND start_date <= ? AND end_date >= ?
         LIMIT 1"
    );
    $overlapStmt->execute([$empId, $endDate, $startDate]);
    if ($ov = $overlapStmt->fetch()) {
        setFlash('danger', "This request overlaps with an existing {$ov['current_status']} leave ({$ov['start_date']} to {$ov['end_date']}).");
        redirect('employee/apply_leave.php');
    }

    $hasManager = !empty($emp['manager_id']);
    $mgrStatus = $hasManager ? 'Pending' : 'Skipped';
    $curStatus = $hasManager ? 'Pending Manager' : 'Pending HR';

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            "INSERT INTO leave_requests (employee_id, leave_type_id, start_date, end_date, num_days, reason, manager_status, hr_status, current_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending', ?)"
        );
        $ins->execute([$empId, $leaveTypeId, $startDate, $endDate, $days, $reason, $mgrStatus, $curStatus]);
        $reqId = (int)$pdo->lastInsertId();

        if ($hasManager) {
            $mgrUserStmt = $pdo->prepare('SELECT user_id FROM employees WHERE id = ? LIMIT 1');
            $mgrUserStmt->execute([(int)$emp['manager_id']]);
            if ($mgrUserId = $mgrUserStmt->fetchColumn()) {
                addNotification(
                    $pdo,
                    (int)$mgrUserId,
                    'New Team Leave Request',
                    "{$emp['full_name']} ({$emp['employee_code']}) requested {$days}d of {$leaveType['name']} ($startDate to $endDate).",
                    'manager/leave_approval.php'
                );
            }
            notifyAdmins(
                $pdo,
                'New Employee Leave Application',
                "{$emp['full_name']} ({$emp['employee_code']}) applied for {$days}d of {$leaveType['name']} (pending manager {$emp['manager_name']}).",
                'admin/leaves.php'
            );
        } else {
            notifyAdmins(
                $pdo,
                'Leave Request Awaiting HR Review',
                "{$emp['full_name']} ({$emp['employee_code']}) requested {$days}d of {$leaveType['name']}.",
                'admin/leaves.php'
            );
        }

        logAudit($pdo, (int)$user['id'], 'LEAVE_APPLIED', 'leave_requests', $reqId, "Applied for {$days}d {$leaveType['name']} ($startDate to $endDate)");
        $pdo->commit();
        setFlash('success', "Leave application (#{$reqId}) submitted for {$days} day(s). Status: {$curStatus}.");
        redirect('employee/leave_history.php');
    } catch (Throwable $e) {
        $pdo->rollBack();
        setFlash('danger', 'Unable to submit leave request.');
        redirect('employee/apply_leave.php');
    }
}

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
  <div class="col-lg-7">
    <div class="luxe-card">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-send-check me-2"></i>New Leave Application</h5>
        <span class="badge-luxe badge-luxe-gold">Approver: <?= e($emp['manager_name'] ? $emp['manager_name'] . ' -> HR' : 'HR Direct') ?></span>
      </div>
      <div class="luxe-card-body">
        <div class="row g-2 p-3 rounded-3 mb-3 small" style="background: var(--warm-white); border: 1px solid var(--border-color);">
          <div class="col-md-6">Employee Name: <strong><?= e($emp['full_name']) ?></strong></div>
          <div class="col-md-6">Employee ID: <strong><?= e($emp['employee_code']) ?></strong></div>
          <div class="col-md-6">Assigned Manager: <strong><?= e($emp['manager_name'] ?: 'HR Direct') ?></strong></div>
          <div class="col-md-6">Application Date: <strong><?= e(date('M d, Y')) ?></strong></div>
        </div>
        <form method="post">
          <?= csrfField() ?>
          <div class="mb-3">
            <label class="form-label" for="leave_type_id">Leave Type *</label>
            <select class="form-select" id="leave_type_id" name="leave_type_id" required>
              <?php foreach ($leaveTypes as $lt): ?>
                <?php $rem = $balanceMap[(int)$lt['id']]['remaining_days'] ?? $lt['annual_allowance']; ?>
                <option value="<?= (int)$lt['id'] ?>">
                  <?= e($lt['name']) ?> (<?= (int)$lt['is_paid'] === 1 ? 'Paid · ' . $rem . 'd remaining' : 'Unpaid Leave' ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="row g-3 mb-3">
            <div class="col-md-5">
              <label class="form-label" for="start_date">Start Date *</label>
              <input type="date" class="form-control" id="start_date" name="start_date" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-md-5">
              <label class="form-label" for="end_date">End Date *</label>
              <input type="date" class="form-control" id="end_date" name="end_date" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-md-2">
              <label class="form-label">Days</label>
              <input type="text" class="form-control fw-bold text-center" id="calc_days_display" value="1" readonly>
            </div>
          </div>

          <div class="mb-4">
            <label class="form-label" for="reason">Reason for Leave *</label>
            <textarea class="form-control" id="reason" name="reason" rows="3" required placeholder="Briefly explain the purpose of your leave request"></textarea>
          </div>

          <button type="submit" class="btn btn-luxe-primary px-4">Submit Leave Application</button>
          <a href="<?= e(url('employee/leave_history.php')) ?>" class="btn btn-luxe-outline ms-2">View Leave History</a>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="luxe-card">
      <div class="luxe-card-header">
        <h5 class="mb-0">Your <?= date('Y') ?> Leave Entitlement</h5>
      </div>
      <div class="luxe-card-body">
        <?php foreach ($balances as $b): ?>
          <div class="p-3 mb-2 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="d-flex justify-content-between align-items-center">
              <strong><?= e($b['name']) ?></strong>
              <span class="badge-luxe <?= (int)$b['is_paid'] === 1 ? 'badge-luxe-success' : 'badge-luxe-gold' ?>">
                <?= (int)$b['is_paid'] === 1 ? $b['remaining_days'] . ' / ' . $b['annual_allowance'] . ' days left' : 'Unpaid' ?>
              </span>
            </div>
            <div class="small mt-1" style="color: var(--text-secondary);">
              Used: <?= e($b['used_days']) ?>d &bull; Pending: <?= e($b['pending_days']) ?>d
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const s = document.getElementById("start_date");
  const e = document.getElementById("end_date");
  const d = document.getElementById("calc_days_display");
  const upd = () => {
    if (!s.value || !e.value) return;
    const sd = new Date(s.value + "T00:00:00");
    const ed = new Date(e.value + "T00:00:00");
    const diff = Math.floor((ed - sd) / 86400000) + 1;
    d.value = diff > 0 ? diff : 0;
  };
  s.addEventListener("change", upd);
  e.addEventListener("change", upd);
  upd();
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
