<?php
/**
 * 📝 Ghi nhật ký (site bán hàng) — ADAPTER cho lõi dùng chung: bản ghi = đơn WooCommerce, chỗ ghi = ghi chú nội bộ
 * của đơn (thean_order_add_flow_note, như 📝 Ghi chú → Nội bộ trên board), tìm = truy vấn của ô tìm đơn
 * (order-universal-search.php), AI = theme_ai_*. Trang khung `/quan-ly-don/?thean_quick_log=1` chạy trong iframe của
 * tab 📝 Nhật ký.
 *
 * Nạp bởi module-loader: path /quan-ly-don + AJAX thean_quick_log_{search,record,upload,ai,preview,commit}.
 * GIỐNG HỆT theanmarket ↔ hithean (bản gốc: theanmarket). Lõi core/ chép từ ivarvietnam (tools/quick-log-sync.php).
 *
 * @package quick-log
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/core/format.php';
require_once __DIR__ . '/core/flow.php';
require_once __DIR__ . '/core/ajax.php';
require_once __DIR__ . '/core/panel.php';

quick_log_register_ajax(QUICK_LOG_ECOM_AJAX_PREFIX);

/** Loại bản ghi của site bán hàng: chỉ đơn WooCommerce. */
function quick_log_enabled_types(): array
{
    return [
        'order' => [
            'label'     => 'Đơn hàng',
            'kind'      => 'order',
            'store_key' => 'wc_note',
            'store'     => ['label' => 'Ghi chú nội bộ của đơn', 'format' => 'wc_note'],
        ],
    ];
}

/**
 * Đơn đích đã kiểm: tồn tại (không phải hoàn tiền) + người này quản lý WooCommerce.
 *
 * @return array|WP_Error
 */
function quick_log_resolve(string $type_key, int $id)
{
    $types = quick_log_enabled_types();
    if (!isset($types[$type_key])) {
        return new WP_Error('quick_log_type', 'Loại bản ghi không hỗ trợ ghi nhật ký trên site này.');
    }
    if (!quick_log_user_can_use()) {
        return new WP_Error('quick_log_forbidden', 'Bạn không có quyền ghi vào đơn.');
    }
    $order = $id > 0 && function_exists('wc_get_order') ? wc_get_order($id) : null;
    if (!$order instanceof WC_Order) {
        return new WP_Error('quick_log_missing', 'Không tìm thấy đơn #' . $id . '.');
    }
    $type = $types[$type_key];

    return [
        'type'       => $type_key,
        'id'         => $order->get_id(),
        'kind'       => $type['kind'],
        'code'       => '#' . $order->get_order_number(),
        'title'      => quick_log_ecom_order_title($order),
        'url'        => $order->get_edit_order_url(),
        'type_label' => $type['label'],
        'store_key'  => $type['store_key'],
        'store'      => $type['store'],
    ];
}

/** "Tên khách · trạng thái · tổng" cho dòng kết quả / bản ghi đã chọn. */
function quick_log_ecom_order_title(WC_Order $order): string
{
    $name = function_exists('thean_ous_customer_name') ? thean_ous_customer_name($order) : trim($order->get_formatted_billing_full_name());
    $parts = array_filter([
        $name !== '' ? $name : '(chưa có tên)',
        wc_get_order_status_name($order->get_status()),
        html_entity_decode(wp_strip_all_tags(wc_price($order->get_total(), ['currency' => $order->get_currency()])), ENT_QUOTES, 'UTF-8'),
    ]);

    return implode(' · ', $parts);
}

/**
 * Ghi vào ghi chú nội bộ của đơn — cùng hàm với 📝 Ghi chú → Nội bộ (order-flow-notes.php, nạp mọi request).
 *
 * @return true|WP_Error
 */
function quick_log_write(array $rec, string $body)
{
    $order = wc_get_order((int) $rec['id']);
    if (!$order instanceof WC_Order) {
        return new WP_Error('quick_log_missing', 'Không tìm thấy đơn.');
    }
    [$ok, $message] = thean_order_add_flow_note($order, $body, 'private');

    return $ok ? true : new WP_Error('quick_log_write', $message);
}

