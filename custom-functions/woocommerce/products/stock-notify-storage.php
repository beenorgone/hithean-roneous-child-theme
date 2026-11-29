<?php
/** Subscription destination adapters; Sheets mode never persists contacts locally or falls back to SQL. */
if (!defined('ABSPATH')) exit;

/** Read the single destination configuration, with database as the existing default. */
function hithean_stock_notify_storage(): array
{
    $raw = (array) get_option('hithean_stock_notify_storage', []);
    return [
        'mode' => isset($raw['mode']) ? (in_array($raw['mode'], ['database', 'sheets', 'database_sheets'], true) ? $raw['mode'] : 'disabled') : 'database',
        'backup_generation' => (string) ($raw['backup_generation'] ?? ''),
        'sheet_url' => (string) ($raw['sheet_url'] ?? ''),
        'tab' => (string) ($raw['tab'] ?? 'Báo hàng'),
        'endpoint' => (string) ($raw['endpoint'] ?? ''),
        'secret' => (string) ($raw['secret'] ?? ''),
    ];
}

/** Decide whether subscriptions and notification jobs belong to the local database. */
function hithean_stock_notify_uses_database(): bool
{
    return in_array(hithean_stock_notify_storage()['mode'], ['database', 'database_sheets'], true);
}

/** Validate the shared Google connection independently from local signup readiness. */
function hithean_stock_notify_sheets_ready(array $settings): bool
{
    return hithean_stock_notify_sheet_id($settings['sheet_url']) !== ''
        && hithean_stock_notify_endpoint_valid($settings['endpoint']) && $settings['tab'] !== ''
        && (bool) preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $settings['secret']);
}

/** Extract a Google spreadsheet identifier without accepting other hosts or executable URLs. */
function hithean_stock_notify_sheet_id(string $url): string
{
    return preg_match('~^https://docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]{10,150})(?:/edit(?:[?#][^\s]*)?|/)?$~D', $url, $match) ? $match[1] : '';
}

/** Permit only deployed Google Apps Script endpoints, without credentials or query strings. */
function hithean_stock_notify_endpoint_valid(string $url): bool
{
    return (bool) preg_match('~^https://script\.google\.com/macros/s/[A-Za-z0-9_-]{10,250}/exec$~D', $url);
}

/** Resolve readiness before accepting a form, including configurations saved for later setup. */
function hithean_stock_notify_storage_ready(array $settings): bool
{
    return in_array($settings['mode'], ['database', 'database_sheets'], true)
        || ($settings['mode'] === 'sheets' && hithean_stock_notify_sheets_ready($settings));
}

/** Explain the actual follow-up policy without exposing integration details to customers. */
function hithean_stock_notify_help(): string
{
    if (hithean_stock_notify_storage()['mode'] === 'database_sheets') return 'Email: thông báo tự động. SĐT: nhân sự liên hệ. Thông tin đăng ký dùng để thông báo khi có hàng.';
    return hithean_stock_notify_uses_database()
        ? 'Email: thông báo tự động. SĐT: nhân sự liên hệ. Đăng ký được lưu tối đa 180 ngày.'
        : 'Chúng tôi sẽ liên hệ qua email hoặc SĐT khi sản phẩm có hàng trở lại.';
}

