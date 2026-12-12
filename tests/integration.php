<?php
// Run with the repository's local Compose service. All external transports are replaced.
namespace Paesanos\Reservations;
if (PHP_SAPI !== 'cli' || getenv('WORDPRESS_DB_HOST') !== 'db' || !is_file('/.dockerenv')) {
    exit("Use the local Compose command in README.md.\n");
}
$prefix = 'pae_test_' . bin2hex(random_bytes(5)) . '_';
putenv("WORDPRESS_TABLE_PREFIX=$prefix");
$_SERVER['HTTP_HOST'] = 'localhost:8090';
$_SERVER['REQUEST_URI'] = '/';
define('WP_INSTALLING', true);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('PAESANOS_MODE', 'test');
define('PAESANOS_STRIPE_KEY', 'sk_test_fixture');
define('PAESANOS_ACCOUNT_ID', 'acct_fixture');
define('PAESANOS_LINK_ID', 'plink_fixture');
define('PAESANOS_STRIPE_WEBHOOK_SECRET', 'whsec_localfixture');
define('PAESANOS_TEST_LINK', 'https://buy.stripe.com/test_fixture');
define('PAESANOS_TRIAL_LINK', 'https://buy.stripe.com/trial_fixture');
define('PAESANOS_TRIAL_LINK_ID', 'plink_trial');
define('PAESANOS_SEND_EMAIL', true);
define('PAESANOS_TEST_RECIPIENTS', ['guest@example.test']);
define('PAESANOS_RESEND_KEY', 'test_outbound_disabled');
define('PAESANOS_RESEND_WEBHOOK_SECRET', 'whsec_' . base64_encode('fixture'));
define('PAESANOS_FIELD_MAP', ['date' => 'book_date', 'time' => 'book_time', 'size' => 'party_size']);
$GLOBALS['wp_filter']['pre_wp_mail'][10][] = ['function' => static fn() => true, 'accepted_args' => 1];
require '/var/www/html/wp-load.php';
global $wpdb;
if ($wpdb->prefix !== $prefix) {
    exit("Expected an isolated WordPress table prefix.\n");
}
register_shutdown_function(static function () use ($wpdb, $prefix) {
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
    foreach ($tables as $table) {
        if (str_starts_with($table, $prefix) && preg_match('/^[a-zA-Z0-9_]+$/D', $table)) {
            $wpdb->query("DROP TABLE \x60$table\x60");
        }
    }
});
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_install('Local tests', 'local-manager', 'staff@example.test', false, '', wp_generate_password(32));
wp_installing(false);
$plugin = 'paesanos-payments/paesanos-payments.php';
$result = activate_plugin($plugin);
if (is_wp_error($result)) {
    throw new \RuntimeException($result->get_error_message());
}
wp_set_current_user(1);
sdk();
function expect($yes, string $message): void {
    if (!$yes) {
        throw new \RuntimeException("Failed: $message");
    }
    echo "OK  $message\n";
}
function job(string $ref, string $kind): ?array {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('mail') . ' WHERE ref=%s AND kind=%s', $ref, $kind), ARRAY_A);
}
class LocalStripe implements \Stripe\HttpClient\ClientInterface {
    public array $sessions = [];
    public array $charges = [];
    public string $outcome = 'succeeded';
    public ?string $saved = 'off_session';
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null) {
        $path = parse_url($absUrl, PHP_URL_PATH);
        $status = 200;
        if ($path === '/v1/account') {
            $body = ['object' => 'account', 'id' => PAESANOS_ACCOUNT_ID];
        } elseif (str_starts_with($path, '/v1/checkout/sessions/')) {
            $body = $this->sessions[basename($path)];
        } elseif ($method === 'get' && str_starts_with($path, '/v1/payment_intents/')) {
            $body = ['object' => 'payment_intent', 'id' => basename($path), 'status' => 'succeeded', 'amount' => 5000,
                'customer' => 'cus_fixture', 'payment_method' => 'pm_fixture', 'setup_future_usage' => $this->saved];
        } elseif ($method === 'post' && $path === '/v1/payment_intents') {
            $this->charges[] = ['params' => $params, 'headers' => $headers];
            if ($this->outcome === 'offline') {
                throw new \Stripe\Exception\ApiConnectionException('Simulated network failure.');
            }
            if ($this->outcome === 'forbidden') {
                return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'The provided key does not have the required permissions.']]), 403, []];
            }
            if ($this->outcome === 'declined') {
                $status = 402;
                $body = ['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.',
                    'payment_intent' => ['object' => 'payment_intent', 'id' => 'pi_declined', 'status' => 'requires_payment_method']]];
            } else {
                $body = ['object' => 'payment_intent', 'id' => 'pi_noshow_' . count($this->charges), 'status' => 'succeeded', 'amount' => $params['amount']];
            }
        } else {
            throw new \RuntimeException('Unexpected Stripe operation');
        }
        return [json_encode($body), $status, []];
    }
}
$stripe = new LocalStripe();
\Stripe\ApiRequestor::setHttpClient($stripe);
function sample(string $ref, string $id): array {
    return ['id' => $id, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete',
        'payment_status' => 'paid', 'amount_total' => 5000, 'currency' => 'usd', 'payment_intent' => 'pi_' . $id,
        'client_reference_id' => $ref, 'payment_link' => PAESANOS_LINK_ID, 'livemode' => false,
        'customer_details' => ['email' => 'other-payer@example.test'], 'custom_fields' => []];
}
function notify_stripe(array $s, string $type = 'checkout.session.completed', string $eid = '', bool $signed = true): int {
    global $stripe;
    $stripe->sessions[$s['id']] = $s;
    $payload = json_encode(['id' => $eid ?: 'evt_' . bin2hex(random_bytes(8)), 'object' => 'event', 'livemode' => $s['livemode'],
        'type' => $type, 'data' => ['object' => $s]]);
    $t = time();
    $sig = $signed ? hash_hmac('sha256', "$t.$payload", PAESANOS_STRIPE_WEBHOOK_SECRET) : 'wrong';
    $req = new \WP_REST_Request('POST', '/paesanos/v1/stripe');
    $req->set_header('Stripe-Signature', "t=$t,v1=$sig");
    $req->set_body($payload);
    return rest_do_request($req)->get_status();
}
function delivery(string $type, string $id, bool $signed = true, array $tags = []): int {
    $t = time();
    $body = json_encode(['type' => $type, 'data' => ['email_id' => $id, 'tags' => $tags]]);
    $req = new \WP_REST_Request('POST', '/paesanos/v1/delivery');
    $req->set_body($body);
    $req->set_header('svix-id', 'evt_local');
    $req->set_header('svix-timestamp', (string) $t);
    $mac = base64_encode(hash_hmac('sha256', "evt_local.$t.$body", 'fixture', true));
    $req->set_header('svix-signature', $signed ? "v1,$mac" : 'bad');
    return rest_do_request($req)->get_status();
}
$transport = 'ok';
$sends = [];
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$transport, &$sends) {
    if ($url !== 'https://api.resend.com/emails') {
        return new \WP_Error('test', 'Blocked by offline test.');
    }
    $sends[] = $args;
    if ($transport === 'timeout') {
        return new \WP_Error('timeout', 'Simulated timeout.');
    }
    return ['headers' => [], 'body' => json_encode(['id' => sha1($args['headers']['Idempotency-Key'])]),
        'response' => ['code' => $transport === 'reject' ? 422 : 200]];
}, 10, 3);
$a = bin2hex(random_bytes(16));
$b = bin2hex(random_bytes(16));
$email = 'guest@example.test';
create_request($a, $email, [], 1);
create_request($a, $email, [], 1);
create_request($b, $email, ['book_time' => '18:30'], 1);
$request = json_decode(job($a, 'request')['payload'], true);
expect($request['reply_to'] === REPLY_TO && REPLY_TO === 'frankie@paesanositalian.com', 'Guest replies route to Frankie');
expect(substr_count($request['html'], PAESANOS_TEST_LINK . '?client_reference_id=' . $a) === 3 &&
    !str_contains($request['html'], '[date]') && !str_contains($request['text'], 'Party of'), 'Email-only copy, personalized button and fallback');
