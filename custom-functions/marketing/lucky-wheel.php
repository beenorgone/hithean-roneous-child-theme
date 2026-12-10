<?php

if (!defined('ABSPATH')) {
    exit;
}

define('THEAN_LW_OPTION_KEY', 'thean_lw_settings');
define('THEAN_LW_STATE_PREFIX', 'thean_lw_state_');
define('THEAN_LW_SESSION_COOKIE', 'thean_lw_session');
define('THEAN_LW_NONCE_ACTION', 'thean_lw_nonce');
define('THEAN_LW_MAX_SPINS', 3);
define('THEAN_LW_CLAIM_COOLDOWN', 2 * DAY_IN_SECONDS);

function thean_lw_default_settings(): array
{
    return [
        'enabled' => 1,
        'offer_slugs' => "uu-dai\nkhuyen-mai\nsale",
        'trigger_rules' => wp_json_encode(thean_lw_default_trigger_rules(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        'coupon_hold_hours' => '',
        'cleanup_skip_used' => 1,
        'sheets_webhook_url' => '',
        'sheets_webhook_secret' => '',
        'rewards_json' => wp_json_encode(thean_lw_default_rewards(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
    ];
}

function thean_lw_default_rewards(): array
{
    return [
        [
            'id' => 'percent_5',
            'label' => 'Giảm 5% cho đơn hàng hôm nay',
            'type' => 'percent',
            'amount' => 5,
            'frequency' => 35,
            'min_cart' => 0,
            'active' => true,
        ],
        [
            'id' => 'percent_10_500',
            'label' => 'Giảm 10% cho đơn từ 500.000đ',
            'type' => 'percent',
            'amount' => 10,
            'frequency' => 20,
            'min_cart' => 500000,
            'active' => true,
        ],
        [
            'id' => 'fixed_20000_300',
            'label' => 'Giảm 20.000đ cho đơn từ 300.000đ',
            'type' => 'fixed_cart',
            'amount' => 20000,
            'frequency' => 20,
            'min_cart' => 300000,
            'active' => true,
        ],
        [
            'id' => 'freeship',
            'label' => 'Miễn phí vận chuyển',
            'type' => 'free_shipping',
            'amount' => 0,
            'frequency' => 15,
            'min_cart' => 0,
            'active' => true,
        ],
        [
            'id' => 'fixed_30000_600',
            'label' => 'Giảm 30.000đ cho đơn từ 600.000đ',
            'type' => 'fixed_cart',
            'amount' => 30000,
            'frequency' => 10,
            'min_cart' => 600000,
            'active' => true,
        ],
    ];
}

function thean_lw_default_trigger_rules(): array
{
    return [
        ['url_pattern' => '*', 'vertical' => 'bottom', 'horizontal' => 'right', 'display' => 'icon_text', 'custom_class' => ''],
    ];
}

function thean_lw_sanitize_css_value(string $value): string
{
    $value = trim(sanitize_text_field($value));
    if ($value !== '' && !preg_match('/^[0-9a-zA-Z%.\- ]+$/', $value)) {
        return '';
    }
    return $value;
}

function thean_lw_normalize_trigger_rule(array $rule): ?array
{
    $pattern = trim((string) ($rule['url_pattern'] ?? ''));
    if ($pattern === '') {
        return null;
    }

    $vertical = in_array($rule['vertical'] ?? '', ['top', 'bottom'], true) ? $rule['vertical'] : 'bottom';
    $horizontal = in_array($rule['horizontal'] ?? '', ['left', 'right'], true) ? $rule['horizontal'] : 'right';
    $display = in_array($rule['display'] ?? '', ['icon_text', 'icon_only', 'text_only'], true) ? $rule['display'] : 'icon_text';
    $custom_class = sanitize_html_class((string) ($rule['custom_class'] ?? ''));

    return [
        'url_pattern' => $pattern,
        'vertical' => $vertical,
        'horizontal' => $horizontal,
        'display' => $display,
        'custom_class' => $custom_class,
        'top' => thean_lw_sanitize_css_value((string) ($rule['top'] ?? '')),
        'bottom' => thean_lw_sanitize_css_value((string) ($rule['bottom'] ?? '')),
        'left' => thean_lw_sanitize_css_value((string) ($rule['left'] ?? '')),
        'right' => thean_lw_sanitize_css_value((string) ($rule['right'] ?? '')),
        'mobile_top' => thean_lw_sanitize_css_value((string) ($rule['mobile_top'] ?? '')),
        'mobile_bottom' => thean_lw_sanitize_css_value((string) ($rule['mobile_bottom'] ?? '')),
        'mobile_left' => thean_lw_sanitize_css_value((string) ($rule['mobile_left'] ?? '')),
        'mobile_right' => thean_lw_sanitize_css_value((string) ($rule['mobile_right'] ?? '')),
    ];
}

function thean_lw_get_trigger_rules(): array
{
    $decoded = json_decode((string) thean_lw_get_settings()['trigger_rules'], true);
    if (!is_array($decoded) || empty($decoded)) {
        return thean_lw_default_trigger_rules();
    }

    $rules = [];
    foreach ($decoded as $rule) {
        if (!is_array($rule)) {
            continue;
        }
        $normalized = thean_lw_normalize_trigger_rule($rule);
        if ($normalized !== null) {
            $rules[] = $normalized;
        }
    }

    return empty($rules) ? thean_lw_default_trigger_rules() : $rules;
}

function thean_lw_url_pattern_matches(string $pattern, string $path): bool
{
    if ($pattern === '*') {
        return true;
    }

    $path = rtrim($path, '/') ?: '/';
    $pattern = rtrim($pattern, '/') ?: '/';

    return fnmatch($pattern, $path, FNM_CASEFOLD);
}

function thean_lw_feature_dir(): string
{
    return get_stylesheet_directory() . '/custom-functions/marketing/lucky-wheel';
}

function thean_lw_feature_url(): string
{
    return get_stylesheet_directory_uri() . '/custom-functions/marketing/lucky-wheel';
}

function thean_lw_asset(string $basename): array
{
    $extension = pathinfo($basename, PATHINFO_EXTENSION);
    $filename = basename($basename, '.' . $extension);
    $min_file = $filename . '.min.' . $extension;
    $min_path = thean_lw_feature_dir() . '/' . $min_file;
    $source_path = thean_lw_feature_dir() . '/' . $basename;
    $resolved_file = is_file($min_path) ? $min_file : $basename;
    $resolved_path = is_file($min_path) ? $min_path : $source_path;

    return [
        'file' => $resolved_file,
        'path' => $resolved_path,
        'url' => thean_lw_feature_url() . '/' . $resolved_file,
        'version' => is_file($resolved_path) ? (string) filemtime($resolved_path) : thean_theme_code_version(),
    ];
}

function thean_lw_can_manage(): bool
{
    return current_user_can('manage_woocommerce') || current_user_can('manage_options');
}

function thean_lw_get_settings(): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $saved = get_option(THEAN_LW_OPTION_KEY, []);
    $saved = is_array($saved) ? $saved : [];
    $cache = array_merge(thean_lw_default_settings(), $saved);

    return $cache;
}

function thean_lw_is_enabled(): bool
{
    return !empty(thean_lw_get_settings()['enabled']);
}

function thean_lw_offer_slugs(): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $raw = (string) thean_lw_get_settings()['offer_slugs'];
    $cache = array_values(array_unique(array_filter(array_map('sanitize_title', preg_split('/\R+/', $raw)))));

    return $cache;
}

function thean_lw_coupon_hold_hours(): int
{
    $hours = trim((string) thean_lw_get_settings()['coupon_hold_hours']);
    if ($hours === '') {
        return 24;
    }

    return max(1, min(168, (int) $hours));
}

function thean_lw_coupon_ttl(): int
{
    return thean_lw_coupon_hold_hours() * HOUR_IN_SECONDS;
}

function thean_lw_cleanup_skip_used_coupons(): bool
{
    return !empty(thean_lw_get_settings()['cleanup_skip_used']);
}

function thean_lw_sheets_webhook_url(): string
{
    return esc_url_raw((string) thean_lw_get_settings()['sheets_webhook_url']);
}

function thean_lw_sheets_webhook_secret(): string
{
    return (string) thean_lw_get_settings()['sheets_webhook_secret'];
}

function thean_lw_trigger_config(): array
{
    $rules = thean_lw_get_trigger_rules();
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/';
    $path = rtrim('/' . ltrim((string) parse_url($uri, PHP_URL_PATH), '/'), '/') ?: '/';

    foreach ($rules as $rule) {
        if (thean_lw_url_pattern_matches((string) $rule['url_pattern'], $path)) {
            return [
                'vertical' => $rule['vertical'],
                'horizontal' => $rule['horizontal'],
                'display' => $rule['display'],
                'custom_class' => $rule['custom_class'],
            ];
        }
    }

    $default = thean_lw_default_trigger_rules()[0];
    return [
        'vertical' => $default['vertical'],
        'horizontal' => $default['horizontal'],
        'display' => $default['display'],
        'custom_class' => $default['custom_class'],
    ];
}

function thean_lw_reward_wheel_label(array $reward): string
{
    if (!empty($reward['wheel_label'])) {
        return sanitize_text_field((string) $reward['wheel_label']);
    }

    switch ($reward['type']) {
        case 'percent':
            return (string) round((float) $reward['amount']) . '%';
        case 'fixed_cart':
            return round(((float) $reward['amount']) / 1000) . 'K';
        case 'free_shipping':
            return 'Freeship';
        case 'shipping_cap':
            return 'Ship-' . round(((float) $reward['amount']) / 1000) . 'K';
        case 'buy_x_get_y':
            return 'A+B';
        case 'taxonomy_quantity_discount':
            return ((string) ($reward['discount_mode'] ?? '') === 'percent')
                ? (string) round((float) $reward['amount']) . '%'
                : round(((float) $reward['amount']) / 1000) . 'K';
    }

    return sanitize_text_field((string) $reward['label']);
}

function thean_lw_normalize_positive_ids($raw): array
{
    $ids = is_array($raw) ? $raw : [$raw];
    $normalized = [];

    foreach ($ids as $id) {
        $id = absint($id);
        if ($id > 0) {
            $normalized[] = $id;
        }
    }

    return array_values(array_unique($normalized));
}

function thean_lw_normalize_term_slugs($raw): array
{
    $slugs = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string) $raw);
    $normalized = [];

    foreach ($slugs as $slug) {
        $slug = sanitize_title((string) $slug);
        if ($slug !== '') {
            $normalized[] = $slug;
        }
    }

    return array_values(array_unique($normalized));
}