/** Send directly and require a matching durable acknowledgement; never log contacts, tokens or response bodies. */
function hithean_stock_notify_send_to_sheets($product, array $contact, array $settings, array $snapshot = [])
{
    if (!hithean_stock_notify_sheets_ready($settings) || !in_array($settings['mode'], ['sheets', 'database_sheets'], true)) {
        return new WP_Error('stock_destination_unavailable', 'Chức năng đăng ký đang được chuẩn bị. Vui lòng thử lại sau.');
    }
    $id = $product instanceof WC_Product ? $product->get_id() : (int) ($snapshot['product_id'] ?? 0);
    if (!$id) return new WP_Error('stock_missing_product');
    $sheet_id = hithean_stock_notify_sheet_id($settings['sheet_url']);
    $key = hash_hmac('sha256', implode('|', [home_url('/'), $sheet_id, $settings['tab'], $id, $contact[0], $contact[1]]), wp_salt('auth'));
    $payload = [
        'version' => 1, 'event' => $snapshot ? 'stock_notify.backup' : 'stock_notify.subscribed', 'subscription_key' => $key,
        'spreadsheet_id' => $sheet_id, 'tab' => $settings['tab'], 'secret' => $settings['secret'],
        'product_id' => $id, 'product_name' => $product instanceof WC_Product ? $product->get_name() : 'Sản phẩm #' . $id,
        'product_url' => get_permalink($id), 'source_url' => home_url('/'),
        'channel' => $contact[0], 'contact' => $contact[1], 'consent' => true,
        'registered_at' => gmdate('c'),
    ];
    if ($snapshot) $payload += [
        'local_id' => (int) $snapshot['id'], 'local_state' => $snapshot['state'],
        'expires_at' => $snapshot['expires_at'], 'backup_revision' => (int) $snapshot['backup_revision'],
        'updated_at' => $snapshot['updated_at'], 'backup_generation' => $settings['backup_generation'] ?? '',
        'local_attempts' => (int) $snapshot['attempts'],
    ];
    $response = wp_safe_remote_post($settings['endpoint'], [
        'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 8192,
        'headers' => ['Content-Type' => 'application/json'], 'body' => wp_json_encode($payload),
    ]);
    // ContentService redirects its result to Google. Follow only that GET; never forward the POST secret.
    if (!is_wp_error($response) && in_array(wp_remote_retrieve_response_code($response), [301, 302, 303], true)) {
        $location = wp_remote_retrieve_header($response, 'location');
        if (is_string($location) && preg_match('~^https://script\.googleusercontent\.com/macros/echo\?[^\s#]+$~D', $location)) {
            $response = wp_safe_remote_get($location, ['timeout' => 5, 'redirection' => 0, 'limit_response_size' => 8192]);
        } else {
            $response = new WP_Error('stock_redirect_rejected');
        }
    }
    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($data) && ($data['ok'] ?? null) === true
            && ($data['spreadsheet_id'] ?? '') === $sheet_id && ($data['subscription_key'] ?? '') === $key
            && ($data['tab'] ?? '') === $settings['tab']
            && (!$snapshot || ($data['backup_revision'] ?? null) === (int) $snapshot['backup_revision'])) return true;
    }
    error_log('Stock notify Google Sheets delivery was not acknowledged. The configured Google destination did not confirm the write.');
    return new WP_Error('stock_delivery_unconfirmed', 'Chưa xác nhận được đăng ký. Vui lòng thử lại; nếu đã nhận, hệ thống sẽ gộp đăng ký trùng.');
}

