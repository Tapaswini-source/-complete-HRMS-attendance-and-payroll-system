<?php
/**
 * Admin Department Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$pageTitle = 'Department Management';
$pageSubtitle = 'Manage organizational units, department heads, and team assignments';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_department') {
        $name = trim((string)($_POST['name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $headId = !empty($_POST['head_employee_id']) ? (int)$_POST['head_employee_id'] : null;

        if ($name === '') {
            setFlash('danger', 'Department name is required.');
            redirect('admin/departments.php');
        }

        try {
            $stmt = $pdo->prepare('INSERT INTO departments (name, description, head_employee_id) VALUES (?, ?, ?)');
            $stmt->execute([$name, $desc ?: null, $headId]);
            $newId = (int)$pdo->lastInsertId();
            logAudit($pdo, (int)$_SESSION['user_id'], 'DEPARTMENT_CREATED', 'departments', $newId, "Created department $name");
            setFlash('success', "Department '$name' created successfully.");
        } catch (PDOException $e) {
            setFlash('danger', 'A department with that name already exists.');
        }
        redirect('admin/departments.php');
    }

    if ($action === 'update_department') {
        $deptId = (int)($_POST['department_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $headId = !empty($_POST['head_employee_id']) ? (int)$_POST['head_employee_id'] : null;

        if ($deptId <= 0 || $name === '') {
            setFlash('danger', 'Valid department ID and name are required.');
            redirect('admin/departments.php');
        }

        try {
            $stmt = $pdo->prepare('UPDATE departments SET name = ?, description = ?, head_employee_id = ? WHERE id = ?');
            $stmt->execute([$name, $desc ?: null, $headId, $deptId]);
            logAudit($pdo, (int)$_SESSION['user_id'], 'DEPARTMENT_UPDATED', 'departments', $deptId, "Updated department $name");
            setFlash('success', "Department '$name' updated.");
        } catch (PDOException $e) {
            setFlash('danger', 'Could not update department (duplicate name or invalid head).');
        }
        redirect('admin/departments.php');
    }

    if ($action === 'delete_department') {
        $deptId = (int)($_POST['department_id'] ?? 0);
        $activeCheck = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE department_id = ? AND employment_status IN ('Active','On Leave')");
        $activeCheck->execute([$deptId]);
        if ((int)$activeCheck->fetchColumn() > 0) {
            setFlash('danger', 'Cannot delete department while active employees are assigned to it. Reassign or deactivate those employees first.');
            redirect('admin/departments.php');
        }

        $pdo->prepare('DELETE FROM departments WHERE id = ?')->execute([$deptId]);
        logAudit($pdo, (int)$_SESSION['user_id'], 'DEPARTMENT_DELETED', 'departments', $deptId, "Deleted unused department ID $deptId");
        setFlash('success', 'Department deleted successfully.');
        redirect('admin/departments.php');
    }
}

$departments = $pdo->query(
    "SELECT d.*, h.full_name AS head_name, h.employee_code AS head_code,
            (SELECT COUNT(*) FROM employees e WHERE e.department_id = d.id AND e.employment_status IN ('Active','On Leave')) AS active_count,
            (SELECT COUNT(*) FROM employees e WHERE e.department_id = d.id) AS total_count
     FROM departments d
     LEFT JOIN employees h ON h.id = d.head_employee_id
     ORDER BY d.name ASC"
)->fetchAll();

$activeEmployees = $pdo->query("SELECT id, employee_code, full_name, designation FROM employees WHERE employment_status IN ('Active','On Leave') ORDER BY full_name ASC")->fetchAll();

$viewDeptId = (int)($_GET['view_dept'] ?? 0);
$deptEmployees = [];
$viewDeptName = '';
if ($viewDeptId > 0) {
    foreach ($departments as $d) {
        if ((int)$d['id'] === $viewDeptId) {
            $viewDeptName = $d['name'];
            break;
        }
    }
    $deStmt = $pdo->prepare(
        'SELECT e.id, e.employee_code, e.full_name, e.designation, e.employment_status, e.joining_date, u.email
         FROM employees e
         JOIN users u ON u.id = e.user_id
         WHERE e.department_id = ?
         ORDER BY e.full_name ASC'
    );
    $deStmt->execute([$viewDeptId]);
    $deptEmployees = $deStmt->fetchAll();
}

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="luxe-card">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-plus-circle me-2"></i>Add Department</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="create_department">
          <div class="mb-3">
            <label class="form-label" for="dept_name">Department Name *</label>
            <input type="text" class="form-control" id="dept_name" name="name" required placeholder="e.g. Research & Design">
          </div>
          <div class="mb-3">
            <label class="form-label" for="head_employee_id">Department Head</label>
            <select class="form-select" id="head_employee_id" name="head_employee_id">
              <option value="">Assign later</option>
              <?php foreach ($activeEmployees as $ae): ?>
                <option value="<?= (int)$ae['id'] ?>"><?= e($ae['full_name']) ?> (<?= e($ae['employee_code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label" for="dept_desc">Description</label>
            <textarea class="form-control" id="dept_desc" name="description" rows="3" placeholder="Core responsibilities and scope"></textarea>
          </div>
          <button type="submit" class="btn btn-luxe-primary w-100">Create Department</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="luxe-card mb-4">
      <div class="luxe-card-header">
        <h5 class="mb-0">Departments (<?= count($departments) ?>)</h5>
      </div>
      <div class="table-responsive">
        <table class="table table-luxe">
          <thead>
            <tr>
              <th>ID</th>
              <th>Department</th>
              <th>Department Head</th>
              <th>Active Staff</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($departments)): ?>
              <tr><td colspan="5" class="text-center py-4">No departments configured.</td></tr>
            <?php else: ?>
              <?php foreach ($departments as $d): ?>
                <tr>
                  <td class="fw-bold">#<?= (int)$d['id'] ?></td>
                  <td>
                    <div class="fw-semibold"><?= e($d['name']) ?></div>
                    <div class="small" style="color: var(--text-secondary);"><?= e($d['description'] ?: 'No description') ?></div>
                  </td>
                  <td><?= $d['head_name'] ? e($d['head_name'] . ' (' . $d['head_code'] . ')') : '<span class="text-muted">Unassigned</span>' ?></td>
                  <td><span class="badge-luxe badge-luxe-sage"><?= (int)$d['active_count'] ?> active</span></td>
                  <td class="text-end text-nowrap">
                    <a href="<?= e(url('admin/departments.php?view_dept=' . (int)$d['id'])) ?>" class="btn btn-sm btn-luxe-outline" title="View Employees">
                      <i class="bi bi-people"></i> Staff
                    </a>
                    <button type="button" class="btn btn-sm btn-luxe-secondary edit-dept-btn"
                            data-dept='<?= e(json_encode([
                                'id' => (int)$d['id'],
                                'name' => $d['name'],
                                'description' => $d['description'] ?? '',
                                'head_employee_id' => $d['head_employee_id'] ?? '',
                            ])) ?>'
                            data-bs-toggle="modal" data-bs-target="#editDepartmentModal">
                      <i class="bi bi-pencil"></i>
                    </button>
                    <?php if ((int)$d['active_count'] === 0): ?>
                      <form method="post" class="d-inline" data-confirm="Delete department '<?= e($d['name']) ?>'?">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_department">
                        <input type="hidden" name="department_id" value="<?= (int)$d['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Unused Department"><i class="bi bi-trash"></i></button>
                      </form>
                    <?php else: ?>
                      <button type="button" class="btn btn-sm btn-outline-secondary" disabled title="Cannot delete department with active employees"><i class="bi bi-lock"></i></button>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($viewDeptId > 0): ?>
      <div class="luxe-card">
        <div class="luxe-card-header">
          <h5 class="mb-0">Employees in <?= e($viewDeptName) ?> (<?= count($deptEmployees) ?>)</h5>
          <a href="<?= e(url('admin/departments.php')) ?>" class="btn btn-sm btn-luxe-outline">Close</a>
        </div>
        <div class="table-responsive">
          <table class="table table-luxe">
            <thead><tr><th>ID</th><th>Name</th><th>Designation</th><th>Joined</th><th>Status</th></tr></thead>
            <tbody>
              <?php if (empty($deptEmployees)): ?>
                <tr><td colspan="5" class="text-center py-3">No employees assigned to this department.</td></tr>
              <?php else: ?>
                <?php foreach ($deptEmployees as $de): ?>
                  <tr>
                    <td class="fw-bold"><?= e($de['employee_code']) ?></td>
                    <td>
                      <a href="<?= e(url('admin/employee_view.php?id=' . (int)$de['id'])) ?>" class="fw-semibold"><?= e($de['full_name']) ?></a>
                      <div class="small" style="color: var(--text-secondary);"><?= e($de['email']) ?></div>
                    </td>
                    <td><?= e($de['designation'] ?: '—') ?></td>
                    <td><?= e(formatDate($de['joining_date'])) ?></td>
                    <td><span class="badge-luxe <?= e(statusBadgeClass($de['employment_status'])) ?>"><?= e($de['employment_status']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Edit Department Modal -->
<div class="modal fade" id="editDepartmentModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="update_department">
      <input type="hidden" name="department_id" id="edit_dept_id">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Edit Department</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label">Department Name *</label>
          <input type="text" class="form-control" name="name" id="edit_dept_name" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Department Head</label>
          <select class="form-select" name="head_employee_id" id="edit_dept_head">
            <option value="">Unassigned</option>
            <?php foreach ($activeEmployees as $ae): ?>
              <option value="<?= (int)$ae['id'] ?>"><?= e($ae['full_name']) ?> (<?= e($ae['employee_code']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Description</label>
          <textarea class="form-control" name="description" id="edit_dept_desc" rows="3"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<?php
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  document.querySelectorAll(".edit-dept-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const d = JSON.parse(this.dataset.dept);
      document.getElementById("edit_dept_id").value = d.id;
      document.getElementById("edit_dept_name").value = d.name;
      document.getElementById("edit_dept_desc").value = d.description;
      document.getElementById("edit_dept_head").value = d.head_employee_id;
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
