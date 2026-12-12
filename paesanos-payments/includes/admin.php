<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

add_action('admin_menu', static function () {
    add_menu_page('Reservation payments', 'Reservation payments', CAP, 'paesanos-payments', __NAMESPACE__ . '\\screen', 'dashicons-tickets-alt');
});
function page_url(array $args = []): string {
    return add_query_arg(['page' => 'paesanos-payments'] + $args, admin_url('admin.php'));
}
function begin_action(string $action, string $id, bool $inline = false): void {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($inline ? ' style="display:inline"' : '') . '>';
    foreach (['action' => 'paesanos_action', 'operation' => $action, 'target' => $id] as $key => $value) {
        echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
    }
    wp_nonce_field('paesanos/' . $action . '/' . $id);
}
function local_test_allowed(): bool {
    return wp_get_environment_type() === 'local' && mode() === 'preview' && cfg('SEND_EMAIL') === true;
}
function frankie_test_key(): string {
    $key = trim((string) @file_get_contents('/run/paesanos/resend-key.txt'));
    return preg_match('/^re_[!-~]+$/D', $key) ? $key : '';
}
function send_frankie_test(string $id): void {
    global $wpdb;
    if (!local_test_allowed() || !preg_match('/^[a-f0-9]{32}$/D', $id) || !($key = frankie_test_key())) {
        throw new \RuntimeException('Local test email is unavailable. Nothing was sent.');
    }
    // Claim the nonce-bound token before making the request, even if the response is lost.
    $claim = 'paesanos_staff_test_' . $id;
    if (1 !== $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $wpdb->options (option_name,option_value,autoload) VALUES (%s,'pending','no')", $claim
    ))) {
        throw new \RuntimeException('This submission was already used or could not be recorded. No new email was sent.');
    }
    $response = wp_remote_post('https://api.resend.com/emails', [
        'timeout' => 20, 'redirection' => 0,
        'headers' => ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json',
            'Idempotency-Key' => 'paesanos/staff-test/' . $id],
        'body' => wp_json_encode(['from' => SENDER, 'to' => [REPLY_TO], 'reply_to' => REPLY_TO,
            'subject' => 'Paesano’s Italian staff email test',
            'text' => "Hi Frankie,\n\nThis is a staff email test from Paesano’s Italian. No reservation was created and no payment is due."]),
    ]);
    $status = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);
    if ($status < 200 || $status >= 300 || !wp_is_uuid($body['id'] ?? '')) {
        throw new \RuntimeException('Resend acceptance was not confirmed. Check Resend before sending again.');
    }
    update_option($claim, $body['id'], false);
    wp_safe_redirect(page_url(['staff_test' => $id]), 303);
    exit;
}
function details_inputs(array $values = [], array $readonly = [], bool $required = true): void {
    foreach (['book_date' => 'date', 'book_time' => 'time', 'party_size' => 'number'] as $key => $type) {
        echo '<label>' . esc_html(DETAIL_NAMES[$key]) . ' <input type="' . esc_attr($type) . '" name="' . esc_attr($key) .
            '" value="' . esc_attr($values[$key] ?? '') . '"' . ($type === 'number' ? ' min="1" max="9999"' : '') .
            (in_array($key, $readonly, true) ? ' readonly' : '') . ($required ? ' required' : '') . '></label> ';
    }
}
function guest_inputs(array $values = []): void {
    echo '<label>Guest / party name <input name="guest_name" maxlength="120" value="' . esc_attr($values['guest_name'] ?? '') . '"></label> ' .
        '<label>Phone <input type="tel" name="phone" maxlength="32" value="' . esc_attr($values['phone'] ?? '') . '"></label> ';
}
function edit_form(array $row): void {
    $unpaid = $row['payment'] === 'awaiting';
    $locked_size = (bool) no_show_charge($row['ref']);
    echo '<p><a href="' . esc_url(page_url()) . '">&larr; Back to requests</a></p><h2>Edit request ' . esc_html(substr($row['ref'], 0, 12)) . '</h2>';
    begin_action('edit', $row['ref']);
    echo '<p>';
    guest_inputs($row);
    echo '</p><p><label>Customer email <input type="email" name="recipient" maxlength="254" required value="' . esc_attr($row['recipient']) . '"' .
        ($unpaid && !is_trial($row) ? '' : ' readonly') . '></label></p>';
    if (!$unpaid) {
        echo '<p class="description">The guest has paid, so the email is locked.</p>';
    }
    echo '<p>';
    details_inputs($row, $locked_size ? ['party_size'] : [], !is_trial($row));
    echo '</p>';
    if ($locked_size) {
        echo '<p class="description">A no-show charge was made, so the party size is locked.</p>';
    } elseif (!$unpaid) {
        echo '<p class="description">The party size you save here is the most guests a no-show charge can cover.</p>';
    }
    if ($unpaid) {
        echo '<p><label><input type="checkbox" name="resend" value="1"> Email the updated payment request to the guest</label><br>
            <span class="description">Changing the email, or saving a request whose email failed, always sends it again.</span></p>';
    }
    echo '<p><button class="button button-primary">Save</button> <a class="button" href="' . esc_url(page_url()) . '">Cancel</a></p></form>';
}
function retry_message(int $id, string $decision, string $provider): void {
    global $wpdb;
    atomic(function () use ($wpdb, $id, $decision, $provider) {
        $t = table('mail');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d FOR UPDATE", $id), ARRAY_A);
        if (!$row || booking($row['ref'])['environment'] !== mode()) {
            throw new \InvalidArgumentException('Unknown email.');
        }
        if ($row['state'] === 'uncertain' && $decision === 'accepted' && preg_match('/^[a-zA-Z0-9-]{1,100}$/D', $provider)) {
            $changes = ['state' => 'sent', 'last_error' => '', 'provider_id' => $provider];
        } elseif (in_array($row['state'], ['failed', 'bounced'], true) || ($row['state'] === 'uncertain' && $decision === 'unsent')) {
            $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($payload['tags'] as &$tag) {
                if ($tag['name'] === 'generation') {
                    $tag['value'] = (string) ($row['generation'] + 1);
                }
            }
            unset($tag);
            $changes = ['state' => 'queued', 'payload' => wp_json_encode($payload, JSON_THROW_ON_ERROR), 'generation' => $row['generation'] + 1, 'first_try' => null,
                'next_try' => gmdate('Y-m-d H:i:s'), 'provider_id' => null, 'last_error' => '',
                'opened_at' => null, 'clicked_at' => null];
        } else {
            throw new \InvalidArgumentException('Verify the email provider record before retrying.');
        }
        checked($wpdb->update($t, $changes, ['id' => $id]));
    });
}
add_action('admin_post_paesanos_action', static function () {
    global $wpdb;
    if (!current_user_can(CAP)) {
        wp_die('Reservation staff access required.', '', ['response' => 403]);
    }
    $input = wp_unslash($_POST);
    $action = sanitize_key($input['operation'] ?? '');
    $id = sanitize_text_field($input['target'] ?? '');
    check_admin_referer('paesanos/' . $action . '/' . $id);
    $back = page_url(['saved' => 1]);
    try {
        switch ($action) {
            case 'frankie_test':
                send_frankie_test($id);
                break;
            case 'trial_settings':
                save_trial_link((string) ($input['trial_link'] ?? ''), (string) ($input['trial_link_id'] ?? ''));
                break;
            case 'trial':
                create_request($id, REPLY_TO, [], get_current_user_id(), true);
                break;
            case 'create':
                require_details($input);
                create_request($id, trim($input['recipient'] ?? ''), $input, get_current_user_id());
                break;
            case 'edit':
                if (!is_trial(booking($id) ?? [])) {
                    require_details($input);
                }
                $notice = update_booking($id, $input, get_current_user_id());
                $back = page_url(['saved' => $notice === 'Saved.' ? 1 : 'resent']);
                break;
            case 'archive':
            case 'restore':
                set_archived($id, $action === 'archive');
                $back = page_url(['saved' => 1, 'view' => $action === 'archive' ? '' : 'archived']);
                break;
            case 'customer_save':
                save_customer((int) $id, $input);
                $back = customers_url(['saved' => 1]);
                break;
            case 'customer_delete':
                delete_customer((int) $id);
                $back = customers_url(['saved' => 1]);
                break;
            case 'release':
                release_booking($id, $input, get_current_user_id());
                break;
            case 'retry':
                retry_message((int) $id, $input['decision'] ?? '', trim($input['provider_id'] ?? ''));
                break;
            case 'no_show':
                charge_no_show($id, (int) ($input['guests'] ?? 0), get_current_user_id());
                break;
            case 'ack':
                checked($wpdb->update(table('sessions'), ['reviewed_by' => get_current_user_id()], ['session_id' => $id, 'environment' => mode()]));
                break;
            default:
                throw new \InvalidArgumentException('Unknown staff action.');
        }
    } catch (\Throwable $e) {
        wp_die(esc_html($e->getMessage()), 'Reservation payments', ['back_link' => true]);
    }
    wp_safe_redirect($back);
    exit;
});
function display_mail(?array $job, string $default): void {
    if (!$job) {
        echo esc_html($default);
        return;
    }
    $labels = ['closed' => 'Closed', 'preview' => 'Email preview', 'sent' => 'Sent', 'delivered' => 'Delivered', 'failed' => 'Failed',
        'queued' => 'Queued', 'sending' => 'Sending', 'bounced' => 'Delivery failed', 'uncertain' => 'Check provider'];
    echo esc_html($labels[$job['state']] ?? $job['state']);
    // Opens come from a tracking image, so Apple Mail and inbox scanners can report one nobody saw.
    foreach (['opened_at' => 'Opened', 'clicked_at' => 'Clicked Pay button'] as $column => $label) {
        if (!empty($job[$column])) {
            echo '<br><small>' . esc_html($label . ' ' . get_date_from_gmt($job[$column], 'M j, g:i a')) . '</small>';
        }
    }
    if ($job['last_error']) {
        echo '<p>' . esc_html($job['last_error']) . '</p>';
    }
    if ($job['state'] === 'preview') {
        $payload = json_decode($job['payload'], true);
        echo '<details><summary>Read email</summary><p><strong>' . esc_html($payload['subject']) . '</strong></p>
            <iframe sandbox="" loading="lazy" title="Guest email preview" style="width:100%;height:30rem;border:0" srcdoc="' .
            esc_attr($payload['html']) . '"></iframe><p>Reply-To: ' . esc_html($payload['reply_to']) . '</p></details>';
    }
    if ($job['state'] === 'uncertain') {
        begin_action('retry', $job['id']);
        echo '<label>Provider record <select name="decision" required><option value="">Select verified outcome</option>
            <option value="accepted">Provider accepted it</option><option value="unsent">Provider verified it was never accepted</option></select></label>
            <label>Message ID if accepted <input name="provider_id"></label> <button class="button">Record outcome</button></form>';
    } elseif (in_array($job['state'], ['failed', 'bounced'], true)) {
        begin_action('retry', $job['id']);
        echo '<button class="button">Retry email</button></form>';
    }
}
function screen(): void {
    global $wpdb;
    if (!current_user_can(CAP)) {
        wp_die('Reservation staff access required.', '', ['response' => 403]);
    }
    $env = mode();
    $view = sanitize_key($_GET['view'] ?? (!empty($_GET['attention']) ? 'attention' : ''));
    $attention = $view === 'attention';
    $page = max(1, absint($_GET['paged'] ?? 1));
    $book = table('bookings');
    $mail = table('mail');
    $sessions = table('sessions');
    $where = $wpdb->prepare('b.environment=%s', $env) . ($view === 'archived' ? ' AND b.archived_at IS NOT NULL' : ' AND b.archived_at IS NULL');
    if ($attention) {
        $where .= " AND (b.review<>'' OR EXISTS (SELECT 1 FROM $mail m WHERE m.ref=b.ref AND m.state IN ('failed','bounced','uncertain'))
            OR EXISTS (SELECT 1 FROM $sessions s WHERE s.ref=b.ref AND s.issue<>'' AND s.reviewed_by IS NULL)
            OR EXISTS (SELECT 1 FROM " . table('charges') . " c WHERE c.ref=b.ref AND c.status IN ('failed','uncertain')))";
    }
    $rows = $wpdb->get_results($wpdb->prepare("SELECT b.* FROM $book b WHERE $where ORDER BY b.created_at DESC,b.ref LIMIT 21 OFFSET %d", ($page - 1) * 20), ARRAY_A);
    echo '<div class="wrap"><h1>Reservation payments</h1>';
    if (isset($_GET['saved'])) {
        echo '<div class="notice notice-success"><p>' . ($_GET['saved'] === 'resent' ? 'Saved. The payment request email was queued again.' : 'Saved.') . '</p></div>';
    }
    $edit = sanitize_key($_GET['edit'] ?? '');
    if ($edit && ($editing = booking($edit)) && $editing['environment'] === $env) {
        edit_form($editing);
        echo '</div>';
        return;
    }
    if ($env !== 'live' || !sending_enabled()) {
        echo '<div class="notice notice-info"><p>' . esc_html(($env === 'preview' || !sending_enabled())
            ? 'Email preview is on. Messages are saved here for staff to read.' : 'Stripe test mode. Email is limited to the configured test recipients.') . '</p></div>';
    }
    if (local_test_allowed()) {
        $token = sanitize_key($_GET['staff_test'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/D', $token) && wp_is_uuid(get_option('paesanos_staff_test_' . $token, ''))) {
            echo '<div class="notice notice-success"><p>Resend accepted the staff test email. Inbox arrival is unconfirmed.</p></div>';
        }
        begin_action('frankie_test', bin2hex(random_bytes(16)));
        $ready = frankie_test_key() !== '';
        echo '<button class="button" ' . disabled(!$ready, true, false) . '>Send test email to Frankie</button>
            <p>' . ($ready ? 'Sends a real email only to ' . esc_html(REPLY_TO) . ', with no checkout link.' :
            'The local Resend key is missing or unreadable.') . '</p></form><hr>';
    }
    if (mode() !== 'preview' && !defined('PAESANOS_TRIAL_LINK')) {
        begin_action('trial_settings', 'link');
        echo '<details' . (trial_ready() ? '' : ' open') . '><summary>$1 test link</summary><p>
            <label>Payment Link URL <input type="url" name="trial_link" size="50" value="' . esc_attr(trial_cfg('TRIAL_LINK')) . '"></label>
            <label>Payment Link ID <input name="trial_link_id" size="36" value="' . esc_attr(trial_cfg('TRIAL_LINK_ID')) . '"></label>
            <button class="button">Save $1 test link</button></p></details></form>';
    }
    if (trial_ready()) {
        begin_action('trial', bin2hex(random_bytes(16)));
        echo '<button class="button">Send $1 test to Frankie</button>
            <p>Emails a real $1 checkout link to ' . esc_html(REPLY_TO) . ' only. No-show charges on a test booking are $1 per guest.</p></form><hr>';
    }
    echo '<p>Check the reservation book and record the agreed seating before sending a payment request.</p>';
    $known = all_customers();
    $picked = absint($_GET['customer'] ?? 0) ? customer(absint($_GET['customer'])) : null;
    begin_action('create', bin2hex(random_bytes(16)));
    echo '<p><label><strong>Customer email</strong> <input type="email" name="recipient" id="paesanos-recipient" maxlength="254" required list="paesanos-customers" autocomplete="off" value="' .
        esc_attr($picked['email'] ?? '') . '"></label> ';
    guest_inputs($picked ? ['guest_name' => $picked['name'], 'phone' => $picked['phone']] : []);
    echo '</p><datalist id="paesanos-customers">';
    $lookup = [];
    foreach ($known as $c) {
        echo '<option value="' . esc_attr($c['email']) . '">' . esc_html($c['name']) . '</option>';
        $lookup[$c['email']] = ['name' => $c['name'], 'phone' => $c['phone']];
    }
    echo '</datalist><p>';
    details_inputs();
    echo '</p><button class="button button-primary">Send payment link</button></form>';
    // Fill in the name and phone of a saved customer once their email is chosen. Typed values are kept.
    echo '<script>(function(){var c=' . wp_json_encode($lookup, JSON_HEX_TAG | JSON_HEX_AMP) . ';var e=document.getElementById("paesanos-recipient");
        e.addEventListener("change",function(){var g=c[e.value.trim().toLowerCase()];if(!g){return;}["guest_name","phone"].forEach(function(k){
        var f=e.form.elements[k];if(f&&!f.value){f.value=g[k==="guest_name"?"name":"phone"];}});});})();</script>';
    $views = ['' => 'All requests', 'attention' => 'Needs attention', 'archived' => 'Archived'];
    $links = [];
    foreach ($views as $key => $label) {
        $links[] = $key === $view ? '<strong>' . esc_html($label) . '</strong>' : '<a href="' . esc_url(page_url($key ? ['view' => $key] : [])) . '">' . esc_html($label) . '</a>';
    }
    echo '<hr><h2>Requests</h2><p>' . implode(' | ', $links) . '</p>
        <table class="widefat striped"><thead><tr><th>Booking</th><th>Payment</th><th>Payment request email</th><th>Confirmation email</th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="4">No matching requests.</td></tr>';
    }
    foreach (array_slice($rows, 0, 20) as $row) {
        $ref = $row['ref'];
        $jobs = $wpdb->get_results($wpdb->prepare("SELECT * FROM $mail WHERE ref=%s", $ref), ARRAY_A);
        $jobs = array_column($jobs, null, 'kind');
        $payment = ['awaiting' => 'Awaiting payment', 'processing' => 'Processing', 'paid' => 'Paid'][$row['payment']];
        echo '<tr><td>' . (is_trial($row) ? '<strong>$1 TEST</strong><br>' : '') . ($row['guest_name'] !== '' ? '<strong>' . esc_html($row['guest_name']) . '</strong><br>' . esc_html($row['recipient']) :
            '<strong>' . esc_html($row['recipient']) . '</strong>') . ($row['phone'] !== '' ? '<br>' . esc_html($row['phone']) : '') . '<br>Ref ' . esc_html(substr($ref, 0, 12)) . '<br>' .
            esc_html(implode(' · ', array_filter([$row['book_date'], $row['book_time'], $row['party_size'] ? 'Party of ' . $row['party_size'] : '']))) .
            '<br><small>Created ' . esc_html(get_date_from_gmt($row['created_at'], 'M j, Y g:i a')) . '</small>';
        echo '<div style="margin-top:8px"><a class="button button-small" href="' . esc_url(page_url(['edit' => $ref])) . '">Edit</a> ';
        $archived = $row['archived_at'] !== null;
        begin_action($archived ? 'restore' : 'archive', $ref, true);
        echo '<button class="button button-small">' . ($archived ? 'Restore' : 'Archive') . '</button></form></div>';
        echo '</td><td>' . esc_html($payment);
        if ($row['review']) {
            echo '<p><strong>Needs attention</strong><br>' . esc_html($row['review']) . '</p><p>Stripe session: ' . esc_html($row['paid_session']) . '</p>';
            $raw = $wpdb->get_var($wpdb->prepare("SELECT fields FROM $sessions WHERE session_id=%s", $row['paid_session']));
            foreach (json_decode($raw ?: '{}', true) as $key => $value) {
                echo '<div>Checkout ' . esc_html(DETAIL_NAMES[$key] ?? $key) . ': ' . esc_html($value) . '</div>';
            }
            begin_action('release', $ref);
            echo '<p>Verify the correct details in the reservation book.</p>';
            details_inputs($row);
            echo ' <button class="button">Confirm reviewed details</button></form>';
        }
        display_no_show($row);
        echo '</td><td>';
        display_mail($jobs['request'] ?? null, 'Pending');
        echo '</td><td>';
        display_mail($jobs['confirmation'] ?? null, $row['review'] ? 'Held for review' : 'Pending payment');
        echo '</td></tr>';
    }
    echo '</tbody></table><p>';
    foreach (['Previous' => $page - 1, 'Next' => count($rows) > 20 ? $page + 1 : 0] as $label => $n) {
        if ($n > 0) {
            echo '<a class="button" href="' . esc_url(page_url(['paged' => $n, 'view' => $view])) . '">' . esc_html($label) . '</a> ';
        }
    }
    echo '</p>';
    $issues = $wpdb->get_results($wpdb->prepare("SELECT session_id,ref,issue FROM $sessions WHERE environment=%s AND issue<>'' AND reviewed_by IS NULL ORDER BY updated_at LIMIT 25", $env), ARRAY_A);
    if ($issues) {
        echo '<h2>Payments needing attention</h2><ul>';
        foreach ($issues as $issue) {
            echo '<li>' . esc_html($issue['issue']) . ' · ' . esc_html($issue['session_id']) . ' · ' . esc_html(substr($issue['ref'], 0, 12));
            begin_action('ack', $issue['session_id']);
            echo '<button class="button">Mark reviewed</button></form></li>';
        }
        echo '</ul>';
    }
    echo '</div>';
}
