# Paesano’s reservation payments

A staff-only WordPress plugin for Paesano’s Italian. Guest mail comes from `reservations@paesanositalian.com` and replies go to **frankie@paesanositalian.com**. The default local mode captures emails and uses a deliberately inactive checkout URL.

## Run locally on Windows

Install Docker Desktop with Linux containers. From PowerShell in `C:\Dev\paesanos-app`, run:

```powershell
docker compose run --rm dependencies install --no-dev --prefer-dist
docker compose up -d
```

Open [local WordPress](http://localhost:8090), finish the local WordPress setup and sign in with the administrator you create. Under **Plugins**, activate **Paesano’s Reservation Payments**. Open **Reservation payments**, enter a sample email, choose **Send payment link**, and expand **Read email** in the request row. WordPress **Users** can assign the **Reservation staff** role to named staff accounts. Use an MFA plugin or identity provider to enforce MFA for staff and administrators on a hosted site.

To run the integration suite from PowerShell, use the following command. It creates a temporary WordPress installation under its own database table prefix, exercises the plugin with local fixtures, and removes those test tables on exit. Stripe and email HTTP requests are intercepted.

```powershell
cmd /c "docker compose exec -T wordpress php < tests/integration.php"
```

Use `docker compose stop` to stop the local site and keep its data.

## Staff workflow

Staff agree the date, time and headcount with the guest and record them in the reservation book. The book is authoritative. In WordPress, a staff member enters the customer email and selects **Send payment link**. Date, local seating time and party size are optional. Each deliberate new request receives a unique random reference, including repeat bookings by the same guest. Guard against double submissions.

Use individual staff accounts with MFA and a dedicated permission. Show payment status separately from request and confirmation email delivery. Group conflicts, duplicate payments and mail failures under **Needs attention**. Staff resolve discrepancies against the book before releasing a held confirmation.

## Payment and delivery

Use the PAESANOS INC Large Party Reservation Deposit link, https://buy.stripe.com/dRm6oJ8V1618cyn11s7N600, with only the opaque client_reference_id query parameter. Use the personalized URL in both the button and the plain-text fallback. Send both guest emails to the address originally entered by staff.

Use the Stripe PHP SDK to verify the raw webhook signature and retrieve the Checkout Session with account-specific credentials. Require the configured environment and Payment Link ID, known reference, payment mode, paid payment status and a total of exactly 5000 USD cents. On checkout.session.completed with an unpaid delayed method, wait for checkout.session.async_payment_succeeded and verify again. Flag asynchronous failure. Handle stale events without downgrading a paid request. Ignore unrelated links and route unmatched reservation payments to staff review.

Normalize comparable staff and checkout fields to restaurant local time (America/New_York). Use an unambiguous checkout value to fill a missing date or time. Hold the confirmation for conflicts or ambiguous checkout details. Leave card entry and the existing no-show authorization with Stripe.

## No-show charges

After the reservation, staff compare the reservation book with who arrived, open the paid booking on **Reservation payments**, choose **Charge no-shows** and enter the number of missing guests. The plugin charges $20 per missing guest, up to the recorded party size, to the card saved at checkout. Each booking allows one charge. A declined card or a bank that needs the guest's approval is shown under **Needs attention**, and staff contact the guest. When Stripe doesn't confirm the result, **Retry the same charge** repeats the original request with the same idempotency key, so it can't charge twice.

The charge needs the Payment Link to save the card for off-session use (`payment_intent_data.setup_future_usage = off_session`). Without that, the plugin refuses and charges nothing. The $50 booking fee is kept separately from the dinner bill and isn't refunded or applied.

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

## Environment configuration for a future staging test

The plugin reads these constants from the environment-specific WordPress configuration, outside the plugin and Git. Confirm the PAESANOS INC account ID, Payment Link ID, checkout custom-field keys and no-show authorization in Stripe before configuring staging. Use separate databases, credentials and endpoint secrets for staging and production.

| Constant | Purpose |
| --- | --- |
| `PAESANOS_MODE` | Defaults to `preview`. Use `test` on staging. Production uses `live` and the existing production URL. |
| `PAESANOS_TEST_LINK` | Full test-mode Stripe Payment Link URL. |
| `PAESANOS_ACCOUNT_ID`, `PAESANOS_LINK_ID` | The restaurant’s `acct_…` and the environment’s `plink_…`. |
| `PAESANOS_STRIPE_KEY`, `PAESANOS_STRIPE_WEBHOOK_SECRET` | Environment-specific server key with account and Checkout Session read access and PaymentIntents write access for no-show charges, and endpoint signing secret. |
| `PAESANOS_TRIAL_LINK`, `PAESANOS_TRIAL_LINK_ID` | Optional. A separate $1 Payment Link (full URL and `plink_…`) with the same checkout fields and card saving. When both are set, **Send $1 test to Frankie** emails a real $1 checkout to frankie@paesanositalian.com only. Test bookings are marked **$1 TEST**, accept only $1 on that link, and charge $1 per no-show guest. |
| `PAESANOS_FIELD_MAP` | PHP array mapping verified checkout keys to `book_date`, `book_time`, `party_size`, or `ignore`. Unmapped populated fields hold confirmation for review. Use separate fields for direct mapping. Ambiguous free-text entries require review against the book. |
| `PAESANOS_SEND_EMAIL` | Defaults to boolean false. With sending off, email is captured for preview. Captured messages stay previews if sending is later enabled. |
| `PAESANOS_RESEND_KEY`, `PAESANOS_RESEND_WEBHOOK_SECRET` | Resend API key and signing secret for delivery events. Authenticate the sender domain before enabling outbound email. |
| `PAESANOS_TEST_RECIPIENTS` | PHP array of staff-controlled test recipient addresses allowed to receive staging mail. |

The Stripe endpoint is `/wp-json/paesanos/v1/stripe`. Subscribe to `checkout.session.completed`, `checkout.session.async_payment_succeeded` and `checkout.session.async_payment_failed`. The Resend endpoint is `/wp-json/paesanos/v1/delivery` for `email.delivered`, `email.bounced`, `email.failed` and `email.suppressed`, plus `email.opened` and `email.clicked` to show when a guest opened the email or clicked the Pay button (turn on open and click tracking for the sending domain in Resend; opens are approximate because Apple Mail and inbox scanners load the tracking image themselves). With plain WordPress permalinks, use `/?rest_route=/paesanos/v1/stripe` and `/?rest_route=/paesanos/v1/delivery`. Configure the host to run due WordPress cron events every minute independently of site traffic. **Sent** records provider acceptance, **Delivered** records the signed delivery callback.

For the first staging checkout, use the actual personalized test link from a captured email, a Stripe test payment method, and the isolated staging webhook. Inspect the request and confirmation before enabling any outbound email. The offline tests exercise signed event handling with simulated Stripe API responses and email delivery.
