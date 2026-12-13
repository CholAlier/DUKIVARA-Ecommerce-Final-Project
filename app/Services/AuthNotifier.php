<?php

declare(strict_types=1);

/*
 * AI Contribution: 44%
 * Independent Contribution: 56%
 *
 * AI-assisted sections:
 * - Help with the notification message bodies and the transport hand-off.
 * - Suggestions for turning verification tokens into the links sent to users.
 *
 * Independently developed:
 * - The decision that email transport must fail closed when it is not configured.
 * - Which events notify the user and what each message must contain.
 * - The wiring between verification tokens and the notification links.
 */

final class AuthNotifier
{
    private EmailTransport $email;
    private SmsTransport $sms;
    private string $baseUrl;
    private bool $isProduction;

    public function __construct(array $config, ?EmailTransport $email = null, ?SmsTransport $sms = null)
    {
        $this->email = $email ?? TransportFactory::email($config['auth'] ?? []);
        $this->sms = $sms ?? TransportFactory::sms($config['auth'] ?? []);
        $this->baseUrl = rtrim((string)($config['app']['base_url'] ?? ''), '/');
        $this->isProduction = ($config['app']['environment'] ?? 'production') === 'production';
    }

    public function emailConfigured(): bool
    {
        return $this->baseUrl !== ''
            && (!$this->isProduction || str_starts_with(strtolower($this->baseUrl), 'https://'))
            && $this->email->isConfigured();
    }

    public function sendEmailVerification(string $to, string $token, int $expiresMinutes): void
    {
        $url = $this->actionUrl('verify-contact', ['channel' => 'email', 'token' => $token]);
        $body = "DUKIVARA — Keep your shelves full.\n\n"
            . "Confirm this email for your account:\n{$url}\n\n"
            . "The link expires in {$expiresMinutes} minutes and can be used only once. Sign in before confirming it.";
        $this->email->send($to, 'DUKIVARA email verification', $body);
    }


    public function sendPasswordChanged(array $user): void
    {
        if (!empty($user['email']) && !empty($user['email_verified_at']) && $this->email->isConfigured()) {
            try {
                $this->email->send(
                    (string)$user['email'],
                    'DUKIVARA password changed',
                    "DUKIVARA: Your account password was changed. If this was not you, contact an administrator immediately."
                );
            } catch (Throwable $e) {
                error_log('DUKIVARA password-change email notification failed.');
            }
        }
        $phone = (string)($user['phone_e164'] ?? $user['phone'] ?? '');
        if ($phone !== '' && !empty($user['phone_verified_at']) && $this->sms->isConfigured()) {
            try {
                $this->sms->send(
                    $phone,
                    'DUKIVARA: Your account password was changed. If this was not you, contact an administrator immediately.'
                );
            } catch (Throwable $e) {
                error_log('DUKIVARA password-change SMS notification failed.');
            }
        }
    }

    private function actionUrl(string $route, array $parameters): string
    {
        if ($this->isProduction && !str_starts_with(strtolower($this->baseUrl), 'https://')) {
            throw new RuntimeException('HTTPS is required for authentication email links.');
        }
        return $this->baseUrl . '/?' . http_build_query(['r' => $route] + $parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
