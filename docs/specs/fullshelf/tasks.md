# DUKIVARA — Tasks

## Phase 1: Foundation ✅ COMPLETE
- [x] 1.1 Project scaffold (public/, app/, database/, storage/, tests/, docs/)
- [x] 1.2 Custom bootstrap and service loader (app/dukivara_loader.php)
- [x] 1.3 Environment and optional local configuration (config.environment.php, config.local.php)
- [x] 1.4 PDO database helper with utf8mb4 and Africa/Accra session timezone
- [x] 1.5 Error logging outside the web root (storage/logs/)
- [x] 1.6 Session hardening — HttpOnly, SameSite=Lax, strict mode, idle and absolute timeouts
- [x] 1.7 Front-controller route switch (public/index.php)
- [x] 1.8 CSRF generation and hash_equals verification
- [x] 1.9 Shared page(), h(), badge(), money() and flash presentation helpers
- [x] 1.10 Shared phone, email, password and input validation
- [x] 1.11 Security headers and production HTTPS enforcement
- [x] 1.12 Root and public .htaccess routing and upload protections
- [x] 1.13 Local frontend assets (public/assets/)
- [x] 1.14 Shared responsive layout, navigation and flash rendering
- [x] 1.15 Public landing and information pages
- [x] 1.16 Friendly authorization, not-found and failure responses
- [x] 1.17 database/fullshelf_ssd.sql — authoritative base schema with foreign keys, indexes and CHECK constraints
- [x] 1.18 database/fullshelf_ssd.sql — consolidated schema, settings, categories and one verified administrator with no demo seeds
- [x] 1.19 README setup instructions for the single-schema clean install and guarded additive upgrade
- [x] 1.20 Static verification that the sole authoritative SQL file installs the complete schema without demo data

## Phase 2: Authentication & Roles ✅ COMPLETE
- [x] 2.1 AccountService — email/password authentication, logout and role-aware sessions
- [x] 2.2 RateLimiter — login-attempt tracking and lockout
- [x] 2.3 require_login(), require_role(), verified-account and ownership guards
- [x] 2.4 Registration, login, logout and change-password routes
- [x] 2.5 Registration validation with canonical Ghana phones and shared password policy
- [x] 2.6 Login brute-force protection, generic errors and audit logging
- [x] 2.7 POST-only logout with CSRF and session destruction
- [x] 2.8 Current-password verification and session-version invalidation
- [x] 2.9 Administrator contact verification and session controls without password assignment or recovery
- [x] 2.10 Administrator verification and suspension of wholesalers and shops
- [x] 2.11 Role-aware shop, wholesaler and administrator dashboards; legacy rider accounts rejected
- [x] 2.12 Audit helper for security and administrative events
- [x] 2.13 Standalone authorization and security regressions
- [x] 2.14 Role redirects and pending/rejected account holding states
- [x] 2.15 Public and administrator password recovery removed without replacement

## Phase 3: Catalogue & Products ✅ COMPLETE
- [x] 3.1 Location management — add, edit and deactivate locations
- [x] 3.2 Admin: manage locations page (add/edit state/town/area)
- [x] 3.3 Admin: manage categories page
- [x] 3.4 Product queries scoped to wholesaler ownership
- [x] 3.5 Wholesaler products route — list, create, edit and deactivate products
- [x] 3.6 Product form with image upload (MIME check, 1 MB limit, random name, GD resize)
- [x] 3.7 Price change → writes price_history row
- [x] 3.8 Delivery-zone management retired; legacy zone rows retained but dormant
- [x] 3.9 Public catalogue — active products from verified wholesalers without delivery-zone filtering
- [x] 3.10 Catalogue: search, category filter, wholesaler filter, price sort, pagination
- [x] 3.11 Stock status display (In stock / Low stock / Out of stock)
- [x] 3.12 GHS price display with two decimal places; no exchange-rate conversion
- [x] 3.13 Product detail page
- [x] 3.14 public/uploads/products/.htaccess — disable PHP execution
- [x] 3.15 Verify: shop catalogue is not filtered by legacy delivery zones

## Phase 4: Cart, Checkout & Orders ✅ COMPLETE
- [x] 4.1 Cart actions — add, update, remove and read by shop
- [x] 4.2 Cart route — quantity updates, removal and grouped view
- [x] 4.3 Cart view grouped by wholesaler with product subtotals and no delivery-fee preview
- [x] 4.4 Delivery fees retired for new checkout; `delivery_fee=0.00`
- [x] 4.5 Checkout route — contact/location details and Paystack-only payment; no zone, date or slot
- [x] 4.6 Checkout confirmation — split cart and create orders transactionally
- [x] 4.7 Stock deduction — SELECT FOR UPDATE and rollback on insufficient stock
- [x] 4.8 Order number generation (FS-YYYYMMDD-NNNN with zero-padding and uniqueness)
- [x] 4.9 order_items snapshot (name, unit_label, price copied at placement)
- [x] 4.10 Commission calculation stored on each order
- [x] 4.11 OrderService — valid status transitions, log to order_status_history
- [x] 4.12 Shop: grouped main-order list with fulfilment details and combined timeline
- [x] 4.13 Wholesaler: own fulfilment queue with confirmed/processing/ready actions; no rider assignment
- [x] 4.14 Stock restoration with inventory movement evidence on cancellation
- [x] 4.15 Reorder flow — copy to cart at current prices, report unavailables
- [x] 4.16 Printable invoice page (print CSS, GHS)
- [x] 4.17 Verify: two-wholesaler cart creates two orders; stock correct after cancel

