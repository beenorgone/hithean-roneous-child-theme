<?php

if (!defined('ABSPATH')) {
    exit;
}

function thean_lw_seed_default_settings(): void
{
    if (get_option(THEAN_LW_OPTION_KEY, null) === null) {
        add_option(THEAN_LW_OPTION_KEY, thean_lw_default_settings(), '', false);
    }
}
add_action('admin_init', 'thean_lw_seed_default_settings', 1);

function thean_lw_register_settings(): void
{
    register_setting('thean_lw_settings_group', THEAN_LW_OPTION_KEY, 'thean_lw_sanitize_settings');
}
add_action('admin_init', 'thean_lw_register_settings');

function thean_lw_register_admin_menu(): void
{
    add_menu_page(
        'Lucky Wheel',
        'Lucky Wheel',
        'read',
        'thean-lucky-wheel',
        'thean_lw_render_admin_page',
        'dashicons-megaphone',
        58
    );
}
add_action('admin_menu', 'thean_lw_register_admin_menu', 20);

function thean_lw_sanitize_settings($input): array
{
    $input = is_array($input) ? $input : [];
    $decoded = json_decode(wp_unslash((string) ($input['rewards_json'] ?? '')), true);
    $rewards = [];

    if (is_array($decoded)) {
        foreach ($decoded as $reward) {
            if (!is_array($reward)) {
                continue;
            }

            $normalized = thean_lw_normalize_reward($reward);
            if ($normalized !== null) {
                $rewards[] = $normalized;
            }
        }
    }

    if (empty($rewards)) {
        add_settings_error(THEAN_LW_OPTION_KEY, 'invalid_rewards', 'Rewards JSON không hợp lệ. Đã giữ cấu hình mặc định.');
        $rewards = thean_lw_default_rewards();
    }

    $decoded_rules = json_decode(wp_unslash((string) ($input['trigger_rules'] ?? '')), true);
    $trigger_rules = [];
    if (is_array($decoded_rules)) {
        foreach ($decoded_rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $normalized = thean_lw_normalize_trigger_rule($rule);
            if ($normalized !== null) {
                $trigger_rules[] = $normalized;
            }
        }
    }
    if (empty($trigger_rules)) {
        add_settings_error(THEAN_LW_OPTION_KEY, 'invalid_trigger_rules', 'Trigger Rules JSON không hợp lệ. Đã dùng cấu hình mặc định.');
        $trigger_rules = thean_lw_default_trigger_rules();
    }

    $hold_hours = trim((string) ($input['coupon_hold_hours'] ?? ''));
    if ($hold_hours !== '') {
        $hold_hours = (string) max(1, min(168, (int) $hold_hours));
    }

    return [
        'enabled' => empty($input['enabled']) ? 0 : 1,
        'offer_slugs' => sanitize_textarea_field((string) ($input['offer_slugs'] ?? '')),
        'trigger_rules' => wp_json_encode($trigger_rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        'coupon_hold_hours' => $hold_hours,
        'cleanup_skip_used' => empty($input['cleanup_skip_used']) ? 0 : 1,
        'sheets_webhook_url' => esc_url_raw((string) ($input['sheets_webhook_url'] ?? '')),
        'sheets_webhook_secret' => sanitize_text_field((string) ($input['sheets_webhook_secret'] ?? '')),
        'rewards_json' => wp_json_encode($rewards, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
    ];
}

function thean_lw_handle_manual_cleanup(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'theanmarket'));
    }

    check_admin_referer('thean_lw_manual_cleanup');

    $deleted = thean_lw_run_expired_coupon_cleanup();

    wp_safe_redirect(add_query_arg([
        'page' => 'thean-lucky-wheel',
        'thean_lw_cleanup_result' => $deleted,
    ], admin_url('admin.php')));
    exit;
}
add_action('admin_post_thean_lw_manual_cleanup', 'thean_lw_handle_manual_cleanup');

