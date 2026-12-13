<?php
/**
 * Manager Team Directory & Shift Schedules (Scoped to Assigned Team Only)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('manager');

$user = currentUser();
$managerEmpId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'My Team';
$pageSubtitle = 'Assigned direct reports and active shift schedules';

$stmt = $pdo->prepare(
    "SELECT e.*, u.email, d.name AS department_name,
            s.name AS shift_name, s.start_time, s.end_time, s.break_minutes, s.is_overnight
     FROM employees e
     JOIN users u ON u.id = e.user_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN employee_shifts es ON es.employee_id = e.id AND es.is_active = 1
     LEFT JOIN shifts s ON s.id = es.shift_id
     WHERE e.manager_id = ?
     ORDER BY e.full_name ASC"
);
$stmt->execute([$managerEmpId]);
$team = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Assigned Team Members (<?= count($team) ?>)</h5>
    <span class="badge-luxe badge-luxe-sage">Manager Scope Only</span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Employee ID</th>
          <th>Name &amp; Contact</th>
          <th>Department &amp; Designation</th>
          <th>Assigned Shift</th>
          <th>Joined</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($team)): ?>
          <tr><td colspan="6" class="text-center py-4">No employees are currently assigned under your management.</td></tr>
        <?php else: ?>
          <?php foreach ($team as $tm): ?>
            <tr>
              <td class="fw-bold"><?= e($tm['employee_code']) ?></td>
              <td>
                <div class="fw-semibold"><?= e($tm['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($tm['email']) ?><?= $tm['phone'] ? ' &bull; ' . e($tm['phone']) : '' ?></div>
              </td>
              <td>
                <div><?= e($tm['department_name'] ?: 'Unassigned') ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($tm['designation'] ?: 'Staff') ?></div>
              </td>
              <td>
                <?php if ($tm['shift_name']): ?>
                  <div class="fw-semibold"><?= e($tm['shift_name']) ?></div>
                  <div class="small" style="color: var(--text-secondary);">
                    <?= e(formatTime($tm['start_time'])) ?> – <?= e(formatTime($tm['end_time'])) ?>
                    <?= (int)$tm['is_overnight'] === 1 ? '(Overnight)' : '' ?>
                  </div>
                <?php else: ?>
                  <span class="small">Default Shift</span>
                <?php endif; ?>
              </td>
              <td><?= e(formatDate($tm['joining_date'])) ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($tm['employment_status'])) ?>"><?= e($tm['employment_status']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
