<?php
/**
 * Plugin Name: Paesano’s Reservation Payments
 * Description: Staff payment requests and verified reservation confirmations.
 * Version: 0.2.1
 * Requires PHP: 8.1
 */
namespace Paesanos\Reservations;

defined('ABSPATH') || exit;
const CAP = 'manage_paesanos_reservations';
const REPLY_TO = 'frankie@paesanositalian.com';
const SENDER = 'Paesano’s Italian <reservations@paesanositalian.com>';
const LIVE_LINK = 'https://buy.stripe.com/dRm6oJ8V1618cyn11s7N600';
const JOB_HOOK = 'paesanos_reservation_mail';
const SCHEMA_VERSION = 4;

foreach (['store', 'bookings', 'payments', 'noshow', 'mail', 'customers', 'admin'] as $module) {
    require_once __DIR__ . '/includes/' . $module . '.php';
}
function cfg(string $key, $default = '') {
    $name = 'PAESANOS_' . $key;
    return defined($name) ? constant($name) : $default;
}
function mode(): string {
    $mode = cfg('MODE', 'preview');
    if (!in_array($mode, ['preview', 'test', 'live'], true)) {
        throw new \RuntimeException('Unknown payment environment.');
    }
    return $mode;
}
function sending_enabled(): bool {
    return cfg('SEND_EMAIL', false) === true && mode() !== 'preview';
}
function require_payment_configuration(): void {
    if (mode() === 'preview') {
        return;
    }
    sdk();
    $prefix = mode() === 'live' ? 'live' : 'test';
    if (!preg_match('/^(?:sk|rk)_' . $prefix . '_/', cfg('STRIPE_KEY')) ||
        !str_starts_with(cfg('ACCOUNT_ID'), 'acct_') || !str_starts_with(cfg('LINK_ID'), 'plink_') ||
        !str_starts_with(cfg('STRIPE_WEBHOOK_SECRET'), 'whsec_')) {
        throw new \RuntimeException('Configure the Stripe account, mode-specific key, Payment Link ID and webhook secret.');
    }
    if (sending_enabled() && (!cfg('RESEND_KEY') || !str_starts_with(cfg('RESEND_WEBHOOK_SECRET'), 'whsec_'))) {
        throw new \RuntimeException('Configure the email provider and delivery webhook before enabling sends.');
    }
}
function link_base(): string {
    if (mode() === 'preview') {
        return 'https://example.invalid/preview-checkout';
    }
    if (mode() === 'live') {
        return LIVE_LINK;
    }
    $link = cfg('TEST_LINK');
    if (!preg_match('~^https://buy\.stripe\.com/test_[a-zA-Z0-9]+$~D', $link)) {
        throw new \RuntimeException('Configure the test Payment Link.');
    }
    return $link;
}
// A $1 test booking uses its own live Payment Link and is sent only to Frankie.
// The link can come from wp-config or from the staff screen. Neither value is secret.
function trial_cfg(string $key): string {
    return (string) (defined('PAESANOS_' . $key) ? cfg($key) : get_option('paesanos_' . strtolower($key), ''));
}
function save_trial_link(string $url, string $id): void {
    $url = trim($url);
    $id = trim($id);
    if (!preg_match('~^https://buy\.stripe\.com/[a-zA-Z0-9_]+$~D', $url) || !preg_match('/^plink_[a-zA-Z0-9]+$/D', $id)) {
        throw new \InvalidArgumentException('Enter the full https://buy.stripe.com/... link and its plink_ ID.');
    }
    update_option('paesanos_trial_link', $url, false);
    update_option('paesanos_trial_link_id', $id, false);
}
function trial_ready(): bool {
    return mode() !== 'preview' && str_starts_with(trial_cfg('TRIAL_LINK_ID'), 'plink_') &&
        (bool) preg_match('~^https://buy\.stripe\.com/[a-zA-Z0-9_]+$~D', trial_cfg('TRIAL_LINK'));
}
function is_trial(array $booking): bool {
    return !empty($booking['trial']);
}
function fee_cents(array $booking): int {
    return is_trial($booking) ? 100 : 5000;
}
function no_show_cents(array $booking): int {
    return is_trial($booking) ? 100 : 2000;
}
function dollars(int $cents): string {
    return '$' . ($cents % 100 ? number_format($cents / 100, 2) : (string) intdiv($cents, 100));
}
function link_id_for(array $booking): string {
    return is_trial($booking) ? trial_cfg('TRIAL_LINK_ID') : cfg('LINK_ID');
}
function link_for(array $booking): string {
    if (is_trial($booking)) {
        if (!trial_ready()) {
            throw new \RuntimeException('Configure the $1 test Payment Link.');
        }
        return trial_cfg('TRIAL_LINK');
    }
    return link_base();
}
function sdk(): void {
    $path = __DIR__ . '/vendor/autoload.php';
    if (!is_file($path)) {
        throw new \RuntimeException('Install the locked Composer dependencies.');
    }
    require_once $path;
}
register_activation_hook(__FILE__, __NAMESPACE__ . '\\activate');
// Updating the plugin files does not rerun activation, so add new tables on the next admin visit.
add_action('admin_init', static function () {
    if ((int) get_option('paesanos_schema', 1) < SCHEMA_VERSION) {
        activate();
    }
});
register_deactivation_hook(__FILE__, static function () {
    wp_clear_scheduled_hook(JOB_HOOK);
});
add_filter('cron_schedules', static function ($schedules) {
    $schedules['paesanos_minute'] = ['interval' => 60, 'display' => 'Every minute'];
    return $schedules;
});
add_action(JOB_HOOK, __NAMESPACE__ . '\\work_mail');
add_action('rest_api_init', static function () {
    foreach (['stripe' => 'stripe_hook', 'delivery' => 'delivery_hook'] as $route => $function) {
        register_rest_route('paesanos/v1', '/' . $route, [
            'methods' => 'POST', 'callback' => __NAMESPACE__ . '\\' . $function,
            'permission_callback' => '__return_true', // Each handler authenticates the signed body.
        ]);
    }
});
