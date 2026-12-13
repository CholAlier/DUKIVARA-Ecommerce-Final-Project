<?php

declare(strict_types=1);

/*
 * AI Contribution: 22%
 * Independent Contribution: 78%
 *
 * AI-assisted sections:
 * - Review of the placeholder values.
 *
 * Independently developed:
 * - The decision to ship an example configuration with no real secrets.
 * - The list of settings each environment must provide.
 */

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? $default;
    }
    return (string) $value;
};

$baseUrl = trim($env('DUKIVARA_BASE_URL'));
if ($baseUrl === '') {
    $detectedHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($detectedHost !== '') {
        $detectedScheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            ? 'https'
            : 'http';
        $detectedPath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        if ($detectedPath === '/' || $detectedPath === '.' || $detectedPath === '\\') {
            $detectedPath = '';
        }
        $baseUrl = $detectedScheme . '://' . $detectedHost . $detectedPath;
    }
}
$baseUrl = rtrim($baseUrl, '/');

return [
    'db' => [
        'host' => $env('DUKIVARA_DB_HOST', '127.0.0.1'),
        'port' => (int) $env('DUKIVARA_DB_PORT', '3306'),
        'name' => $env('DUKIVARA_DB_NAME', 'ecommerce_2026A_chol_thiong'),
        'user' => $env('DUKIVARA_DB_USER', 'root'),
        'pass' => $env('DUKIVARA_DB_PASS'),
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name' => 'DUKIVARA',
        'base_url' => $baseUrl,
        'timezone' => 'Africa/Accra',
        'currency' => 'GHS',
        'currency_label' => 'GHS',
        'session_name' => $env('DUKIVARA_SESSION_NAME', 'DUKIVARASESSID'),
        'environment' => $env('DUKIVARA_ENV', 'production'),
    ],
    'paystack' => [
        'secret_key' => $env('DUKIVARA_PAYSTACK_SECRET_KEY'),
        'public_key' => $env('DUKIVARA_PAYSTACK_PUBLIC_KEY'),
        'currency' => 'GHS',
        'callback_url' => $env('DUKIVARA_PAYSTACK_CALLBACK_URL', $baseUrl . '/index.php?r=paystack-callback'),
        'webhook_url' => $env('DUKIVARA_PAYSTACK_WEBHOOK_URL', $baseUrl . '/index.php?r=paystack-webhook'),
        'timeout' => (int) $env('DUKIVARA_PAYSTACK_TIMEOUT', '20'),
    ],
    'auth' => [
        'hash_key' => $env('DUKIVARA_AUTH_HASH_KEY'),
        'email_driver' => $env('DUKIVARA_EMAIL_DRIVER', 'disabled'),
        'smtp' => [
            'host' => $env('DUKIVARA_SMTP_HOST'),
            'port' => (int) $env('DUKIVARA_SMTP_PORT', '587'),
            'username' => $env('DUKIVARA_SMTP_USERNAME'),
            'password' => $env('DUKIVARA_SMTP_PASSWORD'),
            'encryption' => $env('DUKIVARA_SMTP_ENCRYPTION', 'tls'),
            'from' => $env('DUKIVARA_EMAIL_FROM'),
            'from_name' => $env('DUKIVARA_EMAIL_FROM_NAME', 'DUKIVARA'),
        ],
        'sms_driver' => $env('DUKIVARA_SMS_DRIVER', 'disabled'),
        'sms' => [
            'endpoint' => $env('DUKIVARA_SMS_ENDPOINT'),
            'token' => $env('DUKIVARA_SMS_TOKEN'),
            'sender_id' => $env('DUKIVARA_SMS_SENDER_ID', 'DUKIVARA'),
            'timeout' => (int) $env('DUKIVARA_SMS_TIMEOUT', '10'),
        ],
    ],
];
