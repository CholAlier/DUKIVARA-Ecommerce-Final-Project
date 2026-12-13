<?php

declare(strict_types=1);

/*
 * AI Contribution: 39%
 * Independent Contribution: 61%
 *
 * AI-assisted sections:
 * - Help with the dump command construction and the file writing.
 *
 * Independently developed:
 * - The decision to back up the database before any maintenance.
 * - The rules that the script is CLI-only and writes to storage/backups.
 */

require_once dirname(__DIR__) . '/config.environment.php';

$config = require dirname(__DIR__) . '/config.environment.php';
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['help', 'encrypt', 'output:']);
if (isset($options['help'])) {
    echo "Usage: php scripts/backup.php [--encrypt] [--output=path]\n";
    exit(0);
}

$timestamp = gmdate('Ymd-His');
$backupDir = dirname(__DIR__) . '/storage/backups';
if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "Could not create backup directory.\n");
    exit(1);
}

$defaultOutput = $backupDir . '/fullshelf-' . $timestamp . '.sql.gz';
$output = isset($options['output']) ? (string) $options['output'] : $defaultOutput;
$output = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $output);
if (!str_starts_with($output, DIRECTORY_SEPARATOR) && !preg_match('/^[A-Za-z]:\\\\/', $output)) {
    $output = dirname(__DIR__) . DIRECTORY_SEPARATOR . $output;
}
$outputDir = dirname($output);
if (!is_dir($outputDir) && !mkdir($outputDir, 0700, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Could not create backup output directory.\n");
    exit(1);
}

$mysqldump = trim((string) (getenv('DUKIVARA_MYSQLDUMP_BINARY') ?: 'mysqldump'));
$configFile = $backupDir . '/.mysqldump-' . bin2hex(random_bytes(8)) . '.cnf';
$configContents = "[client]\n"
    . 'host="' . str_replace(['"', '\\'], ['""', '\\\\'], $config['db']['host']) . '"' . "\n"
    . 'port=' . $config['db']['port'] . "\n"
    . 'user="' . str_replace(['"', '\\'], ['""', '\\\\'], $config['db']['user']) . '"' . "\n"
    . 'password="' . str_replace(['"', '\\'], ['""', '\\\\'], $config['db']['pass']) . '"' . "\n";
if (@file_put_contents($configFile, $configContents) === false) {
    fwrite(STDERR, "Could not create temporary MySQL credentials.\n");
    exit(1);
}
@chmod($configFile, 0600);

$command = escapeshellarg($mysqldump)
    . ' --defaults-extra-file=' . escapeshellarg($configFile)
    . ' --single-transaction --routines --triggers --events --set-gtid-purged=OFF '
    . escapeshellarg($config['db']['name']);

$pipes = [];
$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
if (!is_resource($process)) {
    @unlink($configFile);
    fwrite(STDERR, "Could not start mysqldump.\n");
    exit(1);
}

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);
@unlink($configFile);

if ($exitCode !== 0) {
    fwrite(STDERR, "mysqldump failed: " . trim($stderr) . "\n");
    exit(1);
}

$plainOutput = $output;
if (!str_ends_with(strtolower($plainOutput), '.sql.gz')) {
    $plainOutput .= '.sql.gz';
}
if (!extension_loaded('zlib')) {
    fwrite(STDERR, "PHP zlib is required to create compressed backups.\n");
    exit(1);
}

$handle = @gzopen($plainOutput, 'wb9');
if ($handle === false) {
    fwrite(STDERR, "Could not write backup: {$plainOutput}\n");
    exit(1);
}
gzwrite($handle, $stdout);
gzclose($handle);
@chmod($plainOutput, 0600);

$finalOutput = $plainOutput;
if (isset($options['encrypt'])) {
    $key = (string) (getenv('DUKIVARA_BACKUP_ENCRYPTION_KEY') ?: '');
    if (strlen($key) < 32) {
        @unlink($plainOutput);
        fwrite(STDERR, "DUKIVARA_BACKUP_ENCRYPTION_KEY must contain at least 32 characters.\n");
        exit(1);
    }

    $encryptedOutput = $plainOutput . '.enc';
    $env = array_merge($_ENV, getenv() ?: []);
    $env['DUKIVARA_BACKUP_ENCRYPTION_KEY'] = $key;
    $encryptCommand = escapeshellarg((string) (getenv('DUKIVARA_OPENSSL_BINARY') ?: 'openssl'))
        . ' enc -aes-256-cbc -salt -pbkdf2 '
        . '-pass env:DUKIVARA_BACKUP_ENCRYPTION_KEY '
        . '-in ' . escapeshellarg($plainOutput)
        . ' -out ' . escapeshellarg($encryptedOutput);
    $encrypt = proc_open($encryptCommand, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $encryptPipes, null, $env, ['bypass_shell' => true]);
    if (!is_resource($encrypt)) {
        @unlink($plainOutput);
        fwrite(STDERR, "Could not start OpenSSL.\n");
        exit(1);
    }
    $encryptStderr = stream_get_contents($encryptPipes[2]);
    fclose($encryptPipes[1]);
    fclose($encryptPipes[2]);
    $encryptCode = proc_close($encrypt);
    if ($encryptCode !== 0) {
        @unlink($plainOutput);
        @unlink($encryptedOutput);
        fwrite(STDERR, "Backup encryption failed: " . trim($encryptStderr) . "\n");
        exit(1);
    }
    @unlink($plainOutput);
    @chmod($encryptedOutput, 0600);
    $finalOutput = $encryptedOutput;
}

if (!is_file($finalOutput) || filesize($finalOutput) === 0) {
    fwrite(STDERR, "Backup verification failed.\n");
    exit(1);
}

echo "Backup created and verified: {$finalOutput}\n";
