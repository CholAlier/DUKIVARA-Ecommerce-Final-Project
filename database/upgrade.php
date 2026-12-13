<?php

declare(strict_types=1);

/*
 * AI Contribution: 46%
 * Independent Contribution: 54%
 *
 * AI-assisted sections:
 * - Help with the additive change detection and the dry-run reporting.
 *
 * Independently developed:
 * - The decision that upgrades are CLI-only, additive and dry-run by default.
 * - The rule that missing columns, indexes or foreign keys require a separately reviewed plan.
 * - The requirement for a verified backup before any change is applied.
 */

/**
 * Additive maintenance upgrader for the sole authoritative schema.
 *
 * Usage (dry run is the default):
 *   php database/upgrade.php
 *
 * Apply with a privileged environment-provided account and a verified backup:
 *   DUKIVARA_UPGRADE_DB_USER=maintenance \
 *   DUKIVARA_UPGRADE_DB_PASS=... \
 *   php database/upgrade.php --apply --backup-confirmed=I_HAVE_A_VERIFIED_BACKUP
 *
 * The runtime CRUD account is never granted additional privileges. By default
 * this script only creates missing tables, appends enum values and makes the
 * retired delivery-scheduling and guest-payment columns nullable; it never imports seeds or adds
 * missing columns/indexes/foreign keys. Missing columns and incompatible enums
 * block apply for manual review. The
 * explicit --remove-password-recovery mode performs the narrowly scoped legacy
 * credential and forced-reset cleanup after backup confirmation.
 */

