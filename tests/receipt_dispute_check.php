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

// Standalone service regression checks: no bootstrap, credentials or live database.
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $value, ?string $encoding = null): int
    {
        $length = preg_match_all('/./us', $value, $matches);
        return $length === false ? strlen($value) : $length;
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $start, ?int $length = null, ?string $encoding = null): string
    {
        return $length === null ? substr($value, $start) : substr($value, $start, $length);
    }
}

require dirname(__DIR__) . '/app/Services/OrderService.php';
require dirname(__DIR__) . '/app/Services/DeliveryReceiptService.php';

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new LogicException($message . ': expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

function normalizeSql(string $sql): string
{
    return preg_replace('/\s+/', ' ', trim($sql));
}

function step(string $sql, ?array $params = null, array $rows = [], ?int $insertId = null,
    ?Throwable $failure = null): array
{
    return [
        'sql' => normalizeSql($sql),
        'params' => $params,
        'rows' => $rows,
        'insertId' => $insertId,
        'failure' => $failure,
    ];
}

function stepMulti(string $sql, array $executions, array $rows = [], ?Throwable $failure = null): array
{
    return [
        'sql' => normalizeSql($sql),
        'params' => null,
        'executions' => $executions,
        'rows' => $rows,
        'insertId' => null,
        'failure' => $failure,
    ];
}

final class RateLimiter
{
    public array $records = [];
    public bool $blocked = false;

    public function tooMany(string $action, string $identifier, string $ip, int $max = 10,
        int $windowMinutes = 15): bool
    {
        return $this->blocked;
    }

    public function record(string $action, string $identifier, string $ip, ?string $phone = null,
        string $outcome = 'failure'): void
    {
        $this->records[] = [$action, $identifier, $outcome];
    }
}

final class ReceiptTestPDO extends PDO
{
    private bool $active = false;
    private string $lastInsertId = '0';

    public array $staged = [];
    public array $committed = [];
    public int $commits = 0;
    public int $rollbacks = 0;

    public function __construct(private array $script)
    {
        // Deliberately no PDO::__construct(): there is no database connection.
    }

    public function beginTransaction(): bool
    {
        expectSame(false, $this->active, 'No nested transaction');
        $this->active = true;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $expected = array_shift($this->script);
        if ($expected === null) {
            throw new LogicException('Unexpected query: ' . normalizeSql($query));
        }
        expectSame($expected['sql'], normalizeSql($query), 'Query order and SQL');
        return new ReceiptTestStatement($this, $expected);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $statement = $this->prepare($query);
        if ($statement === false) {
            return false;
        }
        $statement->execute();
        return $statement;
    }

    public function executeStep(array $expected, ?array $params, int $run = 0): void
    {
        $wanted = $expected['executions'][$run] ?? $expected['params'] ?? null;
        expectSame($wanted, $params, 'Bound parameters');
        if (($expected['insertId'] ?? null) !== null) {
            $this->lastInsertId = (string)$expected['insertId'];
        }
        if (($expected['failure'] ?? null) instanceof Throwable) {
            throw $expected['failure'];
        }
        if (!str_starts_with($expected['sql'], 'SELECT ')) {
            expectSame(true, $this->active, 'Every write runs inside a transaction');
            $this->staged[] = [$expected['sql'], $params];
        }
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->lastInsertId;
    }

    public function commit(): bool
    {
        expectSame(true, $this->active, 'Commit requires transaction');
        $this->expectConsumed();
        $this->committed = array_merge($this->committed, $this->staged);
        $this->staged = [];
        $this->active = false;
        ++$this->commits;
        return true;
    }

    public function rollBack(): bool
    {
        expectSame(true, $this->active, 'Rollback requires transaction');
        $this->expectConsumed();
        $this->staged = [];
        $this->active = false;
        ++$this->rollbacks;
        return true;
    }

    public function expectConsumed(): void
    {
        expectSame([], $this->script, 'All expected statements executed');
    }
}

final class ReceiptTestStatement extends PDOStatement
{
    private int $cursor = 0;
    private int $run = 0;

    public function __construct(private ReceiptTestPDO $db, private array $expected)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->db->executeStep($this->expected, $params, $this->run++);
        return true;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0): mixed
    {
        return $this->expected['rows'][$this->cursor++] ?? false;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        return $row === false ? false : array_values($row)[$column];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn(array $row): mixed => array_values($row)[0], $this->expected['rows']);
        }
        return $this->expected['rows'];
    }

    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->expected['rows']);
    }
}

