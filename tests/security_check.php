<?php
/**
 * Static security pattern audit for the DUKIVARA front controller and services.
 * Scans for common vulnerabilities without executing HTTP requests.
 */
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

$src = file_get_contents(dirname(__DIR__) . '/public/index.php');
$service = file_get_contents(dirname(__DIR__) . '/app/Services/OrderService.php');
$paystackService = file_get_contents(dirname(__DIR__) . '/app/Services/PaystackService.php');
$managementService = file_get_contents(dirname(__DIR__) . '/app/Services/ManagementService.php');
$boot = is_file(dirname(__DIR__) . '/app/dukivara_loader.php')
    ? file_get_contents(dirname(__DIR__) . '/app/dukivara_loader.php')
    : '';
$environmentConfig = is_file(dirname(__DIR__) . '/config.environment.php')
    ? file_get_contents(dirname(__DIR__) . '/config.environment.php')
    : '';
$accountService = file_get_contents(dirname(__DIR__) . '/app/Services/AccountService.php');
$contactVerificationService = file_get_contents(dirname(__DIR__) . '/app/Services/ContactVerificationService.php');
$receiptService = file_get_contents(dirname(__DIR__) . '/app/Services/DeliveryReceiptService.php');
$commissionService = file_get_contents(dirname(__DIR__) . '/app/Services/CommissionService.php');
$schema = file_get_contents(dirname(__DIR__) . '/database/fullshelf_ssd.sql');
$appJs = file_get_contents(dirname(__DIR__) . '/public/assets/app.js');
$styles = file_get_contents(dirname(__DIR__) . '/public/assets/style.css');
$documentAccess = is_file(dirname(__DIR__) . '/public/uploads/documents/.htaccess')
    ? file_get_contents(dirname(__DIR__) . '/public/uploads/documents/.htaccess')
    : '';
$readme = file_get_contents(dirname(__DIR__) . '/README.md');
$techNotes = file_get_contents(dirname(__DIR__) . '/docs/steering/tech.md');
foreach (['src', 'service', 'paystackService', 'managementService', 'boot', 'environmentConfig', 'accountService', 'contactVerificationService', 'receiptService', 'commissionService', 'schema', 'appJs', 'styles', 'documentAccess', 'readme', 'techNotes'] as $crlfSource) {
    if (isset($$crlfSource) && is_string($$crlfSource)) {
        $$crlfSource = str_replace("\r\n", "\n", $$crlfSource);
    }
}
$lines = explode("\n", $src);

require_once dirname(__DIR__) . '/app/Core/PasswordPolicy.php';

$pass = 0;
$fail = 0;
$issues = [];

function sec_check(string $desc, bool $ok, string $detail = ''): void {
    global $pass, $fail, $issues;
    if ($ok) { echo "  PASS  $desc\n"; $pass++; }
    else {
        $message = "  FAIL  $desc" . ($detail ? " — $detail" : '');
        echo $message . "\n";
        fwrite(STDERR, $message . "\n");
        $fail++;
        $issues[] = $desc;
    }
}

sec_check('Runtime bootstrap is available for static security validation', $boot !== '');

echo "\n=== SQL INJECTION ===\n";

$rawGets = preg_grep('/->query\s*\(.*\$_(GET|POST|REQUEST|COOKIE)/i', $lines);
sec_check("No raw user data in db()->query()", count($rawGets) === 0,
    count($rawGets) ? implode('; ', array_slice($rawGets, 0, 2)) : '');

$rawConcat = preg_grep('/->prepare\s*\(\s*["\'][^"\']*\$_(GET|POST|REQUEST)/i', $lines);
sec_check("No \$_GET/\$_POST concatenated into prepare()", count($rawConcat) === 0);

$stringBuild = preg_grep('/"\s*\.\s*\$_(GET|POST|REQUEST)|WHERE.*\$_(GET|POST|REQUEST)/i', $lines);
sec_check("No SQL string concatenation with user input", count($stringBuild) === 0);

echo "\n=== XSS OUTPUT ESCAPING ===\n";

$rawEcho = preg_grep('/echo\s+.*\$_(GET|POST|REQUEST|COOKIE)\b/i', $lines);
sec_check("No raw echo of superglobal vars", count($rawEcho) === 0,
    count($rawEcho) ? "line " . array_key_first($rawEcho) : '');

$hCount = preg_match_all('/\bh\s*\(/', $src);
sec_check("At least 150 h() escape calls present", $hCount >= 150, "found: $hCount");

echo "\n=== CSRF ===\n";

$formOpens  = preg_match_all('/<form\s[^>]*method=["\']?post/i', $src);
$csrfFields = preg_match_all('/csrf_field\(\)|name="_csrf"/i', $src);
sec_check("CSRF fields >= POST forms", $csrfFields >= $formOpens,
    "forms: $formOpens, csrf fields: $csrfFields");

sec_check("verify_csrf() called at bootstrap", str_contains($src, 'verify_csrf()'));
sec_check(
    "Paystack webhook authenticates the raw request body with HMAC-SHA512",
    str_contains($src, "file_get_contents('php://input')")
        && str_contains($src, 'PaystackService::verifyWebhookSignature($payload, $signature)')
        && str_contains($paystackService, "hash_hmac('sha512'")
        && str_contains($paystackService, 'hash_equals(')
);

echo "\n=== AUTHENTICATION & AUTHORIZATION ===\n";

$requireCount = preg_match_all(
    '/require_login\(\)|require_role\(|require_verified_wholesaler\(\)|require_verified_retailer\(\)/',
    $src
);
sec_check("Authentication/role guards called at least 27 times", $requireCount >= 27,
    "found: $requireCount calls");

$oaCount = preg_match_all('/order_access\(/', $src);
sec_check("order_access() used for ownership checks", $oaCount >= 2, "found: $oaCount");

$caseBlocks = preg_split("/(?=\bcase\s+'[a-z-]+')/", $src);
$unprotected = 0;
for ($i = 1; $i < count($caseBlocks); $i++) {
    $block = $caseBlocks[$i];
    $hasDataAccess = preg_match('/db\(\)->prepare|db\(\)->query/', $block);
    $hasRoleCheck  = preg_match('/require_role\(|require_login\(|require_verified_wholesaler\(\)|require_verified_retailer\(\)/', $block);
    $isPublicRoute = preg_match("/case '(home|about|contact|login|register|wholesaler-register|catalogue|product|logout|paystack-callback|guest-checkout|guest-order|guest-convert)'/", $block);
    $isWebhook = str_contains($block, "case 'paystack-webhook':")
        && str_contains($block, 'PaystackService::verifyWebhookSignature($payload, $signature)');
    if ($hasDataAccess && !$hasRoleCheck && !$isPublicRoute && !$isWebhook) {
        $firstLine = explode("\n", trim($block))[0];
        echo "    Unprotected: $firstLine\n";
        $unprotected++;
    }
}
sec_check("Data-access routes require role or token authorization unless intentionally public", $unprotected === 0,
    $unprotected > 0 ? "$unprotected unprotected route(s)" : '');