function thean_lw_normalize_reward(array $reward): ?array
{
    $id = sanitize_key((string) ($reward['id'] ?? ''));
    $label = sanitize_text_field((string) ($reward['label'] ?? ''));
    $type = sanitize_key((string) ($reward['type'] ?? ''));

    if ($id === '' || $label === '' || !in_array($type, ['percent', 'fixed_cart', 'free_shipping', 'shipping_cap', 'buy_x_get_y', 'taxonomy_quantity_discount'], true)) {
        return null;
    }

    $amount = isset($reward['amount']) ? (float) $reward['amount'] : 0.0;
    $frequency = max(0, (int) ($reward['frequency'] ?? 0));
    $min_cart = max(0, (float) ($reward['min_cart'] ?? 0));
    $max_value = max(0, (float) ($reward['max_value'] ?? 0));
    $active = !empty($reward['active']);
    $wheel_label = sanitize_text_field((string) ($reward['wheel_label'] ?? ''));

    if ($type === 'percent') {
        $amount = min(max($amount, 0), 100);
    } elseif (in_array($type, ['fixed_cart', 'shipping_cap'], true)) {
        $amount = max($amount, 0);
    } elseif ($type === 'free_shipping' || $type === 'buy_x_get_y') {
        $amount = 0.0;
    } elseif ($type === 'taxonomy_quantity_discount') {
        $discount_mode = in_array($reward['discount_mode'] ?? '', ['fixed', 'percent'], true) ? (string) $reward['discount_mode'] : 'fixed';
        $amount = $discount_mode === 'percent' ? min(max($amount, 0), 100) : max($amount, 0);
    }

    if ($type === 'shipping_cap' && $amount <= 0) {
        return null;
    }

    $normalized = [
        'id' => $id,
        'label' => $label,
        'type' => $type,
        'amount' => $amount,
        'frequency' => $frequency,
        'min_cart' => $min_cart,
        'max_value' => $max_value,
        'active' => $active,
    ];

    if ($wheel_label !== '') {
        $normalized['wheel_label'] = $wheel_label;
    }

    // Mã chỉ áp cho các sản phẩm này (coupon WooCommerce product_ids): giỏ phải có ít nhất một sản phẩm,
    // fixed_cart chỉ trừ trên dòng của sản phẩm đó (tối đa bằng giá trị dòng).
    if (in_array($type, ['percent', 'fixed_cart'], true)) {
        $product_ids = thean_lw_normalize_positive_ids($reward['product_ids'] ?? []);
        if (!empty($product_ids)) {
            $normalized['product_ids'] = $product_ids;
        }
    }

    if ($type === 'buy_x_get_y') {
        $buy_product_ids = thean_lw_normalize_positive_ids($reward['buy_product_ids'] ?? []);
        $gift_product_id = absint($reward['gift_product_id'] ?? 0);

        if (empty($buy_product_ids) || $gift_product_id <= 0) {
            return null;
        }

        $normalized['buy_product_ids'] = $buy_product_ids;
        $normalized['buy_qty'] = max(1, (int) ($reward['buy_qty'] ?? 1));
        $normalized['gift_product_id'] = $gift_product_id;
        $normalized['gift_qty'] = max(1, (int) ($reward['gift_qty'] ?? 1));
    } elseif ($type === 'taxonomy_quantity_discount') {
        $taxonomy = in_array($reward['taxonomy'] ?? '', ['product_cat', 'product_tag'], true) ? (string) $reward['taxonomy'] : 'product_cat';
        $term_slugs = thean_lw_normalize_term_slugs($reward['term_slugs'] ?? []);
        $discount_mode = in_array($reward['discount_mode'] ?? '', ['fixed', 'percent'], true) ? (string) $reward['discount_mode'] : 'fixed';

        if (empty($term_slugs) || $amount <= 0) {
            return null;
        }

        $normalized['taxonomy'] = $taxonomy;
        $normalized['term_slugs'] = $term_slugs;
        $normalized['min_qty'] = max(1, (int) ($reward['min_qty'] ?? 1));
        $normalized['discount_mode'] = $discount_mode;
    }

    return $normalized;
}