function thean_lw_handle_manual_truncate_log(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'theanmarket'));
    }

    check_admin_referer('thean_lw_manual_truncate_log');

    $removed = thean_lw_prune_cleanup_log();

    wp_safe_redirect(add_query_arg([
        'page' => 'thean-lucky-wheel',
        'thean_lw_truncate_result' => $removed,
    ], admin_url('admin.php')));
    exit;
}
add_action('admin_post_thean_lw_manual_truncate_log', 'thean_lw_handle_manual_truncate_log');

function thean_lw_handle_view_log(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'theanmarket'));
    }

    check_admin_referer('thean_lw_view_log');

    $path = thean_lw_cleanup_log_file_path();
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        wp_die(esc_html__('Chưa có file log.', 'theanmarket'));
    }

    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}
add_action('admin_post_thean_lw_view_log', 'thean_lw_handle_view_log');

function thean_lw_handle_create_test_coupon(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'theanmarket'));
    }

    check_admin_referer('thean_lw_create_test_coupon');

    $reward_id = sanitize_key(wp_unslash((string) ($_POST['reward_id'] ?? '')));
    $result = thean_lw_create_test_coupon($reward_id);
    $args = ['page' => 'thean-lucky-wheel'];
    if (is_wp_error($result)) {
        error_log('[thean_lw] tạo mã test lỗi: ' . $result->get_error_message());
        $args['thean_lw_test_error'] = rawurlencode($result->get_error_message());
    } else {
        $args['thean_lw_test_code'] = $result['code'];
    }

    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')) . '#thean-lw-test');
    exit;
}
add_action('admin_post_thean_lw_create_test_coupon', 'thean_lw_handle_create_test_coupon');

function thean_lw_handle_delete_test_coupon(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Bạn không có quyền thực hiện thao tác này.', 'theanmarket'));
    }

    $coupon_id = absint($_GET['coupon_id'] ?? 0);
    check_admin_referer('thean_lw_delete_test_coupon_' . $coupon_id);

    // Chỉ xóa đúng mã test — không bao giờ xóa mã khách nhận qua đường này.
    if ($coupon_id > 0 && get_post_type($coupon_id) === 'shop_coupon' && get_post_meta($coupon_id, '_thean_lw_test', true) !== '') {
        wp_delete_post($coupon_id, true);
    }

    wp_safe_redirect(admin_url('admin.php?page=thean-lucky-wheel#thean-lw-test'));
    exit;
}
add_action('admin_post_thean_lw_delete_test_coupon', 'thean_lw_handle_delete_test_coupon');