sec_check(
    "Catalogue and product detail use shared public visibility rules",
    substr_count($src, 'public_product_scope($location)') >= 2
        && str_contains($src, "w.status='verified'")
        && !str_contains($src, 'z.active=1')
);
sec_check(
    "Add-to-cart locks the retailer, cart item and product before validating stock",
    str_contains($src, "SELECT id FROM fp_users WHERE id=? AND role='shop' AND status='verified' FOR UPDATE")
        && str_contains($src, 'SELECT id, quantity FROM fp_cart_items WHERE cart_id=? AND product_id=? FOR UPDATE')
        && str_contains($src, 'SELECT p.id,p.wholesaler_id,p.min_order_qty,p.stock_qty,p.name,p.active,')
        && str_contains($src, 'WHERE p.id=? FOR UPDATE')
        && str_contains($src, 'Minimum order quantity for ')
        && str_contains($src, 'are currently in stock.')
        && !str_contains($src, 'SET ci.quantity = LEAST(p.stock_qty, GREATEST(p.min_order_qty, ?))')
);
sec_check(
    "Cart, cart mutations, checkout, and reorder require verified retailer accounts",
    substr_count($src, '$u = require_verified_retailer();') >= 5
);
sec_check(
    "Checkout rechecks retailer status and location under the database row lock",
    str_contains($src, 'SELECT role, status, state, town, area FROM fp_users WHERE id=? FOR UPDATE')
        && str_contains($src, "|| \$lockedShop['status'] !== 'verified'")
        && str_contains($src, "\$u['state'] = (string)\$lockedShop['state'];")
);
sec_check(
    "Checkout rereads the cart with database locks inside the order transaction",
    str_contains($src, 'SELECT ci.quantity, p.*, w.business_name')
        && str_contains($src, 'JOIN fp_products p ON p.id=ci.product_id')
        && str_contains($src, 'WHERE c.shop_id=? FOR UPDATE')
        && str_contains($src, "throw new RuntimeException('Your cart is empty.');")
);
sec_check(
    "Rider access is retired while legacy rider data remains dormant",
    !is_file(dirname(__DIR__) . '/app/Services/RiderService.php')
        && !is_file(dirname(__DIR__) . '/app/Services/RiderSetupService.php')
        && !is_file(dirname(__DIR__) . '/app/Services/DeliveryProofService.php')
        && !preg_match("/case '(?:riders|deliveries|rider-setup|rider-availability|rider-heartbeat|delivery-proof|admin-riders|admin-rider|admin-deliveries|zones)':/", $src)
        && !str_contains($src, 'OrderService::assignRider(')
        && !str_contains($src, 'rider_service()->')
        && !str_contains($src, 'delivery_proof_service()->')
        && !str_contains($appJs, 'data-rider-heartbeat')
        && str_contains($boot, "!in_array(\$fresh['role'], ['shop', 'wholesaler', 'admin'], true)")
        && str_contains($accountService, "!in_array(\$user['role'], ['shop', 'wholesaler', 'admin'], true)")
        && str_contains($schema, 'CREATE TABLE `fp_rider_presence`')
        && str_contains($schema, 'CREATE TABLE `fp_delivery_assignments`')
);
sec_check(
    "Product stock edits reject stale forms without treating unchanged saves as stale",
    str_contains($src, 'name="stock_qty_before"')
        && str_contains($src, "\$stockBefore = \$_POST['stock_qty_before'] ?? null;")
        && str_contains($src, "if ((int)\$old['stock_qty'] !== (int)\$stockBefore)")
        && str_contains($src, 'WHERE id=? AND wholesaler_id=? AND stock_qty=?')
        && !str_contains($src, 'if ($update->rowCount() !== 1)')
        && str_contains($src, 'Stock changed while you were editing. Reload the page before saving.')
);
sec_check(
    "Wholesaler order filters show only the supported order workflow",
    preg_match(
        '~case \'manage-orders\':.*?\$validStatuses = \[(.*?)\];~s',
        $src,
        $statusFilterMatch
    ) === 1
        && $statusFilterMatch[1] === "
                'pending_payment', 'placed', 'confirmed', 'processing',
                'ready_for_fulfilment', 'completed', 'issue_reported', 'cancelled',
            "
        && str_contains($src, "'ready_for_fulfilment' => 'Ready for Fulfilment'")
        && str_contains($src, "'issue_reported' => 'Issue Reported'")
);
sec_check(
    "Wholesaler order search is scoped, parameterized and preserves active filters",
    str_contains($src, "case 'manage-orders':")
        && str_contains($src, "o.order_number LIKE ? OR s.name LIKE ? OR s.business_name LIKE ? OR o.guest_name LIKE ?")
        && str_contains($src, "mb_substr(trim(\$_GET['q']), 0, 120, 'UTF-8')")
        && str_contains($src, "\$filterQuery['q'] = \$search")
        && str_contains($src, 'id="order-search"')
);
sec_check(
    "Wholesalers can confirm placed orders while payment validation remains mandatory",
    str_contains($src, "'placed' => ['confirmed', 'cancelled']")
        && str_contains($service, "'placed' => ['confirmed', 'cancelled']")
        && str_contains($service, "A verified payment is required before this order can progress.")
);
sec_check(
    "Order details show Paystack references and fulfilment context",
    str_contains($src, 'Paystack reference:')
        && str_contains($src, 'Provider status:')
        && str_contains($src, 'Fulfilment status:')
        && str_contains($src, 'Retailer receipt confirmed:')
        && str_contains($src, 'Retailer receipt confirmation:')
);
sec_check(
    "Catalogue cards label brands and wholesalers separately",
    str_contains($src, 'class="product-meta product-brand"')
        && str_contains($src, 'class="product-meta product-supplier"')
        && str_contains($src, '<span class="product-meta-label">Brand</span>')
        && str_contains($src, '<span class="product-meta-label">Sold by</span>')
        && str_contains($styles, '.product-grid { align-items: stretch; grid-auto-rows: 1fr; }')
        && str_contains($styles, '-webkit-line-clamp: 2;')
);

echo "\n=== STOREFRONT & PRODUCT VISIBILITY ===\n";
sec_check(
    "Public navigation links to catalogue, information pages and account actions",
    str_contains($src, 'href="?r=catalogue"')
        && str_contains($src, 'href="?r=catalogue#catalogue-categories"')
        && str_contains($src, 'href="?r=about"')
        && str_contains($src, 'href="?r=contact"')
        && str_contains($src, '>Register as a retailer</a>')
        && str_contains($src, 'href="?r=wholesaler-register"')
);
sec_check(
    "Retailer registration uses canonical Ghana phones and preserves pending email accounts",
    ($registerStart = strpos($src, "case 'register':")) !== false
        && ($registerEnd = strpos($src, "case 'wholesaler-register':", $registerStart)) !== false
        && ($registerRoute = substr($src, $registerStart, $registerEnd - $registerStart)) !== ''
        && str_contains($registerRoute, 'PhoneNumber::normalizeGhana(')
        && str_contains($registerRoute, 'PhoneNumber::isValidGhana($phone)')
        && str_contains($registerRoute, "VALUES('shop',?,?,?,?,?,?,?,?,?,?,?,'pending')")
        && str_contains($registerRoute, 'password_hash($password, PASSWORD_DEFAULT)')
        && str_contains($registerRoute, '$password !== $passwordConfirm')
        && !str_contains($registerRoute, '+211')
        && !str_contains($registerRoute, 'normalize_phone(')
);
sec_check(
    "Retailer registration renders the approved sectioned white form and Ghana placeholder",
    isset($registerRoute)
        && substr_count($registerRoute, 'class="registration-section"') === 4
        && str_contains($registerRoute, 'class="registration-section-heading"')
        && str_contains($registerRoute, 'placeholder="+233XXXXXXXXX"')
        && str_contains($registerRoute, '>Phone number <span class="registration-required"')
        && str_contains($registerRoute, '>Email address <span class="registration-required"')
        && !str_contains($registerRoute, '(contact only)')
        && !str_contains($registerRoute, '(used to sign in)')
        && str_contains($registerRoute, 'placeholder="Enter state"')
        && str_contains($registerRoute, 'placeholder="Enter town"')
        && str_contains($registerRoute, 'placeholder="Enter area"')
        && str_contains($registerRoute, 'placeholder="Enter a nearby landmark"')
        && str_contains($registerRoute, '<option value="Retail shop">Retail shop</option>')
        && str_contains($registerRoute, '<option value="Kiosk">Kiosk</option>')
        && str_contains($registerRoute, '<option value="Restaurant">Restaurant</option>')
        && str_contains($registerRoute, '<option value="Small hotel">Small hotel</option>')
        && str_contains($registerRoute, 'data-password-toggle="password"')
        && str_contains($registerRoute, 'data-password-toggle="password_confirm"')
        && str_contains($registerRoute, 'class="btn registration-submit w-100"')
        && str_contains($registerRoute, 'href="?r=login">Sign in</a>')
        && !str_contains($registerRoute, 'auth-brand-row')
);

$wholesalerStart = strpos($src, "case 'wholesaler-register':");
$wholesalerEnd = strpos($src, "case 'login':", $wholesalerStart);
$wholesalerRoute = $wholesalerStart !== false && $wholesalerEnd !== false
    ? substr($src, $wholesalerStart, $wholesalerEnd - $wholesalerStart)
    : '';
