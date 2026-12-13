<?php
/**
 * Role-Specific Verdant HRMS Sidebar Navigation (Admin, HR, Manager, Employee)
 */

declare(strict_types=1);

$user = currentUser();
$role = $user['role'] ?? 'employee';
$currentScript = basename($_SERVER['PHP_SELF'] ?? '');
$currentUri = $_SERVER['REQUEST_URI'] ?? '';

$navItems = [];

if ($role === 'admin') {
    $navItems = [
        ['section' => 'Overview'],
        ['label' => 'Dashboard',                 'icon' => 'bi-grid-1x2-fill',          'href' => 'admin/dashboard.php',       'match' => ['admin/dashboard.php']],
        ['section' => 'Organization'],
        ['label' => 'Employee Management',       'icon' => 'bi-people-fill',            'href' => 'admin/employees.php',       'match' => ['admin/employees.php', 'admin/employee_view.php']],
        ['label' => 'Department Management',     'icon' => 'bi-diagram-3-fill',         'href' => 'admin/departments.php',     'match' => ['admin/departments.php']],
        ['section' => 'Time & Attendance'],
        ['label' => 'Attendance Management',     'icon' => 'bi-calendar-check-fill',    'href' => 'admin/attendance.php',      'match' => ['admin/attendance.php']],
        ['label' => 'Shift Management',          'icon' => 'bi-clock-history',          'href' => 'admin/shifts.php',          'match' => ['admin/shifts.php']],
        ['label' => 'Leave Management',          'icon' => 'bi-calendar2-week-fill',    'href' => 'admin/leaves.php',          'match' => ['admin/leaves.php']],
        ['section' => 'Payroll & Disbursements'],
        ['label' => 'Payroll Management',           'icon' => 'bi-wallet2',                'href' => 'admin/payroll.php',               'match' => ['admin/payroll.php']],
        ['label' => 'Salary Payment Management',    'icon' => 'bi-credit-card-2-front-fill','href' => 'admin/salary_payments.php',       'match' => ['admin/salary_payments.php', 'admin/receipt_view.php']],
        ['label' => 'Salary Payment Email Management','icon' => 'bi-envelope-paper-fill',  'href' => 'admin/salary_payment_emails.php', 'match' => ['admin/salary_payment_emails.php']],
        ['label' => 'Payslip Management',           'icon' => 'bi-file-earmark-text-fill', 'href' => 'admin/payslips.php',              'match' => ['admin/payslips.php', 'admin/payslip_view.php']],
        ['label' => 'Reports',                      'icon' => 'bi-bar-chart-line-fill',    'href' => 'admin/reports.php',               'match' => ['admin/reports.php']],
        ['section' => 'Self-Service & System'],
        ['label' => 'My Attendance',                'icon' => 'bi-fingerprint',            'href' => 'employee/attendance.php',         'match' => ['employee/attendance.php']],
        ['label' => 'Settings',                     'icon' => 'bi-sliders2-vertical',      'href' => 'admin/settings.php',              'match' => ['admin/settings.php']],
    ];
} elseif ($role === 'hr') {
    $navItems = [
        ['section' => 'HR Portal'],
        ['label' => 'Dashboard',                 'icon' => 'bi-grid-1x2-fill',          'href' => 'hr/dashboard.php',          'match' => ['hr/dashboard.php']],
    ];
    if (hasHrPermission('can_manage_attendance')) {
        $navItems[] = ['label' => 'Attendance Monitoring', 'icon' => 'bi-calendar-check-fill', 'href' => 'admin/attendance.php', 'match' => ['admin/attendance.php']];
    }
    $navItems[] = ['label' => 'Leave Management', 'icon' => 'bi-calendar2-week-fill', 'href' => 'admin/leaves.php', 'match' => ['admin/leaves.php']];
    if (hasHrPermission('can_view_payroll')) {
        $navItems[] = ['label' => 'Payroll Records', 'icon' => 'bi-wallet2', 'href' => 'admin/payroll.php', 'match' => ['admin/payroll.php']];
    }
    if (hasHrPermission('can_prepare_payments')) {
        $navItems[] = ['label' => 'Salary Payments', 'icon' => 'bi-credit-card-2-front-fill', 'href' => 'admin/salary_payments.php', 'match' => ['admin/salary_payments.php', 'admin/receipt_view.php']];
    }
    $navItems = array_merge($navItems, [
        ['section' => 'My Self-Service'],
        ['label' => 'My Profile',          'icon' => 'bi-person-badge-fill',      'href' => 'employee/profile.php',       'match' => ['employee/profile.php']],
        ['label' => 'My Attendance',       'icon' => 'bi-fingerprint',            'href' => 'employee/attendance.php',    'match' => ['employee/attendance.php']],
        ['label' => 'My Salary Payments',  'icon' => 'bi-cash-stack',             'href' => 'employee/payments.php',      'match' => ['employee/payments.php', 'employee/receipt_view.php']],
        ['label' => 'My Payslips',         'icon' => 'bi-file-earmark-ruled-fill','href' => 'employee/payslips.php',      'match' => ['employee/payslips.php', 'employee/payslip_view.php']],
    ]);
} elseif ($role === 'manager') {
    $navItems = [
        ['section' => 'Team Management'],
        ['label' => 'Dashboard',          'icon' => 'bi-grid-1x2-fill',          'href' => 'manager/dashboard.php',      'match' => ['manager/dashboard.php']],
        ['label' => 'My Team',            'icon' => 'bi-people-fill',            'href' => 'manager/team.php',           'match' => ['manager/team.php']],
        ['label' => 'Team Attendance',    'icon' => 'bi-calendar-check-fill',    'href' => 'manager/attendance.php',     'match' => ['manager/attendance.php']],
        ['label' => 'Leave Approvals',    'icon' => 'bi-check2-square',          'href' => 'manager/leave_approval.php', 'match' => ['manager/leave_approval.php']],
        ['section' => 'Personal Self-Service'],
        ['label' => 'My Profile',         'icon' => 'bi-person-badge-fill',      'href' => 'employee/profile.php',       'match' => ['employee/profile.php']],
        ['label' => 'My Attendance',      'icon' => 'bi-fingerprint',            'href' => 'employee/attendance.php',    'match' => ['employee/attendance.php']],
        ['label' => 'Apply for Leave',    'icon' => 'bi-send-check-fill',        'href' => 'employee/apply_leave.php',   'match' => ['employee/apply_leave.php']],
        ['label' => 'My Salary Payments', 'icon' => 'bi-cash-stack',             'href' => 'employee/payments.php',      'match' => ['employee/payments.php', 'employee/receipt_view.php']],
        ['label' => 'My Payslips',        'icon' => 'bi-file-earmark-ruled-fill','href' => 'employee/payslips.php',      'match' => ['employee/payslips.php', 'employee/payslip_view.php']],
    ];
} else {
    $navItems = [
        ['section' => 'Employee Portal'],
        ['label' => 'Dashboard',          'icon' => 'bi-grid-1x2-fill',          'href' => 'employee/dashboard.php',     'match' => ['employee/dashboard.php']],
        ['label' => 'My Profile',         'icon' => 'bi-person-badge-fill',      'href' => 'employee/profile.php',       'match' => ['employee/profile.php']],
        ['label' => 'My Attendance',      'icon' => 'bi-fingerprint',            'href' => 'employee/attendance.php',    'match' => ['employee/attendance.php']],
        ['label' => 'Apply for Leave',    'icon' => 'bi-send-check-fill',        'href' => 'employee/apply_leave.php',   'match' => ['employee/apply_leave.php']],
        ['label' => 'My Leave History',   'icon' => 'bi-journal-text',           'href' => 'employee/leave_history.php', 'match' => ['employee/leave_history.php']],
        ['label' => 'My Shift Schedule',  'icon' => 'bi-clock-fill',             'href' => 'employee/shifts.php',        'match' => ['employee/shifts.php']],
        ['label' => 'My Salary Payments', 'icon' => 'bi-cash-stack',             'href' => 'employee/payments.php',      'match' => ['employee/payments.php', 'employee/receipt_view.php']],
        ['label' => 'My Payslips',        'icon' => 'bi-file-earmark-ruled-fill','href' => 'employee/payslips.php',      'match' => ['employee/payslips.php', 'employee/payslip_view.php']],
    ];
}

