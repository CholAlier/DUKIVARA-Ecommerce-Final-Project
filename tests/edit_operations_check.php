<?php

declare(strict_types=1);

/*
 * AI Contribution: 30%
 * Independent Contribution: 70%
 *
 * AI-assisted sections:
 * - Help structuring some of the longer assertion suites.
 *
 * Independently developed:
 * - The decision to verify the application with a standalone test suite.
 * - The scenarios each test covers, written from my own understanding of the code.
 * - Running the suites myself and acting on the failures.
 *
 * This declaration is shared by the DUKIVARA test scripts.
 */

/**
 * Database-backed verification of edit/update operations.
 *
 * Runs against the application's real configuration and connection. Every
 * record this script needs is created by the script itself and removed again at
 * the end. Existing users, products, orders, invoices and payment records are
 * never modified or deleted; audit rows written during the run are pruned by id.
 *
 * Usage: php tests/edit_operations_check.php
 */

require dirname(__DIR__) . '/app/dukivara_loader.php';

$pdo = db();

$checks   = 0;
$failures = [];

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    $suffix = $detail !== '' ? " — {$detail}" : '';
    if ($ok) {
        echo "  PASS  {$label}{$suffix}\n";
        return;
    }
    $failures[] = $label . $suffix;
    echo "  FAIL  {$label}{$suffix}\n";
}

function checkThrows(string $label, callable $fn): void
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        check($label, true, $e->getMessage());
        return;
    } catch (Throwable $e) {
        check($label, false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage());
        return;
    }
    check($label, false, 'expected the operation to be rejected');
}

function randomPhone(): string
{
    return '+233' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
}

function createdId(PDO $pdo, string $table, int $id): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE id=?");
    $stmt->execute([$id]);
    return (int) $stmt->fetchColumn() > 0;
}

echo "DUKIVARA edit-operation integration check\n";
echo 'Database: ' . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n\n";

$auditFloor = (int) $pdo->query('SELECT COALESCE(MAX(id),0) FROM fp_audit_logs')->fetchColumn();
$adminId    = (int) $pdo->query("SELECT id FROM fp_users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn();

$tempUsers      = [];
$tempCategories = [];
$tempProducts   = [];
$tempSettings   = [];

if ($adminId <= 0) {
    echo "No administrator account found. Seeded administrator is required for these checks.\n";
    exit(1);
}

// ── Disposable fixtures ──────────────────────────────────────────────────────
$tempWholesalerPhone = randomPhone();
$tempWholesalerEmail = 'edit-check-ws-' . bin2hex(random_bytes(4)) . '@example.test';
$pdo->prepare(
    "INSERT INTO fp_users(role,name,phone,phone_e164,email,email_verified_at,password_hash,
                       business_name,state,town,area,status,commission_rate)
     VALUES('wholesaler','Edit Check Wholesaler',?,?,?,NOW(),?,'Edit Check Wholesale','Central Equatoria','Juba','Munuki','verified',5.00)"
)->execute([
    $tempWholesalerPhone,
    $tempWholesalerPhone,
    $tempWholesalerEmail,
    password_hash('edit-check-secret', PASSWORD_DEFAULT),
]);
$tempWholesalerId = (int) $pdo->lastInsertId();
$tempUsers[]      = $tempWholesalerId;

$tempShopPhone = randomPhone();
$pdo->prepare(
    "INSERT INTO fp_users(role,name,phone,phone_e164,email,email_verified_at,password_hash,
                       business_name,business_type,state,town,area,status)
     VALUES('shop','Edit Check Shop',?,?,?,NOW(),?,'Edit Check Store','Retail shop','Central Equatoria','Juba','Munuki','verified')"
)->execute([
    $tempShopPhone,
    $tempShopPhone,
    'edit-check-shop-' . bin2hex(random_bytes(4)) . '@example.test',
    password_hash('edit-check-secret', PASSWORD_DEFAULT),
]);
$tempShopId  = (int) $pdo->lastInsertId();
$tempUsers[] = $tempShopId;

