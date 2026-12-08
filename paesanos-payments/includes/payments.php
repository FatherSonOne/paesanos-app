<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

function stripe_hook(\WP_REST_Request $req) {
    try {
        if (mode() === 'preview' || !cfg('STRIPE_WEBHOOK_SECRET') || !cfg('LINK_ID') || !cfg('ACCOUNT_ID')) {
            return new \WP_Error('configuration', 'Payment endpoint is not configured.', ['status' => 503]);
        }
        sdk();
        $event = \Stripe\Webhook::constructEvent(
            $req->get_body(), $req->get_header('stripe-signature'), cfg('STRIPE_WEBHOOK_SECRET')
        );
        $types = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed'];
        $live = mode() === 'live';
        if (!in_array($event->type, $types, true) || $event->livemode !== $live ||
            (isset($event->account) && $event->account !== cfg('ACCOUNT_ID')) ||
            !in_array($event->data->object->payment_link, accepted_links(), true)) {
            return rest_ensure_response(['received' => true]);
        }
        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare('SELECT event_id FROM ' . table('events') . ' WHERE event_id=%s', $event->id))) {
            return rest_ensure_response(['received' => true]);
        }
        $api = new \Stripe\StripeClient(cfg('STRIPE_KEY'));
        // Bind the configured direct-account key to the restaurant's immutable acct_ ID.
        if ($api->accounts->retrieve()->id !== cfg('ACCOUNT_ID')) {
            throw new \RuntimeException('Account configuration mismatch.');
        }
        $session = $api->checkout->sessions->retrieve($event->data->object->id)->toArray();
        if ($session['livemode'] === $live && in_array($session['payment_link'], accepted_links(), true)) {
            apply_session($event->id, $event->type, $session);
        }
        return rest_ensure_response(['received' => true]);
    } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $e) {
        return new \WP_Error('signature', 'Invalid Stripe event.', ['status' => 400]);
    } catch (\Throwable $e) {
        return new \WP_Error('unavailable', 'Payment processing must be retried.', ['status' => 503]);
    }
}
function accepted_links(): array {
    return array_values(array_filter([cfg('LINK_ID'), trial_ready() ? trial_cfg('TRIAL_LINK_ID') : '']));
}
function apply_session(string $event_id, string $type, array $s): void {
    global $wpdb;
    atomic(function () use ($wpdb, $event_id, $type, $s) {
        if (!checked($wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . table('events') . ' (event_id) VALUES (%s)', $event_id)))) {
            return;
        }
        $ref = (string) ($s['client_reference_id'] ?? '');
        $row = preg_match('/^[0-9a-f]{32}$/D', $ref) ? booking($ref, true) : null;
        $valid = $row && $row['environment'] === mode();
        $issue = '';
        [$details, $problems] = checkout_details($s['custom_fields'] ?? []);
        $sessions = table('sessions');
        $former = $wpdb->get_row($wpdb->prepare("SELECT issue FROM $sessions WHERE session_id=%s FOR UPDATE", $s['id']), ARRAY_A);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Could not read payment session.');
        }
        if (!$valid) {
            $issue = 'Missing or unknown booking reference';
        } elseif ($s['mode'] !== 'payment' || $s['currency'] !== 'usd' || $s['amount_total'] !== fee_cents($row) ||
            $s['payment_link'] !== link_id_for($row)) {
            $issue = 'Unexpected checkout link, mode, currency or amount';
        } elseif ($s['payment_status'] === 'paid' && $s['status'] === 'complete') {
            if ($row['paid_session'] && $row['paid_session'] !== $s['id']) {
                $issue = 'Second payment for this booking. Review in Stripe.';
            } elseif (!$row['paid_session']) {
                [$merged, $review] = reconcile($row, $details, $problems);
                // A payment on an archived request brings it back into the list.
                $changes = $merged + ['payment' => 'paid', 'paid_session' => $s['id'], 'review' => $review, 'archived_at' => null];
                checked($wpdb->update(table('bookings'), $changes, ['ref' => $ref]));
                if ($review === '') {
                    enqueue(array_replace($row, $changes), 'confirmation');
                }
            }
        } elseif ($type === 'checkout.session.async_payment_failed' || ($former['issue'] ?? '') === 'Delayed payment failed') {
            $issue = 'Delayed payment failed';
            if (!$row['paid_session']) {
                checked($wpdb->update(table('bookings'), ['payment' => 'awaiting'], ['ref' => $ref]));
            }
        } elseif ($s['payment_status'] === 'unpaid') {
            if (!$row['paid_session']) {
                checked($wpdb->update(table('bookings'), ['payment' => 'processing'], ['ref' => $ref]));
            }
        } else {
            $issue = 'Unexpected checkout payment status';
        }
        $values = [
            'environment' => mode(), 'intent_id' => $s['payment_intent'] ?? '', 'amount' => (int) ($s['amount_total'] ?? 0),
            'currency' => (string) ($s['currency'] ?? ''), 'fields' => wp_json_encode($details),
            'issue' => $issue, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($former) {
            if ($former['issue'] !== $issue) {
                $values['reviewed_by'] = null;
            }
            checked($wpdb->update($sessions, $values, ['session_id' => $s['id']]));
        } else {
            // An arbitrary URL parameter may contain personal information. Retain only app references.
            checked($wpdb->insert($sessions, $values + ['ref' => $valid ? $ref : '', 'session_id' => $s['id']]));
        }
    });
}
