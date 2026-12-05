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
    $details = staff_details($details);
    atomic(function () use ($wpdb, $ref, $email, $details, $staff, $trial) {
        $sql = 'INSERT INTO ' . table('bookings') .
            ' (ref,environment,recipient,created_by,created_at,book_date,book_time,party_size,trial)
              VALUES (%s,%s,%s,%d,UTC_TIMESTAMP(),%s,%s,%s,%d) ON DUPLICATE KEY UPDATE ref=ref';
        checked($wpdb->query($wpdb->prepare($sql, $ref, mode(), $email, $staff, ...[...array_values($details), (int) $trial])));
        $row = booking($ref, true);
        if ($row['recipient'] !== $email || (int) $row['created_by'] !== $staff || $row['environment'] !== mode() || (bool) $row['trial'] !== $trial) {
            throw new \RuntimeException('Request reference already used.');
        }
        if ($row['payment'] === 'awaiting') {
            enqueue($row, 'request');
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
