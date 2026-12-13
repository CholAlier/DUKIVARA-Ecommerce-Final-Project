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

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) !== 0) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
    return false;
});

// Standalone regression checks: never load bootstrap, credentials or a PDO driver.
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
require dirname(__DIR__) . '/app/Services/CommissionService.php';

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

function step(string $sql, ?array $params, array $rows = [], array $options = []): array
{
    return array_merge(['sql' => normalizeSql($sql), 'params' => $params, 'rows' => $rows], $options);
}

final class OrderServiceTestPDO extends PDO
{
    private bool $active = false;
    public array $staged = [];
    public array $committed = [];
    public array $events = [];
    public int $commits = 0;
    public int $rollbacks = 0;
    public int $insertId = 101;
    public ?Throwable $commitFailure = null;
    public bool $allowReadsOutsideTransaction = false;

    public function __construct(private array $script)
    {
        // Deliberately do not call PDO::__construct(): no database connection exists.
    }

    public function beginTransaction(): bool
    {
        expectSame(false, $this->active, 'No nested transaction');
        $this->active = true;
        $this->events[] = 'begin';
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->active;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        expectSame(true, $this->active || $this->allowReadsOutsideTransaction,
            'Every query, including audit/notification, is transactional');
        $expected = array_shift($this->script);
        if ($expected === null) {
            throw new LogicException('Unexpected query: ' . normalizeSql($query));
        }
        expectSame($expected['sql'], normalizeSql($query), 'Query order and SQL');
        return new OrderServiceTestStatement($this, $expected);
    }

    public function executeStep(array $expected, ?array $params): void
    {
        expectSame(true, $this->active || ($this->allowReadsOutsideTransaction && str_starts_with($expected['sql'], 'SELECT ')),
            'Statement executes inside transaction');
        expectSame($expected['params'], $params, 'Bound parameters');
        $this->events[] = $expected['sql'];
        if (isset($expected['insert_id'])) {
            $this->insertId = (int)$expected['insert_id'];
        }
        if (isset($expected['failure'])) {
            throw $expected['failure'];
        }
        if (!str_starts_with($expected['sql'], 'SELECT ') && !str_starts_with($expected['sql'], 'SHOW ')) {
            $this->staged[] = [$expected['sql'], $params];
        }
    }

    public function commit(): bool
    {
        expectSame(true, $this->active, 'Commit requires transaction');
        $this->expectConsumed();
        if ($this->commitFailure !== null) {
            throw $this->commitFailure;
        }
        $this->committed = array_merge($this->committed, $this->staged);
        $this->staged = [];
        $this->active = false;
        ++$this->commits;
        $this->events[] = 'commit';
        return true;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string)$this->insertId;
    }

    public function rollBack(): bool
    {
        expectSame(true, $this->active, 'Rollback requires transaction');
        $this->staged = [];
        $this->active = false;
        ++$this->rollbacks;
        $this->events[] = 'rollback';
        return true;
    }

    public function expectConsumed(): void
    {
        expectSame([], $this->script, 'All expected statements executed');
    }
}

final class OrderServiceTestStatement extends PDOStatement
{
    private int $cursor = 0;

    public function __construct(private OrderServiceTestPDO $db, private array $expected)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->db->executeStep($this->expected, $params);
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
    if (!$testDb instanceof OrderServiceTestPDO) {
        throw new LogicException('Only the in-memory PDO double is permitted.');
    }
    return $testDb;
}

function audit(string $action, string $entity = '', ?int $id = null, string $details = ''): void
{
    db()->prepare('INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)')
        ->execute([null, $action, $entity, $id, $details, '']);
}

function notify_user(int $userId, string $title, string $message, ?string $link = null): void
{
    db()->prepare('INSERT INTO fp_notifications(user_id,title,message,link) VALUES(?,?,?,?)')
        ->execute([$userId, $title, $message, $link]);
}

function notify_once(int $userId, string $title, string $message, ?string $link = null, string $eventKey = ''): void
{
    if ($eventKey === '') {
        notify_user($userId, $title, $message, $link);
        return;
    }
    $eventKey = 'user:' . $userId . ':' . mb_substr($eventKey, 0, 150, 'UTF-8');
    db()->prepare('INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)')
        ->execute([$userId, $title, mb_substr($message, 0, 500, 'UTF-8'), $link, $eventKey]);
}

function commission_service(): CommissionService
{
    global $testCommission;
    if (!$testCommission instanceof CommissionService) {
        throw new LogicException('Only the in-memory commission service is permitted.');
    }
    return $testCommission;
}

function fixture(array $changes = []): array
{
    return array_replace([
        'id' => 41, 'order_number' => 'TEST-41', 'shop_id' => 5, 'wholesaler_id' => 7,
        'status' => 'pending_payment', 'payment_method' => 'paystack', 'payment_status' => 'unpaid',
        'checkout_group' => 'test-group', 'total' => '100.00', 'subtotal' => '80.00',
        'commission_amount' => '4.00',
    ], $changes);
}

function lockStep(?array $order): array
{
    return step('SELECT * FROM fp_orders WHERE id = ? FOR UPDATE', [41], $order === null ? [] : [$order]);
}

function actorLockStep(array $actor, ?array $row = null): array
{
    return step('SELECT id,role,status FROM fp_users WHERE id=? FOR UPDATE', [(int)$actor['id']],
        $row === null ? [$actor] : ($row === [] ? [] : [$row]));
}

function auditStep(string $action, string $details): array
{
    return step('INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)',
        [null, $action, 'order', 41, $details, '']);
}

function cancellationSteps(array $order): array
{
    return [
        step("SELECT COUNT(*) FROM fp_payment_submissions WHERE order_id = ?
            AND (status = 'awaiting_verification' OR (status = 'verified' AND ? <> 'refunded'))",
            [41, $order['payment_status']], [[0]]),
        step('SELECT product_id,quantity FROM fp_order_items WHERE order_id = ? FOR UPDATE', [41]),
    ];
}

