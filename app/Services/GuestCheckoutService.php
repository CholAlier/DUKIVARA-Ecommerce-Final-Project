<?php

declare(strict_types=1);

/*
 * AI Contribution: 41%
 * Independent Contribution: 59%
 *
 * AI-assisted sections:
 * - Review of the guest token pattern and the guest cart serialisation.
 *
 * Independently developed:
 * - The guest checkout idea and the decision to gate guest orders behind a secure token.
 * - The rule that all prices, stock and eligibility are re-checked against the database.
 * - The guest-to-retailer account conversion flow.
 */

/**
 * DUKIVARA guest checkout support.
 *
 * Session-backed guest cart, secure token-based guest order access
 * and the guest -> retailer account conversion link. All prices,
 * stock and eligibility checks are performed against the database;
 * nothing submitted by the browser is trusted.
 */
final class GuestCheckoutService
{
    private const TOKEN_PATTERN = '/^[0-9a-f]{64}$/';

    /* =====================================================
       SESSION CART
       ===================================================== */

    /** @return array<int, array{qty:int}> product_id => ['qty' => n] */
    public static function cart(): array
    {
        return is_array($_SESSION['guest_cart'] ?? null) ? $_SESSION['guest_cart'] : [];
    }

    public static function setCart(array $cart): void
    {
        $_SESSION['guest_cart'] = $cart;
    }

    public static function clearCart(): void
    {
        unset($_SESSION['guest_cart']);
    }

    public static function cartCount(): int
    {
        $total = 0;
        foreach (self::cart() as $item) {
            $total += (int)($item['qty'] ?? 0);
        }
        return $total;
    }

    /**
     * Add a product to the guest session cart after full server-side
     * validation against current database state.
     *
     * @return string Empty string on success, error message on failure.
     */
    public static function addItem(int $productId, int $qty): string
    {
        if ($productId < 1 || $qty < 1) {
            return 'Enter a valid product and quantity.';
        }
        $stmt = db()->prepare(
            "SELECT p.id, p.min_order_qty, p.stock_qty, p.name, p.wholesaler_id
             FROM fp_products p
             JOIN fp_users w ON w.id=p.wholesaler_id
             WHERE p.id=? AND p.active=1
               AND w.status='verified' AND w.role='wholesaler'"
        );
        $stmt->execute([$productId]);
        $p = $stmt->fetch();
        if (!$p) {
            return 'Product unavailable.';
        }
        $cart  = self::cart();
        $newQty = (int)($cart[$productId]['qty'] ?? 0) + $qty;
        if ($newQty < (int)$p['min_order_qty']) {
            return 'Minimum order quantity for ' . $p['name'] . ' is ' . (int)$p['min_order_qty'] . '.';
        }
        if ($newQty > (int)$p['stock_qty']) {
            return 'Only ' . (int)$p['stock_qty'] . ' of ' . $p['name'] . ' are currently in stock.';
        }
        $cart[$productId] = ['qty' => $newQty];
        self::setCart($cart);
        return '';
    }

    /** Update a quantity; empty string on success. */
    public static function updateQty(int $productId, int $qty): string
    {
        if ($productId < 1) {
            return 'Invalid product.';
        }
        $cart = self::cart();
        if (!isset($cart[$productId])) {
            return 'Product not in your cart.';
        }
        if ($qty < 1) {
            unset($cart[$productId]);
            self::setCart($cart);
            return '';
        }
        $stmt = db()->prepare(
            'SELECT min_order_qty, stock_qty FROM fp_products
             WHERE id=? AND active=1'
        );
        $stmt->execute([$productId]);
        $p = $stmt->fetch();
        if (!$p) {
            unset($cart[$productId]);
            self::setCart($cart);
            return 'Product no longer available; removed from your cart.';
        }
        $newQty = max((int)$p['min_order_qty'], min((int)$p['stock_qty'], $qty));
        $cart[$productId] = ['qty' => $newQty];
        self::setCart($cart);
        return '';
    }

    public static function removeItem(int $productId): void
    {
        $cart = self::cart();
        unset($cart[$productId]);
        self::setCart($cart);
    }

    /**
     * Freshly validated cart items joined to current product rows.
     * Unavailable products are silently dropped from the session cart.
     *
     * @return list<array<string,mixed>>
     */
    public static function items(): array
    {
        $cart = self::cart();
        if (!$cart) {
            return [];
        }
        $ids = array_map('intval', array_keys($cart));
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare(
            "SELECT p.id, p.name, p.brand, p.price, p.unit, p.stock_qty,
                    p.min_order_qty, p.image, p.wholesaler_id, p.active,
                    w.business_name, w.status AS wholesaler_status, w.role AS wholesaler_role
             FROM fp_products p
             JOIN fp_users w ON w.id=p.wholesaler_id
             WHERE p.id IN ($placeholders) AND p.active=1
               AND w.status='verified' AND w.role='wholesaler'"
        );
        $stmt->execute($ids);
        $rows = $stmt->fetchAll();
        $items = [];
        $validIds = [];
        foreach ($rows as $row) {
            $pid = (int)$row['id'];
            $qty = (int)($cart[$pid]['qty'] ?? 0);
            if ($qty < 1) {
                continue;
            }
            $qty = min($qty, (int)$row['stock_qty']);
            if ($qty < (int)$row['min_order_qty']) {
                continue;
            }
            $items[] = $row + ['quantity' => $qty];
            $validIds[$pid] = true;
        }
        // Persist the pruned cart
        $pruned = [];
        foreach ($cart as $pid => $entry) {
            if (isset($validIds[(int)$pid])) {
                foreach ($items as $item) {
                    if ((int)$item['id'] === (int)$pid) {
                        $pruned[(int)$pid] = ['qty' => (int)$item['quantity']];
                    }
                }
            }
        }
        self::setCart($pruned);
        return $items;
    }

