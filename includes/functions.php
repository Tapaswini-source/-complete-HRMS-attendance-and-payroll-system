<?php
/**
 * Shared Domain Helpers, Formatting, Audit Logging, Attendance & Payroll Engines
 * Forest Luxe HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/security.php';

function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    $base = rtrim(BASE_URL, '/');
    $clean = ltrim($path, '/');
    return $clean === '' ? ($base ?: '/') : ($base . '/' . $clean);
}

function redirect(string $path): never
{
    $target = str_starts_with($path, 'http') || str_starts_with($path, '/') ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

function formatMoney(float|int|string|null $amount, ?array $settings = null): string
{
    global $companySettings;
    $cfg = $settings ?? $companySettings ?? ['currency_symbol' => '$'];
    $symbol = $cfg['currency_symbol'] ?? '$';
    $val = (float)($amount ?? 0);
    $prefix = $val < 0 ? '-' : '';
    return $prefix . $symbol . number_format(abs($val), 2);
}

function formatDate(?string $date, string $format = 'M d, Y'): string
{
    if (empty($date) || $date === '0000-00-00') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($date))->format($format);
    } catch (Throwable $e) {
        return $date;
    }
}

function formatDateTime(?string $dt, string $format = 'M d, Y · h:i A'): string
{
    if (empty($dt)) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($dt))->format($format);
    } catch (Throwable $e) {
        return $dt;
    }
}

function formatTime(?string $time, string $format = 'h:i A'): string
{
    if (empty($time)) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($time))->format($format);
    } catch (Throwable $e) {
        return $time;
    }
}

function monthName(int $month): string
{
    $m = max(1, min(12, $month));
    return DateTimeImmutable::createFromFormat('!m', (string)$m)->format('F');
}

function clientIpAddress(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 45);
}

function logAudit(
    PDO $pdo,
    ?int $userId,
    string $action,
    string $entityType,
    ?int $entityId = null,
    ?string $details = null,
    ?string $previousValue = null,
    ?string $newValue = null
): void {
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, previous_value, new_value, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $action, $entityType, $entityId, $details, $previousValue, $newValue, clientIpAddress()]);
    } catch (Throwable $e) {
        error_log('Audit log failed: ' . $e->getMessage());
    }
}

function addNotification(PDO $pdo, int $userId, string $title, string $message, ?string $link = null): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $title, $message, $link]);
    } catch (Throwable $e) {
        error_log('Notification insert failed: ' . $e->getMessage());
    }
}

function notifyAdmins(PDO $pdo, string $title, string $message, ?string $link = null): void
{
    $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($admins as $adminId) {
        addNotification($pdo, (int)$adminId, $title, $message, $link);
    }
}

function getUnreadNotifications(PDO $pdo, int $userId, int $limit = 6): array
{
    $stmt = $pdo->prepare(
        'SELECT id, title, message, link, is_read, created_at
         FROM notifications
         WHERE user_id = ?
         ORDER BY is_read ASC, created_at DESC
         LIMIT ?'
    );
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function countUnreadNotifications(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function generateNextEmployeeCode(PDO $pdo): string
{
    $stmt = $pdo->query("SELECT employee_code FROM employees WHERE employee_code LIKE 'EMP-%' ORDER BY id DESC LIMIT 50");
    $maxNum = 0;
    while ($code = $stmt->fetchColumn()) {
        if (preg_match('/EMP-(\d+)/', (string)$code, $m)) {
            $maxNum = max($maxNum, (int)$m[1]);
        }
    }
    return sprintf('EMP-%04d', $maxNum + 1);
}

function getEmployeeById(PDO $pdo, int $employeeId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT e.*, u.email, u.role, u.is_active,
                d.name AS department_name,
                m.full_name AS manager_name, m.employee_code AS manager_code
         FROM employees e
         JOIN users u ON u.id = e.user_id
         LEFT JOIN departments d ON d.id = e.department_id
         LEFT JOIN employees m ON m.id = e.manager_id
         WHERE e.id = ? LIMIT 1'
    );
    $stmt->execute([$employeeId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getEmployeeShift(PDO $pdo, int $employeeId, ?string $forDate = null): ?array
{
    $date = $forDate ?? date('Y-m-d');
    $stmt = $pdo->prepare(
        'SELECT s.*, es.effective_from, es.effective_to
         FROM employee_shifts es
         JOIN shifts s ON s.id = es.shift_id
         WHERE es.employee_id = ?
           AND es.is_active = 1
           AND es.effective_from <= ?
           AND (es.effective_to IS NULL OR es.effective_to >= ?)
         ORDER BY es.effective_from DESC, es.id DESC
         LIMIT 1'
    );
    $stmt->execute([$employeeId, $date, $date]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }

    $fallback = $pdo->query('SELECT * FROM shifts ORDER BY id ASC LIMIT 1')->fetch();
    return $fallback ?: null;
}

function resolveWorkdayForCheckIn(PDO $pdo, int $employeeId, ?DateTimeImmutable $now = null): array
{
    $now = $now ?? new DateTimeImmutable('now');
    $today = $now->format('Y-m-d');
    $shift = getEmployeeShift($pdo, $employeeId, $today);

    $workday = $today;
    if ($shift && (int)$shift['is_overnight'] === 1) {
        $endSeconds = strtotime('1970-01-01 ' . $shift['end_time'] . ' UTC');
        $nowSeconds = strtotime('1970-01-01 ' . $now->format('H:i:s') . ' UTC');
        if ($nowSeconds <= ($endSeconds + 7200)) {
            $workday = $now->modify('-1 day')->format('Y-m-d');
        }
    }

    return [
        'workday' => $workday,
        'shift'   => $shift,
        'now'     => $now,
    ];
}

function findOpenAttendanceRecord(PDO $pdo, int $employeeId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.*, s.name AS shift_name, s.start_time, s.end_time, s.break_minutes, s.is_overnight
         FROM attendance a
         LEFT JOIN shifts s ON s.id = a.shift_id
         WHERE a.employee_id = ?
           AND a.check_in_time IS NOT NULL
           AND a.check_out_time IS NULL
           AND a.attendance_date >= DATE_SUB(CURDATE(), INTERVAL 1 DAY)
         ORDER BY a.attendance_date DESC, a.id DESC
         LIMIT 1'
    );
    $stmt->execute([$employeeId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function calculateAttendanceStatusOnCheckIn(DateTimeImmutable $checkIn, ?array $shift, string $workday): string
{
    if (!$shift) {
        return 'Present';
    }
    $shiftStart = new DateTimeImmutable($workday . ' ' . $shift['start_time']);
    $graceMinutes = (int)($shift['grace_minutes'] ?? 15);
    $lateCutoff = $shiftStart->modify('+' . $graceMinutes . ' minutes');
    return $checkIn > $lateCutoff ? 'Late' : 'Present';
}

function calculateLateMinutes(DateTimeImmutable $checkIn, ?array $shift, string $workday): int
{
    if (!$shift) {
        return 0;
    }
    $shiftStart = new DateTimeImmutable($workday . ' ' . $shift['start_time']);
    $graceMinutes = (int)($shift['grace_minutes'] ?? 15);
    $lateCutoff = $shiftStart->modify('+' . $graceMinutes . ' minutes');
    if ($checkIn <= $lateCutoff) {
        return 0;
    }
    return max(0, (int)floor(($checkIn->getTimestamp() - $shiftStart->getTimestamp()) / 60));
}

function calculateEarlyDepartureMinutes(DateTimeImmutable $checkOut, ?array $shift, string $workday): int
{
    if (!$shift) {
        return 0;
    }
    $endDate = ((int)($shift['is_overnight'] ?? 0) === 1 || $shift['end_time'] <= $shift['start_time'])
        ? (new DateTimeImmutable($workday))->modify('+1 day')->format('Y-m-d')
        : $workday;
    $shiftEnd = new DateTimeImmutable($endDate . ' ' . $shift['end_time']);
    if ($checkOut >= $shiftEnd) {
        return 0;
    }
    return max(0, (int)floor(($shiftEnd->getTimestamp() - $checkOut->getTimestamp()) / 60));
}

function calculateWorkingHours(string $checkInStr, string $checkOutStr): float
{
    $in = new DateTimeImmutable($checkInStr);
    $out = new DateTimeImmutable($checkOutStr);
    $diffSeconds = max(0, $out->getTimestamp() - $in->getTimestamp());
    return round($diffSeconds / 3600, 2);
}

function calculateLeaveDays(string $startDate, string $endDate): float
{
    $start = new DateTimeImmutable($startDate);
    $end = new DateTimeImmutable($endDate);
    if ($end < $start) {
        return 0.0;
    }
    return (float)($start->diff($end)->days + 1);
}

function getEmployeeLeaveBalances(PDO $pdo, int $employeeId, ?int $year = null): array
{
    $yr = $year ?? (int)date('Y');
    $stmt = $pdo->prepare(
        "SELECT lt.id, lt.name, lt.annual_allowance, lt.is_paid,
                COALESCE(SUM(CASE
                    WHEN lr.current_status = 'Approved' AND YEAR(lr.start_date) = ? THEN lr.num_days
                    ELSE 0
                END), 0) AS used_days,
                COALESCE(SUM(CASE
                    WHEN lr.current_status IN ('Pending Manager', 'Pending HR') AND YEAR(lr.start_date) = ? THEN lr.num_days
                    ELSE 0
                END), 0) AS pending_days
         FROM leave_types lt
         LEFT JOIN leave_requests lr ON lr.leave_type_id = lt.id AND lr.employee_id = ?
         GROUP BY lt.id, lt.name, lt.annual_allowance, lt.is_paid
         ORDER BY lt.id ASC"
    );
    $stmt->execute([$yr, $yr, $employeeId]);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$r) {
        $r['used_days'] = (float)$r['used_days'];
        $r['pending_days'] = (float)$r['pending_days'];
        $r['remaining_days'] = max(0.0, (float)$r['annual_allowance'] - $r['used_days']);
    }
    return $rows;
}

function getPayrollSettingsMap(PDO $pdo): array
{
    $defaults = [
        'default_allowance_pct'     => 10.0,
        'hra_allowance_pct'         => 40.0,
        'travel_allowance_fixed'    => 200.0,
        'medical_allowance_fixed'   => 150.0,
        'other_allowance_pct'       => 0.0,
        'overtime_hourly_multiplier'=> 1.5,
        'tax_rate_pct'              => 5.0,
        'use_slab_income_tax'       => 1.0,
        'other_deduction_fixed'     => 0.0,
        'working_days_per_month'    => 22.0,
        'deduct_unpaid_leave'       => 1.0,
        'deduct_absent_days'        => 1.0,
        'half_day_deduction_factor' => 0.5,
        'late_penalty_threshold'    => 0.0,
    ];

    try {
        $rows = $pdo->query('SELECT setting_key, setting_value, is_active FROM payroll_settings')->fetchAll();
        foreach ($rows as $row) {
            $defaults[$row['setting_key']] = (int)$row['is_active'] === 1 ? (float)$row['setting_value'] : 0.0;
        }
    } catch (Throwable $e) {
        // Fallback to defaults
    }

    return $defaults;
}

function getActiveTaxRules(PDO $pdo): array
{
    try {
        return $pdo->query('SELECT * FROM payroll_tax_rules WHERE is_active = 1 ORDER BY min_annual_income ASC')->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

function getActivePayrollDeductions(PDO $pdo): array
{
    try {
        return $pdo->query('SELECT * FROM payroll_deductions WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Gender-neutral, configurable Indian progressive slab income tax calculator.
 * Never applies GST and never differentiates tax rates by gender.
 */