function upgradeTokens(string $sql): array
{
    $pattern = <<<'REGEX'
~'(?:''|\\.|[^'\\])*'|"(?:""|\\.|[^"\\])*"|`(?:``|[^`])*`|/\*.*?\*/|--(?=\s|$)[^\r\n]*|\#[^\r\n]*|[a-z_][a-z0-9_$]*|[0-9]+(?:\.[0-9]+)?|[^\s]~is
REGEX;
    preg_match_all($pattern, $sql, $matches);
    $tokens = [];
    foreach ($matches[0] as $token) {
        if (str_starts_with($token, '/*')) {
            if (preg_match('~^/\*(?:!|M!)[0-9]*\s*(.*?)\*/$~is', $token, $executable)) {
                array_push($tokens, ...upgradeTokens($executable[1]));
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

function upgradeStatements(array $tokens): array
{
    $statements = [];
    $statement = [];
    foreach ($tokens as $token) {
        if ($token === ';') {
            if ($statement) {
                $statements[] = $statement;
            }
            $statement = [];
            continue;
        }
        $statement[] = $token;
    }
    if ($statement) {
        $statements[] = $statement;
    }
    return $statements;
}

/** @return list<array<int, string>> */
function upgradeTopLevelParts(array $tokens): array
{
    $parts = [];
    $part = [];
    $depth = 0;
    foreach ($tokens as $token) {
        if ($token === '(') {
            $depth++;
        } elseif ($token === ')') {
            $depth--;
        }
        if ($token === ',' && $depth === 0) {
            $parts[] = $part;
            $part = [];
            continue;
        }
        $part[] = $token;
    }
    if ($part) {
        $parts[] = $part;
    }
    return $parts;
}

/** @return list<string>|null */
function upgradeEnumValues(array $definition): ?array
{
    if (strtolower($definition[1] ?? '') !== 'enum' || ($definition[2] ?? '') !== '(') {
        return null;
    }
    $values = [];
    $depth = 0;
    foreach (array_slice($definition, 2) as $token) {
        if ($token === '(') {
            $depth++;
            continue;
        }
        if ($token === ')') {
            $depth--;
            if ($depth === 0) {
                return $values;
            }
            continue;
        }
        if ($depth === 1 && strlen($token) >= 2 && $token[0] === "'" && $token[-1] === "'") {
            $value = substr($token, 1, -1);
            $value = str_replace("''", "'", $value);
            $values[] = preg_replace_callback('/\\\\(.)/s', static fn (array $match): string => $match[1], $value) ?? $value;
        }
    }
    return null;
}

/** @return list<string>|null */
function upgradeEnumType(string $type): ?array
{
    return upgradeEnumValues(array_merge(['column'], upgradeTokens($type)));
}

/**
 * @return array{table: string, tokens: list<string>, columns: array<string, array{definition: list<string>, enum: list<string>|null}>, references: list<string>}|null
 */
function upgradeCreateTable(array $statement): ?array
{
    if (array_slice($statement, 0, 2) !== ['create', 'table']) {
        return null;
    }
    $index = 2;
    if (array_slice($statement, $index, 3) === ['if', 'not', 'exists']) {
        $index += 3;
    }
    $table = $statement[$index] ?? '';
    if (!preg_match('/^[a-z0-9_$]+$/i', $table) || ($statement[$index + 1] ?? '') !== '(') {
        return null;
    }
    // Find the matching outer parenthesis instead of assuming it is the last token.
    $depth = 1;
    $body = [];
    foreach (array_slice($statement, $index + 2) as $token) {
        if ($token === '(') {
            $depth++;
        } elseif ($token === ')') {
            $depth--;
            if ($depth === 0) {
                break;
            }
        }
        $body[] = $token;
    }
    if ($depth !== 0) {
        return null;
    }

    $constraints = ['primary', 'unique', 'key', 'constraint', 'foreign', 'index', 'fulltext', 'spatial', 'check'];
    $columns = [];
    $references = [];
    foreach (upgradeTopLevelParts($body) as $part) {
        if (!$part) {
            continue;
        }
        $referenceIndex = array_search('references', $part, true);
        if ($referenceIndex !== false) {
            $referencedTable = $part[$referenceIndex + 1] ?? '';
            if (preg_match('/^[a-z0-9_$]+$/i', $referencedTable)) {
                $references[] = strtolower($referencedTable);
            }
        }
        if (in_array(strtolower($part[0]), $constraints, true)) {
            continue;
        }
        $column = strtolower($part[0]);
        if (preg_match('/^[a-z0-9_$]+$/i', $column)) {
            $columns[$column] = [
                'definition' => $part,
                'enum' => upgradeEnumValues($part),
            ];
        }
    }
    if (!$columns) {
        return null;
    }
    return [
        'table' => strtolower($table),
        'tokens' => $statement,
        'columns' => $columns,
        'references' => array_values(array_unique($references)),
    ];
}

/** @return array{statements: list<list<string>>, tables: array<string, array<string, mixed>>, database: string} */
function upgradeReadSchema(string $path): array
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Could not read the authoritative schema.');
    }
    $statements = upgradeStatements(upgradeTokens($sql));
    $tables = [];
    $databases = [];
    foreach ($statements as $statement) {
        if (array_slice($statement, 0, 2) === ['create', 'database']) {
            $index = 2;
            if (array_slice($statement, $index, 3) === ['if', 'not', 'exists']) {
                $index += 3;
            }
            $name = $statement[$index] ?? '';
            if (preg_match('/^[a-z0-9_$]+$/i', $name)) {
                $databases[] = strtolower($name);
            }
        } elseif (array_slice($statement, 0, 1) === ['use']) {
            $name = $statement[1] ?? '';
            if (preg_match('/^[a-z0-9_$]+$/i', $name)) {
                $databases[] = strtolower($name);
            }
        }
        $table = upgradeCreateTable($statement);
        if ($table !== null) {
            if (isset($tables[$table['table']])) {
                throw new RuntimeException('Authoritative schema defines a table more than once: ' . $table['table']);
            }
            $tables[$table['table']] = $table;
        }
    }
    $databases = array_values(array_unique($databases));
    if (!$tables || count($databases) !== 1) {
        throw new RuntimeException('Authoritative schema must define tables and exactly one target database.');
    }
    return ['statements' => $statements, 'tables' => $tables, 'database' => $databases[0]];
}

function upgradeIdentifier(string $identifier): string
{
    if (!preg_match('/^[a-z0-9_$]+$/i', $identifier)) {
        throw new RuntimeException('Unsafe SQL identifier in authoritative schema.');
    }
    return '`' . str_replace('`', '``', $identifier) . '`';
}

/**
 * @return array{tables: list<string>, enums: list<array{table: string, column: string, values: list<string>, added: list<string>>>, nullable: list<string>, cleanup: list<array{action: string, count: int}>, backfill: list<array{action: string, count: int}>, drift: list<string>}
 */
function upgradePlan(PDO $pdo, array $schema): array
{
    $existing = $pdo->query(
        "SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE()"
    )->fetchAll(PDO::FETCH_ASSOC);
    $existingTables = [];
    $drift = [];
    foreach ($existing as $row) {
        $name = strtolower((string) $row['TABLE_NAME']);
        if (strtoupper((string) $row['TABLE_TYPE']) !== 'BASE TABLE') {
            if (isset($schema['tables'][$name])) {
                $drift[] = "Target name {$name} already exists as a non-table object.";
            }
            continue;
        }
        $existingTables[$name] = true;
    }

    $missing = array_values(array_diff(array_keys($schema['tables']), array_keys($existingTables)));
    $enums = [];
    foreach ($schema['tables'] as $name => $table) {
        if (isset($existingTables[$name])) {
            continue;
        }
        foreach ($table['references'] as $reference) {
            if (!isset($existingTables[$reference]) && !in_array($reference, $missing, true)) {
                $drift[] = "Missing table {$name} references unavailable table {$reference}.";
            }
        }
    }

    $liveTableColumns = [];
    foreach ($schema['tables'] as $name => $table) {
        if (!isset($existingTables[$name])) {
            continue;
        }
        $statement = $pdo->query('SHOW COLUMNS FROM ' . upgradeIdentifier($name));
        if ($statement === false) {
            throw new RuntimeException('Could not inspect table ' . $name);
        }
        $liveColumns = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $liveColumns[strtolower((string) $column['Field'])] = [
                'type' => (string) $column['Type'],
                'null' => (string) $column['Null'],
            ];
        }
        $liveTableColumns[$name] = $liveColumns;
        foreach ($table['columns'] as $column => $definition) {
            if (!isset($liveColumns[$column])) {
                $drift[] = "Existing table {$name} is missing expected column {$column}; manual review is required.";
                continue;
            }
            if ($definition['enum'] === null) {
                continue;
            }
            $liveValues = upgradeEnumType($liveColumns[$column]['type']);
            if ($liveValues === null) {
                $drift[] = "Column {$name}.{$column} is not an enum and cannot be changed additively.";
                continue;
            }
            if ($liveValues === $definition['enum']) {
                continue;
            }
            $unknownValues = array_values(array_diff($liveValues, $definition['enum']));
            if ($unknownValues) {
                $drift[] = "Column {$name}.{$column} contains values absent from the authoritative schema; shrinking the enum is refused.";
                continue;
            }
            $added = array_values(array_diff($definition['enum'], $liveValues));
            if (!$added) {
                continue;
            }
            // Preserve the live order and numeric indexes; append only missing values.
            $enums[] = [
                'table' => $name,
                'column' => $column,
                'values' => array_merge($liveValues, $added),
                'added' => $added,
            ];
        }
    }
    $nullable = [];
    if (isset($liveTableColumns['fp_orders'])) {
        foreach (['delivery_date', 'delivery_slot'] as $column) {
            if (isset($liveTableColumns['fp_orders'][$column])
                && strtoupper($liveTableColumns['fp_orders'][$column]['null']) === 'NO') {
                $nullable[] = 'fp_orders.' . $column;
            }
        }
    }
    if (isset($liveTableColumns['fp_paystack_transactions']['shop_id'])
        && strtoupper($liveTableColumns['fp_paystack_transactions']['shop_id']['null']) === 'NO') {
        $nullable[] = 'fp_paystack_transactions.shop_id';
    }
    return ['tables' => $missing, 'enums' => $enums, 'nullable' => $nullable, 'cleanup' => [], 'backfill' => [], 'drift' => $drift];
}

