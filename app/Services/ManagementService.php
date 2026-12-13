<?php

declare(strict_types=1);

/*
 * AI Contribution: 27%
 * Independent Contribution: 73%
 *
 * AI-assisted sections:
 * - Review of the transaction wrapper and the input-validation helpers.
 *
 * Independently developed:
 * - The administrator management rules for categories, products, orders and settings.
 * - The decision that every management mutation validates, checks ownership and audits inside a transaction.
 * - The rule that historical business records are archived rather than hard-deleted.
 */

final class ManagementService
{
    public static function createCategory(PDO $db, mixed $rawName, int $actorId): int
    {
        $name = self::text($rawName, 'Category name', 100);

        return self::transaction($db, function () use ($db, $name, $actorId): int {
            $duplicate = $db->prepare('SELECT id FROM fp_categories WHERE name=?');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) {
                throw new RuntimeException('That category already exists.');
            }

            try {
                $db->prepare('INSERT INTO fp_categories(name,active) VALUES(?,1)')->execute([$name]);
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    throw new RuntimeException('That category already exists.');
                }
                throw $e;
            }

            $id = (int)$db->lastInsertId();
            self::audit($db, $actorId, 'category_created', 'category', $id, $name);
            return $id;
        });
    }

    public static function updateCategory(
        PDO $db,
        int $categoryId,
        mixed $rawName,
        bool $active,
        int $actorId
    ): void {
        if ($categoryId <= 0) {
            throw new RuntimeException('Choose a valid category.');
        }
        $name = self::text($rawName, 'Category name', 100);

        self::transaction($db, function () use ($db, $categoryId, $name, $active, $actorId): void {
            $category = $db->prepare('SELECT id FROM fp_categories WHERE id=? FOR UPDATE');
            $category->execute([$categoryId]);
            if (!$category->fetchColumn()) {
                throw new RuntimeException('Category not found.');
            }

            $duplicate = $db->prepare('SELECT id FROM fp_categories WHERE name=? AND id<>?');
            $duplicate->execute([$name, $categoryId]);
            if ($duplicate->fetchColumn()) {
                throw new RuntimeException('That category already exists.');
            }

            try {
                $db->prepare('UPDATE fp_categories SET name=?,active=? WHERE id=?')
                    ->execute([$name, (int)$active, $categoryId]);
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    throw new RuntimeException('That category already exists.');
                }
                throw $e;
            }
            self::audit($db, $actorId, 'category_updated', 'category', $categoryId, $name);
        });
    }

    public static function updateUserProfile(PDO $db, int $userId, array $input, int $actorId): void
    {
        if ($userId <= 0) {
            throw new RuntimeException('Choose a valid user.');
        }
        $name = self::text($input['name'] ?? null, 'Name', 120);

        self::transaction($db, function () use ($db, $userId, $input, $name, $actorId): void {
            $stmt = $db->prepare(
                "SELECT role FROM fp_users
                 WHERE id=? AND role IN ('shop','wholesaler') FOR UPDATE"
            );
            $stmt->execute([$userId]);
            $role = $stmt->fetchColumn();
            if (!in_array($role, ['shop', 'wholesaler'], true)) {
                throw new RuntimeException('User not found.');
            }

            $businessName = self::text($input['business_name'] ?? null, 'Business name', 160);
            $state = self::text($input['state'] ?? null, 'State', 100);
            $town = self::text($input['town'] ?? null, 'Town', 100);
            $area = self::text($input['area'] ?? null, 'Area', 120);
            $landmark = self::text($input['landmark'] ?? '', 'Landmark', 255, false);

            // Contact phone is optional; new Ghana numbers and legacy South Sudan
            // numbers remain valid for existing accounts.
            $phoneSql = '';
            $phoneParams = [];
            if (array_key_exists('phone', $input)) {
                if (!is_string($input['phone'])) {
                    throw new RuntimeException('Enter a valid phone number.');
                }
                $phone = PhoneNumber::normalizeRetailer(trim($input['phone']));
                if (!PhoneNumber::isValidRetailer($phone)) {
                    throw new RuntimeException('Enter a valid phone number.');
                }
                self::assertPhoneAvailable($db, $phone, $userId);
                $phoneSql = ',phone=?,phone_e164=?,phone_verified_at=NULL';
                $phoneParams = [$phone, $phone];
            }

            try {
                if ($role === 'shop') {
                    $businessType = is_string($input['business_type'] ?? null)
                        ? $input['business_type']
                        : '';
                    if (!in_array($businessType, ['Retail shop', 'Kiosk', 'Restaurant', 'Small hotel'], true)) {
                        throw new RuntimeException('Choose a valid business type.');
                    }
                    $db->prepare(
                        "UPDATE fp_users SET name=?,business_name=?,business_type=?,state=?,town=?,area=?,landmark=?"
                        . $phoneSql . " WHERE id=? AND role='shop'"
                    )->execute(array_merge(
                        [$name, $businessName, $businessType, $state, $town, $area, $landmark],
                        $phoneParams,
                        [$userId]
                    ));
                } else {
                    $db->prepare(
                        "UPDATE fp_users SET name=?,business_name=?,state=?,town=?,area=?,landmark=?"
                        . $phoneSql . " WHERE id=? AND role='wholesaler'"
                    )->execute(array_merge(
                        [$name, $businessName, $state, $town, $area, $landmark],
                        $phoneParams,
                        [$userId]
                    ));
                }
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                    throw new RuntimeException('That phone number is already registered.');
                }
                throw $e;
            }

            self::audit($db, $actorId, 'admin_user_profile_updated', 'user', $userId);
        });
    }

    private static function text(mixed $value, string $label, int $max, bool $required = true): string
    {
        if (!is_string($value)) {
            if ($value === null && !$required) {
                return '';
            }
            throw new RuntimeException($label . ' is invalid.');
        }
        $value = trim($value);
        $length = mb_strlen($value, 'UTF-8');
        if (($required && $value === '') || $length > $max) {
            throw new RuntimeException($label . ($length > $max ? ' is too long.' : ' is required.'));
        }
        return $value;
    }

    private static function assertPhoneAvailable(PDO $db, string $phone, int $exceptUserId): void
    {
        $subscriber = substr($phone, 4);
        $countryCode = str_starts_with($phone, '+233') ? '233' : '211';
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM fp_users
             WHERE (phone_e164=? OR phone IN (?,?,?,?)) AND id<>?'
        );
        $stmt->execute([
            $phone, $phone, '0' . $subscriber, $countryCode . $subscriber, $subscriber, $exceptUserId,
        ]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new RuntimeException('That phone number is already registered.');
        }
    }

    private static function audit(
        PDO $db,
        int $actorId,
        string $action,
        string $entity,
        ?int $entityId,
        string $details = ''
    ): void {
        $db->prepare(
            'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address)
             VALUES(?,?,?,?,?,?)'
        )->execute([
            $actorId,
            $action,
            $entity,
            $entityId,
            $details,
            $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
    }

    private static function transaction(PDO $db, callable $callback): mixed
    {
        if ($db->inTransaction()) {
            throw new LogicException('Management operations cannot be nested in another transaction.');
        }
        $db->beginTransaction();
        try {
            $result = $callback();
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