function thean_lw_rewards(): array
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $decoded = json_decode((string) thean_lw_get_settings()['rewards_json'], true);
    $source = is_array($decoded) ? $decoded : thean_lw_default_rewards();
    $cache = [];

    foreach ($source as $reward) {
        if (!is_array($reward)) {
            continue;
        }

        $normalized = thean_lw_normalize_reward($reward);
        if ($normalized !== null) {
            $cache[] = $normalized;
        }
    }

    if (empty($cache)) {
        $cache = thean_lw_default_rewards();
    }

    return $cache;
}

function thean_lw_active_rewards(): array
{
    $segments = [];

    foreach (thean_lw_rewards() as $reward) {
        if (empty($reward['active']) || (int) $reward['frequency'] <= 0) {
            continue;
        }

        $segments[] = $reward;
    }

    if (empty($segments)) {
        foreach (thean_lw_default_rewards() as $reward) {
            $segments[] = $reward;
        }
    }

    return array_values($segments);
}

/**
 * Dựng coupon (chưa lưu) đúng cấu hình phần thưởng — nguồn duy nhất cho mã khách nhận (ui.php) và mã test (admin),
 * để mã test luôn hành xử y hệt mã thật. Nơi gọi thêm liên hệ / định danh / mô tả rồi save().
 */
