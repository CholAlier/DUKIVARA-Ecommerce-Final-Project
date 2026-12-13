# DUKIVARA — Design

## Architecture Overview

```
Browser (mobile-first)
    │  HTTP/HTTPS
    ▼
public/index.php  ← front controller and route switch
    │
    ├── app/dukivara_loader.php
    │     ├── config.environment.php + optional config.local.php
    │     ├── PDO connection and database helpers
    │     ├── hardened session, CSRF and authorization helpers
    │     └── service loading
    │
    ├── Services\*
    │     ├── AccountService, AuthNotifier, ContactVerificationService
    │     ├── OrderService, PaystackService
    │     └── ManagementService and supporting services
    │
    ├── MySQL / MariaDB via prepared PDO statements
    │
    └── page(), h() and shared presentation helpers
```

**Everything outside `public/` is never directly accessible via URL.**
Apache `.htaccess` with `RewriteRule` redirects all requests to `index.php`.

---

## Request Lifecycle

1. `public/index.php` loads `app/dukivara_loader.php`, which resolves configuration, starts the hardened session and opens the PDO connection.
2. Bootstrap verifies CSRF tokens for state-changing requests and installs shared validation, authorization, audit and notification helpers.
3. The front controller selects a route from `$_GET['r']` and applies the route's login, role, verification and ownership guards.
4. The route validates request input and calls the appropriate service.
5. Services own business rules and use transactions, row locks, audit writes and notifications for multi-table changes.
6. The route builds presentation data and renders through `page()`; dynamic output is escaped with `h()`.

---

## Data Model

### Key Design Decisions

- Every table has `created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP`.
- Mutable tables also have `updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`.
- `DECIMAL(14,2)` for application money columns; `paystack_transactions.amount_minor` stores the exact integer pesewa amount sent to the provider.
- GHS is displayed with two decimal places as `GHS 250.00`; no exchange-rate conversion is performed.
- `VARCHAR(20)` for phone numbers; new retailer numbers use +233XXXXXXXXX and legacy +211 records remain readable.
- All foreign keys defined with appropriate ON DELETE rules (mostly RESTRICT; orders use RESTRICT so nothing is silently lost).
- `order_items` snapshots `product_name`, `unit_label`, `unit_price` → invoices are immutable.
- Each `orders` row is a wholesaler fulfilment; `checkout_group` is the retailer's main order. No separate main-order status is stored.
- New fulfilments use `delivery_fee=0.00`, `status='pending_payment'` and null `delivery_date`/`delivery_slot`. Contact/location fields remain for external supplier coordination.
- Canonical statuses are `pending_payment`, `confirmed`, `processing`, `ready_for_fulfilment`, `completed`, `issue_reported` and `cancelled`; legacy values remain in the enum for historical reads.
- Legacy rider tables, columns, assignments, proofs and notifications remain in the schema but are dormant and are not exposed by active workflows.

### Entity Relationship Summary

```
users ──< wholesalers (wholesaler_id FK for wholesaler users; legacy rider FK retained)
users ──< shops (one-to-one, user_id FK)
wholesalers ──< products
wholesalers ──< delivery_zones (legacy; dormant)
wholesalers ──< riders (legacy users with role=rider; dormant)
locations ──< delivery_zones (legacy; dormant)
locations ──< shops
locations ──< orders (contact location, not a delivery-zone constraint)
shops ──< cart_items
shops ──< orders
shops ──< credit_ledger (legacy)
products ──< cart_items
products ──< order_items
products ──< price_history
categories ──< products
orders ──< order_items
orders ──< order_status_history
orders ──< payments (legacy)
orders ──< credit_ledger (legacy; order_id nullable)
orders ──< order_receipt_confirmations
orders ──< order_item_receipts
orders ──< delivery_disputes (order-issue compatibility name)
checkout_groups ──< orders
paystack_transactions ── checkout_group + shop_id
wholesalers ──< payouts
users ──< notifications
users ──< audit_log
```

---

## Security Design

