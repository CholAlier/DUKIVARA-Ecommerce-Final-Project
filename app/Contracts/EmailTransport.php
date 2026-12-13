<?php

declare(strict_types=1);

/*
 * AI Contribution: 23%
 * Independent Contribution: 77%
 *
 * AI-assisted sections:
 * - Review of the interface method signatures.
 *
 * Independently developed:
 * - The decision to abstract email and SMS behind small transport interfaces.
 * - The methods each transport must provide and how the application depends on the abstraction.
 *
 * This declaration is shared by the EmailTransport and SmsTransport contracts.
 */

interface EmailTransport
{
    public function isConfigured(): bool;

    public function send(string $to, string $subject, string $textBody): void;
}