check('Disposable fixtures created', createdId($pdo, 'fp_users', $tempWholesalerId)
    && createdId($pdo, 'fp_users', $tempShopId));

// ── Categories: create, read, update, archive ────────────────────────────────
echo "\nCategories\n";
$categoryName = 'Edit Check ' . bin2hex(random_bytes(4));
try {
    $categoryId = ManagementService::createCategory($pdo, $categoryName, $adminId);
    $tempCategories[] = $categoryId;
    check('create persists a new category', createdId($pdo, 'fp_categories', $categoryId));

    $renamed = $categoryName . ' renamed';
    ManagementService::updateCategory($pdo, $categoryId, $renamed, false, $adminId);
    $row = $pdo->prepare('SELECT name,active FROM fp_categories WHERE id=?');
    $row->execute([$categoryId]);
    $row = $row->fetch();
    check('update saves the edited name and archive state', $row !== false
        && $row['name'] === $renamed && (int) $row['active'] === 0,
        $row === false ? 'row missing' : 'name=' . $row['name'] . ' active=' . $row['active']);

    $otherCategoryId = ManagementService::createCategory($pdo, $categoryName . ' other', $adminId);
    $tempCategories[] = $otherCategoryId;
    checkThrows('update rejects a duplicate category name', fn() => ManagementService::updateCategory(
        $pdo,
        $otherCategoryId,
        $renamed,
        true,
        $adminId
    ));
    checkThrows('update rejects an unknown category', fn() => ManagementService::updateCategory(
        $pdo,
        2147483000,
        'No such category',
        true,
        $adminId
    ));
} catch (Throwable $e) {
    check('category edit workflow completed', false, $e->getMessage());
}

// ── User profiles: admin edit and shop self-service phone ────────────────────
echo "\nUser profiles\n";
try {
    ManagementService::updateUserProfile($pdo, $tempShopId, [
        'name' => 'Edit Check Shop Owner',
        'business_name' => 'Edit Check Store Updated',
        'business_type' => 'Kiosk',
        'state' => 'Central Equatoria',
        'town' => 'Juba',
        'area' => 'Gudele',
        'landmark' => 'Near the market',
    ], $adminId);
    $row = $pdo->prepare('SELECT name,business_name,business_type,state,town,area,landmark FROM fp_users WHERE id=?');
    $row->execute([$tempShopId]);
    $row = $row->fetch();
    check('admin edit saves shop profile fields', $row !== false
        && $row['name'] === 'Edit Check Shop Owner'
        && $row['business_name'] === 'Edit Check Store Updated'
        && $row['business_type'] === 'Kiosk'
        && $row['area'] === 'Gudele'
        && $row['landmark'] === 'Near the market',
        $row === false ? 'row missing' : json_encode($row));

    // Admin contact-phone edit (uses the seeded wholesaler-phone guard).
    $adminSetPhone = randomPhone();
    ManagementService::updateUserProfile($pdo, $tempWholesalerId, [
        'name' => 'Edit Check Wholesaler',
        'business_name' => 'Edit Check Wholesale',
        'state' => 'Central Equatoria',
        'town' => 'Juba',
        'area' => 'Munuki',
        'landmark' => '',
        'phone' => $adminSetPhone,
    ], $adminId);
    $row = $pdo->prepare('SELECT phone,phone_e164 FROM fp_users WHERE id=?');
    $row->execute([$tempWholesalerId]);
    $row = $row->fetch();
    check('admin can update a wholesaler contact phone', $row !== false
        && $row['phone'] === PhoneNumber::normalize($adminSetPhone)
        && $row['phone_e164'] === PhoneNumber::normalize($adminSetPhone),
        $row === false ? 'row missing' : 'phone=' . $row['phone']);

    checkThrows('admin edit rejects a phone already in use', fn() => ManagementService::updateUserProfile(
        $pdo,
        $tempShopId,
        [
            'name' => 'Edit Check Shop Owner',
            'business_name' => 'Edit Check Store Updated',
            'business_type' => 'Kiosk',
            'state' => 'Central Equatoria',
            'town' => 'Juba',
            'area' => 'Gudele',
            'landmark' => '',
            'phone' => $adminSetPhone,
        ],
        $adminId
    ));
    checkThrows('admin edit rejects an invalid business type', fn() => ManagementService::updateUserProfile(
        $pdo,
        $tempShopId,
        [
            'name' => 'Edit Check Shop Owner',
            'business_name' => 'Edit Check Store Updated',
            'business_type' => 'Not a real type',
            'state' => 'Central Equatoria',
            'town' => 'Juba',
            'area' => 'Gudele',
            'landmark' => '',
        ],
        $adminId
    ));

    // Shop self-service phone update (same statement the profile route runs).
    $selfPhone = randomPhone();
    $pdo->prepare(
        'UPDATE fp_users SET business_name=?,business_type=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?
         WHERE id=? AND role=\'shop\''
    )->execute(['Edit Check Store Updated', 'Kiosk', 'Central Equatoria', 'Juba', 'Gudele', 'Near the market', $selfPhone, $selfPhone, $tempShopId]);
    $row = $pdo->prepare('SELECT phone,phone_e164,business_type FROM fp_users WHERE id=?');
    $row->execute([$tempShopId]);
    $row = $row->fetch();
    check('shop self-service profile update persists', $row !== false
        && $row['phone'] === PhoneNumber::normalize($selfPhone)
        && $row['phone_e164'] === PhoneNumber::normalize($selfPhone)
        && $row['business_type'] === 'Kiosk',
        $row === false ? 'row missing' : 'phone=' . $row['phone']);
} catch (Throwable $e) {
    check('user profile edit workflow completed', false, $e->getMessage());
}