### Authentication
- Passwords: `password_hash(PASSWORD_DEFAULT)` → stored as `password_hash` column and checked with `password_verify()`.
- Login: email-only authentication, rate-limited through `RateLimiter` and recorded in `login_attempts`.
- Session: `session.cookie_httponly=1`, `session.cookie_samesite=Lax`, `session.use_strict_mode=1`. Regenerate ID on login and privilege change.
- Idle timeout: 30 min; absolute timeout: 8 h. Both tracked in `$_SESSION`.

### Authorization
- Bootstrap helpers provide `require_login()`, `require_role()`, `require_verified_wholesaler()` and `order_access()`.
- Deny by default: every protected route applies its role guard first, then verifies ownership before reading or changing an object. Only `shop`, `wholesaler` and `admin` are active roles.
- Legacy `rider` accounts are rejected by authentication, session refresh and route guards. Standalone security and order-service regressions cover cross-shop order access, competitor wholesaler mutations, rider rejection and retired-route boundaries.

### CSRF
- `csrf_field()` generates a per-session token stored in `$_SESSION['csrf_token']`.
- Every POST form includes the hidden CSRF field.
- Bootstrap `verify_csrf()` uses `hash_equals` before any state-changing action.
- Logout also requires a POST with CSRF token.

### SQL Injection
- The bootstrap `db()` helper exposes PDO. Queries use `prepare()` + `execute()` with bound parameters.
- Sort column whitelisting: only `['name','price','created_at']` allowed; direction only `ASC|DESC`.

### XSS
- `e($val)` helper: `htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
- Used on every variable output in views.
- CSP header: `Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:`.

### File Upload Security
- Allowed: JPEG, PNG, WebP. Max 1 MB.
- Real MIME verified with `finfo_file()`.
- Stored as random UUID + correct extension under `public/uploads/products/`.
- `.htaccess` in uploads dir: `php_flag engine off`, deny direct `.php` execution.

### Race Conditions
- Stock deduction: `SELECT stock_qty FROM products WHERE id=? FOR UPDATE` inside a transaction.
- Paystack settlement locks the transaction and every order in the checkout group before validating totals and applying payment state.

### Security Headers (sent by front controller)
```
Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:
X-Content-Type-Options: nosniff
X-Frame-Options: DENY
Referrer-Policy: strict-origin-when-cross-origin
Permissions-Policy: camera=(), microphone=(), geolocation=()
```
HSTS added when `$_SERVER['HTTPS']` is set.

### Error Handling
- Bootstrap and front-controller handlers log runtime failures outside the web root.
- Production responses show generic failure messages; development diagnostics are controlled by application configuration.

---

## Key Flows

### Checkout Flow
```
Shop reviews cart
  → POST checkout
    → CSRF check
    → Require verified shop
    → Validate contact/location details and Paystack-only method
    → Create checkout_group
    → For each wholesaler group:
        → DB transaction
          → SELECT products FOR UPDATE
          → Deduct stock
          → Create fulfilment + order_items (snapshot prices)
          → Store commission_amount
          → Set delivery_fee=0.00 and leave delivery_date/delivery_slot NULL
          → Set status=pending_payment, payment_method=paystack and initializing payment state
        → Commit / Rollback on failure
    → PaystackService::startCheckout(checkoutGroup, shopId, email)
      → Calculate exact group total in pesewa minor units
      → Create or reuse paystack_transactions row
      → POST /transaction/initialize
      → Store safe HTTPS authorization URL
      → Update payment state without advancing order status
    → Redirect retailer to Paystack hosted checkout
```

### Paystack Settlement Flow
```
Callback or signed charge.success webhook
  → Read provider reference
  → GET /transaction/verify/{reference}
  → Require provider status=success
  → Require exact reference, currency, amount, customer email and checkout_group metadata
  → DB transaction
    → SELECT paystack transaction FOR UPDATE
    → Revalidate provider reference, amount, currency, email and checkout group against the locked row
    → Return existing success unchanged for idempotent replays
    → SELECT all checkout orders FOR UPDATE
    → Recalculate group total and compare with stored amount_minor
    → Mark transaction success
    → Mark every non-cancelled Paystack fulfilment in the group paid
    → Move eligible pending_payment and legacy placed rows to confirmed
    → Write system status history with changed_by=NULL
    → Allocate fixed 5% product-subtotal commission across the checkout and record immutable accruals
    → Audit and notify retailer/wholesalers
  → Commit / Rollback on failure