function calculateProgressiveMonthlyIncomeTax(float $monthlyGross, array $taxRules): array
{
    if (empty($taxRules) || $monthlyGross <= 0) {
        return [
            'monthly_tax'    => 0.00,
            'annual_gross'   => round($monthlyGross * 12, 2),
            'annual_taxable' => 0.00,
            'policy_version' => 'FLAT-CONFIG',
            'cess_pct'       => 0.0,
        ];
    }

    $first = $taxRules[0];
    $stdDeduction = (float)($first['standard_deduction_annual'] ?? 75000.0);
    $cessPct      = (float)($first['surcharge_cess_pct'] ?? 4.0);
    $policyVer    = (string)($first['policy_version'] ?? 'IND-FY2026-V1');

    $annualGross   = $monthlyGross * 12;
    $annualTaxable = max(0.0, $annualGross - $stdDeduction);
    $annualTax     = 0.0;

    foreach ($taxRules as $slab) {
        $min = (float)$slab['min_annual_income'];
        $max = $slab['max_annual_income'] !== null ? (float)$slab['max_annual_income'] : INF;
        $rate = (float)$slab['tax_rate_pct'] / 100.0;

        if ($annualTaxable > $min) {
            $taxableInSlab = min($annualTaxable, $max) - $min;
            if ($taxableInSlab > 0) {
                $annualTax += $taxableInSlab * $rate;
            }
        }
    }

    $annualTaxWithCess = $annualTax * (1.0 + ($cessPct / 100.0));
    $monthlyTax = round($annualTaxWithCess / 12.0, 2);

    return [
        'monthly_tax'    => $monthlyTax,
        'annual_gross'   => round($annualGross, 2),
        'annual_taxable' => round($annualTaxable, 2),
        'policy_version' => $policyVer,
        'cess_pct'       => $cessPct,
    ];
}