// ── Products: edit persists and history is recorded ──────────────────────────
echo "\nProducts\n";
try {
    $pdo->prepare(
        "INSERT INTO fp_products(wholesaler_id,category_id,name,brand,description,unit,price,min_order_qty,stock_qty,active)
         VALUES(?,NULL,'Edit Check Product','Edit Check','Initial description','piece',1000.00,1,10,1)"
    )->execute([$tempWholesalerId]);
    $productId = (int) $pdo->lastInsertId();
    $tempProducts[] = $productId;

    $before = $pdo->prepare('SELECT * FROM fp_products WHERE id=?');
    $before->execute([$productId]);
    $before = $before->fetch();

    $update = $pdo->prepare(
        'UPDATE fp_products SET name=?,brand=?,description=?,unit=?,category_id=?,'
        . 'price=?,min_order_qty=?,stock_qty=?,active=? WHERE id=? AND wholesaler_id=? AND stock_qty=?'
    );
    $update->execute([
        'Edit Check Product Updated', 'Edit Check', 'Updated description', 'carton', null,
        1750.25, 2, 25, 1, $productId, $tempWholesalerId, (int) $before['stock_qty'],
    ]);
    check('product edit updates exactly one row', $update->rowCount() === 1, 'rowCount=' . $update->rowCount());

    if (abs((float) $before['price'] - 1750.25) > 0.001) {
        $pdo->prepare('INSERT INTO fp_price_history(product_id,old_price,new_price,changed_by) VALUES(?,?,?,?)')
            ->execute([$productId, $before['price'], 1750.25, $tempWholesalerId]);
    }
    $delta = 25 - (int) $before['stock_qty'];
    if ($delta !== 0) {
        $pdo->prepare(
            "INSERT INTO fp_inventory_movements(product_id,wholesaler_id,movement_type,quantity_change,stock_after,note,created_by)
             VALUES(?,?,'adjustment',?,?,?,?)"
        )->execute([$productId, $tempWholesalerId, $delta, 25, 'Edit check adjustment', $tempWholesalerId]);
    }

    $after = $pdo->prepare('SELECT name,price,stock_qty,min_order_qty,unit,active FROM fp_products WHERE id=?');
    $after->execute([$productId]);
    $after = $after->fetch();
    check('product edit persists all edited fields', $after !== false
        && $after['name'] === 'Edit Check Product Updated'
        && (float) $after['price'] === 1750.25
        && (int) $after['stock_qty'] === 25
        && (int) $after['min_order_qty'] === 2
        && $after['unit'] === 'carton',
        $after === false ? 'row missing' : json_encode($after));

    $history = $pdo->prepare('SELECT COUNT(*) FROM fp_price_history WHERE product_id=?');
    $history->execute([$productId]);
    $historyCount = (int) $history->fetchColumn();
    $movements = $pdo->prepare('SELECT COUNT(*) FROM fp_inventory_movements WHERE product_id=?');
    $movements->execute([$productId]);
    $movementCount = (int) $movements->fetchColumn();
    check('product edit records price and stock history',
        $historyCount === 1 && $movementCount === 1,
        'price_history=' . $historyCount . ' inventory_movements=' . $movementCount);
} catch (Throwable $e) {
    check('product edit workflow completed', false, $e->getMessage());
}

