<?php

declare(strict_types=1);

/*
 * AI Contribution: 47%
 * Independent Contribution: 53%
 *
 * AI-assisted sections:
 * - Help with hashing the verification secrets and the attempt-limiting logic.
 *
 * Independently developed:
 * - The verification rules (secrets are hashed, expiring and attempt-limited).
 * - The flow that verifies a contact detail before the account is used.
 * - The decision that contact verification is separate from sign-in.
 */

final class ContactVerificationService
{
    private PDO $pdo;
    private AuthNotifier $notifier;
    private RateLimiter $limiter;
    private string $hashKey;
    private ?int $lastCredentialId = null;

    public function __construct(PDO $pdo, AuthNotifier $notifier, RateLimiter $limiter, string $hashKey)
    {
        $this->pdo = $pdo;
        $this->notifier = $notifier;
        $this->limiter = $limiter;
        $this->hashKey = $hashKey;
    }

    public function requestContactVerification(int $userId, string $email, string $ip): array
    {
        $email = $this->normalizeEmail($email);
        if ($email === '') {
            return [false, 'Enter a valid email address.'];
        }
        $stmt = $this->pdo->prepare("SELECT * FROM fp_users WHERE id=? AND role IN ('shop','wholesaler','admin')");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            return [false, 'Account not found.'];
        }
        if ($this->emailInUse($email, $userId)) {
            return [false, 'That email address is already in use by another account.'];
        }
        if (!$this->notifier->emailConfigured()) {
            return [false, 'Email delivery is not configured. Ask an administrator to verify the email instead.'];
        }
        if ($this->limiter->tooMany('contact_verification_request', $email, $ip, 3, 15)) {
            return [false, 'Verification requests are temporarily rate limited. Try again later.'];
        }
        $this->limiter->record('contact_verification_request', $email, $ip, null, 'requested');

