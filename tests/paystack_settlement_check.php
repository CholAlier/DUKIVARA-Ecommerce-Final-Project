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

// Standalone settlement checks: no bootstrap, credentials, PDO driver or network request.
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $start, ?int $length = null, ?string $encoding = null): string
    {
        preg_match_all('/./us', $value, $matches);
        $characters = $matches[0];
        return implode('', array_slice($characters, $start, $length));
    }
}
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $value, ?string $encoding = null): int
    {
        preg_match_all('/./us', $value, $matches);
        return count($matches[0]);
    }
}

require dirname(__DIR__) . '/app/Services/PaystackService.php';
require dirname(__DIR__) . '/app/Services/OrderService.php';
require dirname(__DIR__) . '/app/Services/CommissionService.php';

$config = [
    'paystack' => [
        'secret_key' => 'sk_live_YOUR_SECRET_KEY_HERE',
        'public_key' => 'pk_live_YOUR_PUBLIC_KEY_HERE',
        'currency' => 'GHS',
    ],
];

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

function step(string $sql, array $params, array $rows = []): array
{
    return ['sql' => normalizeSql($sql), 'params' => $params, 'rows' => $rows];
}

final class PaystackSettlementTestPDO extends PDO
{
    private bool $active = false;
    public array $staged = [];
    public array $committed = [];
    public int $commits = 0;
    public int $rollbacks = 0;
    private int $insertId = 101;

    public function __construct(private array $script)
    {
        // Deliberately do not call PDO::__construct(): no database connection exists.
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
        expectSame(true, $this->active, 'Every settlement query is transactional');
        $expected = array_shift($this->script);
        if ($expected === null) {
            throw new LogicException('Unexpected query: ' . normalizeSql($query));
        }
        expectSame($expected['sql'], normalizeSql($query), 'Query order and SQL');
        return new PaystackSettlementTestStatement($this, $expected);
    }

    public function executeStep(array $expected, ?array $params): void
    {
        expectSame(true, $this->active, 'Statement executes inside transaction');
        expectSame($expected['params'], $params, 'Bound parameters');
        if (!str_starts_with($expected['sql'], 'SELECT ')) {
            $this->staged[] = [$expected['sql'], $params];
        }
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
        return true;
    }

    public function expectConsumed(): void
    {
        expectSame([], $this->script, 'All expected statements executed');
    }
}

final class PaystackSettlementTestStatement extends PDOStatement
{
    private int $cursor = 0;

    public function __construct(private PaystackSettlementTestPDO $db, private array $expected)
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

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn(array $row): mixed => array_values($row)[0], $this->expected['rows']);
        }
        return $this->expected['rows'];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch();
        return $row === false ? false : (array_values($row)[$column] ?? false);
    }
}

function db(): PDO
{
    global $testDb;
    if (!$testDb instanceof PaystackSettlementTestPDO) {
        throw new LogicException('Only the in-memory PDO double is permitted.');
    }
    return $testDb;
}

function commission_service(): CommissionService
{
    return new CommissionService(db());
}

function audit(string $action, string $entity = '', ?int $id = null, string $details = ''): void
{
    db()->prepare(
        'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)'
    )->execute([null, $action, $entity, $id, $details, '']);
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
    db()->prepare(
        'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)'
    )->execute([$userId, $title, mb_substr($message, 0, 500, 'UTF-8'), $link, $eventKey]);
}

function settlementTransaction(array $changes = []): array
{
    return array_replace([
        'id' => 7,
        'reference' => 'DK-TEST-CHECKOUT-1234',
        'checkout_group' => 'test_checkout_group_1234',
        'shop_id' => 5,
        'email' => 'retailer@example.com',
        'amount_minor' => 10000,
        'currency' => 'GHS',
        'status' => 'pending',
        'provider_status' => 'initialized',
        'authorization_url' => 'https://checkout.paystack.com/test',
        'access_code' => 'test-access-code',
    ], $changes);
}

