<?php
/**
 * Admin Shift Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$pageTitle = 'Shift Management';
$pageSubtitle = 'Configure standard and overnight work shifts and assign employee schedules';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_shift' || $action === 'update_shift') {
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $startTime = trim((string)($_POST['start_time'] ?? ''));
        $endTime = trim((string)($_POST['end_time'] ?? ''));
        $breakMins = max(0, (int)($_POST['break_minutes'] ?? 60));
        $graceMins = max(0, (int)($_POST['grace_minutes'] ?? 15));
        $desc = trim((string)($_POST['description'] ?? ''));
        $isOvernight = (!empty($_POST['is_overnight']) || $endTime <= $startTime) ? 1 : 0;

        if ($name === '' || $startTime === '' || $endTime === '') {
            setFlash('danger', 'Shift name, start time, and end time are required.');
            redirect('admin/shifts.php');
        }

        try {
            if ($action === 'create_shift') {
                $stmt = $pdo->prepare(
                    'INSERT INTO shifts (name, start_time, end_time, break_minutes, grace_minutes, is_overnight, description)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$name, $startTime, $endTime, $breakMins, $graceMins, $isOvernight, $desc ?: null]);
                $newId = (int)$pdo->lastInsertId();
                logAudit($pdo, (int)$_SESSION['user_id'], 'SHIFT_CREATED', 'shifts', $newId, "Created shift $name ($startTime - $endTime)");
                setFlash('success', "Shift '$name' created.");
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE shifts SET name = ?, start_time = ?, end_time = ?, break_minutes = ?, grace_minutes = ?, is_overnight = ?, description = ? WHERE id = ?'
                );
                $stmt->execute([$name, $startTime, $endTime, $breakMins, $graceMins, $isOvernight, $desc ?: null, $shiftId]);
                logAudit($pdo, (int)$_SESSION['user_id'], 'SHIFT_UPDATED', 'shifts', $shiftId, "Updated shift $name");
                setFlash('success', "Shift '$name' updated.");
            }
        } catch (PDOException $e) {
            setFlash('danger', 'Shift name already exists or invalid shift data.');
        }
        redirect('admin/shifts.php');
    }

    if ($action === 'delete_shift') {
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $usedStmt = $pdo->prepare(
            'SELECT (SELECT COUNT(*) FROM employee_shifts WHERE shift_id = ?) + (SELECT COUNT(*) FROM attendance WHERE shift_id = ?)'
        );
        $usedStmt->execute([$shiftId, $shiftId]);
        if ((int)$usedStmt->fetchColumn() > 0) {
            setFlash('danger', 'Cannot delete this shift because it is assigned to employees or referenced by attendance logs.');
            redirect('admin/shifts.php');
        }
        $pdo->prepare('DELETE FROM shifts WHERE id = ?')->execute([$shiftId]);
        logAudit($pdo, (int)$_SESSION['user_id'], 'SHIFT_DELETED', 'shifts', $shiftId, "Deleted unused shift ID $shiftId");
        setFlash('success', 'Shift deleted.');
        redirect('admin/shifts.php');
    }

    if ($action === 'assign_shift') {
        $empId = (int)($_POST['employee_id'] ?? 0);
        $shiftId = (int)($_POST['shift_id'] ?? 0);
        $effectiveFrom = trim((string)($_POST['effective_from'] ?? '')) ?: date('Y-m-d');

        if ($empId <= 0 || $shiftId <= 0) {
            setFlash('danger', 'Please select both an employee and a shift.');
            redirect('admin/shifts.php');
        }

        $pdo->beginTransaction();
        try {
            $prevEnd = (new DateTimeImmutable($effectiveFrom))->modify('-1 day')->format('Y-m-d');
            $pdo->prepare('UPDATE employee_shifts SET is_active = 0, effective_to = ? WHERE employee_id = ? AND is_active = 1')
                ->execute([$prevEnd, $empId]);

            $ins = $pdo->prepare('INSERT INTO employee_shifts (employee_id, shift_id, effective_from, is_active) VALUES (?, ?, ?, 1)');
            $ins->execute([$empId, $shiftId, $effectiveFrom]);

            logAudit($pdo, (int)$_SESSION['user_id'], 'SHIFT_ASSIGNED', 'employee_shifts', $empId, "Assigned shift ID $shiftId from $effectiveFrom");
            $pdo->commit();
            setFlash('success', 'Shift schedule updated for employee.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to assign shift.');
        }
        redirect('admin/shifts.php');
    }
}

$shifts = $pdo->query(
    'SELECT s.*,
            (SELECT COUNT(*) FROM employee_shifts es WHERE es.shift_id = s.id AND es.is_active = 1) AS active_assigned,
            (SELECT COUNT(*) FROM employee_shifts es WHERE es.shift_id = s.id) + (SELECT COUNT(*) FROM attendance a WHERE a.shift_id = s.id) AS total_refs
     FROM shifts s
     ORDER BY s.start_time ASC'
)->fetchAll();

$employees = $pdo->query("SELECT id, employee_code, full_name FROM employees WHERE employment_status IN ('Active','On Leave') ORDER BY full_name ASC")->fetchAll();

$schedules = $pdo->query(
    "SELECT es.id, es.effective_from, e.id AS emp_id, e.employee_code, e.full_name, d.name AS department_name,
            s.name AS shift_name, s.start_time, s.end_time, s.break_minutes, s.is_overnight
     FROM employee_shifts es
     JOIN employees e ON e.id = es.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     JOIN shifts s ON s.id = es.shift_id
     WHERE es.is_active = 1
     ORDER BY s.start_time ASC, e.full_name ASC"
)->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4 mb-4">
  <div class="col-lg-5">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Create Shift</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="create_shift">
          <div class="mb-3">
            <label class="form-label">Shift Name *</label>
            <input type="text" class="form-control" name="name" required placeholder="e.g. Executive Day Shift">
          </div>
          <div class="row g-2 mb-3">
            <div class="col-6">
              <label class="form-label">Start Time *</label>
              <input type="time" class="form-control" name="start_time" required value="09:00">
            </div>
            <div class="col-6">
              <label class="form-label">End Time *</label>
              <input type="time" class="form-control" name="end_time" required value="17:00">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-6">
              <label class="form-label">Break Duration (mins)</label>
              <input type="number" min="0" class="form-control" name="break_minutes" value="60">
            </div>
            <div class="col-6">
              <label class="form-label">Late Grace (mins)</label>
              <input type="number" min="0" class="form-control" name="grace_minutes" value="15">
            </div>
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="is_overnight" value="1" id="createOvernight">
            <label class="form-check-label" for="createOvernight">Overnight Shift (crosses midnight; auto-detected if End &le; Start)</label>
          </div>
          <div class="mb-3">
            <label class="form-label">Description</label>
            <textarea class="form-control" name="description" rows="2"></textarea>
          </div>
          <button type="submit" class="btn btn-luxe-primary w-100">Save Shift</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-person-lines-fill me-2"></i>Assign Shift to Employee</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post" class="row g-3 mb-4">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="assign_shift">
          <div class="col-md-5">
            <label class="form-label">Employee *</label>
            <select class="form-select" name="employee_id" required>
              <option value="">Select Employee</option>
              <?php foreach ($employees as $emp): ?>
                <option value="<?= (int)$emp['id'] ?>"><?= e($emp['full_name']) ?> (<?= e($emp['employee_code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Shift *</label>
            <select class="form-select" name="shift_id" required>
              <?php foreach ($shifts as $sh): ?>
                <option value="<?= (int)$sh['id'] ?>"><?= e($sh['name']) ?> (<?= e(formatTime($sh['start_time'])) ?>–<?= e(formatTime($sh['end_time'])) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-3">
            <label class="form-label">Effective Date *</label>
            <input type="date" class="form-control" name="effective_from" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-12">
            <button type="submit" class="btn btn-luxe-gold"><i class="bi bi-check2-circle me-1"></i> Assign Schedule</button>
          </div>
        </form>

        <h6 class="fw-bold mb-2">Configured Shifts</h6>
        <div class="table-responsive">
          <table class="table table-luxe">
            <thead><tr><th>Shift</th><th>Timing</th><th>Break</th><th>Assigned</th><th class="text-end">Actions</th></tr></thead>
            <tbody>
              <?php foreach ($shifts as $sh): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= e($sh['name']) ?></div>
                    <?php if ((int)$sh['is_overnight'] === 1): ?>
                      <span class="badge-luxe badge-luxe-gold">Overnight</span>
                    <?php endif; ?>
                  </td>
                  <td><?= e(formatTime($sh['start_time'])) ?> – <?= e(formatTime($sh['end_time'])) ?></td>
                  <td><?= (int)$sh['break_minutes'] ?>m</td>
                  <td><span class="badge-luxe badge-luxe-sage"><?= (int)$sh['active_assigned'] ?> staff</span></td>
                  <td class="text-end text-nowrap">
                    <button type="button" class="btn btn-sm btn-luxe-secondary edit-shift-btn"
                            data-shift='<?= e(json_encode([
                                'id' => (int)$sh['id'],
                                'name' => $sh['name'],
                                'start_time' => substr($sh['start_time'], 0, 5),
                                'end_time' => substr($sh['end_time'], 0, 5),
                                'break_minutes' => (int)$sh['break_minutes'],
                                'grace_minutes' => (int)$sh['grace_minutes'],
                                'is_overnight' => (int)$sh['is_overnight'],
                                'description' => $sh['description'] ?? '',
                            ])) ?>'
                            data-bs-toggle="modal" data-bs-target="#editShiftModal">
                      <i class="bi bi-pencil"></i>
                    </button>
                    <?php if ((int)$sh['total_refs'] === 0): ?>
                      <form method="post" class="d-inline" data-confirm="Delete unused shift '<?= e($sh['name']) ?>'?">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_shift">
                        <input type="hidden" name="shift_id" value="<?= (int)$sh['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Active Employee Shift Schedules</h5>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Employee</th><th>Department</th><th>Assigned Shift</th><th>Hours</th><th>Break</th><th>Effective From</th></tr></thead>
      <tbody>
        <?php foreach ($schedules as $sc): ?>
          <tr>
            <td>
              <div class="fw-semibold"><?= e($sc['full_name']) ?></div>
              <div class="small" style="color: var(--text-secondary);"><?= e($sc['employee_code']) ?></div>
            </td>
            <td><?= e($sc['department_name'] ?: 'Unassigned') ?></td>
            <td>
              <span class="fw-semibold"><?= e($sc['shift_name']) ?></span>
              <?= (int)$sc['is_overnight'] === 1 ? '<span class="badge-luxe badge-luxe-gold ms-1">Overnight</span>' : '' ?>
            </td>
            <td><?= e(formatTime($sc['start_time'])) ?> – <?= e(formatTime($sc['end_time'])) ?></td>
            <td><?= (int)$sc['break_minutes'] ?> mins</td>
            <td><?= e(formatDate($sc['effective_from'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Edit Shift Modal -->
<div class="modal fade" id="editShiftModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="update_shift">
      <input type="hidden" name="shift_id" id="edit_shift_id">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Edit Shift</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Shift Name *</label>
          <input type="text" class="form-control" name="name" id="edit_shift_name" required>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Start Time *</label>
            <input type="time" class="form-control" name="start_time" id="edit_shift_start" required>
          </div>
          <div class="col-6">
            <label class="form-label">End Time *</label>
            <input type="time" class="form-control" name="end_time" id="edit_shift_end" required>
          </div>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Break (mins)</label>
            <input type="number" min="0" class="form-control" name="break_minutes" id="edit_shift_break">
          </div>
          <div class="col-6">
            <label class="form-label">Grace (mins)</label>
            <input type="number" min="0" class="form-control" name="grace_minutes" id="edit_shift_grace">
          </div>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="checkbox" name="is_overnight" value="1" id="edit_shift_overnight">
          <label class="form-check-label" for="edit_shift_overnight">Overnight Shift</label>
        </div>
        <div class="mb-3">
          <label class="form-label">Description</label>
          <textarea class="form-control" name="description" id="edit_shift_desc" rows="2"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Update Shift</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll(".edit-shift-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const s = JSON.parse(this.dataset.shift);
      document.getElementById("edit_shift_id").value = s.id;
      document.getElementById("edit_shift_name").value = s.name;
      document.getElementById("edit_shift_start").value = s.start_time;
      document.getElementById("edit_shift_end").value = s.end_time;
      document.getElementById("edit_shift_break").value = s.break_minutes;
      document.getElementById("edit_shift_grace").value = s.grace_minutes;
      document.getElementById("edit_shift_overnight").checked = s.is_overnight === 1;
      document.getElementById("edit_shift_desc").value = s.description;
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
