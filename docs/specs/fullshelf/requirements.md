# DUKIVARA — Requirements

## User Stories and Acceptance Criteria (EARS Notation)

---

### Epic 1: Registration & Authentication

**US-01 Shop Registration**
- When a visitor completes the registration form with full name, phone, password, business name, type, state/town/area, and landmark, the system shall create a pending shop account and redirect to a confirmation page.
- The system shall normalise new retailer phone numbers to +233XXXXXXXXX format while retaining legacy +211 records.
- The system shall reject a phone number already registered (UNIQUE constraint).

**US-02 Shop Login**
- When a registered user submits a valid registered email address and password, the system shall authenticate, regenerate the session ID, and redirect to the role dashboard.
- When login fails, the system shall show "Invalid credentials or account unavailable." and log the attempt.
- When an email identifier or IP exceeds max_login_attempts within lockout_minutes, the system shall block further attempts and show a lockout message.
- When a user submits a phone number as the sign-in identifier, the system shall reject it.

**US-03 Logout**
- When a logged-in user clicks Logout, the system shall destroy the session fully and redirect to the landing page.
- Logout shall require a valid CSRF token.

**US-04 Change Password**
- When a logged-in user submits the change-password form with a valid current password and a new password meeting complexity rules, the system shall update the password hash and re-authenticate.

**US-05 Contact Verification and Session Controls**
- When an administrator assists an account, the system shall offer audited session revocation and evidence-based contact verification/replacement without viewing, retrieving, assigning, communicating or resetting a password.
- The system shall provide no public or administrator-assisted password recovery, reset links, reset tokens, temporary passwords or forced-reset workflow.

---

### Epic 2: Catalogue

**US-06 Catalogue Browsing**
- When a verified shop user views the catalogue, the system shall show active products from verified wholesalers.
- The shop's saved location shall remain contact information for external supplier coordination and shall not act as a delivery-zone filter.
- When an unverified shop user views the catalogue, the system shall show products but prevent checkout.

**US-07 Product Search and Filter**
- When a shop user enters a search term, the system shall return products whose name or description contains the term (case-insensitive).
- When a shop user selects a category or wholesaler filter, the system shall narrow results accordingly.
- When a shop user selects a sort option, the system shall sort by price ascending/descending (whitelisted columns only).

**US-08 Pagination**
- The system shall display 20 products per page by default and provide navigation controls.

**US-09 Stock Status**
- The system shall display "In stock", "Low stock" (≤ 10), or "Out of stock" on each product card and detail page.

**US-10 Price Display**
- The system shall display every price as `GHS 250.00` on product, order and invoice pages.
- The system shall not perform exchange-rate conversion or display a second currency.

---

### Epic 3: Cart

**US-11 Add to Cart**
- When a shop user adds a product to the cart, the system shall store or update the cart_items row in the database (quantity increments on re-add).
- The system shall reject quantities below min_order_qty or above stock_qty.

**US-12 Cart Persistence**
- The system shall persist cart contents across sessions (DB cart), surviving dropped connections.

**US-13 Cart Display**
- When a shop user views the cart, the system shall group items by wholesaler and show product subtotals per wholesaler group.
- The cart shall not calculate or display a delivery-zone fee; new fulfilments use `delivery_fee=0.00`.

**US-14 Cart Modification**
- When a shop user changes a quantity or removes an item, the system shall update the cart immediately.

---

### Epic 4: Checkout & Orders

**US-15 Checkout Flow**
- When a verified shop user checks out, the system shall display contact and location details for direct supplier coordination, Paystack-only payment information, and a full order summary before confirmation.
- The system shall not require or store a delivery zone, delivery date, delivery slot or delivery fee for a new order.

**US-16 Order Splitting**
- When the cart contains items from N wholesalers, the system shall create N fulfilment rows under one main `checkout_group` order, each with `delivery_fee=0.00`.
- The system shall settle all related fulfilments through one Paystack transaction for the checkout group.

**US-17 Delivery Fee Retirement**
- New orders shall store `delivery_fee=0.00` and shall not calculate zone fees or free-delivery thresholds.
- Legacy delivery fees and delivery-zone rows shall remain readable as historical evidence but shall not be editable or applied to new checkout.

**US-18 Transactional Stock Deduction**
- When an order is placed, the system shall deduct stock inside a single database transaction using SELECT … FOR UPDATE.
- If any product in a wholesaler's order has insufficient stock, the entire wholesaler order shall fail with a clear message; stock shall not be deducted for that wholesaler.

**US-19 Order Items Snapshot**
- The system shall copy product name, unit_label, quantity, and unit_price into order_items at placement, so price changes never alter historical orders.

**US-20 Order Numbering**
- The system shall assign a human-friendly order number in the format FS-YYYYMMDD-NNNN.

