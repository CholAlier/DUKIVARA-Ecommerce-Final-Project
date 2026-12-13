<?php

declare(strict_types=1);

/*
 * AI Contribution: 38%
 * Independent Contribution: 62%
 *
 * AI-assisted sections:
 * - Review of the session, cookie and Content-Security-Policy settings I had written.
 * - Suggestions for the CSRF helper and the role-guard error paths.
 *
 * Independently developed:
 * - The bootstrap sequence: environment loading, timezone, error logging and constants.
 * - The security measures I decided to enforce (HTTPS gate, strict sessions, hardened cookies, CSP).
 * - The shared helpers (escaping, role checks, CSRF verification, auditing) used across the application.
 * - The self-contained error-page renderer used by the bootstrap guards.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', dirname(__DIR__) . '/storage/logs/php-error.log');
error_reporting(E_ALL);

$config = require __DIR__ . '/../config.environment.php';
$config['app']['environment'] = strtolower(trim((string)($config['app']['environment'] ?? 'production'))) === 'development'
    ? 'development'
    : 'production';
define('APP_NAME', $config['app']['name']);
define('APP_TAGLINE', 'Keep your shelves full.');
define('APP_REGION', 'Ghana');
define('CURRENCY_CODE', strtoupper((string)($config['app']['currency'] ?? 'GHS')));
define('CURRENCY_LABEL', (string)($config['app']['currency_label'] ?? 'GHS'));
define('APP_TIMEZONE', (string)($config['app']['timezone'] ?? 'Africa/Accra'));
date_default_timezone_set(APP_TIMEZONE);

/**
 * Render a finished, app-styled error page.
 *
 * Bootstrap guards (HTTPS gate, session/CSRF, access control, database) must be
 * able to stop a request before the front controller's layout helpers exist, so
 * this helper is intentionally self-contained. It emits no inline styles or
 * scripts, so it still renders under the strict Content-Security-Policy
 * (style-src/script-src 'self').
 */
if (!function_exists('render_error_page')) {
    function render_error_page(int $code, string $title, string $message, string $actionHref = '', string $actionLabel = ''): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=utf-8');
        }

        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        // Resolve the assets directory from the executing script so the page
        // renders correctly from the project root, a sub-directory install or
        // an aliased deployment path.
        $scriptDir = str_replace('\\', '/', (string) dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $assetBase = rtrim($scriptDir, '/') . '/assets/';
        if (!is_file(dirname(__DIR__) . '/public/assets/style.css')) {
            $assetBase = 'assets/';
        }

        $action = $actionHref !== ''
            ? '<a class="btn" href="' . $esc($actionHref) . '">' . $esc($actionLabel !== '' ? $actionLabel : 'Continue') . '</a>'
            : '';

        echo '<!doctype html><html lang="en"><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="theme-color" content="#123d30">'
            . '<title>' . $esc($title) . ' · ' . $esc(APP_NAME) . '</title>'
            . '<link rel="icon" href="' . $esc($assetBase) . 'dukivara-logo.png" type="image/png">'
            . '<link rel="stylesheet" href="' . $esc($assetBase) . 'style.css">'
            . '</head><body>'
            . '<main class="pub-wrap" id="main-content">'
            . '<div class="auth-wrap"><div class="card"><div class="empty-state">'
            . '<div class="icon" aria-hidden="true">' . $esc((string) $code) . '</div>'
            . '<h1>' . $esc($title) . '</h1>'
            . '<p>' . $esc($message) . '</p>'
            . ($action !== '' ? '<p>' . $action . '</p>' : '')
            . '</div></div></div>'
            . '</main></body></html>';
    }
}

if (!function_exists('abort_request')) {
    function abort_request(int $code, string $title, string $message, string $actionHref = '', string $actionLabel = ''): never
    {
        render_error_page($code, $title, $message, $actionHref, $actionLabel);
        exit;
    }
}

