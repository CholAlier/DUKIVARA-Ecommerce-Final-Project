<?php

declare(strict_types=1);

/*
 * AI Contribution: 29%
 * Independent Contribution: 71%
 *
 * AI-assisted sections:
 * - Review of the account creation and verification SQL.
 * - Suggestions for the dummy-hash timing guard on sign-in.
 *
 * Independently developed:
 * - The account rules for the shop, wholesaler and admin roles.
 * - The registration, sign-in, contact-verification and password-change flows.
 * - The rule that administrators can never view, assign or reset a user's password.
 * - The decision to invalidate sessions when a password or contact detail changes.
 */

final class AccountService
{
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    private PDO $pdo;
    private AuthNotifier $notifier;

    public function __construct(PDO $pdo, ?AuthNotifier $notifier = null)
    {
        $this->pdo = $pdo;
        $this->notifier = $notifier ?? new AuthNotifier([]);
    }

    /**
     * Resolve an account by its registered email address.
     *
     * Email is the only sign-in identity for every role. Phone numbers are
     * retained on the profile as contact and fulfilment details and are never used
     * for authentication.
     */
    public function findByEmail(string $email): ?array
    {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM fp_users WHERE email=? LIMIT 1');
        $stmt->execute([$email]);
        return $stmt->fetch() ?: null;
    }

    public function authenticate(string $email, string $password): ?array
    {
        $user = $this->findByEmail($email);
        $hash = $user['password_hash'] ?? self::DUMMY_HASH;
        $valid = password_verify($password, $hash);
        if (!$user || !$valid
            || !in_array($user['role'], ['shop', 'wholesaler', 'admin'], true)
            || in_array($user['status'], ['disabled', 'suspended', 'rejected'], true)
            || ($user['role'] === 'admin' && $user['status'] !== 'verified')) {
            return null;
        }
        return $user;
    }