expect((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('mail')) === 2, 'Double-click deduplicated and repeat booking independent');
$s = sample($b, 'cs_second');
$s['custom_fields'] = [['key' => 'date', 'type' => 'text', 'text' => ['value' => '2027-04-03']]];
expect(notify_stripe($s, eid: 'evt_replay') === 200 && booking($b)['payment'] === 'paid' && booking($a)['payment'] === 'awaiting', 'Signed payment matches only the opaque reference');
notify_stripe($s, eid: 'evt_replay');
notify_stripe($s, 'checkout.session.async_payment_succeeded');
$conf = json_decode(job($b, 'confirmation')['payload'], true);
expect($conf['to'] === [$email] && str_contains($conf['text'], 'April 3, 2027') && str_contains($conf['html'], '6:30 pm') &&
    $conf['reply_to'] === REPLY_TO && !str_contains($conf['html'], 'Pay $50 Booking Fee'), 'Confirmation uses original recipient and merged details');
notify_stripe(sample($b, 'cs_duplicate'));
expect((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('mail')) === 3 &&
    str_contains($wpdb->get_var("SELECT issue FROM " . table('sessions') . " WHERE session_id='cs_duplicate'"), 'Second payment'), 'Duplicate event, session, and payment produce one confirmation');
$d = sample($a, 'cs_delayed');
$d['payment_status'] = 'unpaid';
notify_stripe($d);
expect(booking($a)['payment'] === 'processing' && !job($a, 'confirmation'), 'Delayed checkout waits');
notify_stripe($d, 'checkout.session.async_payment_failed');
notify_stripe($d);
expect(booking($a)['payment'] === 'awaiting' && !job($a, 'confirmation'), 'Delayed failure survives stale completed event');
$d['payment_status'] = 'paid';
notify_stripe($d, 'checkout.session.async_payment_succeeded');
expect(job($a, 'confirmation') && booking($a)['payment'] === 'paid', 'Delayed success confirms');
$c = bin2hex(random_bytes(16));
create_request($c, $email, ['book_time' => '17:00'], 1);
$s = sample($c, 'cs_conflict');
$s['custom_fields'] = [['key' => 'time', 'type' => 'text', 'text' => ['value' => '6 pm']]];
notify_stripe($s);
expect(booking($c)['payment'] === 'paid' && booking($c)['review'] && !job($c, 'confirmation'), 'Conflicting checkout detail holds confirmation');
release_booking($c, ['book_time' => '17:00'], 1);
expect(str_contains(json_decode(job($c, 'confirmation')['payload'], true)['text'], '5:00 pm'), 'Staff can release checked booking');
$f = bin2hex(random_bytes(16));
create_request($f, $email, [], 1);
foreach (['payment_link' => 'plink_other', 'livemode' => true, 'currency' => 'eur', 'amount_total' => 5100, 'mode' => 'setup', 'client_reference_id' => ''] as $key => $value) {
    $bad = sample($f, 'cs_bad_' . $key);
    $bad[$key] = $value;
    expect(notify_stripe($bad) === 200 && !job($f, 'confirmation'), "Reject mismatched $key");
}
expect(notify_stripe(sample($f, 'cs_invalid'), signed: false) === 400 && !job($f, 'confirmation'), 'Invalid signature is rejected');
$transport = 'reject';
send_job((int) job($b, 'confirmation')['id']);
expect(booking($b)['payment'] === 'paid' && job($b, 'confirmation')['state'] === 'failed', 'Failed confirmation preserves payment');
retry_message((int) job($b, 'confirmation')['id'], '', '');
$transport = 'timeout';
send_job((int) job($b, 'confirmation')['id']);
$key = end($sends)['headers']['Idempotency-Key'];
$wpdb->update(table('mail'), ['next_try' => gmdate('Y-m-d H:i:s')], ['id' => job($b, 'confirmation')['id']]);
$transport = 'ok';
send_job((int) job($b, 'confirmation')['id']);
expect(end($sends)['headers']['Idempotency-Key'] === $key && job($b, 'confirmation')['state'] === 'sent', 'Retry after ambiguous acceptance reuses the same provider key');
$id = job($b, 'confirmation')['provider_id'];
expect(delivery('email.delivered', $id, false) === 400 && delivery('email.delivered', $id) === 200 &&
    job($b, 'confirmation')['state'] === 'delivered', 'Authenticated delivery callback records delivery');
