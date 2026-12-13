<?php
/**
 * Admin Payslip Print, Preview & Email View
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/Mailer.php';

requireRole(['admin', 'hr']);
requirePermission('can_view_payroll');

$id = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_payslip_email') {
    requireCsrfPost();
    http_response_code(403);
    exit('403 Forbidden: Sending payslips directly from the payslip view has been disabled.');
}

$stmt = $pdo->prepare(
    'SELECT ps.*, p.status AS payroll_status, p.payment_reference, COALESCE(ps.employee_email_snapshot, u.email) AS emp_email
     FROM payslips ps
     JOIN payroll p ON p.id = ps.payroll_id
     JOIN employees e ON e.id = ps.employee_id
     JOIN users u ON u.id = e.user_id
     WHERE ps.id = ? LIMIT 1'
);
$stmt->execute([$id]);
$payslip = $stmt->fetch();

if (!$payslip) {
    setFlash('danger', 'Payslip not found.');
    redirect('admin/payslips.php');
}

$hra     = (float)($payslip['hra_allowance'] ?? 0);
$travel  = (float)($payslip['travel_allowance'] ?? 0);
$medical = (float)($payslip['medical_allowance'] ?? 0);
$otherAl = (float)($payslip['other_allowances'] ?? 0);
if ($hra == 0.0 && $travel == 0.0 && $medical == 0.0 && $otherAl == 0.0 && (float)$payslip['allowances'] > 0.0) {
    $otherAl = (float)$payslip['allowances'];
}

$pageTitle = 'Payslip ' . $payslip['payslip_number'];
$pageSubtitle = monthName((int)$payslip['payroll_month']) . ' ' . (int)$payslip['payroll_year'];

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
  <a href="<?= e(url('admin/payslips.php')) ?>" class="btn btn-luxe-outline btn-sm">
    <i class="bi bi-arrow-left me-1"></i> Back to Payslips
  </a>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" class="btn btn-luxe-secondary btn-sm" onclick="window.print()">
      <i class="bi bi-printer me-1"></i> Print Payslip
    </button>
    <a href="<?= e(url('admin/payslip_pdf.php?id=' . (int)$payslip['id'])) ?>" class="btn btn-luxe-primary btn-sm">
      <i class="bi bi-download me-1"></i> Download PDF
    </a>
  </div>
</div>

<div class="luxe-card overflow-hidden mx-auto" style="max-width: 900px;">
  <div class="p-4 d-flex flex-wrap justify-content-between align-items-center gap-3" style="background: var(--dark-forest); color: var(--warm-white); border-bottom: 4px solid var(--muted-gold);">
    <div class="d-flex align-items-center gap-3">
      <img src="<?= e(url($companySettings['company_logo'] ?? 'assets/images/logo.svg')) ?>" alt="Logo" style="width:56px;height:56px;border-radius:12px;border:1.5px solid var(--muted-gold);">
      <div>
        <h3 class="mb-0 text-white"><?= e($companySettings['company_name']) ?></h3>
        <div class="small" style="color: var(--champagne);"><?= e($companySettings['company_address']) ?></div>
        <div class="small" style="color: var(--sage-green);"><?= e($companySettings['company_email']) ?></div>
      </div>
    </div>
    <div class="px-3 py-2 rounded-3 text-end" style="background: var(--forest-green); border: 1px solid var(--muted-gold);">
      <div style="font-size: 0.7rem; letter-spacing: 0.08em; text-transform: uppercase; color: var(--champagne);">Official Payslip</div>
      <div class="fs-5 fw-bold text-white"><?= e($payslip['payslip_number']) ?></div>
    </div>
  </div>

  <div class="p-4">
    <div class="row g-3 p-3 rounded-3 mb-4" style="background: var(--warm-white); border: 1px solid var(--border-color);">
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Employee Name</div><div class="fw-bold"><?= e($payslip['employee_name_snapshot']) ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Employee ID</div><div class="fw-bold"><?= e($payslip['employee_code_snapshot']) ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Email Address</div><div class="fw-semibold"><?= e($payslip['emp_email']) ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Department</div><div class="fw-semibold"><?= e($payslip['department_snapshot'] ?: 'Unassigned') ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Designation</div><div class="fw-semibold"><?= e($payslip['designation_snapshot'] ?: 'Staff') ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payroll Month</div><div class="fw-semibold"><?= e(monthName((int)$payslip['payroll_month']) . ' ' . (int)$payslip['payroll_year']) ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payment Date</div><div class="fw-semibold"><?= e(formatDate($payslip['payment_date'])) ?></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payment Status</div><div><span class="badge-luxe <?= e(statusBadgeClass($payslip['payment_status_snapshot'] ?: $payslip['payroll_status'])) ?>"><?= e($payslip['payment_status_snapshot'] ?: $payslip['payroll_status']) ?></span></div></div>
      <div class="col-md-4"><div class="small text-uppercase" style="color: var(--text-secondary);">Payment Ref</div><div class="fw-semibold"><?= e($payslip['payment_reference_snapshot'] ?: ($payslip['payment_reference'] ?: '—')) ?></div></div>
    </div>

    <div class="row g-4 mb-4">
      <div class="col-md-6">
        <table class="table table-luxe border" style="border-color: var(--border-color) !important;">
          <thead><tr><th>Earnings</th><th class="text-end">Amount</th></tr></thead>
          <tbody>
            <tr><td>Basic Salary</td><td class="text-end"><?= e(formatMoney($payslip['basic_salary'])) ?></td></tr>
            <tr><td>House Rent Allowance (HRA)</td><td class="text-end"><?= e(formatMoney($hra)) ?></td></tr>
            <tr><td>Travel Allowance</td><td class="text-end"><?= e(formatMoney($travel)) ?></td></tr>
            <tr><td>Medical Allowance</td><td class="text-end"><?= e(formatMoney($medical)) ?></td></tr>
            <tr><td>Other Allowances</td><td class="text-end"><?= e(formatMoney($otherAl)) ?></td></tr>
            <tr><td>Bonus</td><td class="text-end"><?= e(formatMoney($payslip['bonus'])) ?></td></tr>
            <tr><td>Overtime Payment</td><td class="text-end"><?= e(formatMoney($payslip['overtime_pay'] ?? 0)) ?></td></tr>
            <tr style="background: var(--warm-white);" class="fw-bold">
              <td>Gross Salary</td><td class="text-end"><?= e(formatMoney($payslip['gross_salary'])) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="col-md-6">
        <table class="table table-luxe border" style="border-color: var(--border-color) !important;">
          <thead><tr><th>Deductions</th><th class="text-end">Amount</th></tr></thead>
          <tbody>
            <tr><td>Income Tax (TDS)</td><td class="text-end"><?= e(formatMoney($payslip['tax_deduction'])) ?></td></tr>
            <tr><td>Provident Fund (PF)</td><td class="text-end"><?= e(formatMoney($payslip['provident_fund'] ?? 0)) ?></td></tr>
            <tr><td>Professional Tax (PT)</td><td class="text-end"><?= e(formatMoney($payslip['professional_tax'] ?? 0)) ?></td></tr>
            <tr><td>Employee-Approved Deductions</td><td class="text-end"><?= e(formatMoney($payslip['employee_approved_deductions'] ?? 0)) ?></td></tr>
            <tr><td>Unpaid Leave / Absence</td><td class="text-end"><?= e(formatMoney($payslip['unpaid_leave_deduction'])) ?></td></tr>
            <tr><td>Other Configurable Deductions</td><td class="text-end"><?= e(formatMoney($payslip['other_deductions'])) ?></td></tr>
            <tr><td>&nbsp;</td><td>&nbsp;</td></tr>
            <tr style="background: var(--warm-white);" class="fw-bold">
              <td>Total Deductions</td><td class="text-end"><?= e(formatMoney($payslip['total_deductions'])) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ((float)($payslip['gst_amount'] ?? 0) > 0): ?>
      <div class="p-3 rounded-3 mb-4" style="background: var(--warm-white); border: 1px solid var(--muted-gold);">
        <div class="small fw-bold text-uppercase mb-1" style="color: var(--text-primary);">Separate GST Information (Not Deducted From Net Salary)</div>
        <div class="row g-2 small">
          <div class="col-md-4"><strong>Applicable Taxable Item:</strong> <?= e($payslip['gst_taxable_item'] ?: 'Taxable Item') ?></div>
          <div class="col-md-3"><strong>Taxable Amount:</strong> <?= e(formatMoney($payslip['gst_taxable_amount'] ?? 0)) ?></div>
          <div class="col-md-2"><strong>GST Rate:</strong> <?= number_format((float)($payslip['gst_rate'] ?? 0), 2) ?>%</div>
          <div class="col-md-3"><strong>GST Amount:</strong> <?= e(formatMoney($payslip['gst_amount'])) ?></div>
        </div>
      </div>
    <?php endif; ?>

    <div class="p-4 rounded-3 d-flex flex-wrap justify-content-between align-items-center" style="background: var(--forest-green); color: #fff; border: 1.5px solid var(--muted-gold);">
      <div>
        <div class="small text-uppercase" style="color: var(--champagne); letter-spacing: 0.08em;">Net Payable Salary</div>
        <div class="small">
          Gross (<?= e(formatMoney($payslip['gross_salary'])) ?>) &minus; Total Deductions (<?= e(formatMoney($payslip['total_deductions'])) ?>)
          <?php if (!empty($payslip['tax_policy_version'])): ?>
            &bull; Policy: <?= e($payslip['tax_policy_version']) ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="fs-2 fw-bold"><?= e(formatMoney($payslip['net_salary'])) ?></div>
    </div>

    <div class="mt-3 text-center small" style="color: var(--text-secondary);">
      Generated on <?= e(formatDateTime($payslip['generated_at'])) ?> &bull; Immutable historical payslip snapshot.
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