## Phase 5: Paystack Payments ✅ COMPLETE
- [x] 5.1 Paystack configuration resolves environment-managed secret/public keys and fails closed
- [x] 5.2 Fresh schema and the guarded `database/upgrade.php` upgrader add Paystack order states and `paystack_transactions`
- [x] 5.3 Checkout offers Paystack only and creates fulfilments in `pending_payment`
- [x] 5.4 One transaction per checkout group uses exact integer pesewa minor units and GHS
- [x] 5.5 Hosted checkout initialization stores a validated HTTPS Paystack authorization URL
- [x] 5.6 Callback and signed webhook independently verify provider reference, amount, currency, email and metadata
- [x] 5.7 Settlement is transactional and idempotent across non-cancelled Paystack fulfilments, moving eligible rows to `confirmed`
- [x] 5.8 Webhook HMAC-SHA512 verification uses the raw request body and `hash_equals`
- [x] 5.9 Pending Paystack transactions block cancellation and fulfilment
- [x] 5.10 Retailer order page supports Pay/Continue payment and shows verified references
- [x] 5.11 Legacy mobile-money, cash and credit records remain readable but unavailable for new checkout
- [x] 5.12 Static and network-free mocked regressions cover configuration, provider validation, races, idempotency, signatures and schema

## Phase 6: Receipts, Issues & Notifications ✅ COMPLETE
- [x] 6.1 Retailer receipt confirmation for owned paid `ready_for_fulfilment` fulfilments; legacy delivered support
- [x] 6.2 Item-level order issue reporting and administrator resolution
- [x] 6.3 Receipt confirmation writes order/item evidence, sets `delivered_at` and remains idempotent
- [x] 6.4 Notification helper — insert an idempotent in-app notification row
- [x] 6.5 Notification triggers: order placed, status change, Paystack settlement/terminal states and receipt/issues
- [x] 6.6 Retired rider/assignment notifications filtered from active lists while history is preserved
- [x] 6.7 Unread notification count in nav bar; mark-as-read action

## Phase 7: Reports, Commission & Payouts ✅ COMPLETE
- [x] 7.1 Wholesaler reports — sales per day, top products, orders by status and receivables
- [x] 7.2 Administrator reports — GMV, commission, top wholesalers and state summaries
- [x] 7.3 Wholesaler reports page with date range
- [x] 7.4 Admin reports page with date range
- [x] 7.5 Admin: generate payout record; mark paid
- [x] 7.6 CSV export: scoped top-product revenue with GHS header
- [x] 7.7 Admin: audit log viewer with filters (action, user, date range)
- [x] 7.8 Admin: order-issues page (view any order, add note, override status with reason)

## Phase 8: Hardening, Tests & Docs ✅ COMPLETE
- [x] 8.1 Full security review against section 8 checklist
- [x] 8.2 Standalone mocked regressions for order transitions and refunds
- [x] 8.3 Standalone Paystack settlement regressions for verification races, terminal states, duplicate events and rollback
- [x] 8.4 Non-mutating static/mocked suites pass; database-backed and route suites require configured access
- [x] 8.5 docs/erd.md — Mermaid ER diagram
- [x] 8.6 docs/security-and-ethics.md — controls mapped to threats + ethical/social/political discussion
- [x] 8.7 docs/test-plan.md — manual test table (all scenarios from section 12)
- [x] 8.8 docs/user-guide.md — one page per role with step-by-step instructions
- [x] 8.9 README.md — complete (setup, administrator bootstrap, future work, assumptions)
- [x] 8.10 Final cleanup: no dead code, no TODOs, no placeholder text
- [x] 8.11 Verify all acceptance criteria from section 15

## Additional: Service Layer and Regression Coverage
- [x] OrderService — locked order transitions, Paystack-aware cancellation, paid-before-fulfilment and evidenced refunds
- [x] PaystackService — Paystack-only hosted checkout, provider verification, webhook authentication and idempotent settlement
- [x] DeliveryReceiptService — retailer receipt confirmation, item order issues and administrator resolutions without rider dependency
- [x] CommissionService — fixed 5% subtotal allocation, immutable accruals/reversals and payout adjustments
- [x] ManagementService — scoped catalogue, order, category and settings mutations; rider and delivery-zone management retired
- [x] AccountService, AuthNotifier and ContactVerificationService — email authentication, notifications and contact verification
- [x] database/fullshelf_ssd.sql — sole authoritative complete schema and production bootstrap without demo accounts or transactional seeds
- [x] database/upgrade.php — guarded additive upgrade path for missing tables, canonical enum values and approved scheduling-column nullability, with other drift blocked for review
- [x] Standalone mocked order, receipt/dispute, commission and Paystack settlement regression suites
- [x] Static Paystack, smoke and security regression suites

---

## Summary

**Implemented areas**: Foundation, authentication, catalogue, grouped orders, Paystack payments, wholesaler fulfilment, receipt/order issues, reports and documentation  
**Validation**: Standalone mocked order regressions, static Paystack/smoke/security checks, route checks and opt-in database-backed integration suites  
**Architecture**: Three active roles (`shop`, `wholesaler`, `admin`), external transportation, custom bootstrap and service layer; `database/fullshelf_ssd.sql` is the sole authoritative complete schema, including dormant legacy rider data and receipt/dispute/financial integrity, and `database/upgrade.php` handles supported additive/nullability changes for existing installations  
**Deployment status**: Live schema upgrade requires separate approval, a verified backup and authorized maintenance credentials; real Paystack, email/SMS, browser/responsive checks and production certification remain launch gates