function db(): PDO
{
    global $testDb;
    if (!$testDb instanceof ReceiptTestPDO) {
        throw new LogicException('Only the in-memory PDO double is permitted.');
    }
    return $testDb;
}

function audit(string $action, string $entity = '', ?int $id = null, string $details = ''): void
{
    db()->prepare(
        'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)'
    )->execute([null, $action, $entity, $id, $details, '']);
}

function notify_once(int $userId, string $title, string $message, ?string $link = null, string $eventKey = ''): void
{
    if ($eventKey === '') {
        db()->prepare('INSERT INTO fp_notifications(user_id,title,message,link) VALUES(?,?,?,?)')
            ->execute([$userId, $title, $message, $link]);
        return;
    }
    $eventKey = 'user:' . $userId . ':' . mb_substr($eventKey, 0, 150, 'UTF-8');
    db()->prepare(
        'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)'
    )->execute([$userId, $title, mb_substr($message, 0, 500, 'UTF-8'), $link, $eventKey]);
}

function schemaStep(bool $available = true): array
{
    return step(
        "SELECT
                    (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
                       ('fp_order_receipt_confirmations','fp_delivery_disputes','fp_delivery_dispute_items',
                        'fp_delivery_dispute_history','fp_order_item_receipts')) AS table_count,
                    (SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND
                       (TABLE_NAME='fp_notifications' AND COLUMN_NAME='event_key')) AS column_count",
        null,
        [['table_count' => $available ? 5 : 4, 'column_count' => $available ? 1 : 0]]
    );
}

function retailerLockStep(): array
{
    return step('SELECT role,status FROM fp_users WHERE id=? FOR UPDATE', [5], [['role' => 'shop', 'status' => 'verified']]);
}

function adminLockStep(): array
{
    return step('SELECT role,status FROM fp_users WHERE id=? FOR UPDATE', [1], [['role' => 'admin', 'status' => 'verified']]);
}

function actorLockStep(array $actor): array
{
    return step('SELECT id,role,status FROM fp_users WHERE id=? FOR UPDATE', [(int)$actor['id']], [[
        'id' => $actor['id'], 'role' => $actor['role'], 'status' => $actor['status'],
    ]]);
}

function orderFixture(array $changes = []): array
{
    return array_replace([
        'id' => 41,
        'order_number' => 'TEST-41',
        'shop_id' => 5,
        'wholesaler_id' => 7,
        'status' => 'delivered',
        'payment_method' => 'paystack',
        'payment_status' => 'paid',
        'checkout_group' => 'test-group',
        'total' => '100.00',
        'subtotal' => '80.00',
        'commission_amount' => '4.00',
        'delivered_at' => '2026-11-27 10:00:00',
    ], $changes);
}

function ownedOrderStep(array $order): array
{
    return step('SELECT * FROM fp_orders WHERE id=? AND shop_id=? FOR UPDATE', [41, 5], [$order]);
}

function orderLockStep(array $order, bool $transition = false): array
{
    $sql = $transition ? 'SELECT * FROM fp_orders WHERE id = ? FOR UPDATE' : 'SELECT * FROM fp_orders WHERE id=? FOR UPDATE';
    return step($sql, [41], [$order]);
}

function freshOrderStep(array $order): array
{
    return step('SELECT * FROM fp_orders WHERE id=?', [41], [$order]);
}

