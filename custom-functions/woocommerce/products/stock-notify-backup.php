<?php
/** Durable database-to-Sheets backup, reusing subscription rows with bounded jobs and revision guards. */
if (!defined('ABSPATH')) exit;
add_action('hithean_stock_notify_backup_tick', 'hithean_stock_notify_backup_tick');

/** Identify the current backup destination and explicitly requested full rebackup generation. */
function hithean_stock_notify_backup_target(array $settings): string
{
    return hash('sha256', implode('|', [$settings['sheet_url'], $settings['tab'], $settings['endpoint'], $settings['backup_generation'] ?? '']));
}

/** Schedule backup separately from order-independent customer notification work. */
function hithean_stock_notify_backup_schedule(int $delay = 300): void
{
    if (hithean_stock_notify_storage()['mode'] !== 'database_sheets' || !get_option('hithean_stock_notify_schema')) return;
    $next = wp_next_scheduled('hithean_stock_notify_backup_tick');
    if ($next && $next <= time() + $delay) return;
    if ($next) wp_unschedule_event($next, 'hithean_stock_notify_backup_tick');
    wp_schedule_single_event(time() + $delay, 'hithean_stock_notify_backup_tick');
}

/** Mark a changed local state without copying its contact into another local entity. */
function hithean_stock_notify_backup_dirty(int $id): void
{
    if (hithean_stock_notify_storage()['mode'] !== 'database_sheets') return;
    global $wpdb;
    if ($wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}hithean_stock_notify SET backup_revision=backup_revision+1, backup_state='pending', backup_attempts=0, backup_next_at=%s, backup_error='' WHERE id=%d", gmdate('Y-m-d H:i:s'), $id)) === false) {
        error_log('Stock notify backup state update failed: ' . $wpdb->last_error);
    }
    hithean_stock_notify_backup_schedule();
}

/** Bound retry delays while preserving unacknowledged rows until the existing retention deadline. */
function hithean_stock_notify_backup_retry_delay(int $attempts): int
{
    return min(DAY_IN_SECONDS, 300 * (2 ** min(9, max(0, $attempts))));
}

/** Seed at most 100 existing rows and send at most five backups, with a time budget and one worker lock. */
function hithean_stock_notify_backup_tick(): void
{
    $settings = hithean_stock_notify_storage();
    if ($settings['mode'] !== 'database_sheets' || !get_option('hithean_stock_notify_schema')) return;
    if (!hithean_stock_notify_sheets_ready($settings)) { hithean_stock_notify_backup_schedule(HOUR_IN_SECONDS); return; }
    hithean_stock_notify_install();
    if (get_option('hithean_stock_notify_schema') !== HITHEAN_STOCK_NOTIFY_SCHEMA) return;
    global $wpdb;
    $table = $wpdb->prefix . 'hithean_stock_notify';
    $lock = 'hsn_backup_' . md5($table);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) return;
    $target = hithean_stock_notify_backup_target($settings);
    $started = microtime(true);
    try {
        // This indexed bounded UPDATE also exports pre-existing local rows when backup is first enabled.
        if ($wpdb->query($wpdb->prepare("UPDATE $table SET backup_target=%s, backup_state='pending', backup_attempts=0, backup_next_at=%s, backup_error='' WHERE backup_target<>%s AND expires_at>=%s LIMIT 100", $target, gmdate('Y-m-d H:i:s'), $target, gmdate('Y-m-d H:i:s'))) === false) {
            error_log('Stock notify backup seed failed: ' . $wpdb->last_error);
            hithean_stock_notify_backup_schedule();
            return;
        }
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE backup_state='pending' AND backup_next_at<=%s AND expires_at>=%s AND backup_target=%s ORDER BY backup_next_at,id LIMIT 5", gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'), $target));
        if ($rows === null) { error_log('Stock notify backup read failed: ' . $wpdb->last_error); hithean_stock_notify_backup_schedule(); return; }
        foreach ($rows as $row) {
            if (microtime(true) - $started > 8) break;
            // Stop a running batch if an administrator changes or disables its destination.
            $current = hithean_stock_notify_storage();
            if ($current['mode'] !== 'database_sheets' || hithean_stock_notify_backup_target($current) !== $target) break;
            $sent = hithean_stock_notify_send_to_sheets(wc_get_product($row->product_id), [$row->channel, $row->contact], $settings, (array) $row);
            if ($sent === true) {
                $result = $wpdb->query($wpdb->prepare("UPDATE $table SET backup_state='synced', backup_attempts=0, backup_error='', backup_next_at=%s WHERE id=%d AND backup_revision=%d AND backup_target=%s", gmdate('Y-m-d H:i:s'), $row->id, $row->backup_revision, $target));
            } else {
                $next = gmdate('Y-m-d H:i:s', time() + hithean_stock_notify_backup_retry_delay((int) $row->backup_attempts));
                $result = $wpdb->query($wpdb->prepare("UPDATE $table SET backup_state='pending', backup_attempts=LEAST(65535,backup_attempts+1), backup_next_at=%s, backup_error='delivery_unconfirmed' WHERE id=%d AND backup_revision=%d AND backup_target=%s", $next, $row->id, $row->backup_revision, $target));
            }
            if ($result === false) error_log('Stock notify backup acknowledgement update failed: ' . $wpdb->last_error);
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    if ($wpdb->get_var("SELECT id FROM $table WHERE backup_state='pending' LIMIT 1")
        || $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE backup_target<>%s AND expires_at>=%s LIMIT 1", $target, gmdate('Y-m-d H:i:s')))) hithean_stock_notify_backup_schedule();
}
