# DUKIVARA — Tech Steering

## Stack (Fixed)

- **Backend:** PHP 8.2+ with `declare(strict_types=1)` in every file. Plain PHP front controller and service layer — no Laravel, no Symfony.
- **Database:** MySQL 8 / MariaDB 10.6+, InnoDB, utf8mb4. All DB access via PDO prepared statements only.
- **Frontend:** Server-rendered PHP pages with the local DUKIVARA CSS design system and minimal vanilla JavaScript. No React, no jQuery and no external CDN.
- **Loading and tests:** Custom `app/dukivara_loader.php` service loader. Standalone static, mocked and opt-in database-backed regression scripts; no Composer runtime dependency.
- **Environment:** Runs on XAMPP (Apache + PHP + MySQL, Windows) and `php -S localhost:8000 -t public`.
- **Config:** `config.environment.php` resolves environment variables and optional external secret storage; `config.local.php` is optional local-only configuration. Real secrets never committed.
- **Time zone:** `Africa/Accra` (GMT / UTC+0) set in PHP; MySQL sessions use the equivalent `+00:00` offset.
- **Currency:** GHS stored as `DECIMAL(14,2)` and displayed as `GHS 250.00`. Paystack receives integer pesewa minor units; no exchange-rate conversion.

## Coding Rules

1. `declare(strict_types=1);` at the top of every PHP file.
2. PSR-12 code style. Meaningful names. Short, focused functions.
3. **Routes are thin:** validate input → call Service → render with shared helpers. No business logic in the route switch.
4. **Services own business rules.** Every multi-table change runs in a transaction with rollback on failure.
5. **Shared PDO helpers own reusable query patterns.** Business rules stay in services; routes do not duplicate settlement, eligibility or authorization logic.
6. **Views are presentation only.** Escape all output with the `h()` helper (`htmlspecialchars` with ENT_QUOTES|ENT_SUBSTITUTE). No raw user data ever echoed.
7. No global state beyond request/session objects. No `eval`, no `extract` on user input, no `@` error suppression.
8. Comment every non-obvious rule (stock, payment logic) in plain English.

## Order and Data Rules

- Active roles are `shop`, `wholesaler` and `admin` only. Legacy `rider` rows remain stored but are rejected by authentication, session refresh and route guards.
- Each `orders` row is a wholesaler fulfilment record. `checkout_group` is the retailer's main order; grouped status is derived rather than stored.
- Canonical statuses are `pending_payment`, `confirmed`, `processing`, `ready_for_fulfilment`, `completed`, `issue_reported` and `cancelled`. Legacy statuses remain readable and use only documented compatibility transitions.
- New checkout sets `delivery_fee=0.00` and leaves `delivery_date`/`delivery_slot` null. Contact and location fields support direct supplier coordination outside DUKIVARA.
- Transportation, collection, pickup, rider assignment, tracking and proof uploads are not application workflows. Retired rider/delivery-zone routes return 404.
- Legacy rider tables, columns, assignments, proofs and notifications are dormant. Do not delete or rewrite them in application code or routine upgrades.
- `database/upgrade.php` is dry-run by default. Apply mode requires privileged maintenance credentials and `--backup-confirmed=I_HAVE_A_VERIFIED_BACKUP`; it performs only approved additive/nullability changes and never elevates the runtime CRUD account.

## Security Non-Negotiables

- Paystack is the only new-checkout payment method. Verify provider reference, amount, currency, email and metadata before settlement; authenticate webhooks with HMAC-SHA512 over the raw body and keep settlement idempotent.
- Prepared statements everywhere — never build SQL strings from user input.
- Whitelist sort columns and directions.
- CSRF token (per-session, `hash_equals` verified) on every state-changing POST including logout.
- `SameSite=Lax` cookies.
- `session.cookie_httponly=1`, `session.use_strict_mode=1`. Regenerate session ID on login and privilege change.
- Idle timeout 30 min, absolute timeout 8 h. Full session destroy on logout.
- Brute-force: email/IP rate limiting through `RateLimiter`, recorded in `login_attempts`; generic public error text.
- Role + ownership checks on every object access. Deny by default. Reject `rider` in `user()`, `require_role()` and `AccountService::authenticate()`; refresh role/status from the database on every sensitive action.
- Wholesaler order queries and mutations must remain scoped to `wholesaler_id = current user`; retailers access only their own checkout groups; administrators require reasons for overrides and issue resolutions.
- File uploads: JPEG/PNG/WebP only, verify real MIME with `finfo`, max 1 MB, random filename, PHP execution disabled in uploads dir via `.htaccess`.
- Passwords: `PASSWORD_DEFAULT`. Every new or changed password must use at least 8 characters, including an uppercase letter, lowercase letter, number and a special character.
- Security headers: CSP (self-hosted only), X-Content-Type-Options, X-Frame-Options: DENY, Referrer-Policy, Permissions-Policy, HSTS when HTTPS.
- `display_errors=Off` in production; log to `storage/logs/` (outside web root).
- Audit everything: logins, failures, contact verifications, price changes, stock adjustments, payment actions, status overrides, issue resolutions and settings changes.

## UI & UX Rules

- Mobile-first; test at 360 px. Large tap targets. Bottom nav bar on mobile for shop role.
- Verify retailer, wholesaler and administrator dashboards/order screens at desktop, tablet and mobile widths. No rider dashboard or delivery-assignment controls remain.
- System font stack — no web fonts. No external CDN. `loading="lazy"` on images.
- Product images resized on upload to max-width; total page weight kept small.
- `h()` for all output. Labels on all inputs. Sufficient contrast. Keyboard-friendly.
- Flash messages, inline field validation errors, friendly 403/404/500 pages.
- Empty states and confirmation dialogs for destructive actions.
- Print stylesheet for invoices and packing slips.
