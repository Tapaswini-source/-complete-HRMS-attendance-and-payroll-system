<?php
/**
 * Employee Payslip PDF Download (Ownership Enforced)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/PdfGenerator.php';

requireRole(['employee', 'manager', 'hr', 'admin']);

$user = currentUser();
$empId = (int)($user['employee_id'] ?? 0);
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT ps.*, p.status AS payroll_status, p.payment_reference, u.email AS registered_email
     FROM payslips ps
     JOIN payroll p ON p.id = ps.payroll_id
     JOIN employees e ON e.id = ps.employee_id
     JOIN users u ON u.id = e.user_id
     WHERE ps.id = ? AND ps.employee_id = ? LIMIT 1'
);
$stmt->execute([$id, $empId]);
$payslip = $stmt->fetch();

if (!$payslip) {
    http_response_code(403);
    exit('403 Forbidden: You do not have permission to access this payslip.');
}

streamPayslipPdf($payslip, $companySettings);