/** Tên người ghi — WooCommerce lưu tên hiển thị của người thêm ghi chú. */
function quick_log_site_actor(): string
{
    $user = wp_get_current_user();

    return $user instanceof WP_User && $user->exists() ? (string) ($user->display_name ?: $user->user_login) : 'Hệ thống';
}

/**
 * Tìm đơn: đúng cú pháp + truy vấn + giới hạn tốc độ + cache của ô tìm đơn (/sdt, /id, /sp…; 30 ngày, ID toàn bộ).
 *
 * @return array|WP_Error
 */
function quick_log_site_search(string $q, string $filter, array $allowed)
{
    if (!in_array('order', $allowed, true)) {
        return [];
    }
    require_once dirname(__DIR__) . '/order-universal-search.php';
    $filters = thean_ous_parse_query($q);
    $error = thean_ous_validate($filters);
    if ($error !== '') {
        return new WP_Error('quick_log_search', $error);
    }
    $key = thean_ous_ids_cache_key($filters, 'auto');
    $ids = get_transient($key);
    if (!is_array($ids)) {
        $wait = thean_ous_rate_blocked(get_current_user_id()) ?: thean_ous_rate_hit(get_current_user_id());
        if ($wait) {
            return new WP_Error('quick_log_search', sprintf('Tìm quá nhanh — thử lại sau %d giây.', $wait));
        }
        $ids = thean_ous_find_order_ids($filters, THEAN_OUS_CAP, 'auto');
        set_transient($key, $ids, THEAN_OUS_CACHE_TTL);
    }
    $out = [];
    foreach (thean_ous_load_orders(array_slice(array_map('intval', $ids), 0, 20)) as $order) {
        $out[] = [
            'token'     => 'order:' . $order->get_id(),
            'code'      => '#' . $order->get_order_number(),
            'title'     => quick_log_ecom_order_title($order),
            'typeLabel' => 'Đơn hàng',
        ];
    }

    return $out;
}

function quick_log_ecom_load_ai(): bool
{
    $dir = get_stylesheet_directory() . '/custom-functions/core/';
    foreach (['ai-settings.php', 'ai-providers.php'] as $file) {
        if (is_file($dir . $file)) {
            require_once $dir . $file;
        }
    }

    return function_exists('theme_ai_feature_enabled') && function_exists('theme_ai_feature_call');
}

function quick_log_site_ai_enabled(): bool
{
    return quick_log_ecom_load_ai() && theme_ai_feature_enabled('quick_log_ai');
}

/**
 * ✨ AI qua theme_ai_* (provider / model mặc định của site, tự chuyển AI khác khi lỗi / hết lượt). Prompt từ lõi.
 *
 * @return array|WP_Error JSON đã decode
 */
function quick_log_site_ai(string $record_label, string $prompt, array $documents, array $entity)
{
    if (!quick_log_ecom_load_ai()) {
        return new WP_Error('quick_log_ai', 'Site chưa có bộ AI.');
    }
    $system = str_replace('{{record}}', $record_label, quick_log_ai_prompt_template()) . quick_log_ai_json_shape();
    $cfg = ['provider' => theme_ai_default_provider(), 'model' => theme_ai_default_model(), 'pinned' => false];
    $raw = theme_ai_feature_call($cfg, static function (string $provider, string $model, string $api_key) use ($system, $prompt, $documents) {
        $options = ['api_key' => $api_key, 'json' => true];
        return $documents
            ? theme_ai_call_provider_with_documents($provider, $system, $prompt, $documents, 2000, 120, $model, $options)
            : theme_ai_call_provider($provider, $system, [['role' => 'user', 'content' => $prompt]], 2000, $model, $options);
    });
    if (is_wp_error($raw)) {
        return $raw;
    }

    return theme_ai_parse_json_object((string) $raw);
}

// ─── Trang khung: /quan-ly-don/?thean_quick_log=1 (trước trang portal, ưu tiên 3) ────────────────