delivery('email.bounced', $id);
delivery('email.delivered', $id);
expect(job($b, 'confirmation')['state'] === 'bounced' && booking($b)['payment'] === 'paid', 'Bounce remains visible after a stale delivery event');
$wpdb->update(table('mail'), ['first_try' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)], ['id' => job($a, 'confirmation')['id']]);
$count = count($sends);
send_job((int) job($a, 'confirmation')['id']);
expect(job($a, 'confirmation')['state'] === 'uncertain' && count($sends) === $count, 'Expired provider key requires manual reconciliation');
ob_start();
screen();
$screen = ob_get_clean();
expect(str_contains($screen, 'cs_duplicate') && str_contains($screen, 'Delivery failed') && str_contains($screen, 'Check provider'), 'Staff screen exposes payment and mail exceptions');
expect(get_role('paesanos_reservations')->has_cap(CAP) && !get_role('subscriber')->has_cap(CAP), 'Reservation permission limited to authorized staff');

$early = job($c, 'confirmation');
$transport = 'timeout';
send_job((int) $early['id']);
$tags = ['booking' => $c, 'kind' => 'confirmation', 'generation' => '1'];
expect(delivery('email.delivered', 'msg_early', true, $tags) === 200 &&
    job($c, 'confirmation')['state'] === 'delivered', 'Delivery after an acceptance timeout settles the original message');