function thean_lw_build_reward_coupon(array $reward, string $code_prefix, int $ttl): WC_Coupon
{
    $coupon = new WC_Coupon();
    $coupon->set_code($code_prefix . strtoupper(wp_generate_password(8, false, false)));
    $coupon->set_usage_limit(1);
    $coupon->set_usage_limit_per_user(1);
    $coupon->set_individual_use(false);
    $coupon->set_date_expires((new WC_DateTime())->setTimestamp(time() + $ttl));
    $coupon->update_meta_data('_thean_lw_reward_id', $reward['id']);
    $coupon->update_meta_data('_thean_lw_reward_type', $reward['type']);
    $coupon->update_meta_data('_thean_lw_reward_config', wp_json_encode($reward, JSON_UNESCAPED_UNICODE));
    // Dọn mã hết hạn (cleanup.php) quét theo meta này — mã test cũng được dọn.
    $coupon->update_meta_data('_thean_lw_claimed_at', time());

    if ((float) $reward['min_cart'] > 0) {
        $coupon->set_minimum_amount((string) $reward['min_cart']);
    }

    if (!empty($reward['product_ids'])) {
        $coupon->set_product_ids(array_map('absint', (array) $reward['product_ids']));
    }

    switch ($reward['type']) {
        case 'percent':
            $coupon->set_discount_type('percent');
            $coupon->set_amount((string) $reward['amount']);
            break;
        case 'fixed_cart':
            $coupon->set_discount_type('fixed_cart');
            $coupon->set_amount((string) $reward['amount']);
            break;
        case 'free_shipping':
            $coupon->set_discount_type('fixed_cart');
            $coupon->set_amount('0');
            $coupon->set_free_shipping(true);
            break;
        case 'shipping_cap':
        case 'buy_x_get_y':
        case 'taxonomy_quantity_discount':
            $coupon->set_discount_type('fixed_cart');
            $coupon->set_amount('0');
            break;
    }

    return $coupon;
}

