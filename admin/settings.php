<?php
/**
 * Admin Settings: Company, SMTP Mail, Payroll Policies, Indian Tax Rules, Deductions & Audit Logs
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/mail.php';
require_once __DIR__ . '/../includes/Mailer.php';

requireRole('admin');

$pageTitle = 'System Settings';
$pageSubtitle = 'Company identity, SMTP mail delivery, gender-neutral tax slabs, deduction policies & audit trail';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_company') {
        $name     = trim((string)($_POST['company_name'] ?? ''));
        $email    = trim((string)($_POST['company_email'] ?? ''));
        $phone    = trim((string)($_POST['company_phone'] ?? ''));
        $address  = trim((string)($_POST['company_address'] ?? ''));
        $timezone = trim((string)($_POST['timezone'] ?? 'Asia/Kolkata'));
        $currSym  = trim((string)($_POST['currency_symbol'] ?? '$')) ?: '$';
        $currCode = trim((string)($_POST['currency_code'] ?? 'USD')) ?: 'USD';
        $workHrs  = max(1, min(24, (float)($_POST['work_hours_per_day'] ?? 8.0)));
        $halfHrs  = max(0.5, min(12, (float)($_POST['half_day_hours'] ?? 4.0)));

        if ($name === '' || !in_array($timezone, timezone_identifiers_list(), true)) {
            setFlash('danger', 'Valid company name and timezone are required.');
            redirect('admin/settings.php');
        }

        $upd = $pdo->prepare(
            'UPDATE company_settings
             SET company_name = ?, company_email = ?, company_phone = ?, company_address = ?,
                 timezone = ?, currency_symbol = ?, currency_code = ?, work_hours_per_day = ?, half_day_hours = ?
             WHERE id = ?'
        );
        $upd->execute([$name, $email ?: null, $phone ?: null, $address ?: null, $timezone, $currSym, $currCode, $workHrs, $halfHrs, (int)$companySettings['id']]);
        logAudit($pdo, (int)$_SESSION['user_id'], 'COMPANY_SETTINGS_UPDATED', 'company_settings', (int)$companySettings['id'], "Updated company settings (timezone: $timezone)");
        setFlash('success', 'Company settings updated.');
        redirect('admin/settings.php');
    }

    if ($action === 'save_smtp') {
        $host      = trim((string)($_POST['smtp_host'] ?? 'smtp.gmail.com'));
        $port      = max(1, min(65535, (int)($_POST['smtp_port'] ?? 587)));
        $enc       = in_array($_POST['smtp_encryption'] ?? '', ['tls', 'ssl', 'none'], true) ? (string)$_POST['smtp_encryption'] : 'tls';
        $username  = trim((string)($_POST['smtp_username'] ?? ''));
        $fromEmail = trim((string)($_POST['smtp_from_email'] ?? ''));
        $fromName  = trim((string)($_POST['smtp_from_name'] ?? 'HR Department - Verdant Technologies'));
        $newPass   = (string)($_POST['smtp_password'] ?? '');

        $pdo->prepare(
            'UPDATE company_settings SET smtp_host = ?, smtp_port = ?, smtp_encryption = ?, smtp_username = ?, smtp_from_email = ?, smtp_from_name = ? WHERE id = ?'
        )->execute([$host, $port, $enc, $username ?: null, $fromEmail ?: null, $fromName, (int)$companySettings['id']]);

        // Store SMTP password securely in config/mail.local.php (never exposed in frontend)
        if ($newPass !== '') {
            $localFile = APP_ROOT . '/config/mail.local.php';
            $export = "<?php\nreturn " . var_export([
                'host'       => $host,
                'port'       => $port,
                'encryption' => $enc,
                'username'   => $username,
                'password'   => $newPass,
                'from_email' => $fromEmail,
                'from_name'  => $fromName,
            ], true) . ";\n";
            file_put_contents($localFile, $export, LOCK_EX);
        }

        logAudit($pdo, (int)$_SESSION['user_id'], 'SMTP_SETTINGS_UPDATED', 'company_settings', (int)$companySettings['id'], "Updated SMTP host $host:$port ($enc)");
        setFlash('success', 'SMTP configuration saved securely.');
        redirect('admin/settings.php#smtp-settings');
    }

    if ($action === 'test_smtp_connection') {
        $testRes = testSmtpConnection($companySettings);
        logAudit(
            $pdo,
            (int)$_SESSION['user_id'],
            $testRes['ok'] ? 'SMTP_CONNECTION_TEST_PASSED' : 'SMTP_CONNECTION_TEST_FAILED',
            'company_settings',
            (int)$companySettings['id'],
            $testRes['ok'] ? $testRes['message'] : $testRes['error']
        );
        setFlash($testRes['ok'] ? 'success' : 'danger', $testRes['ok'] ? $testRes['message'] : $testRes['error']);
        redirect('admin/settings.php#smtp-settings');
    }

    if ($action === 'save_gst_settings') {
        $gstEnabled  = isset($_POST['gst_enabled']) && (int)$_POST['gst_enabled'] === 1 ? 1 : 0;
        $gstItem     = trim((string)($_POST['gst_taxable_item'] ?? ''));
        $gstRate     = max(0.0, min(50.0, round((float)($_POST['gst_rate'] ?? 0), 2)));
        $gstBase     = in_array($_POST['gst_taxable_base'] ?? '', ['none', 'custom_fixed', 'allowances', 'bonus', 'overtime'], true)
            ? (string)$_POST['gst_taxable_base'] : 'none';
        $gstCustom   = max(0.0, round((float)($_POST['gst_custom_base_amount'] ?? 0), 2));
        $gstNote     = trim((string)($_POST['gst_policy_note'] ?? ''));

        if ($gstEnabled === 1 && $gstRate > 0 && ($gstItem === '' || $gstBase === 'none')) {
            setFlash('danger', 'When GST is enabled with a non-zero rate, please specify both the legally taxable item name and a taxable base.');
            redirect('admin/settings.php#gst-settings');
        }
        if ($gstNote === '') {
            $gstNote = 'Default 0% - GST is applied only to explicitly configured legally taxable items and never deducted from employee net salary.';
        }

        $pdo->prepare(
            'UPDATE company_settings
             SET gst_enabled = ?, gst_taxable_item = ?, gst_rate = ?, gst_taxable_base = ?, gst_custom_base_amount = ?, gst_policy_note = ?
             WHERE id = ?'
        )->execute([$gstEnabled, $gstItem !== '' ? $gstItem : null, $gstRate, $gstBase, $gstCustom, $gstNote, (int)$companySettings['id']]);

        logAudit(
            $pdo,
            (int)$_SESSION['user_id'],
            'GST_SETTINGS_UPDATED',
            'company_settings',
            (int)$companySettings['id'],
            "Updated GST policy: enabled=$gstEnabled, rate=$gstRate%, base=$gstBase, item=" . ($gstItem ?: 'None')
        );
        setFlash('success', 'Configurable GST policy saved. Employee net salary remains protected from GST deductions.');
        redirect('admin/settings.php#gst-settings');
    }

    if ($action === 'save_payroll_policies') {
        $values = $_POST['settings'] ?? [];
        $activeFlags = $_POST['active'] ?? [];

        $pdo->beginTransaction();
        try {
            $allKeys = $pdo->query('SELECT id, setting_key, setting_type FROM payroll_settings')->fetchAll();
            $upd = $pdo->prepare('UPDATE payroll_settings SET setting_value = ?, is_active = ? WHERE id = ?');

            foreach ($allKeys as $row) {
                $k = $row['setting_key'];
                if ($row['setting_type'] === 'boolean') {
                    $val = isset($values[$k]) && (int)$values[$k] === 1 ? 1.0 : 0.0;
                    $isActive = 1;
                } else {
                    $val = max(0.0, (float)($values[$k] ?? 0));
                    $isActive = isset($activeFlags[$k]) ? 1 : 0;
                }
                $upd->execute([$val, $isActive, (int)$row['id']]);
            }

            logAudit($pdo, (int)$_SESSION['user_id'], 'PAYROLL_POLICIES_UPDATED', 'payroll_settings', null, 'Updated configurable payroll & allowance policy settings.');
            $pdo->commit();
            setFlash('success', 'Payroll policy settings saved.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to update payroll policies.');
        }
        redirect('admin/settings.php#payroll-policies');
    }

    if ($action === 'save_tax_rules') {
        $slabs = $_POST['slabs'] ?? [];
        $stdDed = max(0.0, (float)($_POST['standard_deduction_annual'] ?? 75000));
        $cessPct = max(0.0, min(50.0, (float)($_POST['surcharge_cess_pct'] ?? 4)));
        $activeFlags = $_POST['slab_active'] ?? [];

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare(
                'UPDATE payroll_tax_rules
                 SET min_annual_income = ?, max_annual_income = ?, tax_rate_pct = ?, standard_deduction_annual = ?, surcharge_cess_pct = ?, is_active = ?
                 WHERE id = ?'
            );
            foreach ($slabs as $id => $row) {
                $minInc = max(0.0, (float)($row['min'] ?? 0));
                $maxRaw = trim((string)($row['max'] ?? ''));
                $maxInc = $maxRaw !== '' ? max($minInc, (float)$maxRaw) : null;
                $rate   = max(0.0, min(60.0, (float)($row['rate'] ?? 0)));
                $isAct  = isset($activeFlags[$id]) ? 1 : 0;
                $upd->execute([$minInc, $maxInc, $rate, $stdDed, $cessPct, $isAct, (int)$id]);
            }
            logAudit($pdo, (int)$_SESSION['user_id'], 'TAX_RULES_UPDATED', 'payroll_tax_rules', null, 'Updated gender-neutral Indian income tax slab rules.');
            $pdo->commit();
            setFlash('success', 'Income tax slab rules updated.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to update tax rules.');
        }
        redirect('admin/settings.php#tax-rules');
    }

    if ($action === 'save_deductions') {
        $deds = $_POST['deductions'] ?? [];
        $activeFlags = $_POST['ded_active'] ?? [];

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare(
                'UPDATE payroll_deductions
                 SET calculation_method = ?, rate_or_amount = ?, monthly_threshold = ?, max_cap = ?, is_active = ?
                 WHERE id = ?'
            );
            foreach ($deds as $id => $row) {
                $method = in_array($row['method'] ?? '', ['percentage_basic', 'percentage_gross', 'fixed'], true) ? (string)$row['method'] : 'fixed';
                $val    = max(0.0, (float)($row['rate_or_amount'] ?? 0));
                $thresh = max(0.0, (float)($row['threshold'] ?? 0));
                $capRaw = trim((string)($row['cap'] ?? ''));
                $cap    = $capRaw !== '' ? max(0.0, (float)$capRaw) : null;
                $isAct  = isset($activeFlags[$id]) ? 1 : 0;
                $upd->execute([$method, $val, $thresh, $cap, $isAct, (int)$id]);
            }
            logAudit($pdo, (int)$_SESSION['user_id'], 'DEDUCTION_RULES_UPDATED', 'payroll_deductions', null, 'Updated configurable statutory & employee-approved deduction rules.');
            $pdo->commit();
            setFlash('success', 'Deduction rules updated.');
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to update deduction rules.');
        }
        redirect('admin/settings.php#deduction-rules');
    }
}

$companySettings = getCompanySettings($pdo, true);
$smtpCfg = getSmtpConfig($companySettings);
$hasSmtpPassword = $smtpCfg['password'] !== '';

$payrollPolicies = $pdo->query('SELECT * FROM payroll_settings ORDER BY id ASC')->fetchAll();
$taxRules = $pdo->query('SELECT * FROM payroll_tax_rules ORDER BY min_annual_income ASC')->fetchAll();
$deductionRules = $pdo->query('SELECT * FROM payroll_deductions ORDER BY id ASC')->fetchAll();

$auditLogs = $pdo->query(
    'SELECT a.*, u.email AS actor_email
     FROM audit_logs a
     LEFT JOIN users u ON u.id = a.user_id
     ORDER BY a.created_at DESC, a.id DESC
     LIMIT 30'
)->fetchAll();

$commonTimezones = [
    'Asia/Kolkata', 'UTC', 'America/New_York', 'America/Chicago', 'America/Los_Angeles',
    'Europe/London', 'Europe/Berlin', 'Asia/Dubai', 'Asia/Singapore', 'Australia/Sydney'
];
if (!in_array($companySettings['timezone'], $commonTimezones, true)) {
    $commonTimezones[] = $companySettings['timezone'];
}

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4 mb-4">
  <!-- Company Settings -->
  <div class="col-lg-6">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-building-gear me-2"></i>Company &amp; Timezone Settings</h5>
      </div>
      <div class="luxe-card-body">
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save_company">
          <div class="mb-3">
            <label class="form-label">Company Name *</label>
            <input type="text" class="form-control" name="company_name" value="<?= e($companySettings['company_name']) ?>" required>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label">HR Email</label>
              <input type="email" class="form-control" name="company_email" value="<?= e($companySettings['company_email']) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label">Phone</label>
              <input type="text" class="form-control" name="company_phone" value="<?= e($companySettings['company_phone']) ?>">
            </div>
          </div>
          <div class="mb-3">
            <label class="form-label">Address</label>
            <textarea class="form-control" name="company_address" rows="2"><?= e($companySettings['company_address']) ?></textarea>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label">Company Timezone *</label>
              <select class="form-select" name="timezone">
                <?php foreach ($commonTimezones as $tz): ?>
                  <option value="<?= e($tz) ?>" <?= $companySettings['timezone'] === $tz ? 'selected' : '' ?>><?= e($tz) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label">Currency Symbol</label>
              <input type="text" class="form-control" name="currency_symbol" value="<?= e($companySettings['currency_symbol']) ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Currency Code</label>
              <input type="text" class="form-control" name="currency_code" value="<?= e($companySettings['currency_code']) ?>">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-6">
              <label class="form-label">Standard Hours / Day</label>
              <input type="number" step="0.5" class="form-control" name="work_hours_per_day" value="<?= e($companySettings['work_hours_per_day']) ?>">
            </div>
            <div class="col-6">
              <label class="form-label">Half-Day Threshold (hrs)</label>
              <input type="number" step="0.5" class="form-control" name="half_day_hours" value="<?= e($companySettings['half_day_hours']) ?>">
            </div>
          </div>
          <button type="submit" class="btn btn-luxe-primary">Save Company Settings</button>
        </form>
      </div>
    </div>
  </div>

  <!-- Secure SMTP Settings -->
  <div class="col-lg-6" id="smtp-settings">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-envelope-lock me-2"></i>PHPMailer SMTP Configuration</h5>
        <span class="badge-luxe <?= $hasSmtpPassword ? 'badge-luxe-success' : 'badge-luxe-gold' ?>">
          <?= $hasSmtpPassword ? 'Password Configured' : 'Password Not Set' ?>
        </span>
      </div>
      <div class="luxe-card-body">
        <form method="post">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save_smtp">
          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label">SMTP Host *</label>
              <input type="text" class="form-control" name="smtp_host" value="<?= e($smtpCfg['host']) ?>" required>
            </div>
            <div class="col-md-3">
              <label class="form-label">Port *</label>
              <input type="number" class="form-control" name="smtp_port" value="<?= (int)$smtpCfg['port'] ?>" required>
            </div>
            <div class="col-md-3">
              <label class="form-label">Security</label>
              <select class="form-select" name="smtp_encryption">
                <option value="tls" <?= $smtpCfg['encryption'] === 'tls' ? 'selected' : '' ?>>TLS</option>
                <option value="ssl" <?= $smtpCfg['encryption'] === 'ssl' ? 'selected' : '' ?>>SSL</option>
                <option value="none" <?= $smtpCfg['encryption'] === 'none' ? 'selected' : '' ?>>None</option>
              </select>
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label">SMTP Username</label>
              <input type="text" class="form-control" name="smtp_username" value="<?= e($smtpCfg['username']) ?>" placeholder="hr@yourdomain.com">
            </div>
            <div class="col-md-6">
              <label class="form-label">SMTP Password (Write-Only)</label>
              <input type="password" class="form-control" name="smtp_password" value="" autocomplete="new-password" placeholder="<?= $hasSmtpPassword ? '•••••••• (saved securely)' : 'Enter app password' ?>">
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-md-6">
              <label class="form-label">From Email</label>
              <input type="email" class="form-control" name="smtp_from_email" value="<?= e($smtpCfg['from_email']) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label">From Name</label>
              <input type="text" class="form-control" name="smtp_from_name" value="<?= e($smtpCfg['from_name']) ?>">
            </div>
          </div>
          <div class="small mb-3" style="color: var(--text-secondary);">
            Active source: <strong><?= e($smtpCfg['source'] ?? 'database') ?></strong>. Credentials load from <code>.env</code> / environment variables (<code>HRMS_SMTP_*</code>) or <code>config/mail.local.php</code> and are never exposed in HTML or JS.
          </div>
          <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-luxe-gold">Save SMTP Configuration</button>
          </div>
        </form>
        <form method="post" class="mt-2">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="test_smtp_connection">
          <button type="submit" class="btn btn-luxe-outline btn-sm">
            <i class="bi bi-plug-fill me-1"></i> Test Email Configuration
          </button>
        </form>
      </div>
    </div>
  </div>
</div>

<!-- Administrator-Configurable GST Settings -->
<div class="luxe-card mb-4" id="gst-settings">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-percent me-2"></i>Configurable GST Policy Settings (Separate from Employee Salary)</h5>
    <span class="badge-luxe <?= !empty($companySettings['gst_enabled']) && (float)($companySettings['gst_rate'] ?? 0) > 0 ? 'badge-luxe-gold' : 'badge-luxe-sage' ?>">
      <?= !empty($companySettings['gst_enabled']) ? 'Enabled (' . number_format((float)($companySettings['gst_rate'] ?? 0), 2) . '%)' : 'Default 0% (Disabled)' ?>
    </span>
  </div>
  <div class="luxe-card-body">
    <div class="alert alert-luxe small mb-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
      <i class="bi bi-shield-check me-1"></i>
      <strong>Compliance Guarantee:</strong> GST defaults to <strong>0%</strong>, never varies by employee gender, and is <strong>never deducted from employee net payable salary</strong>. Configure GST only when an explicit, legally taxable item exists.
    </div>
    <form method="post" class="row g-3">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_gst_settings">
      <div class="col-md-3">
        <label class="form-label">GST Status</label>
        <select class="form-select" name="gst_enabled">
          <option value="0" <?= empty($companySettings['gst_enabled']) ? 'selected' : '' ?>>Disabled (0% Default)</option>
          <option value="1" <?= !empty($companySettings['gst_enabled']) ? 'selected' : '' ?>>Enabled for Configured Item</option>
        </select>
      </div>
      <div class="col-md-5">
        <label class="form-label">Applicable Taxable Item</label>
        <input type="text" class="form-control" name="gst_taxable_item" value="<?= e($companySettings['gst_taxable_item'] ?? '') ?>" placeholder="e.g. Taxable Benefit / Service Fee (leave blank if none)">
      </div>
      <div class="col-md-2">
        <label class="form-label">GST Rate (%)</label>
        <input type="number" step="0.01" min="0" max="50" class="form-control" name="gst_rate" value="<?= number_format((float)($companySettings['gst_rate'] ?? 0), 2, '.', '') ?>">
      </div>
      <div class="col-md-2">
        <label class="form-label">Taxable Base</label>
        <select class="form-select" name="gst_taxable_base">
          <?php $curBase = (string)($companySettings['gst_taxable_base'] ?? 'none'); ?>
          <option value="none" <?= $curBase === 'none' ? 'selected' : '' ?>>None (0.00)</option>
          <option value="custom_fixed" <?= $curBase === 'custom_fixed' ? 'selected' : '' ?>>Custom Fixed Base</option>
          <option value="allowances" <?= $curBase === 'allowances' ? 'selected' : '' ?>>Allowances Component</option>
          <option value="bonus" <?= $curBase === 'bonus' ? 'selected' : '' ?>>Bonus Component</option>
          <option value="overtime" <?= $curBase === 'overtime' ? 'selected' : '' ?>>Overtime Component</option>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label">Custom Taxable Base Amount (if Fixed Base)</label>
        <input type="number" step="0.01" min="0" class="form-control" name="gst_custom_base_amount" value="<?= number_format((float)($companySettings['gst_custom_base_amount'] ?? 0), 2, '.', '') ?>">
      </div>
      <div class="col-md-8">
        <label class="form-label">GST Policy Note / Audit Description</label>
        <input type="text" class="form-control" name="gst_policy_note" value="<?= e($companySettings['gst_policy_note'] ?? '') ?>" maxlength="255">
      </div>
      <div class="col-12">
        <button type="submit" class="btn btn-luxe-primary">Save GST Settings</button>
      </div>
    </form>
  </div>
</div>

<!-- Gender-Neutral Indian Tax Slabs -->
<div class="luxe-card mb-4" id="tax-rules">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-bank2 me-2"></i>Configurable Indian Income Tax Slabs (Gender-Neutral, No GST)</h5>
    <span class="badge-luxe badge-luxe-sage">Policy: <?= e($taxRules[0]['policy_version'] ?? 'IND-FY2026-V1') ?></span>
  </div>
  <div class="luxe-card-body">
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_tax_rules">
      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <label class="form-label">Annual Standard Deduction</label>
          <input type="number" step="0.01" class="form-control" name="standard_deduction_annual" value="<?= number_format((float)($taxRules[0]['standard_deduction_annual'] ?? 75000), 2, '.', '') ?>">
        </div>
        <div class="col-md-4">
          <label class="form-label">Health &amp; Education Cess (%)</label>
          <input type="number" step="0.01" class="form-control" name="surcharge_cess_pct" value="<?= number_format((float)($taxRules[0]['surcharge_cess_pct'] ?? 4), 2, '.', '') ?>">
        </div>
      </div>
      <div class="table-responsive mb-3">
        <table class="table table-luxe">
          <thead><tr><th>Active</th><th>Slab Name</th><th>Min Annual Income</th><th>Max Annual Income (blank = unlimited)</th><th>Tax Rate (%)</th></tr></thead>
          <tbody>
            <?php foreach ($taxRules as $tr): ?>
              <tr>
                <td><input class="form-check-input" type="checkbox" name="slab_active[<?= (int)$tr['id'] ?>]" value="1" <?= (int)$tr['is_active'] === 1 ? 'checked' : '' ?>></td>
                <td class="fw-semibold"><?= e($tr['rule_name']) ?></td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="slabs[<?= (int)$tr['id'] ?>][min]" value="<?= number_format((float)$tr['min_annual_income'], 2, '.', '') ?>"></td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="slabs[<?= (int)$tr['id'] ?>][max]" value="<?= $tr['max_annual_income'] !== null ? number_format((float)$tr['max_annual_income'], 2, '.', '') : '' ?>" placeholder="No limit"></td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="slabs[<?= (int)$tr['id'] ?>][rate]" value="<?= number_format((float)$tr['tax_rate_pct'], 2, '.', '') ?>"></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <button type="submit" class="btn btn-luxe-primary">Update Income Tax Slabs</button>
    </form>
  </div>
</div>

<!-- Configurable Statutory & Employee-Approved Deductions -->
<div class="luxe-card mb-4" id="deduction-rules">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-receipt-cutoff me-2"></i>Configurable Statutory &amp; Employee-Approved Deductions</h5>
  </div>
  <div class="luxe-card-body">
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_deductions">
      <div class="table-responsive mb-3">
        <table class="table table-luxe">
          <thead><tr><th>Active</th><th>Deduction</th><th>Method</th><th>Rate (%) or Amount</th><th>Monthly Gross Threshold</th><th>Max Monthly Cap</th></tr></thead>
          <tbody>
            <?php foreach ($deductionRules as $dr): ?>
              <tr>
                <td><input class="form-check-input" type="checkbox" name="ded_active[<?= (int)$dr['id'] ?>]" value="1" <?= (int)$dr['is_active'] === 1 ? 'checked' : '' ?>></td>
                <td>
                  <div class="fw-semibold"><?= e($dr['deduction_name']) ?></div>
                  <div class="small" style="color: var(--text-secondary);"><?= e($dr['description']) ?></div>
                </td>
                <td>
                  <select class="form-select form-select-sm" name="deductions[<?= (int)$dr['id'] ?>][method]">
                    <option value="percentage_basic" <?= $dr['calculation_method'] === 'percentage_basic' ? 'selected' : '' ?>>% of Basic</option>
                    <option value="percentage_gross" <?= $dr['calculation_method'] === 'percentage_gross' ? 'selected' : '' ?>>% of Gross</option>
                    <option value="fixed" <?= $dr['calculation_method'] === 'fixed' ? 'selected' : '' ?>>Fixed Amount</option>
                  </select>
                </td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="deductions[<?= (int)$dr['id'] ?>][rate_or_amount]" value="<?= number_format((float)$dr['rate_or_amount'], 2, '.', '') ?>"></td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="deductions[<?= (int)$dr['id'] ?>][threshold]" value="<?= number_format((float)$dr['monthly_threshold'], 2, '.', '') ?>"></td>
                <td><input type="number" step="0.01" class="form-control form-control-sm" name="deductions[<?= (int)$dr['id'] ?>][cap]" value="<?= $dr['max_cap'] !== null ? number_format((float)$dr['max_cap'], 2, '.', '') : '' ?>" placeholder="No cap"></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <button type="submit" class="btn btn-luxe-gold">Save Deduction Rules</button>
    </form>
  </div>
</div>

<!-- General Payroll Allowance & Attendance Rules -->
<div class="luxe-card mb-4" id="payroll-policies">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-sliders2 me-2"></i>Allowances, Overtime &amp; Attendance Deduction Policies</h5>
  </div>
  <div class="luxe-card-body">
    <form method="post">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="save_payroll_policies">
      <div class="row g-3">
        <?php foreach ($payrollPolicies as $pol): ?>
          <div class="col-md-6">
            <div class="p-3 rounded-3 h-100" style="background: var(--warm-white); border: 1px solid var(--border-color);">
              <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                <label class="form-label mb-0"><?= e($pol['setting_label']) ?></label>
                <?php if ($pol['setting_type'] !== 'boolean'): ?>
                  <div class="form-check form-switch mb-0">
                    <input class="form-check-input" type="checkbox" name="active[<?= e($pol['setting_key']) ?>]" value="1" <?= (int)$pol['is_active'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label small">Active</label>
                  </div>
                <?php endif; ?>
              </div>
              <div class="small mb-2" style="color: var(--text-secondary);"><?= e($pol['description']) ?></div>
              <?php if ($pol['setting_type'] === 'boolean'): ?>
                <select class="form-select form-select-sm" name="settings[<?= e($pol['setting_key']) ?>]">
                  <option value="1" <?= (float)$pol['setting_value'] >= 1 ? 'selected' : '' ?>>Enabled (Yes)</option>
                  <option value="0" <?= (float)$pol['setting_value'] < 1 ? 'selected' : '' ?>>Disabled (No)</option>
                </select>
              <?php else: ?>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm"
                       name="settings[<?= e($pol['setting_key']) ?>]"
                       value="<?= number_format((float)$pol['setting_value'], 2, '.', '') ?>">
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <button type="submit" class="btn btn-luxe-primary mt-3">Update Payroll Policies</button>
    </form>
  </div>
</div>

<!-- Audit Logs -->
<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0"><i class="bi bi-journal-check me-2"></i>Recent System Audit Logs</h5>
    <span class="badge-luxe badge-luxe-sage">Previous &amp; Updated Values</span>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead><tr><th>Timestamp</th><th>Actor</th><th>Action</th><th>Entity</th><th>Details</th><th>Previous &rarr; New</th></tr></thead>
      <tbody>
        <?php foreach ($auditLogs as $log): ?>
          <tr>
            <td class="small"><?= e(formatDateTime($log['created_at'])) ?></td>
            <td class="small fw-semibold"><?= e($log['actor_email'] ?: 'System') ?></td>
            <td><span class="badge-luxe badge-luxe-gold"><?= e($log['action']) ?></span></td>
            <td class="small"><?= e($log['entity_type']) ?> <?= $log['entity_id'] ? '#' . (int)$log['entity_id'] : '' ?></td>
            <td class="small"><?= e($log['details']) ?></td>
            <td class="small">
              <?php if (!empty($log['previous_value']) || !empty($log['new_value'])): ?>
                <?php if (!empty($log['previous_value'])): ?><div><strong>Prev:</strong> <code><?= e($log['previous_value']) ?></code></div><?php endif; ?>
                <?php if (!empty($log['new_value'])): ?><div><strong>New:</strong> <code><?= e($log['new_value']) ?></code></div><?php endif; ?>
              <?php else: ?>
                —
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
