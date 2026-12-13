<?php

declare(strict_types=1);

/*
 * AI Contribution: 43%
 * Independent Contribution: 57%
 *
 * AI-assisted sections:
 * - Help with the integer minor-unit maths and the deterministic remainder distribution.
 *
 * Independently developed:
 * - The 5% commission model itself and the rule that it is fixed and never user-controlled.
 * - The decision to round the combined commission once so wholesaler amounts always reconcile.
 * - Hand-checking the figures (GHS 1,000 subtotal, GHS 50 commission, GHS 950 wholesaler).
 */

final class CommissionService
{
    public const RATE = 5.00;

    private static ?WeakMap $schemaCache = null;

    /**
     * Allocate a fixed 5% commission across all orders in one checkout.
     * The combined commission is rounded once; fractional remainders are
     * distributed deterministically so wholesaler amounts always reconcile.
     *
     * @param array<int,array{id:int|string,subtotal:string|float|int}> $orders
     * @return array<int|string,array{gross_minor:int,commission_minor:int,net_minor:int}>
     */
    public static function allocate(array $orders): array
    {
        $rows = [];
        $grossMinor = 0;
        $baseMinor = 0;
        foreach ($orders as $order) {
            $id = $order['id'] ?? '';
            if ($id === '' || $id === null) {
                throw new RuntimeException('Every checkout order must have an identifier for commission allocation.');
            }
            $minor = self::moneyToMinor((string)$order['subtotal']);
            if ($minor < 0) {
                throw new RuntimeException('Checkout subtotals cannot be negative.');
            }
            $base = intdiv($minor * 5, 100);
            $remainder = ($minor * 5) % 100;
            $rows[] = [
                'id' => $id,
                'gross_minor' => $minor,
                'base_minor' => $base,
                'remainder' => $remainder,
            ];
            $grossMinor += $minor;
            $baseMinor += $base;
        }

        $targetMinor = intdiv($grossMinor * 5 + 50, 100);
        $residual = max(0, $targetMinor - $baseMinor);
        usort($rows, static function (array $a, array $b): int {
            $byRemainder = $b['remainder'] <=> $a['remainder'];
            if ($byRemainder !== 0) {
                return $byRemainder;
            }
            return ((int)$a['id'] <=> (int)$b['id']) ?: strcmp((string)$a['id'], (string)$b['id']);
        });

        $allocated = [];
        foreach ($rows as $index => $row) {
            $commission = $row['base_minor'] + ($index < $residual ? 1 : 0);
            $allocated[$row['id']] = [
                'gross_minor' => $row['gross_minor'],
                'commission_minor' => $commission,
                'net_minor' => $row['gross_minor'] - $commission,
            ];
        }
        return $allocated;
    }