/** Validate destination settings while allowing an incomplete Sheets draft for external setup later. */
function hithean_stock_notify_validate_storage(array $input, array $previous)
{
    $mode = is_string($input['mode'] ?? null) ? $input['mode'] : '';
    if (!in_array($mode, ['database', 'sheets', 'database_sheets'], true)) return new WP_Error('invalid_mode', 'Chọn nơi nhận đăng ký hợp lệ.');
    // Selecting local storage must not erase or be blocked by an inactive Sheets configuration.
    if ($mode === 'database') return array_merge($previous, ['mode' => 'database']);
    $settings = ['mode' => $mode, 'backup_generation' => $previous['backup_generation'] ?? ''];
    foreach (['sheet_url', 'tab', 'endpoint', 'secret'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field])) return new WP_Error('invalid_field', 'Cấu hình không hợp lệ.');
        $settings[$field] = trim(wp_unslash($input[$field] ?? $previous[$field] ?? ''));
    }
    if ($settings['secret'] === '') $settings['secret'] = $previous['secret'];
    if (!empty($input['clear_secret'])) $settings['secret'] = '';
    if ($settings['sheet_url'] !== '') {
        $id = hithean_stock_notify_sheet_id($settings['sheet_url']);
        if (!$id) return new WP_Error('invalid_sheet', 'Dùng link Google Sheets dạng https://docs.google.com/spreadsheets/d/ID/edit.');
        $settings['sheet_url'] = 'https://docs.google.com/spreadsheets/d/' . $id . '/edit';
    }
    if ($settings['endpoint'] !== '' && !hithean_stock_notify_endpoint_valid($settings['endpoint'])) return new WP_Error('invalid_endpoint', 'URL kết nối phải là Web App Google Apps Script /exec.');
    if ($settings['secret'] !== '' && !preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $settings['secret'])) return new WP_Error('invalid_secret', 'Khóa kết nối cần 32–128 ký tự chữ, số, gạch ngang hoặc gạch dưới.');
    if ($settings['tab'] === '') $settings['tab'] = 'Báo hàng';
    if (!preg_match('/^.{1,100}$/usD', $settings['tab']) || preg_match('~[\\\\/?*\[\]:<>\x00-\x1f]~u', $settings['tab'])) return new WP_Error('invalid_tab', 'Tên tab không hợp lệ.');
    if ($mode === 'database_sheets' && (($previous['mode'] ?? '') !== $mode || !empty($input['rebackup']))) $settings['backup_generation'] = wp_generate_uuid4();
    return $settings;
}