**US-21 Order Status Workflow**
- Canonical statuses shall be `pending_payment`, `confirmed`, `processing`, `ready_for_fulfilment`, `completed`, `issue_reported` and `cancelled`.
- The system shall enforce transitions in `OrderService` only: settlement confirms paid orders; the owning wholesaler processes and readies its own fulfilments; the owning retailer confirms receipt or reports an issue; administrators resolve issues and exceptional cancellations with reasons and payment/refund evidence.
- The system shall require verified paid or partially refunded status before fulfilment, receipt confirmation or issue reporting.
- Paid orders shall not be cancelled until the authorised refund process has completed, and cancellation shall restore stock exactly once.
- The system shall log every change in `order_status_history`.
- Legacy `placed`, `packed`, `picked_up`, `out_for_delivery`, `delivery_failed` and `delivered` statuses shall remain readable and use only the documented compatibility transitions.

**US-22 Grouped Order List and Detail**
- When a shop user views orders, the system shall count and display each `checkout_group` as one main order and show only that shop's groups.
- The order detail page shall show every fulfilment, supplier, item, payment allocation, individual status and the combined status-history timeline.
- The main-order status shall be derived from its fulfilments: an active issue takes precedence, all-cancelled groups are cancelled, and completion requires every fulfilment to be completed or cancelled with refunds fully resolved.

**US-23 Printable Invoice**
- The system shall render a print-friendly invoice page with print CSS, showing all amounts in GHS with two decimal places.

**US-24 Reorder**
- When a shop user clicks Reorder on a past order, the system shall add items to the cart at current prices and report items that are unavailable or quantity-reduced.

---

### Epic 5: Paystack Payments

**US-25 Paystack-Only Checkout**
- When a verified shop user confirms checkout, the system shall create Paystack fulfilments with `status='pending_payment'` and offer no other payment method.
- The system shall create one Paystack transaction per checkout group, using the exact group total in integer pesewa minor units and currency `GHS`.
- The system shall redirect the shop user to the HTTPS Paystack authorization URL returned by the provider.

**US-26 Verified Settlement**
- When Paystack returns a successful callback or signed `charge.success` webhook, the system shall independently verify the transaction with Paystack.
- The system shall require the provider reference, amount, currency, customer email and checkout-group metadata to match the stored transaction before marking orders paid.
- When verification succeeds, the system shall atomically mark the transaction successful, mark every non-cancelled Paystack fulfilment in the checkout group paid, and move eligible `pending_payment` and legacy `placed` rows to `confirmed`.
- When the same callback or webhook is processed again, the system shall not duplicate settlement, status history, audit or notification effects.

**US-27 Webhook Authentication**
- The system shall compute HMAC-SHA512 over the raw webhook request body using the Paystack secret key and compare it with `X-Paystack-Signature` using `hash_equals`.
- The system shall reject missing, malformed or invalid signatures with HTTP 401 and shall not mutate payment records.

**US-28 Pending Payment Controls**
- While a Paystack transaction is initializing or pending, the system shall block cancellation and fulfilment of the related orders.
- When Paystack reports failed, abandoned or cancelled, the system shall record that distinct terminal state and allow an eligible retailer to retry from the order page; a reversed successful transaction shall mark the related paid orders refunded and shall not settle again.
- When Paystack reports a reversal before local settlement, the system shall record the transaction as reversed, mark affected unpaid orders failed, and avoid recording commission or treating the payment as successful.

**US-29 Legacy Payment Records**
- The system shall retain legacy mobile-money, cash and credit records as read-only historical and audit evidence.
- The system shall not offer those methods for a new checkout, manual submission/verification, cash collection or alternative refunds, and shall not introduce credit facilities.

---

### Epic 6: Fulfilment & Order Issues

**US-31 Wholesaler Fulfilment**
- When a verified wholesaler opens its order queue, the system shall show only fulfilments belonging to that wholesaler, including retailer contact/location details for external transportation coordination.
- The wholesaler shall be able to move eligible paid rows through `confirmed → processing → ready_for_fulfilment` and cancel only when payment rules permit.
- The wholesaler shall not complete orders, resolve issues, record refunds or access another wholesaler's rows.

**US-32 Retailer Receipt and Issue Reporting**
- When the owning verified retailer opens a paid `ready_for_fulfilment` fulfilment, the system shall allow receipt confirmation or item-level issue reporting; legacy `delivered` rows shall remain supported without a rider.
- Receipt confirmation shall create one order receipt and exact item receipts, transition the fulfilment to `completed`, set `delivered_at`, notify the wholesaler and remain idempotent.
- Issue reporting shall record the selected items and transition the new fulfilment to `issue_reported`.

---

### Epic 7: Wholesaler Management

