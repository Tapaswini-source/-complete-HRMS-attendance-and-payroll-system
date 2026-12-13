<?php
/**
 * Employee Leave History & Cancellation
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'My Leave History';
$pageSubtitle = 'Track multi-stage approvals, balances, and previous leave applications';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    if (($_POST['action'] ?? '') === 'cancel_leave') {
        $reqId = (int)($_POST['leave_request_id'] ?? 0);
        $upd = $pdo->prepare(
            "UPDATE leave_requests SET current_status = 'Cancelled'
             WHERE id = ? AND employee_id = ? AND current_status IN ('Pending Manager', 'Pending HR')"
        );
        $upd->execute([$reqId, $empId]);
        if ($upd->rowCount() > 0) {
            logAudit($pdo, (int)$user['id'], 'LEAVE_CANCELLED', 'leave_requests', $reqId, 'Employee cancelled pending leave request.');
            setFlash('success', 'Pending leave request cancelled.');
        } else {
            setFlash('danger', 'Unable to cancel this leave request.');
        }
        redirect('employee/leave_history.php');
    }
}

$balances = getEmployeeLeaveBalances($pdo, $empId);
$stmt = $pdo->prepare(
    "SELECT lr.*, lt.name AS leave_type_name, lt.is_paid,
            ma.comments AS mgr_comments, ha.comments AS hr_comments
     FROM leave_requests lr
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     LEFT JOIN leave_approvals ma ON ma.leave_request_id = lr.id AND ma.approval_stage = 'Manager'
     LEFT JOIN leave_approvals ha ON ha.leave_request_id = lr.id AND ha.approval_stage = 'HR'
     WHERE lr.employee_id = ?
     ORDER BY lr.applied_at DESC"
);
$stmt->execute([$empId]);
$requests = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 mb-4">
  <?php foreach ($balances as $b): ?>
    <div class="col-sm-6 col-xl-3">
      <div class="stat-card <?= (int)$b['is_paid'] === 1 ? 'stat-card-sage' : 'stat-card-gold' ?>">
        <div class="stat-label"><?= e($b['name']) ?></div>
        <div class="stat-value"><?= e($b['remaining_days']) ?> <span class="fs-6 fw-normal">left</span></div>
        <div class="stat-meta">Used: <?= e($b['used_days']) ?>d &bull; Pending: <?= e($b['pending_days']) ?>d</div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">My Leave Applications (<?= count($requests) ?>)</h5>
    <a href="<?= e(url('employee/apply_leave.php')) ?>" class="btn btn-sm btn-luxe-primary">
      <i class="bi bi-plus-circle me-1"></i> Apply for Leave
    </a>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Applied</th>
          <th>Leave Type</th>
          <th>Dates &amp; Days</th>
          <th>Manager Stage</th>
          <th>HR Stage</th>
          <th>Current Status</th>
          <th>Notes / Rejection Reason</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($requests)): ?>
          <tr><td colspan="8" class="text-center py-4">You have not submitted any leave requests yet.</td></tr>
        <?php else: ?>
          <?php foreach ($requests as $r): ?>
            <tr>
              <td class="small"><?= e(formatDateTime($r['applied_at'])) ?></td>
              <td class="fw-semibold"><?= e($r['leave_type_name']) ?></td>
              <td>
                <div><?= e(formatDate($r['start_date'])) ?> – <?= e(formatDate($r['end_date'])) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($r['num_days']) ?> day(s)</div>
              </td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['manager_status'])) ?>"><?= e($r['manager_status']) ?></span></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['hr_status'])) ?>"><?= e($r['hr_status']) ?></span></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['current_status'])) ?>"><?= e($r['current_status']) ?></span></td>
              <td class="small">
                <?= e($r['reason']) ?>
                <?php if (!empty($r['rejection_reason'])): ?>
                  <div class="text-danger mt-1"><strong>Rejected:</strong> <?= e($r['rejection_reason']) ?></div>
                <?php endif; ?>
              </td>
              <td class="text-end">
                <?php if (in_array($r['current_status'], ['Pending Manager', 'Pending HR'], true)): ?>
                  <form method="post" data-confirm="Cancel this pending leave application?">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="cancel_leave">
                    <input type="hidden" name="leave_request_id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger">Cancel</button>
                  </form>
                <?php else: ?>
                  <span class="small">—</span>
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