/** Render private destination controls; saving never contacts Google or creates a local table. */
function hithean_stock_notify_storage_settings(): void
{
    if (!current_user_can('manage_woocommerce')) return;
    $settings = hithean_stock_notify_storage();
    if (isset($_POST['hsn_save_storage'])) {
        check_admin_referer('hithean_stock_notify_storage');
        $input = isset($_POST['hsn_storage']) && is_array($_POST['hsn_storage']) ? $_POST['hsn_storage'] : [];
        $next = hithean_stock_notify_validate_storage($input, $settings);
        if (is_wp_error($next)) {
            echo '<div class="notice notice-error"><p>' . esc_html($next->get_error_message()) . '</p></div>';
        } else {
            update_option('hithean_stock_notify_storage', $next, false);
            $settings = $next;
            if ($settings['mode'] === 'sheets') wp_clear_scheduled_hook('hithean_stock_notify_tick');
            else hithean_stock_notify_schedule();
            if ($settings['mode'] === 'database_sheets') hithean_stock_notify_backup_schedule();
            else wp_clear_scheduled_hook('hithean_stock_notify_backup_tick');
            if (function_exists('rocket_clean_domain')) rocket_clean_domain();
            echo '<div class="notice notice-success"><p>Đã lưu nơi nhận đăng ký. Chưa gửi dữ liệu thử hoặc thay đổi Google Sheets.</p></div>';
        }
    }
    echo '<div class="wrap"><h2>Nơi nhận đăng ký</h2><form method="post" id="hsn-storage-form">';
    wp_nonce_field('hithean_stock_notify_storage');
    echo '<table class="form-table"><tr><th><label for="hsn-mode">Lưu đăng ký</label></th><td><select id="hsn-mode" name="hsn_storage[mode]">';
    foreach (['database' => 'Database — hàng đợi và email tự động trên site', 'sheets' => 'Google Sheets — xử lý bên ngoài', 'database_sheets' => 'Database + backup Google Sheets'] as $mode => $label) echo '<option value="' . esc_attr($mode) . '"' . selected($settings['mode'], $mode, false) . '>' . esc_html($label) . '</option>';
    echo '</select><p class="description">Chọn Sheets: không tạo bảng, không lưu email/SĐT trên site, không chạy gửi thông báo tự động. Database + backup: lưu local trước rồi gửi bản sao sang Sheets bằng cron; lỗi backup không làm mất đăng ký.</p></td></tr>';
    echo '</table><p data-hsn-database-info>Database: bảng đăng ký được tạo khi có đăng ký đầu tiên. Email tự động khi có hàng; SĐT vào danh sách cần liên hệ. Dữ liệu giữ 180 ngày; tối đa 50 đăng ký mỗi lượt cron.</p><p data-hsn-backup-info>Backup: bao gồm đăng ký local còn hạn, cập nhật lại khi đổi trạng thái. Dữ liệu trên Sheets có thời hạn lưu giữ do bạn quản lý.</p><fieldset data-hsn-sheet-fields><legend><strong>Kết nối Google Sheets</strong></legend><table class="form-table">';
    foreach (['sheet_url' => ['Link Google Sheets', 'url'], 'tab' => ['Tên tab nhận đăng ký', 'text'], 'endpoint' => ['URL kết nối Apps Script (/exec)', 'url']] as $field => [$label, $type]) {
        echo '<tr><th><label for="hsn-' . esc_attr($field) . '">' . esc_html($label) . '</label></th><td><input class="large-text" id="hsn-' . esc_attr($field) . '" type="' . esc_attr($type) . '" name="hsn_storage[' . esc_attr($field) . ']" value="' . esc_attr($settings[$field]) . '"></td></tr>';
    }
    echo '<tr><th><label for="hsn-secret">Khóa kết nối</label></th><td><input id="hsn-secret" type="password" autocomplete="new-password" name="hsn_storage[secret]" value="" placeholder="' . esc_attr($settings['secret'] !== '' ? 'Đã lưu — để trống để giữ khóa' : '32–128 ký tự') . '"><p><label><input type="checkbox" name="hsn_storage[clear_secret]" value="1"> Xóa khóa đã lưu</label></p><p class="description">Có thể lưu cấu hình trước, thiết lập Apps Script sau. Chế độ chỉ Sheets cần đủ kết nối mới nhận đăng ký. Database + backup lưu local trước; cron thử lại khi chưa nối hoặc gửi lỗi.</p></td></tr><tr><th>Backup lại</th><td><label><input type="checkbox" name="hsn_storage[rebackup]" value="1"> Gửi lại toàn bộ đăng ký local còn hạn (chỉ áp dụng Database + backup)</label></td></tr></table></fieldset><button class="button button-primary" name="hsn_save_storage" value="1">Lưu nơi nhận đăng ký</button></form>';
    echo '<script>(function(){var form=document.getElementById("hsn-storage-form");var mode=form.querySelector("#hsn-mode");var fields=form.querySelector("[data-hsn-sheet-fields]");var local=form.querySelector("[data-hsn-database-info]");var backup=form.querySelector("[data-hsn-backup-info]");function sync(){var sheets=mode.value!=="database";fields.hidden=!sheets;fields.disabled=!sheets;local.hidden=mode.value==="sheets";backup.hidden=mode.value!=="database_sheets";}mode.addEventListener("change",sync);sync();})();</script>';
    if (in_array($settings['mode'], ['sheets', 'database_sheets'], true)) {
        echo '<p><strong>' . (hithean_stock_notify_sheets_ready($settings) ? 'Đã đủ cấu hình; cần kiểm chứng kết nối thật khi thiết lập bên ngoài.' : ($settings['mode'] === 'database_sheets' ? 'Chưa đủ cấu hình backup — đăng ký vẫn lưu Database, chờ nối Sheets.' : 'Chưa đủ cấu hình — form sẽ chưa nhận đăng ký.')) . '</strong></p>';
        if ($settings['sheet_url'] !== '') echo '<p><a target="_blank" rel="noopener noreferrer" href="' . esc_url($settings['sheet_url']) . '">Mở Google Sheets nhận đăng ký ↗</a></p>';
    }
    echo '</div>';
}
