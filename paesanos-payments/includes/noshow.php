<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

function no_show_charge(string $ref): ?array {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('charges') . ' WHERE ref=%s', $ref), ARRAY_A);
    if ($wpdb->last_error) {
        throw new \RuntimeException('Could not read no-show charge.');
    }
    return $row;
}
function max_no_show_guests(array $booking): int {
    return $booking['party_size'] !== '' ? (int) $booking['party_size'] : 99;
}
// Charges the no-show amount per missing guest to the card saved at checkout. One charge per booking.
function charge_no_show(string $ref, int $guests, int $staff): array {
    global $wpdb;
    if (mode() === 'preview') {
        throw new \RuntimeException('No-show charges need Stripe test or live mode. Nothing was charged.');
    }
    require_payment_configuration();
    $booking = preg_match('/^[a-f0-9]{32}$/D', $ref) ? booking($ref) : null;
    if (!$booking || $booking['environment'] !== mode() || $booking['payment'] !== 'paid' || !$booking['paid_session']) {
        throw new \InvalidArgumentException('Only a paid booking can be charged for no-shows. Nothing was charged.');
    }
    $prior = no_show_charge($ref);
    if ($prior && $prior['status'] !== 'uncertain') {
        throw new \InvalidArgumentException('This booking already has a no-show charge attempt. Check Stripe. Nothing was charged.');
    }
    // A retry after an unconfirmed attempt repeats the original request, so Stripe's idempotency key prevents a second charge.
    $guests = $prior ? (int) $prior['guests'] : $guests;
    if ($guests < 1 || $guests > max_no_show_guests($booking)) {
        throw new \InvalidArgumentException('Enter between 1 and ' . max_no_show_guests($booking) . ' missing guests. Nothing was charged.');
    }
    $intent_id = $wpdb->get_var($wpdb->prepare('SELECT intent_id FROM ' . table('sessions') . ' WHERE session_id=%s', $booking['paid_session']));
    if (!$intent_id) {
        throw new \RuntimeException('The booking fee payment record is missing. Charge in Stripe instead. Nothing was charged.');
    }
    $api = new \Stripe\StripeClient(cfg('STRIPE_KEY'));
    if ($api->accounts->retrieve()->id !== cfg('ACCOUNT_ID')) {
        throw new \RuntimeException('Account configuration mismatch. Nothing was charged.');
    }
    $deposit = $api->paymentIntents->retrieve($intent_id);
    if ($deposit->status !== 'succeeded' || !$deposit->customer || !$deposit->payment_method || $deposit->setup_future_usage !== 'off_session') {
        throw new \RuntimeException('The guest’s card was not saved for later charges at checkout. Nothing was charged.');
    }
    $amount = $guests * no_show_cents($booking);
    if (!$prior) {
        $claimed = checked($wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . table('charges') . ' (ref,environment,guests,amount,status,created_by,created_at) VALUES (%s,%s,%d,%d,%s,%d,UTC_TIMESTAMP())',
            $ref, mode(), $guests, $amount, 'uncertain', $staff
        )));
        if ($claimed !== 1) {
            throw new \InvalidArgumentException('Another staff member just started this charge. Refresh the page. Nothing new was charged.');
        }
    }
    $result = ['status' => 'uncertain', 'error' => 'Stripe did not confirm the charge. Retry, or check Stripe first.', 'intent_id' => ''];
    try {
        $charge = $api->paymentIntents->create([
            'amount' => $amount, 'currency' => 'usd', 'customer' => $deposit->customer, 'payment_method' => $deposit->payment_method,
            'off_session' => true, 'confirm' => true,
            'description' => 'Paesano’s no-show charge: ' . $guests . ($guests === 1 ? ' guest' : ' guests'),
            'metadata' => ['booking' => $ref, 'no_show_guests' => (string) $guests],
        ], ['idempotency_key' => 'paesanos/no-show/' . $ref]);
        if ($charge->status === 'succeeded') {
            $result = ['status' => 'charged', 'error' => '', 'intent_id' => $charge->id];
        } elseif ($charge->status === 'processing') {
            $result = ['status' => 'charged', 'error' => 'Stripe is still processing this charge.', 'intent_id' => $charge->id];
        } else {
            $result = ['status' => 'failed', 'error' => 'The bank needs the guest to approve this charge. Contact the guest.', 'intent_id' => $charge->id];
        }
    } catch (\Stripe\Exception\CardException $e) {
        $result = ['status' => 'failed', 'error' => 'Card declined: ' . $e->getMessage(), 'intent_id' => (string) ($e->getError()->payment_intent->id ?? '')];
    } catch (\Stripe\Exception\InvalidRequestException $e) {
        $result = ['status' => 'failed', 'error' => 'Stripe refused the charge: ' . $e->getMessage(), 'intent_id' => ''];
    } catch (\Stripe\Exception\PermissionException | \Stripe\Exception\AuthenticationException $e) {
        // Stripe rejects these before processing, so nothing was charged.
        $result = ['status' => 'failed', 'error' => 'The site’s Stripe key isn’t allowed to create charges. Nothing was charged. Give the key PaymentIntents write access.', 'intent_id' => ''];
    } catch (\Stripe\Exception\ApiErrorException $e) {
        // Connection, rate-limit and server errors leave the outcome unknown.
    }
    checked($wpdb->update(table('charges'), $result + ['updated_at' => gmdate('Y-m-d H:i:s')], ['ref' => $ref]));
    return no_show_charge($ref);
}
function display_no_show(array $booking): void {
    if ($booking['payment'] !== 'paid' || mode() === 'preview') {
        return;
    }
    $charge = no_show_charge($booking['ref']);
    if ($charge) {
        $labels = ['charged' => 'No-show charged', 'failed' => 'No-show charge failed', 'uncertain' => 'No-show charge unconfirmed'];
        echo '<p><strong>' . esc_html($labels[$charge['status']] ?? $charge['status']) . '</strong><br>' . esc_html(dollars((int) $charge['amount'])) .
            ' for ' . esc_html($charge['guests']) . ' missing ' . ($charge['guests'] == 1 ? 'guest' : 'guests');
        if ($charge['error']) {
            echo '<br>' . esc_html($charge['error']);
        }
        if ($charge['intent_id']) {
            echo '<br><small>Stripe payment ' . esc_html($charge['intent_id']) . '</small>';
        }
        echo '</p>';
        if ($charge['status'] === 'uncertain') {
            begin_action('no_show', $booking['ref']);
            echo '<input type="hidden" name="guests" value="' . esc_attr($charge['guests']) . '"><button class="button">Retry the same charge</button></form>';
        }
        return;
    }
    begin_action('no_show', $booking['ref']);
    $max = max_no_show_guests($booking);
    echo '<details><summary>Charge no-shows</summary><p>Check the reservation book first. Charges ' . esc_html(dollars(no_show_cents($booking))) . ' for each missing guest to the card saved at checkout. Each booking can be charged once.</p>
        <label>Guests who didn’t show <input type="number" name="guests" min="1" max="' . esc_attr($max) . '" required></label>
        <button class="button" onclick="return confirm(\'Charge ' . esc_js(dollars(no_show_cents($booking))) . ' for each missing guest to the guest’s saved card?\')">Charge</button></details></form>';
}