$isHttps = (bool) ($config['app']['request_is_https']
    ?? (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'));
if (($config['app']['environment'] ?? 'production') === 'production' && !$isHttps && PHP_SAPI !== 'cli') {
    http_response_code(426);
    header('Upgrade-Insecure-Requests: 1');
    render_error_page(
        426,
        'Secure connection required',
        'DUKIVARA must be served over HTTPS in production. Configure a trusted TLS reverse proxy and reload this page.'
    );
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Reject client-supplied session identifiers that the server never issued.
    // This prevents session fixation: an attacker cannot pin a known PHPSESSID
    // onto a victim because uninitialised ids are discarded and regenerated.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    // Use a project-local session store when available. The system session path
    // is not writable on every host, which would silently break every POST form
    // (login, cart, checkout) because CSRF tokens could never be persisted.
    $localSessionPath = dirname(__DIR__) . '/storage/sessions';
    if (!is_dir($localSessionPath)) {
        @mkdir($localSessionPath, 0775, true);
    }
    if (is_dir($localSessionPath) && is_writable($localSessionPath)) {
        session_save_path($localSessionPath);
    }
    session_name($config['app']['session_name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header(
    "Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; "
    . "script-src 'self'; form-action 'self' https://checkout.paystack.com; frame-ancestors 'none'; base-uri 'self'; object-src 'none'"
);

if ($isHttps) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// ── Database connection ──────────────────────────────────────────────────────
if (!isset($pdo)) {
    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['db']['host'],
            $config['db']['port'],
            $config['db']['name'],
            $config['db']['charset']
        );
        $pdo = new PDO(
            $dsn,
            $config['db']['user'],
            $config['db']['pass'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    } catch (Throwable $e) {
        error_log($e->getMessage());
        abort_request(
            500,
            'Service unavailable',
            'The service is temporarily unavailable. Please try again shortly.'
        );
    }
}

if ($pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    // Africa/Accra is UTC+0 year-round; an offset avoids requiring MySQL timezone tables.
    $pdo->exec("SET time_zone = '+00:00'");
}

// ── Load services ─────────────────────────────────────────────────────────────
if (!class_exists('OrderService')) {
    require_once __DIR__ . '/Services/OrderService.php';
}
if (!class_exists('PaystackService')) {
    require_once __DIR__ . '/Services/PaystackService.php';
}
if (!class_exists('PhoneNumber')) {
    require_once __DIR__ . '/Core/PhoneNumber.php';
}
if (!class_exists('PasswordPolicy')) {
    require_once __DIR__ . '/Core/PasswordPolicy.php';
}
if (!interface_exists('EmailTransport')) {
    require_once __DIR__ . '/Contracts/EmailTransport.php';
}
if (!interface_exists('SmsTransport')) {
    require_once __DIR__ . '/Contracts/SmsTransport.php';
}
foreach ([
    'Services/Transports/DisabledEmailTransport.php',
    'Services/Transports/DisabledSmsTransport.php',
    'Services/Transports/SmtpEmailTransport.php',
    'Services/Transports/HttpSmsTransport.php',
    'Services/TransportFactory.php',
    'Services/AuthNotifier.php',
    'Services/RateLimiter.php',
    'Services/AccountService.php',
    'Services/ContactVerificationService.php',
] as $authService) {
    require_once __DIR__ . '/' . $authService;
}
require_once __DIR__ . '/Services/ManagementService.php';
require_once __DIR__ . '/Services/DeliveryReceiptService.php';
require_once __DIR__ . '/Services/CommissionService.php';
require_once __DIR__ . '/Services/GuestCheckoutService.php';
require_once __DIR__ . '/Services/UploadScanner.php';

// ── Core helpers (guard against double-include) ───────────────────────────────
if (!function_exists('db')) {
    function db(): PDO
    {
        global $pdo;
        return $pdo;
    }
}

if (!function_exists('h')) {
    function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('money')) {
    function money(mixed $amount): string
    {
        return CURRENCY_CODE . ' ' . number_format((float) $amount, 2);
    }
}

if (!function_exists('user')) {
    function user(): ?array
    {
        static $loaded  = false;
        static $current = null;

        if ($loaded) {
            return $current;
        }

        $loaded      = true;
        $sessionUser = $_SESSION['user'] ?? null;

        if (!$sessionUser || empty($sessionUser['id'])) {
            return null;
        }

        $stmt = db()->prepare('SELECT * FROM fp_users WHERE id=? LIMIT 1');
        $stmt->execute([(int) $sessionUser['id']]);
        $fresh = $stmt->fetch();

        if (!$fresh
            || !in_array($fresh['role'], ['shop', 'wholesaler', 'admin'], true)
            || in_array($fresh['status'], ['disabled', 'suspended', 'rejected'], true)) {
            unset($_SESSION['user'], $_SESSION['auth_version']);
            $current = null;
            return null;
        }

        $currentVersion = (int)($fresh['session_version'] ?? 1);
        if (!isset($_SESSION['auth_version']) || (int)$_SESSION['auth_version'] !== $currentVersion) {
            unset($_SESSION['user'], $_SESSION['auth_version']);
            $current = null;
            return null;
        }
        $_SESSION['user'] = $fresh;
        $current          = $fresh;
        return $current;
    }
}

if (!function_exists('csrf')) {
    function csrf(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }
}

if (!function_exists('verify_csrf')) {
    function verify_csrf(): void
    {
        if (($_GET['r'] ?? '') === 'paystack-webhook') {
            return;
        }
        if (
            $_SERVER['REQUEST_METHOD'] === 'POST'
            && (!is_string($_POST['_csrf'] ?? null) || !hash_equals(csrf(), $_POST['_csrf']))
        ) {
            abort_request(
                419,
                'Session expired',
                'Your session token expired. Refresh and try again.',
                '?r=home',
                'Go home'
            );
        }
    }
}

if (!function_exists('flash')) {
    function flash(string $message, string $type = 'info'): void
    {
        $_SESSION['_flash'] = ['message' => $message, 'type' => $type];
    }
}

if (!function_exists('go')) {
    function go(string $path): never
    {
        $parts = explode('&', $path, 2);
        $url   = '?r=' . rawurlencode($parts[0]);
        if (isset($parts[1])) {
            $url .= '&' . $parts[1];
        }
        header('Location: ' . $url);
        exit;
    }
}

if (!function_exists('require_login')) {
    function require_login(): array
    {
        $u = user();
        if (!$u) {
            go('login');
        }
        return $u;
    }
}

if (!function_exists('require_role')) {
    function require_role(array $roles): array
    {
        $u = require_login();
        if (!in_array($u['role'], ['shop', 'wholesaler', 'admin'], true)
            || !in_array($u['role'], $roles, true)
            || ($u['role'] === 'admin' && $u['status'] !== 'verified')) {
            abort_request(
                403,
                'Access denied',
                'Your account does not have access to this page. Sign in with an account that has permission, or return to your dashboard.',
                '?r=dashboard',
                'Go to dashboard'
            );
        }
        return $u;
    }
}

if (!function_exists('audit')) {
    function audit(
        string $action,
        string $entity = '',
        ?int   $id     = null,
        string $details = ''
    ): void {
        $stmt = db()->prepare(
            'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) '
            . 'VALUES(?,?,?,?,?,?)'
        );
        $stmt->execute([
            user()['id'] ?? null,
            $action,
            $entity,
            $id,
            $details,
            $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
    }
}

if (!function_exists('setting')) {
    function setting(string $key, string $default = ''): string
    {
        $stmt = db()->prepare('SELECT setting_value FROM fp_settings WHERE setting_key=?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string)$value;
    }
}

if (!function_exists('cart_id')) {
    function cart_id(int $shop): int
    {
        db()->prepare('INSERT IGNORE INTO fp_carts(shop_id) VALUES(?)')->execute([$shop]);
        $stmt = db()->prepare('SELECT id FROM fp_carts WHERE shop_id=?');
        $stmt->execute([$shop]);
        return (int) $stmt->fetchColumn();
    }
}

if (!function_exists('notify_user')) {
    function notify_user(int $userId, string $title, string $message, ?string $link = null): void
    {
        $stmt = db()->prepare(
            'INSERT INTO fp_notifications(user_id,title,message,link) VALUES(?,?,?,?)'
        );
        $stmt->execute([$userId, $title, $message, $link]);
    }
}

if (!function_exists('notify_once')) {
    function notify_once(
        int $userId,
        string $title,
        string $message,
        ?string $link = null,
        string $eventKey = ''
    ): void {
        if ($eventKey === '') {
            notify_user($userId, $title, $message, $link);
            return;
        }
        $eventKey = 'user:' . $userId . ':' . mb_substr($eventKey, 0, 150, 'UTF-8');
        if (DeliveryReceiptService::schemaAvailable(db())) {
            db()->prepare(
                'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)'
            )->execute([$userId, $title, mb_substr($message, 0, 500, 'UTF-8'), $link, $eventKey]);
            return;
        }
        notify_user($userId, $title, $message, $link);
    }
}

if (!function_exists('auth_hash_key')) {
    function auth_hash_key(): string
    {
        global $config;
        $configured = trim((string)($config['auth']['hash_key'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }
        return hash_hmac(
            'sha256',
            'dukivara-auth-v1',
            (string)$config['db']['pass'] . '|' . (string)$config['db']['name'] . '|' . APP_NAME
        );
    }
}

if (!function_exists('auth_notifier')) {
    function auth_notifier(): AuthNotifier
    {
        global $config;
        static $notifier = null;
        return $notifier ??= new AuthNotifier($config);
    }
}

if (!function_exists('rate_limiter')) {
    function rate_limiter(): RateLimiter
    {
        static $limiter = null;
        return $limiter ??= new RateLimiter(db(), auth_hash_key());
    }
}

if (!function_exists('account_service')) {
    function account_service(): AccountService
    {
        static $service = null;
        return $service ??= new AccountService(db(), auth_notifier());
    }
}

if (!function_exists('contact_verification_service')) {
    function contact_verification_service(): ContactVerificationService
    {
        static $service = null;
        return $service ??= new ContactVerificationService(db(), auth_notifier(), rate_limiter(), auth_hash_key());
    }
}

if (!function_exists('delivery_receipt_service')) {
    function delivery_receipt_service(): DeliveryReceiptService
    {
        static $service = null;
        return $service ??= new DeliveryReceiptService(db(), rate_limiter());
    }
}

if (!function_exists('commission_service')) {
    function commission_service(): CommissionService
    {
        static $service = null;
        return $service ??= new CommissionService(db());
    }
}
