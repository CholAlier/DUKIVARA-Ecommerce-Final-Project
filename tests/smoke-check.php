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

/** Tokenize export SQL without changing quoted seed values or treating comments as DDL. */
function sqlTokens(string $sql): array
{
    $pattern = <<<'REGEX'
~'(?:''|\\.|[^'\\])*'|"(?:""|\\.|[^"\\])*"|`(?:``|[^`])*`|/\*.*?\*/|--(?=\s|$)[^\r\n]*|\#[^\r\n]*|[a-z_][a-z0-9_$]*|[0-9]+(?:\.[0-9]+)?|[^\s]~is
REGEX;
    preg_match_all($pattern, $sql, $matches);
    $tokens = [];
    foreach ($matches[0] as $token) {
        if (str_starts_with($token, '/*')) {
            // MySQL/MariaDB executable comments must still be checked for unsafe SQL.
            if (preg_match('~^/\*(?:!|M!)[0-9]*\s*(.*?)\*/$~is', $token, $executable)) {
                array_push($tokens, ...sqlTokens($executable[1]));
            }
            continue;
        }
        if (str_starts_with($token, '--') || $token[0] === '#') {
            continue;
        }
        $tokens[] = $token[0] === '`'
            ? strtolower(str_replace('``', '`', substr($token, 1, -1)))
            : (($token[0] === "'" || $token[0] === '"') ? $token : strtolower($token));
    }
    return $tokens;
}

function normalizeSql(string $sql): string
{
    return implode(' ', sqlTokens($sql));
}

/** Compare column definitions without charset/collation noise or numeric-default quoting differences. */
function columnSignature(string $normalized): string
{
    $normalized = preg_replace('/\b(?:character set|charset|collate)\s+[a-z0-9_]+/i', ' ', $normalized);
    $normalized = preg_replace("/\bdefault\s+'([0-9]+(?:\.[0-9]+)?)'/i", 'default $1', $normalized);
    return trim((string) preg_replace('/\s+/', ' ', $normalized));
}

/** Read the column names from a CREATE TABLE statement in declaration order. */
function tableColumns(array $statement): array
{
    $columns = [];
    $depth = 0;
    $expectName = false;
    foreach ($statement as $token) {
        if ($token === '(') {
            if (++$depth === 1) {
                $expectName = true;
            }
            continue;
        }
        if ($token === ')') {
            $depth--;
            continue;
        }
        if ($depth !== 1) {
            continue;
        }
        if ($token === ',') {
            $expectName = true;
            continue;
        }
        if ($expectName) {
            $expectName = false;
            if (!in_array($token, ['primary', 'unique', 'key', 'constraint', 'foreign', 'index', 'fulltext', 'spatial', 'check'], true)) {
                $columns[] = $token;
            }
        }
    }
    return $columns;
}

/** Parse INSERT ... VALUES statements while preserving each top-level row. */
function parseSqlInsert(array $statement): ?array
{
    if (array_slice($statement, 0, 2) !== ['insert', 'into'] || !isset($statement[2])) {
        return null;
    }

    $table = $statement[2];
    $index = 3;
    $columns = null;
    if (($statement[$index] ?? '') === '(') {
        $columns = [];
        $depth = 1;
        $index++;
        while ($index < count($statement) && $depth > 0) {
            $token = $statement[$index++];
            if ($token === '(') {
                $depth++;
                continue;
            }
            if ($token === ')') {
                $depth--;
                continue;
            }
            if ($depth === 1 && $token !== ',') {
                $columns[] = $token;
            }
        }
    }

    if (($statement[$index] ?? '') !== 'values') {
        return null;
    }

    $index++;
    $rows = [];
    $row = [];
    $value = [];
    $depth = 0;
    $inRow = false;
    for (; $index < count($statement); $index++) {
        $token = $statement[$index];
        if ($token === '(') {
            if ($depth === 0) {
                $row = [];
                $value = [];
                $inRow = true;
            } else {
                $value[] = $token;
            }
            $depth++;
            continue;
        }
        if ($token === ')') {
            $depth--;
            if ($depth === 0 && $inRow) {
                if ($value !== []) {
                    $row[] = implode(' ', $value);
                }
                $rows[] = $row;
                $row = [];
                $value = [];
                $inRow = false;
            } else {
                $value[] = $token;
            }
            continue;
        }
        if (!$inRow) {
            continue;
        }
        if ($depth === 1 && $token === ',') {
            $row[] = implode(' ', $value);
            $value = [];
            continue;
        }
        $value[] = $token;
    }

    return ['table' => $table, 'columns' => $columns, 'rows' => $rows];
}