        try {
            $this->issueContactVerification($userId, $email, $ip);
            audit('contact_verification_requested', 'user', $userId, 'email');
            return [true, 'A single-use verification link was sent to the email address.'];
        } catch (Throwable $e) {
            error_log('DUKIVARA contact verification request could not be delivered.');
            return [false, 'The verification message could not be delivered. No success is claimed.'];
        }
    }

    public function verifyEmailContact(int $userId, string $token, string $ip): array
    {
        return $this->consumeContactCredential($userId, 'email_verify', 'email', null, $token, $ip);
    }

    private function issueContactVerification(int $userId, string $email, string $ip): void
    {
        $secret = $this->issueCredential($userId, 'email_verify', 'email', $email, $ip, 30);
        try {
            $this->notifier->sendEmailVerification($email, $secret, 30);
        } catch (Throwable $e) {
            $this->markLastCredentialUsed();
            throw $e;
        }
    }

    private function issueCredential(int $userId, string $purpose, string $channel, string $destination, string $ip, int $expiresMinutes): string
    {
        $secret = bin2hex(random_bytes(32));
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE fp_auth_credentials SET used_at=NOW()
                 WHERE user_id=? AND purpose=? AND channel=? AND used_at IS NULL'
            );
            $stmt->execute([$userId, $purpose, $channel]);
            $stmt = $this->pdo->prepare(
                'INSERT INTO fp_auth_credentials(user_id,purpose,channel,destination,destination_hash,secret_hash,expires_at,max_attempts,request_ip)
                 VALUES(?,?,?,?,?,?,?,?,?)'
            );
            $stmt->execute([
                $userId,
                $purpose,
                $channel,
                $destination,
                $this->destinationHash($channel, $destination),
                $this->secretHash($purpose, $channel, $secret),
                date('Y-m-d H:i:s', time() + $expiresMinutes * 60),
                5,
                substr($ip, 0, 45),
            ]);
            $this->lastCredentialId = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $secret;
    }

    private function consumeContactCredential(int $userId, string $purpose, string $channel, ?string $destination, string $secret, string $ip): array
    {
        $identifier = 'email-token';
        if ($this->limiter->tooMany('contact_verify', $identifier, $ip, 20, 15)) {
            return [false, 'Too many verification attempts. Try again later.'];
        }

        $this->pdo->beginTransaction();
        try {
            $credential = $this->lockCredential($purpose, $channel, $destination, $secret);
            if (!$credential || (int)$credential['user_id'] !== $userId) {
                $this->pdo->commit();
                $this->limiter->record('contact_verify', $identifier, $ip, $destination, 'failure');
                return [false, 'Invalid or expired verification details.'];
            }
            if (!empty($credential['used_at']) || strtotime((string)$credential['expires_at']) < time()
                || (int)$credential['attempts'] >= (int)$credential['max_attempts']
                || !hash_equals((string)$credential['secret_hash'], $this->secretHash($purpose, $channel, $secret))) {
                $this->failCredential((int)$credential['id'], (int)$credential['attempts'], (int)$credential['max_attempts']);
                $this->pdo->commit();
                $this->limiter->record('contact_verify', $identifier, $ip, $destination, 'failure');
                return [false, 'Invalid or expired verification details.'];
            }

            $newDestination = (string)$credential['destination'];
            if ($channel === 'email' && $this->emailInUse($newDestination, $userId)) {
                $this->pdo->commit();
                return [false, 'That email address is already in use by another account.'];
            }
            $stmt = $this->pdo->prepare('SELECT * FROM fp_users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user || !in_array($user['role'], ['shop', 'wholesaler', 'admin'], true)) {
                $this->pdo->rollBack();
                return [false, 'Account not found.'];
            }
            $stmt = $this->pdo->prepare(
                'UPDATE fp_users SET email=?,email_verified_at=NOW(),session_version=session_version+1 WHERE id=?'
            );
            $stmt->execute([$newDestination, $userId]);
            $stmt = $this->pdo->prepare('UPDATE fp_auth_credentials SET used_at=NOW() WHERE id=?');
            $stmt->execute([(int)$credential['id']]);
            $this->invalidatePurpose($userId, $purpose);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        audit('contact_verified', 'user', $userId, 'email');
        return [true, 'Your email address has been verified.'];
    }

    private function lockCredential(string $purpose, string $channel, ?string $destination, string $secret): ?array
    {
        if ($destination !== null) {
            $sql = 'SELECT * FROM fp_auth_credentials
                    WHERE purpose=? AND channel=? AND destination_hash=? AND used_at IS NULL
                    ORDER BY id DESC LIMIT 1 FOR UPDATE';
            $params = [$purpose, $channel, $this->destinationHash($channel, $destination)];
        } else {
            $sql = 'SELECT * FROM fp_auth_credentials
                    WHERE purpose=? AND channel=? AND secret_hash=? AND used_at IS NULL
                    ORDER BY id DESC LIMIT 1 FOR UPDATE';
            $params = [$purpose, $channel, $this->secretHash($purpose, $channel, $secret)];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    }

    private function markLastCredentialUsed(): void
    {
        if ($this->lastCredentialId === null) {
            return;
        }
        $stmt = $this->pdo->prepare('UPDATE fp_auth_credentials SET used_at=NOW() WHERE id=? AND used_at IS NULL');
        $stmt->execute([$this->lastCredentialId]);
        $this->lastCredentialId = null;
    }

    private function failCredential(int $credentialId, int $attempts, int $maxAttempts): void
    {
        $attempts++;
        $used = $attempts >= $maxAttempts ? date('Y-m-d H:i:s') : null;
        $stmt = $this->pdo->prepare('UPDATE fp_auth_credentials SET attempts=?,used_at=? WHERE id=?');
        $stmt->execute([$attempts, $used, $credentialId]);
    }

    private function emailInUse(string $email, int $exceptUserId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM fp_users WHERE email=? AND id<>?');
        $stmt->execute([strtolower($email), $exceptUserId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function normalizeEmail(string $email): string
    {
        $email = strtolower(trim($email));
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254 ? $email : '';
    }

    private function destinationHash(string $channel, string $destination): string
    {
        return hash_hmac('sha256', $channel . '|' . strtolower($destination), $this->hashKey);
    }

    private function secretHash(string $purpose, string $channel, string $secret): string
    {
        return hash_hmac('sha256', $purpose . '|' . $channel . '|' . $secret, $this->hashKey);
    }

    private function invalidatePurpose(int $userId, string $purpose): void
    {
        $stmt = $this->pdo->prepare('UPDATE fp_auth_credentials SET used_at=NOW() WHERE user_id=? AND purpose=? AND used_at IS NULL');
        $stmt->execute([$userId, $purpose]);
    }
}
