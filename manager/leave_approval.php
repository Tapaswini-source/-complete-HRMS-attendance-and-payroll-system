<?php
/**
 * Manager Leave Approval & History (Scoped to Assigned Team Only)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('manager');

$user = currentUser();
$managerEmpId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'Team Leave Approvals';
$pageSubtitle = 'Review assigned team leave applications and forward approved requests to HR';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $reqId    = (int)($_POST['leave_request_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    $comments = trim((string)($_POST['comments'] ?? ''));

    if ($reqId <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
        setFlash('danger', 'Invalid leave approval request.');
        redirect('manager/leave_approval.php');
    }
    if ($decision === 'Rejected' && $comments === '') {
        setFlash('danger', 'Please enter a rejection reason.');
        redirect('manager/leave_approval.php');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT lr.*, e.user_id AS emp_user_id, e.full_name, e.employee_code, lt.name AS leave_type_name
             FROM leave_requests lr
             JOIN employees e ON e.id = lr.employee_id
             JOIN leave_types lt ON lt.id = lr.leave_type_id
             WHERE lr.id = ? AND e.manager_id = ?
             FOR UPDATE"
        );
        $stmt->execute([$reqId, $managerEmpId]);
        $lr = $stmt->fetch();

        if (!$lr) {
            throw new RuntimeException('Leave request not found within your assigned team.');
        }
        if ($lr['current_status'] !== 'Pending Manager') {
            throw new RuntimeException('This request is no longer awaiting manager review (' . $lr['current_status'] . ').');
        }

        if ($decision === 'Approved') {
            $upd = $pdo->prepare("UPDATE leave_requests SET manager_status = 'Approved', current_status = 'Pending HR' WHERE id = ?");
            $upd->execute([$reqId]);
        } else {
            $upd = $pdo->prepare("UPDATE leave_requests SET manager_status = 'Rejected', current_status = 'Rejected', rejection_reason = ? WHERE id = ?");
            $upd->execute([$comments, $reqId]);
        }

        $app = $pdo->prepare(
            "INSERT INTO leave_approvals (leave_request_id, approver_user_id, approval_stage, decision, comments, acted_at)
             VALUES (?, ?, 'Manager', ?, ?, NOW())
             ON DUPLICATE KEY UPDATE approver_user_id = VALUES(approver_user_id), decision = VALUES(decision), comments = VALUES(comments), acted_at = NOW()"
        );
        $app->execute([$reqId, (int)$_SESSION['user_id'], $decision, $comments ?: null]);

        if ($decision === 'Approved') {
            addNotification(
                $pdo,
                (int)$lr['emp_user_id'],
                'Leave Approved by Manager',
                "Your {$lr['leave_type_name']} ({$lr['start_date']} to {$lr['end_date']}) was approved by {$user['full_name']} and forwarded to HR.",
                'employee/leave_history.php'
            );
            notifyAdmins(
                $pdo,
                'Leave Awaiting Final HR Approval',
                "{$lr['full_name']} ({$lr['employee_code']}) {$lr['leave_type_name']} was approved by manager {$user['full_name']}.",
                'admin/leaves.php'
            );
        } else {
            addNotification(
                $pdo,
                (int)$lr['emp_user_id'],
                'Leave Request Rejected by Manager',
                "Your {$lr['leave_type_name']} ({$lr['start_date']} to {$lr['end_date']}) was rejected: $comments",
                'employee/leave_history.php'
            );
            notifyAdmins(
                $pdo,
                'Leave Rejected by Manager',
                "Manager {$user['full_name']} rejected {$lr['full_name']} ({$lr['employee_code']}) {$lr['leave_type_name']}: $comments",
                'admin/leaves.php'
            );
        }

        logAudit(
            $pdo,
            (int)$_SESSION['user_id'],
            'LEAVE_MANAGER_' . strtoupper($decision),
            'leave_requests',
            $reqId,
            "Manager $decision leave for {$lr['full_name']} ({$lr['employee_code']}): $comments"
        );

        $pdo->commit();
        setFlash('success', "Leave request #{$reqId} {$decision}" . ($decision === 'Approved' ? ' and forwarded to HR.' : '.'));
    } catch (Throwable $e) {
        $pdo->rollBack();
        setFlash('danger', $e->getMessage());
    }
    redirect('manager/leave_approval.php');
}

$pendingStmt = $pdo->prepare(
    "SELECT lr.*, e.employee_code, e.full_name, lt.name AS leave_type_name
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE e.manager_id = ? AND lr.current_status = 'Pending Manager'
     ORDER BY lr.applied_at ASC"
);
$pendingStmt->execute([$managerEmpId]);
$pending = $pendingStmt->fetchAll();

$historyStmt = $pdo->prepare(
    "SELECT lr.*, e.employee_code, e.full_name, lt.name AS leave_type_name,
            la.decision AS mgr_decision, la.comments AS mgr_comments, la.acted_at AS mgr_acted_at
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     LEFT JOIN leave_approvals la ON la.leave_request_id = lr.id AND la.approval_stage = 'Manager'
     WHERE e.manager_id = ? AND lr.current_status != 'Pending Manager'
     ORDER BY lr.updated_at DESC
     LIMIT 30"
);
$historyStmt->execute([$managerEmpId]);
$history = $historyStmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">Pending Manager Review (<?= count($pending) ?>)</h5>
    <span class="badge-luxe badge-luxe-gold">Stage 1 of 2 · Forwards to HR</span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Employee</th><th>Leave Type</th><th>Period</th><th>Reason</th><th>Applied</th><th class="text-end">Action</th></tr></thead>
      <tbody>
        <?php if (empty($pending)): ?>
          <tr><td colspan="6" class="text-center py-4">No pending leave applications from your team.</td></tr>
        <?php else: ?>
          <?php foreach ($pending as $p): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($p['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($p['employee_code']) ?></div>
              </td>
              <td><?= e($p['leave_type_name']) ?> (<strong><?= e($p['num_days']) ?>d</strong>)</td>
              <td><?= e(formatDate($p['start_date'])) ?> – <?= e(formatDate($p['end_date'])) ?></td>
              <td class="small" style="max-width: 240px;"><?= e($p['reason']) ?></td>
              <td class="small"><?= e(formatDateTime($p['applied_at'])) ?></td>
              <td class="text-end text-nowrap">
                <button type="button" class="btn btn-sm btn-luxe-primary mgr-decide-btn"
                        data-id="<?= (int)$p['id'] ?>"
                        data-emp="<?= e($p['full_name'] . ' — ' . $p['leave_type_name'] . ' (' . $p['num_days'] . 'd)') ?>"
                        data-decision="Approved"
                        data-bs-toggle="modal" data-bs-target="#mgrDecisionModal">
                  <i class="bi bi-check-lg"></i> Approve
                </button>
                <button type="button" class="btn btn-sm btn-outline-danger mgr-decide-btn"
                        data-id="<?= (int)$p['id'] ?>"
                        data-emp="<?= e($p['full_name'] . ' — ' . $p['leave_type_name'] . ' (' . $p['num_days'] . 'd)') ?>"
                        data-decision="Rejected"
                        data-bs-toggle="modal" data-bs-target="#mgrDecisionModal">
                  <i class="bi bi-x-lg"></i> Reject
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Team Leave Approval History</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Employee</th><th>Type &amp; Period</th><th>Your Decision</th><th>Final Status</th><th>Remarks / Rejection Reason</th></tr></thead>
      <tbody>
        <?php if (empty($history)): ?>
          <tr><td colspan="5" class="text-center py-4">No processed leave history yet.</td></tr>
        <?php else: ?>
          <?php foreach ($history as $h): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($h['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($h['employee_code']) ?></div>
              </td>
              <td>
                <div><?= e($h['leave_type_name']) ?> (<?= e($h['num_days']) ?>d)</div>
                <div class="small" style="color: var(--text-secondary);"><?= e(formatDate($h['start_date'])) ?> – <?= e(formatDate($h['end_date'])) ?></div>
              </td>
              <td>
                <span class="badge-luxe <?= e(statusBadgeClass($h['manager_status'])) ?>"><?= e($h['manager_status']) ?></span>
                <?php if (!empty($h['mgr_acted_at'])): ?>
                  <div class="small" style="color: var(--text-secondary);"><?= e(formatDateTime($h['mgr_acted_at'])) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($h['current_status'])) ?>"><?= e($h['current_status']) ?></span></td>
              <td class="small"><?= e($h['rejection_reason'] ?: ($h['mgr_comments'] ?: '—')) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Manager Decision Modal -->
<div class="modal fade" id="mgrDecisionModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="leave_request_id" id="mgr_lr_id">
      <input type="hidden" name="decision" id="mgr_lr_decision">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title" id="mgr_modal_title">Leave Review</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="fw-semibold mb-3" id="mgr_emp_summary"></p>
        <div class="mb-3">
          <label class="form-label" id="mgr_comments_label">Comments</label>
          <textarea class="form-control" name="comments" id="mgr_comments_input" rows="3"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary" id="mgr_submit_btn">Confirm</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll(".mgr-decide-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const dec = this.dataset.decision;
      document.getElementById("mgr_lr_id").value = this.dataset.id;
      document.getElementById("mgr_lr_decision").value = dec;
      document.getElementById("mgr_emp_summary").textContent = this.dataset.emp;
      document.getElementById("mgr_modal_title").textContent = "Manager Leave Review: " + dec;
      const comm = document.getElementById("mgr_comments_input");
      const lbl = document.getElementById("mgr_comments_label");
      const sub = document.getElementById("mgr_submit_btn");
      if (dec === "Rejected") {
        comm.required = true;
        lbl.textContent = "Rejection Reason *";
        sub.className = "btn btn-danger";
        sub.textContent = "Reject Application";
      } else {
        comm.required = false;
        lbl.textContent = "Manager Remarks (Optional)";
        sub.className = "btn btn-luxe-primary";
        sub.textContent = "Approve & Forward to HR";
      }
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