function thean_lw_render_admin_page(): void
{
    if (!thean_lw_can_manage()) {
        wp_die(esc_html__('Xin lỗi, bạn không được phép truy cập vào trang này.', 'theanmarket'));
    }

    $settings = thean_lw_get_settings();
    $tab = isset($_GET['tab']) && is_string($_GET['tab']) && wp_unslash($_GET['tab']) === 'coupons' ? 'coupons' : 'settings';
    $page_url = admin_url('admin.php?page=thean-lucky-wheel');
    ?>
    <div class="wrap thean-lw-admin">
        <h1>Lucky Wheel</h1>
        <p>Cấu hình vòng quay ưu đãi cho website.</p>
        <style>
            .thean-lw-admin__tabs { display:flex; flex-wrap:wrap; gap:8px; margin:20px 0; border-bottom:1px solid #dcdcde; }
            .thean-lw-admin__tab { padding:12px 16px; border-bottom:3px solid transparent; color:#50575e; text-decoration:none; }
            .thean-lw-admin__tab[aria-current="page"] { border-color:#0047ba; color:#0047ba; font-weight:600; }
            .thean-lw-admin__tab:focus-visible, .thean-lw-admin__open:focus-visible { outline:2px solid #0047ba; outline-offset:3px; }
            .thean-lw-admin__sheet { padding:16px; background:#fff; border:1px solid #dcdcde; border-radius:12px; }
            .thean-lw-admin__sheet h2 { margin-top:0; }
            .thean-lw-admin__open { display:inline-block; padding:10px 16px; border-radius:6px; background:#0047ba; color:#fff; text-decoration:none; }
            .thean-lw-admin__open:hover, .thean-lw-admin__open:focus { background:#00378f; color:#fff; }
            .thean-lw-admin__frame { display:block; width:100%; height:75vh; min-height:420px; border:1px solid #dcdcde; margin-top:16px; }
            @media (max-width:782px) { .thean-lw-admin__sheet { padding:12px; } }
        </style>
        <nav class="thean-lw-admin__tabs" aria-label="Lucky Wheel">
            <a class="thean-lw-admin__tab" href="<?php echo esc_url($page_url); ?>" <?php if ($tab === 'settings') : ?>aria-current="page"<?php endif; ?>>Cấu hình</a>
            <a class="thean-lw-admin__tab" href="<?php echo esc_url(add_query_arg('tab', 'coupons', $page_url)); ?>" <?php if ($tab === 'coupons') : ?>aria-current="page"<?php endif; ?>>Danh sách coupon (Google Sheets)</a>
        </nav>

        <?php if ($tab === 'coupons') : ?>
            <?php
            // File leads chung Hithean / Theanmarket; giữ quyền truy cập do Google quản lý.
            $sheet_url = 'https://docs.google.com/spreadsheets/d/1g101Z4Y2Hu6RofDYTFnT3sUi7OwaktAUO3VQIFM1E0U';
            $sheet_gid = '735776067';
            ?>
            <section class="thean-lw-admin__sheet" aria-labelledby="thean-lw-coupons-title">
                <h2 id="thean-lw-coupons-title">Danh sách coupon Lucky Wheel</h2>
                <p>Tab Leads ghi nhận mã coupon và liên hệ nhận thưởng của Hithean / Theanmarket.</p>
                <p class="description">Nếu bảng yêu cầu đăng nhập hoặc không hiển thị, hãy mở Google Sheets bằng tài khoản được cấp quyền.</p>
                <p><a class="thean-lw-admin__open" href="<?php echo esc_url($sheet_url . '/edit#gid=' . $sheet_gid); ?>" target="_blank" rel="noopener noreferrer">Mở Google Sheets ↗</a></p>
                <iframe class="thean-lw-admin__frame" src="<?php echo esc_url($sheet_url . '/preview?gid=' . $sheet_gid); ?>" title="Google Sheets — Danh sách coupon Lucky Wheel" loading="lazy" referrerpolicy="no-referrer"></iframe>
            </section>
        </div>
            <?php return; ?>
        <?php endif; ?>

        <?php if (isset($_GET['thean_lw_cleanup_result'])) : ?>
            <div class="notice notice-success is-dismissible">
                <p>Đã dọn <strong><?php echo esc_html((string) absint($_GET['thean_lw_cleanup_result'])); ?></strong> mã Lucky Wheel hết hạn quá <?php echo esc_html((string) THEAN_LW_CLEANUP_GRACE_DAYS); ?> ngày.</p>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['thean_lw_truncate_result'])) : ?>
            <div class="notice notice-success is-dismissible">
                <p>Đã truncate log — xóa <strong><?php echo esc_html((string) absint($_GET['thean_lw_truncate_result'])); ?></strong> dòng log cũ hơn <?php echo esc_html((string) THEAN_LW_LOG_TRUNCATE_DAYS); ?> ngày.</p>
            </div>
        <?php endif; ?>

        <div class="postbox" id="thean-lw-test" style="padding: 12px 16px; margin-bottom: 20px;">
            <h2>Mã test</h2>
            <p class="description">
                Tạo mã thử một phần thưởng trên website thật (giỏ hàng, thanh toán, tạo đơn hộ) mà không cần quay.
                Mã <code><?php echo esc_html(THEAN_LW_TEST_PREFIX); ?>…</code> dùng chung cấu hình và luật với mã khách nhận, dùng 1 lần,
                hết hạn sau <?php echo esc_html((string) (THEAN_LW_TEST_TTL / HOUR_IN_SECONDS)); ?> giờ. Đơn đặt bằng mã test là đơn thật — hủy sau khi thử.
            </p>
            <?php if (!empty($_GET['thean_lw_test_code'])) : ?>
                <?php $test_code = strtoupper(sanitize_text_field(wp_unslash((string) $_GET['thean_lw_test_code']))); ?>
                <div class="notice notice-success inline"><p>Đã tạo mã test: <code style="font-size:15px"><?php echo esc_html($test_code); ?></code>
                    — dán vào ô mã giảm giá ở <a href="<?php echo esc_url(function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/')); ?>" target="_blank" rel="noopener">giỏ hàng ↗</a>.</p></div>
            <?php elseif (!empty($_GET['thean_lw_test_error'])) : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html(rawurldecode(sanitize_text_field(wp_unslash((string) $_GET['thean_lw_test_error'])))); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                <input type="hidden" name="action" value="thean_lw_create_test_coupon">
                <?php wp_nonce_field('thean_lw_create_test_coupon'); ?>
                <label for="thean-lw-test-reward" class="screen-reader-text">Phần thưởng</label>
                <select id="thean-lw-test-reward" name="reward_id" required>
                    <?php foreach (thean_lw_rewards() as $reward) : ?>
                        <?php $on_wheel = !empty($reward['active']) && (int) $reward['frequency'] > 0; ?>
                        <option value="<?php echo esc_attr($reward['id']); ?>"><?php echo esc_html($reward['label'] . ($on_wheel ? '' : ' (không có trên vòng)')); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="button button-primary">Tạo mã test</button>
            </form>
            <?php $test_coupons = thean_lw_test_coupons(); ?>
            <?php if ($test_coupons) : ?>
                <table class="widefat striped" style="margin-top:12px">
                    <thead><tr><th>Mã</th><th>Phần thưởng</th><th>Hết hạn</th><th>Đã dùng</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($test_coupons as $test_coupon) : ?>
                        <?php
                        $config = json_decode((string) $test_coupon->get_meta('_thean_lw_reward_config', true), true);
                        $expires = $test_coupon->get_date_expires();
                        $expired = $expires && $expires->getTimestamp() < time();
                        ?>
                        <tr>
                            <td><code><?php echo esc_html(strtoupper($test_coupon->get_code())); ?></code></td>
                            <td><?php echo esc_html(is_array($config) ? (string) ($config['label'] ?? '') : ''); ?></td>
                            <td><?php echo esc_html($expires ? wp_date('H:i d/m/Y', $expires->getTimestamp()) : '—'); ?><?php echo $expired ? ' <em>(đã hết hạn)</em>' : ''; ?></td>
                            <td><?php echo esc_html((string) $test_coupon->get_usage_count()); ?></td>
                            <td><a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=thean_lw_delete_test_coupon&coupon_id=' . $test_coupon->get_id()), 'thean_lw_delete_test_coupon_' . $test_coupon->get_id())); ?>">Xóa</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="postbox" style="padding: 12px 16px; margin-bottom: 20px;">
            <h2>Bảo trì coupon hết hạn</h2>
            <p class="description">
                Tự động chạy hàng ngày (WP-Cron): xóa các mã Lucky Wheel đã hết hạn quá <strong><?php echo esc_html((string) THEAN_LW_CLEANUP_GRACE_DAYS); ?> ngày</strong> (log lại thông tin trước khi xóa),
                và truncate file log đó — chỉ giữ lại các dòng log của coupon <strong>hết hạn trong vòng <?php echo esc_html((string) THEAN_LW_LOG_TRUNCATE_DAYS); ?> ngày gần nhất</strong> (tính theo ngày coupon hết hạn, không phải ngày ghi log); dòng log của coupon hết hạn lâu hơn sẽ bị xóa khỏi log.
            </p>
            <p>
                <label>
                    <input type="checkbox" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[cleanup_skip_used]" value="1" form="thean_lw_settings_form" <?php checked(thean_lw_cleanup_skip_used_coupons()); ?>>
                    Bỏ qua (không xóa) các coupon đã được áp dụng vào đơn hàng, dù đã hết hạn quá <?php echo esc_html((string) THEAN_LW_CLEANUP_GRACE_DAYS); ?> ngày
                </label>
                <br><span class="description">Kiểm tra dựa trên số lần sử dụng thực tế của coupon (<code>usage_count</code>). Tắt để xóa luôn cả coupon đã dùng. Cần bấm "Lưu cấu hình" ở form bên dưới để áp dụng.</span>
            </p>
            <p class="description">
                Lần truncate log gần nhất:
                <strong>
                    <?php
                    $last_truncate = (int) get_option(THEAN_LW_LOG_LAST_TRUNCATE_OPTION, 0);
                    echo esc_html($last_truncate > 0 ? wp_date('d/m/Y H:i', $last_truncate) : 'Chưa từng chạy');
                    ?>
                </strong>
                <?php $log_path = thean_lw_cleanup_log_file_path(); ?>
                <?php if ($log_path !== '' && file_exists($log_path)) : ?>
                    — Log file: <code><?php echo esc_html(basename($log_path)); ?></code> (<?php echo esc_html(size_format((int) filesize($log_path))); ?>)
                <?php endif; ?>
            </p>
            <p>
                <a
                    class="button"
                    href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=thean_lw_manual_cleanup'), 'thean_lw_manual_cleanup')); ?>"
                    onclick="return confirm('Xóa ngay các mã Lucky Wheel đã hết hạn quá <?php echo esc_js((string) THEAN_LW_CLEANUP_GRACE_DAYS); ?> ngày?');"
                >Xóa coupon hết hạn ngay</a>
                <a
                    class="button"
                    href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=thean_lw_manual_truncate_log'), 'thean_lw_manual_truncate_log')); ?>"
                    onclick="return confirm('Truncate log ngay — chỉ giữ lại <?php echo esc_js((string) THEAN_LW_LOG_TRUNCATE_DAYS); ?> ngày dữ liệu gần nhất?');"
                >Truncate log ngay</a>
                <?php if ($log_path !== '' && file_exists($log_path)) : ?>
                    <a
                        class="button"
                        target="_blank"
                        rel="noopener"
                        href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=thean_lw_view_log'), 'thean_lw_view_log')); ?>"
                    >Xem log</a>
                <?php else : ?>
                    <button type="button" class="button" disabled>Xem log</button>
                <?php endif; ?>
            </p>
        </div>

        <form id="thean_lw_settings_form" method="post" action="options.php">
            <?php settings_fields('thean_lw_settings_group'); ?>
            <?php settings_errors(THEAN_LW_OPTION_KEY); ?>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Bật tính năng</th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[enabled]" value="1" <?php checked(!empty($settings['enabled'])); ?>>
                            Bật Lucky Wheel trên frontend
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Slug trang ưu đãi</th>
                    <td>
                        <textarea class="large-text" rows="4" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[offer_slugs]"><?php echo esc_textarea((string) $settings['offer_slugs']); ?></textarea>
                        <p class="description">Mỗi dòng một slug. Ví dụ: <code>uu-dai</code>, <code>khuyen-mai</code>, <code>sale</code>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Vị trí nút theo URL</th>
                    <td>
                        <textarea class="large-text code" rows="12" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[trigger_rules]"><?php echo esc_textarea((string) $settings['trigger_rules']); ?></textarea>
                        <p class="description">
                            Mảng JSON các rule theo thứ tự ưu tiên — rule đầu tiên khớp URL sẽ được dùng.<br>
                            <strong>Vị trí cơ bản:</strong> <code>vertical</code> (<code>top</code>/<code>bottom</code>), <code>horizontal</code> (<code>left</code>/<code>right</code>), <code>display</code> (<code>icon_text</code>/<code>icon_only</code>/<code>text_only</code>), <code>custom_class</code>.<br>
                            <strong>Offset desktop</strong> (tùy chọn, giá trị CSS): <code>top</code>, <code>bottom</code>, <code>left</code>, <code>right</code>. Ví dụ: <code>"bottom": "80px"</code>.<br>
                            <strong>Offset mobile ≤720px</strong> (tùy chọn): <code>mobile_top</code>, <code>mobile_bottom</code>, <code>mobile_left</code>, <code>mobile_right</code>. Khi set <code>mobile_left</code>/<code>mobile_right</code>, centering transform tự động tắt.<br>
                            <code>url_pattern</code> hỗ trợ wildcard <code>*</code>. Ví dụ: <code>/gio-hang*</code> khớp trang giỏ hàng, <code>*</code> là catch-all.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Số giờ giữ mã</th>
                    <td>
                        <input type="number" min="1" max="168" step="1" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[coupon_hold_hours]" value="<?php echo esc_attr((string) $settings['coupon_hold_hours']); ?>">
                        <p class="description">Để trống để dùng mặc định tối ưu cho e-commerce: <strong>24 giờ</strong>.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Google Sheets webhook</th>
                    <td>
                        <input class="large-text" type="url" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[sheets_webhook_url]" value="<?php echo esc_attr((string) $settings['sheets_webhook_url']); ?>" placeholder="https://script.google.com/macros/s/.../exec">
                        <p class="description">Dán URL Web App của Google Apps Script để tự động append lead vào file Google Sheets bạn chỉ định.</p>
                        <input class="regular-text" type="text" style="margin-top:10px" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[sheets_webhook_secret]" value="<?php echo esc_attr((string) $settings['sheets_webhook_secret']); ?>" placeholder="Webhook secret (optional)">
                    </td>
                </tr>
                <tr>
                    <th scope="row">Rewards JSON</th>
                    <td>
                        <textarea class="large-text code" rows="18" name="<?php echo esc_attr(THEAN_LW_OPTION_KEY); ?>[rewards_json]"><?php echo esc_textarea((string) $settings['rewards_json']); ?></textarea>
                        <p class="description">
                            Field hỗ trợ: <code>id</code>, <code>label</code>, <code>type</code>, <code>amount</code>, <code>frequency</code>, <code>min_cart</code>, <code>max_value</code>, <code>wheel_label</code>, <code>active</code>, <code>product_ids</code>.
                            <br>
                            <code>max_value</code> với <code>percent</code> = giảm tối đa (VD 20%, tối đa 100.000đ). <code>product_ids</code> (chỉ <code>percent</code>/<code>fixed_cart</code>) = mã chỉ áp cho các sản phẩm đó, VD <code>{"type":"fixed_cart","amount":450000,"min_cart":1250000,"product_ids":[6238]}</code>.
                            <br>
                            <code>type</code> nhận các giá trị: <code>percent</code>, <code>fixed_cart</code>, <code>free_shipping</code>, <code>shipping_cap</code>, <code>buy_x_get_y</code>, <code>taxonomy_quantity_discount</code>.
                            <br>
                            <code>frequency</code> là tần suất tương đối. Giá trị càng cao thì phần thưởng càng xuất hiện nhiều.
                            <br>
                            Ví dụ nâng cao:
                            <code>{"type":"shipping_cap","amount":30000}</code>,
                            <code>{"type":"buy_x_get_y","buy_product_ids":[123],"buy_qty":1,"gift_product_id":456,"gift_qty":1,"max_value":50000}</code>,
                            <code>{"type":"taxonomy_quantity_discount","taxonomy":"product_cat","term_slugs":["tra"],"min_qty":3,"discount_mode":"percent","amount":10,"max_value":50000}</code>.
                        </p>
                    </td>
                </tr>
            </table>

            <?php submit_button('Lưu cấu hình'); ?>
        </form>
    </div>
    <?php
}