$root = dirname(__DIR__);
$required = [
    'app/dukivara_loader.php', 'config.environment.php', 'app/Services/OrderService.php', 'app/Services/ManagementService.php',
    'app/Services/PaystackService.php',
    'app/Services/DeliveryReceiptService.php', 'app/Services/CommissionService.php', 'public/index.php',
    'app/Core/PhoneNumber.php', 'app/Core/PasswordPolicy.php', 'app/Contracts/EmailTransport.php',
    'app/Contracts/SmsTransport.php', 'app/Services/TransportFactory.php', 'app/Services/AuthNotifier.php',
    'app/Services/RateLimiter.php', 'app/Services/AccountService.php', 'app/Services/ContactVerificationService.php',
    'app/Services/Transports/DisabledEmailTransport.php', 'app/Services/Transports/DisabledSmsTransport.php',
    'app/Services/Transports/SmtpEmailTransport.php', 'app/Services/Transports/HttpSmsTransport.php',
    'dukivara.config.example.php', 'public/assets/app.js', 'public/assets/dukivara-logo.png', 'public/assets/dukivara-logo-footer.png',
    'database/fullshelf_ssd.sql', 'database/upgrade.php', 'database/initialize_admin.php',
    'README.md',
];

$failed = [];
foreach ($required as $file) {
    if (!is_file($root . '/' . $file)) {
        $failed[] = "Missing required file: {$file}";
    }
}
if (is_file($root . '/app/Services/RecoveryService.php')) {
    $failed[] = 'Obsolete RecoveryService.php must not remain.';
}
foreach (['RiderService.php', 'RiderSetupService.php', 'DeliveryProofService.php'] as $retiredService) {
    if (is_file($root . '/app/Services/' . $retiredService)) {
        $failed[] = "Retired rider service must not remain active: {$retiredService}";
    }
}
$upgradeSource = file_get_contents($root . '/database/upgrade.php');
if ($upgradeSource === false
    || !str_contains($upgradeSource, '--remove-password-recovery')
    || !str_contains($upgradeSource, '--backup-confirmed=I_HAVE_A_VERIFIED_BACKUP')
    || !str_contains($upgradeSource, "DELETE FROM `fp_auth_credentials` WHERE `purpose`='password_reset'")
    || !str_contains($upgradeSource, 'function upgradeRecoveryCleanupPlan')
    || !str_contains($upgradeSource, 'DROP COLUMN')) {
    $failed[] = 'Guarded maintenance cleanup for retired recovery schema artifacts is missing.';
}
$adminInitializerSource = file_get_contents($root . '/database/initialize_admin.php');
if ($adminInitializerSource === false
    || !str_contains($adminInitializerSource, 'PasswordPolicy::problem($password)')
    || !str_contains($adminInitializerSource, 'password_hash($password, PASSWORD_DEFAULT)')
    || !str_contains($adminInitializerSource, 'DUKIVARA_ADMIN_PASSWORD_HASH')
    || !str_contains($adminInitializerSource, '--update')
    || str_contains($adminInitializerSource, '211700000000@dukivara.local')
    || str_contains($adminInitializerSource, 'force_password_change')
    || !preg_match('/INSERT INTO fp_users\s*\(\s*role\s*,/s', $adminInitializerSource)) {
    $failed[] = 'Administrator initialization must use explicit columns, non-demo credentials and the application password hasher.';
}

