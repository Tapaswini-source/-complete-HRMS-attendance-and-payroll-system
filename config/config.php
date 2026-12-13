<?php
/**
 * Application Configuration & Session Bootstrap
 * Forest Luxe HRMS
 */

declare(strict_types=1);

define('APP_NAME', 'Forest Luxe HRMS');
define('APP_ROOT', dirname(__DIR__));

// Detect base URL path dynamically so it works at http://localhost/hrms/ or custom virtual hosts
if (!defined('BASE_URL')) {
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: ''), '/') : '';
    $appRootNorm = rtrim(str_replace('\\', '/', realpath(APP_ROOT) ?: ''), '/');
    $isMatch = $docRoot !== '' && (
        DIRECTORY_SEPARATOR === '\\'
            ? stripos($appRootNorm, $docRoot) === 0
            : strpos($appRootNorm, $docRoot) === 0
    );
    if ($isMatch) {
        $relPath = substr($appRootNorm, strlen($docRoot));
        define('BASE_URL', rtrim($relPath, '/'));
    } else {
        define('BASE_URL', '/hrms');
    }
}

require_once __DIR__ . '/database.php';

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL !== '' ? BASE_URL . '/' : '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $savePath = session_save_path();
    if ($savePath === '' || !@is_dir($savePath) || !@is_writable($savePath)) {
        session_save_path(sys_get_temp_dir());
    }
    session_name('HRMS_SESSION');
    session_start();
}

$pdo = getDBConnection();

function getCompanySettings(PDO $pdo, bool $refresh = false): array
{
    static $settings = null;
    if ($settings !== null && !$refresh) {
        return $settings;
    }

    $defaults = [
        'id'                 => 1,
        'company_name'       => 'Verdant Luxe Enterprises',
        'company_email'      => 'hr@verdantluxe.local',
        'company_phone'      => '+1 (555) 234-8910',
        'company_address'    => '450 Emerald Canopy Boulevard, Suite 400',
        'company_logo'       => 'assets/images/logo.svg',
        'timezone'           => 'Asia/Kolkata',
        'currency_symbol'    => '$',
        'currency_code'      => 'USD',
        'work_hours_per_day' => 8.00,
        'half_day_hours'     => 4.00,
    ];

    try {
        $stmt = $pdo->query('SELECT * FROM company_settings ORDER BY id ASC LIMIT 1');
        $row = $stmt ? $stmt->fetch() : false;
        $settings = $row ? array_merge($defaults, $row) : $defaults;
    } catch (Throwable $e) {
        $settings = $defaults;
    }

    if (!empty($settings['timezone']) && in_array($settings['timezone'], timezone_identifiers_list(), true)) {
        date_default_timezone_set($settings['timezone']);
    } else {
        date_default_timezone_set('Asia/Kolkata');
    }

    return $settings;
}

$companySettings = getCompanySettings($pdo);
