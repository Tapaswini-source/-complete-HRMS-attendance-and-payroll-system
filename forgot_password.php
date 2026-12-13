<?php
/**
 * Forgot Password Page
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    redirectByRole((string)$_SESSION['role']);
}

$message = '';
$resetLinkPreview = '';
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Security token expired. Please try again.';
    } else {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $stmt = $pdo->prepare('SELECT id, is_active FROM users WHERE email = ? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && (int)$user['is_active'] === 1) {
                $rawToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $rawToken);
                $expiresAt = (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');

                $upd = $pdo->prepare('UPDATE users SET reset_token_hash = ?, reset_token_expires_at = ? WHERE id = ?');
                $upd->execute([$tokenHash, $expiresAt, (int)$user['id']]);
                logAudit($pdo, (int)$user['id'], 'PASSWORD_RESET_REQUESTED', 'users', (int)$user['id'], 'Generated password reset token.');

                $resetLinkPreview = url('reset_password.php?token=' . urlencode($rawToken));
            }

            $message = 'If an active account matches that email, a password reset link valid for 1 hour has been generated.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Forgot Password · <?= e($companySettings['company_name'] ?? 'Forest Luxe HRMS') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="luxe-auth-body">
  <div class="luxe-auth-card" style="max-width: 780px;">
    <div class="luxe-auth-aside">
      <div>
        <h3 class="mb-3">Account Recovery</h3>
        <p style="color: var(--sage-green);">Enter your registered email address to generate a time-limited reset token.</p>
      </div>
      <div class="luxe-demo-box">
        Reset tokens are stored as SHA-256 hashes in MariaDB and expire automatically after 60 minutes.
      </div>
    </div>
    <div class="luxe-auth-form-pane">
      <h4 class="mb-1">Forgot Password</h4>
      <p class="small mb-4">We will prepare your password reset link.</p>

      <?php if ($error !== ''): ?>
        <div class="alert alert-danger alert-luxe small"><?= e($error) ?></div>
      <?php endif; ?>

      <?php if ($message !== ''): ?>
        <div class="alert alert-success alert-luxe small"><?= e($message) ?></div>
      <?php endif; ?>

      <?php if ($resetLinkPreview !== ''): ?>
        <div class="alert alert-warning alert-luxe small">
          <div class="fw-bold mb-1"><i class="bi bi-envelope-paper me-1"></i> Local XAMPP Reset Link (No SMTP Configured):</div>
          <a href="<?= e($resetLinkPreview) ?>" class="text-break fw-semibold"><?= e($resetLinkPreview) ?></a>
        </div>
      <?php endif; ?>

      <form method="post" novalidate>
        <?= csrfField() ?>
        <div class="mb-3">
          <label class="form-label" for="email">Registered Email Address</label>
          <input type="email" class="form-control" id="email" name="email" value="<?= e($email) ?>" required>
        </div>
        <button type="submit" class="btn btn-luxe-primary w-100 py-2">Generate Reset Link</button>
      </form>

      <div class="mt-3 text-center small">
        <a href="<?= e(url('login.php')) ?>" class="fw-semibold"><i class="bi bi-arrow-left me-1"></i>Back to Sign In</a>
      </div>
    </div>
  </div>
</body>
</html>
