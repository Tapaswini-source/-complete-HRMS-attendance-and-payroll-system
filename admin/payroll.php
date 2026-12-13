<?php
/**
 * Admin Advanced Payroll Management
 * Granular Indian Earnings & Gender-Neutral Tax/Deductions, Draft/Finalize Workflow,
 * Payment Reference Tracking, Immutable Payslip Snapshots & Email Delivery.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/Mailer.php';

requireRole(['admin', 'hr']);
requirePermission('can_view_payroll');

$pageTitle = 'Payroll Management';
$pageSubtitle = 'Granular salary calculation, policy-versioned tax rules, finalization, and payslip delivery';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrfPost();
    $action = (string)($_POST['action'] ?? '');
    if ((currentUser()['role'] ?? '') === 'hr' && in_array($action, ['generate_payroll', 'update_draft_payroll', 'mark_paid'], true)) {
        setFlash('danger', 'Payroll calculation and finalization is restricted to Administrators. HR can view payroll and prepare authorized salary payments in Salary Payment Management.');
        redirect('admin/payroll.php');
    }

    if ($action === 'generate_payroll' || $action === 'update_draft_payroll') {
        $payrollId   = (int)($_POST['payroll_id'] ?? 0);
        $empId       = (int)($_POST['employee_id'] ?? 0);
        $month       = max(1, min(12, (int)($_POST['payroll_month'] ?? date('n'))));
        $year        = max(2020, min(2040, (int)($_POST['payroll_year'] ?? date('Y'))));

        $basicSalary = max(0.0, round((float)($_POST['basic_salary'] ?? 0), 2));
        $hraAllow    = max(0.0, round((float)($_POST['hra_allowance'] ?? 0), 2));
        $travelAllow = max(0.0, round((float)($_POST['travel_allowance'] ?? 0), 2));
        $medAllow    = max(0.0, round((float)($_POST['medical_allowance'] ?? 0), 2));
        $otherAllow  = max(0.0, round((float)($_POST['other_allowances'] ?? 0), 2));
        $allowances  = round($hraAllow + $travelAllow + $medAllow + $otherAllow, 2);
        $bonus       = max(0.0, round((float)($_POST['bonus'] ?? 0), 2));
        $otHours     = max(0.0, round((float)($_POST['overtime_hours'] ?? 0), 2));
        $otPay       = max(0.0, round((float)($_POST['overtime_pay'] ?? 0), 2));

        $taxDed      = max(0.0, round((float)($_POST['tax_deduction'] ?? 0), 2));
        $pfDed       = max(0.0, round((float)($_POST['provident_fund'] ?? 0), 2));
        $ptDed       = max(0.0, round((float)($_POST['professional_tax'] ?? 0), 2));
        $empAppDed   = max(0.0, round((float)($_POST['employee_approved_deductions'] ?? 0), 2));
        $unpaidDed   = max(0.0, round((float)($_POST['unpaid_leave_deduction'] ?? 0), 2));
        $otherDed    = max(0.0, round((float)($_POST['other_deductions'] ?? 0), 2));

        $paymentDate = trim((string)($_POST['payment_date'] ?? '')) ?: date('Y-m-d');
        $paymentRef  = trim((string)($_POST['payment_reference'] ?? '')) ?: null;
        $status      = in_array($_POST['status'] ?? '', ['Draft', 'Finalized', 'Paid'], true) ? (string)$_POST['status'] : 'Finalized';

        if ($empId <= 0) {
            setFlash('danger', 'Please select a valid employee.');
            redirect('admin/payroll.php');
        }

        $preview = previewEmployeePayroll($pdo, $empId, $month, $year, $otHours, $bonus);
        $emp = $preview['employee'];

        $grossSalary = round($basicSalary + $allowances + $bonus + $otPay, 2);
        $totalDeductions = round($taxDed + $pfDed + $ptDed + $empAppDed + $unpaidDed + $otherDed, 2);
        $netSalary = round($grossSalary - $totalDeductions, 2);

        // Configurable GST (NEVER automatically deducted from employee salary)
        $gstPolicyEnabled = !empty($companySettings['gst_enabled']);
        $gstTaxableItem   = $gstPolicyEnabled ? trim((string)($_POST['gst_taxable_item'] ?? ($preview['gst_taxable_item'] ?? ''))) : '';
        $gstTaxableAmount = $gstPolicyEnabled ? max(0.0, round((float)($_POST['gst_taxable_amount'] ?? ($preview['gst_taxable_amount'] ?? 0)), 2)) : 0.0;
        $gstRate          = $gstPolicyEnabled ? max(0.0, min(50.0, round((float)($_POST['gst_rate'] ?? ($preview['gst_rate'] ?? 0)), 2))) : 0.0;
        if (!$gstPolicyEnabled || $gstTaxableItem === '' || $gstTaxableAmount <= 0.0 || $gstRate <= 0.0) {
            $gstEnabledSnap = 0;
            $gstTaxableItem = null;
            $gstTaxableAmount = 0.00;
            $gstRate = 0.00;
            $gstAmount = 0.00;
        } else {
            $gstEnabledSnap = 1;
            $gstAmount = round($gstTaxableAmount * ($gstRate / 100.0), 2);
        }
        $gstPolicyNote = (string)($companySettings['gst_policy_note'] ?? 'Default 0% - GST is never deducted from employee net salary.');

        if ($netSalary < 0) {
            setFlash('danger', 'Total deductions cannot exceed gross salary.');
            redirect('admin/payroll.php?employee_id=' . $empId . '&month=' . $month . '&year=' . $year);
        }

        $snapshotMeta = json_encode([
            'tax_policy_version' => $preview['tax_policy_version'],
            'tax_calc_info' => $preview['tax_calc_info'],
            'policy' => $preview['policy'],
            'gst' => [
                'enabled' => $gstEnabledSnap === 1,
                'taxable_item' => $gstTaxableItem,
                'taxable_amount' => $gstTaxableAmount,
                'rate' => $gstRate,
                'amount' => $gstAmount,
                'note' => $gstPolicyNote,
            ],
            'attendance' => [
                'present_days' => $preview['present_days'],
                'absent_days'  => $preview['absent_days'],
                'half_days'    => $preview['half_days'],
                'late_days'    => $preview['late_days'],
                'unpaid_leave_days'   => $preview['unpaid_leave_days'],
                'approved_leave_days' => $preview['approved_leave_days'],
            ],
            'employee_snapshot' => [
                'name'        => $emp['full_name'],
                'code'        => $emp['employee_code'],
                'email'       => $emp['email'],
                'department'  => $emp['department_name'] ?? 'Unassigned',
                'designation' => $emp['designation'] ?? 'Staff',
            ],
        ]);

        $pdo->beginTransaction();
        try {
            if ($action === 'update_draft_payroll') {
                $dChk = $pdo->prepare('SELECT * FROM payroll WHERE id = ? FOR UPDATE');
                $dChk->execute([$payrollId]);
                $existing = $dChk->fetch();
                if (!$existing || $existing['status'] !== 'Draft') {
                    throw new RuntimeException('Only Draft payroll records can be edited.');
                }

                $upd = $pdo->prepare(
                    'UPDATE payroll SET
                        basic_salary = ?, hra_allowance = ?, travel_allowance = ?, medical_allowance = ?, other_allowances = ?, allowances = ?,
                        bonus = ?, overtime_hours = ?, overtime_pay = ?,
                        tax_deduction = ?, provident_fund = ?, professional_tax = ?, employee_approved_deductions = ?,
                        other_deductions = ?, unpaid_leave_deduction = ?,
                        gross_salary = ?, total_deductions = ?, net_salary = ?,
                        gst_enabled_snapshot = ?, gst_taxable_item = ?, gst_taxable_amount = ?, gst_rate = ?, gst_amount = ?, gst_policy_note = ?,
                        policy_snapshot_json = ?, tax_policy_version = ?, status = ?, payment_date = ?, payment_reference = ?,
                        finalized_at = ?, finalized_by = ?
                     WHERE id = ?'
                );
                $isFinal = in_array($status, ['Finalized', 'Paid'], true);
                $upd->execute([
                    $basicSalary, $hraAllow, $travelAllow, $medAllow, $otherAllow, $allowances,
                    $bonus, $otHours, $otPay,
                    $taxDed, $pfDed, $ptDed, $empAppDed,
                    $otherDed, $unpaidDed,
                    $grossSalary, $totalDeductions, $netSalary,
                    $gstEnabledSnap, $gstTaxableItem, $gstTaxableAmount, $gstRate, $gstAmount, $gstPolicyNote,
                    $snapshotMeta, $preview['tax_policy_version'], $status, $paymentDate, $paymentRef,
                    $isFinal ? date('Y-m-d H:i:s') : null,
                    $isFinal ? (int)$_SESSION['user_id'] : null,
                    $payrollId
                ]);
            } else {
                $dupStmt = $pdo->prepare('SELECT id FROM payroll WHERE employee_id = ? AND payroll_month = ? AND payroll_year = ? LIMIT 1');
                $dupStmt->execute([$empId, $month, $year]);
                if ($dupStmt->fetch()) {
                    throw new RuntimeException('Payroll has already been generated for this employee for ' . monthName($month) . ' ' . $year . '.');
                }

                $isFinal = in_array($status, ['Finalized', 'Paid'], true);
                $ins = $pdo->prepare(
                    'INSERT INTO payroll (
                        employee_id, payroll_month, payroll_year,
                        basic_salary, hra_allowance, travel_allowance, medical_allowance, other_allowances, allowances,
                        bonus, overtime_hours, overtime_pay,
                        tax_deduction, provident_fund, professional_tax, employee_approved_deductions,
                        other_deductions, unpaid_leave_days, unpaid_leave_deduction,
                        absent_days, half_days, present_days, approved_leave_days,
                        gross_salary, total_deductions, net_salary,
                        gst_enabled_snapshot, gst_taxable_item, gst_taxable_amount, gst_rate, gst_amount, gst_policy_note,
                        policy_snapshot_json, tax_policy_version, status, payment_date, payment_reference,
                        generated_by, finalized_at, finalized_by
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $empId, $month, $year,
                    $basicSalary, $hraAllow, $travelAllow, $medAllow, $otherAllow, $allowances,
                    $bonus, $otHours, $otPay,
                    $taxDed, $pfDed, $ptDed, $empAppDed,
                    $otherDed, $preview['unpaid_leave_days'], $unpaidDed,
                    $preview['absent_days'], $preview['half_days'], $preview['present_days'], $preview['approved_leave_days'],
                    $grossSalary, $totalDeductions, $netSalary,
                    $gstEnabledSnap, $gstTaxableItem, $gstTaxableAmount, $gstRate, $gstAmount, $gstPolicyNote,
                    $snapshotMeta, $preview['tax_policy_version'], $status, $paymentDate, $paymentRef,
                    (int)$_SESSION['user_id'],
                    $isFinal ? date('Y-m-d H:i:s') : null,
                    $isFinal ? (int)$_SESSION['user_id'] : null
                ]);
                $payrollId = (int)$pdo->lastInsertId();
            }

            if (in_array($status, ['Finalized', 'Paid'], true)) {
                $slipNumber = sprintf('PS-%04d%02d-%04d', $year, $month, $empId);
                $slipIns = $pdo->prepare(
                    'INSERT INTO payslips (
                        payroll_id, employee_id, payslip_number,
                        employee_name_snapshot, employee_code_snapshot, department_snapshot, designation_snapshot, employee_email_snapshot,
                        payroll_month, payroll_year,
                        basic_salary, hra_allowance, travel_allowance, medical_allowance, other_allowances, allowances, bonus, overtime_pay,
                        tax_deduction, provident_fund, professional_tax, employee_approved_deductions, other_deductions, unpaid_leave_deduction,
                        gross_salary, total_deductions, net_salary,
                        gst_enabled_snapshot, gst_taxable_item, gst_taxable_amount, gst_rate, gst_amount, gst_policy_note,
                        payment_date, payment_status_snapshot, payment_reference_snapshot, tax_policy_version
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        basic_salary = VALUES(basic_salary), hra_allowance = VALUES(hra_allowance), travel_allowance = VALUES(travel_allowance),
                        medical_allowance = VALUES(medical_allowance), other_allowances = VALUES(other_allowances), allowances = VALUES(allowances),
                        bonus = VALUES(bonus), overtime_pay = VALUES(overtime_pay),
                        tax_deduction = VALUES(tax_deduction), provident_fund = VALUES(provident_fund), professional_tax = VALUES(professional_tax),
                        employee_approved_deductions = VALUES(employee_approved_deductions), other_deductions = VALUES(other_deductions),
                        unpaid_leave_deduction = VALUES(unpaid_leave_deduction), gross_salary = VALUES(gross_salary),
                        total_deductions = VALUES(total_deductions), net_salary = VALUES(net_salary),
                        gst_enabled_snapshot = VALUES(gst_enabled_snapshot), gst_taxable_item = VALUES(gst_taxable_item),
                        gst_taxable_amount = VALUES(gst_taxable_amount), gst_rate = VALUES(gst_rate), gst_amount = VALUES(gst_amount),
                        gst_policy_note = VALUES(gst_policy_note),
                        payment_date = VALUES(payment_date), payment_status_snapshot = VALUES(payment_status_snapshot),
                        payment_reference_snapshot = VALUES(payment_reference_snapshot), tax_policy_version = VALUES(tax_policy_version)'
                );
                $slipIns->execute([
                    $payrollId, $empId, $slipNumber,
                    $emp['full_name'], $emp['employee_code'], $emp['department_name'] ?: 'Unassigned', $emp['designation'] ?: 'Staff', $emp['email'],
                    $month, $year,
                    $basicSalary, $hraAllow, $travelAllow, $medAllow, $otherAllow, $allowances, $bonus, $otPay,
                    $taxDed, $pfDed, $ptDed, $empAppDed, $otherDed, $unpaidDed,
                    $grossSalary, $totalDeductions, $netSalary,
                    $gstEnabledSnap, $gstTaxableItem, $gstTaxableAmount, $gstRate, $gstAmount, $gstPolicyNote,
                    $paymentDate, $status, $paymentRef, $preview['tax_policy_version']
                ]);

                addNotification(
                    $pdo,
                    (int)$emp['user_id'],
                    'Payroll Finalized & Payslip Ready',
                    "Your payroll for " . monthName($month) . " $year is $status (Net: " . formatMoney($netSalary) . "). Payslip $slipNumber is available.",
                    'employee/payslips.php'
                );
                if ($status === 'Paid') {
                    addNotification(
                        $pdo,
                        (int)$emp['user_id'],
                        'Salary Marked as Paid',
                        "Your salary for " . monthName($month) . " $year (" . formatMoney($netSalary) . ") has been marked as Paid" . ($paymentRef ? " (Ref: $paymentRef)" : '') . ".",
                        'employee/payslips.php'
                    );
                }

                logAudit(
                    $pdo,
                    (int)$_SESSION['user_id'],
                    'PAYROLL_FINALIZED',
                    'payroll',
                    $payrollId,
                    "Finalized payroll & immutable payslip $slipNumber for {$emp['full_name']} ({$emp['employee_code']}) Net: " . number_format($netSalary, 2) . " [Policy: {$preview['tax_policy_version']}]"
                );
                setFlash('success', "Payroll finalized and immutable payslip $slipNumber created for {$emp['full_name']}.");
            } else {
                logAudit($pdo, (int)$_SESSION['user_id'], 'PAYROLL_DRAFT_SAVED', 'payroll', $payrollId, "Saved draft payroll for {$emp['full_name']} ($month/$year)");
                setFlash('success', "Payroll draft saved for {$emp['full_name']}. You can review and edit components before finalization.");
            }

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', 'Failed to process payroll: ' . $e->getMessage());
        }
        redirect('admin/payroll.php?employee_id=' . $empId . '&month=' . $month . '&year=' . $year);
    }

    if ($action === 'mark_paid') {
        $payrollId = (int)($_POST['payroll_id'] ?? 0);
        $payDate   = trim((string)($_POST['payment_date'] ?? '')) ?: date('Y-m-d');
        $payRef    = trim((string)($_POST['payment_reference'] ?? ''));

        $pdo->beginTransaction();
        try {
            $pStmt = $pdo->prepare(
                'SELECT p.*, e.user_id AS emp_user_id, e.full_name, e.employee_code
                 FROM payroll p
                 JOIN employees e ON e.id = p.employee_id
                 WHERE p.id = ? FOR UPDATE'
            );
            $pStmt->execute([$payrollId]);
            $pRow = $pStmt->fetch();
            if (!$pRow) {
                throw new RuntimeException('Payroll record not found.');
            }
            if ($pRow['status'] === 'Draft') {
                throw new RuntimeException('Finalize the draft payroll before marking it as Paid.');
            }

            $pdo->prepare("UPDATE payroll SET status = 'Paid', payment_date = ?, payment_reference = ? WHERE id = ?")
                ->execute([$payDate, $payRef ?: null, $payrollId]);
            $pdo->prepare("UPDATE payslips SET payment_date = ?, payment_status_snapshot = 'Paid', payment_reference_snapshot = ? WHERE payroll_id = ?")
                ->execute([$payDate, $payRef ?: null, $payrollId]);

            addNotification(
                $pdo,
                (int)$pRow['emp_user_id'],
                'Salary Payment Processed',
                "Your salary for " . monthName((int)$pRow['payroll_month']) . " {$pRow['payroll_year']} (" . formatMoney($pRow['net_salary']) . ") was marked Paid on $payDate" . ($payRef ? " (Ref: $payRef)" : '') . ".",
                'employee/payslips.php'
            );
            logAudit($pdo, (int)$_SESSION['user_id'], 'PAYROLL_MARKED_PAID', 'payroll', $payrollId, "Marked paid on $payDate (Ref: $payRef)");

            $pdo->commit();
            setFlash('success', "Payroll #{$payrollId} for {$pRow['full_name']} marked as Paid.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            setFlash('danger', $e->getMessage());
        }
        redirect('admin/payroll.php');
    }

    if ($action === 'send_payslip_email') {
        http_response_code(403);
        exit('403 Forbidden: Sending payslips directly from Payroll Management has been disabled.');
    }
}

$employees = $pdo->query("SELECT id, employee_code, full_name, basic_salary FROM employees WHERE employment_status IN ('Active','On Leave') ORDER BY full_name ASC")->fetchAll();
$selectedEmpId = (int)($_GET['employee_id'] ?? ($employees[0]['id'] ?? 0));
$selectedMonth = max(1, min(12, (int)($_GET['month'] ?? date('n'))));
$selectedYear  = max(2020, min(2040, (int)($_GET['year'] ?? date('Y'))));
$otHoursGet    = max(0.0, (float)($_GET['overtime_hours'] ?? 0));

$preview = null;
$existingPayroll = null;
if ($selectedEmpId > 0) {
    try {
        $preview = previewEmployeePayroll($pdo, $selectedEmpId, $selectedMonth, $selectedYear, $otHoursGet);
        $chk = $pdo->prepare('SELECT * FROM payroll WHERE employee_id = ? AND payroll_month = ? AND payroll_year = ? LIMIT 1');
        $chk->execute([$selectedEmpId, $selectedMonth, $selectedYear]);
        $existingPayroll = $chk->fetch() ?: null;
    } catch (Throwable $e) {
        $preview = null;
    }
}

$isDraftEdit = $existingPayroll && $existingPayroll['status'] === 'Draft';
$isFinalLocked = $existingPayroll && $existingPayroll['status'] !== 'Draft';

// Pre-fill values from existing payroll if present (draft or finalized), otherwise from policy preview
$vals = $existingPayroll ? $existingPayroll : ($preview ?: []);

$payrollHistory = $pdo->query(
    "SELECT p.*, e.employee_code, e.full_name, d.name AS department_name,
            ps.id AS payslip_id, ps.payslip_number,
            (SELECT pel.delivery_status FROM payroll_email_logs pel WHERE pel.payslip_id = ps.id ORDER BY pel.sent_at DESC LIMIT 1) AS last_email_status
     FROM payroll p
     JOIN employees e ON e.id = p.employee_id
     LEFT JOIN departments d ON d.id = e.department_id
     LEFT JOIN payslips ps ON ps.payroll_id = p.id
     ORDER BY p.payroll_year DESC, p.payroll_month DESC, p.id DESC
     LIMIT 50"
)->fetchAll();

include __DIR__ . '/../includes/header.php';
?>

<div class="row g-4 mb-4">
  <!-- Selection + Attendance/Leave & Tax Policy Transparency -->
  <div class="col-lg-4">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-calculator me-2"></i>1. Employee &amp; Period</h5>
        <a href="<?= e(url('admin/settings.php#tax-rules')) ?>" class="btn btn-sm btn-luxe-outline">Tax Rules</a>
      </div>
      <div class="luxe-card-body">
        <form method="get" class="row g-3 mb-3">
          <div class="col-12">
            <label class="form-label">Employee</label>
            <select class="form-select" name="employee_id" onchange="this.form.submit()">
              <?php foreach ($employees as $em): ?>
                <option value="<?= (int)$em['id'] ?>" <?= $selectedEmpId === (int)$em['id'] ? 'selected' : '' ?>>
                  <?= e($em['full_name']) ?> (<?= e($em['employee_code']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-7">
            <label class="form-label">Payroll Month</label>
            <select class="form-select" name="month" onchange="this.form.submit()">
              <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?= $m ?>" <?= $selectedMonth === $m ? 'selected' : '' ?>><?= e(monthName($m)) ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div class="col-5">
            <label class="form-label">Year</label>
            <input type="number" class="form-control" name="year" value="<?= $selectedYear ?>" min="2020" max="2040" onchange="this.form.submit()">
          </div>
        </form>

        <?php if ($preview): ?>
          <div class="p-3 rounded-3 mb-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="fw-bold mb-2" style="color: var(--text-primary);">
              Attendance &amp; Leave Basis (<?= e(monthName($selectedMonth) . ' ' . $selectedYear) ?>)
            </div>
            <div class="row g-2 small">
              <div class="col-6">Present Days: <strong><?= e($preview['present_days']) ?></strong></div>
              <div class="col-6">Absent Days: <strong><?= e($preview['absent_days']) ?></strong></div>
              <div class="col-6">Half Days: <strong><?= e($preview['half_days']) ?></strong></div>
              <div class="col-6">Late Arrivals: <strong><?= (int)$preview['late_days'] ?></strong></div>
              <div class="col-6">Approved Leaves: <strong><?= e($preview['approved_leave_days']) ?></strong></div>
              <div class="col-6">Unpaid Leave: <strong><?= e($preview['unpaid_leave_days']) ?></strong></div>
            </div>
          </div>

          <div class="p-3 rounded-3 small" style="background: var(--sage-tint); border: 1px solid var(--sage-green);">
            <div class="fw-bold mb-1">Gender-Neutral Tax Policy</div>
            <div>Policy Version: <strong><?= e($preview['tax_policy_version']) ?></strong></div>
            <?php if (!empty($preview['tax_calc_info'])): ?>
              <div>Projected Annual Gross: <strong><?= e(formatMoney($preview['tax_calc_info']['annual_gross'])) ?></strong></div>
              <div>Annual Taxable (after Std Ded): <strong><?= e(formatMoney($preview['tax_calc_info']['annual_taxable'])) ?></strong></div>
            <?php endif; ?>
            <div class="mt-1" style="color: var(--text-secondary);">Tax rules are strictly independent of employee gender. GST is configured separately and never deducted from employee salary.</div>
          </div>
          <div class="p-3 rounded-3 small mt-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
            <div class="d-flex justify-content-between align-items-center mb-1">
              <strong>GST Policy Status</strong>
              <a href="<?= e(url('admin/settings.php#gst-settings')) ?>" class="small fw-semibold">Configure GST</a>
            </div>
            <?php if (!empty($preview['gst_enabled']) && (float)($preview['gst_amount'] ?? 0) > 0): ?>
              <div>Item: <strong><?= e($preview['gst_taxable_item']) ?></strong></div>
              <div>Taxable Base: <strong><?= e(formatMoney($preview['gst_taxable_amount'])) ?></strong> @ <?= number_format((float)$preview['gst_rate'], 2) ?>% = <strong><?= e(formatMoney($preview['gst_amount'])) ?></strong></div>
            <?php else: ?>
              <div>Default <strong>0%</strong> (No taxable GST item configured; GST is $0.00).</div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Granular Salary Calculation Form -->
  <div class="col-lg-8">
    <div class="luxe-card h-100">
      <div class="luxe-card-header">
        <h5 class="mb-0"><i class="bi bi-wallet2 me-2"></i>2. Salary Components &amp; Calculation</h5>
        <?php if ($isFinalLocked): ?>
          <span class="badge-luxe badge-luxe-success">Finalized (<?= e($existingPayroll['status']) ?>)</span>
        <?php elseif ($isDraftEdit): ?>
          <span class="badge-luxe badge-luxe-gold">Editing Draft</span>
        <?php endif; ?>
      </div>
      <div class="luxe-card-body">
        <?php if (!$preview): ?>
          <p class="mb-0">No active employee selected.</p>
        <?php else: ?>
          <?php if ($isFinalLocked): ?>
            <div class="alert alert-warning alert-luxe small mb-3">
              Payroll for <strong><?= e($preview['employee']['full_name']) ?></strong> in <strong><?= e(monthName($selectedMonth) . ' ' . $selectedYear) ?></strong> is already <strong><?= e($existingPayroll['status']) ?></strong>. Historical finalized snapshots cannot be duplicated or altered.
            </div>
          <?php endif; ?>

          <form method="post" id="payrollCalcForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $isDraftEdit ? 'update_draft_payroll' : 'generate_payroll' ?>">
            <?php if ($isDraftEdit): ?>
              <input type="hidden" name="payroll_id" value="<?= (int)$existingPayroll['id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="employee_id" value="<?= $selectedEmpId ?>">
            <input type="hidden" name="payroll_month" value="<?= $selectedMonth ?>">
            <input type="hidden" name="payroll_year" value="<?= $selectedYear ?>">

            <h6 class="fw-bold text-uppercase small mb-2" style="color: var(--forest-green);">Earnings</h6>

            <div class="row g-2 mb-3">
              <div class="col-md-3">
                <label class="form-label">Basic Salary *</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="basic_salary" id="pay_basic" value="<?= number_format((float)$vals['basic_salary'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : 'required' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">House Rent (HRA)</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="hra_allowance" value="<?= number_format((float)$vals['hra_allowance'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Travel Allowance</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="travel_allowance" value="<?= number_format((float)$vals['travel_allowance'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Medical Allowance</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="medical_allowance" value="<?= number_format((float)$vals['medical_allowance'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Other Allowances</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="other_allowances" value="<?= number_format((float)$vals['other_allowances'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Bonus</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="bonus" value="<?= number_format((float)$vals['bonus'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Overtime Hours</label>
                <input type="number" step="0.5" min="0" class="form-control form-control-sm" name="overtime_hours" id="pay_ot_hours" value="<?= number_format((float)$vals['overtime_hours'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Overtime Payment</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-earn" name="overtime_pay" id="pay_ot_pay" value="<?= number_format((float)$vals['overtime_pay'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
            </div>

            <h6 class="fw-bold text-uppercase small mb-2" style="color: #7D5E2D;">Deductions (Transparent &amp; Policy-Driven)</h6>

            <div class="row g-2 mb-3">
              <div class="col-md-4">
                <label class="form-label">Applicable Income Tax (TDS)</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="tax_deduction" value="<?= number_format((float)$vals['tax_deduction'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Provident Fund (PF)</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="provident_fund" value="<?= number_format((float)$vals['provident_fund'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Professional Tax (PT)</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="professional_tax" value="<?= number_format((float)$vals['professional_tax'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Employee-Approved Ded.</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="employee_approved_deductions" value="<?= number_format((float)$vals['employee_approved_deductions'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Unpaid Leave / Absence</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="unpaid_leave_deduction" value="<?= number_format((float)$vals['unpaid_leave_deduction'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Other Configurable Ded.</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-ded" name="other_deductions" value="<?= number_format((float)$vals['other_deductions'], 2, '.', '') ?>" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
            </div>

            <h6 class="fw-bold text-uppercase small mb-2" style="color: var(--forest-green);">Separate GST Details (Admin-Configured Only — Never Deducted From Net Salary)</h6>
            <div class="row g-2 mb-3 p-2 rounded-3" style="background: var(--warm-white); border: 1px solid var(--border-color);">
              <?php
                $gstItemVal = (string)($vals['gst_taxable_item'] ?? '');
                $gstBaseVal = (float)($vals['gst_taxable_amount'] ?? 0);
                $gstRateVal = (float)($vals['gst_rate'] ?? 0);
                $gstAmtVal  = (float)($vals['gst_amount'] ?? 0);
                $gstEditLocked = $isFinalLocked || empty($companySettings['gst_enabled']);
              ?>
              <div class="col-md-4">
                <label class="form-label">Applicable Taxable Item</label>
                <input type="text" class="form-control form-control-sm" name="gst_taxable_item" id="pay_gst_item" value="<?= e($gstItemVal) ?>" placeholder="None (Default 0%)" <?= $gstEditLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Taxable Base Amount</label>
                <input type="number" step="0.01" min="0" class="form-control form-control-sm pay-gst" name="gst_taxable_amount" id="pay_gst_base" value="<?= number_format($gstBaseVal, 2, '.', '') ?>" <?= $gstEditLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-2">
                <label class="form-label">GST Rate (%)</label>
                <input type="number" step="0.01" min="0" max="50" class="form-control form-control-sm pay-gst" name="gst_rate" id="pay_gst_rate" value="<?= number_format($gstRateVal, 2, '.', '') ?>" <?= $gstEditLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-3">
                <label class="form-label">Calculated GST Amount</label>
                <input type="text" class="form-control form-control-sm fw-bold" id="pay_gst_amt_disp" value="<?= e(formatMoney($gstAmtVal)) ?>" readonly>
              </div>
            </div>

            <div class="row g-2 mb-3">
              <div class="col-md-4">
                <label class="form-label">Payment Date *</label>
                <input type="date" class="form-control form-control-sm" name="payment_date" value="<?= e($vals['payment_date'] ?? date('Y-m-d')) ?>" <?= $isFinalLocked ? 'readonly' : 'required' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Payment Reference (Optional)</label>
                <input type="text" class="form-control form-control-sm" name="payment_reference" value="<?= e($vals['payment_reference'] ?? '') ?>" placeholder="UTR / Ref #" <?= $isFinalLocked ? 'readonly' : '' ?>>
              </div>
              <div class="col-md-4">
                <label class="form-label">Action Mode</label>
                <select class="form-select form-select-sm" name="status" <?= $isFinalLocked ? 'disabled' : '' ?>>
                  <option value="Finalized">Finalize &amp; Issue Payslip</option>
                  <option value="Draft" <?= ($vals['status'] ?? '') === 'Draft' ? 'selected' : '' ?>>Save as Editable Draft</option>
                  <option value="Paid">Finalize &amp; Mark Paid</option>
                </select>
              </div>
            </div>

            <!-- Live Calculation Banner -->
            <div class="row g-3 p-3 rounded-3" style="background: var(--dark-forest); color: var(--warm-white); border: 1.5px solid var(--muted-gold);">
              <div class="col-sm-3">
                <div class="small" style="color: var(--champagne);">GROSS SALARY</div>
                <div class="fs-5 fw-bold" id="disp_gross"><?= e(formatMoney($vals['gross_salary'])) ?></div>
              </div>
              <div class="col-sm-3">
                <div class="small" style="color: var(--champagne);">TOTAL DEDUCTIONS</div>
                <div class="fs-5 fw-bold" id="disp_deductions"><?= e(formatMoney($vals['total_deductions'])) ?></div>
              </div>
              <div class="col-sm-3">
                <div class="small" style="color: var(--muted-gold);">NET PAYABLE</div>
                <div class="fs-4 fw-bold text-white" id="disp_net"><?= e(formatMoney($vals['net_salary'])) ?></div>
              </div>
              <div class="col-sm-3">
                <div class="small" style="color: var(--sage-green);">SEPARATE GST</div>
                <div class="fs-5 fw-bold" id="disp_gst"><?= e(formatMoney($vals['gst_amount'] ?? 0)) ?></div>
              </div>
            </div>

            <div class="mt-3 d-flex justify-content-end gap-2">
              <button type="button" class="btn btn-luxe-outline" id="btnPreviewCalc" data-bs-toggle="modal" data-bs-target="#payrollPreviewModal">
                <i class="bi bi-eye me-1"></i> Preview Calculation
              </button>
              <?php if (!$isFinalLocked): ?>
                <button type="submit" class="btn btn-luxe-primary">
                  <i class="bi bi-check2-circle me-1"></i> <?= $isDraftEdit ? 'Save / Finalize Payroll' : 'Generate Payroll' ?>
                </button>
              <?php endif; ?>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- Payroll History Table -->
<div class="luxe-card">
  <div class="luxe-card-header">
    <h5 class="mb-0">Salary History &amp; Payslip Dispatch</h5>
    <a href="<?= e(url('admin/payslips.php')) ?>" class="btn btn-sm btn-luxe-outline">Manage Payslips &amp; Email Logs</a>
  </div>
  <div class="table-responsive">
    <table class="table table-luxe">
      <thead>
        <tr>
          <th>Period</th>
          <th>Employee</th>
          <th>Gross</th>
          <th>Deductions</th>
          <th>Net Salary</th>
          <th>Status &amp; Reference</th>
          <th>Email</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($payrollHistory)): ?>
          <tr><td colspan="8" class="text-center py-4">No payroll records generated yet.</td></tr>
        <?php else: ?>
          <?php foreach ($payrollHistory as $ph): ?>
            <tr>
              <td>
                <div class="fw-semibold"><?= e(monthName((int)$ph['payroll_month']) . ' ' . (int)$ph['payroll_year']) ?></div>
                <?php if (!empty($ph['tax_policy_version'])): ?>
                  <div class="small" style="color: var(--text-secondary);"><?= e($ph['tax_policy_version']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="fw-semibold"><?= e($ph['full_name']) ?></div>
                <div class="small" style="color: var(--text-secondary);"><?= e($ph['employee_code']) ?> &bull; <?= e($ph['department_name'] ?: '—') ?></div>
              </td>
              <td class="fw-semibold"><?= e(formatMoney($ph['gross_salary'])) ?></td>
              <td><?= e(formatMoney($ph['total_deductions'])) ?></td>
              <td class="fw-bold"><?= e(formatMoney($ph['net_salary'])) ?></td>
              <td>
                <span class="badge-luxe <?= e(statusBadgeClass($ph['status'])) ?>"><?= e($ph['status']) ?></span>
                <?php if (!empty($ph['payment_reference'])): ?>
                  <div class="small" style="color: var(--text-secondary);">Ref: <?= e($ph['payment_reference']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($ph['last_email_status'])): ?>
                  <span class="badge-luxe <?= e(statusBadgeClass($ph['last_email_status'])) ?>"><?= e($ph['last_email_status']) ?></span>
                <?php else: ?>
                  <span class="small text-muted">Not sent</span>
                <?php endif; ?>
              </td>
              <td class="text-end text-nowrap">
                <?php if ($ph['status'] === 'Draft'): ?>
                  <a href="<?= e(url('admin/payroll.php?employee_id=' . (int)$ph['employee_id'] . '&month=' . (int)$ph['payroll_month'] . '&year=' . (int)$ph['payroll_year'])) ?>" class="btn btn-sm btn-luxe-gold">
                    Edit / Finalize
                  </a>
                <?php else: ?>
                  <?php if ($ph['status'] === 'Finalized'): ?>
                    <button type="button" class="btn btn-sm btn-luxe-secondary mark-paid-btn"
                            data-id="<?= (int)$ph['id'] ?>"
                            data-emp="<?= e($ph['full_name'] . ' — ' . monthName((int)$ph['payroll_month']) . ' ' . (int)$ph['payroll_year']) ?>"
                            data-bs-toggle="modal" data-bs-target="#markPaidModal">
                      Mark Paid
                    </button>
                  <?php endif; ?>
                  <?php if (!empty($ph['payslip_id'])): ?>
                    <a href="<?= e(url('admin/payslip_view.php?id=' . (int)$ph['payslip_id'])) ?>" class="btn btn-sm btn-luxe-outline" title="View & Print">Print/View</a>
                    <a href="<?= e(url('admin/payslip_pdf.php?id=' . (int)$ph['payslip_id'])) ?>" class="btn btn-sm btn-luxe-primary" title="Download PDF">PDF</a>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Payroll Calculation Preview Modal -->
<div class="modal fade" id="payrollPreviewModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title"><i class="bi bi-calculator me-2"></i>Complete Payroll Calculation Preview</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body" id="payrollPreviewBody"></div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-primary" data-bs-dismiss="modal">Close Preview</button>
      </div>
    </div>
  </div>
</div>

<!-- Mark Paid Modal (with Payment Date & Payment Reference) -->
<div class="modal fade" id="markPaidModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrfField() ?>
      <input type="hidden" name="action" value="mark_paid">
      <input type="hidden" name="payroll_id" id="mp_payroll_id">
      <div class="modal-header luxe-modal-header">
        <h5 class="modal-title">Record Salary Payment</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="fw-semibold mb-3" id="mp_emp_label"></p>
        <div class="mb-3">
          <label class="form-label">Payment Date *</label>
          <input type="date" class="form-control" name="payment_date" value="<?= date('Y-m-d') ?>" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Payment Reference (UTR / Transaction ID)</label>
          <input type="text" class="form-control" name="payment_reference" placeholder="e.g. NEFT-202612-88412">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-luxe-outline" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-luxe-primary">Confirm Payment</button>
      </div>
    </form>
  </div>
</div>

<?php
$currSym = $companySettings['currency_symbol'] ?? '$';
$otMult = (float)($preview['policy']['overtime_hourly_multiplier'] ?? 1.5);
$workingDaysDiv = max(1.0, (float)($preview['policy']['working_days_per_month'] ?? 22));
$extraScripts = '<script>
document.addEventListener("DOMContentLoaded", function() {
  const sym = ' . json_encode($currSym) . ';
  const otMult = ' . json_encode($otMult) . ';
  const workDays = ' . json_encode($workingDaysDiv) . ';
  const fmt = (n) => (n < 0 ? "-" : "") + sym + Math.abs(n).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});

  const recalc = () => {
    let gross = 0;
    document.querySelectorAll(".pay-earn").forEach(el => { gross += parseFloat(el.value || 0); });
    let ded = 0;
    document.querySelectorAll(".pay-ded").forEach(el => { ded += parseFloat(el.value || 0); });
    const gstItem = (document.getElementById("pay_gst_item")?.value || "").trim();
    const gstBase = parseFloat(document.getElementById("pay_gst_base")?.value || 0);
    const gstRate = parseFloat(document.getElementById("pay_gst_rate")?.value || 0);
    const gstAmt  = (gstItem !== "" && gstBase > 0 && gstRate > 0) ? (gstBase * (gstRate / 100.0)) : 0;

    document.getElementById("disp_gross").textContent = fmt(gross);
    document.getElementById("disp_deductions").textContent = fmt(ded);
    document.getElementById("disp_net").textContent = fmt(gross - ded);
    const gstEl = document.getElementById("disp_gst");
    const gstDispEl = document.getElementById("pay_gst_amt_disp");
    if (gstEl) gstEl.textContent = fmt(gstAmt);
    if (gstDispEl) gstDispEl.value = fmt(gstAmt);
  };

  const otHoursEl = document.getElementById("pay_ot_hours");
  const otPayEl = document.getElementById("pay_ot_pay");
  const basicEl = document.getElementById("pay_basic");
  if (otHoursEl && otPayEl && basicEl && !otHoursEl.readOnly) {
    otHoursEl.addEventListener("input", () => {
      const basic = parseFloat(basicEl.value || 0);
      const hrs = parseFloat(otHoursEl.value || 0);
      const hourly = (basic / workDays) / 8.0;
      otPayEl.value = (hrs * hourly * otMult).toFixed(2);
      recalc();
    });
  }

  document.querySelectorAll(".pay-earn, .pay-ded, .pay-gst, #pay_gst_item").forEach(el => el.addEventListener("input", recalc));

  const prevBtn = document.getElementById("btnPreviewCalc");
  if (prevBtn) {
    prevBtn.addEventListener("click", () => {
      const gVal = (name) => parseFloat(document.querySelector("[name=\"" + name + "\"]")?.value || 0);
      const gross = gVal("basic_salary") + gVal("hra_allowance") + gVal("travel_allowance") + gVal("medical_allowance") + gVal("other_allowances") + gVal("bonus") + gVal("overtime_pay");
      const ded = gVal("tax_deduction") + gVal("provident_fund") + gVal("professional_tax") + gVal("employee_approved_deductions") + gVal("unpaid_leave_deduction") + gVal("other_deductions");
      const gstItem = (document.getElementById("pay_gst_item")?.value || "").trim();
      const gstBase = gVal("gst_taxable_amount");
      const gstRate = gVal("gst_rate");
      const gstAmt = (gstItem !== "" && gstBase > 0 && gstRate > 0) ? (gstBase * (gstRate / 100.0)) : 0;

      let html = `<div class="row g-3">
        <div class="col-md-6"><h6 class="fw-bold">Earnings</h6><ul class="list-group list-group-flush small">
          <li class="list-group-item d-flex justify-content-between"><span>Basic Salary</span><strong>${fmt(gVal("basic_salary"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>HRA</span><strong>${fmt(gVal("hra_allowance"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Travel Allowance</span><strong>${fmt(gVal("travel_allowance"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Medical Allowance</span><strong>${fmt(gVal("medical_allowance"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Other Allowances</span><strong>${fmt(gVal("other_allowances"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Bonus</span><strong>${fmt(gVal("bonus"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Overtime</span><strong>${fmt(gVal("overtime_pay"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between bg-light fw-bold"><span>Gross Salary</span><span>${fmt(gross)}</span></li>
        </ul></div>
        <div class="col-md-6"><h6 class="fw-bold">Deductions</h6><ul class="list-group list-group-flush small">
          <li class="list-group-item d-flex justify-content-between"><span>Income Tax (TDS)</span><strong>${fmt(gVal("tax_deduction"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Provident Fund</span><strong>${fmt(gVal("provident_fund"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Professional Tax</span><strong>${fmt(gVal("professional_tax"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Emp. Approved Ded.</span><strong>${fmt(gVal("employee_approved_deductions"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Unpaid Leave Ded.</span><strong>${fmt(gVal("unpaid_leave_deduction"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between"><span>Other Deductions</span><strong>${fmt(gVal("other_deductions"))}</strong></li>
          <li class="list-group-item d-flex justify-content-between bg-light fw-bold"><span>Total Deductions</span><span>${fmt(ded)}</span></li>
        </ul></div>
      </div>
      <div class="mt-3 p-3 rounded-3 text-white d-flex justify-content-between align-items-center" style="background: var(--forest-green);">
        <strong>Net Payable Salary (Gross - Total Deductions)</strong>
        <span class="fs-5 fw-bold">${fmt(gross - ded)}</span>
      </div>`;
      if (gstAmt > 0) {
        html += `<div class="mt-3 p-3 rounded-3 small" style="background: var(--warm-white); border: 1px solid var(--muted-gold);">
          <strong>Separate GST Information (Not deducted from Net Salary):</strong> ${gstItem} | Taxable Base: ${fmt(gstBase)} | Rate: ${gstRate.toFixed(2)}% | GST Amount: <strong>${fmt(gstAmt)}</strong>
        </div>`;
      }
      document.getElementById("payrollPreviewBody").innerHTML = html;
    });
  }

  document.querySelectorAll(".mark-paid-btn").forEach(btn => {
    btn.addEventListener("click", function() {
      document.getElementById("mp_payroll_id").value = this.dataset.id;
      document.getElementById("mp_emp_label").textContent = this.dataset.emp;
    });
  });
});
</script>';
include __DIR__ . '/../includes/footer.php';
?>
