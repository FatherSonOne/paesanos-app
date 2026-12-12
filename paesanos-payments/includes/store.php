<?php
namespace Paesanos\Reservations;
defined('ABSPATH') || exit;

function table(string $name): string {
    global $wpdb;
    return $wpdb->prefix . 'paesanos_' . $name;
}
function checked($result) {
    if ($result === false) {
        throw new \RuntimeException('Reservation database operation failed.');
    }
    return $result;
}
function atomic(callable $fn) {
    global $wpdb;
    checked($wpdb->query('START TRANSACTION'));
    try {
        $result = $fn();
        checked($wpdb->query('COMMIT'));
        return $result;
    } catch (\Throwable $e) {
        $wpdb->query('ROLLBACK');
        throw $e;
    }
}
function activate(): void {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $schema = [
        'bookings' => "ref char(32) NOT NULL,
            environment varchar(8) NOT NULL,
            recipient varchar(254) NOT NULL,
            created_by bigint unsigned NOT NULL,
            created_at datetime NOT NULL,
            book_date varchar(10) NOT NULL DEFAULT '',
            book_time varchar(5) NOT NULL DEFAULT '',
            party_size varchar(5) NOT NULL DEFAULT '',
            payment varchar(16) NOT NULL DEFAULT 'awaiting',
            paid_session varchar(255) DEFAULT NULL,
            trial tinyint(1) NOT NULL DEFAULT 0,
            review varchar(255) NOT NULL DEFAULT '',
            resolved_by bigint unsigned DEFAULT NULL,
            resolved_at datetime DEFAULT NULL,
            guest_name varchar(120) NOT NULL DEFAULT '',
            phone varchar(32) NOT NULL DEFAULT '',
            archived_at datetime DEFAULT NULL,
            PRIMARY KEY  (ref),
            KEY recent (created_at)",
        'customers' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
            email varchar(254) NOT NULL,
            name varchar(120) NOT NULL DEFAULT '',
            phone varchar(32) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email (email(191))",
        'events' => "event_id varchar(191) NOT NULL,
            PRIMARY KEY  (event_id)",
        'sessions' => "session_id varchar(191) NOT NULL,
            environment varchar(8) NOT NULL,
            ref varchar(200) NOT NULL,
            intent_id varchar(191) NOT NULL DEFAULT '',
            amount bigint NOT NULL,
            currency varchar(10) NOT NULL,
            fields text NOT NULL,
            issue varchar(255) NOT NULL DEFAULT '',
            updated_at datetime NOT NULL,
            reviewed_by bigint unsigned DEFAULT NULL,
            PRIMARY KEY  (session_id),
            KEY booking (ref)",
        'charges' => "ref char(32) NOT NULL,
            environment varchar(8) NOT NULL,
            guests int unsigned NOT NULL,
            amount bigint NOT NULL,
            status varchar(16) NOT NULL,
            intent_id varchar(191) NOT NULL DEFAULT '',
            error varchar(255) NOT NULL DEFAULT '',
            created_by bigint unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime DEFAULT NULL,
            PRIMARY KEY  (ref)",
        'mail' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
            ref char(32) NOT NULL,
            kind varchar(16) NOT NULL,
            state varchar(16) NOT NULL,
            updated_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            payload mediumtext NOT NULL,
            provider_id varchar(191) DEFAULT NULL,
            attempts int unsigned NOT NULL DEFAULT 0,
            generation int unsigned NOT NULL DEFAULT 1,
            first_try datetime DEFAULT NULL,
            next_try datetime NOT NULL,
            last_error varchar(255) NOT NULL DEFAULT '',
            opened_at datetime DEFAULT NULL,
            clicked_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY logical_message (ref,kind),
            UNIQUE KEY provider_id (provider_id),
            KEY due (state,next_try)"
    ];
    foreach ($schema as $name => $columns) {
        $t = table($name);
        dbDelta("CREATE TABLE $t ($columns) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';');
        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t)))) {
            throw new \RuntimeException('Could not install reservation payment tables.');
        }
    }
    update_option('paesanos_schema', SCHEMA_VERSION, false);
    add_role('paesanos_reservations', 'Reservation staff', ['read' => true, CAP => true]);
    get_role('administrator')->add_cap(CAP);
    if (!wp_next_scheduled(JOB_HOOK)) {
        wp_schedule_event(time() + 60, 'paesanos_minute', JOB_HOOK);
    }
}
function booking(string $ref, bool $lock = false): ?array {
    global $wpdb;
    $sql = 'SELECT * FROM ' . table('bookings') . ' WHERE ref=%s' . ($lock ? ' FOR UPDATE' : '');
    $row = $wpdb->get_row($wpdb->prepare($sql, $ref), ARRAY_A);
    if ($wpdb->last_error) {
        throw new \RuntimeException('Could not read reservation.');
    }
    return $row;
}
