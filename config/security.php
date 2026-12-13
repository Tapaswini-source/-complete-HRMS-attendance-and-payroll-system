<?php
/**
 * Server-Side Field Encryption & Masking Utilities
 * Used to protect sensitive bank account numbers at rest (AES-256-CBC).
 */

declare(strict_types=1);

function getEncryptionKeyBinary(): string
{
    $envKey = getenv('HRMS_ENC_KEY');
    if ($envKey !== false && $envKey !== '') {
        return hash('sha256', $envKey, true);
    }

    $keyFile = __DIR__ . '/security.key.php';
    if (is_file($keyFile)) {
        $loaded = require $keyFile;
        if (is_string($loaded) && $loaded !== '') {
            return hash('sha256', $loaded, true);
        }
    }

    $generated = bin2hex(random_bytes(32));
    @file_put_contents($keyFile, "<?php\nreturn " . var_export($generated, true) . ";\n", LOCK_EX);
    return hash('sha256', $generated, true);
}

function encryptSensitiveValue(string $plaintext): string
{
    $key = getEncryptionKeyBinary();
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) {
        throw new RuntimeException('Encryption failure.');
    }
    $mac = hash_hmac('sha256', $iv . $cipher, $key, true);
    return base64_encode($iv . $mac . $cipher);
}

function decryptSensitiveValue(?string $encoded): string
{
    if ($encoded === null || $encoded === '') {
        return '';
    }
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) <= 48) {
        return '';
    }
    $key = getEncryptionKeyBinary();
    $iv = substr($raw, 0, 16);
    $mac = substr($raw, 16, 32);
    $cipher = substr($raw, 48);
    $calcMac = hash_hmac('sha256', $iv . $cipher, $key, true);
    if (!hash_equals($mac, $calcMac)) {
        return '';
    }
    $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return $plain !== false ? $plain : '';
}

function maskTransactionReference(?string $ref): string
{
    $ref = trim((string)($ref ?? ''));
    if ($ref === '') {
        return '—';
    }
    $len = strlen($ref);
    if ($len <= 4) {
        return str_repeat('*', $len);
    }
    return str_repeat('*', max(4, $len - 4)) . substr($ref, -4);
}
