<?php

declare(strict_types=1);

/*
 * AI Contribution: 42%
 * Independent Contribution: 58%
 *
 * AI-assisted sections:
 * - Help with the SMTP client details and the HTTP SMS request handling.
 *
 * Independently developed:
 * - The decision to keep transports behind the shared contracts and to default to disabled.
 * - The configuration each transport reads and the safe fallbacks when it is missing.
 *
 * This declaration is shared by the disabled, SMTP email and HTTP SMS transport classes.
 */

final class SmtpEmailTransport implements EmailTransport
{
    private string $host;
    private int $port;
    private string $username;
    private string $password;
    private string $from;
    private string $fromName;
    private string $encryption;

    public function __construct(array $config)
    {
        $this->host = trim((string)($config['host'] ?? ''));
        $this->port = (int)($config['port'] ?? 587);
        $this->username = (string)($config['username'] ?? '');
        $this->password = (string)($config['password'] ?? '');
        $this->from = trim((string)($config['from'] ?? ''));
        $this->fromName = trim((string)($config['from_name'] ?? 'DUKIVARA'));
        $this->encryption = strtolower((string)($config['encryption'] ?? 'tls'));
    }

    public function isConfigured(): bool
    {
        if (!function_exists('curl_init') || $this->host === '' || $this->from === ''
            || !in_array($this->encryption, ['tls', 'ssl', 'none'], true)) {
            return false;
        }
        $protocols = curl_version()['protocols'] ?? [];
        return in_array($this->encryption === 'ssl' ? 'smtps' : 'smtp', $protocols, true);
    }

    public function send(string $to, string $subject, string $textBody): void
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Email delivery is not configured.');
        }
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\r\n]/', $to . $subject . $this->from . $this->fromName) === 1) {
            throw new RuntimeException('Invalid email delivery details.');
        }

        $scheme = $this->encryption === 'ssl' ? 'smtps' : 'smtp';
        $message = "From: {$this->fromName} <{$this->from}>\r\n"
            . "To: {$to}\r\n"
            . "Subject: {$subject}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . $textBody;
        $position = 0;
        $length = strlen($message);
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('Email delivery could not start.');
        }

        curl_setopt_array($curl, [
            CURLOPT_URL => "{$scheme}://{$this->host}:{$this->port}",
            CURLOPT_MAIL_FROM => $this->from,
            CURLOPT_MAIL_RCPT => [$to],
            CURLOPT_UPLOAD => true,
            CURLOPT_READFUNCTION => static function ($handle, $stream, $size) use (&$position, $message, $length): string {
                if ($position >= $length) {
                    return '';
                }
                $chunk = substr($message, $position, (int)$size);
                $position += strlen($chunk);
                return $chunk;
            },
            CURLOPT_INFILESIZE => $length,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($this->encryption === 'tls') {
            curl_setopt($curl, CURLOPT_USE_SSL, CURLUSESSL_ALL);
        }
        if ($this->username !== '') {
            curl_setopt($curl, CURLOPT_USERNAME, $this->username);
            curl_setopt($curl, CURLOPT_PASSWORD, $this->password);
            curl_setopt($curl, CURLOPT_LOGIN_OPTIONS, 'AUTH=PLAIN');
        }

        $sent = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($sent === false || $errorNumber !== 0 || $status < 200 || $status >= 300) {
            error_log('DUKIVARA SMTP delivery failed with transport error ' . $errorNumber . '.');
            throw new RuntimeException('Email delivery failed.');
        }
    }
}