add_action('template_redirect', static function (): void {
    if (empty($_GET['thean_quick_log']) || !function_exists('thean_order_portal_is_route') || !thean_order_portal_is_route()) {
        return;
    }
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    send_frame_options_header(); // chỉ nhúng cùng site
    if (!is_user_logged_in()) {
        auth_redirect();
        exit;
    }
    if (!quick_log_user_can_use()) {
        wp_die('Ghi nhật ký đang tắt hoặc bạn không có quyền quản lý đơn.', 'Không có quyền', ['response' => 403]);
    }
    quick_log_ecom_render_page();
    exit;
}, 2);

/** Trang HTML độc lập (như các trang công cụ của /quan-ly-don): khung lõi + CSS/JS lõi + kiểu nút của site. */
function quick_log_ecom_render_page(): void
{
    foreach (['theanmarket_enqueue_brand_fonts', 'hithean_enqueue_consolidated_fonts'] as $font_fn) {
        if (function_exists($font_fn)) {
            $font_fn();
            break;
        }
    }
    $settings = quick_log_get_settings();
    $types = quick_log_enabled_types();
    $record = sanitize_text_field((string) wp_unslash($_GET['ql_record'] ?? ''));
    $base = get_stylesheet_directory() . '/custom-functions/woocommerce/orders/quick-log/assets/';
    $uri = get_stylesheet_directory_uri() . '/custom-functions/woocommerce/orders/quick-log/assets/';
    $ver = static fn(string $file): string => (string) @filemtime($base . $file);
    status_header(200);
    header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
    ?>
    <!doctype html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex,nofollow">
        <title>Ghi nhật ký</title>
        <?php wp_print_styles(); ?>
        <link rel="stylesheet" href="<?php echo esc_url($uri . 'quick-log.css?ver=' . $ver('quick-log.css')); ?>">
        <style>
            /* Màu thương hiệu + nút / nhãn tối thiểu (site không có bộ class erp-* của ivar). */
            :root { --erp-color-primary:#0047ba; --erp-color-primary-hover:#003a99; --erp-color-on-primary:#fff; --erp-color-border:#dbe3ef;
                --erp-color-surface:#fff; --erp-color-surface-muted:#f5f8fd; --erp-color-text:#1e293b; --erp-color-muted:#64748b;
                --erp-color-danger:#b91c1c; --erp-color-success:#15803d; --erp-color-info:#0047ba; --erp-color-info-bg:#eef4ff; }
            * { box-sizing:border-box; }
            body { margin:0; background:#fff; color:#1e293b; font:14px/1.6 "Be Vietnam",system-ui,-apple-system,sans-serif; }
            button,input,select,textarea { font:inherit; }
            .erp-btn { display:inline-flex; align-items:center; gap:6px; min-height:36px; padding:6px 14px; border:1px solid #b9cdf0; border-radius:8px; background:#eef4ff; color:#0047ba; font-weight:600; text-decoration:none; cursor:pointer; }
            .erp-btn--primary { background:#0047ba; border-color:#0047ba; color:#fff; }
            .erp-btn:disabled { opacity:.6; cursor:wait; }
            .erp-badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:12px; font-weight:600; background:var(--erp-color-info-bg); color:var(--erp-color-info); }
        </style>
    </head>
    <body>
        <?php
        quick_log_panel_render([
            'tag'         => 'main',
            'types'       => $types,
            'settings'    => $settings,
            'ai'          => $settings['ai'] && quick_log_site_ai_enabled(),
            'placeholder' => '🔎 Tìm đơn: ID, tên, SĐT, mã vận đơn… (/sdt, /id, /sp như ô tìm đơn)',
        ]);
        ?>
        <script>window.QUICK_LOG = <?php echo wp_json_encode(quick_log_panel_config(QUICK_LOG_ECOM_AJAX_PREFIX, $types, $record, false)); ?>;</script>
        <script src="<?php echo esc_url($uri . 'quick-log.js?ver=' . $ver('quick-log.js')); ?>"></script>
    </body>
    </html>
    <?php
}
