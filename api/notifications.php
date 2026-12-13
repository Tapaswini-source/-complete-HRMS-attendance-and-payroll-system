<?php
/**
 * AJAX Notifications Endpoint
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        http_response_code(403);
        echo json_encode(['error' => 'Invalid CSRF token']);
        exit;
    }

    $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
    if (($input['action'] ?? '') === 'mark_all_read') {
        $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
        $stmt->execute([(int)$_SESSION['user_id']]);
        echo json_encode(['ok' => true]);
        exit;
    }
}

echo json_encode(['unread' => countUnreadNotifications($pdo, (int)$_SESSION['user_id'])]);