expect(delivery('email.opened', 'msg_early', false) === 400 && !job($c, 'confirmation')['opened_at'], 'Unsigned open event is rejected');
expect(delivery('email.opened', 'msg_early') === 200 && job($c, 'confirmation')['opened_at'] && !job($c, 'confirmation')['clicked_at'] &&
    job($c, 'confirmation')['state'] === 'delivered', 'Signed open event records the first open time');
$wpdb->update(table('mail'), ['opened_at' => '2026-01-01 00:00:00'], ['id' => job($c, 'confirmation')['id']]);
expect(delivery('email.clicked', 'msg_early') === 200 && job($c, 'confirmation')['opened_at'] === '2026-01-01 00:00:00' &&
    job($c, 'confirmation')['clicked_at'], 'Click event records the first click and keeps the first open');
expect(delivery('email.opened', 'msg_unknown') === 200, 'Open event for an unknown email is acknowledged');
ob_start();
screen();
expect(str_contains(ob_get_clean(), 'Clicked Pay button'), 'Staff screen shows when a guest clicked');
send_job((int) job($b, 'request')['id']);
expect(job($b, 'request')['state'] === 'closed', 'An already-paid booking receives no queued payment reminder');

$parallel = bin2hex(random_bytes(16));
create_request($parallel, $email, [], 1);
$session = sample($parallel, 'cs_concurrent');
$worker = <<<'PHP'
define('DISABLE_WP_CRON', true);
define('PAESANOS_MODE', 'test');
define('PAESANOS_LINK_ID', 'plink_fixture');
$_SERVER['HTTP_HOST'] = 'localhost:8090';
require '/var/www/html/wp-load.php';
Paesanos\Reservations\apply_session($argv[1], 'checkout.session.completed', json_decode($argv[2], true));
PHP;
$children = [];
foreach (['evt_parallel_a', 'evt_parallel_b', 'evt_parallel_a'] as $event) {
    $children[] = proc_open([PHP_BINARY, '-r', $worker, $event, json_encode($session)], [], $pipes);
}
foreach ($children as $child) {
    if (proc_close($child) !== 0) {
        throw new \RuntimeException('Concurrent webhook transaction failed.');
    }
}
$count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table('mail') . " WHERE ref=%s AND kind='confirmation'", $parallel));
expect((int) $count === 1 && booking($parallel)['payment'] === 'paid', 'Concurrent webhook processes commit one confirmation');

