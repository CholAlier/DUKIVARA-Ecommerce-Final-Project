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

// Standalone commission regression checks: no bootstrap, credentials or live database.
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $start, ?int $length = null, ?string $encoding = null): string
    {
        return $length === null ? substr($value, $start) : substr($value, $start, $length);
    }
}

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

function step(string $sql, ?array $params = null, array $rows = []): array
{
    return ['sql' => normalizeSql($sql), 'params' => $params, 'rows' => $rows];
}

function stepMulti(string $sql, array $executions, array $rows = []): array
{
    return ['sql' => normalizeSql($sql), 'params' => null, 'executions' => $executions, 'rows' => $rows];
}

final class CommissionTestPDO extends PDO
{
    public array $writes = [];

    public function __construct(private array $script)
    {
        // Deliberately no PDO::__construct(): there is no database connection.
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $expected = array_shift($this->script);
        if ($expected === null) {
            throw new LogicException('Unexpected query: ' . normalizeSql($query));
        }
        expectSame($expected['sql'], normalizeSql($query), 'Query order and SQL');
        return new CommissionTestStatement($this, $expected);
    }

    public function executeStep(array $expected, ?array $params, int $run = 0): void
    {
        $wanted = $expected['executions'][$run] ?? $expected['params'] ?? null;
        expectSame($wanted, $params, 'Bound parameters');
        if (!str_starts_with($expected['sql'], 'SELECT ')) {
            $this->writes[] = [$expected['sql'], $params];
        }
    }

    public function expectConsumed(): void
    {
        expectSame([], $this->script, 'All expected statements executed');
    }
}

final class CommissionTestStatement extends PDOStatement
{
    private int $cursor = 0;
    private int $run = 0;

    public function __construct(private CommissionTestPDO $db, private array $expected)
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
}

function tableStep(string $table, int $count = 1): array
{
    return step(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
        [$table],
        [['count' => $count]]
    );
}

function columnStep(string $table, string $column, int $count = 1): array
{
    return step(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?',
        [$table, $column],
        [['count' => $count]]
    );
}

function indexStep(string $table, string $index, int $count): array
{
    return step(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?',
        [$table, $index],
        [['count' => $count]]
    );
}

function orderFixture(array $changes = []): array
{
    return array_replace([
        'id' => 41,
        'checkout_group' => 'test-group',
        'wholesaler_id' => 7,
        'shop_id' => 5,
        'status' => 'delivered',
        'subtotal' => '80.00',
        'total' => '100.00',
        'commission_amount' => '4.00',
    ], $changes);
}

function runCommissionScript(array $steps, callable $action): array
{
    $db = new CommissionTestPDO($steps);
    $service = new CommissionService($db);
    $result = $action($service, $db);
    $db->expectConsumed();
    return [$result, $db];
}

