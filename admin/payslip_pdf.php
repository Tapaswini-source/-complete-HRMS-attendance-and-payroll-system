<?php
/**
 * Admin Payslip PDF Download Endpoint
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/PdfGenerator.php';

requireRole(['admin', 'hr']);
requirePermission('can_view_payroll');

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare(
    'SELECT ps.*, p.status AS payroll_status, p.payment_reference, u.email AS registered_email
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

streamPayslipPdf($payslip, $companySettings);
