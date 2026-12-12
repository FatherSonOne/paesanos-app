<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

function email_payload(array $row, string $kind): array {
    $request = $kind === 'request';
    $fee = dollars(fee_cents($row));
    $per = dollars(no_show_cents($row));
    $button = 'Pay ' . $fee . ' Booking Fee';
    $heading = $request ? 'Complete your reservation' : 'Your reservation is confirmed';
    $subject = $request ? 'Complete your reservation at Paesano’s Italian' : 'Your reservation at Paesano’s Italian is confirmed';
    $intro = $request
        ? 'Thank you for arranging your reservation with us. Please pay the ' . $fee . ' booking fee using the secure button below. We’ll email you a confirmation once we’ve verified your payment.'
        : 'We received your ' . $fee . ' booking fee. We look forward to welcoming you!';
    $policy = 'Paesano’s keeps the ' . $fee . ' booking fee separately from your dinner bill. ' . ($request
        ? 'At checkout, you’ll authorize Paesano’s to charge an additional ' . $per . ' after the reservation for each guest in your confirmed party who does not show.'
        : 'As authorized at checkout, after the reservation Paesano’s may charge an additional ' . $per . ' for each guest in your confirmed party who does not show.');
    if (is_trial($row)) {
        $subject = '[$1 TEST] ' . $subject;
    }
    $parts = [];
    $zone = new \DateTimeZone('America/New_York');
    if ($row['book_date']) {
        $parts[] = (new \DateTimeImmutable($row['book_date'], $zone))->format('l, F j, Y');
    }
    if ($row['book_time']) {
        $parts[] = (new \DateTimeImmutable($row['book_time'], $zone))->format('g:i a') . ' Eastern';
    }
    if ($row['party_size']) {
        $parts[] = 'Party of ' . $row['party_size'];
    }
    $details = implode(' · ', $parts);
    $url = $request ? link_for($row) . '?client_reference_id=' . $row['ref'] : '';
    ob_start();
    include dirname(__DIR__) . '/templates/email.php';
    $html = ob_get_clean();
    $text = implode("\n\n", array_filter([$heading, $intro, $details, $request ? $button . ': ' . $url : '',
        $policy, 'If you have a question or need to change your headcount, please reply to this email.', 'Thank you, Paesano’s Italian']));
    return [
        'from' => SENDER, 'to' => [$row['recipient']], 'reply_to' => REPLY_TO,
        'subject' => $subject, 'html' => $html, 'text' => $text,
        'tags' => [['name' => 'booking', 'value' => $row['ref']], ['name' => 'kind', 'value' => $kind],
            ['name' => 'generation', 'value' => '1']],
    ];
}
function enqueue(array $row, string $kind): void {
    global $wpdb;
    $sql = 'INSERT INTO ' . table('mail') . ' (ref,kind,state,payload,next_try)
        VALUES (%s,%s,%s,%s,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id';
    $capture = !sending_enabled();
    checked($wpdb->query($wpdb->prepare($sql, $row['ref'], $kind, $capture ? 'preview' : 'queued',
        wp_json_encode(email_payload($row, $kind), JSON_THROW_ON_ERROR))));
}
function work_mail(): void {
    global $wpdb;
    if (!sending_enabled() || !cfg('RESEND_KEY')) {
        return;
    }
    $mail = table('mail');
    $book = table('bookings');
    $ids = $wpdb->get_col($wpdb->prepare("SELECT m.id FROM $mail m JOIN $book b ON b.ref=m.ref
        WHERE b.environment=%s AND m.state IN ('queued','sending') AND m.next_try <= UTC_TIMESTAMP()
        ORDER BY m.next_try, m.id LIMIT 10", mode()));
    foreach ($ids as $id) {
        send_job((int) $id);
    }
}
function send_job(int $id): void {
    global $wpdb;
    $mail = table('mail');
    $job = atomic(function () use ($wpdb, $mail, $id) {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $mail WHERE id=%d FOR UPDATE", $id), ARRAY_A);
        if (!$row || !in_array($row['state'], ['queued', 'sending'], true) || strtotime($row['next_try'] . ' UTC') > time()) {
            return null;
        }
        $booking = booking($row['ref']);
        if (!$booking || $booking['environment'] !== mode() || !sending_enabled()) {
            return null;
        }
        if ($row['kind'] === 'request' && $booking['payment'] === 'paid') {
            checked($wpdb->update($mail, ['state' => 'closed', 'last_error' => 'Payment already received.'], ['id' => $id]));
            return null;
        }
        if (mode() === 'test' && !in_array(strtolower($booking['recipient']), array_map('strtolower', cfg('TEST_RECIPIENTS', [])), true)) {
            checked($wpdb->update($mail, ['state' => 'failed', 'last_error' => 'Recipient is outside the test allowlist.'], ['id' => $id]));
            return null;
        }
        if ($row['first_try'] && strtotime($row['first_try'] . ' UTC') <= time() - 23 * HOUR_IN_SECONDS) {
            checked($wpdb->update($mail, ['state' => 'uncertain', 'last_error' => 'Verify acceptance in Resend before retry.'], ['id' => $id]));
            return null;
        }
        $row['attempts']++;
        checked($wpdb->update($mail, ['state' => 'sending', 'attempts' => $row['attempts'],
            'first_try' => $row['first_try'] ?: gmdate('Y-m-d H:i:s'), 'next_try' => gmdate('Y-m-d H:i:s', time() + 120)], ['id' => $id]));
        return $row;
    });
    if (!$job) {
        return;
    }
    $response = wp_remote_post('https://api.resend.com/emails', [
        'timeout' => 12, 'redirection' => 0, 'headers' => [
            'Authorization' => 'Bearer ' . cfg('RESEND_KEY'), 'Content-Type' => 'application/json',
            'Idempotency-Key' => "paesanos/{$job['ref']}/{$job['kind']}/{$job['generation']}",
        ], 'body' => $job['payload'],
    ]);
    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status >= 200 && $status < 300 && !empty($body['id'])) {
        $changes = ['state' => 'sent', 'provider_id' => $body['id'], 'last_error' => ''];
    } elseif ($job['first_try'] && in_array($status, [400, 401, 403, 404, 422], true)) {
        $changes = ['state' => 'uncertain', 'last_error' => 'A previous attempt may have been accepted. Check Resend.'];
    } elseif (in_array($status, [400, 401, 403, 404, 422], true)) {
        $changes = ['state' => 'failed', 'last_error' => "Email provider rejected the message (HTTP $status)."];
    } else {
        $changes = ['state' => 'queued', 'next_try' => gmdate('Y-m-d H:i:s', time() + min(1800, 60 * $job['attempts'])),
            'last_error' => 'Temporary or uncertain provider response. Retrying with the same key.'];
    }
    checked($wpdb->update($mail, $changes, ['id' => $id, 'state' => 'sending', 'attempts' => $job['attempts']]));
}
function delivery_hook(\WP_REST_Request $req) {
    global $wpdb;
    $secret = cfg('RESEND_WEBHOOK_SECRET');
    $time = $req->get_header('svix-timestamp');
    $id = $req->get_header('svix-id');
    if (mode() === 'preview' || !str_starts_with($secret, 'whsec_')) {
        return new \WP_Error('configuration', 'Delivery endpoint is not configured.', ['status' => 503]);
    }
    $key = base64_decode(substr($secret, 6), true);
    if (!$key || !$id || !ctype_digit((string) $time) || abs(time() - (int) $time) > 300) {
        return new \WP_Error('signature', 'Invalid delivery signature.', ['status' => 400]);
    }
    $expected = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$time." . $req->get_body(), $key, true));
    $valid = false;
    foreach (explode(' ', (string) $req->get_header('svix-signature')) as $signature) {
        $valid = hash_equals($expected, $signature) || $valid;
    }
    if (!$valid) {
        return new \WP_Error('signature', 'Invalid delivery signature.', ['status' => 400]);
    }
    $event = json_decode($req->get_body(), true);
    $type = $event['type'] ?? '';
    $provider = $event['data']['email_id'] ?? '';
    if ($provider && in_array($type, ['email.opened', 'email.clicked'], true)) {
        return record_engagement($type, $provider);
    }
    if (!$provider || !in_array($type, ['email.delivered', 'email.bounced', 'email.failed', 'email.suppressed'], true)) {
        return rest_ensure_response(['received' => true]);
    }
    $mail = table('mail');
    $book = table('bookings');
    $row = $wpdb->get_row($wpdb->prepare("SELECT m.id FROM $mail m JOIN $book b ON b.ref=m.ref
        WHERE b.environment=%s AND m.provider_id=%s", mode(), $provider), ARRAY_A);
    if ($wpdb->last_error) {
        return new \WP_Error('database', 'Retry delivery event.', ['status' => 503]);
    }
    if (!$row) {
        // A signed delivery event can settle an ambiguous send before the API response is saved.
        $tags = $event['data']['tags'] ?? [];
        if (array_is_list($tags)) {
            $tags = array_column($tags, 'value', 'name');
        }
        if (!isset($tags['booking'], $tags['kind'], $tags['generation'])) {
            // For this sender, ask for replay if the send response may still be in flight.
            $sender = (string) ($event['data']['from'] ?? '');
            if (str_contains($sender, 'reservations@paesanositalian.com')) {
                return new \WP_Error('unmatched', 'Retry delivery event.', ['status' => 503]);
            }
            return rest_ensure_response(['received' => true]);
        }
        $sql = "UPDATE $mail m JOIN $book b ON b.ref=m.ref SET m.provider_id=%s,m.state='sent'
            WHERE b.environment=%s AND m.ref=%s AND m.kind=%s AND m.generation=%d AND m.provider_id IS NULL
            AND m.first_try IS NOT NULL AND m.state IN ('queued','sending','uncertain')";
        $matched = $wpdb->query($wpdb->prepare($sql, $provider, mode(), $tags['booking'], $tags['kind'], $tags['generation']));
        if ($matched === false) {
            return new \WP_Error('database', 'Retry delivery event.', ['status' => 503]);
        }
    }
    $state = $type === 'email.delivered' ? 'delivered' : 'bounced';
    $changed = $wpdb->query($wpdb->prepare("UPDATE $mail m JOIN $book b ON b.ref=m.ref SET m.state=%s,m.last_error=%s
        WHERE m.provider_id=%s AND b.environment=%s AND m.state IN ('sent','delivered')", $state, $state === 'bounced' ? $type : '', $provider, mode()));
    return $changed === false ? new \WP_Error('database', 'Retry delivery event.', ['status' => 503]) : rest_ensure_response(['received' => true]);
}
// Keep the first open and first click. A click implies the email was opened.
function record_engagement(string $type, string $provider) {
    global $wpdb;
    $set = 'm.opened_at=COALESCE(m.opened_at,UTC_TIMESTAMP())' . ($type === 'email.clicked' ? ',m.clicked_at=COALESCE(m.clicked_at,UTC_TIMESTAMP())' : '');
    $changed = $wpdb->query($wpdb->prepare('UPDATE ' . table('mail') . ' m JOIN ' . table('bookings') . " b ON b.ref=m.ref SET $set
        WHERE m.provider_id=%s AND b.environment=%s", $provider, mode()));
    return $changed === false ? new \WP_Error('database', 'Retry engagement event.', ['status' => 503]) : rest_ensure_response(['received' => true]);
}