sec_check(
    "Wholesaler applications use Ghana phones, required consent, optional documents and pending email accounts",
    $wholesalerRoute !== ''
        && str_contains($wholesalerRoute, 'PhoneNumber::normalizeGhana(')
        && str_contains($wholesalerRoute, 'PhoneNumber::isValidGhana($phone)')
        && str_contains($wholesalerRoute, "\$_POST['consent'] ?? ''")
        && str_contains($wholesalerRoute, '$verificationFile = $_FILES[\'verification_document\'] ?? null;')
        && str_contains($wholesalerRoute, 'store_verification_document($verificationFile)')
        && !str_contains($wholesalerRoute, 'A valid verification document is required')
        && str_contains($src, 'function store_verification_document(?array $file): string')
        && str_contains($src, 'if ($uploadError === UPLOAD_ERR_NO_FILE)')
        && str_contains($wholesalerRoute, "VALUES('wholesaler',?,?,?,?,?,?,?,?,?,?,?,'pending')")
        && str_contains($wholesalerRoute, 'password_hash($password, PASSWORD_DEFAULT)')
        && str_contains($wholesalerRoute, 'PasswordPolicy::problem($password)')
        && str_contains($wholesalerRoute, 'hash_equals($expectedToken, $applicationToken)')
        && str_contains($wholesalerRoute, 'unset($_SESSION[\'wholesaler_application_token\'])')
        && !str_contains($wholesalerRoute, '+211')
        && !str_contains($wholesalerRoute, 'normalize_phone(')
        && !str_contains($wholesalerRoute, 'commission_rate')
);
sec_check(
    "Wholesaler application renders five approved sections with editable locations and no applicant commission",
    $wholesalerRoute !== ''
        && substr_count($wholesalerRoute, 'class="registration-section"') === 5
        && str_contains($wholesalerRoute, 'wholesaler-application-card')
        && str_contains($wholesalerRoute, 'placeholder="+233XXXXXXXXX"')
        && str_contains($wholesalerRoute, 'placeholder="Enter your full name"')
        && str_contains($wholesalerRoute, 'placeholder="Enter your email address"')
        && str_contains($wholesalerRoute, 'placeholder="Enter your business name"')
        && str_contains($wholesalerRoute, 'placeholder="Enter state"')
        && str_contains($wholesalerRoute, 'placeholder="Enter town"')
        && str_contains($wholesalerRoute, 'placeholder="Enter area"')
        && str_contains($wholesalerRoute, 'placeholder="Enter nearby landmark"')
        && substr_count($wholesalerRoute, 'type="text" name="state"') === 1
        && substr_count($wholesalerRoute, 'type="text" name="town"') === 1
        && substr_count($wholesalerRoute, 'type="text" name="area"') === 1
        && !str_contains($wholesalerRoute, '<select')
        && !str_contains($wholesalerRoute, 'Proposed commission')
        && !str_contains($wholesalerRoute, '(contact only)')
        && !str_contains($wholesalerRoute, '(used to sign in)')
);
$securitySectionPos = strpos($wholesalerRoute, 'id="wholesaler-account-security"');
$documentSectionPos = strpos($wholesalerRoute, 'id="wholesaler-verification-document"');
$consentPos = strpos($wholesalerRoute, 'class="wholesaler-consent"');
$submitPos = strpos($wholesalerRoute, 'wholesaler-submit w-100');
sec_check(
    "Wholesaler optional document upload and required consent controls are accessible and ordered",
    $wholesalerRoute !== ''
        && str_contains($wholesalerRoute, 'name="verification_document" accept="image/jpeg,image/png,image/webp,application/pdf" aria-describedby=')
        && !str_contains($wholesalerRoute, 'name="verification_document" accept="image/jpeg,image/png,image/webp,application/pdf" required')
        && str_contains($wholesalerRoute, 'Verification Documents (Optional)')
        && str_contains($wholesalerRoute, 'Verification document (optional)')
        && str_contains($wholesalerRoute, 'data-document-upload>')
        && str_contains($wholesalerRoute, 'Choose a file to upload')
        && str_contains($wholesalerRoute, 'or drag and drop your document here')
        && str_contains($wholesalerRoute, 'Business licence, national ID or other supporting document &mdash; JPEG, JPG, PNG, WebP or PDF, max 5 MB per document.')
        && $securitySectionPos !== false && $documentSectionPos !== false
        && $consentPos !== false && $submitPos !== false
        && $securitySectionPos < $documentSectionPos && $documentSectionPos < $consentPos && $consentPos < $submitPos
        && str_contains($wholesalerRoute, 'name="consent" value="1" required')
        && str_contains($wholesalerRoute, 'By applying, you agree to DUKIVARA storing your business information and sharing relevant contact details for order fulfilment.')
        && str_contains($wholesalerRoute, 'data-password-toggle="password"')
        && str_contains($wholesalerRoute, 'data-pending="Submitting application..."')
        && str_contains($wholesalerRoute, '<span data-submit-label>Submit application</span>')
        && str_contains($wholesalerRoute, 'href="?r=login">Sign in</a>')
);
sec_check(
    "Wholesaler upload UI validates type and size and supports selection, replacement and drag-and-drop",
    str_contains($appJs, "const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];")
        && str_contains($appJs, 'const maxFileSize = 5 * 1024 * 1024;')
        && str_contains($appJs, 'Unsupported file type. Choose a JPEG, PNG, WebP or PDF document.')
        && str_contains($appJs, 'File is too large. Choose a document up to 5 MB.')
        && str_contains($appJs, 'title.textContent = file.name;')
        && str_contains($appJs, 'Selected · Choose another file to replace')
        && str_contains($appJs, "label.addEventListener('drop'")
        && str_contains($appJs, 'input.files = transfer.files;')
        && str_contains($appJs, "form.dataset.submitting === 'true'")
        && str_contains($appJs, 'data-submit-label')
);
$wholesalerStyleStart = strpos($styles, 'WHOLESALER APPLICATION');
$wholesalerStyleEnd = $wholesalerStyleStart !== false ? strpos($styles, "\n/*", $wholesalerStyleStart) : false;
$wholesalerStyles = $wholesalerStyleStart !== false
    ? substr($styles, $wholesalerStyleStart, $wholesalerStyleEnd !== false ? $wholesalerStyleEnd - $wholesalerStyleStart : null)
    : '';
sec_check(
    "Wholesaler application styling reuses brand tokens and stacks fields on mobile",
    $wholesalerStyles !== ''
        && str_contains($wholesalerStyles, '.wholesaler-application-page .document-upload-label')
        && str_contains($wholesalerStyles, 'background: var(--green-lt)')
        && str_contains($wholesalerStyles, 'border-color: var(--green)')
        && str_contains($wholesalerStyles, '@media (max-width: 760px)')
        && str_contains($wholesalerStyles, '@media (max-width: 480px)')
        && !preg_match('/#[0-9a-f]{3,8}\b/i', $wholesalerStyles)
);
$loginStart = strpos($src, "case 'login':");
$loginEnd = strpos($src, "case 'verify-contact':", $loginStart);
$loginRoute = $loginStart !== false && $loginEnd !== false
    ? substr($src, $loginStart, $loginEnd - $loginStart)
    : '';
sec_check(
    "Sign-in preserves email authentication, rate limiting, sessions and role-aware redirects",
    $loginRoute !== ''
        && str_contains($loginRoute, 'account_service()->authenticate($email, $pass)')
        && str_contains($loginRoute, "tooMany('login', \$email, \$ip, 10, 15)")
        && str_contains($loginRoute, 'session_regenerate_id(true)')
        && str_contains($loginRoute, "\$_SESSION['post_login_redirect']")
        && str_contains($loginRoute, "flash('Invalid credentials or account unavailable.', 'error')")
        && !str_contains($loginRoute, 'normalize_phone(')
);
sec_check(
    "Sign-in renders the approved branded card, icon fields and separated account links",
    $loginRoute !== ''
        && str_contains($src, "\$bodyClass = 'signin-page';")
        && str_contains($loginRoute, 'class="auth-wrap signin-wrap"')
        && str_contains($loginRoute, 'class="card signin-card"')
        && str_contains($loginRoute, 'src="assets/dukivara-logo.png" alt="DUKIVARA"')
        && str_contains($loginRoute, '<h1 id="signin-heading">Welcome back</h1>')
        && str_contains($loginRoute, 'placeholder="Enter your email address"')
        && str_contains($loginRoute, 'placeholder="Enter your password"')
        && str_contains($loginRoute, "registration_icon('email')")
        && str_contains($loginRoute, "registration_icon('lock')")
        && str_contains($loginRoute, 'data-password-toggle-icon')
        && str_contains($loginRoute, 'data-pending="Signing in..."')
        && str_contains($loginRoute, '<span data-submit-label>Sign in</span>')
        && str_contains($loginRoute, '<p class="text-muted">No account? <a href="?r=register">Register your shop</a></p>')
        && str_contains($loginRoute, '<p class="text-muted">Want to sell on DUKIVARA? <a href="?r=wholesaler-register">Apply as wholesaler</a></p>')
        && !str_contains($loginRoute, 'forgot-password')
        && !str_contains($loginRoute, 'Forgot your password?')
        && !str_contains($loginRoute, '&middot;')
);
$signinStyleStart = strpos($styles, 'SIGN-IN');
$signinStyleEnd = $signinStyleStart !== false ? strpos($styles, "\n/*", $signinStyleStart) : false;
$signinStyles = $signinStyleStart !== false
    ? substr($styles, $signinStyleStart, $signinStyleEnd !== false ? $signinStyleEnd - $signinStyleStart : null)
    : '';