```

Webhooks authenticate `X-Paystack-Signature` as HMAC-SHA512 over the raw request body. Invalid signatures return HTTP 401 and never mutate payment records. Settlement failures return HTTP 500 so Paystack can retry.

### Receipt and Dispute Flow
```
Wholesaler progresses its own paid fulfilment
  confirmed → processing → ready_for_fulfilment
  → Retailer opens the owned paid ready_for_fulfilment fulfilment
    (legacy delivered rows remain supported without a rider)
  → Confirm receipt or select affected items for an order issue
  → Receipt confirmation locks the order and retailer
  → Record one order receipt confirmation and one receipt per order item
  → Transition to completed and set delivered_at
  → Notify the wholesaler
```

Open and under-review issues suppress only linked items. Administrators may resolve with `receipt_confirmed`, `replacement_received`, `refunded`, `cancelled` or `dismissed`; the first two create item receipt provenance. Refund approval only unlocks the evidenced refund form.

### Order Workflow

| Current | Allowed next | Authorized actor |
|---|---|---|
| `pending_payment` | `confirmed` | System after verified Paystack settlement |
| `pending_payment` | `cancelled` | Owning retailer or admin when payment rules permit |
| `confirmed` | `processing` | Owning wholesaler |
| `confirmed` | `cancelled` | Owning wholesaler or admin when payment rules permit |
| `processing` | `ready_for_fulfilment` | Owning wholesaler |
| `processing` | `cancelled` | Owning wholesaler or admin when payment rules permit |
| `ready_for_fulfilment` | `completed` | Owning retailer through receipt confirmation |
| `ready_for_fulfilment` | `issue_reported` | Owning retailer through issue reporting |
| `ready_for_fulfilment` | `cancelled` | Admin only, with reason and refund resolution when paid |
| `issue_reported` | `ready_for_fulfilment` | Admin after dismissing/resolving the issue |
| `issue_reported` | `completed` | Admin after authorised receipt/replacement resolution |
| `issue_reported` | `cancelled` | Admin after authorised cancellation/refund resolution |
| `completed` / `cancelled` | none | Terminal |

Every transition locks the order, revalidates actor role/status/ownership and payment state, writes history and audit records, and sends idempotent notifications. Legacy `placed` may settle to `confirmed` or cancel; `packed` may move to `ready_for_fulfilment`; `delivered` remains receipt eligible; `picked_up`, `out_for_delivery` and `delivery_failed` are read-only except evidenced admin resolution to `ready_for_fulfilment` or `cancelled`.

The retailer main-order status is derived across the checkout group: `issue_reported` takes precedence, all-cancelled is `cancelled`, any awaiting payment is `pending_payment`, active preparation is `processing`, all remaining ready/completed is `ready_for_fulfilment`, and `completed` requires every fulfilment to be completed or cancelled with refunds fully resolved.

---

## Routing Map (abbreviated)

| Method | Route query            | Handler focus                         | Access                                   |
|--------|------------------------|----------------------------------------|------------------------------------------|
| GET    | `?r=home`              | Public landing and catalogue discovery | Public                                  |
| GET/POST | `?r=register`         | Retailer and wholesaler registration   | Public; POST requires CSRF               |
| GET/POST | `?r=login`            | Email/password authentication          | Public; POST requires CSRF and limiting  |
| POST   | `?r=logout`            | Session destruction                    | Login and CSRF                           |
| GET    | `?r=dashboard`         | Role-aware dashboard                   | Login                                    |
| GET    | `?r=catalogue`         | Public verified-supplier catalogue      | Public                                  |
| GET    | `?r=cart`              | Retailer cart                          | Verified retailer                        |
| GET/POST | `?r=checkout`         | Paystack-only checkout                  | Verified retailer; POST requires CSRF    |
| GET    | `?r=orders`            | Grouped retailer order history           | Login and ownership/role scope            |
| GET    | `?r=order&id=...`      | Grouped order detail and payment evidence | Login and `order_access()`               |
| GET    | `?r=invoice&id=...`    | Printable invoice                       | Login and `order_access()`               |
| POST   | `?r=reorder`           | Reorder at current prices              | Verified retailer and CSRF               |
| GET    | `?r=paystack-callback` | Server-side provider verification       | Public callback; trusted verification     |
| POST   | `?r=paystack-webhook`  | Signed provider event                   | Public; HMAC-SHA512 raw-body signature   |
| GET    | `?r=profile`           | Own profile and contact verification   | Login                                    |
| GET    | `?r=products`          | Wholesaler catalogue management         | Verified wholesaler                      |
| GET    | `?r=manage-orders`     | Own wholesaler fulfilment queue        | Verified wholesaler                      |
| GET    | `?r=feedback`          | Wholesaler order feedback              | Login and wholesaler scope               |
| GET    | `?r=admin-orders`      | Administrator order management         | Administrator                            |
| GET/POST | `?r=admin-disputes`    | Order issue review and resolution      | Administrator; POST requires CSRF       |

---

## View Architecture

- Routes build a presentation-safe body string and pass it to `page($title, $body)`.
- `page()` renders the shared document, header, role-aware navigation, flash messages and footer.
- Dynamic values are escaped with `h()`; badges, money and status labels use shared formatting helpers.
- Invoice output reuses the same helpers with print-focused markup and CSS.

---

## Commission & Payout Design

- Commission is fixed at 5% of product subtotals; delivery fees are excluded and no mutable wholesaler rate is used.
- `CommissionService::allocate()` rounds the combined checkout commission once in integer minor units and distributes fractional remainders deterministically.
- Verified Paystack settlement normalizes each non-cancelled order and records an idempotent `commission_ledger` accrual.
- Full and partial refunds allocate product value proportionally, record an immutable reversal and update remaining commission.
- Generated payouts are reduced under a row lock. Paid payouts are never rewritten; negative `payout_adjustments` preserve settlement evidence.
- Completed and legacy `delivered` orders with `paid` or `partially_refunded` status remain payout-eligible.
- Verified sales and commission dashboards include every non-cancelled paid or partially refunded order, independent of fulfilment status; product GMV and commission reflect remaining product value after refunds.
- Dashboards distinguish gross verified Paystack charges, accrued commission, generated unpaid wholesaler payouts and payouts marked paid. Verified charges do not prove settlement of funds to DUKIVARA; the current schema has no provider-to-platform settlement records.

---

## Notification Design

- Notification helpers insert idempotent `notifications` rows using event keys where repeated events must not duplicate effects.
- Order notifications remain in-app. Authentication email/SMS transports are separate, configurable and disabled until a real provider is configured and tested.
- Retired rider/assignment notifications are filtered from active lists while their historical rows remain stored.
- Unread count shown in nav bar.

---

## Assumptions

1. Paystack is the only payment method offered for new checkout. Legacy mobile-money and cash records remain readable for historical management; credit is not offered.
2. Email is the required sign-in identity for retailer, wholesaler and administrator accounts. Contact verification uses configurable SMTP transports; administrators can revoke sessions or verify/replace contact details with recorded evidence, but cannot reset or assign passwords. Legacy rider credentials are rejected.
3. Transportation, collection, pickup, physical delivery and live tracking are coordinated directly between retailer and wholesaler outside DUKIVARA. The application manages ordering, payment, receipt confirmation and order issues only.
4. No background job runner is required for Paystack settlement; callbacks and signed webhooks settle transactions on demand.
5. Product images are served statically.
6. GHS is the only stored and charged currency and is displayed as `GHS 250.00`. Paystack receives integer pesewa minor units; there is no exchange-rate conversion.
7. Legacy rider accounts, assignments, proofs, notifications, delivery zones and old order statuses remain stored and readable as historical evidence but are not active workflows.
