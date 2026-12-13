<?php
/**
 * Admin & Authorized HR Salary Payment Receipt View & Print
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/PdfGenerator.php';

requireRole(['admin', 'hr']);
if (!hasHrPermission('can_generate_receipts') && !hasHrPermission('can_prepare_payments') && !hasHrPermission('can_view_payroll')) {
    http_response_code(403);
    exit('Access denied: insufficient HR permissions to view payment receipts.');
}

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM payment_receipts WHERE id = ? LIMIT 1');
$stmt->execute([$id]);
$receipt = $stmt->fetch();

if (!$receipt) {
    setFlash('danger', 'Payment receipt not found.');
    redirect('admin/salary_payments.php');
}

$pageTitle = 'Receipt ' . $receipt['receipt_number'];
$pageSubtitle = monthName((int)$receipt['payroll_month']) . ' ' . (int)$receipt['payroll_year'] . ' — ' . $receipt['employee_name_snapshot'];

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
  <a href="<?= e(url('admin/salary_payments.php')) ?>" class="btn btn-luxe-outline btn-sm">
    <i class="bi bi-arrow-left me-1"></i> Back to Salary Payments
  </a>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" onclick="window.print()" class="btn btn-luxe-outline btn-sm">
      <i class="bi bi-printer me-1"></i> Print Receipt
    </button>
    <a href="<?= e(url('admin/receipt_pdf.php?id=' . (int)$receipt['id'])) ?>" class="btn btn-luxe-primary btn-sm">
      <i class="bi bi-file-earmark-pdf me-1"></i> Download Payment Receipt PDF
    </a>
  </div>
</div>

<div class="luxe-card overflow-hidden">
  <div class="card-body p-0">
    <?= renderPaymentReceiptHtml($receipt, $companySettings) ?>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
