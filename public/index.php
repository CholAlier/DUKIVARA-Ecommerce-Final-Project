<?php
declare(strict_types=1);

/*
 * AI Contribution: 34%
 * Independent Contribution: 66%
 *
 * AI-assisted sections:
 * - Review of the front controller's routing switch and the shared page() layout helper.
 * - Suggestions for the longer checkout, order and administrator listing blocks.
 * - Help tidying repeated table and form markup once the structure was set.
 *
 * Independently developed:
 * - The DUKIVARA idea, the target market and the requirements behind every page.
 * - The routing table, page titles, navigation and the shared layout helper.
 * - The public pages (home, about, contact, catalogue, product, cart and checkout).
 * - The retailer, wholesaler and administrator dashboards, orders and payment views.
 * - Wiring each page to the services, security guards and flash messages.
 * - Repeated manual testing of every page after each change.
 */

require_once dirname(__DIR__) . '/app/dukivara_loader.php';
verify_csrf();

/* =========================================================
   HELPER FUNCTIONS
   ========================================================= */

function human_status(string $status): string
{
    return ucwords(str_replace('_', ' ', strtolower($status)));
}

function catalogue_filters(): array
{
    $onProduct = ($_GET['r'] ?? null) === 'product';
    $qRaw = $onProduct ? ($_GET['catalogue_q'] ?? '') : ($_GET['q'] ?? '');
    $brandRaw = $onProduct ? ($_GET['catalogue_brand'] ?? '') : ($_GET['brand'] ?? '');
    $catRaw = $onProduct ? ($_GET['catalogue_cat'] ?? 0) : ($_GET['cat'] ?? 0);
    $sortRaw = $onProduct ? ($_GET['catalogue_sort'] ?? 'name') : ($_GET['sort'] ?? 'name');
    $sort = is_string($sortRaw) ? $sortRaw : 'name';

    return [
        'q' => is_string($qRaw) ? trim($qRaw) : '',
        'brand' => is_string($brandRaw) ? trim($brandRaw) : '',
        'cat' => is_scalar($catRaw) && ctype_digit((string)$catRaw) ? (int)$catRaw : 0,
        'sort' => in_array($sort, ['name', 'name_desc', 'price_asc', 'price_desc', 'newest'], true) ? $sort : 'name',
    ];
}

function catalogue_context_params(): array
{
    $filters = catalogue_filters();
    $params = [];
    if ($filters['q'] !== '') {
        $params['catalogue_q'] = $filters['q'];
    }
    if ($filters['cat'] > 0) {
        $params['catalogue_cat'] = $filters['cat'];
    }
    if ($filters['brand'] !== '') {
        $params['catalogue_brand'] = $filters['brand'];
    }
    if ($filters['sort'] !== 'name') {
        $params['catalogue_sort'] = $filters['sort'];
    }
    return $params;
}

function catalogue_url_params(): array
{
    $filters = catalogue_filters();
    $params = ['r' => 'catalogue'];
    foreach (['q', 'cat', 'brand', 'sort'] as $name) {
        if (($name === 'cat' && $filters[$name] > 0)
            || ($name === 'sort' && $filters[$name] !== 'name')
            || (in_array($name, ['q', 'brand'], true) && $filters[$name] !== '')) {
            $params[$name] = $filters[$name];
        }
    }
    return $params;
}

function catalogue_search_terms(string $query): array
{
    $normalized = preg_replace('~[\x{2010}-\x{2015}/_]+~u', ' ', $query);
    if ($normalized === null) {
        $normalized = str_replace(['-', '/', '_'], ' ', $query);
    }
    $terms = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);
    return $terms === false ? [] : array_slice($terms, 0, 12);
}

function catalogue_search_expression(string $column): string
{
    $expression = $column;
    foreach (['-', '‐', '‑', '–', '—', '/', '_'] as $separator) {
        $expression = "REPLACE($expression, '$separator', ' ')";
    }
    return $expression;
}

function catalogue_like_pattern(string $term): string
{
    $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    return '%' . $escaped . '%';
}

function catalogue_search_form(string $class = 'pub-search'): string
{
    $filters = catalogue_filters();
    $hidden = '';
    foreach (['cat' => $filters['cat'], 'brand' => $filters['brand'], 'sort' => $filters['sort']] as $name => $value) {
        if (($name === 'cat' && (int)$value > 0) || ($name === 'sort' && $value !== 'name') || ($name === 'brand' && $value !== '')) {
            $hidden .= '<input type="hidden" name="' . $name . '" value="' . h((string)$value) . '">';
        }
    }

    return '<form class="' . h($class) . '" method="get" action="?r=catalogue" role="search">'
        . '<input type="hidden" name="r" value="catalogue">'
        . '<input type="search" name="q" maxlength="120" placeholder="Search products or brands" aria-label="Search products or brands" value="' . h($filters['q']) . '">'
        . $hidden
        . '<button class="btn small" type="submit">Search</button>'
        . '</form>';
}

function registration_icon(string $name): string
{
    $paths = [
        'user' => '<circle cx="9" cy="8" r="3"></circle><path d="M4 20v-2a5 5 0 0 1 5-5h0a5 5 0 0 1 5 5v2"></path>',
        'phone' => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.79 19.79 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.69 2.8a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.9.33 1.84.56 2.8.69A2 2 0 0 1 22 16.92z"></path>',
        'email' => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="m3 7 9 6 9-6"></path>',
        'store' => '<path d="M3 10h18L19 4H5L3 10Z"></path><path d="M5 10v10h14V10M9 20v-6h6v6"></path>',
        'building' => '<rect x="5" y="3" width="14" height="18" rx="1"></rect><path d="M9 7h1M14 7h1M9 11h1M14 11h1M9 15h1M14 15h1M10 21v-3h4v3"></path>',
        'pin' => '<path d="M20 10c0 6-8 11-8 11S4 16 4 10a8 8 0 1 1 16 0Z"></path><circle cx="12" cy="10" r="2.5"></circle>',
        'map' => '<path d="m3 6 6-3 6 3 6-3v15l-6 3-6-3-6 3V6Z"></path><path d="M9 3v15M15 6v15"></path>',
        'home' => '<path d="m3 11 9-8 9 8"></path><path d="M5 10v10h14V10M9 20v-6h6v6"></path>',
        'lock' => '<rect x="5" y="10" width="14" height="11" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path>',
        'file' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"></path><path d="M14 2v6h6M8 13h8M8 17h6"></path>',
        'cloud-upload' => '<path d="M16 16l-4-4-4 4M12 12v9"></path><path d="M20.4 18.5A5 5 0 0 0 18 9h-1.3A7 7 0 1 0 3 15.5"></path>',
        'send' => '<path d="m22 2-7 20-4-9-9-4Z"></path><path d="M22 2 11 13"></path>',
        'info' => '<circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path>',
        'user-plus' => '<circle cx="9" cy="8" r="3"></circle><path d="M4 21v-2a5 5 0 0 1 5-5h0a5 5 0 0 1 5 5v2M19 8v6M16 11h6"></path>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle>',
        'eye-off' => '<path d="m3 3 18 18M10.6 10.7a2 2 0 0 0 2.7 2.7M9.9 5.2A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a18 18 0 0 1-3.2 4.1M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7a10.7 10.7 0 0 0 5.1-1.3"></path>',
        'sign-in' => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path><path d="m10 17 5-5-5-5M15 12H3"></path>',
    ];

    return '<svg class="registration-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . ($paths[$name] ?? $paths['user']) . '</svg>';
}

function badge(string $status): string
{
    $map = [
        'pending_payment'       => 'badge-amber',
        'placed'                => 'badge-blue',
        'confirmed'             => 'badge-blue',
        'processing'            => 'badge-amber',
        'ready_for_fulfilment'  => 'badge-amber',
        'completed'             => 'badge-green',
        'issue_reported'        => 'badge-red',
        'packed'                => 'badge-amber',
        'picked_up'             => 'badge-blue',
        'out_for_delivery'      => 'badge-blue',
        'delivery_failed'       => 'badge-red',
        'delivered'             => 'badge-green',
        'cancelled'             => 'badge-gray',
        'unpaid'                => 'badge-gray',
        'awaiting_verification' => 'badge-amber',
        'paid'                  => 'badge-green',
        'partially_refunded'    => 'badge-amber',
        'success'               => 'badge-green',
        'rejected'              => 'badge-red',
        'failed'                => 'badge-red',
        'abandoned'             => 'badge-amber',
        'cancelled'             => 'badge-gray',
        'reversed'              => 'badge-blue',
        'initializing'          => 'badge-amber',
        'refunded'              => 'badge-blue',
        'paystack'              => 'badge-blue',
        'pending'               => 'badge-gray',
        'verified'              => 'badge-green',
        'suspended'             => 'badge-red',
        'disabled'              => 'badge-red',
        'generated'             => 'badge-amber',
        'active'                => 'badge-green',
        'inactive'              => 'badge-gray',
        'published'             => 'badge-green',
        'hidden'                => 'badge-gray',
        'flagged'               => 'badge-amber',
        'rejected'              => 'badge-red',
    ];
    $cls = $map[$status] ?? 'badge-gray';
    return '<span class="badge ' . $cls . '">' . h(human_status($status)) . '</span>';
}

/** Wholesaler business features require an approved (verified) account. */
function require_verified_wholesaler(): array
{
    $current = require_role(['wholesaler']);
    if ($current['status'] !== 'verified') {
        $msg = match ($current['status']) {
            'pending' => 'Your wholesaler account is pending admin approval. You cannot manage products or orders yet.',
            'rejected' => 'Your wholesaler application was rejected. Contact the administrator for details.',
            'suspended' => 'Your wholesaler account is suspended. Contact the administrator.',
            default => 'Your wholesaler account is not approved for business access.',
        };
        flash($msg, 'warning');
        go('dashboard');
    }

    return $current;
}

/** Store an optional approved verification document outside the public web root. */
function store_verification_document(?array $file): string
{
    if ($file === null) {
        return '';
    }

    $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new RuntimeException('Verification document must be 5 MB or smaller.');
    }
    if ($uploadError !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
        throw new RuntimeException('Verification document could not be uploaded. Please try again.');
    }

    $tmpName = (string)$file['tmp_name'];
    if (!is_file($tmpName) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmpName))) {
        throw new RuntimeException('Verification document could not be uploaded. Please try again.');
    }
    $maxBytes = 5 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) > $maxBytes || (int)filesize($tmpName) > $maxBytes) {
        throw new RuntimeException('Verification document must be 5 MB or smaller.');
    }

    $fi = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fi->file($tmpName);
    $extMap = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        throw new RuntimeException('Only PDF, JPEG, PNG and WebP verification documents are allowed.');
    }

    UploadScanner::scan($tmpName);

    $dir = dirname(__DIR__) . '/storage/documents/';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not prepare document upload folder.');
    }

    $filename = 'ws-' . bin2hex(random_bytes(16)) . '.' . $extMap[$mime];
    $target = $dir . $filename;
    if (!move_uploaded_file($tmpName, $target)) {
        throw new RuntimeException('Document upload failed. Check server write permissions.');
    }
    @chmod($target, 0600);

    return 'documents/' . $filename;
}

/** Resolve private documents while retaining administrator access to legacy uploads. */
function verification_document_path(string $document): ?string
{
    if (preg_match('~^documents/(?:ws-)?[a-f0-9]{16,32}\.(?:pdf|jpg|png|webp)$~D', $document) !== 1) {
        return null;
    }

    foreach ([dirname(__DIR__) . '/storage/documents', __DIR__ . '/uploads/documents'] as $dir) {
        $documentRoot = realpath($dir);
        $documentPath = realpath($dir . '/' . basename($document));
        if ($documentRoot !== false && $documentPath !== false
            && str_starts_with($documentPath, $documentRoot . DIRECTORY_SEPARATOR)
            && is_file($documentPath)) {
            return $documentPath;
        }
    }

    return null;
}

/** Remove a stored verification document only when it belongs to a document folder. */
function discard_verification_document(string $document): void
{
    $documentPath = verification_document_path($document);
    if ($documentPath !== null) {
        @unlink($documentPath);
    }
}
function product_card_html(array $product, ?array $currentUser, array $location): string
{
    $stock = (int)$product['stock_qty'];
    $minimum = (int)$product['min_order_qty'];
    $stockClass = $stock <= 0 ? 'stock-out' : ($stock < 10 ? 'stock-low' : 'stock-in');
    $stockLabel = $stock <= 0
        ? 'Out of stock'
        : ($stock < 10 ? 'Low stock (' . $stock . ')' : 'In stock (' . $stock . ')');
    $detailQuery = array_merge(
        ['r' => 'product', 'id' => (int)$product['id']],
        catalogue_context_params()
    );

    $html = '<article class="product-card">';
    if (!empty($product['image'])) {
        $html .= '<a class="product-img product-img-link" href="?' . h(http_build_query($detailQuery))
            . '" title="View details for ' . h($product['name']) . '">'
            . '<img src="uploads/' . h($product['image']) . '" alt="' . h($product['name'])
            . '" loading="lazy" decoding="async"></a>';
    } else {
        $html .= '<div class="product-img"><span class="product-image-placeholder">No product photo</span></div>';
    }
    $categoryName = (string)($product['category_name'] ?? 'General');
    $html .= '<div class="product-body">'
        . '<div class="product-card-kicker"><span>Wholesale</span><span title="' . h($categoryName) . '">' . h($categoryName) . '</span></div>'
        . '<a class="product-name" href="?' . h(http_build_query($detailQuery)) . '" title="' . h($product['name']) . '">'
        . h($product['name']) . '</a>';
    $brand = trim((string)($product['brand'] ?? ''));
    $html .= '<div class="product-meta product-brand" title="' . h($brand !== '' ? $brand : 'Unbranded') . '">'
        . '<span class="product-meta-label">Brand</span><span class="product-meta-value">'
        . h($brand !== '' ? $brand : 'Unbranded') . '</span></div>'
        . '<div class="product-meta product-supplier" title="' . h($product['business_name']) . '">'
        . '<span class="product-meta-label">Sold by</span><span class="product-meta-value">'
        . h($product['business_name']) . '</span></div>';
    if (!empty($product['description'])) {
        $html .= '<p class="product-description" title="' . h($product['description']) . '">' . h($product['description']) . '</p>';
    }
    $html .= '<div class="product-pricing"><div class="product-price"><span class="product-price-value">' . money($product['price']) . '</span>'
        . ' <small>/ ' . h($product['unit']) . '</small></div></div>'
        . '<div class="product-card-supplement"><span class="stock-pill ' . $stockClass . '" title="' . h($stockLabel) . '">' . $stockLabel . '</span>'
        . '<div class="text-muted product-minimum">Min order: ' . $minimum . '</div></div>'
        . '</div><div class="product-footer">';

    if ($stock >= $minimum) {
        if (!$currentUser || (($currentUser['role'] ?? '') === 'shop' && ($currentUser['status'] ?? '') === 'verified')) {
            $html .= '<form method="post" action="?r=add" class="form-reset">'
                . csrf_field()
                . '<input type="hidden" name="product_id" value="' . (int)$product['id'] . '">'
                . '<input type="hidden" name="qty" value="' . $minimum . '">'
                . '<button class="btn small" aria-label="Add ' . h($product['name']) . ' to cart">Add to cart</button></form>';
        } else {
            $html .= '<span class="btn small product-unavailable" aria-disabled="true">'
                . (($currentUser['role'] ?? '') === 'shop' ? 'Verification required' : 'Retailer account required')
                . '</span>';
        }
    } else {
        $html .= '<span class="btn small product-unavailable" aria-disabled="true">Out of stock</span>';
    }
    $html .= '<a href="?' . h(http_build_query($detailQuery))
        . '" class="btn small secondary">View item</a></div></article>';

    return $html;
}

function order_access(array $order, array $u): bool
{
    return $u['role'] === 'admin'
        || ($u['role'] === 'shop'       && (int)$order['shop_id']       === (int)$u['id'])
        || ($u['role'] === 'wholesaler' && (int)$order['wholesaler_id'] === (int)$u['id']);
}

/** Active and legacy statuses remain readable; only canonical statuses are offered for new writes. */
function order_workflow_statuses(): array
{
    return [
        'pending_payment', 'confirmed', 'processing', 'ready_for_fulfilment',
        'completed', 'issue_reported', 'cancelled',
        'placed', 'packed', 'picked_up', 'out_for_delivery', 'delivery_failed', 'delivered',
    ];
}

/** UI mirror of OrderService authorization; the service remains the final authority. */
function order_next_statuses(array $order, array $actor): array
{
    $current = (string)$order['status'];
    $role = (string)$actor['role'];
    $actorId = (int)$actor['id'];
    $allowed = match ($role) {
        'shop' => match ($current) {
            'pending_payment', 'placed' => ['cancelled'],
            default => [],
        },
        'wholesaler' => match ($current) {
            'placed' => ['confirmed', 'cancelled'],
            'confirmed' => ['processing', 'cancelled'],
            'processing' => ['ready_for_fulfilment', 'cancelled'],
            'packed' => ['ready_for_fulfilment', 'cancelled'],
            default => [],
        },
        'admin' => match ($current) {
            'pending_payment', 'placed', 'ready_for_fulfilment' => ['cancelled'],
            'confirmed' => ['processing', 'cancelled'],
            'processing' => ['ready_for_fulfilment', 'cancelled'],
            'packed', 'picked_up', 'out_for_delivery', 'delivery_failed' => ['ready_for_fulfilment', 'cancelled'],
            'issue_reported' => ['ready_for_fulfilment', 'completed', 'cancelled'],
            default => [],
        },
        default => [],
    };
    if ($role === 'shop' && (int)($order['shop_id'] ?? 0) !== $actorId) {
        return [];
    }
    if ($role === 'wholesaler' && (int)($order['wholesaler_id'] ?? 0) !== $actorId) {
        return [];
    }
    $payment = (string)($order['payment_status'] ?? '');
    $allowed = array_values(array_filter(
        $allowed,
        static fn(string $status): bool => $status === 'cancelled'
            || in_array($payment, ['paid', 'partially_refunded'], true)
    ));
    if (in_array('cancelled', $allowed, true) && !OrderService::canCancel($order)) {
        $allowed = array_values(array_diff($allowed, ['cancelled']));
    }
    return $allowed;
}

function order_transition_form(array $order, array $actor, string $action = 'transition', bool $adminReason = false): string
{
    $allowed = order_next_statuses($order, $actor);
    if (!$allowed) {
        return '';
    }
    $html = '<form method="post" class="compact-form">' . csrf_field()
        . '<input type="hidden" name="_action" value="' . h($action) . '">'
        . '<input type="hidden" name="order_id" value="' . (int)$order['id'] . '">'
        . '<select name="new_status" aria-label="New order status">';
    foreach ($allowed as $status) {
        $html .= '<option value="' . h($status) . '">' . h(ucfirst(str_replace('_', ' ', $status))) . '</option>';
    }
    $html .= '</select>';
    if ($adminReason) {
        $html .= '<input type="text" class="reason-input" name="reason" placeholder="Reason (required)" required>';
    }
    return $html . '<button class="btn small">Update</button></form>';
}

/** Suppress stale notification links from retired delivery workflows. */
function active_notification_scope(): array
{
    return [
        "(event_key IS NULL OR (event_key NOT LIKE 'assignment:%' AND event_key NOT LIKE 'delivery:%'))",
        "(link IS NULL OR (link NOT LIKE '%r=deliveries%' AND link NOT LIKE '%r=rider%' AND link NOT LIKE '%r=admin-riders%' AND link NOT LIKE '%r=admin-rider%' AND link NOT LIKE '%r=admin-deliveries%' AND link NOT LIKE '%r=zones%'))",
    ];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf()) . '">';
}

/** Shared server-side visibility rules for catalogue and product-detail queries. */
function public_product_scope(array $location): array
{
    return ["p.active=1 AND w.role='wholesaler' AND w.status='verified'", []];
}

function require_verified_retailer(): array
{
    $current = require_role(['shop']);
    if ($current['status'] !== 'verified') {
        flash('Your retailer account must be verified before you can use the shopping cart or place orders.', 'warning');
        go('catalogue');
    }

    return $current;
}

/** Pagination helper. Returns [offset, totalPages, currentPage]. */
function paginate(int $total, int $perPage, int $page): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = max(1, min($page, $pages));
    return [($page - 1) * $perPage, $pages, $page];
}

function pagination_links(int $pages, int $current, string $baseUrl): string
{
    if ($pages <= 1) {
        return '';
    }
    $html = '<div class="pagination">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($i === $current) {
            $html .= '<span class="current">' . $i . '</span>';
        } else {
            $html .= '<a href="' . h($baseUrl . '&pg=' . $i) . '">' . $i . '</a>';
        }
    }
    return $html . '</div>';
}

/** Normalise a Ghana phone number to E.164 (+233XXXXXXXXX). */
function normalize_phone(string $phone): string
{
    return PhoneNumber::normalizeGhana($phone);
}

/** Cart item count for a shop */
function cart_count(int $shopId): int
{
    $s = db()->prepare(
        'SELECT COALESCE(SUM(ci.quantity),0)
         FROM fp_cart_items ci JOIN fp_carts c ON c.id=ci.cart_id
         WHERE c.shop_id=?'
    );
    $s->execute([$shopId]);
    return (int) $s->fetchColumn();
}

/** Unread notification count */
function unread_count(int $userId): int
{
    [$eventScope, $linkScope] = active_notification_scope();
    $s = db()->prepare('SELECT COUNT(*) FROM fp_notifications WHERE user_id=? AND read_at IS NULL AND ' . $eventScope . ' AND ' . $linkScope);
    $s->execute([$userId]);
    return (int) $s->fetchColumn();
}

/* =========================================================
   PAGE WRAPPER
   ========================================================= */

function page(string $title, string $body, string $role = ''): void
{
    $u   = user();
    $r   = $_GET['r'] ?? 'home';

    // Flash message
    $flash = '';
    if (!empty($_SESSION['_flash'])) {
        $f    = $_SESSION['_flash'];
        unset($_SESSION['_flash']);
        $type = in_array($f['type'], ['success','error','warning','info'], true) ? $f['type'] : 'info';
        $flash = '<div class="flash ' . h($type) . '">' . h($f['message']) . '</div>';
    }

    $isPublic = !$u;
    $documentTitle = str_contains($title, 'DUKIVARA') ? $title : $title . ' · DUKIVARA';
    $bodyClass = '';
    if ($r === 'login') {
        $bodyClass = 'signin-page';
    } elseif (in_array($r, ['register', 'wholesaler-register'], true)) {
        $bodyClass = 'registration-page' . ($r === 'wholesaler-register' ? ' wholesaler-application-page' : '');
    }

    echo '<!doctype html><html lang="en"><head>'
        . '<meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="description" content="DUKIVARA connects Ghana retailers with verified wholesalers, grouped ordering, Paystack checkout and receipt confirmation.">'
        . '<meta name="theme-color" content="#102c22">'
        . '<title>' . h($documentTitle) . '</title>'
        . '<link rel="icon" href="assets/dukivara-logo.png" type="image/png">'
        . '<link rel="apple-touch-icon" href="assets/dukivara-logo.png">'
        . '<link rel="stylesheet" href="assets/style.css?v=20261202-product-cards">'
        . '<script src="assets/app.js?v=20261201-no-stepper" defer></script>'
        . '</head><body' . ($bodyClass !== '' ? ' class="' . h($bodyClass) . '"' : '') . '>'
        . '<a class="skip-link" href="#main-content">Skip to content</a>';

    if ($isPublic) {
        echo '<header class="pub-header">'
            . '<a class="brand pub-brand" href="?r=home" aria-label="DUKIVARA home"><img class="site-logo" src="assets/dukivara-logo.png" alt="DUKIVARA"></a>'
            . catalogue_search_form()
            . '<div class="pub-header-actions">'
            . '<a class="pub-cart" href="?r=cart" aria-label="Your shopping cart">'
            . '<svg class="pub-cart-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path d="M7 20a1 1 0 1 0 0-2 1 1 0 0 0 0 2Zm10 0a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z"></path>'
            . '<path d="M3 4h2l2.4 12.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 8H6"></path>'
            . '</svg>Cart' . (GuestCheckoutService::cartCount() > 0
                ? ' <span class="pub-cart-count is-filled">' . GuestCheckoutService::cartCount() . '</span>'
                : '')
            . '</a>'
            . '<a class="pub-signin" href="?r=login">'
            . '<svg class="pub-signin-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<circle cx="12" cy="8" r="3.5"></circle><path d="M5 21v-2a7 7 0 0 1 14 0v2"></path>'
            . '</svg>Sign in</a>'
            . '<button class="menu-toggle secondary small" type="button" aria-expanded="false" aria-controls="public-nav">Menu</button>'
            . '</div>'
            . '<nav class="pub-nav" id="public-nav" aria-label="Primary navigation">'
            . '<a href="?r=home"' . ($r === 'home' ? ' aria-current="page"' : '') . '>Home</a>'
            . '<a href="?r=catalogue"' . ($r === 'catalogue' || $r === 'product' ? ' aria-current="page"' : '') . '>Browse products</a>'
            . '<a href="?r=catalogue#catalogue-categories">Categories</a>'
            . '<a href="?r=about"' . ($r === 'about' ? ' aria-current="page"' : '') . '>About us</a>'
            . '<a href="?r=contact"' . ($r === 'contact' ? ' aria-current="page"' : '') . '>Contact us</a>'
            . '<a href="?r=register">Register as a retailer</a>'
            . '<a class="btn small" href="?r=wholesaler-register">Apply as wholesaler</a>'
            . '</nav></header>';
        echo '<div class="pub-wrap" id="main-content">' . $flash . $body . '</div>';
    } else {
        $userRole = $u['role'];
        $uid      = (int)$u['id'];
        $unread   = unread_count($uid);

        // Build sidebar nav links
        $links = [];
        if ($userRole === 'shop') {
            $cartBadge = cart_count($uid);
            $cartLabel = 'Cart' . ($cartBadge ? ' <span class="badge badge-green cart-badge">' . $cartBadge . '</span>' : '');
            $links = [
                ['r=dashboard',    '&#8962;', 'Dashboard'],
                ['r=catalogue',    '&#128722;', 'Catalogue'],
                ['r=cart',         '&#9633;', $cartLabel],
                ['r=orders',       '&#9744;', 'Orders'],
                ['r=profile',      '&#9786;', 'Profile'],
                ['r=notifications','&#9993;', 'Notifications'],
            ];
        } elseif ($userRole === 'wholesaler') {
            $links = [
                ['r=dashboard',    '&#8962;', 'Dashboard'],
                ['r=products',     '&#9744;', 'Products'],
                ['r=manage-orders','&#9638;', 'Orders'],
                ['r=payments',     '&#8373;', 'Payments'],
                ['r=reports',      '&#9638;', 'Reports'],
                ['r=profile',      '&#9786;', 'Profile'],
            ];
        } else { // admin
            $links = [
                ['r=dashboard',         '&#8962;', 'Dashboard'],
                ['r=admin-shops',       '&#9632;', 'Shops'],
                ['r=admin-wholesalers', '&#9632;', 'Wholesalers'],
                ['r=admin-users',       '&#9786;', 'Users'],
                ['r=admin-orders',      '&#9638;', 'Orders'],
                ['r=admin-payments',    '&#8373;', 'Payments'],
                ['r=admin-enquiries',   '&#9993;', 'Contact enquiries'],
                ['r=admin-disputes',    '&#9888;', 'Order issues'],
                ['r=categories',        '&#9671;', 'Categories'],
                ['r=site-settings',     '&#9881;', 'Settings'],
                ['r=payouts',           '&#8373;', 'Payouts'],
                ['r=reports',           '&#9638;', 'Reports'],
                ['r=audit-log',         '&#9906;', 'Audit Log'],
                ['r=profile',           '&#9786;', 'Profile'],
            ];
        }

        $navHtml = '';
        foreach ($links as [$href, $icon, $label]) {
            $active = ('r=' . $r === $href) ? ' active' : '';
            $current = $active !== '' ? ' aria-current="page"' : '';
            $navHtml .= '<a href="?' . $href . '" class="' . $active . '"' . $current . '>'
                . '<i class="icon">' . $icon . '</i>' . $label . '</a>';
        }

        $notifBell = '';
        if ($unread > 0) {
            $notifBell = '<span class="notif-badge">' . $unread . '</span>';
        }

        $displayName = h($u['name']);
        $displayRole = h(ucfirst($userRole));

        echo '<div class="shell">';

        // Sidebar
        echo '<aside class="sidebar">'
            . '<div class="sidebar-logo">'
            . '<img class="site-logo sidebar-logo-image" src="assets/dukivara-logo-on-dark.png" alt="DUKIVARA">'
            . '</div>'
            . '<div class="sidebar-section sidebar-nav">' . $navHtml . '</div>'
            . '<div class="sidebar-footer">'
            . '<div class="user-name">' . $displayName . '</div>'
            . '<div class="user-role">' . $displayRole . '</div>'
            . '<div class="sidebar-footer-actions">'
            . '<a href="?r=notifications" class="notif-bell" title="Notifications">&#9993;' . $notifBell . '</a>'
            . '<form method="post" action="?r=logout" class="form-inline">'
            . csrf_field()
            . '<button class="btn small secondary">Logout</button>'
            . '</form>'
            . '</div>'
            . '</div>'
            . '</aside>';

        echo '<details class="mobile-account-menu">'
            . '<summary><img class="site-logo mobile-account-logo" src="assets/dukivara-logo-on-dark.png" alt="DUKIVARA">'
            . '<span>' . $displayName . ' &middot; ' . $displayRole . '</span></summary>'
            . '<div class="sidebar-section sidebar-nav">' . $navHtml . '</div>'
            . '<form method="post" action="?r=logout">' . csrf_field()
            . '<button class="btn small secondary" type="submit">Logout</button></form>'
            . '</details>';

        // Main content
        $catalogueSearch = $r === 'catalogue'
            ? catalogue_search_form('pub-search workspace-catalogue-search')
            : '';
        echo '<div class="main-content" id="main-content">' . $flash . $catalogueSearch . $body . '</div>';

        // Mobile bottom nav for shop
        if ($userRole === 'shop') {
            echo '<nav class="mobile-nav">'
                . '<a href="?r=dashboard"' . ($r === 'dashboard' ? ' class="active"' : '') . '><span class="mob-icon">&#8962;</span>Home</a>'
                . '<a href="?r=catalogue"' . ($r === 'catalogue' ? ' class="active"' : '') . '><span class="mob-icon">&#128722;</span>Shop</a>'
                . '<a href="?r=cart"' . ($r === 'cart' ? ' class="active"' : '') . '><span class="mob-icon">&#9633;</span>Cart</a>'
                . '<a href="?r=orders"' . ($r === 'orders' ? ' class="active"' : '') . '><span class="mob-icon">&#9744;</span>Orders</a>'
                . '<a href="?r=notifications"' . ($r === 'notifications' ? ' class="active"' : '') . '><span class="mob-icon">&#9993;</span>Alerts</a>'
                . '</nav>';
        }

        echo '</div>'; // .shell
    }

    // Footer - rich dark footer for public, simple for authenticated
    if ($isPublic) {
        echo '<footer class="pub-footer">'
            . '<div class="pub-footer-inner">'
            . '<div>'
            . '<div class="pub-footer-logo"><img class="site-logo" src="assets/dukivara-logo-footer.png" alt="DUKIVARA"></div>'
            . '<p class="pub-footer-tagline">DUKIVARA&rsquo;s wholesale ordering platform. Order stock from verified wholesalers, pay securely with Paystack, and coordinate collection or transport directly with each supplier.</p>'
            . '</div>'
            . '<div>'
            . '<h4>For retailers</h4>'
            . '<ul>'
            . '<li><a href="?r=register">Register your shop</a></li>'
            . '<li><a href="?r=login">Sign in</a></li>'
            . '<li><a href="?r=catalogue">Browse catalogue</a></li>'
            . '<li><a href="?r=about">About Us</a></li>'
            . '<li><a href="?r=contact">Contact Us</a></li>'
            . '</ul>'
            . '</div>'
            . '<div>'
            . '<h4>For wholesalers</h4>'
            . '<ul>'
            . '<li><a href="?r=wholesaler-register">Apply as wholesaler</a></li>'
            . '<li><a href="?r=login">Wholesaler login</a></li>'
            . '</ul>'
            . '</div>'
            . '</div>'
            . '<div class="pub-footer-bottom">'
            . '<span>DUKIVARA &middot; Keep your shelves full.</span>'
            . '<span>© 2026 DUKIVARA | Built for smarter wholesale and retail distribution.</span>'
            . '</div>'
            . '</footer>';
    } else {
        echo '<footer class="site-footer">'
            . '<span>DUKIVARA &middot; Keep your shelves full.</span>'
            . '<span>© 2026 DUKIVARA | Built for smarter wholesale and retail distribution.</span>'
            . '</footer>';
    }
    echo '</body></html>';
}

/* =========================================================
   ROUTING BOOTSTRAP
   ========================================================= */

$r = $_GET['r'] ?? 'home';
$u = user();

// Redirect logged-in users away from public pages
if ($u && in_array($r, ['home', 'login', 'register', 'wholesaler-register'], true)) {
    go('dashboard');
}

/* =========================================================
   MAIN TRY/CATCH
   ========================================================= */
try {

    switch ($r) {

        case 'paystack-callback':
            $reference = $_GET['reference'] ?? $_GET['trxref'] ?? '';
            if (!is_string($reference) || !preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
                http_response_code(400);
                page('Payment verification', '<div class="card"><h1>Invalid payment reference</h1><p>The Paystack callback did not contain a valid transaction reference.</p><a class="btn" href="?r=orders">View orders</a></div>');
                break;
            }
            try {
                $payment = PaystackService::verifyAndSettle($reference);
                $wasSuccess = $payment['status'] === 'success';
                if ($wasSuccess) {
                    flash('Your Paystack payment was verified successfully.', 'success');
                } else {
                    flash('Your Paystack payment status is ' . human_status((string)$payment['status']) . '.', 'warning');
                }

                // Guest checkouts: redirect back to the token tracking page
                // instead of the (login-only) orders list.
                $groupStmt = db()->prepare(
                    'SELECT checkout_group FROM fp_paystack_transactions WHERE reference=? LIMIT 1'
                );
                $groupStmt->execute([$reference]);
                $checkoutGroup = (string)$groupStmt->fetchColumn();
                if ($checkoutGroup !== '') {
                    $guestStmt = db()->prepare(
                        'SELECT g.guest_token
                         FROM fp_guest_orders g
                         JOIN fp_orders o ON o.id=g.order_id
                         WHERE o.checkout_group=? LIMIT 1'
                    );
                    $guestStmt->execute([$checkoutGroup]);
                    $guestToken = (string)$guestStmt->fetchColumn();
                    if ($guestToken !== '') {
                        if ($wasSuccess) {
                            // Send the confirmation email (no-op when disabled).
                            $orderStmt = db()->prepare(
                                'SELECT o.order_number, o.total, g.guest_name, g.guest_email
                                 FROM fp_orders o JOIN fp_guest_orders g ON g.order_id=o.id
                                 WHERE o.checkout_group=? ORDER BY o.id LIMIT 1'
                            );
                            $orderStmt->execute([$checkoutGroup]);
                            $info = $orderStmt->fetch();
                            if ($info) {
                                $trackUrl = '?r=guest-order&token=' . urlencode($guestToken);
                                GuestCheckoutService::sendConfirmationEmail(
                                    (string)$info['guest_email'],
                                    (string)$info['guest_name'],
                                    (string)$info['order_number'],
                                    (float)$info['total'],
                                    $trackUrl
                                );
                            }
                        }
                        go('guest-order&token=' . urlencode($guestToken));
                    }
                }

                go('orders');
            } catch (Throwable $e) {
                error_log('Paystack callback verification failed: ' . $e->getMessage());
                flash('We could not verify this Paystack payment yet. Open your order to check its status or retry checkout.', 'warning');
                go('orders');
            }
            break;

        case 'paystack-webhook':
            header('Content-Type: application/json; charset=utf-8');
            $payload = file_get_contents('php://input');
            $signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
            if (!is_string($payload) || !is_string($signature)
                || !PaystackService::verifyWebhookSignature($payload, $signature)) {
                http_response_code(401);
                echo json_encode(['status' => false, 'message' => 'Invalid webhook signature.']);
                break;
            }
            $event = json_decode($payload, true);
            if (!is_array($event) || !is_string($event['event'] ?? null)) {
                http_response_code(400);
                echo json_encode(['status' => false, 'message' => 'Invalid webhook payload.']);
                break;
            }
            if (in_array($event['event'], ['charge.success', 'charge.failed', 'charge.abandoned', 'charge.cancelled', 'charge.reversed'], true)) {
                $reference = $event['data']['reference'] ?? null;
                if (!is_string($reference) || !preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
                    http_response_code(400);
                    echo json_encode(['status' => false, 'message' => 'Invalid transaction reference.']);
                    break;
                }
                try {
                    PaystackService::verifyAndSettle($reference);
                } catch (Throwable $e) {
                    error_log('Paystack webhook settlement failed: ' . $e->getMessage());
                    http_response_code(500);
                    echo json_encode(['status' => false, 'message' => 'Settlement failed.']);
                    break;
                }
            }
            http_response_code(200);
            echo json_encode(['status' => true]);
            break;

        case 'verification-document':
            require_role(['admin']);
            $wholesalerId = (int)($_GET['id'] ?? 0);
            $stmt = db()->prepare('SELECT verification_document FROM fp_users WHERE id=? AND role=\'wholesaler\'');
            $stmt->execute([$wholesalerId]);
            $document = (string)($stmt->fetchColumn() ?: '');
            $documentPath = verification_document_path($document);
            if ($documentPath === null) {
                throw new RuntimeException('Verification document not found.');
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($documentPath);
            $contentTypes = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($contentTypes[$mime])) {
                throw new RuntimeException('Verification document is not supported.');
            }
            audit('verification_document_viewed', 'user', $wholesalerId);
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($documentPath));
            header('Content-Disposition: attachment; filename="verification-' . $wholesalerId . '.' . $contentTypes[$mime] . '"');
            header('Content-Security-Policy: default-src \'none\'; sandbox');
            header('Cache-Control: private, no-store');
            readfile($documentPath);
            exit;
        case 'about':
            $intro = setting(
                'about_intro',
                'DUKIVARA is a digital wholesale marketplace that helps retailers discover products from approved wholesalers and place orders online.'
            );
            $description = setting(
                'about_description',
                'We bring product discovery and ordering into one convenient place. Retailers can browse publicly, while verified accounts can purchase from approved wholesalers. Transportation, collection and delivery are coordinated directly with the supplier outside DUKIVARA.'
            );

            $body = '<main class="info-page">'
                . '<section class="info-hero"><span class="info-eyebrow">About DUKIVARA</span>'
                . '<h1>Wholesale access, made more convenient</h1>'
                . '<p>' . h($intro) . '</p></section>'
                . '<section class="info-section"><h2>Why DUKIVARA was created</h2>'
                . '<p>' . h($description) . '</p>'
                . '<p>Finding dependable suppliers, checking product availability and coordinating orders can take time away from running a shop. DUKIVARA brings product discovery and ordering together so businesses can connect more easily.</p></section>'
                . '<section class="info-values">'
                . '<article class="info-card"><span class="info-icon" aria-hidden="true">&#10003;</span><h2>Our mission</h2>'
                . '<p>Make wholesale and retail distribution more accessible, efficient and convenient for businesses in Ghana.</p></article>'
                . '<article class="info-card"><span class="info-icon" aria-hidden="true">&#8594;</span><h2>Our vision</h2>'
                . '<p>Become a trusted digital marketplace connecting businesses and supporting commerce across Ghana.</p></article>'
                . '</section>'
                . '<section class="info-section"><h2>How DUKIVARA works</h2><ol class="info-steps">'
                . '<li>Wholesalers register and submit their business information.</li>'
                . '<li>Administrators review wholesaler applications.</li>'
                . '<li>Approved wholesalers list products and manage inventory.</li>'
                . '<li>Retailers browse available products from approved wholesalers.</li>'
                . '<li>Verified retailers place orders online.</li>'
                . '<li>Wholesalers process orders and coordinate collection or transport directly.</li>'
                . '<li>Retailers confirm receipt and can report order issues.</li>'
                . '</ol></section>'
                . '<section class="info-benefits"><div><h2>For retailers</h2><ul>'
                . '<li>Discover products from different wholesalers.</li><li>Compare prices and access suppliers more conveniently.</li>'
                . '<li>Place orders online and track order progress.</li><li>Manage purchases in one place.</li>'
                . '</ul></div><div><h2>For wholesalers</h2><ul>'
                . '<li>Reach more retailers through an online catalogue.</li><li>Showcase products and manage inventory and prices.</li>'
                . '<li>Receive and process retailer orders.</li><li>Monitor sales and business activity.</li>'
                . '</ul></div></section>'
                . '<section class="info-section"><h2>Delivery and collection</h2>'
                . '<p>DUKIVARA manages ordering, payment and receipt confirmation. Transportation, physical delivery, collection and pickup are arranged directly between the retailer and wholesaler outside the platform.</p></section>'
                . '<div class="info-cta"><p>Explore wholesale products from approved suppliers.</p>'
                . '<a class="btn" href="?r=catalogue">Browse products</a></div></main>';
            page('About Us', $body);
            break;

        case 'contact':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
                $email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
                $phone = trim(is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '');
                $subject = trim(is_string($_POST['subject'] ?? null) ? $_POST['subject'] : '');
                $message = trim(is_string($_POST['message'] ?? null) ? $_POST['message'] : '');
                $website = trim(is_string($_POST['website'] ?? null) ? $_POST['website'] : '');
                $length = static fn(string $value): int => function_exists('mb_strlen')
                    ? mb_strlen($value, 'UTF-8')
                    : strlen($value);

                if ($website !== '') {
                    flash('Unable to send your message. Please try again.', 'error');
                    go('contact');
                }
                if (isset($_SESSION['contact_last_submitted'])
                    && time() - (int)$_SESSION['contact_last_submitted'] < 30) {
                    flash('Please wait a short time before sending another message.', 'warning');
                    go('contact');
                }
                if ($name === '' || $email === '' || $subject === '' || $message === '') {
                    flash('Please complete your name, email, subject and message.', 'error');
                    go('contact');
                }
                if ($length($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                    || $length($email) > 254 || $length($phone) > 30
                    || $length($subject) < 3 || $length($subject) > 160
                    || $length($message) < 10 || $length($message) > 5000) {
                    flash('Check your email address and keep each field within the displayed length limits.', 'error');
                    go('contact');
                }

                $limiter = rate_limiter();
                $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
                if ($limiter->tooMany('contact_enquiry', strtolower($email), $ip, 3, 15)) {
                    flash('Please wait before sending another message.', 'warning');
                    go('contact');
                }
                db()->prepare(
                    'INSERT INTO fp_contact_enquiries(name,email,phone,subject,message) VALUES(?,?,?,?,?)'
                )->execute([$name, $email, $phone !== '' ? $phone : null, $subject, $message]);
                $limiter->record('contact_enquiry', strtolower($email), $ip, null, 'submitted');
                $_SESSION['contact_last_submitted'] = time();
                audit('contact_enquiry_submitted', 'contact_enquiry', (int)db()->lastInsertId());
                flash('Thank you. Your message has been sent to the DUKIVARA team.', 'success');
                go('contact');
            }

            $contactEmail = trim(setting('contact_email'));
            $contactPhone = trim(setting('contact_phone'));
            $whatsapp = preg_replace('/\D+/', '', setting('contact_whatsapp')) ?? '';
            $address = trim(setting('contact_address'));
            $socialLinks = [
                'Facebook' => setting('social_facebook'),
                'Instagram' => setting('social_instagram'),
                'LinkedIn' => setting('social_linkedin'),
            ];
            $body = '<main class="info-page contact-page"><section class="info-hero">'
                . '<span class="info-eyebrow">Contact DUKIVARA</span><h1>We&rsquo;re here to help</h1>'
                . '<p>Send a message to the DUKIVARA team. We welcome questions from visitors, retailers and wholesalers.</p></section>'
                . '<div class="contact-layout"><section class="info-card contact-details"><h2>Contact information</h2>';
            foreach ([
                'Business email' => $contactEmail,
                'Business phone' => $contactPhone,
                'Business location' => $address,
            ] as $label => $value) {
                if ($value === '') {
                    continue;
                }
                $body .= '<div class="contact-detail"><strong>' . h($label) . '</strong>';
                if ($label === 'Business email' && filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $body .= '<a href="mailto:' . h($value) . '">' . h($value) . '</a>';
                } elseif ($label === 'Business phone') {
                    $body .= '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $value) ?? '') . '">' . h($value) . '</a>';
                } else {
                    $body .= '<span>' . h($value) . '</span>';
                }
                $body .= '</div>';
            }
            if ($whatsapp !== '') {
                $body .= '<div class="contact-detail"><strong>WhatsApp</strong>'
                    . '<a href="https://wa.me/' . h($whatsapp) . '" target="_blank" rel="noopener noreferrer">Chat with DUKIVARA</a></div>';
            }
            $hasSocial = false;
            foreach ($socialLinks as $network => $url) {
                if (filter_var($url, FILTER_VALIDATE_URL)
                    && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                    $hasSocial = true;
                    break;
                }
            }
            if ($hasSocial) {
                $body .= '<div class="contact-detail"><strong>Follow us</strong><div class="social-links">';
                $socialIcons = ['Facebook' => 'f', 'Instagram' => '&#9673;', 'LinkedIn' => 'in'];
                foreach ($socialLinks as $network => $url) {
                    if (filter_var($url, FILTER_VALIDATE_URL)
                        && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                        $body .= '<a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">'
                            . '<span class="social-icon" aria-hidden="true">' . $socialIcons[$network] . '</span>'
                            . '<span>' . h($network) . '</span></a>';
                    }
                }
                $body .= '</div></div>';
            }
            $body .= '</section><section class="info-card contact-form-card"><h2>Send us a message</h2>'
                . '<p class="text-muted">Required fields are marked with an asterisk.</p>'
                . '<form method="post" class="contact-form">' . csrf_field()
                . '<div class="contact-honeypot" aria-hidden="true"><label>Leave this field empty'
                . '<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
                . '<label for="contact-name">Full name <span aria-hidden="true">*</span></label>'
                . '<input id="contact-name" name="name" type="text" maxlength="120" autocomplete="name" required>'
                . '<label for="contact-email">Email address <span aria-hidden="true">*</span></label>'
                . '<input id="contact-email" name="email" type="email" maxlength="254" autocomplete="email" required>'
                . '<label for="contact-phone">Phone number <span class="text-muted">(optional)</span></label>'
                . '<input id="contact-phone" name="phone" type="tel" maxlength="30" autocomplete="tel">'
                . '<label for="contact-subject">Subject <span aria-hidden="true">*</span></label>'
                . '<input id="contact-subject" name="subject" type="text" minlength="3" maxlength="160" required>'
                . '<label for="contact-message">Message <span aria-hidden="true">*</span></label>'
                . '<textarea id="contact-message" name="message" rows="6" minlength="10" maxlength="5000" required></textarea>'
                . '<button class="btn" type="submit">Send message</button></form></section></div></main>';
            page('Contact Us', $body);
            break;

        /* =====================================================
           PUBLIC: home
           ===================================================== */
        case 'home':
            [$homeScope, $homeArgs] = public_product_scope([]);
            $countStmt = db()->prepare(
                "SELECT COUNT(*) FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id WHERE $homeScope"
            );
            $countStmt->execute($homeArgs);
            $prodCount = (int)$countStmt->fetchColumn();

            $categoryStmt = db()->prepare(
                "SELECT c.id, c.name, COUNT(p.id) AS product_count
                 FROM fp_categories c
                 JOIN fp_products p ON p.category_id=c.id AND p.active=1
                 JOIN fp_users w ON w.id=p.wholesaler_id
                 WHERE c.active=1 AND w.role='wholesaler' AND w.status='verified'
                 GROUP BY c.id, c.name ORDER BY c.name LIMIT 8"
            );
            $categoryStmt->execute();
            $homeCategories = $categoryStmt->fetchAll();

            $popularStmt = db()->prepare(
                "SELECT p.*, w.business_name, c.name AS category_name,
                        (SELECT COALESCE(SUM(oi.quantity),0) FROM fp_order_items oi
                         JOIN fp_orders o ON o.id=oi.order_id
                         WHERE oi.product_id=p.id AND o.status<>'cancelled') AS units_ordered
                 FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                 LEFT JOIN fp_categories c ON c.id=p.category_id
                 WHERE $homeScope
                 ORDER BY units_ordered DESC, p.id DESC LIMIT 8"
            );
            $popularProducts = $popularStmt->fetchAll();

            $recentStmt = db()->prepare(
                "SELECT p.*, w.business_name, c.name AS category_name
                 FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                 LEFT JOIN fp_categories c ON c.id=p.category_id
                 WHERE $homeScope ORDER BY p.id DESC LIMIT 8"
            );
            $recentStmt->execute($homeArgs);
            $recentProducts = $recentStmt->fetchAll();

            $supplierStmt = db()->prepare(
                "SELECT w.business_name, COUNT(p.id) AS product_count
                 FROM fp_users w JOIN fp_products p ON p.wholesaler_id=w.id AND p.active=1
                 WHERE w.role='wholesaler' AND w.status='verified'
                 GROUP BY w.id, w.business_name ORDER BY product_count DESC, w.business_name LIMIT 6"
            );
            $supplierStmt->execute();
            $featuredSuppliers = $supplierStmt->fetchAll();
            $supplierCount = (int)db()->query(
                "SELECT COUNT(DISTINCT w.id) FROM fp_users w
                 JOIN fp_products p ON p.wholesaler_id=w.id AND p.active=1
                 WHERE w.role='wholesaler' AND w.status='verified'"
            )->fetchColumn();
            $supplierLabel = $supplierCount === 1 ? 'supplier' : 'suppliers';
            $productLabel = $prodCount === 1 ? 'product' : 'products';

            $body = '
<div class="lp">

  <section class="premium-hero">
    <div class="premium-hero-copy">
      <div class="premium-hero-label"><span class="hero-label-dot"></span>DUKIVARA &middot; Ghana wholesale marketplace</div>
      <h1>
        Stock your shop.<br>
        <span class="lp-h1-green">Skip the market.</span>
      </h1>
      <p class="premium-hero-lead">
        Order from verified wholesalers, manage every fulfilment,
        and keep your business moving &mdash; all from your phone.
      </p>
      <form class="hero-search" method="get" action="?r=catalogue" role="search">
        <input type="hidden" name="r" value="catalogue">
        <input type="search" name="q" maxlength="120" placeholder="What does your shop need?" aria-label="Search the wholesale catalogue">
        <button class="btn" type="submit">Search catalogue</button>
      </form>
      <div class="hero-actions">
        <a class="hero-text-link" href="?r=catalogue">Explore all products <span aria-hidden="true">&rarr;</span></a>
        <a class="hero-text-link" href="?r=register">Open a shop account</a>
      </div>
      <div class="premium-trust-row">
        <span><strong>' . $supplierCount . '</strong> verified ' . $supplierLabel . '</span>
        <span><strong>Supplier</strong> coordination</span>
        <span><strong>GHS</strong> checkout</span>
      </div>
    </div>
    <div class="premium-hero-visual">
      <div class="premium-hero-label">Built for busy retailers</div>
      <div class="hero-image-frame">
        <img class="dukivara-hero-image" src="assets/wholesale-hero.webp" alt="Rice, cooking oil and flour ready for wholesale delivery" width="1024" height="1024">
        <div class="hero-proof-card">
          <span class="hero-proof-kicker">Verified wholesale network</span>
          <strong>' . number_format($prodCount) . ' ' . $productLabel . ' ready to order</strong>
          <span>Approved suppliers &middot; Secure Paystack payments</span>
        </div>
      </div>
      <div class="premium-hero-bottom">
        <span>One account. Every fulfilment visible.</span>
        <a href="?r=register">Create a shop account &rarr;</a>
      </div>
    </div>
  </section>

  <section class="lp-steps-bar">
    <div class="lp-container lp-steps-row">
      <div class="lp-sbar-step">
        <div class="lp-sbar-num">01</div>
        <div>
          <strong>Browse</strong>
          <span>Search products from approved wholesalers across the marketplace.</span>
        </div>
      </div>
      <div class="lp-sbar-arrow">&rarr;</div>
      <div class="lp-sbar-step">
        <div class="lp-sbar-num">02</div>
        <div>
          <strong>Order &amp; pay</strong>
          <span>Checkout in one step. Pay securely with Paystack in GHS.</span>
        </div>
      </div>
      <div class="lp-sbar-arrow">&rarr;</div>
      <div class="lp-sbar-step">
        <div class="lp-sbar-num">03</div>
        <div>
          <strong>Confirm receipt</strong>
          <span>Coordinate collection or transport directly, then confirm each fulfilment.</span>
        </div>
      </div>
    </div>
  </section>

  <section class="lp-discovery lp-container" id="about">
    <div class="premium-section-heading"><div><span class="section-eyebrow">Curated for your business</span><h2>Shop wholesale, all in one place</h2>
      <p class="text-muted">Browse ' . number_format($prodCount) . ' active ' . $productLabel . ' from approved wholesalers.</p></div>
      <a class="btn secondary" href="?r=catalogue">View full catalogue &rarr;</a></div>';
            if ($homeCategories) {
                $body .= '<div class="lp-category-grid">';
                foreach ($homeCategories as $category) {
                    $initial = strtoupper(substr((string)$category['name'], 0, 1));
                    $categoryProducts = (int)$category['product_count'];
                    $body .= '<a class="lp-category-card" href="?r=catalogue&amp;cat=' . (int)$category['id'] . '">'
                        . '<span class="lp-category-mark" aria-hidden="true">' . h($initial) . '</span>'
                        . '<span class="lp-category-copy"><strong>' . h($category['name']) . '</strong>'
                        . '<span>' . $categoryProducts . ' ' . ($categoryProducts === 1 ? 'product' : 'products') . '</span></span>'
                        . '<span class="lp-category-arrow" aria-hidden="true">&rarr;</span></a>';
                }
                $body .= '</div>';
            }
            if ($popularProducts) {
                $body .= '<div class="premium-section-heading lp-section-heading"><div><span class="section-eyebrow">Retailer favourites</span><h2>Popular products</h2>'
                    . '<p class="text-muted">Ranked by completed and active order demand.</p></div>'
                    . '<a class="section-link" href="?r=catalogue">Shop all products &rarr;</a></div><div class="product-grid">';
                foreach ($popularProducts as $product) {
                    $body .= product_card_html($product, $u, ['state' => '', 'town' => '', 'area' => '', 'locked' => false]);
                }
                $body .= '</div>';
            }
            if ($recentProducts) {
                $body .= '<div class="premium-section-heading lp-section-heading"><div><span class="section-eyebrow">Fresh to the marketplace</span><h2>Recently listed</h2>'
                    . '<p class="text-muted">New additions from verified wholesalers.</p></div>'
                    . '<a class="section-link" href="?r=catalogue&amp;sort=newest">See new arrivals &rarr;</a></div><div class="product-grid">';
                foreach ($recentProducts as $product) {
                    $body .= product_card_html($product, $u, ['state' => '', 'town' => '', 'area' => '', 'locked' => false]);
                }
                $body .= '</div>';
            }
            if ($featuredSuppliers) {
                $body .= '<div class="lp-suppliers"><div class="premium-section-heading"><div><span class="section-eyebrow">Supply you can trust</span><h2>Approved wholesalers</h2>'
                    . '<p class="text-muted">Verified businesses with active product catalogues.</p></div></div><div class="lp-supplier-grid">';
                foreach ($featuredSuppliers as $supplier) {
                    $initial = strtoupper(substr((string)$supplier['business_name'], 0, 1));
                    $supplierProducts = (int)$supplier['product_count'];
                    $body .= '<div class="lp-supplier-card"><span class="lp-supplier-mark" aria-hidden="true">' . h($initial) . '</span>'
                        . '<span class="lp-supplier-copy"><strong>' . h($supplier['business_name']) . '</strong>'
                        . '<span>' . $supplierProducts . ' active ' . ($supplierProducts === 1 ? 'product' : 'products') . '</span></span>'
                        . '<span class="verified-label">Verified</span></div>';
                }
                $body .= '</div></div>';
            }
            $body .= '
  </section>

  <section class="lp-signup-section">
    <div class="lp-container lp-signup-grid">
      <div class="lp-signup-dark">
        <p class="lp-signup-label">For retailers</p>
        <h2>Stock up without<br>leaving your shop</h2>
        <p>Browse ' . $prodCount . ' wholesale products, place orders from your phone, and coordinate collection or transport directly with each supplier.</p>
        <a href="?r=register" class="lp-signup-btn lp-signup-btn-light">Create free shop account &rarr;</a>
      </div>
      <div class="lp-signup-light">
        <p class="lp-signup-label lp-signup-label-g">For wholesalers</p>
        <h2 class="text-ink">Reach more retailers<br>across Ghana</h2>
        <p class="text-muted">List your products, manage orders, receive secure Paystack payments, and grow your customer base digitally.</p>
        <a href="?r=wholesaler-register" class="lp-signup-btn lp-signup-btn-green">Apply as a wholesaler &rarr;</a>
      </div>
    </div>
  </section>

</div>
';
            page('DUKIVARA — Ghana Wholesale Marketplace', $body);
            break;

        /* =====================================================
           PUBLIC: register
           ===================================================== */
        case 'register':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $name             = trim($_POST['name'] ?? '');
                $phone            = PhoneNumber::normalizeGhana(trim($_POST['phone'] ?? ''));
                $email            = strtolower(trim($_POST['email'] ?? ''));
                $biz              = trim($_POST['business_name'] ?? '');
                $bizType          = trim($_POST['business_type'] ?? 'Retail shop');
                $state            = trim($_POST['state'] ?? '');
                $town             = trim($_POST['town'] ?? '');
                $area             = trim($_POST['area'] ?? '');
                $landmark         = trim($_POST['landmark'] ?? '');
                $password         = $_POST['password'] ?? '';
                $passwordConfirm  = $_POST['password_confirm'] ?? '';
                $ip               = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

                $errors = [];
                if ($name === '')    $errors[] = 'Your name is required.';
                if ($biz === '')     $errors[] = 'Business name is required.';
                if ($state === '')   $errors[] = 'State is required.';
                if ($town === '')    $errors[] = 'Town is required.';
                if ($area === '')    $errors[] = 'Area is required.';
                if (!PhoneNumber::isValidGhana($phone)) {
                    $errors[] = 'Enter a valid Ghana phone number (+233...).';
                } elseif (account_service()->phoneInUse($phone)) {
                    $errors[] = 'That phone number is already registered.';
                }
                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
                    $errors[] = 'Enter a valid email address. This will be your sign-in address.';
                } elseif (account_service()->emailInUse($email)) {
                    $errors[] = 'That email address is already registered.';
                }
                $passwordProblem = PasswordPolicy::problem($password);
                if ($passwordProblem !== null) $errors[] = $passwordProblem;
                if ($password !== $passwordConfirm) $errors[] = 'Passwords do not match.';
                if (!in_array($bizType, ['Retail shop','Kiosk','Restaurant','Small hotel'], true)) {
                    $bizType = 'Retail shop';
                }

                if ($errors) {
                    flash(implode(' ', $errors), 'error');
                    go('register');
                }

                try {
                    db()->prepare(
                        "INSERT INTO fp_users(role,name,phone,phone_e164,email,password_hash,business_name,business_type,
                         state,town,area,landmark,status)
                         VALUES('shop',?,?,?,?,?,?,?,?,?,?,?,'pending')"
                    )->execute([
                        $name, $phone, $phone, $email,
                        password_hash($password, PASSWORD_DEFAULT),
                        $biz, $bizType, $state, $town, $area, $landmark,
                    ]);
                } catch (PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                        flash('That phone number or email address is already registered.', 'error');
                        go('register');
                    }
                    throw $e;
                }
                $userId = (int)db()->lastInsertId();
                audit('shop_registered', 'user', $userId);
                $emailResult = contact_verification_service()->requestContactVerification($userId, $email, $ip);
                $verifyNote = $emailResult[0]
                    ? 'A verification link was sent to your email address.'
                    : 'Email verification is not available yet; an administrator can verify it.';
                flash('Registration submitted. Sign in with your email address and password. An administrator will verify your shop before checkout. ' . $verifyNote, 'success');
                go('login');
            }

            $body = '<div class="auth-wrap registration-wrap">'
                . '<div class="card registration-card">'
                . '<h1 id="registration-heading">Create your shop account</h1>'
                . '<p class="text-muted registration-lead">Your account will be pending verification. You can browse the catalogue while waiting. Use your email address to sign in.</p>'
                . '<form method="post" class="registration-form" aria-labelledby="registration-heading">' . csrf_field()
                . '<section class="registration-section" aria-labelledby="personal-information">'
                . '<h2 class="registration-section-heading" id="personal-information"><span class="registration-section-icon">' . registration_icon('user') . '</span>Personal Information</h2>'
                . '<div class="registration-grid registration-grid--personal">'
                . '<div class="registration-field"><label for="register-name">Your name <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('user') . '<input id="register-name" type="text" name="name" maxlength="120" placeholder="Enter your full name" required autocomplete="name"></div></div>'
                . '<div class="registration-field"><label for="register-phone">Phone number <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('phone') . '<input id="register-phone" type="tel" name="phone" maxlength="24" inputmode="tel" placeholder="+233XXXXXXXXX" required autocomplete="tel"></div></div>'
                . '<div class="registration-field registration-field--full"><label for="register-email">Email address <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('email') . '<input id="register-email" type="email" name="email" maxlength="254" inputmode="email" placeholder="Enter your email address" required autocomplete="email"></div></div>'
                . '</div></section>'
                . '<section class="registration-section" aria-labelledby="business-information">'
                . '<h2 class="registration-section-heading" id="business-information"><span class="registration-section-icon">' . registration_icon('store') . '</span>Business Information</h2>'
                . '<div class="registration-grid">'
                . '<div class="registration-field"><label for="register-business-name">Business name <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('store') . '<input id="register-business-name" type="text" name="business_name" maxlength="160" placeholder="Enter your business name" required autocomplete="organization"></div></div>'
                . '<div class="registration-field"><label for="register-business-type">Business type <span class="registration-required" aria-hidden="true">*</span></label><select id="register-business-type" name="business_type" required><option value="Retail shop">Retail shop</option><option value="Kiosk">Kiosk</option><option value="Restaurant">Restaurant</option><option value="Small hotel">Small hotel</option></select></div>'
                . '</div></section>'
                . '<section class="registration-section" aria-labelledby="business-location">'
                . '<h2 class="registration-section-heading" id="business-location"><span class="registration-section-icon">' . registration_icon('pin') . '</span>Business Location</h2>'
                . '<div class="registration-grid">'
                . '<div class="registration-field"><label for="register-state">State <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('pin') . '<input id="register-state" type="text" name="state" maxlength="100" placeholder="Enter state" required autocomplete="address-level1"></div></div>'
                . '<div class="registration-field"><label for="register-town">Town <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('pin') . '<input id="register-town" type="text" name="town" maxlength="100" placeholder="Enter town" required autocomplete="address-level2"></div></div>'
                . '<div class="registration-field"><label for="register-area">Area <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('pin') . '<input id="register-area" type="text" name="area" maxlength="120" placeholder="Enter area" required autocomplete="address-line3"></div></div>'
                . '<div class="registration-field"><label for="register-landmark">Landmark (optional)</label><div class="registration-control">' . registration_icon('pin') . '<input id="register-landmark" type="text" name="landmark" maxlength="255" placeholder="Enter a nearby landmark"></div></div>'
                . '</div></section>'
                . '<section class="registration-section" aria-labelledby="account-security">'
                . '<h2 class="registration-section-heading" id="account-security"><span class="registration-section-icon">' . registration_icon('lock') . '</span>Account Security</h2>'
                . '<div class="registration-grid registration-grid--security">'
                . '<div class="registration-field registration-field--full"><label for="register-password">Password <span class="registration-required" aria-hidden="true">*</span></label><div class="password-field registration-control">' . registration_icon('lock') . '<input id="register-password" type="password" name="password" minlength="8" maxlength="72" placeholder="Create a password" required autocomplete="new-password" aria-describedby="register-password-requirements" data-strength-target="register-password-strength"><button type="button" class="password-toggle" data-password-toggle="password" aria-controls="register-password" aria-pressed="false">Show</button></div>'
                . '<div class="password-strength" id="register-password-strength" aria-live="polite"><span class="password-strength-bar"><i></i></span><small class="registration-password-hint" id="register-password-requirements">' . registration_icon('info') . '<span data-password-hint-text>' . h(PasswordPolicy::requirements()) . '</span></small></div></div>'
                . '<div class="registration-field registration-field--full"><label for="register-password-confirm">Confirm password <span class="registration-required" aria-hidden="true">*</span></label><div class="password-field registration-control">' . registration_icon('lock') . '<input id="register-password-confirm" type="password" name="password_confirm" minlength="8" maxlength="72" placeholder="Re-enter your password" required autocomplete="new-password"><button type="button" class="password-toggle" data-password-toggle="password_confirm" aria-controls="register-password-confirm" aria-pressed="false">Show</button></div></div>'
                . '</div></section>'
                . '<button class="btn registration-submit w-100" type="submit">' . registration_icon('user-plus') . '<span>Create account</span></button>'
                . '</form>'
                . '<p class="text-muted registration-signin">Already have an account? <a href="?r=login">Sign in</a></p>'
                . '</div></div>';
            page('Register', $body);
            break;

        /* =====================================================
           PUBLIC: wholesaler registration
           ===================================================== */
        case 'wholesaler-register':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $applicationToken = $_POST['application_token'] ?? '';
                $expectedToken = $_SESSION['wholesaler_application_token'] ?? '';
                if (!is_string($applicationToken) || $expectedToken === ''
                    || !hash_equals($expectedToken, $applicationToken)) {
                    flash('This application session has expired or was already submitted. Please review the form and try again.', 'error');
                    go('wholesaler-register');
                }

                $name      = trim($_POST['name'] ?? '');
                $phone     = PhoneNumber::normalizeGhana(trim($_POST['phone'] ?? ''));
                $email     = strtolower(trim($_POST['email'] ?? ''));
                $bizName   = trim($_POST['business_name'] ?? '');
                $state     = trim($_POST['state'] ?? '');
                $town      = trim($_POST['town'] ?? '');
                $area      = trim($_POST['area'] ?? '');
                $landmark  = trim($_POST['landmark'] ?? '');
                $password  = $_POST['password'] ?? '';

                $errors = [];
                if ($name === '')    $errors[] = 'Your name is required.';
                if ($bizName === '') $errors[] = 'Business name is required.';
                if ($state === '')   $errors[] = 'State is required.';
                if ($town === '')    $errors[] = 'Town is required.';
                if ($area === '')    $errors[] = 'Area is required.';
                if (!PhoneNumber::isValidGhana($phone)) {
                    $errors[] = 'Enter a valid Ghana phone number (+233...).';
                }
                if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
                    $errors[] = 'Enter a valid email address. This will be your sign-in address.';
                }
                $passwordProblem = PasswordPolicy::problem($password);
                if ($passwordProblem !== null) {
                    $errors[] = $passwordProblem;
                }
                if (($_POST['consent'] ?? '') !== '1') {
                    $errors[] = 'You must agree to the application terms before submitting.';
                }
                $verificationFile = $_FILES['verification_document'] ?? null;
                if ($verificationFile !== null && !is_array($verificationFile)) {
                    $errors[] = 'Verification document upload is invalid.';
                }

                if (!$errors && account_service()->phoneInUse($phone)) {
                    $errors[] = 'That phone number is already registered.';
                }
                if (!$errors && account_service()->emailInUse($email)) {
                    $errors[] = 'That email address is already registered.';
                }

                if ($errors) {
                    flash(implode(' ', $errors), 'error');
                    go('wholesaler-register');
                }

                try {
                    $docPath = store_verification_document($verificationFile);
                } catch (RuntimeException $e) {
                    flash($e->getMessage(), 'error');
                    go('wholesaler-register');
                }

                try {
                    db()->prepare(
                        "INSERT INTO fp_users(role,name,phone,phone_e164,email,password_hash,business_name,state,town,area,
                         landmark,verification_document,status)
                         VALUES('wholesaler',?,?,?,?,?,?,?,?,?,?,?,'pending')"
                    )->execute([
                        $name, $phone, $phone, $email,
                        password_hash($password, PASSWORD_DEFAULT),
                        $bizName, $state, $town, $area, $landmark, $docPath,
                    ]);
                } catch (PDOException $e) {
                    discard_verification_document($docPath);
                    if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                        unset($_SESSION['wholesaler_application_token']);
                        flash('That phone number or email address is already registered.', 'error');
                        go('wholesaler-register');
                    }
                    throw $e;
                }

                unset($_SESSION['wholesaler_application_token']);
                $wholesalerId = (int)db()->lastInsertId();
                audit('wholesaler_registered', 'user', $wholesalerId);
                $emailResult = contact_verification_service()->requestContactVerification($wholesalerId, $email, $_SERVER['REMOTE_ADDR'] ?? 'unknown');
                flash('Application submitted. Sign in with your email address and password. '
                    . ($emailResult[0]
                        ? 'A verification link was sent to your email address. '
                        : 'Email verification is not available yet; an administrator can verify it. ')
                    . 'The DUKIVARA administrator will review your account.', 'success');
                go('login');
            }

            $_SESSION['wholesaler_application_token'] = bin2hex(random_bytes(32));
            $applicationToken = $_SESSION['wholesaler_application_token'];

            $body = '<div class="auth-wrap registration-wrap wholesaler-application-wrap">'
                . '<div class="card registration-card wholesaler-application-card">'
                . '<h1 id="wholesaler-application-heading">Apply as a wholesaler</h1>'
                . '<p class="text-muted registration-lead">Fill in your business details. Use your email address to sign in. Your account will be reviewed by the DUKIVARA administrator before activation.</p>'
                . '<form method="post" enctype="multipart/form-data" class="registration-form wholesaler-application-form" aria-labelledby="wholesaler-application-heading" data-pending="Submitting application...">' . csrf_field()
                . '<input type="hidden" name="application_token" value="' . h($applicationToken) . '">'
                . '<div class="wholesaler-application-columns"><div class="wholesaler-application-column">'
                . '<section class="registration-section" aria-labelledby="wholesaler-personal-information">'
                . '<h2 class="registration-section-heading" id="wholesaler-personal-information"><span class="registration-section-icon">' . registration_icon('user') . '</span>Personal Information</h2>'
                . '<div class="registration-grid registration-grid--personal">'
                . '<div class="registration-field"><label for="wholesaler-name">Your name <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('user') . '<input id="wholesaler-name" type="text" name="name" maxlength="120" placeholder="Enter your full name" required autocomplete="name"></div></div>'
                . '<div class="registration-field"><label for="wholesaler-phone">Phone number <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('phone') . '<input id="wholesaler-phone" type="tel" name="phone" maxlength="24" inputmode="tel" placeholder="+233XXXXXXXXX" required autocomplete="tel"></div></div>'
                . '<div class="registration-field registration-field--full"><label for="wholesaler-email">Email address <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('email') . '<input id="wholesaler-email" type="email" name="email" maxlength="254" inputmode="email" placeholder="Enter your email address" required autocomplete="email"></div></div>'
                . '</div></section>'
                . '<section class="registration-section" aria-labelledby="wholesaler-business-information">'
                . '<h2 class="registration-section-heading" id="wholesaler-business-information"><span class="registration-section-icon">' . registration_icon('store') . '</span>Business Information</h2>'
                . '<div class="registration-grid">'
                . '<div class="registration-field registration-field--full"><label for="wholesaler-business-name">Business name <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('store') . '<input id="wholesaler-business-name" type="text" name="business_name" maxlength="160" placeholder="Enter your business name" required autocomplete="organization"></div></div>'
                . '</div></section></div>'
                . '<div class="wholesaler-application-column">'
                . '<section class="registration-section" aria-labelledby="wholesaler-business-location">'
                . '<h2 class="registration-section-heading" id="wholesaler-business-location"><span class="registration-section-icon">' . registration_icon('pin') . '</span>Business Location</h2>'
                . '<div class="registration-grid">'
                . '<div class="registration-field"><label for="wholesaler-state">State <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('map') . '<input id="wholesaler-state" type="text" name="state" maxlength="100" placeholder="Enter state" required autocomplete="address-level1"></div></div>'
                . '<div class="registration-field"><label for="wholesaler-town">Town <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('building') . '<input id="wholesaler-town" type="text" name="town" maxlength="100" placeholder="Enter town" required autocomplete="address-level2"></div></div>'
                . '<div class="registration-field"><label for="wholesaler-area">Area <span class="registration-required" aria-hidden="true">*</span></label><div class="registration-control">' . registration_icon('pin') . '<input id="wholesaler-area" type="text" name="area" maxlength="120" placeholder="Enter area" required autocomplete="address-level3"></div></div>'
                . '<div class="registration-field"><label for="wholesaler-landmark">Landmark (optional)</label><div class="registration-control">' . registration_icon('home') . '<input id="wholesaler-landmark" type="text" name="landmark" maxlength="255" placeholder="Enter nearby landmark" autocomplete="address-line1"></div></div>'
                . '</div></section>'
                . '<section class="registration-section" aria-labelledby="wholesaler-account-security">'
                . '<h2 class="registration-section-heading" id="wholesaler-account-security"><span class="registration-section-icon">' . registration_icon('lock') . '</span>Account Security</h2>'
                . '<div class="registration-grid registration-grid--security">'
                . '<div class="registration-field registration-field--full"><label for="wholesaler-password">Password <span class="registration-required" aria-hidden="true">*</span></label><div class="password-field registration-control">' . registration_icon('lock') . '<input id="wholesaler-password" type="password" name="password" minlength="8" maxlength="72" placeholder="Create a password (minimum 8 characters)" required autocomplete="new-password" aria-describedby="wholesaler-password-requirements" data-strength-target="wholesaler-password-strength"><button type="button" class="password-toggle" data-password-toggle="password" aria-controls="wholesaler-password" aria-pressed="false">Show</button></div>'
                . '<div class="password-strength" id="wholesaler-password-strength" aria-live="polite"><span class="password-strength-bar"><i></i></span><small class="registration-password-hint" id="wholesaler-password-requirements">' . registration_icon('info') . '<span data-password-hint-text>' . h(PasswordPolicy::requirements()) . '</span></small></div></div>'
                . '</div></section></div></div>'
                . '<section class="registration-section" aria-labelledby="wholesaler-verification-document">'
                . '<h2 class="registration-section-heading" id="wholesaler-verification-document"><span class="registration-section-icon">' . registration_icon('file') . '</span>Verification Documents (Optional)</h2>'
                . '<div class="registration-field wholesaler-document-field"><label for="wholesaler-verification-file">Verification document (optional)</label>'
                . '<p class="wholesaler-document-help" id="wholesaler-document-help">Business licence, national ID or other supporting document &mdash; JPEG, JPG, PNG, WebP or PDF, max 5 MB per document.</p>'
                . '<div class="document-upload" data-document-upload>'
                . '<input class="document-upload-input" id="wholesaler-verification-file" type="file" name="verification_document" accept="image/jpeg,image/png,image/webp,application/pdf" aria-describedby="wholesaler-document-help wholesaler-document-error">'
                . '<label class="document-upload-label" for="wholesaler-verification-file">'
                . '<span class="document-upload-icon">' . registration_icon('cloud-upload') . '</span>'
                . '<span class="document-upload-title" data-document-upload-title>Choose a file to upload</span>'
                . '<span class="document-upload-subtitle" data-document-upload-subtitle>or drag and drop your document here</span>'
                . '</label>'
                . '<p class="document-upload-error" id="wholesaler-document-error" data-document-upload-error aria-live="polite" hidden></p>'
                . '</div></div></section>'
                . '<label class="wholesaler-consent" for="wholesaler-consent"><input id="wholesaler-consent" type="checkbox" name="consent" value="1" required><span>By applying, you agree to DUKIVARA storing your business information and sharing relevant contact details for order fulfilment.</span></label>'
                . '<button class="btn registration-submit wholesaler-submit w-100" type="submit">' . registration_icon('send') . '<span data-submit-label>Submit application</span></button>'
                . '</form>'
                . '<p class="text-muted registration-signin">Already have an account? <a href="?r=login">Sign in</a></p>'
                . '</div></div>';

            page('Apply as a wholesaler', $body);
            break;

        /* =====================================================
           PUBLIC: login
           ===================================================== */
        case 'login':
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $pass  = $_POST['password'] ?? '';
                $ip    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                $limiter = rate_limiter();

                if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    flash('Enter the email address registered to your account.', 'error');
                    go('login');
                }

                if ($limiter->tooMany('login', $email, $ip, 10, 15)) {
                    flash('Too many login attempts. Please wait 15 minutes and try again.', 'error');
                    go('login');
                }

                $found = account_service()->authenticate($email, $pass);
                if ($found) {
                    $limiter->clearIdentifier('login', $email);
                    session_regenerate_id(true);
                    $_SESSION['user'] = $found;
                    $_SESSION['auth_version'] = (int)($found['session_version'] ?? 1);
                    audit('login', 'user', (int)$found['id']);
                    // Merge the guest session cart into the retailer's DB cart.
                    if (($found['role'] ?? '') === 'shop' && ($found['status'] ?? '') === 'verified') {
                        GuestCheckoutService::mergeIntoShopCart((int)$found['id']);
                    } else {
                        GuestCheckoutService::clearCart();
                    }
                    $redirect = $_SESSION['post_login_redirect'] ?? 'dashboard';
                    unset($_SESSION['post_login_redirect']);
                    if (!is_string($redirect) || preg_match('/^[a-z-]+(?:&[a-z_=%-]+)*$/i', $redirect) !== 1) {
                        $redirect = 'dashboard';
                    }
                    go($redirect);
                }

                $limiter->record('login', $email, $ip, null);
                flash('Invalid credentials or account unavailable.', 'error');
                go('login');
            }

            // Capture the intended destination (guest gate / cart sign-in).
            $next = is_string($_GET['next'] ?? null) ? trim($_GET['next']) : '';
            if ($next !== '' && preg_match('/^[a-z-]+$/i', $next) === 1
                && in_array($next, ['checkout', 'cart', 'catalogue'], true)) {
                $_SESSION['post_login_redirect'] = $next;
            }

            $body = '<div class="auth-wrap signin-wrap">'
                . '<div class="card signin-card">'
                . '<div class="signin-brand"><img class="signin-logo" src="assets/dukivara-logo.png" alt="DUKIVARA" width="72" height="41"></div>'
                . '<h1 id="signin-heading">Welcome back</h1>'
                . '<p class="text-muted signin-lead">Sign in with the email address and password registered to your DUKIVARA account.</p>'
                . '<form method="post" class="signin-form" aria-labelledby="signin-heading" data-pending="Signing in...">' . csrf_field()
                . '<div class="form-group signin-field"><label for="login-email">Email address</label><div class="signin-control">' . registration_icon('email') . '<input id="login-email" class="signin-input" type="email" name="email" maxlength="254" required autofocus autocomplete="username" inputmode="email" placeholder="Enter your email address"></div></div>'
                . '<div class="form-group signin-field"><label for="login-password">Password</label><div class="password-field signin-control">' . registration_icon('lock') . '<input id="login-password" class="signin-input" type="password" name="password" placeholder="Enter your password" required autocomplete="current-password"><button type="button" class="password-toggle password-toggle--icon" data-password-toggle="password" data-password-toggle-icon aria-controls="login-password" aria-label="Show password" aria-pressed="false">' . registration_icon('eye') . registration_icon('eye-off') . '</button></div></div>'
                . '<button class="btn signin-submit w-100" type="submit">' . registration_icon('sign-in') . '<span data-submit-label>Sign in</span></button>'
                . '</form>'
                . '<div class="signin-links">'
                . '<p class="text-muted">No account? <a href="?r=register">Register your shop</a></p>'
                . '<p class="text-muted">Want to sell on DUKIVARA? <a href="?r=wholesaler-register">Apply as wholesaler</a></p>'
                . '</div>'
                . '</div></div>';
            page('Sign in', $body);
            break;

        /* =====================================================
           CONTACT VERIFICATION (all roles)
           ===================================================== */
        case 'verify-contact':
            if (!$u && !empty($_GET['token'])) {
                $_SESSION['post_login_redirect'] = 'verify-contact&token=' . rawurlencode((string)$_GET['token']);
                flash('Sign in to verify the email address for your account.', 'info');
                go('login');
            }
            $u = require_role(['shop', 'wholesaler', 'admin']);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $result = contact_verification_service()->verifyEmailContact((int)$u['id'], (string)($_POST['token'] ?? ''), $_SERVER['REMOTE_ADDR'] ?? 'unknown');
                if ($result[0]) {
                    $fresh = db()->prepare('SELECT * FROM fp_users WHERE id=?');
                    $fresh->execute([(int)$u['id']]);
                    $_SESSION['user'] = $fresh->fetch();
                    $_SESSION['auth_version'] = (int)($_SESSION['user']['session_version'] ?? 1);
                }
                flash($result[1], $result[0] ? 'success' : 'error');
                go('verify-contact');
            }

            $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
            $body = '<div class="heading"><h1>Verify your email</h1></div><div class="card">'
                . '<p class="text-muted">Verifying your email confirms your sign-in identity. Your current email stays active until the new one is confirmed.</p>'
                . '<form method="post" action="?r=verify-contact">' . csrf_field()
                . '<input type="hidden" name="token" value="' . h($token) . '">'
                . '<button class="btn w-100">Confirm email link</button></form>'
                . '<p class="mt-2"><a href="?r=profile">Back to profile</a></p></div>';
            page('Verify email', $body);
            break;

        /* =====================================================
           PUBLIC: logout
           ===================================================== */
        case 'logout':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                go('dashboard');
            }
            if ($u) {
                audit('logout', 'user', (int)$u['id']);
            }
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            go('home');
            break;

        /* =====================================================
           CHANGE PASSWORD
           ===================================================== */
        case 'change-password':
            $u = require_login();
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $newPass     = (string)($_POST['new_password'] ?? '');
                $confirmPass = (string)($_POST['confirm_password'] ?? '');
                if ($newPass !== $confirmPass) {
                    flash('Passwords do not match.', 'error');
                    go('change-password');
                }
                $result = account_service()->changePassword(
                    (int)$u['id'],
                    (string)($_POST['current_password'] ?? ''),
                    $newPass
                );
                if (!$result[0]) {
                    flash($result[1], 'error');
                    go('change-password');
                }
                session_regenerate_id(true);
                $_SESSION['user'] = $result[2];
                $_SESSION['auth_version'] = (int)($result[2]['session_version'] ?? 1);
                flash($result[1] . ' Other signed-in sessions have been invalidated.', 'success');
                go('dashboard');
            }
            $body = '<div class="auth-wrap">'
                . '<div class="card">'
                . '<h1>Change your password</h1>'
                . '<form method="post">' . csrf_field()
                . '<div class="form-group"><label for="current-password">Current password</label><div class="password-field"><input id="current-password" type="password" name="current_password" required autocomplete="current-password"><button type="button" class="password-toggle" data-password-toggle="current_password" aria-pressed="false">Show</button></div></div>'
                . '<div class="form-group"><label for="change-password">New password</label><div class="password-field"><input id="change-password" type="password" name="new_password" minlength="8" maxlength="72" required autocomplete="new-password" data-strength-target="change-password-strength"><button type="button" class="password-toggle" data-password-toggle="new_password" aria-pressed="false">Show</button></div>'
                . '<div class="password-strength" id="change-password-strength" aria-live="polite"><span class="password-strength-bar"><i></i></span><small>' . h(PasswordPolicy::requirements()) . '</small></div></div>'
                . '<div class="form-group"><label for="change-password-confirm">Confirm new password</label><div class="password-field"><input id="change-password-confirm" type="password" name="confirm_password" minlength="8" maxlength="72" required autocomplete="new-password"><button type="button" class="password-toggle" data-password-toggle="confirm_password" aria-pressed="false">Show</button></div></div>'
                . '<button class="btn w-100">Update password</button>'
                . '</form>'
                . '</div></div>';
            page('Change Password', $body);
            break;

        /* =====================================================
           DASHBOARD (role-aware)
           ===================================================== */
        case 'admin':
            require_role(['admin']);
            go('dashboard');

        case 'dashboard':
            $u = require_login();

            if ($u['role'] === 'shop') {
                $stm = db()->prepare(
                    "SELECT COUNT(DISTINCT COALESCE(NULLIF(TRIM(checkout_group),''),CONCAT('order:',id)))
                     FROM fp_orders WHERE shop_id=?"
                );
                $stm->execute([$u['id']]);
                $totalOrders = (int)$stm->fetchColumn();
                $recent = array_slice(OrderService::retailerOrders((int)$u['id']), 0, 5);

                $body = '<div class="heading"><h1>Hello, ' . h($u['name']) . '</h1>'
                    . '<div class="topbar-actions"><a class="btn" href="?r=catalogue">Browse catalogue</a>'
                    . '<a class="btn secondary" href="?r=cart">View cart</a></div></div>'
                    . '<div class="alert alert-info">Contact location: <strong>'
                    . h(implode(', ', array_filter([$u['area'], $u['town'], $u['state']])))
                    . '</strong> &middot; <a href="?r=profile">Update profile</a></div>';

                if ($u['status'] === 'pending') {
                    $body .= '<div class="alert alert-warning">Your shop is awaiting admin verification. You can browse but cannot checkout yet.</div>';
                }

                $body .= '<div class="stats">'
                    . '<div class="stat-card"><div class="stat-value">' . $totalOrders . '</div><div class="stat-label">Total orders</div></div>'
                    . '<div class="stat-card ' . ($u['status'] === 'verified' ? '' : 'amber') . '">'
                    . '<div class="stat-value">' . badge($u['status']) . '</div><div class="stat-label">Account status</div></div>'
                    . '</div>';

                if ($recent) {
                    $body .= '<div class="card"><div class="card-header"><h2>Recent orders</h2>'
                        . '<a href="?r=orders">View all</a></div>'
                        . '<div class="table-wrap"><table>'
                        . '<thead><tr><th>Order</th><th>Suppliers</th><th>Total</th><th>Status</th><th>Payment</th><th></th></tr></thead><tbody>';
                    foreach ($recent as $group) {
                        $body .= '<tr>'
                            . '<td class="order-num">' . h($group['order_number']) . '<div class="text-muted">' . (int)$group['fulfilment_count'] . ' fulfilment(s)</div></td>'
                            . '<td>' . (int)$group['fulfilment_count'] . '</td>'
                            . '<td>' . money($group['total']) . '</td>'
                            . '<td>' . badge($group['status']) . '</td>'
                            . '<td>' . badge($group['payment_status']) . '</td>'
                            . '<td><a href="?r=order-group&id=' . (int)$group['fulfilments'][0]['id'] . '" class="btn small secondary">View</a></td>'
                            . '</tr>';
                    }
                    $body .= '</tbody></table></div></div>';
                }

            } elseif ($u['role'] === 'wholesaler') {

                // Pending/rejected wholesalers see a holding page
                if ($u['status'] !== 'verified') {
                    $statusMsg = match($u['status']) {
                        'pending'   => '<div class="alert alert-warning"><strong>Application under review.</strong> Your wholesaler account is pending approval by the DUKIVARA administrator. You will be notified once approved.</div>',
                        'rejected'  => '<div class="alert alert-danger"><strong>Application not approved.</strong> Your wholesaler application was rejected. Contact the DUKIVARA administrator for details.</div>',
                        'suspended' => '<div class="alert alert-danger"><strong>Account suspended.</strong> Your account has been suspended. Contact the DUKIVARA administrator.</div>',
                        default     => '<div class="alert alert-warning">Your account is not active.</div>',
                    };
                    $body = '<div class="heading"><h1>Welcome, ' . h($u['name']) . '</h1></div>'
                        . $statusMsg
                        . '<div class="card"><p>Your business: <strong>' . h($u['business_name'] ?: 'Not set') . '</strong></p>'
                        . '<p>Application submitted: ' . h(substr($u['created_at'],0,10)) . '</p>'
                        . '<p class="text-muted">Need help? Email us or contact the DUKIVARA administrator.</p></div>';
                    page('Dashboard', $body);
                    break;
                }

                $stm = db()->prepare(
                    "SELECT COUNT(*) FROM fp_orders WHERE wholesaler_id=?
                     AND status IN ('confirmed','processing','ready_for_fulfilment','issue_reported','placed','packed')"
                );
                $stm->execute([$u['id']]);
                $activeOrders = (int)$stm->fetchColumn();

                $productCountStm = db()->prepare(
                    'SELECT COUNT(*) AS total,
                            COALESCE(SUM(active=1),0) AS active,
                            COALESCE(SUM(active=1 AND stock_qty BETWEEN 1 AND 9),0) AS low_stock,
                            COALESCE(SUM(active=1 AND stock_qty=0),0) AS out_of_stock
                     FROM fp_products WHERE wholesaler_id=?'
                );
                $productCountStm->execute([$u['id']]);
                $productCounts = $productCountStm->fetch();
                $lowStock = (int)$productCounts['low_stock'];
                $outOfStock = (int)$productCounts['out_of_stock'];
                $salesStm = db()->prepare(
                    "SELECT o.* FROM fp_orders o
                     WHERE o.wholesaler_id=? AND o.status<>'cancelled'
                       AND o.payment_status IN ('paid','partially_refunded')
                       AND YEAR(o.created_at)=YEAR(CURDATE()) AND MONTH(o.created_at)=MONTH(CURDATE())"
                );
                $salesStm->execute([$u['id']]);
                $monthlyGrossMinor = 0;
                $monthlyCommissionMinor = 0;
                foreach ($salesStm->fetchAll() as $salesOrder) {
                    $remainingMinor = CommissionService::moneyToMinor(
                        commission_service()->remainingProductAmount($salesOrder)
                    );
                    $commissionMinor = CommissionService::moneyToMinor((string)$salesOrder['commission_amount']);
                    $monthlyGrossMinor += $remainingMinor;
                    $monthlyCommissionMinor += max(0, min($remainingMinor, $commissionMinor));
                }
                $monthlySales = CommissionService::minorToMoney($monthlyGrossMinor);
                $monthlyCommission = CommissionService::minorToMoney($monthlyCommissionMinor);
                $monthlyNet = CommissionService::minorToMoney($monthlyGrossMinor - $monthlyCommissionMinor);

                $stm3 = db()->prepare(
                    "SELECT COUNT(*) FROM fp_paystack_transactions pt
                     WHERE pt.status IN ('initializing','pending')
                       AND EXISTS(SELECT 1 FROM fp_orders o
                                  WHERE o.checkout_group=pt.checkout_group AND o.wholesaler_id=?)"
                );
                $stm3->execute([$u['id']]);
                $pendingPay = (int)$stm3->fetchColumn();

                $stm5 = db()->prepare(
                    'SELECT o.*, u.business_name FROM fp_orders o
                     LEFT JOIN fp_users u ON u.id=o.shop_id
                     WHERE o.wholesaler_id=? ORDER BY o.created_at DESC LIMIT 5'
                );
                $stm5->execute([$u['id']]);
                $recent = $stm5->fetchAll();

                $body = '<div class="heading"><h1>' . h($u['business_name'] ?: $u['name']) . '</h1>'
                    . '<div class="topbar-actions">'
                    . '<a class="btn" href="?r=manage-orders">Manage orders</a>'
                    . '<a class="btn secondary" href="?r=products">Products</a>'
                    . '<a class="btn secondary" href="?r=reports">Reports</a>'
                    . '</div></div>';

                if ($lowStock > 0) {
                    $body .= '<div class="alert alert-warning">(!) ' . $lowStock . ' product(s) are low in stock (under 10 units). <a href="?r=products">Review products</a></div>';
                }
                if ($outOfStock > 0) {
                    $body .= '<div class="alert alert-danger">' . $outOfStock . ' active product(s) are out of stock. <a href="?r=products">Update inventory</a></div>';
                }

                $body .= '<div class="stats">'
                    . '<div class="stat-card amber"><div class="stat-value">' . $activeOrders . '</div><div class="stat-label">Orders to process</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $lowStock . '</div><div class="stat-label">Low stock items</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . $pendingPay . '</div><div class="stat-label">Pending payments</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($monthlySales) . '</div><div class="stat-label">Verified product sales this month</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($monthlyCommission) . '</div><div class="stat-label">DUKIVARA commission accrued</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($monthlyNet) . '</div><div class="stat-label">Net product earnings before payout</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . (int)$productCounts['active'] . ' / ' . (int)$productCounts['total'] . '</div><div class="stat-label">Active products</div></div>'
                    . '</div>';

                if ($recent) {
                    $body .= '<div class="card"><div class="card-header"><h2>Recent orders</h2>'
                        . '<a href="?r=manage-orders">View all</a></div>'
                        . '<div class="table-wrap"><table>'
                        . '<thead><tr><th>Order</th><th>Shop</th><th>Total</th><th>Status</th><th>Payment</th><th></th></tr></thead><tbody>';
                    foreach ($recent as $o) {
                        $body .= '<tr>'
                            . '<td class="order-num">' . h($o['order_number']) . '</td>'
                            . '<td>' . h($o['business_name']) . '</td>'
                            . '<td>' . money($o['total']) . '</td>'
                            . '<td>' . badge($o['status']) . '</td>'
                            . '<td>' . badge($o['payment_status']) . '</td>'
                            . '<td><a href="?r=order&id=' . (int)$o['id'] . '" class="btn small secondary">View</a></td>'
                            . '</tr>';
                    }
                    $body .= '</tbody></table></div></div>';
                }

            } else { // admin
                $stm = db()->query('SELECT COUNT(*) FROM fp_orders');
                $totalOrders = (int)$stm->fetchColumn();

                $adminSalesRows = db()->query(
                    "SELECT o.* FROM fp_orders o
                     WHERE o.status<>'cancelled'
                       AND o.payment_status IN ('paid','partially_refunded')"
                )->fetchAll();
                $adminGmvMinor = 0;
                $adminCommissionMinor = 0;
                foreach ($adminSalesRows as $salesOrder) {
                    $remainingMinor = CommissionService::moneyToMinor(
                        commission_service()->remainingProductAmount($salesOrder)
                    );
                    $commissionMinor = CommissionService::moneyToMinor((string)$salesOrder['commission_amount']);
                    $adminGmvMinor += $remainingMinor;
                    $adminCommissionMinor += max(0, min($remainingMinor, $commissionMinor));
                }
                $gmv = CommissionService::minorToMoney($adminGmvMinor);
                $commission = CommissionService::minorToMoney($adminCommissionMinor);
                $verifiedPaystackMinor = (int)db()->query(
                    "SELECT COALESCE(SUM(amount_minor),0) FROM fp_paystack_transactions WHERE status='success'"
                )->fetchColumn();
                $verifiedPaystackCharges = CommissionService::minorToMoney($verifiedPaystackMinor);
                $payoutTotals = db()->query(
                    "SELECT
                        COALESCE(SUM(CASE WHEN status='generated' THEN net_amount ELSE 0 END),0) AS generated_net,
                        COALESCE(SUM(CASE WHEN status='paid' THEN net_amount ELSE 0 END),0) AS paid_net
                     FROM fp_wholesaler_payouts"
                )->fetch();

                $stm4 = db()->query("SELECT COUNT(*) FROM fp_users WHERE role='shop'");
                $shopCount = (int)$stm4->fetchColumn();

                $stm5 = db()->query("SELECT COUNT(*) FROM fp_users WHERE role='shop' AND status='pending'");
                $pendingShops = (int)$stm5->fetchColumn();

                $pendingWholesalers = (int)db()->query(
                    "SELECT COUNT(*) FROM fp_users WHERE role='wholesaler' AND status='pending'"
                )->fetchColumn();
                $publicProducts = (int)db()->query(
                    "SELECT COUNT(*) FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                     WHERE p.active=1 AND w.role='wholesaler' AND w.status='verified'"
                )->fetchColumn();
                $openIssues = (int)db()->query(
                    "SELECT COUNT(*) FROM fp_orders WHERE status='issue_reported'"
                )->fetchColumn();

                $stm7 = db()->query(
                    "SELECT o.*, w.business_name wholesaler_name,
                            COALESCE(s.business_name, o.guest_name, 'Guest') AS shop_name
                     FROM fp_orders o
                     JOIN fp_users w ON w.id=o.wholesaler_id
                     LEFT JOIN fp_users s ON s.id=o.shop_id
                     ORDER BY o.created_at DESC LIMIT 5"
                );
                $recent = $stm7->fetchAll();

                $body = '<div class="heading"><h1>Platform Overview</h1>'
                    . '<div class="topbar-actions">'
                    . '<a class="btn" href="?r=admin-orders">All orders</a>'
                    . '<a class="btn secondary" href="?r=admin-disputes">Order issues</a>'
                    . '<a class="btn secondary" href="?r=admin-shops">Shops</a>'
                    . '</div></div>';

                if ($pendingShops > 0) {
                    $body .= '<div class="alert alert-warning">'
                        . $pendingShops . ' shop(s) awaiting verification. '
                        . '<a href="?r=admin-shops">Review now</a></div>';
                }
                if ($pendingWholesalers > 0) {
                    $body .= '<div class="alert alert-warning">'
                        . $pendingWholesalers . ' wholesaler application(s) awaiting review. '
                        . '<a href="?r=admin-wholesalers">Review applications</a></div>';
                }

                $body .= '<div class="stats">'
                    . '<div class="stat-card"><div class="stat-value">' . $totalOrders . '</div><div class="stat-label">Total orders</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($verifiedPaystackCharges) . '</div><div class="stat-label">Verified Paystack charges (gross)</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($gmv) . '</div><div class="stat-label">Verified product GMV</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($commission) . '</div><div class="stat-label">Commission earned (accrued)</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($payoutTotals['generated_net']) . '</div><div class="stat-label">Wholesaler payouts generated, unpaid</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($payoutTotals['paid_net']) . '</div><div class="stat-label">Wholesaler payouts paid</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . $shopCount . '</div><div class="stat-label">Registered shops</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . $publicProducts . '</div><div class="stat-label">Public catalogue products</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $pendingShops . '</div><div class="stat-label">Pending verification</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $pendingWholesalers . '</div><div class="stat-label">Pending wholesalers</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $openIssues . '</div><div class="stat-label">Open order issues</div></div>'
                    . '</div>';
                $body .= '<p class="text-muted">Verified Paystack charges are gross provider transactions, not evidence of funds settled to DUKIVARA. Commission is accrued from product sales; wholesaler payouts are separate and count as paid only when marked paid.</p>';

                if ($recent) {
                    $body .= '<div class="card"><div class="card-header"><h2>Recent orders</h2>'
                        . '<a href="?r=admin-orders">View all</a></div>'
                        . '<div class="table-wrap"><table>'
                        . '<thead><tr><th>Order</th><th>Shop</th><th>Wholesaler</th><th>Total</th><th>Status</th><th>Payment</th></tr></thead><tbody>';
                    foreach ($recent as $o) {
                        $body .= '<tr>'
                            . '<td class="order-num"><a href="?r=order&id=' . (int)$o['id'] . '">' . h($o['order_number']) . '</a></td>'
                            . '<td>' . h($o['shop_name']) . '</td>'
                            . '<td>' . h($o['wholesaler_name']) . '</td>'
                            . '<td>' . money($o['total']) . '</td>'
                            . '<td>' . badge($o['status']) . '</td>'
                            . '<td>' . badge($o['payment_status']) . '</td>'
                            . '</tr>';
                    }
                    $body .= '</tbody></table></div></div>';
                }
            }

            page('Dashboard', $body);
            break;

        /* =====================================================
           PUBLIC: catalogue
           ===================================================== */
        case 'catalogue':
            $location = ['state' => '', 'town' => '', 'area' => '', 'locked' => false];
            $filters = catalogue_filters();
            $q = $filters['q'];
            $brand = $filters['brand'];
            $cat = $filters['cat'];
            $sort = $filters['sort'];
            $pg   = max(1, (int)($_GET['pg'] ?? 1));
            $perPage = 20;

            $cats = db()->query("SELECT id, name FROM fp_categories WHERE active=1 ORDER BY name")->fetchAll();
            [$scopeSql, $scopeArgs] = public_product_scope($location);
            $filterSql = '';
            $filterArgs = [];

            if ($q !== '') {
                $terms = catalogue_search_terms($q);
                if (!$terms) {
                    $filterSql .= ' AND 1=0';
                } else {
                    $termSql = [];
                    foreach ($terms as $term) {
                        $termSql[] = '(' . catalogue_search_expression('p.name') . " LIKE ? ESCAPE '!'"
                            . ' OR ' . catalogue_search_expression('p.brand') . " LIKE ? ESCAPE '!'"
                            . ' OR ' . catalogue_search_expression('p.description') . " LIKE ? ESCAPE '!')";
                        $pattern = catalogue_like_pattern($term);
                        array_push($filterArgs, $pattern, $pattern, $pattern);
                    }
                    $filterSql .= ' AND ' . implode(' AND ', $termSql);
                }
            }
            if ($cat > 0) {
                $filterSql .= ' AND p.category_id=?';
                $filterArgs[] = $cat;
            }
            if ($brand !== '') {
                $filterSql .= ' AND p.brand=?';
                $filterArgs[] = $brand;
            }

            $countSql = "SELECT COUNT(*) FROM fp_products p
                JOIN fp_users w ON w.id=p.wholesaler_id
                WHERE $scopeSql $filterSql";
            $args = array_merge($scopeArgs, $filterArgs);
            $cntStmt = db()->prepare($countSql);
            $cntStmt->execute($args);
            $total = (int)$cntStmt->fetchColumn();

            [$offset, $pages, $pg] = paginate($total, $perPage, $pg);

            $orderBy = match($sort) {
                'name_desc'  => 'p.name DESC, p.id DESC',
                'price_asc'  => 'p.price ASC, p.id ASC',
                'price_desc' => 'p.price DESC, p.id ASC',
                'newest'     => 'p.id DESC',
                default      => 'p.name ASC, p.id ASC',
            };
            $sql = "SELECT p.*, w.business_name, c.name AS category_name
                FROM fp_products p
                JOIN fp_users w ON w.id=p.wholesaler_id
                LEFT JOIN fp_categories c ON c.id=p.category_id
                WHERE $scopeSql $filterSql";
            $sqlArgs = array_merge($scopeArgs, $filterArgs);
            $sql .= " ORDER BY $orderBy LIMIT $perPage OFFSET $offset";
            $stm = db()->prepare($sql);
            $stm->execute($sqlArgs);
            $products = $stm->fetchAll();

            $brandStmt = db()->prepare(
                "SELECT DISTINCT p.brand FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                 WHERE $scopeSql AND p.brand IS NOT NULL AND p.brand<>'' ORDER BY p.brand"
            );
            $brandStmt->execute($scopeArgs);
            $brands = $brandStmt->fetchAll(PDO::FETCH_COLUMN);

            $baseUrl = '?r=catalogue&' . http_build_query([
                'q' => $q,
                'cat' => $cat,
                'sort' => $sort,
                'brand' => $brand,
            ]);

            // Filter bar
            $body = '<main class="catalogue-page">';

            // Page header row: title + result count
            $body .= '<div class="cat-page-header">'
                . '<div>'
                . '<h1 class="cat-page-title">Wholesale Catalogue</h1>';
            if (!empty($location['locked'])) {
                $locationLabel = implode(', ', array_filter([
                    $location['area'], $location['town'], $location['state'],
                ]));
                $body .= '<p class="cat-page-sub">Products for your saved location'
                    . ($locationLabel !== '' ? ': <strong>' . h($locationLabel) . '</strong>' : '')
                    . '.</p>';
            } else {
                $body .= '<p class="cat-page-sub">Active products from approved Ghana wholesalers.</p>';
            }
            $body .= '</div>';
            if ($total > 0) {
                $body .= '<span class="cat-page-count"><strong>' . number_format($total) . '</strong> product' . ($total === 1 ? '' : 's') . '</span>';
            }
            $body .= '</div>';

            // Guest purchase note — slim pill
            if (!$u) {
                $body .= '<div class="cat-guest-note">'
                    . '<a href="?r=login">Sign in</a> or <a href="?r=register">register</a> to add products to your cart.'
                    . '</div>';
            }

            // Filter bar: search (hidden), category, brand, sort, actions — all one row
            $body .= '<form method="get" action="?r=catalogue" class="cat-filter-bar">'
                . '<input type="hidden" name="r" value="catalogue">'
                . ($q !== '' ? '<input type="hidden" name="q" value="' . h($q) . '">' : '')
                . '<div class="cat-filter-selects">'
                . '<select name="cat" aria-label="Category" class="cat-select">'
                . '<option value="0"' . ($cat === 0 ? ' selected' : '') . '>All categories</option>';
            foreach ($cats as $c) {
                $body .= '<option value="' . (int)$c['id'] . '"' . ($cat === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
            }
            $body .= '</select>'
                . '<select name="brand" aria-label="Brand" class="cat-select">'
                . '<option value=""' . ($brand === '' ? ' selected' : '') . '>All brands</option>';
            foreach ($brands as $brandOption) {
                $body .= '<option value="' . h($brandOption) . '"' . ($brand === $brandOption ? ' selected' : '') . '>' . h($brandOption) . '</option>';
            }
            $body .= '</select>'
                . '<select name="sort" aria-label="Sort by" class="cat-select">'
                . '<option value="name"' . ($sort === 'name' ? ' selected' : '') . '>Name A&ndash;Z</option>'
                . '<option value="name_desc"' . ($sort === 'name_desc' ? ' selected' : '') . '>Name Z&ndash;A</option>'
                . '<option value="price_asc"' . ($sort === 'price_asc' ? ' selected' : '') . '>Price &#8593;</option>'
                . '<option value="price_desc"' . ($sort === 'price_desc' ? ' selected' : '') . '>Price &#8595;</option>'
                . '<option value="newest"' . ($sort === 'newest' ? ' selected' : '') . '>Newest</option>'
                . '</select>'
                . '</div>'
                . '<div class="cat-filter-actions">'
                . '<button class="btn small" type="submit">Apply</button>'
                . '<a class="btn small secondary" href="?r=catalogue">Clear</a>'
                . '</div>'
                . '</form>';

            if (!$products) {
                $emptyMessage = $q !== ''
                    ? '<p>No products matching <strong>' . h($q) . '</strong> are available with the selected filters.</p>'
                    : '<p>No products are currently available with the selected filters.</p>';
                $body .= '<div class="empty-state"><div class="icon">&#9744;</div>'
                    . $emptyMessage
                    . '<a href="?r=catalogue" class="btn secondary">Clear filters</a></div>';
            } else {
                $body .= '<div class="product-grid">';
                foreach ($products as $p) {
                    $body .= product_card_html($p, $u, $location);
                }
                $body .= '</div>';
                $body .= pagination_links($pages, $pg, $baseUrl);
            }

            $body .= '</main>';
            page('Catalogue', $body);
            break;

        /* =====================================================
           PUBLIC: product detail
           ===================================================== */
        case 'product':
            $pid = (int)($_GET['id'] ?? 0);
            $location = [];
            [$scopeSql, $scopeArgs] = public_product_scope($location);
            $stm = db()->prepare(
                "SELECT p.*, w.business_name, c.name AS category_name
                 FROM fp_products p
                 JOIN fp_users w ON w.id=p.wholesaler_id
                 LEFT JOIN fp_categories c ON c.id=p.category_id
                 WHERE p.id=? AND $scopeSql"
            );
            $stm->execute(array_merge([$pid], $scopeArgs));
            $p = $stm->fetch();
            if (!$p) {
                http_response_code(404);
                page(
                    'Product unavailable',
                    '<div class="catalogue-page"><div class="empty-state">'
                    . '<h1>Product unavailable</h1>'
                    . '<p>This product is not listed or is not available from an approved wholesaler.</p>'
                    . '<a href="?r=catalogue" class="btn">Browse catalogue</a>'
                    . '</div></div>'
                );
                break;
            }

            if (!empty($p['category_id'])) {
                $relatedStm = db()->prepare(
                    "SELECT p.*, w.business_name, c.name AS category_name
                     FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                     LEFT JOIN fp_categories c ON c.id=p.category_id
                     WHERE p.category_id=? AND p.id<>? AND $scopeSql
                     ORDER BY p.id DESC LIMIT 4"
                );
                $relatedStm->execute(array_merge([(int)$p['category_id'], $pid], $scopeArgs));
                $related = $relatedStm->fetchAll();
            }

            $stockClass = $p['stock_qty'] <= 0 ? 'stock-out' : ($p['stock_qty'] < 10 ? 'stock-low' : 'stock-in');
            $stockLabel = $p['stock_qty'] <= 0 ? 'Out of stock' : ($p['stock_qty'] < 10 ? 'Low stock &mdash; ' . (int)$p['stock_qty'] . ' left' : (int)$p['stock_qty'] . ' in stock');
            $canAdd = $p['stock_qty'] >= (int)$p['min_order_qty'];

            $catalogueUrl = '?' . http_build_query(catalogue_url_params());
            $body = '<main class="catalogue-page pdp">'
                . '<nav class="pdp-breadcrumb" aria-label="Breadcrumb"><a href="' . h($catalogueUrl) . '">Catalogue</a>'
                . '<span class="pdp-sep" aria-hidden="true">/</span><span>' . h($p['category_name'] ?? 'General') . '</span>'
                . '<span class="pdp-sep" aria-hidden="true">/</span><span>' . h($p['name']) . '</span></nav>'
                . '<div class="pdp-grid">';
            if ($p['image']) {
                $body .= '<div class="pdp-media"><a href="uploads/' . h($p['image'])
                    . '" target="_blank" rel="noopener noreferrer" title="Enlarge image of ' . h($p['name']) . '">'
                    . '<img src="uploads/' . h($p['image']) . '" alt="' . h($p['name'])
                    . '" loading="lazy" decoding="async"></a></div>';
            } else {
                $body .= '<div class="pdp-media"><span class="product-image-placeholder">No product photo</span></div>';
            }
            $body .= '<div class="pdp-info">'
                . '<span class="pdp-cat">' . h($p['category_name'] ?? 'General') . '</span>'
                . '<h1 class="pdp-title">' . h($p['name']) . '</h1>'
                . '<div class="pdp-price">' . money($p['price']) . ' <small>/ ' . h($p['unit']) . '</small></div>'
                . '<span class="pdp-stock ' . $stockClass . '">' . $stockLabel . '</span>';
            if (!empty($p['description'])) {
                $body .= '<p class="pdp-description">' . nl2br(h((string)$p['description'])) . '</p>';
            }
            $body .= '<dl class="pdp-facts">';
            if ($p['brand']) {
                $body .= '<div><dt>Brand</dt><dd>' . h($p['brand']) . '</dd></div>';
            }
            $body .= '<div><dt>Minimum order</dt><dd>' . h($p['min_order_qty']) . ' ' . h($p['unit']) . '</dd></div>'
                . '<div><dt>Fulfilment</dt><dd>Supplier coordination</dd></div>'
                . '</dl>'
                . '<p class="pdp-supplier">Supplier: <strong>' . h($p['business_name']) . '</strong>'
                . '<span class="verified-label">Verified</span></p>'
                . '<div class="product-delivery"><strong>Collection and transport</strong>'
                . '<p class="text-muted">Arrange collection or transport directly with the supplier. DUKIVARA does not schedule delivery or charge delivery fees.</p></div>';
            if ($canAdd) {
                if (!$u) {
                    $body .= '<div class="alert alert-info">Buying as a guest? No account needed &mdash; '
                        . 'add to cart and checkout directly. '
                        . '<a href="?r=login">Sign in</a> to keep your order history.</div>';
                }
                if (!$u || ($u['role'] === 'shop' && $u['status'] === 'verified')) {
                    $body .= '<form method="post" action="?r=add" class="product-add-form pdp-buy">'
                        . csrf_field()
                        . '<input type="hidden" name="product_id" value="' . (int)$p['id'] . '">'
                        . '<label class="pdp-qty">Qty<input type="number" class="qty-input" name="qty" value="' . (int)$p['min_order_qty'] . '" min="' . (int)$p['min_order_qty'] . '" max="' . (int)$p['stock_qty'] . '"></label>'
                        . '<button class="btn large">Add to cart</button></form>';
                } elseif ($u['role'] === 'shop') {
                    $body .= '<div class="alert alert-warning">Your retailer account must be verified before you can purchase.</div>';
                } else {
                    $body .= '<div class="alert alert-info">Only verified retailer accounts can purchase products.</div>';
                }
            } else {
                $body .= '<div class="alert alert-warning">This product is currently out of stock.</div>';
            }
            $body .= '</div></div>';


            if ($related) {
                $body .= '<div class="heading lp-section-heading"><div><h2>Related products</h2></div></div><div class="product-grid">';
                foreach ($related as $relatedProduct) {
                    $body .= product_card_html($relatedProduct, $u, $location);
                }
                $body .= '</div>';
            }

            $body .= '</main>';
            page(h($p['name']), $body);
            break;

        /* =====================================================
           Add to cart
           ===================================================== */
        case 'add':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                go('catalogue');
            }
            if (!$u) {
                // GUEST: add to the session cart with full server-side validation.
                $pidRaw = $_POST['product_id'] ?? '';
                $qtyRaw = $_POST['qty'] ?? '1';
                if (!is_string($pidRaw) || !ctype_digit($pidRaw) || (int)$pidRaw < 1
                    || !is_string($qtyRaw) || !ctype_digit($qtyRaw) || (int)$qtyRaw < 1) {
                    flash('Enter a valid product and quantity.', 'error');
                    go('catalogue');
                }
                $error = GuestCheckoutService::addItem((int)$pidRaw, (int)$qtyRaw);
                if ($error !== '') {
                    flash($error, 'error');
                    $back = (int)$pidRaw;
                    go('product&id=' . $back);
                }
                flash('Added to your cart.', 'success');
                go('cart');
            }

            $u = require_role(['shop']);
            if ($u['status'] !== 'verified') {
                http_response_code(403);
                page(
                    'Retailer verification required',
                    '<div class="auth-wrap"><div class="card">'
                    . '<h1>Retailer verification required</h1>'
                    . '<p>Your retailer account must be verified before you can add products to a cart. You can continue browsing the catalogue while your account is reviewed.</p>'
                    . '<a class="btn" href="?r=catalogue">Browse catalogue</a>'
                    . '</div></div>'
                );
                break;
            }
            $pidRaw = $_POST['product_id'] ?? '';
            $qtyRaw = $_POST['qty'] ?? '';
            if (!is_string($pidRaw) || !ctype_digit($pidRaw) || (int)$pidRaw < 1
                || !is_string($qtyRaw) || !ctype_digit($qtyRaw) || (int)$qtyRaw < 1) {
                flash('Enter a valid product and quantity.', 'error');
                go('catalogue');
            }
            $pid = (int)$pidRaw;
            $qty = (int)$qtyRaw;

            $db = db();
            $db->beginTransaction();
            try {
                $shopLock = $db->prepare(
                    "SELECT id FROM fp_users WHERE id=? AND role='shop' AND status='verified' FOR UPDATE"
                );
                $shopLock->execute([$u['id']]);
                if (!$shopLock->fetchColumn()) {
                    throw new RuntimeException('Your retailer account is not verified for shopping.');
                }

                $cid = cart_id((int)$u['id']);
                $ex = $db->prepare(
                    'SELECT id, quantity FROM fp_cart_items WHERE cart_id=? AND product_id=? FOR UPDATE'
                );
                $ex->execute([$cid, $pid]);
                $row = $ex->fetch();

                $stm = $db->prepare(
                    "SELECT p.id,p.wholesaler_id,p.min_order_qty,p.stock_qty,p.name,p.active,
                            w.status AS wholesaler_status,w.role AS wholesaler_role
                     FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                     WHERE p.id=? FOR UPDATE"
                );
                $stm->execute([$pid]);
                $p = $stm->fetch();
                if (!$p || !(int)$p['active']
                    || $p['wholesaler_status'] !== 'verified'
                    || $p['wholesaler_role'] !== 'wholesaler') {
                    throw new RuntimeException('Product unavailable.');
                }

                $newQty = $row ? (int)$row['quantity'] + $qty : $qty;
                if ($newQty < (int)$p['min_order_qty']) {
                    throw new RuntimeException('Minimum order quantity for ' . $p['name'] . ' is ' . (int)$p['min_order_qty'] . '.');
                }
                if ($newQty > (int)$p['stock_qty']) {
                    throw new RuntimeException('Only ' . (int)$p['stock_qty'] . ' of ' . $p['name'] . ' are currently in stock.');
                }

                if ($row) {
                    $db->prepare('UPDATE fp_cart_items SET quantity=? WHERE id=?')
                        ->execute([$newQty, $row['id']]);
                } else {
                    $db->prepare('INSERT INTO fp_cart_items(cart_id, product_id, quantity) VALUES(?,?,?)')
                        ->execute([$cid, $pid, $qty]);
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                flash($e instanceof RuntimeException ? $e->getMessage() : 'Unable to add this product to your cart.', 'error');
                go('catalogue');
            }

            flash($p['name'] . ' added to your cart.', 'success');
            go('cart');
            break;

        /* =====================================================
           Retailer cart (guest session cart supported)
           ===================================================== */
        case 'cart':
            if (!$u) {
                // ── GUEST CART ─────────────────────────────────────
                $items = GuestCheckoutService::items();
                $body = '<div class="heading"><h1>Your cart</h1>';
                if ($items) {
                    $body .= '<a class="btn" href="?r=checkout">Proceed to checkout &rarr;</a>';
                }
                $body .= '</div>';

                if (!$items) {
                    $body .= '<div class="empty-state"><div class="icon">&#9633;</div>'
                        . '<p>Your cart is empty.</p>'
                        . '<a href="?r=catalogue" class="btn">Browse catalogue</a></div>';
                } else {
                    $groups = [];
                    foreach ($items as $it) {
                        $groups[(int)$it['wholesaler_id']][] = $it;
                    }
                    $grandTotal = 0.0;
                    $body .= '<div class="cart-layout"><div class="cart-items">';

                    foreach ($groups as $wid => $group) {
                        $sub = 0.0;
                        foreach ($group as $it) {
                            $sub += (float)$it['price'] * (int)$it['quantity'];
                        }
                        $grandTotal += $sub;
                        $groupTotal = $sub;

                        $body .= '<section class="cart-group">'
                            . '<div class="cart-group-head"><h2>' . h($group[0]['business_name']) . '</h2>'
                            . '<span class="text-muted">Transport arranged with supplier</span></div><ul class="cart-lines">';
                        foreach ($group as $it) {
                            $line = (float)$it['price'] * (int)$it['quantity'];
                            $meta = (($it['brand'] ?? '') !== '' ? $it['brand'] . ' · ' : '') . $it['unit'];
                            $body .= '<li class="cart-line">'
                                . '<div class="cart-line-media">';
                            if (!empty($it['image'])) {
                                $body .= '<a href="?r=product&amp;id=' . (int)$it['id'] . '">'
                                    . '<img src="uploads/' . h($it['image']) . '" alt="' . h($it['name']) . '" loading="lazy" decoding="async"></a>';
                            } else {
                                $body .= '<span class="product-image-placeholder">' . h($it['name']) . '</span>';
                            }
                            $body .= '</div><div class="cart-line-body">'
                                . '<a class="cart-line-name" href="?r=product&amp;id=' . (int)$it['id'] . '">' . h($it['name']) . '</a>'
                                . '<p class="cart-line-meta">' . h($meta) . ' &middot; ' . money($it['price']) . '</p>'
                                . '</div>'
                                . '<form class="cart-line-qty" method="post" action="?r=qty">'
                                . csrf_field()
                                . '<input type="hidden" name="product_id" value="' . (int)$it['id'] . '">'
                                . '<input type="number" name="quantity" value="' . (int)$it['quantity'] . '" min="' . (int)$it['min_order_qty'] . '" max="' . (int)$it['stock_qty'] . '" aria-label="Quantity for ' . h($it['name']) . '">'
                                . '<button class="btn small" type="submit">Update</button></form>'
                                . '<div class="cart-line-total">' . money($line) . '</div>'
                                . '<form method="post" action="?r=remove" class="cart-line-remove">'
                                . csrf_field()
                                . '<input type="hidden" name="product_id" value="' . (int)$it['id'] . '">'
                                . '<button class="btn small danger" type="submit" aria-label="Remove ' . h($it['name']) . ' from cart">Remove</button></form>'
                                . '</li>';
                        }
                        $body .= '</ul><div class="cart-group-foot">'
                            . '<span>Subtotal: <strong>' . money($sub) . '</strong></span>'
                            . '<span class="cart-group-total">Supplier total: <strong>' . money($groupTotal) . '</strong></span>'
                            . '</div></section>';
                    }

                    $body .= '</div><aside class="cart-summary"><h2>Order summary</h2>'
                        . '<dl class="cart-summary-list">'
                        . '<div><dt>Product subtotal</dt><dd>' . money($grandTotal) . '</dd></div>'
                        . '<div><dt>Delivery fee</dt><dd>' . money(0) . '</dd></div>'
                        . '<div class="cart-summary-total"><dt>Total</dt><dd>' . money($grandTotal) . '</dd></div>'
                        . '</dl>'
                        . '<a class="btn cart-checkout-btn" href="?r=checkout">Proceed to checkout &rarr;</a>'
                        . '<p class="cart-summary-note">Checking out as a guest? No account needed. '
                        . '<a href="?r=login&amp;next=checkout">Sign in</a> to keep your order history.</p>'
                        . '</aside></div>';
                }

                page('Cart', $body);
                break;
            }
            $u = require_verified_retailer();
            $stm = db()->prepare(
                'SELECT ci.id, ci.quantity,
                        p.id AS product_id, p.name, p.brand, p.image, p.price, p.unit, p.stock_qty, p.min_order_qty,
                        p.active AS product_active, w.status AS wholesaler_status, w.role AS wholesaler_role,
                        w.business_name, w.id AS wholesaler_id
                 FROM fp_cart_items ci
                 JOIN fp_carts c ON c.id=ci.cart_id
                 JOIN fp_products p ON p.id=ci.product_id
                 JOIN fp_users w ON w.id=p.wholesaler_id
                 WHERE c.shop_id=?
                 ORDER BY w.business_name, p.name'
            );
            $stm->execute([$u['id']]);
            $items = $stm->fetchAll();
            $allItemsAvailable = true;
            foreach ($items as $item) {
                if (!(int)$item['product_active']
                    || $item['wholesaler_status'] !== 'verified'
                    || $item['wholesaler_role'] !== 'wholesaler'
                    || (int)$item['stock_qty'] < (int)$item['quantity']
                    || (int)$item['quantity'] < (int)$item['min_order_qty']) {
                    $allItemsAvailable = false;
                }
            }

            $body = '<div class="heading"><h1>Your cart</h1>';
            if ($items && $allItemsAvailable) {
                $body .= '<a class="btn" href="?r=checkout">Proceed to checkout &rarr;</a>';
            }
            $body .= '</div>';
            if ($items && !$allItemsAvailable) {
                $body .= '<div class="alert alert-warning">Some cart items are no longer available or in stock. Remove them before checkout.</div>';
            }

            if (!$items) {
                $body .= '<div class="empty-state"><div class="icon">&#9633;</div>'
                    . '<p>Your cart is empty.</p>'
                    . '<a href="?r=catalogue" class="btn">Browse catalogue</a></div>';
            } else {
                $groups = [];
                foreach ($items as $it) {
                    $groups[$it['wholesaler_id']][] = $it;
                }
                $grandTotal = 0.0;
                $body .= '<div class="cart-layout"><div class="cart-items">';

                foreach ($groups as $wid => $group) {
                    $sub = 0.0;
                    foreach ($group as $it) {
                        $sub += (float)$it['price'] * (int)$it['quantity'];
                    }
                    $grandTotal += $sub;
                    $groupTotal = $sub;

                    $body .= '<section class="cart-group">'
                        . '<div class="cart-group-head"><h2>' . h($group[0]['business_name']) . '</h2>'
                        . '<span class="text-muted">Transport arranged with supplier</span></div><ul class="cart-lines">';
                    foreach ($group as $it) {
                        $line = (float)$it['price'] * (int)$it['quantity'];
                        $itemAvailable = (int)$it['product_active']
                            && $it['wholesaler_status'] === 'verified'
                            && $it['wholesaler_role'] === 'wholesaler'
                            && (int)$it['stock_qty'] >= (int)$it['quantity']
                            && (int)$it['quantity'] >= (int)$it['min_order_qty'];
                        $meta = ($it['brand'] !== '' ? $it['brand'] . ' · ' : '') . $it['unit'];
                        $body .= '<li class="cart-line' . ($itemAvailable ? '' : ' is-unavailable') . '">'
                            . '<div class="cart-line-media">';
                        if (!empty($it['image'])) {
                            $body .= '<a href="?r=product&amp;id=' . (int)$it['product_id'] . '">'
                                . '<img src="uploads/' . h($it['image']) . '" alt="' . h($it['name']) . '" loading="lazy" decoding="async"></a>';
                        } else {
                            $body .= '<span class="product-image-placeholder">' . h($it['name']) . '</span>';
                        }
                        $body .= '</div><div class="cart-line-body">'
                            . '<a class="cart-line-name" href="?r=product&amp;id=' . (int)$it['product_id'] . '">' . h($it['name']) . '</a>'
                            . '<p class="cart-line-meta">' . h($meta) . ' &middot; ' . money($it['price']) . '</p>'
                            . (!$itemAvailable ? '<div class="stock-out">Unavailable for purchase</div>' : '')
                            . '</div>';
                        if ($itemAvailable) {
                            $body .= '<form class="cart-line-qty" method="post" action="?r=qty">'
                                . csrf_field()
                                . '<input type="hidden" name="cart_item_id" value="' . (int)$it['id'] . '">'
                                . '<input type="number" name="quantity" value="' . (int)$it['quantity'] . '" min="' . (int)$it['min_order_qty'] . '" max="' . (int)$it['stock_qty'] . '" aria-label="Quantity for ' . h($it['name']) . '">'
                                . '<button class="btn small" type="submit">Update</button></form>';
                        } else {
                            $body .= '<div class="cart-line-qty-static"><span class="cart-line-qty-label">Qty</span> ' . (int)$it['quantity'] . '</div>';
                        }
                        $body .= '<div class="cart-line-total">' . money($line) . '</div>'
                            . '<form method="post" action="?r=remove" class="cart-line-remove">'
                            . csrf_field()
                            . '<input type="hidden" name="cart_item_id" value="' . (int)$it['id'] . '">'
                            . '<button class="btn small danger" type="submit" aria-label="Remove ' . h($it['name']) . ' from cart">Remove</button></form>'
                            . '</li>';
                    }
                    $body .= '</ul><div class="cart-group-foot">'
                        . '<span>Subtotal: <strong>' . money($sub) . '</strong></span>'
                        . '<span class="cart-group-total">Supplier total: <strong>' . money($groupTotal) . '</strong></span>'
                        . '</div></section>';
                }

                $body .= '</div><aside class="cart-summary"><h2>Order summary</h2>'
                    . '<dl class="cart-summary-list">'
                    . '<div><dt>Product subtotal</dt><dd>' . money($grandTotal) . '</dd></div>'
                    . '<div><dt>Delivery fee</dt><dd>' . money(0) . '</dd></div>'
                    . '<div class="cart-summary-total"><dt>Total</dt><dd>' . money($grandTotal) . '</dd></div>'
                    . '</dl>';
                if ($allItemsAvailable) {
                    $body .= '<a class="btn cart-checkout-btn" href="?r=checkout">Proceed to checkout &rarr;</a>';
                }
                $body .= '<p class="cart-summary-note">Collection, transport and delivery are arranged directly with each supplier outside DUKIVARA.</p>'
                    . '</aside></div>';
            }

            page('Cart', $body);
            break;

        /* =====================================================
           SHOP: update cart quantity
           ===================================================== */
        case 'qty':
            if (!$u) {
                // GUEST: update session cart quantity (validated on the server).
                if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                    $pidRaw = $_POST['product_id'] ?? '';
                    $qtyRaw = $_POST['quantity'] ?? '';
                    if (!is_string($pidRaw) || !ctype_digit($pidRaw) || (int)$pidRaw < 1
                        || !is_string($qtyRaw) || !ctype_digit($qtyRaw)) {
                        flash('Enter a valid product and quantity.', 'error');
                        go('cart');
                    }
                    $error = GuestCheckoutService::updateQty((int)$pidRaw, (int)$qtyRaw);
                    if ($error !== '') {
                        flash($error, 'warning');
                    }
                }
                go('cart');
            }
            $u = require_verified_retailer();
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $itemIdRaw = $_POST['cart_item_id'] ?? '';
                $qtyRaw = $_POST['quantity'] ?? '';
                if (!is_string($itemIdRaw) || !ctype_digit($itemIdRaw) || (int)$itemIdRaw < 1
                    || !is_string($qtyRaw) || !ctype_digit($qtyRaw) || (int)$qtyRaw < 1) {
                    flash('Enter a valid cart item and quantity.', 'error');
                    go('cart');
                }
                $itemId = (int)$itemIdRaw;
                $qty = (int)$qtyRaw;
                $db = db();
                $db->beginTransaction();
                try {
                    $shopLock = $db->prepare(
                        "SELECT id FROM fp_users WHERE id=? AND role='shop' AND status='verified' FOR UPDATE"
                    );
                    $shopLock->execute([$u['id']]);
                    if (!$shopLock->fetchColumn()) {
                        throw new RuntimeException('Your retailer account is not verified for shopping.');
                    }

                    $itemStmt = $db->prepare(
                        "SELECT ci.id,ci.cart_id,p.name,p.stock_qty,p.min_order_qty,p.active,p.wholesaler_id,
                                w.status AS wholesaler_status,w.role AS wholesaler_role
                         FROM fp_cart_items ci
                         JOIN fp_carts c ON c.id=ci.cart_id
                         JOIN fp_products p ON p.id=ci.product_id
                         JOIN fp_users w ON w.id=p.wholesaler_id
                         WHERE ci.id=? AND c.shop_id=? FOR UPDATE"
                    );
                    $itemStmt->execute([$itemId, $u['id']]);
                    $item = $itemStmt->fetch();
                    if (!$item || !(int)$item['active']
                        || $item['wholesaler_status'] !== 'verified'
                        || $item['wholesaler_role'] !== 'wholesaler') {
                        throw new RuntimeException('Cart item not found or no longer available.');
                    }

                    if ($qty < (int)$item['min_order_qty']) {
                        throw new RuntimeException('Minimum order quantity for ' . $item['name'] . ' is ' . (int)$item['min_order_qty'] . '.');
                    }
                    if ($qty > (int)$item['stock_qty']) {
                        throw new RuntimeException('Only ' . (int)$item['stock_qty'] . ' of ' . $item['name'] . ' are currently in stock.');
                    }

                    $db->prepare('UPDATE fp_cart_items SET quantity=? WHERE id=? AND cart_id=?')
                        ->execute([$qty, $itemId, (int)$item['cart_id']]);
                    $db->commit();
                    flash('Cart quantity updated.', 'success');
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    flash($e instanceof RuntimeException ? $e->getMessage() : 'Unable to update this cart item.', 'error');
                }
            }
            go('cart');
            break;

        /* =====================================================
           SHOP: remove cart item
           ===================================================== */
        case 'remove':
            if (!$u) {
                // GUEST: remove from session cart.
                if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                    $pidRaw = $_POST['product_id'] ?? '';
                    if (is_string($pidRaw) && ctype_digit($pidRaw) && (int)$pidRaw > 0) {
                        GuestCheckoutService::removeItem((int)$pidRaw);
                    }
                }
                go('cart');
            }
            $u = require_verified_retailer();
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $itemIdRaw = $_POST['cart_item_id'] ?? '';
                if (!is_string($itemIdRaw) || !ctype_digit($itemIdRaw) || (int)$itemIdRaw < 1) {
                    flash('Choose a valid cart item to remove.', 'error');
                    go('cart');
                }
                db()->prepare(
                    'DELETE ci FROM fp_cart_items ci
                     JOIN fp_carts c ON c.id=ci.cart_id
                     WHERE ci.id=? AND c.shop_id=?'
                )->execute([(int)$itemIdRaw, $u['id']]);
            }
            go('cart');
            break;


        /* =====================================================
           SHOP: checkout (guests get the options gate)
           ===================================================== */
        case 'checkout':
            if (!$u) {
                // ── GUEST CHECKOUT GATE ────────────────────────────
                if (!GuestCheckoutService::cartCount()) {
                    flash('Your cart is empty.', 'error');
                    go('catalogue');
                }
                $body = '<div class="co-gate">'
                    . '<div class="co-gate-header">'
                    . '<div class="co-gate-icon">&#9633;</div>'
                    . '<h1 class="co-gate-title">How would you like to checkout?</h1>'
                    . '<p class="co-gate-sub">Your cart is ready (' . GuestCheckoutService::cartCount() . ' item(s)). Choose how to complete your order.</p>'
                    . '</div>'
                    . '<div class="co-gate-cards">'
                    . '<a href="?r=guest-checkout" class="co-gate-card co-gate-card--guest">'
                    . '<div class="co-gate-card-badge">Fastest</div>'
                    . '<div class="co-gate-card-icon co-gate-card-icon--guest">&#9654;</div>'
                    . '<h2>Continue as guest</h2>'
                    . '<p>No account needed. Enter your contact details and pay securely with Paystack.</p>'
                    . '<span class="co-gate-card-cta">Guest checkout &rarr;</span>'
                    . '</a>'
                    . '<div class="co-gate-card co-gate-card--account">'
                    . '<div class="co-gate-card-icon co-gate-card-icon--account">&#9786;</div>'
                    . '<h2>Sign in or register</h2>'
                    . '<p>Track your orders, keep your purchase history and unlock retailer features.</p>'
                    . '<div class="co-gate-card-actions">'
                    . '<a href="?r=login&amp;next=checkout" class="btn w-100">Sign in</a>'
                    . '<a href="?r=register" class="btn secondary w-100">Create account</a>'
                    . '</div>'
                    . '</div>'
                    . '</div>'
                    . '<div class="co-gate-back"><a href="?r=cart">&larr; Back to cart</a></div>'
                    . '</div>';
                page('Checkout', $body);
                break;
            }
            $u = require_verified_retailer();
            $paystackEmailError = '';
            try {
                PaystackService::assertCustomerEmail((string)($u['email'] ?? ''));
            } catch (RuntimeException $e) {
                $paystackEmailError = $e->getMessage();
            }

            // Load cart items
            $stm = db()->prepare(
                'SELECT ci.quantity, p.*, w.business_name, w.status AS wholesaler_status, w.role AS wholesaler_role
                 FROM fp_cart_items ci
                 JOIN fp_carts c ON c.id=ci.cart_id
                 JOIN fp_products p ON p.id=ci.product_id
                 JOIN fp_users w ON w.id=p.wholesaler_id
                 WHERE c.shop_id=?'
            );
            $stm->execute([$u['id']]);
            $cartItems = $stm->fetchAll();

            if (!$cartItems) {
                flash('Your cart is empty.', 'error');
                go('cart');
            }

            $cartAvailable = true;
            foreach ($cartItems as $item) {
                if (!(int)$item['active']
                    || $item['wholesaler_status'] !== 'verified'
                    || $item['wholesaler_role'] !== 'wholesaler'
                    || (int)$item['stock_qty'] < (int)$item['quantity']
                    || (int)$item['quantity'] < (int)$item['min_order_qty']) {
                    $cartAvailable = false;
                }
            }
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$cartAvailable) {
                flash('One or more cart items are no longer available for purchase. Review your cart and try again.', 'error');
                go('cart');
            }

            // Group by wholesaler
            $groups = [];
            foreach ($cartItems as $it) {
                $groups[(int)$it['wholesaler_id']][] = $it;
            }

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $method    = $_POST['payment_method'] ?? 'paystack';
                $phoneInput = trim($_POST['contact_phone'] ?? '');
                $phone = PhoneNumber::normalizeRetailer($phoneInput);
                $notes     = trim($_POST['notes'] ?? '');

                $errors = $paystackEmailError !== '' ? [$paystackEmailError] : [];
                if ($method !== 'paystack') {
                    $errors[] = 'Paystack is the only available payment method.';
                }
                if ($phoneInput === '' || !PhoneNumber::isValidRetailer($phoneInput)) {
                    $errors[] = 'Enter a valid Ghana contact phone (+233...).';
                }

                if ($errors) {
                    flash(implode(' ', $errors), 'error');
                    go('checkout');
                }

                $checkoutGroup = bin2hex(random_bytes(16));
                $firstOrderId = null;

                try {
                    $db = db();
                    $db->beginTransaction();

                    // Recheck account eligibility under lock to prevent a stale session from checking out.
                    $shopLock = $db->prepare(
                        'SELECT role, status, state, town, area FROM fp_users WHERE id=? FOR UPDATE'
                    );
                    $shopLock->execute([$u['id']]);
                    $lockedShop = $shopLock->fetch();
                    if (!$lockedShop
                        || $lockedShop['role'] !== 'shop'
                        || $lockedShop['status'] !== 'verified') {
                        throw new RuntimeException('Your retailer account is not verified for checkout.');
                    }
                    $u['state'] = (string)$lockedShop['state'];
                    $u['town'] = (string)$lockedShop['town'];
                    $u['area'] = (string)$lockedShop['area'];

                    $stm = db()->prepare(
                        'SELECT ci.quantity, p.*, w.business_name, w.status AS wholesaler_status, w.role AS wholesaler_role
                         FROM fp_cart_items ci
                         JOIN fp_carts c ON c.id=ci.cart_id
                         JOIN fp_products p ON p.id=ci.product_id
                         JOIN fp_users w ON w.id=p.wholesaler_id
                         WHERE c.shop_id=? FOR UPDATE'
                    );
                    $stm->execute([$u['id']]);
                    $cartItems = $stm->fetchAll();
                    if (!$cartItems) {
                        throw new RuntimeException('Your cart is empty.');
                    }
                    $groups = [];
                    foreach ($cartItems as $it) {
                        if (!(int)$it['active']
                            || $it['wholesaler_status'] !== 'verified'
                            || $it['wholesaler_role'] !== 'wholesaler'
                            || (int)$it['stock_qty'] < (int)$it['quantity']
                            || (int)$it['quantity'] < (int)$it['min_order_qty']) {
                            throw new RuntimeException('One or more cart items are no longer available. Review your cart and try again.');
                        }
                        $groups[(int)$it['wholesaler_id']][] = $it;
                    }

                    // Sort products for deterministic lock order
                    foreach ($groups as &$grp) {
                        usort($grp, fn($a,$b) => (int)$a['id'] <=> (int)$b['id']);
                    }
                    unset($grp);

                    foreach ($groups as $wid => $group) {
                        $subtotal = 0.0;
                        $freshItems = [];

                        foreach ($group as $it) {
                            $lock = $db->prepare(
                                'SELECT p.*, w.status AS w_status, w.role AS w_role
                                 FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                                 WHERE p.id=? FOR UPDATE'
                            );
                            $lock->execute([$it['id']]);
                            $fresh = $lock->fetch();

                            if (!$fresh
                                || !(int)$fresh['active']
                                || $fresh['w_status'] !== 'verified'
                                || $fresh['w_role'] !== 'wholesaler'
                                || (int)$fresh['wholesaler_id'] !== $wid
                                || (int)$fresh['stock_qty'] < (int)$it['quantity']
                                || (int)$it['quantity'] < (int)$fresh['min_order_qty']) {
                                throw new RuntimeException(
                                    'Insufficient stock or product unavailable: ' . ($fresh['name'] ?? 'unknown') . '. No orders were placed.'
                                );
                            }
                            $subtotal += (float)$fresh['price'] * (int)$it['quantity'];
                            $freshItems[] = ['fresh' => $fresh, 'qty' => (int)$it['quantity']];
                        }

                        $deliveryFee = 0.0;
                        $total = $subtotal;

                        $commission = round($subtotal * CommissionService::RATE / 100, 2);
                        $payStatus = 'initializing';
                        $orderNum  = 'DK-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

                        // Insert order
                        $db->prepare(
                            'INSERT INTO fp_orders(
                                checkout_group, order_number, shop_id, wholesaler_id,
                                subtotal, delivery_fee, total, commission_amount,
                                state, town, area,
                                contact_phone, status, payment_method, payment_status, notes
                            ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,\'placed\',?,?,?)'
                        )->execute([
                            $checkoutGroup, $orderNum, $u['id'], $wid,
                            $subtotal, $deliveryFee, $total, $commission,
                            $u['state'], $u['town'], $u['area'],
                            $phone, $method, $payStatus, $notes,
                        ]);
                        $oid = (int)$db->lastInsertId();
                        $firstOrderId ??= $oid;

                        // Order items + stock deduction
                        foreach ($freshItems as $fi) {
                            $f   = $fi['fresh'];
                            $qty = $fi['qty'];
                            $db->prepare(
                                'INSERT INTO fp_order_items(order_id,product_id,product_name,unit,unit_price,quantity,line_total)
                                 VALUES(?,?,?,?,?,?,?)'
                            )->execute([$oid, $f['id'], $f['name'], $f['unit'], $f['price'], $qty, $f['price'] * $qty]);

                            $db->prepare('UPDATE fp_products SET stock_qty=stock_qty-? WHERE id=?')
                                ->execute([$qty, $f['id']]);

                            $db->prepare(
                                "INSERT INTO fp_inventory_movements(
                                    product_id,wholesaler_id,movement_type,quantity_change,stock_after,note,created_by)
                                 SELECT id,wholesaler_id,'sale',-?,stock_qty,?,? FROM fp_products WHERE id=?"
                            )->execute([$qty, 'Sale &mdash; order ' . $orderNum, $u['id'], $f['id']]);
                        }

                        // Status history
                        $db->prepare(
                            'INSERT INTO fp_order_status_history(order_id,changed_by,new_status,reason) VALUES(?,?,\'placed\',\'Order placed by shop\')'
                        )->execute([$oid, $u['id']]);
                    }

                    // Clear cart
                    $db->prepare(
                        'DELETE ci FROM fp_cart_items ci JOIN fp_carts c ON c.id=ci.cart_id WHERE c.shop_id=?'
                    )->execute([$u['id']]);

                    $db->commit();

                    // Notify wholesalers
                    try {
                        $placed = db()->prepare(
                            'SELECT id, wholesaler_id, order_number FROM fp_orders WHERE checkout_group=?'
                        );
                        $placed->execute([$checkoutGroup]);
                        foreach ($placed as $po) {
                            notify_user(
                                (int)$po['wholesaler_id'],
                                'New order received',
                                'Order ' . $po['order_number'] . ' is awaiting payment.',
                                '?r=manage-orders'
                            );
                        }
                    } catch (Throwable $notificationError) {
                        error_log('Order notification/audit failed for checkout ' . $checkoutGroup . ': ' . $notificationError->getMessage());
                    }
                    try {
                        audit('checkout', 'order', null, $checkoutGroup);
                    } catch (Throwable $auditError) {
                        error_log('Order audit failed for checkout ' . $checkoutGroup . ': ' . $auditError->getMessage());
                    }

                    try {
                        $checkoutUrl = PaystackService::startCheckout(
                            $checkoutGroup,
                            (int)$u['id'],
                            (string)$u['email']
                        );
                    } catch (Throwable $paymentError) {
                        error_log('Paystack checkout failed for ' . $checkoutGroup . ': ' . $paymentError->getMessage());
                        flash('Your order was placed, but Paystack checkout could not start. Open the order to retry payment.', 'warning');
                        go('order&id=' . (int)$firstOrderId);
                    }

                    header('Location: ' . $checkoutUrl);
                    exit;

                } catch (Throwable $e) {
                    if (db()->inTransaction()) db()->rollBack();
                    flash($e instanceof RuntimeException ? $e->getMessage() : 'Checkout failed. Please try again.', 'error');
                    go('checkout');
                }
            }

            // GET: show checkout form with preview
            $body = '<div class="heading"><h1>Checkout</h1><a href="?r=cart" class="btn secondary">&larr; Back to cart</a></div>';

            // Order preview per wholesaler
            $body .= '<div class="card mb-2"><div class="card-header"><h2>Order summary</h2></div>';
            $allOk = $cartAvailable;
            $checkoutSubtotal = 0.0;
            foreach ($groups as $wid => $group) {
                $sub = 0.0;
                foreach ($group as $it) { $sub += (float)$it['price'] * (int)$it['quantity']; }
                $checkoutSubtotal += $sub;

                $body .= '<div class="checkout-section">';
                $body .= '<strong>' . h($group[0]['business_name']) . '</strong>';
                foreach ($group as $it) {
                    if (!(int)$it['active']
                        || $it['wholesaler_status'] !== 'verified'
                        || $it['wholesaler_role'] !== 'wholesaler'
                        || (int)$it['stock_qty'] < (int)$it['quantity']
                        || (int)$it['quantity'] < (int)$it['min_order_qty']) {
                        $body .= ' <span class="badge badge-red">Product unavailable</span>';
                        $allOk = false;
                        break;
                    }
                }
                $body .= '<div class="table-wrap mt-1"><table><thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Line</th></tr></thead><tbody>';
                foreach ($group as $it) {
                    $body .= '<tr><td><div class="cart-product">';
                    if (!empty($it['image'])) {
                        $body .= '<img src="uploads/' . h($it['image']) . '" alt="" loading="lazy" decoding="async">';
                    }
                    $body .= '<span>' . h($it['name']) . '</span></div></td><td>' . (int)$it['quantity'] . '</td>'
                        . '<td>' . money($it['price']) . '</td><td>' . money((float)$it['price'] * (int)$it['quantity']) . '</td></tr>';
                }
                $body .= '</tbody></table></div>';
                $body .= '<div class="text-right mt-1">'
                    . 'Subtotal: <strong>' . money($sub) . '</strong><br>'
                    . 'Delivery fee: <strong>' . money(0) . '</strong><br>'
                    . 'Supplier total: <strong>' . money($sub) . '</strong></div>';
                $body .= '</div>';
            }
            $body .= '<div class="text-right mt-2"><div>Products: <strong>' . money($checkoutSubtotal) . '</strong></div>'
                . '<div>Delivery fee: <strong>' . money(0) . '</strong></div>'
                . '<div class="product-price">Total: ' . money($checkoutSubtotal) . '</div></div>';
            $body .= '</div>';

            if (!$allOk) {
                $body .= '<div class="alert alert-danger">Some cart items are unavailable or out of stock. Update your cart before placing the order.</div>';
            }
            $body .= '<div class="alert alert-info">Contact location: <strong>'
                . h(implode(', ', array_filter([$u['area'], $u['town'], $u['state']])))
                . '</strong> &middot; <a href="?r=profile">Update profile</a>. Collection and transport are arranged directly with each supplier.</div>';
            if ($paystackEmailError !== '') {
                $body .= '<div class="alert alert-warning">' . h($paystackEmailError)
                    . ' <a href="?r=profile">Open Profile</a>.</div>';
            }

            $body .= '<div class="card"><div class="card-header"><h2>Contact &amp; payment details</h2></div>'
                . '<form method="post">' . csrf_field()
                . '<div class="form-group"><label>Contact phone<input type="tel" name="contact_phone" value="' . h($u['phone']) . '" required></label></div>'
                . '<div class="form-group"><label>Payment method<input type="hidden" name="payment_method" value="paystack"><strong>Paystack</strong> &mdash; pay securely in ' . h(CURRENCY_LABEL) . '</label></div>'
                . '<div class="alert alert-info">You will be redirected to Paystack to complete payment. Stock is deducted when you place the order; the order is not paid until Paystack confirms the transaction.</div>'
                . '<div class="form-group"><label>Notes for the supplier (optional)<textarea name="notes" rows="2"></textarea></label></div>'
                . '<button class="btn" ' . ((!$allOk || $paystackEmailError !== '') ? 'disabled' : '') . '>Continue to Paystack</button>'
                . '</form></div>';

            page('Checkout', $body);
            break;

        /* =====================================================
           GUEST: checkout form + order creation
           ===================================================== */
        case 'guest-checkout':
            if ($u) {
                // Registered users always use the full checkout.
                go('checkout');
            }
            $gItems = GuestCheckoutService::items();
            if (!$gItems) {
                flash('Your cart is empty or items are no longer available.', 'error');
                go('catalogue');
            }

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $gName   = trim((string)($_POST['guest_name'] ?? ''));
                $gEmail  = strtolower(trim((string)($_POST['guest_email'] ?? '')));
                $gPhone  = trim((string)($_POST['guest_phone'] ?? ''));
                $gState  = trim((string)($_POST['state'] ?? ''));
                $gTown   = trim((string)($_POST['town'] ?? ''));
                $gArea   = trim((string)($_POST['area'] ?? ''));
                $gLand   = trim((string)($_POST['landmark'] ?? ''));
                $gNotes  = trim((string)($_POST['notes'] ?? ''));
                $nonce   = (string)($_POST['checkout_nonce'] ?? '');

                $errors = [];
                if (mb_strlen($gName, 'UTF-8') < 2 || mb_strlen($gName, 'UTF-8') > 120) {
                    $errors[] = 'Enter your full name.';
                }
                if (!filter_var($gEmail, FILTER_VALIDATE_EMAIL) || str_ends_with($gEmail, '.local')) {
                    $errors[] = 'Enter a valid email address (Paystack receipts and order updates are emailed to you).';
                }
                if (!PhoneNumber::isValidRetailer($gPhone)) {
                    $errors[] = 'Enter a valid Ghana contact phone (+233...).';
                }
                if ($gState === '' || mb_strlen($gState, 'UTF-8') > 100
                    || $gTown === '' || mb_strlen($gTown, 'UTF-8') > 100
                    || $gArea === '' || mb_strlen($gArea, 'UTF-8') > 120) {
                    $errors[] = 'Enter your region, town and area for fulfilment.';
                }
                if (mb_strlen($gLand, 'UTF-8') > 255 || mb_strlen($gNotes, 'UTF-8') > 1000) {
                    $errors[] = 'Landmark and notes are too long.';
                }
                // Duplicate-submission guard: the form carries a one-time
                // nonce; a replayed or double-clicked POST is rejected.
                $sessionNonce = (string)($_SESSION['guest_checkout_nonce'] ?? '');
                if ($sessionNonce === ''
                    || $nonce === ''
                    || !hash_equals($sessionNonce, $nonce)) {
                    $errors[] = 'This checkout was already submitted. Refresh the page and try again.';
                }

                if ($errors) {
                    flash(implode(' ', $errors), 'error');
                    go('guest-checkout');
                }
                // Consume the nonce so it can never be reused.
                unset($_SESSION['guest_checkout_nonce']);

                // Normalise the contact phone once, on the server.
                $phone = PhoneNumber::normalizeRetailer($gPhone);

                // Reload items inside the transaction to lock product rows.
                $checkoutGroup = bin2hex(random_bytes(16));
                $guestToken    = bin2hex(random_bytes(32));
                $firstOrderId  = null;

                try {
                    $db = db();
                    $db->beginTransaction();

                    $cartNow = GuestCheckoutService::cart();
                    if (!$cartNow) {
                        throw new RuntimeException('Your cart is empty.');
                    }

                    // Group by wholesaler with fresh DB rows.
                    $groups = [];
                    foreach (GuestCheckoutService::items() as $it) {
                        $groups[(int)$it['wholesaler_id']][] = $it;
                    }
                    if (!$groups) {
                        throw new RuntimeException('Your cart items are no longer available.');
                    }
                    foreach ($groups as &$grp) {
                        usort($grp, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
                    }
                    unset($grp);

                    foreach ($groups as $wid => $group) {
                        $subtotal   = 0.0;
                        $freshItems = [];
                        foreach ($group as $it) {
                            $lock = $db->prepare(
                                "SELECT p.*, w.status AS w_status, w.role AS w_role
                                 FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                                 WHERE p.id=? FOR UPDATE"
                            );
                            $lock->execute([(int)$it['id']]);
                            $fresh = $lock->fetch();

                            if (!$fresh
                                || !(int)$fresh['active']
                                || $fresh['w_status'] !== 'verified'
                                || $fresh['w_role'] !== 'wholesaler'
                                || (int)$fresh['wholesaler_id'] !== $wid
                                || (int)$fresh['stock_qty'] < (int)$it['quantity']
                                || (int)$it['quantity'] < (int)$fresh['min_order_qty']) {
                                throw new RuntimeException(
                                    'Insufficient stock or product unavailable: ' . ($fresh['name'] ?? 'unknown') . '. No orders were placed.'
                                );
                            }
                            $subtotal += (float)$fresh['price'] * (int)$it['quantity'];
                            $freshItems[] = ['fresh' => $fresh, 'qty' => (int)$it['quantity']];
                        }

                        $deliveryFee = 0.0;
                        $total = $subtotal;
                        $commission = round($subtotal * CommissionService::RATE / 100, 2);
                        $orderNum  = 'DK-G' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

                        // Insert the wholesaler fulfilment order (guest: shop_id NULL)
                        $db->prepare(
                            'INSERT INTO fp_orders(
                                checkout_group, order_number, shop_id, wholesaler_id,
                                subtotal, delivery_fee, total, commission_amount,
                                state, town, area, landmark,
                                contact_phone, status, payment_method, payment_status, notes, guest_name
                            ) VALUES(?,?,NULL,?,?,?,?,?,?,?,?,?,?,\'placed\',?,?,?,?)'
                        )->execute([
                            $checkoutGroup, $orderNum, $wid,
                            $subtotal, $deliveryFee, $total, $commission,
                            $gState, $gTown, $gArea, $gLand !== '' ? $gLand : null,
                            $phone, 'paystack', 'initializing',
                            $gNotes !== '' ? $gNotes : null, $gName,
                        ]);
                        $oid = (int)$db->lastInsertId();
                        $firstOrderId ??= $oid;

                        foreach ($freshItems as $fi) {
                            $f   = $fi['fresh'];
                            $qty = $fi['qty'];
                            $db->prepare(
                                'INSERT INTO fp_order_items(order_id,product_id,product_name,unit,unit_price,quantity,line_total)
                                 VALUES(?,?,?,?,?,?,?)'
                            )->execute([$oid, $f['id'], $f['name'], $f['unit'], $f['price'], $qty, $f['price'] * $qty]);

                            $db->prepare('UPDATE fp_products SET stock_qty=stock_qty-? WHERE id=?')
                                ->execute([$qty, $f['id']]);

                            $db->prepare(
                                "INSERT INTO fp_inventory_movements(
                                    product_id,wholesaler_id,movement_type,quantity_change,stock_after,note,created_by)
                                 SELECT id,wholesaler_id,'sale',-?,stock_qty,?,NULL FROM fp_products WHERE id=?"
                            )->execute([$qty, 'Guest sale &mdash; order ' . $orderNum, $f['id']]);
                        }

                        $db->prepare(
                            'INSERT INTO fp_order_status_history(order_id,changed_by,new_status,reason) VALUES(?,NULL,\'placed\',\'Guest order placed\')'
                        )->execute([$oid]);
                    }

                    // Guest ownership record (token anchors the whole checkout group)
                    $db->prepare(
                        'INSERT INTO fp_guest_orders(order_id,guest_name,guest_email,guest_phone,guest_token)
                         VALUES(?,?,?,?,?)'
                    )->execute([$firstOrderId, $gName, $gEmail, $phone, $guestToken]);

                    $db->commit();
                } catch (Throwable $e) {
                    if (db()->inTransaction()) {
                        db()->rollBack();
                    }
                    error_log('Guest checkout transaction failed: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
                    flash($e instanceof RuntimeException ? $e->getMessage() : 'Checkout failed. Please try again.', 'error');
                    go('guest-checkout');
                }

                // Cart is now an order: clear the session cart.
                GuestCheckoutService::clearCart();
                // Keep the token in session so the confirmation can find it
                // even if the browser blocks the Paystack redirect back.
                $_SESSION['guest_order_token'] = $guestToken;

                // Notify each wholesaler (non-fatal)
                try {
                    $placed = db()->prepare(
                        'SELECT id, wholesaler_id, order_number FROM fp_orders WHERE checkout_group=?'
                    );
                    $placed->execute([$checkoutGroup]);
                    foreach ($placed as $po) {
                        notify_user(
                            (int)$po['wholesaler_id'],
                            'New guest order received',
                            'Guest order ' . $po['order_number'] . ' is awaiting payment.',
                            '?r=manage-orders'
                        );
                    }
                } catch (Throwable $notificationError) {
                    error_log('Guest order notification failed for ' . $checkoutGroup . ': ' . $notificationError->getMessage());
                }
                try {
                    audit('guest_checkout', 'order', null, $checkoutGroup);
                } catch (Throwable $auditError) {
                    error_log('Guest order audit failed for ' . $checkoutGroup . ': ' . $auditError->getMessage());
                }

                // Start Paystack for the whole checkout group (guest: no shop account).
                try {
                    $checkoutUrl = PaystackService::startCheckout($checkoutGroup, null, $gEmail);
                } catch (Throwable $paymentError) {
                    error_log('Paystack guest checkout failed for ' . $checkoutGroup . ': ' . $paymentError->getMessage());
                    flash('Your order was placed, but Paystack checkout could not start. Use your tracking link to retry payment.', 'warning');
                    go('guest-order&token=' . urlencode($guestToken));
                }

                header('Location: ' . $checkoutUrl);
                exit;
            }

            // GET: render the guest checkout form.
            $groups = [];
            foreach ($gItems as $it) {
                $groups[(int)$it['wholesaler_id']][] = $it;
            }
            $grandTotal = 0.0;
            foreach ($gItems as $it) {
                $grandTotal += (float)$it['price'] * (int)$it['quantity'];
            }

            // One-time nonce for duplicate-submission protection.
            if (empty($_SESSION['guest_checkout_nonce'])) {
                $_SESSION['guest_checkout_nonce'] = bin2hex(random_bytes(16));
            }
            $nonce = $_SESSION['guest_checkout_nonce'];

            $summary = '<div class="card mb-2"><div class="card-header"><h2>Order summary</h2></div>';
            foreach ($groups as $wid => $group) {
                $sub = 0.0;
                foreach ($group as $it) {
                    $sub += (float)$it['price'] * (int)$it['quantity'];
                }
                $summary .= '<div class="checkout-section">'
                    . '<strong>' . h($group[0]['business_name']) . '</strong>'
                    . '<div class="table-wrap mt-1"><table><thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Line</th></tr></thead><tbody>';
                foreach ($group as $it) {
                    $summary .= '<tr><td><div class="cart-product">';
                    if (!empty($it['image'])) {
                        $summary .= '<img src="uploads/' . h($it['image']) . '" alt="" loading="lazy" decoding="async">';
                    }
                    $summary .= '<span>' . h($it['name']) . '</span></div></td><td>' . (int)$it['quantity'] . '</td>'
                        . '<td>' . money($it['price']) . '</td><td>' . money((float)$it['price'] * (int)$it['quantity']) . '</td></tr>';
                }
                $summary .= '</tbody></table></div>'
                    . '<div class="text-right mt-1">Supplier subtotal: <strong>' . money($sub) . '</strong></div></div>';
            }
            $summary .= '<div class="text-right mt-2"><div>Products: <strong>' . money($grandTotal) . '</strong></div>'
                . '<div>Delivery fee: <strong>' . money(0) . '</strong></div>'
                . '<div class="product-price">Total: ' . money($grandTotal) . '</div></div></div>';

            $body = '<div class="heading"><h1>Guest checkout</h1><a href="?r=cart" class="btn secondary">&larr; Back to cart</a></div>'
                . $summary
                . '<div class="card"><div class="card-header"><h2>Contact &amp; fulfilment details</h2></div>'
                . '<form method="post" class="checkout-form" id="guest-checkout-form" data-pending="Placing order...">' . csrf_field()
                . '<input type="hidden" name="checkout_nonce" value="' . h($nonce) . '">'
                . '<h3>Your details</h3>'
                . '<div class="form-row">'
                . '<div class="form-group"><label>Full name <span class="red" aria-hidden="true">*</span><input type="text" name="guest_name" required maxlength="120" autocomplete="name" placeholder="Your full name"></label></div>'
                . '<div class="form-group"><label>Phone <span class="red" aria-hidden="true">*</span><input type="tel" name="guest_phone" required maxlength="20" autocomplete="tel" placeholder="0XX XXX XXXX or +233..."></label></div>'
                . '</div>'
                . '<div class="form-group"><label>Email address <span class="red" aria-hidden="true">*</span><input type="email" name="guest_email" required maxlength="254" autocomplete="email" placeholder="you@example.com"></label>'
                . '<p class="text-muted gc-note">Required for your Paystack receipt, order updates and your secure tracking link.</p></div>'
                . '<h3 class="gc-section-title">Fulfilment location</h3>'
                . '<p class="text-muted gc-lead">Collection and transport are arranged directly with each supplier. Enter where you will collect or receive the goods.</p>'
                . '<div class="form-row-3">'
                . '<div class="form-group"><label>Region <span class="red" aria-hidden="true">*</span><input type="text" name="state" required maxlength="100" autocomplete="address-level1" placeholder="e.g. Greater Accra"></label></div>'
                . '<div class="form-group"><label>Town <span class="red" aria-hidden="true">*</span><input type="text" name="town" required maxlength="100" autocomplete="address-level2" placeholder="e.g. Accra"></label></div>'
                . '<div class="form-group"><label>Area <span class="red" aria-hidden="true">*</span><input type="text" name="area" required maxlength="120" placeholder="e.g. Madina"></label></div>'
                . '</div>'
                . '<div class="form-group"><label>Landmark / directions <span class="text-muted">(optional)</span><input type="text" name="landmark" maxlength="255" autocomplete="street-address" placeholder="e.g. Near the main market, blue gate"></label></div>'
                . '<div class="form-group"><label>Notes for the supplier <span class="text-muted">(optional)</span><textarea name="notes" rows="2" maxlength="1000" placeholder="Any special instructions..."></textarea></label></div>'
                . '<h3 class="gc-section-title">Payment</h3>'
                . '<div class="form-group"><label>Payment method<input type="hidden" name="payment_method" value="paystack"><strong>Paystack</strong> &mdash; pay securely in ' . h(CURRENCY_LABEL) . '</label></div>'
                . '<div class="alert alert-info">You will be redirected to Paystack to complete payment. Stock is reserved when you place the order; the order is not paid until Paystack confirms the transaction.</div>'
                . '<div class="guest-checkout-security">'
                . '<span class="guest-sec-icon">&#128274;</span>'
                . '<span>No account needed. Prices and stock are verified on the server. Your tracking link is emailed and shown after payment.</span>'
                . '</div>'
                . '<button class="btn large w-100 gc-submit" id="gc-submit-btn"><span data-submit-label>Continue to Paystack &rarr;</span></button>'
                . '</form></div>';

            page('Guest checkout', $body);
            break;

        /* =====================================================
           GUEST: secure order tracking (token)
           ===================================================== */
        case 'guest-order':
            if ($u) {
                go('orders');
            }
            $guestToken = GuestCheckoutService::tokenFromRequest();
            if ($guestToken === '') {
                $guestToken = GuestCheckoutService::tokenFromSession();
            }
            if ($guestToken === '') {
                http_response_code(403);
                page('Access denied', '<div class="card"><div class="empty-state"><h1>Invalid tracking link</h1><p>This link is not valid. Check the link from your order confirmation.</p><a href="?r=home" class="btn">Go home</a></div></div>');
                break;
            }
            // Brute-force protection on the token lookup.
            if (!GuestCheckoutService::enforceTokenRateLimit($guestToken)) {
                http_response_code(429);
                page('Too many attempts', '<div class="card"><div class="empty-state"><h1>Too many attempts</h1><p>Too many tracking attempts from your network. Please wait about 15 minutes and try again.</p></div></div>');
                break;
            }
            $payload = GuestCheckoutService::orderByToken($guestToken);
            if ($payload === null) {
                http_response_code(404);
                page('Order not found', '<div class="card"><div class="empty-state"><h1>Order not found</h1><p>This tracking link does not match an order. Check your confirmation email.</p></div></div>');
                break;
            }
            $guest   = $payload['guest'];
            $gOrders = $payload['orders'];

            // Retry payment (guest, unpaid, not cancelled)
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = (string)($_POST['_action'] ?? '');
                if ($action === 'paystack_retry') {
                    $retryable = false;
                    foreach ($gOrders as $go) {
                        if ($go['payment_method'] === 'paystack'
                            && in_array($go['status'], ['pending_payment', 'placed'], true)
                            && !in_array($go['payment_status'], ['paid', 'partially_refunded'], true)) {
                            $retryable = true;
                        }
                    }
                    if (!$retryable) {
                        flash('Payment is not currently available for this order.', 'warning');
                        go('guest-order&token=' . urlencode($guestToken));
                    }
                    try {
                        $checkoutUrl = PaystackService::startCheckout(
                            (string)$payload['checkout_group'],
                            null,
                            (string)$guest['guest_email']
                        );
                    } catch (Throwable $paymentError) {
                        error_log('Paystack guest retry failed: ' . $paymentError->getMessage());
                        flash('Unable to start Paystack checkout. Please try again.', 'error');
                        go('guest-order&token=' . urlencode($guestToken));
                    }
                    header('Location: ' . $checkoutUrl);
                    exit;
                }
                if ($action === 'paystack_verify') {
                    $transaction = PaystackService::latestForCheckoutGroup((string)$payload['checkout_group']);
                    $reference  = is_string($transaction['reference'] ?? null) ? (string)$transaction['reference'] : '';
                    if ($reference === '') {
                        flash('No Paystack transaction was found for this order.', 'warning');
                        go('guest-order&token=' . urlencode($guestToken));
                    }
                    try {
                        $payment = PaystackService::verifyAndSettle($reference);
                        if ($payment['status'] === 'success') {
                            flash('Payment verified. Your order is now marked paid.', 'success');
                        } else {
                            flash('Payment status is now ' . human_status((string)$payment['status']) . '.', 'warning');
                        }
                    } catch (Throwable $e) {
                        error_log('Manual Paystack verification failed for guest checkout: ' . $e->getMessage());
                        flash('Could not verify this payment yet: ' . $e->getMessage(), 'warning');
                    }
                    go('guest-order&token=' . urlencode($guestToken));
                }
                go('guest-order&token=' . urlencode($guestToken));
            }

            $grandTotal = 0.0;
            $allPaid = true;
            foreach ($gOrders as $go) {
                $grandTotal += (float)$go['total'];
                if (!in_array($go['payment_status'], ['paid', 'partially_refunded'], true)) {
                    $allPaid = false;
                }
            }
            $mainStatus = OrderService::mainOrderStatus($gOrders);

            $body = '<div class="heading"><h1>Order tracking</h1>'
                . '<span class="text-muted">For ' . h($guest['guest_name']) . '</span></div>'
                . '<div class="guest-track-header">'
                . '<div><strong>Order reference:</strong> ' . h($gOrders[0]['order_number'])
                . ' &middot; ' . count($gOrders) . ' supplier fulfilment(s)</div>'
                . '<div class="text-muted gc-meta">Placed ' . h(substr((string)$gOrders[0]['created_at'], 0, 16)) . ' &middot; Status: ' . badge($mainStatus) . '</div>'
                . '</div>';

            $canRetry = false;
            foreach ($gOrders as $go) {
                $itemsStmt = db()->prepare('SELECT * FROM fp_order_items WHERE order_id=? ORDER BY id');
                $itemsStmt->execute([(int)$go['id']]);
                $lines = $itemsStmt->fetchAll();

                $body .= '<section class="card mb-2">'
                    . '<div class="card-header"><div><h2>' . h($go['wholesaler_name']) . '</h2>'
                    . '<div class="order-num">' . h($go['order_number']) . '</div>'
                    . '<div class="order-info">Supplier contact: ' . h($go['wholesaler_phone']) . '</div></div>'
                    . '<div class="flex">' . badge($go['status']) . badge($go['payment_status']) . '</div></div>'
                    . '<div class="table-wrap"><table><thead><tr><th>Product</th><th>Unit</th><th>Qty</th><th>Unit price</th><th>Line total</th></tr></thead><tbody>';
                foreach ($lines as $li) {
                    $body .= '<tr><td>' . h($li['product_name']) . '</td><td>' . h($li['unit']) . '</td>'
                        . '<td>' . (int)$li['quantity'] . '</td><td>' . money($li['unit_price']) . '</td>'
                        . '<td>' . money($li['line_total']) . '</td></tr>';
                }
                $body .= '</tbody></table></div>'
                    . '<div class="cart-group-foot"><span>Subtotal: <strong>' . money($go['subtotal']) . '</strong></span>'
                    . '<span>Total: <strong>' . money($go['total']) . '</strong></span></div></section>';

                if ($go['payment_method'] === 'paystack'
                    && in_array($go['status'], ['pending_payment', 'placed'], true)
                    && !in_array($go['payment_status'], ['paid', 'partially_refunded'], true)) {
                    $canRetry = true;
                }
            }

            $body .= '<div class="cart-summary gc-summary">'
                . '<dl class="cart-summary-list">'
                . '<div><dt>Grand total</dt><dd>' . money($grandTotal) . '</dd></div>'
                . '<div><dt>Payment</dt><dd>' . ($allPaid ? badge('paid') : badge($gOrders[0]['payment_status'])) . '</dd></div>'
                . '</dl>';
            if ($canRetry) {
                $body .= '<form method="post">' . csrf_field()
                    . '<input type="hidden" name="_action" value="paystack_retry">'
                    . '<button class="btn w-100">Retry Paystack payment</button></form>';
            }
            // One-click reconciliation when Paystack accepted the payment but
            // the local record is still pending (e.g. no reachable webhook).
            $guestTxn = PaystackService::latestForCheckoutGroup((string)$payload['checkout_group']);
            if ($guestTxn && !empty($guestTxn['reference'])
                && in_array($guestTxn['status'], ['pending', 'initializing'], true)) {
                $body .= '<form method="post" class="mt-1">' . csrf_field()
                    . '<input type="hidden" name="_action" value="paystack_verify">'
                    . '<button class="btn w-100 secondary">Verify / re-check payment</button></form>';
            }
            $body .= '</div>';

            if (!$allPaid && !$canRetry) {
                $body .= '<div class="alert alert-warning">Payment for this order has not completed. If you believe this is wrong, contact the supplier shown above.</div>';
            }

            // Optional account creation (only once, while unconverted)
            if (!(int)$guest['post_purchase_converted']) {
                $body .= '<div class="convert-card">'
                    . '<h3>&#9786; Create a DUKIVARA account?</h3>'
                    . '<p class="text-muted">An account lets you manage orders, view purchase history and access retailer features. This order will appear in your new account after verification.</p>'
                    . '<div class="gc-convert-actions">'
                    . '<a href="?r=guest-convert&token=' . urlencode($guestToken) . '" class="btn">Create account &rarr;</a>'
                    . '<a href="?r=catalogue" class="btn secondary">Continue browsing</a>'
                    . '</div></div>';
            }

            $body .= '<p class="text-muted gc-bookmark">Bookmark this page to check your order status any time. Keep this link private &mdash; it is your proof of ownership.</p>';
            page('Order tracking', $body);
            break;

        /* =====================================================
           GUEST: optional account creation after purchase
           ===================================================== */
        case 'guest-convert':
            if ($u) {
                go('dashboard');
            }
            $guestToken = GuestCheckoutService::tokenFromRequest();
            if ($guestToken === '') {
                go('register');
            }
            $guestStmt = db()->prepare(
                'SELECT * FROM fp_guest_orders WHERE guest_token=? AND post_purchase_converted=0 LIMIT 1'
            );
            $guestStmt->execute([$guestToken]);
            $guest = $guestStmt->fetch();
            if (!$guest) {
                flash('This account creation link has already been used or is invalid.', 'error');
                go('register');
            }
            $firstOrderStmt = db()->prepare('SELECT * FROM fp_orders WHERE id=? LIMIT 1');
            $firstOrderStmt->execute([(int)$guest['order_id']]);
            $firstOrder = $firstOrderStmt->fetch() ?: [];

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $password = (string)($_POST['password'] ?? '');
                $confirm  = (string)($_POST['confirm_password'] ?? '');
                $bizName  = trim((string)($_POST['business_name'] ?? ''));
                if ($bizName === '' || mb_strlen($bizName, 'UTF-8') > 160) {
                    $bizName = $guest['guest_name'] . "'s Shop";
                }
                try {
                    PasswordPolicy::assertValid($password, $confirm);
                } catch (Throwable $pwError) {
                    flash($pwError->getMessage(), 'error');
                    go('guest-convert&token=' . urlencode($guestToken));
                }
                $db = db();
                $db->beginTransaction();
                try {
                    $dup = $db->prepare('SELECT id FROM fp_users WHERE phone=? OR (email IS NOT NULL AND email=?) LIMIT 1');
                    $dup->execute([$guest['guest_phone'], $guest['guest_email']]);
                    if ($dup->fetchColumn()) {
                        throw new RuntimeException('An account already exists with this phone or email. Sign in instead; your order stays valid.');
                    }
                    $db->prepare(
                        "INSERT INTO fp_users(role,name,phone,phone_e164,email,password_hash,business_name,
                         state,town,area,landmark,status)
                         VALUES('shop',?,?,?,?,?,?,?,?,?,?,'pending')"
                    )->execute([
                        $guest['guest_name'],
                        $guest['guest_phone'],
                        PhoneNumber::normalizeRetailer($guest['guest_phone']),
                        $guest['guest_email'],
                        password_hash($password, PASSWORD_DEFAULT),
                        $bizName,
                        (string)($firstOrder['state'] ?? ''),
                        (string)($firstOrder['town'] ?? ''),
                        (string)($firstOrder['area'] ?? ''),
                        (string)($firstOrder['landmark'] ?? ''),
                    ]);
                    $newUserId = (int)$db->lastInsertId();
                    // Associate the guest checkout with the new account.
                    // The order references stay intact; ownership was proven
                    // by possession of the unguessable guest token.
                    $db->prepare('UPDATE fp_orders SET shop_id=? WHERE checkout_group=?')
                        ->execute([$newUserId, (string)$firstOrder['checkout_group']]);
                    $db->prepare('UPDATE fp_guest_orders SET post_purchase_converted=1 WHERE guest_token=?')
                        ->execute([$guestToken]);
                    $db->commit();
                    audit('guest_converted_to_account', 'user', $newUserId);
                    flash('Account created! An administrator will verify your shop. You can sign in now.', 'success');
                    go('login');
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    flash($e instanceof RuntimeException ? $e->getMessage() : 'Account creation failed. Please try again.', 'error');
                    go('guest-convert&token=' . urlencode($guestToken));
                }
            }

            $body = '<div class="auth-wrap gc-convert-wrap"><div class="card">'
                . '<h1>Create a DUKIVARA account</h1>'
                . '<p class="text-muted">Your guest order will be linked to this account after creation.</p>'
                . '<div class="alert alert-info">Phone: <strong>' . h($guest['guest_phone']) . '</strong><br>'
                . 'Email: <strong>' . h($guest['guest_email']) . '</strong><br>'
                . 'Name: <strong>' . h($guest['guest_name']) . '</strong></div>'
                . '<form method="post">' . csrf_field()
                . '<div class="form-group"><label>Business name<input type="text" name="business_name" maxlength="160" placeholder="' . h($guest['guest_name'] . "'s Shop") . '"></label></div>'
                . '<div class="form-group"><label>Password<input type="password" name="password" minlength="8" maxlength="72" required autocomplete="new-password"></label></div>'
                . '<div class="form-group"><label>Confirm password<input type="password" name="confirm_password" minlength="8" maxlength="72" required autocomplete="new-password"></label></div>'
                . '<button class="btn w-100">Create account</button>'
                . '</form>'
                . '<p class="text-muted gc-convert-note">Retailer features unlock after an administrator verifies your shop, following the standard approval rules.</p>'
                . '</div></div>';
            page('Create account', $body);
            break;

        /* =====================================================
           SHOP: orders list
           ===================================================== */
        case 'orders':
            $u = require_role(['shop']);
            $orders = OrderService::retailerOrders((int)$u['id']);

            $body = '<div class="heading"><h1>Your orders</h1>';
            if ($orders) {
                $body .= '<span class="text-muted">' . count($orders) . ' main order(s)</span>';
            }
            $body .= '</div>';

            if (!$orders) {
                $body .= '<div class="empty-state"><div class="icon">&#9744;</div><p>You haven\'t placed any orders yet.</p>'
                    . '<a href="?r=catalogue" class="btn">Browse catalogue</a></div>';
            } else {
                $body .= '<div class="card p-0">';
                foreach ($orders as $group) {
                    $first = $group['fulfilments'][0];
                    $body .= '<div class="order-row">'
                        . '<div>'
                        . '<div class="order-num">' . h($group['order_number']) . '</div>'
                        . '<div class="order-info">' . h(substr((string)$group['created_at'], 0, 10))
                        . ' &middot; ' . (int)$group['fulfilment_count'] . ' supplier fulfilment(s)</div>'
                        . '</div>'
                        . '<div class="flex">'
                        . badge($group['status'])
                        . badge($group['payment_status'])
                        . '<strong>' . money($group['total']) . '</strong>'
                        . '<a href="?r=order-group&id=' . (int)$first['id'] . '" class="btn small secondary">View</a>'
                        . '</div>'
                        . '</div>';
                }
                $body .= '</div>';
            }

            page('My Orders', $body);
            break;
        case 'order-group':
            $u = require_role(['shop']);
            $orderIdRaw = $_GET['id'] ?? '';
            if (!is_string($orderIdRaw) || !ctype_digit($orderIdRaw) || (int)$orderIdRaw < 1) {
                abort_request(404, 'Not found', 'We could not find that order.', '?r=orders', 'Back to orders');
            }
            $firstId = (int)$orderIdRaw;
            $stm = db()->prepare('SELECT * FROM fp_orders WHERE id=? AND shop_id=?');
            $stm->execute([$firstId, $u['id']]);
            $first = $stm->fetch();
            if (!$first) {
                abort_request(403, 'Access denied', 'We could not find that order, or your account does not have access to it.', '?r=orders', 'Back to orders');
            }
            $group = OrderService::retailerOrderGroup((int)$u['id'], (string)$first['checkout_group']);
            if (!$group) {
                $group = [
                    'checkout_group' => 'order:' . $firstId,
                    'order_number' => (string)$first['order_number'],
                    'created_at' => $first['created_at'],
                    'status' => OrderService::mainOrderStatus([$first]),
                    'payment_status' => (string)$first['payment_status'],
                    'total' => number_format((float)$first['total'], 2, '.', ''),
                    'fulfilment_count' => 1,
                    'fulfilments' => [$first],
                ];
            }

            $ids = array_map(static fn(array $fulfilment): int => (int)$fulfilment['id'], $group['fulfilments']);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $supplierStmt = db()->prepare(
                'SELECT o.id AS order_id,w.business_name,w.phone
                 FROM fp_orders o JOIN fp_users w ON w.id=o.wholesaler_id WHERE o.id IN (' . $placeholders . ')'
            );
            $supplierStmt->execute($ids);
            $suppliers = [];
            foreach ($supplierStmt->fetchAll() as $supplier) {
                $suppliers[(int)$supplier['order_id']] = $supplier;
            }
            $itemStmt = db()->prepare(
                'SELECT * FROM fp_order_items WHERE order_id IN (' . $placeholders . ') ORDER BY order_id,id'
            );
            $itemStmt->execute($ids);
            $itemsByOrder = [];
            foreach ($itemStmt->fetchAll() as $item) {
                $itemsByOrder[(int)$item['order_id']][] = $item;
            }

            $body = '<p><a href="?r=orders">&larr; Back to orders</a></p>'
                . '<div class="heading"><div><h1>Order ' . h($group['order_number']) . '</h1>'
                . '<div class="flex">' . badge($group['status']) . badge($group['payment_status'])
                . '<span class="text-muted">' . (int)$group['fulfilment_count'] . ' supplier fulfilment(s)</span></div></div>'
                . '<div class="topbar-actions"><a class="btn secondary" href="?r=catalogue">Continue shopping</a></div></div>'
                . '<div class="alert alert-info">Collection, transport and delivery are coordinated directly with each supplier outside DUKIVARA.</div>';

            $progress = array_fill_keys(['completed', 'ready', 'in_progress', 'awaiting_payment', 'issues', 'cancelled'], 0);
            foreach ($group['fulfilments'] as $fulfilment) {
                $bucket = match ((string)$fulfilment['status']) {
                    'completed', 'delivered' => 'completed',
                    'ready_for_fulfilment' => 'ready',
                    'pending_payment' => 'awaiting_payment',
                    'issue_reported' => 'issues',
                    'cancelled' => 'cancelled',
                    default => 'in_progress',
                };
                $progress[$bucket]++;
            }
            $body .= '<div class="card mb-2"><h3>Fulfilment progress</h3><p>'
                . '<strong>' . $progress['completed'] . '</strong> completed &middot; '
                . '<strong>' . $progress['ready'] . '</strong> ready for fulfilment &middot; '
                . '<strong>' . $progress['in_progress'] . '</strong> in progress &middot; '
                . '<strong>' . $progress['awaiting_payment'] . '</strong> awaiting payment &middot; '
                . '<strong>' . $progress['issues'] . '</strong> with issues &middot; '
                . '<strong>' . $progress['cancelled'] . '</strong> cancelled</p></div>';

            $body .= '<div class="grid-2"><div class="card"><h3>Contact and location</h3>'
                . '<p>' . h($first['state']) . ', ' . h($first['town']) . ', ' . h($first['area']) . '</p>'
                . '<p>Contact: ' . h($first['contact_phone']) . '</p>'
                . (!empty($first['landmark']) ? '<p>Landmark: ' . h($first['landmark']) . '</p>' : '')
                . (!empty($first['notes']) ? '<p class="text-muted">Notes: ' . h($first['notes']) . '</p>' : '')
                . '</div><div class="card"><h3>Main-order summary</h3>'
                . '<p>Placed: ' . h(substr((string)$group['created_at'], 0, 16)) . '</p>'
                . '<p>Total: <strong>' . money($group['total']) . '</strong></p>'
                . '<p>Delivery fees: <strong>' . money(0) . '</strong> for new orders; legacy fees remain shown per fulfilment.</p>'
                . '</div></div>';

            foreach ($group['fulfilments'] as $fulfilment) {
                $fulfilmentId = (int)$fulfilment['id'];
                $supplier = $suppliers[$fulfilmentId] ?? ['business_name' => 'Supplier', 'phone' => ''];
                $lines = $itemsByOrder[$fulfilmentId] ?? [];
                $body .= '<section class="card mt-2" id="fulfilment-' . $fulfilmentId . '">'
                    . '<div class="card-header"><div><h2>' . h($supplier['business_name']) . '</h2>'
                    . '<div class="order-num">' . h($fulfilment['order_number']) . '</div>'
                    . '<div class="order-info">Supplier contact: ' . h($supplier['phone']) . '</div></div>'
                    . '<div class="flex">' . badge($fulfilment['status']) . badge($fulfilment['payment_status']) . '</div></div>'
                    . '<div class="table-wrap"><table><thead><tr><th>Product</th><th>Unit</th><th>Qty</th><th>Unit price</th><th>Line total</th></tr></thead><tbody>';
                foreach ($lines as $line) {
                    $body .= '<tr><td>' . h($line['product_name']) . '</td><td>' . h($line['unit']) . '</td>'
                        . '<td>' . (int)$line['quantity'] . '</td><td>' . money($line['unit_price']) . '</td>'
                        . '<td>' . money($line['line_total']) . '</td></tr>';
                }
                $body .= '</tbody></table></div>'
                    . '<div class="cart-group-foot"><span>Subtotal: <strong>' . money($fulfilment['subtotal']) . '</strong></span>'
                    . '<span>Delivery fee: <strong>' . money($fulfilment['delivery_fee']) . '</strong></span>'
                    . '<span>Total: <strong>' . money($fulfilment['total']) . '</strong></span></div>'
                    . '<div class="flex mt-1"><a class="btn small secondary" href="?r=order&id=' . $fulfilmentId . '">Open fulfilment details and actions</a>'
                    . '<a class="btn small secondary" href="?r=invoice&id=' . $fulfilmentId . '">Print invoice</a></div>'
                    . '</section>';
            }

            page('Order ' . $group['order_number'], $body);
            break;

        /* =====================================================
           ORDER DETAIL (all roles)
           ===================================================== */
        case 'order':
            $u = require_login();
            $orderIdRaw = $_GET['id'] ?? '';
            if (!is_string($orderIdRaw) || !ctype_digit($orderIdRaw) || (int)$orderIdRaw < 1) {
                abort_request(404, 'Not found', 'We could not find that order.', '?r=dashboard', 'Go to dashboard');
            }
            $oid = (int)$orderIdRaw;

            $stm = db()->prepare(
                'SELECT o.*,
                        w.business_name AS wholesaler_name, w.phone AS wholesaler_phone,
                        COALESCE(s.business_name, o.guest_name, \'Guest\') AS shop_name,
                        COALESCE(s.name, o.guest_name) AS shop_contact,
                        COALESCE(s.phone, o.contact_phone) AS shop_phone
                 FROM fp_orders o
                 JOIN fp_users w ON w.id=o.wholesaler_id
                 LEFT JOIN fp_users s ON s.id=o.shop_id
                 WHERE o.id=?'
            );
            $stm->execute([$oid]);
            $o = $stm->fetch();

            if (!$o || !order_access($o, $u)) {
                abort_request(403, 'Access denied', 'We could not find that order, or your account does not have access to it.', '?r=dashboard', 'Go to dashboard');
            }

            // Handle POST actions
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';

                // Cancel an eligible unpaid order through the shared service.
                if ($action === 'cancel') {
                    if ($u['role'] !== 'shop' || (int)$o['shop_id'] !== (int)$u['id']) {
                        throw new RuntimeException('Not authorized.');
                    }
                    OrderService::transition($oid, $u, 'cancelled', 'Cancelled by shop');
                    flash('Order cancelled.', 'success');
                    go('orders');
                }

                if ($action === 'paystack_retry') {
                    if ($u['role'] !== 'shop' || (int)$o['shop_id'] !== (int)$u['id']) {
                        throw new RuntimeException('Not authorized.');
                    }
                    if ($o['payment_method'] !== 'paystack'
                        || !in_array($o['status'], ['pending_payment', 'placed'], true)
                        || in_array($o['payment_status'], ['paid', 'partially_refunded'], true)) {
                        throw new RuntimeException('Paystack checkout is not available for this order.');
                    }
                    try {
                        PaystackService::assertCustomerEmail((string)($u['email'] ?? ''));
                    } catch (RuntimeException $paymentError) {
                        flash($paymentError->getMessage(), 'error');
                        go('order&id=' . $oid);
                    }
                    try {
                        $checkoutUrl = PaystackService::startCheckout(
                            (string)$o['checkout_group'],
                            (int)$u['id'],
                            (string)$u['email']
                        );
                    } catch (Throwable $paymentError) {
                        error_log('Paystack retry failed for order ' . $oid . ': ' . $paymentError->getMessage());
                        flash('Unable to start Paystack checkout. Please try again.', 'error');
                        go('order&id=' . $oid);
                    }
                    header('Location: ' . $checkoutUrl);
                    exit;
                }

                // Manual "Verify / re-check payment": re-queries Paystack for
                // this order's pending transaction (used when the browser
                // redirect or webhook could not settle the payment).
                if ($action === 'paystack_verify') {
                    if ($o['payment_method'] !== 'paystack') {
                        throw new RuntimeException('This order was not paid with Paystack.');
                    }
                    $reference = is_string($_POST['reference'] ?? null) ? (string)$_POST['reference'] : '';
                    if (!preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
                        throw new RuntimeException('The Paystack transaction reference is invalid.');
                    }
                    $owned = db()->prepare(
                        'SELECT 1 FROM fp_paystack_transactions WHERE reference=? AND checkout_group=? LIMIT 1'
                    );
                    $owned->execute([$reference, (string)$o['checkout_group']]);
                    if (!$owned->fetchColumn()) {
                        throw new RuntimeException('This reference does not belong to this order.');
                    }
                    try {
                        $payment = PaystackService::verifyAndSettle($reference);
                        if ($payment['status'] === 'success') {
                            flash('Payment verified. The order is now marked paid.', 'success');
                        } else {
                            flash('Payment status is now ' . human_status((string)$payment['status']) . '.', 'warning');
                        }
                    } catch (Throwable $e) {
                        error_log('Manual Paystack verification failed for order ' . $oid . ': ' . $e->getMessage());
                        flash('Could not verify this payment yet: ' . $e->getMessage(), 'warning');
                    }
                    go('order&id=' . $oid);
                }

                if ($action === 'confirm_receipt') {
                    if ($u['role'] !== 'shop' || (int)$o['shop_id'] !== (int)$u['id']) {
                        throw new RuntimeException('Not authorized.');
                    }
                    delivery_receipt_service()->confirmReceipt(
                        $u,
                        $oid,
                        (string)($_SERVER['REMOTE_ADDR'] ?? '')
                    );
                    flash('Receipt confirmed. Thank you.', 'success');
                    go('order&id=' . $oid);
                }

                if ($action === 'create_delivery_dispute') {
                    if ($u['role'] !== 'shop' || (int)$o['shop_id'] !== (int)$u['id']) {
                        throw new RuntimeException('Not authorized.');
                    }
                    delivery_receipt_service()->createDispute(
                        $u,
                        $oid,
                        $_POST['item_ids'] ?? [],
                        $_POST['category'] ?? '',
                        $_POST['details'] ?? '',
                        (string)($_SERVER['REMOTE_ADDR'] ?? '')
                    );
                    flash('Your order issue was submitted to the administrators.', 'success');
                    go('order&id=' . $oid . '#disputes');
                }


                if ($action === 'admin_refund' && $u['role'] === 'admin') {
                    $refundMethod = $_POST['refund_method'] ?? 'paystack';
                    $refundReference = $_POST['refund_reference'] ?? '';
                    $refundReason = $_POST['refund_reason'] ?? '';
                    $refundAmount = $_POST['refund_amount'] ?? null;
                    if (!is_string($refundMethod) || !is_string($refundReference)
                        || !is_string($refundReason) || ($refundAmount !== null && !is_string($refundAmount))) {
                        throw new RuntimeException('Enter valid refund details.');
                    }
                    OrderService::recordRefund($oid, $refundMethod, $refundReference, $refundReason, $u, $refundAmount);
                    flash('Refund recorded and financial balances updated.', 'success');
                    go('order&id=' . $oid);
                }

                // Admin and wholesaler status transitions use the shared authorization service.
                if ($action === 'transition' && in_array($u['role'], ['admin', 'wholesaler'], true)) {
                    $newStatus = is_string($_POST['new_status'] ?? null) ? $_POST['new_status'] : '';
                    $reason    = trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '');
                    if ($u['role'] === 'admin' && $reason === '') {
                        throw new RuntimeException('Reason is required for admin status changes.');
                    }
                    OrderService::transition($oid, $u, $newStatus, $reason);
                    flash('Order status updated.', 'success');
                    go('order&id=' . $oid);
                }
            }

            // Load order items
            $items = db()->prepare('SELECT * FROM fp_order_items WHERE order_id=? ORDER BY id');
            $items->execute([$oid]);
            $lines = $items->fetchAll();
            $receiptService = delivery_receipt_service();
            $receiptAvailable = $receiptService->isAvailable();
            $orderReceipt = $receiptAvailable ? $receiptService->orderReceipt($oid) : null;
            $orderDisputes = $receiptAvailable ? $receiptService->orderDisputes($oid) : [];

            // Status timeline
            $hist = db()->prepare(
                'SELECT h.*, u.name AS actor_name
                 FROM fp_order_status_history h
                 LEFT JOIN fp_users u ON u.id=h.changed_by
                 WHERE h.order_id=? ORDER BY h.created_at'
            );
            $hist->execute([$oid]);
            $history = $hist->fetchAll();

            // Payment submissions
            $payStm = db()->prepare('SELECT * FROM fp_payment_submissions WHERE order_id=? ORDER BY created_at DESC');
            $payStm->execute([$oid]);
            $payments = $payStm->fetchAll();
            $paystackTransaction = $o['payment_method'] === 'paystack'
                ? PaystackService::latestForCheckoutGroup((string)$o['checkout_group'])
                : null;

            $body = '<p><a href="?r=' . match ($u['role']) {
                'shop' => 'orders',
                'wholesaler' => 'manage-orders',
                default => 'admin-orders',
            } . '">&larr; Back to orders</a></p>';

            $body .= '<div class="heading">';
            $body .= '<div><h1>' . h($o['order_number']) . '</h1>'
                . '<div class="flex">' . badge($o['status']) . badge($o['payment_status']) . '</div></div>';
            $body .= '<div class="flex">'
                . '<a href="?r=invoice&id=' . $oid . '" class="btn secondary small">Print invoice</a>';

            // Cancel button (shop: eligible unpaid order)
            if ($u['role'] === 'shop'
                && (int)$o['shop_id'] === (int)$u['id']
                && in_array('cancelled', order_next_statuses($o, $u), true)) {
                $body .= '<form method="post" class="form-reset">'
                    . csrf_field()
                    . '<input type="hidden" name="_action" value="cancel">'
                    . '<button class="btn small danger" data-confirm="Cancel this order?">&#10007; Cancel order</button>'
                    . '</form>';
            }
            // Reorder button
            if ($u['role'] === 'shop') {
                $body .= '<form method="post" action="?r=reorder" class="form-reset">'
                    . csrf_field()
                    . '<input type="hidden" name="order_id" value="' . $oid . '">'
                    . '<button class="btn small secondary">Reorder</button>'
                    . '</form>';
            }
            $body .= '</div></div>';

            // Details card
            $body .= '<div class="grid-2">';
            $body .= '<div class="card"><h3>Contact &amp; location</h3>'
                . '<p>' . h($o['state']) . ', ' . h($o['town']) . ', ' . h($o['area']) . '</p>'
                . '<p>Contact: ' . h($o['contact_phone']) . '</p>'
                . (!empty($o['landmark']) ? '<p>Landmark: ' . h($o['landmark']) . '</p>' : '')
                . '<p class="text-muted">Collection, transport and delivery are coordinated directly with the supplier outside DUKIVARA.</p>'
                . '</div>';
            $body .= '<div class="card"><h3>Payment</h3>'
                . '<p>Method: <strong>' . badge($o['payment_method']) . '</strong></p>'
                . '<p>Status: ' . badge($o['payment_status']) . '</p>'
                . ($paystackTransaction && !empty($paystackTransaction['reference'])
                    ? '<p>Paystack reference: <strong>' . h($paystackTransaction['reference']) . '</strong></p>'
                    : '')
                . ($paystackTransaction && !empty($paystackTransaction['provider_status'])
                    ? '<p>Provider status: ' . badge((string)$paystackTransaction['provider_status']) . '</p>'
                    : '')
                . '<p>Subtotal: ' . money($o['subtotal']) . '</p>'
                . '<p>Delivery fee: ' . money($o['delivery_fee']) . '</p>'
                . '<p>Total: <strong>' . money($o['total']) . '</strong></p>'
                . ($o['notes'] ? '<p class="text-muted">Notes: ' . h($o['notes']) . '</p>' : '')
                . '<p>Fulfilment status: ' . badge((string)$o['status']) . '</p>'
                . '<p class="text-muted">Collection and transport are coordinated directly with the supplier.</p>'
                . (!empty($o['delivery_note']) ? '<p>Fulfilment note: ' . h($o['delivery_note']) . '</p>' : '')
                . ($receiptAvailable && $orderReceipt
                    ? '<p>Retailer receipt confirmed: ' . h(substr((string)$orderReceipt['confirmed_at'], 0, 19)) . '</p>'
                    : ($receiptAvailable && $o['status'] === 'ready_for_fulfilment'
                        ? '<p>Retailer receipt confirmation: <strong>Awaiting</strong></p>'
                        : ''))
                . '</div>';
            $body .= '</div>';

            if ($u['role'] === 'admin' && $o['payment_method'] === 'paystack'
                && in_array($o['payment_status'], ['paid', 'partially_refunded'], true)) {
                $refundStmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM fp_refunds WHERE order_id=?');
                $refundStmt->execute([$oid]);
                $refundedMinor = CommissionService::moneyToMinor((string)$refundStmt->fetchColumn());
                $remainingRefundMinor = max(0, CommissionService::moneyToMinor((string)$o['total']) - $refundedMinor);
                $resolvedRefundDispute = false;
                $requiresResolvedIssue = in_array($o['status'], ['completed', 'delivered'], true);
                if ($requiresResolvedIssue && $receiptAvailable) {
                    $disputeStmt = db()->prepare(
                        "SELECT id FROM fp_delivery_disputes WHERE order_id=? AND status='resolved' AND resolution='refunded' ORDER BY id DESC LIMIT 1"
                    );
                    $disputeStmt->execute([$oid]);
                    $resolvedRefundDispute = (bool)$disputeStmt->fetchColumn();
                }
                $canRecordRefund = $remainingRefundMinor > 0
                    && (!$requiresResolvedIssue || $resolvedRefundDispute);
                $body .= '<div class="card mt-2"><div class="card-header"><h2>Refund settlement</h2></div>'
                    . '<p>Refunded: <strong>' . money(CommissionService::minorToMoney($refundedMinor)) . '</strong>'
                    . ' &middot; Remaining: <strong>' . money(CommissionService::minorToMoney($remainingRefundMinor)) . '</strong></p>';
                if ($requiresResolvedIssue && !$resolvedRefundDispute) {
                    $body .= '<div class="alert alert-warning">A completed or legacy delivered order can be refunded only after an administrator resolves an order issue with the refunded resolution.</div>';
                } elseif ($canRecordRefund) {
                    $body .= '<p class="text-muted">Leave the amount at the remaining total for a full refund, or enter a smaller amount for a partial refund. Commission and any generated or paid payout are adjusted in the same transaction.</p>'
                        . '<form method="post">' . csrf_field()
                        . '<input type="hidden" name="_action" value="admin_refund">'
                        . '<div class="form-row"><div class="form-group"><label>Refund amount<input type="number" name="refund_amount" min="0.01" max="'
                        . h(CommissionService::minorToMoney($remainingRefundMinor)) . '" step="0.01" value="'
                        . h(CommissionService::minorToMoney($remainingRefundMinor)) . '" required></label></div>'
                        . '<div class="form-group"><label>Paystack refund reference<input type="text" name="refund_reference" maxlength="120" required></label></div></div>'
                        . '<div class="form-group"><label>Reason<input type="text" name="refund_reason" maxlength="255" required></label></div>'
                        . '<button class="btn amber" type="submit">Record refund</button></form>';
                } elseif ($remainingRefundMinor > 0) {
                    $body .= '<div class="alert alert-info">Refunds are unavailable until the order issue and refund requirements are complete.</div>';
                }
                $body .= '</div>';
            }

            // Items table
            $body .= '<div class="card mt-2"><div class="card-header"><h2>Items</h2><span class="text-muted">Supplier: ' . h($o['wholesaler_name']) . '</span></div>';
            $body .= '<div class="table-wrap"><table><thead><tr><th>Product</th><th>Unit</th><th>Qty</th><th>Unit price</th><th>Line total</th></tr></thead><tbody>';
            foreach ($lines as $li) {
                $body .= '<tr>'
                    . '<td>' . h($li['product_name']) . '</td>'
                    . '<td>' . h($li['unit']) . '</td>'
                    . '<td>' . (int)$li['quantity'] . '</td>'
                    . '<td>' . money($li['unit_price']) . '</td>'
                    . '<td>' . money($li['line_total']) . '</td>'
                    . '</tr>';
            }
            $body .= '</tbody></table></div></div>';

            if ($receiptAvailable && $u['role'] === 'shop' && (int)$o['shop_id'] === (int)$u['id']
                && in_array($o['status'], ['ready_for_fulfilment', 'delivered'], true)) {
                $body .= '<div class="card mt-2" id="receipt"><div class="card-header"><h2>Receipt and order issues</h2></div>';
                if ($orderReceipt) {
                    $body .= '<div class="alert alert-success"><strong>Receipt confirmed</strong> &middot; '
                        . h(substr((string)$orderReceipt['confirmed_at'], 0, 19)) . '</div>';
                } else {
                    $body .= '<p>Confirm that you received this fulfilment. Confirmation completes the order.</p>'
                        . '<form method="post" class="form-reset">' . csrf_field()
                        . '<input type="hidden" name="_action" value="confirm_receipt">'
                        . '<button class="btn" type="submit">Confirm receipt</button></form>';
                }
                $body .= '<details class="mt-2" open><summary>Report an order issue</summary>'
                    . '<p class="text-muted">Select every affected item to report an issue with them.</p>'
                    . '<form method="post">' . csrf_field()
                    . '<input type="hidden" name="_action" value="create_delivery_dispute">'
                    . '<div class="form-group"><label>Problem type<select name="category" required>'
                    . '<option value="">Choose a problem&hellip;</option>'
                    . '<option value="not_received">Item not received</option>'
                    . '<option value="missing_items">Missing items or quantity</option>'
                    . '<option value="damaged">Damaged item</option>'
                    . '<option value="incorrect">Incorrect item</option>'
                    . '<option value="incomplete">Incomplete fulfilment</option>'
                    . '</select></label></div><div class="form-group"><label>Affected items</label>';
                foreach ($lines as $li) {
                    $body .= '<label class="checkbox-label"><input type="checkbox" name="item_ids[]" value="'
                        . (int)$li['id'] . '"> ' . h($li['product_name']) . ' &times; ' . (int)$li['quantity'] . '</label>';
                }
                $body .= '</div><div class="form-group"><label>Details<textarea name="details" minlength="10" maxlength="2000" rows="4" required></textarea></label></div>'
                    . '<button class="btn amber" type="submit">Submit order issue</button></form></details></div>';
            }

            if ($receiptAvailable && $orderDisputes) {
                $body .= '<div class="card mt-2" id="disputes"><div class="card-header"><h2>Order issues</h2></div>';
                foreach ($orderDisputes as $dispute) {
                    $body .= '<article class="review-block"><div class="flex">'
                        . '<strong>' . h(human_status((string)$dispute['category'])) . '</strong>'
                        . badge((string)$dispute['status']) . '</div>'
                        . '<p>' . nl2br(h((string)$dispute['details'])) . '</p>'
                        . '<p class="text-muted">Submitted ' . h(substr((string)$dispute['created_at'], 0, 19)) . '</p>';
                    if (!empty($dispute['resolution'])) {
                        $body .= '<p><strong>Resolution:</strong> ' . h(human_status((string)$dispute['resolution'])) . '</p>'
                            . '<p>' . nl2br(h((string)$dispute['resolution_notes'])) . '</p>';
                    }
                    if ($u['role'] === 'admin') {
                        $body .= '<a class="btn small secondary" href="?r=admin-disputes&amp;id=' . (int)$dispute['id'] . '">Review order issue</a>';
                    }
                    $body .= '</article>';
                }
                $body .= '</div>';
            }

            // Timeline
            $body .= '<div class="card mt-2"><div class="card-header"><h2>Status history</h2></div>'
                . '<ul class="timeline">';
            foreach ($history as $h2) {
                $isDone = in_array($h2['new_status'], ['completed', 'delivered', 'paid'], true);
                $body .= '<li>'
                    . '<div class="timeline-dot ' . ($isDone ? 'done' : 'active') . '"></div>'
                    . '<div class="timeline-body">'
                    . '<div class="timeline-title">' . badge($h2['new_status'])
                    . ($h2['old_status'] ? ' <span class="text-muted">(from ' . h($h2['old_status']) . ')</span>' : '')
                    . '</div>'
                    . '<div class="timeline-meta">' . h($h2['actor_name'] ?: 'System') . ' &middot; ' . h(substr($h2['created_at'],0,16))
                    . ($h2['reason'] ? ' &middot; ' . h($h2['reason']) : '')
                    . '</div>'
                    . '</div></li>';
            }
            $body .= '</ul></div>';

            // Legacy payment references are retained as read-only history.
            if ($payments) {
                $body .= '<div class="card mt-2"><div class="card-header"><h2>Legacy payment references (read-only)</h2></div>';
                $body .= '<div class="table-wrap"><table><thead><tr><th>Transaction ID</th><th>Sender</th><th>Status</th><th>Date</th><th>Reason</th></tr></thead><tbody>';
                foreach ($payments as $pm) {
                    $body .= '<tr>'
                        . '<td>' . h($pm['transaction_id']) . '</td>'
                        . '<td>' . h($pm['sender_phone']) . '</td>'
                        . '<td>' . badge($pm['status']) . '</td>'
                        . '<td>' . h(substr($pm['created_at'],0,16)) . '</td>'
                        . '<td>' . h($pm['reason'] ?: '—') . '</td>'
                        . '</tr>';
                }
                $body .= '</tbody></table></div></div>';
            }

            if ($o['payment_method'] === 'paystack') {
                if (in_array($o['payment_status'], ['paid', 'partially_refunded'], true)) {
                    $body .= '<div class="alert alert-success"><strong>Paystack payment verified.</strong>'
                        . (!empty($paystackTransaction['reference']) ? ' Reference: ' . h($paystackTransaction['reference']) : '')
                        . '</div>';
                } elseif (in_array($o['status'], ['pending_payment', 'placed'], true)) {
                    $body .= '<div class="card mt-2"><div class="card-header"><h2>Pay with Paystack</h2></div>'
                        . '<p>Payment status: ' . badge($o['payment_status']) . '</p>'
                        . '<div class="alert alert-info">Pay <strong>' . money($o['total']) . '</strong> securely with Paystack. If a checkout is already open, this will resume it.</div>'
                        . '<form method="post">' . csrf_field()
                        . '<input type="hidden" name="_action" value="paystack_retry">'
                        . '<button class="btn">' . ($o['payment_status'] === 'pending' ? 'Continue Paystack payment' : 'Pay with Paystack') . '</button>'
                        . '</form>';
                    // One-click reconciliation for a payment Paystack already
                    // accepted but that has not settled locally yet.
                    if ($paystackTransaction && !empty($paystackTransaction['reference'])
                        && in_array($paystackTransaction['status'], ['pending', 'initializing'], true)) {
                        $body .= '<form method="post" class="mt-1">' . csrf_field()
                            . '<input type="hidden" name="_action" value="paystack_verify">'
                            . '<input type="hidden" name="reference" value="' . h((string)$paystackTransaction['reference']) . '">'
                            . '<button class="btn secondary">Verify / re-check payment</button>'
                            . '</form>';
                    }
                    $body .= '</div>';
                } else {
                    $body .= '<div class="alert alert-warning">This Paystack order is not awaiting payment. Current payment status: '
                        . badge($o['payment_status']) . '</div>';
                }
            }


            page('Order ' . h($o['order_number']), $body);
            break;

        /* =====================================================
           INVOICE (printable)
           ===================================================== */
        case 'invoice':
            $u = require_login();
            $oid = (int)($_GET['id'] ?? 0);
            $stm = db()->prepare(
                'SELECT o.*,
                        w.business_name AS wholesaler_name, w.phone AS wholesaler_phone,
                        COALESCE(s.business_name, o.guest_name, \'Guest\') AS shop_name,
                        COALESCE(s.name, o.guest_name) AS shop_contact,
                        COALESCE(s.phone, o.contact_phone) AS shop_phone
                 FROM fp_orders o
                 JOIN fp_users w ON w.id=o.wholesaler_id
                 LEFT JOIN fp_users s ON s.id=o.shop_id
                 WHERE o.id=?'
            );
            $stm->execute([$oid]);
            $o = $stm->fetch();
            if (!$o || !order_access($o, $u)) {
                abort_request(403, 'Access denied', 'That invoice is not available to your account.', '?r=dashboard', 'Go to dashboard');
            }

            $lines = db()->prepare('SELECT * FROM fp_order_items WHERE order_id=?');
            $lines->execute([$oid]);
            $lines = $lines->fetchAll();

            $body = '<div class="invoice">';
            $body .= '<div class="invoice-head">'
                . '<div><img class="invoice-logo" src="assets/dukivara-logo.png" alt="DUKIVARA"><div>Ghana &middot; Keep your shelves full.</div></div>'
                . '<div class="invoice-meta"><h2>INVOICE</h2><strong>' . h($o['order_number']) . '</strong><div>' . h(substr($o['created_at'],0,10)) . '</div></div>'
                . '</div><hr>';
            $body .= '<div class="invoice-parties">'
                . '<div><strong>Supplier</strong><div>' . h($o['wholesaler_name']) . '</div><div>' . h($o['wholesaler_phone']) . '</div></div>'
                . '<div><strong>Bill to</strong><div>' . h($o['shop_name']) . '</div><div>' . h($o['shop_contact']) . '</div>'
                . '<div>' . h($o['state']) . ', ' . h($o['town']) . ', ' . h($o['area']) . '</div>'
                . '<div>' . h($o['landmark']) . '</div><div>' . h($o['contact_phone']) . '</div></div>'
                . '</div><hr>';
            $body .= '<div class="table-wrap"><table><thead><tr><th>Product</th><th>Unit</th><th>Qty</th><th>Unit price</th><th>Line total</th></tr></thead><tbody>';
            foreach ($lines as $li) {
                $body .= '<tr>'
                    . '<td>' . h($li['product_name']) . '</td>'
                    . '<td>' . h($li['unit']) . '</td>'
                    . '<td>' . (int)$li['quantity'] . '</td>'
                    . '<td>' . money($li['unit_price']) . '</td>'
                    . '<td>' . money($li['line_total']) . '</td>'
                    . '</tr>';
            }
            $body .= '</tbody></table></div>';
            $body .= '<div class="invoice-total">'
                . '<div>Subtotal: ' . money($o['subtotal']) . '</div>'
                . '<div>Delivery fee: ' . money($o['delivery_fee']) . '</div>'
                . '<div class="grand">Total: ' . money($o['total']) . '</div></div>';
            $body .= '<hr><div>Payment method: ' . h(human_status($o['payment_method'])) . ' &middot; Status: ' . h(human_status($o['payment_status'])) . '</div>'
                . '<div>Fulfilment: coordinated directly with the supplier outside DUKIVARA.</div>';
            $body .= '<div class="no-print mt-2"><button class="btn secondary" data-print>Print / Save as PDF</button></div>';
            $body .= '</div>';

            page('Invoice ' . h($o['order_number']), $body);
            break;

        /* =====================================================
           SHOP: reorder
           ===================================================== */
        case 'reorder':
            $u = require_verified_retailer();
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                go('orders');
            }
            $origOid = (int)($_POST['order_id'] ?? 0);
            $stm = db()->prepare('SELECT * FROM fp_orders WHERE id=? AND shop_id=?');
            $stm->execute([$origOid, $u['id']]);
            $origOrder = $stm->fetch();
            if (!$origOrder) {
                flash('Order not found.', 'error');
                go('orders');
            }

            $items = db()->prepare('SELECT * FROM fp_order_items WHERE order_id=?');
            $items->execute([$origOid]);
            $origItems = $items->fetchAll();

            $cid = cart_id((int)$u['id']);
            $added = 0;
            $skipped = [];

            foreach ($origItems as $li) {
                if (!$li['product_id']) {
                    $skipped[] = $li['product_name'] . ' (product removed)';
                    continue;
                }
                $pStm = db()->prepare(
                    "SELECT p.id, p.min_order_qty, p.stock_qty, p.name, p.active
                     FROM fp_products p JOIN fp_users w ON w.id=p.wholesaler_id
                     WHERE p.id=? AND p.active=1 AND w.role='wholesaler' AND w.status='verified'"
                );
                $pStm->execute([$li['product_id']]);
                $p = $pStm->fetch();

                if (!$p) {
                    $skipped[] = $li['product_name'] . ' (unavailable)';
                    continue;
                }
                if ((int)$p['stock_qty'] < (int)$p['min_order_qty']) {
                    $skipped[] = $li['product_name'] . ' (out of stock)';
                    continue;
                }

                $qty = max((int)$p['min_order_qty'], min((int)$p['stock_qty'], (int)$li['quantity']));
                $ex = db()->prepare(
                    'SELECT id, quantity FROM fp_cart_items WHERE cart_id=? AND product_id=? LIMIT 1'
                );
                $ex->execute([$cid, $li['product_id']]);
                $existing = $ex->fetch();
                if ($existing) {
                    db()->prepare('UPDATE fp_cart_items SET quantity=LEAST(?,quantity+?) WHERE id=?')
                        ->execute([(int)$p['stock_qty'], $qty, (int)$existing['id']]);
                } else {
                    db()->prepare('INSERT INTO fp_cart_items(cart_id,product_id,quantity) VALUES(?,?,?)')
                        ->execute([$cid, $li['product_id'], $qty]);
                }
                $added++;
            }

            if ($added > 0) {
                $msg = $added . ' item(s) added to your cart.';
                if ($skipped) {
                    $msg .= ' Skipped: ' . implode(', ', $skipped) . '.';
                }
                flash($msg, 'success');
            } else {
                flash('No items could be added. ' . implode(', ', $skipped), 'warning');
            }
            go('cart');
            break;

        /* =====================================================
           SHOP: profile
           ===================================================== */
        case 'profile':
            $u = require_role(['shop', 'wholesaler', 'admin']);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = (string)($_POST['_action'] ?? 'profile');
                if ($action === 'request_email_verification') {
                    $result = contact_verification_service()->requestContactVerification(
                        (int)$u['id'],
                        (string)($_POST['email'] ?? ''),
                        $_SERVER['REMOTE_ADDR'] ?? 'unknown'
                    );
                    flash($result[1], $result[0] ? 'success' : 'error');
                    go('profile');
                }
                if ($u['role'] === 'admin') {
                    $fresh = account_service()->updateAdminProfile(
                        (int)$u['id'],
                        $_POST['name'] ?? null,
                        $_POST['phone'] ?? null
                    );
                    $_SESSION['user'] = $fresh;
                    $_SESSION['auth_version'] = (int)($fresh['session_version'] ?? 1);
                    flash('Profile updated.', 'success');
                    go('profile');
                }

                foreach (['name', 'business_name', 'business_type', 'state', 'town', 'area', 'landmark', 'phone'] as $field) {
                    if (array_key_exists($field, $_POST) && !is_string($_POST[$field])) {
                        throw new RuntimeException('One or more profile fields are invalid.');
                    }
                }
                $name     = trim($_POST['name'] ?? $u['name']);
                $biz      = trim($_POST['business_name'] ?? '');
                $bizType  = trim($_POST['business_type'] ?? '');
                $state    = trim($_POST['state'] ?? '');
                $town     = trim($_POST['town'] ?? '');
                $area     = trim($_POST['area'] ?? '');
                $landmark = trim($_POST['landmark'] ?? '');

                if ($biz === '' || $state === '' || $town === '' || $area === ''
                    || ($u['role'] === 'wholesaler' && $name === '')) {
                    flash('Business name, state, town and area are required.', 'error');
                    go('profile');
                }
                if ($u['role'] === 'shop') {
                    if (!in_array($bizType, ['Retail shop','Kiosk','Restaurant','Small hotel'], true)) {
                        $bizType = 'Retail shop';
                    }
                    $phone = PhoneNumber::normalizeRetailer(trim($_POST['phone'] ?? ''));
                    if (!PhoneNumber::isValidRetailer($phone) || account_service()->phoneInUse($phone, (int)$u['id'])) {
                        flash('Enter a valid phone number that is not already in use.', 'error');
                        go('profile');
                    }
                    db()->prepare(
                        'UPDATE fp_users SET business_name=?,business_type=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?,phone_verified_at=NULL,session_version=session_version+1
                         WHERE id=? AND role=\'shop\''
                    )->execute([$biz, $bizType, $state, $town, $area, $landmark, $phone, $phone, $u['id']]);
                } else {
                    $phone = normalize_phone(trim($_POST['phone'] ?? ''));
                    if (!PhoneNumber::isValidRetailer($phone) || account_service()->phoneInUse($phone, (int)$u['id'])) {
                        flash('Enter a valid Ghana phone number that is not already in use.', 'error');
                        go('profile');
                    }
                    db()->prepare(
                        'UPDATE fp_users SET name=?,business_name=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?,phone_verified_at=NULL,session_version=session_version+1
                         WHERE id=? AND role=\'wholesaler\''
                    )->execute([$name, $biz, $state, $town, $area, $landmark, $phone, $phone, $u['id']]);
                }
                $fresh = db()->prepare('SELECT * FROM fp_users WHERE id=?');
                $fresh->execute([$u['id']]);
                $_SESSION['user'] = $fresh->fetch();
                $_SESSION['auth_version'] = (int)($_SESSION['user']['session_version'] ?? 1);

                audit('profile_updated', 'user', (int)$u['id']);
                flash('Profile updated.', 'success');
                go('profile');
            }

            $isWholesaler = $u['role'] === 'wholesaler';
            $isBusiness = in_array($u['role'], ['shop', 'wholesaler'], true);
            $profileTitle = match ($u['role']) {
                'wholesaler' => 'Wholesaler profile',
                'admin' => 'Administrator profile',
                default => 'Shop profile',
            };
            $body = '<div class="heading"><h1>' . h($profileTitle) . '</h1></div>'
                . '<div class="card"><form method="post">' . csrf_field()
                . '<input type="hidden" name="_action" value="profile">';
            if ($isWholesaler || $u['role'] === 'admin') {
                $body .= '<div class="form-group"><label>Contact name<input type="text" name="name" value="' . h($u['name']) . '" maxlength="120" required></label></div>';
            }
            if ($isBusiness) {
                $body .= '<div class="form-row">'
                    . '<div class="form-group"><label>Business name<input type="text" name="business_name" value="' . h($u['business_name']) . '" required></label></div>';
            }
            if ($u['role'] === 'shop') {
                $body .= '<div class="form-group"><label>Business type<select name="business_type"><option' . ($u['business_type'] === 'Retail shop' ? ' selected' : '') . '>Retail shop</option><option' . ($u['business_type'] === 'Kiosk' ? ' selected' : '') . '>Kiosk</option><option' . ($u['business_type'] === 'Restaurant' ? ' selected' : '') . '>Restaurant</option><option' . ($u['business_type'] === 'Small hotel' ? ' selected' : '') . '>Small hotel</option></select></label></div>';
            }
            if ($isBusiness) {
                $body .= '</div>';
            }
            $body .= '<div class="form-group"><label>Contact phone<input type="tel" name="phone" maxlength="30" value="' . h($u['phone']) . '" required></label></div>';
            if ($isBusiness) {
                $body .= '<div class="form-row">'
                    . '<div class="form-group"><label>State<input type="text" name="state" value="' . h($u['state']) . '" required></label></div>'
                    . '<div class="form-group"><label>Town<input type="text" name="town" value="' . h($u['town']) . '" required></label></div>'
                    . '</div>'
                    . '<div class="form-row">'
                    . '<div class="form-group"><label>Area<input type="text" name="area" value="' . h($u['area']) . '" required></label></div>'
                    . '<div class="form-group"><label>Landmark<input type="text" name="landmark" maxlength="255" value="' . h($u['landmark']) . '"></label></div>'
                    . '</div>';
            }
            $body .= '<button class="btn">Save profile</button></form></div>';
            $phone = (string)($u['phone_e164'] ?: $u['phone']);
            $email = (string)($u['email'] ?? '');
            $emailVerified = !empty($u['email_verified_at']);
            $body .= '<div class="card mt-2"><h2>Contact &amp; email verification</h2>'
                . '<p class="text-muted">Your email address is used to sign in, so it must be verified. A new email becomes active only after verification.</p>'
                . '<div class="contact-status-grid">'
                . '<div><span class="section-eyebrow">Phone (contact &amp; fulfilment)</span><strong>' . h($phone) . '</strong></div>'
                . '<div><span class="section-eyebrow">Email (sign-in)</span><strong>' . h($email !== '' ? $email : 'Not added') . '</strong><span class="status-pill ' . ($emailVerified ? 'is-verified' : 'is-pending') . '">' . ($emailVerified ? 'Verified' : 'Not verified') . '</span></div>'
                . '</div>'
                . '<div class="contact-verification-grid">'
                . '<section class="contact-verification-option"><h3>Add or change email</h3>'
                . (!auth_notifier()->emailConfigured() ? '<p class="alert alert-warning">Email delivery is not configured. An administrator can verify the address instead.</p>' : '')
                . '<form method="post">' . csrf_field()
                . '<input type="hidden" name="_action" value="request_email_verification">'
                . '<div class="form-group"><label>Email address<input type="email" name="email" value="' . h($email) . '" maxlength="254" required autocomplete="email"></label></div>'
                . '<button class="btn w-100"' . (auth_notifier()->emailConfigured() ? '' : ' disabled') . '>Send verification link</button></form></section>'
                . '</div><p class="mt-2"><a class="btn small secondary" href="?r=verify-contact">Enter a verification link</a></p></div>';
            $body .= '<div class="card mt-2"><p><a href="?r=change-password">Change password</a></p></div>';

            page('Profile', $body);
            break;


        /* =====================================================
           NOTIFICATIONS (all roles)
           ===================================================== */
        case 'notifications':
            $u = require_login();

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';
                if ($action === 'mark_one') {
                    $nid = (int)($_POST['notification_id'] ?? 0);
                    db()->prepare('UPDATE fp_notifications SET read_at=NOW() WHERE id=? AND user_id=?')
                        ->execute([$nid, $u['id']]);
                    flash('Marked as read.', 'success');
                } elseif ($action === 'mark_all') {
                    db()->prepare('UPDATE fp_notifications SET read_at=NOW() WHERE user_id=? AND read_at IS NULL')
                        ->execute([$u['id']]);
                    flash('All notifications marked as read.', 'success');
                } elseif ($action === 'delete_one') {
                    db()->prepare('DELETE FROM fp_notifications WHERE id=? AND user_id=?')
                        ->execute([(int)($_POST['notification_id'] ?? 0), $u['id']]);
                    flash('Notification deleted.', 'success');
                    go('notifications');
                } elseif ($action === 'delete_all') {
                    db()->prepare('DELETE FROM fp_notifications WHERE user_id=?')->execute([$u['id']]);
                    flash('All notifications deleted.', 'success');
                    go('notifications');
                }
                go('notifications');
            }

            [$eventScope, $linkScope] = active_notification_scope();
            $stm = db()->prepare(
                'SELECT * FROM fp_notifications WHERE user_id=? AND ' . $eventScope . ' AND ' . $linkScope . ' ORDER BY created_at DESC LIMIT 100'
            );
            $stm->execute([$u['id']]);
            $notifs = $stm->fetchAll();

            $unread = array_filter($notifs, fn($n) => !$n['read_at']);

            $body = '<div class="heading"><h1>Notifications</h1>';
            if ($unread) {
                $body .= '<form method="post" class="form-reset">' . csrf_field()
                    . '<input type="hidden" name="_action" value="mark_all">'
                    . '<button class="btn secondary small">Mark all read</button>'
                    . '</form>';
            }
            if ($notifs) {
                $body .= '<form method="post" class="form-reset">' . csrf_field()
                    . '<input type="hidden" name="_action" value="delete_all">'
                    . '<button class="btn danger small" data-confirm="Delete all notifications?">Delete all</button>'
                    . '</form>';
            }
            $body .= '</div>';

            if (!$notifs) {
                $body .= '<div class="empty-state"><div class="icon">&#9993;</div><p>No notifications yet.</p></div>';
            } else {
                $body .= '<div class="card p-0">';
                foreach ($notifs as $n) {
                    $isUnread = !$n['read_at'];
                    $body .= '<div class="order-row' . ($isUnread ? ' is-unread' : '') . '">';
                    $body .= '<div>';
                    $body .= '<div class="order-num">';
                    if ($isUnread) $body .= '<span class="unread-dot">&bull;</span>';
                    $body .= h($n['title']) . '</div>';
                    $body .= '<div class="order-info">' . h($n['message']) . '</div>';
                    $body .= '<div class="text-muted notification-time">' . h(substr($n['created_at'],0,16)) . '</div>';
                    $body .= '</div>';
                    $body .= '<div class="flex">';
                    if ($n['link']) {
                        $body .= '<a href="' . h($n['link']) . '" class="btn small secondary">Open</a>';
                    }
                    if ($isUnread) {
                        $body .= '<form method="post" class="form-reset">' . csrf_field()
                            . '<input type="hidden" name="_action" value="mark_one">'
                            . '<input type="hidden" name="notification_id" value="' . (int)$n['id'] . '">'
                            . '<button class="btn small secondary">Mark read</button>'
                            . '</form>';
                    }
                    $body .= '<form method="post" class="form-reset">' . csrf_field()
                        . '<input type="hidden" name="_action" value="delete_one">'
                        . '<input type="hidden" name="notification_id" value="' . (int)$n['id'] . '">'
                        . '<button class="btn small danger" data-confirm="Delete this notification?">Delete</button>'
                        . '</form>';
                    $body .= '</div></div>';
                }
                $body .= '</div>';
            }

            page('Notifications', $body);
            break;

        /* =====================================================
           WHOLESALER: products
           ===================================================== */
        case 'products':
            $u = require_verified_wholesaler();

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                foreach (['name', 'brand', 'description', 'unit', 'category_id', 'price', 'min_order_qty', 'stock_qty'] as $field) {
                    if (isset($_POST[$field]) && !is_string($_POST[$field])) {
                        throw new RuntimeException('Product fields must contain single text values.');
                    }
                }
                $name     = trim($_POST['name'] ?? '');
                $brand    = trim($_POST['brand'] ?? '');
                $desc     = trim($_POST['description'] ?? '');
                $unit     = trim($_POST['unit'] ?? 'piece');
                $categoryValue = trim($_POST['category_id'] ?? '');
                $catId = null;
                if ($categoryValue !== '') {
                    if (!ctype_digit($categoryValue) || (int)$categoryValue < 1) {
                        throw new RuntimeException('Choose a valid product category.');
                    }
                    $catId = (int)$categoryValue;
                }
                $priceValue = $_POST['price'] ?? '';
                $minQtyValue = $_POST['min_order_qty'] ?? '1';
                $stockQtyValue = $_POST['stock_qty'] ?? '0';
                if (!is_numeric($priceValue) || !is_finite((float)$priceValue)
                    || !ctype_digit($minQtyValue) || !ctype_digit($stockQtyValue)) {
                    throw new RuntimeException('Enter valid price, minimum-order and stock values.');
                }
                $price    = (float)$priceValue;
                $minQty   = (int)$minQtyValue;
                $stockQty = (int)$stockQtyValue;
                if (isset($_POST['active']) && !in_array($_POST['active'], ['0', '1'], true)) {
                    throw new RuntimeException('Choose a valid product status.');
                }
                $active = ($_POST['active'] ?? '0') === '1' ? 1 : 0;

                if ($name === '' || mb_strlen($name, 'UTF-8') > 180
                    || mb_strlen($brand, 'UTF-8') > 100 || mb_strlen($desc, 'UTF-8') > 10000
                    || $unit === '' || mb_strlen($unit, 'UTF-8') > 60
                    || $price <= 0 || $price > 999999999999.99 || $minQty < 1 || $stockQty < 0) {
                    flash('Enter a product name, positive price, minimum quantity >= 1, and non-negative stock.', 'error');
                    go('products');
                }

                $existingIdRaw = $_POST['product_id'] ?? '0';
                if (!is_string($existingIdRaw) || !ctype_digit($existingIdRaw)) {
                    throw new RuntimeException('Choose a valid product.');
                }
                $existingId = (int)$existingIdRaw;
                $stockBefore = $_POST['stock_qty_before'] ?? null;
                if ($existingId > 0) {
                    if (!is_string($stockBefore) || !ctype_digit($stockBefore)) {
                        flash('This product changed while you were editing. Reload the page and try again.', 'error');
                        go('products');
                    }
                    $stockCheck = db()->prepare('SELECT stock_qty FROM fp_products WHERE id=? AND wholesaler_id=?');
                    $stockCheck->execute([$existingId, $u['id']]);
                    $currentStock = $stockCheck->fetchColumn();
                    if ($currentStock === false || (int)$currentStock !== (int)$stockBefore) {
                        flash('Stock changed while you were editing. Reload the page before saving.', 'error');
                        go('products');
                    }
                }
                if ($catId !== null) {
                    $categoryCheck = db()->prepare('SELECT active FROM fp_categories WHERE id=?');
                    $categoryCheck->execute([$catId]);
                    $categoryActive = $categoryCheck->fetchColumn();
                    $sameExistingCategory = false;
                    if ($existingId > 0 && $categoryActive !== false && !(int)$categoryActive) {
                        $currentCategory = db()->prepare(
                            'SELECT category_id FROM fp_products WHERE id=? AND wholesaler_id=?'
                        );
                        $currentCategory->execute([$existingId, $u['id']]);
                        $sameExistingCategory = (int)$currentCategory->fetchColumn() === $catId;
                    }
                    if ($categoryActive === false || (!(int)$categoryActive && !$sameExistingCategory)) {
                        throw new RuntimeException('Choose an active category. An existing archived category can only be retained.');
                    }
                }

                // Handle optional image upload with MIME validation
                $newImagePath = null;
                $imageFile = $_FILES['image'] ?? null;
                $imageError = (int)($imageFile['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($imageError !== UPLOAD_ERR_NO_FILE) {
                    if ($imageError !== UPLOAD_ERR_OK || empty($imageFile['tmp_name'])) {
                        flash('Image upload failed. Use a JPEG, PNG or WebP image under 1 MB and try again.', 'error');
                        go('products');
                    }
                    if ((int)($imageFile['size'] ?? 0) > 1_048_576) {
                        flash('Image must be under 1 MB.', 'error');
                        go('products');
                    }

                    $allowed = ['image/jpeg', 'image/png', 'image/webp'];
                    $fi = new finfo(FILEINFO_MIME_TYPE);
                    $detectedMime = $fi->file($imageFile['tmp_name']);
                    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    $imageInfo = getimagesize($imageFile['tmp_name']);
                    if (
                        !in_array($detectedMime, $allowed, true)
                        || $imageInfo === false
                        || ($imageInfo['mime'] ?? null) !== $detectedMime
                    ) {
                        flash('Only JPEG, PNG and WebP images are allowed.', 'error');
                        go('products');
                    }

                    UploadScanner::scan($imageFile['tmp_name']);

                    $ext = $extMap[$detectedMime];
                    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
                    $uploadDir = __DIR__ . '/uploads/products/';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                        throw new RuntimeException('Could not prepare product image upload folder.');
                    }
                    if (!move_uploaded_file($imageFile['tmp_name'], $uploadDir . $filename)) {
                        throw new RuntimeException('Image upload failed. Check server write permissions.');
                    }
                    $newImagePath = 'products/' . $filename;
                }

                $db = db();
                $committed = false;
                $db->beginTransaction();
                try {
                    if ($existingId > 0) {
                        // Edit existing
                        $lock = $db->prepare('SELECT * FROM fp_products WHERE id=? AND wholesaler_id=? FOR UPDATE');
                        $lock->execute([$existingId, $u['id']]);
                        $old = $lock->fetch();
                        if (!$old) throw new RuntimeException('Product not found.');
                        if ((int)$old['stock_qty'] !== (int)$stockBefore) {
                            throw new RuntimeException('Stock changed while you were editing. Reload the page before saving.');
                        }

                        $imageSql = $newImagePath !== null ? ',image=?' : '';
                        $imageParam = $newImagePath !== null ? [$newImagePath] : [];
                        $update = $db->prepare(
                            'UPDATE fp_products SET name=?,brand=?,description=?,unit=?,category_id=?,'
                            . 'price=?,min_order_qty=?,stock_qty=?,active=?' . $imageSql
                            . ' WHERE id=? AND wholesaler_id=? AND stock_qty=?'
                        );
                        $update->execute(array_merge(
                            [$name,$brand,$desc,$unit,$catId,$price,$minQty,$stockQty,$active],
                            $imageParam,
                            [$existingId,$u['id'],(int)$stockBefore]
                        ));

                        if (abs((float)$old['price'] - $price) > 0.001) {
                            $db->prepare(
                                'INSERT INTO fp_price_history(product_id,old_price,new_price,changed_by) VALUES(?,?,?,?)'
                            )->execute([$existingId, $old['price'], $price, $u['id']]);
                        }

                        $delta = $stockQty - (int)$old['stock_qty'];
                        if ($delta !== 0) {
                            $db->prepare(
                                "INSERT INTO fp_inventory_movements(product_id,wholesaler_id,movement_type,"
                                . "quantity_change,stock_after,note,created_by) VALUES(?,?,'adjustment',?,?,?,?)"
                            )->execute([$existingId,$u['id'],$delta,$stockQty,'Manual stock adjustment',$u['id']]);
                        }

                        $db->commit();
                        $committed = true;
                        if ($newImagePath !== null && !empty($old['image']) && $old['image'] !== $newImagePath) {
                            $oldImage = realpath(__DIR__ . '/uploads/' . $old['image']);
                            $uploadRoot = realpath(__DIR__ . '/uploads/products');
                            if ($oldImage !== false && $uploadRoot !== false
                                && str_starts_with($oldImage, $uploadRoot . DIRECTORY_SEPARATOR)
                                && is_file($oldImage)) {
                                @unlink($oldImage);
                            }
                        }
                        audit('product_updated', 'product', $existingId);
                        flash('Product updated.', 'success');
                    } else {
                        // New product
                        $db->prepare(
                            'INSERT INTO fp_products(wholesaler_id,category_id,name,brand,description,unit,price,min_order_qty,stock_qty,active,image)'
                            . ' VALUES(?,?,?,?,?,?,?,?,?,?,?)'
                        )->execute([$u['id'],$catId,$name,$brand,$desc,$unit,$price,$minQty,$stockQty,$active,$newImagePath]);
                        $newId = (int)$db->lastInsertId();

                        if ($stockQty > 0) {
                            $db->prepare(
                                "INSERT INTO fp_inventory_movements(product_id,wholesaler_id,movement_type,"
                                . "quantity_change,stock_after,note,created_by) VALUES(?,?,'opening',?,?,?,?)"
                            )->execute([$newId,$u['id'],$stockQty,$stockQty,'Initial stock',$u['id']]);
                        }

                        $db->commit();
                        $committed = true;
                        audit('product_created', 'product', $newId);
                        flash('Product added to your catalogue.', 'success');
                    }
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    if (!$committed && $newImagePath !== null) {
                        $uploadedImage = __DIR__ . '/uploads/' . $newImagePath;
                        if (is_file($uploadedImage)) {
                            @unlink($uploadedImage);
                        }
                    }
                    throw $e;
                }
                go('products');
            }

            $categories = db()->query('SELECT id, name, active FROM fp_categories ORDER BY name')->fetchAll();
            $products   = db()->prepare(
                'SELECT p.*, c.name AS category_name FROM fp_products p
                 LEFT JOIN fp_categories c ON c.id=p.category_id
                 WHERE p.wholesaler_id=? ORDER BY p.name'
            );
            $products->execute([$u['id']]);
            $products = $products->fetchAll();

            $catOptions = '<option value="">No category</option>';
            foreach ($categories as $c) {
                if ($c['active']) {
                    $catOptions .= '<option value="' . (int)$c['id'] . '">' . h($c['name']) . '</option>';
                }
            }

            $body = '<div class="heading"><h1>Products</h1><span class="text-muted">' . count($products) . ' product(s)</span></div>';
            $body .= '<div class="alert alert-info">Active products appear in every verified shop&apos;s catalogue. Collection and transport are coordinated directly with each shop outside DUKIVARA.</div>';

            // Add product form
            $body .= '<div class="card mb-2"><div class="card-header"><h2>Add product</h2></div>'
                . '<form method="post" enctype="multipart/form-data">' . csrf_field()
                . '<div class="form-row">'
                . '<div class="form-group"><label>Product name<input type="text" name="name" required></label></div>'
                . '<div class="form-group"><label>Brand<input type="text" name="brand"></label></div>'
                . '</div>'
                . '<div class="form-group"><label>Description<textarea name="description" rows="2"></textarea></label></div>'
                . '<div class="form-row">'
                . '<div class="form-group"><label>Unit (piece, bag, carton...)<input type="text" name="unit" value="piece" required></label></div>'
                . '<div class="form-group"><label>Category<select name="category_id">' . $catOptions . '</select></label></div>'
                . '</div>'
                . '<div class="form-row-3">'
                . '<div class="form-group"><label>Price (GHS)<input type="number" name="price" step="0.01" min="0.01" required></label></div>'
                . '<div class="form-group"><label>Min order qty<input type="number" name="min_order_qty" value="1" min="1" required></label></div>'
                . '<div class="form-group"><label>Stock qty<input type="number" name="stock_qty" value="0" min="0" required></label></div>'
                . '</div>'
                . '<div class="form-group"><label>Product image (JPEG/PNG/WebP, max 1 MB)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label></div>'
                . '<div class="form-group"><label><input type="checkbox" name="active" value="1" checked> Active in catalogue</label></div>'
                . '<button class="btn">Add product</button>'
                . '</form></div>';

            // Product list
            if (!$products) {
                $body .= '<div class="empty-state"><div class="icon">&#9744;</div><p>No products yet.</p></div>';
            } else {
                foreach ($products as $p) {
                    $stockCls = $p['stock_qty'] <= 0 ? 'red' : ($p['stock_qty'] < 10 ? 'amber' : 'green');
                    $productCatOptions = '<option value="">No category</option>';
                    foreach ($categories as $category) {
                        $isCurrent = (int)$p['category_id'] === (int)$category['id'];
                        if ($category['active'] || $isCurrent) {
                            $selected = $isCurrent ? ' selected' : '';
                            $label = h($category['name']) . (!$category['active'] ? ' (archived)' : '');
                            $productCatOptions .= '<option value="' . (int)$category['id'] . '"' . $selected . '>' . $label . '</option>';
                        }
                    }
                    $body .= '<div class="card mb-1"><form method="post" enctype="multipart/form-data">' . csrf_field()
                        . '<input type="hidden" name="product_id" value="' . (int)$p['id'] . '">'
                        . '<input type="hidden" name="stock_qty_before" value="' . (int)$p['stock_qty'] . '">'
                        . '<div class="card-header">'
                        . '<div><strong>' . h($p['name']) . '</strong> '
                        . '<span class="text-muted">' . h($p['category_name'] ?? 'Uncategorised') . '</span>'
                        . ' <span class="' . $stockCls . ' stock-label">' . (int)$p['stock_qty'] . ' in stock</span></div>'
                        . '<div>' . badge($p['active'] ? 'active' : 'inactive') . '</div>'
                        . '</div>'
                        . ($p['image']
                            ? '<div class="managed-product-image"><img src="uploads/' . h($p['image']) . '" alt="' . h($p['name']) . '" loading="lazy" decoding="async"></div>'
                            : '')
                        . '<div class="form-row">'
                        . '<div class="form-group"><label>Name<input type="text" name="name" value="' . h($p['name']) . '" required></label></div>'
                        . '<div class="form-group"><label>Brand<input type="text" name="brand" value="' . h($p['brand']) . '"></label></div>'
                        . '</div>'
                        . '<div class="form-group"><label>Description<textarea name="description" rows="2">' . h($p['description']) . '</textarea></label></div>'
                        . '<div class="form-row">'
                        . '<div class="form-group"><label>Unit<input type="text" name="unit" value="' . h($p['unit']) . '" required></label></div>'
                        . '<div class="form-group"><label>Category<select name="category_id">' . $productCatOptions . '</select></label></div>'
                        . '</div>'
                        . '<div class="form-row-3">'
                        . '<div class="form-group"><label>Price (GHS)<input type="number" name="price" value="' . h($p['price']) . '" step="0.01" min="0.01" required></label></div>'
                        . '<div class="form-group"><label>Min order qty<input type="number" name="min_order_qty" value="' . (int)$p['min_order_qty'] . '" min="1" required></label></div>'
                        . '<div class="form-group"><label>Stock qty<input type="number" name="stock_qty" value="' . (int)$p['stock_qty'] . '" min="0" required></label></div>'
                        . '</div>'
                        . '<div class="form-group"><label><input type="checkbox" name="active" value="1" ' . ($p['active'] ? 'checked' : '') . '> Active in catalogue</label></div>'
                        . '<div class="form-group"><label>Replace image (JPEG/PNG/WebP, max 1 MB &mdash; leave blank to keep current)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label></div>'
                        . '<button class="btn small">Save changes</button>'
                        . '</form></div>';
                }
            }

            page('Products', $body);
            break;

        /* =====================================================
           WHOLESALER: manage-orders
           ===================================================== */
        case 'manage-orders':
            $u = require_verified_wholesaler();

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';
                $oid    = (int)($_POST['order_id'] ?? 0);
                if ($action !== 'order_transition') {
                    throw new RuntimeException('Invalid order action.');
                }
                $newStatus = is_string($_POST['new_status'] ?? null) ? $_POST['new_status'] : '';
                OrderService::transition($oid, $u, $newStatus);
                flash('Order status updated.', 'success');
                go('manage-orders');
            }

            $statusFilter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
            $validStatuses = [
                'pending_payment', 'placed', 'confirmed', 'processing',
                'ready_for_fulfilment', 'completed', 'issue_reported', 'cancelled',
            ];
            $statusLabels = [
                'pending_payment' => 'Pending Payment',
                'placed' => 'Placed',
                'confirmed' => 'Confirmed',
                'processing' => 'Processing',
                'ready_for_fulfilment' => 'Ready for Fulfilment',
                'completed' => 'Completed',
                'issue_reported' => 'Issue Reported',
                'cancelled' => 'Cancelled',
            ];
            if (!in_array($statusFilter, $validStatuses, true)) {
                $statusFilter = '';
            }
            $search = is_string($_GET['q'] ?? null)
                ? mb_substr(trim($_GET['q']), 0, 120, 'UTF-8')
                : '';

            $sql = "SELECT o.*, COALESCE(s.business_name, o.guest_name, 'Guest') AS shop_name,
                           COALESCE(s.name, o.guest_name, 'Guest') AS shop_contact,
                           COALESCE(s.phone, o.contact_phone) AS shop_phone
                    FROM fp_orders o LEFT JOIN fp_users s ON s.id=o.shop_id
                    WHERE o.wholesaler_id=?";
            $args = [$u['id']];
            if ($statusFilter !== '') {
                $sql .= ' AND o.status=?';
                $args[] = $statusFilter;
            }
            if ($search !== '') {
                $sql .= ' AND (o.order_number LIKE ? OR s.name LIKE ? OR s.business_name LIKE ? OR o.guest_name LIKE ?)';
                $searchTerm = '%' . $search . '%';
                array_push($args, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
            }
            $sql .= ' ORDER BY o.created_at DESC LIMIT 100';
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $orders = $stm->fetchAll();

            $body = '<div class="heading"><h1>Orders</h1><div class="flex">';
            foreach (['', ...$validStatuses] as $sf) {
                $active = $statusFilter === $sf ? ' class="btn small"' : ' class="btn small secondary"';
                $label  = $sf === '' ? 'All' : $statusLabels[$sf];
                $filterQuery = ['r' => 'manage-orders'];
                if ($sf !== '') {
                    $filterQuery['status'] = $sf;
                }
                if ($search !== '') {
                    $filterQuery['q'] = $search;
                }
                $body .= '<a href="?' . h(http_build_query($filterQuery)) . '"' . $active . '>' . h($label) . '</a>';
            }
            $body .= '</div></div>';
            $body .= '<form method="get" class="card compact-form mb-2">'
                . '<input type="hidden" name="r" value="manage-orders">'
                . ($statusFilter !== '' ? '<input type="hidden" name="status" value="' . h($statusFilter) . '">' : '')
                . '<label for="order-search">Search orders by reference or customer</label>'
                . '<div class="flex"><input id="order-search" type="search" name="q" maxlength="120"'
                . ' value="' . h($search) . '" placeholder="Order reference or customer name">'
                . '<button class="btn small" type="submit">Search</button>'
                . ($search !== '' ? '<a class="btn small secondary" href="?' . h(http_build_query(array_filter([
                    'r' => 'manage-orders',
                    'status' => $statusFilter,
                ], static fn(string $value): bool => $value !== ''))) . '">Clear</a>' : '')
                . '</div></form>';

            if (!$orders) {
                $body .= '<div class="empty-state"><div class="icon">&#9744;</div><p>No orders'
                    . ($statusFilter ? ' with status ' . h($statusLabels[$statusFilter]) : '')
                    . ($search !== '' ? ' matching “' . h($search) . '”' : '') . '.</p></div>';
            } else {
                foreach ($orders as $o) {
                    $body .= '<div class="card mb-1">'
                        . '<div class="card-header"><div>'
                        . '<div class="order-num"><a href="?r=order&id=' . (int)$o['id'] . '">' . h($o['order_number']) . '</a></div>'
                        . '<div class="order-info">' . h($o['shop_contact']) . ' (' . h($o['shop_name']) . ') &middot; ' . h($o['shop_phone'])
                        . ' &middot; ' . h(substr((string)$o['created_at'], 0, 16)) . '</div>'
                        . '</div><div class="flex">' . badge($o['status']) . badge($o['payment_status']) . '<strong>' . money($o['total']) . '</strong></div>'
                        . '</div><div class="flex mt-1">'
                        . order_transition_form($o, $u, 'order_transition')
                        . '<a class="btn small secondary" href="?r=order&id=' . (int)$o['id'] . '">View details</a>'
                        . '</div></div>';
                }
            }

            page('Manage Orders', $body);
            break;

        /* =====================================================
           WHOLESALER: payments
           ===================================================== */
        case 'payments':
            $u = require_verified_wholesaler();

            // Manual "Verify status" re-check: re-queries Paystack for a still
            // pending transaction so a payment that could not reach the webhook
            // (plain-http deployments) can be synced with one click.
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (($_POST['_action'] ?? '') !== 'paystack_verify') {
                    throw new RuntimeException('Invalid payment action.');
                }
                $reference = is_string($_POST['reference'] ?? null) ? (string)$_POST['reference'] : '';
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
                    throw new RuntimeException('The Paystack transaction reference is invalid.');
                }
                // Only re-check transactions belonging to this wholesaler's orders.
                $ownerCheck = db()->prepare(
                    'SELECT 1 FROM fp_paystack_transactions pt
                     JOIN fp_orders o ON o.checkout_group=pt.checkout_group
                     WHERE pt.reference=? AND o.wholesaler_id=? LIMIT 1'
                );
                $ownerCheck->execute([$reference, (int)$u['id']]);
                if (!$ownerCheck->fetchColumn()) {
                    throw new RuntimeException('Payment not found for this account.');
                }
                try {
                    $payment = PaystackService::verifyAndSettle($reference);
                    if ($payment['status'] === 'success') {
                        flash('Payment verified. The transaction is successful and the order is marked paid.', 'success');
                    } else {
                        flash('Payment status is now ' . human_status((string)$payment['status']) . '.', 'warning');
                    }
                } catch (Throwable $e) {
                    error_log('Manual Paystack verification failed for ' . $reference . ': ' . $e->getMessage());
                    flash('Could not verify this payment yet: ' . $e->getMessage(), 'warning');
                }
                $filter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
                go('payments' . ($filter !== '' ? '&status=' . urlencode($filter) : ''));
            }

            $filter = $_GET['status'] ?? '';
            $validFilters = ['','initializing','pending','success','failed','abandoned','cancelled','reversed'];
            if (!in_array($filter, $validFilters, true)) $filter = '';

            $sql = "SELECT pt.*, COALESCE(s.business_name, 'Guest') AS shop_name, first_order.order_id, first_order.order_number
                    FROM fp_paystack_transactions pt
                    LEFT JOIN fp_users s ON s.id=pt.shop_id
                    JOIN (
                        SELECT checkout_group, MIN(id) AS order_id, MIN(order_number) AS order_number
                        FROM fp_orders WHERE wholesaler_id=? GROUP BY checkout_group
                    ) first_order ON first_order.checkout_group=pt.checkout_group";
            $args = [$u['id']];
            if ($filter) { $sql .= ' WHERE pt.status=?'; $args[] = $filter; }
            $sql .= ' ORDER BY pt.created_at DESC LIMIT 100';
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $pmts = $stm->fetchAll();

            $body = '<div class="heading"><h1>Paystack transactions</h1>';
            $body .= '<div class="flex">';
            foreach ([''=>'All','initializing'=>'Initializing','pending'=>'Pending','success'=>'Successful','failed'=>'Failed','abandoned'=>'Abandoned','cancelled'=>'Cancelled','reversed'=>'Reversed'] as $v=>$l) {
                $cls = $filter === $v ? 'btn small' : 'btn small secondary';
                $body .= '<a href="?r=payments' . ($v ? '&status=' . $v : '') . '" class="' . $cls . '">' . $l . '</a>';
            }
            $body .= '</div></div>';

            if (!$pmts) {
                $body .= '<div class="empty-state"><div class="icon">&#8373;</div><p>No Paystack transactions found.</p></div>';
            } else {
                $body .= '<div class="table-wrap"><table><thead><tr><th>Order</th><th>Shop</th><th>Amount</th><th>Reference</th><th>Status</th><th>Date</th><th>Details</th></tr></thead><tbody>';
                foreach ($pmts as $pm) {
                    $amount = number_format((int)$pm['amount_minor'] / 100, 2, '.', '');
                    $awaiting = in_array($pm['status'], ['pending', 'initializing'], true);
                    $detailCell = $awaiting
                        ? '<form method="post" class="inline-form">' . csrf_field()
                            . '<input type="hidden" name="_action" value="paystack_verify">'
                            . '<input type="hidden" name="reference" value="' . h((string)$pm['reference']) . '">'
                            . '<button class="btn small">Verify status</button>'
                            . '</form>'
                        : h($pm['failure_reason'] ?: '—');
                    $body .= '<tr>'
                        . '<td><a href="?r=order&id=' . (int)$pm['order_id'] . '">' . h($pm['order_number']) . '</a></td>'
                        . '<td>' . h($pm['shop_name']) . '</td>'
                        . '<td><strong>' . money($amount) . '</strong> ' . h($pm['currency']) . '</td>'
                        . '<td>' . h($pm['reference']) . '</td>'
                        . '<td>' . badge($pm['status']) . '</td>'
                        . '<td>' . h(substr($pm['verified_at'] ?? $pm['created_at'],0,10)) . '</td>'
                        . '<td>' . $detailCell . '</td></tr>';
                }
                $body .= '</tbody></table></div>';
            }

            page('Payments', $body);
            break;

        /* =====================================================
           WHOLESALER + ADMIN: reports
           ===================================================== */
        case 'reports':
            $u = require_role(['wholesaler','admin']);
            if ($u['role'] === 'wholesaler' && $u['status'] !== 'verified') {
                throw new RuntimeException('Only verified wholesalers can access reports.');
            }

            $dateFrom = $_GET['from'] ?? date('Y-m-01');
            $dateTo   = $_GET['to']   ?? date('Y-m-d');
            $validDate = static function (string $value): bool {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    return false;
                }
                [$year, $month, $day] = array_map('intval', explode('-', $value));
                return checkdate($month, $day, $year);
            };
            $dateFrom = $validDate($dateFrom) ? $dateFrom : date('Y-m-01');
            $dateTo   = $validDate($dateTo) ? $dateTo : date('Y-m-d');
            if ($dateFrom > $dateTo) {
                throw new RuntimeException('The report start date must not be after the end date.');
            }
            $isAdmin  = $u['role'] === 'admin';
            $paymentSql = "SELECT status, COUNT(*) cnt, COALESCE(SUM(amount_minor),0) amount_minor
                           FROM fp_paystack_transactions pt
                           WHERE DATE(pt.created_at) BETWEEN ? AND ?";
            $paymentArgs = [$dateFrom, $dateTo];
            if (!$isAdmin) {
                $paymentSql .= " AND EXISTS(SELECT 1 FROM fp_orders o
                                         WHERE o.checkout_group=pt.checkout_group AND o.wholesaler_id=?)";
                $paymentArgs[] = $u['id'];
            }
            $paymentSql .= ' GROUP BY status ORDER BY status';
            $paymentStmt = db()->prepare($paymentSql);
            $paymentStmt->execute($paymentArgs);
            $paymentStatuses = $paymentStmt->fetchAll();

            $body = '<div class="heading"><h1>Reports</h1>'
                . '<form method="get" class="flex"><input type="hidden" name="r" value="reports">'
                . '<label class="filter-label">From<input type="date" class="filter-date" name="from" value="' . h($dateFrom) . '"></label>'
                . '<label class="filter-label">To<input type="date" class="filter-date" name="to" value="' . h($dateTo) . '"></label>'
                . '<button class="btn small">Filter</button></form></div>';

            if ($isAdmin) {
                $stm = db()->prepare(
                    "SELECT o.* FROM fp_orders o
                     WHERE o.status<>'cancelled'
                       AND o.payment_status IN ('paid','partially_refunded')
                       AND DATE(o.created_at) BETWEEN ? AND ?"
                );
                $stm->execute([$dateFrom, $dateTo]);
                $reportGrossMinor = 0;
                $reportCommissionMinor = 0;
                $reportOrdersCount = 0;
                $byStateGmv = [];
                $byDayGmv = [];
                foreach ($stm->fetchAll() as $reportOrder) {
                    $remainingMinor = CommissionService::moneyToMinor(
                        commission_service()->remainingProductAmount($reportOrder)
                    );
                    $commissionMinor = CommissionService::moneyToMinor((string)$reportOrder['commission_amount']);
                    ++$reportOrdersCount;
                    $reportGrossMinor += $remainingMinor;
                    $reportCommissionMinor += max(0, min($remainingMinor, $commissionMinor));

                    $state = trim((string)($reportOrder['state'] ?? '')) ?: 'Unknown';
                    $day = substr((string)$reportOrder['created_at'], 0, 10);
                    $byStateGmv[$state] ??= ['cnt' => 0, 'gmv_minor' => 0];
                    $byStateGmv[$state]['cnt']++;
                    $byStateGmv[$state]['gmv_minor'] += $remainingMinor;
                    $byDayGmv[$day] ??= ['cnt' => 0, 'gmv_minor' => 0];
                    $byDayGmv[$day]['cnt']++;
                    $byDayGmv[$day]['gmv_minor'] += $remainingMinor;
                }
                $summaryGmv = CommissionService::minorToMoney($reportGrossMinor);
                $summaryCommission = CommissionService::minorToMoney($reportCommissionMinor);
                $openStm = db()->prepare("SELECT COUNT(*) FROM fp_orders WHERE status NOT IN ('completed','delivered','cancelled') AND DATE(created_at) BETWEEN ? AND ?");
                $openStm->execute([$dateFrom, $dateTo]);
                $openCount = (int)$openStm->fetchColumn();

                $body .= '<div class="stats">'
                    . '<div class="stat-card"><div class="stat-value">' . $reportOrdersCount . '</div><div class="stat-label">Verified paid orders</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($summaryGmv) . '</div><div class="stat-label">Verified product GMV</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($summaryCommission) . '</div><div class="stat-label">Commission earned (net of refunds)</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $openCount . '</div><div class="stat-label">Open orders</div></div>'
                    . '</div>';

                $stm2 = db()->prepare('SELECT status, COUNT(*) cnt FROM fp_orders WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY status ORDER BY cnt DESC');
                $stm2->execute([$dateFrom, $dateTo]);
                $byStatus = $stm2->fetchAll();

                $stm3 = db()->prepare(
                    "SELECT w.business_name, o.*
                     FROM fp_orders o JOIN fp_users w ON w.id=o.wholesaler_id
                     WHERE o.status<>'cancelled'
                       AND o.payment_status IN ('paid','partially_refunded')
                       AND DATE(o.created_at) BETWEEN ? AND ?"
                );
                $stm3->execute([$dateFrom, $dateTo]);
                $wholesalerTotals = [];
                foreach ($stm3->fetchAll() as $salesOrder) {
                    $wholesalerId = (int)$salesOrder['wholesaler_id'];
                    $wholesalerTotals[$wholesalerId] ??= [
                        'business_name' => $salesOrder['business_name'],
                        'cnt' => 0,
                        'gmv_minor' => 0,
                    ];
                    $wholesalerTotals[$wholesalerId]['cnt']++;
                    $wholesalerTotals[$wholesalerId]['gmv_minor'] += CommissionService::moneyToMinor(
                        commission_service()->remainingProductAmount($salesOrder)
                    );
                }
                uasort($wholesalerTotals, static fn(array $a, array $b): int => $b['gmv_minor'] <=> $a['gmv_minor']);
                $topWs = array_slice($wholesalerTotals, 0, 10, true);

                $body .= '<div class="grid-2 mt-2">';
                $body .= '<div class="card"><div class="card-header"><h2>Orders by status</h2></div><div class="table-wrap"><table><thead><tr><th>Status</th><th>Count</th></tr></thead><tbody>';
                foreach ($byStatus as $row) {
                    $body .= '<tr><td>' . badge($row['status']) . '</td><td>' . (int)$row['cnt'] . '</td></tr>';
                }
                $body .= '</tbody></table></div></div>';
                $body .= '<div class="card"><div class="card-header"><h2>Top wholesalers</h2></div><div class="table-wrap"><table><thead><tr><th>Wholesaler</th><th>Orders</th><th>Verified product GMV</th></tr></thead><tbody>';
                foreach ($topWs as $w) {
                    $body .= '<tr><td>' . h($w['business_name']) . '</td><td>' . (int)$w['cnt'] . '</td><td>' . money(CommissionService::minorToMoney($w['gmv_minor'])) . '</td></tr>';
                }
                $body .= '</tbody></table></div></div></div>';

                uasort($byStateGmv, static fn(array $a, array $b): int => $b['cnt'] <=> $a['cnt']);
                $byState = array_slice($byStateGmv, 0, 10, true);
                ksort($byDayGmv);

                $body .= '<div class="grid-2 mt-2">';
                $body .= '<div class="card"><div class="card-header"><h2>Verified product GMV by state</h2></div><div class="table-wrap"><table><thead><tr><th>State</th><th>Orders</th><th>Product GMV</th></tr></thead><tbody>';
                foreach ($byState as $state => $totals) {
                    $body .= '<tr><td>' . h((string)$state) . '</td><td>' . (int)$totals['cnt'] . '</td><td>'
                        . money(CommissionService::minorToMoney($totals['gmv_minor'])) . '</td></tr>';
                }
                $body .= '</tbody></table></div></div>';
                $body .= '<div class="card"><div class="card-header"><h2>Verified product GMV by day</h2></div><div class="table-wrap"><table><thead><tr><th>Date</th><th>Orders</th><th>Product GMV</th></tr></thead><tbody>';
                foreach ($byDayGmv as $day => $totals) {
                    $body .= '<tr><td>' . h((string)$day) . '</td><td>' . (int)$totals['cnt'] . '</td><td>'
                        . money(CommissionService::minorToMoney($totals['gmv_minor'])) . '</td></tr>';
                }
                $body .= '</tbody></table></div></div></div>';

            } else {
                $stm = db()->prepare(
                    "SELECT o.* FROM fp_orders o
                     WHERE o.wholesaler_id=? AND o.status<>'cancelled'
                       AND o.payment_status IN ('paid','partially_refunded')
                       AND DATE(o.created_at) BETWEEN ? AND ?"
                );
                $stm->execute([$u['id'], $dateFrom, $dateTo]);
                $reportGrossMinor = 0;
                $reportCommissionMinor = 0;
                $reportOrdersCount = 0;
                foreach ($stm->fetchAll() as $reportOrder) {
                    $remainingMinor = CommissionService::moneyToMinor(
                        commission_service()->remainingProductAmount($reportOrder)
                    );
                    $commissionMinor = CommissionService::moneyToMinor((string)$reportOrder['commission_amount']);
                    ++$reportOrdersCount;
                    $reportGrossMinor += $remainingMinor;
                    $reportCommissionMinor += max(0, min($remainingMinor, $commissionMinor));
                }
                $summaryGmv = CommissionService::minorToMoney($reportGrossMinor);
                $summaryCommission = CommissionService::minorToMoney($reportCommissionMinor);
                $summaryNet = CommissionService::minorToMoney($reportGrossMinor - $reportCommissionMinor);
                $openStm = db()->prepare("SELECT COUNT(*) FROM fp_orders WHERE wholesaler_id=? AND status NOT IN ('completed','delivered','cancelled') AND DATE(created_at) BETWEEN ? AND ?");
                $openStm->execute([$u['id'], $dateFrom, $dateTo]);
                $openCount = (int)$openStm->fetchColumn();

                $body .= '<div class="stats">'
                    . '<div class="stat-card"><div class="stat-value">' . $reportOrdersCount . '</div><div class="stat-label">Verified paid orders</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($summaryGmv) . '</div><div class="stat-label">Verified product GMV</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($summaryCommission) . '</div><div class="stat-label">DUKIVARA commission accrued</div></div>'
                    . '<div class="stat-card"><div class="stat-value">' . money($summaryNet) . '</div><div class="stat-label">Net product earnings before payout</div></div>'
                    . '<div class="stat-card amber"><div class="stat-value">' . $openCount . '</div><div class="stat-label">Open orders</div></div>'
                    . '</div>';

                $stm2 = db()->prepare('SELECT status, COUNT(*) cnt FROM fp_orders WHERE wholesaler_id=? AND DATE(created_at) BETWEEN ? AND ? GROUP BY status ORDER BY cnt DESC');
                $stm2->execute([$u['id'], $dateFrom, $dateTo]);
                $byStatus = $stm2->fetchAll();

                $stm3 = db()->prepare("SELECT oi.product_name, SUM(oi.quantity) units_sold, SUM(oi.line_total) revenue FROM fp_order_items oi JOIN fp_orders o ON o.id=oi.order_id WHERE o.wholesaler_id=? AND o.status<>'cancelled' AND o.payment_status IN ('paid','partially_refunded') AND DATE(o.created_at) BETWEEN ? AND ? GROUP BY oi.product_name ORDER BY revenue DESC LIMIT 5");
                $stm3->execute([$u['id'], $dateFrom, $dateTo]);
                $topProducts = $stm3->fetchAll();

                // CSV export
                if (isset($_GET['export']) && $_GET['export'] === 'csv') {
                    header('Content-Type: text/csv; charset=UTF-8');
                    header('Content-Disposition: attachment; filename="products-report-' . $dateFrom . '-' . $dateTo . '.csv"');
                    $output = fopen('php://output', 'w');
                    fputcsv($output, ['Product', 'Units Sold', 'Revenue (GHS)']);
                    foreach ($topProducts as $tp) {
                        $name = (string)$tp['product_name'];
                        if (preg_match('/^[=+@\-\t\r]/', $name)) {
                            $name = "'" . $name;
                        }
                        fputcsv($output, [$name, (int)$tp['units_sold'], number_format((float)$tp['revenue'], 2, '.', '')]);
                    }
                    fclose($output);
                    exit;
                }

                $body .= '<div class="grid-2 mt-2">';
                $body .= '<div class="card"><div class="card-header"><h2>Orders by status</h2></div><div class="table-wrap"><table><thead><tr><th>Status</th><th>Count</th></tr></thead><tbody>';
                foreach ($byStatus as $row) {
                    $body .= '<tr><td>' . badge($row['status']) . '</td><td>' . (int)$row['cnt'] . '</td></tr>';
                }
                $body .= '</tbody></table></div></div>';
                $body .= '<div class="card"><div class="card-header"><h2>Top 5 products<a href="?r=reports&from=' . h($dateFrom) . '&to=' . h($dateTo) . '&export=csv" class="btn small secondary ml-1">Export CSV</a></h2></div><div class="table-wrap"><table><thead><tr><th>Product</th><th>Units sold</th><th>Revenue</th></tr></thead><tbody>';
                foreach ($topProducts as $tp) {
                    $body .= '<tr><td>' . h($tp['product_name']) . '</td><td>' . (int)$tp['units_sold'] . '</td><td>' . money($tp['revenue']) . '</td></tr>';
                }
                $body .= '</tbody></table></div></div></div>';
            }

            $body .= '<div class="card mt-2"><div class="card-header"><h2>Paystack payment activity</h2>'
                . '<span class="text-muted">Based on verified provider transaction records</span></div>';
            if (!$paymentStatuses) {
                $body .= '<div class="empty-state"><p>No Paystack transactions in this period.</p></div>';
            } else {
                $body .= '<div class="table-wrap"><table><thead><tr><th>Status</th><th>Transactions</th><th>Amount</th></tr></thead><tbody>';
                foreach ($paymentStatuses as $payment) {
                    $amount = number_format((int)$payment['amount_minor'] / 100, 2, '.', '');
                    $body .= '<tr><td>' . badge($payment['status']) . '</td><td>' . (int)$payment['cnt'] . '</td><td>'
                        . money($amount) . ' GHS</td></tr>';
                }
                $body .= '</tbody></table></div>';
            }
            $body .= '</div>';

            page('Reports', $body);
            break;
        case 'admin-shops':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $sid         = (int)($_POST['user_id'] ?? 0);
                $status      = $_POST['status'] ?? 'pending';

                if (!in_array($status, ['pending','verified','suspended'], true)) {
                    throw new RuntimeException('Invalid status.');
                }
                db()->prepare(
                    "UPDATE fp_users SET session_version=session_version+(status<>?),status=? WHERE id=? AND role='shop'"
                )->execute([$status, $status, $sid]);
                audit('shop_updated', 'user', $sid, $status);
                flash('Shop settings updated.', 'success');
                go('admin-shops');
            }

            $search = trim($_GET['q'] ?? '');
            $sql = "SELECT * FROM fp_users WHERE role='shop'";
            $args = [];
            if ($search !== '') {
                $sql .= ' AND (name LIKE ? OR business_name LIKE ? OR phone LIKE ? OR email LIKE ?)';
                $args[] = "%$search%"; $args[] = "%$search%"; $args[] = "%$search%"; $args[] = "%$search%";
            }
            $sql .= ' ORDER BY created_at DESC';
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $shops = $stm->fetchAll();

            $body = '<div class="heading"><h1>Shops</h1>'
                . '<form method="get" class="flex"><input type="hidden" name="r" value="admin-shops">'
                . '<input type="text" name="q" placeholder="Search name, phone or email..." value="' . h($search) . '">'
                . '<button class="btn small">Search</button></form></div>';

            $body .= '<div class="table-wrap"><table><thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Location</th><th>Status</th><th>Registered</th><th>Action</th></tr></thead><tbody>';
            foreach ($shops as $sh) {
                $body .= '<tr>'
                    . '<td><strong>' . h($sh['business_name']) . '</strong><div class="text-muted">' . h($sh['name']) . '</div></td>'
                    . '<td>' . h($sh['phone']) . '</td>'
                    . '<td>' . h($sh['email'] ?: '—') . '</td>'
                    . '<td>' . h($sh['state']) . ', ' . h($sh['town']) . ', ' . h($sh['area']) . '</td>'
                    . '<td>' . badge($sh['status']) . '</td>'
                    . '<td>' . h(substr($sh['created_at'],0,10)) . '</td>'
                    . '<td><form method="post" class="compact-form">' . csrf_field()
                    . '<input type="hidden" name="user_id" value="' . (int)$sh['id'] . '">'
                    . '<select name="status"><option value="verified"' . ($sh['status']==='verified'?' selected':'') . '>Verified</option><option value="pending"' . ($sh['status']==='pending'?' selected':'') . '>Pending</option><option value="suspended"' . ($sh['status']==='suspended'?' selected':'') . '>Suspended</option></select>'
                    . '<button class="btn small">Save</button>'
                    . '</form></td>'
                    . '</tr>';
            }
            $body .= '</tbody></table></div>';

            page('Shops', $body);
            break;

        /* =====================================================
           ADMIN: admin-wholesalers
           ===================================================== */
        case 'admin-wholesalers':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? 'update_status';

                if ($action === 'create') {
                    $name       = trim($_POST['name'] ?? '');
                    $phone      = normalize_phone(trim($_POST['phone'] ?? ''));
                    $email      = strtolower(trim($_POST['email'] ?? ''));
                    $biz        = trim($_POST['business_name'] ?? '');
                    $state      = trim($_POST['state'] ?? '');
                    $town       = trim($_POST['town'] ?? '');
                    $area       = trim($_POST['area'] ?? '');
                    $pass       = $_POST['password'] ?? '';

                    $passwordProblem = PasswordPolicy::problem($pass);
                    if ($name === '' || $biz === '' || $passwordProblem !== null) {
                        throw new RuntimeException($passwordProblem ?? 'Name and business name are required.');
                    }
                    if (!PhoneNumber::isValidRetailer($phone)) {
                        throw new RuntimeException('Enter a valid Ghana phone number (+233...).');
                    }
                    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
                        throw new RuntimeException('Enter a valid email address. The wholesaler will use it to sign in.');
                    }
                    if (account_service()->phoneInUse($phone)) {
                        throw new RuntimeException('Phone number already registered.');
                    }
                    if (account_service()->emailInUse($email)) {
                        throw new RuntimeException('Email address already registered.');
                    }

                    try {
                        db()->prepare("INSERT INTO fp_users(role,name,phone,phone_e164,email,password_hash,business_name,state,town,area,status,commission_rate) VALUES('wholesaler',?,?,?,?,?,?,?,?,?,'verified',?)")
                            ->execute([$name,$phone,$phone,$email,password_hash($pass,PASSWORD_DEFAULT),$biz,$state,$town,$area,CommissionService::RATE]);
                    } catch (PDOException $e) {
                        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                            throw new RuntimeException('Phone number or email address already registered.');
                        }
                        throw $e;
                    }
                    $wholesalerId = (int)db()->lastInsertId();
                    audit('wholesaler_created','user',$wholesalerId);
                    $emailResult = contact_verification_service()->requestContactVerification(
                        $wholesalerId,
                        $email,
                        $_SERVER['REMOTE_ADDR'] ?? 'unknown'
                    );
                    flash('Wholesaler account created. ' . ($emailResult[0]
                        ? 'A verification link was sent to the wholesaler email.'
                        : 'Email verification is not configured; the wholesaler can ask an administrator to verify it.'), 'success');
                    go('admin-wholesalers');
                } else {
                    $wid    = (int)($_POST['user_id'] ?? 0);
                    $status = $_POST['status'] ?? 'pending';
                    if (!in_array($status, ['pending','verified','suspended','rejected'], true)) {
                        throw new RuntimeException('Invalid status.');
                    }
                    db()->prepare(
                        "UPDATE fp_users SET session_version=session_version+(status<>?),status=? WHERE id=? AND role='wholesaler'"
                    )->execute([$status, $status, $wid]);
                    audit('wholesaler_status_changed','user',$wid,$status);
                    // Notify the wholesaler
                    $wsUser = db()->prepare('SELECT name FROM fp_users WHERE id=?');
                    $wsUser->execute([$wid]);
                    $wsName = (string)($wsUser->fetchColumn() ?: 'Wholesaler');
                    $msgs = [
                        'verified'  => 'Your wholesaler application has been approved. You can now log in.',
                        'rejected'  => 'Your wholesaler application was not approved at this time.',
                        'suspended' => 'Your wholesaler account has been suspended. Contact support.',
                    ];
                    if (isset($msgs[$status])) {
                        notify_user($wid, 'Account ' . $status, $msgs[$status], '?r=dashboard');
                    }
                    flash('Wholesaler status updated to ' . $status . '.', 'success');
                    go('admin-wholesalers');
                }
            }

            $wholesalers = db()->query("SELECT * FROM fp_users WHERE role='wholesaler' ORDER BY FIELD(status,'pending','verified','suspended','rejected'), business_name")->fetchAll();

            // Split by status for clear sections
            $pending  = array_filter($wholesalers, fn($w) => $w['status'] === 'pending');
            $verified = array_filter($wholesalers, fn($w) => $w['status'] === 'verified');
            $others   = array_filter($wholesalers, fn($w) => !in_array($w['status'], ['pending','verified'], true));

            $body = '<div class="heading"><h1>Wholesalers</h1>'
                . '<a class="btn small secondary" href="?r=admin-wholesalers">Refresh</a></div>';

            // -- Pending applications ------------------------------------------
            if ($pending) {
                $body .= '<div class="section-title">Pending applications (' . count($pending) . ')</div>';
                foreach ($pending as $w) {
                    $body .= '<div class="card mb-1">'
                        . '<div class="card-header">'
                        . '<div><strong>' . h($w['business_name']) . '</strong> <span class="text-muted">' . h($w['name']) . '</span></div>'
                        . badge($w['status'])
                        . '</div>'
                        . '<div class="grid-2 document-grid">'
                        . '<div>Phone: ' . h($w['phone']) . '</div>'
                        . '<div>Email: ' . h($w['email'] ?: '—') . '</div>'
                        . '<div>Location: ' . h($w['state']) . ', ' . h($w['town']) . ', ' . h($w['area']) . '</div>'
                        . '<div>Applied: ' . h(substr($w['created_at'],0,10)) . '</div>'
                        . '<div>Platform commission: ' . h(number_format(CommissionService::RATE, 2)) . '% (fixed)</div>'
                        . '</div>';
                    if ($w['verification_document']) {
                        $body .= '<p><a href="?r=verification-document&amp;id=' . (int)$w['id'] . '" target="_blank" class="btn small secondary">&#9112; View document</a></p>';
                    } else {
                        $body .= '<p class="text-muted">No document uploaded</p>';
                    }
                    $body .= '<div class="flex mt-1">'
                        // Approve
                        . '<form method="post" class="flex">' . csrf_field()
                        . '<input type="hidden" name="_action" value="update_status">'
                        . '<input type="hidden" name="user_id" value="' . (int)$w['id'] . '">'
                        . '<input type="hidden" name="status" value="verified">'
                        . '<button class="btn small">&#10003; Approve</button></form>'
                        // Reject
                        . '<form method="post">' . csrf_field()
                        . '<input type="hidden" name="_action" value="update_status">'
                        . '<input type="hidden" name="user_id" value="' . (int)$w['id'] . '">'
                        . '<input type="hidden" name="status" value="rejected">'
                        . '<button class="btn small danger">&#10007; Reject</button></form>'
                        . '</div>'
                        . '</div>';
                }
            } else {
                $body .= '<div class="alert alert-info">No pending wholesaler applications.</div>';
            }

            // -- Active wholesalers --------------------------------------------
            $body .= '<div class="section-title">Active wholesalers (' . count($verified) . ')</div>';

            // Create new wholesaler manually (admin shortcut)
            $body .= '<div class="card mb-2"><div class="card-header"><h2>Create wholesaler directly</h2></div>'
                . '<form method="post">' . csrf_field()
                . '<input type="hidden" name="_action" value="create">'
                . '<div class="form-row"><div class="form-group"><label>Contact name<input type="text" name="name" required></label></div>'
                . '<div class="form-group"><label>Phone (+233...)<input type="tel" name="phone" placeholder="+233XXXXXXXXX" required></label></div></div>'
                . '<div class="form-group"><label>Email address (sign-in)<input type="email" name="email" maxlength="254" required></label></div>'
                . '<div class="form-group"><label>Business name<input type="text" name="business_name" required></label></div>'
                . '<p class="text-muted">The platform commission is fixed at ' . h(number_format(CommissionService::RATE, 2)) . '% of product subtotals.</p>'
                . '<div class="form-row-3"><div class="form-group"><label>State<input type="text" name="state"></label></div>'
                . '<div class="form-group"><label>Town<input type="text" name="town"></label></div>'
                . '<div class="form-group"><label>Area<input type="text" name="area"></label></div></div>'
                . '<div class="form-group"><label for="admin-wholesaler-password">Initial password</label><div class="password-field"><input id="admin-wholesaler-password" type="password" name="password" minlength="8" maxlength="72" required autocomplete="new-password" aria-describedby="admin-wholesaler-password-requirements" data-strength-target="admin-wholesaler-password-strength"><button type="button" class="password-toggle" data-password-toggle="password" aria-controls="admin-wholesaler-password" aria-pressed="false">Show</button></div>'
                . '<div class="password-strength" id="admin-wholesaler-password-strength" aria-live="polite"><span class="password-strength-bar"><i></i></span><small id="admin-wholesaler-password-requirements">' . h(PasswordPolicy::requirements()) . '</small></div></div>'
                . '<button class="btn">Create wholesaler</button></form></div>';

            if ($verified || $others) {
                $allWs = array_merge(array_values($verified), array_values($others));
                $body .= '<div class="table-wrap"><table><thead><tr>'
                    . '<th>Business</th><th>Phone</th><th>Email</th><th>Location</th><th>Status</th><th>Commission</th><th>Doc</th><th>Action</th>'
                    . '</tr></thead><tbody>';
                foreach ($allWs as $w) {
                    $docLink = $w['verification_document']
                        ? '<a href="?r=verification-document&amp;id=' . (int)$w['id'] . '" target="_blank" class="btn small secondary" title="View document">&#9112;</a>'
                        : '<span class="text-muted">&mdash;</span>';
                    $body .= '<tr>'
                        . '<td><strong>' . h($w['business_name']) . '</strong><div class="text-muted text-small">' . h($w['name']) . '</div></td>'
                        . '<td>' . h($w['phone']) . '</td>'
                        . '<td>' . h($w['email'] ?: '—') . '</td>'
                        . '<td>' . h($w['state']) . ', ' . h($w['town']) . '</td>'
                        . '<td>' . badge($w['status']) . '</td>'
                        . '<td>' . h(number_format(CommissionService::RATE, 2)) . '%</td>'
                        . '<td>' . $docLink . '</td>'
                        . '<td><form method="post" class="flex">' . csrf_field()
                        . '<input type="hidden" name="_action" value="update_status">'
                        . '<input type="hidden" name="user_id" value="' . (int)$w['id'] . '">'
                        . '<select name="status">'
                        . '<option value="verified"'   . ($w['status']==='verified'  ?' selected':'') . '>Verified</option>'
                        . '<option value="pending"'    . ($w['status']==='pending'   ?' selected':'') . '>Pending</option>'
                        . '<option value="suspended"'  . ($w['status']==='suspended' ?' selected':'') . '>Suspended</option>'
                        . '<option value="rejected"'   . ($w['status']==='rejected'  ?' selected':'') . '>Rejected</option>'
                        . '</select>'
                        . '<button class="btn small">Save</button></form></td>'
                        . '</tr>';
                }
                $body .= '</tbody></table></div>';
            }

            page('Wholesalers', $body);
            break;

        /* =====================================================
           ADMIN: account contact and sessions
           ===================================================== */
        case 'admin-contact':
            $u = require_role(['admin']);
            $targetId = (int)($_GET['user_id'] ?? $_POST['user_id'] ?? 0);
            $targetStmt = db()->prepare("SELECT id FROM fp_users WHERE id=? AND role IN ('shop','wholesaler','admin')");
            $targetStmt->execute([$targetId]);
            if (!$targetStmt->fetchColumn()) {
                abort_request(404, 'Not found', 'We could not find that account.', '?r=admin-users', 'Back to users');
            }
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = (string)($_POST['_action'] ?? '');
                if ($action === 'revoke_sessions') {
                    account_service()->revokeSessions($targetId);
                    flash('All existing sessions for this account were invalidated.', 'success');
                } elseif ($action === 'verify_contact') {
                    $result = account_service()->adminVerifyContact(
                        $targetId,
                        'email',
                        (string)($_POST['evidence'] ?? '')
                    );
                    flash($result[1], $result[0] ? 'success' : 'error');
                } elseif ($action === 'update_contact') {
                    $result = account_service()->adminUpdateContact(
                        $targetId,
                        'email',
                        (string)($_POST['contact_value'] ?? ''),
                        (string)($_POST['evidence'] ?? '')
                    );
                    flash($result[1], $result[0] ? 'success' : 'error');
                }
                go('admin-contact&user_id=' . $targetId);
            }

            $stmt = db()->prepare("SELECT * FROM fp_users WHERE id=? AND role IN ('shop','wholesaler','admin')");
            $stmt->execute([$targetId]);
            $target = $stmt->fetch();
            if (!$target) {
                abort_request(404, 'Not found', 'We could not find that account.', '?r=admin-users', 'Back to users');
            }
            $phone = (string)($target['phone_e164'] ?: $target['phone']);
            $email = (string)($target['email'] ?? '');
            $body = '<div class="heading"><h1>Account contact and sessions</h1><div class="topbar-actions"><a class="btn secondary" href="?r=admin-users">Back to users</a></div></div>'
                . '<div class="card"><h2>' . h($target['business_name'] ?: $target['name']) . '</h2>'
                . '<p>' . badge($target['status']) . ' &middot; ' . h($target['name']) . ' &middot; ' . h($target['role']) . '</p>'
                . '<div class="contact-status-grid">'
                . '<div><span class="section-eyebrow">Email (sign-in)</span><strong>' . h($email !== '' ? $email : 'Not added') . '</strong><span class="status-pill ' . (!empty($target['email_verified_at']) ? 'is-verified' : 'is-pending') . '">' . (!empty($target['email_verified_at']) ? 'Verified' : 'Not verified') . '</span></div>'
                . '<div><span class="section-eyebrow">Phone (contact &amp; fulfilment)</span><strong>' . h($phone) . '</strong></div>'
                . '</div></div>'
                . '<div class="admin-contact-grid">'
                . '<section class="card"><h2>Session controls</h2><p class="text-muted">Revoke signed-in sessions after suspected compromise. Administrators cannot view or assign passwords.</p>'
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="user_id" value="' . (int)$target['id'] . '"><input type="hidden" name="_action" value="revoke_sessions">'
                . '<button class="btn secondary w-100">Revoke all sessions</button></form></section>'
                . '</div>'
                . '<div class="admin-contact-grid mt-2">'
                . '<section class="card"><h2>Verify the email address</h2><p class="text-muted">Record how identity was confirmed out of band. This action is audited.</p>'
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="user_id" value="' . (int)$target['id'] . '"><input type="hidden" name="_action" value="verify_contact">'
                . '<div class="form-group"><label>Identity evidence<textarea name="evidence" minlength="10" maxlength="500" required placeholder="How was the account identity verified?"></textarea></label></div>'
                . '<button class="btn w-100">Mark email verified</button></form></section>'
                . '<section class="card"><h2>Replace the email address</h2><p class="text-muted">Update the sign-in email only after a verified identity check. This action is audited and revokes sessions.</p>'
                . '<form method="post">' . csrf_field() . '<input type="hidden" name="user_id" value="' . (int)$target['id'] . '"><input type="hidden" name="_action" value="update_contact">'
                . '<div class="form-group"><label>New email address<input type="email" name="contact_value" maxlength="254" required></label></div>'
                . '<div class="form-group"><label>Identity evidence<textarea name="evidence" minlength="10" maxlength="500" required placeholder="How was the account identity verified?"></textarea></label></div>'
                . '<button class="btn w-100">Update and verify</button></form></section>'
                . '</div>';
            page('Account contact and sessions', $body);
            break;

        case 'admin-user-edit':
            $u = require_role(['admin']);
            $targetId = (int)($_GET['id'] ?? $_POST['user_id'] ?? 0);
            $targetStmt = db()->prepare(
                "SELECT id,role,name,phone,email,business_name,business_type,state,town,area,landmark
                 FROM fp_users WHERE id=? AND role IN ('shop','wholesaler')"
            );
            $targetStmt->execute([$targetId]);
            $target = $targetStmt->fetch();
            if (!$target) {
                abort_request(404, 'Not found', 'We could not find that user.', '?r=admin-users', 'Back to users');
            }

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                ManagementService::updateUserProfile(db(), $targetId, $_POST, (int)$u['id']);
                flash('User profile updated.', 'success');
                go('admin-users');
            }

            $body = '<div class="heading"><h1>Edit user profile</h1>'
                . '<div class="topbar-actions"><a class="btn secondary" href="?r=admin-users">Back to users</a></div></div>'
                . '<div class="card"><p><strong>' . h($target['role']) . '</strong> &middot; '
                . h($target['email'] ?: 'No sign-in email') . ' &middot; ' . h($target['phone']) . '</p>'
                . '<p class="text-muted">The sign-in email is read-only here. The contact phone is used for order coordination.</p>'
                . '<form method="post">' . csrf_field()
                . '<input type="hidden" name="user_id" value="' . (int)$target['id'] . '">'
                . '<div class="form-group"><label>Name<input type="text" name="name" maxlength="120" value="' . h($target['name']) . '" required></label></div>';
            if (in_array($target['role'], ['shop', 'wholesaler'], true)) {
                $body .= '<div class="form-group"><label>Contact phone<input type="tel" name="phone" maxlength="30" value="' . h($target['phone']) . '" required></label></div>'
                    . '<div class="form-group"><label>Business name<input type="text" name="business_name" maxlength="160" value="' . h($target['business_name']) . '" required></label></div>';
                if ($target['role'] === 'shop') {
                    $body .= '<div class="form-group"><label>Business type<select name="business_type" required>';
                    foreach (['Retail shop', 'Kiosk', 'Restaurant', 'Small hotel'] as $businessType) {
                        $selected = $target['business_type'] === $businessType ? ' selected' : '';
                        $body .= '<option value="' . h($businessType) . '"' . $selected . '>' . h($businessType) . '</option>';
                    }
                    $body .= '</select></label></div>';
                }
                $body .= '<div class="form-row">'
                    . '<div class="form-group"><label>State<input type="text" name="state" maxlength="100" value="' . h($target['state']) . '" required></label></div>'
                    . '<div class="form-group"><label>Town<input type="text" name="town" maxlength="100" value="' . h($target['town']) . '" required></label></div>'
                    . '</div><div class="form-row">'
                    . '<div class="form-group"><label>Area<input type="text" name="area" maxlength="120" value="' . h($target['area']) . '" required></label></div>'
                    . '<div class="form-group"><label>Landmark<input type="text" name="landmark" maxlength="255" value="' . h($target['landmark']) . '"></label></div>'
                    . '</div>';
            }
            $body .= '<button class="btn">Save profile</button></form></div>';
            $body .= '<p class="mt-2"><a class="btn small secondary" href="?r=admin-contact&amp;user_id=' . (int)$target['id'] . '">Manage contact and sessions</a></p>';
            page('Edit User', $body);
            break;

        /* =====================================================
           ADMIN: admin-users
           ===================================================== */
        case 'admin-users':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';
                $uid    = (int)($_POST['user_id'] ?? 0);

                if ($action === 'toggle_status') {
                    $stm = db()->prepare("SELECT role,status FROM fp_users WHERE id=? AND role IN ('shop','wholesaler')");
                    $stm->execute([$uid]);
                    $current = $stm->fetch();
                    if (!$current) throw new RuntimeException('User not found.');
                    $newStatus = ($current['status'] === 'verified' || $current['status'] === 'pending') ? 'suspended' : 'verified';
                    db()->prepare(
                        "UPDATE fp_users SET status=?,session_version=session_version+1
                         WHERE id=? AND role IN ('shop','wholesaler')"
                    )->execute([$newStatus, $uid]);
                    audit('admin_user_status_toggled', 'user', $uid, $newStatus);
                    flash('User status updated to ' . $newStatus . '.', 'success');
                    go('admin-users');
                }
            }

            $search = trim($_GET['q'] ?? '');
            $sql  = "SELECT * FROM fp_users WHERE role IN ('shop','wholesaler')";
            $args = [];
            if ($search !== '') {
                $sql .= ' AND (name LIKE ? OR phone LIKE ? OR email LIKE ? OR business_name LIKE ?)';
                $args[] = "%$search%"; $args[] = "%$search%"; $args[] = "%$search%"; $args[] = "%$search%";
            }
            $sql .= ' ORDER BY role, name LIMIT 200';
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $users = $stm->fetchAll();

            $body = '<div class="heading"><h1>Users</h1>'
                . '<form method="get" class="flex"><input type="hidden" name="r" value="admin-users">'
                . '<input type="text" name="q" placeholder="Search name, phone or email..." value="' . h($search) . '">'
                . '<button class="btn small">Search</button></form></div>';

            $body .= '<div class="table-wrap"><table><thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
            foreach ($users as $usr) {
                $body .= '<tr>'
                    . '<td>' . h($usr['name']) . ($usr['business_name'] ? '<div class="text-muted">' . h($usr['business_name']) . '</div>' : '') . '</td>'
                    . '<td>' . h($usr['phone']) . '</td>'
                    . '<td>' . h($usr['email'] ?: '—') . '</td>'
                    . '<td>' . h($usr['role']) . '</td>'
                    . '<td>' . badge($usr['status']) . '</td>'
                    . '<td><div class="flex">'
                    . '<a class="btn small secondary" href="?r=admin-user-edit&amp;id=' . (int)$usr['id'] . '">Edit</a>'
                    . '<a class="btn small secondary" href="?r=admin-contact&amp;user_id=' . (int)$usr['id'] . '">Contact &amp; sessions</a>'
                    . '<form method="post">' . csrf_field()
                        . '<input type="hidden" name="_action" value="toggle_status">'
                        . '<input type="hidden" name="user_id" value="' . (int)$usr['id'] . '">'
                        . '<button class="btn small ' . (in_array($usr['status'],['verified','pending'],true) ? 'danger' : '') . '">' . (in_array($usr['status'],['verified','pending'],true) ? 'Suspend' : 'Activate') . '</button></form>';
                $body .= '</div></td></tr>';
            }
            $body .= '</tbody></table></div>';

            page('Users', $body);
            break;

        /* =====================================================
           ADMIN: admin-orders
           ===================================================== */
        case 'admin-orders':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';
                $orderIdRaw = $_POST['order_id'] ?? '';
                if (!is_string($orderIdRaw) || !ctype_digit($orderIdRaw) || (int)$orderIdRaw < 1) {
                    throw new RuntimeException('Choose a valid order.');
                }
                $oid = (int)$orderIdRaw;

                if ($action === 'transition') {
                    $newStatus = is_string($_POST['new_status'] ?? null) ? $_POST['new_status'] : '';
                    $reasonRaw = is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '';
                    $reason = trim($reasonRaw);
                    if ($reason === '') throw new RuntimeException('Reason is required for admin status changes.');
                    OrderService::transition($oid, $u, $newStatus, $reason);
                    flash('Order status updated.', 'success');
                    go('admin-orders');
                } elseif ($action === 'refund') {
                    $refundMethod = $_POST['refund_method'] ?? '';
                    $refundReference = $_POST['refund_reference'] ?? '';
                    $refundReason = $_POST['refund_reason'] ?? '';
                    $refundAmount = $_POST['refund_amount'] ?? null;
                    if (!is_string($refundMethod) || !is_string($refundReference) || !is_string($refundReason)
                        || ($refundAmount !== null && !is_string($refundAmount))) {
                        throw new RuntimeException('Enter valid refund details.');
                    }
                    OrderService::recordRefund($oid, $refundMethod, $refundReference, $refundReason, $u, $refundAmount);
                    flash('Refund recorded. You may now cancel if needed.', 'success');
                    go('admin-orders');
                } else {
                    throw new RuntimeException('Invalid order action.');
                }
            }

            $statusFilter = $_GET['status'] ?? '';
            $payFilter    = $_GET['pstatus'] ?? '';
            $searchRaw    = $_GET['q'] ?? '';
            $search       = is_string($searchRaw) ? trim($searchRaw) : '';
            if (mb_strlen($search) > 80) {
                $search = mb_substr($search, 0, 80);
            }
            $pg           = max(1, (int)($_GET['pg'] ?? 1));
            $perPage      = 30;

            // Simplified e-commerce workflow statuses surfaced in the admin UI.
            $workflowStatuses = ['pending_payment','confirmed','processing','ready_for_fulfilment','completed','issue_reported','cancelled'];
            // Retired rider/delivery statuses stay readable for historic records but are no longer offered.
            $legacyDeliveryStatuses = ['placed','packed','picked_up','out_for_delivery','delivery_failed','delivered'];

            $validSt  = order_workflow_statuses();
            $validPst = ['unpaid','awaiting_verification','initializing','pending','paid','partially_refunded','failed','abandoned','cancelled','credit_outstanding','rejected','refunded'];
            if (!in_array($statusFilter, $validSt, true)) $statusFilter = '';
            if (!in_array($payFilter, $validPst, true)) $payFilter = '';

            $fromSql  = 'FROM fp_orders o
                         JOIN fp_users w ON w.id=o.wholesaler_id
                         LEFT JOIN fp_users s ON s.id=o.shop_id';
            $countSql = 'SELECT COUNT(*) ' . $fromSql;
            $sql      = 'SELECT o.*, w.business_name AS wholesaler_name,
                                COALESCE(s.business_name, o.guest_name, \'Guest\') AS shop_name
                         ' . $fromSql;
            $where    = [];
            $args     = [];

            if ($statusFilter !== '') {
                $where[] = 'o.status=?'; $args[] = $statusFilter;
            }
            if ($payFilter !== '') {
                $where[] = 'o.payment_status=?'; $args[] = $payFilter;
            }
            if ($search !== '') {
                $where[] = '(o.order_number LIKE ? OR s.business_name LIKE ? OR o.guest_name LIKE ? OR w.business_name LIKE ?)';
                $like = '%' . $search . '%';
                array_push($args, $like, $like, $like, $like);
            }
            if ($where) {
                $sql .= ' WHERE ' . implode(' AND ', $where);
                $countSql .= ' WHERE ' . implode(' AND ', $where);
            }

            $cntStm = db()->prepare($countSql);
            $cntStm->execute($args);
            $total = (int)$cntStm->fetchColumn();

            [$offset, $pages, $pg] = paginate($total, $perPage, $pg);
            $sql .= ' ORDER BY o.created_at DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $orders = $stm->fetchAll();

            $query = ['r' => 'admin-orders'];
            if ($statusFilter !== '') $query['status'] = $statusFilter;
            if ($payFilter !== '')    $query['pstatus'] = $payFilter;
            if ($search !== '')       $query['q'] = $search;
            $baseUrl  = '?' . http_build_query($query);
            $hasFilter = $statusFilter !== '' || $payFilter !== '' || $search !== '';

            $body = '<div class="heading"><h1>All Orders</h1>';
            if ($total > 0) {
                $body .= '<span class="heading-meta">' . (int)$total . ' order' . ($total === 1 ? '' : 's') . '</span>';
            }
            $body .= '</div>';

            // Compact, organised filter bar: search + order status + payment status.
            $body .= '<form method="get" class="orders-toolbar" role="search">'
                . '<input type="hidden" name="r" value="admin-orders">'
                . '<div class="orders-search">'
                . '<label class="sr-only" for="orders-q">Search orders</label>'
                . '<input type="search" id="orders-q" name="q" maxlength="80" placeholder="Search order reference or customer name" value="' . h($search) . '">'
                . '</div>'
                . '<div class="orders-selects">'
                . '<label class="sr-only" for="orders-status">Order status</label>'
                . '<select id="orders-status" name="status"><option value="">All statuses</option>';
            foreach ($workflowStatuses as $st) {
                $body .= '<option value="' . h($st) . '"' . ($statusFilter === $st ? ' selected' : '') . '>' . h(human_status($st)) . '</option>';
            }
            if (in_array($statusFilter, $legacyDeliveryStatuses, true)) {
                $body .= '<option value="' . h($statusFilter) . '" selected>' . h(human_status($statusFilter)) . ' (legacy)</option>';
            }
            $body .= '</select>'
                . '<label class="sr-only" for="orders-pstatus">Payment status</label>'
                . '<select id="orders-pstatus" name="pstatus"><option value="">All payments</option>';
            foreach ($validPst as $ps) {
                $body .= '<option value="' . h($ps) . '"' . ($payFilter === $ps ? ' selected' : '') . '>' . h(human_status($ps)) . '</option>';
            }
            $body .= '</select></div>'
                . '<div class="orders-toolbar-actions">'
                . '<button class="btn small">Apply</button>';
            if ($hasFilter) {
                $body .= '<a class="btn small secondary" href="?r=admin-orders">Clear</a>';
            }
            $body .= '</div></form>';

            if (!$orders) {
                $body .= '<div class="table-wrap"><div class="empty-state">'
                    . '<div class="icon" aria-hidden="true">&#9744;</div>'
                    . ($hasFilter
                        ? '<h1>No matching orders</h1><p>No orders match your current search or filters. Try different keywords, or clear the filters to see everything.</p><a class="btn small secondary" href="?r=admin-orders">Clear filters</a>'
                        : '<h1>No orders yet</h1><p>Orders placed by shops will appear here as soon as customers start buying.</p>')
                    . '</div></div>';
            } else {
                $body .= '<div class="table-wrap orders-table"><table><thead><tr>'
                    . '<th scope="col">Order</th><th scope="col">Shop</th><th scope="col">Wholesaler</th>'
                    . '<th scope="col" class="col-amount">Total</th><th scope="col">Status</th><th scope="col">Payment</th>'
                    . '<th scope="col" class="col-date">Date</th><th scope="col" class="col-actions">Actions</th>'
                    . '</tr></thead><tbody>';
                foreach ($orders as $o) {
                    $body .= '<tr>'
                        . '<td class="order-num"><a href="?r=order&id=' . (int)$o['id'] . '">' . h($o['order_number']) . '</a></td>'
                        . '<td class="col-customer">' . h($o['shop_name']) . '</td>'
                        . '<td class="col-wholesaler">' . h($o['wholesaler_name']) . '</td>'
                        . '<td class="col-amount"><strong>' . money($o['total']) . '</strong></td>'
                        . '<td>' . badge($o['status']) . '</td>'
                        . '<td>' . badge($o['payment_status']) . '</td>'
                        . '<td class="col-date">' . h(substr((string)$o['created_at'], 0, 10)) . '</td>'
                        . '<td class="col-actions"><div class="compact-flex">'
                        . order_transition_form($o, $u, 'transition', true);
                    if (in_array($o['payment_status'], ['paid', 'partially_refunded'], true)
                        && $o['payment_method'] === 'paystack'
                        && in_array($o['status'], ['pending_payment','placed','confirmed','processing','ready_for_fulfilment','issue_reported'], true)) {
                        $refundStmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM fp_refunds WHERE order_id=?');
                        $refundStmt->execute([(int)$o['id']]);
                        $remainingRefundMinor = max(
                            0,
                            CommissionService::moneyToMinor((string)$o['total'])
                                - CommissionService::moneyToMinor((string)$refundStmt->fetchColumn())
                        );
                        if ($remainingRefundMinor > 0) {
                            $remainingRefund = CommissionService::minorToMoney($remainingRefundMinor);
                            $body .= '<form method="post" class="flex">' . csrf_field()
                                . '<input type="hidden" name="_action" value="refund">'
                                . '<input type="hidden" name="order_id" value="' . (int)$o['id'] . '">'
                                . '<input type="hidden" name="refund_method" value="paystack">'
                                . '<input type="number" class="reason-input" name="refund_amount" min="0.01" max="' . h($remainingRefund) . '" step="0.01" value="' . h($remainingRefund) . '" aria-label="Refund amount" required>'
                                . '<input type="text" class="reason-input" name="refund_reference" placeholder="Refund reference" maxlength="120" required>'
                                . '<input type="text" class="reason-input" name="refund_reason" placeholder="Refund reason" maxlength="255" required>'
                                . '<button class="btn small amber">Refund</button></form>';
                        }
                    }
                    $body .= '<a class="btn small secondary" href="?r=order&id=' . (int)$o['id'] . '">Details</a>'
                        . '</div></td></tr>';
                }
                $body .= '</tbody></table></div>';
            }
            $body .= pagination_links($pages, $pg, $baseUrl);

            page('Admin Orders', $body);
            break;

        /* =====================================================
           ADMIN: admin-payments
           ===================================================== */
        case 'admin-payments':
            $u = require_role(['admin']);

            // Manual re-check of a pending transaction (see the payments route).
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (($_POST['_action'] ?? '') !== 'paystack_verify') {
                    throw new RuntimeException('Invalid payment action.');
                }
                $reference = is_string($_POST['reference'] ?? null) ? (string)$_POST['reference'] : '';
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,100}$/', $reference)) {
                    throw new RuntimeException('The Paystack transaction reference is invalid.');
                }
                try {
                    $payment = PaystackService::verifyAndSettle($reference);
                    if ($payment['status'] === 'success') {
                        flash('Payment verified. The transaction is successful and the order is marked paid.', 'success');
                    } else {
                        flash('Payment status is now ' . human_status((string)$payment['status']) . '.', 'warning');
                    }
                } catch (Throwable $e) {
                    error_log('Manual Paystack verification failed for ' . $reference . ': ' . $e->getMessage());
                    flash('Could not verify this payment yet: ' . $e->getMessage(), 'warning');
                }
                $filter = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
                go('admin-payments' . ($filter !== '' ? '&status=' . urlencode($filter) : ''));
            }

            $filter = $_GET['status'] ?? '';
            $validFilters = ['','initializing','pending','success','failed','abandoned','cancelled','reversed'];
            if (!in_array($filter, $validFilters, true)) $filter = '';

            $sql = "SELECT pt.*, COALESCE(s.business_name, 'Guest') AS shop_name,
                           (SELECT MIN(o.id) FROM fp_orders o WHERE o.checkout_group=pt.checkout_group) AS order_id,
                           (SELECT MIN(o.order_number) FROM fp_orders o WHERE o.checkout_group=pt.checkout_group) AS order_number,
                           (SELECT GROUP_CONCAT(DISTINCT w.business_name ORDER BY w.business_name SEPARATOR ', ')
                            FROM fp_orders o JOIN fp_users w ON w.id=o.wholesaler_id
                            WHERE o.checkout_group=pt.checkout_group) AS wholesaler_names
                    FROM fp_paystack_transactions pt
                    LEFT JOIN fp_users s ON s.id=pt.shop_id";
            $args = [];
            if ($filter) { $sql .= ' WHERE pt.status=?'; $args[] = $filter; }
            $sql .= ' ORDER BY pt.created_at DESC LIMIT 200';
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $pmts = $stm->fetchAll();

            $body = '<div class="heading"><h1>Paystack transactions</h1><div class="flex">';
            foreach ([''=>'All','initializing'=>'Initializing','pending'=>'Pending','success'=>'Successful','failed'=>'Failed','abandoned'=>'Abandoned','cancelled'=>'Cancelled','reversed'=>'Reversed'] as $v=>$l) {
                $cls = $filter===$v ? 'btn small' : 'btn small secondary';
                $body .= '<a href="?r=admin-payments' . ($v?'&status='.$v:'') . '" class="' . $cls . '">' . $l . '</a>';
            }
            $body .= '</div></div>';

            if (!$pmts) {
                $body .= '<div class="empty-state"><div class="icon">&#128176;</div><p>No Paystack transactions found.</p></div>';
            } else {
                $body .= '<div class="table-wrap"><table><thead><tr><th>Order</th><th>Shop</th><th>Wholesaler</th><th>Amount</th><th>Reference</th><th>Status</th><th>Date</th><th>Details</th></tr></thead><tbody>';
                foreach ($pmts as $pm) {
                    $amount = number_format((int)$pm['amount_minor'] / 100, 2, '.', '');
                    $awaiting = in_array($pm['status'], ['pending', 'initializing'], true);
                    $detailCell = $awaiting
                        ? '<form method="post" class="inline-form">' . csrf_field()
                            . '<input type="hidden" name="_action" value="paystack_verify">'
                            . '<input type="hidden" name="reference" value="' . h((string)$pm['reference']) . '">'
                            . '<button class="btn small">Verify status</button>'
                            . '</form>'
                        : h($pm['failure_reason'] ?: '—');
                    $body .= '<tr>'
                        . '<td><a href="?r=order&id=' . (int)$pm['order_id'] . '">' . h($pm['order_number']) . '</a></td>'
                        . '<td>' . h($pm['shop_name']) . '</td>'
                        . '<td>' . h($pm['wholesaler_names'] ?: '—') . '</td>'
                        . '<td><strong>' . money($amount) . '</strong> ' . h($pm['currency']) . '</td>'
                        . '<td>' . h($pm['reference']) . '</td>'
                        . '<td>' . badge($pm['status']) . '</td>'
                        . '<td>' . h(substr($pm['verified_at'] ?? $pm['created_at'],0,10)) . '</td>'
                        . '<td>' . $detailCell . '</td></tr>';
                }
                $body .= '</tbody></table></div>';
            }

            page('Admin Payments', $body);
            break;

        /* =====================================================
           ADMIN: categories
           ===================================================== */
        case 'categories':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';
                if ($action === 'add') {
                    ManagementService::createCategory(db(), $_POST['name'] ?? null, (int)$u['id']);
                    flash('Category added.', 'success');
                    go('categories');
                } elseif ($action === 'update') {
                    $cid = (int)($_POST['category_id'] ?? 0);
                    $activeRaw = $_POST['active'] ?? null;
                    if (!is_string($activeRaw) || !in_array($activeRaw, ['0', '1'], true)) {
                        throw new RuntimeException('Choose a valid category status.');
                    }
                    ManagementService::updateCategory(
                        db(),
                        $cid,
                        $_POST['name'] ?? null,
                        $activeRaw === '1',
                        (int)$u['id']
                    );
                    flash('Category updated.', 'success');
                    go('categories');
                }
            }

            $cats = db()->query('SELECT * FROM fp_categories ORDER BY name')->fetchAll();

            $body = '<div class="heading"><h1>Categories</h1></div>'
                . '<div class="card mb-2"><div class="card-header"><h2>Add category</h2></div>'
                . '<form method="post">' . csrf_field()
                . '<input type="hidden" name="_action" value="add">'
                . '<div class="flex"><input type="text" name="name" maxlength="100" placeholder="Category name" required>'
                . '<button class="btn">Add</button></div></form></div>';

            $body .= '<div class="table-wrap"><table><thead><tr><th>Name</th><th>Status</th><th>Action</th></tr></thead><tbody>';
            foreach ($cats as $c) {
                $formId = 'category-edit-' . (int)$c['id'];
                $body .= '<tr>'
                    . '<td><form id="' . $formId . '" method="post">' . csrf_field()
                    . '<input type="hidden" name="_action" value="update">'
                    . '<input type="hidden" name="category_id" value="' . (int)$c['id'] . '"></form>'
                    . '<input form="' . $formId . '" type="text" name="name" value="' . h($c['name']) . '" maxlength="100" aria-label="Category name" required></td>'
                    . '<td><select form="' . $formId . '" name="active" aria-label="Category status">'
                    . '<option value="1"' . ($c['active'] ? ' selected' : '') . '>Active</option>'
                    . '<option value="0"' . (!$c['active'] ? ' selected' : '') . '>Archived</option></select></td>'
                    . '<td><button form="' . $formId . '" class="btn small secondary">Save</button></td>'
                    . '</tr>';
            }
            $body .= '</tbody></table></div>';

            page('Categories', $body);
            break;

        /* =====================================================
           ADMIN: site-settings
           ===================================================== */
        case 'site-settings':
            $u = require_role(['admin']);

            $settingKeys = [
                'contact_email' => 'Business email',
                'contact_phone' => 'Business phone',
                'contact_whatsapp' => 'WhatsApp number (international format)',
                'contact_address' => 'Business location or address',
                'social_facebook' => 'Facebook URL',
                'social_instagram' => 'Instagram URL',
                'social_linkedin' => 'LinkedIn URL',
                'about_intro' => 'About Us introduction',
                'about_description' => 'Why DUKIVARA was created',
            ];
            $settingInput = static function (string $key): string {
                return trim(is_string($_POST[$key] ?? null) ? $_POST[$key] : '');
            };

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                foreach ($settingKeys as $key => $label) {
                    $val = $settingInput($key);
                    if (in_array($key, ['social_facebook', 'social_instagram', 'social_linkedin'], true)
                        && $val !== ''
                        && (!filter_var($val, FILTER_VALIDATE_URL)
                            || !in_array(strtolower((string)parse_url($val, PHP_URL_SCHEME)), ['http', 'https'], true))) {
                        flash($label . ' must be a valid https:// or http:// URL.', 'error');
                        go('site-settings');
                    }
                    if ($key === 'contact_email' && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                        flash('Enter a valid business email address.', 'error');
                        go('site-settings');
                    }
                    if ($key === 'contact_whatsapp' && $val !== '' && !preg_match('/^\+?[0-9 ()-]{7,30}$/', $val)) {
                        flash('Enter the WhatsApp number using digits and an optional leading +.', 'error');
                        go('site-settings');
                    }
                    if ($key === 'contact_phone' && $val !== '' && !PhoneNumber::isValidGhana($val)) {
                        flash('Enter a Ghana business phone number, for example +233XXXXXXXXX.', 'error');
                        go('site-settings');
                    }
                    if (($key === 'about_intro' && strlen($val) > 2000)
                        || ($key === 'about_description' && strlen($val) > 5000)) {
                        flash($label . ' is too long.', 'error');
                        go('site-settings');
                    }
                }
                foreach ($settingKeys as $key => $_label) {
                    $val = $settingInput($key);
                    if ($key === 'contact_phone' && $val !== '') {
                        $val = PhoneNumber::normalizeGhana($val);
                    }
                    db()->prepare(
                        'INSERT INTO fp_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=?'
                    )->execute([$key, $val, $val]);
                }
                audit('settings_updated','settings');
                flash('Settings saved.', 'success');
                go('site-settings');
            }

            $paystackStatus = PaystackService::configurationStatus();
            $body = '<div class="heading"><h1>Site Settings</h1></div>'
                . '<div class="card mb-2"><div class="card-header"><h2>Paystack configuration</h2></div>'
                . '<p>Provider: <strong>Paystack</strong> &middot; Status: ' . badge($paystackStatus['configured'] ? 'active' : 'inactive')
                . ' &middot; Mode: <strong>' . h(ucfirst((string)$paystackStatus['mode'])) . '</strong>'
                . ' &middot; Currency: <strong>' . h((string)$paystackStatus['currency']) . '</strong></p>'
                . '<p>Secret key: ' . ($paystackStatus['secret_key_configured'] ? 'Configured' : 'Not configured')
                . ' &middot; Public key: ' . ($paystackStatus['public_key_configured'] ? 'Configured' : 'Not configured')
                . ' &middot; Callback: ' . ($paystackStatus['callback_configured'] ? 'Configured' : 'Not configured')
                . ' &middot; Webhook: ' . ($paystackStatus['webhook_configured'] ? 'Configured' : 'Not configured') . '</p>'
                . '<p class="text-muted">Keys are managed in environment configuration and are never displayed here.</p></div>'
                . '<div class="card"><form method="post">' . csrf_field();
            foreach ($settingKeys as $key => $label) {
                $val = setting($key, '');
                $body .= '<div class="form-group"><label>' . h($label);
                if (in_array($key, ['about_intro', 'about_description'], true)) {
                    $maxLength = $key === 'about_intro' ? 2000 : 5000;
                    $body .= '<textarea name="' . h($key) . '" rows="4" maxlength="' . $maxLength . '">' . h($val) . '</textarea>';
                } else {
                    $type = match ($key) {
                        'contact_email' => 'email',
                        'contact_phone', 'contact_whatsapp' => 'tel',
                        default => str_starts_with($key, 'social_') ? 'url' : 'text',
                    };
                    $maxLength = match ($key) {
                        'contact_email' => 254,
                        'contact_phone', 'contact_whatsapp' => 30,
                        'contact_address' => 255,
                        default => 2048,
                    };
                    $body .= '<input type="' . $type . '" maxlength="' . $maxLength . '" name="' . h($key) . '" value="' . h($val) . '">';
                }
                $body .= '</label></div>';
            }
            $body .= '<p class="text-muted">About Us delivery locations are based on retailer and wholesaler contact details. Transportation and collection are coordinated directly with each supplier.</p>';
            $body .= '<button class="btn">Save settings</button></form></div>';

            page('Site Settings', $body);
            break;

        /* =====================================================
           ADMIN: contact enquiries
           ===================================================== */
        case 'admin-enquiries':
            $u = require_role(['admin']);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $enquiryId = (int)($_POST['enquiry_id'] ?? 0);
                $newStatus = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
                if (!in_array($newStatus, ['pending', 'resolved', 'closed'], true)) {
                    throw new RuntimeException('Choose a valid enquiry status.');
                }
                $exists = db()->prepare('SELECT id FROM fp_contact_enquiries WHERE id=?');
                $exists->execute([$enquiryId]);
                if (!$exists->fetchColumn()) {
                    throw new RuntimeException('Contact enquiry not found.');
                }
                db()->prepare('UPDATE fp_contact_enquiries SET status=? WHERE id=?')->execute([$newStatus, $enquiryId]);
                audit('contact_enquiry_status_updated', 'contact_enquiry', $enquiryId, $newStatus);
                flash('Enquiry status updated.', 'success');
                go('admin-enquiries');
            }

            $enquiries = db()->query(
                'SELECT id,name,email,phone,subject,message,status,created_at
                 FROM fp_contact_enquiries ORDER BY created_at DESC LIMIT 300'
            )->fetchAll();
            $body = '<div class="heading"><h1>Contact enquiries</h1></div>';
            if (!$enquiries) {
                $body .= '<div class="empty-state"><p>No contact enquiries have been submitted.</p></div>';
            } else {
                foreach ($enquiries as $enquiry) {
                    $body .= '<article class="card mb-1 enquiry-card"><div class="card-header"><div>'
                        . '<h2>' . h($enquiry['subject']) . '</h2><p class="text-muted">'
                        . h($enquiry['name']) . ' &middot; '
                        . '<a href="mailto:' . h($enquiry['email']) . '">' . h($enquiry['email']) . '</a>'
                        . (!empty($enquiry['phone']) ? ' &middot; ' . h($enquiry['phone']) : '')
                        . ' &middot; ' . h($enquiry['created_at']) . '</p></div>'
                        . badge($enquiry['status']) . '</div>'
                        . '<p class="enquiry-message">' . nl2br(h($enquiry['message'])) . '</p>'
                        . '<form method="post" class="flex">' . csrf_field()
                        . '<input type="hidden" name="enquiry_id" value="' . (int)$enquiry['id'] . '">'
                        . '<label>Status <select name="status">'
                        . '<option value="pending"' . ($enquiry['status'] === 'pending' ? ' selected' : '') . '>Pending</option>'
                        . '<option value="resolved"' . ($enquiry['status'] === 'resolved' ? ' selected' : '') . '>Resolved</option>'
                        . '<option value="closed"' . ($enquiry['status'] === 'closed' ? ' selected' : '') . '>Closed</option>'
                        . '</select></label><button class="btn small">Update status</button></form></article>';
                }
            }
            page('Contact Enquiries', $body);
            break;

        /* =====================================================
           ADMIN: payouts
           ===================================================== */
        case 'payouts':
            $u = require_role(['admin']);

            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = $_POST['_action'] ?? '';

                if ($action === 'generate') {
                    $wholesalerIdRaw = $_POST['wholesaler_id'] ?? '';
                    if (!is_string($wholesalerIdRaw) || !ctype_digit($wholesalerIdRaw) || (int)$wholesalerIdRaw < 1) {
                        throw new RuntimeException('Choose a valid wholesaler.');
                    }
                    $wid  = (int)$wholesalerIdRaw;
                    $from = $_POST['period_start'] ?? '';
                    $to   = $_POST['period_end'] ?? '';
                    if (!is_string($from) || !is_string($to)
                        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)
                        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
                        || !checkdate((int)substr($from,5,2), (int)substr($from,8,2), (int)substr($from,0,4))
                        || !checkdate((int)substr($to,5,2), (int)substr($to,8,2), (int)substr($to,0,4))
                        || $from > $to) {
                        throw new RuntimeException('Enter a valid date range.');
                    }
                    $db = db();
                    $db->beginTransaction();
                    try {
                        $wStm = $db->prepare("SELECT id FROM fp_users WHERE id=? AND role='wholesaler' AND status='verified' FOR UPDATE");
                        $wStm->execute([$wid]);
                        if (!$wStm->fetchColumn()) throw new RuntimeException('Wholesaler not found.');

                        $q = $db->prepare("SELECT o.id, o.subtotal, o.commission_amount FROM fp_orders o LEFT JOIN fp_payout_orders po ON po.order_id=o.id WHERE o.wholesaler_id=? AND o.status IN ('completed','delivered') AND o.payment_status IN ('paid','partially_refunded') AND o.delivered_at IS NOT NULL AND DATE(o.delivered_at) BETWEEN ? AND ? AND po.order_id IS NULL FOR UPDATE");
                        $q->execute([$wid,$from,$to]);
                        $candidates = $q->fetchAll();
                        $eligible = [];
                        $grossMinor = 0;
                        $commissionMinor = 0;
                        foreach ($candidates as $candidate) {
                            $remainingMinor = CommissionService::moneyToMinor(
                                commission_service()->remainingProductAmount($candidate)
                            );
                            if ($remainingMinor < 1) {
                                continue;
                            }
                            $orderCommissionMinor = CommissionService::moneyToMinor((string)$candidate['commission_amount']);
                            $orderCommissionMinor = max(0, min($remainingMinor, $orderCommissionMinor));
                            $candidate['remaining_product_amount'] = CommissionService::minorToMoney($remainingMinor);
                            $candidate['remaining_commission_amount'] = CommissionService::minorToMoney($orderCommissionMinor);
                            $eligible[] = $candidate;
                            $grossMinor += $remainingMinor;
                            $commissionMinor += $orderCommissionMinor;
                        }
                        if (!$eligible) throw new RuntimeException('No eligible completed or legacy delivered orders found for this period.');

                        $gross      = CommissionService::minorToMoney($grossMinor);
                        $commission = CommissionService::minorToMoney($commissionMinor);
                        $net        = CommissionService::minorToMoney($grossMinor - $commissionMinor);

                        $db->prepare("INSERT INTO fp_wholesaler_payouts(wholesaler_id,period_start,period_end,gross_amount,commission_amount,net_amount,status,generated_by) VALUES(?,?,?,?,?,?,'generated',?)")
                            ->execute([$wid,$from,$to,$gross,$commission,$net,$u['id']]);
                        $payoutId = (int)$db->lastInsertId();

                        $link = $db->prepare('INSERT INTO fp_payout_orders(payout_id,order_id) VALUES(?,?)');
                        foreach ($eligible as $eo) {
                            $link->execute([$payoutId,(int)$eo['id']]);
                        }
                        audit('payout_generated','payout',$payoutId);
                        $db->commit();
                        flash('Payout generated for ' . count($eligible) . ' orders.','success');
                        go('payouts');
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) $db->rollBack();
                        throw $e;
                    }
                } elseif ($action === 'mark_paid') {
                    $payoutIdRaw = $_POST['payout_id'] ?? '';
                    $referenceRaw = $_POST['payment_reference'] ?? '';
                    if (!is_string($payoutIdRaw) || !ctype_digit($payoutIdRaw) || (int)$payoutIdRaw < 1) {
                        throw new RuntimeException('Choose a valid payout.');
                    }
                    if (!is_string($referenceRaw)) {
                        throw new RuntimeException('Enter a valid payment reference.');
                    }
                    $pid = (int)$payoutIdRaw;
                    $reference = trim($referenceRaw);
                    if ($reference === '' || mb_strlen($reference, 'UTF-8') > 120) {
                        throw new RuntimeException('Enter a payment reference of at most 120 characters.');
                    }
                    $db = db();
                    $db->beginTransaction();
                    try {
                        $stmt = $db->prepare(
                            "SELECT id FROM fp_wholesaler_payouts WHERE id=? AND status='generated' FOR UPDATE"
                        );
                        $stmt->execute([$pid]);
                        if (!$stmt->fetchColumn()) {
                            throw new RuntimeException('Payout not found or already paid.');
                        }
                        $referenceCheck = $db->prepare(
                            'SELECT COUNT(*) FROM fp_wholesaler_payouts WHERE payment_reference = ?'
                        );
                        $referenceCheck->execute([$reference]);
                        if ((int)$referenceCheck->fetchColumn() > 0) {
                            throw new RuntimeException('This payment reference has already been used.');
                        }
                        $q = $db->prepare(
                            "UPDATE fp_wholesaler_payouts SET status='paid',paid_by=?,paid_at=NOW(),payment_reference=? WHERE id=?"
                        );
                        $q->execute([$u['id'], $reference, $pid]);
                        audit('payout_paid','payout',$pid,$reference);
                        $db->commit();
                    } catch (Throwable $e) {
                        if ($db->inTransaction()) $db->rollBack();
                        throw $e;
                    }
                    flash('Payout marked as paid.','success');
                    go('payouts');
                }
            }

            $wholesalers = db()->query("SELECT id,business_name FROM fp_users WHERE role='wholesaler' AND status='verified' ORDER BY business_name")->fetchAll();
            $payouts = db()->query("SELECT p.*,u.business_name FROM fp_wholesaler_payouts p JOIN fp_users u ON u.id=p.wholesaler_id ORDER BY p.created_at DESC")->fetchAll();

            $wsOptions = '';
            foreach ($wholesalers as $w) {
                $wsOptions .= '<option value="' . (int)$w['id'] . '">' . h($w['business_name']) . '</option>';
            }

            $body = '<div class="heading"><h1>Wholesaler Payouts</h1></div>'
                . '<div class="card mb-2"><div class="card-header"><h2>Generate payout</h2></div>'
                . '<form method="post">' . csrf_field()
                . '<input type="hidden" name="_action" value="generate">'
                . '<div class="form-row-3">'
                . '<div class="form-group"><label>Wholesaler<select name="wholesaler_id">' . $wsOptions . '</select></label></div>'
                . '<div class="form-group"><label>Period start<input type="date" name="period_start" value="' . date('Y-m-01') . '" required></label></div>'
                . '<div class="form-group"><label>Period end<input type="date" name="period_end" value="' . date('Y-m-d') . '" required></label></div>'
                . '</div><p class="text-muted">Commission is earned from verified product sales and deducted from the wholesaler&rsquo;s proceeds. These payouts represent the remaining wholesaler net; generated payouts are not paid until marked paid. Only completed or legacy delivered orders are eligible for payout.</p><button class="btn">Generate payout</button></form></div>';

            if (!$payouts) {
                $body .= '<div class="empty-state"><div class="icon">&#128176;</div><p>No payouts generated yet.</p></div>';
            } else {
                $body .= '<div class="table-wrap"><table><thead><tr><th>Wholesaler</th><th>Period</th><th>Gross</th><th>Commission</th><th>Net</th><th>Status</th><th>Action</th></tr></thead><tbody>';
                foreach ($payouts as $pay) {
                    $body .= '<tr>'
                        . '<td>' . h($pay['business_name']) . '</td>'
                        . '<td>' . h($pay['period_start']) . ' &ndash; ' . h($pay['period_end']) . '</td>'
                        . '<td>' . money($pay['gross_amount']) . '</td>'
                        . '<td>' . money($pay['commission_amount']) . '</td>'
                        . '<td><strong>' . money($pay['net_amount']) . '</strong></td>'
                        . '<td>' . badge($pay['status']) . '</td>'
                        . '<td>';
                    if ($pay['status'] === 'generated') {
                        $body .= '<form method="post">' . csrf_field()
                            . '<input type="hidden" name="_action" value="mark_paid">'
                            . '<input type="hidden" name="payout_id" value="' . (int)$pay['id'] . '">'
                            . '<input type="text" class="reason-input" name="payment_reference" placeholder="Payment reference" maxlength="120" required>'
                            . '<button class="btn small">Mark paid</button></form>';
                    } else {
                        $body .= '<span class="text-muted">Paid ' . h(substr($pay['paid_at']??'',0,10))
                            . ($pay['payment_reference'] !== null ? ' &middot; Ref: ' . h($pay['payment_reference']) : '')
                            . '</span>';
                    }
                    $body .= '</td></tr>';
                }
                $body .= '</tbody></table></div>';
            }

            page('Payouts', $body);
            break;

        /* =====================================================
           ADMIN: order issues (compatibility route and table names retained)
           ===================================================== */
        case 'admin-disputes':
            $u = require_role(['admin']);
            $receiptService = delivery_receipt_service();
            if (!$receiptService->isAvailable()) {
                page(
                    'Order issues',
                    '<div class="heading"><h1>Order issues</h1></div>'
                    . '<div class="alert alert-warning">Receipt and order-issue support requires the consolidated '
                    . 'database/fullshelf_ssd.sql schema. Existing databases need a verified backup and reviewed schema upgrade.</div>'
                );
                break;
            }

            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = is_string($_POST['_action'] ?? null) ? $_POST['_action'] : '';
                $rawDisputeId = $_POST['dispute_id'] ?? '';
                if (!is_string($rawDisputeId) || !ctype_digit($rawDisputeId) || (int)$rawDisputeId < 1) {
                    throw new RuntimeException('Choose a valid order issue.');
                }
                $disputeId = (int)$rawDisputeId;
                if ($action === 'mark_under_review') {
                    $receiptService->markUnderReview($u, $disputeId, $_POST['notes'] ?? '', $ip);
                    flash('Order issue marked as under review.', 'success');
                } elseif ($action === 'resolve_delivery_dispute') {
                    $receiptService->resolveDispute(
                        $u,
                        $disputeId,
                        $_POST['resolution'] ?? '',
                        $_POST['notes'] ?? '',
                        $ip
                    );
                    flash('Order issue resolved and the retailer was notified.', 'success');
                } else {
                    throw new RuntimeException('Invalid order issue action.');
                }
                go('admin-disputes&id=' . $disputeId);
            }

            $statusFilter = $_GET['status'] ?? '';
            $query = $_GET['q'] ?? '';
            $disputes = $receiptService->adminDisputes($u, $statusFilter, $query);
            $rawDisputeId = $_GET['id'] ?? '';
            $detailId = is_string($rawDisputeId) && ctype_digit($rawDisputeId) ? (int)$rawDisputeId : 0;
            $detail = $detailId > 0 ? $receiptService->disputeDetail($u, $detailId) : null;
            if ($detailId > 0 && !$detail) {
                http_response_code(404);
                page('Order issues', '<div class="card"><h1>Order issue not found.</h1><a class="btn" href="?r=admin-disputes">Back to order issues</a></div>');
                break;
            }

            $body = '<div class="heading"><h1>Order issues</h1></div>'
                . '<div class="flex mb-2">';
            foreach (['' => 'All', 'open' => 'Open', 'under_review' => 'Under review', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'] as $value => $label) {
                $body .= '<a class="btn small' . ($statusFilter === $value ? '' : ' secondary') . '" href="?r=admin-disputes&amp;status=' . $value . '">' . $label . '</a>';
            }
            $body .= '</div><form method="get" class="flex mb-2"><input type="hidden" name="r" value="admin-disputes">'
                . '<input type="hidden" name="status" value="' . h((string)$statusFilter) . '">'
                . '<input type="search" name="q" maxlength="120" placeholder="Order, retailer or issue text" value="' . h(is_string($query) ? $query : '') . '">'
                . '<button class="btn small">Search</button></form>';

            if ($detail) {
                $body .= '<p><a href="?r=admin-disputes">&larr; All order issues</a></p>'
                    . '<div class="card"><div class="card-header"><div><h2>Order issue #' . (int)$detail['id'] . '</h2>'
                    . '<p class="text-muted">Order <a href="?r=order&amp;id=' . (int)$detail['order_id'] . '">'
                    . h((string)$detail['order_number']) . '</a> &middot; ' . h((string)$detail['shop_name']) . '</p></div>'
                    . badge((string)$detail['status']) . '</div>'
                    . '<p><strong>Category:</strong> ' . h(human_status((string)$detail['category'])) . '</p>'
                    . '<p>' . nl2br(h((string)$detail['details'])) . '</p>'
                    . '<p class="text-muted">Submitted ' . h(substr((string)$detail['created_at'], 0, 19)) . '</p>';
                if (!empty($detail['resolution'])) {
                    $body .= '<div class="alert alert-info"><strong>Resolution:</strong> '
                        . h(human_status((string)$detail['resolution'])) . '<br>'
                        . nl2br(h((string)$detail['resolution_notes'])) . '</div>';
                }
                $body .= '<h3>Affected items</h3><div class="table-wrap"><table><thead><tr><th>Product</th><th>Quantity</th><th>Line total</th></tr></thead><tbody>';
                foreach ($detail['items'] as $item) {
                    $body .= '<tr><td>' . h((string)$item['product_name']) . '</td><td>'
                        . (int)$item['quantity'] . '</td><td>' . money($item['line_total']) . '</td></tr>';
                }
                $body .= '</tbody></table></div>';
                if (in_array($detail['status'], ['open', 'under_review'], true)) {
                    if ($detail['status'] === 'open') {
                        $body .= '<form method="post" class="mt-2">' . csrf_field()
                            . '<input type="hidden" name="_action" value="mark_under_review">'
                            . '<input type="hidden" name="dispute_id" value="' . (int)$detail['id'] . '">'
                            . '<label>Review notes<textarea name="notes" minlength="5" maxlength="1000" rows="3" required></textarea></label>'
                            . '<button class="btn secondary" type="submit">Mark under review</button></form>';
                    }
                    $body .= '<form method="post" class="mt-2">' . csrf_field()
                        . '<input type="hidden" name="_action" value="resolve_delivery_dispute">'
                        . '<input type="hidden" name="dispute_id" value="' . (int)$detail['id'] . '">'
                        . '<div class="form-group"><label>Resolution<select name="resolution" required>'
                        . '<option value="receipt_confirmed">Receipt confirmed</option>'
                        . '<option value="replacement_received">Replacement received</option>'
                        . '<option value="refunded">Refund approved</option>'
                        . '<option value="cancelled">Order cancelled</option>'
                        . '<option value="dismissed">Dismissed</option>'
                        . '</select></label></div><label>Resolution notes<textarea name="notes" minlength="5" maxlength="1000" rows="3" required></textarea></label>'
                        . '<p class="text-muted">Refund approval unlocks the administrator refund form; the Paystack refund still must be recorded separately.</p>'
                        . '<button class="btn" type="submit">Resolve order issue</button></form>';
                }
                $body .= '<h3 class="mt-2">History</h3><ul class="timeline">';
                foreach ($detail['history'] as $entry) {
                    $body .= '<li><div class="timeline-body"><div class="timeline-title">'
                        . h(human_status((string)$entry['action'])) . ' &middot; ' . h((string)$entry['actor_name']) . '</div>'
                        . '<div class="timeline-meta">' . h(substr((string)$entry['created_at'], 0, 19))
                        . ($entry['notes'] ? ' &middot; ' . h((string)$entry['notes']) : '') . '</div></div></li>';
                }
                $body .= '</ul></div>';
            } else {
                $body .= '<div class="heading"><h2>All order issues</h2></div>';
                if (!$disputes) {
                    $body .= '<div class="empty-state"><p>No order issues found.</p></div>';
                } else {
                    $body .= '<div class="table-wrap"><table><thead><tr><th>Issue</th><th>Order</th><th>Retailer</th><th>Category</th><th>Items</th><th>Status</th><th>Submitted</th></tr></thead><tbody>';
                    foreach ($disputes as $dispute) {
                        $body .= '<tr><td><a href="?r=admin-disputes&amp;id=' . (int)$dispute['id'] . '">#'
                            . (int)$dispute['id'] . '</a></td><td><a href="?r=order&amp;id=' . (int)$dispute['order_id'] . '">'
                            . h((string)$dispute['order_number']) . '</a></td><td>' . h((string)$dispute['shop_name']) . '</td>'
                            . '<td>' . h(human_status((string)$dispute['category'])) . '</td><td>'
                            . (int)$dispute['item_count'] . '</td><td>' . badge((string)$dispute['status']) . '</td><td>'
                            . h(substr((string)$dispute['created_at'], 0, 10)) . '</td></tr>';
                    }
                    $body .= '</tbody></table></div>';
                }
            }

            page('Order issues', $body);
            break;

        case 'audit-log':
            $u = require_role(['admin']);

            $pg         = max(1,(int)($_GET['pg']??1));
            $perPage    = 50;
            $actionFilt = trim($_GET['action'] ?? '');

            $countSql = 'SELECT COUNT(*) FROM fp_audit_logs';
            $sql      = 'SELECT a.*, u.name AS user_name FROM fp_audit_logs a LEFT JOIN fp_users u ON u.id=a.user_id';
            $args     = [];
            if ($actionFilt !== '') {
                $countSql .= ' WHERE action LIKE ?';
                $sql      .= ' WHERE a.action LIKE ?';
                $args[]    = '%' . $actionFilt . '%';
            }

            $cntStm = db()->prepare($countSql);
            $cntStm->execute($args);
            $total = (int)$cntStm->fetchColumn();

            [$offset, $pages, $pg] = paginate($total, $perPage, $pg);
            $sql .= ' ORDER BY a.created_at DESC LIMIT ' . $perPage . ' OFFSET ' . $offset;
            $stm = db()->prepare($sql);
            $stm->execute($args);
            $logs = $stm->fetchAll();

            $baseUrl = '?r=audit-log&action=' . urlencode($actionFilt);

            $body = '<div class="heading"><h1>Audit Log</h1>'
                . '<form method="get" class="flex"><input type="hidden" name="r" value="audit-log">'
                . '<input type="text" name="action" placeholder="Filter by action..." value="' . h($actionFilt) . '">'
                . '<button class="btn small">Filter</button></form></div>';

            $body .= '<div class="table-wrap"><table><thead><tr><th>Date</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th><th>IP</th></tr></thead><tbody>';
            foreach ($logs as $log) {
                $body .= '<tr>'
                    . '<td>' . h(substr($log['created_at'],0,16)) . '</td>'
                    . '<td>' . ($log['user_name'] ? h($log['user_name']) : '<span class="text-muted">System</span>') . '</td>'
                    . '<td><code>' . h($log['action']) . '</code></td>'
                    . '<td>' . h($log['entity_type'] ?? '') . ($log['entity_id'] ? ' #' . (int)$log['entity_id'] : '') . '</td>'
                    . '<td class="text-muted audit-details">' . h(substr($log['details']??'',0,100)) . '</td>'
                    . '<td class="text-muted">' . h($log['ip_address'] ?? '') . '</td>'
                    . '</tr>';
            }
            $body .= '</tbody></table></div>';
            $body .= pagination_links($pages, $pg, $baseUrl);

            page('Audit Log', $body);
            break;

        /* =====================================================
           MANAGE-ORDERS POST DISPATCHER
           Handles POST actions submitted from manage-orders page
           ===================================================== */

        /* =====================================================
           404 fallback
           ===================================================== */
        default:
            http_response_code(404);
            page('Not found', '<div class="card"><div class="empty-state"><div class="icon">&#128204;</div><h1>Page not found</h1><p>The page you requested does not exist.</p><a href="?r=dashboard" class="btn">Go to dashboard</a></div></div>');
            break;

    } // end switch

} catch (Throwable $e) {
    error_log('DUKIVARA error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    $errBody = '<div class="card"><div class="empty-state">'
        . '<div class="icon">&#9888;&#65039;</div>'
        . '<h1>Something went wrong</h1>'
        . '<p>Please try again. If the problem continues, contact the administrator.</p>'
        . '</div></div>';
    page('Error', $errBody);
}
