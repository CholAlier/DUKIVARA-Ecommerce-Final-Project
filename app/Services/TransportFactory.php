<?php

declare(strict_types=1);

/*
 * AI Contribution: 25%
 * Independent Contribution: 75%
 *
 * AI-assisted sections:
 * - Suggestions for the driver-selection switch.
 *
 * Independently developed:
 * - The decision to select email and SMS drivers from configuration.
 * - The default of a disabled transport when nothing is configured.
 */

final class TransportFactory
{
    public static function email(array $config): EmailTransport
    {
        $driver = strtolower((string)($config['email_driver'] ?? 'disabled'));
        return $driver === 'smtp'
            ? new SmtpEmailTransport($config['smtp'] ?? [])
            : new DisabledEmailTransport();
    }

    public static function sms(array $config): SmsTransport
    {
        $driver = strtolower((string)($config['sms_driver'] ?? 'disabled'));
        return $driver === 'http'
            ? new HttpSmsTransport($config['sms'] ?? [])
            : new DisabledSmsTransport();
    }
}