sec_check(
    "Sign-in styling reuses brand tokens and keeps accessible responsive controls",
    $signinStyles !== ''
        && str_contains($signinStyles, '.signin-page .signin-card')
        && str_contains($signinStyles, 'background: var(--green)')
        && str_contains($signinStyles, 'color: var(--muted)')
        && str_contains($signinStyles, '.password-toggle--icon[aria-pressed=true]')
        && str_contains($signinStyles, '@media (max-width: 600px)')
        && str_contains($signinStyles, '@media (max-width: 400px)')
        && !preg_match('/#[0-9a-f]{3,8}\b/i', $signinStyles)
        && str_contains($appJs, "button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');")
);
sec_check(
    "Registration layouts stay compact and sign-in remains one shared route",
    str_contains($signinStyles, 'max-width: 460px;')
        && str_contains($signinStyles, 'width: 72px;')
        && str_contains($signinStyles, 'min-height: 54px;')
        && str_contains($signinStyles, 'min-height: 56px;')
        && str_contains($styles, 'max-width: 816px; min-height: 0; margin: 0 auto;')
        && str_contains($styles, 'max-width: 768px; margin: 0 auto; padding: 16px 24px 14px;')
        && str_contains($styles, '.registration-page .registration-grid--personal { grid-template-columns: repeat(2,minmax(0,1fr)); }')
        && str_contains($styles, '.registration-page .registration-grid--security { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 8px; }')
        && str_contains($styles, 'min-height: 38px; min-width: 0; padding: 7px 10px 7px 34px;')
        && str_contains($styles, '.wholesaler-application-page .pub-wrap .registration-wrap { max-width: 816px; }')
        && str_contains($styles, '.wholesaler-application-page .registration-wrap .registration-card { max-width: 768px; }')
        && str_contains($styles, 'display: grid; min-height: 96px; margin: 0; padding: 12px; justify-items: center; align-content: center;')
        && str_contains($styles, '.wholesaler-application-columns {')
        && substr_count($src, "case 'login':") === 1
);
sec_check(
    "Public contact form uses CSRF, honeypot, rate limiting, validation and prepared inserts",
    str_contains($src, 'class="contact-form">' . chr(39) . ' . csrf_field()')
        && str_contains($src, 'name="website"')
        && str_contains($src, "\$_POST['website']")
        && str_contains($src, "\$_SESSION['contact_last_submitted']")
        && str_contains($src, 'FILTER_VALIDATE_EMAIL')
        && str_contains($src, "\$limiter->tooMany('contact_enquiry', strtolower(\$email), \$ip, 3, 15)")
        && str_contains($src, "\$limiter->record('contact_enquiry', strtolower(\$email), \$ip, null, 'submitted')")
        && str_contains($src, 'INSERT INTO fp_contact_enquiries(name,email,phone,subject,message) VALUES(?,?,?,?,?)')
);
sec_check(
    "Contact enquiry management is administrator-only and audited",
    str_contains($src, "case 'admin-enquiries':")
        && str_contains($src, "\$u = require_role(['admin']);")
        && str_contains($src, "['pending', 'resolved', 'closed']")
        && str_contains($src, 'UPDATE fp_contact_enquiries SET status=? WHERE id=?')
        && str_contains($src, "audit('contact_enquiry_status_updated'")
);
sec_check(
    "Notification deletion is limited to the signed-in owner's records",
    str_contains($src, "case 'notifications':")
        && str_contains($src, "DELETE FROM fp_notifications WHERE id=? AND user_id=?")
        && str_contains($src, "DELETE FROM fp_notifications WHERE user_id=?")
        && str_contains($src, 'value="delete_one"')
        && str_contains($src, 'value="delete_all"')
);
sec_check(
    "Every active-role profile is self-editable while fixed commission is not user-controlled",
    str_contains($src, "case 'profile':")
        && str_contains($src, "\$u = require_role(['shop', 'wholesaler', 'admin']);")
        && !str_contains($src, 'ManagementService::updateRider(')
        && str_contains($src, 'account_service()->updateAdminProfile(')
        && str_contains($src, 'UPDATE fp_users SET business_name=?,business_type=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?,phone_verified_at=NULL,session_version=session_version+1')
        && str_contains($src, 'UPDATE fp_users SET name=?,business_name=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?,phone_verified_at=NULL,session_version=session_version+1')
        && !str_contains($src, 'name="commission_rate"')
        && !str_contains($src, 'max(0, min(50, (float)$rawCommission))')
);
sec_check(
    "Retailer contact phone is editable and validated for owner and administrator",
    str_contains($src, 'business_name=?,business_type=?,state=?,town=?,area=?,landmark=?,phone=?,phone_e164=?')
        && str_contains($src, 'Contact phone<input type="tel" name="phone"')
        && str_contains($src, 'ManagementService::updateUserProfile(')
        && str_contains($src, 'PhoneNumber::normalizeRetailer(')
        && str_contains($managementService, 'PhoneNumber::normalizeRetailer(')
        && str_contains($managementService, 'assertPhoneAvailable($db, $phone, $userId);')
);
sec_check(
    "Platform settings validate contact details, fixed commission and secret Paystack keys",
    str_contains($src, 'Enter the WhatsApp number using digits and an optional leading +.')
        && str_contains($src, "'contact_email' => 'email'")
        && str_contains($src, "'contact_phone', 'contact_whatsapp' => 'tel'")
        && str_contains($src, '$settingInput = static function (string $key): string {')
        && substr_count($src, '$val = $settingInput($key);') === 2
        && str_contains($src, 'PaystackService::configurationStatus()')
        && str_contains($src, 'Keys are managed in environment configuration and are never displayed here.')
        && !str_contains($src, 'default_commission_rate')
        && !str_contains($src, 'function mobile_money_number(')
        && !str_contains($src, 'mobile_money_number')
);
sec_check(
    "Public contact details use saved settings and hide empty fields",
    str_contains($src, "trim(setting('contact_email'))")
        && str_contains($src, "trim(setting('contact_phone'))")
        && str_contains($src, "trim(setting('contact_address'))")
        && str_contains($src, "if (\$value === '') {\n                    continue;\n                }")
        && !str_contains($src, 'Not configured. An administrator can add this in Site Settings.')
);
sec_check(
    "Order and account history are retained while products and accounts can be deactivated",
    !preg_match('/DELETE FROM\s+(fp_users|fp_products|fp_orders|fp_order_items|fp_credit_ledger|fp_payment_submissions)\b/i', $src)
        && str_contains($src, 'price=?,min_order_qty=?,stock_qty=?,active=?')
        && str_contains($managementService, 'UPDATE fp_categories SET name=?,active=? WHERE id=?')
        && !str_contains($managementService, 'UPDATE fp_delivery_zones')
        && str_contains($src, "SELECT role,status FROM fp_users WHERE id=? AND role IN ('shop','wholesaler')")
        && str_contains($src, 'UPDATE fp_users SET status=?,session_version=session_version+1')
        && !str_contains($src, 'rider_service()->setStatus(')
        && !str_contains($managementService, 'RiderService::assertNoActiveAssignment($db, $riderId);')
        && str_contains($src, "UPDATE fp_users SET session_version=session_version+(status<>?),status=? WHERE id=? AND role='wholesaler'")
        && str_contains($src, "ManagementService::updateUserProfile(db(), \$targetId, \$_POST, (int)\$u['id'])")
        && !str_contains($src, 'DELETE FROM fp_users')
        && !str_contains($src, 'DELETE FROM fp_products')
        && !str_contains($src, 'DELETE FROM fp_orders')
);
sec_check(
    "Homepage keeps catalogue discovery and verified-supplier product showcases",
    ($homeStart = strpos($src, "case 'home':")) !== false
        && ($homeEnd = strpos($src, "case 'register':", $homeStart)) !== false
        && ($homeRoute = substr($src, $homeStart, $homeEnd - $homeStart)) !== ''
        && str_contains($homeRoute, 'href="?r=catalogue"')
        && str_contains($homeRoute, 'Shop wholesale, all in one place')
        && str_contains($homeRoute, 'Popular products')
        && str_contains($homeRoute, 'Recently listed')
        && str_contains($homeRoute, 'Approved wholesalers')
        && str_contains($homeRoute, '$popularStmt')
        && str_contains($homeRoute, '$recentStmt')
        && str_contains($homeRoute, '$supplierStmt')
);
sec_check(
    "Catalogue exposes combined category, brand and deterministic sorting controls",
    ($catalogueStart = strpos($src, "case 'catalogue':")) !== false
        && ($catalogueEnd = strpos($src, "case 'product':", $catalogueStart)) !== false
        && ($catalogueRoute = substr($src, $catalogueStart, $catalogueEnd - $catalogueStart)) !== ''
        && str_contains($catalogueRoute, 'AND p.category_id=?')
        && str_contains($catalogueRoute, 'AND p.brand=?')
        && str_contains($catalogueRoute, "'name_desc'")
        && str_contains($catalogueRoute, "'price_asc'")
        && str_contains($catalogueRoute, "'price_desc'")
        && str_contains($catalogueRoute, "'newest'")
        && !str_contains($catalogueRoute, "'popular'")
        && !str_contains($catalogueRoute, 'type="search"')
        && !str_contains($catalogueRoute, 'name="state"')
        && !str_contains($catalogueRoute, 'name="town"')
        && !str_contains($catalogueRoute, 'name="area"')
        && str_contains($catalogueRoute, 'name="q"')
        && str_contains($catalogueRoute, '>Apply</button>')
        && str_contains($catalogueRoute, 'ORDER BY $orderBy LIMIT $perPage OFFSET $offset')
        && str_contains($catalogueRoute, "'name_desc'  => 'p.name DESC, p.id DESC'")
        && str_contains($catalogueRoute, "'price_asc'  => 'p.price ASC, p.id ASC'")
        && str_contains($catalogueRoute, "default      => 'p.name ASC, p.id ASC'")
);
sec_check(
    "Catalogue search normalizes keywords, preserves context and card carts submit MOQ",
    str_contains($src, 'function catalogue_search_terms(')
    && str_contains($src, "ESCAPE '!'")
    && str_contains($src, 'function catalogue_context_params(')
    && str_contains($src, 'function catalogue_url_params(')
    && str_contains($src, '>Clear filters</a>')
    && str_contains($src, 'name="qty" value="')
    && str_contains($src, 'Choose a valid cart item to remove.')
);
sec_check(
    "Public header keeps compact search, proportional logo and accessible Sign in action",
    ($headerStart = strpos($src, 'if ($isPublic) {')) !== false
        && ($headerEnd = strpos($src, 'class="pub-wrap"', $headerStart)) !== false
        && ($publicHeader = substr($src, $headerStart, $headerEnd - $headerStart)) !== ''
        && str_contains($src, 'function catalogue_search_form(')
        && substr_count($publicHeader, 'catalogue_search_form()') === 1
        && substr_count($publicHeader, 'class="pub-signin"') >= 1
        && str_contains($publicHeader, 'src="assets/dukivara-logo.png" alt="DUKIVARA"')
        && str_contains($publicHeader, 'class="pub-signin-icon"')
        && str_contains($publicHeader, 'aria-hidden="true" focusable="false"')
        && substr_count($publicHeader, '>Sign in</a>') === 1
        && str_contains($styles, '.pub-header .pub-search {')
        && str_contains($styles, 'flex: 0 1 58%; width: 58%; margin-inline: auto;')
        && str_contains($styles, 'align-self: center;')
        && str_contains($styles, '.pub-brand .site-logo { width: auto; height: 100%; max-width: 100%; max-height: 100%; }')
        && str_contains($styles, '.pub-brand { width: 120px; height: 54px; }')
);
sec_check(
    "Public wholesaler actions use navigation-consistent hover colors and transitions",
    str_contains($src, '<a class="btn small" href="?r=wholesaler-register">Apply as wholesaler</a>')
        && (bool)preg_match('/\.pub-nav a\.btn\s*\{[^}]*background:\s*var\(--green\);[^}]*color:\s*var\(--white\);[^}]*transition:[^;]*box-shadow/s', $styles)
        && (bool)preg_match('/\.pub-nav a\.btn:hover\s*\{[^}]*background:\s*var\(--green-lt\);[^}]*color:\s*var\(--green\);[^}]*box-shadow:/s', $styles)
        && str_contains($styles, '.pub-nav .btn:not(.secondary):hover { color: var(--green); }')
        && (bool)preg_match('/\.lp-signup-btn\s*\{[^}]*transition:[^;]*background[^;]*color/s', $styles)
        && (bool)preg_match('/\.lp-signup-btn-green:hover\s*\{[^}]*background:\s*var\(--green-lt\);[^}]*color:\s*var\(--green\);/s', $styles)
        && str_contains($styles, '.btn:hover { background: var(--green-dk); text-decoration: none; color: #fff; box-shadow: 0 4px 12px rgba(8,75,50,.18); }')
);
sec_check(
    "Public footer keeps three columns and an unframed transparent logo",
    ($footerStart = strpos($src, '<footer class="pub-footer">')) !== false
        && ($footerEnd = strpos($src, '</footer>', $footerStart)) !== false
        && ($publicFooter = substr($src, $footerStart, $footerEnd - $footerStart)) !== ''
        && substr_count($publicFooter, '<h4>') === 2
        && str_contains($publicFooter, 'class="pub-footer-logo"')
        && str_contains($publicFooter, 'src="assets/dukivara-logo-footer.png" alt="DUKIVARA"')
        && is_file(dirname(__DIR__) . '/public/assets/dukivara-logo-footer.png')
        && str_contains($styles, 'grid-template-columns: minmax(0,2fr) minmax(0,1fr) minmax(0,1fr);')
        && str_contains($styles, '.pub-footer-logo .site-logo { width: 158px; height: auto; max-height: 100px; object-fit: contain; }')
        && (bool)preg_match('/\.pub-footer-logo\s*\{[^}]*background:\s*transparent;[^}]*\}/s', $styles)
);
sec_check(
    "Public product details explain external collection and transport",
    str_contains($src, 'Collection and transport')
        && str_contains($src, 'product-delivery')
        && str_contains($src, 'DUKIVARA does not schedule delivery or charge delivery fees.')
        && !str_contains($src, 'Delivery coverage')
);
sec_check(
    "Product images and details are interactive",
    str_contains($src, 'class="product-img product-img-link"')
        && str_contains($src, 'class="btn small secondary">View item</a>')
        && str_contains($src, 'Enlarge image of ')
);
sec_check(
    "Catalogue cards stay compact, uniform and responsive",
    str_contains($styles, '.product-grid { grid-template-columns: repeat(auto-fill, minmax(232px, 1fr)); gap: 20px; margin-top: 26px; }')
        && str_contains($styles, '.product-card {')
        && str_contains($styles, 'grid-template-rows: 172px minmax(0,1fr) auto;')
        && str_contains($styles, 'height: 2.6em; min-height: 2.6em; max-height: 2.6em;')
        && str_contains($styles, 'display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 4px;')
        && str_contains($styles, 'color: var(--green-dk); font-size: 19px; font-weight: 760;')
        && str_contains($styles, '.product-card-supplement {')
        && str_contains($styles, 'display: flex; align-items: center; flex-wrap: wrap;')
        && str_contains($src, 'class="product-price-value"')
        && str_contains($src, 'class="product-card-supplement"')
        && str_contains($styles, '.product-description {')
        && str_contains($styles, 'display: -webkit-box; overflow: hidden;')
        && str_contains($styles, '.product-footer {')
        && str_contains($styles, 'grid-template-columns: repeat(2, minmax(0, 1fr));')
        && str_contains($styles, 'min-height: 56px;')
);
sec_check(
    "Management mutations validate, scope ownership and audit within transactions",
    str_contains($managementService, 'createCategory')
        && str_contains($managementService, 'updateCategory')
        && str_contains($managementService, 'updateUserProfile')
        && !str_contains($managementService, 'createDeliveryZone')
        && !str_contains($managementService, 'updateDeliveryZone')
        && !str_contains($managementService, 'updateRider')
        && !str_contains($managementService, 'setRiderStatus')
        && !str_contains($managementService, 'assertZoneUnique')
        && str_contains($managementService, 'self::transaction')
        && str_contains($managementService, 'self::audit')
);
sec_check(
    "Historical business records are archived rather than hard-deleted",
    str_contains($src, "'price=?,min_order_qty=?,stock_qty=?,active=?'")
        && str_contains($managementService, 'UPDATE fp_categories SET name=?,active=? WHERE id=?')
        && !str_contains($managementService, 'UPDATE fp_delivery_zones')
        && !preg_match('/DELETE\s+FROM\s+(?:fp_users|fp_products|fp_orders|fp_categories|fp_delivery_zones|fp_payment_submissions)/i', $src)
);
sec_check(
    "Category status and order transitions reject malformed or unauthorized values",
    str_contains($src, "if (!is_string(\$activeRaw) || !in_array(\$activeRaw, ['0', '1'], true))")
        && str_contains($src, "case 'manage-orders':")
        && str_contains($src, "case 'categories':")
        && str_contains($src, 'OrderService::transition($oid, $u, $newStatus);')
        && str_contains($src, 'function order_next_statuses(')
        && str_contains($service, 'private static function authorizeTransition(')
);
sec_check(
    "Public supplier identity and products are restricted to verified wholesalers",
    substr_count($src, "w.role='wholesaler' AND w.status='verified'") >= 5
        && str_contains($src, 'Supplier: <strong>')
        && !str_contains($src, "z.active=1 AND w.role='wholesaler' AND w.status='verified'")
        && str_contains($src, 'public_product_scope($location)')
);
$checkoutStart = strpos($src, "case 'checkout':");
$checkoutEnd = strpos($src, "case 'guest-checkout':");
$checkoutSource = $checkoutStart !== false && $checkoutEnd !== false && $checkoutEnd > $checkoutStart
    ? substr($src, $checkoutStart, $checkoutEnd - $checkoutStart)
    : '';
