<?php
/**
 * Secure Logout Handler
 * Clears session & revokes persistent Remember-Me token.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

if (isLoggedIn()) {
    logAudit($pdo, (int)$_SESSION['user_id'], 'USER_LOGOUT', 'users', (int)$_SESSION['user_id'], 'User logged out.');
}

logoutUser($pdo);

session_start();
setFlash('success', 'You have been securely signed out.');
redirect('login.php');
