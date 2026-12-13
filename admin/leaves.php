<?php
/**
 * Admin Leave Management (Final HR Approval, Rejection, History & Approved Calendar)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['admin', 'hr']);

$pageTitle = 'Leave Management';
$pageSubtitle = 'Multi-level HR leave approvals, rejection tracking, and approved leave calendar';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'hr_decision') {
        $reqId    = (int)($_POST['leave_request_id'] ?? 0);
        $decision = (string)($_POST['decision'] ?? '');
        $comments = trim((string)($_POST['comments'] ?? ''));

        if ($reqId <= 0 || !in_array($decision, ['Approved', 'Rejected'], true)) {
            setFlash('danger', 'Invalid leave decision request.');
            redirect('admin/leaves.php');
        }
        if ($decision === 'Rejected' && $comments === '') {
            setFlash('danger', 'Please provide a rejection reason.');
            redirect('admin/leaves.php');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT lr.*, e.user_id AS emp_user_id, e.full_name, e.employee_code, e.manager_id, lt.name AS leave_type_name
                 FROM leave_requests lr
                 JOIN employees e ON e.id = lr.employee_id
                 JOIN leave_types lt ON lt.id = lr.leave_type_id
                 WHERE lr.id = ? FOR UPDATE'
            );
            $stmt->execute([$reqId]);
            $lr = $stmt->fetch();

            if (!$lr) {
                throw new RuntimeException('Leave request not found.');
            }
            if ((currentUser()['role'] ?? '') === 'hr' && (int)$lr['employee_id'] === (int)(currentUser()['employee_id'] ?? 0)) {
                throw new RuntimeException('HR users cannot approve or reject their own leave application.');
            }
            if (!in_array($lr['current_status'], ['Pending Manager', 'Pending HR'], true)) {
                throw new RuntimeException('This leave request has already been finalized (' . $lr['current_status'] . ').');
            }

            if ($decision === 'Approved') {
                $overlap = $pdo->prepare(
                    "SELECT id, start_date, end_date FROM leave_requests
                     WHERE employee_id = ? AND id != ? AND current_status = 'Approved'
                       AND start_date <= ? AND end_date >= ?
                     LIMIT 1"
                );
                $overlap->execute([(int)$lr['employee_id'], $reqId, $lr['end_date'], $lr['start_date']]);
                if ($ov = $overlap->fetch()) {
                    throw new RuntimeException('Cannot approve: overlaps with existing approved leave (' . $ov['start_date'] . ' to ' . $ov['end_date'] . ').');
                }

                $newMgrStatus = $lr['manager_status'] === 'Pending' ? 'Skipped' : $lr['manager_status'];
                $upd = $pdo->prepare(
                    "UPDATE leave_requests
                     SET manager_status = ?, hr_status = 'Approved', current_status = 'Approved', rejection_reason = NULL
                     WHERE id = ?"
                );
                $upd->execute([$newMgrStatus, $reqId]);
            } else {
                $upd = $pdo->prepare(
                    "UPDATE leave_requests
                     SET hr_status = 'Rejected', current_status = 'Rejected', rejection_reason = ?
                     WHERE id = ?"
                );
                $upd->execute([$comments, $reqId]);
            }

            $appStmt = $pdo->prepare(
                "INSERT INTO leave_approvals (leave_request_id, approver_user_id, approval_stage, decision, comments, acted_at)
                 VALUES (?, ?, 'HR', ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE approver_user_id = VALUES(approver_user_id), decision = VALUES(decision), comments = VALUES(comments), acted_at = NOW()"
            );
            $appStmt->execute([$reqId, (int)$_SESSION['user_id'], $decision, $comments ?: null]);

            addNotification(
                $pdo,
                (int)$lr['emp_user_id'],
                'Leave Request ' . $decision . ' by HR',
                "Your {$lr['leave_type_name']} ({$lr['start_date']} to {$lr['end_date']}) was $decision by HR." . ($comments ? " Note: $comments" : ''),
                'employee/leave_history.php'
            );

            logAudit(
                $pdo,
                (int)$_SESSION['user_id'],
                'LEAVE_HR_' . strtoupper($decision),
                'leave_requests',
                $reqId,
                "HR $decision leave for {$lr['full_name']} ({$lr['employee_code']}): $comments"
            );

            $pdo->commit();
            setFlash('success', "Leave request #{$reqId} for {$lr['full_name']} has been {$decision}.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/leaves.php');
    }
}

$statusFilter = trim((string)($_GET['status'] ?? ''));
$empFilter    = (int)($_GET['employee_id'] ?? 0);
$deptFilter   = (int)($_GET['department_id'] ?? 0);
$dateFilter   = trim((string)($_GET['date'] ?? ''));
$calMonth = (int)($_GET['cal_month'] ?? date('n'));
$calYear = (int)($_GET['cal_year'] ?? date('Y'));

$where = [];
$params = [];
if ($statusFilter !== '') {
    $where[] = 'lr.current_status = ?';
    $params[] = $statusFilter;
}
if ($empFilter > 0) {
    $where[] = 'lr.employee_id = ?';
    $params[] = $empFilter;
}
if ($deptFilter > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $deptFilter;
}
if ($dateFilter !== '') {
    $where[] = '? BETWEEN lr.start_date AND lr.end_date';
    $params[] = $dateFilter;
}

$sql = "SELECT lr.*, e.employee_code, e.full_name, d.name AS department_name,
               m.full_name AS manager_name, lt.name AS leave_type_name, lt.is_paid,
               ma.decision AS mgr_decision, ma.comments AS mgr_comments, ma.acted_at AS mgr_acted_at,
               ha.decision AS hr_decision, ha.comments AS hr_comments, ha.acted_at AS hr_acted_at
        FROM leave_requests lr
        JOIN employees e ON e.id = lr.employee_id
        LEFT JOIN departments d ON d.id = e.department_id
        LEFT JOIN employees m ON m.id = e.manager_id
        JOIN leave_types lt ON lt.id = lr.leave_type_id
        LEFT JOIN leave_approvals ma ON ma.leave_request_id = lr.id AND ma.approval_stage = 'Manager'
        LEFT JOIN leave_approvals ha ON ha.leave_request_id = lr.id AND ha.approval_stage = 'HR'";
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= " ORDER BY FIELD(lr.current_status, 'Pending HR', 'Pending Manager', 'Approved', 'Rejected', 'Cancelled'), lr.applied_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll();

$departmentsList = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC')->fetchAll();
$employeesList   = $pdo->query('SELECT id, employee_code, full_name FROM employees ORDER BY full_name ASC')->fetchAll();

$calStart = sprintf('%04d-%02d-01', $calYear, $calMonth);
$calEnd = (new DateTimeImmutable($calStart))->modify('last day of this month')->format('Y-m-d');
$calStmt = $pdo->prepare(
    "SELECT lr.start_date, lr.end_date, lr.num_days, e.full_name, e.employee_code, d.name AS department_name, lt.name AS leave_type_name
     FROM leave_requests lr
     JOIN employees e ON e.id = lr.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     JOIN leave_types lt ON lt.id = lr.leave_type_id
     WHERE lr.current_status = 'Approved' AND lr.start_date <= ? AND lr.end_date >= ?
     ORDER BY lr.start_date ASC"
);
$calStmt->execute([$calEnd, $calStart]);
$approvedLeaves = $calStmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
      <div class="d-flex flex-wrap gap-2">
        <?php
          $tabs = [
              '' => 'All Requests',
              'Pending HR' => 'Awaiting Final HR',
              'Pending Manager' => 'Pending Manager',
              'Approved' => 'Approved',
              'Rejected' => 'Rejected',
          ];
          foreach ($tabs as $val => $label):
            $active = $statusFilter === $val;
        ?>
          <a href="<?= e(url('admin/leaves.php' . ($val !== '' ? '?status=' . urlencode($val) : ''))) ?>"
             class="btn btn-sm <?= $active ? 'btn-luxe-primary' : 'btn-luxe-outline' ?>">
            <?= e($label) ?>
          </a>
        <?php endforeach; ?>
      </div>
      <span class="badge-luxe badge-luxe-gold">Workflow: Employee &rarr; Manager &rarr; HR Final Approval</span>
    </div>

    <form method="get" class="row g-2 align-items-end">
      <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
      <div class="col-md-4">
        <label class="form-label">Employee</label>
        <select class="form-select form-select-sm" name="employee_id">
          <option value="">All Employees</option>
          <?php foreach ($employeesList as $em): ?>
            <option value="<?= (int)$em['id'] ?>" <?= $empFilter === (int)$em['id'] ? 'selected' : '' ?>><?= e($em['full_name']) ?> (<?= e($em['employee_code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label">Department</label>
        <select class="form-select form-select-sm" name="department_id">
          <option value="">All Departments</option>
          <?php foreach ($departmentsList as $dl): ?>
            <option value="<?= (int)$dl['id'] ?>" <?= $deptFilter === (int)$dl['id'] ? 'selected' : '' ?>><?= e($dl['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label">Covers Date</label>
        <input type="date" class="form-control form-control-sm" name="date" value="<?= e($dateFilter) ?>">
      </div>
      <div class="col-md-2 d-flex gap-2">
        <button type="submit" class="btn btn-sm btn-luxe-primary flex-grow-1">Filter</button>
        <a href="<?= e(url('admin/leaves.php')) ?>" class="btn btn-sm btn-luxe-outline">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0">Leave Requests &amp; Multi-Level Approval Queue (<?= count($requests) ?>)</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Employee</th>
          <th>Type &amp; Period</th>
          <th>Reason</th>
          <th>Manager Stage</th>
          <th>HR Stage</th>
          <th>Current Status</th>
          <th class="text-end">Action</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($requests)): ?>
          <tr><td colspan="7" class="text-center py-4">No leave requests found.</td></tr>
        <?php else: ?>
          <?php foreach ($requests as $r): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($r['employee_code']) ?> &bull; <?= e($r['department_name'] ?: '—') ?></div>
              </td>
              <td>
                <div class="fw-semibold">
                  <?= e($r['leave_type_name']) ?>
                  <?= (int)$r['is_paid'] === 0 ? '<span class="badge-luxe badge-luxe-gold ms-1">Unpaid</span>' : '' ?>
                </div>
                <div class="small"><?= e(formatDate($r['start_date'])) ?> – <?= e(formatDate($r['end_date'])) ?> (<strong><?= e($r['num_days']) ?>d</strong>)</div>
              </td>
              <td class="small" style="max-width: 220px;">
                <?= e($r['reason']) ?>
                <?php if (!empty($r['rejection_reason'])): ?>
                  <div class="mt-1 text-danger"><strong>Rejection:</strong> <?= e($r['rejection_reason']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge-luxe <?= e(statusBadgeClass($r['manager_status'])) ?>"><?= e($r['manager_status']) ?></span>
                <?php if (!empty($r['mgr_comments'])): ?>
                  <div class="small mt-1" style="color: var(--text-secondary);"><?= e($r['mgr_comments']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <span class="badge-luxe <?= e(statusBadgeClass($r['hr_status'])) ?>"><?= e($r['hr_status']) ?></span>
                <?php if (!empty($r['hr_comments'])): ?>
                  <div class="small mt-1" style="color: var(--text-secondary);"><?= e($r['hr_comments']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['current_status'])) ?>"><?= e($r['current_status']) ?></span></td>
              <td class="text-end text-nowrap">
                <?php if (in_array($r['current_status'], ['Pending HR', 'Pending Manager'], true)): ?>
                  <button type="button" class="btn btn-sm btn-luxe-primary hr-decide-btn"
                          data-id="<?= (int)$r['id'] ?>"
                          data-emp="<?= e($r['full_name'] . ' (' . $r['leave_type_name'] . ', ' . $r['num_days'] . 'd)') ?>"
                          data-decision="Approved"
                          data-bs-toggle="modal" data-bs-target="#hrLeaveDecisionModal">
                    <i class="bi bi-check-lg"></i> Approve
                  </button>
                  <button type="button" class="btn btn-sm btn-outline-danger hr-decide-btn"
                          data-id="<?= (int)$r['id'] ?>"
                          data-emp="<?= e($r['full_name'] . ' (' . $r['leave_type_name'] . ', ' . $r['num_days'] . 'd)') ?>"
                          data-decision="Rejected"
                          data-bs-toggle="modal" data-bs-target="#hrLeaveDecisionModal">
                    <i class="bi bi-x-lg"></i> Reject
                  </button>
                <?php else: ?>
                  <span class="small" style="color: var(--text-secondary);">Finalized</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header flex-wrap">
    <h5 class="mb-0"><i class="bi bi-calendar-event me-2"></i>Approved Leave Calendar · <?= e(monthName($calMonth) . ' ' . $calYear) ?></h5>
    <form method="get" class="d-flex gap-2 align-items-center">
      <?php if ($statusFilter !== ''): ?><input type="hidden" name="status" value="<?= e($statusFilter) ?>"><?php endif; ?>
      <select class="form-select form-select-sm" name="cal_month">
        <?php for ($m = 1; $m <= 12; $m++): ?>
          <option value="<?= $m ?>" <?= $calMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
        <?php endfor; ?>
      </select>
      <input type="number" class="form-control form-control-sm" name="cal_year" value="<?= $calYear ?>" style="width: 90px;">
      <button type="submit" class="btn btn-sm btn-luxe-secondary">Go</button>
    </form>
  </div>
  <div class="luxe-card-body">
    <?php
      $daysInMonth = (int)(new DateTimeImmutable($calStart))->format('t');
      $firstDayDow = (int)(new DateTimeImmutable($calStart))->format('N');
      $dayLeaves = [];
      foreach ($approvedLeaves as $al) {
          $s = max(new DateTimeImmutable($calStart), new DateTimeImmutable($al['start_date']));
          $eDt = min(new DateTimeImmutable($calEnd), new DateTimeImmutable($al['end_date']));
          for ($d = $s; $d <= $eDt; $d = $d->modify('+1 day')) {
              $dayNum = (int)$d->format('j');
              $dayLeaves[$dayNum][] = $al['full_name'] . ' (' . $al['leave_type_name'] . ')';
          }
      }
    ?>
    <div class="table-responsive">
      <table class="table table-bordered mb-0" style="border-color: var(--border-color); table-layout: fixed;">
        <thead>
          <tr class="text-center" style="background: var(--warm-white);">
            <th>Mon</th><th>Tue</th><th>Wed</th><th>Thu</th><th>Fri</th><th>Sat</th><th>Sun</th>
          </tr>
        </thead>
        <tbody>
          <?php
            $cell = 1;
            $day = 1;
            while ($day <= $daysInMonth):
          ?>
            <tr>
              <?php for ($dow = 1; $dow <= 7; $dow++, $cell++): ?>
                <?php if ($cell < $firstDayDow || $day > $daysInMonth): ?>
                  <td style="height: 86px; background: #FAF9F5;"></td>
                <?php else: ?>
                  <?php $isToday = sprintf('%04d-%02d-%02d', $calYear, $calMonth, $day) === date('Y-m-d'); ?>
                  <td style="height: 86px; vertical-align: top; padding: 6px; <?= $isToday ? 'background: var(--champagne-tint); border: 2px solid var(--muted-gold);' : 'background: #FFFFFF;' ?>">
                    <div class="fw-bold small mb-1" style="color: var(--text-primary);"><?= $day ?></div>
                    <?php if (!empty($dayLeaves[$day])): ?>
                      <?php foreach (array_slice($dayLeaves[$day], 0, 3) as $lbl): ?>
                        <div class="text-truncate px-1 py-0 mb-1 rounded" style="font-size: 0.68rem; background: var(--forest-green); color: #fff;" title="<?= e($lbl) ?>">
                          <?= e($lbl) ?>
                        </div>
                      <?php endforeach; ?>
                      <?php if (count($dayLeaves[$day]) > 3): ?>
                        <div style="font-size: 0.66rem; color: var(--muted-gold);">+<?= count($dayLeaves[$day]) - 3 ?> more</div>
                      <?php endif; ?>
                    <?php endif; ?>
                  </td>
                  <?php $day++; ?>
                <?php endif; ?>
              <?php endfor; ?>
            </tr>
          <?php endwhile; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- HR Leave Decision Modal -->
<div class="modal fade" id="hrLeaveDecisionModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="hr_decision">
      <input type="hidden" name="leave_request_id" id="hr_lr_id">
      <input type="hidden" name="decision" id="hr_lr_decision">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title" id="hr_modal_title">HR Leave Decision</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="fw-semibold mb-3" id="hr_emp_summary"></p>
        <div class="mb-3">
          <label class="form-label" id="hr_comments_label">Comments / Reason</label>
          <textarea class="form-control" name="comments" id="hr_comments_input" rows="3" placeholder="Enter approval remarks or mandatory rejection reason"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary" id="hr_submit_btn">Confirm</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll(".hr-decide-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const decision = this.dataset.decision;
      document.getElementById("hr_lr_id").value = this.dataset.id;
      document.getElementById("hr_lr_decision").value = decision;
      document.getElementById("hr_emp_summary").textContent = this.dataset.emp;
      document.getElementById("hr_modal_title").textContent = "HR Final Action: " + decision;
      const comm = document.getElementById("hr_comments_input");
      const lbl = document.getElementById("hr_comments_label");
      const sub = document.getElementById("hr_submit_btn");
      if (decision === "Rejected") {
        comm.required = true;
        lbl.textContent = "Rejection Reason *";
        sub.className = "btn btn-danger";
        sub.textContent = "Reject Leave Request";
      } else {
        comm.required = false;
        lbl.textContent = "Approval Remarks (Optional)";
        sub.className = "btn btn-luxe-primary";
        sub.textContent = "Grant Final HR Approval";
      }
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
