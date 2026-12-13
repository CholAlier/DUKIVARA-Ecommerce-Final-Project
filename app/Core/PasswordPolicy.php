<?php

declare(strict_types=1);

/*
 * AI Contribution: 28%
 * Independent Contribution: 72%
 *
 * AI-assisted sections:
 * - Help turning my password requirements into a reusable validation method.
 * - Suggestions for the strength-check feedback.
 *
 * Independently developed:
 * - The password policy itself (8-72 characters with an uppercase letter, lowercase letter, number and special character).
 * - The decision that login and current-password fields stay unrestricted for existing credentials.
 * - The requirement messages shown to users on the four password forms.
 */

final class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 72;
    public const REQUIREMENTS = 'Use at least 8 characters, including an uppercase letter, lowercase letter, number and a special character';

    public static function requirements(): string
    {
        return self::REQUIREMENTS;
    }

    public static function problem(string $password): ?string
    {
        if (strlen($password) < self::MIN_LENGTH) {
            return 'Use at least 8 characters.';
        }
        if (strlen($password) > self::MAX_LENGTH) {
            return 'Use no more than 72 characters.';
        }
        if (preg_match('/[A-Z]/', $password) !== 1) {
            return 'Add at least one uppercase letter.';
        }
        if (preg_match('/[a-z]/', $password) !== 1) {
            return 'Add at least one lowercase letter.';
        }
        if (preg_match('/[0-9]/', $password) !== 1) {
            return 'Add at least one number.';
        }
        if (preg_match('/[^A-Za-z0-9\s]/', $password) !== 1) {
            return 'Add at least one special character.';
        }
        return null;
    }

    public static function valid(string $password): bool
    {
        return self::problem($password) === null;
    }
}
