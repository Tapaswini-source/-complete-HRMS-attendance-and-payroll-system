<?php
/**
 * Admin & Authorized HR Payment Receipt PDF Download
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/PdfGenerator.php';

requireRole(['admin', 'hr']);
if (!hasHrPermission('can_generate_receipts') && !hasHrPermission('can_prepare_payments') && !hasHrPermission('can_view_payroll')) {
    http_response_code(403);
    exit('Access denied: insufficient HR permissions to download payment receipts.');
}

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM payment_receipts WHERE id = ? LIMIT 1');
$stmt->execute([$id]);
$receipt = $stmt->fetch();

if (!$receipt) {
    setFlash('danger', 'Payment receipt not found.');
    redirect('admin/salary_payments.php');
}

streamPaymentReceiptPdf($receipt, $companySettings);
