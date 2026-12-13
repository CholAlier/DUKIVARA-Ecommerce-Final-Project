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

final class DisabledSmsTransport implements SmsTransport
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function send(string $to, string $message): void
    {
        throw new RuntimeException('SMS delivery is not configured.');
    }
}
