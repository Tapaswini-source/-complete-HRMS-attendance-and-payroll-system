<?php
/**
 * Employee Shift Schedule View
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'My Shift Schedule';
$pageSubtitle = 'Your active work shift timing, break allowance, and assignment history';

$activeShift = getEmployeeShift($pdo, $empId);

$histStmt = $pdo->prepare(
    'SELECT es.*, s.name AS shift_name, s.start_time, s.end_time, s.break_minutes, s.grace_minutes, s.is_overnight, s.description
     FROM employee_shifts es
     JOIN shifts s ON s.id = es.shift_id
     WHERE es.employee_id = ?
     ORDER BY es.is_active DESC, es.effective_from DESC'
);
$histStmt->execute([$empId]);
$shiftHistory = $histStmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-clock-fill me-2"></i>Current Assigned Shift</h5>
    <?php if ($activeShift && (int)$activeShift['is_overnight'] === 1): ?>
      <span class="badge-luxe badge-luxe-gold">Overnight Shift</span>
    <?php else: ?>
      <span class="badge-luxe badge-luxe-success">Active Schedule</span>
    <?php endif; ?>
  </div>
  <div class="luxe-card-body">
    <?php if (!$activeShift): ?>
      <p class="mb-0">No shift assigned yet.</p>
    <?php else: ?>
      <div class="row g-3">
        <div class="col-md-3">
          <div class="stat-label">Shift Name</div>
          <div class="fs-5 fw-bold"><?= e($activeShift['name']) ?></div>
        </div>
        <div class="col-md-3">
          <div class="stat-label">Working Window</div>
          <div class="fs-5 fw-bold"><?= e(formatTime($activeShift['start_time'])) ?> – <?= e(formatTime($activeShift['end_time'])) ?></div>
        </div>
        <div class="col-md-3">
          <div class="stat-label">Break / Grace Period</div>
          <div class="fs-5 fw-bold"><?= (int)$activeShift['break_minutes'] ?>m / <?= (int)$activeShift['grace_minutes'] ?>m</div>
        </div>
        <div class="col-md-3">
          <div class="stat-label">Effective From</div>
          <div class="fs-5 fw-bold"><?= e(formatDate($activeShift['effective_from'] ?? date('Y-m-d'))) ?></div>
        </div>
        <?php if (!empty($activeShift['description'])): ?>
          <div class="col-12 small" style="color: var(--text-secondary);"><?= e($activeShift['description']) ?></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Shift Assignment History</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Shift</th><th>Timing</th><th>Break</th><th>Effective From</th><th>Effective To</th><th>Status</th></tr></thead>
      <tbody>
        <?php if (empty($shiftHistory)): ?>
          <tr><td colspan="6" class="text-center py-4">No explicit shift history entries; default company shift applies.</td></tr>
        <?php else: ?>
          <?php foreach ($shiftHistory as $sh): ?>
            <tr>
              <td class="fw-semibold"><?= e($sh['shift_name']) ?></td>
              <td><?= e(formatTime($sh['start_time'])) ?> – <?= e(formatTime($sh['end_time'])) ?></td>
              <td><?= (int)$sh['break_minutes'] ?> mins</td>
              <td><?= e(formatDate($sh['effective_from'])) ?></td>
              <td><?= e(formatDate($sh['effective_to'])) ?></td>
              <td><span class="badge-luxe <?= (int)$sh['is_active'] === 1 ? 'badge-luxe-success' : 'badge-luxe-sage' ?>"><?= (int)$sh['is_active'] === 1 ? 'Active' : 'Previous' ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
