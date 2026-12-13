<?php
/**
 * Shared Authenticated Page Header, Topbar & Flash Messages
 */

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Dashboard';
$pageSubtitle = $pageSubtitle ?? ($companySettings['company_name'] ?? 'Forest Luxe HRMS');
$user = currentUser();
$unreadCount = $user ? countUnreadNotifications($pdo, $user['id']) : 0;
$notifications = $user ? getUnreadNotifications($pdo, $user['id'], 6) : [];
$initials = 'U';
if (!empty($user['full_name'])) {
    $parts = preg_split('/\s+/', trim($user['full_name']));
    $initials = strtoupper(substr($parts[0] ?? 'U', 0, 1) . substr($parts[1] ?? '', 0, 1));
}
$flashes = getFlashes();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle) ?> · <?= e($companySettings['company_name'] ?? 'Forest Luxe HRMS') ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
  <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
  <?php if (!empty($extraHead)) echo $extraHead; ?>
</head>
<body>
<div class="luxe-wrapper">
  <?php include __DIR__ . '/sidebar.php'; ?>

  <div class="luxe-main-shell">
    <header class="luxe-topbar">
      <div class="d-flex align-items-center gap-3">
        <button id="sidebarToggleBtn" type="button" class="luxe-icon-btn d-lg-none" aria-label="Toggle Menu">
          <i class="bi bi-list fs-5"></i>
        </button>
        <div>
          <h1 class="luxe-topbar-title"><?= e($pageTitle) ?></h1>
          <div class="luxe-topbar-subtitle d-none d-sm-block"><?= e($pageSubtitle) ?></div>
        </div>
      </div>

      <div class="luxe-topbar-actions">
        <div class="d-none d-md-flex align-items-center gap-2 px-3 py-1 rounded-pill" style="background: rgba(11,15,13,0.35); border: 1px solid rgba(217,199,163,0.22); color: var(--champagne); font-size: 0.82rem;">
          <i class="bi bi-clock"></i>
          <span id="luxeLiveClock" data-timezone="<?= e($companySettings['timezone'] ?? 'Asia/Kolkata') ?>">--:--:--</span>
        </div>

        <div class="dropdown">
          <button class="luxe-icon-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications">
            <i class="bi bi-bell-fill"></i>
            <?php if ($unreadCount > 0): ?>
              <span id="notifBadgeCount" class="luxe-notif-dot"><?= $unreadCount > 9 ? '9+' : $unreadCount ?></span>
            <?php endif; ?>
          </button>
          <div class="dropdown-menu dropdown-menu-end luxe-dropdown-menu">
            <div class="luxe-dropdown-header d-flex justify-content-between align-items-center">
              <span>Notifications</span>
              <?php if ($unreadCount > 0): ?>
                <button id="markNotificationsReadBtn"
                        type="button"
                        class="btn btn-sm py-0 px-2"
                        style="background: var(--muted-gold); color: var(--deep-black); font-size: 0.72rem; font-weight: 700;"
                        data-endpoint="<?= e(url('api/notifications.php')) ?>"
                        data-csrf="<?= e(csrfToken()) ?>">
                  Mark all read
                </button>
              <?php endif; ?>
            </div>
            <?php if (empty($notifications)): ?>
              <div class="p-3 text-center small" style="color: var(--text-secondary);">No notifications yet.</div>
            <?php else: ?>
              <?php foreach ($notifications as $n): ?>
                <a href="<?= e(!empty($n['link']) ? url($n['link']) : '#') ?>"
                   class="dropdown-item py-2 px-3 border-bottom <?= (int)$n['is_read'] === 0 ? 'fw-semibold notif-unread-item' : '' ?>"
                   style="white-space: normal; <?= (int)$n['is_read'] === 0 ? 'background-color: var(--warm-white);' : '' ?>">
                  <div class="small" style="color: var(--text-primary);"><?= e($n['title']) ?></div>
                  <div class="text-truncate" style="font-size: 0.76rem; color: var(--text-secondary);"><?= e($n['message']) ?></div>
                  <div style="font-size: 0.68rem; color: var(--muted-gold);"><?= e(formatDateTime($n['created_at'])) ?></div>
                </a>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <div class="luxe-user-pill">
          <div class="luxe-avatar"><?= e($initials) ?></div>
          <div class="d-none d-sm-block lh-sm">
            <div class="fw-semibold" style="font-size: 0.84rem; color: var(--warm-white);"><?= e($user['full_name'] ?? '') ?></div>
            <div style="font-size: 0.7rem; color: var(--champagne); text-transform: uppercase; letter-spacing: 0.05em;">
              <?= e($user['role'] ?? '') ?><?= !empty($user['employee_code']) ? ' · ' . e($user['employee_code']) : '' ?>
            </div>
          </div>
        </div>
      </div>
    </header>

    <main class="luxe-content">
      <?php foreach ($flashes as $flash): ?>
        <?php
          $ftype = $flash['type'] ?? 'info';
          $borderCol = match ($ftype) {
              'success' => 'var(--forest-green)',
              'warning' => 'var(--muted-gold)',
              'danger'  => '#8E352E',
              default   => 'var(--sage-green)',
          };
          $bgCol = match ($ftype) {
              'success' => 'rgba(62,90,63,0.1)',
              'warning' => 'rgba(176,141,87,0.14)',
              'danger'  => 'rgba(142,53,46,0.1)',
              default   => 'rgba(140,169,140,0.15)',
          };
        ?>
        <div class="alert alert-dismissible fade show alert-luxe mb-4 no-print" role="alert"
             style="background-color: <?= $bgCol ?>; border-left-color: <?= $borderCol ?>; color: var(--text-primary);">
          <div class="d-flex align-items-center gap-2">
            <i class="bi <?= $ftype === 'success' ? 'bi-check-circle-fill' : ($ftype === 'danger' ? 'bi-exclamation-triangle-fill' : 'bi-info-circle-fill') ?>"
               style="color: <?= $borderCol ?>;"></i>
            <span><?= e($flash['message']) ?></span>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
      <?php endforeach; ?>