sec_check(
    "New checkout and administrator settings are Paystack-only",
    str_contains($checkoutSource, 'name="payment_method" value="paystack"')
        && str_contains($checkoutSource, 'Continue to Paystack')
        && !str_contains($checkoutSource, '<option value="cash">')
        && !str_contains($checkoutSource, '<option value="mobile_money">')
        && !str_contains($src, 'function mobile_money_number(')
        && !str_contains($src, '<option value="mobile_money">')
        && !str_contains($src, '<option value="cash">')
        && str_contains($src, 'PaystackService::configurationStatus()')
);
sec_check(
    "Checkout validates retailer phone formats and locks the retailer, cart and products",
    str_contains($checkoutSource, 'PhoneNumber::normalizeRetailer($phoneInput)')
        && str_contains($checkoutSource, 'PhoneNumber::isValidRetailer($phoneInput)')
        && str_contains($checkoutSource, 'SELECT role, status, state, town, area FROM fp_users WHERE id=? FOR UPDATE')
        && str_contains($checkoutSource, 'WHERE c.shop_id=? FOR UPDATE')
        && str_contains($checkoutSource, 'WHERE p.id=? FOR UPDATE')
        && str_contains($checkoutSource, 'Stock is deducted when you place the order;')
        && str_contains($checkoutSource, "\$payStatus = 'initializing';")
        && str_contains($checkoutSource, '$deliveryFee = 0.0;')
        && !str_contains($checkoutSource, 'delivery_zones')
        && !str_contains($checkoutSource, 'name="delivery_date"')
        && !str_contains($checkoutSource, 'name="delivery_slot"')
        && !str_contains($checkoutSource, 'name="landmark"')
);
sec_check(
    "Page titles avoid duplicate branding and invoices use readable status labels",
    str_contains($src, "str_contains(\$title, 'DUKIVARA') ? \$title : \$title . ' · DUKIVARA'")
        && str_contains($src, "h(human_status(\$o['payment_method']))")
        && str_contains($src, "h(human_status(\$o['payment_status']))")
);
sec_check(
    "Empty legacy payment reasons render as a real dash rather than escaped markup",
    substr_count($src, "h(\$pm['reason'] ?: '—')") === 1
        && !str_contains($src, "h(\$pm['reason'] ?: '&mdash;')")
);
sec_check(
    "Reports are limited to administrators and verified wholesalers with validated date ranges",
    str_contains($src, 'Only verified wholesalers can access reports.')
        && str_contains($src, 'checkdate(')
        && str_contains($src, 'The report start date must not be after the end date.')
        && str_contains($src, 'DATE(created_at) BETWEEN ? AND ?')
);
sec_check(
    "Report CSV exports escape formula prefixes and stream valid rows",
    str_contains($src, "fputcsv(\$output, ['Product', 'Units Sold', 'Revenue (GHS)'])")
        && str_contains($src, "preg_match('/^[=+@\\-\\t\\r]/', \$name)")
        && str_contains($src, "number_format((float)\$tp['revenue'], 2, '.', '')")
);