$sqlFiles = [];
$projectDirectory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
foreach (new RecursiveIteratorIterator($projectDirectory) as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'sql') {
        $sqlFiles[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
sort($sqlFiles);
$expectedSqlFiles = ['database/fullshelf_ssd.sql'];
if ($sqlFiles !== $expectedSqlFiles) {
    $failed[] = 'Only database/fullshelf_ssd.sql may exist as a SQL file anywhere in the project: '
        . implode(', ', $sqlFiles);
}

$schema = file_get_contents($root . '/database/fullshelf_ssd.sql');
if ($schema === false) {
    fwrite(STDERR, "Could not read the authoritative database schema.\n");
    exit(1);
}
foreach ([
    'CREATE TABLE `fp_order_receipt_confirmations`',
    'CREATE TABLE `fp_delivery_disputes`',
    'CREATE TABLE `fp_delivery_dispute_items`',
    'CREATE TABLE `fp_delivery_dispute_history`',
    'CREATE TABLE `fp_order_item_receipts`',
    'CREATE TABLE `fp_commission_ledger`',
    'CREATE TABLE `fp_payout_adjustments`',
    'CREATE TABLE `fp_rider_presence`',
    'CREATE TABLE `fp_delivery_assignments`',
    "`status` enum('placed','confirmed','packed','picked_up','out_for_delivery','delivery_failed','delivered','cancelled','pending_payment','processing','ready_for_fulfilment','completed','issue_reported')",
    'UNIQUE KEY `uq_delivery_assignments_active_order` (`active_order_id`)',
    'UNIQUE KEY `uq_delivery_assignments_active_rider` (`active_rider_id`)',
    '`eligibility_basis` enum(\'receipt\',\'legacy_verified\')',
    '`order_item_receipt_id` bigint unsigned DEFAULT NULL',
    '`receipt_confirmed_at` datetime DEFAULT NULL',
    '`product_amount` decimal(14,2) DEFAULT NULL',
    "'partially_refunded'",
    'UNIQUE KEY `uq_notifications_event_key` (`event_key`)',
    'KEY `idx_refunds_order` (`order_id`)',
] as $schemaNeedle) {
    if (!str_contains($schema, $schemaNeedle)) {
        $failed[] = "Consolidated schema missing: {$schemaNeedle}";
    }
}

$tokens = sqlTokens($schema);
$normalizedSchema = implode(' ', $tokens);
$statements = [];
$statement = [];
foreach ($tokens as $token) {
    if ($token === ';') {
        $statements[] = $statement;
        $statement = [];
    } else {
        $statement[] = $token;
    }
}
if ($statement) {
    $statements[] = $statement;
}

$tables = [];
$tableStatements = [];
foreach ($statements as $statement) {
    if (array_slice($statement, 0, 2) === ['create', 'table'] && ($statement[3] ?? '') === '(') {
        $tables[$statement[2]] = implode(' ', $statement);
        $tableStatements[$statement[2]] = $statement;
    } elseif (array_slice($statement, 0, 5) === ['create', 'table', 'if', 'not', 'exists'] && ($statement[6] ?? '') === '(') {
        $tables[$statement[5]] = implode(' ', $statement);
        $tableStatements[$statement[5]] = $statement;
    }
}
foreach ([
    'fp_users', 'fp_products', 'fp_orders', 'fp_order_items', 'fp_credit_ledger',
    'fp_login_attempts', 'fp_payment_submissions', 'fp_paystack_transactions', 'fp_inventory_movements',
    'fp_notifications', 'fp_wholesaler_payouts', 'fp_payout_orders', 'fp_refunds', 'fp_guest_orders', 'fp_contact_enquiries', 'fp_auth_credentials',
    'fp_order_receipt_confirmations', 'fp_delivery_disputes', 'fp_delivery_dispute_items', 'fp_delivery_dispute_history',
    'fp_order_item_receipts', 'fp_commission_ledger', 'fp_payout_adjustments', 'fp_rider_presence', 'fp_delivery_assignments',
] as $table) {
    if (!isset($tables[$table])) {
        $failed[] = "Database schema missing: CREATE TABLE {$table}";
    }
}
if (!str_contains($tables['fp_payment_submissions'] ?? '', normalizeSql('pending_order_id BIGINT UNSIGNED GENERATED ALWAYS'))) {
    $failed[] = 'Pending payment references must be uniquely constrained per order.';
}
foreach ([
    ['fp_payment_submissions', 'submitted_by BIGINT UNSIGNED DEFAULT NULL'],
    ['fp_orders', "payment_method ENUM('mobile_money','cash','credit','paystack')"],
    ['fp_users', 'phone_e164 varchar(16) default null'],
    ['fp_users', 'email varchar(254) character set utf8mb4 collate utf8mb4_unicode_ci default null'],
    ['fp_users', "session_version bigint unsigned not null default '1'"],
    ['fp_users', 'unique key `uq_users_phone_e164` (`phone_e164`)'],
    ['fp_users', 'unique key `uq_users_email` (`email`)'],
    ['fp_login_attempts', 'identifier_hash char(64) default null'],
    ['fp_auth_credentials', "purpose enum('email_verify','phone_verify','rider_setup')"],
    ['fp_auth_credentials', 'secret_hash char(64) not null'],
    ['fp_auth_credentials', 'destination_hash char(64) not null'],
    ['fp_auth_credentials', 'expires_at datetime not null'],
    ['fp_auth_credentials', 'max_attempts smallint unsigned not null default 5'],
    ['fp_orders', 'delivered_at datetime default null'],
    ['fp_orders', 'delivery_date date default null'],
    ['fp_orders', 'delivery_slot enum(\'morning\',\'afternoon\') default null'],
    ['fp_payment_submissions', 'amount decimal(14,2) not null'],
    ['fp_payment_submissions', 'provider varchar(60) default null'],
    ['fp_payment_submissions', 'reviewed_at datetime default null'],
    ['fp_wholesaler_payouts', 'payment_reference varchar(120) default null'],
    ['fp_wholesaler_payouts', 'unique key `uq_wholesaler_payouts_payment_reference` (`payment_reference`)'],
    ['fp_refunds', 'amount decimal(14,2) not null'],
    ['fp_refunds', 'product_amount decimal(14,2) default null'],
    ['fp_refunds', 'key `idx_refunds_order` (`order_id`)'],
    ['fp_refunds', 'unique key `uq_refunds_reference` (`reference`)'],
    ['fp_notifications', 'event_key varchar(191) default null'],
    ['fp_notifications', 'unique key `uq_notifications_event_key` (`event_key`)'],
] as [$table, $needle]) {
    if (!str_contains(' ' . columnSignature($tables[$table] ?? '') . ' ', ' ' . columnSignature(normalizeSql($needle)) . ' ')) {
        $failed[] = "Database schema missing: {$needle}";
    }
}

if (str_contains($normalizedSchema, 'password_reset') || str_contains($normalizedSchema, 'force_password_change')) {
    $failed[] = 'Authoritative schema must not contain password-recovery purposes or forced-reset flags.';
}
if (preg_match('/\bdrop (?:temporary )?(?:table|database|schema)\b/i', $normalizedSchema)) {
    $failed[] = 'Installation SQL contains destructive DROP statements.';
}
if (preg_match('/\b(?:create or replace|truncate|replace into|insert ignore)\b/i', $normalizedSchema)) {
    $failed[] = 'Installation SQL contains destructive or implicit-overwrite statements.';
}
// The dump disables FK checks during the load and restores the prior state afterwards.
if (!str_contains($normalizedSchema, 'foreign_key_checks = @ old_foreign_key_checks')
    && !str_contains($normalizedSchema, 'set foreign_key_checks = 1 ;')) {
    $failed[] = 'Installation SQL must re-enable foreign-key checks after importing.';
}
if (preg_match('/\butf8mb4_0900_[a-z0-9_]+\b/i', $normalizedSchema)) {
    $failed[] = 'Installation SQL must use a MySQL/MariaDB-compatible collation.';
}
if (preg_match('/\bSSP\b|USD|usd_rate|exchange_rate/i', $normalizedSchema)) {
    $failed[] = 'Fresh-install schema must use the GHS currency configuration.';
}
if (!str_contains($tables['fp_paystack_transactions'] ?? '', 'amount_minor')
    || !str_contains($tables['fp_paystack_transactions'] ?? '', 'uq_paystack_reference')) {
    $failed[] = 'Paystack transactions must store integer minor units and unique provider references.';
}

// Every seed row must match its declared columns and use explicit column names.
$seedCounts = [];
$userRows = [];
$adminHashes = [];
$adminEmails = [];
foreach ($statements as $statement) {
    $insert = parseSqlInsert($statement);
    if ($insert === null) {
        continue;
    }

    $table = $insert['table'];
    $declaredColumns = tableColumns($tableStatements[$table] ?? []);
    if ($insert['columns'] === null) {
        $failed[] = "INSERT into {$table} must declare explicit column names.";
        $columns = $declaredColumns;
    } else {
        $columns = $insert['columns'];
        if (count($columns) !== count(array_unique($columns))) {
            $failed[] = "INSERT into {$table} declares duplicate columns.";
        }
        foreach ($columns as $column) {
            if (!in_array($column, $declaredColumns, true)) {
                $failed[] = "INSERT into {$table} declares unknown column {$column}.";
            }
        }
    }

    $seedCounts[$table] = ($seedCounts[$table] ?? 0) + count($insert['rows']);
    foreach ($insert['rows'] as $rowNumber => $row) {
        if (count($row) !== count($columns)) {
            $failed[] = "INSERT into {$table} row " . ($rowNumber + 1)
                . ' has ' . count($row) . ' values for ' . count($columns) . ' columns.';
        }
    }

    if ($table !== 'fp_users') {
        continue;
    }
    foreach ($insert['rows'] as $row) {
        if (count($row) !== count($columns)) {
            continue;
        }
        $values = array_combine($columns, $row);
        $userRows[] = $values;
        if (($values['role'] ?? '') !== "'admin'") {
            continue;
        }
        $hash = $values['password_hash'] ?? '';
        $adminHashes[] = str_starts_with($hash, "'") && str_ends_with($hash, "'")
            ? substr($hash, 1, -1) : '';
        $adminEmail = $values['email'] ?? '';
        $adminEmails[] = str_starts_with($adminEmail, "'") && str_ends_with($adminEmail, "'")
            ? substr($adminEmail, 1, -1) : '';
    }
}

$allowedSeedTables = ['fp_categories', 'fp_settings', 'fp_users'];
foreach ($seedCounts as $table => $count) {
    if (!in_array($table, $allowedSeedTables, true)) {
        $failed[] = "Fresh-install SQL must not seed demo or transactional data into {$table}.";
    }
}
if (count($userRows) !== 1 || ($seedCounts['fp_users'] ?? 0) !== 1) {
    $failed[] = 'Fresh-install SQL must seed exactly one user: the administrator.';
}
$administrator = $userRows[0] ?? [];
if (($administrator['id'] ?? '') !== '1'
    || ($administrator['role'] ?? '') !== "'admin'"
    || ($administrator['name'] ?? '') !== "'DUKIVARA Administrator'"
    || ($administrator['status'] ?? '') !== "'verified'"
    || str_replace(' ', '', (string) ($administrator['email_verified_at'] ?? '')) !== 'now()'
    || ($administrator['session_version'] ?? '') !== '1') {
    $failed[] = 'The sole seeded user must be the specified verified administrator with a fresh session version.';
}
if (count($adminHashes) !== 1
    || count($adminEmails) !== 1
    || $adminEmails[0] !== 'james@gmail.com'
    || (password_get_info($adminHashes[0])['algoName'] ?? null) !== 'bcrypt'
    || password_verify('DemoPass123!', $adminHashes[0])
    || substr_count($schema, '$2y$') !== 1) {
    $failed[] = 'The administrator must be the only seeded password hash and reject the retired demo password.';
}

if (preg_match('/FS-DEMO-009|Good quality rice and clean packaging\.|Overdue Credit Retailer|@dukivara\.local|DemoPass123!|Central Equatoria|\bJuba\b|\bJonglei\b/i', $schema)) {
    $failed[] = 'Authoritative schema must not contain demo accounts, credentials, locations or transactional samples.';
}
if (!str_contains($tables['fp_orders'] ?? '', "'partially_refunded'")) {
    $failed[] = 'Orders must support partially refunded Paystack settlement.';
}
if (!str_contains($schema, 'DUKIVARA Ghana') || str_contains($schema, 'FullShelf Administrator')
    || str_contains($schema, 'mobile_money_name')) {
    $failed[] = 'Fresh-install seed data must use DUKIVARA branding without alternative payment settings.';
}

if (preg_match('/UPDATE\s+`?fp_users`?\s+SET\s+`?phone_verified_at`/i', $schema)) {
    $failed[] = 'Fresh-install SQL must not automatically verify legacy phone contacts.';
}

$exampleConfig = file_get_contents($root . '/dukivara.config.example.php');
$php = file_get_contents($root . '/public/index.php');
if ($exampleConfig === false) {
    $failed[] = 'Could not read the example application configuration.';
    $exampleConfig = '';
}
if ($php === false) {
    $failed[] = 'Could not read the application source file.';
    $php = '';
}

if (!str_contains($exampleConfig, "'pass' => \$env('DUKIVARA_DB_PASS')")) {
    $failed[] = 'Example database configuration must not contain a default password.';
}
if (!isset($tables['fp_contact_enquiries'])) {
    $failed[] = 'Consolidated SQL must include the contact enquiry table.';
}

foreach ([
    "o.status IN ('completed','delivered')", 'OrderService::recordRefund(',
    'FOR UPDATE',
    'paystack-callback', 'paystack-webhook', 'PaystackService::startCheckout(', 'PaystackService::verifyAndSettle(',
    'PaystackService::configurationStatus(',
] as $needle) {
    if (!str_contains($php, $needle)) {
        $failed[] = "Application workflow missing safeguard: {$needle}";
    }
}
foreach (['OrderService::submitPayment(', 'OrderService::verifyPayment(', 'function mobile_money_number(',
    '<option value="mobile_money">', '<option value="cash">'] as $retired) {
    if (str_contains($php, $retired)) {
        $failed[] = "Retired payment workflow remains active: {$retired}";
    }
}
foreach ([
    'riders', 'deliveries', 'rider-setup', 'rider-availability', 'rider-heartbeat',
    'delivery-proof', 'admin-riders', 'admin-rider', 'admin-deliveries', 'zones',
] as $retiredRoute) {
    if (str_contains($php, "case '{$retiredRoute}':")) {
        $failed[] = "Retired rider or delivery-zone route remains active: {$retiredRoute}";
    }
}
if (str_contains($php, 'OrderService::assignRider(')
    || str_contains($php, 'rider_service()->')
    || str_contains($php, 'delivery_proof_service()->')) {
    $failed[] = 'Active application code must not call retired rider services.';
}
if (substr_count($php, 'FROM fp_paystack_transactions') < 3) {
    $failed[] = 'Payment histories and reports must read actual Paystack transactions.';
}
if (!str_contains($php, "in_array(\$o['payment_status'], ['paid', 'partially_refunded'], true)")
    || !str_contains($php, "o.payment_status IN ('paid','partially_refunded')")
    || !str_contains($php, 'DATE(o.delivered_at) BETWEEN ? AND ?')
    || !str_contains($php, 'payment_reference')
    || !str_contains($php, 'OrderService::recordRefund(')) {
    $failed[] = 'Payouts and refunds must enforce payment, fulfilment-date and reference controls.';
}

$service = file_get_contents($root . '/app/Services/OrderService.php');
if ($service === false) {
    fwrite(STDERR, "Could not read the order service.\n");
    exit(1);
}

$paystack = file_get_contents($root . '/app/Services/PaystackService.php');
if ($paystack === false) {
    fwrite(STDERR, "Could not read the Paystack service.\n");
    exit(1);
}
if (!str_contains($paystack, "'/transaction/initialize'")
    || !str_contains($paystack, "'/transaction/verify/'")
    || !str_contains($paystack, 'hash_hmac(\'sha512\'')) {
    $failed[] = 'Paystack service must initialize, verify and authenticate provider requests.';
}

foreach (['FOR UPDATE', 'fp_inventory_movements', 'TRANSITIONS',
    'A verified payment is required before this order can progress.', 'delivered_at = NOW()', 'UPDATE fp_orders SET payment_status = ? WHERE id = ?',
    'public static function recordRefund(', 'INSERT INTO fp_refunds(order_id,amount,product_amount,method,reference,reason,created_by)',
    'INSERT INTO fp_refunds(order_id,amount,method,reference,reason,created_by)',
    "WHERE checkout_group=? AND status='success'", "Paystack is the only available refund method."] as $needle) {
    if (!str_contains($service, $needle)) {
        $failed[] = "Order service missing safeguard: {$needle}";
    }
}

if ($failed) {
    fwrite(STDERR, implode(PHP_EOL, $failed).PHP_EOL);
    exit(1);
}

echo "Static checks passed. This smoke check does not exercise live MySQL workflows.".PHP_EOL;