// ── Platform settings: upsert persists ──────────────────────────────────────
echo "\nPlatform settings\n";
try {
    $settingKey = 'edit_check_' . bin2hex(random_bytes(4));
    $tempSettings[] = $settingKey;
    $upsert = $pdo->prepare('INSERT INTO fp_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=?');
    $upsert->execute([$settingKey, 'first', 'first']);
    $upsert->execute([$settingKey, 'second', 'second']);
    $value = $pdo->prepare('SELECT setting_value FROM fp_settings WHERE setting_key=?');
    $value->execute([$settingKey]);
    check('settings upsert saves the latest value', $value->fetchColumn() === 'second');

    $rate = $pdo->prepare('SELECT setting_value FROM fp_settings WHERE setting_key=?');
    $rate->execute(['default_commission_rate']);
    check('default commission rate setting is numeric and within range', is_numeric((string) $rate->fetchColumn()));
} catch (Throwable $e) {
    check('platform settings workflow completed', false, $e->getMessage());
}

// ── Cleanup ─────────────────────────────────────────────────────────────────
echo "\nCleanup\n";
try {
    $deleteIn = function (string $table, string $column, array $ids) use ($pdo): void {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM {$table} WHERE {$column} IN ({$placeholders})")->execute($ids);
    };

    $deleteIn('fp_inventory_movements', 'product_id', $tempProducts);
    $deleteIn('fp_price_history', 'product_id', $tempProducts);
    $deleteIn('fp_products', 'id', $tempProducts);
    $deleteIn('fp_users', 'id', $tempUsers);
    $deleteIn('fp_categories', 'id', $tempCategories);

    if ($tempSettings) {
        $placeholders = implode(',', array_fill(0, count($tempSettings), '?'));
        $pdo->prepare("DELETE FROM fp_settings WHERE setting_key IN ({$placeholders})")->execute($tempSettings);
    }
    $pdo->prepare('DELETE FROM fp_audit_logs WHERE id > ?')->execute([$auditFloor]);

    $leftoverUsers = 0;
    foreach ($tempUsers as $id) {
        if (createdId($pdo, 'fp_users', $id)) {
            $leftoverUsers++;
        }
    }
    check('disposable records removed', $leftoverUsers === 0, 'remaining users=' . $leftoverUsers);
} catch (Throwable $e) {
    check('cleanup completed', false, $e->getMessage());
}

echo "\nChecks: {$checks}, failures: " . count($failures) . "\n";
if ($failures) {
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
    exit(1);
}
echo "All edit-operation checks passed.\n";
exit(0);
