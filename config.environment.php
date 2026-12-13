<?php

declare(strict_types=1);

/*
 * AI Contribution: 24%
 * Independent Contribution: 76%
 *
 * AI-assisted sections:
 * - Review of the environment-variable lookups.
 *
 * Independently developed:
 * - The configuration structure and the decision to read secrets from the environment.
 * - The rule that no real secret is ever committed to the repository.
 */

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? $default;
    }
    return (string) $value;
};

$secrets = [];
$secretStore = $env('DUKIVARA_SECRET_STORE');
if ($secretStore !== '' && is_file($secretStore)) {
    $decoded = json_decode((string) file_get_contents($secretStore), true);
    if (is_array($decoded)) {
        $secrets = $decoded;
    }
}

$localConfig = [];
$localConfigFile = __DIR__ . '/config.local.php';
if (is_file($localConfigFile)) {
    $loadedLocalConfig = require $localConfigFile;
    if (is_array($loadedLocalConfig)) {
        $localConfig = $loadedLocalConfig;
    }
}

// A TLS-terminating reverse proxy or tunnel (e.g. cloudflared) forwards plain
// HTTP to the origin and advertises the original scheme via X-Forwarded-Proto.
// That header is client-controllable, so it is only trusted when the operator
// opts in — via DUKIVARA_TRUST_PROXY=1, or config.local.php -> app.trust_proxy
// — and the origin is reachable only through the proxy. Without it,
// $_SERVER['HTTPS'] remains the sole source of truth.
$trustProxy = filter_var($env('DUKIVARA_TRUST_PROXY', '0'), FILTER_VALIDATE_BOOLEAN);
if (array_key_exists('trust_proxy', $localConfig['app'] ?? [])) {
    $trustProxy = filter_var($localConfig['app']['trust_proxy'], FILTER_VALIDATE_BOOLEAN);
}
$requestIsHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
if (!$requestIsHttps && $trustProxy) {
    $forwardedProto = strtolower(trim(strtok((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), ',') ?: ''));
    $requestIsHttps = $forwardedProto === 'https';
}

$dbHost = $env('DUKIVARA_DB_HOST', '127.0.0.1');
$dbPort = (int) $env('DUKIVARA_DB_PORT', '3306');
$dbName = $env('DUKIVARA_DB_NAME', 'ecommerce_2026A_chol_thiong');
$dbCharset = 'utf8mb4';
$dbUser = $env('DUKIVARA_DB_USER', 'root');
$dbPass = $env('DUKIVARA_DB_PASS');
$authHashKey = $env('DUKIVARA_AUTH_HASH_KEY');
$paystackSecretKey = $env('DUKIVARA_PAYSTACK_SECRET_KEY');
$paystackPublicKey = $env('DUKIVARA_PAYSTACK_PUBLIC_KEY');
if (isset($secrets['db_user'])) {
    $dbUser = (string) $secrets['db_user'];
}
if (isset($secrets['db_pass'])) {
    $dbPass = (string) $secrets['db_pass'];
}
if (isset($secrets['auth_hash_key'])) {
    $authHashKey = (string) $secrets['auth_hash_key'];
}
if (isset($secrets['paystack_secret_key'])) {
    $paystackSecretKey = (string) $secrets['paystack_secret_key'];
}
if (isset($secrets['paystack_public_key'])) {
    $paystackPublicKey = (string) $secrets['paystack_public_key'];
}
if (isset($localConfig['paystack']['secret_key'])) {
    $paystackSecretKey = (string) $localConfig['paystack']['secret_key'];
}
if (isset($localConfig['paystack']['public_key'])) {
    $paystackPublicKey = (string) $localConfig['paystack']['public_key'];
}

// config.local.php is the environment-specific deployment file (git-ignored).
// Its database settings take precedence so the whole deployment can be
// configured from one place; environment variables and the secret store still
// act as defaults when the file is absent.
if (isset($localConfig['db']) && is_array($localConfig['db'])) {
    $localDb = $localConfig['db'];
    if (!empty($localDb['host'])) {
        $dbHost = (string) $localDb['host'];
    }
    if (!empty($localDb['port'])) {
        $dbPort = (int) $localDb['port'];
    }
    if (!empty($localDb['name'])) {
        $dbName = (string) $localDb['name'];
    }
    if (array_key_exists('user', $localDb) && $localDb['user'] !== '') {
        $dbUser = (string) $localDb['user'];
    }
    if (array_key_exists('pass', $localDb)) {
        $dbPass = (string) $localDb['pass'];
    }
    if (!empty($localDb['charset'])) {
        $dbCharset = (string) $localDb['charset'];
    }
}

