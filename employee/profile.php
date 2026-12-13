<?php
/**
 * Employee / Manager / HR Profile & Password Management
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole(['employee', 'manager', 'hr', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);
$emp = getEmployeeById($pdo, $empId);

if (!$emp) {
    setFlash('danger', 'Employee profile not found.');
    redirect('logout.php');
}

$pageTitle = 'My Profile';
$pageSubtitle = 'Manage your personal information and account security';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_profile') {
        $phone   = trim((string)($_POST['phone'] ?? ''));
        $gender  = in_array($_POST['gender'] ?? '', ['Male', 'Female', 'Other', 'Prefer not to say'], true) ? (string)$_POST['gender'] : null;
        $dob     = trim((string)($_POST['date_of_birth'] ?? '')) ?: null;
        $address = trim((string)($_POST['address'] ?? '')) ?: null;

        $upd = $pdo->prepare('UPDATE employees SET phone = ?, gender = ?, date_of_birth = ?, address = ? WHERE id = ?');
        $upd->execute([$phone ?: null, $gender, $dob, $address, $empId]);
        logAudit($pdo, (int)$user['id'], 'PROFILE_UPDATED', 'employees', $empId, 'Updated personal contact details.');
        setFlash('success', 'Your profile details have been updated.');
        redirect('employee/profile.php');
    }

    if ($action === 'change_password') {
        $currentPw = (string)($_POST['current_password'] ?? '');
        $newPw     = (string)($_POST['new_password'] ?? '');
        $confirmPw = (string)($_POST['confirm_password'] ?? '');

        $uStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([(int)$user['id']]);
        $hash = (string)$uStmt->fetchColumn();

        if (!password_verify($currentPw, $hash)) {
            setFlash('danger', 'Current password is incorrect.');
        } elseif (strlen($newPw) < 8) {
            setFlash('danger', 'New password must be at least 8 characters long.');
        } elseif ($newPw !== $confirmPw) {
            setFlash('danger', 'New password confirmation does not match.');
        } else {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($newPw, PASSWORD_DEFAULT), (int)$user['id']]);
            logAudit($pdo, (int)$user['id'], 'PASSWORD_CHANGED', 'users', (int)$user['id'], 'User changed password from profile.');
            setFlash('success', 'Password changed successfully.');
        }
        redirect('employee/profile.php');
    }
}

$emp = getEmployeeById($pdo, $empId);

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
  <div class="col-lg-5">
    <div class="luxe-card mb-4">
      <div class="luxe-card-header">
        <h5 class="mb-0">Employment Summary</h5>
        <span class="badge-luxe <?= e(statusBadgeClass($emp['employment_status'])) ?>"><?= e($emp['employment_status']) ?></span>
      </div>
      <div class="luxe-card-body">
        <dl class="row mb-0 gy-2">
          <dt class="col-5">Employee ID</dt><dd class="col-7 fw-bold"><?= e($emp['employee_code']) ?></dd>
          <dt class="col-5">Full Name</dt><dd class="col-7 fw-semibold"><?= e($emp['full_name']) ?></dd>
          <dt class="col-5">Work Email</dt><dd class="col-7"><?= e($emp['email']) ?></dd>
          <dt class="col-5">Department</dt><dd class="col-7"><?= e($emp['department_name'] ?: 'Unassigned') ?></dd>
          <dt class="col-5">Designation</dt><dd class="col-7"><?= e($emp['designation'] ?: 'Staff') ?></dd>
          <dt class="col-5">Reporting Manager</dt><dd class="col-7"><?= e($emp['manager_name'] ?: '—') ?></dd>
          <dt class="col-5">Joining Date</dt><dd class="col-7"><?= e(formatDate($emp['joining_date'])) ?></dd>
          <dt class="col-5">Basic Salary</dt><dd class="col-7 fw-bold"><?= e(formatMoney($emp['basic_salary'])) ?></dd>
        </dl>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="luxe-card mb-4">
      <div class="luxe-card-header">
        <h5 class="mb-0">Update Personal Details</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post" class="row g-3">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="update_profile">
          <div class="col-md-6">
            <label class="form-label">Phone Number</label>
            <input type="text" class="form-control" name="phone" value="<?= e($emp['phone']) ?>">
          </div>
          <div class="col-md-6">
            <label class="form-label">Gender</label>
            <select class="form-select" name="gender">
              <option value="">Select</option>
              <?php foreach (['Male', 'Female', 'Other', 'Prefer not to say'] as $g): ?>
                <option value="<?= e($g) ?>" <?= ($emp['gender'] ?? '') === $g ? 'selected' : '' ?>><?= e($g) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label">Date of Birth</label>
            <input type="date" class="form-control" name="date_of_birth" value="<?= e($emp['date_of_birth']) ?>">
          </div>
          <div class="col-12">
            <label class="form-label">Address</label>
            <textarea class="form-control" name="address" rows="2"><?= e($emp['address']) ?></textarea>
          </div>
          <div class="col-12">
            <button type="submit" class="btn btn-luxe-primary">Save Personal Details</button>
          </div>
        </form>
      </div>
    </div>

    <div class="luxe-card">
      <div class="luxe-card-header">
        <h5 class="mb-0">Change Password</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post" class="row g-3">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="change_password">
          <div class="col-md-4">
            <label class="form-label">Current Password *</label>
            <input type="password" class="form-control" name="current_password" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">New Password *</label>
            <input type="password" class="form-control" name="new_password" minlength="8" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Confirm Password *</label>
            <input type="password" class="form-control" name="confirm_password" minlength="8" required>
          </div>
          <div class="col-12">
            <button type="submit" class="btn btn-luxe-gold">Update Password</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