sec_check(
    "Platform currency and timezone use shared Ghana configuration",
    str_contains($environmentConfig, "'timezone' => 'Africa/Accra'")
        && str_contains($environmentConfig, "'currency' => 'GHS'")
        && str_contains($environmentConfig, "'currency_label' => 'GHS'")
        && str_contains($boot, "define('APP_TIMEZONE'")
        && str_contains($boot, 'date_default_timezone_set(APP_TIMEZONE)')
        && str_contains($boot, "return CURRENCY_CODE . ' ' . number_format((float) \$amount, 2);")
);
sec_check(
    "MySQL sessions use Ghana local time without changing SQLite test support",
    str_contains($boot, "\$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'")
        && str_contains($boot, "SET time_zone = '+00:00'")
);
sec_check(
    "Active application code contains no Cedis, USD, SSP or South Sudan timezone labels",
    !str_contains($src . $boot . $environmentConfig, 'Cedis')
        && !str_contains($src . $boot . $environmentConfig, 'USD')
        && !str_contains($src . $boot . $environmentConfig, 'SSP')
        && !str_contains($src . $boot . $environmentConfig, 'Africa/Juba')
    && !str_contains($src, 'South Sudan wholesale marketplace')
    && !str_contains($src, 'businesses in South Sudan')
    && !str_contains($src, 'across South Sudan')
    && !str_contains($src, 'valid South Sudan phone')
    && !str_contains($boot, "APP_REGION', 'South Sudan'")
);

echo "\n=== PASSWORD SECURITY ===\n";

$argon = preg_match_all('/PASSWORD_ARGON2ID|PASSWORD_DEFAULT/', $src);
sec_check("password_hash with PASSWORD_DEFAULT/ARGON2ID used", $argon >= 2);

$verify = preg_match_all('/password_verify\(/', $src . $accountService);
sec_check("password_verify() used for login", $verify >= 1);

$noPlain = !preg_match('/md5\s*\(|sha1\s*\(/', $src);
sec_check("No MD5/SHA1 password hashing", $noPlain);

$requirements = 'Use at least 8 characters, including an uppercase letter, lowercase letter, number and a special character';
sec_check("Shared password policy exposes the requested requirements", PasswordPolicy::requirements() === $requirements);
sec_check(
    "Password policy accepts valid passwords at the minimum and maximum length boundaries",
    PasswordPolicy::valid('Aa1!aaaa')
        && PasswordPolicy::valid(str_repeat('Aa1!', 18))
);
$invalidPasswords = [
    'Aa1!aaa',
    'aa1!aaaa',
    'AA1!AAAA',
    'Aa!aaaaa',
    'Aa1aaaaa',
    'Aa1 aaaa',
    str_repeat('Aa1!', 18) . 'A',
];
$acceptedInvalidPasswords = array_filter(
    $invalidPasswords,
    static fn(string $password): bool => PasswordPolicy::valid($password)
);
sec_check(
    "Password policy rejects short, long and incomplete passwords",
    $acceptedInvalidPasswords === []
);
sec_check(
    "All four password-writing flows enforce the shared backend policy",
    substr_count($src, 'PasswordPolicy::problem(') === 3
        && substr_count($accountService, 'PasswordPolicy::problem(') === 1
        && substr_count($contactVerificationService, 'PasswordPolicy::problem(') === 0
);
preg_match_all('/<input\b[^>]*type="password"[^>]*>/i', $src, $passwordInputMatches);
$passwordInputs = $passwordInputMatches[0];
$newPasswordInputs = array_values(array_filter(
    $passwordInputs,
    static fn(string $input): bool => !str_contains($input, 'autocomplete="current-password"')
));
$alignedNewPasswordInputs = array_filter(
    $newPasswordInputs,
    static fn(string $input): bool => str_contains($input, 'minlength="8"')
        && str_contains($input, 'maxlength="72"')
        && str_contains($input, 'autocomplete="new-password"')
);
sec_check(
    "All eight new-password and confirmation fields use the 8 to 72 character limits",
    count($newPasswordInputs) === 8
        && count($alignedNewPasswordInputs) === count($newPasswordInputs)
);
$currentPasswordInputs = array_values(array_filter(
    $passwordInputs,
    static fn(string $input): bool => str_contains($input, 'autocomplete="current-password"')
));
sec_check(
    "Login and current-password fields remain unrestricted for existing credentials",
    count($currentPasswordInputs) === 2
        && count(array_filter(
            $currentPasswordInputs,
            static fn(string $input): bool => !str_contains($input, 'minlength=')
                && !str_contains($input, 'maxlength=')
        )) === count($currentPasswordInputs)
);
sec_check(
    "All four password forms render the shared requirements and strength feedback",
    substr_count($src, 'h(PasswordPolicy::requirements())') === 4
        && substr_count($src, 'data-strength-target=') === 4
        && !preg_match('/Use 8\+|min 10 (?:chars|characters)/i', $src . $appJs)
);
sec_check(
    "Password strength feedback uses the server requirements and all five checks",
    str_contains($appJs, 'value.length >= 8')
        && str_contains($appJs, '/[A-Z]/')
        && str_contains($appJs, '/[a-z]/')
        && str_contains($appJs, '/[0-9]/')
        && str_contains($appJs, '/[^A-Za-z0-9\s]/')
        && str_contains($appJs, 'const labels = [defaultLabel,')
);
$passwordDocs = $readme . $techNotes;
sec_check(
    "Password documentation consistently states the requested policy",
    substr_count(
        $passwordDocs,
        'use at least 8 characters, including an uppercase letter, lowercase letter, number and a special character'
    ) === 2
);

echo "\n=== ACCOUNT AUTHENTICATION & CONTACT VERIFICATION ===\n";