function existingReceiptStep(?int $id = null): array
{
    return step('SELECT id FROM fp_order_receipt_confirmations WHERE order_id=? FOR UPDATE', [41],
        $id === null ? [] : [['id' => $id]]);
}

function receiptHistoryStep(int $id = 77): array
{
    return step(
        "SELECT id FROM fp_order_status_history
         WHERE order_id=? AND new_status IN ('completed','delivered')
         ORDER BY id DESC LIMIT 1",
        [41],
        [['id' => $id]]
    );
}

function transitionSteps(array $order, array $actor, string $newStatus, string $reason,
    ?string $disputeResolution = null): array
{
    $steps = [orderLockStep($order, true), actorLockStep($actor)];
    if ($order['status'] === 'issue_reported') {
        $steps[] = step(
            "SELECT resolution FROM fp_delivery_disputes
             WHERE order_id=? AND status IN ('resolved','dismissed')
             ORDER BY id DESC LIMIT 1",
            [41],
            $disputeResolution === null ? [] : [['resolution' => $disputeResolution]]
        );
    }
    $sql = 'UPDATE fp_orders SET status = ?';
    $params = [$newStatus];
    if ($reason !== '') {
        $sql .= ', delivery_note = ?';
        $params[] = $reason;
    }
    if ($newStatus === 'completed') {
        $sql .= ', delivered_at = NOW()';
    }
    $sql .= ' WHERE id = ?';
    $params[] = 41;
    $steps[] = step($sql, $params);
    $steps[] = step(
        'INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason) VALUES(?,?,?,?,?)',
        [41, (int)$actor['id'], $order['status'], $newStatus, $reason],
        [],
        301
    );
    $steps[] = step(
        'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)',
        [null, 'order_status_changed', 'order', 41, $newStatus . ($reason !== '' ? ': ' . $reason : ''), '']
    );
    $label = match ($newStatus) {
        'completed' => 'Completed',
        'issue_reported' => 'Issue Reported',
        'ready_for_fulfilment' => 'Ready for Fulfilment',
        'cancelled' => 'Cancelled',
        default => ucwords(str_replace('_', ' ', $newStatus)),
    };
    $message = 'Order TEST-41 is now ' . $label . '.' . ($reason !== '' ? ' Reason: ' . $reason : '');
    $eventKey = 'order:41:status:' . $newStatus . ':history:301';
    $steps[] = step(
        'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
        [5, $newStatus === 'issue_reported' ? 'Order issue reported' : 'Order status updated',
            $message, '?r=orders', 'user:5:' . $eventKey . ':shop']
    );
    $steps[] = step(
        'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
        [7, $newStatus === 'issue_reported' ? 'Order issue requires attention' : 'Order status updated',
            $message, '?r=manage-orders', 'user:7:' . $eventKey . ':wholesaler']
    );
    if ($newStatus === 'issue_reported') {
        $steps[] = step("SELECT id FROM fp_users WHERE role='admin' AND status='verified'", null, [['id' => 1]]);
        $steps[] = step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [1, 'Order issue reported', $message, '?r=admin-disputes', 'user:1:' . $eventKey . ':admin:1']
        );
    }
    return $steps;
}

function confirmationInsertStep(string $deliveredAt, int $historyId, string $ip = '127.0.0.1'): array
{
    return step(
        'INSERT INTO fp_order_receipt_confirmations
         (order_id,retailer_id,rider_id,order_number,delivery_history_id,delivered_at,confirmed_at,confirmed_ip)
         VALUES(?,?,NULL,?,?,?,NOW(),?)',
        [41, 5, 'TEST-41', $historyId, $deliveredAt, $ip],
        [],
        101
    );
}