function transitionSteps(array $order, array $actor, string $status, string $reason = 'Regression check',
    ?array $restoration = null, array $evidence = [], ?string $disputeResolution = null): array
{
    $reason = trim($reason);
    $steps = [lockStep($order)];
    if ((int)$actor['id'] > 0) {
        $steps[] = actorLockStep($actor);
    }
    if ($order['status'] === 'issue_reported') {
        $steps[] = step("SELECT resolution FROM fp_delivery_disputes
             WHERE order_id=? AND status IN ('resolved','dismissed')
             ORDER BY id DESC LIMIT 1", [41],
            $disputeResolution === null ? [] : [['resolution' => $disputeResolution]]);
    }
    if ($status === 'cancelled' && $order['payment_method'] === 'paystack'
        && !in_array($order['payment_status'], ['initializing', 'pending'], true)) {
        $steps[] = step("SELECT COUNT(*) FROM fp_paystack_transactions
            WHERE checkout_group=? AND status IN ('initializing','pending')", ['test-group'], [[0]]);
    }
    $sql = 'UPDATE fp_orders SET status = ?';
    $params = [$status];
    if ($reason !== '') {
        $sql .= ', delivery_note = ?';
        $params[] = $reason;
    }
    if ($status === 'completed') {
        $sql .= ', delivered_at = NOW()';
    }
    $sql .= ' WHERE id = ?';
    $params[] = 41;
    $steps[] = step($sql, $params);
    $steps[] = step('INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason) VALUES(?,?,?,?,?)',
        [41, (int)$actor['id'] > 0 ? (int)$actor['id'] : null, $order['status'], $status, $reason], [], ['insert_id' => 101]);
    if ($status === 'cancelled') {
        $steps = array_merge($steps, $restoration ?? cancellationSteps($order));
    }
    $steps[] = auditStep('order_status_changed', $status . ($reason !== '' ? ': ' . $reason : ''));
    $label = match ($status) {
        'pending_payment' => 'Pending Payment', 'confirmed' => 'Confirmed', 'processing' => 'Processing',
        'ready_for_fulfilment' => 'Ready for Fulfilment', 'completed' => 'Completed',
        'issue_reported' => 'Issue Reported', 'cancelled' => 'Cancelled',
        default => ucwords(str_replace('_', ' ', $status)),
    };
    $message = 'Order TEST-41 is now ' . $label . '.' . ($reason !== '' ? ' Reason: ' . $reason : '');
    $eventKey = 'order:41:status:' . $status . ':history:101';
    if (!empty($order['shop_id'])) {
        $steps[] = step('INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [(int)$order['shop_id'], $status === 'issue_reported' ? 'Order issue reported' : 'Order status updated',
                $message, '?r=orders', 'user:' . (int)$order['shop_id'] . ':' . $eventKey . ':shop']);
    }
    if (!empty($order['wholesaler_id'])) {
        $steps[] = step('INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [(int)$order['wholesaler_id'], $status === 'issue_reported' ? 'Order issue requires attention' : 'Order status updated',
                $message, '?r=manage-orders', 'user:' . (int)$order['wholesaler_id'] . ':' . $eventKey . ':wholesaler']);
    }
    if ($status === 'issue_reported') {
        $steps[] = step("SELECT id FROM fp_users WHERE role='admin' AND status='verified'", null, [[1]]);
        $steps[] = step('INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
            [1, 'Order issue reported', $message, '?r=admin-disputes', 'user:1:' . $eventKey . ':admin:1']);
    }
    return $steps;
}

function transitionRejectSteps(array $order, array $actor, ?string $disputeResolution = null): array
{
    $steps = [lockStep($order)];
    if ((int)$actor['id'] > 0) {
        $steps[] = actorLockStep($actor);
    }
    if ($order['status'] === 'issue_reported' && $actor['role'] === 'admin') {
        $steps[] = step("SELECT resolution FROM fp_delivery_disputes
             WHERE order_id=? AND status IN ('resolved','dismissed')
             ORDER BY id DESC LIMIT 1", [41],
            $disputeResolution === null ? [] : [['resolution' => $disputeResolution]]);
    }
    return $steps;
}

function receiptSchemaStep(bool $available = true): array
{
    return step("SELECT
            (SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
               ('fp_order_receipt_confirmations','fp_delivery_disputes','fp_delivery_dispute_items',
                'fp_delivery_dispute_history','fp_order_item_receipts')) AS table_count,
            (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND
               (TABLE_NAME='fp_notifications' AND COLUMN_NAME='event_key')) AS column_count",
        null, [['table_count' => $available ? 5 : 4, 'column_count' => $available ? 1 : 0]]);
}

function tableSchemaStep(string $table, bool $available = true): array
{
    return step('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
        [$table], [[$available ? 1 : 0]]);
}

function columnSchemaStep(string $table, string $column, bool $available = true): array
{
    return step('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
        [$table, $column], [[$available ? 1 : 0]]);
}

function indexSchemaStep(string $table, string $index, int $count = 0): array
{
    return step('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',
        [$table, $index], [[$count]]);
}

