<?php

declare(strict_types=1);

/*
 * AI Contribution: 40%
 * Independent Contribution: 60%
 *
 * AI-assisted sections:
 * - Help with the order status-transition table and the row-locking queries.
 *
 * Independently developed:
 * - The order workflow and the canonical statuses used across the application.
 * - The rule that each orders row is a wholesaler fulfilment and grouped status is derived from them.
 * - Server-side totals calculated from database prices, never from the browser.
 * - Repeated manual testing of order transitions and grouped orders.
 */

final class OrderService
{
    private const TRANSITIONS = [
        'pending_payment' => ['confirmed', 'cancelled'],
        'placed' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['ready_for_fulfilment', 'cancelled'],
        'ready_for_fulfilment' => ['completed', 'issue_reported', 'cancelled'],
        'issue_reported' => ['ready_for_fulfilment', 'completed', 'cancelled'],
        'packed' => ['ready_for_fulfilment', 'cancelled'],
        'picked_up' => ['ready_for_fulfilment', 'cancelled'],
        'out_for_delivery' => ['ready_for_fulfilment', 'cancelled'],
        'delivery_failed' => ['ready_for_fulfilment', 'cancelled'],
        'delivered' => [],
        'completed' => [],
        'cancelled' => [],
    ];

    public static function transition(
        int $orderId,
        array $actor,
        string $newStatus,
        string $reason = '',
        array $evidence = []
    ): void {
        $db = db();
        $db->beginTransaction();
        try {
            self::transitionInTransaction($db, $orderId, $actor, $newStatus, $reason, $evidence);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Apply a transition inside an existing transaction after locking and
     * revalidating the actor, order, payment state, and ownership.
     */
    public static function transitionInTransaction(
        PDO $db,
        int $orderId,
        array $actor,
        string $newStatus,
        string $reason = '',
        array $evidence = []
    ): void {
        $reason = trim($reason);
        if (mb_strlen($reason, 'UTF-8') > 255) {
            throw new RuntimeException('The reason must be at most 255 characters.');
        }
        $stmt = $db->prepare('SELECT * FROM fp_orders WHERE id = ? FOR UPDATE');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('Order not found.');
        }

        $actorId = (int)($actor['id'] ?? 0);
        $freshActor = $actorId > 0 ? self::lockActor($db, $actorId) : [
            'id' => 0,
            'role' => (string)($actor['role'] ?? ''),
            'status' => (string)($actor['status'] ?? ''),
        ];
        $role = (string)$freshActor['role'];
        $actorId = (int)$freshActor['id'];
        $allowedTransitions = self::TRANSITIONS[(string)$order['status']] ?? [];
        self::authorizeTransition($db, $order, $role, $actorId, $newStatus, $allowedTransitions, $reason, $evidence);
        self::validatePayment($db, $order, $newStatus);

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
        $params[] = $orderId;
        $db->prepare($sql)->execute($params);

        $history = $db->prepare(
            'INSERT INTO fp_order_status_history(order_id,changed_by,old_status,new_status,reason) VALUES(?,?,?,?,?)'
        );
        $history->execute([$orderId, $actorId > 0 ? $actorId : null, $order['status'], $newStatus, $reason]);
        $historyId = (int)$db->lastInsertId();
        $eventKey = 'order:' . $orderId . ':status:' . $newStatus . ':history:' . $historyId;

        if ($newStatus === 'cancelled') {
            self::restoreCancelledOrder($db, $order, $orderId, $actorId);
        }

        audit('order_status_changed', 'order', $orderId, $newStatus . ($reason !== '' ? ': ' . $reason : ''));
        self::notifyTransition($db, $order, $newStatus, $reason, $eventKey);
    }

    public static function recordRefund(
        int $orderId,
        string $method,
        string $reference,
        string $reason,
        array $actor,
        ?string $rawAmount = null
    ): void {
        $role = $actor['role'] ?? '';
        $actorId = (int) ($actor['id'] ?? 0);
        if ($role !== 'admin' || $actorId <= 0) {
            throw new RuntimeException('You are not allowed to record refunds.');
        }

        $method = trim($method);
        $reference = trim($reference);
        $reason = trim($reason);
        if ($method !== 'paystack') {
            throw new RuntimeException('Paystack is the only available refund method.');
        }
        if ($reference === '' || mb_strlen($reference, 'UTF-8') > 120) {
            throw new RuntimeException('Enter a refund reference of at most 120 characters.');
        }
        if ($reason === '' || mb_strlen($reason, 'UTF-8') > 255) {
            throw new RuntimeException('Enter a refund reason of at most 255 characters.');
        }

        $db = db();
        $db->beginTransaction();
        try {
            $freshActor = self::lockActor($db, $actorId);
            if ($freshActor['role'] !== 'admin' || $freshActor['status'] !== 'verified') {
                throw new RuntimeException('You are not allowed to record refunds.');
            }
            $stmt = $db->prepare('SELECT * FROM fp_orders WHERE id = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            $order = $stmt->fetch();
            if (!$order) {
                throw new RuntimeException('Order not found.');
            }
            if (!in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
                throw new RuntimeException('Only a paid or partially refunded order can be refunded.');
            }
            if ($order['payment_method'] !== 'paystack') {
                throw new RuntimeException('Only an order paid through Paystack can be refunded.');
            }
            $payment = $db->prepare(
                "SELECT id, reference, amount_minor FROM fp_paystack_transactions
                 WHERE checkout_group=? AND status='success' ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            $payment->execute([(string)$order['checkout_group']]);
            if (!$payment->fetch()) {
                throw new RuntimeException('A successful Paystack transaction is required before recording a refund.');
            }
            if (in_array($order['status'], ['completed', 'delivered'], true)
                && DeliveryReceiptService::schemaAvailable($db)) {
                $dispute = $db->prepare(
                    "SELECT id FROM fp_delivery_disputes
                     WHERE order_id=? AND status='resolved' AND resolution='refunded'
                     ORDER BY id DESC LIMIT 1 FOR UPDATE"
                );
                $dispute->execute([$orderId]);
                if (!$dispute->fetchColumn()) {
                    throw new RuntimeException('Completed orders require a resolved refund issue before a refund can be recorded.');
                }
            }

            $duplicateReference = $db->prepare('SELECT id FROM fp_refunds WHERE reference=? FOR UPDATE');
            $duplicateReference->execute([$reference]);
            if ($duplicateReference->fetchColumn()) {
                throw new RuntimeException('This refund reference has already been recorded.');
            }
            $refunds = $db->prepare('SELECT amount FROM fp_refunds WHERE order_id=? FOR UPDATE');
            $refunds->execute([$orderId]);
            $refundedMinor = 0;
            foreach ($refunds->fetchAll() as $refund) {
                $refundedMinor += CommissionService::moneyToMinor((string)$refund['amount']);
            }
            $totalMinor = CommissionService::moneyToMinor((string)$order['total']);
            $remainingMinor = max(0, $totalMinor - $refundedMinor);
            if ($remainingMinor < 1) {
                throw new RuntimeException('This order has already been fully refunded.');
            }
            $amountMinor = $rawAmount === null
                ? $remainingMinor
                : CommissionService::moneyToMinor(trim($rawAmount));
            if ($amountMinor < 1 || $amountMinor > $remainingMinor) {
                throw new RuntimeException('Refund amount must be greater than zero and no more than the remaining order total.');
            }
            $partialRefundsAvailable = commission_service()->partialRefundsAvailable();
            if ($amountMinor < $remainingMinor && !$partialRefundsAvailable) {
                throw new RuntimeException('Partial refunds require the consolidated database schema.');
            }

            $subtotalMinor = CommissionService::moneyToMinor((string)$order['subtotal']);
            $productMinor = $totalMinor > 0
                ? (int)round($amountMinor * $subtotalMinor / $totalMinor)
                : 0;
            $productAmount = CommissionService::minorToMoney($productMinor);
            $amount = CommissionService::minorToMoney($amountMinor);
            commission_service()->reverse(
                $order,
                'paystack:refund:' . $reference,
                $reference,
                'refunded',
                $actorId,
                $productAmount,
                $reason
            );

            if ($partialRefundsAvailable) {
                $db->prepare(
                    'INSERT INTO fp_refunds(order_id,amount,product_amount,method,reference,reason,created_by) VALUES(?,?,?,?,?,?,?)'
                )->execute([$orderId, $amount, $productAmount, $method, $reference, $reason, $actorId]);
            } else {
                $db->prepare(
                    'INSERT INTO fp_refunds(order_id,amount,method,reference,reason,created_by) VALUES(?,?,?,?,?,?)'
                )->execute([$orderId, $amount, $method, $reference, $reason, $actorId]);
            }
            $paymentStatus = $amountMinor >= $remainingMinor ? 'refunded' : 'partially_refunded';
            $db->prepare('UPDATE fp_orders SET payment_status = ? WHERE id = ?')->execute([$paymentStatus, $orderId]);

            if ($paymentStatus === 'refunded' && $order['status'] === 'issue_reported') {
                $resolution = $db->prepare(
                    "SELECT resolution FROM fp_delivery_disputes
                     WHERE order_id=? AND status IN ('resolved','dismissed')
                       AND resolution IN ('refunded','cancelled')
                     ORDER BY id DESC LIMIT 1"
                );
                $resolution->execute([$orderId]);
                if ($resolution->fetchColumn() !== false) {
                    $order['payment_status'] = 'refunded';
                    self::transitionInTransaction($db, $orderId, $actor, 'cancelled', 'Full refund recorded: ' . $reference);
                }
            }

            audit('order_refund_recorded', 'order', $orderId, $reference . ': ' . $reason);
            if (!empty($order['shop_id'])) {
                notify_user(
                    (int) $order['shop_id'],
                    'Refund recorded',
                    'Your refund for order ' . $order['order_number'] . ' has been recorded.',
                    '?r=order&id=' . $orderId
                );
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function canCancel(array $order): bool
    {
        if (!in_array($order['status'], ['pending_payment', 'placed', 'confirmed', 'processing', 'packed', 'ready_for_fulfilment'], true)
            || in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
            return false;
        }
        if ($order['payment_method'] === 'paystack') {
            if (in_array($order['payment_status'], ['initializing', 'pending'], true)) {
                return false;
            }
            return !self::hasActivePaystackTransaction(db(), (string)$order['checkout_group']);
        }

        $db = db();
        $paymentRefs = $db->prepare(
            "SELECT COUNT(*) FROM fp_payment_submissions
             WHERE order_id = ?
               AND (status = 'awaiting_verification' OR (status = 'verified' AND ? <> 'refunded'))"
        );
        $paymentRefs->execute([(int)$order['id'], $order['payment_status']]);
        return (int)$paymentRefs->fetchColumn() === 0;
    }

    /** @return list<array<string,mixed>> */
    public static function retailerOrders(int $shopId): array
    {
        $stmt = db()->prepare('SELECT * FROM fp_orders WHERE shop_id=? ORDER BY created_at DESC,id DESC');
        $stmt->execute([$shopId]);
        return self::groupOrders($stmt->fetchAll());
    }

    public static function retailerOrderGroup(int $shopId, string $checkoutGroup): ?array
    {
        $checkoutGroup = trim($checkoutGroup);
        if ($checkoutGroup === '') {
            return null;
        }
        if (preg_match('/^order:(\d+)$/D', $checkoutGroup, $matches) === 1) {
            $stmt = db()->prepare(
                'SELECT * FROM fp_orders WHERE shop_id=? AND id=? ORDER BY id'
            );
            $stmt->execute([$shopId, (int)$matches[1]]);
        } else {
            $stmt = db()->prepare(
                'SELECT * FROM fp_orders WHERE shop_id=? AND checkout_group=? ORDER BY id'
            );
            $stmt->execute([$shopId, $checkoutGroup]);
        }
        $orders = $stmt->fetchAll();
        if (!$orders) {
            return null;
        }
        $group = self::groupOrders($orders)[0];
        $ids = array_map(static fn(array $order): int => (int)$order['id'], $orders);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $items = db()->prepare(
            "SELECT oi.* FROM fp_order_items oi
             WHERE oi.order_id IN ($placeholders) ORDER BY oi.order_id,oi.id"
        );
        $items->execute($ids);
        $itemsByOrder = [];
        foreach ($items->fetchAll() as $item) {
            $itemsByOrder[(int)$item['order_id']][] = $item;
        }
        foreach ($group['fulfilments'] as &$fulfilment) {
            $fulfilment['items'] = $itemsByOrder[(int)$fulfilment['id']] ?? [];
        }
        unset($fulfilment);
        return $group;
    }

    public static function mainOrderStatus(array $fulfilments): string
    {
        if (!$fulfilments) {
            return 'cancelled';
        }
        $statuses = array_map(static fn(array $order): string => (string)$order['status'], $fulfilments);
        if (in_array('issue_reported', $statuses, true)) {
            return 'issue_reported';
        }
        $remainingStatuses = array_values(array_filter(
            $statuses,
            static fn(string $status): bool => $status !== 'cancelled'
        ));
        if (!$remainingStatuses) {
            return 'cancelled';
        }
        $allResolved = true;
        foreach ($fulfilments as $order) {
            $status = (string)$order['status'];
            if ($status === 'completed' || $status === 'delivered') {
                continue;
            }
            if ($status === 'cancelled'
                && in_array((string)$order['payment_status'], ['unpaid', 'rejected', 'failed', 'abandoned', 'cancelled', 'refunded'], true)) {
                continue;
            }
            $allResolved = false;
            break;
        }
        if ($allResolved) {
            return 'completed';
        }
        if (in_array('pending_payment', $statuses, true) || in_array('placed', $statuses, true)) {
            return 'pending_payment';
        }
        if (array_intersect(
            $statuses,
            ['confirmed', 'processing', 'packed', 'picked_up', 'out_for_delivery', 'delivery_failed']
        )) {
            return 'processing';
        }
        $remaining = array_filter($statuses, static fn(string $status): bool => !in_array($status, ['completed', 'cancelled'], true));
        if ($remaining && !array_diff($remaining, ['ready_for_fulfilment', 'delivered'])) {
            return 'ready_for_fulfilment';
        }
        return 'processing';
    }

    /** @return list<array<string,mixed>> */
    private static function groupOrders(array $orders): array
    {
        $groups = [];
        foreach ($orders as $order) {
            $checkoutGroup = trim((string)($order['checkout_group'] ?? ''));
            $key = $checkoutGroup !== '' ? 'group:' . $checkoutGroup : 'order:' . (int)$order['id'];
            $groups[$key][] = $order;
        }
        $result = [];
        foreach ($groups as $key => $fulfilments) {
            $checkoutGroup = trim((string)($fulfilments[0]['checkout_group'] ?? ''));
            $total = 0.0;
            $paymentStatuses = [];
            foreach ($fulfilments as $fulfilment) {
                $total += (float)$fulfilment['total'];
                $paymentStatuses[] = (string)$fulfilment['payment_status'];
            }
            $paymentStatus = in_array('paid', $paymentStatuses, true) ? 'paid'
                : (in_array('partially_refunded', $paymentStatuses, true) ? 'partially_refunded'
                    : (in_array('refunded', $paymentStatuses, true) && count(array_unique($paymentStatuses)) === 1 ? 'refunded' : 'pending'));
            $result[] = [
                'checkout_group' => $checkoutGroup !== '' ? $checkoutGroup : $key,
                'order_number' => (string)$fulfilments[0]['order_number'],
                'created_at' => $fulfilments[0]['created_at'],
                'status' => self::mainOrderStatus($fulfilments),
                'payment_status' => $paymentStatus,
                'total' => number_format($total, 2, '.', ''),
                'fulfilment_count' => count($fulfilments),
                'fulfilments' => $fulfilments,
            ];
        }
        return $result;
    }

    private static function lockActor(PDO $db, int $actorId): array
    {
        $stmt = $db->prepare('SELECT id,role,status FROM fp_users WHERE id=? FOR UPDATE');
        $stmt->execute([$actorId]);
        $actor = $stmt->fetch();
        if (!$actor || !in_array($actor['role'], ['shop', 'wholesaler', 'admin'], true)
            || $actor['status'] !== 'verified') {
            throw new RuntimeException('You are not allowed to update this order.');
        }
        return $actor;
    }

    private static function authorizeTransition(
        PDO $db,
        array $order,
        string $role,
        int $actorId,
        string $newStatus,
        array $allowedTransitions,
        string $reason,
        array $evidence
    ): void {
        $current = (string)$order['status'];
        if ($actorId < 0 || !in_array($newStatus, $allowedTransitions, true)) {
            throw new RuntimeException('That order status transition is not allowed.');
        }
        if ($role === 'system') {
            if ($actorId !== 0 || !in_array($current, ['pending_payment', 'placed'], true) || $newStatus !== 'confirmed') {
                throw new RuntimeException('That system order status transition is not allowed.');
            }
            return;
        }
        if ($actorId <= 0) {
            throw new RuntimeException('You are not allowed to update this order.');
        }
        if ($role === 'shop') {
            if ((int)($order['shop_id'] ?? 0) !== $actorId) {
                throw new RuntimeException('Order not found or access denied.');
            }
            $allowed = match ($current) {
                'pending_payment', 'placed' => ['cancelled'],
                'ready_for_fulfilment' => match ($newStatus) {
                    'completed' => ($evidence['source'] ?? '') === 'receipt_confirmation' ? ['completed'] : [],
                    'issue_reported' => ($evidence['source'] ?? '') === 'order_issue' ? ['issue_reported'] : [],
                    default => [],
                },
                default => [],
            };
            if (!in_array($newStatus, $allowed, true)) {
                throw new RuntimeException('You cannot make that order status change.');
            }
            return;
        }
        if ($role === 'wholesaler') {
            if ((int)($order['wholesaler_id'] ?? 0) !== $actorId) {
                throw new RuntimeException('Order not found or access denied.');
            }
            $allowed = match ($current) {
                'placed' => ['confirmed', 'cancelled'],
                'confirmed' => ['processing', 'cancelled'],
                'processing' => ['ready_for_fulfilment', 'cancelled'],
                'packed' => ['ready_for_fulfilment', 'cancelled'],
                default => [],
            };
            if (!in_array($newStatus, $allowed, true)) {
                throw new RuntimeException('You cannot make that order status change.');
            }
            return;
        }
        if ($role === 'admin') {
            if ($reason === '') {
                throw new RuntimeException('An administrator must provide a reason for changing an order.');
            }
            $allowed = match ($current) {
                'pending_payment', 'placed', 'ready_for_fulfilment' => ['cancelled'],
                'confirmed' => ['processing', 'cancelled'],
                'processing' => ['ready_for_fulfilment', 'cancelled'],
                'packed', 'picked_up', 'out_for_delivery', 'delivery_failed' => ['ready_for_fulfilment', 'cancelled'],
                'issue_reported' => ['ready_for_fulfilment', 'completed', 'cancelled'],
                default => [],
            };
            if (!in_array($newStatus, $allowed, true)) {
                throw new RuntimeException('That order status transition is not allowed.');
            }
            if ($current === 'issue_reported') {
                $allowedResolutions = $newStatus === 'completed'
                    ? ['receipt_confirmed', 'replacement_received']
                    : ($newStatus === 'cancelled' ? ['refunded', 'cancelled'] : ['dismissed']);
                $dispute = $db->prepare(
                    "SELECT resolution FROM fp_delivery_disputes
                     WHERE order_id=? AND status IN ('resolved','dismissed')
                     ORDER BY id DESC LIMIT 1"
                );
                $dispute->execute([(int)$order['id']]);
                if (!in_array((string)$dispute->fetchColumn(), $allowedResolutions, true)) {
                    throw new RuntimeException('Resolve the order issue with an authorised resolution first.');
                }
            }
            return;
        }
        throw new RuntimeException('You are not allowed to update this order.');
    }

    private static function validatePayment(PDO $db, array $order, string $newStatus): void
    {
        $payment = (string)$order['payment_status'];
        if (in_array($newStatus, ['confirmed', 'processing', 'ready_for_fulfilment', 'completed', 'issue_reported'], true)
            && !in_array($payment, ['paid', 'partially_refunded'], true)) {
            throw new RuntimeException('A verified payment is required before this order can progress.');
        }
        if ($newStatus === 'cancelled') {
            if (in_array($payment, ['paid', 'partially_refunded'], true)) {
                throw new RuntimeException('This order is already paid. Complete the authorised refund before cancellation.');
            }
            if ($order['payment_method'] === 'paystack'
                && (in_array($payment, ['initializing', 'pending'], true)
                    || self::hasActivePaystackTransaction($db, (string)$order['checkout_group']))) {
                throw new RuntimeException('A Paystack payment is in progress. Wait for verification before cancelling this order.');
            }
        }
        if ($payment === 'refunded' && $newStatus !== 'cancelled') {
            throw new RuntimeException('Refunded orders cannot be fulfilled.');
        }
    }

    private static function notifyTransition(PDO $db, array $order, string $newStatus, string $reason, string $eventKey): void
    {
        $label = match ($newStatus) {
            'pending_payment' => 'Pending Payment',
            'confirmed' => 'Confirmed',
            'processing' => 'Processing',
            'ready_for_fulfilment' => 'Ready for Fulfilment',
            'completed' => 'Completed',
            'issue_reported' => 'Issue Reported',
            'cancelled' => 'Cancelled',
            default => ucwords(str_replace('_', ' ', $newStatus)),
        };
        $message = 'Order ' . $order['order_number'] . ' is now ' . $label . '.'
            . ($reason !== '' ? ' Reason: ' . $reason : '');
        if (!empty($order['shop_id'])) {
            notify_once(
                (int)$order['shop_id'],
                $newStatus === 'issue_reported' ? 'Order issue reported' : 'Order status updated',
                $message,
                '?r=orders',
                $eventKey . ':shop'
            );
        }
        if (!empty($order['wholesaler_id'])) {
            notify_once(
                (int)$order['wholesaler_id'],
                $newStatus === 'issue_reported' ? 'Order issue requires attention' : 'Order status updated',
                $message,
                '?r=manage-orders',
                $eventKey . ':wholesaler'
            );
        }
        if ($newStatus === 'issue_reported') {
            $admins = $db->query("SELECT id FROM fp_users WHERE role='admin' AND status='verified'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($admins as $adminId) {
                notify_once(
                    (int)$adminId,
                    'Order issue reported',
                    $message,
                    '?r=admin-disputes',
                    $eventKey . ':admin:' . (int)$adminId
                );
            }
        }
    }

    private static function hasActivePaystackTransaction(PDO $db, string $checkoutGroup): bool
    {
        if ($checkoutGroup === '') {
            return false;
        }
        $statement = $db->prepare(
            "SELECT COUNT(*) FROM fp_paystack_transactions
             WHERE checkout_group=? AND status IN ('initializing','pending')"
        );
        $statement->execute([$checkoutGroup]);
        return (int)$statement->fetchColumn() > 0;
    }

    private static function restoreCancelledOrder(PDO $db, array $order, int $orderId, int $actorId): void
    {
        $paymentRefs = $db->prepare(
            "SELECT COUNT(*) FROM fp_payment_submissions
             WHERE order_id = ?
               AND (status = 'awaiting_verification' OR (status = 'verified' AND ? <> 'refunded'))"
        );
        $paymentRefs->execute([$orderId, $order['payment_status']]);
        if ((int)$paymentRefs->fetchColumn() > 0) {
            throw new RuntimeException('This order has a legacy payment reference. Resolve it before cancellation.');
        }
        if (in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
            throw new RuntimeException('This order has already been paid. Process a full refund before cancellation.');
        }

        $items = $db->prepare('SELECT product_id,quantity FROM fp_order_items WHERE order_id = ? FOR UPDATE');
        $items->execute([$orderId]);
        foreach ($items as $item) {
            if (!$item['product_id']) {
                continue;
            }
            $productId = (int)$item['product_id'];
            $quantity = (int)$item['quantity'];
            $db->prepare('UPDATE fp_products SET stock_qty = stock_qty + ? WHERE id = ?')->execute([$quantity, $productId]);
            $db->prepare(
                "INSERT INTO fp_inventory_movements(
                    product_id, wholesaler_id, movement_type, quantity_change,
                    stock_after, note, created_by
                 )
                 SELECT p.id, p.wholesaler_id, 'cancellation', ?, p.stock_qty, ?, ?
                 FROM fp_products p WHERE p.id = ?"
            )->execute([
                $quantity,
                'Stock restored for cancelled order ' . $order['order_number'],
                $actorId > 0 ? $actorId : null,
                $productId,
            ]);
        }
    }
}
