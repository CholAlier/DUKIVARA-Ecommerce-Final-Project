# DUKIVARA — Project Structure Steering

```text
fullshelf/
├── app/
│   ├── dukivara_loader.php       runtime bootstrap and shared helpers
│   ├── Core/
│   │   ├── PasswordPolicy.php
│   │   └── PhoneNumber.php
│   ├── Contracts/
│   │   ├── EmailTransport.php
│   │   └── SmsTransport.php
│   └── Services/
│       ├── AccountService.php
│       ├── AuthNotifier.php
│       ├── ManagementService.php
│       ├── OrderService.php
│       ├── PaystackService.php
│       ├── DeliveryReceiptService.php
│       ├── CommissionService.php
│       ├── GuestCheckoutService.php
│       ├── RateLimiter.php
│       ├── ContactVerificationService.php
│       ├── TransportFactory.php
│       ├── UploadScanner.php
│       └── Transports/
│           ├── DisabledEmailTransport.php
│           ├── DisabledSmsTransport.php
│           ├── HttpSmsTransport.php
│           └── SmtpEmailTransport.php
├── public/                      ← ONLY web-accessible directory
│   ├── index.php                front controller and server-rendered pages
│   ├── .htaccess
│   ├── assets/
│   │   ├── app.js
│   │   ├── style.css
│   │   ├── dukivara-logo.png
│   │   ├── dukivara-logo-footer.png
│   │   ├── dukivara-logo-on-dark.png
│   │   └── wholesale-hero.webp
│   └── uploads/
│       ├── .htaccess
│       ├── products/            validated product images; PHP disabled
│       └── documents/           verification documents; PHP disabled
├── database/
│   ├── fullshelf_ssd.sql       sole authoritative complete schema and production bootstrap
│   ├── initialize_admin.php    creates the initial administrator account
│   └── upgrade.php             guarded CLI-only additive upgrader; dry-run by default
├── docs/
│   ├── steering/
│   │   ├── product.md
│   │   ├── tech.md
│   │   ├── structure.md
│   │   └── context-hygiene.md
│   ├── specs/fullshelf/
│   │   ├── requirements.md
│   │   ├── design.md
│   │   └── tasks.md
│   └── screenshots/            captured UI reference images
├── scripts/
│   ├── backup.php              database backup helper
│   └── health-check.php        environment and storage preflight checks
├── storage/
│   ├── backups/                 database backup output (ignored)
│   ├── documents/               uploaded verification documents outside the web root
│   ├── delivery_proofs/         historical proof uploads (ignored)
│   ├── logs/                    application errors outside the web root
│   └── sessions/                file sessions outside the web root
├── tests/
│   ├── edit_operations_check.php
│   ├── email_auth_check.php
│   ├── order_service_check.php
│   ├── receipt_dispute_check.php
│   ├── commission_service_check.php
│   ├── paystack_check.php
│   ├── paystack_settlement_check.php
│   ├── retailer_workflow_check.php (database-backed grouped order workflow)
│   ├── route_check.php
│   ├── security_check.php
│   └── smoke-check.php
├── config.environment.php       authoritative environment/secret-store loader
├── config.local.php             optional local-only configuration, never committed
├── dukivara.config.example.php
├── .editorconfig
├── .gitignore
├── .htaccess
└── README.md
```

## Key Rules

- `public/` is the only directory served by the web server.
- `app/`, `database/`, `docs/`, `storage/`, tests and configuration files must never be URL-accessible.
- `public/index.php` bootstraps the application and routes all requests.
- CSS, JavaScript and brand images are local assets under `public/assets/`; no CDN is required.
- Product images and verification documents live under `public/uploads/` with `.htaccess` rules that disable PHP execution.
- Logs and sessions live under `storage/`, outside the web root.
- Real secrets belong in environment variables, an external secret store or the ignored `config.local.php`; never commit them.
- New checkout uses Paystack only. `PaystackService` owns hosted checkout, provider verification, webhook signature checks and idempotent settlement. New fulfilments start at `pending_payment`; successful settlement moves eligible rows to `confirmed`.
- Active roles are `shop`, `wholesaler` and `admin`. Rider services, routes, dashboards, assignment controls, proof uploads and heartbeat JavaScript are retired; legacy rider data remains dormant in the schema.
- Each `orders` row is a wholesaler fulfilment. `checkout_group` is the retailer's main order, and grouped status is derived from its fulfilments. Canonical statuses are `pending_payment`, `confirmed`, `processing`, `ready_for_fulfilment`, `completed`, `issue_reported` and `cancelled`.
- `database/fullshelf_ssd.sql` is the only SQL file in the project, the sole authoritative complete schema, and contains no demo accounts or transactional seeds. Existing databases use `database/upgrade.php` for missing tables, missing enum values and the approved nullable `orders.delivery_date`/`orders.delivery_slot` changes after a verified backup; missing columns, indexes, foreign keys and historical evidence require a separately reviewed maintenance plan. The runtime account remains CRUD-only.
- Retailer, wholesaler and administrator sign-in uses a registered email address and password only. Legacy rider credentials are rejected. Contact verification is separate; no public or administrator password-recovery workflow exists.
- Monetary values are GHS displayed as `GHS 250.00`; Paystack requests use integer pesewa minor units.
- Transportation, collection, pickup and delivery are coordinated directly between retailer and wholesaler outside DUKIVARA. Contact/location fields remain available for that coordination; new orders store no delivery zone, date, slot or fee.
