<?php
/**
 * Secure SMTP Mail Configuration (PHPMailer)
 * Loads credentials securely from process environment variables, project .env,
 * or config/mail.local.php, falling back to non-secret DB metadata.
 * Passwords are NEVER exposed in frontend HTML/JS or error responses.
 */

declare(strict_types=1);

function loadHrmsEnvFile(?string $envPath = null): array
{
    $path = $envPath ?? (dirname(__DIR__) . '/.env');
    if (!is_file($path)) {
        return [];
    }

    $vars = [];
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [];
    }

    foreach ($lines as $rawLine) {
        $line = trim($rawLine);
        if ($line === '' || str_starts_with($line, '#') || str_starts_with($line, ';')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, 7));
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false || $eqPos === 0) {
            continue;
        }
        $key = trim(substr($line, 0, $eqPos));
        $val = trim(substr($line, $eqPos + 1));

        if ($val !== '') {
            $first = $val[0];
            $last = $val[strlen($val) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $val = substr($val, 1, -1);
            } else {
                // Strip inline comment if unquoted
                $hashPos = strpos($val, ' #');
                if ($hashPos !== false) {
                    $val = trim(substr($val, 0, $hashPos));
                }
            }
        }

        $vars[$key] = $val;
    }

    return $vars;
}

function getSmtpConfig(array $companySettings = []): array
{
    $envVars = loadHrmsEnvFile();
    $pick = static function (array $keys) use ($envVars): string {
        foreach ($keys as $k) {
            $proc = getenv($k);
            if ($proc !== false && trim((string)$proc) !== '') {
                return trim((string)$proc);
            }
            if (isset($envVars[$k]) && trim((string)$envVars[$k]) !== '') {
                return trim((string)$envVars[$k]);
            }
        }
        return '';
    };

    $localSecrets = [];
    $localFile = __DIR__ . '/mail.local.php';
    if (is_file($localFile)) {
        $loaded = require $localFile;
        if (is_array($loaded)) {
            $localSecrets = $loaded;
        }
    }

    $host = $pick(['HRMS_SMTP_HOST']) ?: trim((string)($localSecrets['host'] ?? ($companySettings['smtp_host'] ?? '')));
    $portRaw = $pick(['HRMS_SMTP_PORT']) ?: (string)($localSecrets['port'] ?? ($companySettings['smtp_port'] ?? 587));
    $port = (int)$portRaw;
    $encRaw = strtolower($pick(['HRMS_SMTP_ENCRYPTION']) ?: (string)($localSecrets['encryption'] ?? ($companySettings['smtp_encryption'] ?? 'tls')));
    $encryption = in_array($encRaw, ['tls', 'ssl', 'none'], true) ? $encRaw : 'tls';

    $username = $pick(['HRMS_SMTP_USERNAME', 'HRMS_SMTP_USER']) ?: trim((string)($localSecrets['username'] ?? ($companySettings['smtp_username'] ?? '')));
    $password = $pick(['HRMS_SMTP_PASS']) ?: (string)($localSecrets['password'] ?? '');

    $fromEmail = $pick(['HRMS_MAIL_FROM', 'HRMS_SMTP_FROM_EMAIL'])
        ?: trim((string)(($localSecrets['from_email'] ?? '') ?: (($companySettings['smtp_from_email'] ?? '') ?: ($companySettings['company_email'] ?? ''))));
    if ($fromEmail === '' && filter_var($username, FILTER_VALIDATE_EMAIL)) {
        $fromEmail = $username;
    }

    $fromName = $pick(['HRMS_MAIL_FROM_NAME', 'HRMS_SMTP_FROM_NAME'])
        ?: trim((string)(($localSecrets['from_name'] ?? '') ?: (($companySettings['smtp_from_name'] ?? '') ?: 'Verdant HRMS')));

    $source = 'database';
    if ($pick(['HRMS_SMTP_PASS']) !== '' || $pick(['HRMS_SMTP_USERNAME']) !== '') {
        $source = is_file(dirname(__DIR__) . '/.env') ? '.env / environment' : 'environment';
    } elseif (!empty($localSecrets['password']) || !empty($localSecrets['username'])) {
        $source = 'config/mail.local.php';
    }

    return [
        'host'       => $host,
        'port'       => $port,
        'encryption' => $encryption,
        'username'   => $username,
        'password'   => $password,
        'from_email' => $fromEmail,
        'from_name'  => $fromName !== '' ? $fromName : 'Verdant HRMS',
        'source'     => $source,
    ];
}

function validateSmtpConfiguration(array $smtp): array
{
    $missing = [];
    if (trim((string)($smtp['host'] ?? '')) === '') {
        $missing[] = 'SMTP Host (HRMS_SMTP_HOST)';
    }
    $port = (int)($smtp['port'] ?? 0);
    if ($port <= 0 || $port > 65535) {
        return [
            'ok'      => false,
            'missing' => ['SMTP Port'],
            'error'   => 'Invalid or missing SMTP port. Use 587 for TLS or 465 for SSL in .env or System Settings.',
        ];
    }
    if (trim((string)($smtp['username'] ?? '')) === '') {
        $missing[] = 'SMTP Username (HRMS_SMTP_USERNAME)';
    }
    if ((string)($smtp['password'] ?? '') === '') {
        $missing[] = 'SMTP Password / App Password (HRMS_SMTP_PASS)';
    }

    if (!empty($missing)) {
        if (count($missing) === 1) {
            return [
                'ok'      => false,
                'missing' => $missing,
                'error'   => $missing[0] . ' is missing. Configure it in your .env file or Admin System Settings.',
            ];
        }
        return [
            'ok'      => false,
            'missing' => $missing,
            'error'   => 'Missing required SMTP settings: ' . implode(', ', $missing) . '. Set them in .env or Admin System Settings.',
        ];
    }

    return ['ok' => true, 'missing' => [], 'error' => ''];
}

function redactSensitiveSmtpText(string $text, array $smtp): string
{
    $clean = $text;
    $secretCandidates = array_filter([
        (string)($smtp['password'] ?? ''),
        !empty($smtp['password']) ? base64_encode((string)$smtp['password']) : '',
    ], static fn(string $s): bool => $s !== '');

    if (!empty($secretCandidates)) {
        $clean = str_replace($secretCandidates, '[REDACTED]', $clean);
    }
    return trim($clean);
}