/**
 * Inspect only obsolete password-recovery artifacts. Additive upgrades are a
 * separate operation and are never included in this cleanup plan.
 *
 * @return array{tables: list<string>, enums: list<array{table: string, column: string, values: list<string>, added: list<string>}>, nullable: list<string>, cleanup: list<array{action: string, count: int}>, backfill: list<array{action: string, count: int}>, drift: list<string>}
 */
function upgradeRecoveryCleanupPlan(PDO $pdo, array $schema): array
{
    $cleanup = [];
    $drift = [];
    $existing = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'
           AND TABLE_NAME IN ('fp_users','fp_auth_credentials')"
    )->fetchAll(PDO::FETCH_COLUMN);
    $existingTables = array_map('strtolower', $existing);

    if (in_array('fp_users', $existingTables, true)) {
        $statement = $pdo->query('SHOW COLUMNS FROM `fp_users`');
        if ($statement === false) {
            throw new RuntimeException('Could not inspect the users table.');
        }
        $columns = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[strtolower((string) $column['Field'])] = true;
        }
        if (isset($columns['force_password_change'])) {
            $count = (int) $pdo->query(
                'SELECT COUNT(*) FROM `fp_users` WHERE `force_password_change` <> 0'
            )->fetchColumn();
            $cleanup[] = ['action' => 'clear_forced_reset_flags', 'count' => $count];
        }
    }

    if (in_array('fp_auth_credentials', $existingTables, true)) {
        $statement = $pdo->query('SHOW COLUMNS FROM `fp_auth_credentials`');
        if ($statement === false) {
            throw new RuntimeException('Could not inspect the auth_credentials table.');
        }
        $liveColumns = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $liveColumns[strtolower((string) $column['Field'])] = (string) $column['Type'];
        }
        if (!isset($liveColumns['purpose'])) {
            $drift[] = 'Existing table fp_auth_credentials is missing expected column purpose; manual review is required.';
        } else {
            $expected = $schema['tables']['fp_auth_credentials']['columns']['purpose']['enum'] ?? null;
            if (!is_array($expected) || $expected === []) {
                throw new RuntimeException('Authoritative credential-purpose definition is unavailable.');
            }
            $liveValues = upgradeEnumType($liveColumns['purpose']);
            if ($liveValues === null) {
                $drift[] = 'Column auth_credentials.purpose is not an enum and cannot be changed by recovery cleanup.';
            } else {
                $unknownValues = array_values(array_diff($liveValues, $expected));
                $missingValues = array_values(array_diff($expected, $liveValues));
                $legacyCleanupSafe = $unknownValues === ['password_reset']
                    && ($missingValues === [] || $missingValues === ['rider_setup']);
                if ($legacyCleanupSafe) {
                    $count = (int) $pdo->query(
                        "SELECT COUNT(*) FROM `fp_auth_credentials` WHERE `purpose`='password_reset'"
                    )->fetchColumn();
                    $cleanup[] = ['action' => 'delete_reset_credentials', 'count' => $count];
                } elseif ($unknownValues !== []) {
                    $drift[] = 'Column auth_credentials.purpose contains unsupported values; manual review is required.';
                }
            }
        }
    }

    return ['tables' => [], 'enums' => [], 'nullable' => [], 'cleanup' => $cleanup, 'backfill' => [], 'drift' => $drift];
}

