<?php
/**
 * Secure Login Page (No Default/Demo Credentials Exposed)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    redirectByRole((string)$_SESSION['role']);
}

$adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Security token expired. Please submit the form again.';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $rememberMe = !empty($_POST['remember_me']);

        if ($email === '' || $password === '') {
            $error = 'Please enter both your email address and password.';
        } else {
            $stmt = $pdo->prepare(
                'SELECT u.id, u.email, u.password_hash, u.role, u.hr_permissions, u.is_active,
                        e.id AS employee_id, e.employee_code, e.full_name, e.department_id, e.employment_status
                 FROM users u
                 LEFT JOIN employees e ON e.user_id = u.id
                 WHERE u.email = ? LIMIT 1'
            );
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($password, $user['password_hash'])) {
                $error = 'Invalid email address or password.';
            } elseif ((int)$user['is_active'] !== 1 || in_array($user['employment_status'] ?? 'Active', ['Inactive', 'Terminated'], true)) {
                $error = 'Your account has been deactivated. Please contact HR Administration.';
            } else {
                loginUser($pdo, $user, $rememberMe);
                logAudit($pdo, (int)$user['id'], 'USER_LOGIN', 'users', (int)$user['id'], 'Signed in as ' . $user['role']);
                redirectByRole((string)$user['role']);
            }
        }
    }
}

$flashes = getFlashes();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sign In · <?= e($companySettings['company_name'] ?? 'Verdant HRMS') ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="luxe-auth-body">
  <div class="luxe-auth-card">
    <div class="luxe-auth-aside">
      <div>
        <div class="d-flex align-items-center gap-3 mb-4">
          <img src="<?= e(url($companySettings['company_logo'] ?? 'assets/images/logo.svg')) ?>" alt="Company Logo" style="width:52px;height:52px;border-radius:12px;border:1.5px solid var(--muted-gold);">
          <div>
            <h3 class="mb-0 fs-5"><?= e($companySettings['company_name'] ?? 'Verdant Luxe Enterprises') ?></h3>
            <small style="color: var(--champagne); letter-spacing: 0.08em; text-transform: uppercase;">Human Capital Suite</small>
          </div>
        </div>

        <h2 class="fs-3 mb-3">Executive Workforce, Attendance &amp; Payroll Governance</h2>
        <p class="mb-4" style="color: var(--sage-green); line-height: 1.65;">
          Unified portal for HR administration, shift attendance, multi-stage leave approvals, verified salary disbursements, and official payment receipts.
        </p>
      </div>

      <div class="luxe-demo-box">
        <div class="fw-semibold mb-1" style="color: var(--warm-white);">
          <i class="bi bi-shield-lock-fill me-1" style="color: var(--muted-gold);"></i> Enterprise Security Notice
        </div>
        <div style="color: var(--champagne);">
          Sign in with your assigned corporate email and password. Contact HR Administration if you need account provisioning.
        </div>
      </div>
    </div>

    <div class="luxe-auth-form-pane">
      <div class="mb-4">
        <span class="badge-luxe badge-luxe-gold mb-2">Secure Portal Access</span>
        <h3 class="mb-1">Welcome Back</h3>
        <p class="small mb-0">Sign in to access your Verdant HRMS workspace.</p>
      </div>

      <?php if ($adminCount === 0): ?>
        <div class="alert alert-warning alert-luxe small">
          No administrator account exists yet. <a href="<?= e(url('setup_admin.php')) ?>" class="fw-bold">Run initial admin setup</a>.
        </div>
      <?php endif; ?>

      <?php foreach ($flashes as $fl): ?>
        <div class="alert alert-<?= e($fl['type'] === 'danger' ? 'danger' : 'success') ?> alert-luxe small">
          <?= e($fl['message']) ?>
        </div>
      <?php endforeach; ?>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger alert-luxe small">
          <i class="bi bi-exclamation-circle-fill me-1"></i> <?= e($error) ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('login.php')) ?>" novalidate autocomplete="on">
        <?= csrfField() ?>
        <div class="mb-3">
          <label for="email" class="form-label">Work Email Address</label>
          <div class="input-group">
            <span class="input-group-text bg-white" style="border-color: var(--border-color); color: var(--primary-color);"><i class="bi bi-envelope"></i></span>
            <input type="email" class="form-control" id="email" name="email" value="<?= e($email) ?>" placeholder="Enter your work email" required autofocus autocomplete="email">
          </div>
        </div>

        <div class="mb-3">
          <div class="d-flex justify-content-between align-items-center">
            <label for="password" class="form-label mb-1">Password</label>
            <a href="<?= e(url('forgot_password.php')) ?>" class="small fw-semibold">Forgot password?</a>
          </div>
          <div class="input-group">
            <span class="input-group-text bg-white" style="border-color: var(--border-color); color: var(--primary-color);"><i class="bi bi-lock"></i></span>
            <input type="password" class="form-control" id="password" name="password" placeholder="Enter your password" required autocomplete="current-password">
            <button type="button" class="btn btn-luxe-outline px-3" id="togglePasswordBtn" aria-label="Show or hide password" title="Show / Hide Password">
              <i class="bi bi-eye" id="togglePasswordIcon"></i>
            </button>
          </div>
        </div>

        <div class="form-check mb-3">
          <input class="form-check-input" type="checkbox" value="1" id="remember_me" name="remember_me">
          <label class="form-check-label small" for="remember_me">Keep me signed in on this device (30 days)</label>
        </div>

        <button type="submit" class="btn btn-luxe-primary w-100 py-2 mt-1">
          <i class="bi bi-box-arrow-in-right me-1"></i> Sign In to Workspace
        </button>
      </form>

      <div class="mt-4 pt-3 border-top text-center small" style="border-color: var(--border-color) !important;">
        New team member?
        <a href="<?= e(url('register.php')) ?>" class="fw-bold">Create Employee Account</a>
      </div>
    </div>
  </div>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
  document.addEventListener('DOMContentLoaded', function () {
    const pwInput = document.getElementById('password');
    const toggleBtn = document.getElementById('togglePasswordBtn');
    const toggleIcon = document.getElementById('togglePasswordIcon');
    if (pwInput && toggleBtn && toggleIcon) {
      toggleBtn.addEventListener('click', function () {
        const isHidden = pwInput.type === 'password';
        pwInput.type = isHidden ? 'text' : 'password';
        toggleIcon.className = isHidden ? 'bi bi-eye-slash' : 'bi bi-eye';
      });
    }
  });
  </script>
</body>
</html>
