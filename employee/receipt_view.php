<?php
/**
 * Employee / Manager / HR Payment Receipt View (Strictly Ownership Enforced)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/PdfGenerator.php';

requireRole(['employee', 'manager', 'hr', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare('SELECT * FROM payment_receipts WHERE id = ? AND employee_id = ? LIMIT 1');
$stmt->execute([$id, $empId]);
$receipt = $stmt->fetch();

if (!$receipt) {
    http_response_code(403);
    exit('403 Forbidden: You do not have permission to access this payment receipt.');
}

$pageTitle = 'Payment Receipt ' . $receipt['receipt_number'];
$pageSubtitle = monthName((int)$receipt['payroll_month']) . ' ' . (int)$receipt['payroll_year'];

include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 no-print">
  <a href="<?= e(url('employee/payments.php')) ?>" class="btn btn-luxe-outline btn-sm">
    <i class="bi bi-arrow-left me-1"></i> Back to My Salary Payments
  </a>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" onclick="window.print()" class="btn btn-luxe-outline btn-sm">
      <i class="bi bi-printer me-1"></i> Print Receipt
    </button>
    <a href="<?= e(url('employee/receipt_pdf.php?id=' . (int)$receipt['id'])) ?>" class="btn btn-luxe-primary btn-sm">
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