function settlementResponse(string $status = 'success', array $dataChanges = []): array
{
    $transaction = settlementTransaction();
    $data = array_replace_recursive([
        'status' => $status,
        'reference' => $transaction['reference'],
        'currency' => $transaction['currency'],
        'amount' => $transaction['amount_minor'],
        'customer' => ['email' => $transaction['email']],
        'metadata' => ['checkout_group' => $transaction['checkout_group']],
        'authorization_url' => $transaction['authorization_url'],
        'access_code' => $transaction['access_code'],
    ], $dataChanges);
    return ['status' => true, 'data' => $data];
}

function settlementOrder(int $id, string $total, string $status = 'placed', int $wholesalerId = 7): array
{
    return [
        'id' => $id,
        'order_number' => 'FS-' . $id,
        'shop_id' => 5,
        'wholesaler_id' => $wholesalerId,
        'checkout_group' => settlementTransaction()['checkout_group'],
        'status' => $status,
        'payment_method' => 'paystack',
        'payment_status' => 'pending',
        'subtotal' => $total,
        'commission_amount' => '0.00',
        'total' => $total,
    ];
}

function lockStep(array $transaction): array
{
    return step(
        'SELECT * FROM fp_paystack_transactions WHERE id=? FOR UPDATE',
        [(int)$transaction['id']],
        [$transaction]
    );
}

function ordersStep(array $orders): array
{
    return step(
        'SELECT * FROM fp_orders WHERE checkout_group=? ORDER BY id FOR UPDATE',
        [(string)$orders[0]['checkout_group'] ?? settlementTransaction()['checkout_group']],
        $orders
    );
}

function auditStep(string $action, int $transactionId, string $details): array
{
    return step(
        'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)',
        [null, $action, 'payment', $transactionId, $details, '']
    );
}

function notificationStep(int $userId, string $title, string $message, string $link, ?string $eventKey = null): array
{
    if ($eventKey === null) {
        return step(
            'INSERT INTO fp_notifications(user_id,title,message,link) VALUES(?,?,?,?)',
            [$userId, $title, $message, $link]
        );
    }
    return step(
        'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
        [$userId, $title, $message, $link, 'user:' . $userId . ':' . $eventKey]
    );
}

function commissionLedgerSchemaStep(): array
{
    return step(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
        ['fp_commission_ledger'],
        [['1']]
    );
}

function commissionProductAmountSchemaStep(): array
{
    return step(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
        ['fp_refunds', 'product_amount'],
        [['1']]
    );
}

function commissionUpdateStep(string $amount, int $orderId): array
{
    return step('UPDATE fp_orders SET commission_amount=? WHERE id=?', [$amount, $orderId]);
}

function commissionAccrualStep(array $order, array $transaction): array
{
    $amounts = CommissionService::allocate([$order])[(int)$order['id']];
    return step(
        "INSERT INTO fp_commission_ledger
         (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
          gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
          payment_provider,payment_provider_reference,provider_status,notes)
         VALUES(?,?,?,?,?,?,?,5.00,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)",
        [
            'paystack:' . (int)$transaction['id'] . ':order:' . (int)$order['id'] . ':accrued',
            'accrued',
            (int)$order['id'],
            (string)$order['checkout_group'],
            (int)$order['wholesaler_id'],
            (int)$order['shop_id'],
            CommissionService::minorToMoney($amounts['gross_minor']),
            CommissionService::minorToMoney($amounts['commission_minor']),
            CommissionService::minorToMoney($amounts['net_minor']),
            'paystack',
            (string)$transaction['reference'],
            'success',
            'Fixed 5% product-subtotal accrual',
        ]
    );
}

function reversalOrdersStep(array $orders): array
{
    return step(
        "SELECT * FROM fp_orders WHERE checkout_group=? AND payment_method='paystack'
         AND payment_status IN ('paid','partially_refunded') ORDER BY id FOR UPDATE",
        [(string)$orders[0]['checkout_group']],
        $orders
    );
}