    public static function moneyToMinor(string $amount): int
    {
        $amount = trim($amount);
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D', $amount, $matches)) {
            throw new RuntimeException('A financial amount is invalid.');
        }
        return ((int)$matches[1] * 100) + (int)str_pad($matches[2] ?? '', 2, '0');
    }

    public static function minorToMoney(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        return $sign . intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public function __construct(private PDO $db)
    {
    }

    public function ledgerAvailable(): bool
    {
        return $this->schemaAvailable('fp_commission_ledger', 'TABLE');
    }

    public function partialRefundsAvailable(): bool
    {
        return $this->schemaAvailable('product_amount', 'COLUMN', 'fp_refunds')
            && !$this->indexExists('fp_refunds', 'uq_refunds_order');
    }

    /** Normalize settled orders and record one idempotent accrual per order. */
    public function normalizeCheckout(array $orders, array $transaction): void
    {
        $eligible = array_values(array_filter(
            $orders,
            static fn(array $order): bool => ($order['status'] ?? '') !== 'cancelled'
        ));
        $allocation = self::allocate($eligible);
        $ledgerAvailable = $this->ledgerAvailable();
        $update = $this->db->prepare('UPDATE fp_orders SET commission_amount=? WHERE id=?');
        $insert = $ledgerAvailable ? $this->db->prepare(
            "INSERT INTO fp_commission_ledger
             (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
              gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
              payment_provider,payment_provider_reference,provider_status,notes)
             VALUES(?,?,?,?,?,?,?,5.00,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)"
        ) : null;

        foreach ($eligible as $order) {
            $orderId = (int)$order['id'];
            $amounts = $allocation[$orderId];
            $commission = self::minorToMoney($amounts['commission_minor']);
            $gross = self::minorToMoney($amounts['gross_minor']);
            $net = self::minorToMoney($amounts['net_minor']);
            $update->execute([$commission, $orderId]);
            if ($insert !== null) {
                $insert->execute([
                    'paystack:' . (int)$transaction['id'] . ':order:' . $orderId . ':accrued',
                    'accrued',
                    $orderId,
                    (string)$order['checkout_group'],
                    (int)$order['wholesaler_id'],
                    $order['shop_id'] !== null ? (int)$order['shop_id'] : null,
                    $gross,
                    $commission,
                    $net,
                    'paystack',
                    (string)$transaction['reference'],
                    'success',
                    'Fixed 5% product-subtotal accrual',
                ]);
            }
        }
    }

    /**
     * Reverse commission for a refund or provider reversal.
     * A null product amount reverses the entire remaining product amount.
     *
     * @return array{gross:float,commission:float,net:float,remaining_commission:float}
     */
    public function reverse(
        array $order,
        string $eventKey,
        string $reference,
        string $providerStatus,
        ?int $actorId = null,
        ?string $productAmount = null,
        string $notes = ''
    ): array {
        $ledgerAvailable = $this->ledgerAvailable();
        if ($ledgerAvailable) {
            $existing = $this->db->prepare(
                'SELECT gross_amount,commission_amount,wholesaler_net_amount
                 FROM fp_commission_ledger WHERE event_key=? LIMIT 1 FOR UPDATE'
            );
            $existing->execute([$eventKey]);
            $previous = $existing->fetch();
            if ($previous) {
                return [
                    'gross' => abs((float)$previous['gross_amount']),
                    'commission' => abs((float)$previous['commission_amount']),
                    'net' => abs((float)$previous['wholesaler_net_amount']),
                    'remaining_commission' => (float)$order['commission_amount'],
                ];
            }
        }

        $subtotal = self::moneyToMinor((string)$order['subtotal']);
        if ($subtotal <= 0) {
            throw new RuntimeException('Commission cannot be reversed for a zero-subtotal order.');
        }
        $refundedBefore = $this->refundedProductMinor($order);
        $remainingBefore = max(0, $subtotal - $refundedBefore);
        $reverseMinor = $productAmount === null
            ? $remainingBefore
            : min($remainingBefore, self::moneyToMinor($productAmount));
        if ($reverseMinor === 0) {
            return [
                'gross' => 0.0,
                'commission' => 0.0,
                'net' => 0.0,
                'remaining_commission' => (float)$order['commission_amount'],
            ];
        }

        $originalCommission = $this->originalCommissionMinor($order);
        $currentCommission = self::moneyToMinor((string)$order['commission_amount']);
        $remainingAfter = $remainingBefore - $reverseMinor;
        $newCommission = (int)round($originalCommission * $remainingAfter / $subtotal);
        $commissionReversal = max(0, $currentCommission - $newCommission);
        $netReversal = max(0, $reverseMinor - $commissionReversal);

        $this->db->prepare('UPDATE fp_orders SET commission_amount=? WHERE id=?')
            ->execute([self::minorToMoney($newCommission), (int)$order['id']]);

        if ($ledgerAvailable) {
            $this->db->prepare(
                "INSERT INTO fp_commission_ledger
                 (event_key,event_type,order_id,checkout_group,wholesaler_id,retailer_id,
                  gross_amount,commission_rate,commission_amount,wholesaler_net_amount,
                  payment_provider,payment_provider_reference,provider_status,created_by,notes)
                 VALUES(?,'reversed',?,?,?,?,?,5.00,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)"
            )->execute([
                $eventKey,
                (int)$order['id'],
                (string)$order['checkout_group'],
                (int)$order['wholesaler_id'],
                $order['shop_id'] !== null ? (int)$order['shop_id'] : null,
                self::minorToMoney(-$reverseMinor),
                self::minorToMoney(-$commissionReversal),
                self::minorToMoney(-$netReversal),
                'paystack',
                $reference,
                $providerStatus,
                $actorId,
                mb_substr($notes, 0, 255, 'UTF-8'),
            ]);
        }

        $this->applyPayoutImpact($order, $reverseMinor, $commissionReversal, $netReversal, $eventKey, $actorId, $notes);

        return [
            'gross' => $reverseMinor / 100.0,
            'commission' => $commissionReversal / 100.0,
            'net' => $netReversal / 100.0,
            'remaining_commission' => $newCommission / 100.0,
        ];
    }

    public function remainingProductAmount(array $order): string
    {
        $subtotal = self::moneyToMinor((string)$order['subtotal']);
        $remaining = max(0, $subtotal - $this->refundedProductMinor($order));
        return self::minorToMoney($remaining);
    }

    private function originalCommissionMinor(array $order): int
    {
        if ($this->ledgerAvailable()) {
            $stmt = $this->db->prepare(
                "SELECT COALESCE(SUM(commission_amount),0) FROM fp_commission_ledger
                 WHERE order_id=? AND event_type='accrued'"
            );
            $stmt->execute([(int)$order['id']]);
            $amount = self::moneyToMinor((string)$stmt->fetchColumn());
            if ($amount > 0) {
                return $amount;
            }
        }
        return (int)round(self::moneyToMinor((string)$order['subtotal']) * 0.05);
    }

    private function refundedProductMinor(array $order): int
    {
        $hasProductAmount = $this->schemaAvailable('product_amount', 'COLUMN', 'fp_refunds');
        $columns = $hasProductAmount ? 'id,amount,product_amount' : 'id,amount';
        $stmt = $this->db->prepare("SELECT $columns FROM fp_refunds WHERE order_id=? ORDER BY id");
        $stmt->execute([(int)$order['id']]);
        $subtotal = self::moneyToMinor((string)$order['subtotal']);
        $total = self::moneyToMinor((string)$order['total']);
        $refunded = 0;
        foreach ($stmt->fetchAll() as $refund) {
            if ($hasProductAmount && $refund['product_amount'] !== null) {
                $refunded += self::moneyToMinor((string)$refund['product_amount']);
            } elseif ($total > 0) {
                $refunded += (int)round($subtotal * self::moneyToMinor((string)$refund['amount']) / $total);
            }
        }
        return min($subtotal, $refunded);
    }

    private function applyPayoutImpact(
        array $order,
        int $grossMinor,
        int $commissionMinor,
        int $netMinor,
        string $eventKey,
        ?int $actorId,
        string $notes
    ): void {
        $stmt = $this->db->prepare(
            'SELECT p.id,p.status FROM fp_wholesaler_payouts p
             JOIN fp_payout_orders po ON po.payout_id=p.id
             WHERE po.order_id=? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([(int)$order['id']]);
        $payout = $stmt->fetch();
        if (!$payout) {
            return;
        }
        if ($payout['status'] === 'generated') {
            $this->db->prepare(
                'UPDATE fp_wholesaler_payouts
                 SET gross_amount=GREATEST(0,gross_amount-?),
                     commission_amount=GREATEST(0,commission_amount-?),
                     net_amount=GREATEST(0,net_amount-?)
                 WHERE id=? AND status=\'generated\''
            )->execute([
                self::minorToMoney($grossMinor),
                self::minorToMoney($commissionMinor),
                self::minorToMoney($netMinor),
                (int)$payout['id'],
            ]);
            return;
        }

        if (!$this->schemaAvailable('fp_payout_adjustments', 'TABLE')) {
            throw new RuntimeException('This order belongs to a paid payout. Install the consolidated database schema before reversing it.');
        }
        $this->db->prepare(
            'INSERT INTO fp_payout_adjustments
             (event_key,payout_id,order_id,gross_adjustment,commission_adjustment,net_adjustment,reason,created_by)
             VALUES(?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)'
        )->execute([
            $eventKey,
            (int)$payout['id'],
            (int)$order['id'],
            self::minorToMoney(-$grossMinor),
            self::minorToMoney(-$commissionMinor),
            self::minorToMoney(-$netMinor),
            mb_substr($notes, 0, 255, 'UTF-8'),
            $actorId,
        ]);
    }

    private function schemaAvailable(string $name, string $kind, string $table = ''): bool
    {
        $cache = self::$schemaCache ??= new WeakMap();
        $databaseCache = $cache[$this->db] ??= [];
        $key = $kind . ':' . $table . ':' . $name;
        if (array_key_exists($key, $databaseCache)) {
            return $databaseCache[$key];
        }
        if ($kind === 'TABLE') {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'
            );
            $stmt->execute([$name]);
        } else {
            $stmt = $this->db->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'
            );
            $stmt->execute([$table, $name]);
        }
        $databaseCache[$key] = (int)$stmt->fetchColumn() === 1;
        $cache[$this->db] = $databaseCache;
        return $databaseCache[$key];
    }

    private function indexExists(string $table, string $index): bool
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?'
        );
        $stmt->execute([$table, $index]);
        return (int)$stmt->fetchColumn() > 0;
    }
}