/** Mã test: quản trị viên tạo từ trang cài đặt để thử một phần thưởng trên site thật. */
define('THEAN_LW_TEST_PREFIX', 'LW-TEST-');
define('THEAN_LW_TEST_TTL', 2 * HOUR_IN_SECONDS);

/**
 * Tạo mã test cho một phần thưởng (kể cả phần thưởng đang tắt / tần suất 0). Dùng 1 lần, hết hạn sau THEAN_LW_TEST_TTL.
 * Không gắn liên hệ / định danh khách → không hiện ở "Ưu đãi của tôi", tạo đơn hộ, Google Sheets.
 *
 * @return array{id:int,code:string}|WP_Error
 */
function thean_lw_create_test_coupon(string $reward_id)
{
    if (!class_exists('WC_Coupon')) {
        return new WP_Error('missing_wc', 'WooCommerce chưa sẵn sàng để tạo coupon.');
    }

    $reward = null;
    foreach (thean_lw_rewards() as $candidate) {
        if ((string) $candidate['id'] === $reward_id) {
            $reward = $candidate;
            break;
        }
    }
    if ($reward === null) {
        return new WP_Error('unknown_reward', 'Không tìm thấy phần thưởng "' . $reward_id . '" trong cấu hình.');
    }

    $user = wp_get_current_user();
    $coupon = thean_lw_build_reward_coupon($reward, THEAN_LW_TEST_PREFIX, THEAN_LW_TEST_TTL);
    $coupon->set_description(sprintf('Lucky Wheel - MÃ TEST: %s - tạo bởi %s', $reward['label'], $user->user_login ?: 'không rõ'));
    $coupon->update_meta_data('_thean_lw_test', (string) get_current_user_id());

    $coupon_id = $coupon->save();
    if (!$coupon_id) {
        return new WP_Error('coupon_failed', 'Không thể lưu mã test.');
    }

    return ['id' => (int) $coupon_id, 'code' => $coupon->get_code()];
}

/** @return WC_Coupon[] Mã test còn lưu, mới nhất trước. */
function thean_lw_test_coupons(int $limit = 20): array
{
    if (!class_exists('WC_Coupon')) {
        return [];
    }

    $ids = get_posts([
        'post_type' => 'shop_coupon',
        'post_status' => 'publish',
        'fields' => 'ids',
        'posts_per_page' => $limit,
        'orderby' => 'date',
        'order' => 'DESC',
        'no_found_rows' => true,
        'meta_query' => [['key' => '_thean_lw_test', 'compare' => 'EXISTS']],
    ]);

    return array_map(static fn ($id) => new WC_Coupon((int) $id), $ids);
}

