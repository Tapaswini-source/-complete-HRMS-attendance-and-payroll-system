<?php
/**
 * Employee / Manager / HR Payment Receipt PDF Download (Strictly Ownership Enforced)
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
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
    exit('403 Forbidden: You do not have permission to download this payment receipt.');
}

streamPaymentReceiptPdf($receipt, $companySettings);