    /**
     * Merge the guest session cart into a verified retailer's database
     * cart after login. Quantities are combined; stock and minimum
     * order quantities are revalidated inside one transaction.
     */
    public static function mergeIntoShopCart(int $shopId): void
    {
        $cart = self::cart();
        if (!$cart) {
            return;
        }
        $db = db();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT IGNORE INTO fp_carts(shop_id) VALUES(?)')->execute([$shopId]);
            $stmt = $db->prepare('SELECT id FROM fp_carts WHERE shop_id=?');
            $stmt->execute([$shopId]);
            $cartId = (int)$stmt->fetchColumn();

            foreach ($cart as $productId => $entry) {
                $productId = (int)$productId;
                $qty = (int)($entry['qty'] ?? 0);
                if ($qty < 1) {
                    continue;
                }
                $lock = $db->prepare(
                    "SELECT p.stock_qty, p.min_order_qty, p.active
                     FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                     WHERE p.id=? AND p.active=1
                       AND w.status='verified' AND w.role='wholesaler' FOR UPDATE"
                );
                $lock->execute([$productId]);
                $p = $lock->fetch();
                if (!$p) {
                    continue;
                }
                $ex = $db->prepare(
                    'SELECT id, quantity FROM fp_cart_items WHERE cart_id=? AND product_id=? FOR UPDATE'
                );
                $ex->execute([$cartId, $productId]);
                $row = $ex->fetch();
                if ($row) {
                    $newQty = min((int)$p['stock_qty'], (int)$row['quantity'] + $qty);
                    $newQty = max($newQty, (int)$p['min_order_qty']);
                    $db->prepare('UPDATE fp_cart_items SET quantity=? WHERE id=?')
                        ->execute([$newQty, $row['id']]);
                } else {
                    $newQty = min((int)$p['stock_qty'], max((int)$p['min_order_qty'], $qty));
                    if ($newQty >= (int)$p['min_order_qty']) {
                        $db->prepare('INSERT INTO fp_cart_items(cart_id,product_id,quantity) VALUES(?,?,?)')
                            ->execute([$cartId, $productId, $newQty]);
                    }
                }
            }
            $db->commit();
            self::clearCart();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            // A failed merge must never block login.
            error_log('Guest cart merge error: ' . $e->getMessage());
        }
    }

    /* =====================================================
       GUEST ORDER ACCESS
       ===================================================== */

    public static function tokenFromRequest(): string
    {
        $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : '';
    }

    public static function tokenFromSession(): string
    {
        $token = is_string($_SESSION['guest_order_token'] ?? null)
            ? trim($_SESSION['guest_order_token'])
            : '';
        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? $token : '';
    }

    /**
     * Load the guest_orders row plus every fulfilment order of the
     * matching checkout group. Returns null for unknown tokens.
     *
     * @return array{guest:array,orders:list<array<string,mixed>>}|null
     */
    public static function orderByToken(string $token): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $stmt = db()->prepare('SELECT * FROM fp_guest_orders WHERE guest_token=? LIMIT 1');
        $stmt->execute([$token]);
        $guest = $stmt->fetch();
        if (!$guest) {
            return null;
        }
        $first = db()->prepare('SELECT checkout_group FROM fp_orders WHERE id=? LIMIT 1');
        $first->execute([(int)$guest['order_id']]);
        $group = $first->fetchColumn();
        if (!is_string($group) || $group === '') {
            return null;
        }
        $ordersStmt = db()->prepare(
            'SELECT o.*, w.business_name AS wholesaler_name, w.phone AS wholesaler_phone
             FROM fp_orders o JOIN fp_users w ON w.id=o.wholesaler_id
             WHERE o.checkout_group=? ORDER BY o.id'
        );
        $ordersStmt->execute([$group]);
        return [
            'guest' => $guest,
            'checkout_group' => $group,
            'orders' => $ordersStmt->fetchAll(),
        ];
    }

    /**
     * Enforce brute-force protection on guest order access.
     * Uses the shared RateLimiter keyed by IP.
     */
    public static function enforceTokenRateLimit(string $token): bool
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (rate_limiter()->tooMany('guest_order_view', $token, $ip, 10, 15)) {
            return false;
        }
        $stmt = db()->prepare('SELECT id FROM fp_guest_orders WHERE guest_token=? LIMIT 1');
        $stmt->execute([$token]);
        $ok = $stmt->fetchColumn() !== false;
        rate_limiter()->record(
            'guest_order_view',
            $token,
            $ip,
            null,
            $ok ? 'success' : 'failure'
        );
        return true;
    }

    /* =====================================================
       CONFIRMATION EMAIL
       ===================================================== */

    /**
     * Send a guest order confirmation email through the configured
     * transport. Silently no-ops when email is disabled (default)
     * or the address is missing.
     */
    public static function sendConfirmationEmail(
        string $email,
        string $guestName,
        string $orderNumber,
        float $total,
        string $trackUrl
    ): bool {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        global $config;
        $transport = TransportFactory::email($config['auth'] ?? []);
        if (!$transport->isConfigured()) {
            return false;
        }
        try {
            $transport->send(
                $email,
                'Your DUKIVARA order ' . $orderNumber,
                "Hello {$guestName},\n\n"
                . "Your order {$orderNumber} has been received.\n"
                . "Total: " . CURRENCY_CODE . ' ' . number_format($total, 2) . "\n\n"
                . "Track your order any time:\n{$trackUrl}\n\n"
                . "Thank you for shopping with DUKIVARA."
            );
            return true;
        } catch (Throwable $e) {
            error_log('Guest confirmation email failed: ' . $e->getMessage());
            return false;
        }
    }
}