function refused(callable $fn): bool {
    try {
        $fn();
        return false;
    } catch (\InvalidArgumentException | \RuntimeException $e) {
        return str_contains($e->getMessage(), 'Nothing');
    }
}
function paid_booking(string $party): string {
    $ref = bin2hex(random_bytes(16));
    create_request($ref, 'guest@example.test', ['party_size' => $party], 1);
    notify_stripe(sample($ref, 'cs_' . $ref));
    return $ref;
}
$n = paid_booking('6');
expect(refused(fn() => charge_no_show($f, 1, 1)) && refused(fn() => charge_no_show($n, 7, 1)) && refused(fn() => charge_no_show($n, 0, 1)) &&
    !$stripe->charges, 'No-show charge refuses unpaid bookings and counts outside the party size');
$stripe->saved = null;
expect(refused(fn() => charge_no_show($n, 2, 1)) && !$stripe->charges && !no_show_charge($n), 'No-show charge refuses a card that was not saved for later');
$stripe->saved = 'off_session';
$done = charge_no_show($n, 2, 1);
$sent = $stripe->charges[0];
expect($done['status'] === 'charged' && (int) $done['amount'] === 4000 && (int) $sent['params']['amount'] === 4000 &&
    $sent['params']['customer'] === 'cus_fixture' && $sent['params']['payment_method'] === 'pm_fixture' &&
    in_array($sent['params']['off_session'], [true, 'true'], true) && in_array($sent['params']['confirm'], [true, 'true'], true) &&
    in_array('Idempotency-Key: paesanos/no-show/' . $n, $sent['headers'], true), 'No-show charge takes $20 per missing guest from the saved card');
expect(refused(fn() => charge_no_show($n, 2, 1)) && count($stripe->charges) === 1, 'A booking can be charged for no-shows only once');
$declined = paid_booking('4');
$stripe->outcome = 'declined';
expect(charge_no_show($declined, 1, 1)['status'] === 'failed' && refused(fn() => charge_no_show($declined, 1, 1)), 'Declined no-show charge is recorded and not retried');
$offline = paid_booking('8');
$stripe->outcome = 'offline';
expect(charge_no_show($offline, 3, 1)['status'] === 'uncertain', 'Unconfirmed no-show charge is marked for staff');
$stripe->outcome = 'succeeded';
$count = count($stripe->charges);
$retry = charge_no_show($offline, 5, 1);
expect($retry['status'] === 'charged' && (int) $retry['guests'] === 3 && end($stripe->charges)['headers'] === $stripe->charges[$count - 1]['headers'] &&
    (int) end($stripe->charges)['params']['amount'] === 6000, 'Retry repeats the original request with the same idempotency key');
$_GET = ['attention' => 1];
ob_start();
screen();
$screen = ob_get_clean();
$_GET = [];
expect(str_contains($screen, 'No-show charge failed') && str_contains($screen, 'Card declined') && !str_contains($screen, 'No-show charged'), 'Failed no-show charge appears under Needs attention');
ob_start();
screen();
$screen = ob_get_clean();
expect(str_contains($screen, 'No-show charged') && str_contains($screen, 'Charge no-shows'), 'Staff screen shows charge results and the charge form');