function reverseSteps(array $order, string $productAmount, array $previousRefunds, string $originalCommission,
    string $newCommission, string $grossReversal, string $commissionReversal, string $netReversal,
    string $eventKey, array $payout = [], bool $adjustmentsAvailable = true): array
{
    $reference = str_starts_with($eventKey, 'paystack:refund:')
        ? substr($eventKey, strlen('paystack:refund:'))
        : 'DK-TEST';
    $steps = [
        tableStep('fp_commission_ledger'),
        step(
            'SELECT gross_amount,commission_amount,wholesaler_net_amount
                 FROM fp_commission_ledger WHERE event_key=? LIMIT 1 FOR UPDATE',
            [$eventKey]
        ),
        columnStep('fp_refunds', 'product_amount'),
        step('SELECT id,amount,product_amount FROM fp_refunds WHERE order_id=? ORDER BY id', [(int)$order['id']], $previousRefunds),
        step(
            "SELECT COALESCE(SUM(commission_amount),0) FROM fp_commission_ledger
                 WHERE order_id=? AND event_type='accrued'",
            [(int)$order['id']],
            [['commission' => $originalCommission]]
        ),
        step('UPDATE fp_orders SET commission_amount=? WHERE id=?', [$newCommission, (int)$order['id']]),
        step(
            "INSERT INTO fp_commission_ledger
                 (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
                  gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
                  payment_provider,payment_provider_reference,provider_status,created_by,notes)
                 VALUES(?,'reversed',?,?,?,?,?,5.00,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)",
            [
                $eventKey,
                (int)$order['id'],
                (string)$order['checkout_group'],
                (int)$order['wholesaler_id'],
                $order['shop_id'] !== null ? (int)$order['shop_id'] : null,
                '-' . $grossReversal,
                '-' . $commissionReversal,
                '-' . $netReversal,
                'paystack',
                $reference,
                'refunded',
                1,
                'Test refund',
            ]
        ),
        step(
            'SELECT p.id,p.status FROM fp_wholesaler_payouts p
             JOIN fp_payout_orders po ON po.payout_id=p.id
             WHERE po.order_id=? LIMIT 1 FOR UPDATE',
            [(int)$order['id']],
            $payout ? [$payout] : []
        ),
    ];
    if ($payout && $payout['status'] !== 'generated') {
        $steps[] = tableStep('fp_payout_adjustments', $adjustmentsAvailable ? 1 : 0);
        if ($adjustmentsAvailable) {
            $steps[] = step(
                'INSERT INTO fp_payout_adjustments
                 (event_key,payout_id,order_id,gross_adjustment,commission_adjustment,net_adjustment,reason,created_by)
                 VALUES(?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)',
                [
                    $eventKey,
                    (int)$payout['id'],
                    (int)$order['id'],
                    '-' . $grossReversal,
                    '-' . $commissionReversal,
                    '-' . $netReversal,
                    'Test refund',
                    1,
                ]
            );
        }
    } elseif ($payout) {
        $steps[] = step(
            'UPDATE fp_wholesaler_payouts
                 SET gross_amount=GREATEST(0,gross_amount-?),
                     commission_amount=GREATEST(0,commission_amount-?),
                     net_amount=GREATEST(0,net_amount-?)
                 WHERE id=? AND status=\'generated\'',
            [$grossReversal, $commissionReversal, $netReversal, (int)$payout['id']]
        );
    }
    return $steps;
}

$passed = 0;

function passCommission(string $name): void
{
    global $passed;
    ++$passed;
    echo 'PASS: ' . $name . PHP_EOL;
}

