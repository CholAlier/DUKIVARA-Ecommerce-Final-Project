<?php

declare(strict_types=1);

/*
 * AI Contribution: 48%
 * Independent Contribution: 52%
 *
 * AI-assisted sections:
 * - Help with the dispute category and resolution handling and the schema-detection guard.
 *
 * Independently developed:
 * - The dispute categories and resolutions the business uses.
 * - The decision to keep historical delivery evidence readable rather than deleting it.
 * - The rule that refunds and payouts keep locked, immutable financial evidence.
 */

final class DeliveryReceiptService
{
    private const DISPUTE_CATEGORIES = [
        'not_received', 'missing_items', 'damaged', 'incorrect', 'incomplete',
    ];

    private const DISPUTE_RESOLUTIONS = [
        'receipt_confirmed', 'replacement_received', 'refunded', 'cancelled', 'dismissed',
    ];

    private ?bool $available = null;
    private static ?WeakMap $schemaCache = null;

    public function __construct(
        private PDO $db,
        private RateLimiter $limiter
    ) {
    }

    public static function schemaAvailable(PDO $db): bool
    {
        $cache = self::$schemaCache ??= new WeakMap();
        if (isset($cache[$db])) {
            return $cache[$db];
        }
        try {
            $stmt = $db->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
                       ('fp_order_receipt_confirmations','fp_delivery_disputes','fp_delivery_dispute_items',
                        'fp_delivery_dispute_history','fp_order_item_receipts')) AS table_count,
                    (SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA=DATABASE() AND
                       (TABLE_NAME='fp_notifications' AND COLUMN_NAME='event_key')) AS column_count"
            );
            $stmt->execute();
            $row = $stmt->fetch();
            return $cache[$db] = (int)($row['table_count'] ?? 0) === 5 && (int)($row['column_count'] ?? 0) === 1;
        } catch (Throwable $e) {
            return $cache[$db] = false;
        }
    }

    public function isAvailable(): bool
    {
        return $this->available ??= self::schemaAvailable($this->db);
    }

    public function confirmReceipt(array $actor, int $orderId, string $ip = ''): int
    {
        $this->assertAvailable();
        $retailerId = $this->retailerId($actor);
        if ($orderId < 1) {
            throw new RuntimeException('Choose a valid order.');
        }
        $this->limit('order_receipt_confirm', $retailerId, $ip, 10, 15);

        return $this->transaction(function () use ($retailerId, $orderId, $ip, $actor): int {
            $this->lockRetailer($retailerId);
            $order = $this->lockedOwnedOrder($retailerId, $orderId);

            $existing = $this->db->prepare(
                'SELECT id FROM fp_order_receipt_confirmations WHERE order_id=? FOR UPDATE'
            );
            $existing->execute([$orderId]);
            $confirmationId = (int)$existing->fetchColumn();
            if ($confirmationId > 0) {
                if ($order['status'] === 'ready_for_fulfilment') {
                    $this->assertActionableOrder($order);
                    OrderService::transitionInTransaction($this->db, $orderId, $actor, 'completed', 'Receipt confirmed', ['source' => 'receipt_confirmation']);
                }
                return $confirmationId;
            }

            $this->assertActionableOrder($order);
            if ($order['status'] === 'ready_for_fulfilment') {
                OrderService::transitionInTransaction($this->db, $orderId, $actor, 'completed', 'Receipt confirmed', ['source' => 'receipt_confirmation']);
            }

            $fresh = $this->db->prepare('SELECT * FROM fp_orders WHERE id=?');
            $fresh->execute([$orderId]);
            $order = $fresh->fetch();
            $history = $this->db->prepare(
                "SELECT id FROM fp_order_status_history
                 WHERE order_id=? AND new_status IN ('completed','delivered')
                 ORDER BY id DESC LIMIT 1"
            );
            $history->execute([$orderId]);
            $historyId = $history->fetchColumn();
            $confirmedAt = date('Y-m-d H:i:s');
            $deliveredAt = $order['delivered_at'] ?: $confirmedAt;

            $this->db->prepare(
                'INSERT INTO fp_order_receipt_confirmations
                 (order_id,retailer_id,rider_id,order_number,delivery_history_id,delivered_at,confirmed_at,confirmed_ip)
                 VALUES(?,?,NULL,?,?,?,NOW(),?)'
            )->execute([
                $orderId,
                $retailerId,
                (string)$order['order_number'],
                $historyId !== false ? (int)$historyId : null,
                (string)$deliveredAt,
                $ip !== '' ? mb_substr($ip, 0, 45) : null,
            ]);
            $confirmationId = (int)$this->db->lastInsertId();

            $items = $this->db->prepare(
                'SELECT id,product_id FROM fp_order_items WHERE order_id=? ORDER BY id FOR UPDATE'
            );
            $items->execute([$orderId]);
            $insert = $this->db->prepare(
                "INSERT INTO fp_order_item_receipts
                 (order_item_id,order_id,product_id,retailer_id,receipt_confirmation_id,confirmed_by,confirmation_source,confirmed_at)
                 VALUES(?,?,?,?,?,?,'retailer_confirmation',NOW())
                 ON DUPLICATE KEY UPDATE order_id=VALUES(order_id),product_id=VALUES(product_id),
                   retailer_id=VALUES(retailer_id),receipt_confirmation_id=VALUES(receipt_confirmation_id),
                   confirmed_by=VALUES(confirmed_by),confirmation_source=VALUES(confirmation_source),
                   confirmed_at=VALUES(confirmed_at),updated_at=NOW()"
            );
            foreach ($items->fetchAll() as $item) {
                $insert->execute([
                    (int)$item['id'],
                    $orderId,
                    $item['product_id'] !== null ? (int)$item['product_id'] : null,
                    $retailerId,
                    $confirmationId,
                    $retailerId,
                ]);
            }

            if (!empty($order['wholesaler_id'])) {
                $this->notifyOnce(
                    (int)$order['wholesaler_id'],
                    'Receipt confirmed',
                    'The retailer confirmed receipt of order ' . $order['order_number'] . '.',
                    '?r=manage-orders',
                    'order:' . $orderId . ':receipt-confirmed:wholesaler'
                );
            }
            $this->notifyOnce(
                $retailerId,
                'Receipt confirmed',
                'Receipt for order ' . $order['order_number'] . ' is confirmed.',
                null,
                'order:' . $orderId . ':receipt-confirmed'
            );
            $this->audit($retailerId, 'order_receipt_confirmed', 'order', $orderId, 'confirmation:' . $confirmationId, $ip);
            return $confirmationId;
        });
    }

    public function createDispute(
        array $actor,
        int $orderId,
        mixed $rawItemIds,
        mixed $rawCategory,
        mixed $rawDetails,
        string $ip = ''
    ): int {
        $this->assertAvailable();
        $retailerId = $this->retailerId($actor);
        if ($orderId < 1) {
            throw new RuntimeException('Choose a valid order.');
        }
        $category = $this->category($rawCategory);
        $details = $this->details($rawDetails);
        $itemIds = $this->itemIds($rawItemIds);
        $this->limit('delivery_dispute_create', $retailerId, $ip, 5, 15);

        return $this->transaction(function () use ($retailerId, $orderId, $category, $details, $itemIds, $ip, $actor): int {
            $this->lockRetailer($retailerId);
            $order = $this->lockedOwnedOrder($retailerId, $orderId);
            $this->assertActionableOrder($order);
            $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
            $items = $this->db->prepare(
                "SELECT id,product_id FROM fp_order_items WHERE order_id=? AND id IN ($placeholders) ORDER BY id FOR UPDATE"
            );
            $items->execute([$orderId, ...$itemIds]);
            $rows = $items->fetchAll();
            if (count($rows) !== count($itemIds)) {
                throw new RuntimeException('One or more selected items do not belong to this order.');
            }

            $open = $this->db->prepare(
                "SELECT ddi.order_item_id FROM fp_delivery_dispute_items ddi
                 JOIN fp_delivery_disputes dd ON dd.id=ddi.dispute_id
                 WHERE dd.order_id=? AND dd.status IN ('open','under_review')
                   AND ddi.order_item_id IN ($placeholders)"
            );
            $open->execute([$orderId, ...$itemIds]);
            if ($open->fetchColumn() !== false) {
                throw new RuntimeException('An unresolved order issue already exists for one of these items.');
            }

            $this->db->prepare(
                'INSERT INTO fp_delivery_disputes(order_id,retailer_id,category,details,status)
                 VALUES(?,?,?,?,\'open\')'
            )->execute([$orderId, $retailerId, $category, $details]);
            $disputeId = (int)$this->db->lastInsertId();
            $link = $this->db->prepare(
                'INSERT INTO fp_delivery_dispute_items(dispute_id,order_item_id) VALUES(?,?)'
            );
            foreach ($rows as $row) {
                $link->execute([$disputeId, (int)$row['id']]);
            }
            $this->history($disputeId, $retailerId, 'submitted', null, 'open', $details, $ip);
            if ($order['status'] === 'ready_for_fulfilment') {
                OrderService::transitionInTransaction(
                    $this->db,
                    $orderId,
                    $actor,
                    'issue_reported',
                    'Order issue reported: ' . $category,
                    ['source' => 'order_issue']
                );
            }

            $this->notifyOnce(
                $retailerId,
                'Order issue submitted',
                'Your issue for order ' . $order['order_number'] . ' was sent to the administrators.',
                '?r=order&id=' . $orderId . '#disputes',
                'dispute:' . $disputeId . ':submitted'
            );
            $admins = $this->db->query(
                "SELECT id FROM fp_users WHERE role='admin' AND status='verified' ORDER BY id"
            );
            foreach ($admins as $admin) {
                $this->notifyOnce(
                    (int)$admin['id'],
                    'Order issue requires review',
                    'Order ' . $order['order_number'] . ' has a new order issue.',
                    '?r=admin-disputes&id=' . $disputeId,
                    'dispute:' . $disputeId . ':opened:admin:' . (int)$admin['id']
                );
            }
            if (!empty($order['wholesaler_id'])) {
                $this->notifyOnce(
                    (int)$order['wholesaler_id'],
                    'Order issue reported',
                    'Order ' . $order['order_number'] . ' has a new order issue.',
                    '?r=manage-orders',
                    'dispute:' . $disputeId . ':opened:wholesaler'
                );
            }
            $this->audit($retailerId, 'delivery_dispute_submitted', 'delivery_dispute', $disputeId, 'order:' . $orderId, $ip);
            return $disputeId;
        });
    }

    public function markUnderReview(array $actor, int $disputeId, mixed $rawNotes, string $ip = ''): void
    {
        $this->assertAvailable();
        $adminId = $this->adminId($actor);
        $notes = $this->notes($rawNotes);
        if ($disputeId < 1) {
            throw new RuntimeException('Choose a valid dispute.');
        }
        $this->limit('delivery_dispute_moderation', $adminId, $ip, 30, 15);

        $this->transaction(function () use ($adminId, $disputeId, $notes, $ip): void {
            $this->lockAdmin($adminId);
            $dispute = $this->lockedDispute($disputeId);
            if ($dispute['status'] !== 'open') {
                throw new RuntimeException('Only an open dispute can be marked under review.');
            }
            $this->db->prepare(
                "UPDATE fp_delivery_disputes SET status='under_review' WHERE id=? AND status='open'"
            )->execute([$disputeId]);
            $this->history($disputeId, $adminId, 'marked_under_review', 'open', 'under_review', $notes, $ip);
            $this->notifyOnce(
                (int)$dispute['retailer_id'],
                'Order issue under review',
                'An administrator is reviewing your order issue.',
                '?r=order&id=' . (int)$dispute['order_id'] . '#disputes',
                'dispute:' . $disputeId . ':under-review'
            );
            $this->audit($adminId, 'delivery_dispute_under_review', 'delivery_dispute', $disputeId, $notes, $ip);
        });
    }

    public function resolveDispute(
        array $actor,
        int $disputeId,
        mixed $rawResolution,
        mixed $rawNotes,
        string $ip = ''
    ): void {
        $this->assertAvailable();
        $adminId = $this->adminId($actor);
        $resolution = is_string($rawResolution) ? $rawResolution : '';
        if (!in_array($resolution, self::DISPUTE_RESOLUTIONS, true)) {
            throw new RuntimeException('Choose a valid dispute resolution.');
        }
        $notes = $this->notes($rawNotes);
        if ($disputeId < 1) {
            throw new RuntimeException('Choose a valid dispute.');
        }
        $this->limit('delivery_dispute_moderation', $adminId, $ip, 30, 15);

        $this->transaction(function () use ($adminId, $disputeId, $resolution, $notes, $ip, $actor): void {
            $this->lockAdmin($adminId);
            $dispute = $this->lockedDispute($disputeId);
            if (!in_array($dispute['status'], ['open', 'under_review'], true)) {
                throw new RuntimeException('This order issue has already been resolved.');
            }
            $order = $this->db->prepare('SELECT * FROM fp_orders WHERE id=? FOR UPDATE');
            $order->execute([(int)$dispute['order_id']]);
            $orderRow = $order->fetch();
            if (!$orderRow) {
                throw new RuntimeException('The order for this issue no longer exists.');
            }

            $status = $resolution === 'dismissed' ? 'dismissed' : 'resolved';
            $this->db->prepare(
                'UPDATE fp_delivery_disputes
                 SET status=?,resolution=?,resolution_notes=?,resolved_by=?,resolved_at=NOW()
                 WHERE id=?'
            )->execute([$status, $resolution, $notes, $adminId, $disputeId]);

            if (in_array($resolution, ['receipt_confirmed', 'replacement_received'], true)) {
                $items = $this->db->prepare(
                    'SELECT oi.id,oi.product_id FROM fp_order_items oi
                     WHERE oi.order_id=? ORDER BY oi.id FOR UPDATE'
                );
                $items->execute([(int)$dispute['order_id']]);
                $upsert = $this->db->prepare(
                    "INSERT INTO fp_order_item_receipts
                     (order_item_id,order_id,product_id,retailer_id,receipt_confirmation_id,confirmed_by,confirmation_source,confirmed_at)
                     VALUES(?,?,?,?,NULL,?,'dispute_resolution',NOW())
                     ON DUPLICATE KEY UPDATE product_id=VALUES(product_id),retailer_id=VALUES(retailer_id),
                       confirmed_by=VALUES(confirmed_by),confirmation_source=VALUES(confirmation_source),
                       confirmed_at=VALUES(confirmed_at),updated_at=NOW()"
                );
                foreach ($items->fetchAll() as $item) {
                    $upsert->execute([
                        (int)$item['id'],
                        (int)$dispute['order_id'],
                        $item['product_id'] !== null ? (int)$item['product_id'] : null,
                        (int)$dispute['retailer_id'],
                        $adminId,
                    ]);
                }
            }

            if ($orderRow['status'] === 'issue_reported') {
                $nextStatus = match ($resolution) {
                    'dismissed' => 'ready_for_fulfilment',
                    'receipt_confirmed', 'replacement_received' => 'completed',
                    'refunded', 'cancelled' => $orderRow['payment_status'] === 'refunded' ? 'cancelled' : null,
                    default => null,
                };
                if ($nextStatus !== null) {
                    OrderService::transitionInTransaction(
                        $this->db,
                        (int)$orderRow['id'],
                        $actor,
                        $nextStatus,
                        'Order issue resolved: ' . $resolution
                    );
                }
            }

            $this->history($disputeId, $adminId, 'resolved', (string)$dispute['status'], $status, $resolution . ': ' . $notes, $ip);
            $this->notifyOnce(
                (int)$dispute['retailer_id'],
                'Order issue resolved',
                'Your order issue has been resolved.',
                '?r=order&id=' . (int)$dispute['order_id'] . '#disputes',
                'dispute:' . $disputeId . ':resolved'
            );
            $this->audit($adminId, 'delivery_dispute_resolved', 'delivery_dispute', $disputeId, $resolution . ': ' . $notes, $ip);
        });
    }

    public function orderReceipt(int $orderId): ?array
    {
        if (!$this->isAvailable() || $orderId < 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT * FROM fp_order_receipt_confirmations WHERE order_id=? LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function orderDisputes(int $orderId): array
    {
        if (!$this->isAvailable() || $orderId < 1) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT * FROM fp_delivery_disputes WHERE order_id=? ORDER BY created_at DESC,id DESC'
        );
        $stmt->execute([$orderId]);
        return $stmt->fetchAll();
    }

    public function disputeDetail(array $actor, int $disputeId): ?array
    {
        $this->assertAvailable();
        $actorId = (int)($actor['id'] ?? 0);
        $role = (string)($actor['role'] ?? '');
        if ($disputeId < 1 || $actorId < 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT d.*,o.order_number,s.business_name AS shop_name
             FROM fp_delivery_disputes d
             JOIN fp_orders o ON o.id=d.order_id
             JOIN fp_users s ON s.id=d.retailer_id
             WHERE d.id=? LIMIT 1'
        );
        $stmt->execute([$disputeId]);
        $dispute = $stmt->fetch();
        if (!$dispute || !($role === 'admin' || ($role === 'shop' && (int)$dispute['retailer_id'] === $actorId))) {
            return null;
        }
        $items = $this->db->prepare(
            'SELECT ddi.order_item_id,oi.product_id,oi.product_name,oi.quantity,oi.line_total
             FROM fp_delivery_dispute_items ddi JOIN fp_order_items oi ON oi.id=ddi.order_item_id
             WHERE ddi.dispute_id=? ORDER BY oi.id'
        );
        $items->execute([$disputeId]);
        $dispute['items'] = $items->fetchAll();
        $history = $this->db->prepare(
            'SELECT h.*,u.name AS actor_name FROM fp_delivery_dispute_history h
             JOIN fp_users u ON u.id=h.actor_id WHERE h.dispute_id=? ORDER BY h.created_at,h.id'
        );
        $history->execute([$disputeId]);
        $dispute['history'] = $history->fetchAll();
        return $dispute;
    }

    public function adminDisputes(array $actor, mixed $rawStatus = '', mixed $rawQuery = ''): array
    {
        $this->assertAvailable();
        $this->adminId($actor);
        $status = is_string($rawStatus) ? $rawStatus : '';
        if (!in_array($status, ['open', 'under_review', 'resolved', 'dismissed'], true)) {
            $status = '';
        }
        $query = is_string($rawQuery) ? trim($rawQuery) : '';
        if (mb_strlen($query, 'UTF-8') > 120) {
            $query = mb_substr($query, 0, 120, 'UTF-8');
        }
        $sql = 'SELECT d.*,o.order_number,s.business_name AS shop_name,
                       (SELECT COUNT(*) FROM fp_delivery_dispute_items di WHERE di.dispute_id=d.id) AS item_count
                FROM fp_delivery_disputes d
                JOIN fp_orders o ON o.id=d.order_id
                JOIN fp_users s ON s.id=d.retailer_id';
        $args = [];
        $where = [];
        if ($status !== '') {
            $where[] = 'd.status=?';
            $args[] = $status;
        }
        if ($query !== '') {
            $where[] = '(o.order_number LIKE ? OR s.business_name LIKE ? OR d.details LIKE ?)';
            $like = '%' . $query . '%';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY d.created_at DESC,d.id DESC LIMIT 200';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    private function lockedOwnedOrder(int $retailerId, int $orderId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM fp_orders WHERE id=? AND shop_id=? FOR UPDATE'
        );
        $stmt->execute([$orderId, $retailerId]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('Order not found or access denied.');
        }
        return $order;
    }

    private function assertActionableOrder(array $order): void
    {
        if (!in_array($order['status'], ['ready_for_fulfilment', 'delivered'], true)) {
            throw new RuntimeException('Only an order ready for fulfilment or a legacy delivered order can be confirmed or disputed.');
        }
        if (!in_array($order['payment_status'], ['paid', 'partially_refunded'], true)) {
            throw new RuntimeException('Only a successfully paid order can be confirmed or disputed.');
        }
    }

    private function lockedDispute(int $disputeId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM fp_delivery_disputes WHERE id=? FOR UPDATE');
        $stmt->execute([$disputeId]);
        $dispute = $stmt->fetch();
        if (!$dispute) {
            throw new RuntimeException('Dispute not found.');
        }
        return $dispute;
    }

    private function history(
        int $disputeId,
        int $actorId,
        string $action,
        ?string $oldStatus,
        string $newStatus,
        string $notes,
        string $ip
    ): void {
        $this->db->prepare(
            'INSERT INTO fp_delivery_dispute_history
             (dispute_id,actor_id,action,old_status,new_status,notes,ip_address) VALUES(?,?,?,?,?,?,?)'
        )->execute([
            $disputeId,
            $actorId,
            $action,
            $oldStatus,
            $newStatus,
            mb_substr($notes, 0, 2000, 'UTF-8'),
            $ip !== '' ? mb_substr($ip, 0, 45) : null,
        ]);
    }

    private function notifyOnce(int $userId, string $title, string $message, ?string $link, string $eventKey): void
    {
        $this->db->prepare(
            'INSERT INTO fp_notifications(user_id,title,message,link,event_key) VALUES(?,?,?,?,?)
             ON DUPLICATE KEY UPDATE event_key=VALUES(event_key)'
        )->execute([$userId, $title, mb_substr($message, 0, 500, 'UTF-8'), $link, $eventKey]);
    }

    private function audit(int $actorId, string $action, string $entity, int $id, string $details, string $ip): void
    {
        $this->db->prepare(
            'INSERT INTO fp_audit_logs(user_id,action,entity_type,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)'
        )->execute([$actorId, $action, $entity, $id, $details, $ip]);
    }

    private function lockRetailer(int $retailerId): void
    {
        $stmt = $this->db->prepare('SELECT role,status FROM fp_users WHERE id=? FOR UPDATE');
        $stmt->execute([$retailerId]);
        $actor = $stmt->fetch();
        if (!$actor || $actor['role'] !== 'shop' || $actor['status'] !== 'verified') {
            throw new RuntimeException('Only a verified retailer can confirm receipt or report an order issue.');
        }
    }

    private function lockAdmin(int $adminId): void
    {
        $stmt = $this->db->prepare('SELECT role,status FROM fp_users WHERE id=? FOR UPDATE');
        $stmt->execute([$adminId]);
        $actor = $stmt->fetch();
        if (!$actor || $actor['role'] !== 'admin' || $actor['status'] !== 'verified') {
            throw new RuntimeException('Administrator access is required.');
        }
    }

    private function retailerId(array $actor): int
    {
        $id = (int)($actor['id'] ?? 0);
        if ($id < 1 || ($actor['role'] ?? '') !== 'shop' || ($actor['status'] ?? '') !== 'verified') {
            throw new RuntimeException('Only a verified retailer can confirm receipt or report an order issue.');
        }
        return $id;
    }

    private function adminId(array $actor): int
    {
        $id = (int)($actor['id'] ?? 0);
        if ($id < 1 || ($actor['role'] ?? '') !== 'admin' || ($actor['status'] ?? '') !== 'verified') {
            throw new RuntimeException('Administrator access is required.');
        }
        return $id;
    }

    private function itemIds(mixed $rawIds): array
    {
        if (!is_array($rawIds)) {
            throw new RuntimeException('Select at least one affected order item.');
        }
        $ids = [];
        foreach ($rawIds as $rawId) {
            if ((is_int($rawId) && $rawId > 0) || (is_string($rawId) && ctype_digit($rawId) && (int)$rawId > 0)) {
                $ids[(int)$rawId] = (int)$rawId;
            }
        }
        if (!$ids || count($ids) > 100) {
            throw new RuntimeException('Select between 1 and 100 affected order items.');
        }
        return array_values($ids);
    }

    private function category(mixed $rawCategory): string
    {
        if (!is_string($rawCategory) || !in_array($rawCategory, self::DISPUTE_CATEGORIES, true)) {
            throw new RuntimeException('Choose a valid order issue category.');
        }
        return $rawCategory;
    }

    private function details(mixed $rawDetails): string
    {
        if (!is_string($rawDetails)) {
            throw new RuntimeException('Describe the order issue.');
        }
        $details = trim($rawDetails);
        $length = mb_strlen($details, 'UTF-8');
        if ($length < 10 || $length > 2000) {
            throw new RuntimeException('Order issue details must be between 10 and 2000 characters.');
        }
        return $details;
    }

    private function notes(mixed $rawNotes): string
    {
        if (!is_string($rawNotes)) {
            throw new RuntimeException('Notes are required.');
        }
        $notes = trim($rawNotes);
        $length = mb_strlen($notes, 'UTF-8');
        if ($length < 5 || $length > 1000) {
            throw new RuntimeException('Notes must be between 5 and 1000 characters.');
        }
        return $notes;
    }

    private function limit(string $action, int $actorId, string $ip, int $max, int $windowMinutes): void
    {
        if ($this->limiter->tooMany($action, (string)$actorId, $ip, $max, $windowMinutes)) {
            throw new RuntimeException('Please wait before trying another order action.');
        }
        $this->limiter->record($action, (string)$actorId, $ip, null, 'attempt');
    }

    private function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException('Receipt and order issue support requires the consolidated database schema.');
        }
    }

    private function transaction(callable $callback): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $callback();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