/** Creation order preserves foreign keys without disabling FOREIGN_KEY_CHECKS. */
function upgradeCreationOrder(array $missing, array $schema): array
{
    $remaining = array_values($missing);
    $ordered = [];
    while ($remaining) {
        $progress = false;
        foreach ($remaining as $index => $table) {
            $dependencies = array_values(array_diff(
                $schema['tables'][$table]['references'],
                [$table],
                $ordered
            ));
            $blocked = false;
            foreach ($dependencies as $dependency) {
                if (in_array($dependency, $remaining, true)) {
                    $blocked = true;
                    break;
                }
            }
            if ($blocked) {
                continue;
            }
            $ordered[] = $table;
            unset($remaining[$index]);
            $progress = true;
        }
        if (!$progress) {
            throw new RuntimeException('Missing tables contain a circular foreign-key dependency; manual review is required.');
        }
        $remaining = array_values($remaining);
    }
    return $ordered;
}




                









function upgradeHasDdlPrivileges(PDO $pdo, string $database): bool
{
    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($grants as $grant) {
        if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', (string) $grant, $matches)) {
            continue;
        }
        $scope = str_replace('`', '', trim($matches[2]));
        if ($scope !== '*.*' && $scope !== $database . '.*') {
            continue;
        }
        $privileges = array_map('strtoupper', array_map('trim', explode(',', $matches[1])));
        if (in_array('ALL PRIVILEGES', $privileges, true)
            || (in_array('CREATE', $privileges, true) && in_array('ALTER', $privileges, true))) {
            return true;
        }
    }
    return false;
}