try {
    $allocation = CommissionService::allocate([
        ['id' => 1, 'subtotal' => '10.00'],
        ['id' => 2, 'subtotal' => '10.00'],
        ['id' => 3, 'subtotal' => '10.00'],
    ]);
    expectSame(150, array_sum(array_column($allocation, 'commission_minor')), 'Combined commission is rounded once');
    expectSame(3000, array_sum(array_column($allocation, 'gross_minor')), 'Delivery fees are not part of subtotals');
    expectSame(2850, array_sum(array_column($allocation, 'net_minor')), 'Wholesaler nets reconcile');
    passCommission('Fixed commission is five percent of product subtotals and reconciles across a checkout');

    $allocation = CommissionService::allocate([
        ['id' => 1, 'subtotal' => '0.10'],
        ['id' => 2, 'subtotal' => '0.10'],
        ['id' => 3, 'subtotal' => '0.10'],
    ]);
    expectSame(2, array_sum(array_column($allocation, 'commission_minor')), 'Fractional minor units round once');
    expectSame(1, $allocation[1]['commission_minor'], 'First deterministic remainder recipient');
    expectSame(1, $allocation[2]['commission_minor'], 'Second deterministic remainder recipient');
    expectSame(0, $allocation[3]['commission_minor'], 'Unallocated remainder stays zero');
    passCommission('Fractional remainder allocation is deterministic and never loses a minor unit');

    expectSame('0.01', CommissionService::minorToMoney(1), 'Minor-unit formatting');
    expectSame('-1.25', CommissionService::minorToMoney(-125), 'Negative adjustment formatting');
    expectSame(125, CommissionService::moneyToMinor('1.25'), 'Money parsing');
    foreach (['-1.00', '1.234', 'abc', ''] as $invalid) {
        $rejected = false;
        try {
            CommissionService::moneyToMinor($invalid);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'invalid');
        }
        expectSame(true, $rejected, 'Invalid financial amount rejected: ' . $invalid);
    }
    passCommission('Financial amount parsing rejects malformed and negative inputs');

    $orders = [
        ['id' => 41, 'checkout_group' => 'test-group', 'wholesaler_id' => 7, 'shop_id' => 5,
            'status' => 'placed', 'subtotal' => '0.10'],
        ['id' => 42, 'checkout_group' => 'test-group', 'wholesaler_id' => 8, 'shop_id' => 5,
            'status' => 'confirmed', 'subtotal' => '0.10'],
        ['id' => 43, 'checkout_group' => 'test-group', 'wholesaler_id' => 9, 'shop_id' => 5,
            'status' => 'cancelled', 'subtotal' => '100.00'],
    ];
    [, $db] = runCommissionScript([
        tableStep('fp_commission_ledger'),
        stepMulti('UPDATE fp_orders SET commission_amount=? WHERE id=?', [
            ['0.01', 41],
            ['0.00', 42],
        ]),
        stepMulti(
            "INSERT INTO fp_commission_ledger
             (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
              gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
              payment_provider,payment_provider_reference,provider_status,notes)
             VALUES(?,?,?,?,?,?,?,5.00,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)",
            [
                ['paystack:100:order:41:accrued', 'accrued', 41, 'test-group', 7, 5,
                    '0.10', '0.01', '0.09', 'paystack', 'DK-TEST', 'success', 'Fixed 5% product-subtotal accrual'],
                ['paystack:100:order:42:accrued', 'accrued', 42, 'test-group', 8, 5,
                    '0.10', '0.00', '0.10', 'paystack', 'DK-TEST', 'success', 'Fixed 5% product-subtotal accrual'],
            ]
        ),
    ], static function (CommissionService $service) use ($orders): void {
        $service->normalizeCheckout($orders, ['id' => 100, 'reference' => 'DK-TEST']);
    });
    expectSame(4, count($db->writes), 'Cancelled orders receive no commission writes');
    passCommission('Checkout normalization excludes cancelled orders and records idempotent accruals');

    [, $db] = runCommissionScript([
        tableStep('fp_commission_ledger', 0),
        stepMulti('UPDATE fp_orders SET commission_amount=? WHERE id=?', [
            ['0.01', 41],
            ['0.00', 42],
        ]),
    ], static function (CommissionService $service) use ($orders): void {
        $service->normalizeCheckout($orders, ['id' => 101, 'reference' => 'DK-TEST-2']);
    });
    expectSame(2, count($db->writes), 'Legacy schema updates commission without ledger writes');
    passCommission('Legacy-schema settlement retains fixed commission without inventing ledger rows');

    [$available] = runCommissionScript([
        columnStep('fp_refunds', 'product_amount'),
        indexStep('fp_refunds', 'uq_refunds_order', 0),
    ], static fn(CommissionService $service): bool => $service->partialRefundsAvailable());
    expectSame(true, $available, 'Consolidated schema supports partial refunds');
    [$available] = runCommissionScript([
        columnStep('fp_refunds', 'product_amount'),
        indexStep('fp_refunds', 'uq_refunds_order', 1),
    ], static fn(CommissionService $service): bool => $service->partialRefundsAvailable());
    expectSame(false, $available, 'Legacy unique order constraint blocks partial refunds');
    passCommission('Partial-refund support requires both product allocation and the replaced unique index');

    $order = orderFixture();
    [$result] = runCommissionScript(reverseSteps(
        $order, '32.00', [], '4.00', '2.40', '32.00', '1.60', '30.40', 'paystack:refund:RF-1'
    ), static fn(CommissionService $service) => $service->reverse(
        orderFixture(), 'paystack:refund:RF-1', 'RF-1', 'refunded', 1, '32.00', 'Test refund'
    ));
    expectSame(['gross' => 32.0, 'commission' => 1.6, 'net' => 30.4, 'remaining_commission' => 2.4],
        $result, 'Partial reversal amounts');
    passCommission('Partial refunds reverse proportional product value, commission and wholesaler net');

    $order = orderFixture(['commission_amount' => '2.40']);
    [$result] = runCommissionScript(reverseSteps(
        $order, '16.00', [['id' => 1, 'amount' => '40.00', 'product_amount' => '32.00']],
        '4.00', '1.60', '16.00', '0.80', '15.20', 'paystack:refund:RF-2'
    ), static fn(CommissionService $service) => $service->reverse(
        orderFixture(['commission_amount' => '2.40']), 'paystack:refund:RF-2', 'RF-2', 'refunded', 1,
        '16.00', 'Test refund'
    ));
    expectSame(['gross' => 16.0, 'commission' => 0.8, 'net' => 15.2, 'remaining_commission' => 1.6],
        $result, 'Second partial reversal amounts');
    passCommission('Successive partial refunds use prior product allocations without over-reversing commission');

    $order = orderFixture(['commission_amount' => '2.40']);
    [$result, $db] = runCommissionScript([
        tableStep('fp_commission_ledger'),
        step(
            'SELECT gross_amount,commission_amount,wholesaler_net_amount
                 FROM fp_commission_ledger WHERE event_key=? LIMIT 1 FOR UPDATE',
            ['paystack:refund:RF-1'],
            [['gross_amount' => '-32.00', 'commission_amount' => '-1.60', 'wholesaler_net_amount' => '-30.40']]
        ),
    ], static fn(CommissionService $service) => $service->reverse(
        orderFixture(['commission_amount' => '2.40']), 'paystack:refund:RF-1', 'RF-1', 'refunded', 1,
        '32.00', 'Test refund'
    ));
    expectSame(['gross' => 32.0, 'commission' => 1.6, 'net' => 30.4, 'remaining_commission' => 2.4],
        $result, 'Idempotent reversal result');
    expectSame([], $db->writes, 'Idempotent reversal performs no writes');
    passCommission('Immutable reversal event keys make retries idempotent');

    $order = orderFixture();
    [, $db] = runCommissionScript(reverseSteps(
        $order, '80.00', [], '4.00', '0.00', '80.00', '4.00', '76.00', 'paystack:refund:RF-3',
        ['id' => 501, 'status' => 'generated']
    ), static fn(CommissionService $service) => $service->reverse(
        orderFixture(), 'paystack:refund:RF-3', 'RF-3', 'refunded', 1, '80.00', 'Test refund'
    ));
    expectSame(true, str_starts_with($db->writes[2][0], 'UPDATE fp_wholesaler_payouts'),
        'Generated payout is adjusted in place');
    passCommission('Generated payouts are reduced by the exact gross, commission and net reversal');

    $order = orderFixture();
    [, $db] = runCommissionScript(reverseSteps(
        $order, '80.00', [], '4.00', '0.00', '80.00', '4.00', '76.00', 'paystack:refund:RF-4',
        ['id' => 502, 'status' => 'paid']
    ), static fn(CommissionService $service) => $service->reverse(
        orderFixture(), 'paystack:refund:RF-4', 'RF-4', 'refunded', 1, '80.00', 'Test refund'
    ));
    expectSame(true, str_starts_with($db->writes[2][0], 'INSERT INTO fp_payout_adjustments'),
        'Paid payout receives adjustment evidence');
    passCommission('Paid payouts retain immutable negative adjustment records');

    $rejected = false;
    try {
        runCommissionScript(reverseSteps(
            orderFixture(), '80.00', [], '4.00', '0.00', '80.00', '4.00', '76.00',
            'paystack:refund:RF-5', ['id' => 503, 'status' => 'paid'], false
        ), static fn(CommissionService $service) => $service->reverse(
            orderFixture(), 'paystack:refund:RF-5', 'RF-5', 'refunded', 1, '80.00', 'Test refund'
        ));
    } catch (RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), 'consolidated database schema');
    }
    expectSame(true, $rejected, 'Paid payout reversal fails closed without adjustment schema');
    passCommission('Paid-payout reversals fail closed when adjustment evidence cannot be stored');

    [$remaining] = runCommissionScript([
        columnStep('fp_refunds', 'product_amount'),
        step('SELECT id,amount,product_amount FROM fp_refunds WHERE order_id=? ORDER BY id', [41], [
            ['id' => 1, 'amount' => '40.00', 'product_amount' => '32.00'],
            ['id' => 2, 'amount' => '20.00', 'product_amount' => '16.00'],
        ]),
    ], static fn(CommissionService $service): string => $service->remainingProductAmount(orderFixture()));
    expectSame('32.00', $remaining, 'Remaining product amount');
    passCommission('Remaining product value excludes delivery fees and prior refund allocations');

    echo $passed . " commission checks passed; 0 failed. No live database was used.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