function itemReceiptSteps(): array
{
    return [
        step('SELECT id,product_id FROM fp_order_items WHERE order_id=? ORDER BY id FOR UPDATE', [41], [
            ['id' => 55, 'product_id' => 12],
            ['id' => 56, 'product_id' => null],
        ]),
        stepMulti(
            "INSERT INTO fp_order_item_receipts
             (order_item_id,order_id,product_id,retailer_id,receipt_confirmation_id,confirmed_by,confirmation_source,confirmed_at)
             VALUES(?,?,?,?,?,?,'retailer_confirmation',NOW())
             ON DUPLICATE KEY UPDATE order_id=VALUES(order_id),product_id=VALUES(product_id),
               retailer_id=VALUES(retailer_id),receipt_confirmation_id=VALUES(receipt_confirmation_id),
               confirmed_by=VALUES(confirmed_by),confirmation_source=VALUES(confirmation_source),
               confirmed_at=VALUES(confirmed_at),updated_at=NOW()",
            [[55, 41, 12, 5, 101, 5], [56, 41, null, 5, 101, 5]]
        ),
    ];
}

function receiptNotificationSteps(): array
{
    return [
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [7, 'Receipt confirmed', 'The retailer confirmed receipt of order TEST-41.',
                '?r=manage-orders', 'order:41:receipt-confirmed:wholesaler']
        ),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [5, 'Receipt confirmed', 'Receipt for order TEST-41 is confirmed.',
                null, 'order:41:receipt-confirmed']
        ),
    ];
}

function auditStep(string $action, string $entity, int $id, string $details, int $actorId): array
{
    return step(
        'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)',
        [$actorId, $action, $entity, $id, $details, '127.0.0.1']
    );
}

function runReceiptScript(array $steps, callable $action, ?string $expectedError = null,
    bool $expectRollback = true): array
{
    global $testDb;
    $testDb = new ReceiptTestPDO($steps);
    $limiter = new RateLimiter();
    $service = new DeliveryReceiptService($testDb, $limiter);
    $result = null;
    $caught = null;
    try {
        $result = $action($service, $testDb, $limiter);
    } catch (Throwable $e) {
        $caught = $e;
    }
    if ($expectedError === null && $caught !== null) {
        throw $caught;
    }
    $testDb->expectConsumed();
    if ($expectedError !== null) {
        if (!$caught instanceof RuntimeException || !str_contains($caught->getMessage(), $expectedError)) {
            throw new LogicException('Expected error containing ' . $expectedError . '; got '
                . ($caught?->getMessage() ?? 'no error'));
        }
        expectSame(0, $testDb->commits, 'Rejected action must not commit');
        expectSame($expectRollback ? 1 : 0, $testDb->rollbacks, 'Rejected transactional action rollback state');
        expectSame([], $testDb->committed, 'Rejected action must not retain writes');
    }
    return [$result, $testDb, $limiter];
}

$retailer = ['id' => 5, 'role' => 'shop', 'status' => 'verified'];
$admin = ['id' => 1, 'role' => 'admin', 'status' => 'verified'];
$passed = 0;

function passReceipt(string $name): void
{
    global $passed;
    ++$passed;
    echo 'PASS: ' . $name . PHP_EOL;
}

