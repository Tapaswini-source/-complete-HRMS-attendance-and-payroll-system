<?php
/**
 * Reset Password Page
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    redirectByRole((string)$_SESSION['role']);
}

$rawToken = trim((string)($_GET['token'] ?? ($_POST['token'] ?? '')));
$tokenHash = $rawToken !== '' ? hash('sha256', $rawToken) : '';
$validUser = null;
$error = '';

if ($tokenHash !== '') {
    $stmt = $pdo->prepare(
        'SELECT id, email FROM users
         WHERE reset_token_hash = ? AND reset_token_expires_at >= NOW() AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $validUser = $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Security token expired. Please try again.';
    } elseif (!$validUser) {
        $error = 'This password reset link is invalid or has expired.';
    } else {
        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        if (strlen($password) < 8) {
            $error = 'New password must be at least 8 characters long.';
        } elseif ($password !== $confirm) {
            $error = 'Password confirmation does not match.';
        } else {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $pdo->prepare(
                'UPDATE users SET password_hash = ?, reset_token_hash = NULL, reset_token_expires_at = NULL WHERE id = ?'
            );
            $upd->execute([$newHash, (int)$validUser['id']]);
            logAudit($pdo, (int)$validUser['id'], 'PASSWORD_RESET_COMPLETED', 'users', (int)$validUser['id'], 'Password updated via reset token.');

            setFlash('success', 'Your password has been reset. Please sign in with your new credentials.');
            redirect('login.php');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Reset Password · <?= e($companySettings['company_name'] ?? 'Forest Luxe HRMS') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="luxe-auth-body">
  <div class="luxe-auth-card" style="max-width: 760px;">
    <div class="luxe-auth-aside">
      <div>
        <h3 class="mb-3">Set New Password</h3>
        <p style="color: var(--sage-green);">Choose a strong password of at least 8 characters to secure your HRMS account.</p>
      </div>
      <div class="luxe-demo-box">
        Protected with single-use token invalidation upon completion.
      </div>
    </div>
    <div class="luxe-auth-form-pane">
      <h4 class="mb-1">Reset Password</h4>
      <p class="small mb-4">Enter and confirm your new password.</p>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger alert-luxe small"><?= e($error) ?></div>
      <?php endif; ?>

      <?php if (!$validUser): ?>
        <div class="alert alert-warning alert-luxe small">
          This reset token is missing, invalid, or expired. Please request a new reset link.
        </div>
        <a href="<?= e(url('forgot_password.php')) ?>" class="btn btn-luxe-primary w-100">Request New Reset Link</a>
      <?php else: ?>
        <form method="post" novalidate>
          <?= csrfField() ?>
          <input type="hidden" name="token" value="<?= e($rawToken) ?>">
          <div class="mb-3">
            <label class="form-label">Account Email</label>
            <input type="text" class="form-control" value="<?= e($validUser['email']) ?>" disabled>
          </div>
          <div class="mb-3">
            <label class="form-label" for="password">New Password (min 8 chars)</label>
            <input type="password" class="form-control" id="password" name="password" required minlength="8">
          </div>
          <div class="mb-4">
            <label class="form-label" for="confirm_password">Confirm New Password</label>
            <input type="password" class="form-control" id="confirm_password" name="confirm_password" required minlength="8">
          </div>
          <button type="submit" class="btn btn-luxe-primary w-100 py-2">Update Password</button>
        </form>
      <?php endif; ?>

      <div class="mt-3 text-center small">
        <a href="<?= e(url('login.php')) ?>" class="fw-semibold">Return to Login</a>
      </div>
    </div>
  </div>
</body>
</html>