$trial = bin2hex(random_bytes(16));
$blocked = false;
try {
    create_request(bin2hex(random_bytes(16)), $email, [], 1, true);
} catch (\InvalidArgumentException $e) {
    $blocked = true;
}
expect($blocked, 'A $1 test can only be sent to Frankie');
create_request($trial, REPLY_TO, ['party_size' => '3'], 1, true);
$req = json_decode(job($trial, 'request')['payload'], true);
expect($req['to'] === [REPLY_TO] && str_starts_with($req['subject'], '[$1 TEST]') &&
    str_contains($req['html'], PAESANOS_TRIAL_LINK . '?client_reference_id=' . $trial) && str_contains($req['html'], 'Pay $1 Booking Fee') &&
    str_contains($req['text'], 'additional $1 after') && !str_contains($req['html'] . $req['text'], '$50') && !str_contains($req['html'], PAESANOS_TEST_LINK),
    '$1 test request uses the $1 link and $1 copy');
$wrong = sample($trial, 'cs_trial_wrong');
expect(notify_stripe($wrong) === 200 && booking($trial)['payment'] === 'awaiting', 'A $50 payment on the main link does not pay a $1 test booking');
$ok = sample($trial, 'cs_trial_ok');
$ok['payment_link'] = PAESANOS_TRIAL_LINK_ID;
$ok['amount_total'] = 100;
expect(notify_stripe($ok) === 200 && booking($trial)['payment'] === 'paid' && job($trial, 'confirmation') &&
    str_contains(json_decode(job($trial, 'confirmation')['payload'], true)['text'], 'received your $1 booking fee'), '$1 payment on the $1 link confirms the test booking');
$real = bin2hex(random_bytes(16));
create_request($real, $email, [], 1);
$cheap = sample($real, 'cs_cheap');
$cheap['payment_link'] = PAESANOS_TRIAL_LINK_ID;
$cheap['amount_total'] = 100;
expect(notify_stripe($cheap) === 200 && booking($real)['payment'] === 'awaiting', 'A $1 payment cannot pay a real booking');
$before = count($stripe->charges);
$tc = charge_no_show($trial, 2, 1);
expect($tc['status'] === 'charged' && (int) $tc['amount'] === 200 && (int) end($stripe->charges)['params']['amount'] === 200 && count($stripe->charges) === $before + 1,
    'No-show charge on a $1 test booking is $1 per guest');
ob_start();
screen();
$screen = ob_get_clean();
expect(str_contains($screen, 'Send $1 test to Frankie') && str_contains($screen, '$1 TEST'), 'Staff screen offers the $1 test and marks test bookings');
$bad = false;
try {
    save_trial_link('https://evil.example/x', 'plink_x');
} catch (\InvalidArgumentException $e) {
    $bad = true;
}
save_trial_link(' https://buy.stripe.com/abc123 ', 'plink_ABC1');
expect($bad && get_option('paesanos_trial_link') === 'https://buy.stripe.com/abc123' && get_option('paesanos_trial_link_id') === 'plink_ABC1',
    'Staff can save only a Stripe $1 test link and ID');
$t = bin2hex(random_bytes(16));
create_request($t, $email, [], 1);
$s = sample($t, 'cs_bare_time');
$s['custom_fields'] = [['key' => 'time', 'type' => 'text', 'text' => ['value' => '4:30']]];
notify_stripe($s);
$t2 = bin2hex(random_bytes(16));
create_request($t2, $email, [], 1);
$s2 = sample($t2, 'cs_pm_time');
$s2['custom_fields'] = [['key' => 'time', 'type' => 'text', 'text' => ['value' => '4:30 pm']]];
notify_stripe($s2);
expect(booking($t)['payment'] === 'paid' && booking($t)['review'] !== '' && booking($t)['book_time'] === '' && !job($t, 'confirmation') &&
    booking($t2)['book_time'] === '16:30' && job($t2, 'confirmation'), 'A bare checkout time like 4:30 is held for staff, 4:30 pm is accepted');
