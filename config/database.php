<?php
/**
 * Database Configuration & PDO Connection
 * Forest Luxe HRMS
 */

declare(strict_types=1);

define('DB_HOST', getenv('HRMS_DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('HRMS_DB_PORT') ?: '3306');
define('DB_NAME', getenv('HRMS_DB_NAME') ?: 'hrms_db');
define('DB_USER', getenv('HRMS_DB_USER') ?: 'root');
define('DB_PASS', getenv('HRMS_DB_PASS') !== false ? getenv('HRMS_DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

/**
 * Returns a singleton PDO instance connected to MariaDB.
 */
function getDBConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        return $pdo;
    } catch (PDOException $e) {
        error_log('HRMS Database Connection Error: ' . $e->getMessage());

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "Database connection failed. Please verify MariaDB is running and config/database.php settings are correct.\n");
            exit(1);
        }

        http_response_code(503);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Service Unavailable - HRMS</title>'
            . '<style>body{font-family:Segoe UI,system-ui,sans-serif;background:#1F2A1F;color:#F5F4EF;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;}'
            . '.box{max-width:520px;background:#0B0F0D;border:1px solid #B08D57;border-radius:14px;padding:32px;box-shadow:0 20px 45px rgba(0,0,0,0.4);}'
            . 'h1{color:#D9C7A3;margin-top:0;font-size:1.5rem;}p{color:#F5F4EF;line-height:1.6;}code{color:#8CA98C;}</style></head>'
            . '<body><div class="box"><h1>Database Connection Unavailable</h1>'
            . '<p>The application could not connect to the MariaDB database right now. Please ensure Apache and MySQL/MariaDB are running in XAMPP, and that the <code>hrms_db</code> database has been imported.</p>'
            . '<p style="color:#8CA98C;font-size:0.9rem;margin-bottom:0;">Refer to <code>README.md</code> for setup and troubleshooting steps.</p></div></body></html>';
        exit;
    }
}
