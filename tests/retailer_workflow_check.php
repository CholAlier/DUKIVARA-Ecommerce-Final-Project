<?php

declare(strict_types=1);

/*
 * AI Contribution: 30%
 * Independent Contribution: 70%
 *
 * AI-assisted sections:
 * - Help structuring some of the longer assertion suites.
 *
 * Independently developed:
 * - The decision to verify the application with a standalone test suite.
 * - The scenarios each test covers, written from my own understanding of the code.
 * - Running the suites myself and acting on the failures.
 *
 * This declaration is shared by the DUKIVARA test scripts.
 */

/**
 * Database-backed retailer workflow regression check.
 *
 * This test is opt-in because it creates disposable records and exercises the
 * local HTTP application. Run with the same environment as Apache, for example:
 *
 *   $env:DUKIVARA_SECRET_STORE='C:/Users/cholalier/.dukivara/local-secrets.json'
 *   $env:DUKIVARA_DB_USER='dukivara_app'
 *   $env:DUKIVARA_ENV='development'
 *   C:\xampp2\php\php.exe tests/retailer_workflow_check.php --run
 *
 * No Paystack request is made. Checkout negative paths must fail before order
 * creation, and every fixture is removed in foreign-key-safe order.
 */

$mode = 'run';
if (in_array('--prepare-live', $argv, true)) {
    $mode = 'prepare-live';
} elseif (in_array('--reset-live-password', $argv, true)) {
    $mode = 'reset-live-password';
} elseif (in_array('--cleanup-live', $argv, true)) {
    $mode = 'cleanup-live';
} elseif (in_array('--inspect-live', $argv, true)) {
    $mode = 'inspect-live';
} elseif (in_array('--viewport-live', $argv, true)) {
    $mode = 'viewport-live';
} elseif (!in_array('--run', $argv, true)) {
    $mode = '';
}
if (PHP_SAPI !== 'cli' || $mode === '') {
    fwrite(STDERR, "Refusing to modify the database without --run, --prepare-live, --reset-live-password, --inspect-live, --viewport-live or --cleanup-live on the CLI.\n");
    exit(2);
}

$root = dirname(__DIR__);
$runId = date('YmdHis') . '-' . bin2hex(random_bytes(3));
$prefix = 'RW' . strtoupper(str_replace('-', '', $runId));
$startedAt = date('Y-m-d H:i:s');
$pass = 0;
$fail = 0;
$dbReady = false;
$fixture = [
    'users' => [],
    'products' => [],
    'orders' => [],
    'order_items' => [],
    'category_id' => null,
];
$sessions = [];

function wf_check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        echo "  PASS  $label\n";
        $pass++;
        return;
    }
    $message = "  FAIL  $label" . ($detail !== '' ? " — $detail" : '');
    echo $message . "\n";
    fwrite(STDERR, $message . "\n");
    $fail++;
    throw new RuntimeException($label);
}

function wf_same(mixed $expected, mixed $actual, string $label): void
{
    wf_check($label, $expected === $actual, 'expected ' . var_export($expected, true)
        . ', got ' . var_export($actual, true));
}

function wf_contains(string $needle, string $body, string $label): void
{
    wf_check($label, str_contains($body, $needle), "missing: $needle");
}

function wf_not_contains(string $needle, string $body, string $label): void
{
    wf_check($label, !str_contains($body, $needle), "unexpected: $needle");
}

function wf_product_names(string $body): array
{
    preg_match_all('~<a class="product-name"[^>]*>(.*?)</a>~s', $body, $matches);
    return array_map(
        static fn(string $name): string => html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        $matches[1] ?? []
    );
}

function wf_expect_runtime(callable $callback, string $needle, string $label): void
{
    try {
        $callback();
    } catch (RuntimeException $e) {
        wf_check($label, str_contains($e->getMessage(), $needle), $e->getMessage());
        return;
    }
    wf_check($label, false, 'expected RuntimeException');
}

function wf_one(string $sql, array $args = []): ?array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $row = $stmt->fetch();
    return $row ?: null;
}

function wf_value(string $sql, array $args = []): mixed
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchColumn();
}

function wf_ids(string $sql, array $args = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function wf_exec(string $sql, array $args = []): int
{
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->rowCount();
}

function wf_delete_in(string $table, string $column, array $ids): void
{
    if (!$ids) {
        return;
    }
    if (!preg_match('/^[a-z_]+$/D', $table) || !preg_match('/^[a-z_]+$/D', $column)) {
        throw new LogicException('Unsafe cleanup identifier.');
    }
    $ids = array_values(array_unique($ids));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    db()->prepare("DELETE FROM `$table` WHERE `$column` IN ($placeholders)")->execute($ids);
}

function wf_count_in(string $table, string $column, array $ids): int
{
    if (!$ids) {
        return 0;
    }
    if (!preg_match('/^[a-z_]+$/D', $table) || !preg_match('/^[a-z_]+$/D', $column)) {
        throw new LogicException('Unsafe verification identifier.');
    }
    $ids = array_values(array_unique($ids));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return (int)wf_value("SELECT COUNT(*) FROM `$table` WHERE `$column` IN ($placeholders)", $ids);
}

function wf_new_session(string $name): array
{
    global $sessions;
    $cookie = tempnam(sys_get_temp_dir(), 'dukivara-workflow-');
    if ($cookie === false) {
        throw new RuntimeException('Could not create a cookie jar.');
    }
    $sessions[$name] = ['cookie' => $cookie, 'csrf' => '', 'logged_in' => false];
    return $sessions[$name];
}

function wf_resolve_local_location(string $location, string $currentUrl): string
{
    if (str_starts_with($location, '?')) {
        $parts = parse_url($currentUrl);
        return $parts['scheme'] . '://' . $parts['host'] . ($parts['path'] ?? '') . $location;
    }
    if (str_starts_with($location, '/')) {
        $parts = parse_url($currentUrl);
        return $parts['scheme'] . '://' . $parts['host'] . $location;
    }
    $parts = parse_url($currentUrl);
    $directory = rtrim(str_replace('\\', '/', dirname($parts['path'] ?? '/')), '/');
    return $parts['scheme'] . '://' . $parts['host'] . $directory . '/' . $location;
}

function wf_request(array &$session, string $route, array $post = []): array
{
    global $baseUrl;
    $url = $baseUrl . '?r=' . ltrim($route, '?');
    $currentPost = $post;

    for ($redirect = 0; $redirect < 6; $redirect++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_COOKIEJAR => $session['cookie'],
            CURLOPT_COOKIEFILE => $session['cookie'],
            CURLOPT_USERAGENT => 'DUKIVARA-Workflow-Regression/1.0',
        ]);
        if ($currentPost !== []) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($currentPost));
        } else {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP request failed for $route: $error");
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        if (in_array($status, [301, 302, 303, 307, 308], true)
            && preg_match('/^Location:\s*(.+)$/mi', $headers, $match)) {
            $next = wf_resolve_local_location(trim($match[1]), $url);
            $host = strtolower((string)(parse_url($next, PHP_URL_HOST) ?? ''));
            if (!in_array($host, ['localhost', '127.0.0.1'], true)) {
                throw new RuntimeException("Refusing external redirect during automated checkout test: $host");
            }
            $url = $next;
            $currentPost = [];
            continue;
        }

        return ['status' => $status, 'body' => $body, 'url' => $url];
    }

    throw new RuntimeException("Too many redirects for $route");
}