function refundSteps(array $order, string $method = 'paystack', string $reference = 'RF-41',
    string $reason = 'Duplicate payment', array $options = []): array
{
    $method = trim($method);
    $reference = trim($reference);
    $reason = trim($reason);
    $options = array_replace([
        'amount_minor' => null, 'prior_refunds' => [], 'partial_refunds_available' => true,
        'ledger_available' => true, 'original_commission' => '4.00', 'payout' => null,
        'payout_adjustments_available' => true, 'receipt_schema_available' => true,
        'resolved_refund_dispute' => true, 'auto_cancel' => false,
    ], $options);
    $totalMinor = CommissionService::moneyToMinor((string)$order['total']);
    $subtotalMinor = CommissionService::moneyToMinor((string)$order['subtotal']);
    $refundedMinor = 0;
    $refundedProductMinor = 0;
    foreach ($options['prior_refunds'] as $refund) {
        $amountMinor = CommissionService::moneyToMinor((string)$refund['amount']);
        $refundedMinor += $amountMinor;
        $refundedProductMinor += isset($refund['product_amount'])
            ? CommissionService::moneyToMinor((string)$refund['product_amount'])
            : (int)round($subtotalMinor * $amountMinor / max(1, $totalMinor));
    }
    $remainingMinor = max(0, $totalMinor - $refundedMinor);
    $amountMinor = $options['amount_minor'] ?? $remainingMinor;
    $productMinor = $totalMinor > 0 ? (int)round($amountMinor * $subtotalMinor / $totalMinor) : 0;
    $remainingProductBefore = max(0, $subtotalMinor - $refundedProductMinor);
    $reverseMinor = min($remainingProductBefore, $productMinor);
    $originalCommissionMinor = CommissionService::moneyToMinor((string)$options['original_commission']);
    $currentCommissionMinor = CommissionService::moneyToMinor((string)$order['commission_amount']);
    $remainingProductAfter = $remainingProductBefore - $reverseMinor;
    $newCommissionMinor = (int)round($originalCommissionMinor * $remainingProductAfter / max(1, $subtotalMinor));
    $commissionReversalMinor = max(0, $currentCommissionMinor - $newCommissionMinor);
    $netReversalMinor = max(0, $reverseMinor - $commissionReversalMinor);
    $paymentStatus = $amountMinor >= $remainingMinor ? 'refunded' : 'partially_refunded';
    $eventKey = 'paystack:refund:' . $reference;
    $admin = ['id' => 1, 'role' => 'admin', 'status' => 'verified'];
    $steps = [
        actorLockStep($admin), lockStep($order),
        step("SELECT id, reference, amount_minor FROM fp_paystack_transactions
            WHERE checkout_group=? AND status='success' ORDER BY id DESC LIMIT 1 FOR UPDATE",
            [(string)$order['checkout_group']], [['id' => 2, 'reference' => 'DK-41', 'amount_minor' => $totalMinor]]),
    ];
    if (in_array($order['status'], ['completed', 'delivered'], true)) {
        $steps[] = receiptSchemaStep($options['receipt_schema_available']);
        $steps[] = step("SELECT id FROM fp_delivery_disputes
            WHERE order_id=? AND status='resolved' AND resolution='refunded'
            ORDER BY id DESC LIMIT 1 FOR UPDATE", [41], $options['resolved_refund_dispute'] ? [['id' => 8]] : []);
    }
    $steps[] = step('SELECT id FROM fp_refunds WHERE reference=? FOR UPDATE', [$reference]);
    $steps[] = step('SELECT amount FROM fp_refunds WHERE order_id=? FOR UPDATE', [41],
        array_map(static fn(array $refund): array => ['amount' => $refund['amount']], $options['prior_refunds']));
    if ($options['partial_refunds_available']) {
        $steps[] = columnSchemaStep('fp_refunds', 'product_amount');
        $steps[] = indexSchemaStep('fp_refunds', 'uq_refunds_order');
    } else {
        $steps[] = columnSchemaStep('fp_refunds', 'product_amount', false);
    }
    if ($options['ledger_available']) {
        $steps[] = tableSchemaStep('fp_commission_ledger');
        $steps[] = step('SELECT gross_amount,commission_amount,wholesaler_net_amount
            FROM fp_commission_ledger WHERE event_key=? LIMIT 1 FOR UPDATE', [$eventKey]);
    }
    $refundColumns = $options['partial_refunds_available'] ? 'id,amount,product_amount' : 'id,amount';
    $steps[] = step("SELECT $refundColumns FROM fp_refunds WHERE order_id=? ORDER BY id", [41], $options['prior_refunds']);
    if ($options['ledger_available']) {
        $steps[] = step("SELECT COALESCE(SUM(commission_amount),0) FROM fp_commission_ledger
            WHERE order_id=? AND event_type='accrued'", [41], [[$options['original_commission']]]);
    }
    $steps[] = step('UPDATE fp_orders SET commission_amount=? WHERE id=?',
        [CommissionService::minorToMoney($newCommissionMinor), 41]);
    if ($options['ledger_available']) {
        $steps[] = step("INSERT INTO fp_commission_ledger
            (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
             gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
             payment_provider,payment_provider_reference,provider_status,created_by,notes)
            VALUES(?,'reversed',?,?,?,?,?,5.00,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)", [
            $eventKey, 41, (string)$order['checkout_group'], (int)$order['wholesaler_id'],
            $order['shop_id'] !== null ? (int)$order['shop_id'] : null,
            CommissionService::minorToMoney(-$reverseMinor), CommissionService::minorToMoney(-$commissionReversalMinor),
            CommissionService::minorToMoney(-$netReversalMinor), 'paystack', $reference, 'refunded', 1,
            mb_substr($reason, 0, 255, 'UTF-8'),
        ]);
    }
    $steps[] = step('SELECT p.id,p.status FROM fp_wholesaler_payouts p
        JOIN fp_payout_orders po ON po.payout_id=p.id
        WHERE po.order_id=? LIMIT 1 FOR UPDATE', [41], $options['payout'] === null ? [] : [$options['payout']]);
    if (($options['payout']['status'] ?? '') === 'generated') {
        $steps[] = step("UPDATE fp_wholesaler_payouts
            SET gross_amount=GREATEST(0,gross_amount-?),
                commission_amount=GREATEST(0,commission_amount-?),
                net_amount=GREATEST(0,net_amount-?)
            WHERE id=? AND status='generated'", [
            CommissionService::minorToMoney($reverseMinor), CommissionService::minorToMoney($commissionReversalMinor),
            CommissionService::minorToMoney($netReversalMinor), (int)$options['payout']['id'],
        ]);
    } elseif ($options['payout'] !== null) {
        $steps[] = tableSchemaStep('fp_payout_adjustments', $options['payout_adjustments_available']);
        if ($options['payout_adjustments_available']) {
            $steps[] = step("INSERT INTO fp_payout_adjustments
                (event_key,payout_id,order_id,gross_adjustment,commission_adjustment,net_adjustment,reason,created_by)
                VALUES(?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)", [
                $eventKey, (int)$options['payout']['id'], 41,
                CommissionService::minorToMoney(-$reverseMinor), CommissionService::minorToMoney(-$commissionReversalMinor),
                CommissionService::minorToMoney(-$netReversalMinor), mb_substr($reason, 0, 255, 'UTF-8'), 1,
            ]);
        }
    }
    $amount = CommissionService::minorToMoney($amountMinor);
    $productAmount = CommissionService::minorToMoney($productMinor);
    $steps[] = $options['partial_refunds_available']
        ? step('INSERT INTO fp_refunds(order_id,amount,product_amount,method,reference,reason,created_by) VALUES(?,?,?,?,?,?,?)',
            [41, $amount, $productAmount, $method, $reference, $reason, 1])
        : step('INSERT INTO fp_refunds(order_id,amount,method,reference,reason,created_by) VALUES(?,?,?,?,?,?)',
            [41, $amount, $method, $reference, $reason, 1]);
    $steps[] = step('UPDATE fp_orders SET payment_status = ? WHERE id = ?', [$paymentStatus, 41]);
    if ($options['auto_cancel'] && $order['status'] === 'issue_reported' && $paymentStatus === 'refunded') {
        $steps[] = step("SELECT resolution FROM fp_delivery_disputes
            WHERE order_id=? AND status IN ('resolved','dismissed')
              AND resolution IN ('refunded','cancelled')
            ORDER BY id DESC LIMIT 1", [41], [['resolution' => 'refunded']]);
        $steps = array_merge($steps, transitionSteps(
            fixture(['status' => 'issue_reported', 'payment_status' => 'refunded']),
            $admin,
            'cancelled',
            'Full refund recorded: ' . $reference,
            cancellationSteps(fixture(['status' => 'issue_reported', 'payment_status' => 'refunded'])),
            [],
            'refunded'
        ));
    }
    $steps[] = auditStep('order_refund_recorded', $reference . ': ' . $reason);
    $steps[] = step('INSERT INTO fp_notifications(user_id,title,message,link) VALUES(?,?,?,?)',
        [5, 'Refund recorded', 'Your refund for order TEST-41 has been recorded.', '?r=order&id=41']);
    return $steps;
}

function runScript(array $steps, callable $action, ?string $error = null, ?Throwable $failure = null,
    bool $failCommit = false, ?bool $expectRollback = null): OrderServiceTestPDO
{
    global $testDb, $testCommission;
    $testDb = new OrderServiceTestPDO($steps);
    $testCommission = new CommissionService($testDb);
    if ($failCommit) {
        $testDb->commitFailure = $failure;
    }
    $caught = null;
    try {
        $action();
    } catch (Throwable $e) {
        $caught = $e;
    }
    if ($failure !== null) {
        expectSame($failure, $caught, 'Original failure propagated');
    } elseif ($error !== null) {
        if (!$caught instanceof RuntimeException || !str_contains($caught->getMessage(), $error)) {
            throw new LogicException('Expected runtime rejection containing "' . $error . '"; got '
                . ($caught ? get_class($caught) . ': ' . $caught->getMessage() : 'success'));
        }
    } elseif ($caught !== null) {
        throw $caught;
    }
    $testDb->expectConsumed();
    expectSame(false, $testDb->inTransaction(), 'Transaction closed');
    expectSame([], $testDb->staged, 'No uncommitted writes remain');
    if ($error !== null || $failure !== null) {
        $expectRollback ??= $steps !== [];
        expectSame(0, $testDb->commits, 'Failure never commits');
        expectSame([], $testDb->committed, 'Failure persists no writes');
        expectSame($expectRollback ? 1 : 0, $testDb->rollbacks, 'Failure rolls back active transaction');
    } else {
        expectSame(1, $testDb->commits, 'Success commits once');
        expectSame(0, $testDb->rollbacks, 'Success does not roll back');
        expectSame('commit', $testDb->events[array_key_last($testDb->events)], 'Commit is last');
        $writes = array_values(array_filter($steps, static fn(array $s): bool =>
            !str_starts_with($s['sql'], 'SELECT ') && !str_starts_with($s['sql'], 'SHOW ')));
        expectSame(array_map(static fn(array $s): array => [$s['sql'], $s['params']], $writes),
            $testDb->committed, 'All expected writes commit together');
    }
    return $testDb;
}

function runReadScript(array $steps, callable $action): mixed
{
    global $testDb;
    $testDb = new OrderServiceTestPDO($steps);
    $testDb->allowReadsOutsideTransaction = true;
    $result = $action();
    $testDb->expectConsumed();
    expectSame(false, $testDb->inTransaction(), 'Read-only check does not open a transaction');
    expectSame([], $testDb->staged, 'Read-only check does not write');
    return $result;
}

function sliceThrough(array $steps, string $sqlFragment, ?array $params = null): array
{
    foreach ($steps as $index => $expected) {
        if (str_contains($expected['sql'], $sqlFragment)
            && ($params === null || ($expected['params'] ?? null) === $params)) {
            return array_slice($steps, 0, $index + 1);
        }
    }
    throw new LogicException('Expected SQL fragment not found: ' . $sqlFragment);
}

$passed = 0;
$failed = 0;
function check(string $name, callable $test): void
{
    global $passed, $failed;
    try {
        $test();
        ++$passed;
        fwrite(STDOUT, 'PASS: ' . $name . PHP_EOL);
    } catch (Throwable $e) {
        ++$failed;
        fwrite(STDERR, 'FAIL: ' . $name . ': ' . $e->getMessage() . PHP_EOL);
    }
}

$shop = ['role' => 'shop', 'id' => 5, 'status' => 'verified'];
$wholesaler = ['role' => 'wholesaler', 'id' => 7, 'status' => 'verified'];
$admin = ['role' => 'admin', 'id' => 1, 'status' => 'verified'];
$system = ['role' => 'system', 'id' => 0, 'status' => 'verified'];
$mobile = fixture(['payment_method' => 'mobile_money', 'payment_status' => 'unpaid']);

check('Seven-status graph and legacy transitions enforce role authorization', function () use ($shop, $wholesaler, $admin, $system): void {
    $allowed = [
        'system' => ['pending_payment>confirmed', 'placed>confirmed'],
        'shop' => ['pending_payment>cancelled', 'placed>cancelled', 'ready_for_fulfilment>completed', 'ready_for_fulfilment>issue_reported'],
        'wholesaler' => ['placed>confirmed', 'placed>cancelled', 'confirmed>processing', 'confirmed>cancelled',
            'processing>ready_for_fulfilment', 'processing>cancelled', 'packed>ready_for_fulfilment', 'packed>cancelled'],
        'admin' => ['pending_payment>cancelled', 'placed>cancelled', 'ready_for_fulfilment>cancelled',
            'confirmed>processing', 'confirmed>cancelled', 'processing>ready_for_fulfilment', 'processing>cancelled',
            'packed>ready_for_fulfilment', 'packed>cancelled', 'picked_up>ready_for_fulfilment', 'picked_up>cancelled',
            'out_for_delivery>ready_for_fulfilment', 'out_for_delivery>cancelled',
            'delivery_failed>ready_for_fulfilment', 'delivery_failed>cancelled'],
    ];
    $statuses = ['pending_payment', 'placed', 'confirmed', 'processing', 'ready_for_fulfilment',
        'packed', 'picked_up', 'out_for_delivery', 'delivery_failed', 'delivered', 'completed', 'cancelled'];
    $newStatuses = ['pending_payment', 'confirmed', 'processing', 'ready_for_fulfilment', 'completed', 'issue_reported', 'cancelled'];
    foreach ([$system, $shop, $wholesaler, $admin] as $actor) {
        foreach ($statuses as $old) {
            foreach ($newStatuses as $new) {
                $valid = in_array($old . '>' . $new, $allowed[$actor['role']], true);
                $order = fixture(['status' => $old, 'payment_status' => $valid && $new !== 'cancelled' ? 'paid' : 'unpaid']);
                $evidence = $new === 'completed' ? ['source' => 'receipt_confirmation']
                    : ($new === 'issue_reported' ? ['source' => 'order_issue'] : []);
                try {
                    runScript($valid ? transitionSteps($order, $actor, $new, 'Regression check', null, $evidence)
                        : transitionRejectSteps($order, $actor),
                        static fn() => OrderService::transition(41, $actor, $new, 'Regression check', $evidence), $valid ? null : '');
                } catch (Throwable $e) {
                    throw new RuntimeException($actor['role'] . ' ' . $old . '>' . $new . ': ' . $e->getMessage(), 0, $e);
                }
            }
        }
    }
});

check('Ownership, active role and verified actor checks reject retired or foreign users', function () use ($shop, $wholesaler): void {
    $cases = [
        [fixture(['shop_id' => 6]), $shop, 'cancelled'],
        [fixture(['wholesaler_id' => 8, 'status' => 'confirmed', 'payment_status' => 'paid']), $wholesaler, 'processing'],
        [fixture(), ['role' => 'rider', 'id' => 9, 'status' => 'verified'], 'cancelled'],
        [fixture(), ['role' => 'shop', 'id' => 5, 'status' => 'suspended'], 'cancelled'],
        [fixture(), ['role' => 'guest', 'id' => 5, 'status' => 'verified'], 'cancelled'],
        [fixture(), ['role' => 'guest', 'id' => 0, 'status' => 'verified'], 'cancelled'],
    ];
    foreach ($cases as [$order, $actor, $status]) {
        $row = $actor['role'] === 'shop' && $actor['status'] === 'suspended'
            ? ['id' => 5, 'role' => 'shop', 'status' => 'suspended'] : null;
        $steps = [lockStep($order)];
        if ((int)$actor['id'] > 0) {
            $steps[] = actorLockStep($actor, $row);
        }
        runScript($steps, static fn() => OrderService::transition(41, $actor, $status, 'Reason'), '');
    }
});

check('Administrator issue resolutions require matching resolved evidence and a reason', function () use ($admin): void {
    $order = fixture(['status' => 'issue_reported', 'payment_status' => 'paid']);
    runScript(transitionRejectSteps($order, $admin), static fn() => OrderService::transition(41, $admin, 'completed', 'Reason'),
        'authorised resolution');
    foreach ([['dismissed', 'ready_for_fulfilment'], ['receipt_confirmed', 'completed'],
        ['replacement_received', 'completed']] as [$resolution, $next]) {
        runScript(transitionSteps($order, $admin, $next, 'Resolved', null, [], $resolution),
            static fn() => OrderService::transition(41, $admin, $next, 'Resolved'));
    }
    foreach (['refunded', 'cancelled'] as $resolution) {
        $refunded = fixture(['status' => 'issue_reported', 'payment_status' => 'refunded']);
        runScript(transitionSteps($refunded, $admin, 'cancelled', 'Resolved', null, [], $resolution),
            static fn() => OrderService::transition(41, $admin, 'cancelled', 'Resolved'));
    }
    foreach (['', '  ', "\t\n"] as $reason) {
        runScript(array_slice(transitionRejectSteps($order, $admin, 'dismissed'), 0, 2),
            static fn() => OrderService::transition(41, $admin, 'ready_for_fulfilment', $reason), 'provide a reason');
    }
});

check('Payment guards block unpaid fulfilment, refunded progress and paid cancellation', function () use ($shop, $wholesaler, $admin, $system): void {
    $cases = [
        [fixture(), $system, 'confirmed'], [fixture(['status' => 'confirmed']), $wholesaler, 'processing'],
        [fixture(['status' => 'placed']), $wholesaler, 'confirmed'],
        [fixture(['status' => 'processing']), $wholesaler, 'ready_for_fulfilment'],
        [fixture(['status' => 'ready_for_fulfilment']), $shop, 'completed'],
        [fixture(['status' => 'ready_for_fulfilment']), $shop, 'issue_reported'],
    ];
    foreach ($cases as [$order, $actor, $next]) {
        $evidence = $next === 'completed' ? ['source' => 'receipt_confirmation']
            : ($next === 'issue_reported' ? ['source' => 'order_issue'] : []);
        runScript(transitionRejectSteps($order, $actor), static fn() => OrderService::transition(41, $actor, $next, 'Reason', $evidence),
            'verified payment is required');
        $refunded = array_replace($order, ['payment_status' => 'refunded']);
        runScript(transitionRejectSteps($refunded, $actor), static fn() => OrderService::transition(41, $actor, $next, 'Reason', $evidence),
            'verified payment is required');
    }
    foreach ([$shop, $admin] as $actor) {
        $order = fixture(['status' => $actor['role'] === 'admin' ? 'confirmed' : 'pending_payment', 'payment_status' => 'paid']);
        runScript(transitionRejectSteps($order, $actor), static fn() => OrderService::transition(41, $actor, 'cancelled', 'Reason'),
            'already paid');
    }
});

check('Paystack activity blocks cancellation until verification reaches a terminal state', function () use ($shop): void {
    foreach (['initializing', 'pending'] as $paymentStatus) {
        $order = fixture(['payment_status' => $paymentStatus]);
        runScript(transitionRejectSteps($order, $shop), static fn() => OrderService::transition(41, $shop, 'cancelled', 'Reason'),
            'payment is in progress');
    }
    $steps = [...transitionRejectSteps(fixture(), $shop), step("SELECT COUNT(*) FROM fp_paystack_transactions
        WHERE checkout_group=? AND status IN ('initializing','pending')", ['test-group'], [[1]])];
    runScript($steps, static fn() => OrderService::transition(41, $shop, 'cancelled', 'Reason'), 'payment is in progress');
    $cases = [
        [fixture(), true], [fixture(['payment_status' => 'failed']), true],
        [fixture(['payment_status' => 'initializing']), false], [fixture(['payment_status' => 'pending']), false],
        [fixture(['payment_status' => 'paid']), false], [fixture(['status' => 'completed']), false],
    ];
    foreach ($cases as [$order, $expected]) {
        $reads = in_array($order['status'], ['pending_payment', 'placed', 'confirmed', 'processing', 'packed', 'ready_for_fulfilment'], true)
            && in_array($order['payment_status'], ['unpaid', 'failed'], true)
            ? [step("SELECT COUNT(*) FROM fp_paystack_transactions
                WHERE checkout_group=? AND status IN ('initializing','pending')", ['test-group'], [[0]])] : [];
        expectSame($expected, runReadScript($reads, static fn() => OrderService::canCancel($order)), 'Cancellation eligibility');
    }
});

check('Cancellation restores stock exactly once and rolls back every write on failure', function () use ($shop): void {
    $order = fixture();
    $restoration = cancellationSteps($order);
    $restoration[1]['rows'] = [['product_id' => null, 'quantity' => 1], ['product_id' => 12, 'quantity' => 3]];
    array_splice($restoration, 2, 0, [
        step('UPDATE fp_products SET stock_qty = stock_qty + ? WHERE id = ?', [3, 12]),
        step("INSERT INTO fp_inventory_movements( product_id, wholesaler_id, movement_type, quantity_change,
            stock_after, note, created_by ) SELECT p.id, p.wholesaler_id, 'cancellation', ?, p.stock_qty, ?, ?
            FROM fp_products p WHERE p.id = ?", [3, 'Stock restored for cancelled order TEST-41', 5, 12]),
    ]);
    $steps = transitionSteps($order, $shop, 'cancelled', 'Regression check', $restoration);
    runScript($steps, static fn() => OrderService::transition(41, $shop, 'cancelled', 'Regression check'));
    runScript(transitionRejectSteps(fixture(['status' => 'cancelled']), $shop),
        static fn() => OrderService::transition(41, $shop, 'cancelled', 'Again'), '');
    foreach ($steps as $index => $expected) {
        if (str_starts_with($expected['sql'], 'SELECT ')) {
            continue;
        }
        $failure = new RuntimeException('Injected write failure ' . $index);
        $failing = array_slice($steps, 0, $index + 1);
        $failing[$index]['failure'] = $failure;
        runScript($failing, static fn() => OrderService::transition(41, $shop, 'cancelled', 'Regression check'), null, $failure);
    }
    $failure = new RuntimeException('Injected commit failure');
    runScript($steps, static fn() => OrderService::transition(41, $shop, 'cancelled', 'Regression check'), null, $failure, true);
});

check('Legacy payment references block cancellation after status/history staging and force rollback', function () use ($shop): void {
    $order = fixture(['payment_method' => 'mobile_money']);
    $steps = transitionSteps($order, $shop, 'cancelled');
    $refIndex = null;
    foreach ($steps as $index => $expected) {
        if (str_contains($expected['sql'], 'FROM fp_payment_submissions')) {
            $refIndex = $index;
            break;
        }
    }
    expectSame(true, $refIndex !== null, 'Legacy payment reference check is scripted');
    $steps[$refIndex]['rows'] = [[1]];
    runScript(array_slice($steps, 0, $refIndex + 1),
        static fn() => OrderService::transition(41, $shop, 'cancelled', 'Regression check'), 'legacy payment reference');
});

check('Transition reasons are trimmed and bounded before any database write', function () use ($admin): void {
    runScript([], static fn() => OrderService::transition(41, $admin, 'processing', str_repeat('x', 256)),
        'at most 255', null, false, true);
    $order = fixture(['status' => 'confirmed', 'payment_status' => 'paid']);
    runScript(transitionSteps($order, $admin, 'processing', '  Prepared  '),
        static fn() => OrderService::transition(41, $admin, 'processing', '  Prepared  '));
});

check('Grouped main-order status respects issues, payment, fulfilment and refund resolution', function (): void {
    $base = ['status' => 'completed', 'payment_status' => 'paid'];
    expectSame('cancelled', OrderService::mainOrderStatus([]), 'Empty group');
    expectSame('cancelled', OrderService::mainOrderStatus([['status' => 'cancelled', 'payment_status' => 'refunded']]), 'All cancelled');
    expectSame('issue_reported', OrderService::mainOrderStatus([$base, ['status' => 'issue_reported', 'payment_status' => 'paid']]), 'Any issue');
    expectSame('completed', OrderService::mainOrderStatus([$base, ['status' => 'delivered', 'payment_status' => 'paid']]), 'All completed');
    expectSame('completed', OrderService::mainOrderStatus([$base, ['status' => 'cancelled', 'payment_status' => 'refunded']]), 'Resolved refund');
    expectSame('completed', OrderService::mainOrderStatus([$base, ['status' => 'cancelled', 'payment_status' => 'unpaid']]), 'Unpaid cancellation');
    expectSame('processing', OrderService::mainOrderStatus([$base, ['status' => 'cancelled', 'payment_status' => 'paid']]), 'Unresolved paid cancellation');
    expectSame('processing', OrderService::mainOrderStatus([$base, ['status' => 'cancelled', 'payment_status' => 'partially_refunded']]), 'Partial refund unresolved');
    expectSame('pending_payment', OrderService::mainOrderStatus([$base, ['status' => 'pending_payment', 'payment_status' => 'unpaid']]), 'Pending payment');
    expectSame('processing', OrderService::mainOrderStatus([$base, ['status' => 'confirmed', 'payment_status' => 'paid']]), 'Confirmed fulfilment');
    expectSame('ready_for_fulfilment', OrderService::mainOrderStatus([$base, ['status' => 'ready_for_fulfilment', 'payment_status' => 'paid']]), 'Ready fulfilment');
    expectSame('ready_for_fulfilment', OrderService::mainOrderStatus([['status' => 'cancelled', 'payment_status' => 'unpaid'], ['status' => 'ready_for_fulfilment', 'payment_status' => 'paid']]), 'Ready plus cancelled');
});

check('Refunds require administrator, Paystack settlement and unique evidence', function () use ($admin, $shop): void {
    runScript([], static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $shop),
        'not allowed', null, false, false);
    foreach (['card', 'mobile_money', 'cash', 'bank_transfer'] as $method) {
        runScript([], static fn() => OrderService::recordRefund(41, $method, 'RF-41', 'Duplicate', $admin),
            'Paystack is the only available refund method', null, false, false);
    }
    foreach (['', str_repeat('R', 121)] as $reference) {
        runScript([], static fn() => OrderService::recordRefund(41, 'paystack', $reference, 'Duplicate', $admin),
            'refund reference', null, false, false);
    }
    foreach (['', str_repeat('R', 256)] as $reason) {
        runScript([], static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', $reason, $admin),
            'refund reason', null, false, false);
    }
        runScript([actorLockStep($admin), lockStep(null)],
            static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $admin), 'Order not found');
    runScript([actorLockStep($admin), lockStep(fixture())],
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $admin), 'Only a paid or partially refunded order');
    runScript([actorLockStep($admin), lockStep(fixture(['payment_method' => 'mobile_money', 'payment_status' => 'paid']))],
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $admin), 'Only an order paid through Paystack');
    $noSettlement = refundSteps(fixture(['payment_status' => 'paid']));
    $noSettlement[2]['rows'] = [];
    runScript(array_slice($noSettlement, 0, 3),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $admin), 'successful Paystack transaction is required');
});

check('Completed and legacy delivered refunds require a resolved refund issue', function () use ($admin): void {
    foreach (['completed', 'delivered'] as $status) {
        $order = fixture(['status' => $status, 'payment_status' => 'paid']);
        $steps = refundSteps($order, 'paystack', 'RF-41', 'Duplicate', ['resolved_refund_dispute' => false]);
        runScript(sliceThrough($steps, 'FROM fp_delivery_disputes'),
            static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate', $admin), 'resolved refund issue');
    }
});

check('Refund evidence, commission reversal, payout impact and notification commit atomically', function () use ($admin): void {
    foreach (['pending_payment', 'confirmed', 'processing', 'ready_for_fulfilment', 'cancelled', 'completed', 'delivered'] as $status) {
        $order = fixture(['status' => $status, 'payment_status' => 'paid']);
        runScript(refundSteps($order, '  paystack  ', '  RF-41  ', '  Duplicate payment  '),
            static fn() => OrderService::recordRefund(41, '  paystack  ', '  RF-41  ', '  Duplicate payment  ', $admin));
    }
    $order = fixture(['payment_status' => 'paid']);
    $duplicate = refundSteps($order);
    foreach ($duplicate as $index => $expected) {
        if (str_contains($expected['sql'], 'FROM fp_refunds WHERE reference=')) {
            $duplicate[$index]['rows'] = [['id' => 9]];
            runScript(array_slice($duplicate, 0, $index + 1),
                static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate payment', $admin), 'already been recorded');
            break;
        }
    }
    $steps = refundSteps($order);
    foreach ($steps as $index => $expected) {
        if (str_starts_with($expected['sql'], 'SELECT ')) {
            continue;
        }
        $failure = new RuntimeException('Injected refund failure ' . $index);
        $failing = array_slice($steps, 0, $index + 1);
        $failing[$index]['failure'] = $failure;
        runScript($failing, static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate payment', $admin), null, $failure);
    }
    $failure = new RuntimeException('Injected refund commit failure');
    runScript($steps, static fn() => OrderService::recordRefund(41, 'paystack', 'RF-41', 'Duplicate payment', $admin), null, $failure, true);
});

check('Partial and full refunds reconcile commission, product value and payouts', function () use ($admin): void {
    runScript(refundSteps(fixture(['payment_status' => 'paid']), 'paystack', 'RF-PART-1', 'Partial return', ['amount_minor' => 4000]),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-PART-1', 'Partial return', $admin, '40.00'));
    $prior = [['id' => 1, 'amount' => '40.00', 'product_amount' => '32.00']];
    runScript(refundSteps(fixture(['payment_status' => 'partially_refunded', 'commission_amount' => '2.40']),
        'paystack', 'RF-PART-2', 'Second partial return', ['amount_minor' => 4000, 'prior_refunds' => $prior]),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-PART-2', 'Second partial return', $admin, '40.00'));
    $prior[] = ['id' => 2, 'amount' => '40.00', 'product_amount' => '32.00'];
    runScript(refundSteps(fixture(['payment_status' => 'partially_refunded', 'commission_amount' => '0.80']),
        'paystack', 'RF-PART-3', 'Final partial return', ['amount_minor' => 2000, 'prior_refunds' => $prior]),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-PART-3', 'Final partial return', $admin, '20.00'));
    runScript(refundSteps(fixture(['payment_status' => 'paid']), 'paystack', 'RF-GEN', 'Generated payout', [
        'amount_minor' => 4000, 'payout' => ['id' => 3, 'status' => 'generated'],
    ]), static fn() => OrderService::recordRefund(41, 'paystack', 'RF-GEN', 'Generated payout', $admin, '40.00'));
    runScript(refundSteps(fixture(['payment_status' => 'paid']), 'paystack', 'RF-PAID', 'Paid payout', [
        'amount_minor' => 4000, 'payout' => ['id' => 4, 'status' => 'paid'],
    ]), static fn() => OrderService::recordRefund(41, 'paystack', 'RF-PAID', 'Paid payout', $admin, '40.00'));
    runScript(refundSteps(fixture(['status' => 'issue_reported', 'payment_status' => 'paid']),
        'paystack', 'RF-ISSUE', 'Resolved refund issue', ['auto_cancel' => true]),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-ISSUE', 'Resolved refund issue', $admin));
    runScript(refundSteps(fixture(['payment_status' => 'paid']), 'paystack', 'RF-LEGACY', 'Legacy full refund', [
        'partial_refunds_available' => false,
    ]), static fn() => OrderService::recordRefund(41, 'paystack', 'RF-LEGACY', 'Legacy full refund', $admin));
});

check('Refund amount limits and paid-payout schema requirements fail closed', function () use ($admin): void {
    $order = fixture(['payment_status' => 'paid']);
    foreach (['0.00', '100.01', '-1.00', 'invalid'] as $amount) {
        $steps = sliceThrough(refundSteps($order, 'paystack', 'RF-LIMIT', 'Limit check'), 'FROM fp_refunds WHERE order_id=');
        runScript($steps, static fn() => OrderService::recordRefund(41, 'paystack', 'RF-LIMIT', 'Limit check', $admin, $amount),
            (str_contains($amount, 'invalid') || str_starts_with($amount, '-')) ? 'financial amount is invalid' : 'greater than zero');
    }
    $legacy = refundSteps($order, 'paystack', 'RF-NO-SCHEMA', 'Consolidated schema required', [
        'amount_minor' => 4000, 'partial_refunds_available' => false,
    ]);
    runScript(sliceThrough($legacy, "COLUMN_NAME=?"),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-NO-SCHEMA', 'Consolidated schema required', $admin, '40.00'),
        'Partial refunds require the consolidated database schema');
    $paidPayout = refundSteps($order, 'paystack', 'RF-NO-ADJ', 'Adjustment table required', [
        'amount_minor' => 4000, 'payout' => ['id' => 4, 'status' => 'paid'], 'payout_adjustments_available' => false,
    ]);
        runScript(sliceThrough($paidPayout, "TABLE_NAME=?", ['fp_payout_adjustments']),
        static fn() => OrderService::recordRefund(41, 'paystack', 'RF-NO-ADJ', 'Adjustment table required', $admin, '40.00'),
        'Install the consolidated database schema');
});

check('Retired rider and manual-payment entry points remain absent', function (): void {
    foreach (['assignRider', 'updateDeliveryInstructions', 'submitPayment', 'verifyPayment'] as $method) {
        expectSame(false, method_exists(OrderService::class, $method), $method . ' is retired');
    }
});

fwrite(STDOUT, $passed . ' checks passed; ' . $failed . ' failed. No live database was used.' . PHP_EOL);
exit($failed === 0 ? 0 : 1);