// Resolve the public base URL. When DUKIVARA_BASE_URL is not set, derive it
// from the current request so the Paystack callback/webhook URLs always match
// the real host (including any non-standard port such as :442) and sub-folder
// the application is deployed under. The Host header is only trusted when it
// appears on an explicit allowlist, so a spoofed Host header cannot redirect a
// payment callback/webhook to an attacker-controlled domain. Add your own
// hosts through DUKIVARA_ALLOWED_HOSTS (comma separated) or
// config.local.php -> app.allowed_hosts. The localhost value is only a
// CLI/test fallback used when no trusted HTTP host is present.
$configuredBaseUrl = trim($env('DUKIVARA_BASE_URL'));
if ($configuredBaseUrl === '') {
    $allowedHostsRaw = trim((string) ($localConfig['app']['allowed_hosts'] ?? ''));
    if ($allowedHostsRaw === '') {
        $allowedHostsRaw = $env('DUKIVARA_ALLOWED_HOSTS', 'localhost,127.0.0.1,169.239.251.102:442');
    }
    $allowedHosts = array_values(array_filter(array_map(
        static fn (string $host): string => strtolower(trim($host)),
        preg_split('/[\s,]+/', $allowedHostsRaw) ?: []
    )));

    $detectedHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($detectedHost !== '' && in_array($detectedHost, $allowedHosts, true)) {
        $detectedScheme = $requestIsHttps ? 'https' : 'http';
        $detectedPath = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
        if ($detectedPath === '/' || $detectedPath === '.' || $detectedPath === '\\') {
            $detectedPath = '';
        }
        $configuredBaseUrl = $detectedScheme . '://' . $detectedHost . $detectedPath;
    } else {
        $configuredBaseUrl = 'http://localhost/fullshelf/public';
    }
}
$baseUrl = rtrim($configuredBaseUrl, '/');

$environment = strtolower(trim($env('DUKIVARA_ENV', 'production'))) === 'development'
    ? 'development'
    : 'production';
// config.local.php may pin the environment. Set it to 'development' to let the
// app run over plain http:// (e.g. an IP-based school server without TLS);
// 'production' keeps the HTTPS requirement enforced.
$localEnvironment = strtolower(trim((string) ($localConfig['app']['environment'] ?? '')));
if (in_array($localEnvironment, ['development', 'production'], true)) {
    $environment = $localEnvironment;
}

return [
    'db' => [
        'host' => $dbHost,
        'port' => $dbPort,
        'name' => $dbName,
        'user' => $dbUser,
        'pass' => $dbPass,
        'charset' => $dbCharset,
    ],
    'app' => [
        'name' => 'DUKIVARA',
        'base_url' => $baseUrl,
        'timezone' => 'Africa/Accra',
        'currency' => 'GHS',
        'currency_label' => 'GHS',
        'session_name' => $env('DUKIVARA_SESSION_NAME', 'DUKIVARASESSID'),
        'environment' => $environment,
        'request_is_https' => $requestIsHttps,
    ],
    'paystack' => [
        'secret_key' => $paystackSecretKey,
        'public_key' => $paystackPublicKey,
        'currency' => 'GHS',
        'callback_url' => $env('DUKIVARA_PAYSTACK_CALLBACK_URL', $baseUrl . '/index.php?r=paystack-callback'),
        'webhook_url' => $env('DUKIVARA_PAYSTACK_WEBHOOK_URL', $baseUrl . '/index.php?r=paystack-webhook'),
        'timeout' => max(5, min(60, (int) $env('DUKIVARA_PAYSTACK_TIMEOUT', '20'))),
    ],
    'security' => [
        'upload_scan_mode' => strtolower(trim($env('DUKIVARA_UPLOAD_SCAN_MODE', 'disabled'))),
        'clamav_binary' => trim($env('DUKIVARA_CLAMAV_BINARY', 'clamdscan')),
        'upload_scan_timeout' => max(5, min(120, (int) $env('DUKIVARA_UPLOAD_SCAN_TIMEOUT', '30'))),
    ],
    'auth' => [
        'hash_key' => $authHashKey,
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