$p = paid_booking('5');
$stripe->outcome = 'forbidden';
expect(charge_no_show($p, 1, 1)['status'] === 'failed' && str_contains(no_show_charge($p)['error'], 'Nothing was charged'), 'A Stripe permission error is reported as not charged');
$stripe->outcome = 'succeeded';

// Requests log: guest names, edits, archive and saved customers.
$transport = 'ok';
$named = bin2hex(random_bytes(16));
create_request($named, $email, ['guest_name' => 'Rossi <b>party</b>', 'phone' => '(813) 555-0100', 'party_size' => '12'], 1);
$c = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('customers') . ' WHERE email=%s', $email), ARRAY_A);
expect(booking($named)['guest_name'] === 'Rossi party' && booking($named)['phone'] === '(813) 555-0100' && $c && $c['phone'] === '(813) 555-0100',
    'A request saves the guest name and phone and remembers the customer');
$badPhone = bin2hex(random_bytes(16));
try {
    create_request($badPhone, $email, ['phone' => 'call me'], 1);
} catch (\InvalidArgumentException $e) {
}
expect(!booking($badPhone), 'A request with an unreadable phone number is refused');
create_request(bin2hex(random_bytes(16)), strtoupper($email), [], 1);
$c = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('customers') . ' WHERE email=%s', $email), ARRAY_A);
expect($c['name'] === 'Rossi party' && $c['phone'] === '(813) 555-0100' && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('customers')) === 1,
    'A later request without a name or phone keeps the saved customer details');
expect(!$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . table('customers') . ' WHERE email=%s', REPLY_TO)), '$1 tests are not saved as customers');

$typo = bin2hex(random_bytes(16));
create_request($typo, 'gues@example.test', ['party_size' => '20'], 1);
send_job((int) job($typo, 'request')['id']);
expect(job($typo, 'request')['state'] === 'failed', 'A request to an address outside the allowlist fails');
$sends = [];
expect(update_booking($typo, ['recipient' => $email, 'guest_name' => 'Fixed', 'phone' => '', 'party_size' => '18'], 1) !== 'Saved.', 'Fixing the email reports a resend');
$j = job($typo, 'request');
$payload = json_decode($j['payload'], true);
expect($j['state'] === 'queued' && (int) $j['generation'] === 2 && $j['provider_id'] === null && $payload['to'] === [$email] &&
    str_contains($payload['text'], 'Party of 18') && in_array(['name' => 'generation', 'value' => '2'], $payload['tags'], true),
    'Editing a failed request rebuilds the email for the new address and details');
send_job((int) job($typo, 'request')['id']);
expect(count($sends) === 1 && $sends[0]['headers']['Idempotency-Key'] === "paesanos/$typo/request/2" && job($typo, 'request')['state'] === 'sent',
    'The corrected request is sent once under a new send key');
update_booking($typo, ['recipient' => $email, 'guest_name' => 'Fixed', 'party_size' => '18'], 1);
expect(job($typo, 'request')['state'] === 'sent' && (int) job($typo, 'request')['generation'] === 2, 'Saving without changes does not email the guest again');
update_booking($typo, ['recipient' => $email, 'guest_name' => 'Fixed', 'party_size' => '18', 'resend' => '1'], 1);
expect(job($typo, 'request')['state'] === 'queued' && (int) job($typo, 'request')['generation'] === 3, 'Staff can choose to resend an updated request');
$wpdb->update(table('mail'), ['state' => 'sending', 'first_try' => gmdate('Y-m-d H:i:s')], ['ref' => $typo, 'kind' => 'request']);
expect(refused(fn() => update_booking($typo, ['recipient' => 'other@example.test'], 1)) && booking($typo)['recipient'] === $email,
    'An email change waits while the last email is still being sent');

expect(refused(fn() => update_booking($n, ['recipient' => 'new@example.test', 'party_size' => '6'], 1)) && booking($n)['recipient'] === $email,
    'The email of a paid booking cannot be changed');