function upgradeOptions(array $arguments): array
{
    $options = ['apply' => false, 'backup_confirmed' => false, 'remove_password_recovery' => false, 'help' => false];
    foreach ($arguments as $argument) {
        if ($argument === '--apply') {
            $options['apply'] = true;
        } elseif ($argument === '--backup-confirmed=I_HAVE_A_VERIFIED_BACKUP') {
            $options['backup_confirmed'] = true;
        } elseif ($argument === '--remove-password-recovery') {
            $options['remove_password_recovery'] = true;
        } elseif ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } else {
            throw new RuntimeException('Unknown option: ' . $argument);
        }
    }
    return $options;
}

function upgradeUsage(): void
{
    echo <<<'HELP'
DUKIVARA additive schema upgrader

Default: dry run; no DDL and no seed data.
  php database/upgrade.php

Apply only with a verified backup and a privileged maintenance account:
  php database/upgrade.php --apply --backup-confirmed=I_HAVE_A_VERIFIED_BACKUP

Set DUKIVARA_UPGRADE_DB_USER and, when needed, DUKIVARA_UPGRADE_DB_PASS.
Do not put the password on the command line. The account must have CREATE and
ALTER on the target database. The runtime account is never modified.

Missing tables, appended enum values and nullable delivery-scheduling columns are
eligible by default. Missing columns and incompatible enums block apply; other
indexes, foreign keys and historical evidence require separate review. Existing
rows are never deleted or overwritten.

Add --remove-password-recovery for a cleanup-only dry run or apply. This mode
never creates tables or expands enums. Apply mode deletes only auth_credentials
rows whose purpose is 'password_reset', clears only users.force_password_change
flags, narrows the credential-purpose enum and drops only
users.force_password_change. A verified backup and a privileged maintenance
account are still required.
HELP;
    echo PHP_EOL;
}

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    $options = upgradeOptions(array_slice($argv, 1));
    if ($options['help']) {
        upgradeUsage();
        exit(0);
    }
    $root = dirname(__DIR__);
    $schema = upgradeReadSchema($root . '/database/fullshelf_ssd.sql');
    $config = require $root . '/config.environment.php';
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        throw new RuntimeException('Application database configuration is unavailable.');
    }
    $database = strtolower((string) ($config['db']['name'] ?? ''));
    if ($database !== $schema['database']) {
        throw new RuntimeException('Configured database does not match the authoritative schema target.');
    }
    $maintenanceUser = getenv('DUKIVARA_UPGRADE_DB_USER');
    $maintenancePassword = getenv('DUKIVARA_UPGRADE_DB_PASS');
    $user = $options['apply']
        ? (is_string($maintenanceUser) && $maintenanceUser !== '' ? $maintenanceUser : '')
        : (string) ($config['db']['user'] ?? '');
    $password = $options['apply']
        ? (is_string($maintenancePassword) ? $maintenancePassword : '')
        : (string) ($config['db']['pass'] ?? '');
    if ($user === '') {
        throw new RuntimeException('Apply mode requires DUKIVARA_UPGRADE_DB_USER in the environment.');
    }
    $dsn = 'mysql:host=' . (string) ($config['db']['host'] ?? '127.0.0.1')
        . ';port=' . (int) ($config['db']['port'] ?? 3306)
        . ';dbname=' . $database
        . ';charset=' . (string) ($config['db']['charset'] ?? 'utf8mb4');
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $plan = $options['remove_password_recovery']
        ? upgradeRecoveryCleanupPlan($pdo, $schema)
        : upgradePlan($pdo, $schema);
    echo 'Database: ' . $database . PHP_EOL;
    echo 'Mode: ' . ($options['apply'] ? 'apply' : 'dry run') . PHP_EOL;
    echo 'Scope: ' . ($options['remove_password_recovery']
        ? 'password-recovery cleanup only'
        : 'additive schema upgrade') . PHP_EOL;
    foreach ($plan['tables'] as $table) {
        echo 'CREATE missing table: ' . $table . PHP_EOL;
    }
    foreach ($plan['enums'] as $enum) {
        echo 'EXPAND enum: ' . $enum['table'] . '.' . $enum['column']
            . ' (append: ' . implode(', ', $enum['added']) . ')' . PHP_EOL;
    }
    foreach ($plan['nullable'] as $qualifiedColumn) {
        echo 'MAKE NULLABLE: ' . $qualifiedColumn . PHP_EOL;
    }
    foreach ($plan['backfill'] as $backfill) {
        echo 'BACKFILL ' . $backfill['action']
            . ' (' . $backfill['count'] . ' row(s))' . PHP_EOL;
    }
    foreach ($plan['cleanup'] as $cleanup) {
        if ($cleanup['action'] === 'delete_reset_credentials') {
            echo 'REMOVE retired reset credentials and narrow auth_credentials.purpose ('
                . $cleanup['count'] . ' row(s))' . PHP_EOL;
        } elseif ($cleanup['action'] === 'clear_forced_reset_flags') {
            echo 'CLEAR forced-reset flags and drop users.force_password_change ('
                . $cleanup['count'] . ' flagged row(s))' . PHP_EOL;
        }
    }
    foreach ($plan['drift'] as $message) {
        echo 'BLOCKED: ' . $message . PHP_EOL;
    }
    if ($plan['drift']) {
        exit(1);
    }
    if (!$plan['tables'] && !$plan['enums'] && !$plan['nullable'] && !$plan['cleanup'] && !$plan['backfill']) {
        echo ($options['remove_password_recovery']
            ? 'No password-recovery schema cleanup is required.'
            : 'No additive schema changes are required.') . PHP_EOL;
        exit(0);
    }
    if (!$options['apply']) {
        echo 'Dry run only; no changes were applied.' . PHP_EOL;
        exit(0);
    }
    if (!$options['backup_confirmed']) {
        throw new RuntimeException(
            'Apply mode requires --backup-confirmed=I_HAVE_A_VERIFIED_BACKUP after verifying a restorable backup.'
        );
    }
    if (!upgradeHasDdlPrivileges($pdo, $database)) {
        throw new RuntimeException(
            'The maintenance account lacks CREATE and ALTER on the target database. Keep the runtime account CRUD-only.'
        );
    }

    $completed = [];
    foreach ($plan['cleanup'] as $cleanup) {
        if ($cleanup['action'] === 'delete_reset_credentials') {
            if ($cleanup['count'] > 0) {
                $pdo->exec("DELETE FROM `fp_auth_credentials` WHERE `purpose`='password_reset'");
            }
            $definition = $schema['tables']['fp_auth_credentials']['columns']['purpose']['definition'] ?? null;
            if (!is_array($definition)) {
                throw new RuntimeException('Authoritative credential-purpose definition is unavailable.');
            }
            $pdo->exec('ALTER TABLE ' . upgradeIdentifier('fp_auth_credentials')
                . ' MODIFY ' . implode(' ', $definition));
            $completed[] = 'REMOVE retired reset credentials and narrow auth_credentials.purpose';
            echo 'Applied: REMOVE retired reset credentials and narrow auth_credentials.purpose' . PHP_EOL;
        } elseif ($cleanup['action'] === 'clear_forced_reset_flags') {
            if ($cleanup['count'] > 0) {
                $pdo->exec('UPDATE `fp_users` SET `force_password_change`=0 WHERE `force_password_change` <> 0');
            }
            $pdo->exec('ALTER TABLE ' . upgradeIdentifier('fp_users') . ' DROP COLUMN ' . upgradeIdentifier('force_password_change'));
            $completed[] = 'CLEAR forced-reset flags and drop users.force_password_change';
            echo 'Applied: CLEAR forced-reset flags and drop users.force_password_change' . PHP_EOL;
        }
    }

    if (!$options['remove_password_recovery']) {
        foreach (upgradeCreationOrder($plan['tables'], $schema) as $table) {
            $pdo->exec(implode(' ', $schema['tables'][$table]['tokens']));
            $completed[] = 'CREATE ' . $table;
            echo 'Applied: CREATE ' . $table . PHP_EOL;
        }
        foreach ($plan['nullable'] as $qualifiedColumn) {
            [$table, $column] = explode('.', $qualifiedColumn, 2);
            $definition = $schema['tables'][$table]['columns'][$column]['definition'] ?? null;
            if (!is_array($definition)) {
                throw new RuntimeException('Authoritative nullable-column definition is unavailable.');
            }
            $pdo->exec('ALTER TABLE ' . upgradeIdentifier($table)
                . ' MODIFY ' . implode(' ', $definition));
            $completed[] = 'MAKE NULLABLE ' . $qualifiedColumn;
            echo 'Applied: MAKE NULLABLE ' . $qualifiedColumn . PHP_EOL;
        }
        foreach ($plan['enums'] as $enum) {
            $quotedValues = array_map(static fn (string $value): string => $pdo->quote($value), $enum['values']);
            $sql = 'ALTER TABLE ' . upgradeIdentifier($enum['table'])
                . ' MODIFY ' . upgradeIdentifier($enum['column'])
                . ' ENUM(' . implode(',', $quotedValues) . ')';
            // MODIFY replaces the complete column definition, so preserve all original attributes.
            $definition = array_slice(
                $schema['tables'][$enum['table']]['columns'][$enum['column']]['definition'],
                1
            );
            $enumEnd = array_search(')', $definition, true);
            if ($enumEnd === false) {
                throw new RuntimeException('Could not preserve the complete enum column definition.');
            }
            $suffix = trim(implode(' ', array_slice($definition, $enumEnd + 1)));
            if ($suffix !== '') {
                $sql .= ' ' . $suffix;
            }
            $pdo->exec($sql);
            $completed[] = 'EXPAND ' . $enum['table'] . '.' . $enum['column'];
            echo 'Applied: EXPAND ' . $enum['table'] . '.' . $enum['column'] . PHP_EOL;
        }
    }
    $verification = $options['remove_password_recovery']
        ? upgradeRecoveryCleanupPlan($pdo, $schema)
        : upgradePlan($pdo, $schema);
    if ($verification['drift'] || $verification['tables'] || $verification['enums'] || $verification['nullable'] || $verification['cleanup'] || $verification['backfill']) {
        throw new RuntimeException($options['remove_password_recovery']
            ? 'Post-cleanup verification found remaining recovery schema artifacts.'
            : 'Post-upgrade verification did not reach the expected additive schema state.');
    }
    echo ($options['remove_password_recovery']
        ? 'Password-recovery cleanup verified.'
        : 'Additive upgrade verified.') . ' Applied operations: ' . count($completed) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Upgrade stopped: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
