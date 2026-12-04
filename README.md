# Paesano’s reservation payments

Planning repository for a staff-only WordPress plugin on the restaurant’s existing WP Engine site. Intended Windows checkout path is `C:\Dev\paesanos-app`. Application implementation and service changes await owner approval.

## Staff workflow

Staff agree the date, time and headcount with the guest and record them in the reservation book. The book is authoritative. In WordPress, a staff member enters the customer email and selects **Send payment link**. Date, local seating time and party size are optional. Each deliberate new request receives a unique random reference, including repeat bookings by the same guest. Guard against double submissions.

Use individual staff accounts with MFA and a dedicated permission. Show payment status separately from request and confirmation email delivery. Group conflicts, duplicate payments and mail failures under **Needs attention**. Staff resolve discrepancies against the book before releasing a held confirmation.

## Payment and delivery

Use the PAESANOS INC Large Party Reservation Deposit link, https://buy.stripe.com/dRm6oJ8V1618cyn11s7N600, with only the opaque client_reference_id query parameter. Use the personalized URL in both the button and the plain-text fallback. Send both guest emails to the address originally entered by staff.

Use the Stripe PHP SDK to verify the raw webhook signature and retrieve the Checkout Session with account-specific credentials. Require the configured environment and Payment Link ID, known reference, payment mode, paid payment status and a total of exactly 5000 USD cents. On checkout.session.completed with an unpaid delayed method, wait for checkout.session.async_payment_succeeded and verify again. Flag asynchronous failure. Handle stale events without downgrading a paid request. Ignore unrelated links and route unmatched reservation payments to staff review.

Normalize comparable staff and checkout fields to restaurant local time (America/New_York). Use an unambiguous checkout value to fill a missing date or time. Hold the confirmation for conflicts or ambiguous checkout details. Leave card entry and the existing no-show authorization with Stripe. Staff handle any later no-show charges manually.

Use MySQL transactions and unique keys for event IDs, Checkout Session IDs and the automatic confirmation job per booking. Flag a second paid session against the same booking for review. A scheduled worker sends queued mail with a stable provider idempotency key. Retry transient failures inside the provider’s deduplication window. Reconcile uncertain sends outside that window before resending. Record bounces separately from payment state.

## Guest email copy

Reuse the HTML in the December 3 payment-request email, its black-and-white layout and its white logo. Include the optional booking detail line only when at least one value exists. Render each present value independently.

**Subject — Complete your reservation at Paesano’s Italian**

Thank you for arranging your reservation with us. Please pay the $50 booking fee using the secure button below. We’ll email you a confirmation once we’ve verified your payment.

**Pay $50 Booking Fee**

Paesano’s keeps the $50 booking fee separately from your dinner bill. At checkout, you’ll authorize Paesano’s to charge an additional $20 after the reservation for each guest in your confirmed party who does not show.

If you have a question or need to change your headcount, please reply to this email.

Thank you,  
Paesano’s Italian

**Subject — Your reservation at Paesano’s Italian is confirmed**

Your reservation is confirmed. We received your $50 booking fee. We look forward to welcoming you!

Paesano’s keeps the $50 booking fee separately from your dinner bill. As authorized at checkout, after the reservation Paesano’s may charge an additional $20 for each guest in your confirmed party who does not show.

If you have a question or need to change your headcount, please reply to this email.

Thank you,  
Paesano’s Italian

## Minimum records

- Booking reference, original recipient, optional staff and relevant checkout details, staff identity and timestamps.
- Payment and event identifiers, amount, currency, reconciliation status, review reason and resolution.
- Request and confirmation email status, provider message ID, idempotency key, attempts, timestamps and last error.

## Staging acceptance

Use an isolated staging database, test-mode counterpart of the Payment Link, separate webhook secret, and sandbox mail or a staff-controlled inbox.

| Exercise | Expected outcome |
| --- | --- |
| Email-only request paid through the actual test checkout | One $50 confirmation, coherent copy, no empty details |
| Two bookings for one email, paid out of order with a different payer email | Each payment matches its reference and each confirmation reaches the original staff-entered address |
| Delayed success or failure | No early email, one confirmation on success, actionable status on failure |
| Replayed and concurrent webhooks | One automatic confirmation job |
| Two distinct payments for one booking | Both payments traceable, second flagged, one confirmation |
| Checkout fills missing details or disagrees with staff | Clear values included, conflicts held until staff resolve |
| Mail rejection, acceptance timeout or bounce | Paid status preserved, safe retry or provider reconciliation |
| Wrong link, amount, currency, mode, unknown reference or invalid signature | No automatic confirmation |

Before implementation, confirm staging access, the monitored reply inbox, existing mail provider, and the PAESANOS INC Payment Link ID, custom fields and authorization wording. Proposed sender is reservations@paesanositalian.com with domain authentication. Proposed Reply-To is the published restaurant inbox, paesanositalian@bellsouth.net, pending staff confirmation.