/**
 * Trần giảm (max_value) cho mã vòng quay loại percent. WooCommerce không có "giảm tối đa", nên khi
 * phần trăm × giá trị giỏ vượt trần thì coupon được tính như fixed_cart = trần (đúng số tròn, không lệch
 * do làm tròn từng dòng). Chỉ đọc cấu hình đã chụp vào coupon lúc nhận mã (_thean_lw_reward_config).
 * Nạp ở file gốc (không ở ui.php) để chạy cả khi nhân viên tạo đơn hộ qua giỏ hàng trong admin-ajax.
 *
 * @return array{0:string,1:float}|null [discount_type, amount] khi trần có hiệu lực; null = giữ nguyên.
 */
function thean_lw_capped_percent_override($coupon): ?array
{
    static $busy = false;

    if ($busy || !$coupon instanceof WC_Coupon || !function_exists('WC') || !WC()->cart) {
        return null;
    }

    $busy = true;
    try {
        if ($coupon->get_discount_type('edit') !== 'percent') {
            return null;
        }

        $config = json_decode((string) $coupon->get_meta('_thean_lw_reward_config', true), true);
        if (!is_array($config) || ($config['type'] ?? '') !== 'percent') {
            return null;
        }

        $cap = (float) ($config['max_value'] ?? 0);
        $percent = (float) $coupon->get_amount('edit');
        if ($cap <= 0 || $percent <= 0) {
            return null;
        }

        // Cùng cơ sở WC_Discounts dùng cho percent: giá dòng (gồm thuế nếu giá đã gồm thuế).
        // Mã giới hạn product_ids thì chỉ tính trên các dòng của sản phẩm đó.
        $product_ids = array_map('absint', (array) $coupon->get_product_ids('edit'));
        $with_tax = wc_prices_include_tax();
        $base = 0.0;
        foreach (WC()->cart->get_cart() as $item) {
            if ($product_ids && !array_intersect($product_ids, [absint($item['product_id'] ?? 0), absint($item['variation_id'] ?? 0)])) {
                continue;
            }
            $base += (float) ($item['line_subtotal'] ?? 0) + ($with_tax ? (float) ($item['line_subtotal_tax'] ?? 0) : 0.0);
        }

        return $base * $percent / 100 > $cap ? ['fixed_cart', $cap] : null;
    } finally {
        $busy = false;
    }
}

function thean_lw_filter_capped_percent_type($type, $coupon)
{
    $override = thean_lw_capped_percent_override($coupon);
    return $override !== null ? $override[0] : $type;
}

function thean_lw_filter_capped_percent_amount($amount, $coupon)
{
    $override = thean_lw_capped_percent_override($coupon);
    return $override !== null ? $override[1] : $amount;
}

add_filter('woocommerce_coupon_get_discount_type', 'thean_lw_filter_capped_percent_type', 10, 2);
add_filter('woocommerce_coupon_get_amount', 'thean_lw_filter_capped_percent_amount', 10, 2);

function thean_lw_is_feature_ajax_request(): bool
{
    if (!wp_doing_ajax()) {
        return false;
    }

    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash((string) $_REQUEST['action'])) : '';

    // hithean_my_offers_load / _apply ("Ưu đãi của tôi", my-offers.php): đọc mã vòng quay của phiên + luật 1 mã vòng quay / đơn.
    return in_array($action, ['thean_lw_status', 'thean_lw_spin', 'thean_lw_claim', 'thean_lw_apply_coupon', 'hithean_my_offers_load', 'hithean_my_offers_apply'], true);
}

require_once thean_lw_feature_dir() . '/cleanup.php';

if (is_admin()) {
    require_once thean_lw_feature_dir() . '/admin.php';
}

if (thean_lw_is_enabled() && (!is_admin() || thean_lw_is_feature_ajax_request())) {
    require_once thean_lw_feature_dir() . '/ui.php';
}
