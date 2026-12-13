<?php

declare(strict_types=1);

/*
 * AI Contribution: 32%
 * Independent Contribution: 68%
 *
 * AI-assisted sections:
 * - Help with the list of checks and the output formatting.
 *
 * Independently developed:
 * - The decision to provide an environment and storage preflight check.
 * - Which checks matter for deployment (configuration, storage and database connectivity).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/config.environment.php';
$checks = [];
$failed = 0;

function healthCheck(array &$checks, array &$failed, string $name, bool $ok, string $detail = ''): void
{
    $checks[] = ['name' => $name, 'status' => $ok ? 'pass' : 'fail', 'detail' => $detail];
    if (!$ok) {
        $failed['count']++;
    }
}

$state = ['count' => 0];
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['db']['host'], $config['db']['port'], $config['db']['name']),
        $config['db']['user'],
        $config['db']['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->query('SELECT 1');
    healthCheck($checks, $state, 'database_connection', true);
} catch (Throwable $error) {
    healthCheck($checks, $state, 'database_connection', false, 'Database query failed');
}

foreach ([
    'storage/documents' => dirname(__DIR__) . '/storage/documents',
    'storage/backups' => dirname(__DIR__) . '/storage/backups',
    'storage/logs' => dirname(__DIR__) . '/storage/logs',
] as $name => $path) {
    healthCheck($checks, $state, $name, is_dir($path) && is_writable($path), $path);
}

$errorLog = dirname(__DIR__) . '/storage/logs/php-error.log';
if (is_file($errorLog)) {
    $bytes = (int) filesize($errorLog);
    healthCheck($checks, $state, 'php_error_log_size', $bytes < 100 * 1024 * 1024, sprintf('%d bytes', $bytes));
}

$freeBytes = @disk_free_space(dirname(__DIR__)) ?: 0;
healthCheck($checks, $state, 'disk_free_space', $freeBytes >= 1024 * 1024 * 1024, sprintf('%d bytes', $freeBytes));

$uploadScanMode = strtolower((string) ($config['security']['upload_scan_mode'] ?? 'disabled'));
healthCheck($checks, $state, 'upload_malware_scan', $uploadScanMode === 'required', 'mode=' . $uploadScanMode);

$report = ['timestamp' => gmdate('c'), 'failed' => $state['count'], 'checks' => $checks];
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($state['count'] === 0 ? 0 : 1);
