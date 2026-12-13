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

$root = dirname(__DIR__);
$config = require $root . '/config.environment.php';
require $root . '/app/Services/PaystackService.php';

$appSource = file_get_contents($root . '/public/index.php');
$schema = file_get_contents($root . '/database/fullshelf_ssd.sql');
$serviceSource = file_get_contents($root . '/app/Services/PaystackService.php');
$upgradeSource = is_file($root . '/database/upgrade.php')
    ? file_get_contents($root . '/database/upgrade.php')
    : '';
if ($appSource === false || $schema === false || $serviceSource === false) {
    fwrite(STDERR, "Could not read the app source, authoritative schema or Paystack service.\n");
    exit(1);
}

$sqlFiles = [];
$databaseDirectory = new RecursiveDirectoryIterator($root . '/database', FilesystemIterator::SKIP_DOTS);
foreach (new RecursiveIteratorIterator($databaseDirectory) as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'sql') {
        $sqlFiles[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
sort($sqlFiles);

$checkoutStart = strpos($appSource, "case 'checkout':");
$checkoutEnd = strpos($appSource, "case 'orders':", $checkoutStart);
$checkoutSource = $checkoutStart !== false && $checkoutEnd !== false
    ? substr($appSource, $checkoutStart, $checkoutEnd - $checkoutStart)
    : '';
$dashboardStart = strpos($appSource, "case 'dashboard':");
$dashboardEnd = strpos($appSource, "case 'catalogue':", $dashboardStart);
$dashboardSource = $dashboardStart !== false && $dashboardEnd !== false
    ? substr($appSource, $dashboardStart, $dashboardEnd - $dashboardStart)
    : '';
$reportsStart = strpos($appSource, "case 'reports':");
$reportsEnd = strpos($appSource, "case 'admin-shops':", $reportsStart);
$reportsSource = $reportsStart !== false && $reportsEnd !== false
    ? substr($appSource, $reportsStart, $reportsEnd - $reportsStart)
    : '';
$paystackTableStart = strpos($schema, 'CREATE TABLE `fp_paystack_transactions`');
$paystackTableEnd = $paystackTableStart !== false
    ? strpos($schema, 'CREATE TABLE `fp_payout_orders`', $paystackTableStart)
    : false;
$paystackTableSchema = $paystackTableStart !== false && $paystackTableEnd !== false
    ? substr($schema, $paystackTableStart, $paystackTableEnd - $paystackTableStart)
    : '';

$configWithoutKeys = $config;
$configWithoutKeys['paystack']['secret_key'] = '';
$configWithoutKeys['paystack']['public_key'] = '';
$config = $configWithoutKeys;
$failsClosed = false;
try {
    PaystackService::assertConfigured();
} catch (RuntimeException $e) {
    $failsClosed = str_contains($e->getMessage(), 'not configured');
}

$config['paystack']['secret_key'] = 'sk_live_YOUR_SECRET_KEY_HERE';
$config['paystack']['public_key'] = 'pk_live_YOUR_PUBLIC_KEY_HERE';
$configuration = PaystackService::configurationStatus();
$secretFreeConfiguration = $configuration['provider'] === 'paystack'
    && $configuration['configured']
    && $configuration['mode'] === 'live'
    && !array_key_exists('secret_key', $configuration)
    && !array_key_exists('public_key', $configuration)
    && !str_contains(json_encode($configuration, JSON_THROW_ON_ERROR), $config['paystack']['secret_key'])
    && !str_contains(json_encode($configuration, JSON_THROW_ON_ERROR), $config['paystack']['public_key']);
$payload = '{"event":"charge.success","data":{"reference":"DK-TEST-REFERENCE"}}';
$signature = hash_hmac('sha512', $payload, $config['paystack']['secret_key']);
$validEmailAccepted = false;
$localEmailRejected = false;
try {
    PaystackService::assertCustomerEmail('retailer@example.com');
    $validEmailAccepted = true;
} catch (RuntimeException $e) {
}
try {
    PaystackService::assertCustomerEmail('211700000004@dukivara.local');
} catch (RuntimeException $e) {
    $localEmailRejected = str_contains($e->getMessage(), 'Profile');
}

$checks = [
    'Application currency and display label are GHS' =>
        $config['app']['currency'] === 'GHS' && $config['app']['currency_label'] === 'GHS',
    'Application timezone is Africa/Accra' =>
        $config['app']['timezone'] === 'Africa/Accra',
    'Application source contains no foreign currency or South Sudan timezone labels' =>
        !str_contains($appSource, 'SSP') && !str_contains($appSource, 'USD')
        && !str_contains($appSource, 'Africa/Juba') && !str_contains($appSource, 'Cedis'),
    'Checkout offers Paystack as the only new payment method' =>
        str_contains($checkoutSource, 'name="payment_method" value="paystack"')
        && str_contains($checkoutSource, 'Continue to Paystack')
        && !str_contains($checkoutSource, '<option value="cash">')
        && !str_contains($checkoutSource, '<option value="mobile_money">'),
    'Checkout creates Paystack orders in the initializing state' =>
        str_contains($checkoutSource, "\$payStatus = 'initializing'")
        && str_contains($checkoutSource, 'PaystackService::startCheckout('),
    'Retailer checkout total does not include the wholesaler commission' =>
        str_contains($checkoutSource, '$total = $subtotal')
        && str_contains($checkoutSource, '$commission = round($subtotal * CommissionService::RATE / 100, 2)')
        && str_contains($checkoutSource, 'subtotal, delivery_fee, total, commission_amount'),
    'Checkout blocks reserved local demo emails before order creation' =>
        $validEmailAccepted && $localEmailRejected
        && str_contains($checkoutSource, 'PaystackService::assertCustomerEmail')
        && str_contains($checkoutSource, 'Continue to Paystack'),
    'Callback and webhook routes are active rather than disabled' =>
        !str_contains($appSource, "http_response_code(410);")
        && str_contains($appSource, 'PaystackService::verifyAndSettle($reference)')
        && str_contains($appSource, 'PaystackService::verifyWebhookSignature($payload, $signature)'),
    'Pending payments can be re-checked from the payments, order and guest views' =>
        substr_count($appSource, 'paystack_verify') >= 6
        && str_contains($appSource, 'Verify status')
        && str_contains($appSource, 'Verify / re-check payment')
        && str_contains($appSource, 'PaystackService::latestForCheckoutGroup'),
    'Paystack service initializes hosted checkout' =>
        str_contains($serviceSource, "'/transaction/initialize'")
        && str_contains($serviceSource, "'callback_url'")
        && str_contains($serviceSource, "'metadata'"),
    'Paystack service verifies provider amount, currency, email and checkout group' =>
        str_contains($serviceSource, "'/transaction/verify/'")
        && str_contains($serviceSource, "\$providerAmount !== (int)\$transaction['amount_minor']")
        && str_contains($serviceSource, '$providerCurrency !== $transactionCurrency')
        && str_contains($serviceSource, "\$providerEmail !== strtolower((string)\$transaction['email'])")
        && str_contains($serviceSource, "hash_equals((string)\$transaction['checkout_group'], \$providerGroup)"),
        'Paystack settlement rechecks locked provider data and excludes cancelled orders' =>
        str_contains($serviceSource, "'/transaction/verify/'")
        && str_contains($serviceSource, "\$alreadySettled = \$locked['status'] === 'success'")
        && str_contains($serviceSource, 'self::assertProviderTransaction($reference, $locked, $data)')
        && str_contains($serviceSource, "WHERE checkout_group=? AND payment_method='paystack' AND status<>'cancelled'")
        && str_contains($serviceSource, 'SELECT * FROM fp_orders WHERE checkout_group=? ORDER BY id FOR UPDATE'),
    'Verified sales and commission reports include all paid fulfillment stages' =>
        str_contains($dashboardSource, "payment_status IN ('paid','partially_refunded')")
        && str_contains($dashboardSource, "status<>'cancelled'")
        && !str_contains($dashboardSource, "status IN ('completed','delivered')")
        && str_contains($reportsSource, "payment_status IN ('paid','partially_refunded')")
        && str_contains($reportsSource, "status<>'cancelled'")
        && !str_contains($reportsSource, "status IN ('completed','delivered')")
        && str_contains($reportsSource, 'remainingProductAmount')
        && str_contains($reportsSource, 'Verified product GMV by state')
        && str_contains($reportsSource, 'Verified product GMV by day')
        && !str_contains($reportsSource, 'SUM(total)'),
    'Commission accrual is distinct from generated and paid wholesaler payouts' =>
        str_contains($dashboardSource, "status='generated'")
        && str_contains($dashboardSource, "status='paid'")
        && str_contains($dashboardSource, 'Commission earned (accrued)')
        && str_contains($dashboardSource, 'Wholesaler payouts paid')
        && str_contains($dashboardSource, "FROM fp_paystack_transactions WHERE status='success'")
        && str_contains($dashboardSource, 'Verified Paystack charges (gross)')
        && str_contains($dashboardSource, 'not evidence of funds settled to DUKIVARA')
        && str_contains($appSource, "Only completed or legacy delivered orders are eligible for payout."),
    'Checkout initialization ignores cancelled orders without changing their payment state' =>
        str_contains($serviceSource, "if (\$order['status'] === 'cancelled')")
        && str_contains($serviceSource, "AND payment_status<>'paid' AND status<>'cancelled'")
        && str_contains($serviceSource, "AND payment_status IN ('unpaid','initializing','pending')"),
    'Paystack terminal states are distinct and stale events cannot overwrite settled payments' =>
        str_contains($serviceSource, "'failed' => 'failed'")
        && str_contains($serviceSource, "'abandoned' => 'abandoned'")
        && str_contains($serviceSource, "'cancelled' => 'cancelled'")
        && str_contains($serviceSource, "'reversed' => 'refunded'")
        && str_contains($serviceSource, "SELECT * FROM fp_paystack_transactions WHERE id=? FOR UPDATE")
        && str_contains($serviceSource, "elseif (!in_array(\$locked['status'], ['initializing', 'pending'], true))")
        && str_contains($serviceSource, "if (\$locked['status'] === 'success')")
        && str_contains($serviceSource, "SET payment_status='failed'")
        && str_contains($serviceSource, "if (\$locked['status'] === 'reversed')"),
    'Paystack configuration status is secret-free' => $secretFreeConfiguration,
    'Paystack configuration fails closed without keys' => $failsClosed,
    'Webhook signature verification accepts valid HMAC-SHA512' =>
        PaystackService::verifyWebhookSignature($payload, $signature),
    'Webhook signature verification rejects invalid signatures' =>
        !PaystackService::verifyWebhookSignature($payload, str_repeat('0', 128))
        && !PaystackService::verifyWebhookSignature($payload . ' ', $signature),
    'Fresh schema includes Paystack order states and transaction evidence' =>
        (bool)preg_match("/enum\s*\(\s*'mobile_money'\s*,\s*'cash'\s*,\s*'credit'\s*,\s*'paystack'\s*\)/is", $schema)
        && (bool)preg_match("/enum\s*\([^)]*'initializing'[^)]*'pending'[^)]*'failed'[^)]*'abandoned'[^)]*'cancelled'[^)]*\)/is", $schema)
        && str_contains($schema, 'CREATE TABLE `fp_paystack_transactions`')
        && str_contains($schema, '`amount_minor` bigint unsigned NOT NULL')
        && str_contains($schema, '`shop_id` bigint unsigned DEFAULT NULL')
        && str_contains($schema, 'UNIQUE KEY `uq_paystack_reference` (`reference`)'),
    'The authoritative schema is the only recursive SQL source' =>
        $sqlFiles === ['database/fullshelf_ssd.sql'],
    'Consolidated schema includes receipt, dispute and financial evidence without demo seeds' =>
        str_contains($schema, 'CREATE TABLE `fp_order_receipt_confirmations`')
        && str_contains($schema, 'CREATE TABLE `fp_delivery_disputes`')
        && str_contains($schema, 'CREATE TABLE `fp_delivery_dispute_items`')
        && str_contains($schema, 'CREATE TABLE `fp_delivery_dispute_history`')
        && str_contains($schema, 'CREATE TABLE `fp_order_item_receipts`')
        && str_contains($schema, 'CREATE TABLE `fp_commission_ledger`')
        && str_contains($schema, 'CREATE TABLE `fp_payout_adjustments`')
        && str_contains($schema, "'partially_refunded'")
        && str_contains($schema, '`product_amount` decimal(14,2) DEFAULT NULL')
        && str_contains($paystackTableSchema, '`shop_id` bigint unsigned DEFAULT NULL')
        && !preg_match('/\b(?:INSERT INTO `?(?:fp_orders|fp_products|fp_order_items)`?\s*\()/i', $schema)
        && !preg_match('/\bDROP\s+(?:TABLE|DATABASE|SCHEMA)\b/i', $schema),
    'Guarded additive upgrader exists for existing installations' =>
        $upgradeSource !== ''
        && str_contains($upgradeSource, "PHP_SAPI !== 'cli'")
        && str_contains($upgradeSource, 'dry run')
        && str_contains($upgradeSource, '--apply')
        && str_contains($upgradeSource, '--backup-confirmed=I_HAVE_A_VERIFIED_BACKUP')
        && str_contains($upgradeSource, 'DUKIVARA_UPGRADE_DB_USER')
        && str_contains($upgradeSource, 'DUKIVARA_UPGRADE_DB_PASS'),
    'Retired recovery schema cleanup is explicit, scoped and backup-gated' =>
        str_contains($upgradeSource, '--remove-password-recovery')
        && str_contains($upgradeSource, "DELETE FROM `fp_auth_credentials` WHERE `purpose`='password_reset'")
        && str_contains($upgradeSource, 'UPDATE `fp_users` SET `force_password_change`=0')
        && str_contains($upgradeSource, 'DROP COLUMN')
        && str_contains($upgradeSource, 'function upgradeRecoveryCleanupPlan')
        && str_contains($upgradeSource, "if (!\$options['remove_password_recovery'])")
        && str_contains($upgradeSource, 'never creates tables or expands enums')
        && str_contains($upgradeSource, '--backup-confirmed=I_HAVE_A_VERIFIED_BACKUP'),
    'Administrator refunds are offered only for paid or partially refunded Paystack orders' =>
        str_contains($appSource, "\$o['payment_method'] === 'paystack'")
        && str_contains($appSource, "in_array(\$o['payment_status'], ['paid', 'partially_refunded'], true)")
        && str_contains($appSource, '<input type="hidden" name="refund_method" value="paystack">'),
];

$failed = false;
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $name . PHP_EOL;
    $failed = $failed || !$passed;
}

if ($failed) {
    exit(1);
}
echo "Paystack checks completed; no payment provider request was sent." . PHP_EOL;