function commissionReverseSteps(array $order, array $transaction): array
{
    $orderId = (int)$order['id'];
    $eventKey = 'paystack:' . (int)$transaction['id'] . ':order:' . $orderId . ':reversed';
    $subtotalMinor = CommissionService::moneyToMinor((string)$order['subtotal']);
    $commissionMinor = CommissionService::moneyToMinor((string)$order['commission_amount']);
    $netMinor = $subtotalMinor - $commissionMinor;
    $notes = 'Provider reversed the verified Paystack transaction';

    return [
        commissionLedgerSchemaStep(),
        step(
            'SELECT gross_amount,commission_amount,wholesaler_net_amount
             FROM fp_commission_ledger WHERE event_key=? LIMIT 1 FOR UPDATE',
            [$eventKey],
            []
        ),
        commissionProductAmountSchemaStep(),
        step(
            'SELECT id,amount,product_amount FROM fp_refunds WHERE order_id=? ORDER BY id',
            [$orderId],
            []
        ),
        step(
            "SELECT COALESCE(SUM(commission_amount),0) FROM fp_commission_ledger
             WHERE order_id=? AND event_type='accrued'",
            [$orderId],
            [[$order['commission_amount']]]
        ),
        commissionUpdateStep('0.00', $orderId),
        step(
            "INSERT INTO fp_commission_ledger
             (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
              gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
              payment_provider,payment_provider_reference,provider_status,created_by,notes)
             VALUES(?,'reversed',?,?,?,?,?,5.00,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)",
            [
                $eventKey,
                $orderId,
                (string)$order['checkout_group'],
                (int)$order['wholesaler_id'],
                (int)$order['shop_id'],
                CommissionService::minorToMoney(-$subtotalMinor),
                CommissionService::minorToMoney(-$commissionMinor),
                CommissionService::minorToMoney(-$netMinor),
                'paystack',
                (string)$transaction['reference'],
                'reversed',
                null,
                $notes,
            ]
        ),
        step(
            'SELECT p.id,p.status FROM fp_wholesaler_payouts p
             JOIN fp_payout_orders po ON po.payout_id=p.id
             WHERE po.order_id=? LIMIT 1 FOR UPDATE',
            [$orderId],
            []
        ),
    ];
}

function successfulSettlementSteps(array $locked, array $orders, array $response): array
{
    $data = $response['data'];
    $eligibleOrder = $orders[0];
    $allocation = CommissionService::allocate([$eligibleOrder])[(int)$eligibleOrder['id']];
    $commission = CommissionService::minorToMoney($allocation['commission_minor']);
    return [
        lockStep($locked),
        step(
            'SELECT * FROM fp_orders WHERE checkout_group=? ORDER BY id FOR UPDATE',
            [(string)$locked['checkout_group']],
            $orders
        ),
        step(
            "UPDATE fp_paystack_transactions
             SET status='success', provider_status=?, authorization_url=COALESCE(authorization_url, ?),
                 access_code=COALESCE(access_code, ?), provider_payload=?, verified_at=NOW(),
                 failure_reason=NULL, updated_at=NOW()
             WHERE id=? AND status<>'success'",
            [
                'success',
                (string)($data['authorization_url'] ?? ''),
                (string)($data['access_code'] ?? '') ?: null,
                json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                (int)$locked['id'],
            ]
        ),
        step(
            "UPDATE fp_orders SET payment_status='paid'
             WHERE checkout_group=? AND payment_method='paystack' AND status<>'cancelled'",
            [(string)$locked['checkout_group']]
        ),
        step(
            'SELECT * FROM fp_orders WHERE id = ? FOR UPDATE',
            [(int)$eligibleOrder['id']],
            [array_replace($eligibleOrder, ['payment_status' => 'paid'])]
        ),
        step(
            'UPDATE fp_orders SET status = ?, delivery_note = ? WHERE id = ?',
            ['confirmed', 'Paystack payment verified', (int)$eligibleOrder['id']]
        ),
        step(
            'INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason) VALUES(?,?,?,?,?)',
            [(int)$eligibleOrder['id'], null, (string)$eligibleOrder['status'], 'confirmed', 'Paystack payment verified']
        ),
        step(
            'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)',
            [null, 'order_status_changed', 'order', (int)$eligibleOrder['id'], 'confirmed: Paystack payment verified', '']
        ),
        notificationStep(
            (int)$eligibleOrder['shop_id'],
            'Order status updated',
            'Order ' . (string)$eligibleOrder['order_number'] . ' is now Confirmed. Reason: Paystack payment verified',
            '?r=orders',
            'order:' . (int)$eligibleOrder['id'] . ':status:confirmed:history:101:shop'
        ),
        notificationStep(
            (int)$eligibleOrder['wholesaler_id'],
            'Order status updated',
            'Order ' . (string)$eligibleOrder['order_number'] . ' is now Confirmed. Reason: Paystack payment verified',
            '?r=manage-orders',
            'order:' . (int)$eligibleOrder['id'] . ':status:confirmed:history:101:wholesaler'
        ),
        commissionLedgerSchemaStep(),
        commissionUpdateStep($commission, (int)$eligibleOrder['id']),
        commissionAccrualStep($eligibleOrder, $locked),
        auditStep('paystack_payment_verified', (int)$locked['id'], (string)$locked['reference']),
        notificationStep(
            (int)$locked['shop_id'],
            'Payment successful',
            'Your Paystack payment was verified successfully.',
            '?r=orders',
            'paystack:' . (int)$locked['id'] . ':shop'
        ),
        step(
            "SELECT DISTINCT wholesaler_id FROM fp_orders
             WHERE checkout_group=? AND status<>'cancelled'",
            [(string)$locked['checkout_group']],
            [[7]]
        ),
        notificationStep(
            7,
            'Payment received',
            'A Paystack checkout payment has been verified.',
            '?r=manage-orders',
            'paystack:' . (int)$locked['id'] . ':wholesaler:7'
        ),
    ];
}

