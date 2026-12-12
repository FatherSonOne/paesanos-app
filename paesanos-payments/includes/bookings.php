<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

const DETAIL_NAMES = ['book_date' => 'Date', 'book_time' => 'Time', 'party_size' => 'Party size'];

function normalize_detail(string $key, string $value, bool $checkout = false): ?string {
    $value = trim($value);
    // A guest typing "7:30" at checkout almost never means 7:30 am. Hold it for staff instead of guessing.
    if ($checkout && $key === 'book_time' && preg_match('/^(0?[1-9]|1[01])(:[0-5][0-9])?$/D', $value)) {
        return null;
    }
    if ($value === '') {
        return '';
    }
    if ($key === 'party_size') {
        return preg_match('/^[1-9][0-9]{0,3}$/D', $value) ? $value : null;
    }
    $formats = $key === 'book_date' ? ['Y-m-d', 'n/j/Y', 'm/d/Y'] : ['H:i', 'G:i', 'g:i a', 'g a', 'g:ia', 'ga'];
    $value = strtolower($value);
    foreach ($formats as $format) {
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('America/New_York'));
        if ($date && $date->format($format) === $value) {
            return $date->format($key === 'book_date' ? 'Y-m-d' : 'H:i');
        }
    }
    return null;
}
// Staff must record the date, time and party size when sending or editing a request. The $1 test is exempt.
function require_details(array $input): void {
    foreach (DETAIL_NAMES as $key => $name) {
        if (trim((string) ($input[$key] ?? '')) === '') {
            throw new \InvalidArgumentException("Enter the reservation $name.");
        }
    }
}
function staff_details(array $input): array {
    $result = [];
    foreach (DETAIL_NAMES as $key => $name) {
        $value = normalize_detail($key, (string) ($input[$key] ?? ''));
        if ($value === null) {
            throw new \InvalidArgumentException("Check the reservation $name.");
        }
        $result[$key] = $value;
    }
    return $result;
}
function create_request(string $ref, string $email, array $details, int $staff, bool $trial = false): void {
    global $wpdb;
    if (!preg_match('/^[a-f0-9]{32}$/D', $ref) || !is_email($email) || strlen($email) > 254) {
        throw new \InvalidArgumentException('Enter a valid guest email address.');
    }
    require_payment_configuration();
    if ($trial && (!trial_ready() || $email !== REPLY_TO)) {
        throw new \InvalidArgumentException('The $1 test is not configured. Nothing was sent.');
    }
    $name = clean_name((string) ($details['guest_name'] ?? ''));
    $phone = clean_phone((string) ($details['phone'] ?? ''));
    $details = staff_details($details);
    atomic(function () use ($wpdb, $ref, $email, $details, $staff, $trial, $name, $phone) {
        $sql = 'INSERT INTO ' . table('bookings') .
            ' (ref,environment,recipient,created_by,created_at,book_date,book_time,party_size,trial,guest_name,phone)
              VALUES (%s,%s,%s,%d,UTC_TIMESTAMP(),%s,%s,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE ref=ref';
        checked($wpdb->query($wpdb->prepare($sql, $ref, mode(), $email, $staff, ...[...array_values($details), (int) $trial, $name, $phone])));
        $row = booking($ref, true);
        if ($row['recipient'] !== $email || (int) $row['created_by'] !== $staff || $row['environment'] !== mode() || (bool) $row['trial'] !== $trial) {
            throw new \RuntimeException('Request reference already used.');
        }
        if ($row['payment'] === 'awaiting') {
            enqueue($row, 'request');
        }
        if (!$trial) {
            remember_customer($email, $name, $phone);
        }
    });
}
function checkout_details(array $custom): array {
    $map = cfg('FIELD_MAP', []);
    $details = [];
    $issues = [];
    foreach ($custom as $field) {
        $key = $field['key'];
        $type = $field['type'];
        $value = trim((string) ($field[$type]['value'] ?? ''));
        if ($value === '' || ($map[$key] ?? '') === 'ignore') {
            continue;
        }
        $target = $map[$key] ?? '';
        if (!isset(DETAIL_NAMES[$target])) {
            $issues[] = 'Unmapped checkout field';
            continue;
        }
        if ($type === 'dropdown') {
            foreach ($field['dropdown']['options'] ?? [] as $option) {
                if ($option['value'] === $value) {
                    $value = $option['label'];
                    break;
                }
            }
        }
        if (isset($details[$target]) && $details[$target] !== $value) {
            $issues[] = 'Multiple checkout values for ' . DETAIL_NAMES[$target];
        }
        $details[$target] = $value;
    }
    return [$details, $issues];
}
function reconcile(array $row, array $details, array $issues): array {
    $merged = array_intersect_key($row, DETAIL_NAMES);
    foreach ($details as $key => $raw) {
        $value = normalize_detail($key, $raw, true);
        if ($value === null || ($row[$key] !== '' && $row[$key] !== $value)) {
            $issues[] = 'Check ' . DETAIL_NAMES[$key] . ' against the reservation book';
        } else {
            $merged[$key] = $value;
        }
    }
    return [$merged, implode('. ', array_unique($issues))];
}
function release_booking(string $ref, array $input, int $staff): void {
    global $wpdb;
    $details = staff_details($input);
    atomic(function () use ($wpdb, $ref, $details, $staff) {
        $row = booking($ref, true);
        if (!$row || $row['environment'] !== mode() || $row['payment'] !== 'paid' || $row['review'] === '') {
            throw new \InvalidArgumentException('This booking has no held confirmation.');
        }
        $changes = $details + ['review' => '', 'resolved_by' => $staff, 'resolved_at' => gmdate('Y-m-d H:i:s')];
        checked($wpdb->update(table('bookings'), $changes, ['ref' => $ref]));
        enqueue(array_replace($row, $changes), 'confirmation');
    });
}
// Staff edits to a request. The email can change only before payment, and the party size is fixed once a
// no-show charge exists because it caps that charge. Stripe payment records are never touched here.
function update_booking(string $ref, array $input, int $staff): string {
    global $wpdb;
    $name = clean_name((string) ($input['guest_name'] ?? ''));
    $phone = clean_phone((string) ($input['phone'] ?? ''));
    $details = staff_details($input);
    return atomic(function () use ($wpdb, $ref, $input, $name, $phone, $details) {
        $row = preg_match('/^[a-f0-9]{32}$/D', $ref) ? booking($ref, true) : null;
        if (!$row || $row['environment'] !== mode()) {
            throw new \InvalidArgumentException('Unknown request.');
        }
        $email = trim((string) ($input['recipient'] ?? $row['recipient']));
        $email_changed = strtolower($email) !== strtolower($row['recipient']);
        if ($email_changed && ($row['payment'] !== 'awaiting' || is_trial($row))) {
            throw new \InvalidArgumentException('The email can only be changed before the guest pays. Nothing was saved.');
        }
        if ($email_changed && (!is_email($email) || strlen($email) > 254)) {
            throw new \InvalidArgumentException('Enter a valid guest email address. Nothing was saved.');
        }
        if ($details['party_size'] !== $row['party_size'] && no_show_charge($ref)) {
            throw new \InvalidArgumentException('The party size is locked after a no-show charge. Nothing was saved.');
        }
        $changes = $details + ['guest_name' => $name, 'phone' => $phone, 'recipient' => $email];
        checked($wpdb->update(table('bookings'), $changes, ['ref' => $ref]));
        $row = array_replace($row, $changes);
        if (!is_trial($row)) {
            remember_customer($email, $name, $phone);
        }
        $job = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('mail') . " WHERE ref=%s AND kind='request' FOR UPDATE", $ref), ARRAY_A);
        $failed = $job && in_array($job['state'], ['failed', 'bounced'], true);
        if ($row['payment'] !== 'awaiting' || !($email_changed || $failed || !empty($input['resend']))) {
            return 'Saved.';
        }
        resend_request($row, $job);
        return 'Saved. The payment request was sent again to ' . $email . '.';
    });
}
// Rebuilds the payment request from the current booking details and queues it under a new send key.
function resend_request(array $row, ?array $job): void {
    global $wpdb;
    if (!$job) {
        enqueue($row, 'request');
        return;
    }
    // A send that may already be with the provider has to settle first, or the guest could get two emails.
    if ($job['state'] === 'sending' || $job['state'] === 'uncertain' || ($job['state'] === 'queued' && $job['first_try'])) {
        throw new \InvalidArgumentException('The last email is still being sent. Wait a minute and try again. Nothing was saved.');
    }
    $generation = $job['state'] === 'queued' ? (int) $job['generation'] : (int) $job['generation'] + 1;
    $payload = email_payload($row, 'request');
    foreach ($payload['tags'] as &$tag) {
        if ($tag['name'] === 'generation') {
            $tag['value'] = (string) $generation;
        }
    }
    unset($tag);
    checked($wpdb->update(table('mail'), [
        'state' => sending_enabled() ? 'queued' : 'preview', 'payload' => wp_json_encode($payload, JSON_THROW_ON_ERROR),
        'generation' => $generation, 'attempts' => 0, 'first_try' => null, 'next_try' => gmdate('Y-m-d H:i:s'),
        'provider_id' => null, 'last_error' => '', 'opened_at' => null, 'clicked_at' => null,
    ], ['id' => $job['id']]));
}
function set_archived(string $ref, bool $archived): void {
    global $wpdb;
    $row = preg_match('/^[a-f0-9]{32}$/D', $ref) ? booking($ref) : null;
    if (!$row || $row['environment'] !== mode()) {
        throw new \InvalidArgumentException('Unknown request.');
    }
    checked($wpdb->update(table('bookings'), ['archived_at' => $archived ? gmdate('Y-m-d H:i:s') : null], ['ref' => $ref]));
}