sec_check(
    "Retailer login authenticates with an email address only",
    str_contains($src, 'name="email" maxlength="254" required autofocus autocomplete="username"')
        && str_contains($src, "account_service()->authenticate(")
        && !str_contains($src, 'Phone Number or Email Address')
);
sec_check(
    "Public password-recovery routes, methods and emails are absent",
    !str_contains($src, "case 'forgot-password':")
        && !str_contains($src, "case 'password-reset':")
        && !str_contains($src, 'requestPasswordReset')
        && !str_contains($src, 'resetWithEmailToken')
        && !str_contains(file_get_contents(dirname(__DIR__) . '/app/Services/AuthNotifier.php'), 'sendPasswordResetEmail')
        && !is_file(dirname(__DIR__) . '/app/Services/RecoveryService.php')
);
sec_check(
    "Contact-verification secrets are hashed, expiring and attempt-limited",
    str_contains($contactVerificationService, 'hash_hmac(')
        && str_contains($contactVerificationService, 'secret_hash')
        && str_contains($contactVerificationService, 'expires_at')
        && str_contains($contactVerificationService, 'max_attempts')
        && str_contains($contactVerificationService, 'hash_equals(')
);
sec_check(
    "Rider authentication, sessions and contact verification are rejected",
    str_contains($accountService, "!in_array(\$user['role'], ['shop', 'wholesaler', 'admin'], true)")
        && str_contains($boot, "!in_array(\$fresh['role'], ['shop', 'wholesaler', 'admin'], true)")
        && str_contains($boot, "unset(\$_SESSION['user'], \$_SESSION['auth_version']);")
        && str_contains($contactVerificationService, "role IN ('shop','wholesaler','admin')")
        && str_contains($contactVerificationService, "!in_array(\$user['role'], ['shop', 'wholesaler', 'admin'], true)")
);
sec_check(
    "Retired rider setup, presence, assignment and proof workflows are absent",
    !str_contains($src, "case 'rider-setup':")
        && !str_contains($src, "case 'rider-heartbeat':")
        && !str_contains($src, "case 'delivery-proof':")
        && !str_contains($src, 'rider_setup_service()->')
        && !str_contains($src, 'rider_service()->')
        && !str_contains($src, 'delivery_proof_service()->')
        && !str_contains($appJs, 'sendHeartbeat')
        && !str_contains($appJs, 'data-rider-heartbeat')
        && !preg_match('/geolocation|navigator\.geo|latitude|longitude/i', $src . $appJs)
);
sec_check(
    "Legacy rider tables remain readable storage rather than active features",
    str_contains($schema, 'CREATE TABLE `fp_rider_presence`')
        && str_contains($schema, 'CREATE TABLE `fp_delivery_assignments`')
        && str_contains($schema, '`rider_id` bigint unsigned DEFAULT NULL')
        && !str_contains($src, 'FROM fp_rider_presence')
        && !str_contains($src, 'FROM fp_delivery_assignments')
);
sec_check(
    "Password and contact changes invalidate existing sessions",
    str_contains($accountService, 'session_version=session_version+1')
        && str_contains($contactVerificationService, 'session_version=session_version+1')
        && str_contains($boot, "\$_SESSION['auth_version']")
);
sec_check(
    "Voluntary password change requires the current password",
    str_contains($src, 'name="current_password"')
        && str_contains($src, 'account_service()->changePassword(')
        && str_contains($accountService, 'password_verify(')
);
sec_check(
    "Administrator password recovery and forced resets are absent",
    !str_contains($src, "case 'admin-recovery':")
        && !str_contains($src, 'send_email_reset')
        && !str_contains($src, 'require_reset')
        && !str_contains($src, 'force_password_change')
        && !str_contains($accountService, 'requirePasswordReset')
);
sec_check(
    "Administrator contact verification and session revocation remain available",
    str_contains($src, "case 'admin-contact':")
        && str_contains($src, "require_role(['admin'])")
        && str_contains($src, 'account_service()->revokeSessions($targetId)')
        && str_contains($src, 'account_service()->adminVerifyContact(')
);
sec_check(
    "Email transport fails closed when not configured",
    is_file(dirname(__DIR__) . '/app/Services/Transports/DisabledEmailTransport.php')
        && str_contains($src, 'Email delivery is not configured')
        && !str_contains($src, 'SMS delivery is not configured')
);
$documentStart = strpos($src, "case 'verification-document':");
$documentEnd = $documentStart !== false ? strpos($src, "case 'about':", $documentStart) : false;
$documentRoute = $documentStart !== false && $documentEnd !== false
    ? substr($src, $documentStart, $documentEnd - $documentStart)
    : '';
sec_check(
    "Legacy delivery proof files are preserved without an active upload or access route",
    !is_file(dirname(__DIR__) . '/app/Services/DeliveryProofService.php')
        && !str_contains($src, "case 'delivery-proof':")
        && !str_contains($src, 'delivery_proof_service()->')
        && !str_contains($src, "require_role(['rider', 'admin'])")
        && !preg_match('/href="[^"\']*delivery-proof/i', $src)
);
sec_check(
    "Verification documents use private storage and an audited administrator download controller",
    $documentRoute !== ''
        && str_contains($documentRoute, "require_role(['admin'])")
        && str_contains($documentRoute, "SELECT verification_document FROM fp_users WHERE id=? AND role=\'wholesaler\'")
        && str_contains($src, "~^documents/(?:ws-)?[a-f0-9]{16,32}\\.(?:pdf|jpg|png|webp)$~D")
        && str_contains($documentRoute, "'image/webp' => 'webp'")
        && str_contains($src, 'str_starts_with($documentPath, $documentRoot . DIRECTORY_SEPARATOR)')
        && str_contains($documentRoute, "audit('verification_document_viewed'")
        && str_contains($documentRoute, "Content-Disposition: attachment; filename=\"verification-")
        && substr_count($src, 'href="?r=verification-document&amp;id=') >= 2
        && !preg_match('/href="[^"\']*uploads\/documents\//i', $src)
        && str_contains($src, '$maxBytes = 5 * 1024 * 1024;')
        && str_contains($src, "dirname(__DIR__) . '/storage/documents/'")
        && str_contains($src, "dirname(__DIR__) . '/storage/documents', __DIR__ . '/uploads/documents'")
        && str_contains($src, 'move_uploaded_file(')
        && str_contains($src, 'bin2hex(random_bytes(16))')
        && str_contains($documentAccess, 'Require all denied')
);
sec_check(
    "Administrators approve wholesalers while new accounts use the fixed five percent commission",
    str_contains($src, "case 'admin-wholesalers':")
        && str_contains($src, "require_role(['admin'])")
        && str_contains($src, '<input type="hidden" name="status" value="verified">')
        && str_contains($src, "VALUES('wholesaler',?,?,?,?,?,?,?,?,?,'verified',?)")
        && str_contains($src, 'CommissionService::RATE')
        && str_contains($commissionService, 'public const RATE = 5.00;')
        && !str_contains($src, 'name="commission_rate"')
);

echo "\n=== SESSION SECURITY ===\n";

$regen = preg_match_all('/session_regenerate_id/', $src);
sec_check("session_regenerate_id() called on login/password-change", $regen >= 2);

$destroy = preg_match('/session_destroy/', $src);
sec_check("session_destroy() called on logout", (bool)$destroy);

echo "\n=== INPUT VALIDATION ===\n";

$numericSources = $src . $service . $paystackService . $managementService . $accountService
    . $receiptService . $commissionService;
$intCast  = preg_match_all('/\(int\)\s*\$_(GET|POST)|\(int\)\s*\(.*\$_(GET|POST)/i', $numericSources);
$floatCast = preg_match_all('/\(float\)\s*\$_(GET|POST)|\(float\)\s*\(.*\$_(GET|POST)/i', $numericSources);
sec_check("Numeric route inputs are explicitly cast before use (>= 15 times)", ($intCast + $floatCast) >= 15,
    "int: $intCast, float: $floatCast");

$serverCalc = preg_match('/subtotal.*\*.*price|price.*\*.*quantity/i', $src);
sec_check("Order totals calculated server-side from DB prices", (bool)$serverCalc);

echo "\n=== TRANSACTION SAFETY ===\n";

$txBegin  = preg_match_all('/beginTransaction\(\)/', $src);
$txCommit = preg_match_all('/->commit\(\)/', $src);
$txRoll   = preg_match_all('/rollBack\(\)/', $src);
sec_check("Transactions used (beginTransaction >= 5)", $txBegin >= 5, "found: $txBegin");
sec_check("All transactions have commit()", $txCommit >= $txBegin - 1, "commits: $txCommit");
sec_check("All transactions have rollBack()", $txRoll >= $txBegin - 1, "rollbacks: $txRoll");

$forUpdate = preg_match_all('/FOR UPDATE/', $src . $service);
sec_check("Row-level locks (FOR UPDATE) used for concurrency", $forUpdate >= 4, "found: $forUpdate");

