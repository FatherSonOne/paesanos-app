<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

// Saved guest contact details. Staff-only personal information; never sent to Stripe or Resend.
function clean_name(string $name): string {
    $name = trim(sanitize_text_field($name));
    if (mb_strlen($name) > 120) {
        throw new \InvalidArgumentException('Keep the guest name under 120 characters.');
    }
    return $name;
}
function clean_phone(string $phone): string {
    $phone = trim($phone);
    if ($phone !== '' && !preg_match('/^[0-9+().\- ]{7,32}$/D', $phone)) {
        throw new \InvalidArgumentException('Check the phone number. Use digits, spaces, + ( ) - or .');
    }
    return $phone;
}
function clean_email(string $email): string {
    $email = strtolower(trim($email));
    if (!is_email($email) || strlen($email) > 254) {
        throw new \InvalidArgumentException('Enter a valid guest email address.');
    }
    return $email;
}
// Adds or refreshes a saved customer. Blank name or phone never erases a saved value.
function remember_customer(string $email, string $name, string $phone): void {
    global $wpdb;
    $sql = 'INSERT INTO ' . table('customers') . ' (email,name,phone,created_at,updated_at) VALUES (%s,%s,%s,UTC_TIMESTAMP(),UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE name=IF(VALUES(name)<>\'\',VALUES(name),name), phone=IF(VALUES(phone)<>\'\',VALUES(phone),phone), updated_at=UTC_TIMESTAMP()';
    checked($wpdb->query($wpdb->prepare($sql, strtolower($email), $name, $phone)));
}
function customer(int $id): ?array {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('customers') . ' WHERE id=%d', $id), ARRAY_A);
}
function save_customer(int $id, array $input): void {
    global $wpdb;
    $values = ['email' => clean_email((string) ($input['email'] ?? '')), 'name' => clean_name((string) ($input['name'] ?? '')),
        'phone' => clean_phone((string) ($input['phone'] ?? '')), 'updated_at' => gmdate('Y-m-d H:i:s')];
    $t = table('customers');
    $other = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE email=%s", $values['email']));
    if ($other && $other !== $id) {
        throw new \InvalidArgumentException('Another saved customer already uses that email.');
    }
    if ($id) {
        if (!customer($id)) {
            throw new \InvalidArgumentException('Unknown customer.');
        }
        checked($wpdb->update($t, $values, ['id' => $id]));
    } else {
        checked($wpdb->insert($t, $values + ['created_at' => $values['updated_at']]));
    }
}
function delete_customer(int $id): void {
    global $wpdb;
    checked($wpdb->delete(table('customers'), ['id' => $id]));
}
function all_customers(string $search = ''): array {
    global $wpdb;
    $t = table('customers');
    $where = '1=1';
    if ($search !== '') {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $where = $wpdb->prepare('(name LIKE %s OR email LIKE %s OR phone LIKE %s)', $like, $like, $like);
    }
    $rows = $wpdb->get_results("SELECT * FROM $t WHERE $where ORDER BY updated_at DESC LIMIT 500", ARRAY_A);
    if ($wpdb->last_error) {
        throw new \RuntimeException('Could not read customers.');
    }
    return $rows;
}
add_action('admin_menu', static function () {
    add_submenu_page('paesanos-payments', 'Requests', 'Requests', CAP, 'paesanos-payments', __NAMESPACE__ . '\\screen');
    add_submenu_page('paesanos-payments', 'Customers', 'Customers', CAP, 'paesanos-customers', __NAMESPACE__ . '\\customers_screen');
}, 11);
function customers_url(array $args = []): string {
    return add_query_arg(['page' => 'paesanos-customers'] + $args, admin_url('admin.php'));
}
function customers_screen(): void {
    global $wpdb;
    if (!current_user_can(CAP)) {
        wp_die('Reservation staff access required.', '', ['response' => 403]);
    }
    $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
    $editing = absint($_GET['edit'] ?? 0);
    $current = $editing ? customer($editing) : null;
    echo '<div class="wrap"><h1>Customers</h1>';
    if (isset($_GET['saved'])) {
        echo '<div class="notice notice-success"><p>Saved.</p></div>';
    }
    echo '<p>Guests are saved here automatically when you send a payment request. Contact details stay in WP Admin and are never sent to Stripe.</p>';
    echo '<h2>' . ($current ? 'Edit customer' : 'Add customer') . '</h2>';
    begin_action('customer_save', (string) ($current['id'] ?? 0));
    echo '<p><label>Name <input name="name" maxlength="120" value="' . esc_attr($current['name'] ?? '') . '"></label>
        <label>Email <input type="email" name="email" maxlength="254" required value="' . esc_attr($current['email'] ?? '') . '"></label>
        <label>Phone <input type="tel" name="phone" maxlength="32" value="' . esc_attr($current['phone'] ?? '') . '"></label>
        <button class="button button-primary">' . ($current ? 'Save changes' : 'Add customer') . '</button>';
    if ($current) {
        echo ' <a class="button" href="' . esc_url(customers_url()) . '">Cancel</a>';
    }
    echo '</p></form><hr>';
    echo '<form method="get"><input type="hidden" name="page" value="paesanos-customers">
        <p><label>Search <input type="search" name="s" value="' . esc_attr($search) . '"></label> <button class="button">Search</button></p></form>';
    $rows = all_customers($search);
    $book = table('bookings');
    echo '<table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Requests</th><th></th></tr></thead><tbody>';
    if (!$rows) {
        echo '<tr><td colspan="5">No saved customers yet.</td></tr>';
    }
    foreach ($rows as $row) {
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $book WHERE environment=%s AND LOWER(recipient)=%s", mode(), $row['email']));
        echo '<tr><td>' . esc_html($row['name'] ?: '—') . '</td><td>' . esc_html($row['email']) . '</td><td>' . esc_html($row['phone']) .
            '</td><td>' . $count . '</td><td>
            <a class="button" href="' . esc_url(page_url(['customer' => $row['id']])) . '">New request</a>
            <a class="button" href="' . esc_url(customers_url(['edit' => $row['id']])) . '">Edit</a> ';
        begin_action('customer_delete', (string) $row['id'], true);
        echo '<button class="button-link-delete" onclick="return confirm(\'Delete this saved customer? Past requests are kept.\')">Delete</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
}
