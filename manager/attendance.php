<?php
/**
 * Manager Team Attendance Report (Scoped to Assigned Team Only)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('manager');

$user = currentUser();
$managerEmpId = (int)($user['employee_id'] ?? 0);

$pageTitle = 'Team Attendance';
$pageSubtitle = 'Monitor daily & monthly attendance for your assigned team members';

$filterMonth = (int)($_GET['month'] ?? date('n'));
$filterYear  = (int)($_GET['year'] ?? date('Y'));
$filterEmp   = (int)($_GET['employee_id'] ?? 0);
$filterStatus = trim((string)($_GET['status'] ?? ''));

$teamStmt = $pdo->prepare('SELECT id, employee_code, full_name FROM employees WHERE manager_id = ? ORDER BY full_name ASC');
$teamStmt->execute([$managerEmpId]);
$teamList = $teamStmt->fetchAll();

$where = ['e.manager_id = ?', 'MONTH(a.attendance_date) = ?', 'YEAR(a.attendance_date) = ?'];
$params = [$managerEmpId, $filterMonth, $filterYear];

if ($filterEmp > 0) {
    $where[] = 'a.employee_id = ?';
    $params[] = $filterEmp;
}
if ($filterStatus !== '') {
    $where[] = 'a.status = ?';
    $params[] = $filterStatus;
}

$stmt = $pdo->prepare(
    'SELECT a.*, e.employee_code, e.full_name, s.name AS shift_name
     FROM attendance a
     JOIN employees e ON e.id = a.employee_id
     LEFT JOIN shifts s ON s.id = a.shift_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY a.attendance_date DESC, e.full_name ASC'
);
$stmt->execute($params);
$records = $stmt->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body">
    <form method="get" class="row g-3 align-items-end">
      <div class="col-md-3">
        <label class="form-label">Team Member</label>
        <select class="form-select" name="employee_id">
          <option value="">All Direct Reports</option>
          <?php foreach ($teamList as $tm): ?>
            <option value="<?= (int)$tm['id'] ?>" <?= $filterEmp === (int)$tm['id'] ? 'selected' : '' ?>><?= e($tm['full_name']) ?> (<?= e($tm['employee_code']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="form-label">Month</label>
        <select class="form-select" name="month">
          <?php for ($m = 1; $m <= 12; $m++): ?>
            <option value="<?= $m ?>" <?= $filterMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label">Year</label>
        <input type="number" class="form-control" name="year" value="<?= $filterYear ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label">Status</label>
        <select class="form-select" name="status">
          <option value="">All</option>
          <?php foreach (['Present', 'Late', 'Half-day', 'Absent'] as $st): ?>
            <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e($st) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2 d-flex gap-2">
        <button type="submit" class="btn btn-luxe-primary flex-grow-1">Filter</button>
        <a href="<?= e(url('manager/attendance.php')) ?>" class="btn btn-luxe-outline">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Team Attendance Logs (<?= count($records) ?>)</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Date</th><th>Employee</th><th>Shift</th><th>Check-in</th><th>Check-out</th><th>Hours</th><th>Status</th></tr></thead>
      <tbody>
        <?php if (empty($records)): ?>
          <tr><td colspan="7" class="text-center py-4">No team attendance logs found for this period.</td></tr>
        <?php else: ?>
          <?php foreach ($records as $r): ?>
            <tr>
              <td class="fw-semibold"><?= e(formatDate($r['attendance_date'])) ?></td>
              <td>
                <div class="fw-semibold"><?= e($r['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($r['employee_code']) ?></div>
              </td>
              <td><?= e($r['shift_name'] ?: 'Default') ?></td>
              <td><?= e(formatDateTime($r['check_in_time'], 'h:i A')) ?></td>
              <td><?= e(formatDateTime($r['check_out_time'], 'h:i A')) ?></td>
              <td class="fw-semibold"><?= number_format((float)$r['working_hours'], 2) ?> hrs</td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($r['status'])) ?>"><?= e($r['status']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