echo "\n=== AUDIT LOGGING ===\n";

$auditCalls = preg_match_all('/\baudit\s*\(/', $src . $service);
sec_check("audit() called at least 20 times", $auditCalls >= 20, "found: $auditCalls");

echo "\n=== FILE UPLOAD SAFETY ===\n";

if (preg_match('/finfo|getimagesize|image\/jpeg|image\/png|image\/webp/i', $src)) {
    sec_check("File upload MIME validation present", true);
$uploadScanner = file_get_contents(dirname(__DIR__) . '/app/Services/UploadScanner.php');
$backupScript = file_exists(dirname(__DIR__) . '/scripts/backup.php') ? file_get_contents(dirname(__DIR__) . '/scripts/backup.php') : '';
$healthScript = file_exists(dirname(__DIR__) . '/scripts/health-check.php') ? file_get_contents(dirname(__DIR__) . '/scripts/health-check.php') : '';
sec_check(
    'Operational backup and health-check scripts exist',
    str_contains($backupScript, 'aes-256-cbc')
        && str_contains($backupScript, '--single-transaction')
        && str_contains($healthScript, 'database_connection')
        && str_contains($healthScript, 'upload_malware_scan')
);
sec_check(
    'Both upload flows pass files through malware scanning',
    substr_count($src, 'UploadScanner::scan(') >= 2
        && str_contains($uploadScanner, 'exitCode === 1')
        && str_contains($uploadScanner, 'required')
);
} else {
    sec_check("File upload MIME validation present", false, 'finfo/getimagesize not found');
}

echo "\n=== SECURITY HEADERS ===\n";

sec_check("X-Content-Type-Options header set",    str_contains($boot, 'X-Content-Type-Options'));
sec_check("X-Frame-Options header set",           str_contains($boot, 'X-Frame-Options'));
sec_check("Content-Security-Policy header set",   str_contains($boot, 'Content-Security-Policy'));
sec_check(
    "CSP permits same-origin forms and Paystack hosted-checkout redirects only",
    str_contains($boot, "form-action 'self' https://checkout.paystack.com;")
);
sec_check("Referrer-Policy header set",           str_contains($boot, 'Referrer-Policy'));
sec_check("Permissions-Policy header set",        str_contains($boot, 'Permissions-Policy'));
sec_check("Production web requests require HTTPS", str_contains($boot, 'http_response_code(426)') && str_contains($environmentConfig, "DUKIVARA_ENV") && str_contains($boot, 'Strict-Transport-Security'));

sec_check('Rendered templates contain no CSP-blocked inline styling or handlers',
    !preg_match('/\bstyle="|\bon(?:click|submit|load)="|<script>/', $src));
sec_check('Retailer checkout stays locked to verified accounts while guest checkout is token-gated',
    substr_count($src, '$u = require_verified_retailer();') >= 5
        && str_contains($src, "case 'guest-checkout':")
        && str_contains($src, "case 'guest-order':")
        && str_contains($src, "case 'guest-convert':")
        && str_contains($src, 'How would you like to checkout?')
        && str_contains($src, 'GuestCheckoutService::tokenFromRequest()')
        && str_contains($src, 'GuestCheckoutService::tokenFromSession()')
        && !str_contains($src, 'Track guest order')
        && str_contains($src, 'GuestCheckoutService::enforceTokenRateLimit(')
        && str_contains($src, 'hash_equals($sessionNonce, $nonce)'));
sec_check('Retired manual-payment submission and verification entry points are absent',
    !str_contains($src, 'OrderService::submitPayment(')
        && !str_contains($src, 'OrderService::verifyPayment(')
        && !str_contains($service, 'public static function submitPayment(')
        && !str_contains($service, 'public static function verifyPayment(')
        && !str_contains($src, 'INSERT INTO fp_payment_submissions')
        && !str_contains($src, 'UPDATE fp_payment_submissions')
        && str_contains($src, 'PaystackService::verifyAndSettle($reference)')
        && str_contains($paystackService, "'/transaction/verify/'"));
sec_check('Refunds and payouts retain locked, immutable financial evidence',
    substr_count($src, 'OrderService::recordRefund(') >= 2
        && !str_contains($src, "UPDATE fp_orders SET payment_status='refunded'")
        && str_contains($service, 'INSERT INTO fp_refunds(order_id,amount,product_amount,method,reference,reason,created_by)')
        && str_contains($service, 'INSERT INTO fp_refunds(order_id,amount,method,reference,reason,created_by)')
        && str_contains($service, 'SELECT id FROM fp_refunds WHERE reference=? FOR UPDATE')
        && str_contains($service, 'SELECT amount FROM fp_refunds WHERE order_id=? FOR UPDATE')
        && str_contains($service, "WHERE checkout_group=? AND status='success'")
        && str_contains($service, 'Paystack is the only available refund method.')
        && str_contains($service, 'Only an order paid through Paystack can be refunded.')
        && str_contains($service, "status='resolved' AND resolution='refunded'")
        && str_contains($service, 'commission_service()->reverse(')
        && str_contains($service, 'UPDATE fp_orders SET payment_status = ? WHERE id = ?')
        && str_contains($commissionService, 'CREATE TABLE') === false
        && str_contains($commissionService, 'INSERT INTO fp_commission_ledger')
        && str_contains($commissionService, 'INSERT INTO fp_payout_adjustments')
        && str_contains($commissionService, "WHERE id=? AND status=\\'generated\\'")
        && str_contains($src, "\$o['payment_method'] === 'paystack'")
        && str_contains($src, "in_array(\$o['payment_status'], ['paid', 'partially_refunded'], true)")
        && str_contains($src, 'DATE(o.delivered_at) BETWEEN ? AND ?')
        && str_contains($src, "WHERE id=? AND status='generated' FOR UPDATE")
        && str_contains($src, 'SELECT COUNT(*) FROM fp_wholesaler_payouts WHERE payment_reference = ?')
        && str_contains($src, 'payment_reference=? WHERE id=?'));
$operationalAccountChecks = [
    'wholesaler insert' => str_contains($src, "VALUES('wholesaler',?,?,?,?,?,?,?,?,?,'verified',?)"),
    'wholesaler bound values' => str_contains($src, "[\$name,\$phone,\$phone,\$email,password_hash(\$pass,PASSWORD_DEFAULT)"),
    'wholesaler password policy' => str_contains($src, 'PasswordPolicy::problem($pass)'),
    'rider creation absent' => !str_contains($src, '$service->createRider(')
        && !str_contains($managementService, 'createRider')
        && !str_contains($src, "case 'riders':"),
    'no positional phone insert' => !preg_match('/INSERT INTO fp_users[^;\n]*VALUES\s*\([^;\n]*\$phone[^;\n]*phone_e164/is', $src),
];
$missingOperationalAccountChecks = array_keys(array_filter(
    $operationalAccountChecks,
    static fn(bool $ok): bool => !$ok
));
sec_check(
    "Administrator-created wholesaler accounts store canonical contact details without rider workflows",
    $missingOperationalAccountChecks === [],
    $missingOperationalAccountChecks ? 'missing: ' . implode(', ', $missingOperationalAccountChecks) : ''
);
sec_check(
    "Cancellation and fulfilment controls follow verified payment, ownership and receipt evidence",
    str_contains($src, 'OrderService::canCancel($order)')
        && str_contains($src, 'function order_next_statuses(')
        && str_contains($service, "in_array(\$order['payment_status'], ['initializing', 'pending'], true)")
        && str_contains($service, 'A verified payment is required before this order can progress.')
        && str_contains($service, 'This order is already paid. Complete the authorised refund before cancellation.')
        && str_contains($service, 'SELECT * FROM fp_orders WHERE id = ? FOR UPDATE')
        && str_contains($service, "'pending_payment' => ['confirmed', 'cancelled']")
        && str_contains($service, "'confirmed' => ['processing', 'cancelled']")
        && str_contains($service, "'processing' => ['ready_for_fulfilment', 'cancelled']")
        && str_contains($service, "'ready_for_fulfilment' => ['completed', 'issue_reported', 'cancelled']")
        && str_contains($service, "'issue_reported' => ['ready_for_fulfilment', 'completed', 'cancelled']")
        && str_contains($service, "(\$evidence['source'] ?? '') === 'receipt_confirmation'")
        && str_contains($service, "(\$evidence['source'] ?? '') === 'order_issue'")
        && !str_contains($service, 'A matching open rider assignment is required for this delivery action.')
);

echo "\n=== RESULTS ===\n";
$total = $pass + $fail;
echo "  Passed: $pass / $total\n";
echo "  Failed: $fail / $total\n";
if ($issues) {
    echo "  Issues to fix:\n";
    foreach ($issues as $i) echo "    - $i\n";
} else {
    echo "  ALL SECURITY CHECKS PASSED\n";
}
exit($fail > 0 ? 1 : 0);
