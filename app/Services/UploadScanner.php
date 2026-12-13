<?php

declare(strict_types=1);

/*
 * AI Contribution: 31%
 * Independent Contribution: 69%
 *
 * AI-assisted sections:
 * - Help with the optional external scanner invocation and its failure handling.
 *
 * Independently developed:
 * - The decision that both upload flows pass files through a malware scan.
 * - The rule that scanning is configuration-driven and safe when disabled.
 */

final class UploadScanner
{
    public static function scan(string $path): void
    {
        $mode = strtolower(trim((string) getenv('DUKIVARA_UPLOAD_SCAN_MODE')));
        if ($mode === '' || $mode === 'disabled') {
            return;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('The uploaded file could not be scanned.');
        }

        $binary = trim((string) getenv('DUKIVARA_CLAMAV_BINARY'));
        $binary = $binary !== '' ? $binary : 'clamdscan';
        $timeout = max(5, min(120, (int) (getenv('DUKIVARA_UPLOAD_SCAN_TIMEOUT') ?: '30')));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            escapeshellarg($binary) . ' --no-summary --fdpass ' . escapeshellarg($path),
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            if ($mode === 'required') {
                throw new RuntimeException('Malware scanning is unavailable. Upload rejected.');
            }
            return;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $deadline = microtime(true) + $timeout;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('Malware scan timed out. Upload rejected.');
            }
            usleep(10000);
        } while (true);

        $exitCode = $status['exitcode'];
        proc_close($process);

        if ($exitCode === 1) {
            throw new RuntimeException('Malware was detected in the uploaded file.');
        }
        if ($exitCode !== 0) {
            $detail = trim((string) ($stderr !== '' ? $stderr : $stdout));
            error_log('Upload malware scan failed: ' . substr($detail, 0, 500));
            if ($mode === 'required') {
                throw new RuntimeException('Malware scanning failed. Upload rejected.');
            }
        }
    }
}