**US-33 Product CRUD**
- A wholesaler user shall be able to create, read, update, and deactivate their own products.
- Image upload shall accept JPEG/PNG/WebP only, max 1 MB, verified by MIME, stored with a random filename.
- A price change shall write a price_history row.

**US-34 Delivery Zone Retirement**
- The system shall provide no active delivery-zone CRUD page, route or wholesaler control.
- Legacy delivery-zone rows shall remain stored and readable only as historical evidence; they shall not affect new catalogue or checkout behavior.

**US-35 Order Management**
- A wholesaler user shall see and progress only orders for that wholesaler through the permitted preparation statuses.
- A wholesaler shall not assign riders, complete orders, resolve issues or record refunds.

**US-36 Payment Verification**
- Legacy mobile-money, cash and credit records shall remain readable but shall not expose submission, verification or collection actions.
- New Paystack orders shall be settled only by server-side provider verification; manual payment entry points shall not exist.

**US-37 Rider Retirement**
- The system shall provide no rider registration, account-management, dashboard, assignment, availability, heartbeat, proof-upload or delivery-tracking workflow.
- Existing rider accounts and history shall remain stored but shall not authenticate, retain a session or access any route.

---

### Epic 8: Admin

**US-38 Wholesaler/Shop Verification**
- An admin shall be able to verify or suspend wholesalers and shops.

**US-39 Location and Category Management**
- An admin shall be able to add and edit locations (state/town/area) and categories.

**US-40 Settings Management**
- An admin shall be able to update business contact details and view secret-free Paystack configuration status. Commission is fixed at 5% of product subtotals and shall not be user-editable.
- Paystack keys shall remain in environment-managed configuration; the system shall not expose exchange-rate, credit-term or alternative-payment settings.

**US-41 Payouts**
- An admin shall be able to generate a payout record for a date range (gross, commission, net) and mark it paid.
- Full and partial refunds shall reverse proportional commission, reduce generated payouts and create immutable adjustment records for paid payouts.

**US-42 Order Issues**
- A verified retailer shall be able to report an issue for selected items on its own paid `ready_for_fulfilment` or legacy `delivered` fulfilment; unresolved issues shall apply only to those selected items.
- An admin shall be able to mark an issue under review and resolve it as receipt confirmed, replacement received, refunded, cancelled or dismissed with mandatory notes and audit history.
- Receipt-confirming resolutions shall create item receipt provenance. Refund approval shall not itself claim that a Paystack refund was executed.

**US-43 Audit Log**
- An admin shall be able to view the audit log with filters by action, user, and date range.

**US-44 Reports**
- An admin shall be able to view platform-wide reports with date ranges: GMV, orders, commission, top wholesalers and orders by state.
- Verified GMV and commission shall include non-cancelled paid or partially refunded orders at every fulfilment stage, with refunded product value and commission reversed.
- The fixed 5% commission shall be withheld from wholesaler proceeds; it shall not be added to the retailer's checkout amount. Wholesaler net product earnings are the remaining 95% before payout.
- Reports shall distinguish commission accrued from wholesaler payouts generated and payouts marked paid. A successful Paystack verification is not evidence that Paystack has settled funds to the platform.

---

### Epic 9: Notifications

**US-45 In-App Notifications**
- The system shall create idempotent notification records for key events (order placed, status change, Paystack settlement/terminal states, receipt confirmation and order issues).
- The system shall not create rider or assignment notifications, and active notification lists shall filter retired rider/assignment events while preserving their historical rows.
- A user shall see an unread count and be able to mark notifications read.

---

### Epic 10: Security (Cross-Cutting)

**US-47 CSRF Protection**
- Every state-changing POST form shall include a CSRF token verified with hash_equals.

**US-48 Output Escaping**
- All user-supplied data rendered in HTML shall be passed through the h() escaping helper.

**US-49 IDOR Prevention**
- Every controller action that accesses an entity (order, product, shop, etc.) shall verify the current user has ownership or admin rights.

**US-50 Session Security**
- The system shall enforce idle timeout (30 min) and absolute timeout (8 h), using httponly, SameSite=Lax cookies.

**US-51 CSV Export**
- An admin or wholesaler shall be able to export scoped order and top-product revenue data as CSV, with amounts labelled in GHS.

**US-52 Active Role and Route Boundaries**
- The system shall allow only `shop`, `wholesaler` and `admin` accounts to authenticate, retain a session or access protected routes.
- Retired rider, delivery-proof, rider-management and delivery-zone routes shall return 404 for every method.

**US-53 Historical Data Retention**
- The system shall preserve legacy rider accounts, assignments, proofs, notifications, delivery zones and old order statuses without exposing them in active workflows or destructively rewriting them.
- Routine upgrades shall not delete or backfill rider records, and the runtime database account shall remain CRUD-only.
