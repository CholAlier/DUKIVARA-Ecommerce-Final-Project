# DUKIVARA

**Tagline:** Keep your shelves full.

## 1. Project Overview

DUKIVARA is a mobile-first B2B wholesale marketplace designed to connect retailers with wholesalers in Juba, South Sudan. The platform simplifies product sourcing, wholesale purchasing, payment processing and order management.

The current prototype uses Ghana cedis (GHS) and Paystack for payment processing during development and testing. Currency and payment infrastructure will be adapted to the South Sudanese market before commercial deployment.

Transportation, collection, pickup and delivery are arranged directly between retailers and wholesalers outside the platform.

### Business Model

- Business-to-business (B2B) marketplace.
- Fixed 5% commission on product subtotals.
- Ghana cedis (GHS) as the current prototype currency.
- Paystack as the current prototype payment gateway.
- No transportation or delivery fees charged by DUKIVARA.
- No credit facilities, loans or buy-now-pay-later services.

**Development status:** The platform is currently under development and requires further testing before commercial deployment.

## 2. Technology Stack

| Technology | Purpose |
|---|---|
| PHP 8.2+ | Backend development |
| MySQL 8.0+ / MariaDB | Database management |
| HTML5 | Website structure |
| CSS | Responsive interface design |
| JavaScript | Frontend interactivity |
| PDO | Secure database operations |
| Paystack | Online payment processing |
| XAMPP | Local development environment |

**Target market:** Juba, South Sudan

**Current prototype currency:** GHS

**Current prototype time zone:** Africa/Accra (GMT)

**Web document root:** `public/`

## 3. System Features

### Public Marketplace

- Public landing page.
- Browse products without creating an account.
- Search, filter and sort products.
- View product prices, stock availability and minimum order quantities.
- Display products from verified wholesalers.
- About Us and Contact Us pages.
- Customer enquiry submission.

### Retailer

- Register and manage an account.
- Browse and purchase wholesale products.
- Add, update and remove products from the shopping cart.
- Purchase products from multiple wholesalers in one checkout.
- Complete purchases through Paystack.
- Check out as a guest without creating an account.
- Track orders and supplier fulfilment status.
- Confirm receipt of purchased products.
- Report order issues and track resolutions.
- Provide feedback about wholesalers.
- Receive and manage in-app notifications.
- Update profile information and change passwords.

### Wholesaler

- Manage business profile and contact information.
- Create and edit product listings.
- Upload product images.
- Manage product prices, inventory and availability.
- Receive and manage retailer orders.
- Access customer contact details for fulfilment coordination.
- Update order preparation status.
- View sales history and performance summaries.
- View and respond to customer feedback.

### Administrator

- Create and manage wholesaler accounts.
- Verify retailer accounts.
- Suspend and reactivate user accounts.
- Monitor orders and payment transactions.
- Manage customer enquiries.
- Review and resolve order disputes.
- Record verified full or partial Paystack refunds.
- Manage commission and payout records.
- Monitor platform performance.
- Configure business contact information and website content.
- Revoke user sessions when necessary.

Administrators cannot view, assign or reset user passwords.

## 4. Order Management

The standard order workflow is:

1. Retailer selects products and adds them to the cart.
2. Retailer completes checkout through Paystack.
3. The system verifies the payment.
4. The wholesaler receives the confirmed order.
5. The wholesaler processes and prepares the order.
6. The retailer and wholesaler coordinate collection or delivery directly.
7. The retailer confirms receipt.
8. The order is completed.

Orders containing products from multiple wholesalers are separated into individual supplier fulfilments under one main checkout order.

Stock availability, payment verification and order status transitions are managed by the system.

## 5. Payment and Commission

The current DUKIVARA prototype uses Paystack for online payment processing.

- Payments are processed in GHS.
- Transactions are verified on the server.
- Signed webhooks support payment confirmation.
- Duplicate payment confirmations are prevented.
- A fixed 5% commission is applied to product subtotals.
- Refunds adjust commission and wholesaler payout records.
- Historical payment records are preserved.

### Commission Example

For a product subtotal of GHS 1,000:

| Description | Amount |
|---|---:|
| Product subtotal | GHS 1,000.00 |
| DUKIVARA commission (5%) | GHS 50.00 |
| Wholesaler amount before other applicable adjustments | GHS 950.00 |

Local payment integration, currency adaptation, security testing and regulatory compliance must be completed before commercial deployment in South Sudan.

## 6. System Security

The platform implements the following security measures:

- Secure password hashing.
- Email and password authentication.
- Email verification.
- Role-based access control.
- Record ownership verification.
- CSRF protection.
- PDO prepared statements to prevent SQL injection.
- Secure session management.
- Login and verification throttling.
- Account suspension and session revocation.
- Payment transaction verification.
- Transactional checkout and inventory protection.
- Audit logging.
- Database backup mechanisms.

Passwords must use at least 8 characters, including an uppercase letter, lowercase letter, number and a special character.

Sensitive credentials must be stored outside the public web directory and must not be committed to the repository.

## 7. Project Structure

```text
DUKIVARA/
├── app/
│   ├── Contracts/
│   ├── Core/
│   └── Services/
├── database/
│   ├── fullshelf_ssd.sql
│   ├── initialize_admin.php
│   └── upgrade.php
├── docs/
├── public/
│   ├── assets/
│   ├── uploads/
│   └── index.php
├── scripts/
├── storage/
│   ├── logs/
│   └── sessions/
├── tests/
├── config.environment.php
├── dukivara.config.example.php
└── README.md
```

## 8. Administrative Access

Administrator sign-in details for the marker, via the standard sign-in page (`index.php?r=login`).

- **Email address:** james@gmail.com
- **Password:** Chol@alier456

## 9. Ownership

DUKIVARA is a personal university and entrepreneurial project developed to improve wholesale purchasing, product accessibility and business efficiency for retailers and wholesalers in South Sudan.

---

**DUKIVARA — Keep your shelves full.**