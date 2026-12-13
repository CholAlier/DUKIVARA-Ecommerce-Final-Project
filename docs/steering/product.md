# DUKIVARA — Product Steering

## What DUKIVARA Is
DUKIVARA is a web-based B2B wholesale ordering platform.
Small retailers (shops, kiosks, restaurants, small hotels) order stock online from
registered wholesalers and pay through Paystack. Transportation, collection, pickup
and physical delivery are coordinated directly with the supplier outside DUKIVARA.

**Tagline:** Keep your shelves full.

## Who Uses It

| Role       | Who                                               | Core Need                                     |
|------------|---------------------------------------------------|-----------------------------------------------|
| shop       | Retailer/kiosk/restaurant/hotel owner or staff    | Order stock without leaving the shop          |
| wholesaler | Wholesaler owner or staff                         | Reach more customers, manage fulfilments      |
| admin      | Platform owner (super admin)                      | Run the platform, earn commission              |

Legacy `rider` rows remain stored for history but are not an active role. They cannot
authenticate, retain a session or access any route.

## Business Rules Summary

### Registration & Verification
- Shops self-register; start pending; cannot checkout until admin verifies.
- Wholesalers created by admin or apply for approval; pending/suspended = hidden catalogue.

### Catalogue
- Shop sees active products from verified wholesalers; saved location is contact information for external coordination, not a delivery-zone filter.
- Search, filter by category/wholesaler, sort by price; show stock status.

### Cart & Checkout
- Cart is DB-persisted, grouped by wholesaler.
- Checkout creates one fulfilment row per wholesaler under one main `checkout_group` order.
- New fulfilments use `pending_payment` and `delivery_fee=0.00`; no delivery zone, date, slot or fee is selected.
- Contact and location details remain available for direct supplier coordination.
- Stock is deducted in a transaction with SELECT … FOR UPDATE; if any item is short, the whole wholesaler fulfilment fails.
- `order_items` snapshots price and name, so old invoices never change.

### Reorder
- Reorder copies items to cart at current prices; reports unavailable/reduced items.

### Payment Method
- **Paystack only:** new checkout creates one hosted Paystack transaction for the checkout group.
- The server verifies reference, amount, currency, customer email and checkout-group metadata before marking the group's orders paid.
- Callback and signed webhook settlement are idempotent; pending payments block cancellation and fulfilment.
- Legacy mobile-money, cash and credit records remain readable as historical evidence only; no manual submission, verification, cash collection or alternative refund action is available.

### No Credit
- DUKIVARA does not offer credit facilities, loans, borrowing, buy-now-pay-later services,
  customer credit accounts or any credit-based purchasing. Every new order must be settled
  through Paystack and server-side provider verification.
- Do not introduce lending, borrowing or credit functionality in future updates.

### Commission & Payouts
- Commission is fixed at 5% of product subtotals; delivery fees are excluded and the rate is not user-editable.
- Checkout allocation rounds once across the checkout group and reconciles every wholesaler amount in minor units.
- Verified settlement records immutable accruals. Full and partial refunds reverse proportional product value and commission.
- Generated payouts are reduced in place; paid payouts receive immutable adjustment records. Completed and legacy delivered paid or partially refunded fulfilments remain payout-eligible.

### Order Workflow
- Canonical statuses are `pending_payment`, `confirmed`, `processing`, `ready_for_fulfilment`, `completed`, `issue_reported` and `cancelled`.
- Paystack settlement moves eligible `pending_payment` and legacy `placed` fulfilments to `confirmed`.
- Wholesalers progress only their own rows through `confirmed → processing → ready_for_fulfilment` and may cancel when payment rules permit.
- Retailers confirm receipt or report an issue only on their own paid `ready_for_fulfilment` fulfilments; administrators resolve issues and exceptional cancellations with evidence and reasons.
- The retailer's main order is derived from all fulfilments in the checkout group. An active issue takes precedence; completion requires every fulfilment to be completed or cancelled with refunds fully resolved.
- Legacy statuses and rider history remain readable. New writes never create rider assignments, delivery proofs or tracking events.

### Delivery Receipts & Order Issues
- Only the owning verified retailer can confirm receipt after a fulfilment is ready; legacy `delivered` rows remain supported without a rider.
- Confirmation creates an order-level record and an exact receipt for every order item.
- Retailers can dispute selected ready or legacy delivered items. Open or under-review issues apply only to those items.
- Administrators mark issues under review and resolve them as receipt confirmed, replacement received, refunded, cancelled or dismissed. Receipt-confirming resolutions create item receipt provenance; refund approval does not itself execute a Paystack refund.

## Currency & Locale
- Prices are stored in GHS as `DECIMAL(14,2)` and displayed as `GHS 250.00`.
- Paystack receives integer pesewa minor units; no exchange-rate conversion is performed.
- Time zone: `Africa/Accra` (GMT / UTC+0) in PHP, with MySQL sessions set to `+00:00`.
- New retailer phone numbers normalised to +233XXXXXXXXX format; legacy +211 numbers remain readable.
