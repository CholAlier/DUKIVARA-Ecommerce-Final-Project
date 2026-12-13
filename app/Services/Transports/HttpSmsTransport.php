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

final class HttpSmsTransport implements SmsTransport
{
    private string $endpoint;
    private string $token;
    private string $senderId;
    private int $timeout;

    public function __construct(array $config)
    {
        $this->endpoint = trim((string)($config['endpoint'] ?? ''));
        $this->token = (string)($config['token'] ?? '');
        $this->senderId = trim((string)($config['sender_id'] ?? 'DUKIVARA'));
        $this->timeout = max(3, min(30, (int)($config['timeout'] ?? 10)));
    }

    public function isConfigured(): bool
    {
        return function_exists('curl_init')
            && str_starts_with($this->endpoint, 'https://')
            && $this->token !== ''
            && $this->senderId !== '';
    }

    public function send(string $to, string $message): void
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('SMS delivery is not configured.');
        }
        if (preg_match('/^\+233[0-9]{9}$/', $to) !== 1) {
            throw new RuntimeException('Invalid SMS destination.');
        }

        $payload = json_encode([
            'from' => $this->senderId,
            'to' => $to,
            'message' => $message,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('SMS delivery could not start.');
        }
        curl_setopt_array($curl, [
            CURLOPT_URL => $this->endpoint,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $this->token,
            ],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $response = curl_exec($curl);
        $errorNumber = curl_errno($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($response === false || $errorNumber !== 0 || $status < 200 || $status >= 300) {
            error_log('DUKIVARA SMS delivery failed with transport error ' . $errorNumber . '.');
            throw new RuntimeException('SMS delivery failed.');
        }
    }
}