function unsuccessfulSettlementSteps(array $locked, array $response, string $title, array $orders = []): array
{
    $status = strtolower((string)$response['data']['status']);
    $group = (string)$locked['checkout_group'];
    $reversalOfSettledPayment = $status === 'reversed' && $locked['status'] === 'success';
    $orderSql = $status === 'reversed'
        ? ($reversalOfSettledPayment
            ? "UPDATE fp_orders SET payment_status='refunded'
               WHERE checkout_group=? AND payment_method='paystack'
                 AND payment_status IN ('paid','partially_refunded')"
            : "UPDATE fp_orders SET payment_status='failed'
               WHERE checkout_group=? AND payment_method='paystack'
                 AND payment_status IN ('unpaid','initializing','pending','failed','abandoned')
                 AND status<>'cancelled'")
        : "UPDATE fp_orders SET payment_status=?
           WHERE checkout_group=? AND payment_method='paystack'
             AND payment_status IN ('unpaid','initializing','pending')
             AND status<>'cancelled'";
    $orderParams = $status === 'reversed' ? [$group] : [$status, $group];

    $steps = [
        lockStep($locked),
        step(
            "UPDATE fp_paystack_transactions
             SET status=?, provider_status=?, provider_payload=?, failure_reason=?, verified_at=NOW(), updated_at=NOW()
             WHERE id=?",
            [
                $status,
                $status,
                json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'Provider status: ' . $status,
                (int)$locked['id'],
            ]
        ),
    ];
    if ($reversalOfSettledPayment) {
        if (!$orders) {
            throw new LogicException('A reversal fixture must include the locked paid orders.');
        }
        $steps[] = reversalOrdersStep($orders);
        foreach ($orders as $order) {
            array_push($steps, ...commissionReverseSteps($order, $locked));
        }
    }
    $steps[] = step($orderSql, $orderParams);
    $steps[] = auditStep('paystack_payment_' . $status, (int)$locked['id'], (string)$locked['reference'] . ': ' . $status);
    $steps[] = notificationStep(
        (int)$locked['shop_id'],
        $title,
        'Your Paystack payment status is now ' . $status . '.',
        '?r=orders'
    );
    return $steps;
}

function runSettlement(array $steps, array $transaction, array $response, ?string $error = null): array
{
    global $testDb;
    $testDb = new PaystackSettlementTestPDO($steps);
    $method = new ReflectionMethod(PaystackService::class, 'settleProviderResponse');
    $method->setAccessible(true);
    $caught = null;
    $result = null;
    try {
        $result = $method->invoke(null, (string)$transaction['reference'], $transaction, $response);
    } catch (Throwable $e) {
        $caught = $e;
    }

    if ($error !== null) {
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
    if ($error !== null) {
        expectSame(0, $testDb->commits, 'Failure never commits');
        expectSame([], $testDb->committed, 'Failure persists no writes');
        expectSame($steps === [] ? 0 : 1, $testDb->rollbacks, 'Failure rolls back an active transaction');
    } else {
        expectSame(1, $testDb->commits, 'Success commits once');
        expectSame(0, $testDb->rollbacks, 'Success does not roll back');
        $writes = array_values(array_filter($steps, static fn(array $s): bool => !str_starts_with($s['sql'], 'SELECT ')));
        expectSame(
            array_map(static fn(array $s): array => [$s['sql'], $s['params']], $writes),
            $testDb->committed,
            'All expected writes commit together'
        );
    }
    return [$testDb, $result];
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

check('Successful settlement excludes cancelled orders and commits evidence once', function (): void {
    $transaction = settlementTransaction();
    $response = settlementResponse();
    $orders = [
        array_replace(settlementOrder(41, '100.00'), ['subtotal' => '90.00']),
        array_replace(settlementOrder(42, '40.00', 'cancelled'), ['checkout_group' => $transaction['checkout_group']]),
    ];
    [$db, $result] = runSettlement(successfulSettlementSteps($transaction, $orders, $response), $transaction, $response);
    expectSame('success', $result['status'], 'Settled status');
    expectSame(12, count($db->committed), 'Payment, status, commission, audit and notifications commit together');
    $commissionUpdate = array_values(array_filter(
        $db->committed,
        static fn(array $write): bool => $write[0] === 'UPDATE fp_orders SET commission_amount=? WHERE id=?'
    ));
    expectSame('4.50', $commissionUpdate[0][1][0], 'Commission is five percent of product subtotal only');
    $accrual = array_values(array_filter(
        $db->committed,
        static fn(array $write): bool => str_starts_with($write[0], 'INSERT INTO fp_commission_ledger')
    ));
    expectSame(['90.00', '4.50', '85.50'], array_slice($accrual[0][1], 6, 3),
        'Retailer payment total includes no additional commission charge and wholesaler receives 95%');
});

check('Successful settlement revalidates every provider field against the locked row', function (): void {
    $transaction = settlementTransaction();
    $response = settlementResponse();
    $changes = [
        ['amount_minor' => 12000],
        ['currency' => 'USD'],
        ['email' => 'changed@example.com'],
        ['checkout_group' => 'changed_checkout_group'],
        ['reference' => 'DK-CHANGED-REFERENCE-1234'],
    ];
    foreach ($changes as $change) {
        runSettlement(
            [lockStep(settlementTransaction($change))],
            $transaction,
            $response,
            'does not match this checkout'
        );
    }
});

check('Mismatched provider evidence is rejected before any write for success and failure responses', function (): void {
    $transaction = settlementTransaction();
    $changes = [
        ['reference' => 'DK-OTHER-REFERENCE-1234'],
        ['amount' => 9999],
        ['currency' => 'USD'],
        ['customer' => ['email' => 'other@example.com']],
        ['metadata' => ['checkout_group' => 'other_checkout_group']],
    ];
    foreach (['success', 'failed'] as $status) {
        foreach ($changes as $change) {
            runSettlement([], $transaction, settlementResponse($status, $change), 'does not match this checkout');
        }
    }
});

check('Duplicate success callbacks are idempotent and do not repeat notifications', function (): void {
    $transaction = settlementTransaction();
    $response = settlementResponse();
    $locked = settlementTransaction(['status' => 'success', 'provider_status' => 'success']);
    [$db, $result] = runSettlement([lockStep($locked)], $transaction, $response);
    expectSame('success', $result['status'], 'Existing settled status returned');
    expectSame([], $db->committed, 'Duplicate callback performs no writes');
});

check('A reversed transaction cannot be settled again', function (): void {
    $transaction = settlementTransaction(['status' => 'reversed']);
    runSettlement(
        [lockStep($transaction)],
        $transaction,
        settlementResponse(),
        'cannot be settled again'
    );
});

check('Failed, abandoned and cancelled states update only non-cancelled orders', function (): void {
    foreach (['failed' => 'Payment failed', 'abandoned' => 'Payment abandoned', 'cancelled' => 'Payment cancelled'] as $status => $title) {
        $transaction = settlementTransaction();
        $response = settlementResponse($status);
        [, $result] = runSettlement(unsuccessfulSettlementSteps($transaction, $response, $title), $transaction, $response);
        expectSame($status, $result['status'], 'Terminal status recorded');
    }
});

check('Reversal marks paid orders refunded and duplicate reversals are idempotent', function (): void {
    $transaction = settlementTransaction(['status' => 'success']);
    $response = settlementResponse('reversed');
    $order = array_replace(settlementOrder(41, '100.00'), [
        'payment_status' => 'paid',
        'commission_amount' => '5.00',
    ]);
    [, $result] = runSettlement(
        unsuccessfulSettlementSteps($transaction, $response, 'Payment reversed', [$order]),
        $transaction,
        $response
    );
    expectSame('reversed', $result['status'], 'Reversal recorded');

    $locked = settlementTransaction(['status' => 'reversed', 'provider_status' => 'reversed']);
    [$db, $duplicate] = runSettlement([lockStep($locked)], $transaction, $response);
    expectSame('reversed', $duplicate['status'], 'Existing reversal returned');
    expectSame([], $db->committed, 'Duplicate reversal performs no writes');
});

check('Stale failure and reversal events cannot overwrite incompatible local states', function (): void {
    $transaction = settlementTransaction();
    $success = settlementTransaction(['status' => 'success']);
    [, $failedResult] = runSettlement([lockStep($success)], $transaction, settlementResponse('failed'));
    expectSame('success', $failedResult['status'], 'Settled payment survives stale failure');

    $pending = settlementTransaction();
    $reversedResponse = settlementResponse('reversed');
    [$db, $reversedResult] = runSettlement(
        unsuccessfulSettlementSteps($pending, $reversedResponse, 'Payment reversed'),
        $transaction,
        $reversedResponse
    );
    expectSame('reversed', $reversedResult['status'], 'Provider reversal is recorded before local settlement');
    expectSame(true, in_array(
        ["UPDATE fp_orders SET payment_status='failed' WHERE checkout_group=? AND payment_method='paystack' AND payment_status IN ('unpaid','initializing','pending','failed','abandoned') AND status<>'cancelled'",
            [$pending['checkout_group']]],
        $db->committed,
        true
    ), 'Unsettled checkout is failed so it cannot remain pending or accrue commission');
    expectSame(false, (bool)array_filter(
        $db->committed,
        static fn(array $write): bool => str_contains($write[0], 'INSERT INTO fp_commission_ledger')
    ), 'Unsettled reversal does not create commission reversal entries');
});

check('Unsuccessful settlement revalidates the locked transaction identity', function (): void {
    $transaction = settlementTransaction();
    $response = settlementResponse('failed');
    runSettlement(
        [lockStep(settlementTransaction(['checkout_group' => 'changed_checkout_group']))],
        $transaction,
        $response,
        'changed before its status was recorded'
    );
});

check('A checkout total mismatch rolls back without marking orders paid', function (): void {
    $transaction = settlementTransaction();
    $response = settlementResponse();
    $orders = [
        settlementOrder(41, '90.00'),
        array_replace(settlementOrder(42, '40.00', 'cancelled'), ['checkout_group' => $transaction['checkout_group']]),
    ];
    runSettlement(
        [lockStep($transaction), ordersStep($orders)],
        $transaction,
        $response,
        'does not match the checkout total'
    );
});

check('Pending provider status and malformed responses leave local state untouched', function (): void {
    $transaction = settlementTransaction();
    runSettlement([], $transaction, settlementResponse('pending'), 'has not completed successfully');
    runSettlement([], $transaction, ['status' => true], 'invalid verification response');
});

fwrite(STDOUT, $passed . ' checks passed; ' . $failed . ' failed. No live database or Paystack request was used.' . PHP_EOL);
exit($failed === 0 ? 0 : 1);
