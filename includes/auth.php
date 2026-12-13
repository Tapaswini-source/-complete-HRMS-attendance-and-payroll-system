<?php
/**
 * Authentication, Session Security, Remember-Me, CSRF & Role/HR Permission Control
 * Verdant HRMS
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

function defaultHrPermissions(): array
{
    return [
        'can_manage_attendance' => true,
        'can_view_payroll'      => true,
        'can_prepare_payments'  => true,
        'can_generate_receipts' => true,
    ];
}

function parseHrPermissions(?string $json): array
{
    $defaults = defaultHrPermissions();
    if ($json === null || trim($json) === '') {
        return $defaults;
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return $defaults;
    }
    $result = [];
    foreach ($defaults as $k => $defVal) {
        $result[$k] = isset($decoded[$k]) ? (bool)$decoded[$k] : false;
    }
    return $result;
}

function attemptRememberMeLogin(PDO $pdo): bool
{
    if (!empty($_SESSION['user_id']) || empty($_COOKIE['HRMS_REMEMBER'])) {
        return false;
    }

    $cookieVal = (string)$_COOKIE['HRMS_REMEMBER'];
    $parts = explode(':', $cookieVal, 2);
    if (count($parts) !== 2) {
        clearRememberMeCookie();
        return false;
    }

    [$selector, $validator] = $parts;
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        clearRememberMeCookie();
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT rt.id AS token_id, rt.validator_hash, rt.expires_at,
                    u.id, u.email, u.role, u.hr_permissions, u.is_active,
                    e.id AS employee_id, e.employee_code, e.full_name, e.department_id, e.employment_status
             FROM user_remember_tokens rt
             JOIN users u ON u.id = rt.user_id
             LEFT JOIN employees e ON e.user_id = u.id
             WHERE rt.selector = ? AND rt.expires_at >= NOW()
             LIMIT 1'
        );
        $stmt->execute([$selector]);
        $row = $stmt->fetch();

        if (!$row || !hash_equals($row['validator_hash'], hash('sha256', $validator))) {
            $pdo->prepare('DELETE FROM user_remember_tokens WHERE selector = ?')->execute([$selector]);
            clearRememberMeCookie();
            return false;
        }

        if ((int)$row['is_active'] !== 1 || in_array($row['employment_status'] ?? 'Active', ['Inactive', 'Terminated'], true)) {
            $pdo->prepare('DELETE FROM user_remember_tokens WHERE id = ?')->execute([(int)$row['token_id']]);
            clearRememberMeCookie();
            return false;
        }

        // Rotate validator on successful remember-me login
        $pdo->prepare('DELETE FROM user_remember_tokens WHERE id = ?')->execute([(int)$row['token_id']]);
        loginUser($pdo, $row, true);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function isLoggedIn(): bool
{
    global $pdo;
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
        return true;
    }
    if (isset($pdo) && $pdo instanceof PDO) {
        return attemptRememberMeLogin($pdo);
    }
    return false;
}

function currentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id'             => (int)$_SESSION['user_id'],
        'email'          => (string)($_SESSION['email'] ?? ''),
        'role'           => (string)($_SESSION['role'] ?? 'employee'),
        'hr_permissions' => $_SESSION['hr_permissions'] ?? [],
        'employee_id'    => isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : null,
        'employee_code'  => (string)($_SESSION['employee_code'] ?? ''),
        'full_name'      => (string)($_SESSION['full_name'] ?? 'User'),
        'department_id'  => isset($_SESSION['department_id']) ? (int)$_SESSION['department_id'] : null,
    ];
}

function hasHrPermission(string $permission): bool
{
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') {
        return true;
    }
    if ($role !== 'hr') {
        return false;
    }
    $perms = $_SESSION['hr_permissions'] ?? [];
    return !empty($perms[$permission]);
}

function refreshSessionUser(PDO $pdo): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }

    $stmt = $pdo->prepare(
        'SELECT u.id, u.email, u.role, u.hr_permissions, u.is_active,
                e.id AS employee_id, e.employee_code, e.full_name, e.department_id, e.employment_status
         FROM users u
         LEFT JOIN employees e ON e.user_id = u.id
         WHERE u.id = ? LIMIT 1'
    );
    $stmt->execute([(int)$_SESSION['user_id']]);
    $row = $stmt->fetch();

    if (!$row || (int)$row['is_active'] !== 1 || in_array($row['employment_status'] ?? 'Active', ['Terminated', 'Inactive'], true)) {
        logoutUser($pdo);
        $_SESSION = [];
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['flash'][] = ['type' => 'danger', 'message' => 'Your account is inactive or unavailable. Please contact HR.'];
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }

    $_SESSION['email']          = $row['email'];
    $_SESSION['role']           = $row['role'];
    $_SESSION['hr_permissions'] = $row['role'] === 'hr' ? parseHrPermissions($row['hr_permissions'] ?? null) : [];
    $_SESSION['employee_id']    = $row['employee_id'] ? (int)$row['employee_id'] : null;
    $_SESSION['employee_code']  = $row['employee_code'] ?? '';
    $_SESSION['full_name']      = $row['full_name'] ?? $row['email'];
    $_SESSION['department_id']  = $row['department_id'] ? (int)$row['department_id'] : null;
}

function requireLogin(): void
{
    global $pdo;
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
    refreshSessionUser($pdo);
}

function renderForbiddenPage(string $message = 'You do not have permission to view this resource with your current role.'): never
{
    http_response_code(403);
    $dashboardUrl = roleDashboardUrl($_SESSION['role'] ?? 'employee');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>403 Access Denied - Verdant HRMS</title>'
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">'
        . '<style>body{background:#F5F4EF;color:#1F2A1F;font-family:Segoe UI,system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px;}'
        . '.card-luxe{max-width:480px;background:#fff;border:1px solid #D9C7A3;border-radius:16px;padding:36px;text-align:center;box-shadow:0 12px 32px rgba(11,15,13,0.08);}'
        . '.badge-gold{background:#D9C7A3;color:#1F2A1F;font-weight:600;padding:6px 14px;border-radius:999px;font-size:.8rem;display:inline-block;margin-bottom:14px;}'
        . '.btn-forest{background:#3E5A3F;color:#fff;border:none;padding:10px 22px;border-radius:8px;text-decoration:none;display:inline-block;font-weight:500;}'
        . '.btn-forest:hover{background:#1F2A1F;color:#fff;}</style></head><body>'
        . '<div class="card-luxe"><span class="badge-gold">403 · Restricted Area</span>'
        . '<h2 class="mb-2">Access Denied</h2>'
        . '<p class="mb-4" style="color:#3E5A3F;">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<a href="' . htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') . '" class="btn-forest">Return to My Dashboard</a>'
        . '</div></body></html>';
    exit;
}

function requireRole(array|string $allowedRoles): void
{
    requireLogin();
    $roles = (array)$allowedRoles;
    $userRole = $_SESSION['role'] ?? '';

    if (!in_array($userRole, $roles, true)) {
        renderForbiddenPage();
    }
}

function requirePermission(string $permission): void
{
    requireLogin();
    if (!hasHrPermission($permission)) {
        renderForbiddenPage('Your HR account does not have the required permission (' . $permission . ').');
    }
}

function roleDashboardUrl(string $role): string
{
    return match ($role) {
        'admin'   => BASE_URL . '/admin/dashboard.php',
        'hr'      => BASE_URL . '/hr/dashboard.php',
        'manager' => BASE_URL . '/manager/dashboard.php',
        default   => BASE_URL . '/employee/dashboard.php',
    };
}

function redirectByRole(string $role): never
{
    header('Location: ' . roleDashboardUrl($role));
    exit;
}

function issueRememberMeCookie(PDO $pdo, int $userId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $validatorHash = hash('sha256', $validator);
    $expiresAt = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');

    $pdo->prepare('INSERT INTO user_remember_tokens (user_id, selector, validator_hash, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([$userId, $selector, $validatorHash, $expiresAt]);

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    setcookie('HRMS_REMEMBER', $selector . ':' . $validator, [
        'expires'  => time() + (86400 * 30),
        'path'     => BASE_URL !== '' ? BASE_URL . '/' : '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clearRememberMeCookie(): void
{
    setcookie('HRMS_REMEMBER', '', [
        'expires'  => time() - 42000,
        'path'     => BASE_URL !== '' ? BASE_URL . '/' : '/',
        'domain'   => '',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function loginUser(PDO $pdo, array $user, bool $rememberMe = false): void
{
    session_regenerate_id(true);
    $_SESSION['user_id']        = (int)$user['id'];
    $_SESSION['email']          = (string)$user['email'];
    $_SESSION['role']           = (string)$user['role'];
    $_SESSION['hr_permissions'] = ($user['role'] ?? '') === 'hr' ? parseHrPermissions($user['hr_permissions'] ?? null) : [];
    $_SESSION['employee_id']    = !empty($user['employee_id']) ? (int)$user['employee_id'] : null;
    $_SESSION['employee_code']  = (string)($user['employee_code'] ?? '');
    $_SESSION['full_name']      = (string)($user['full_name'] ?? $user['email']);
    $_SESSION['department_id']  = !empty($user['department_id']) ? (int)$user['department_id'] : null;

    $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
    $upd->execute([(int)$user['id']]);

    if ($rememberMe) {
        issueRememberMeCookie($pdo, (int)$user['id']);
    }
}

function logoutUser(?PDO $pdo = null): void
{
    if ($pdo instanceof PDO && !empty($_COOKIE['HRMS_REMEMBER'])) {
        $parts = explode(':', (string)$_COOKIE['HRMS_REMEMBER'], 2);
        if (count($parts) === 2 && preg_match('/^[a-f0-9]{24}$/', $parts[0])) {
            try {
                $pdo->prepare('DELETE FROM user_remember_tokens WHERE selector = ?')->execute([$parts[0]]);
            } catch (Throwable $e) {
                // ignore
            }
        }
    }
    clearRememberMeCookie();

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken(?string $token = null): bool
{
    $submitted = $token ?? ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    return $submitted !== '' && $sessionToken !== '' && hash_equals($sessionToken, $submitted);
}

function requireCsrfPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method Not Allowed');
    }
    if (!verifyCsrfToken()) {
        http_response_code(403);
        $_SESSION['flash'][] = ['type' => 'danger', 'message' => 'Security token expired or invalid. Please submit the form again.'];
        $referer = $_SERVER['HTTP_REFERER'] ?? roleDashboardUrl($_SESSION['role'] ?? 'employee');
        header('Location: ' . $referer);
        exit;
    }
}