function wf_csrf_from(string $body): string
{
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $body, $match) !== 1) {
        throw new RuntimeException('Could not find a CSRF token.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function wf_login(string $name, string $email, string $password): array
{
    $session = wf_new_session($name);
    $page = wf_request($session, 'login');
    wf_same(200, $page['status'], "$name login form is available");
    $session['csrf'] = wf_csrf_from($page['body']);
    $result = wf_request($session, 'login', [
        '_csrf' => $session['csrf'],
        'email' => $email,
        'password' => $password,
    ]);
    $loggedIn = str_contains($result['body'], 'action="?r=logout"');
    if (!$loggedIn) {
        $responseText = trim((string)preg_replace('/\s+/', ' ', strip_tags($result['body'])));
        wf_check("$name signs in through the real login route", false,
            'status ' . $result['status'] . '; URL ' . $result['url'] . '; response '
            . substr($responseText, 0, 600));
    }
    $session['csrf'] = wf_csrf_from($result['body']);
    $session['logged_in'] = true;
    return $session;
}

function wf_post(array &$session, string $route, array $data): array
{
    if ($session['csrf'] === '') {
        $page = wf_request($session, $route);
        $session['csrf'] = wf_csrf_from($page['body']);
    }
    return wf_request($session, $route, ['_csrf' => $session['csrf']] + $data);
}

function wf_logout(array &$session): void
{
    if (!$session['logged_in']) {
        return;
    }
    try {
        wf_post($session, 'logout', []);
    } catch (Throwable $e) {
        error_log('Workflow test logout failed: ' . $e->getMessage());
    }
    $session['logged_in'] = false;
}

function wf_phone(string $key): string
{
    return '+23324' . random_int(1000000, 9999999);
}

function wf_insert_user(
    string $role,
    string $key,
    string $status,
    string $passwordHash,
    ?int $wholesalerId = null,
    string $area = 'Workflow Location'
): array {
    global $fixture, $runId;
    $phone = wf_phone($key);
    $email = strtolower('workflow.' . $runId . '.' . $key . '@example.com');
    $business = 'Workflow ' . ucfirst($key) . ' ' . substr($runId, -6);
    db()->prepare(
        "INSERT INTO fp_users(role,wholesaler_id,name,phone,phone_e164,email,phone_verified_at,email_verified_at,
                           password_hash,business_name,business_type,state,town,area,landmark,status,session_version)
         VALUES(?,?,?,?,?,?,NOW(),NOW(),?,?,?,?,?,?,?,?,1)"
    )->execute([
        $role,
        $wholesalerId,
        $business,
        $phone,
        $phone,
        $email,
        $passwordHash,
        $business,
        $role === 'shop' ? 'Retail shop' : 'Wholesale',
        'Test State',
        'Test Town',
        $area,
        'Isolated workflow fixture',
        $status,
    ]);
    $id = (int)db()->lastInsertId();
    $fixture['users'][] = $id;
    return ['id' => $id, 'role' => $role, 'status' => $status, 'email' => $email,
        'phone' => $phone, 'area' => $area, 'business_name' => $business];
}

function wf_insert_product(int $wholesalerId, string $name, float $price, int $moq, int $stock, bool $active, ?int $categoryId): int
{
    global $fixture, $runId, $brand, $description, $existingImage;
    db()->prepare(
        'INSERT INTO fp_products(wholesaler_id,category_id,name,brand,description,unit,price,min_order_qty,stock_qty,image,active)
         VALUES(?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $wholesalerId,
        $categoryId,
        $name,
        $brand,
        $description,
        'bag',
        $price,
        $moq,
        $stock,
        $existingImage,
        $active ? 1 : 0,
    ]);
    $id = (int)db()->lastInsertId();
    $fixture['products'][] = $id;
    return $id;
}

function wf_insert_order(
    int $shopId,
    int $productId,
    string $status,
    string $paymentStatus,
    string $createdAt,
    ?string $deliveredAt,
    ?string $checkoutGroup = null
): array {
    global $fixture, $runId;
    $product = wf_one('SELECT * FROM fp_products WHERE id=?', [$productId]);
    $shop = wf_one('SELECT * FROM fp_users WHERE id=?', [$shopId]);
    if (!$product || !$shop) {
        throw new LogicException('Missing order fixture parent.');
    }
    $quantity = 1;
    $lineTotal = (float)$product['price'] * $quantity;
    $group = $checkoutGroup ?? bin2hex(random_bytes(16));
    $number = 'RW-' . substr($runId, -10) . '-' . str_pad((string)(count($fixture['orders']) + 1), 2, '0', STR_PAD_LEFT);
    db()->prepare(
        "INSERT INTO fp_orders(checkout_group,order_number,shop_id,wholesaler_id,subtotal,delivery_fee,total,
                            commission_amount,state,town,area,landmark,contact_phone,
                            status,payment_method,payment_status,created_at,delivered_at)
         VALUES(?,?,?,?,?,0,?,0,?,?,?,?,?,?, 'paystack',?,?,?)"
    )->execute([
        $group,
        $number,
        $shopId,
        (int)$product['wholesaler_id'],
        $lineTotal,
        $lineTotal,
        $shop['state'],
        $shop['town'],
        $shop['area'],
        'Isolated workflow order',
        $shop['phone'],
        $status,
        $paymentStatus,
        $createdAt,
        $deliveredAt,
    ]);
    $orderId = (int)db()->lastInsertId();
    $fixture['orders'][] = $orderId;
    db()->prepare(
        'INSERT INTO fp_order_items(order_id,product_id,product_name,unit,unit_price,quantity,line_total)
         VALUES(?,?,?,?,?,?,?)'
    )->execute([$orderId, $productId, $product['name'], $product['unit'], $product['price'], $quantity, $lineTotal]);
    $itemId = (int)db()->lastInsertId();
    $fixture['order_items'][] = $itemId;
    db()->prepare(
        'INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason,created_at)
         VALUES(?,?,NULL,\'pending_payment\',\'Workflow fixture\',?)'
    )->execute([$orderId, $shopId, $createdAt]);
    if ($status !== 'pending_payment') {
        db()->prepare(
            'INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason,created_at)
             VALUES(?,?,\'pending_payment\',?,\'Workflow fixture\',?)'
        )->execute([$orderId, $shopId, $status, $deliveredAt ?? $createdAt]);
    }
    return ['order_id' => $orderId, 'order_item_id' => $itemId, 'order_number' => $number, 'checkout_group' => $group];
}

function wf_cart_item(int $shopId, int $productId): ?array
{
    return wf_one(
        'SELECT ci.id,ci.quantity,c.shop_id FROM fp_cart_items ci JOIN fp_carts c ON c.id=ci.cart_id
         WHERE c.shop_id=? AND ci.product_id=?',
        [$shopId, $productId]
    );
}

function wf_order_count(int $shopId): int
{
    return (int)wf_value('SELECT COUNT(*) FROM fp_orders WHERE shop_id=?', [$shopId]);
}

function wf_checkout_data(string $phone = '0241234567', string $method = 'paystack'): array
{
    return [
        'payment_method' => $method,
        'contact_phone' => $phone,
        'notes' => 'Automated negative checkout check',
    ];
}

function wf_cleanup(array $fixture, array $sessions): void
{
    foreach ($sessions as &$session) {
        wf_logout($session);
    }
    unset($session);

    $userIds = $fixture['users'];
    $productIds = $fixture['products'];
    $orderIds = $fixture['orders'];

    wf_delete_in('fp_notifications', 'user_id', $userIds);
    wf_delete_in('fp_audit_logs', 'user_id', $userIds);
    wf_delete_in('fp_payment_submissions', 'order_id', $orderIds);
    wf_delete_in('fp_refunds', 'order_id', $orderIds);
    wf_delete_in('fp_paystack_transactions', 'shop_id', $userIds);
    wf_delete_in('fp_order_item_receipts', 'order_id', $orderIds);
    wf_delete_in('fp_order_receipt_confirmations', 'order_id', $orderIds);
    wf_delete_in('fp_order_status_history', 'order_id', $orderIds);
    wf_delete_in('fp_inventory_movements', 'product_id', $productIds);
    wf_delete_in('fp_order_items', 'order_id', $orderIds);
    wf_delete_in('fp_orders', 'id', $orderIds);
    wf_delete_in('fp_carts', 'shop_id', $userIds);
    wf_delete_in('fp_price_history', 'product_id', $productIds);
    wf_delete_in('fp_products', 'id', $productIds);
    if ($fixture['category_id'] !== null) {
        wf_delete_in('fp_categories', 'id', [$fixture['category_id']]);
    }

    $identifiers = [];
    foreach ($userIds as $id) {
        $identifiers[] = (string)$id;
    }
    if ($userIds) {
        $stmt = db()->prepare('SELECT email FROM fp_users WHERE id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')');
        $stmt->execute($userIds);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $identifiers[] = (string)$email;
        }
    }
    $hashes = array_map(static fn(string $identifier): string => rate_limiter()->identifierHash($identifier), $identifiers);
    wf_delete_in('fp_login_attempts', 'identifier_hash', $hashes);
    wf_delete_in('fp_users', 'id', $userIds);

    foreach ($sessions as $session) {
        if (is_file($session['cookie'])) {
            @unlink($session['cookie']);
        }
    }
}

function wf_verify_cleanup(array $fixture): bool
{
    $checks = [
        ['fp_users', 'id', $fixture['users']],
        ['fp_products', 'id', $fixture['products']],
        ['fp_orders', 'id', $fixture['orders']],
        ['fp_order_items', 'id', $fixture['order_items']],
        ['fp_categories', 'id', $fixture['category_id'] !== null ? [$fixture['category_id']] : []],
        ['fp_carts', 'shop_id', $fixture['users']],
    ];
    foreach ($checks as [$table, $column, $ids]) {
        if (wf_count_in($table, $column, $ids) !== 0) {
            return false;
        }
    }
    return true;
}

try {
    $config = require $root . '/config.environment.php';
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['db']['host'], $config['db']['port'], $config['db']['name'], $config['db']['charset']);
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/fullshelf/public/index.php';
    $_SERVER['SCRIPT_NAME'] = '/fullshelf/public/index.php';
    $_SERVER['HTTPS'] = '';
    require $root . '/app/dukivara_loader.php';
    $dbReady = true;
    $configuredBaseUrl = rtrim((string)($config['app']['base_url'] ?? 'http://localhost/fullshelf/public'), '/');
    $baseUrl = str_ends_with(strtolower($configuredBaseUrl), '/index.php')
        ? $configuredBaseUrl
        : $configuredBaseUrl . '/index.php';

    if ($mode === 'reset-live-password') {
        $stateFile = $argv[2] ?? '';
        $realStateFile = realpath($stateFile);
        $logsDir = realpath($root . '/storage/logs');
        if ($realStateFile === false || $logsDir === false
            || !str_starts_with($realStateFile, $logsDir . DIRECTORY_SEPARATOR)
            || !str_starts_with(basename($realStateFile), 'live-workflow-')) {
            throw new RuntimeException('A valid live workflow state file in storage/logs is required.');
        }
        $fixture = json_decode((string)file_get_contents($realStateFile), true);
        if (!is_array($fixture) || empty($fixture['accounts']['retailer']['id'])) {
            throw new RuntimeException('The live workflow state file is invalid.');
        }
        $retailerId = (int)$fixture['accounts']['retailer']['id'];
        $password = 'Viewport!' . bin2hex(random_bytes(9));
        $updated = wf_exec(
            'UPDATE fp_users SET password_hash=?, session_version=session_version+1 WHERE id=? AND role=\'shop\'',
            [password_hash($password, PASSWORD_DEFAULT), $retailerId]
        );
        if ($updated !== 1) {
            throw new RuntimeException('The disposable retailer account could not be reset.');
        }
        echo "LIVE_WORKFLOW_RETAILER_PASSWORD_RESET\n";
        echo 'retailer_id=' . $retailerId . "\n";
        echo 'password=' . $password . "\n";
        exit(0);
    }

    if ($mode === 'viewport-live') {
        $stateFile = $argv[2] ?? '';
        $password = $argv[3] ?? '';
        $realStateFile = realpath($stateFile);
        $logsDir = realpath($root . '/storage/logs');
        if ($realStateFile === false || $logsDir === false
            || !str_starts_with($realStateFile, $logsDir . DIRECTORY_SEPARATOR)
            || !str_starts_with(basename($realStateFile), 'live-workflow-')) {
            throw new RuntimeException('A valid live workflow state file in storage/logs is required.');
        }
        $fixture = json_decode((string)file_get_contents($realStateFile), true);
        if (!is_array($fixture) || empty($fixture['accounts']['retailer']['email'])
            || empty($fixture['products']) || $password === '') {
            throw new RuntimeException('The live workflow state file and retailer password are required.');
        }
        $livePrefix = 'RW' . strtoupper(str_replace('-', '', (string)$fixture['run_id']));
        $script = <<<'JS'
'use strict';
const { chromium } = require(process.env.WF_PLAYWRIGHT_MODULE);
const path = require('path');
const base = process.env.WF_BASE_URL;
const email = process.env.WF_EMAIL;
const password = process.env.WF_PASSWORD;
const productId = process.env.WF_PRODUCT_ID;
const productName = process.env.WF_PRODUCT_NAME;
const productQuery = process.env.WF_PRODUCT_QUERY;
const screenshotDir = process.env.WF_SCREENSHOT_DIR;
const viewports = [
  { name: 'desktop', width: 1440, height: 1000 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'mobile', width: 390, height: 844 },
];
async function noPageOverflow(page) {
  return page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
    noOverflow: document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1,
  }));
}
async function updateCartQuantity(page, quantity) {
  const input = page.locator('input[name="quantity"]');
  await input.fill(String(quantity));
  await page.locator('.cart-line-qty button[type="submit"]').click();
  await page.waitForLoadState('networkidle');
  return input.inputValue();
}
async function hitTest(page, selector) {
  return page.evaluate((sel) => {
    const element = document.querySelector(sel);
    if (!element) return { found: false };
    element.scrollIntoView({ block: 'center' });
    const rect = element.getBoundingClientRect();
    const x = rect.left + rect.width / 2;
    const y = rect.top + rect.height / 2;
    const hit = document.elementFromPoint(x, y);
    const nav = document.querySelector('.mobile-nav');
    const navStyle = nav ? getComputedStyle(nav) : null;
    const candidateNavRect = nav ? nav.getBoundingClientRect() : null;
    const navVisible = navStyle && candidateNavRect
      && navStyle.display !== 'none' && navStyle.visibility !== 'hidden'
      && candidateNavRect.width > 0 && candidateNavRect.height > 0;
    const navRect = navVisible ? candidateNavRect : null;
    return {
      found: true,
      rect: { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right },
      hitTag: hit ? hit.tagName : null,
      hitName: hit ? hit.getAttribute('name') : null,
      hitText: hit ? hit.textContent.trim().slice(0, 40) : null,
      directHit: hit === element || element.contains(hit),
      navTop: navRect ? navRect.top : null,
      clearOfNav: !navRect || rect.bottom <= navRect.top,
    };
  }, selector);
}
(async () => {
  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.WF_CHROME_PATH,
    args: ['--disable-dev-shm-usage'],
  });
  const context = await browser.newContext();
  const page = await context.newPage();
  const consoleErrors = [];
  page.on('console', (message) => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  const results = { viewports: [], consoleErrors };
  try {
    await page.goto(`${base}?r=login`, { waitUntil: 'networkidle' });
    await page.fill('#login-email', email);
    await page.fill('#login-password', password);
    await Promise.all([
      page.waitForURL(/r=dashboard/),
      page.locator('.signin-form button[type="submit"]').click(),
    ]);
    await page.goto(`${base}?r=product&id=${productId}`, { waitUntil: 'networkidle' });
    await page.fill('input[name="qty"]', '1');
    await Promise.all([
      page.waitForURL(/r=cart/),
      page.getByRole('button', { name: 'Add to cart', exact: true }).click(),
    ]);
    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      const entry = { name: viewport.name, width: viewport.width, height: viewport.height, screens: {} };
      await page.goto(`${base}?r=catalogue&q=${encodeURIComponent(productQuery)}`, { waitUntil: 'networkidle' });
      entry.screens.catalogue = await noPageOverflow(page);
      entry.screens.catalogue.productVisible = await page.getByText(productName, { exact: true }).isVisible();
      await page.screenshot({ path: path.join(screenshotDir, `viewport-${viewport.name}-catalogue.png`), fullPage: true });
      await page.goto(`${base}?r=product&id=${productId}`, { waitUntil: 'networkidle' });
      entry.screens.product = await noPageOverflow(page);
      await page.screenshot({ path: path.join(screenshotDir, `viewport-${viewport.name}-product.png`), fullPage: true });
      await page.goto(`${base}?r=cart`, { waitUntil: 'networkidle' });
      entry.screens.cart = await noPageOverflow(page);
      entry.screens.cart.quantity = await hitTest(page, 'input[name="quantity"]');
      entry.screens.cart.update = await hitTest(page, '.cart-line-qty button');
      entry.screens.cart.increasedTo = await updateCartQuantity(page, 2);
      entry.screens.cart.resetTo = await updateCartQuantity(page, 1);
      await page.screenshot({ path: path.join(screenshotDir, `viewport-${viewport.name}-cart.png`), fullPage: true });
      await page.goto(`${base}?r=checkout`, { waitUntil: 'networkidle' });
      entry.screens.checkout = await noPageOverflow(page);
      entry.screens.checkout.paystackButtonVisible = await page.getByRole('button', { name: 'Continue to Paystack' }).isVisible();
      await page.screenshot({ path: path.join(screenshotDir, `viewport-${viewport.name}-checkout.png`), fullPage: true });
      results.viewports.push(entry);
    }
  } catch (error) {
    results.error = error.stack || error.message;
    results.url = page.url();
    results.bodySnippet = (await page.locator('body').innerText()).slice(0, 1200);
  } finally {
    await browser.close();
  }
  console.log(JSON.stringify(results, null, 2));
  process.exit(results.error ? 1 : 0);
})();
JS;
        $nodePath = getenv('DUKIVARA_NODE_PATH') ?: 'C:/Program Files/nodejs/node.exe';
        $environment = array_merge(getenv(), [
            'WF_PLAYWRIGHT_MODULE' => getenv('DUKIVARA_PLAYWRIGHT_MODULE')
                ?: 'C:/Users/cholalier/AppData/Local/CapCut/Apps/9.6.0.4097/Resources/common_agent/browser/node_modules/playwright',
            'WF_CHROME_PATH' => getenv('DUKIVARA_CHROME_PATH') ?: 'C:/Program Files/Google/Chrome/Application/chrome.exe',
            'WF_BASE_URL' => $baseUrl,
            'WF_EMAIL' => (string)$fixture['accounts']['retailer']['email'],
            'WF_PASSWORD' => $password,
            'WF_PRODUCT_ID' => (string)$fixture['products'][0],
            'WF_PRODUCT_NAME' => $livePrefix . ' Live Product',
            'WF_PRODUCT_QUERY' => $livePrefix,
            'WF_SCREENSHOT_DIR' => $root . '/tests',
        ]);
        $process = proc_open([$nodePath], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $root, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the viewport browser check.');
        }
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        echo $stdout;
        if ($stderr !== '') {
            fwrite(STDERR, $stderr);
        }
        $results = json_decode($stdout, true);
        $reportFile = $logsDir . '/live-workflow-' . $fixture['run_id'] . '-viewport.json';
        if (file_put_contents($reportFile, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RuntimeException('Could not save the viewport results.');
        }
        $valid = $exitCode === 0 && is_array($results) && empty($results['error'])
            && empty($results['consoleErrors']) && count($results['viewports'] ?? []) === 3;
        foreach (($results['viewports'] ?? []) as $entry) {
            $screens = $entry['screens'] ?? [];
            $cart = $screens['cart'] ?? [];
            $valid = $valid && ($screens['catalogue']['noOverflow'] ?? false)
                && ($screens['catalogue']['productVisible'] ?? false)
                && ($screens['product']['noOverflow'] ?? false)
                && ($screens['cart']['noOverflow'] ?? false)
                && ($cart['quantity']['found'] ?? false) && ($cart['quantity']['directHit'] ?? false)
                && ($cart['quantity']['clearOfNav'] ?? false)
                && ($cart['update']['found'] ?? false) && ($cart['update']['directHit'] ?? false)
                && ($cart['update']['clearOfNav'] ?? false)
                && ($cart['increasedTo'] ?? '') === '2' && ($cart['resetTo'] ?? '') === '1'
                && ($screens['checkout']['noOverflow'] ?? false)
                && ($screens['checkout']['paystackButtonVisible'] ?? false);
        }
        if (!$valid) {
            fwrite(STDERR, "VIEWPORT_CHECKS_FAILED\n");
            exit(1);
        }
        $fixture['viewport_report'] = basename($reportFile);
        $fixture['viewport_checked_at'] = date('c');
        file_put_contents($realStateFile, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "VIEWPORT_CHECKS_PASSED\n";
        echo 'report_file=' . $reportFile . "\n";
        exit(0);
    }

    if ($mode === 'inspect-live') {
        $stateFile = $argv[2] ?? '';
        $realStateFile = realpath($stateFile);
        $logsDir = realpath($root . '/storage/logs');
        if ($realStateFile === false || $logsDir === false
            || !str_starts_with($realStateFile, $logsDir . DIRECTORY_SEPARATOR)
            || !str_starts_with(basename($realStateFile), 'live-workflow-')) {
            throw new RuntimeException('A valid live workflow state file in storage/logs is required.');
        }
        $fixture = json_decode((string)file_get_contents($realStateFile), true);
        if (!is_array($fixture) || empty($fixture['run_id']) || empty($fixture['users'])
            || empty($fixture['products']) || empty($fixture['accounts']['retailer']['id'])) {
            throw new RuntimeException('The live workflow state file is invalid.');
        }
        $retailerId = (int)$fixture['accounts']['retailer']['id'];
        $order = wf_one(
            'SELECT id,checkout_group,order_number,shop_id,wholesaler_id,subtotal,delivery_fee,total,
                    delivery_date,delivery_slot,contact_phone,status,payment_method,payment_status,created_at,delivered_at
             FROM fp_orders WHERE shop_id=? ORDER BY id DESC LIMIT 1',
            [$retailerId]
        );
        if (!$order) {
            throw new RuntimeException('No live workflow order was found.');
        }
        $orderId = (int)$order['id'];
        $itemsStmt = db()->prepare('SELECT id,product_id,product_name,unit_price,quantity,line_total FROM fp_order_items WHERE order_id=?');
        $itemsStmt->execute([$orderId]);
        $transaction = wf_one(
            'SELECT reference,checkout_group,shop_id,email,amount_minor,currency,status,provider_status,
                    authorization_url,verified_at,created_at,updated_at
             FROM fp_paystack_transactions WHERE shop_id=? ORDER BY id DESC LIMIT 1',
            [$retailerId]
        );
        $historyStmt = db()->prepare(
            'SELECT old_status,new_status,reason,changed_by,created_at FROM fp_order_status_history
             WHERE order_id=? ORDER BY id'
        );
        $historyStmt->execute([$orderId]);
        $product = wf_one('SELECT id,name,price,min_order_qty,stock_qty,active FROM fp_products WHERE id=?', [$fixture['products'][0]]);
        $history = $historyStmt->fetchAll();
        $statuses = array_column($history, 'new_status');
        $valid = $order['status'] === 'completed' && $order['payment_status'] === 'paid'
            && (float)$order['delivery_fee'] === 0.0 && (float)$order['total'] === 201.0
            && $order['delivery_date'] === null && $order['delivery_slot'] === null
            && $transaction !== null
            && $transaction['status'] === 'success' && $transaction['provider_status'] === 'success'
            && (int)$transaction['amount_minor'] === 20100 && $transaction['currency'] === 'GHS'
            && $transaction['email'] === $fixture['accounts']['retailer']['email']
            && $transaction['checkout_group'] === $order['checkout_group']
            && $statuses === ['pending_payment', 'confirmed', 'processing', 'ready_for_fulfilment', 'completed'];
        echo json_encode([
            'valid' => $valid,
            'configured_callback_url' => $config['paystack']['callback_url'],
            'order' => $order,
            'items' => $itemsStmt->fetchAll(),
            'paystack_transaction' => $transaction,
            'status_history' => $history,
            'product' => $product,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        exit($valid ? 0 : 1);
    }

    if ($mode === 'cleanup-live') {
        $stateFile = $argv[2] ?? '';
        $realStateFile = realpath($stateFile);
        $logsDir = realpath($root . '/storage/logs');
        if ($realStateFile === false || $logsDir === false
            || !str_starts_with($realStateFile, $logsDir . DIRECTORY_SEPARATOR)
            || !str_starts_with(basename($realStateFile), 'live-workflow-')) {
            throw new RuntimeException('A valid live workflow state file in storage/logs is required.');
        }
        $fixture = json_decode((string)file_get_contents($realStateFile), true);
        if (!is_array($fixture) || empty($fixture['run_id']) || empty($fixture['users'])
            || empty($fixture['products']) || empty($fixture['accounts']['retailer']['id'])) {
            throw new RuntimeException('The live workflow state file is invalid.');
        }
        $retailerId = (int)$fixture['accounts']['retailer']['id'];
        $fixture['orders'] = wf_ids('SELECT id FROM fp_orders WHERE shop_id=?', [$retailerId]);
        $orderCount = count($fixture['orders']);
        wf_cleanup($fixture, []);
        if (!wf_verify_cleanup($fixture)) {
            throw new RuntimeException('Live workflow cleanup verification failed.');
        }
        $fixture['cleaned_at'] = date('c');
        file_put_contents($realStateFile, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        echo "LIVE_WORKFLOW_FIXTURE_CLEANED\n";
        echo 'orders_removed=' . $orderCount . "\n";
        exit(0);
    }

    $password = 'Workflow!' . bin2hex(random_bytes(9));
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $brand = 'Workflow Brand ' . substr($runId, -6);
    $description = 'Isolated retailer workflow product ' . $runId;
    $existingImage = null;
    $image = wf_value("SELECT image FROM fp_products WHERE image IS NOT NULL AND image<>'' LIMIT 1");
    if (is_string($image) && $image !== '' && is_file($root . '/public/uploads/' . $image)) {
        $existingImage = $image;
    }

    if ($mode === 'prepare-live') {
        db()->prepare('INSERT INTO fp_categories(name,active) VALUES(?,1)')->execute(['Live Workflow ' . $runId]);
        $fixture['category_id'] = (int)db()->lastInsertId();
        $wholesaler = wf_insert_user('wholesaler', 'wholesaler', 'verified', $passwordHash);
        $retailer = wf_insert_user('shop', 'retailer', 'verified', $passwordHash);
        $admin = wf_insert_user('admin', 'admin', 'verified', $passwordHash);
        $fixture['accounts'] = [
            'wholesaler' => $wholesaler,
            'retailer' => $retailer,
            'admin' => $admin,
        ];
        $productId = wf_insert_product($wholesaler['id'], "$prefix Live Product", 100.50, 1, 25, true, $fixture['category_id']);
        $fixture['run_id'] = $runId;
        $stateFile = $root . '/storage/logs/live-workflow-' . $runId . '.json';
        if (file_put_contents($stateFile, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RuntimeException('Could not save the live workflow fixture state.');
        }
        echo "LIVE_WORKFLOW_FIXTURE_READY\n";
        echo 'run_id=' . $runId . "\n";
        echo 'state_file=' . $stateFile . "\n";
        echo 'password=' . $password . "\n";
        foreach ($fixture['accounts'] as $key => $account) {
            echo $key . '_email=' . $account['email'] . "\n";
        }
        echo 'product_id=' . $productId . "\n";
        echo 'product_name=' . "$prefix Live Product\n";
        exit(0);
    }

    echo "=== RETAILER WORKFLOW REGRESSION ($runId) ===\n";
    $paystackStatus = PaystackService::configurationStatus();
    wf_check('Paystack is configured in test mode without initiating a transaction',
        $paystackStatus['configured'] === true && $paystackStatus['mode'] === 'test'
            && $paystackStatus['currency'] === 'GHS' && $paystackStatus['callback_configured'] === true);

    db()->prepare('INSERT INTO fp_categories(name,active) VALUES(?,1)')->execute(['Workflow ' . $runId]);
    $fixture['category_id'] = (int)db()->lastInsertId();
    $wholesaler = wf_insert_user('wholesaler', 'wholesaler', 'verified', $passwordHash);
    $secondWholesaler = wf_insert_user('wholesaler', 'wholesaler-two', 'verified', $passwordHash);
    $unverifiedWholesaler = wf_insert_user('wholesaler', 'unverified', 'pending', $passwordHash);
    $shopA = wf_insert_user('shop', 'retailer-a', 'verified', $passwordHash);
    $shopB = wf_insert_user('shop', 'retailer-b', 'verified', $passwordHash, null, 'Workflow Elsewhere');
    $admin = wf_insert_user('admin', 'admin', 'verified', $passwordHash);

    $activeId = wf_insert_product($wholesaler['id'], "$prefix Active", 100.50, 3, 10, true, $fixture['category_id']);
    $inactiveId = wf_insert_product($wholesaler['id'], "$prefix Inactive", 90.00, 1, 10, false, $fixture['category_id']);
    $unverifiedId = wf_insert_product($unverifiedWholesaler['id'], "$prefix Unverified", 80.00, 1, 10, true, $fixture['category_id']);
    $otherId = wf_insert_product($wholesaler['id'], "$prefix Not Purchased", 50.00, 1, 5, true, $fixture['category_id']);
    $hyphenId = wf_insert_product($wholesaler['id'], "$prefix Alpha-Beta Stock", 120.00, 2, 8, true, $fixture['category_id']);

    $sessionA = wf_login('retailer-a', $shopA['email'], $password);
    $sessionB = wf_login('retailer-b', $shopB['email'], $password);

    $catalogue = wf_request($sessionA, 'catalogue&q=' . rawurlencode($prefix));
    wf_contains("$prefix Active", $catalogue['body'], 'Catalogue shows the active product from a verified wholesaler');
    wf_not_contains("$prefix Inactive", $catalogue['body'], 'Catalogue excludes inactive products');
    wf_not_contains("$prefix Unverified", $catalogue['body'], 'Catalogue excludes unverified wholesalers');
    wf_contains('name="qty" value="3"', $catalogue['body'], 'Catalogue card submits the product minimum quantity');
    wf_same(
        ["$prefix Active", "$prefix Alpha-Beta Stock", "$prefix Not Purchased"],
        wf_product_names($catalogue['body']),
        'Catalogue default name sort is deterministic'
    );

    $partial = wf_request($sessionA, 'catalogue&q=' . rawurlencode(strtolower($prefix . ' act')));
    wf_same(["$prefix Active"], wf_product_names($partial['body']), 'Search supports case-insensitive partial product names');
    $normalized = wf_request($sessionA, 'catalogue&q=' . rawurlencode(strtolower($prefix . ' alpha beta')));
    wf_same(["$prefix Alpha-Beta Stock"], wf_product_names($normalized['body']), 'Search normalizes hyphenated names and keyword order');
    $brandSearch = wf_request($sessionA, 'catalogue&q=' . rawurlencode(strtolower($brand)));
    wf_same(
        ["$prefix Active", "$prefix Alpha-Beta Stock", "$prefix Not Purchased"],
        wf_product_names($brandSearch['body']),
        'Search matches product brands case-insensitively'
    );
    $noMatch = wf_request($sessionA, 'catalogue&q=' . rawurlencode($prefix . ' does-not-exist'));
    wf_contains('No products matching', $noMatch['body'], 'Search shows a helpful no-results message');

    $categoryOnly = wf_request($sessionA, 'catalogue&cat=' . $fixture['category_id']);
    wf_same(
        ["$prefix Active", "$prefix Alpha-Beta Stock", "$prefix Not Purchased"],
        wf_product_names($categoryOnly['body']),
        'Category filter returns only products in that category'
    );
    $brandOnly = wf_request($sessionA, 'catalogue&brand=' . rawurlencode($brand));
    wf_same(
        ["$prefix Active", "$prefix Alpha-Beta Stock", "$prefix Not Purchased"],
        wf_product_names($brandOnly['body']),
        'Brand filter returns only products with that brand'
    );
    $filtered = wf_request($sessionA, 'catalogue&q=' . rawurlencode($prefix)
        . '&brand=' . rawurlencode($brand) . '&cat=' . $fixture['category_id'] . '&sort=price_asc');
    wf_same(
        ["$prefix Not Purchased", "$prefix Active", "$prefix Alpha-Beta Stock"],
        wf_product_names($filtered['body']),
        'Catalogue search, category, brand and price sort work together'
    );
    wf_contains('value="' . $fixture['category_id'] . '" selected', $filtered['body'], 'Applied category remains selected');
    wf_contains('value="' . $brand . '" selected', $filtered['body'], 'Applied brand remains selected');
    wf_contains('<input type="hidden" name="cat" value="' . $fixture['category_id'] . '">', $filtered['body'], 'Search form preserves the category filter');
    wf_contains('<input type="hidden" name="brand" value="' . $brand . '">', $filtered['body'], 'Search form preserves the brand filter');
    wf_contains('<input type="hidden" name="sort" value="price_asc">', $filtered['body'], 'Search form preserves the sort selection');
    wf_contains('catalogue_q=' . $prefix, $filtered['body'], 'Product links preserve the catalogue search context');

    $otherCategoryId = (int)wf_value('SELECT id FROM fp_categories WHERE id<>? AND active=1 ORDER BY id LIMIT 1', [$fixture['category_id']]);
    $mismatch = wf_request($sessionA, 'catalogue&q=' . rawurlencode($prefix)
        . '&brand=' . rawurlencode($brand) . '&cat=' . $otherCategoryId);
    wf_check('Combined filters reject products outside the selected category', wf_product_names($mismatch['body']) === []);

    $sortCases = [
        'name' => ["$prefix Active", "$prefix Alpha-Beta Stock", "$prefix Not Purchased"],
        'name_desc' => ["$prefix Not Purchased", "$prefix Alpha-Beta Stock", "$prefix Active"],
        'price_asc' => ["$prefix Not Purchased", "$prefix Active", "$prefix Alpha-Beta Stock"],
        'price_desc' => ["$prefix Alpha-Beta Stock", "$prefix Active", "$prefix Not Purchased"],
        'newest' => ["$prefix Alpha-Beta Stock", "$prefix Not Purchased", "$prefix Active"],
    ];
    foreach ($sortCases as $sortOption => $expectedNames) {
        $sorted = wf_request($sessionA, 'catalogue&q=' . rawurlencode($prefix) . '&sort=' . $sortOption);
        wf_same($expectedNames, wf_product_names($sorted['body']), 'Catalogue sorting works: ' . $sortOption);
    }

    $cleared = wf_request($sessionA, 'catalogue');
    wf_contains('>Clear filters</a>', $cleared['body'], 'Clear Filters is available with unfiltered results');
    wf_not_contains('name="q" value="' . $prefix . '"', $cleared['body'], 'Clear Filters resets the search query');
    wf_not_contains('value="' . $fixture['category_id'] . '" selected', $cleared['body'], 'Clear Filters resets the category');
    wf_not_contains('value="' . $brand . '" selected', $cleared['body'], 'Clear Filters resets the brand');
    wf_contains('value="name" selected', $cleared['body'], 'Clear Filters resets sorting to Name A-Z');

    $contextProduct = wf_request($sessionA, 'product&id=' . $activeId
        . '&catalogue_q=' . rawurlencode($prefix) . '&catalogue_cat=' . $fixture['category_id']
        . '&catalogue_brand=' . rawurlencode($brand) . '&catalogue_sort=price_desc');
    preg_match('~<a href="([^"]+)">Catalogue</a>~', $contextProduct['body'], $breadcrumbMatch);
    $breadcrumbParams = [];
    if (!empty($breadcrumbMatch[1])) {
        parse_str((string)parse_url(html_entity_decode($breadcrumbMatch[1], ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY), $breadcrumbParams);
    }
    wf_same('catalogue', $breadcrumbParams['r'] ?? null, 'Product breadcrumb targets the catalogue route');
    wf_same($prefix, $breadcrumbParams['q'] ?? null, 'Product breadcrumb restores the catalogue search');
    wf_same($fixture['category_id'], (int)($breadcrumbParams['cat'] ?? 0), 'Product breadcrumb restores the category filter');
    wf_same($brand, $breadcrumbParams['brand'] ?? null, 'Product breadcrumb restores the brand filter');
    wf_same('price_desc', $breadcrumbParams['sort'] ?? null, 'Product breadcrumb restores catalogue sorting');

    $elsewhere = wf_request($sessionB, 'catalogue&q=' . rawurlencode($prefix));
    wf_contains("$prefix Active", $elsewhere['body'], 'Catalogue does not restrict products by retailer location');
    wf_contains('Collection and transport are arranged directly', $elsewhere['body'],
        'Catalogue explains external collection and transport');
    $guestCatalogue = wf_new_session('guest-catalogue');
    $guestAdd = wf_post($guestCatalogue, 'add', ['product_id' => (string)$activeId, 'qty' => '3']);
    wf_contains('Sign in to purchase', $guestAdd['body'], 'Guest add-to-cart directs visitors to sign in or register');

    $product = wf_request($sessionA, 'product&id=' . $activeId);
    wf_contains("$prefix Active", $product['body'], 'Product detail shows the product name');
    wf_contains($brand, $product['body'], 'Product detail shows the brand');
    wf_contains($description, $product['body'], 'Product detail shows the description');
    wf_contains($wholesaler['business_name'], $product['body'], 'Product detail shows supplier information');
    wf_contains('Collection and transport', $product['body'], 'Product detail explains external collection and transport');
    wf_contains('DUKIVARA does not schedule delivery or charge delivery fees', $product['body'],
        'Product detail states that delivery scheduling and fees are outside DUKIVARA');
    wf_not_contains('Delivery coverage', $product['body'], 'Product detail has no delivery-zone coverage control');
    if ($existingImage !== null) {
        wf_contains('uploads/' . $existingImage, $product['body'], 'Product detail renders the product image');
    }
    wf_same(404, wf_request($sessionA, 'product&id=' . $inactiveId)['status'], 'Inactive product detail is unavailable');
    wf_same(404, wf_request($sessionA, 'product&id=' . $unverifiedId)['status'], 'Unverified wholesaler product detail is unavailable');

    $belowMoq = wf_post($sessionA, 'add', ['product_id' => (string)$activeId, 'qty' => '2']);
    wf_contains('Minimum order quantity', $belowMoq['body'], 'Add-to-cart rejects quantities below MOQ');
    wf_same(null, wf_cart_item($shopA['id'], $activeId), 'Rejected below-MOQ add does not persist');
    $aboveStock = wf_post($sessionA, 'add', ['product_id' => (string)$activeId, 'qty' => '11']);
    wf_contains('Only 10', $aboveStock['body'], 'Add-to-cart rejects quantities above stock');
    wf_same(null, wf_cart_item($shopA['id'], $activeId), 'Rejected above-stock add does not persist');
    $inactiveAdd = wf_post($sessionA, 'add', ['product_id' => (string)$inactiveId, 'qty' => '1']);
    wf_contains('Product unavailable', $inactiveAdd['body'], 'Add-to-cart rejects inactive products');
    $unverifiedAdd = wf_post($sessionA, 'add', ['product_id' => (string)$unverifiedId, 'qty' => '1']);
    wf_contains('Product unavailable', $unverifiedAdd['body'], 'Add-to-cart rejects unverified wholesalers');
    $elsewhereAdd = wf_post($sessionB, 'add', ['product_id' => (string)$activeId, 'qty' => '3']);
    wf_check('Add-to-cart is not restricted by retailer location', wf_cart_item($shopB['id'], $activeId) !== null);
    $elsewhereCartItem = wf_cart_item($shopB['id'], $activeId);
    wf_post($sessionB, 'remove', ['cart_item_id' => (string)($elsewhereCartItem['id'] ?? 0)]);

    $added = wf_post($sessionA, 'add', ['product_id' => (string)$activeId, 'qty' => '3']);
    wf_contains("$prefix Active", $added['body'], 'Valid add persists and renders the cart');
    $cartItem = wf_cart_item($shopA['id'], $activeId);
    wf_check('Valid add persists the exact MOQ quantity', $cartItem !== null && (int)$cartItem['quantity'] === 3);
    $cartItemId = (int)($cartItem['id'] ?? 0);
    $cart = wf_request($sessionA, 'cart');
    wf_contains('GHS 301.50', $cart['body'], 'Cart calculates the product subtotal');
    wf_contains('Delivery fee', $cart['body'], 'Cart shows that no delivery fee is charged');
    wf_contains('GHS 0.00', $cart['body'], 'Cart delivery fee is zero');
    wf_contains('GHS 301.50', $cart['body'], 'Cart total equals the product subtotal');
    wf_contains('arranged directly with each supplier outside DUKIVARA', $cart['body'],
        'Cart explains that transport is arranged outside DUKIVARA');

    $foreignUpdate = wf_post($sessionB, 'qty', ['cart_item_id' => (string)$cartItemId, 'quantity' => '4']);
    wf_contains('Cart item not found or no longer available', $foreignUpdate['body'], 'Quantity update is ownership-scoped');
    wf_same(3, (int)wf_value('SELECT quantity FROM fp_cart_items WHERE id=?', [$cartItemId]), 'Foreign quantity update leaves the cart unchanged');
    wf_post($sessionB, 'remove', ['cart_item_id' => (string)$cartItemId]);
    wf_same(3, (int)wf_value('SELECT quantity FROM fp_cart_items WHERE id=?', [$cartItemId]), 'Foreign removal leaves the cart unchanged');
    $lowUpdate = wf_post($sessionA, 'qty', ['cart_item_id' => (string)$cartItemId, 'quantity' => '2']);
    wf_contains('Minimum order quantity', $lowUpdate['body'], 'Quantity update rejects below-MOQ values');
    $highUpdate = wf_post($sessionA, 'qty', ['cart_item_id' => (string)$cartItemId, 'quantity' => '11']);
    wf_contains('Only 10', $highUpdate['body'], 'Quantity update rejects above-stock values');
    wf_post($sessionA, 'qty', ['cart_item_id' => (string)$cartItemId, 'quantity' => '5']);
    wf_same(5, (int)wf_value('SELECT quantity FROM fp_cart_items WHERE id=?', [$cartItemId]), 'Valid quantity update persists');
    $malformedRemove = wf_post($sessionA, 'remove', ['cart_item_id' => 'invalid']);
    wf_contains('Choose a valid cart item to remove.', $malformedRemove['body'], 'Cart removal rejects malformed item identifiers');
    wf_same(5, (int)wf_value('SELECT quantity FROM fp_cart_items WHERE id=?', [$cartItemId]), 'Malformed removal leaves the cart unchanged');
    wf_post($sessionA, 'remove', ['cart_item_id' => (string)$cartItemId]);
    wf_same(null, wf_cart_item($shopA['id'], $activeId), 'Owner removal deletes the cart item');
    wf_post($sessionA, 'add', ['product_id' => (string)$activeId, 'qty' => '3']);
    $cartItemId = (int)(wf_cart_item($shopA['id'], $activeId)['id'] ?? 0);

    $invalidPhone = wf_post($sessionA, 'checkout', wf_checkout_data('not-a-phone'));
    wf_contains('valid Ghana or legacy South Sudan contact phone', $invalidPhone['body'], 'Checkout rejects an invalid contact phone');
    wf_same(0, wf_order_count($shopA['id']), 'Invalid-phone checkout creates no order');
    wf_same(10, (int)wf_value('SELECT stock_qty FROM fp_products WHERE id=?', [$activeId]), 'Invalid-phone checkout does not deduct stock');
    $wrongMethod = wf_post($sessionA, 'checkout', wf_checkout_data('0241234567', 'cash'));
    wf_contains('Paystack is the only available payment method', $wrongMethod['body'], 'Checkout rejects non-Paystack payment methods');
    wf_same(0, wf_order_count($shopA['id']), 'Rejected payment method creates no order');

    wf_exec('UPDATE fp_products SET stock_qty=2 WHERE id=?', [$activeId]);
    $staleStock = wf_post($sessionA, 'checkout', wf_checkout_data());
    wf_same(0, wf_order_count($shopA['id']), 'Stale stock prevents checkout');
    wf_exec('UPDATE fp_products SET stock_qty=10 WHERE id=?', [$activeId]);
    wf_exec("UPDATE fp_users SET status='pending' WHERE id=?", [$shopA['id']]);
    $staleRetailer = wf_post($sessionA, 'checkout', wf_checkout_data());
    wf_same(0, wf_order_count($shopA['id']), 'Stale retailer verification prevents checkout');
    wf_exec("UPDATE fp_users SET status='verified' WHERE id=?", [$shopA['id']]);
    wf_exec('UPDATE fp_products SET price=125.75 WHERE id=?', [$activeId]);
    $freshCheckout = wf_request($sessionA, 'checkout');
    wf_contains('GHS 125.75', $freshCheckout['body'], 'Checkout preview uses the current database price');
    wf_contains('GHS 0.00', $freshCheckout['body'], 'Checkout preview keeps the delivery fee at zero');
    wf_not_contains('name="delivery_date"', $freshCheckout['body'], 'Checkout does not ask for a delivery date');
    wf_not_contains('name="delivery_slot"', $freshCheckout['body'], 'Checkout does not ask for a delivery slot');
    wf_not_contains('name="delivery_zone"', $freshCheckout['body'], 'Checkout does not ask for a delivery zone');
    wf_same(0, (int)wf_value('SELECT COUNT(*) FROM fp_paystack_transactions WHERE shop_id=?', [$shopA['id']]),
        'Negative checkout paths create no Paystack transaction');
    wf_post($sessionA, 'remove', ['cart_item_id' => (string)$cartItemId]);

    $now = date('Y-m-d H:i:s');
    $receiptService = delivery_receipt_service();

    $secondProductId = wf_insert_product(
        $secondWholesaler['id'],
        "$prefix Group Two",
        40.00,
        1,
        5,
        true,
        $fixture['category_id']
    );
    $checkoutGroup = bin2hex(random_bytes(16));
    $groupOne = wf_insert_order($shopB['id'], $otherId, 'confirmed', 'paid', $now, null, $checkoutGroup);
    $groupTwo = wf_insert_order($shopB['id'], $secondProductId, 'processing', 'paid', $now, null, $checkoutGroup);
    $group = OrderService::retailerOrderGroup($shopB['id'], $checkoutGroup);
    wf_same(1, count(OrderService::retailerOrders($shopB['id'])), 'Retailer order list counts a checkout group as one main order');
    wf_check('Grouped order detail contains both wholesaler fulfilments',
        $group !== null && (int)$group['fulfilment_count'] === 2
            && count($group['fulfilments'][0]['items'] ?? []) === 1
            && count($group['fulfilments'][1]['items'] ?? []) === 1);
    wf_same('processing', $group['status'] ?? null, 'Grouped main-order status reflects fulfilment progress');

    OrderService::transition($groupOne['order_id'], $wholesaler, 'processing', 'Preparing grouped fixture order');
    OrderService::transition($groupTwo['order_id'], $secondWholesaler, 'ready_for_fulfilment', 'Ready for receipt');
    OrderService::transition($groupOne['order_id'], $wholesaler, 'ready_for_fulfilment', 'Ready for receipt');
    $group = OrderService::retailerOrderGroup($shopB['id'], $checkoutGroup);
    wf_same('ready_for_fulfilment', $group['status'] ?? null, 'Grouped order is ready only when every fulfilment is ready');
    $receiptService->confirmReceipt($shopB, $groupOne['order_id'], '127.0.0.1');
    $group = OrderService::retailerOrderGroup($shopB['id'], $checkoutGroup);
    wf_same('ready_for_fulfilment', $group['status'] ?? null, 'Grouped order waits for the remaining receipt confirmation');
    $receiptService->confirmReceipt($shopB, $groupTwo['order_id'], '127.0.0.1');
    $group = OrderService::retailerOrderGroup($shopB['id'], $checkoutGroup);
    wf_same('completed', $group['status'] ?? null, 'Grouped order completes after every fulfilment receipt is confirmed');

    $transitionOrder = wf_insert_order($shopA['id'], $otherId, 'placed', 'paid', $now, null);

    wf_expect_runtime(static fn() => OrderService::transition($transitionOrder['order_id'], $shopB, 'confirmed'),
        'access denied', 'Transition by a non-owner is rejected');
    wf_expect_runtime(static fn() => OrderService::transition($transitionOrder['order_id'], $shopA, 'confirmed'),
        'cannot make that order status change', 'Retailer confirmation transition is rejected');
    wf_check('Rider assignment API is retired', !method_exists(OrderService::class, 'assignRider'));
    wf_same('placed', wf_value('SELECT status FROM fp_orders WHERE id=?', [$transitionOrder['order_id']]),
        'Unauthorised transitions leave order status unchanged');

} catch (Throwable $e) {
    if ($fail === 0) {
        $fail = 1;
        fwrite(STDERR, '  FAIL  ' . $e->getMessage() . "\n");
    }
    error_log('Retailer workflow check failed: ' . $e->getMessage());
}

$cleanupOk = false;
if ($dbReady && is_array($fixture) && !empty($fixture['users'])) {
    try {
        wf_cleanup($fixture, $sessions);
        $cleanupOk = wf_verify_cleanup($fixture);
        if ($cleanupOk) {
            echo "  PASS  Cleanup removed only the isolated workflow fixtures\n";
            $pass++;
        } else {
            echo "  FAIL  Cleanup verification found remaining fixture rows\n";
            fwrite(STDERR, "  FAIL  Cleanup verification found remaining fixture rows\n");
            $fail++;
        }
    } catch (Throwable $e) {
        echo "  FAIL  Cleanup: " . $e->getMessage() . "\n";
        fwrite(STDERR, "  FAIL  Cleanup: " . $e->getMessage() . "\n");
        $fail++;
    }
}

echo "\n=== RESULTS ===\n";
echo "Passed: $pass\n";
echo "Failed: $fail\n";
exit($fail === 0 && $cleanupOk ? 0 : 1);