    public function phoneInUse(string $phone, ?int $exceptUserId = null): bool
    {
        $phone = PhoneNumber::normalize($phone);
        $isGhana = PhoneNumber::isValidGhana($phone);
        if (!PhoneNumber::isValid($phone) && !$isGhana) {
            return false;
        }
        $subscriber = substr($phone, 4);
        $countryCode = $isGhana ? '233' : '211';
        $sql = 'SELECT COUNT(*) FROM fp_users WHERE (phone_e164=? OR phone IN (?,?,?,?))';
        $params = [$phone, $phone, '0' . $subscriber, $countryCode . $subscriber, $subscriber];
        if ($exceptUserId !== null) {
            $sql .= ' AND id<>?';
            $params[] = $exceptUserId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function emailInUse(string $email, ?int $exceptUserId = null): bool
    {
        $email = strtolower(trim($email));
        $sql = 'SELECT COUNT(*) FROM fp_users WHERE email=?';
        $params = [$email];
        if ($exceptUserId !== null) {
            $sql .= ' AND id<>?';
            $params[] = $exceptUserId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function changePassword(int $userId, string $currentPassword, string $newPassword): array
    {
        if (!password_verify($currentPassword, (string)$this->userById($userId)['password_hash'])) {
            return [false, 'Your current password is incorrect.', null];
        }
        $problem = PasswordPolicy::problem($newPassword);
        if ($problem !== null) {
            return [false, $problem, null];
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM fp_users WHERE id=? FOR UPDATE');
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($currentPassword, (string)$user['password_hash'])) {
                $this->pdo->rollBack();
                return [false, 'Your current password is incorrect.', null];
            }
            $stmt = $this->pdo->prepare(
                'UPDATE fp_users SET password_hash=?,session_version=session_version+1 WHERE id=?'
            );
            $stmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            $this->invalidateCredentials($userId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $user = $this->userById($userId);
        audit('password_changed', 'user', $userId);
        $this->notifier->sendPasswordChanged($user);
        return [true, 'Your password has been changed.', $user];
    }

    public function revokeSessions(int $userId): int
    {
        $stmt = $this->pdo->prepare('UPDATE fp_users SET session_version=session_version+1 WHERE id=?');
        $stmt->execute([$userId]);
        $this->invalidateCredentials($userId);
        audit('user_sessions_revoked', 'user', $userId);
        return (int)$this->userById($userId)['session_version'];
    }

    public function adminVerifyContact(int $userId, string $channel, string $evidence): array
    {
        $evidence = trim($evidence);
        if (strlen($evidence) < 10) {
            return [false, 'Record at least 10 characters explaining how identity was verified.'];
        }
        if (!in_array($channel, ['phone', 'email'], true)) {
            return [false, 'Choose a valid contact method.'];
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM fp_users WHERE id=? AND role IN ('shop','wholesaler','admin') FOR UPDATE");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user) {
                $this->pdo->rollBack();
                return [false, 'Account not found.'];
            }
            $column = $channel === 'phone' ? 'phone_verified_at' : 'email_verified_at';
            $valueColumn = $channel === 'phone' ? 'phone' : 'email';
            if (empty($user[$valueColumn])) {
                $this->pdo->rollBack();
                return [false, 'The account does not have this contact method.'];
            }
            $stmt = $this->pdo->prepare(
                "UPDATE fp_users SET {$column}=NOW(),session_version=session_version+1 WHERE id=?"
            );
            $stmt->execute([$userId]);
            $this->invalidateCredentials($userId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        audit('admin_contact_verified', 'user', $userId, $channel . ' · ' . substr($evidence, 0, 220));
        return [true, 'The account contact was marked as verified.'];
    }

    public function adminUpdateContact(int $userId, string $channel, string $value, string $evidence): array
    {
        $evidence = trim($evidence);
        if (strlen($evidence) < 10) {
            return [false, 'Record at least 10 characters explaining the verified identity evidence.'];
        }
        if ($channel === 'phone') {
            $value = PhoneNumber::normalizeRetailer($value);
            if (!PhoneNumber::isValidRetailer($value) || $this->phoneInUse($value, $userId)) {
                return [false, 'Enter a valid Ghana or legacy South Sudan phone number that is not already in use.'];
            }
        } elseif ($channel === 'email') {
            $value = strtolower(trim($value));
            if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || strlen($value) > 254
                || $this->emailInUse($value, $userId)) {
                return [false, 'Enter a valid email address that is not already in use.'];
            }
        } else {
            return [false, 'Choose a valid contact method.'];
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT * FROM fp_users WHERE id=? AND role IN ('shop','wholesaler','admin') FOR UPDATE");
            $stmt->execute([$userId]);
            if (!$stmt->fetch()) {
                $this->pdo->rollBack();
                return [false, 'Account not found.'];
            }
            if ($channel === 'phone') {
                $stmt = $this->pdo->prepare(
                    'UPDATE fp_users SET phone=?,phone_e164=?,phone_verified_at=NOW(),session_version=session_version+1 WHERE id=?'
                );
                $stmt->execute([$value, $value, $userId]);
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE fp_users SET email=?,email_verified_at=NOW(),session_version=session_version+1 WHERE id=?'
                );
                $stmt->execute([$value, $userId]);
            }
            $this->invalidateCredentials($userId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        audit('admin_contact_updated', 'user', $userId, $channel . ' · ' . substr($evidence, 0, 220));
        return [true, 'The account contact was updated and marked as verified.'];
    }

    public function updateAdminProfile(int $userId, mixed $rawName, mixed $rawPhone): array
    {
        if (!is_string($rawName) || !is_string($rawPhone)) {
            throw new RuntimeException('Name and phone are invalid.');
        }
        $name = trim($rawName);
        $phone = PhoneNumber::normalizeRetailer(trim($rawPhone));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120) {
            throw new RuntimeException('Enter a valid name.');
        }
        if (!PhoneNumber::isValidRetailer($phone) || $this->phoneInUse($phone, $userId)) {
            throw new RuntimeException('Enter a valid Ghana or legacy South Sudan phone number that is not already in use.');
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT id FROM fp_users WHERE id=? AND role='admin' FOR UPDATE");
            $stmt->execute([$userId]);
            if (!$stmt->fetchColumn()) {
                $this->pdo->rollBack();
                throw new RuntimeException('Administrator account not found.');
            }
            $this->pdo->prepare(
                'UPDATE fp_users SET name=?,phone=?,phone_e164=?,phone_verified_at=NULL,
                 session_version=session_version+1 WHERE id=? AND role=\'admin\''
            )->execute([$name, $phone, $phone, $userId]);
            audit('admin_profile_updated', 'user', $userId);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->userById($userId);
    }

    public function userById(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM fp_users WHERE id=?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new RuntimeException('User account not found.');
        }
        return $user;
    }

    private function invalidateCredentials(int $userId): void
    {
        $stmt = $this->pdo->prepare('UPDATE fp_auth_credentials SET used_at=NOW() WHERE user_id=? AND used_at IS NULL');
        $stmt->execute([$userId]);
    }
}