function previewEmployeePayroll(PDO $pdo, int $employeeId, int $month, int $year, float $overtimeHours = 0.0, float $bonus = 0.0): array
{
    $emp = getEmployeeById($pdo, $employeeId);
    if (!$emp) {
        throw new InvalidArgumentException('Employee not found.');
    }

    $policy = getPayrollSettingsMap($pdo);
    $taxRules = getActiveTaxRules($pdo);
    $dedRules = getActivePayrollDeductions($pdo);

    $periodStart = sprintf('%04d-%02d-01', $year, $month);
    $periodEnd = (new DateTimeImmutable($periodStart))->modify('last day of this month')->format('Y-m-d');

    $attStmt = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN status IN ('Present','Late') THEN 1 ELSE 0 END) AS full_days,
            SUM(CASE WHEN status = 'Half-day' THEN 1 ELSE 0 END) AS half_days,
            SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) AS absent_days,
            SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) AS late_days,
            COALESCE(SUM(working_hours), 0) AS total_hours
         FROM attendance
         WHERE employee_id = ? AND attendance_date BETWEEN ? AND ?"
    );
    $attStmt->execute([$employeeId, $periodStart, $periodEnd]);
    $att = $attStmt->fetch() ?: [];

    $fullDays   = (float)($att['full_days'] ?? 0);
    $halfDays   = (float)($att['half_days'] ?? 0);
    $absentDays = (float)($att['absent_days'] ?? 0);
    $lateDays   = (int)($att['late_days'] ?? 0);
    $presentDays = $fullDays + ($halfDays * 0.5);

    // Approved leave days inside this month (split paid vs unpaid)
    $leaveStmt = $pdo->prepare(
        "SELECT lr.start_date, lr.end_date, lt.is_paid
         FROM leave_requests lr
         JOIN leave_types lt ON lt.id = lr.leave_type_id
         WHERE lr.employee_id = ?
           AND lr.current_status = 'Approved'
           AND lr.start_date <= ?
           AND lr.end_date >= ?"
    );
    $leaveStmt->execute([$employeeId, $periodEnd, $periodStart]);
    $unpaidLeaveDays = 0.0;
    $paidLeaveDays   = 0.0;
    $pStartDt = new DateTimeImmutable($periodStart);
    $pEndDt = new DateTimeImmutable($periodEnd);

    while ($lr = $leaveStmt->fetch()) {
        $s = max($pStartDt, new DateTimeImmutable($lr['start_date']));
        $e = min($pEndDt, new DateTimeImmutable($lr['end_date']));
        if ($e >= $s) {
            $dCount = (float)($s->diff($e)->days + 1);
            if ((int)$lr['is_paid'] === 0) {
                $unpaidLeaveDays += $dCount;
            } else {
                $paidLeaveDays += $dCount;
            }
        }
    }

    $basicSalary     = (float)$emp['basic_salary'];
    $workingDaysBase = max(1.0, (float)($policy['working_days_per_month'] ?? 22));
    $dailyRate       = $basicSalary / $workingDaysBase;
    $hourlyRate      = $dailyRate / 8.0;

    // Granular Earnings
    $hraAllowance     = round($basicSalary * ((float)($policy['hra_allowance_pct'] ?? 0) / 100), 2);
    $travelAllowance  = round((float)($policy['travel_allowance_fixed'] ?? 0), 2);
    $medicalAllowance = round((float)($policy['medical_allowance_fixed'] ?? 0), 2);
    $otherAllowances  = round($basicSalary * ((float)($policy['other_allowance_pct'] ?? 0) / 100), 2);
    $allowances       = round($hraAllowance + $travelAllowance + $medicalAllowance + $otherAllowances, 2);

    $overtimeMult = max(1.0, (float)($policy['overtime_hourly_multiplier'] ?? 1.5));
    $overtimePay  = round(max(0.0, $overtimeHours) * $hourlyRate * $overtimeMult, 2);
    $bonus        = round(max(0.0, $bonus), 2);

    $gross = round($basicSalary + $allowances + $bonus + $overtimePay, 2);

    // Unpaid leave & absence deductions
    $unpaidDeduction = 0.0;
    if (($policy['deduct_unpaid_leave'] ?? 1) > 0 && $unpaidLeaveDays > 0) {
        $unpaidDeduction += $unpaidLeaveDays * $dailyRate;
    }
    if (($policy['deduct_absent_days'] ?? 1) > 0 && $absentDays > 0) {
        $unpaidDeduction += $absentDays * $dailyRate;
    }
    if (($policy['deduct_absent_days'] ?? 1) > 0 && $halfDays > 0) {
        $halfFactor = (float)($policy['half_day_deduction_factor'] ?? 0.5);
        $unpaidDeduction += $halfDays * $halfFactor * $dailyRate;
    }
    $lateThreshold = (int)($policy['late_penalty_threshold'] ?? 0);
    if ($lateThreshold > 0 && $lateDays >= $lateThreshold) {
        $penaltyUnits = intdiv($lateDays, $lateThreshold);
        $unpaidDeduction += ($penaltyUnits * 0.5) * $dailyRate;
    }
    $unpaidDeduction = round($unpaidDeduction, 2);

    // Gender-neutral Income Tax (Progressive Indian Slab OR Configurable Flat Rate)
    $taxPolicyVersion = 'FLAT-RATE-' . number_format((float)($policy['tax_rate_pct'] ?? 0), 2) . '%';
    $taxCalcInfo = null;
    if (($policy['use_slab_income_tax'] ?? 1) >= 1 && !empty($taxRules)) {
        $taxCalcInfo = calculateProgressiveMonthlyIncomeTax($gross, $taxRules);
        $tax = $taxCalcInfo['monthly_tax'];
        $taxPolicyVersion = $taxCalcInfo['policy_version'];
    } else {
        $tax = round($gross * ((float)($policy['tax_rate_pct'] ?? 0) / 100), 2);
    }

    // Configurable statutory & employee-approved deductions
    $providentFund = 0.0;
    $professionalTax = 0.0;
    $empApprovedDed = 0.0;
    $otherDed = round((float)($policy['other_deduction_fixed'] ?? 0), 2);

    foreach ($dedRules as $dr) {
        $threshold = (float)($dr['monthly_threshold'] ?? 0);
        if ($gross < $threshold) {
            continue;
        }
        $val = 0.0;
        $method = $dr['calculation_method'];
        $rateOrAmt = (float)$dr['rate_or_amount'];
        if ($method === 'percentage_basic') {
            $val = $basicSalary * ($rateOrAmt / 100.0);
        } elseif ($method === 'percentage_gross') {
            $val = $gross * ($rateOrAmt / 100.0);
        } else {
            $val = $rateOrAmt;
        }
        if ($dr['max_cap'] !== null && (float)$dr['max_cap'] > 0) {
            $val = min($val, (float)$dr['max_cap']);
        }
        $val = round(max(0.0, $val), 2);

        if ($dr['deduction_code'] === 'PF_EMP') {
            $providentFund += $val;
        } elseif ($dr['deduction_code'] === 'PROF_TAX') {
            $professionalTax += $val;
        } elseif ($dr['category'] === 'employee_approved') {
            $empApprovedDed += $val;
        } else {
            $otherDed += $val;
        }
    }

    $providentFund   = round($providentFund, 2);
    $professionalTax = round($professionalTax, 2);
    $empApprovedDed  = round($empApprovedDed, 2);
    $otherDed        = round($otherDed, 2);

    $totalDed = round($tax + $providentFund + $professionalTax + $empApprovedDed + $otherDed + $unpaidDeduction, 2);
    $net = round($gross - $totalDed, 2);

    // Administrator-configurable GST (default 0% / disabled; NEVER deducted from employee salary)
    $companyCfg = getCompanySettings($pdo, true);
    $gstEnabled = !empty($companyCfg['gst_enabled']);
    $gstRate = $gstEnabled ? max(0.0, round((float)($companyCfg['gst_rate'] ?? 0), 2)) : 0.0;
    $gstBaseType = (string)($companyCfg['gst_taxable_base'] ?? 'none');
    $gstTaxableItem = trim((string)($companyCfg['gst_taxable_item'] ?? ''));
    $gstPolicyNote = trim((string)($companyCfg['gst_policy_note'] ?? 'Default 0% - GST is never deducted from employee net salary.'));

    $gstTaxableAmount = 0.0;
    $gstAmount = 0.0;
    if ($gstEnabled && $gstRate > 0.0 && $gstBaseType !== 'none' && $gstTaxableItem !== '') {
        if ($gstBaseType === 'custom_fixed') {
            $gstTaxableAmount = max(0.0, round((float)($companyCfg['gst_custom_base_amount'] ?? 0), 2));
        } elseif ($gstBaseType === 'allowances') {
            $gstTaxableAmount = $allowances;
        } elseif ($gstBaseType === 'bonus') {
            $gstTaxableAmount = $bonus;
        } elseif ($gstBaseType === 'overtime') {
            $gstTaxableAmount = $overtimePay;
        }
        $gstAmount = round($gstTaxableAmount * ($gstRate / 100.0), 2);
    } else {
        $gstEnabled = false;
        $gstRate = 0.0;
        $gstTaxableItem = '';
    }

    return [
        'employee'                   => $emp,
        'month'                      => $month,
        'year'                       => $year,
        'basic_salary'               => $basicSalary,
        'hra_allowance'              => $hraAllowance,
        'travel_allowance'           => $travelAllowance,
        'medical_allowance'          => $medicalAllowance,
        'other_allowances'           => $otherAllowances,
        'allowances'                 => $allowances,
        'bonus'                      => $bonus,
        'overtime_hours'             => $overtimeHours,
        'overtime_pay'               => $overtimePay,
        'tax_deduction'              => $tax,
        'provident_fund'             => $providentFund,
        'professional_tax'           => $professionalTax,
        'employee_approved_deductions'=> $empApprovedDed,
        'other_deductions'           => $otherDed,
        'unpaid_leave_days'          => $unpaidLeaveDays,
        'approved_leave_days'        => $paidLeaveDays + $unpaidLeaveDays,
        'absent_days'                => $absentDays,
        'half_days'                  => $halfDays,
        'late_days'                  => $lateDays,
        'present_days'               => $presentDays,
        'unpaid_leave_deduction'     => $unpaidDeduction,
        'gross_salary'               => $gross,
        'total_deductions'           => $totalDed,
        'net_salary'                 => $net,
        'gst_enabled'                => $gstEnabled,
        'gst_taxable_item'           => $gstTaxableItem,
        'gst_taxable_amount'         => $gstTaxableAmount,
        'gst_rate'                   => $gstRate,
        'gst_amount'                 => $gstAmount,
        'gst_policy_note'            => $gstPolicyNote,
        'tax_policy_version'         => $taxPolicyVersion,
        'tax_calc_info'              => $taxCalcInfo,
        'policy'                     => $policy,
    ];
}

