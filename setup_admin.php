<?php
/**
 * Secure Initial Admin Account Setup
 * Accessible ONLY when no admin account exists in the database.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

$adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
if ($adminCount > 0) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Setup Locked</title>'
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
        . '<link href="' . e(url('assets/css/style.css')) . '" rel="stylesheet"></head><body class="luxe-auth-body">'
        . '<div class="luxe-card p-4 p-md-5 text-center" style="max-width:480px;">'
        . '<h3 class="mb-2">Initial Setup Completed</h3>'
        . '<p class="mb-4">An administrator account already exists. Setup is locked for security.</p>'
        . '<a href="' . e(url('login.php')) . '" class="btn btn-luxe-primary">Proceed to Login</a></div></body></html>';
    exit;
}

$errors = [];
$fullName = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $errors[] = 'Invalid security token. Please refresh and try again.';
    } else {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email    = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            $errors[] = 'Please enter the administrator full name.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please provide a valid email address.';
        }
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        }
        if ($password !== $confirm) {
            $errors[] = 'Password confirmation does not match.';
        }

        if (empty($errors)) {
            $check = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $check->execute([$email]);
            if ($check->fetch()) {
                $errors[] = 'An account with this email already exists.';
            }
        }

        if (empty($errors)) {
            $pdo->beginTransaction();
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $uStmt = $pdo->prepare("INSERT INTO users (email, password_hash, role, is_active) VALUES (?, ?, 'admin', 1)");
                $uStmt->execute([$email, $hash]);
                $userId = (int)$pdo->lastInsertId();

                $empCode = generateNextEmployeeCode($pdo);
                $eStmt = $pdo->prepare(
                    "INSERT INTO employees (user_id, employee_code, full_name, designation, joining_date, employment_status, basic_salary)
                     VALUES (?, ?, ?, 'System Administrator', CURDATE(), 'Active', 0.00)"
                );
                $eStmt->execute([$userId, $empCode, $fullName]);

                logAudit($pdo, $userId, 'INITIAL_ADMIN_CREATED', 'users', $userId, 'Initialized first administrator account ' . $email);
                $pdo->commit();

                setFlash('success', 'Administrator account created successfully. You may now sign in.');
                redirect('login.php');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors[] = 'Unable to initialize administrator account. Please try again.';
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
  <title>Initial Admin Setup · <?= e($companySettings['company_name'] ?? 'Forest Luxe HRMS') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="luxe-auth-body">
  <div class="luxe-auth-card" style="max-width: 820px;">
    <div class="luxe-auth-aside">
      <div>
        <div class="d-flex align-items-center gap-3 mb-4">
          <img src="<?= e(url($companySettings['company_logo'] ?? 'assets/images/logo.svg')) ?>" alt="Logo" style="width:48px;height:48px;border-radius:12px;border:1px solid var(--muted-gold);">
          <div>
            <h3 class="mb-0 fs-5"><?= e($companySettings['company_name'] ?? 'Verdant Luxe') ?></h3>
            <small style="color: var(--champagne);">One-Time Security Setup</small>
          </div>
        </div>
        <h2 class="fs-3 mb-3">Initialize Your First Administrator</h2>
        <p style="color: var(--sage-green);">No administrator exists in <code>hrms_db</code> yet. Create your primary admin credentials below. Once created, this setup page automatically locks.</p>
      </div>
      <div class="luxe-demo-box">
        <i class="bi bi-shield-lock-fill me-1" style="color: var(--muted-gold);"></i>
        Passwords are protected with Bcrypt hashing and CSRF verification.
      </div>
    </div>

    <div class="luxe-auth-form-pane">
      <h4 class="mb-1">Admin Initialization</h4>
      <p class="small mb-4">Configure the root HR administrator account.</p>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-luxe small">
          <ul class="mb-0 ps-3">
            <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" novalidate>
        <?= csrfField() ?>
        <div class="mb-3">
          <label class="form-label" for="full_name">Administrator Full Name</label>
          <input type="text" class="form-control" id="full_name" name="full_name" value="<?= e($fullName) ?>" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="email">Administrator Email</label>
          <input type="email" class="form-control" id="email" name="email" value="<?= e($email) ?>" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password (min 8 characters)</label>
          <input type="password" class="form-control" id="password" name="password" required minlength="8">
        </div>
        <div class="mb-4">
          <label class="form-label" for="confirm_password">Confirm Password</label>
          <input type="password" class="form-control" id="confirm_password" name="confirm_password" required minlength="8">
        </div>
        <button type="submit" class="btn btn-luxe-primary w-100 py-2">Create Administrator Account</button>
      </form>
    </div>
  </div>
</body>
</html>