expect(refused(fn() => update_booking($n, ['recipient' => $email, 'party_size' => '9'], 1)) && booking($n)['party_size'] === '6',
    'The party size is locked after a no-show charge');
$paid = paid_booking('10');
$before = $wpdb->get_row($wpdb->prepare('SELECT payment,paid_session FROM ' . table('bookings') . ' WHERE ref=%s', $paid), ARRAY_A);
$confirmations = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('mail') . " WHERE kind='confirmation'");
update_booking($paid, ['recipient' => $email, 'guest_name' => 'Late change', 'phone' => '813 555 0199', 'party_size' => '8', 'book_time' => '19:00'], 1);
$after = booking($paid);
expect($after['party_size'] === '8' && $after['book_time'] === '19:00' && $after['payment'] === $before['payment'] &&
    $after['paid_session'] === $before['paid_session'] && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . table('mail') . " WHERE kind='confirmation'") === $confirmations &&
    refused(fn() => charge_no_show($paid, 9, 1)), 'A paid booking can be edited without touching payment records, and the new party size caps no-shows');

$hidden = bin2hex(random_bytes(16));
create_request($hidden, $email, ['guest_name' => 'Archive Me'], 1);
set_archived($hidden, true);
ob_start();
screen();
$all = ob_get_clean();
$_GET = ['view' => 'archived'];
ob_start();
screen();
$arch = ob_get_clean();
$_GET = [];
$table = strstr($all, '<h2>Requests</h2>');
expect(!str_contains($table, 'Archive Me') && str_contains($arch, 'Archive Me') && str_contains($arch, 'Restore'), 'Archived requests leave the list and appear under Archived');
notify_stripe(sample($hidden, 'cs_archived'));
expect(booking($hidden)['payment'] === 'paid' && booking($hidden)['archived_at'] === null, 'A payment on an archived request brings it back');
expect(str_contains($all, 'Rossi party') && str_contains($all, '(813) 555-0100') && str_contains($all, 'paesanos-customers') &&
    !str_contains($all, '<b>party</b>'), 'Requests show the guest name and phone, and the form offers saved customers');
$_GET = ['edit' => $n];
ob_start();
screen();
$form = ob_get_clean();
$_GET = [];
expect(str_contains($form, 'email is locked') && str_contains($form, 'party size is locked') && !str_contains($form, 'Email the updated payment request'),
    'The edit form explains what is locked after payment and a no-show charge');

save_customer(0, ['email' => 'New@Example.test', 'name' => 'Bianchi', 'phone' => '+1 813 555 0101']);
$id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . table('customers') . ' WHERE email=%s', 'new@example.test'));
$dupe = false;
try {
    save_customer($id, ['email' => $email, 'name' => 'Bianchi']);
} catch (\InvalidArgumentException $e) {
    $dupe = true;
}
save_customer($id, ['email' => 'new@example.test', 'name' => 'Bianchi family', 'phone' => '']);
expect($dupe && customer($id)['name'] === 'Bianchi family' && customer($id)['phone'] === '', 'Staff can add and edit customers, and emails stay unique');
ob_start();
customers_screen();
$list = ob_get_clean();
delete_customer($id);
expect(str_contains($list, 'Bianchi family') && str_contains($list, 'New request') && !customer($id) && booking($named), 'The Customers page lists guests, and deleting one keeps past requests');
$missing = 0;
foreach (['book_date', 'book_time', 'party_size'] as $key) {
    $input = ['book_date' => '2027-01-02', 'book_time' => '18:00', 'party_size' => '12', $key => ' '];
    try {
        require_details($input);
    } catch (\InvalidArgumentException $e) {
        $missing++;
    }
}
require_details(['book_date' => '2027-01-02', 'book_time' => '18:00', 'party_size' => '12']);
ob_start();
screen();
$page = ob_get_clean();
expect($missing === 3 && preg_match_all('/name="(book_date|book_time|party_size)"[^>]*required/', $page) >= 3 && !str_contains($page, '(optional)'),
    'Date, time and party size are required to send a request');
