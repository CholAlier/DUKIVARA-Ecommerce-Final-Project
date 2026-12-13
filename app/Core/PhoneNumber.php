<?php

declare(strict_types=1);

/*
 * AI Contribution: 26%
 * Independent Contribution: 74%
 *
 * AI-assisted sections:
 * - Help with the regular expressions for the accepted Ghana phone formats.
 *
 * Independently developed:
 * - The decision to normalise all Ghana numbers to E.164 (+233XXXXXXXXX).
 * - The accepted input formats and where the helper is applied across registration and profiles.
 */

final class PhoneNumber
{
    /**
     * Normalise a Ghana phone number to E.164 (+233XXXXXXXXX).
     * Accepts 0XX-XXX-XXXX (10 digits), +233XXXXXXXXX, or bare 9-digit numbers.
     */
    public static function normalize(string $input): string
    {
        return self::normalizeGhana($input);
    }

    public static function normalizeGhana(string $input): string
    {
        $value = trim($input);
        if ($value === '' || preg_match('/^[0-9+().\s-]+$/', $value) !== 1) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        // 0XX format → strip leading 0, prepend 233
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            $digits = '233' . substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '233' . $digits;
        }

        return '+' . $digits;
    }

    public static function isValid(string $input): bool
    {
        return self::isValidGhana($input);
    }

    public static function isValidGhana(string $input): bool
    {
        return preg_match('/^\+233[0-9]{9}$/', self::normalizeGhana($input)) === 1;
    }

    /** All numbers on DUKIVARA are Ghana numbers. */
    public static function normalizeRetailer(string $input): string
    {
        return self::normalizeGhana($input);
    }

    public static function isValidRetailer(string $input): bool
    {
        return self::isValidGhana($input);
    }
}
