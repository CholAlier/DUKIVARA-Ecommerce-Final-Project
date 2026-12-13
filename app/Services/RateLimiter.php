<?php

declare(strict_types=1);

/*
 * AI Contribution: 35%
 * Independent Contribution: 65%
 *
 * AI-assisted sections:
 * - Help with the sliding-window query and the hashed-key storage.
 *
 * Independently developed:
 * - The decision to rate-limit sign-in, registration and the contact form.
 * - The limits and time windows applied to each flow.
 */

final class RateLimiter
{
    private PDO $pdo;
    private string $hashKey;

    public function __construct(PDO $pdo, string $hashKey)
    {
        $this->pdo = $pdo;
        $this->hashKey = $hashKey;
    }

    public function identifierHash(string $identifier): string
    {
        return hash_hmac('sha256', strtolower(trim($identifier)), $this->hashKey);
    }

    public function tooMany(string $action, string $identifier, string $ip, int $max = 10, int $windowMinutes = 15): bool
    {
        $windowMinutes = max(1, min(1440, $windowMinutes));
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM fp_login_attempts
             WHERE action=? AND attempted_at >= (NOW() - INTERVAL ' . $windowMinutes . ' MINUTE)
               AND (identifier_hash=? OR ip_address=?)'
        );
        $stmt->execute([$action, $this->identifierHash($identifier), $ip]);
        return (int)$stmt->fetchColumn() >= $max;
    }

    public function record(string $action, string $identifier, string $ip, ?string $phone = null, string $outcome = 'failure'): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO fp_login_attempts(phone,identifier_hash,action,outcome,ip_address) VALUES(?,?,?,?,?)'
        );
        $stmt->execute([
            $phone !== null && $phone !== '' ? substr($phone, 0, 30) : null,
            $this->identifierHash($identifier),
            substr($action, 0, 40),
            substr($outcome, 0, 20),
            substr($ip, 0, 45),
        ]);
    }

    public function clearIdentifier(string $action, string $identifier): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM fp_login_attempts WHERE action=? AND identifier_hash=?');
        $stmt->execute([$action, $this->identifierHash($identifier)]);
    }
}
