<?php
/**
 * Employee Self-Registration Page
 * Strictly creates accounts with role = 'employee'. Never grants admin/manager access.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    redirectByRole((string)$_SESSION['role']);
}

$departments = $pdo->query('SELECT id, name FROM departments ORDER BY name ASC')->fetchAll();
$errors = [];
$form = [
    'full_name'     => '',
    'email'         => '',
    'phone'         => '',
    'gender'        => '',
    'department_id' => '',
    'designation'   => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid security token. Please refresh and try again.';
    } else {
        $form['full_name']     = trim((string)($_POST['full_name'] ?? ''));
        $form['email']         = strtolower(trim((string)($_POST['email'] ?? '')));
        $form['phone']         = trim((string)($_POST['phone'] ?? ''));
        $form['gender']        = trim((string)($_POST['gender'] ?? ''));
        $form['department_id'] = trim((string)($_POST['department_id'] ?? ''));
        $form['designation']   = trim((string)($_POST['designation'] ?? ''));
        $password              = (string)($_POST['password'] ?? '');
        $confirm               = (string)($_POST['confirm_password'] ?? '');

        if ($form['full_name'] === '' || mb_strlen($form['full_name']) < 2) {
            $errors[] = 'Full name is required (at least 2 characters).';
        }
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        }
        if ($password !== $confirm) {
            $errors[] = 'Passwords do not match.';
        }

        if (empty($errors)) {
            $chk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $chk->execute([$form['email']]);
            if ($chk->fetch()) {
                $errors[] = 'This email address is already registered.';
            }
        }

        $deptId = $form['department_id'] !== '' ? (int)$form['department_id'] : null;
        if ($deptId !== null) {
            $dChk = $pdo->prepare('SELECT id FROM departments WHERE id = ?');
            $dChk->execute([$deptId]);
            if (!$dChk->fetch()) {
                $deptId = null;
            }
        }

        $allowedGenders = ['Male', 'Female', 'Other', 'Prefer not to say'];
        $gender = in_array($form['gender'], $allowedGenders, true) ? $form['gender'] : null;

        if (empty($errors)) {
            $pdo->beginTransaction();
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $uStmt = $pdo->prepare("INSERT INTO users (email, password_hash, role, is_active) VALUES (?, ?, 'employee', 1)");
                $uStmt->execute([$form['email'], $hash]);
                $userId = (int)$pdo->lastInsertId();

                $empCode = generateNextEmployeeCode($pdo);
                $eStmt = $pdo->prepare(
                    "INSERT INTO employees (user_id, employee_code, full_name, phone, gender, department_id, designation, joining_date, employment_status, basic_salary)
                     VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), 'Active', 0.00)"
                );
                $eStmt->execute([
                    $userId,
                    $empCode,
                    $form['full_name'],
                    $form['phone'] !== '' ? $form['phone'] : null,
                    $gender,
                    $deptId,
                    $form['designation'] !== '' ? $form['designation'] : 'Associate',
                ]);
                $empId = (int)$pdo->lastInsertId();

                $defaultShiftId = $pdo->query('SELECT id FROM shifts ORDER BY id ASC LIMIT 1')->fetchColumn();
                if ($defaultShiftId) {
                    $sStmt = $pdo->prepare('INSERT INTO employee_shifts (employee_id, shift_id, effective_from, is_active) VALUES (?, ?, CURDATE(), 1)');
                    $sStmt->execute([$empId, (int)$defaultShiftId]);
                }

                notifyAdmins(
                    $pdo,
                    'New Employee Registration',
                    $form['full_name'] . ' (' . $empCode . ') registered via the employee portal.',
                    'admin/employees.php'
                );
                logAudit($pdo, $userId, 'EMPLOYEE_SELF_REGISTERED', 'employees', $empId, 'Registered ' . $form['email'] . ' as ' . $empCode);

                $pdo->commit();

                setFlash('success', 'Registration complete! Your Employee ID is ' . $empCode . '. Please sign in.');
                redirect('login.php');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Could not complete registration. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Employee Registration · <?= e($companySettings['company_name'] ?? 'Forest Luxe HRMS') ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="luxe-auth-body">
  <div class="luxe-auth-card" style="max-width: 1020px;">
    <div class="luxe-auth-aside">
      <div>
        <div class="d-flex align-items-center gap-3 mb-4">
          <img src="<?= e(url($companySettings['company_logo'] ?? 'assets/images/logo.svg')) ?>" alt="Logo" style="width:48px;height:48px;border-radius:12px;border:1.5px solid var(--muted-gold);">
          <div>
            <h3 class="mb-0 fs-5"><?= e($companySettings['company_name'] ?? 'Verdant Luxe') ?></h3>
            <small style="color: var(--champagne);">Employee Onboarding</small>
          </div>
        </div>
        <h2 class="fs-3 mb-3">Create Your Employee Account</h2>
        <p style="color: var(--sage-green); line-height: 1.6;">
          Register to access daily attendance check-in/out, shift schedules, leave applications, and monthly salary slips.
        </p>
      </div>
      <div class="luxe-demo-box">
        <i class="bi bi-shield-check me-1" style="color: var(--muted-gold);"></i>
        Self-registration provisions standard Employee access only. HR Administrators assign elevated roles, compensation, and reporting managers.
      </div>
    </div>

    <div class="luxe-auth-form-pane">
      <div class="mb-3">
        <h3 class="mb-1">Employee Registration</h3>
        <p class="small mb-0">Fill in your details to generate your unique Employee ID.</p>
      </div>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-luxe small">
          <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('register.php')) ?>" novalidate>
        <?= csrfField() ?>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label" for="full_name">Full Name *</label>
            <input type="text" class="form-control" id="full_name" name="full_name" value="<?= e($form['full_name']) ?>" required>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="email">Work Email *</label>
            <input type="email" class="form-control" id="email" name="email" value="<?= e($form['email']) ?>" required>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="phone">Phone Number</label>
            <input type="text" class="form-control" id="phone" name="phone" value="<?= e($form['phone']) ?>" placeholder="+1-555-0199">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="gender">Gender</label>
            <select class="form-select" id="gender" name="gender">
              <option value="">Select gender</option>
              <?php foreach (['Male', 'Female', 'Other', 'Prefer not to say'] as $g): ?>
                <option value="<?= e($g) ?>" <?= $form['gender'] === $g ? 'selected' : '' ?>><?= e($g) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="department_id">Department</label>
            <select class="form-select" id="department_id" name="department_id">
              <option value="">Select department</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= (string)$form['department_id'] === (string)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="designation">Designation</label>
            <input type="text" class="form-control" id="designation" name="designation" value="<?= e($form['designation']) ?>" placeholder="e.g. Software Engineer">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="password">Password (min 8 chars) *</label>
            <input type="password" class="form-control" id="password" name="password" required minlength="8">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="confirm_password">Confirm Password *</label>
            <input type="password" class="form-control" id="confirm_password" name="confirm_password" required minlength="8">
          </div>
        </div>

        <button type="submit" class="btn btn-luxe-primary w-100 py-2 mt-4">
          <i class="bi bi-person-plus-fill me-1"></i> Complete Registration
        </button>
      </form>

      <div class="mt-3 text-center small">
        Already registered? <a href="<?= e(url('login.php')) ?>" class="fw-bold">Sign In</a>
      </div>
    </div>
  </div>
</body>
</html>
