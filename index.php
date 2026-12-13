<?php
/**
 * Entry Point Router
 * Forest Luxe HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    redirectByRole((string)$_SESSION['role']);
}

$adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
if ($adminCount === 0) {
    redirect('setup_admin.php');
}

redirect('login.php');