try {
    [$confirmationId, $db] = runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture()),
        existingReceiptStep(),
        freshOrderStep(orderFixture()),
        receiptHistoryStep(77),
        confirmationInsertStep('2026-11-27 10:00:00', 77),
        ...itemReceiptSteps(),
        ...receiptNotificationSteps(),
        auditStep('order_receipt_confirmed', 'order', 41, 'confirmation:101', 5),
    ], static fn(DeliveryReceiptService $service): int => $service->confirmReceipt($GLOBALS['retailer'], 41, '127.0.0.1'));
    expectSame(101, $confirmationId, 'Receipt confirmation identifier');
    expectSame(1, $db->commits, 'Legacy receipt confirmation commits once');
    passReceipt('Legacy delivered receipt confirmation records every item without rider evidence');

    [$confirmationId, $db] = runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture(['status' => 'ready_for_fulfilment', 'delivered_at' => null])),
        existingReceiptStep(),
        ...transitionSteps(
            orderFixture(['status' => 'ready_for_fulfilment', 'delivered_at' => null]),
            $retailer,
            'completed',
            'Receipt confirmed'
        ),
        freshOrderStep(orderFixture(['status' => 'completed'])),
        receiptHistoryStep(301),
        confirmationInsertStep('2026-11-27 10:00:00', 301),
        ...itemReceiptSteps(),
        ...receiptNotificationSteps(),
        auditStep('order_receipt_confirmed', 'order', 41, 'confirmation:101', 5),
    ], static fn(DeliveryReceiptService $service): int => $service->confirmReceipt($GLOBALS['retailer'], 41, '127.0.0.1'));
    expectSame(101, $confirmationId, 'New receipt confirmation identifier');
    expectSame(1, $db->commits, 'Status transition and receipt evidence commit together');
    passReceipt('Ready-for-fulfilment receipt confirmation completes the order atomically');

    [$confirmationId, $db] = runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture(['status' => 'completed', 'payment_status' => 'refunded'])),
        existingReceiptStep(101),
    ], static fn(DeliveryReceiptService $service): int => $service->confirmReceipt($GLOBALS['retailer'], 41));
    expectSame(101, $confirmationId, 'Existing completed receipt remains idempotent');
    expectSame([], $db->committed, 'Repeated completed confirmation performs no writes');
    passReceipt('Repeated confirmation is idempotent after completion and refund');

    runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture(['status' => 'processing'])),
        existingReceiptStep(),
    ], static fn(DeliveryReceiptService $service) => $service->confirmReceipt($GLOBALS['retailer'], 41),
        'Only an order ready for fulfilment');
    passReceipt('Orders outside receipt-ready states cannot be confirmed');

    runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture(['payment_status' => 'unpaid'])),
        existingReceiptStep(),
    ], static fn(DeliveryReceiptService $service) => $service->confirmReceipt($GLOBALS['retailer'], 41),
        'Only a successfully paid order');
    passReceipt('Unpaid orders cannot be confirmed');

    [$disputeId, $db] = runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture()),
        step(
            'SELECT id,product_id FROM fp_order_items WHERE order_id=? AND id IN (?,?) ORDER BY id FOR UPDATE',
            [41, 55, 56],
            [['id' => 55, 'product_id' => 12], ['id' => 56, 'product_id' => 13]]
        ),
        step(
            "SELECT ddi.order_item_id FROM fp_delivery_dispute_items ddi
                 JOIN fp_delivery_disputes dd ON dd.id=ddi.dispute_id
                 WHERE dd.order_id=? AND dd.status IN ('open','under_review')
                   AND ddi.order_item_id IN (?,?)",
            [41, 55, 56]
        ),
        step(
            'INSERT INTO fp_delivery_disputes(order_id,retailer_id,category,details,status)
                 VALUES(?,?,?,?,\'open\')',
            [41, 5, 'damaged', 'The package arrived crushed.'],
            [],
            202
        ),
        stepMulti('INSERT INTO fp_delivery_dispute_items(dispute_id,order_item_id) VALUES(?,?)', [
            [202, 55],
            [202, 56],
        ]),
        step(
            'INSERT INTO fp_delivery_dispute_history
             (dispute_id,actor_id,action,old_status,new_status,notes,ip_address) VALUES(?,?,?,?,?,?,?)',
            [202, 5, 'submitted', null, 'open', 'The package arrived crushed.', '127.0.0.1']
        ),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [5, 'Order issue submitted', 'Your issue for order TEST-41 was sent to the administrators.',
                '?r=order&id=41#disputes', 'dispute:202:submitted']
        ),
        step("SELECT id FROM fp_users WHERE role='admin' AND status='verified' ORDER BY id", null, [['id' => 1]]),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [1, 'Order issue requires review', 'Order TEST-41 has a new order issue.',
                '?r=admin-disputes&id=202', 'dispute:202:opened:admin:1']
        ),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [7, 'Order issue reported', 'Order TEST-41 has a new order issue.',
                '?r=manage-orders', 'dispute:202:opened:wholesaler']
        ),
        auditStep('delivery_dispute_submitted', 'delivery_dispute', 202, 'order:41', 5),
    ], static fn(DeliveryReceiptService $service): int => $service->createDispute(
        $GLOBALS['retailer'], 41, [55, 56], 'damaged', 'The package arrived crushed.', '127.0.0.1'
    ));
    expectSame(202, $disputeId, 'Dispute identifier');
    expectSame(1, $db->commits, 'Legacy issue submission commits once');
    passReceipt('Legacy delivered issues record selected items and notify stakeholders without riders');

    runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture()),
        step(
            'SELECT id,product_id FROM fp_order_items WHERE order_id=? AND id IN (?) ORDER BY id FOR UPDATE',
            [41, 99],
            []
        ),
    ], static fn(DeliveryReceiptService $service) => $service->createDispute(
        $GLOBALS['retailer'], 41, [99], 'damaged', 'The package arrived crushed.'
    ), 'do not belong to this order');
    passReceipt('Issues reject items from another order without committing');

    runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture()),
        step(
            'SELECT id,product_id FROM fp_order_items WHERE order_id=? AND id IN (?) ORDER BY id FOR UPDATE',
            [41, 55],
            [['id' => 55, 'product_id' => 12]]
        ),
        step(
            "SELECT ddi.order_item_id FROM fp_delivery_dispute_items ddi
                 JOIN fp_delivery_disputes dd ON dd.id=ddi.dispute_id
                 WHERE dd.order_id=? AND dd.status IN ('open','under_review')
                   AND ddi.order_item_id IN (?)",
            [41, 55],
            [['order_item_id' => 55]]
        ),
    ], static fn(DeliveryReceiptService $service) => $service->createDispute(
        $GLOBALS['retailer'], 41, [55], 'damaged', 'The package arrived crushed.'
    ), 'unresolved order issue already exists');
    passReceipt('Duplicate unresolved item issues are rejected');

    runReceiptScript([
        schemaStep(),
        adminLockStep(),
        step('SELECT * FROM fp_delivery_disputes WHERE id=? FOR UPDATE', [202], [[
            'id' => 202, 'order_id' => 41, 'retailer_id' => 5, 'status' => 'open',
        ]]),
        step("UPDATE fp_delivery_disputes SET status='under_review' WHERE id=? AND status='open'", [202]),
        step(
            'INSERT INTO fp_delivery_dispute_history
             (dispute_id,actor_id,action,old_status,new_status,notes,ip_address) VALUES(?,?,?,?,?,?,?)',
            [202, 1, 'marked_under_review', 'open', 'under_review', 'Investigating the order issue.', '127.0.0.1']
        ),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [5, 'Order issue under review', 'An administrator is reviewing your order issue.',
                '?r=order&id=41#disputes', 'dispute:202:under-review']
        ),
        auditStep('delivery_dispute_under_review', 'delivery_dispute', 202, 'Investigating the order issue.', 1),
    ], static function (DeliveryReceiptService $service): void {
        $service->markUnderReview($GLOBALS['admin'], 202, 'Investigating the order issue.', '127.0.0.1');
    });
    passReceipt('Administrators can move open issues under review with an audit trail');

    runReceiptScript([
        schemaStep(),
        adminLockStep(),
        step('SELECT * FROM fp_delivery_disputes WHERE id=? FOR UPDATE', [202], [[
            'id' => 202, 'order_id' => 41, 'retailer_id' => 5, 'status' => 'under_review',
        ]]),
        orderLockStep(orderFixture(['status' => 'issue_reported'])),
        step(
            'UPDATE fp_delivery_disputes
                 SET status=?,resolution=?,resolution_notes=?,resolved_by=?,resolved_at=NOW()
                 WHERE id=?',
            ['resolved', 'receipt_confirmed', 'Retailer confirmed the item.', 1, 202]
        ),
        step(
            'SELECT oi.id,oi.product_id FROM fp_order_items oi
                     WHERE oi.order_id=? ORDER BY oi.id FOR UPDATE',
            [41],
            [['id' => 55, 'product_id' => 12], ['id' => 56, 'product_id' => 13]]
        ),
        stepMulti(
            "INSERT INTO fp_order_item_receipts
                     (order_item_id,order_id,product_id,retailer_id,receipt_confirmation_id,confirmed_by,confirmation_source,confirmed_at)
                     VALUES(?,?,?,?,NULL,?,'dispute_resolution',NOW())
                     ON DUPLICATE KEY UPDATE product_id=VALUES(product_id),retailer_id=VALUES(retailer_id),
                       confirmed_by=VALUES(confirmed_by),confirmation_source=VALUES(confirmation_source),
                       confirmed_at=VALUES(confirmed_at),updated_at=NOW()",
            [[55, 41, 12, 5, 1], [56, 41, 13, 5, 1]]
        ),
        ...transitionSteps(
            orderFixture(['status' => 'issue_reported']),
            $admin,
            'completed',
            'Order issue resolved: receipt_confirmed',
            'receipt_confirmed'
        ),
        step(
            'INSERT INTO fp_delivery_dispute_history
             (dispute_id,actor_id,action,old_status,new_status,notes,ip_address) VALUES(?,?,?,?,?,?,?)',
            [202, 1, 'resolved', 'under_review', 'resolved',
                'receipt_confirmed: Retailer confirmed the item.', '127.0.0.1']
        ),
        step(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [5, 'Order issue resolved',
                'Your order issue has been resolved.',
                '?r=order&id=41#disputes', 'dispute:202:resolved']
        ),
        auditStep('delivery_dispute_resolved', 'delivery_dispute', 202,
            'receipt_confirmed: Retailer confirmed the item.', 1),
    ], static function (DeliveryReceiptService $service): void {
        $service->resolveDispute($GLOBALS['admin'], 202, 'receipt_confirmed',
            'Retailer confirmed the item.', '127.0.0.1');
    });
    passReceipt('Receipt-confirming resolutions create provenance and complete the fulfilment');

    runReceiptScript([
        schemaStep(),
        adminLockStep(),
        step('SELECT * FROM fp_delivery_disputes WHERE id=? FOR UPDATE', [202], [[
            'id' => 202, 'order_id' => 41, 'retailer_id' => 5, 'status' => 'resolved',
        ]]),
    ], static fn(DeliveryReceiptService $service) => $service->resolveDispute(
        $GLOBALS['admin'], 202, 'dismissed', 'Already resolved.'
    ), 'already been resolved');
    passReceipt('Resolved issues cannot be resolved twice');

    $failure = new RuntimeException('Injected audit failure');
    runReceiptScript([
        schemaStep(),
        retailerLockStep(),
        ownedOrderStep(orderFixture()),
        existingReceiptStep(),
        freshOrderStep(orderFixture()),
        receiptHistoryStep(77),
        confirmationInsertStep('2026-11-27 10:00:00', 77),
        ...itemReceiptSteps(),
        ...receiptNotificationSteps(),
        array_replace(auditStep('order_receipt_confirmed', 'order', 41, 'confirmation:101', 5), ['failure' => $failure]),
    ], static fn(DeliveryReceiptService $service) => $service->confirmReceipt(
        $GLOBALS['retailer'], 41, '127.0.0.1'
    ), 'Injected audit failure');
    passReceipt('Receipt confirmation rolls back confirmation, item receipts, notifications and audit together');

    runReceiptScript([
        schemaStep(false),
    ], static fn(DeliveryReceiptService $service) => $service->confirmReceipt($GLOBALS['retailer'], 41),
        'consolidated database schema', false);
    passReceipt('Receipt and issue actions fail closed without the consolidated schema');

    echo $passed . " receipt/dispute checks passed; 0 failed. No live database was used.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