function statusBadgeClass(string $status): string
{
    return match ($status) {
        'Present', 'Active', 'Approved', 'Paid', 'Sent', 'Applied' => 'badge-luxe-success',
        'Late', 'Pending Manager', 'Pending HR', 'Pending', 'On Leave', 'Finalized', 'Processing' => 'badge-luxe-gold',
        'Half-day', 'Draft' => 'badge-luxe-sage',
        'Absent', 'Rejected', 'Terminated', 'Inactive', 'Cancelled', 'Failed' => 'badge-luxe-danger',
        default => 'badge-luxe-sage',
    };
}

function notifyHrAndAdmins(PDO $pdo, string $title, string $message, ?string $link = null, ?string $hrPermission = null): void
{
    try {
        $rows = $pdo->query("SELECT id, role, hr_permissions FROM users WHERE role IN ('admin','hr') AND is_active = 1")->fetchAll();
        foreach ($rows as $row) {
            if ($row['role'] === 'hr' && $hrPermission !== null) {
                $perms = parseHrPermissions($row['hr_permissions'] ?? null);
                if (empty($perms[$hrPermission])) {
                    continue;
                }
            }
            addNotification($pdo, (int)$row['id'], $title, $message, $link);
        }
    } catch (Throwable $e) {
        error_log('notifyHrAndAdmins failed: ' . $e->getMessage());
    }
}

function generateNextPaymentReceiptNumber(PDO $pdo, int $month, int $year, int $employeeId): string
{
    $base = sprintf('PAY-%04d%02d-%04d', $year, $month, $employeeId);
    $chk = $pdo->prepare('SELECT COUNT(*) FROM salary_payments WHERE payment_receipt_number = ?');
    $chk->execute([$base]);
    if ((int)$chk->fetchColumn() === 0) {
        return $base;
    }
    return $base . '-' . strtoupper(bin2hex(random_bytes(2)));
}
