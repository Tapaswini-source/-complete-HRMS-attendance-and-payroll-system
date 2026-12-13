<?php
/**
 * Admin Employee Management (Complete CRUD + Search + Department Filter)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$pageTitle = 'Employee Management';
$pageSubtitle = 'Create, update, search, filter, assign managers and deactivate staff';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_employee') {
        $fullName   = trim((string)($_POST['full_name'] ?? ''));
        $email      = strtolower(trim((string)($_POST['email'] ?? '')));
        $password   = (string)($_POST['password'] ?? '');
        $role       = in_array($_POST['role'] ?? '', ['admin', 'hr', 'manager', 'employee'], true) ? (string)$_POST['role'] : 'employee';
        $hrPermsJson = null;
        if ($role === 'hr') {
            $postedPerms = (array)($_POST['hr_permissions'] ?? []);
            $permMap = [];
            foreach (array_keys(defaultHrPermissions()) as $permKey) {
                $permMap[$permKey] = !empty($postedPerms[$permKey]);
            }
            $hrPermsJson = json_encode($permMap);
        }
        $phone      = trim((string)($_POST['phone'] ?? ''));
        $gender     = in_array($_POST['gender'] ?? '', ['Male', 'Female', 'Other', 'Prefer not to say'], true) ? (string)$_POST['gender'] : null;
        $dob        = trim((string)($_POST['date_of_birth'] ?? '')) ?: null;
        $address    = trim((string)($_POST['address'] ?? '')) ?: null;
        $deptId     = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
        $designation = trim((string)($_POST['designation'] ?? ''));
        $joiningDate = trim((string)($_POST['joining_date'] ?? '')) ?: date('Y-m-d');
        $status     = in_array($_POST['employment_status'] ?? '', ['Active', 'On Leave', 'Inactive', 'Terminated'], true) ? (string)$_POST['employment_status'] : 'Active';
        $managerId  = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : null;
        $basicSalary = max(0, round((float)($_POST['basic_salary'] ?? 0), 2));
        $shiftId    = !empty($_POST['shift_id']) ? (int)$_POST['shift_id'] : null;

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            setFlash('danger', 'Full name, valid email, and a password of at least 8 characters are required.');
            redirect('admin/employees.php');
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $dup->execute([$email]);
        if ($dup->fetch()) {
            setFlash('danger', 'An account with email ' . $email . ' already exists.');
            redirect('admin/employees.php');
        }

        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare('INSERT INTO users (email, password_hash, role, hr_permissions, is_active) VALUES (?, ?, ?, ?, ?)');
            $isActive = in_array($status, ['Active', 'On Leave'], true) ? 1 : 0;
            $uStmt->execute([$email, password_hash($password, PASSWORD_DEFAULT), $role, $hrPermsJson, $isActive]);
            $newUserId = (int)$pdo->lastInsertId();

            $empCode = generateNextEmployeeCode($pdo);
            $eStmt = $pdo->prepare(
                'INSERT INTO employees (user_id, employee_code, full_name, phone, gender, date_of_birth, address, department_id, designation, joining_date, employment_status, manager_id, basic_salary)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $eStmt->execute([
                $newUserId, $empCode, $fullName, $phone ?: null, $gender, $dob, $address,
                $deptId, $designation ?: 'Associate', $joiningDate, $status, $managerId, $basicSalary
            ]);
            $newEmpId = (int)$pdo->lastInsertId();

            if ($shiftId !== null) {
                $sStmt = $pdo->prepare('INSERT INTO employee_shifts (employee_id, shift_id, effective_from, is_active) VALUES (?, ?, ?, 1)');
                $sStmt->execute([$newEmpId, $shiftId, $joiningDate]);
            }

            logAudit($pdo, (int)$_SESSION['user_id'], 'EMPLOYEE_CREATED', 'employees', $newEmpId, "Added $fullName ($empCode) as $role");
            $pdo->commit();
            setFlash('success', "Employee $fullName ($empCode) created successfully.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to create employee: ' . $e->getMessage());
        }
        redirect('admin/employees.php');
    }

    if ($action === 'update_employee') {
        $empId      = (int)($_POST['employee_id'] ?? 0);
        $emp        = getEmployeeById($pdo, $empId);
        if (!$emp) {
            setFlash('danger', 'Employee record not found.');
            redirect('admin/employees.php');
        }

        $fullName    = trim((string)($_POST['full_name'] ?? ''));
        $email       = strtolower(trim((string)($_POST['email'] ?? '')));
        $newPassword = (string)($_POST['password'] ?? '');
        $role        = in_array($_POST['role'] ?? '', ['admin', 'hr', 'manager', 'employee'], true) ? (string)$_POST['role'] : $emp['role'];
        $hrPermsJson = null;
        if ($role === 'hr') {
            $postedPerms = (array)($_POST['hr_permissions'] ?? []);
            $permMap = [];
            foreach (array_keys(defaultHrPermissions()) as $permKey) {
                $permMap[$permKey] = !empty($postedPerms[$permKey]);
            }
            $hrPermsJson = json_encode($permMap);
        }
        $phone       = trim((string)($_POST['phone'] ?? ''));
        $gender      = in_array($_POST['gender'] ?? '', ['Male', 'Female', 'Other', 'Prefer not to say'], true) ? (string)$_POST['gender'] : null;
        $dob         = trim((string)($_POST['date_of_birth'] ?? '')) ?: null;
        $address     = trim((string)($_POST['address'] ?? '')) ?: null;
        $deptId      = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
        $designation = trim((string)($_POST['designation'] ?? ''));
        $joiningDate = trim((string)($_POST['joining_date'] ?? '')) ?: $emp['joining_date'];
        $status      = in_array($_POST['employment_status'] ?? '', ['Active', 'On Leave', 'Inactive', 'Terminated'], true) ? (string)$_POST['employment_status'] : $emp['employment_status'];
        $managerId   = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : null;
        if ($managerId === $empId) {
            $managerId = null;
        }
        $basicSalary = max(0, round((float)($_POST['basic_salary'] ?? 0), 2));

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            setFlash('danger', 'Full name and a valid email address are required.');
            redirect('admin/employees.php');
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1');
        $dup->execute([$email, (int)$emp['user_id']]);
        if ($dup->fetch()) {
            setFlash('danger', 'Another user already uses the email ' . $email . '.');
            redirect('admin/employees.php');
        }

        $pdo->beginTransaction();
        try {
            $isActive = in_array($status, ['Active', 'On Leave'], true) ? 1 : 0;
            if ($newPassword !== '') {
                if (strlen($newPassword) < 8) {
                    throw new RuntimeException('Replacement password must be at least 8 characters.');
                }
                $uStmt = $pdo->prepare('UPDATE users SET email = ?, role = ?, hr_permissions = ?, is_active = ?, password_hash = ? WHERE id = ?');
                $uStmt->execute([$email, $role, $hrPermsJson, $isActive, password_hash($newPassword, PASSWORD_DEFAULT), (int)$emp['user_id']]);
            } else {
                $uStmt = $pdo->prepare('UPDATE users SET email = ?, role = ?, hr_permissions = ?, is_active = ? WHERE id = ?');
                $uStmt->execute([$email, $role, $hrPermsJson, $isActive, (int)$emp['user_id']]);
            }

            $eStmt = $pdo->prepare(
                'UPDATE employees SET full_name = ?, phone = ?, gender = ?, date_of_birth = ?, address = ?,
                        department_id = ?, designation = ?, joining_date = ?, employment_status = ?, manager_id = ?, basic_salary = ?
                 WHERE id = ?'
            );
            $eStmt->execute([
                $fullName, $phone ?: null, $gender, $dob, $address,
                $deptId, $designation ?: 'Associate', $joiningDate, $status, $managerId, $basicSalary, $empId
            ]);

            logAudit($pdo, (int)$_SESSION['user_id'], 'EMPLOYEE_UPDATED', 'employees', $empId, "Updated $fullName ({$emp['employee_code']})");
            $pdo->commit();
            setFlash('success', "Updated employee {$emp['employee_code']} ($fullName).");
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/employees.php');
    }

    if ($action === 'toggle_or_delete') {
        $empId = (int)($_POST['employee_id'] ?? 0);
        $mode  = (string)($_POST['mode'] ?? 'deactivate');
        $emp   = getEmployeeById($pdo, $empId);

        if (!$emp) {
            setFlash('danger', 'Employee not found.');
            redirect('admin/employees.php');
        }
        if ((int)$emp['user_id'] === (int)$_SESSION['user_id']) {
            setFlash('danger', 'You cannot deactivate or delete your own active administrator account.');
            redirect('admin/employees.php');
        }

        if ($mode === 'activate') {
            $pdo->prepare("UPDATE employees SET employment_status = 'Active' WHERE id = ?")->execute([$empId]);
            $pdo->prepare('UPDATE users SET is_active = 1 WHERE id = ?')->execute([(int)$emp['user_id']]);
            logAudit($pdo, (int)$_SESSION['user_id'], 'EMPLOYEE_REACTIVATED', 'employees', $empId, "Reactivated {$emp['employee_code']}");
            setFlash('success', "{$emp['full_name']} has been reactivated.");
            redirect('admin/employees.php');
        }

        $depStmt = $pdo->prepare(
            'SELECT
               (SELECT COUNT(*) FROM payroll WHERE employee_id = ?) +
               (SELECT COUNT(*) FROM attendance WHERE employee_id = ?) +
               (SELECT COUNT(*) FROM leave_requests WHERE employee_id = ?) AS total_deps'
        );
        $depStmt->execute([$empId, $empId, $empId]);
        $hasDeps = ((int)$depStmt->fetchColumn()) > 0;

        if ($mode === 'delete' && !$hasDeps) {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$emp['user_id']]);
                logAudit($pdo, (int)$_SESSION['user_id'], 'EMPLOYEE_DELETED', 'employees', $empId, "Permanently deleted {$emp['full_name']} ({$emp['employee_code']})");
                $pdo->commit();
                setFlash('success', "Employee {$emp['full_name']} permanently removed (no historical payroll/attendance dependencies).");
            } catch (Throwable $e) {
                $pdo->rollBack();
                setFlash('danger', 'Could not delete employee.');
            }
        } else {
            $pdo->prepare("UPDATE employees SET employment_status = 'Inactive' WHERE id = ?")->execute([$empId]);
            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([(int)$emp['user_id']]);
            logAudit($pdo, (int)$_SESSION['user_id'], 'EMPLOYEE_DEACTIVATED', 'employees', $empId, "Deactivated {$emp['employee_code']}" . ($hasDeps ? ' (preserved historical records)' : ''));
            $msg = $mode === 'delete' && $hasDeps
                ? "{$emp['full_name']} has historical attendance/leave/payroll records, so their account was safely deactivated instead of hard-deleted."
                : "{$emp['full_name']} has been deactivated.";
            setFlash('warning', $msg);
        }
        redirect('admin/employees.php');
    }
}

$search = trim((string)($_GET['q'] ?? ''));
$deptFilter = (int)($_GET['department_id'] ?? 0);
$statusFilter = trim((string)($_GET['status'] ?? ''));

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(e.full_name LIKE ? OR e.employee_code LIKE ? OR u.email LIKE ? OR e.designation LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($deptFilter > 0) {
    $where[] = 'e.department_id = ?';
    $params[] = $deptFilter;
}
if ($statusFilter !== '') {
    $where[] = 'e.employment_status = ?';
    $params[] = $statusFilter;
}

$sql = 'SELECT e.*, u.email, u.role, u.hr_permissions, u.is_active,
               d.name AS department_name,
               m.full_name AS manager_name
        FROM employees e
        JOIN users u ON u.id = e.user_id
        LEFT JOIN departments d ON d.id = e.department_id
        LEFT JOIN employees m ON m.id = e.manager_id';
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY e.id DESC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$employees = $stmt->fetchAll();

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC')->fetchAll();
$managers = $pdo->query("SELECT e.id, e.full_name, e.employee_code, u.role FROM employees e JOIN users u ON u.id = e.user_id WHERE e.employment_status = 'Active' AND u.role IN ('manager','admin') ORDER BY e.full_name ASC")->fetchAll();
$shifts = $pdo->query('SELECT id, name, start_time, end_time FROM shifts ORDER BY id ASC')->fetchAll();
$nextCode = generateNextEmployeeCode($pdo);

include __DIR__ . '/../includes/header.php';
?>

<div class="luxe-card mb-4">
  <div class="luxe-card-body">
    <form method="get" class="row g-3 align-items-end">
      <div class="col-md-4">
        <label class="form-label" for="q">Search Employees</label>
        <input type="text" class="form-control" id="q" name="q" value="<?= e($search) ?>" placeholder="Name, ID (EMP-0001), email, designation">
      </div>
      <div class="col-md-3">
        <label class="form-label" for="department_id">Department</label>
        <select class="form-select" id="department_id" name="department_id">
          <option value="">All Departments</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= $deptFilter === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="form-label" for="status">Status</label>
        <select class="form-select" id="status" name="status">
          <option value="">All Statuses</option>
          <?php foreach (['Active', 'On Leave', 'Inactive', 'Terminated'] as $st): ?>
            <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3 d-flex gap-2">
        <button type="submit" class="btn btn-luxe-primary flex-grow-1"><i class="bi bi-funnel me-1"></i> Filter</button>
        <a href="<?= e(url('admin/employees.php')) ?>" class="btn btn-luxe-outline">Reset</a>
        <button type="button" class="btn btn-luxe-gold" data-bs-toggle="modal" data-bs-target="#addEmployeeModal">
          <i class="bi bi-plus-lg"></i> Add
        </button>
      </div>
    </form>
  </div>
</div>

<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Employee Directory (<?= count($employees) ?>)</h5>
    <button type="button" class="btn btn-luxe-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addEmployeeModal">
      <i class="bi bi-person-plus-fill me-1"></i> Add Employee
    </button>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Employee ID</th>
          <th>Full Name &amp; Contact</th>
          <th>Department &amp; Role</th>
          <th>Manager</th>
          <th>Joining Date</th>
          <th>Basic Salary</th>
          <th>Status</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($employees)): ?>
          <tr><td colspan="8" class="text-center py-4">No matching employees found.</td></tr>
        <?php else: ?>
          <?php foreach ($employees as $emp): ?>
            <tr>
              <td><span class="fw-bold"><?= e($emp['employee_code']) ?></span></td>
              <td>
                <div class="fw-semibold"><?= e($emp['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($emp['email']) ?><?= !empty($emp['phone']) ? ' &bull; ' . e($emp['phone']) : '' ?></div>
              </td>
              <td>
                <div><?= e($emp['department_name'] ?: 'Unassigned') ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($emp['designation'] ?: 'Staff') ?> &bull; <span class="text-uppercase fw-semibold"><?= e($emp['role']) ?></span></div>
              </td>
              <td><?= e($emp['manager_name'] ?: '—') ?></td>
              <td><?= e(formatDate($emp['joining_date'])) ?></td>
              <td class="fw-semibold"><?= e(formatMoney($emp['basic_salary'])) ?></td>
              <td><span class="badge-luxe <?= e(statusBadgeClass($emp['employment_status'])) ?>"><?= e($emp['employment_status']) ?></span></td>
              <td class="text-end text-nowrap">
                <a href="<?= e(url('admin/employee_view.php?id=' . (int)$emp['id'])) ?>" class="btn btn-sm btn-luxe-outline" title="View Details">
                  <i class="bi bi-eye"></i>
                </a>
                <button type="button" class="btn btn-sm btn-luxe-secondary edit-emp-btn"
                        title="Edit Employee"
                        data-emp='<?= e(json_encode([
                            'id' => (int)$emp['id'],
                            'employee_code' => $emp['employee_code'],
                            'full_name' => $emp['full_name'],
                            'email' => $emp['email'],
                            'role' => $emp['role'],
                            'phone' => $emp['phone'] ?? '',
                            'gender' => $emp['gender'] ?? '',
                            'date_of_birth' => $emp['date_of_birth'] ?? '',
                            'address' => $emp['address'] ?? '',
                            'department_id' => $emp['department_id'] ?? '',
                            'designation' => $emp['designation'] ?? '',
                            'joining_date' => $emp['joining_date'],
                            'employment_status' => $emp['employment_status'],
                            'manager_id' => $emp['manager_id'] ?? '',
                            'basic_salary' => $emp['basic_salary'],
                            'hr_permissions' => parseHrPermissions($emp['hr_permissions'] ?? null, (string)$emp['role']),
                        ])) ?>'
                        data-bs-toggle="modal" data-bs-target="#editEmployeeModal">
                  <i class="bi bi-pencil-square"></i>
                </button>
                <?php if ((int)$emp['user_id'] !== (int)$_SESSION['user_id']): ?>
                  <?php if ($emp['employment_status'] === 'Inactive' || $emp['employment_status'] === 'Terminated'): ?>
                    <form method="post" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="toggle_or_delete">
                      <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                      <input type="hidden" name="mode" value="activate">
                      <button type="submit" class="btn btn-sm btn-luxe-primary" title="Reactivate"><i class="bi bi-arrow-counterclockwise"></i></button>
                    </form>
                  <?php else: ?>
                    <form method="post" class="d-inline" data-confirm="Deactivate or remove <?= e($emp['full_name']) ?>? Historical payroll/attendance records will be preserved if present.">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="toggle_or_delete">
                      <input type="hidden" name="employee_id" value="<?= (int)$emp['id'] ?>">
                      <input type="hidden" name="mode" value="delete">
                      <button type="submit" class="btn btn-sm btn-outline-danger" title="Deactivate / Delete"><i class="bi bi-trash"></i></button>
                    </form>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add Employee Modal -->
<div class="modal fade" id="addEmployeeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="create_employee">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title"><i class="bi bi-person-plus-fill me-2"></i>Add New Employee</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label">Auto Employee ID</label>
            <input type="text" class="form-control" value="<?= e($nextCode) ?>" disabled>
          </div>
          <div class="col-md-8">
            <label class="form-label">Full Name *</label>
            <input type="text" class="form-control" name="full_name" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Work Email *</label>
            <input type="email" class="form-control" name="email" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Initial Password (min 8 chars) *</label>
            <input type="password" class="form-control" name="password" minlength="8" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Phone Number</label>
            <input type="text" class="form-control" name="phone">
          </div>
          <div class="col-md-4">
            <label class="form-label">Gender</label>
            <select class="form-select" name="gender">
              <option value="">Select</option>
              <option value="Male">Male</option>
              <option value="Female">Female</option>
              <option value="Other">Other</option>
              <option value="Prefer not to say">Prefer not to say</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Date of Birth</label>
            <input type="date" class="form-control" name="date_of_birth">
          </div>
          <div class="col-md-6">
            <label class="form-label">Department</label>
            <select class="form-select" name="department_id">
              <option value="">Unassigned</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Designation</label>
            <input type="text" class="form-control" name="designation" placeholder="e.g. Senior Analyst">
          </div>
          <div class="col-md-4">
            <label class="form-label">System Role</label>
            <select class="form-select" name="role" id="add_role">
              <option value="employee">Employee</option>
              <option value="manager">Manager</option>
              <option value="hr">HR</option>
              <option value="admin">Admin</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Assigned Manager</label>
            <select class="form-select" name="manager_id">
              <option value="">None</option>
              <?php foreach ($managers as $m): ?>
                <option value="<?= (int)$m['id'] ?>"><?= e($m['full_name']) ?> (<?= e($m['employee_code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Initial Shift</label>
            <select class="form-select" name="shift_id">
              <?php foreach ($shifts as $sh): ?>
                <option value="<?= (int)$sh['id'] ?>"><?= e($sh['name']) ?> (<?= e(formatTime($sh['start_time'])) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Joining Date *</label>
            <input type="date" class="form-control" name="joining_date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Employment Status</label>
            <select class="form-select" name="employment_status">
              <option value="Active">Active</option>
              <option value="On Leave">On Leave</option>
              <option value="Inactive">Inactive</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Monthly Basic Salary *</label>
            <input type="number" step="0.01" min="0" class="form-control" name="basic_salary" value="5000.00" required>
          </div>
          <div class="col-12 d-none" id="addHrPermissionsBox">
            <div class="p-3 rounded-3" style="background:var(--warm-white);border:1px solid var(--border-color);">
              <label class="form-label d-block mb-2">HR Module Permissions</label>
              <div class="row g-2 small">
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="hr_permissions[can_manage_attendance]" value="1" checked> Manage &amp; Correct Attendance</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="hr_permissions[can_view_payroll]" value="1" checked> View Payroll &amp; Payslips</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="hr_permissions[can_prepare_payments]" value="1" checked> Prepare Salary Payments</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1" name="hr_permissions[can_generate_receipts]" value="1"> Confirm Paid &amp; Generate Receipts</label></div>
              </div>
            </div>
          </div>
          <div class="col-12">
            <label class="form-label">Residential Address</label>
            <textarea class="form-control" name="address" rows="2"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Save Employee</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Employee Modal -->
<div class="modal fade" id="editEmployeeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="update_employee">
      <input type="hidden" name="employee_id" id="edit_emp_id">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Edit Employee <span id="edit_emp_code_badge" class="badge bg-light text-dark ms-2"></span></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label">Full Name *</label>
            <input type="text" class="form-control" name="full_name" id="edit_full_name" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Work Email *</label>
            <input type="email" class="form-control" name="email" id="edit_email" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Reset Password (leave blank to keep current)</label>
            <input type="password" class="form-control" name="password" minlength="8" placeholder="Optional new password">
          </div>
          <div class="col-md-6">
            <label class="form-label">Phone Number</label>
            <input type="text" class="form-control" name="phone" id="edit_phone">
          </div>
          <div class="col-md-4">
            <label class="form-label">Gender</label>
            <select class="form-select" name="gender" id="edit_gender">
              <option value="">Select</option>
              <option value="Male">Male</option>
              <option value="Female">Female</option>
              <option value="Other">Other</option>
              <option value="Prefer not to say">Prefer not to say</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Date of Birth</label>
            <input type="date" class="form-control" name="date_of_birth" id="edit_dob">
          </div>
          <div class="col-md-4">
            <label class="form-label">Joining Date *</label>
            <input type="date" class="form-control" name="joining_date" id="edit_joining_date" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Department</label>
            <select class="form-select" name="department_id" id="edit_department_id">
              <option value="">Unassigned</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Designation</label>
            <input type="text" class="form-control" name="designation" id="edit_designation">
          </div>
          <div class="col-md-4">
            <label class="form-label">System Role</label>
            <select class="form-select" name="role" id="edit_role">
              <option value="employee">Employee</option>
              <option value="manager">Manager</option>
              <option value="hr">HR</option>
              <option value="admin">Admin</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Assigned Manager</label>
            <select class="form-select" name="manager_id" id="edit_manager_id">
              <option value="">None</option>
              <?php foreach ($managers as $m): ?>
                <option value="<?= (int)$m['id'] ?>"><?= e($m['full_name']) ?> (<?= e($m['employee_code']) ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Employment Status</label>
            <select class="form-select" name="employment_status" id="edit_status">
              <option value="Active">Active</option>
              <option value="On Leave">On Leave</option>
              <option value="Inactive">Inactive</option>
              <option value="Terminated">Terminated</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label">Monthly Basic Salary *</label>
            <input type="number" step="0.01" min="0" class="form-control" name="basic_salary" id="edit_basic_salary" required>
          </div>
          <div class="col-md-8">
            <label class="form-label">Residential Address</label>
            <input type="text" class="form-control" name="address" id="edit_address">
          </div>
          <div class="col-12 d-none" id="editHrPermissionsBox">
            <div class="p-3 rounded-3" style="background:var(--warm-white);border:1px solid var(--border-color);">
              <label class="form-label d-block mb-2">HR Module Permissions</label>
              <div class="row g-2 small">
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1 edit-hr-perm" data-perm="can_manage_attendance" name="hr_permissions[can_manage_attendance]" value="1"> Manage &amp; Correct Attendance</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1 edit-hr-perm" data-perm="can_view_payroll" name="hr_permissions[can_view_payroll]" value="1"> View Payroll &amp; Payslips</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1 edit-hr-perm" data-perm="can_prepare_payments" name="hr_permissions[can_prepare_payments]" value="1"> Prepare Salary Payments</label></div>
                <div class="col-md-6"><label class="form-check-label"><input type="checkbox" class="form-check-input me-1 edit-hr-perm" data-perm="can_generate_receipts" name="hr_permissions[can_generate_receipts]" value="1"> Confirm Paid &amp; Generate Receipts</label></div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Update Employee</button>
      </div>
    </form>
  </div>
</div>

<?php
$openAddModal = ($_GET['action'] ?? '') === 'add';
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const addRoleSel = document.getElementById("add_role");
  const addHrBox = document.getElementById("addHrPermissionsBox");
  const editRoleSel = document.getElementById("edit_role");
  const editHrBox = document.getElementById("editHrPermissionsBox");
  function syncHrBox(sel, box) {
    if (!sel || !box) return;
    box.classList.toggle("d-none", sel.value !== "hr");
  }
  if (addRoleSel) addRoleSel.addEventListener("change", function() { syncHrBox(addRoleSel, addHrBox); });
  if (editRoleSel) editRoleSel.addEventListener("change", function() { syncHrBox(editRoleSel, editHrBox); });

  document.querySelectorAll(".edit-emp-btn").forEach(function(btn) {
    btn.addEventListener("click", function() {
      const data = JSON.parse(this.dataset.emp);
      document.getElementById("edit_emp_id").value = data.id;
      document.getElementById("edit_emp_code_badge").textContent = data.employee_code;
      document.getElementById("edit_full_name").value = data.full_name;
      document.getElementById("edit_email").value = data.email;
      document.getElementById("edit_role").value = data.role;
      document.getElementById("edit_phone").value = data.phone;
      document.getElementById("edit_gender").value = data.gender;
      document.getElementById("edit_dob").value = data.date_of_birth;
      document.getElementById("edit_address").value = data.address;
      document.getElementById("edit_department_id").value = data.department_id;
      document.getElementById("edit_designation").value = data.designation;
      document.getElementById("edit_joining_date").value = data.joining_date;
      document.getElementById("edit_status").value = data.employment_status;
      document.getElementById("edit_manager_id").value = data.manager_id;
      document.getElementById("edit_basic_salary").value = data.basic_salary;
      const perms = data.hr_permissions || {};
      document.querySelectorAll(".edit-hr-perm").forEach(function(chk) {
        chk.checked = !!perms[chk.dataset.perm];
      });
      syncHrBox(editRoleSel, editHrBox);
    });
  });
  ' . ($openAddModal ? 'new bootstrap.Modal(document.getElementById("addEmployeeModal")).show();' : '') . '
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