$logoSrc = url($companySettings['company_logo'] ?? 'assets/images/logo.svg');
?>
<div id="luxeSidebarBackdrop" class="luxe-sidebar-backdrop"></div>
<aside id="luxeSidebar" class="luxe-sidebar">
  <div class="luxe-sidebar-brand">
    <img src="<?= e($logoSrc) ?>" alt="<?= e($companySettings['company_name'] ?? 'HRMS') ?>">
    <div>
      <div class="luxe-brand-title"><?= e($companySettings['company_name'] ?? 'Verdant Luxe') ?></div>
      <div class="luxe-brand-sub"><?= e(strtoupper($role)) ?> Workspace</div>
    </div>
  </div>

  <nav class="luxe-sidebar-nav" aria-label="Main Navigation">
    <?php foreach ($navItems as $item): ?>
      <?php if (isset($item['section'])): ?>
        <div class="luxe-nav-section"><?= e($item['section']) ?></div>
      <?php else: ?>
        <?php
          $isActive = false;
          foreach ($item['match'] as $pattern) {
              if (str_contains($currentUri, $pattern)) {
                  $isActive = true;
                  break;
              }
          }
        ?>
        <a href="<?= e(url($item['href'])) ?>" class="luxe-nav-link <?= $isActive ? 'active' : '' ?>">
          <i class="bi <?= e($item['icon']) ?>"></i>
          <span><?= e($item['label']) ?></span>
        </a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <div class="luxe-sidebar-footer">
    <a href="<?= e(url('logout.php')) ?>" class="luxe-nav-link mb-0" style="background: rgba(176,141,87,0.12); border: 1px solid rgba(176,141,87,0.3);">
      <i class="bi bi-box-arrow-right" style="color: var(--champagne);"></i>
      <span>Logout</span>
    </a>
  </div>
</aside>
