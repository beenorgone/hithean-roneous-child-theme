<?php
if (!defined('ABSPATH')) exit;

/**
 * Tạo đơn hộ khách hàng — chạy qua cart pipeline.
 *
 * Khác với plugin Phone Orders / màn tạo đơn native (dựng WC_Order trực tiếp,
 * bỏ qua mọi hook giá), module này mô phỏng một phiên giỏ hàng server-side
 * DƯỚI ĐÚNG DANH TÍNH KHÁCH HÀNG để coupon, BOGO/fees và phí/ship động
 * áp dụng đúng y như khách tự checkout, gồm cả giá theo role và rule ưu đãi.
 *
 * Route:  /tao-don/
 * Prefix: order_creator_*   (đặt tên tổng quát để tái dùng cho site khác)
 *
 * Tích hợp (tái dùng backend có sẵn của theme):
 *  - Xác nhận TT:     AJAX `confirm_order_payment` (shortcode-bank-transfer-confirmation.php)
 *  - Xử lý đơn:       meta `order_handling_status` (order-metabox.php)
 *  - Xem hóa đơn:     WC_Email_Customer_Invoice (preview HTML)
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/ai-address.php';

if (!defined('ORDER_CREATOR_ROUTE')) {
    define('ORDER_CREATOR_ROUTE', 'tao-don');
}
if (!defined('ORDER_CREATOR_NONCE')) {
    define('ORDER_CREATOR_NONCE', 'order_creator_nonce');
}
if (!defined('ORDER_CREATOR_CAP')) {
    define('ORDER_CREATOR_CAP', 'edit_shop_orders');
}

// ================================================================
// STATE — cờ + danh sách phí dùng trong pipeline (chỉ tác động khi active)
// ================================================================

function &order_creator_state(): array
{
    static $state = ['active' => false, 'fees' => [], 'is_admin' => false, 'manual_shipping' => false, 'shipping_cost' => null, 'source_prices' => [], 'coupon_results' => [], 'editing_order_coupons' => [], 'editing_order_customer_id' => 0, 'editing_order_id' => 0, 'operator_id' => 0, 'customer_id' => 0];
    return $state;
}

// ================================================================
// QUYỀN & TIỆN ÍCH CHUNG
// ================================================================

function order_creator_can(): bool
{
    return current_user_can(ORDER_CREATOR_CAP) || current_user_can('manage_woocommerce');
}

function order_creator_verify_ajax(): void
{
    if (!check_ajax_referer(ORDER_CREATOR_NONCE, 'nonce', false)) {
        wp_send_json_error(['message' => 'Phiên làm việc hết hạn, vui lòng tải lại trang.'], 403);
    }
    if (!order_creator_can()) {
        wp_send_json_error(['message' => 'Bạn không có quyền tạo đơn.'], 403);
    }
}

function order_creator_get_payload(): array
{
    $raw = isset($_POST['payload']) ? wp_unslash($_POST['payload']) : '';
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** Đảm bảo WC cart/session/customer được khởi tạo (admin-ajax không tự load). */
function order_creator_ensure_wc_cart(): void
{
    if (function_exists('WC') && WC()->cart === null && function_exists('wc_load_cart')) {
        wc_load_cart();
    }
}

// ================================================================
// CÀI ĐẶT (tab Tùy chỉnh — chỉ Admin)
// ================================================================

function order_creator_default_settings(): array
{
    return [
        'default_products'  => [],     // SP mặc định hiện khi focus ô tìm
        'show_image_stock'  => true,   // hiện ảnh + tồn trong kết quả
        'group_hidden_last' => true,   // SP ẩn/riêng tư xuống cuối
        'hide_manual_price' => false,
        'hide_line_discount' => false,
        'customer_fields'   => ['first_name', 'last_name', 'email', 'username', 'role', 'phone', 'address_1', 'address_2', 'city', 'state'],
        'customer_info_fields' => ['chat_link', 'facebook'],
        'order_fields'      => ['order_handling_status'],
    ];
}

function order_creator_get_settings(): array
{
    $saved = get_option('order_creator_settings', []);
    $settings = wp_parse_args(is_array($saved) ? $saved : [], order_creator_default_settings());
    $settings['default_products'] = array_values(array_filter(array_map('absint', (array) $settings['default_products'])));
    $settings['customer_fields']  = array_values(array_map('sanitize_key', (array) $settings['customer_fields']));
    // Địa chỉ mới (GHTK) bắt buộc Tỉnh/Thành + Phường/Xã — luôn hiện trong popup dù cài đặt cũ không tick.
    $settings['customer_fields']  = array_values(array_unique(array_merge($settings['customer_fields'], ['city', 'state'])));
    $settings['customer_info_fields'] = array_values(array_map('sanitize_key', (array) $settings['customer_info_fields']));
    $settings['order_fields']     = array_values(array_map('sanitize_key', (array) $settings['order_fields']));
    return $settings;
}

/**
 * Field "Thông tin khách hàng" (chỉ đọc) hiển thị từ user-meta.
 * hithean chưa có hệ thống điểm/CRM riêng → để trống; thêm field qua filter khi cần:
 *   add_filter('order_creator_customer_info_field_defs', fn($d) => $d + [
 *       'note' => ['label' => 'Ghi chú', 'meta_key' => 'private_about_note'],
 *   ]);
 */
function order_creator_customer_info_field_defs(): array
{
    return (array) apply_filters('order_creator_customer_info_field_defs', [
        'chat_link' => ['label' => 'Chat link', 'meta_key' => 'chat_link'],
        'facebook' => ['label' => 'Facebook', 'meta_key' => 'facebook'],
    ]);
}

/**
 * Field meta-đơn cấu hình hiển thị phía trên bảng tổng.
 * Key trùng meta_key của order-metabox.php để dữ liệu khớp với metabox WP Admin + cột ACP.
 */
function order_creator_order_field_defs(): array
{
    return [
        // order_handling_status: select_advanced multiple trong order-metabox.php (lưu dạng mảng).
        'order_handling_status' => [
            'label' => 'Trạng thái xử lý',
            'type' => 'checkboxes',
            'options' => [
                'Đã in phiếu xuất hàng'    => 'Đã in phiếu xuất hàng',
                'Chờ in vận đơn'           => 'Chờ in vận đơn',
                'Đã in vận đơn, chờ xử lý' => 'Đã in vận đơn, chờ xử lý',
                'Đã nhập kho vận chuyển'   => 'Đã nhập kho vận chuyển',
                'Cần chỉnh đơn'            => 'Cần chỉnh đơn',
                'Giao nhanh 1 giờ'         => 'Giao nhanh 1 giờ',
                'Giao nhanh 2 giờ'         => 'Giao nhanh 2 giờ',
                'Giao nhanh 4 giờ'         => 'Giao nhanh 4 giờ',
                'Thiếu SP'                 => 'Thiếu SP',
            ],
        ],
    ];
}

function order_creator_apply_order_meta(WC_Order $order, array $payload): void
{
    $values = isset($payload['order_meta']) && is_array($payload['order_meta']) ? $payload['order_meta'] : [];
    $enabled = array_flip(order_creator_get_settings()['order_fields']);
    foreach (order_creator_order_field_defs() as $key => $field) {
        if (!isset($enabled[$key])) {
            continue;
        }
        $raw = $values[$key] ?? (in_array($field['type'], ['multi_select', 'checkboxes'], true) ? [] : '');
        $allowed = $field['type'] === 'checkboxes' ? array_keys($field['options']) : $field['options'];
        if (in_array($field['type'], ['multi_select', 'checkboxes'], true)) {
            $value = array_values(array_intersect($allowed, array_map('sanitize_text_field', (array) $raw)));
        } else {
            $value = sanitize_text_field((string) $raw);
            $value = in_array($value, $allowed, true) ? $value : '';
        }
        $order->update_meta_data($key, $value);
    }
}

/**
 * Field user-meta tùy biến hiển thị/sửa trong popup khách hàng.
 * hithean chưa có metabox user riêng → để trống; mở rộng qua filter khi cần:
 *   add_filter('order_creator_customer_custom_field_defs', fn($f) => $f + [
 *       'cccd' => ['label' => 'CCCD', 'type' => 'text'],
 *   ]);
 * Mỗi field: ['label' => string, 'type' => 'text'|'email'|'textarea'].
 */
function order_creator_customer_custom_field_defs(): array
{
    $fields = [];
    foreach ((array) apply_filters('order_creator_customer_custom_field_defs', []) as $id => $def) {
        $id = sanitize_key((string) $id);
        $type = $def['type'] ?? 'text';
        if ($id === '' || !in_array($type, ['text', 'email', 'textarea'], true)) {
            continue;
        }
        $fields[$id] = [
            'label' => sanitize_text_field((string) ($def['label'] ?? $id)),
            'type'  => $type,
        ];
    }

    return $fields;
}

/** Danh sách field có thể bật/tắt cho popup khách hàng. */
function order_creator_customer_field_defs(): array
{
    return array_merge([
        'first_name' => 'First name',
        'last_name'  => 'Last name',
        'email'      => 'E-mail',
        'username'   => 'Username',
        'role'       => 'Role',
        'phone'      => 'Phone',
        'address_1'  => 'Address 1',
        'address_2'  => 'Address 2',
        'city'       => 'Phường/Xã (city)',
        'state'      => 'Tỉnh/Thành (state)',
    ], wp_list_pluck(order_creator_customer_custom_field_defs(), 'label'));
}

// ================================================================
// HOOK CHÍNH SÁCH GIÁ THỦ CÔNG (chỉ chạy trong pipeline của module)
// ================================================================

/** Ghi đè giá / giảm giá theo dòng — chạy sau các plugin chính sách giá. */
add_action('woocommerce_before_calculate_totals', function ($cart) {
    $state = &order_creator_state();
    if (!$state['active'] || !($cart instanceof WC_Cart)) {
        return;
    }
    foreach ($cart->get_cart() as $item) {
        if (empty($item['data']) || !($item['data'] instanceof WC_Product)) {
            continue;
        }

        // Một số rule giá trả về giá rỗng cho SP hidden/hết hàng ở context "view".
        // Giữ giá hiệu lực đã snapshot lúc nhân viên thêm sản phẩm để cart vẫn tính được.
        if (isset($item['_oc_source_price']) && is_numeric($item['_oc_source_price']) && !is_numeric($item['data']->get_price())) {
            $item['data']->set_price(max(0, (float) $item['_oc_source_price']));
        }

        if (empty($state['is_admin'])) {
            continue; // giá sửa / giảm theo dòng chỉ dành cho admin
        }
        if (isset($item['_oc_manual_price']) && $item['_oc_manual_price'] !== '') {
            $item['data']->set_price(max(0, (float) $item['_oc_manual_price']));
        } elseif (!empty($item['_oc_line_discount'])) {
            $price = (float) $item['data']->get_price();
            $item['data']->set_price(max(0, $price - (float) $item['_oc_line_discount']));
        }
    }
}, 1000);

/** Phí thủ công + giảm giá đơn (giảm = phí âm). */
add_action('woocommerce_cart_calculate_fees', function ($cart) {
    $state = &order_creator_state();
    if (!$state['active'] || !($cart instanceof WC_Cart)) {
        return;
    }
    foreach ($state['fees'] as $fee) {
        $name = $fee['name'] !== '' ? $fee['name'] : 'Điều chỉnh';
        $cart->add_fee($name, (float) $fee['amount'], false);
    }
}, 1000);

/**
 * Khi chỉnh sửa đơn đã dùng mã ưu đãi: lượt dùng của mã đã bị chính đơn này
 * ghi nhận (WooCommerce tăng usage khi đơn sang trạng thái tính phí), nên áp
 * lại mã trong lúc sửa sẽ bị chặn "đã hết lượt". Trừ ảo 1 lượt của đơn đang
 * sửa lúc validate — không ghi DB nên usage thật không bị lệch.
 */
add_filter('woocommerce_coupon_get_usage_count', function ($count, $coupon) {
    $state = &order_creator_state();
    if (!$state['active'] || empty($state['editing_order_coupons']) || !($coupon instanceof WC_Coupon)) {
        return $count;
    }
    $code = wc_format_coupon_code($coupon->get_code());
    if (in_array($code, $state['editing_order_coupons'], true)) {
        return max(0, (int) $count - 1);
    }
    return $count;
}, 1000, 2);

/** Tương tự cho giới hạn lượt dùng / khách: bỏ qua check khi lượt đó là của chính đơn đang sửa. */
add_filter('woocommerce_coupon_validate_user_usage_limit', function ($validate, $user_id, $coupon) {
    $state = &order_creator_state();
    if (!$validate || !$state['active'] || empty($state['editing_order_coupons']) || !($coupon instanceof WC_Coupon)) {
        return $validate;
    }
    $code = wc_format_coupon_code($coupon->get_code());
    if (in_array($code, $state['editing_order_coupons'], true) && (int) $user_id === (int) $state['editing_order_customer_id']) {
        return false;
    }
    return $validate;
}, 1000, 3);

/** Woo Discount Rules Pro có rule freeship riêng nhưng đôi khi chưa register rate trong AJAX. */
function order_creator_wdr_free_shipping_applies(): bool
{
    if (class_exists('\WDRPro\App\Rules\FreeShipping') && is_callable(['\WDRPro\App\Rules\FreeShipping', 'cartHasFreeShipping'])) {
        return (bool) \WDRPro\App\Rules\FreeShipping::cartHasFreeShipping();
    }
    if (class_exists('\Wdr\App\Controllers\DiscountCalculator') && is_callable(['\Wdr\App\Controllers\DiscountCalculator', 'getFreeshippingMethod'])) {
        $discount = \Wdr\App\Controllers\DiscountCalculator::getFreeshippingMethod();
        return !empty($discount['free_shipping']);
    }
    return false;
}

/**
 * Ship trong order creator:
 * - Không nhập phí thủ công: giữ pipeline checkout, bổ sung rate WDR freeship nếu rule đang apply.
 * - Có nhập phí thủ công: ghi đè cost của mọi rate để đơn lưu đúng phí nhân viên đặt.
 */
add_filter('woocommerce_package_rates', function ($rates) {
    $state = &order_creator_state();
    if (!$state['active'] || !is_array($rates)) {
        return $rates;
    }

    if (empty($state['manual_shipping'])) {
        if (order_creator_wdr_free_shipping_applies() && !isset($rates['wdr_free_shipping'])) {
            $rates['wdr_free_shipping'] = new WC_Shipping_Rate(
                'wdr_free_shipping',
                __('Free shipping', 'woo-discount-rules-pro'),
                0,
                [],
                'wdr_free_shipping'
            );
        }
        return $rates;
    }

    if ($state['shipping_cost'] === null) {
        return $rates;
    }

    $cost  = max(0, (float) $state['shipping_cost']);
    $taxes = wc_tax_enabled() ? WC_Tax::calc_shipping_tax($cost, WC_Tax::get_shipping_tax_rates()) : [];
    foreach ($rates as $rate) {
        $rate->set_cost($cost);
        if (wc_tax_enabled()) {
            $rate->set_taxes($taxes);
        }
    }
    return $rates;
}, 1000);

/** Cho phép thêm SP hết hàng/backorder khi tạo đơn hộ khách. */
add_filter('woocommerce_add_to_cart_validation', function ($passed) {
    $state = &order_creator_state();
    return $state['active'] ? true : $passed;
}, 1000);

/** Chỉ trong phiên tạo đơn: cho phép nhân viên thêm SP ẩn hoặc hết hàng. */
add_filter('woocommerce_is_purchasable', function ($purchasable) {
    $state = &order_creator_state();
    return $state['active'] ? true : $purchasable;
}, 1000);

add_filter('woocommerce_product_is_in_stock', function ($in_stock) {
    $state = &order_creator_state();
    return $state['active'] ? true : $in_stock;
}, 1000);

add_filter('woocommerce_product_has_enough_stock', function ($has_enough_stock) {
    $state = &order_creator_state();
    return $state['active'] ? true : $has_enough_stock;
}, 1000);

/** Fallback giá lưu trong DB khi một filter front-end ẩn giá SP không thể mua. */
add_filter('woocommerce_product_get_price', function ($price, $product) {
    $state = &order_creator_state();
    if (!$state['active'] || is_numeric($price) || !($product instanceof WC_Product)) {
        return $price;
    }

    $source_price = $state['source_prices'][$product->get_id()] ?? null;
    return is_numeric($source_price) ? (string) $source_price : $price;
}, PHP_INT_MAX, 2);

// ================================================================
// CART PIPELINE
// ================================================================

/**
 * Chạy callback dưới danh tính khách hàng đích, snapshot + khôi phục giỏ của
 * nhân viên. Mạo danh current_user để plugin đọc đúng role/khách.
 */
function order_creator_with_customer_context(int $user_id, callable $fn)
{
    order_creator_ensure_wc_cart();

    $state = &order_creator_state();
    $orig_user           = get_current_user_id();
    $orig_session_cart   = WC()->session ? WC()->session->get('cart') : null;
    $orig_chosen         = WC()->session ? WC()->session->get('chosen_shipping_methods') : null;

    $state['active']   = true;
    $state['operator_id'] = $orig_user; // nhân viên thao tác (ghi chú đơn dùng tên này, không phải tên khách)
    $state['customer_id'] = $user_id;   // khách đích (0 = vãng lai) — order_creator_guard_operator_identity()
    $state['is_admin'] = current_user_can('manage_options'); // operator hiện tại (trước khi mạo danh)

    try {
        // Khách vãng lai cũng phải rời danh tính nhân viên (user 0): nếu không, giá theo role / rule ưu đãi theo vai trò
        // (Wholesale Suite, Woo Discount Rules…) đọc role của NHÂN VIÊN. Quyền thao tác đã snapshot ở $state phía trên.
        wp_set_current_user($user_id > 0 ? $user_id : 0);
        if (WC()->session) {
            WC()->session->set('order_awaiting_payment', false); // tránh tái dùng đơn nháp của NV
        }
        WC()->cart->empty_cart(false);
        WC()->customer = new WC_Customer($user_id > 0 ? $user_id : 0);

        return $fn();
    } finally {
        $state['active'] = false;
        $state['fees']   = [];
        $state['manual_shipping'] = false;
        $state['shipping_cost'] = null;
        $state['source_prices'] = [];
        $state['coupon_results'] = [];
        $state['editing_order_coupons'] = [];
        $state['editing_order_customer_id'] = 0;
        $state['editing_order_id'] = 0;
        $state['operator_id'] = 0;
        $state['customer_id'] = 0;

        WC()->cart->empty_cart(false);
        if (WC()->session) {
            if (is_array($orig_session_cart)) {
                WC()->session->set('cart', $orig_session_cart);
            }
            WC()->session->set('chosen_shipping_methods', $orig_chosen);
        }
        wp_set_current_user($orig_user);
        WC()->customer = new WC_Customer($orig_user > 0 ? $orig_user : 0);
        WC()->cart->get_cart_from_session();
    }
}

/**
 * Link sửa coupon cho operator. Không dùng get_edit_post_link() trong lúc
 * mạo danh khách vì hàm đó kiểm tra quyền theo current user hiện tại.
 */
function order_creator_coupon_edit_url(int $coupon_id): string
{
    if ($coupon_id <= 0 || empty(order_creator_state()['is_admin'])) {
        return '';
    }

    return (string) add_query_arg([
        'post'   => $coupon_id,
        'action' => 'edit',
    ], admin_url('post.php'));
}

function order_creator_coupon_description(WC_Coupon $coupon): string
{
    $description = wp_strip_all_tags((string) $coupon->get_description());
    if ($description !== '') {
        return $description;
    }

    return wp_strip_all_tags((string) get_post_meta($coupon->get_id(), 'description', true));
}

/** Xoá cache rate để các rule ship/free-ship chạy lại theo cart hiện tại. */
function order_creator_reset_shipping_cache(): void
{
    if (!WC()->session || !WC()->cart) {
        return;
    }
    foreach (array_keys(WC()->cart->get_shipping_packages()) as $package_key) {
        WC()->session->set('shipping_for_package_' . $package_key, false);
    }
}

/** Chọn shipping rate giống checkout: ưu tiên freeship, rồi rate đang chọn, rồi rate đầu tiên. */
function order_creator_choose_checkout_shipping_rate(): void
{
    if (!function_exists('WC') || !WC()->session || !WC()->shipping()) {
        return;
    }

    $chosen = (array) WC()->session->get('chosen_shipping_methods', []);
    $changed = false;
    foreach (WC()->shipping()->get_packages() as $package_key => $package) {
        $rates = (array) ($package['rates'] ?? []);
        $current_id = (string) ($chosen[$package_key] ?? '');
        $current_rate = $current_id !== '' && isset($rates[$current_id]) ? $rates[$current_id] : null;
        $fallback_id = '';
        $package_changed = false;
        foreach ($rates as $rate_id => $rate) {
            if ($fallback_id === '') {
                $fallback_id = (string) $rate_id;
            }
            if (!is_callable([$rate, 'get_method_id'])) {
                continue;
            }
            $method_id = (string) $rate->get_method_id();
            if (in_array($method_id, ['wdr_free_shipping', 'free_shipping'], true) && (float) $rate->get_cost() <= 0) {
                $chosen[$package_key] = $rate_id;
                $changed = true;
                $package_changed = true;
                break;
            }
        }
        if (!$package_changed && !$current_rate && $fallback_id !== '') {
            $chosen[$package_key] = $fallback_id;
            $changed = true;
        }
    }

    if ($changed) {
        WC()->session->set('chosen_shipping_methods', $chosen);
    }
}

/**
 * Tính tổng theo checkout pipeline và refresh shipping sau khi discount rules
 * đã chạy, vì một số rule freeship chỉ quyết định trong pha calculate_totals.
 */
function order_creator_calculate_cart_totals(): void
{
    order_creator_reset_shipping_cache();
    WC()->cart->calculate_shipping();
    WC()->cart->calculate_totals();
    // Nạp lại product object sạch từ session trước khi tính tổng lần 2, vì
    // lần 1 có thể đã set_price() giá đã giảm lên object hiện tại (WDR, hook giá
    // thủ công...). Không reload thì lần 2 tính discount tiếp trên giá ĐÃ giảm
    // của lần 1 thay vì giá gốc → sai tier luỹ tiến (VD: 3 SP cùng mã giảm
    // 5%/5%/10% ở checkout nhưng lệch bậc khi tạo đơn).
    WC()->cart->get_cart_from_session();
    order_creator_reset_shipping_cache();
    WC()->cart->calculate_shipping();
    order_creator_choose_checkout_shipping_rate();
    WC()->cart->calculate_totals();
}

/** Nạp SP, coupon, phí, ship vào giỏ theo payload (chưa tính tổng). */
function order_creator_populate_cart(array $payload): void
{
    $state = &order_creator_state();
    $state['fees'] = [];
    $state['manual_shipping'] = isset($payload['shipping_cost']) && $payload['shipping_cost'] !== '' && is_numeric($payload['shipping_cost']);
    $state['shipping_cost'] = $state['manual_shipping']
        ? max(0, (float) $payload['shipping_cost'])
        : null;

    // Đang sửa đơn: gom các mã ưu đãi mà đơn này ĐÃ ghi nhận lượt dùng, để filter
    // validate coupon trừ ảo lượt của chính đơn này (xem hook phía trên).
    $state['editing_order_coupons'] = [];
    $state['editing_order_customer_id'] = 0;
    $edit_order_id = absint($payload['order_id'] ?? 0);
    $state['editing_order_id'] = $edit_order_id; // đơn đang sửa — phí giỏ của module khác (VD phải thu — order-anxu-fee.php) giữ đúng dòng của đơn này
    if ($edit_order_id > 0) {
        $edit_order = wc_get_order($edit_order_id);
        if ($edit_order instanceof WC_Order) {
            $data_store = $edit_order->get_data_store();
            $usage_recorded = is_callable([$data_store, 'get_recorded_coupon_usage_counts'])
                ? (bool) $data_store->get_recorded_coupon_usage_counts($edit_order)
                : wc_string_to_bool((string) $edit_order->get_meta('_recorded_coupon_usage_counts'));
            if ($usage_recorded) {
                $codes = method_exists($edit_order, 'get_coupon_codes') ? $edit_order->get_coupon_codes() : $edit_order->get_used_coupons();
                foreach ((array) $codes as $code) {
                    $state['editing_order_coupons'][] = wc_format_coupon_code((string) $code);
                }
                $state['editing_order_customer_id'] = (int) $edit_order->get_customer_id();
            }
        }
    }

    $billing  = isset($payload['billing']) && is_array($payload['billing']) ? $payload['billing'] : [];
    $shipping = isset($payload['shipping']) && is_array($payload['shipping']) ? $payload['shipping'] : [];
    $ship_for_calc = !empty($shipping) ? $shipping : $billing;

    if (WC()->customer) {
        WC()->customer->set_billing_country($billing['country'] ?? 'VN');
        // SĐT / email người đặt: module khác tính phí theo khách (VD phải thu theo SĐT / email — order-anxu-fee.php).
        WC()->customer->set_billing_phone(sanitize_text_field($billing['phone'] ?? ''));
        WC()->customer->set_billing_email(sanitize_email($billing['email'] ?? ''));
        WC()->customer->set_shipping_country($ship_for_calc['country'] ?? 'VN');
        WC()->customer->set_shipping_state($ship_for_calc['state'] ?? '');
        WC()->customer->set_shipping_city($ship_for_calc['city'] ?? '');
        WC()->customer->set_shipping_postcode($ship_for_calc['postcode'] ?? '');
        WC()->customer->set_shipping_address_1($ship_for_calc['address_1'] ?? '');
    }

    $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : [];
    // WooCommerce core hook calculate_totals chạy sau MỖI add_to_cart. Vì trang
    // tạo đơn nạp cả giỏ trong 1 request (khác web: mỗi lần thêm giỏ là 1 request
    // riêng), rule số lượng của WDR sẽ tính khi giỏ chưa đủ hàng và cache kết quả
    // theo từng variation trong suốt request → 2 dòng đầu kẹt ở bậc thấp (5%) dù
    // tổng qty đạt bậc cao (10%). Tắt auto-calc khi nạp, nạp đủ rồi tính 1 lần.
    remove_action('woocommerce_add_to_cart', [WC()->cart, 'calculate_totals'], 20);
    remove_action('woocommerce_applied_coupon', [WC()->cart, 'calculate_totals'], 20);
    foreach ($items as $item) {
        $product_id   = absint($item['product_id'] ?? 0);
        $variation_id = absint($item['variation_id'] ?? 0);
        $qty          = max(1, (float) ($item['qty'] ?? 1));
        if ($product_id <= 0 || !empty($item['auto_gift'])) {
            continue; // quà WDR không bao giờ là hàng nạp vào giỏ (chặn rule chạy chồng)
        }

        $price_product = $variation_id > 0 ? wc_get_product($variation_id) : wc_get_product($product_id);
        if (!$price_product instanceof WC_Product) {
            continue;
        }

        $cart_item_data = [];
        // Context "edit" đọc _price đã lưu (sale price nếu có), không bị các filter
        // front-end ẩn giá đối với SP hidden/hết hàng tác động.
        $source_price = $price_product->get_price('edit');
        if (is_numeric($source_price)) {
            $cart_item_data['_oc_source_price'] = (float) $source_price;
            $state['source_prices'][$price_product->get_id()] = (float) $source_price;
        }
        if (isset($item['manual_price']) && $item['manual_price'] !== '' && $item['manual_price'] !== null) {
            $cart_item_data['_oc_manual_price'] = (float) $item['manual_price'];
        }
        if (!empty($item['line_discount'])) {
            $cart_item_data['_oc_line_discount'] = (float) $item['line_discount'];
        }

        $variation_attrs = [];
        if ($variation_id > 0) {
            $variation = wc_get_product($variation_id);
            if ($variation instanceof WC_Product_Variation) {
                $variation_attrs = $variation->get_variation_attributes();
            }
        }

        WC()->cart->add_to_cart($product_id, $qty, $variation_id, $variation_attrs, $cart_item_data);
    }

    // Giỏ đã đủ hàng: bật lại auto-calc rồi tính tổng 1 lần để (1) WDR chạy đúng
    // bậc số lượng ngay từ lần tính đầu tiên (cache trong request giữ giá trị đúng)
    // và (2) coupon validation phía dưới đọc đúng subtotal.
    add_action('woocommerce_add_to_cart', [WC()->cart, 'calculate_totals'], 20, 0);
    add_action('woocommerce_applied_coupon', [WC()->cart, 'calculate_totals'], 20, 0);
    WC()->cart->calculate_totals();

    $fees = isset($payload['fees']) && is_array($payload['fees']) ? $payload['fees'] : [];
    foreach ($fees as $fee) {
        $state['fees'][] = [
            'name'   => sanitize_text_field($fee['name'] ?? ''),
            'amount' => (float) ($fee['amount'] ?? 0),
        ];
    }

    $state['coupon_results'] = [];
    $coupons = isset($payload['coupons']) && is_array($payload['coupons']) ? $payload['coupons'] : [];
    foreach ($coupons as $raw_code) {
        $code = wc_format_coupon_code(wc_clean((string) $raw_code));
        if ($code === '') {
            continue;
        }
        if (WC()->cart->has_discount($code)) {
            $state['coupon_results'][$code] = ['applied' => true, 'message' => ''];
            continue;
        }
        // Bắt notice lỗi của WooCommerce để báo lý do thất bại thân thiện cho nhân viên.
        if (function_exists('wc_clear_notices')) {
            wc_clear_notices();
        }
        $ok      = WC()->cart->apply_coupon($code);
        $applied = $ok && WC()->cart->has_discount($code);
        $message = '';
        if (!$applied && function_exists('wc_get_notices')) {
            foreach (wc_get_notices('error') as $notice) {
                $text    = is_array($notice) ? ($notice['notice'] ?? '') : (string) $notice;
                $message = trim($message . ' ' . wp_strip_all_tags((string) $text));
            }
        }
        if (function_exists('wc_clear_notices')) {
            wc_clear_notices();
        }
        $state['coupon_results'][$code] = [
            'applied' => $applied,
            'message' => $applied ? '' : ($message !== '' ? $message : 'Mã ưu đãi không áp dụng được cho đơn này.'),
        ];
    }

    if ($state['manual_shipping'] && !empty($payload['shipping_method']) && WC()->session) {
        WC()->session->set('chosen_shipping_methods', [wc_clean((string) $payload['shipping_method'])]);
    } elseif (!$state['manual_shipping'] && WC()->session) {
        WC()->session->set('chosen_shipping_methods', []);
    }
    // Xoá cache rate (WC cache theo hash gói hàng, không gồm phí ship thủ công) để
    // filter woocommerce_package_rates chạy lại với shipping_cost mới mỗi lần tính.
    order_creator_reset_shipping_cache();
    WC()->cart->calculate_shipping();
}

/**
 * Đối chiếu kết quả áp mã với giỏ SAU KHI tính tổng xong.
 *
 * apply_coupon() thành công chỉ nghĩa là mã vào được danh sách mã của giỏ; ở lần
 * calculate_totals sau, WooCommerce có thể loại mã (WC_Discounts trả lỗi) nhưng vẫn
 * để mã nằm trong giỏ với giá trị 0đ → UI từng hiện ✓ mà không trừ tiền, và đơn
 * được tạo thiếu khoản giảm. Ở đây hạ các mã đó về "thất bại" kèm lý do thật.
 */
function order_creator_verify_coupon_results(): void
{
    $state = &order_creator_state();
    if (empty($state['coupon_results']) || !WC()->cart) {
        return;
    }
    $cart = WC()->cart;
    foreach ($state['coupon_results'] as $code => $result) {
        if (empty($result['applied'])) {
            continue;
        }
        $code = (string) $code;
        if (!$cart->has_discount($code)) {
            $state['coupon_results'][$code] = ['applied' => false, 'message' => 'Mã bị WooCommerce gỡ khỏi giỏ khi tính tổng.'];
            continue;
        }
        $discount = (float) $cart->get_coupon_discount_amount($code, false);
        $coupon   = new WC_Coupon($code);
        // Mã chỉ miễn phí ship / giá trị 0 thì giảm 0đ là đúng.
        if ($discount > 0 || $coupon->get_free_shipping() || (float) $coupon->get_amount() <= 0) {
            continue;
        }
        $reason  = '';
        $checker = new WC_Discounts($cart);
        $valid   = $checker->is_coupon_valid($coupon);
        if (is_wp_error($valid)) {
            $reason = wp_strip_all_tags($valid->get_error_message());
        }
        $state['coupon_results'][$code] = [
            'applied' => false,
            'message' => $reason !== ''
                ? $reason
                : 'Mã có trong giỏ nhưng không trừ được tiền (giảm 0đ) — WooCommerce loại mã khi tính tổng.',
        ];
    }
}

/** Tạo / cập nhật đơn: chặn khi có mã đã chọn mà không áp được (tránh đơn thiếu khoản giảm). */
function order_creator_assert_coupons_applied(): void
{
    order_creator_verify_coupon_results();
    $failed = [];
    foreach (order_creator_state()['coupon_results'] as $code => $result) {
        if (empty($result['applied'])) {
            $failed[] = '"' . $code . '": ' . ($result['message'] ?? 'không áp dụng được');
        }
    }
    if ($failed) {
        throw new Exception("Chưa tạo đơn vì mã ưu đãi không áp dụng được:\n- " . implode("\n- ", $failed) . "\nGỡ mã hoặc sửa mã rồi thử lại.");
    }
}

/**
 * Thông tin tóm tắt 1 mã ưu đãi để hiển thị popup "Xem chi tiết".
 * Trả về null khi mã không tồn tại trong hệ thống.
 */
function order_creator_coupon_detail(string $code): ?array
{
    $code = wc_format_coupon_code($code);
    $id   = function_exists('wc_get_coupon_id_by_code') ? wc_get_coupon_id_by_code($code) : 0;
    if (!$id) {
        return null;
    }
    $coupon = new WC_Coupon($id);

    $type_labels = function_exists('wc_get_coupon_types') ? wc_get_coupon_types() : [];
    $type        = $coupon->get_discount_type();
    $amount      = (float) $coupon->get_amount();
    $amount_text = $type === 'percent'
        ? wc_format_decimal($amount, false, true) . '%'
        : wp_strip_all_tags(wc_price($amount));

    $rows   = [];
    $rows[] = ['label' => 'Loại giảm', 'value' => $type_labels[$type] ?? $type];
    $rows[] = ['label' => 'Giá trị', 'value' => $amount_text];
    if ($coupon->get_free_shipping()) {
        $rows[] = ['label' => 'Miễn phí ship', 'value' => 'Có'];
    }
    if ((float) $coupon->get_minimum_amount() > 0) {
        $rows[] = ['label' => 'Đơn tối thiểu', 'value' => wp_strip_all_tags(wc_price($coupon->get_minimum_amount()))];
    }
    if ((float) $coupon->get_maximum_amount() > 0) {
        $rows[] = ['label' => 'Đơn tối đa', 'value' => wp_strip_all_tags(wc_price($coupon->get_maximum_amount()))];
    }
    $expiry = $coupon->get_date_expires();
    if ($expiry) {
        $rows[] = ['label' => 'Hết hạn', 'value' => $expiry->date_i18n('d/m/Y')];
    }
    if ((int) $coupon->get_usage_limit() > 0) {
        $rows[] = ['label' => 'Lượt dùng', 'value' => (int) $coupon->get_usage_count() . ' / ' . (int) $coupon->get_usage_limit()];
    }
    if ((int) $coupon->get_usage_limit_per_user() > 0) {
        $rows[] = ['label' => 'Giới hạn / khách', 'value' => (string) (int) $coupon->get_usage_limit_per_user()];
    }
    if ($coupon->get_individual_use()) {
        $rows[] = ['label' => 'Dùng riêng', 'value' => 'Không cộng dồn mã khác'];
    }
    if ($coupon->get_exclude_sale_items()) {
        $rows[] = ['label' => 'SP đang sale', 'value' => 'Không áp dụng'];
    }

    $product_names = function (array $ids): string {
        $names = [];
        foreach ($ids as $pid) {
            $p = wc_get_product($pid);
            if ($p) {
                $names[] = $p->get_name();
            }
        }
        return implode(', ', $names);
    };
    $category_names = function (array $ids): string {
        $names = [];
        foreach ($ids as $cid) {
            $term = get_term($cid, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $names[] = $term->name;
            }
        }
        return implode(', ', $names);
    };
    if ($coupon->get_product_ids()) {
        $rows[] = ['label' => 'Chỉ áp dụng SP', 'value' => $product_names($coupon->get_product_ids())];
    }
    if ($coupon->get_excluded_product_ids()) {
        $rows[] = ['label' => 'Loại trừ SP', 'value' => $product_names($coupon->get_excluded_product_ids())];
    }
    if ($coupon->get_product_categories()) {
        $rows[] = ['label' => 'Chỉ áp dụng danh mục', 'value' => $category_names($coupon->get_product_categories())];
    }
    if ($coupon->get_excluded_product_categories()) {
        $rows[] = ['label' => 'Loại trừ danh mục', 'value' => $category_names($coupon->get_excluded_product_categories())];
    }
    if ($coupon->get_email_restrictions()) {
        $rows[] = ['label' => 'Giới hạn email', 'value' => implode(', ', $coupon->get_email_restrictions())];
    }

    // Quyền sửa coupon kiểm tra theo operator (đã snapshot trước khi mạo danh khách).
    $is_admin = !empty(order_creator_state()['is_admin']);

    return [
        'code'        => $coupon->get_code(),
        'description' => order_creator_coupon_description($coupon),
        'rows'        => $rows,
        'edit_url'    => $is_admin ? order_creator_coupon_edit_url($id) : '',
    ];
}

/** Đọc giỏ đã tính → mảng cho UI (preview, không lưu). */
/**
 * Dòng quà Woo Discount Rules tự thêm (BOGO mua X tặng X / tặng Y): cart item mang khóa `wdr_free_product`… Quà do rule
 * quyết định theo giỏ — KHÔNG phải hàng nhân viên chọn. Hàm thuần trên mảng khóa => giá trị.
 */
function order_creator_is_wdr_gift_data(array $data): bool
{
    foreach ($data as $key => $value) {
        $key = strtolower((string) $key);
        if ($key === '_oc_auto_gift' && (string) (is_scalar($value) ? $value : '') === '1') {
            return true;
        }
        if (strpos($key, 'wdr') !== false && strpos($key, 'free') !== false && !empty($value)) {
            return true;
        }
    }
    return false;
}

/**
 * Dòng đơn là quà WDR tự thêm? Cờ `_oc_auto_gift` (Trang Tạo đơn ghi khi lưu) / khóa meta WDR có "free"; dòng 0đ có meta WDR
 * cũng tính (đơn cũ). Dòng 0đ không có meta WDR = quà nhân viên tự thêm → giữ.
 */
function order_creator_order_item_is_wdr_gift(WC_Order_Item $item): bool
{
    $meta = [];
    foreach ($item->get_meta_data() as $m) {
        $meta[(string) $m->key] = $m->value;
    }
    if (order_creator_is_wdr_gift_data($meta)) {
        return true;
    }
    $zero = is_callable([$item, 'get_subtotal']) && (float) $item->get_subtotal() == 0.0 && (float) $item->get_total() == 0.0;
    if ($zero) {
        foreach (array_keys($meta) as $key) {
            if (stripos($key, 'wdr') !== false) return true;
        }
    }
    return false;
}

/**
 * Nhãn ưu đãi của Woo Discount Rules (tiêu đề rule + nhãn giảm giỏ `cart_adjustments.label`), chữ thường — để nhận ra phí âm /
 * coupon ảo WDR tạo trên đơn CŨ (chưa có cờ `_oc_auto_fee`). Đọc cả rule đã tắt (đơn cũ có thể dùng rule nay đã tắt).
 */
function order_creator_wdr_labels(): array
{
    static $labels = null;
    if ($labels !== null) {
        return $labels;
    }
    global $wpdb;
    $labels = [];
    $table = $wpdb->prefix . 'wdr_rules';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        return $labels;
    }
    foreach ((array) $wpdb->get_results("SELECT title, cart_adjustments FROM `$table` WHERE deleted = 0", ARRAY_A) as $row) {
        $adj = json_decode((string) ($row['cart_adjustments'] ?? ''), true);
        foreach ([(string) ($row['title'] ?? ''), is_array($adj) ? (string) ($adj['label'] ?? '') : ''] as $label) {
            $label = strtolower(trim($label));
            if ($label !== '') {
                $labels[$label] = true;
                $labels[wc_format_coupon_code($label)] = true;
            }
        }
    }
    return $labels;
}

/** Phí của giỏ có phải phí nhân viên nhập (state fees) không — còn lại do plugin (WDR giảm giỏ dạng phí âm…) tự thêm. */
function order_creator_cart_fee_is_manual($fee): bool
{
    $name = is_object($fee) ? (string) ($fee->name ?? '') : '';
    $amount = is_object($fee) ? (float) ($fee->amount ?? 0) : 0.0;
    foreach (order_creator_state()['fees'] as $own) {
        $own_name = $own['name'] !== '' ? $own['name'] : 'Điều chỉnh';
        if ($own_name === $name && abs((float) $own['amount'] - $amount) < 0.01) {
            return true;
        }
    }
    return false;
}

/** Dòng phí trên đơn do plugin giảm giá tự thêm (không nạp lại khi sửa đơn). */
function order_creator_order_fee_is_auto(WC_Order_Item_Fee $item): bool
{
    if ((string) $item->get_meta('_oc_auto_fee') === '1') {
        return true;
    }
    return (float) $item->get_total() < 0 && isset(order_creator_wdr_labels()[strtolower(trim($item->get_name()))]);
}

// Đánh dấu phí do plugin tự thêm khi Trang Tạo đơn tạo đơn (create_order) — bản sửa đơn đánh dấu ở order_creator_sync_order_from_cart.
add_action('woocommerce_checkout_create_order_fee_item', function ($item, $fee_key, $fee) {
    if (!empty(order_creator_state()['active']) && $item instanceof WC_Order_Item_Fee && !order_creator_cart_fee_is_manual($fee)) {
        $item->update_meta_data('_oc_auto_fee', '1');
    }
}, 20, 3);

// Đánh dấu dòng quà WDR khi Trang Tạo đơn lưu đơn (create_order / sync khi sửa) → lần nạp lại bỏ qua chắc chắn.
add_action('woocommerce_checkout_create_order_line_item', function ($item, $cart_item_key, $values) {
    if (!empty(order_creator_state()['active']) && is_array($values) && order_creator_is_wdr_gift_data($values)) {
        $item->update_meta_data('_oc_auto_gift', '1');
    }
}, 20, 3);

function order_creator_snapshot_cart(): array
{
    $cart  = WC()->cart;
    $lines = [];
    foreach ($cart->get_cart() as $key => $item) {
        $product = $item['data'];
        $lines[] = [
            'key'           => $key,
            'product_id'    => (int) $item['product_id'],
            'variation_id'  => (int) $item['variation_id'],
            'name'          => $product ? $product->get_name() : '',
            'qty'           => (float) $item['quantity'],
            'unit_price'    => $product ? (float) wc_get_price_to_display($product, ['price' => $product->get_price()]) : 0,
            'line_subtotal' => (float) $item['line_subtotal'],
            'line_total'    => (float) $item['line_total'],
            'auto_gift'     => order_creator_is_wdr_gift_data($item), // quà WDR: UI chỉ hiện, không đưa vào items gửi lên
        ];
    }

    $fees = [];
    foreach ($cart->get_fees() as $fee) {
        $fees[] = ['name' => $fee->name, 'amount' => (float) $fee->amount];
    }

    $rates = [];
    foreach (WC()->shipping()->get_packages() as $package) {
        foreach ((array) ($package['rates'] ?? []) as $rate_id => $rate) {
            $rates[] = [
                'id'    => $rate_id,
                'label' => $rate->get_label(),
                'cost'  => (float) $rate->get_cost(),
            ];
        }
    }

    $coupons = [];
    foreach ($cart->get_applied_coupons() as $code) {
        $coupons[] = ['code' => $code, 'amount' => (float) $cart->get_coupon_discount_amount($code)];
    }

    // Trạng thái từng mã đã yêu cầu áp (thành công / thất bại + lý do + chi tiết) cho UI.
    $coupon_status = [];
    foreach (order_creator_state()['coupon_results'] as $code => $result) {
        $coupon_status[] = [
            'code'     => $code,
            'applied'  => !empty($result['applied']),
            'message'  => (string) ($result['message'] ?? ''),
            'discount' => !empty($result['applied']) ? (float) $cart->get_coupon_discount_amount($code) : 0,
            'detail'   => order_creator_coupon_detail($code),
        ];
    }

    $chosen = WC()->session ? (array) WC()->session->get('chosen_shipping_methods') : [];

    return [
        'lines'          => $lines,
        'fees'           => $fees,
        'shipping_rates' => $rates,
        'chosen_shipping' => $chosen[0] ?? '',
        'coupons'        => $coupons,
        'coupon_status'  => $coupon_status,
        'subtotal'       => (float) $cart->get_subtotal(),
        'discount_total' => (float) $cart->get_discount_total(),
        'shipping_total' => (float) $cart->get_shipping_total(),
        'fee_total'      => (float) $cart->get_fee_total(),
        'tax_total'      => (float) $cart->get_total_tax(),
        'total'          => (float) $cart->get_total('edit'),
    ];
}

/** Tắt toàn bộ email giao dịch WooCommerce cho request hiện tại. */
function order_creator_disable_emails(): void
{
    $ids = [
        'new_order', 'cancelled_order', 'failed_order',
        'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order',
        'customer_refunded_order', 'customer_invoice', 'customer_note',
        'customer_reset_password', 'customer_new_account',
    ];
    foreach ($ids as $id) {
        add_filter("woocommerce_email_enabled_{$id}", '__return_false', 99);
    }
}

/** Status cho đơn nháp: ưu tiên 'checkout-draft' của WC, fallback 'pending'. */
function order_creator_draft_status(): string
{
    return get_post_status_object('wc-checkout-draft') ? 'checkout-draft' : 'pending';
}

/** Email mặc định TẮT khi tạo/sửa đơn; chỉ gửi khi suppress_email === false. */
function order_creator_should_suppress_email(array $payload): bool
{
    if (!empty($payload['draft'])) {
        return true;
    }
    if (!array_key_exists('suppress_email', $payload)) {
        return true; // mặc định tắt
    }
    return (bool) $payload['suppress_email'];
}

/**
 * Khách vãng lai: không mạo danh (current user vẫn là nhân viên) nên WC_Checkout::create_order() gán đơn cho
 * get_current_user_id() = NHÂN VIÊN. Lần sửa sau, form nạp "khách" = nhân viên → email nhân viên bị điền vào đơn.
 * Ép đúng khách đích trong lúc trang Tạo đơn chạy.
 */
add_filter('woocommerce_checkout_customer_id', function ($id) {
    $state = order_creator_state();
    return !empty($state['active']) ? (int) $state['customer_id'] : $id;
}, PHP_INT_MAX);

/**
 * Chốt danh tính đơn: customer_id = khách đích; email billing trùng email nhân viên thao tác (khi đơn không phải của
 * chính nhân viên đó) → thay bằng email khách (hồ sơ) hoặc để trống, kèm ghi chú đơn.
 */
function order_creator_guard_operator_identity(WC_Order $order): void
{
    $state       = order_creator_state();
    $customer_id = (int) ($state['customer_id'] ?? 0);
    $operator_id = (int) ($state['operator_id'] ?? 0);
    if (empty($state['active'])) {
        return;
    }
    if ((int) $order->get_customer_id() !== $customer_id) {
        $order->set_customer_id($customer_id);
    }
    $operator = $operator_id > 0 && $operator_id !== $customer_id ? get_userdata($operator_id) : null;
    if (!$operator) {
        return;
    }
    $staff = array_filter(array_map(static fn($e) => strtolower(trim((string) $e)), [$operator->user_email, get_user_meta($operator_id, 'billing_email', true)]));
    $email = strtolower(trim($order->get_billing_email()));
    if ($email === '' || !in_array($email, $staff, true)) {
        return;
    }
    $replace = '';
    if ($customer_id > 0 && ($customer = get_userdata($customer_id))) {
        foreach ([get_user_meta($customer_id, 'billing_email', true), $customer->user_email] as $candidate) {
            $candidate = sanitize_email((string) $candidate);
            if ($candidate !== '' && !in_array(strtolower($candidate), $staff, true)) {
                $replace = $candidate;
                break;
            }
        }
    }
    $order->set_billing_email($replace);
    $order->add_order_note(sprintf('Trang Tạo đơn: bỏ email nhân viên thao tác (%s) khỏi email người mua%s.', $email, $replace !== '' ? ' → dùng email khách ' . $replace : ''), false);
}

/** Gán địa chỉ billing/shipping lên đơn từ payload. */
function order_creator_apply_addresses(WC_Order $order, array $payload): void
{
    $billing  = isset($payload['billing']) && is_array($payload['billing']) ? $payload['billing'] : [];
    $shipping = isset($payload['shipping']) && is_array($payload['shipping']) ? $payload['shipping'] : [];
    if (empty($shipping)) {
        $shipping = $billing;
    }
    foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $f) {
        $bsetter = 'set_billing_' . $f;
        $ssetter = 'set_shipping_' . $f;
        if (is_callable([$order, $bsetter])) {
            $order->{$bsetter}(sanitize_text_field($billing[$f] ?? ''));
        }
        if (is_callable([$order, $ssetter])) {
            $order->{$ssetter}(sanitize_text_field($shipping[$f] ?? ''));
        }
    }
    if ($order->get_billing_country() === '') {
        $order->set_billing_country('VN');
    }
    if ($order->get_shipping_country() === '') {
        $order->set_shipping_country('VN');
    }
}

/** Đồng bộ duy nhất thông tin billing/shipping chuẩn khi nhân viên chủ động chọn lưu. */
function order_creator_save_customer_addresses(array $payload): void
{
    if (empty($payload['save_customer_addresses'])) {
        return;
    }
    $user_id = absint($payload['customer_id'] ?? 0);
    if ($user_id <= 0 || !get_user_by('id', $user_id)) {
        return;
    }
    $billing = isset($payload['billing']) && is_array($payload['billing']) ? $payload['billing'] : [];
    $shipping = isset($payload['shipping']) && is_array($payload['shipping']) ? $payload['shipping'] : $billing;
    foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $field) {
        update_user_meta($user_id, 'billing_' . $field, sanitize_text_field($billing[$field] ?? ''));
        update_user_meta($user_id, 'shipping_' . $field, sanitize_text_field($shipping[$field] ?? ''));
    }
}

/** Lưu địa chỉ mặc định theo thao tác xác nhận riêng, không cần tạo đơn. */
add_action('wp_ajax_order_creator_save_customer_addresses', function () {
    order_creator_verify_ajax();
    $payload = order_creator_get_payload();
    $user_id = absint($payload['customer_id'] ?? 0);
    if ($user_id <= 0 || !get_user_by('id', $user_id)) {
        wp_send_json_error(['message' => 'Hãy chọn khách hàng trước khi lưu địa chỉ.'], 400);
    }

    $payload['save_customer_addresses'] = true;
    order_creator_save_customer_addresses($payload);
    wp_send_json_success(['customer' => order_creator_format_customer(get_user_by('id', $user_id))]);
});

/**
 * Đồng bộ line item / fee / shipping / coupon từ giỏ đã tính sang đơn có sẵn.
 * Dùng cho luồng CHỈNH SỬA (xoá item cũ, dựng lại từ giỏ).
 */
function order_creator_custom_shipping_title(array $payload): string
{
    if (isset($payload['shipping_cost']) && $payload['shipping_cost'] !== '' && is_numeric($payload['shipping_cost']) && (float) $payload['shipping_cost'] === 0.0) {
        return 'Miễn phí vận chuyển';
    }
    return sanitize_text_field((string) ($payload['shipping_title'] ?? ''));
}

function order_creator_shipping_method_parts(string $rate_id): array
{
    $parts = explode(':', wc_clean($rate_id), 2);
    return [
        'method_id'   => $parts[0] ?? '',
        'instance_id' => isset($parts[1]) ? absint($parts[1]) : 0,
    ];
}

function order_creator_add_custom_shipping_item(WC_Order $order, array $payload): void
{
    if (!isset($payload['shipping_cost']) || $payload['shipping_cost'] === '' || !is_numeric($payload['shipping_cost'])) {
        return;
    }
    $method = order_creator_shipping_method_parts((string) ($payload['shipping_method'] ?? ''));
    if ($method['method_id'] === '') {
        return;
    }
    $cost = max(0, (float) $payload['shipping_cost']);
    $taxes = wc_tax_enabled() ? WC_Tax::calc_shipping_tax($cost, WC_Tax::get_shipping_tax_rates()) : [];
    $item = new WC_Order_Item_Shipping();
    $item->set_props([
        'method_title' => order_creator_custom_shipping_title($payload) ?: $method['method_id'],
        'method_id'    => $method['method_id'],
        'instance_id'  => $method['instance_id'],
        'total'        => wc_format_decimal($cost),
        'taxes'        => $taxes,
    ]);
    $order->add_item($item);
}

function order_creator_apply_custom_shipping_title(WC_Order $order, array $payload): void
{
    $title = order_creator_custom_shipping_title($payload);
    if ($title === '') {
        return;
    }
    $has_shipping_item = false;
    foreach ($order->get_items('shipping') as $item) {
        if ($item instanceof WC_Order_Item_Shipping) {
            $has_shipping_item = true;
            $item->set_method_title($title);
            $item->save();
        }
    }
    if (!$has_shipping_item) {
        order_creator_add_custom_shipping_item($order, $payload);
    }
}

function order_creator_sync_order_from_cart(WC_Order $order, array $payload): void
{
    foreach ($order->get_items(['line_item', 'fee', 'shipping', 'coupon', 'tax']) as $item_id => $item) {
        $order->remove_item($item_id);
    }

    foreach (WC()->cart->get_cart() as $cart_item_key => $values) {
        $product = $values['data'];
        $item = new WC_Order_Item_Product();
        $item->set_props([
            'quantity'     => $values['quantity'],
            'variation'    => $values['variation'],
            'subtotal'     => $values['line_subtotal'],
            'total'        => $values['line_total'],
            'subtotal_tax' => $values['line_subtotal_tax'],
            'total_tax'    => $values['line_tax'],
            'taxes'        => $values['line_tax_data'],
        ]);
        if ($product instanceof WC_Product) {
            $item->set_product($product);
            $item->set_name($product->get_name());
        }
        // Cho plugin (lucky-wheel, B2B...) lưu meta dòng như checkout thật.
        do_action('woocommerce_checkout_create_order_line_item', $item, $cart_item_key, $values, $order);
        $order->add_item($item);
    }

    foreach (WC()->cart->get_fees() as $fee) {
        $item = new WC_Order_Item_Fee();
        $item->set_props([
            'name'      => $fee->name,
            'tax_class' => $fee->taxable ? $fee->tax_class : 0,
            'amount'    => $fee->amount,
            'total'     => $fee->total,
            'total_tax' => $fee->tax,
            'taxes'     => ['total' => $fee->tax_data],
        ]);
        if (!order_creator_cart_fee_is_manual($fee)) {
            $item->add_meta_data('_oc_auto_fee', '1', true); // WDR giảm giỏ dạng phí: nạp lại đơn không đưa vào phí tay
        }
        // Như checkout thật (giống dòng sản phẩm phía trên): plugin / module lưu meta dòng phí (VD phải thu — order-anxu-fee.php).
        do_action('woocommerce_checkout_create_order_fee_item', $item, $fee->id ?? '', $fee, $order);
        $order->add_item($item);
    }

    $chosen = WC()->session ? (array) WC()->session->get('chosen_shipping_methods') : [];
    $custom_shipping_title = order_creator_custom_shipping_title($payload);
    $has_manual_shipping = isset($payload['shipping_cost']) && $payload['shipping_cost'] !== '' && is_numeric($payload['shipping_cost']);
    foreach (WC()->shipping()->get_packages() as $package_key => $package) {
        $rate_id = $chosen[$package_key] ?? '';
        if ($rate_id !== '' && (isset($package['rates'][$rate_id]) || ($has_manual_shipping && $custom_shipping_title !== ''))) {
            $rate = $package['rates'][$rate_id] ?? null;
            $method = $rate ? ['method_id' => $rate->get_method_id(), 'instance_id' => $rate->get_instance_id()] : order_creator_shipping_method_parts($rate_id);
            $item = new WC_Order_Item_Shipping();
            $item->set_props([
                'method_title' => $custom_shipping_title !== '' ? $custom_shipping_title : $rate->get_label(),
                'method_id'    => $method['method_id'],
                'instance_id'  => $method['instance_id'],
                'total'        => wc_format_decimal($rate ? $rate->get_cost() : max(0, (float) ($payload['shipping_cost'] ?? 0))),
                'taxes'        => $rate ? $rate->get_taxes() : (wc_tax_enabled() ? WC_Tax::calc_shipping_tax(max(0, (float) ($payload['shipping_cost'] ?? 0)), WC_Tax::get_shipping_tax_rates()) : []),
            ]);
            if ($rate) {
                foreach ($rate->get_meta_data() as $key => $value) {
                    $item->add_meta_data($key, $value, true);
                }
            }
            $order->add_item($item);
        }
    }

    foreach (WC()->cart->get_coupons() as $code => $coupon) {
        $item = new WC_Order_Item_Coupon();
        $item->set_props([
            'code'         => $code,
            'discount'     => WC()->cart->get_coupon_discount_amount($code),
            'discount_tax' => WC()->cart->get_coupon_discount_tax_amount($code),
        ]);
        $item->add_meta_data('coupon_data', $coupon->get_data());
        $order->add_item($item);
    }
}

function order_creator_order_stock_was_reduced(WC_Order $order): bool
{
    $data_store = WC_Data_Store::load('order');
    if (is_callable([$data_store, 'get_stock_reduced'])) {
        return (bool) $data_store->get_stock_reduced($order->get_id());
    }

    return wc_string_to_bool((string) $order->get_meta('_order_stock_reduced', true));
}

function order_creator_set_order_stock_reduced(WC_Order $order, bool $reduced): void
{
    $data_store = WC_Data_Store::load('order');
    if (is_callable([$data_store, 'set_stock_reduced'])) {
        $data_store->set_stock_reduced($order->get_id(), $reduced);
        return;
    }

    $order->update_meta_data('_order_stock_reduced', $reduced ? 'yes' : 'no');
    $order->save();
}

function order_creator_order_status_should_reduce_stock(WC_Order $order, bool $is_draft): bool
{
    if ($is_draft) {
        return false;
    }

    $status = $order->get_status();
    $restore_statuses = (array) apply_filters('woocommerce_order_statuses_that_restore_stock', ['cancelled', 'pending', 'failed']);
    $restore_statuses = array_map(static function ($restore_status) {
        return preg_replace('/^wc-/', '', (string) $restore_status);
    }, $restore_statuses);

    return !in_array($status, $restore_statuses, true);
}

function order_creator_restore_reduced_stock_before_edit(WC_Order $order): bool
{
    if (!function_exists('wc_increase_stock_levels') || !order_creator_order_stock_was_reduced($order)) {
        return false;
    }

    wc_increase_stock_levels($order);
    order_creator_set_order_stock_reduced($order, false);
    $order->add_order_note('Hoàn tồn kho dòng cũ trước khi cập nhật đơn từ trang Tạo đơn.', false);
    return true;
}

function order_creator_reduce_stock_after_edit(WC_Order $order, bool $is_draft): void
{
    if (!order_creator_order_status_should_reduce_stock($order, $is_draft) || order_creator_order_stock_was_reduced($order)) {
        return;
    }

    if (function_exists('wc_reduce_stock_levels')) {
        wc_reduce_stock_levels($order);
        order_creator_set_order_stock_reduced($order, true);
    }
}

/** Gán trạng thái / ngày / ghi chú nội bộ cho đơn. */
/**
 * Gắn nguồn đơn = "Quản trị web" (WooCommerce Order Attribution).
 * source_type 'admin' → cột "Nguồn" hiển thị "Web admin" / "Quản trị web".
 */
function order_creator_apply_source(WC_Order $order): void
{
    $order->set_created_via('order_creator');
    $order->update_meta_data('_wc_order_attribution_source_type', 'admin');
    $order->update_meta_data('_wc_order_attribution_utm_source', 'Web admin');
}

function order_creator_apply_status_and_notes(WC_Order $order, array $payload, bool $is_draft, string $action_label): void
{
    order_creator_apply_source($order);
    order_creator_apply_order_meta($order, $payload);
    if (!empty($payload['order_date'])) {
        // Input là giờ local theo múi giờ site (datetime-local, không có offset).
        // strtotime() trần dùng múi giờ mặc định của PHP (UTC) nên phải quy đổi qua GMT trước.
        $ts = strtotime(get_gmt_from_date((string) $payload['order_date']));
        if ($ts) {
            $order->set_date_created($ts);
        }
    }
    $status = $is_draft ? order_creator_draft_status() : sanitize_key($payload['status'] ?? 'on-hold');
    if ($status !== '') {
        $order->set_status($status);
    }
    if (!empty($payload['internal_note'])) {
        $order->add_order_note(sanitize_textarea_field($payload['internal_note']), false);
    }
    // Nội dung gốc đã dán khi tạo/sửa bằng AI → mở lại form AI khi chỉnh đơn.
    if (isset($payload['ai_source']) && trim((string) $payload['ai_source']) !== '') {
        $order->update_meta_data('_order_creator_ai_source', sanitize_textarea_field((string) $payload['ai_source']));
    }
    if ($is_draft) {
        $order->add_order_note('Đơn được lưu dạng nháp.', false);
    }
    // Lúc này đang mạo danh khách → lấy tên nhân viên đã snapshot, không dùng wp_get_current_user().
    $operator_id = (int) (order_creator_state()['operator_id'] ?? 0);
    $creator     = $operator_id > 0 ? get_userdata($operator_id) : wp_get_current_user();
    $order->add_order_note(sprintf('%s qua trang Tạo đơn (/%s) bởi %s.', $action_label, ORDER_CREATOR_ROUTE, $creator ? $creator->display_name : '—'), false);
}

/** CHỈNH SỬA đơn có sẵn: chạy lại pipeline rồi đồng bộ vào đơn. */
function order_creator_update_order(int $order_id, array $payload): WC_Order
{
    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) {
        throw new Exception('Không tìm thấy đơn để chỉnh sửa.');
    }

    $is_draft = !empty($payload['draft']);
    if (order_creator_should_suppress_email($payload)) {
        order_creator_disable_emails();
    }

    order_creator_populate_cart($payload);
    order_creator_calculate_cart_totals();
    if (WC()->cart->is_empty()) {
        throw new Exception('Đơn không có sản phẩm.');
    }
    order_creator_assert_coupons_applied();

    $order->set_customer_id(absint($payload['customer_id'] ?? 0));
    order_creator_apply_addresses($order, $payload);
    order_creator_guard_operator_identity($order);

    $payment_method = wc_clean($payload['payment_method'] ?? '');
    if ($payment_method !== '') {
        $order->set_payment_method($payment_method);
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        if (isset($gateways[$payment_method])) {
            $order->set_payment_method_title($gateways[$payment_method]->get_title());
        }
    }
    $order->set_customer_note(sanitize_textarea_field($payload['customer_note'] ?? ''));

    order_creator_restore_reduced_stock_before_edit($order);
    order_creator_sync_order_from_cart($order, $payload);
    $order->calculate_totals(true);

    order_creator_apply_status_and_notes($order, $payload, $is_draft, 'Đơn được cập nhật');
    order_creator_save_customer_addresses($payload);
    $order->save();
    order_creator_reduce_stock_after_edit($order, $is_draft);

    return $order;
}

/** Dựng WC_Order từ giỏ đã tính (giữ nguyên giá chính sách). */
function order_creator_build_order(array $payload): WC_Order
{
    $is_draft = !empty($payload['draft']);
    if (order_creator_should_suppress_email($payload)) {
        order_creator_disable_emails();
    }

    order_creator_populate_cart($payload);
    order_creator_calculate_cart_totals();

    if (WC()->cart->is_empty()) {
        throw new Exception('Chưa có sản phẩm nào trong đơn.');
    }
    order_creator_assert_coupons_applied();

    $billing  = isset($payload['billing']) && is_array($payload['billing']) ? $payload['billing'] : [];
    $shipping = isset($payload['shipping']) && is_array($payload['shipping']) ? $payload['shipping'] : [];
    if (empty($shipping)) {
        $shipping = $billing;
    }

    $data = [
        'payment_method' => wc_clean($payload['payment_method'] ?? 'cod'),
        'order_comments' => sanitize_textarea_field($payload['customer_note'] ?? ''),
    ];
    foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $f) {
        $data['billing_' . $f]  = sanitize_text_field($billing[$f] ?? '');
        $data['shipping_' . $f] = sanitize_text_field($shipping[$f] ?? '');
    }
    if ($data['billing_country'] === '') {
        $data['billing_country'] = 'VN';
    }
    if ($data['shipping_country'] === '') {
        $data['shipping_country'] = 'VN';
    }

    $order_id = WC()->checkout()->create_order($data);
    if (is_wp_error($order_id)) {
        throw new Exception($order_id->get_error_message());
    }

    $order = wc_get_order($order_id);
    if (!$order instanceof WC_Order) {
        throw new Exception('Không tạo được đơn hàng.');
    }

    // Tiêu đề phương thức thanh toán
    $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
    if (isset($gateways[$data['payment_method']])) {
        $order->set_payment_method_title($gateways[$data['payment_method']]->get_title());
    }

    order_creator_guard_operator_identity($order); // khách vãng lai không bị gán cho nhân viên / email nhân viên
    order_creator_apply_custom_shipping_title($order, $payload);
    order_creator_apply_status_and_notes($order, $payload, $is_draft, 'Đơn được tạo');
    order_creator_save_customer_addresses($payload);
    $order->save();

    return $order;
}

function order_creator_order_meta_text(WC_Order $order, array $keys): string
{
    $values = [];
    foreach ($keys as $key) {
        foreach ($order->get_meta($key, false) as $value) {
            foreach ((array) $value as $entry) {
                if ($entry !== '') {
                    $values[] = (string) $entry;
                }
            }
        }
        $single = $order->get_meta($key, true);
        foreach ((array) $single as $entry) {
            if ($entry !== '') {
                $values[] = (string) $entry;
            }
        }
    }

    return implode(' ', array_unique($values));
}

function order_creator_order_has_quick_shipping(WC_Order $order): bool
{
    $text = order_creator_order_meta_text($order, ['order_handling_status', 'handling_status']);
    $normalized = function_exists('remove_accents') ? remove_accents($text) : $text;
    return preg_match('/giao\s*nhanh/i', $normalized) === 1;
}

function order_creator_order_is_local_delivery(WC_Order $order): bool
{
    $address = implode(' ', array_filter([
        $order->get_shipping_state(),
        $order->get_shipping_city(),
        $order->get_shipping_address_1(),
        $order->get_billing_state(),
        $order->get_billing_city(),
        $order->get_billing_address_1(),
    ]));
    $normalized = strtolower(function_exists('remove_accents') ? remove_accents($address) : $address);

    return strpos($normalized, 'ha noi') !== false
        || strpos($normalized, 'hanoi') !== false
        || preg_match('/(^|\s)hn($|\s)/', $normalized) === 1;
}

function order_creator_customer_confirmed_cod_order(WC_Order $order): array
{
    if (($error = thean_issue_action_error($order)) !== '') throw new Exception($error);
    if ($order->get_payment_method() !== 'cod') {
        throw new Exception('Chỉ áp dụng cho đơn COD.');
    }
    $previous_status = $order->get_status();
    if (!in_array($previous_status, ['on-hold', 'processing'], true)) {
        throw new Exception('Chỉ áp dụng khi đơn đang ở trạng thái Tạm giữ hoặc Đang xử lý.');
    }

    $is_quick = order_creator_order_has_quick_shipping($order);
    $is_local = order_creator_order_is_local_delivery($order);
    $target_status = $is_quick ? 'local-shipping' : 'packaging';
    $statuses = wc_get_order_statuses();
    if (!isset($statuses['wc-' . $target_status])) {
        throw new Exception('Trạng thái đích không tồn tại: ' . $target_status . '. Kiểm tra module đăng ký trạng thái đơn.');
    }

    $reason = $is_quick
        ? 'Khách đã xác nhận COD, đơn có trạng thái xử lý Giao nhanh nên chuyển sang Giao nhanh.'
        : ($is_local
            ? 'Khách đã xác nhận COD, chuyển sang Chuẩn bị bàn giao vận chuyển.'
            : 'Khách đã xác nhận COD ngoại tỉnh, chuyển sang Chuẩn bị bàn giao vận chuyển.');

    $user = wp_get_current_user();
    $confirmed_at = current_time('mysql');
    $order->update_meta_data('_order_creator_customer_confirmed_at', $confirmed_at);
    $order->update_meta_data('_order_creator_customer_confirmed_by', $user ? (int) $user->ID : 0);
    if ($previous_status !== $target_status) {
        if (!$order->update_status($target_status, $reason)) throw new Exception('Không xác nhận được đơn. Kiểm tra Sự cố và các điều kiện xử lý đơn.');
    } else {
        $order->add_order_note($reason, false);
    }
    $order->save();

    $order = wc_get_order($order->get_id()) ?: $order;
    return [
        'previous_status'       => $previous_status,
        'previous_status_label' => $statuses['wc-' . $previous_status] ?? $previous_status,
        'target_status'         => $target_status,
        'target_status_label'   => $statuses['wc-' . $target_status] ?? $target_status,
        'status'                => $order->get_status(),
        'status_label'          => $statuses['wc-' . $order->get_status()] ?? $order->get_status(),
        'reason'                => $reason,
        'confirmed_at'          => $confirmed_at,
        'is_quick'              => $is_quick,
        'is_local'              => $is_local,
    ];
}

// ================================================================
// AJAX — TÌM SẢN PHẨM
// ================================================================

/** Nhãn tồn kho ngắn gọn cho 1 product/variation. */
function order_creator_stock_label(WC_Product $product): string
{
    if ($product->managing_stock()) {
        $qty = $product->get_stock_quantity();
        return 'Tồn: ' . ($qty === null ? '—' : wc_stock_amount($qty));
    }
    switch ($product->get_stock_status()) {
        case 'outofstock':   return 'Hết hàng';
        case 'onbackorder':  return 'Đặt trước';
        default:             return 'Còn hàng';
    }
}

/** Ảnh thumbnail của product (fallback placeholder). */
function order_creator_product_image(WC_Product $product): string
{
    $id = $product->get_image_id();
    $url = $id ? wp_get_attachment_image_url($id, 'thumbnail') : '';
    if (!$url && $product instanceof WC_Product_Variation) {
        $parent = wc_get_product($product->get_parent_id());
        if ($parent) {
            $url = wp_get_attachment_image_url($parent->get_image_id(), 'thumbnail');
        }
    }
    return $url ?: wc_placeholder_img_src('thumbnail');
}

/** SP ẩn (hidden visibility) hoặc riêng tư (private status). */
function order_creator_product_is_hidden(WC_Product $product): bool
{
    return in_array($product->get_catalog_visibility(), ['hidden', 'search'], true)
        || $product->get_status() === 'private';
}

/** Giá hiệu lực, fallback về _price khi rule front-end đang ẩn giá sản phẩm. */
function order_creator_product_price(WC_Product $product): float
{
    $price = $product->get_price();
    if (!is_numeric($price)) {
        $price = $product->get_price('edit');
    }
    return is_numeric($price) ? (float) $price : 0.0;
}

/** Chuẩn hoá 1 product → entry cho kết quả tìm/SP mặc định. */
function order_creator_format_product(WC_Product $product): array
{
    $entry = [
        'id'         => $product->get_id(),
        'name'       => $product->get_name(),
        'sku'        => $product->get_sku(),
        'price'      => order_creator_product_price($product),
        'price_html' => wp_strip_all_tags($product->get_price_html()),
        'type'       => $product->get_type(),
        'image'      => order_creator_product_image($product),
        'stock'      => order_creator_stock_label($product),
        'hidden'     => order_creator_product_is_hidden($product),
        'variations' => [],
    ];
    if ($product->is_type('variable')) {
        foreach ($product->get_children() as $variation_id) {
            $variation = wc_get_product($variation_id);
            if (!$variation instanceof WC_Product_Variation) {
                continue;
            }
            $entry['variations'][] = [
                'id'    => $variation->get_id(),
                'label' => wc_get_formatted_variation($variation, true, false),
                'sku'   => $variation->get_sku(),
                'price' => order_creator_product_price($variation),
                'image' => order_creator_product_image($variation),
                'stock' => order_creator_stock_label($variation),
            ];
        }
    }
    return $entry;
}

/** Sắp SP ẩn/riêng tư xuống cuối (giữ thứ tự gốc trong mỗi nhóm). */
function order_creator_sort_hidden_last(array $entries): array
{
    $visible = [];
    $hidden  = [];
    foreach ($entries as $e) {
        if (!empty($e['hidden'])) {
            $hidden[] = $e;
        } else {
            $visible[] = $e;
        }
    }
    return array_merge($visible, $hidden);
}

add_action('wp_ajax_order_creator_search_products', function () {
    order_creator_verify_ajax();

    $term = isset($_POST['term']) ? wc_clean(wp_unslash($_POST['term'])) : '';
    if ($term === '') {
        wp_send_json_success(['products' => []]);
    }

    // Gồm cả sản phẩm private; hidden lọc sau bằng cờ.
    $ids = wc_get_products([
        'status' => ['publish', 'private'],
        'limit'  => 30,
        's'      => $term,
        'return' => 'ids',
    ]);

    $by_sku = wc_get_product_id_by_sku($term);
    if ($by_sku) {
        $ids[] = $by_sku;
    }
    $ids = array_values(array_unique(array_map('absint', $ids)));

    $products = [];
    foreach ($ids as $id) {
        $product = wc_get_product($id);
        if ($product instanceof WC_Product) {
            $products[] = order_creator_format_product($product);
        }
    }

    $settings = order_creator_get_settings();
    if (!empty($settings['group_hidden_last'])) {
        $products = order_creator_sort_hidden_last($products);
    }

    wp_send_json_success(['products' => $products]);
});

add_action('wp_ajax_order_creator_search_coupons', function () {
    order_creator_verify_ajax();

    global $wpdb;

    $term = isset($_POST['term']) ? wc_clean(wp_unslash($_POST['term'])) : '';
    $term = trim((string) $term);
    if ($term === '') {
        wp_send_json_success(['coupons' => []]);
    }

    $like = '%' . $wpdb->esc_like($term) . '%';
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT p.ID
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->postmeta} pm_description
           ON pm_description.post_id = p.ID
          AND pm_description.meta_key = 'description'
         WHERE p.post_type = 'shop_coupon'
           AND p.post_status NOT IN ('trash', 'auto-draft')
           AND (
                p.post_title LIKE %s
                OR p.post_excerpt LIKE %s
                OR p.post_content LIKE %s
                OR pm_description.meta_value LIKE %s
           )
         ORDER BY CASE WHEN p.post_title LIKE %s THEN 0 ELSE 1 END, p.post_date DESC
         LIMIT 20",
        $like,
        $like,
        $like,
        $like,
        $wpdb->esc_like($term) . '%'
    ));

    $exact_id = function_exists('wc_get_coupon_id_by_code') ? wc_get_coupon_id_by_code(wc_format_coupon_code($term)) : 0;
    if ($exact_id) {
        array_unshift($ids, $exact_id);
    }
    $ids = array_values(array_unique(array_map('absint', (array) $ids)));

    $type_labels = function_exists('wc_get_coupon_types') ? wc_get_coupon_types() : [];
    $coupons = [];
    foreach (array_slice($ids, 0, 20) as $id) {
        $coupon = new WC_Coupon($id);
        if (!$coupon->get_id()) {
            continue;
        }
        $expiry = $coupon->get_date_expires();
        $type = $coupon->get_discount_type();
        $coupons[] = [
            'code'        => $coupon->get_code(),
            'description' => wp_trim_words(order_creator_coupon_description($coupon), 18, '...'),
            'type'        => isset($type_labels[$type]) ? wp_strip_all_tags($type_labels[$type]) : $type,
            'amount'      => (float) $coupon->get_amount(),
            'expires'     => $expiry ? $expiry->date_i18n('d/m/Y') : '',
        ];
    }

    wp_send_json_success(['coupons' => $coupons]);
});

// ================================================================
// MÃ ƯU ĐÃI CỦA KHÁCH (gợi ý theo SĐT / email / tài khoản)
// ================================================================

/** SĐT (dạng 0xxxxxxxxx), email và user id của khách trong payload để dò mã gắn riêng. */
function order_creator_customer_contacts(array $payload): array
{
    $user_id = absint($payload['customer_id'] ?? 0);
    $phones  = [];
    $emails  = [];
    foreach (['billing', 'shipping'] as $type) {
        $addr = isset($payload[$type]) && is_array($payload[$type]) ? $payload[$type] : [];
        $phones[] = (string) ($addr['phone'] ?? '');
        $emails[] = (string) ($addr['email'] ?? '');
    }
    if ($user_id > 0) {
        $user = get_user_by('id', $user_id);
        if ($user) {
            $emails[] = $user->user_email;
            $emails[] = (string) get_user_meta($user_id, 'billing_email', true);
            $phones[] = (string) get_user_meta($user_id, 'billing_phone', true);
        }
    }

    $norm_phones = [];
    foreach ($phones as $phone) {
        $digits = preg_replace('/\D+/', '', $phone) ?: '';
        if (strpos($digits, '84') === 0) {
            $digits = '0' . substr($digits, 2);
        }
        if (preg_match('/^0\d{9,10}$/', $digits)) {
            $norm_phones[$digits] = true;
        }
    }
    $norm_emails = [];
    foreach ($emails as $email) {
        $email = strtolower(trim($email));
        if ($email !== '' && is_email($email)) {
            $norm_emails[$email] = true;
        }
    }

    return ['phones' => array_keys($norm_phones), 'emails' => array_keys($norm_emails), 'user_id' => $user_id];
}

/**
 * Coupon gắn với khách: tạo từ Lucky Wheel (SĐT/email/tài khoản lúc quay) hoặc gắn trực tiếp
 * (giới hạn email trong coupon, hoặc SĐT ghi trong mô tả coupon).
 * @return array<int,string> coupon_id => nguồn (lucky_wheel | email | phone)
 */
function order_creator_customer_coupon_ids(array $contacts): array
{
    global $wpdb;

    $found = [];
    $add = static function (array $ids, string $source) use (&$found): void {
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !isset($found[$id])) {
                $found[$id] = $source;
            }
        }
    };

    $lw_values = array_merge($contacts['phones'], $contacts['emails']);
    if ($lw_values) {
        $in = implode(',', array_fill(0, count($lw_values), '%s'));
        $add($wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thean_lw_contact_value' AND meta_value IN ($in)",
            $lw_values
        )), 'lucky_wheel');
    }
    if ($contacts['user_id'] > 0) {
        $add($wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thean_lw_user_id' AND meta_value = %s",
            (string) $contacts['user_id']
        )), 'lucky_wheel');
    }
    foreach ($contacts['emails'] as $email) {
        // customer_email lưu dạng mảng serialize: khớp nguyên chuỗi trong dấu nháy.
        $add($wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'customer_email' AND meta_value LIKE %s",
            '%"' . $wpdb->esc_like($email) . '"%'
        )), 'email');
    }
    foreach ($contacts['phones'] as $phone) {
        $add($wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_coupon' AND post_excerpt LIKE %s",
            '%' . $wpdb->esc_like($phone) . '%'
        )), 'phone');
    }

    krsort($found); // mã mới tạo trước
    return array_slice($found, 0, 30, true);
}

function order_creator_coupon_value_text(WC_Coupon $coupon): string
{
    $amount = (float) $coupon->get_amount();
    $parts  = [];
    if ($amount > 0) {
        $parts[] = in_array($coupon->get_discount_type(), ['percent', 'percent_product'], true)
            ? 'Giảm ' . wc_format_decimal($amount, false, true) . '%'
            : 'Giảm ' . wp_strip_all_tags(wc_price($amount));
    }
    if ($coupon->get_free_shipping()) {
        $parts[] = 'Miễn phí ship';
    }
    if ((float) $coupon->get_minimum_amount() > 0) {
        $parts[] = 'đơn từ ' . wp_strip_all_tags(wc_price($coupon->get_minimum_amount()));
    }

    return implode(' · ', $parts);
}

/**
 * Danh sách mã của khách còn hạn/còn lượt. $check_cart = true khi đang ở trong
 * order_creator_with_customer_context() với giỏ đã nạp: kiểm tra luôn mã có áp được cho giỏ không.
 */
function order_creator_customer_coupons(array $payload, bool $check_cart): array
{
    $contacts = order_creator_customer_contacts($payload);
    if (!$contacts['phones'] && !$contacts['emails'] && !$contacts['user_id']) {
        return [];
    }

    $in_order = [];
    foreach ((array) ($payload['coupons'] ?? []) as $code) {
        $in_order[wc_format_coupon_code((string) $code)] = true;
    }
    $source_labels = ['lucky_wheel' => 'Vòng quay may mắn', 'email' => 'Gắn theo email', 'phone' => 'Gắn theo SĐT'];
    $cart_ready    = $check_cart && WC()->cart && !WC()->cart->is_empty();

    $out = [];
    foreach (order_creator_customer_coupon_ids($contacts) as $id => $source) {
        if (get_post_status($id) !== 'publish') {
            continue;
        }
        $coupon = new WC_Coupon($id);
        $code   = wc_format_coupon_code($coupon->get_code());
        if (!$coupon->get_id() || $code === '') {
            continue;
        }
        // Mã đã nằm trong đơn đang sửa luôn hiện (lượt dùng gồm chính đơn này).
        if (!isset($in_order[$code])) {
            $expiry = $coupon->get_date_expires();
            if ($expiry && $expiry->getTimestamp() < time()) {
                continue;
            }
            if ((int) $coupon->get_usage_limit() > 0 && (int) $coupon->get_usage_count() >= (int) $coupon->get_usage_limit()) {
                continue;
            }
        }

        $applied    = $cart_ready && WC()->cart->has_discount($code);
        $applicable = null; // null = chưa kiểm tra (giỏ trống)
        $message    = '';
        if ($cart_ready && !$applied) {
            $valid      = (new WC_Discounts(WC()->cart))->is_coupon_valid($coupon);
            $applicable = $valid === true;
            $message    = is_wp_error($valid) ? wp_strip_all_tags($valid->get_error_message()) : '';
        }

        $expiry = $coupon->get_date_expires();
        $out[] = [
            'code'        => $code,
            'source'      => $source_labels[$source] ?? $source,
            'value'       => order_creator_coupon_value_text($coupon),
            'description' => wp_trim_words(order_creator_coupon_description($coupon), 18, '...'),
            'expires'     => $expiry ? $expiry->date_i18n('d/m/Y') : '',
            'in_order'    => isset($in_order[$code]),
            'applied'     => $cart_ready ? $applied : isset($in_order[$code]),
            'applicable'  => $applied ? true : $applicable,
            'message'     => $message,
        ];
    }

    return $out;
}

/** Gợi ý mã khi giỏ còn trống (chưa kiểm tra áp dụng). Có giỏ thì recalc trả kèm `customer_coupons`. */
add_action('wp_ajax_order_creator_customer_coupons', function () {
    order_creator_verify_ajax();
    wp_send_json_success(['coupons' => order_creator_customer_coupons(order_creator_get_payload(), false)]);
});

add_action('wp_ajax_order_creator_save_settings', function () {
    order_creator_verify_ajax();
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Chỉ Admin được sửa cài đặt.'], 403);
    }
    $payload = order_creator_get_payload();

    $allowed_fields = array_keys(order_creator_customer_field_defs());
    $allowed_customer_info_fields = array_keys(order_creator_customer_info_field_defs());
    $allowed_order_fields = array_keys(order_creator_order_field_defs());
    $settings = [
        'default_products'  => array_values(array_filter(array_map('absint', (array) ($payload['default_products'] ?? [])))),
        'show_image_stock'  => !empty($payload['show_image_stock']),
        'group_hidden_last' => !empty($payload['group_hidden_last']),
        'hide_manual_price' => !empty($payload['hide_manual_price']),
        'hide_line_discount' => !empty($payload['hide_line_discount']),
        'customer_fields'   => array_values(array_intersect($allowed_fields, array_map('sanitize_key', (array) ($payload['customer_fields'] ?? [])))),
        'customer_info_fields' => array_values(array_intersect($allowed_customer_info_fields, array_map('sanitize_key', (array) ($payload['customer_info_fields'] ?? [])))),
        'order_fields'      => array_values(array_intersect($allowed_order_fields, array_map('sanitize_key', (array) ($payload['order_fields'] ?? [])))),
    ];
    update_option('order_creator_settings', $settings);
    wp_send_json_success(['settings' => $settings]);
});

// ================================================================
// AJAX — TÌM / TẠO KHÁCH HÀNG
// ================================================================

function order_creator_phone_variants(string $raw): array
{
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') {
        return [];
    }
    $variants = [$digits];
    if (strpos($digits, '84') === 0) {
        $variants[] = '0' . substr($digits, 2);
        $variants[] = '+84' . substr($digits, 2);
    } elseif (strpos($digits, '0') === 0) {
        $variants[] = '84' . substr($digits, 1);
        $variants[] = '+84' . substr($digits, 1);
    }
    return array_values(array_unique(array_filter($variants)));
}

function order_creator_user_phone_meta_query(string $term): array
{
    $variants = order_creator_phone_variants($term);
    if ($variants === []) {
        return [];
    }

    $queries = ['relation' => 'OR'];
    foreach ($variants as $variant) {
        foreach (['billing_phone', 'shipping_phone'] as $phone_meta_key) {
            $queries[] = [
                'key'     => $phone_meta_key,
                'value'   => $variant,
                'compare' => '=',
            ];
        }
    }

    $digits = preg_replace('/\D+/', '', $term) ?: '';
    if (strlen($digits) >= 7) {
        $tail = substr($digits, -7);
        foreach (['billing_phone', 'shipping_phone'] as $phone_meta_key) {
            $queries[] = [
                'key'     => $phone_meta_key,
                'value'   => $tail,
                'compare' => 'LIKE',
            ];
        }
    }

    return count($queries) > 1 ? $queries : [];
}

function order_creator_is_phone_search(string $value): bool
{
    $digits = preg_replace('/\D+/', '', $value) ?: '';
    return strlen($digits) >= 6;
}

function order_creator_customer_has_role_fragment(WP_User $user, array $needles): bool
{
    $role_names = wp_roles()->get_names();
    foreach ((array) $user->roles as $role) {
        $haystacks = [strtolower((string) $role)];
        if (isset($role_names[$role])) {
            $haystacks[] = strtolower((string) $role_names[$role]);
        }
        foreach ($needles as $needle) {
            $needle = strtolower((string) $needle);
            if ($needle === '') {
                continue;
            }
            foreach ($haystacks as $haystack) {
                if (strpos($haystack, $needle) !== false) {
                    return true;
                }
            }
        }
    }
    return false;
}

/**
 * Latest order doubles as existence proof; request cache is shared with payment defaults.
 * Exception to 2.5's batch-query rule: WooCommerce exposes no grouped latest-order API.
 * Bounded candidate lists + limit 1 avoid reading full histories or querying private WC tables.
 */
function order_creator_latest_customer_order(int $user_id): ?WC_Order
{
    static $cache = [];
    if ($user_id <= 0 || !function_exists('wc_get_orders')) {
        return null;
    }
    if (array_key_exists($user_id, $cache)) {
        return $cache[$user_id];
    }
    $orders = wc_get_orders([
        'customer_id' => $user_id,
        'limit'       => 1,
        'orderby'     => 'date',
        'order'       => 'DESC',
        'return'      => 'objects',
    ]);
    $order = $orders[0] ?? null;
    $cache[$user_id] = $order instanceof WC_Order ? $order : null;
    return $cache[$user_id];
}

function order_creator_latest_customer_payment_method(int $user_id): string
{
    $order = order_creator_latest_customer_order($user_id);
    return $order ? (string) $order->get_payment_method() : '';
}

/** Keep new accounts only when none of the matching accounts has an order. */
function order_creator_prefer_customers_with_orders(array $users): array
{
    if (count($users) < 2) {
        return $users;
    }
    $with_orders = array_filter($users, static function (WP_User $user): bool {
        return order_creator_latest_customer_order((int) $user->ID) !== null;
    });
    return $with_orders ?: $users;
}

function order_creator_default_customer_payment_method(WP_User $user): string
{
    if (order_creator_customer_has_role_fragment($user, ['dai-ly', 'wholesale'])) {
        return 'bacs';
    }
    return order_creator_latest_customer_payment_method((int) $user->ID);
}

function order_creator_format_customer(WP_User $user): array
{
    $addr = function (string $type) use ($user): array {
        $out = [];
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email'] as $f) {
            $out[$f] = (string) get_user_meta($user->ID, $type . '_' . $f, true);
        }
        return $out;
    };

    $custom_fields = [];
    foreach (order_creator_customer_custom_field_defs() as $key => $def) {
        $custom_fields[$key] = (string) get_user_meta($user->ID, $key, true);
    }
    $customer_info = [];
    foreach (order_creator_customer_info_field_defs() as $key => $field) {
        $customer_info[$key] = (string) get_user_meta($user->ID, $field['meta_key'], true);
    }

    return [
        'id'          => $user->ID,
        'name'        => $user->display_name,
        'username'    => $user->user_login,
        'email'       => $user->user_email,
        'phone'       => (string) get_user_meta($user->ID, 'billing_phone', true),
        'roles'       => array_values($user->roles),
        'default_payment_method' => order_creator_default_customer_payment_method($user),
        'billing'     => $addr('billing'),
        'shipping'    => $addr('shipping'),
        'custom_fields' => $custom_fields,
        'customer_info' => $customer_info,
    ];
}

add_action('wp_ajax_order_creator_search_customers', function () {
    order_creator_verify_ajax();

    $term = isset($_POST['term']) ? sanitize_text_field(wp_unslash($_POST['term'])) : '';
    if ($term === '') {
        wp_send_json_success(['customers' => []]);
    }

    $found = [];

    if (is_email($term)) {
        $user = get_user_by('email', $term);
        if ($user) {
            $found[$user->ID] = $user;
        }
    } elseif (preg_match('/^#?(\d+)$/', $term, $m) && !preg_match('/^\+?\d{6,}$/', preg_replace('/^#/', '', $term))) {
        $user = get_user_by('id', absint($m[1]));
        if ($user) {
            $found[$user->ID] = $user;
        }
    }

    // Số điện thoại: tìm trong cả billing_phone và shipping_phone của tài khoản.
    if (order_creator_is_phone_search($term)) {
        $meta_query = order_creator_user_phone_meta_query($term);
        if ($meta_query !== []) {
            $q = new WP_User_Query([
                'meta_query' => $meta_query,
                'number'     => 20,
                'fields'     => 'all',
            ]);
            foreach ($q->get_results() as $user) {
                $found[$user->ID] = $user;
            }
        }
    }

    // Tên / login / email (mờ)
    if (!order_creator_is_phone_search($term) && count($found) < 10) {
        $q = new WP_User_Query([
            'search'         => '*' . esc_attr($term) . '*',
            'search_columns' => ['user_login', 'user_email', 'user_nicename', 'display_name'],
            'number'         => 10,
        ]);
        foreach ($q->get_results() as $user) {
            $found[$user->ID] = $user;
        }
    }

    $customers = [];
    foreach (order_creator_prefer_customers_with_orders($found) as $user) {
        $customers[] = order_creator_format_customer($user);
    }

    wp_send_json_success(['customers' => $customers]);
});

// ================================================================
// AJAX — TÌM ĐƠN ĐỂ CHỈNH SỬA / COPY
// ================================================================

add_action('wp_ajax_order_creator_customer_history', function () {
    order_creator_verify_ajax();
    $customer_id = absint($_POST['customer_id'] ?? 0);
    if ($customer_id <= 0) {
        wp_send_json_error(['message' => 'Chưa chọn khách hàng.']);
    }
    $orders = wc_get_orders(['customer_id' => $customer_id, 'limit' => 50, 'orderby' => 'date', 'order' => 'DESC']);
    $rows = [];
    $products = [];
    foreach ($orders as $order) {
        if (!$order instanceof WC_Order) { continue; }
        $items = [];
        foreach ($order->get_items('line_item') as $item) {
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            $entry = ['product_id' => $product_id, 'variation_id' => $variation_id, 'name' => $item->get_name(), 'qty' => (float) $item->get_quantity()];
            $items[] = $entry;
            $key = $product_id . ':' . $variation_id;
            if (!isset($products[$key])) { $products[$key] = $entry; }
            else { $products[$key]['qty'] += $entry['qty']; }
        }
        $address_html = $order->get_formatted_shipping_address() ?: $order->get_formatted_billing_address();
        $address_lines = array_values(array_filter(array_map('trim', preg_split('/\s*<br\s*\/?\s*>\s*/i', $address_html))));
        $rows[] = [
            'id' => $order->get_id(),
            'number' => (string) (function_exists('change_order_number') ? change_order_number($order->get_id()) : $order->get_order_number()),
            'date' => $order->get_date_created() ? $order->get_date_created()->date_i18n('d/m/Y') : '',
            'address' => implode("\n", array_map('wp_strip_all_tags', $address_lines)),
            'address_lines' => array_map('wp_strip_all_tags', $address_lines),
            'items' => $items,
            'total' => (float) $order->get_total(),
            'edit_url' => $order->get_edit_order_url(),
        ];
    }
    wp_send_json_success(['orders' => $rows, 'products' => array_values($products)]);
});

function order_creator_normalize_order_search_term(string $term): string
{
    $term = trim($term);
    return preg_replace('/^(?:#|P0|P1)+/i', '', $term) ?? $term;
}

function order_creator_add_order_search_candidate(array &$orders, string $term): bool
{
    if (!ctype_digit($term)) {
        return false;
    }

    $order = wc_get_order(absint($term));
    if (!$order instanceof WC_Order) {
        return false;
    }

    $orders[$order->get_id()] = $order;
    return true;
}

/**
 * ID đơn khớp từ khóa (tên, SĐT, email, địa chỉ, SP…), mới nhất trước.
 * wc_order_search() chạy cả HPOS lẫn posts; wc_get_orders() KHÔNG có tham số 'search' (bị bỏ qua → trả đơn mới nhất).
 * SĐT thử thêm dạng 0xxx ↔ 84xxx và chỉ còn chữ số.
 */
function order_creator_search_order_ids(string $term, int $limit = 20): array
{
    if ($term === '' || !function_exists('wc_order_search')) {
        return [];
    }
    $variants = [$term];
    $digits   = preg_replace('/\D+/', '', $term) ?? '';
    if (strlen($digits) >= 8 && preg_match('/^[\d\s.+\-()]+$/', $term)) {
        $variants[] = $digits;
        if (strpos($digits, '84') === 0) {
            $variants[] = '0' . substr($digits, 2);
        } elseif ($digits[0] === '0') {
            $variants[] = '84' . substr($digits, 1);
        }
    }
    $ids = [];
    foreach (array_unique($variants) as $variant) {
        foreach ((array) wc_order_search($variant) as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
    }
    $ids = array_keys($ids);
    rsort($ids, SORT_NUMERIC);
    return array_slice($ids, 0, $limit);
}

add_action('wp_ajax_order_creator_search_orders', function () {
    order_creator_verify_ajax();

    $term = isset($_POST['term']) ? sanitize_text_field(wp_unslash($_POST['term'])) : '';
    if (strlen($term) < 2) {
        wp_send_json_success(['orders' => []]);
    }

    $orders = [];
    if (preg_match('#^/(\d{1,2})$#', $term, $m)) {
        // "/10", "/20"… = N đơn mới nhất (tối đa 50).
        $recent = wc_get_orders([
            'type'    => 'shop_order',
            'limit'   => max(1, min(50, (int) $m[1])),
            'orderby' => 'date',
            'order'   => 'DESC',
        ]);
        foreach ($recent as $order) {
            if ($order instanceof WC_Order) {
                $orders[$order->get_id()] = $order;
            }
        }
    } else {
        $normalized_term = order_creator_normalize_order_search_term($term);
        if ($normalized_term !== '') {
            $found_by_id = order_creator_add_order_search_candidate($orders, $normalized_term);
            if (!$found_by_id && ctype_digit($normalized_term) && strlen($normalized_term) > 2) {
                order_creator_add_order_search_candidate($orders, substr($normalized_term, 0, -2));
            }
        }

        foreach (order_creator_search_order_ids($normalized_term !== '' ? $normalized_term : $term) as $id) {
            if (isset($orders[$id])) {
                continue;
            }
            $order = wc_get_order($id);
            if ($order instanceof WC_Order) { // bỏ phiếu hoàn tiền
                $orders[$id] = $order;
            }
        }
    }

    $result = [];
    foreach ($orders as $order) {
        $result[] = [
            'id'       => $order->get_id(),
            'number'   => (string) (function_exists('change_order_number') ? change_order_number($order->get_id()) : $order->get_order_number()),
            'customer' => trim($order->get_formatted_billing_full_name()) ?: __('Guest customer', 'woocommerce'),
            'phone'    => $order->get_billing_phone(),
            'total'    => (float) $order->get_total(),
            'payment_total' => wc_format_decimal($order->get_total(), 0),
            'status'   => wc_get_order_status_name($order->get_status()),
            'status_slug'    => $order->get_status(),
            'payment_method' => $order->get_payment_method(),
            'date'     => $order->get_date_created() ? $order->get_date_created()->date_i18n('d/m/Y H:i') : '',
            'edit_url' => $order->get_edit_order_url(),
            'invoice_url' => add_query_arg([
                'action'   => 'order_creator_invoice_preview',
                'order_id' => $order->get_id(),
                'nonce'    => wp_create_nonce(ORDER_CREATOR_NONCE),
            ], admin_url('admin-ajax.php')),
        ];
    }

    wp_send_json_success(['orders' => $result]);
});

/** Tạo HOẶC cập nhật khách hàng từ form popup. */
add_action('wp_ajax_order_creator_create_customer', function () {
    order_creator_verify_ajax();
    $payload = order_creator_get_payload();

    $user_id_existing = absint($payload['user_id'] ?? 0); // >0 = cập nhật (quản lý địa chỉ)
    $first = sanitize_text_field($payload['first_name'] ?? '');
    $last  = sanitize_text_field($payload['last_name'] ?? '');
    $email = sanitize_email($payload['email'] ?? '');
    $phone = sanitize_text_field($payload['phone'] ?? '');
    $role  = sanitize_key($payload['role'] ?? 'customer');
    $username = sanitize_user($payload['username'] ?? '', true);

    // Whitelist role để tránh nâng quyền.
    $editable_roles = function_exists('get_editable_roles') ? array_keys(get_editable_roles()) : array_keys(wp_roles()->get_names());
    if (!in_array($role, $editable_roles, true)) {
        $role = 'customer';
    }

    $address = [
        'first_name' => $first,
        'last_name'  => $last,
        'phone'      => $phone,
        'address_1'  => sanitize_text_field($payload['address_1'] ?? ''),
        'address_2'  => sanitize_text_field($payload['address_2'] ?? ''),
        'city'       => sanitize_text_field($payload['city'] ?? ''),
        'state'      => sanitize_text_field($payload['state'] ?? ''),
        'postcode'   => sanitize_text_field($payload['postcode'] ?? ''),
        'country'    => sanitize_text_field($payload['country'] ?? 'VN'),
    ];

    if ($user_id_existing > 0) {
        // ----- Cập nhật khách hiện có (quản lý địa chỉ) -----
        $user_id = $user_id_existing;
        $update = ['ID' => $user_id];
        if ($first !== '' || $last !== '') {
            $update['display_name'] = trim($first . ' ' . $last);
        }
        if ($email !== '' && $email !== (get_user_by('id', $user_id)->user_email ?? '')) {
            if (email_exists($email) && email_exists($email) !== $user_id) {
                wp_send_json_error(['message' => 'Email đã thuộc tài khoản khác.']);
            }
            $update['user_email'] = $email;
        }
        if (isset($payload['role']) && $role !== '') {
            $update['role'] = $role;
        }
        $res = wp_update_user($update);
        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()]);
        }
    } else {
        // ----- Tạo khách mới -----
        if ($email === '') {
            $phone_digits = preg_replace('/\D+/', '', $phone);
            if (substr($phone_digits, 0, 2) === '00') {
                $phone_digits = substr($phone_digits, 2);
            }
            if (substr($phone_digits, 0, 1) === '0') {
                $phone_digits = '84' . substr($phone_digits, 1);
            } elseif (substr($phone_digits, 0, 2) !== '84') {
                $phone_digits = '84' . $phone_digits;
            }
            if (!preg_match('/^84\d{8,10}$/', $phone_digits)) {
                wp_send_json_error(['message' => 'Cần email hoặc SĐT hợp lệ để tạo tài khoản khách hàng.']);
            }
            $email = $phone_digits . '@sms.hithean.com';
        }
        if (email_exists($email)) {
            wp_send_json_error(['message' => 'Email đã tồn tại trong hệ thống.']);
        }
        if ($username === '') {
            $username = $email;
        }
        if (username_exists($username)) {
            $username .= '_' . wp_generate_password(4, false, false);
        }
        $user_id = wp_insert_user([
            'user_login'   => $username,
            'user_email'   => $email,
            'user_pass'    => wp_generate_password(16),
            'first_name'   => $first,
            'last_name'    => $last,
            'display_name' => trim($first . ' ' . $last) ?: $phone,
            'role'         => $role,
        ]);
        if (is_wp_error($user_id)) {
            wp_send_json_error(['message' => $user_id->get_error_message()]);
        }
    }

    // Lưu billing address
    foreach ($address as $key => $value) {
        update_user_meta($user_id, 'billing_' . $key, $value);
    }
    if ($email !== '') {
        update_user_meta($user_id, 'billing_email', $email);
    }
    foreach (order_creator_customer_custom_field_defs() as $key => $def) {
        if (!array_key_exists($key, $payload)) {
            continue;
        }
        $value = wp_unslash($payload[$key]);
        update_user_meta($user_id, $key, $def['type'] === 'email' ? sanitize_email($value) : ($def['type'] === 'textarea' ? sanitize_textarea_field($value) : sanitize_text_field($value)));
    }
    // Đồng bộ shipping nếu được yêu cầu
    if (!empty($payload['copy_to_shipping'])) {
        foreach ($address as $key => $value) {
            update_user_meta($user_id, 'shipping_' . $key, $value);
        }
    }

    wp_send_json_success(['customer' => order_creator_format_customer(get_user_by('id', $user_id))]);
});

// ================================================================
// AJAX — AI BÓC TÁCH THÔNG TIN KHÁCH (popup Khách hàng mới)
// ================================================================

/**
 * Cấu hình AI riêng cho feature bóc tách khách hàng.
 * Mặc định lấy từ trang Settings → Cài đặt ERP (mục AI); override qua wp-config.php:
 *   define('ORDER_CREATOR_AI_PROVIDER', 'claude'); // claude | gemini | openai | auto
 *   define('ORDER_CREATOR_AI_MODEL', 'claude-haiku-4-5');
 * hoặc qua filter 'order_creator_ai_config'. API key: CLAUDE_API_KEY /
 * GEMINI_API_KEY / OPENAI_API_KEY trong wp-config.php.
 */
function order_creator_ai_config(): array
{
    require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';

    // Feature này mặc định dùng Gemini. Ghi đè: constant ORDER_CREATOR_AI_PROVIDER
    // > provider chọn cụ thể trong Cài đặt ERP (khác 'auto') > gemini.
    $provider = theme_ai_default_provider();
    if ($provider === 'auto') {
        $provider = 'gemini';
    }
    if (defined('ORDER_CREATOR_AI_PROVIDER') && ORDER_CREATOR_AI_PROVIDER) {
        $provider = ORDER_CREATOR_AI_PROVIDER;
    }

    return apply_filters('order_creator_ai_config', [
        'provider' => $provider,
        'model'    => defined('ORDER_CREATOR_AI_MODEL') ? ORDER_CREATOR_AI_MODEL : theme_ai_default_model(),
        'pinned'   => defined('ORDER_CREATOR_AI_PROVIDER') && ORDER_CREATOR_AI_PROVIDER, // chọn cứng → không fallback
    ]);
}

add_action('wp_ajax_order_creator_ai_extract_customer', function () {
    order_creator_verify_ajax();

    require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';
    if (!theme_ai_feature_enabled('order_creator_ai_extract_customer')) {
        wp_send_json_error(['message' => 'Tính năng AI đang tắt trong Cài đặt ERP.'], 403);
    }

    $text = sanitize_textarea_field(wp_unslash($_POST['text'] ?? ''));
    $convert_old_address = order_creator_ai_convert_flag();

    $images = order_creator_ai_uploaded_images('image', 1);
    if (is_wp_error($images)) {
        wp_send_json_error(['message' => $images->get_error_message()]);
    }
    $image = $images[0] ?? null;

    if ($text === '' && !$image) {
        wp_send_json_error(['message' => 'Dán dữ liệu hoặc chọn ảnh trước khi bóc tách.']);
    }

    require_once get_stylesheet_directory() . '/custom-functions/core/ai-providers.php';
    require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php';

    [$address_rules, $search_rules] = order_creator_ai_address_rules(false);
    $system_head = 'Bạn là công cụ bóc tách thông tin khách hàng cho cửa hàng online Việt Nam. '
        . 'Từ dữ liệu được cung cấp (tin nhắn, comment, ảnh chụp màn hình chat, phiếu ship...), trích xuất thông tin khách và trả về DUY NHẤT một JSON object với đúng các khóa: '
        . 'first_name, last_name, email, phone, address_1, address_2, city, state. '
        . $address_rules;
    $system_tail = order_creator_ai_customer_rules()
        . 'Trường không tìm thấy → chuỗi rỗng. Không markdown, không giải thích, chỉ trả về JSON.';

    $prompt = $text !== '' ? "Dữ liệu khách hàng:\n" . $text : 'Bóc tách thông tin khách hàng từ ảnh đính kèm.';
    if ($image && $text !== '') {
        $prompt .= "\n(Kết hợp thêm thông tin trong ảnh đính kèm nếu có.)";
    }

    $used = null;
    $data = order_creator_ai_run($system_head, $search_rules, $system_tail, $prompt, $images, 1024, false, $used);
    if (is_wp_error($data)) {
        wp_send_json_error(['message' => $data->get_error_message()]);
    }

    $normalized = order_creator_ai_prepare_customer($data, $convert_old_address, $used);

    wp_send_json_success([
        'fields'             => $normalized['fields'],
        'unmatched'          => $normalized['unmatched'],
        'web_search_enabled' => order_creator_ai_search_enabled((string) ($used['provider'] ?? ''), $convert_old_address),
        'ai_provider'        => (string) ($used['provider'] ?? ''),
    ]);
});

/** Checkbox "Chuyển địa chỉ cũ sang 2026" (mặc định bật). */
function order_creator_ai_convert_flag(): bool
{
    $value = isset($_POST['convert_old_address']) ? wp_unslash($_POST['convert_old_address']) : '1';
    return is_scalar($value)
        && !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
}

/**
 * Ảnh upload cho AI: nhận cả field đơn (`image`) lẫn mảng (`images[]`).
 * @return array<int,array{path:string,mime_type:string}>|WP_Error
 */
function order_creator_ai_uploaded_images(string $field, int $max)
{
    if (empty($_FILES[$field]['tmp_name'])) {
        return [];
    }
    $files = $_FILES[$field];
    $count = is_array($files['tmp_name']) ? count($files['tmp_name']) : 1;
    if ($count > $max) {
        return new WP_Error('oc_ai_too_many_images', sprintf('Tối đa %d ảnh mỗi lần bóc tách.', $max));
    }

    $images = [];
    for ($i = 0; $i < $count; $i++) {
        $tmp   = is_array($files['tmp_name']) ? (string) $files['tmp_name'][$i] : (string) $files['tmp_name'];
        $error = is_array($files['error']) ? (int) $files['error'][$i] : (int) $files['error'];
        $size  = is_array($files['size']) ? (int) $files['size'][$i] : (int) $files['size'];
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            continue;
        }
        if ($error) {
            return new WP_Error('oc_ai_upload', 'Tải ảnh lên thất bại.');
        }
        if ($size > 5 * MB_IN_BYTES) {
            return new WP_Error('oc_ai_upload', 'Ảnh vượt quá 5MB.');
        }
        $mime = function_exists('mime_content_type') ? (string) mime_content_type($tmp) : '';
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return new WP_Error('oc_ai_upload', 'Chỉ hỗ trợ ảnh JPG/PNG/WebP/GIF.');
        }
        $images[] = ['path' => $tmp, 'mime_type' => $mime];
    }

    return $images;
}

/** Google Search chỉ bật với Gemini và khi cần quy đổi địa chỉ cũ. */
function order_creator_ai_search_enabled(string $provider, bool $convert_old_address): bool
{
    return $convert_old_address && in_array($provider, ['gemini', 'gemini_billing'], true);
}

/**
 * Gọi AI theo cấu hình feature, tự chuyển key/provider khi bị limit. System prompt dựng lại theo
 * provider thực tế của từng lượt thử vì quy tắc Google Search chỉ áp cho Gemini.
 * @return array|WP_Error JSON object đã parse
 */
function order_creator_ai_run(string $system_head, string $search_rules, string $system_tail, string $prompt, array $images, int $max_tokens, bool $convert_old_address, ?array &$used = null)
{
    require_once get_stylesheet_directory() . '/custom-functions/core/ai-providers.php';

    $raw = theme_ai_feature_call(order_creator_ai_config(), static function (string $provider, string $model, string $api_key) use ($system_head, $search_rules, $system_tail, $prompt, $images, $max_tokens, $convert_old_address) {
        $search  = order_creator_ai_search_enabled($provider, $convert_old_address);
        $system  = $system_head . ($search ? $search_rules : '') . $system_tail;
        $options = ['api_key' => $api_key, 'google_search' => $search];

        return $images
            ? theme_ai_call_provider_with_documents($provider, $system, $prompt, $images, $max_tokens, 90, $model, $options)
            : theme_ai_call_provider($provider, $system, [['role' => 'user', 'content' => $prompt]], $max_tokens, $model, $options);
    }, $used);

    if (is_wp_error($raw)) {
        return $raw;
    }

    return theme_ai_parse_json_object($raw);
}

/** Quy tắc tên/SĐT/địa chỉ dùng chung cho mọi prompt bóc tách khách. */
function order_creator_ai_customer_rules(): string
{
    return 'Quy tắc khác: first_name = đầy đủ họ tên khách hàng theo thứ tự tự nhiên (VD "Nguyễn Thị Hằng"); last_name = chuỗi rỗng, chỉ dùng khi dữ liệu nguồn bắt buộc tách riêng họ. '
        . 'phone = SĐT Việt Nam, giữ số 0 đầu, chỉ gồm chữ số; '
        . 'address_1 = full địa chỉ giao hàng theo quy tắc chuyển đổi ở trên; address_2 = thông tin bổ sung riêng như tòa nhà, tầng, căn hộ, cổng, ghi chú đường vào nếu có. ';
}

/** @return array{0:string,1:string} [quy tắc địa chỉ, quy tắc Google Search] */
function order_creator_ai_address_rules(bool $convert_old_address): array
{
    require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php';

    $address_rules = $convert_old_address
        ? 'Địa chỉ đầu ra phải dùng cấu trúc hành chính Việt Nam 2 cấp đang áp dụng trong năm 2026 (có hiệu lực từ 01/07/2025, không còn cấp quận/huyện). '
            . 'Nếu địa chỉ nguồn dùng đơn vị hành chính cũ trước sáp nhập năm 2025, hãy quy đổi tỉnh/thành và phường/xã sang tên hiện hành khi xác định chắc chắn; loại tên quận/huyện và tên đơn vị cũ khỏi địa chỉ đã quy đổi. '
            . 'Nếu không đủ căn cứ để quy đổi chính xác, giữ nguyên địa chỉ nguồn trong address_1 và giữ tên tỉnh/phường cũ đọc được trong state/city để giao diện cảnh báo nhân viên chọn lại; không suy đoán tên mới. '
            . 'state = tên tỉnh/thành hiện hành, chỉ chọn trong danh sách: ' . implode('; ', theme_vn_address_provinces()) . '. '
            . 'city = tên phường/xã/đặc khu hiện hành kèm tiền tố, VD "Phường Ba Đình", "Xã Tiên Lữ", "Đặc khu Côn Đảo". '
        : 'Không quy đổi địa chỉ hành chính. Giữ nguyên đầy đủ địa chỉ nguồn trong address_1, bao gồm phường/xã, quận/huyện và tỉnh/thành cũ nếu có; city/state ghi đúng tên xuất hiện trong dữ liệu nguồn và không suy đoán tên mới. ';
    $search_rules = 'Khi địa chỉ dùng đơn vị cũ, bắt buộc dùng Google Search để tra cứu ánh xạ hành chính cũ → mới và ưu tiên nguồn cơ quan nhà nước. '
        . 'Câu tìm kiếm chỉ được chứa tên phường/xã, quận/huyện và tỉnh/thành; tuyệt đối không đưa họ tên, số điện thoại, email, số nhà hoặc tên đường của khách vào câu tìm kiếm. ';

    return [$address_rules, $search_rules];
}

/**
 * Chuẩn hóa object khách AI trả về: gộp full địa chỉ vào address_1, quy state/city về mã danh mục.
 * @return array{fields:array<string,string>,unmatched:array<string,string>}
 */
function order_creator_ai_normalize_customer(array $data): array
{
    require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php';

    $fields = [];
    foreach (['first_name', 'last_name', 'email', 'phone', 'address_1', 'address_2', 'city', 'state'] as $key) {
        $value = isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
        $fields[$key] = $key === 'email' ? sanitize_email($value) : sanitize_text_field($value);
    }

    if ($fields['first_name'] !== '' && $fields['last_name'] !== '') {
        $fields['first_name'] = trim($fields['last_name'] . ' ' . $fields['first_name']);
        $fields['last_name'] = '';
    }

    // Address 1 trong popup cần giữ full address AI bóc tách được, không chỉ phần đường.
    $normalize_address_part = static function (string $value): string {
        $value = function_exists('remove_accents') ? remove_accents($value) : $value;
        return preg_replace('/\s+/', ' ', strtolower(trim($value))) ?: '';
    };
    $full_address = $fields['address_1'];
    foreach ([$fields['address_2'], $fields['city'], $fields['state']] as $part) {
        if ($part === '') {
            continue;
        }
        if ($full_address !== '' && strpos($normalize_address_part($full_address), $normalize_address_part($part)) !== false) {
            continue;
        }
        $full_address = $full_address !== '' ? $full_address . ', ' . $part : $part;
    }
    if ($full_address !== '') {
        $fields['address_1'] = $full_address;
    }

    // Chuẩn hóa về danh mục hành chính: state → mã tỉnh, city → tên phường/xã đúng danh mục.
    $unmatched = [];
    $province  = theme_vn_address_match_province($fields['state']);
    if ($fields['state'] !== '' && !$province) {
        $unmatched['state'] = $fields['state'];
    }
    $fields['state'] = $province['code'] ?? '';

    $ward = $province ? theme_vn_address_match_ward($province['code'], $fields['city']) : [];
    if ($fields['city'] !== '' && !$ward) {
        $unmatched['city'] = $fields['city'];
    }
    $fields['city'] = $ward['code'] ?? ''; // field lưu MÃ phường/xã, dropdown hiển thị tên

    return ['fields' => $fields, 'unmatched' => $unmatched];
}

/** Danh sách phường/xã theo tỉnh cho dropdown cascade trong popup khách hàng. */
add_action('wp_ajax_order_creator_vn_wards', function () {
    order_creator_verify_ajax();

    require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php';

    $matp  = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) wp_unslash($_POST['matp'] ?? '')));
    $wards = [];
    foreach (theme_vn_address_wards($matp) as $code => $name) {
        $wards[] = ['code' => (string) $code, 'name' => $name];
    }

    wp_send_json_success(['wards' => $wards]);
});

// ================================================================
// AJAX — AI TẠO ĐƠN (bóc tách khách + sản phẩm + mã ưu đãi từ text/ảnh)
// ================================================================

/** Dòng catalog gửi AI: "id|sku|tên", biến thể tách dòng riêng. Cache 30 phút, xoá khi sửa SP. */
function order_creator_ai_catalog_lines(): array
{
    $cached = get_transient('order_creator_ai_catalog');
    if (is_array($cached)) {
        return $cached;
    }

    $ids = wc_get_products([
        'status'  => ['publish', 'private'],
        'limit'   => (int) apply_filters('order_creator_ai_catalog_limit', 600),
        'orderby' => 'date',
        'order'   => 'DESC',
        'return'  => 'ids',
    ]);

    $lines = [];
    foreach ($ids as $id) {
        $product = wc_get_product($id);
        if (!$product instanceof WC_Product) {
            continue;
        }
        if ($product->is_type('variable')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation instanceof WC_Product_Variation) {
                    $lines[] = $variation->get_id() . '|' . $variation->get_sku() . '|' . $variation->get_name();
                }
            }
            continue;
        }
        $lines[] = $product->get_id() . '|' . $product->get_sku() . '|' . $product->get_name();
    }

    set_transient('order_creator_ai_catalog', $lines, 30 * MINUTE_IN_SECONDS);
    return $lines;
}

foreach (['woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_update_product_variation', 'woocommerce_delete_product', 'woocommerce_trash_product'] as $order_creator_catalog_hook) {
    add_action($order_creator_catalog_hook, static function () {
        delete_transient('order_creator_ai_catalog');
    });
}
unset($order_creator_catalog_hook);

/** 1 sản phẩm bán được (simple/variation) dạng dòng giỏ. Variable cha → null (phải chọn biến thể). */
function order_creator_ai_product_entry(int $id): ?array
{
    $product = $id > 0 ? wc_get_product($id) : null;
    if (!$product instanceof WC_Product || $product->is_type('variable')) {
        return null;
    }
    $is_variation = $product instanceof WC_Product_Variation;

    return [
        'product_id'   => $is_variation ? $product->get_parent_id() : $product->get_id(),
        'variation_id' => $is_variation ? $product->get_id() : 0,
        'name'         => $product->get_name(),
        'sku'          => $product->get_sku(),
        'price'        => order_creator_product_price($product),
    ];
}

/** Ứng viên cho 1 id: variable cha → mọi biến thể; còn lại → chính nó. */
function order_creator_ai_entries_for(int $id): array
{
    $product = $id > 0 ? wc_get_product($id) : null;
    if (!$product instanceof WC_Product) {
        return [];
    }
    $ids = $product->is_type('variable') ? $product->get_children() : [$id];

    return array_values(array_filter(array_map('order_creator_ai_product_entry', array_map('intval', $ids))));
}

/**
 * Khớp từng dòng AI đọc được với sản phẩm thật. Dòng chỉ "ok" khi xác định đúng 1 SP bán được,
 * AI chắc chắn và SL là số nguyên dương; còn lại "confirm" kèm ứng viên để nhân viên chọn.
 */
function order_creator_ai_resolve_item(array $raw): array
{
    $source    = sanitize_text_field((string) ($raw['name'] ?? ''));
    $sku       = sanitize_text_field((string) ($raw['sku'] ?? ''));
    $qty_raw   = $raw['qty'] ?? null;
    $qty       = is_numeric($qty_raw) ? (float) $qty_raw : 0;
    $confident = !empty($raw['confident']);
    $note      = sanitize_text_field((string) ($raw['note'] ?? ''));

    $entry      = null;
    $candidates = [];
    $sku_id     = $sku !== '' ? (int) wc_get_product_id_by_sku($sku) : 0;
    foreach (array_filter([$sku_id, absint($raw['product_id'] ?? 0)]) as $id) {
        $entries = order_creator_ai_entries_for($id);
        if (count($entries) === 1) {
            $entry = $entries[0];
            break;
        }
        $candidates = array_merge($candidates, $entries);
    }
    foreach ((array) ($raw['candidate_ids'] ?? []) as $id) {
        $candidates = array_merge($candidates, order_creator_ai_entries_for(absint($id)));
    }
    if (!$entry && !$candidates && ($source !== '' || $sku !== '')) {
        $ids = wc_get_products(['status' => ['publish', 'private'], 'limit' => 5, 's' => $source !== '' ? $source : $sku, 'return' => 'ids']);
        foreach ($ids as $id) {
            $candidates = array_merge($candidates, order_creator_ai_entries_for((int) $id));
        }
    }
    if ($entry) {
        array_unshift($candidates, $entry);
    }
    $unique = [];
    foreach ($candidates as $candidate) {
        $unique[$candidate['product_id'] . ':' . $candidate['variation_id']] = $candidate;
    }
    $candidates = array_slice(array_values($unique), 0, 8);

    $reasons = [];
    if (!$entry) {
        $reasons[] = $candidates ? 'Có nhiều sản phẩm phù hợp, chọn đúng sản phẩm' : 'Không tìm thấy sản phẩm khớp';
    } elseif (!$confident) {
        $reasons[] = 'AI chưa chắc chắn sản phẩm/số lượng';
    }
    if ($qty <= 0 || floor($qty) !== $qty) {
        $reasons[] = 'Chưa rõ số lượng';
        $qty = max(1, (int) round($qty));
    }
    if ($note !== '') {
        $reasons[] = $note;
    }

    return [
        'source'     => $source !== '' ? $source : $sku,
        'sku'        => $sku,
        'qty'        => (int) $qty,
        'status'     => $entry && $confident && count($reasons) === 0 ? 'ok' : 'confirm',
        'reason'     => implode(' · ', $reasons),
        'product'    => $entry,
        'candidates' => $candidates,
    ];
}

/**
 * Tìm khách cũ theo SĐT/email: tài khoản (email, billing_email, SĐT billing/shipping đã chuẩn hóa)
 * và lịch sử đơn (đơn gắn tài khoản → tài khoản đó; đơn khách lẻ → khách cũ chưa có tài khoản).
 * @return array{matches:array,guest:?array}
 */
function order_creator_find_existing_customers(string $phone, string $email): array
{
    global $wpdb;

    $email  = strtolower(trim($email));
    $email  = $email !== '' && is_email($email) ? $email : '';
    $digits = preg_replace('/\D+/', '', $phone) ?: '';
    if (strpos($digits, '84') === 0 && strlen($digits) >= 11) {
        $digits = '0' . substr($digits, 2);
    }
    $tail = strlen($digits) >= 9 ? substr($digits, -9) : ''; // 9 số cuối: khớp mọi dạng 0/84/+84

    $user_ids = [];
    if ($email !== '') {
        $user = get_user_by('email', $email);
        if ($user) {
            $user_ids[$user->ID] = true;
        }
        foreach ($wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'billing_email' AND LOWER(meta_value) = %s LIMIT 10",
            $email
        )) as $id) {
            $user_ids[(int) $id] = true;
        }
    }
    if ($tail !== '') {
        // SĐT lưu tự do (có khoảng trắng, dấu chấm, gạch, +84...) → bỏ ký tự phân cách trước khi so 9 số cuối.
        foreach ($wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta}
             WHERE meta_key IN ('billing_phone', 'shipping_phone')
               AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(meta_value, ' ', ''), '.', ''), '-', ''), '+', ''), ')', ''), 9) = %s
             LIMIT 10",
            $tail
        )) as $id) {
            $user_ids[(int) $id] = true;
        }
    }

    // Lịch sử đơn: bắt cả khách có tài khoản nhưng hồ sơ thiếu/khác SĐT, và khách lẻ chưa có tài khoản.
    $orders = [];
    $queries = [];
    if ($email !== '') {
        $queries[] = ['billing_email' => $email];
    }
    foreach ($tail !== '' ? order_creator_phone_variants($digits) : [] as $variant) {
        $queries[] = ['billing_phone' => $variant];
    }
    foreach ($queries as $query) {
        foreach (wc_get_orders($query + ['limit' => 10, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order']) as $order) {
            if ($order instanceof WC_Order) {
                $orders[$order->get_id()] = $order;
            }
        }
    }
    $guest_orders = [];
    foreach ($orders as $order) {
        if ($order->get_customer_id() > 0) {
            $user_ids[$order->get_customer_id()] = true;
        } else {
            $guest_orders[] = $order;
        }
    }

    // Filter before the display cap: an account with orders may occur after the first five.
    $users = [];
    foreach (array_keys($user_ids) as $id) {
        $user = get_user_by('id', $id);
        if ($user) {
            $users[$id] = $user;
        }
    }
    $matches = [];
    foreach (array_slice(order_creator_prefer_customers_with_orders($users), 0, 5) as $user) {
        $matches[] = order_creator_format_customer($user);
    }

    $guest = null;
    if (!$matches && $guest_orders) {
        usort($guest_orders, static function (WC_Order $a, WC_Order $b) {
            return ($b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0) <=> ($a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0);
        });
        $last    = $guest_orders[0];
        $billing = [];
        foreach (['first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'phone', 'email'] as $f) {
            $billing[$f] = (string) $last->{'get_billing_' . $f}();
        }
        $guest = [
            'order_id'     => $last->get_id(),
            'order_number' => (string) (function_exists('change_order_number') ? change_order_number($last->get_id()) : $last->get_order_number()),
            'date'         => $last->get_date_created() ? $last->get_date_created()->date_i18n('d/m/Y') : '',
            'count'        => count($guest_orders),
            'billing'      => $billing,
        ];
    }

    return ['matches' => $matches, 'guest' => $guest];
}

/** Tra khách cũ khi nhân viên sửa SĐT/email trong form AI. */
add_action('wp_ajax_order_creator_match_customer', function () {
    order_creator_verify_ajax();
    wp_send_json_success(order_creator_find_existing_customers(
        sanitize_text_field(wp_unslash($_POST['phone'] ?? '')),
        sanitize_email(wp_unslash($_POST['email'] ?? ''))
    ));
});

add_action('wp_ajax_order_creator_ai_extract_order', function () {
    order_creator_verify_ajax();

    require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';
    if (!theme_ai_feature_enabled('order_creator_ai_create_order')) {
        wp_send_json_error(['message' => 'Tính năng AI tạo đơn đang tắt trong Cài đặt ERP.'], 403);
    }

    $text = sanitize_textarea_field(wp_unslash($_POST['text'] ?? ''));
    $convert_old_address = order_creator_ai_convert_flag();
    $images = order_creator_ai_uploaded_images('images', 4);
    if (is_wp_error($images)) {
        wp_send_json_error(['message' => $images->get_error_message()]);
    }
    if ($text === '' && !$images) {
        wp_send_json_error(['message' => 'Dán tin nhắn hoặc chọn ảnh trước khi bóc tách.']);
    }

    // Đang sửa đơn: AI nhận đơn hiện tại + yêu cầu chỉnh, trả về đơn đầy đủ sau khi sửa.
    $current = json_decode(wp_unslash((string) ($_POST['current'] ?? '')), true);
    $current_items = [];
    if (is_array($current)) {
        foreach ((array) ($current['items'] ?? []) as $item) {
            $id = absint($item['variation_id'] ?? 0) ?: absint($item['product_id'] ?? 0);
            if ($id > 0) {
                $current_items[] = ['product_id' => $id, 'name' => sanitize_text_field((string) ($item['name'] ?? '')), 'qty' => (float) ($item['qty'] ?? 1)];
            }
        }
    }

    $gateways = [];
    if (WC()->payment_gateways()) {
        foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
            if ($gateway->enabled === 'yes') {
                $gateways[$id] = wp_strip_all_tags($gateway->get_title());
            }
        }
    }

    [$address_rules, $search_rules] = order_creator_ai_address_rules(false);
    $system_head = 'Bạn là trợ lý lên đơn cho cửa hàng online Việt Nam. Từ dữ liệu (tin nhắn, comment, ảnh chụp chat, ảnh phiếu/ghi chú...) hãy bóc tách đơn hàng và trả về DUY NHẤT một JSON object dạng: '
        . '{"customer":{"first_name":"","last_name":"","email":"","phone":"","address_1":"","address_2":"","city":"","state":""},'
        . '"items":[{"product_id":0,"sku":"","name":"","qty":1,"confident":true,"candidate_ids":[],"note":""}],'
        . '"coupon_codes":[],"payment_method":"","customer_note":"","internal_note":""}. '
        . 'Phần customer: ' . $address_rules;
    $system_tail = order_creator_ai_customer_rules()
        . 'Phần items: mỗi sản phẩm khách đặt là 1 dòng. Đối chiếu với DANH MỤC SẢN PHẨM (mỗi dòng "id|sku|tên"); '
        . 'product_id = id trong danh mục khi xác định được, sku = SKU khách ghi (nếu có), name = tên/cách gọi sản phẩm đúng như khách viết, qty = số lượng (số nguyên). '
        . 'confident = false nếu có BẤT KỲ nghi ngờ nào về sản phẩm (tên viết tắt mơ hồ, nhiều sản phẩm/biến thể/dung tích gần giống) hoặc số lượng (không ghi rõ, "vài", "1 thùng"...); khi đó điền candidate_ids = các id có khả năng (tối đa 5) và note = lý do ngắn gọn. '
        . 'Không tự bịa sản phẩm ngoài danh mục: không khớp thì product_id = 0, confident = false. '
        . 'coupon_codes = mã ưu đãi/coupon khách nêu rõ (giữ nguyên ký tự), không tự đặt mã. '
        . 'payment_method = một trong các id: ' . ($gateways ? implode(', ', array_map(static function ($id, $title) { return $id . ' (' . $title . ')'; }, array_keys($gateways), $gateways)) : 'cod') . '; chỉ điền khi dữ liệu nói rõ (chuyển khoản / COD...), không rõ → chuỗi rỗng. '
        . 'customer_note = lời dặn của khách liên quan giao hàng/đơn (giờ nhận, gọi trước...); internal_note = thông tin cần lưu ý cho nhân viên mà không nên in lên đơn. '
        . 'Trường không tìm thấy → chuỗi rỗng / mảng rỗng. Không markdown, không giải thích, chỉ trả về JSON.';

    $prompt = "DANH MỤC SẢN PHẨM:\n" . implode("\n", order_creator_ai_catalog_lines()) . "\n\n";
    if ($current_items) {
        $prompt .= "ĐƠN HIỆN TẠI (product_id, tên, SL):\n" . wp_json_encode($current_items, JSON_UNESCAPED_UNICODE) . "\n"
            . "Dữ liệu bên dưới là YÊU CẦU CHỈNH SỬA/BỔ SUNG đơn hiện tại. Trả về items là danh sách ĐẦY ĐỦ sau khi chỉnh (giữ nguyên các dòng không bị đổi, confident = true cho các dòng giữ nguyên). "
            . "customer chỉ điền các trường được nêu mới trong dữ liệu.\n\n";
    }
    $prompt .= $text !== '' ? "DỮ LIỆU ĐƠN HÀNG:\n" . $text : 'Bóc tách đơn hàng từ ảnh đính kèm.';
    if ($images && $text !== '') {
        $prompt .= "\n(Kết hợp thêm thông tin trong ảnh đính kèm.)";
    }

    $used = null;
    $data = order_creator_ai_run($system_head, $search_rules, $system_tail, $prompt, $images, 4096, false, $used);
    if (is_wp_error($data)) {
        wp_send_json_error(['message' => $data->get_error_message()]);
    }

    $customer = order_creator_ai_prepare_customer(isset($data['customer']) && is_array($data['customer']) ? $data['customer'] : [], $convert_old_address, $used);
    $customer += order_creator_find_existing_customers($customer['fields']['phone'], $customer['fields']['email']);

    $items = [];
    foreach ((array) ($data['items'] ?? []) as $raw) {
        if (is_array($raw)) {
            $items[] = order_creator_ai_resolve_item($raw);
        }
    }

    $coupon_codes = [];
    $unknown_coupons = [];
    foreach ((array) ($data['coupon_codes'] ?? []) as $code) {
        $code = wc_format_coupon_code(wc_clean((string) $code));
        if ($code === '') {
            continue;
        }
        if (wc_get_coupon_id_by_code($code)) {
            $coupon_codes[] = $code;
        } else {
            $unknown_coupons[] = $code;
        }
    }

    $payment_method = sanitize_key((string) ($data['payment_method'] ?? ''));

    wp_send_json_success([
        'customer'           => $customer,
        'items'              => $items,
        'coupon_codes'       => array_values(array_unique($coupon_codes)),
        'unknown_coupons'    => array_values(array_unique($unknown_coupons)),
        'payment_method'     => isset($gateways[$payment_method]) ? $payment_method : '',
        'customer_note'      => sanitize_textarea_field((string) ($data['customer_note'] ?? '')),
        'internal_note'      => sanitize_textarea_field((string) ($data['internal_note'] ?? '')),
        'is_edit'            => (bool) $current_items,
        'web_search_enabled' => order_creator_ai_search_enabled((string) ($used['provider'] ?? ''), $convert_old_address),
        'ai_provider'        => (string) ($used['provider'] ?? ''),
    ]);
});

// ================================================================
// AJAX — TÍNH LẠI (PREVIEW) & TẠO ĐƠN
// ================================================================

add_action('wp_ajax_order_creator_recalculate', function () {
    order_creator_verify_ajax();
    $payload = order_creator_get_payload();

    try {
        $result = order_creator_with_customer_context(absint($payload['customer_id'] ?? 0), function () use ($payload) {
            order_creator_populate_cart($payload);
            order_creator_calculate_cart_totals();
            order_creator_verify_coupon_results();
            $snapshot = order_creator_snapshot_cart();
            $snapshot['customer_coupons'] = order_creator_customer_coupons($payload, true);
            return $snapshot;
        });
        wp_send_json_success($result);
    } catch (Throwable $e) {
        wp_send_json_error(['message' => $e->getMessage()]);
    }
});

add_action('wp_ajax_order_creator_create_order', function () {
    order_creator_verify_ajax();
    $payload = order_creator_get_payload();

    try {
        $order = order_creator_with_customer_context(absint($payload['customer_id'] ?? 0), function () use ($payload) {
            $edit_id = absint($payload['order_id'] ?? 0);
            return $edit_id > 0
                ? order_creator_update_order($edit_id, $payload)
                : order_creator_build_order($payload);
        });

        $order_number = function_exists('change_order_number') ? change_order_number($order->get_id()) : $order->get_order_number();

        wp_send_json_success([
            'order_id'      => $order->get_id(),
            'order_number'  => (string) $order_number,
            'total'         => (float) $order->get_total(),
            'edit_url'      => $order->get_edit_order_url(),
            'invoice_url'   => add_query_arg([
                'action'   => 'order_creator_invoice_preview',
                'order_id' => $order->get_id(),
                'nonce'    => wp_create_nonce(ORDER_CREATOR_NONCE),
            ], admin_url('admin-ajax.php')),
            'payment_total' => wc_format_decimal($order->get_total(), 0),
            'payment_method'=> $order->get_payment_method(),
            'status'        => $order->get_status(),
            'phone'         => $order->get_billing_phone(),
        ]);
    } catch (Throwable $e) {
        wp_send_json_error(['message' => $e->getMessage()]);
    }
});

add_action('wp_ajax_order_creator_customer_confirmed', function () {
    order_creator_verify_ajax();

    $order_id = absint($_POST['order_id'] ?? 0);
    $order = $order_id ? wc_get_order($order_id) : false;
    if (!$order instanceof WC_Order) {
        wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.']);
    }

    try {
        $result = order_creator_customer_confirmed_cod_order($order);
        wp_send_json_success(array_merge($result, [
            'order_id'      => $order->get_id(),
            'order_number'  => function_exists('change_order_number') ? (string) change_order_number($order->get_id()) : (string) $order->get_order_number(),
            'total'         => (float) $order->get_total(),
            'edit_url'      => $order->get_edit_order_url(),
            'payment_method'=> $order->get_payment_method(),
        ]));
    } catch (Throwable $e) {
        $statuses = wc_get_order_statuses();
        wp_send_json_error([
            'message'       => $e->getMessage(),
            'order_id'      => $order->get_id(),
            'order_number'  => function_exists('change_order_number') ? (string) change_order_number($order->get_id()) : (string) $order->get_order_number(),
            'edit_url'      => $order->get_edit_order_url(),
            'status'        => $order->get_status(),
            'status_label'  => $statuses['wc-' . $order->get_status()] ?? $order->get_status(),
            'payment_method'=> $order->get_payment_method(),
        ]);
    }
});

// ================================================================
// AJAX — NẠP ĐƠN CÓ SẴN ĐỂ CHỈNH SỬA
// ================================================================

add_action('wp_ajax_order_creator_load_order', function () {
    order_creator_verify_ajax();

    $order_id = absint($_POST['order_id'] ?? 0);
    $order    = $order_id ? wc_get_order($order_id) : false;
    if (!$order instanceof WC_Order) {
        wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.']);
    }

    $items = [];
    $gifts = [];
    foreach ($order->get_items() as $item) {
        // Nạp lại đơn = dựng lại giỏ khách đã chọn: quà WDR tự thêm KHÔNG đưa vào giỏ (rule tự thêm lại khi tính) — nếu đưa vào,
        // quà thành hàng mua → rule tặng thêm lần nữa, mỗi lần lưu lại nhân lên.
        if (order_creator_order_item_is_wdr_gift($item)) {
            $gifts[] = $item->get_name() . ' × ' . (float) $item->get_quantity();
            continue;
        }
        $items[] = [
            'product_id'    => (int) $item->get_product_id(),
            'variation_id'  => (int) $item->get_variation_id(),
            'name'          => $item->get_name(),
            'qty'           => (float) $item->get_quantity(),
            'manual_price'  => '',
            'line_discount' => 0,
        ];
    }

    // Giảm giá do Discount Rules tự tính (phí âm / coupon ảo) KHÔNG nạp lại làm phí tay / mã nhân viên: rule tự tính lại
    // theo giỏ — nạp vào là giảm chồng (mỗi lần lưu giảm thêm 1 lần).
    $fees = [];
    $auto_discounts = [];
    foreach ($order->get_items('fee') as $fee) {
        if (order_creator_order_fee_is_auto($fee)) {
            $auto_discounts[] = $fee->get_name() . ' ' . wc_format_decimal($fee->get_total(), 0);
            continue;
        }
        $fees[] = ['name' => $fee->get_name(), 'amount' => (float) $fee->get_total()];
    }
    $coupons = [];
    foreach (array_values($order->get_coupon_codes()) as $code) {
        // Coupon ảo WDR ("giảm giỏ dạng coupon"): không có bài coupon thật + trùng nhãn rule. Mã thật đã xóa (Anxu / vòng quay…) vẫn giữ.
        if (function_exists('wc_get_coupon_id_by_code') && !wc_get_coupon_id_by_code($code) && isset(order_creator_wdr_labels()[wc_format_coupon_code($code)])) {
            $auto_discounts[] = 'mã ' . $code;
            continue;
        }
        $coupons[] = $code;
    }

    $shipping_method = '';
    $shipping_title = '';
    $shipping_cost = '';
    foreach ($order->get_items('shipping') as $ship) {
        $instance = $ship->get_instance_id();
        $shipping_method = $ship->get_method_id() . ($instance !== '' ? ':' . $instance : '');
        $shipping_title = $ship->get_method_title();
        $shipping_cost = (string) $ship->get_total();
        break;
    }

    $addr = function (string $type) use ($order): array {
        $out = [];
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email'] as $f) {
            $getter = 'get_' . $type . '_' . $f;
            $out[$f] = is_callable([$order, $getter]) ? (string) $order->{$getter}() : '';
        }
        return $out;
    };

    $customer = null;
    if ($order->get_customer_id()) {
        $user = get_user_by('id', $order->get_customer_id());
        if ($user) {
            $customer = order_creator_format_customer($user);
        }
    }

    wp_send_json_success([
        'order_id'        => $order->get_id(),
        'order_number'    => function_exists('change_order_number') ? (string) change_order_number($order->get_id()) : (string) $order->get_order_number(),
        'customer'        => $customer,
        'customer_id'     => (int) $order->get_customer_id(),
        'items'           => $items,
        'auto_gifts'      => $gifts, // quà WDR đã bỏ khỏi giỏ khi nạp (UI báo)
        'coupons'         => $coupons,
        'auto_discounts'  => $auto_discounts, // giảm giá WDR đã bỏ khi nạp (rule tự áp lại)
        'fees'            => $fees,
        'shipping_method' => $shipping_method,
        'shipping_title'  => $shipping_title,
        'shipping_cost'   => $shipping_cost,
        'billing'         => $addr('billing'),
        'shipping'        => $addr('shipping'),
        'status'          => $order->get_status(),
        'payment_method'  => $order->get_payment_method(),
        'customer_note'   => $order->get_customer_note(),
        'order_date'      => $order->get_date_created() ? $order->get_date_created()->date('Y-m-d\TH:i') : '',
        'order_meta'      => array_reduce(array_keys(order_creator_order_field_defs()), function ($out, $key) use ($order) { $out[$key] = $order->get_meta($key, true); return $out; }, []),
        'total'           => (float) $order->get_total(),
        'edit_url'        => $order->get_edit_order_url(),
        'invoice_url'     => add_query_arg([
            'action'   => 'order_creator_invoice_preview',
            'order_id' => $order->get_id(),
            'nonce'    => wp_create_nonce(ORDER_CREATOR_NONCE),
        ], admin_url('admin-ajax.php')),
        'payment_total'   => wc_format_decimal($order->get_total(), 0),
        'phone'           => $order->get_billing_phone(),
        'ai_source'       => (string) $order->get_meta('_order_creator_ai_source', true),
    ]);
});

// ================================================================
// HÓA ĐƠN ĐỘC LẬP — không dùng template/style email WooCommerce
// ================================================================

function order_creator_order_customer_has_trade_role(WC_Order $order): bool
{
    $user_id = (int) $order->get_customer_id();
    if ($user_id <= 0) {
        return false;
    }

    $user = get_user_by('id', $user_id);
    if (!$user instanceof WP_User) {
        return false;
    }

    $role_names = wp_roles()->roles;
    foreach ((array) $user->roles as $role) {
        $label = isset($role_names[$role]['name']) ? (string) $role_names[$role]['name'] : '';
        $haystack = strtolower($role . ' ' . $label);
        $normalized = function_exists('remove_accents') ? strtolower(remove_accents($haystack)) : $haystack;
        if (strpos($haystack, 'đại lý') !== false || strpos($normalized, 'dai_ly') !== false || strpos($normalized, 'dai ly') !== false || strpos($normalized, 'daily') !== false || strpos($normalized, 'wholesale') !== false) {
            return true;
        }
    }

    return false;
}

function order_creator_order_meta_values(WC_Order $order, string $key): array
{
    $values = [];
    foreach ($order->get_meta($key, false) as $value) {
        foreach ((array) $value as $entry) {
            if ($entry !== '') {
                $values[] = (string) $entry;
            }
        }
    }

    if ($values === []) {
        $single = $order->get_meta($key, true);
        foreach ((array) $single as $entry) {
            if ($entry !== '') {
                $values[] = (string) $entry;
            }
        }
    }

    return array_values(array_unique($values));
}

function order_creator_order_needs_compact_invoice(WC_Order $order): bool
{
    if (order_creator_order_customer_has_trade_role($order)) {
        return true;
    }

    $tokens = [];
    foreach (['handling_notes', 'order_handling_status', 'vat_status'] as $key) {
        foreach (order_creator_order_meta_values($order, $key) as $value) {
            $tokens[] = strtolower(function_exists('remove_accents') ? remove_accents($value) : $value);
        }
    }

    foreach ($tokens as $token) {
        if (strpos($token, 'dropship') !== false || strpos($token, 'vat') !== false || strpos($token, 'xuat vat') !== false) {
            return true;
        }
    }

    return false;
}

function order_creator_invoice_html(WC_Order $order): string
{
    $number = function_exists('change_order_number') ? change_order_number($order->get_id()) : $order->get_order_number();
    $emails = WC()->mailer()->get_emails();
    $invoice = $emails['WC_Email_Customer_Invoice'] ?? null;
    if (!$invoice instanceof WC_Email_Customer_Invoice) {
        return '';
    }
    $invoice->object = $order;
    $invoice->recipient = $order->get_billing_email();
    $additional_content = $invoice->get_additional_content();
    $email_footer_text = (string) get_option('woocommerce_email_footer_text', '');
    if (method_exists($invoice, 'format_string')) {
        $email_footer_text = $invoice->format_string($email_footer_text);
    }
    $logo_url = (string) get_option('woocommerce_email_header_image');
    if ($logo_url === '') {
        $logo_id = (int) get_theme_mod('custom_logo');
        $logo_url = $logo_id > 0 ? (string) wp_get_attachment_image_url($logo_id, 'full') : '';
    }
    $logo_url = esc_url($logo_url);
    $brand_html = $logo_url !== '' ? '<div class="oc-invoice-brand"><img src="' . $logo_url . '" alt="' . esc_attr(get_bloginfo('name')) . '"></div>' : '';
    $footer_parts = array_values(array_unique(array_filter([$additional_content, $email_footer_text])));
    $additional_html = $footer_parts === [] ? '' : '<footer class="oc-invoice-additional">' . wp_kses_post(wpautop(wptexturize(implode("\n\n", $footer_parts)))) . '</footer>';

    // Keep the custom email-order-details.php logic, but render additional content in the invoice footer.
    $suppress_email_additional_content = static function (): string {
        return '';
    };
    add_filter('woocommerce_email_additional_content_customer_invoice', $suppress_email_additional_content, PHP_INT_MAX);
    // Hiện mã coupon đã áp dụng ngay trong dòng "Giảm giá" của hóa đơn.
    $append_coupon_codes_to_discount_row = static function (array $total_rows, $order): array {
        if (empty($total_rows['discount'])) {
            return $total_rows;
        }
        $codes = method_exists($order, 'get_coupon_codes') ? $order->get_coupon_codes() : [];
        if (empty($codes)) {
            return $total_rows;
        }
        $total_rows['discount']['value'] .= ' <small class="oc-invoice-coupon-codes">(' . esc_html(implode(', ', $codes)) . ')</small>';
        return $total_rows;
    };
    add_filter('woocommerce_get_order_item_totals', $append_coupon_codes_to_discount_row, 10, 2);
    $bacs_gateway = null;
    if ($order->get_payment_method() === 'bacs' && WC()->payment_gateways()) {
        $bacs_gateway = WC()->payment_gateways()->payment_gateways()['bacs'] ?? null;
        if ($bacs_gateway instanceof WC_Gateway_BACS) {
            remove_action('woocommerce_email_before_order_table', [$bacs_gateway, 'email_instructions'], 10);
        }
    }
    $has_custom_bacs_notice = function_exists('devvn_email_instructions');
    if ($has_custom_bacs_notice) {
        remove_action('woocommerce_email_before_order_table', 'devvn_email_instructions', 10);
    }
    $content = $invoice->get_content_html();
    if ($has_custom_bacs_notice) {
        add_action('woocommerce_email_before_order_table', 'devvn_email_instructions', 10, 3);
    }
    if ($bacs_gateway instanceof WC_Gateway_BACS) {
        add_action('woocommerce_email_before_order_table', [$bacs_gateway, 'email_instructions'], 10, 3);
    }
    remove_filter('woocommerce_email_additional_content_customer_invoice', $suppress_email_additional_content, PHP_INT_MAX);
    remove_filter('woocommerce_get_order_item_totals', $append_coupon_codes_to_discount_row, 10);
    $content = preg_replace('#<style\b[^>]*>.*?</style>#is', '', $content);
    $content = preg_replace('#<!--\[if.*?\]>.*?<!\[endif\]-->#is', '', $content);
    $content = preg_replace('/\sstyle=(["\']).*?\1/is', '', $content);
    // Bỏ lời chào và lời mời thanh toán mặc định; hóa đơn chỉ hiển thị thông tin đơn.
    $content = preg_replace('#<p\b[^>]*>\s*(?:Xin\s+chào\b|Một\s+đơn\s+hàng\s+đã\s+được\s+tạo\b|Đây\s+là\s+thông\s+tin\s+đơn\s+hàng\b).*?</p>#isu', '', $content);
    $content = preg_replace_callback('#<tfoot\b[^>]*>.*?</tfoot>#is', static function (array $matches): string {
        return preg_replace_callback('#<tr\b([^>]*)>(.*?)</tr>#is', static function (array $row_matches): string {
            $row_text = html_entity_decode(trim(wp_strip_all_tags($row_matches[2])), ENT_QUOTES, get_bloginfo('charset') ?: 'UTF-8');
            if (!preg_match('/(?:\btotal\b|tổng)/iu', $row_text) || preg_match('/subtotal/i', $row_text)) {
                return $row_matches[0];
            }

            if (preg_match('/\sclass=(["\'])(.*?)\1/i', $row_matches[1])) {
                $attrs = preg_replace('/\sclass=(["\'])(.*?)\1/i', ' class=$1$2 oc-invoice-total-row$1', $row_matches[1], 1);
            } else {
                $attrs = $row_matches[1] . ' class="oc-invoice-total-row"';
            }

            return '<tr' . $attrs . '>' . $row_matches[2] . '</tr>';
        }, $matches[0]);
    }, $content);
    $customer_note = trim((string) $order->get_customer_note());
    $note_html = $customer_note === '' ? '' : '<section class="oc-invoice-note"><strong>Ghi chú đơn hàng</strong><div>' . nl2br(esc_html($customer_note)) . '</div></section>';
    $table_css = '<style>.oc-invoice .awdr-you-saved-text{display:none!important}.oc-invoice #body_content table.td,.oc-invoice #body_content table.td td,.oc-invoice #body_content table.td th{border:0!important}.oc-invoice #body_content table.td td,.oc-invoice #body_content table.td th{padding:10px 9px!important;vertical-align:top!important}.oc-invoice #body_content table.td th{background:#eee!important;color:#17212b!important}.oc-invoice tr:last-child td{font-weight:normal!important}.oc-invoice table.td tfoot .woocommerce-Price-amount.amount{font-weight:700!important}.oc-invoice table.td tfoot tr.oc-invoice-total-row .woocommerce-Price-amount.amount{font-size:150%!important;font-weight:700!important}.oc-invoice .wc-payment-qr img,.oc-invoice img.oc-invoice-qr,.oc-invoice img[src*="qrcode.io.vn"],.oc-invoice img[src*="qr.sepay.vn"],.oc-invoice img[src*="vietqr.app"]{width:166.667px!important;max-width:100%!important}</style>';
    $main_class = 'oc-invoice';
    if (order_creator_order_needs_compact_invoice($order)) {
        $main_class .= ' oc-invoice--trade';
        $brand_html = '';
        $note_html = '';
        $additional_html = '';
    }

    return '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Hóa đơn #' . esc_html($number) . '</title><style>'
        . '*{box-sizing:border-box}body{margin:0;background:#fff;color:#1f2933;font:14px/1.5 Arial,sans-serif}.oc-invoice{width:min(760px,100%);margin:0 auto;padding:26px 28px;background:#fff}.oc-invoice .awdr-you-saved-text{display:none!important}.oc-invoice-brand{padding:0 0 16px;margin-bottom:18px;border-bottom:2px solid #17212b}.oc-invoice-brand img{display:block;max-width:180px!important;max-height:72px!important;width:auto!important;height:auto!important;object-fit:contain}.oc-invoice #wrapper,.oc-invoice #template_container,.oc-invoice #template_body,.oc-invoice #body_content,.oc-invoice #body_content_inner{width:100%!important;max-width:none!important;margin:0!important;padding:0!important;background:transparent!important;border:0!important;box-shadow:none!important}.oc-invoice #template_header,.oc-invoice #template_header_image,.oc-invoice #template_footer,.oc-invoice #footer{display:none!important}.oc-invoice table{width:100%!important;border-collapse:collapse!important;margin:16px 0!important;background:#fff!important}.oc-invoice #wrapper td,.oc-invoice #template_container td,.oc-invoice #template_body td,.oc-invoice #body_content td{padding:0!important;border:0!important}.oc-invoice table.td td,.oc-invoice table.td th{padding:10px 9px!important;border:1px solid #d9e0e6!important;vertical-align:top!important}.oc-invoice table.td th{background:#eee!important;color:#17212b!important;border-color:#17212b!important;font-size:12px!important;text-align:left!important}.oc-invoice table.td tr:last-child td{font-weight:700}.oc-invoice p{margin:0 0 12px}.oc-invoice h1,.oc-invoice h2{margin:0 0 12px;color:#17212b}.oc-invoice img{max-width:100%!important;height:auto!important}.oc-invoice .wc-payment-qr{margin:22px auto!important;text-align:center!important}.oc-invoice-note{margin-top:20px;padding:13px 15px;border-left:4px solid #17212b;background:#f3f5f7}.oc-invoice-note strong{display:block;margin-bottom:4px;color:#17212b}.oc-invoice-additional{margin-top:24px;padding-top:14px;border-top:1px solid #d9e0e6;color:#52606d;font-size:12px}.oc-invoice-additional p:last-child{margin-bottom:0}@media print{.oc-invoice{width:100%;padding:0}}</style></head><body><main class="' . esc_attr($main_class) . '">' . $brand_html . $table_css . $content . $note_html . $additional_html . '</main></body></html>';
}

/**
 * Host ảnh QR được phép tải về nhúng vào hóa đơn (danh sách cố định — không tải URL bất kỳ, tránh SSRF).
 * Mẫu link QR đổi được ở cài đặt eim (mặc định qr.sepay.vn).
 */
function order_creator_invoice_qr_hosts(): array
{
    return ['qr.sepay.vn', 'qrcode.io.vn', 'img.vietqr.io', 'api.vietqr.io', 'vietqr.app'];
}

/** URL ảnh có thuộc host QR cho phép không (https + host trong danh sách). */
function order_creator_invoice_qr_host_allowed(string $url): bool
{
    $parts = wp_parse_url($url);
    return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && in_array(strtolower((string) ($parts['host'] ?? '')), order_creator_invoice_qr_hosts(), true);
}

/**
 * Ảnh QR → data URI (cache transient 1 ngày theo md5(url)). Lỗi / quá 300KB / không phải ảnh → ''.
 */
function order_creator_invoice_qr_data_uri(string $url): string
{
    if ($url === '' || !order_creator_invoice_qr_host_allowed($url)) {
        return '';
    }
    $key = 'oc_inv_qr_' . md5($url);
    $cached = get_transient($key);
    if (is_string($cached) && $cached !== '') {
        return $cached;
    }
    $max = 300 * 1024;
    $res = wp_remote_get($url, ['timeout' => 5, 'redirection' => 2, 'limit_response_size' => $max]);
    if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
        return '';
    }
    $type = strtolower(trim(explode(';', (string) wp_remote_retrieve_header($res, 'content-type'))[0]));
    $body = (string) wp_remote_retrieve_body($res);
    if (strpos($type, 'image/') !== 0 || $type === 'image/svg+xml' || $body === '' || strlen($body) >= $max) {
        return '';
    }
    $uri = 'data:' . $type . ';base64,' . base64_encode($body);
    set_transient($key, $uri, DAY_IN_SECONDS);
    return $uri;
}

/**
 * Nhúng ảnh QR của hóa đơn thành data URI — chỉ dùng cho trang xem/chụp hóa đơn (không đổi email / trang cảm ơn).
 *
 * Vì sao: "Xuất JPG / Copy ảnh" (html2canvas, useCORS) tải lại ảnh khác nguồn với crossOrigin. qrcode.io.vn không trả
 * header CORS; qr.sepay.vn chỉ trả khi có Origin và không `Vary: Origin` (bản cache của <img> thường không kèm header)
 * → ảnh bị chặn, html2canvas lặng lẽ bỏ → ảnh hóa đơn mất QR. Data URI thì không còn ảnh khác nguồn.
 * Tải lỗi → giữ src cũ; riêng qr.sepay.vn thêm crossorigin="anonymous" (sepay có CORS khi có Origin).
 * Mọi ảnh QR được gắn class oc-invoice-qr (CSS cũ chọn theo src*=host, data URI không còn host).
 */
function order_creator_invoice_inline_qr_images(string $html): string
{
    $done = 0;
    $out = preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use (&$done): string {
        $tag = $m[0];
        if ($done >= 3 || !preg_match('/\ssrc=(["\'])(.*?)\1/is', $tag, $src)) {
            return $tag;
        }
        $url = html_entity_decode(trim($src[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!order_creator_invoice_qr_host_allowed($url)) {
            return $tag;
        }
        $done++;
        $data = order_creator_invoice_qr_data_uri($url);
        if ($data !== '') {
            $tag = str_replace($src[0], ' src="' . esc_attr($data) . '"', $tag);
            $tag = preg_replace('/\s(?:srcset|crossorigin)(?:=(["\']).*?\1)?(?=[\s>\/])/is', '', $tag);
        } elseif (strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === 'qr.sepay.vn' && !preg_match('/\scrossorigin\b/i', $tag)) {
            $tag = preg_replace('/^<img\b/i', '<img crossorigin="anonymous"', $tag);
        }
        if (preg_match('/\sclass=(["\'])(.*?)\1/is', $tag)) {
            return preg_replace('/\sclass=(["\'])(.*?)\1/is', ' class=$1$2 oc-invoice-qr$1', $tag, 1);
        }
        return preg_replace('/^<img\b/i', '<img class="oc-invoice-qr"', $tag);
    }, $html);
    return is_string($out) ? $out : $html;
}

add_action('wp_ajax_order_creator_invoice_preview', function () {
    if (!check_ajax_referer(ORDER_CREATOR_NONCE, 'nonce', false) || !order_creator_can()) {
        wp_die('Không có quyền.', '', ['response' => 403]);
    }
    $order_id = absint($_GET['order_id'] ?? 0);
    $order    = $order_id ? wc_get_order($order_id) : false;
    if (!$order instanceof WC_Order) {
        wp_die('Không tìm thấy đơn hàng.', '', ['response' => 404]);
    }

    nocache_headers();
    header('Content-Type: text/html; charset=utf-8');
    echo order_creator_invoice_inline_qr_images(order_creator_invoice_html($order)); // QR nhúng → ảnh chụp giữ được QR
    exit;
});

// ================================================================
// ROUTE /tao-don/ — RENDER FULL PAGE
// ================================================================

/** Segment đầu tiên của URL (vd: /tao-don/abc → 'tao-don'). */
function order_creator_first_segment(): string
{
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $path = trim($path, '/');
    if ($path === '') {
        return '';
    }
    $segments = explode('/', $path);
    return $segments[0];
}

function order_creator_is_route(): bool
{
    if (is_admin()) {
        return false;
    }
    return order_creator_first_segment() === ORDER_CREATOR_ROUTE;
}

add_action('template_redirect', function () {
    if (!order_creator_is_route()) {
        return;
    }
    if (!is_user_logged_in()) {
        auth_redirect();
        exit;
    }
    if (!order_creator_can()) {
        wp_die('Bạn không có quyền truy cập trang này.', 'Không có quyền', ['response' => 403]);
    }

    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    send_frame_options_header();
    add_filter('show_admin_bar', '__return_false'); // ẩn thanh admin trên trang tạo đơn
    status_header(200);
    nocache_headers();
    order_creator_render_page();
    exit;
}, 5);

/** Chuyển hướng trang plugin Phone Orders (admin) sang trang Tạo đơn của theme. */
add_action('admin_init', function () {
    if (wp_doing_ajax() || ($_GET['page'] ?? '') !== 'phone-orders-for-woocommerce') {
        return;
    }
    if (!order_creator_can()) {
        return;
    }
    $args = isset($_GET['order_id']) && absint($_GET['order_id']) > 0 ? ['order_id' => absint($_GET['order_id'])] : [];
    wp_safe_redirect(add_query_arg($args, home_url('/' . ORDER_CREATOR_ROUTE . '/')));
    exit;
});

function order_creator_assets_uri(string $file): string
{
    // Suy URL từ vị trí thật của file để không phụ thuộc đường dẫn cứng.
    $relative = ltrim(str_replace(get_stylesheet_directory(), '', __DIR__), '/');
    return get_stylesheet_directory_uri() . '/' . $relative . '/assets/' . $file;
}

function order_creator_assets_path(string $file): string
{
    return __DIR__ . '/assets/' . $file;
}

/** Shipping methods enabled in WooCommerce Shipping Zones, for the selector UI. */
function order_creator_configured_shipping_methods(): array
{
    if (!class_exists('WC_Shipping_Zones')) {
        return [];
    }

    $zones = WC_Shipping_Zones::get_zones();
    $zones[] = ['zone_name' => __('Locations not covered by your other zones', 'woocommerce'), 'shipping_methods' => WC_Shipping_Zones::get_zone(0)->get_shipping_methods(true)];
    $methods = [];
    foreach ($zones as $zone) {
        foreach ((array) ($zone['shipping_methods'] ?? []) as $method) {
            if (!$method instanceof WC_Shipping_Method || $method->enabled !== 'yes') {
                continue;
            }
            $id = $method->get_rate_id();
            if (isset($methods[$id])) {
                continue;
            }
            $methods[$id] = [
                'id'    => $id,
                'label' => $method->get_title(),
                'zone'  => (string) ($zone['zone_name'] ?? ''),
            ];
        }
    }

    return array_values($methods);
}

/** Cấu hình truyền sang JS. */
function order_creator_js_config(): array
{
    require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';

    $gateways = [];
    if (WC()->payment_gateways()) {
        foreach (WC()->payment_gateways()->payment_gateways() as $id => $gateway) {
            if ($gateway->enabled === 'yes') {
                $gateways[] = ['id' => $id, 'title' => $gateway->get_title()];
            }
        }
    }

    $statuses = [];
    foreach (wc_get_order_statuses() as $key => $label) {
        $statuses[] = ['key' => str_replace('wc-', '', $key), 'label' => $label];
    }

    $roles = [];
    foreach (wp_roles()->get_names() as $role_key => $role_name) {
        $roles[] = ['value' => $role_key, 'label' => translate_user_role($role_name)];
    }

    $settings = order_creator_get_settings();
    $default_products = [];
    foreach ($settings['default_products'] as $pid) {
        $product = wc_get_product($pid);
        if ($product instanceof WC_Product) {
            $default_products[] = order_creator_format_product($product);
        }
    }
    $settings_for_js = [
        'show_image_stock'  => (bool) $settings['show_image_stock'],
        'group_hidden_last' => (bool) $settings['group_hidden_last'],
        'hide_manual_price' => (bool) $settings['hide_manual_price'],
        'hide_line_discount' => (bool) $settings['hide_line_discount'],
        'customer_fields'   => $settings['customer_fields'],
        'customer_info_fields' => $settings['customer_info_fields'],
        'order_fields'      => $settings['order_fields'],
        'default_products'  => $default_products,
        'default_product_ids' => $settings['default_products'],
    ];

    return [
        'isAdmin'          => current_user_can('manage_options'),
        'roles'            => $roles,
        'customerFieldDefs' => order_creator_customer_field_defs(),
        'customerCustomFieldDefs' => order_creator_customer_custom_field_defs(),
        'customerInfoFieldDefs' => order_creator_customer_info_field_defs(),
        'orderFieldDefs'    => order_creator_order_field_defs(),
        'settings'         => $settings_for_js,
        'ajaxUrl'      => wp_make_link_relative(admin_url('admin-ajax.php')),
        'nonce'        => wp_create_nonce(ORDER_CREATOR_NONCE),
        'confirmNonce' => wp_create_nonce('confirm_order_payment_nonce'),
        'gateways'     => $gateways,
        'statuses'     => $statuses,
        'shippingMethods' => order_creator_configured_shipping_methods(),
        'bankAccounts' => apply_filters('order_creator_bank_accounts', hithean_payment_bank_accounts()),
        'currencySymbol' => html_entity_decode(get_woocommerce_currency_symbol()),
        'editOrderId'    => isset($_GET['order_id']) ? absint($_GET['order_id']) : 0,
        'html2canvasUrl' => order_creator_assets_uri('vendor/html2canvas.min.js') . '?ver=1.4.1', // đóng gói trong repo (assets/vendor/VERSIONS.txt); create-order.js nạp khi mở popup hóa đơn
        'aiOrderEnabled' => theme_ai_feature_enabled('order_creator_ai_create_order'),
    ];
}

function order_creator_render_page(): void
{
    wp_enqueue_style('dashicons');
    // Font chữ của website (Be Vietnam + Oswald) — đúng URL storefront nên dùng lại cache trình duyệt.
    foreach (['theanmarket_enqueue_brand_fonts', 'hithean_enqueue_consolidated_fonts'] as $font_fn) {
        if (function_exists($font_fn)) { $font_fn(); break; }
    }
    $css_ver = file_exists(order_creator_assets_path('create-order.css')) ? filemtime(order_creator_assets_path('create-order.css')) : '1';
    $js_ver  = file_exists(order_creator_assets_path('create-order.js')) ? filemtime(order_creator_assets_path('create-order.js')) : '1';
    $config  = wp_json_encode(order_creator_js_config(), JSON_UNESCAPED_UNICODE);
    ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tạo đơn hàng</title>
    <?php if (($_GET['thean_order_embed'] ?? '') === '1') { wp_print_styles(); wp_print_head_scripts(); } else { wp_head(); } ?>
    <link rel="stylesheet" href="<?php echo esc_url(order_creator_assets_uri('create-order.css')); ?>?ver=<?php echo esc_attr($css_ver); ?>">
</head>
<body class="order-creator-body<?php echo ($_GET['thean_order_embed'] ?? '') === '1' ? ' oc-embed' : ''; ?>">
<?php if (($_GET['thean_order_embed'] ?? '') !== '1') wp_body_open(); ?>
<div class="oc-app" id="oc-app">
    <?php
    $oc_logo_id  = get_theme_mod('custom_logo');
    $oc_logo_url = $oc_logo_id ? wp_get_attachment_image_url($oc_logo_id, 'full') : (string) get_option('woocommerce_email_header_image');
    ?>
    <header class="oc-topbar">
        <div class="oc-topbar__left">
            <div class="oc-topbar__title">
                <?php if ($oc_logo_url) : ?><img class="oc-logo" src="<?php echo esc_url($oc_logo_url); ?>" alt="<?php echo esc_attr(get_bloginfo('name')); ?>"><?php endif; ?>
                <h1>Tạo đơn hàng</h1>
            </div>
            <nav class="oc-tabs">
                <button type="button" class="oc-tab is-active" data-tab="create">Tạo đơn</button>
                <?php if (current_user_can('manage_options')) : ?>
                    <button type="button" class="oc-tab" data-tab="settings">Tùy chỉnh</button>
                <?php endif; ?>
                <a class="oc-tab" href="https://tinhthanhpho.com/convert" target="_blank" rel="noopener">Tra địa chỉ ↗</a>
                <button type="button" class="oc-tab" data-tab="hdsd">HDSD</button>
            </nav>
        </div>
    </header>

    <div class="oc-pane" id="oc-pane-create">
    <?php
    require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';
    $oc_ai_order = theme_ai_feature_enabled('order_creator_ai_create_order');
    ?>
    <!-- Hàng công cụ: chế độ tạo đơn + tìm đơn cũ để sửa / copy (tách khỏi luồng lên đơn) -->
    <div class="oc-toolbar">
        <?php if ($oc_ai_order) : ?>
        <div class="oc-mode-switch" id="oc-mode-switch" role="group" aria-label="Chế độ tạo đơn">
            <button type="button" class="oc-mode-btn is-active" data-mode="manual" aria-pressed="true">Thủ công</button>
            <button type="button" class="oc-mode-btn" data-mode="ai" aria-pressed="false">✨ AI tạo đơn</button>
        </div>
        <?php endif; ?>
        <div class="oc-order-search" id="oc-section-orders">
            <input type="text" id="oc-order-search" placeholder="🔍 Tìm đơn để sửa / copy: mã đơn, tên, SĐT, email… · /10 /20 = đơn gần nhất" aria-label="Tìm đơn">
            <div class="oc-search-results" id="oc-order-results" hidden></div>
        </div>
    </div>

    <!-- Kết quả sau khi tạo đơn — đặt đầu trang để thấy ngay -->
    <div class="oc-result" id="oc-result" hidden></div>

    <?php if ($oc_ai_order) : ?>

    <section class="oc-ai-order" id="oc-ai-order" hidden>
        <div class="oc-card oc-ai-input">
            <div class="oc-card-head">
                <h2 id="oc-ai-input-title">✨ AI tạo đơn</h2>
                <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-ai-edit-open" data-ai-edit="all">Chỉnh đơn</button>
            </div>
            <details class="oc-ai-source" id="oc-ai-source" hidden>
                <summary>Nội dung đã dùng để lên đơn</summary>
                <pre id="oc-ai-source-text"></pre>
            </details>
            <label for="oc-ai-text" id="oc-ai-text-label">Dán tin nhắn / comment đặt hàng của khách — hoặc dán (Ctrl+V) / chọn ảnh chụp màn hình (tối đa 4 ảnh)</label>
            <textarea id="oc-ai-text" rows="5" placeholder="VD: Chị Hằng 0912345678, 25 Lê Lợi, P. Bến Nghé, TP.HCM. Lấy 2 hộp SKU ABC-01 + 1 chai dầu gội 500ml, có mã LW-XXXX, chuyển khoản."></textarea>
            <div class="oc-ai-thumbs" id="oc-ai-thumbs" hidden></div>
            <label class="oc-ai-convert-option" for="oc-ai-convert-address">
                <input type="checkbox" id="oc-ai-convert-address" checked>
                <span>
                    <strong>Chuyển địa chỉ cũ sang địa chỉ hành chính 2026 <button type="button" class="oc-help-btn" aria-expanded="false" aria-label="Giải thích" title="Giải thích">?</button></strong>
                    <small>Quy đổi địa chỉ trước sáp nhập năm 2025 sang Tỉnh/Thành → Phường/Xã hiện hành (Gemini dùng Google Search hỗ trợ).</small>
                </span>
            </label>
            <div class="oc-inline">
                <input type="file" id="oc-ai-images" accept="image/jpeg,image/png,image/webp,image/gif" multiple>
                <button type="button" class="oc-btn oc-btn--ghost" id="oc-ai-rerun" hidden>Bóc tách lại từ đầu</button>
                <button type="button" class="oc-btn oc-btn--primary" id="oc-ai-run">Bóc tách &amp; lên đơn</button>
            </div>
            <div class="oc-muted" id="oc-ai-status" aria-live="polite"></div>
        </div>

        <div class="oc-card oc-ai-review" id="oc-ai-review" hidden>
            <h2>Kiểm tra đơn trước khi tạo</h2>
            <div class="oc-ai-block">
                <h3 class="oc-subhead">Khách hàng</h3>
                <div id="oc-ai-customer"></div>
            </div>
            <div class="oc-ai-block">
                <h3 class="oc-subhead">Sản phẩm</h3>
                <div id="oc-ai-items"><div id="oc-ai-pending"></div><div id="oc-ai-lines"></div></div>
                <div class="oc-field oc-ai-add">
                    <input type="text" id="oc-ai-product-search" placeholder="Thêm sản phẩm: tên hoặc SKU...">
                    <div class="oc-search-results" id="oc-ai-product-results" hidden></div>
                </div>
            </div>
            <div class="oc-ai-block">
                <h3 class="oc-subhead">Mã ưu đãi</h3>
                <ul class="oc-chips" id="oc-ai-coupon-list"></ul>
                <div class="oc-inline">
                    <input type="text" id="oc-ai-coupon-input" placeholder="Nhập mã ưu đãi...">
                    <button type="button" class="oc-btn oc-btn--ghost" id="oc-ai-coupon-add">Áp dụng</button>
                </div>
                <div class="oc-customer-coupons" id="oc-ai-customer-coupons" hidden></div>
            </div>
            <div class="oc-ai-block oc-form-grid">
                <div><label for="oc-ai-payment">Thanh toán</label><select id="oc-ai-payment" data-sync="oc-payment"></select></div>
                <div><label for="oc-ai-order-status">Trạng thái</label><select id="oc-ai-order-status" data-sync="oc-status"></select></div>
                <div class="oc-form-span"><label for="oc-ai-customer-note">Ghi chú khách (hiện trên đơn)</label><textarea id="oc-ai-customer-note" rows="2" data-sync="oc-customer-note"></textarea></div>
                <div class="oc-form-span"><label for="oc-ai-internal-note">Ghi chú nội bộ</label><textarea id="oc-ai-internal-note" rows="2" data-sync="oc-internal-note"></textarea></div>
            </div>
            <div class="oc-ai-totals">
                <div class="oc-total-row"><span>Tạm tính</span><b data-total="subtotal">0</b></div>
                <div class="oc-total-row"><span>Giảm giá</span><b data-total="discount_total">0</b></div>
                <div class="oc-total-row"><span>Phí</span><b data-total="fee_total">0</b></div>
                <div class="oc-total-row"><span>Vận chuyển</span><b data-total="shipping_total">0</b></div>
                <div class="oc-total-row oc-total-row--grand"><span>Tổng đơn</span><b data-total="total">0</b></div>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <nav class="oc-section-nav" id="oc-section-nav" aria-label="Các bước lên đơn">
        <?php if ($oc_logo_url) : ?><img class="oc-section-nav__logo" src="<?php echo esc_url($oc_logo_url); ?>" alt="<?php echo esc_attr(get_bloginfo('name')); ?>"><?php endif; ?>
        <a href="#oc-section-customer" data-jump="oc-section-customer" data-step="customer" class="is-active"><span class="oc-step-dot">1</span>Khách hàng</a>
        <a href="#oc-section-cart" data-jump="oc-section-cart" data-step="cart"><span class="oc-step-dot">2</span>Sản phẩm</a>
        <a href="#oc-section-promo" data-jump="oc-section-promo" data-step="promo"><span class="oc-step-dot">3</span>Ưu đãi &amp; phí</a>
        <a href="#oc-section-shipping" data-jump="oc-section-shipping" data-step="shipping"><span class="oc-step-dot">4</span>Vận chuyển</a>
        <a href="#oc-section-notes" data-jump="oc-section-notes" data-step="summary"><span class="oc-step-dot">5</span>Chốt đơn</a>
    </nav>
    <div class="oc-grid">
        <main class="oc-main">
            <!-- ① Khách hàng + địa chỉ -->
            <section class="oc-card oc-step" id="oc-section-customer" data-step="customer">
                <div class="oc-card-head">
                    <h2><span class="oc-step-dot">1</span>Khách hàng</h2>
                    <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-customer-new-toggle">Khách hàng mới</button>
                </div>
                <div class="oc-field oc-search-field">
                    <input type="text" id="oc-customer-search" placeholder="Tìm khách: SĐT / Email / #ID / Tên..." aria-label="Tìm khách hàng">
                    <div class="oc-search-results" id="oc-customer-results" hidden></div>
                </div>
                <div class="oc-customer-box">
                    <div class="oc-customer-card" id="oc-customer-card" hidden></div>
                    <div class="oc-customer-actions">
                        <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-customer-edit" hidden>Chỉnh thông tin khách</button>
                        <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-customer-history" hidden>Lịch sử đặt hàng</button>
                        <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-customer-products" hidden>Sản phẩm đã đặt</button>
                    </div>
                </div>

                <h3 class="oc-subhead">Địa chỉ đặt hàng</h3>
                <?php require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php'; ?>
                <div class="oc-addr-grid">
                    <div><label for="oc-bill-name">Họ tên</label><input type="text" id="oc-bill-name" placeholder="Họ tên"></div>
                    <div><label for="oc-bill-phone">SĐT</label><input type="text" id="oc-bill-phone" placeholder="SĐT"></div>
                    <div><label for="oc-bill-email">Email</label><input type="text" id="oc-bill-email" placeholder="Email"></div>
                    <div><label for="oc-bill-address">Địa chỉ</label><input type="text" id="oc-bill-address" placeholder="Số nhà, đường/thôn xóm"></div>
                    <div><label for="oc-bill-state">Tỉnh/Thành</label>
                        <select id="oc-bill-state">
                            <option value="">— Tỉnh/Thành —</option>
                            <?php foreach (theme_vn_address_provinces() as $vn_matp => $vn_province) : ?>
                                <option value="<?php echo esc_attr($vn_matp); ?>"><?php echo esc_html($vn_province); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div><label for="oc-bill-city">Phường/Xã</label>
                        <select id="oc-bill-city">
                            <option value="">— Chọn Tỉnh/Thành trước —</option>
                        </select>
                    </div>
                </div>
                <div class="oc-customer-info" id="oc-customer-info" hidden></div>
                <div class="oc-field oc-check oc-addr-opts">
                    <label><input type="checkbox" id="oc-save-customer-addresses"> Lưu địa chỉ này vào thông tin mặc định của khách</label>
                    <button type="button" class="oc-btn oc-btn--primary" id="oc-save-customer-addresses-confirm" hidden>Xác nhận lưu địa chỉ</button>
                    <small class="oc-muted" id="oc-save-customer-addresses-status" aria-live="polite"></small>
                    <label><input type="checkbox" id="oc-ship-diff"> Giao đến địa chỉ khác?</label>
                </div>
                <div id="oc-ship-fields" hidden>
                    <h3 class="oc-subhead">Địa chỉ giao hàng</h3>
                    <div class="oc-inline">
                        <input type="text" id="oc-ship-load-order" placeholder="Mã đơn để tải địa chỉ giao">
                        <button type="button" class="oc-btn oc-btn--ghost" id="oc-ship-load-btn">Tải địa chỉ từ đơn</button>
                    </div>
                    <small class="oc-muted" id="oc-ship-load-status" aria-live="polite"></small>
                    <div class="oc-addr-grid">
                        <div><label for="oc-ship-name">Họ tên người nhận</label><input type="text" id="oc-ship-name" placeholder="Họ tên người nhận"></div>
                        <div><label for="oc-ship-phone">SĐT</label><input type="text" id="oc-ship-phone" placeholder="SĐT"></div>
                        <div class="oc-form-span"><label for="oc-ship-address">Địa chỉ</label><input type="text" id="oc-ship-address" placeholder="Số nhà, đường/thôn xóm"></div>
                        <div><label for="oc-ship-state">Tỉnh/Thành</label>
                            <select id="oc-ship-state">
                                <option value="">— Tỉnh/Thành —</option>
                                <?php foreach (theme_vn_address_provinces() as $vn_matp => $vn_province) : ?>
                                    <option value="<?php echo esc_attr($vn_matp); ?>"><?php echo esc_html($vn_province); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div><label for="oc-ship-city">Phường/Xã</label>
                            <select id="oc-ship-city">
                                <option value="">— Chọn Tỉnh/Thành trước —</option>
                            </select>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ② Sản phẩm -->
            <section class="oc-card oc-step" id="oc-section-cart" data-step="cart">
                <div class="oc-card-head">
                    <h2><span class="oc-step-dot">2</span>Sản phẩm</h2>
                    <button type="button" class="oc-btn oc-btn--ghost oc-btn--sm" id="oc-clear-cart">Xóa giỏ hàng</button>
                </div>
                <div class="oc-field oc-search-field">
                    <input type="text" id="oc-product-search" placeholder="Tìm sản phẩm: tên hoặc SKU..." aria-label="Tìm sản phẩm">
                    <div class="oc-search-results" id="oc-product-results" hidden></div>
                </div>

                <div class="oc-lines-wrap">
                <table class="oc-lines" id="oc-lines">
                    <thead>
                        <tr>
                            <th>Sản phẩm</th>
                            <th class="oc-col-num">Đơn giá (CS)</th>
                            <th class="oc-col-num">Giá sửa</th>
                            <th class="oc-col-num">Giảm/SP</th>
                            <th class="oc-col-num">SL</th>
                            <th class="oc-col-num">Thành tiền</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="oc-lines-body">
                        <tr class="oc-empty"><td colspan="7">Chưa có sản phẩm.</td></tr>
                    </tbody>
                </table>
                </div>
            </section>

            <!-- ③ Ưu đãi & phí -->
            <section class="oc-card oc-step oc-adjustments" id="oc-section-promo" data-step="promo">
                <div class="oc-card-head">
                    <h2><span class="oc-step-dot">3</span>Ưu đãi &amp; phí</h2>
                </div>
                <div class="oc-field">
                    <label for="oc-coupon-input">Mã ưu đãi (coupon)</label>
                    <div class="oc-inline">
                        <div class="oc-coupon-search">
                            <input type="text" id="oc-coupon-input" placeholder="Tìm theo mã hoặc mô tả (≥2 ký tự)...">
                            <div class="oc-search-results oc-coupon-results" id="oc-coupon-results" hidden></div>
                        </div>
                        <button type="button" class="oc-btn oc-btn--ghost" id="oc-coupon-add">Áp dụng</button>
                        <a class="oc-btn oc-btn--ghost" id="oc-coupon-create" href="<?php echo esc_url(admin_url('post-new.php?post_type=shop_coupon')); ?>" target="_blank" rel="noopener">Tạo mã ưu đãi</a>
                    </div>
                    <ul class="oc-chips" id="oc-coupon-list"></ul>
                    <div class="oc-customer-coupons" id="oc-customer-coupons" hidden></div>
                </div>

                <div class="oc-field">
                    <label for="oc-fee-name">Phí / giảm giá thủ công</label>
                    <div class="oc-inline oc-fee-row">
                        <input type="text" id="oc-fee-name" placeholder="Tên (vd: Phụ phí đóng gói, Giảm giá)">
                        <input type="number" id="oc-fee-amount" step="1000" placeholder="Số tiền (âm = giảm)">
                        <button type="button" class="oc-btn oc-btn--ghost" id="oc-fee-add">Thêm</button>
                    </div>
                    <ul class="oc-chips" id="oc-fee-list"></ul>
                </div>
            </section>

            <!-- ④ Vận chuyển -->
            <section class="oc-card oc-step" id="oc-section-shipping" data-step="shipping">
                <div class="oc-card-head">
                    <h2><span class="oc-step-dot">4</span>Vận chuyển</h2>
                </div>
                <div class="oc-addr-grid">
                    <div>
                        <label for="oc-shipping-method">Phương thức vận chuyển</label>
                        <select id="oc-shipping-method"><option value="">— Tính lại để xem —</option></select>
                    </div>
                    <div>
                        <label for="oc-shipping-cost">Phí ship điều chỉnh</label>
                        <input type="number" id="oc-shipping-cost" min="0" step="1000" placeholder="Để trống = phí WooCommerce">
                    </div>
                    <div>
                        <label for="oc-shipping-title-choice">Tên hiển thị có sẵn</label>
                        <select id="oc-shipping-title-choice">
                            <option value="">— Theo WooCommerce / tên tùy chỉnh —</option>
                            <option value="Miễn phí vận chuyển">Miễn phí vận chuyển</option>
                            <option value="Giao nhanh Ahamove/Grab">Giao nhanh Ahamove/Grab</option>
                        </select>
                    </div>
                    <div>
                        <label for="oc-shipping-title">Hoặc tên tùy chỉnh</label>
                        <input type="text" id="oc-shipping-title" placeholder="Tên hiển thị trên đơn hàng">
                    </div>
                </div>
            </section>

            <?php $order_fields = order_creator_order_field_defs(); $enabled_order_fields = array_flip(order_creator_get_settings()['order_fields']); ?>
            <section class="oc-card oc-order-handling" id="oc-order-handling"<?php echo $enabled_order_fields ? '' : ' hidden'; ?>>
                <h2>Xử lý đơn</h2>
                <div class="oc-addr-grid">
                <?php foreach ($order_fields as $key => $field) : if (!isset($enabled_order_fields[$key])) { continue; } ?>
                    <div class="oc-field<?php echo $field['type'] === 'checkboxes' ? ' oc-form-span' : ''; ?>" data-order-field="<?php echo esc_attr($key); ?>">
                        <label><?php echo esc_html($field['label']); ?></label>
                        <?php if ($field['type'] === 'checkboxes') : ?>
                            <div class="oc-check-grid" id="oc-order-<?php echo esc_attr($key); ?>">
                                <?php foreach ($field['options'] as $value => $label) : ?><label><input type="checkbox" value="<?php echo esc_attr($value); ?>"> <?php echo esc_html($label); ?></label><?php endforeach; ?>
                            </div>
                        <?php else : ?>
                            <select id="oc-order-<?php echo esc_attr($key); ?>"<?php echo $field['type'] === 'multi_select' ? ' multiple' : ''; ?>>
                                <?php if ($field['type'] !== 'multi_select') : ?><option value="">— Chưa chọn —</option><?php endif; ?>
                                <?php foreach ($field['options'] as $option) : ?><option value="<?php echo esc_attr($option); ?>"><?php echo esc_html($option); ?></option><?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
            </section>
        </main>

        <!-- ⑤ Chốt đơn — cột phải sticky: tổng luôn nhìn thấy -->
        <aside class="oc-side">
            <section class="oc-card oc-step" id="oc-section-notes" data-step="summary">
                <div class="oc-card-head">
                    <h2><span class="oc-step-dot">5</span>Chốt đơn</h2>
                </div>
                <div class="oc-totals" id="oc-totals">
                    <div class="oc-total-row"><span>Tạm tính</span><b data-total="subtotal">0</b></div>
                    <div class="oc-total-row"><span>Giảm giá</span><b data-total="discount_total">0</b></div>
                    <div class="oc-total-row"><span>Phí</span><b data-total="fee_total">0</b></div>
                    <div class="oc-total-row"><span>Vận chuyển</span><b data-total="shipping_total">0</b></div>
                    <div class="oc-total-row"><span>Thuế</span><b data-total="tax_total">0</b></div>
                    <div class="oc-total-row oc-total-row--grand"><span>Tổng đơn</span><b data-total="total">0</b></div>
                </div>
                <div class="oc-addr-grid oc-summary-fields">
                    <div><label for="oc-status">Trạng thái</label><select id="oc-status"></select></div>
                    <div><label for="oc-payment">Thanh toán</label><select id="oc-payment"></select></div>
                    <div class="oc-form-span"><label for="oc-order-date">Ngày đặt</label><input type="datetime-local" id="oc-order-date" value="<?php echo esc_attr(current_time('Y-m-d\TH:i')); ?>"></div>
                    <div class="oc-form-span"><label for="oc-customer-note">Ghi chú khách (hiện trên đơn)</label><textarea id="oc-customer-note" rows="2"></textarea></div>
                    <div class="oc-form-span"><label for="oc-internal-note">Ghi chú nội bộ</label><textarea id="oc-internal-note" rows="2"></textarea></div>
                    <div class="oc-form-span oc-check"><label><input type="checkbox" id="oc-suppress-email" checked> Không gửi email khi tạo đơn</label></div>
                </div>
            </section>
        </aside>
    </div>

    <?php if ($oc_ai_order) : ?>
    <div class="oc-modal" id="oc-ai-edit-modal" hidden>
        <div class="oc-modal__backdrop" data-oc-close></div>
        <div class="oc-modal__dialog oc-modal__dialog--editor" role="dialog" aria-modal="true" aria-labelledby="oc-ai-edit-title">
            <button type="button" class="oc-modal__close" data-oc-close aria-label="Đóng">&times;</button>
            <h2 id="oc-ai-edit-title">Chỉnh đơn</h2>
            <p class="oc-muted">Thay đổi được áp dụng vào đơn đang soạn. Đóng popup để tiếp tục kiểm tra đơn bằng AI.</p>
            <div id="oc-ai-edit-body"></div>
            <div class="oc-modal__actions"><button type="button" class="oc-btn oc-btn--primary" data-oc-close>Xong — kiểm tra đơn</button></div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Thanh nút thao tác (sticky) — hiển thị theo chế độ: create / edit / result -->
    <div class="oc-actionbar mode-create" id="oc-create-actions">
        <div class="oc-actionbar__sum">
            <span>Tổng đơn <b data-total="total">0</b></span>
            <span class="oc-actionbar__missing" id="oc-flow-missing" aria-live="polite" hidden></span>
        </div>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-cancel-edit" data-act="cancel">Hủy chỉnh sửa</button>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-recalc" data-act="recalc">Tính lại</button>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-copy-order" data-act="copy">Copy</button>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-draft" data-act="draft">Lưu nháp</button>
        <button type="button" class="oc-btn oc-btn--primary" id="oc-create" data-act="create">Tạo đơn</button>
        <button type="button" class="oc-btn oc-btn--primary" id="oc-customer-confirmed" data-act="customer-confirm" hidden>Khách đã xác nhận</button>
        <button type="button" class="oc-btn oc-btn--primary" id="oc-open-pay" data-act="pay">Xác nhận thanh toán</button>
        <a class="oc-btn oc-btn--ghost" id="oc-view-order" data-act="view" target="_blank" rel="noopener" href="#">Xem đơn</a>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-view-invoice" data-act="invoice">Xem hóa đơn</button>
        <a class="oc-btn oc-btn--ghost" id="oc-print-pxk" data-act="print" target="_blank" rel="noopener" href="#">In phiếu xuất kho</a>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-edit-inline" data-act="edit">Chỉnh sửa</button>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-new-order" data-act="new">Tạo đơn mới</button>
        <button type="button" class="oc-btn oc-btn--ghost" id="oc-more-btn" aria-haspopup="dialog">⋯ Khác</button>
    </div>
    </div><!-- /oc-pane-create -->

    <?php if (current_user_can('manage_options')) : ?>
    <div class="oc-pane" id="oc-pane-settings" hidden>
        <div class="oc-card">
            <h2>Sản phẩm mặc định (hiện khi bấm vào ô Tìm sản phẩm)</h2>
            <input type="text" id="oc-set-product-search" placeholder="Tìm sản phẩm để thêm...">
            <div class="oc-search-results" id="oc-set-product-results" hidden></div>
            <ul class="oc-chips" id="oc-set-default-products"></ul>
        </div>

        <div class="oc-card">
            <h2>Kết quả tìm kiếm</h2>
            <div class="oc-field oc-check"><label><input type="checkbox" id="oc-set-image-stock"> Hiện ảnh sản phẩm + tồn kho trong kết quả</label></div>
            <div class="oc-field oc-check"><label><input type="checkbox" id="oc-set-hidden-last"> Đưa sản phẩm ẩn/riêng tư xuống cuối (nhóm riêng)</label></div>
            <div class="oc-field oc-check"><label><input type="checkbox" id="oc-set-hide-manual-price"> Ẩn Giá sửa</label></div>
            <div class="oc-field oc-check"><label><input type="checkbox" id="oc-set-hide-line-discount"> Ẩn Giảm/SP</label></div>
        </div>

        <div class="oc-card">
            <h2>Trường hiển thị trong popup Khách hàng</h2>
            <div class="oc-check-grid" id="oc-set-customer-fields"></div>
        </div>
        <div class="oc-card">
            <h2>Trường hiển thị trong Thông tin khách hàng</h2>
            <div class="oc-check-grid" id="oc-set-customer-info-fields"></div>
        </div>
        <div class="oc-card">
            <h2>Trường xử lý đơn</h2>
            <p class="oc-muted">Chọn các field hiển thị phía trên bảng tổng. Danh sách field được khai báo tập trung để có thể mở rộng an toàn.</p>
            <div class="oc-check-grid" id="oc-set-order-fields"></div>
        </div>

        <div class="oc-settings-actions">
            <button type="button" class="oc-btn oc-btn--primary" id="oc-set-save">Lưu cài đặt</button>
            <span class="oc-muted" id="oc-set-status"></span>
        </div>
    </div>
    <?php endif; ?>

<div class="oc-pane oc-hdsd" id="oc-pane-hdsd" hidden>
        <div class="oc-card">
            <h2>📋 Quy trình đăng đơn chuẩn</h2>
            <p class="oc-muted">Trang xếp theo đúng thứ tự các bước ①–⑤. Menu bước bám đầu trang, bước nào đủ thông tin sẽ hiện ✓; thanh nút dưới cùng luôn hiện <em>Tổng đơn</em> và các mục bắt buộc còn thiếu.</p>
            <ol>
                <li><strong>① Khách hàng</strong> — tìm theo SĐT / email / tên. Khách chưa có trong hệ thống → bấm <em>Khách hàng mới</em>. Kiểm tra <em>Địa chỉ đặt hàng</em> (tự điền theo hồ sơ khách); giao nơi khác → tick <em>Giao đến địa chỉ khác?</em>.</li>
                <li><strong>② Sản phẩm</strong> — gõ tên hoặc SKU vào ô tìm, chỉnh số lượng / giá nếu cần.</li>
                <li><strong>③ Ưu đãi &amp; phí</strong> — tìm mã theo mã hoặc mô tả rồi bấm <em>Áp dụng</em>; thêm phí phát sinh (Enter để thêm nhanh).</li>
                <li><strong>④ Vận chuyển</strong> — chọn phương thức, sửa phí ship hoặc tên hiển thị nếu cần.</li>
                <li><strong>⑤ Chốt đơn</strong> (cột phải) — đối chiếu bảng tổng, chọn Trạng thái + Thanh toán, ghi chú, rồi bấm <em>Tạo đơn</em> (hoặc <em>Lưu nháp</em> nếu khách chưa chốt). Thiếu thông tin khách thì hệ thống hỏi lại trước khi tạo.</li>
                <li><strong>Sửa / copy đơn cũ</strong> — dùng ô <em>🔍 Tìm đơn</em> ở đầu trang, cạnh nút chọn chế độ.</li>
            </ol>
        </div>

        <div class="oc-card">
            <h2>👤 Khách hàng</h2>
            <ul>
                <li><strong>Tìm khách:</strong> nhập SĐT / email / #ID / tên. Chọn đúng khách để đơn được gắn vào tài khoản và tích lũy lịch sử mua.</li>
                <li><strong>Lịch sử đặt hàng / Sản phẩm đã đặt:</strong> xem nhanh các đơn cũ và món khách hay mua — dùng để tư vấn và đối chiếu.</li>
                <li><strong>Khách hàng mới:</strong> tối thiểu cần <strong>Tên + SĐT hợp lệ</strong> (hoặc email). Không có email → hệ thống tự tạo email từ SĐT.</li>
                <li><strong>Nạp thông tin khách từ đơn:</strong> trong popup, nhập số đơn cũ rồi bấm <em>Nạp</em> — dùng khi khách từng mua nhưng chưa có tài khoản.</li>
                <li><strong>Chỉnh thông tin khách:</strong> chọn khách xong sẽ hiện nút chỉnh sửa — cập nhật hồ sơ trước khi tạo đơn nếu khách đổi SĐT/địa chỉ.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>✨ Nhập khách hàng bằng AI</h2>
            <ol>
                <li>Trong popup <em>Khách hàng mới</em>, bấm <em>✨ Nhập khách hàng bằng AI</em>.</li>
                <li>Dán tin nhắn / comment của khách vào ô nhập, <strong>hoặc</strong> dán ảnh chụp màn hình bằng <kbd>Ctrl+V</kbd> / chọn file ảnh (JPG/PNG/WebP/GIF, tối đa 5MB). Có thể kết hợp cả text lẫn ảnh.</li>
                <li>Tùy chọn <em>Chuyển địa chỉ cũ sang địa chỉ hành chính 2026</em> được tích mặc định. Khi dùng Gemini, hệ thống bật Google Search để tìm ánh xạ cũ → mới; bỏ tích nếu cần giữ nguyên địa chỉ trước sáp nhập năm 2025.</li>
                <li>Bấm <em>Bóc tách &amp; điền</em> — AI tự điền Tên, Họ, SĐT, email và địa chỉ vào form.</li>
                <li><strong>Luôn kiểm tra lại từng trường trước khi bấm Lưu khách hàng</strong> — AI chỉ hỗ trợ điền, không tự lưu.</li>
            </ol>
            <ul>
                <li>⚠️ Báo <em>"Không khớp danh mục"</em>: tên tỉnh / phường AI đọc được không trùng danh mục mới → tự chọn lại ở 2 ô Tỉnh/Thành và Phường/Xã.</li>
                <li>Không thấy nút AI = tính năng đang tắt trong <em>Cài đặt ERP</em>, hoặc AI báo thiếu API key → báo quản trị viên.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>✨ AI tạo đơn</h2>
            <ol>
                <li>Bấm <em>✨ AI tạo đơn</em> ở đầu trang (chế độ được nhớ cho lần sau).</li>
                <li>Dán tin nhắn đặt hàng của khách và/hoặc dán ảnh chụp (<kbd>Ctrl+V</kbd>, tối đa 4 ảnh), bấm <em>Bóc tách &amp; lên đơn</em>.</li>
                <li>AI đọc khách hàng, sản phẩm (SKU hoặc tên + số lượng), mã ưu đãi, hình thức thanh toán và ghi chú. Hệ thống tự tìm khách cũ theo SĐT/email (hồ sơ tài khoản + lịch sử đơn, SĐT ghi kiểu 0/84/+84, có dấu cách đều khớp): trùng 1 tài khoản → tự chọn; trùng nhiều → chọn tay; khách lẻ từng mua → gợi ý địa chỉ đơn gần nhất; khách mới → tạo tài khoản khi tạo đơn (bỏ tích nếu không cần). Sửa SĐT/email trong form AI cũng tự tra lại.</li>
                <li>Dòng sản phẩm <strong>Cần xác nhận</strong> (AI không chắc sản phẩm hoặc số lượng): chọn đúng sản phẩm, sửa SL rồi bấm <em>Xác nhận</em>. Còn dòng chưa xác nhận thì chưa tạo được đơn.</li>
                <li>Kiểm tra mã ưu đãi gợi ý, tổng tiền rồi bấm <em>Tạo đơn</em> / <em>Lưu nháp</em>. Các thao tác sau khi tạo (thanh toán, hóa đơn, phiếu xuất kho...) giống chế độ thủ công.</li>
                <li><strong>Chỉnh đơn:</strong> bấm <em>Chỉnh sửa</em> → form AI mở lại kèm nội dung đã dùng; gõ yêu cầu (vd: "thêm 1 hộp X, bỏ Y") để AI sửa, hoặc bấm <em>Sửa trên giao diện thủ công</em>.</li>
            </ol>
        </div>

        <div class="oc-card">
            <h2>🎟️ Mã ưu đãi của khách</h2>
            <ul>
                <li>Khi đã có SĐT/email hoặc chọn khách, mục <em>Mã ưu đãi</em> tự liệt kê mã còn hạn của khách: mã quay từ <strong>Vòng quay may mắn</strong> và mã <strong>gắn trực tiếp</strong> (giới hạn email của khách, hoặc SĐT ghi trong mô tả mã).</li>
                <li>Có sản phẩm trong giỏ thì từng mã được kiểm tra luôn: <em>Áp dụng được</em> / lý do không áp dụng. Bấm <em>Áp dụng</em> để thêm mã vào đơn.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>🗺️ Địa chỉ theo cấu trúc hành chính mới (từ 07/2025)</h2>
            <ul>
                <li>Địa chỉ chỉ còn <strong>2 cấp</strong>: <strong>Tỉnh/Thành</strong> (34 đơn vị) → <strong>Phường/Xã</strong>. <strong>Không còn quận/huyện.</strong></li>
                <li>Chọn Tỉnh/Thành trước — danh sách Phường/Xã tự tải theo tỉnh đã chọn.</li>
                <li>Ô <em>Địa chỉ</em> chỉ ghi <strong>số nhà + tên đường / thôn xóm</strong>. Thông tin phụ (tòa nhà, ngõ ngách, tên quận cũ...) ghi vào <em>Địa chỉ 2</em> trong hồ sơ khách.</li>
                <li>Khách / đơn cũ có thể hiện giá trị <em>"... (cũ)"</em> trong dropdown — <strong>chọn lại Phường/Xã theo danh mục mới</strong> trước khi tạo đơn.</li>
                <li>Địa chỉ đúng danh mục thì đơn đẩy sang đơn vị vận chuyển (GHTK) mới không lỗi.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>🛒 Giỏ hàng, ưu đãi &amp; vận chuyển</h2>
            <ul>
                <li><strong>Giá sửa:</strong> ghi đè giá bán của dòng sản phẩm (để trống = giá gốc). <strong>Giảm/SP:</strong> giảm tiền trực tiếp trên từng sản phẩm.</li>
                <li><strong>Mã ưu đãi:</strong> gõ ít nhất 2 ký tự để tìm theo mã hoặc mô tả coupon. Chọn kết quả gợi ý để điền mã nhanh, hoặc nhập mã thủ công rồi bấm <em>Áp dụng</em>.</li>
                <li><strong>Kiểm tra coupon:</strong> sau khi tính lại, mã hợp lệ có dấu xanh; mã không áp được có dấu cảnh báo và popup giải thích lý do / điều kiện áp dụng.</li>
                <li><strong>Phí:</strong> thêm các khoản thu ngoài (phụ phí, đóng gói...) với tên + số tiền.</li>
                <li><strong>Vận chuyển:</strong> phí ship tự tính lại khi đổi địa chỉ; có thể chọn phương thức khác trong ô chọn hoặc sửa phí ship thủ công.</li>
                <li>Sau mọi thay đổi lớn, bấm <em>Tính lại</em> để cập nhật bảng tổng trước khi tạo đơn.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>💾 Tạo đơn, sửa đơn &amp; thanh toán</h2>
            <ul>
                <li><strong>Tạo đơn</strong> = đơn chính thức theo trạng thái đã chọn. <strong>Lưu nháp</strong> = giữ đơn ở trạng thái nháp để chốt sau.</li>
                <li><strong>Sửa đơn:</strong> tìm đơn ở ô <em>🔍 Tìm đơn</em> đầu trang (mã đơn / tên / SĐT / email) rồi mở để chỉnh — nhớ bấm lưu thay đổi; <em>Hủy chỉnh sửa</em> để thoát không lưu.</li>
                <li><strong>Copy:</strong> nhân bản đơn hiện tại thành đơn mới (giữ khách + giỏ hàng) — dùng cho khách đặt lại y hệt.</li>
                <li><strong>Khách đã xác nhận:</strong> bấm khi khách chốt COD — trạng thái đơn tự chuyển bước tiếp theo.</li>
                <li><strong>Xác nhận thanh toán:</strong> mở popup nhập tài khoản nhận, ngày nhận, số tiền, người chuyển — dùng khi khách đã chuyển khoản.</li>
                <li><strong>Hóa đơn:</strong> xem hóa đơn của đơn vừa tạo, <em>Xuất JPG</em> để tải ảnh hoặc <em>Copy ảnh</em> để dán thẳng vào chat gửi khách.</li>
            </ul>
        </div>

        <div class="oc-card">
            <h2>❗ Lỗi thường gặp</h2>
            <ul>
                <li><em>"Phiên làm việc hết hạn"</em> → tải lại trang (<kbd>F5</kbd>) rồi thao tác lại.</li>
                <li><em>"Bạn không có quyền tạo đơn"</em> → tài khoản chưa được cấp quyền, báo quản trị viên.</li>
                <li>Phí ship không đổi sau khi sửa địa chỉ → bấm <em>Tính lại</em>.</li>
                <li>Dropdown Phường/Xã trống → chưa chọn Tỉnh/Thành, hoặc mạng chậm — chọn lại Tỉnh/Thành.</li>
                <li>Nút AI không bóc tách được ảnh → thử ảnh rõ nét hơn hoặc dán nội dung dạng text.</li>
            </ul>
        </div>
    </div>
</div>

<div class="oc-modal" id="oc-history-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog oc-modal__dialog--wide" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <h3 id="oc-history-title">Lịch sử đặt hàng</h3><div id="oc-history-content"></div>
    </div>
</div>

<!-- Modal tạo / chỉnh sửa khách hàng (field bật/tắt theo cài đặt) -->
<div class="oc-modal" id="oc-customer-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog oc-modal__dialog--wide" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <h3 id="oc-cust-modal-title">Khách hàng mới</h3>

        <div class="oc-field oc-cust-field" data-cust="load_order">
            <label>Nạp thông tin khách từ đơn (nhập số đơn)</label>
            <div class="oc-inline">
                <input type="text" id="oc-cust-load-order" placeholder="VD: 12345">
                <button type="button" class="oc-btn oc-btn--ghost" id="oc-cust-load-btn">Nạp</button>
            </div>
        </div>

        <?php
        require_once get_stylesheet_directory() . '/custom-functions/core/ai-settings.php';
        if (theme_ai_feature_enabled('order_creator_ai_extract_customer')) :
        ?>
        <div class="oc-field" id="oc-cust-ai-wrap">
            <button type="button" class="oc-btn oc-btn--ghost" id="oc-cust-ai-toggle" aria-controls="oc-cust-ai-panel" aria-expanded="false">✨ Nhập khách hàng bằng AI</button>
            <div id="oc-cust-ai-panel" class="oc-ai-panel" hidden>
                <label for="oc-cust-ai-text">Dán tin nhắn / comment / địa chỉ khách gửi — hoặc dán (Ctrl+V) / chọn ảnh chụp màn hình</label>
                <textarea id="oc-cust-ai-text" rows="4" placeholder="VD: Nguyễn Thị Hằng, 0912345678, 25 Lê Lợi, P. Bến Nghé, Q.1, TP.HCM&#10;(Có thể dán ảnh trực tiếp vào ô này)"></textarea>
                <label class="oc-ai-convert-option" for="oc-cust-ai-convert-address">
                    <input type="checkbox" id="oc-cust-ai-convert-address" checked>
                    <span>
                        <strong>Chuyển địa chỉ cũ sang địa chỉ hành chính 2026 <button type="button" class="oc-help-btn" aria-expanded="false" aria-label="Giải thích" title="Giải thích">?</button></strong>
                        <small>Khi dùng Gemini, Google Search hỗ trợ quy đổi địa chỉ trước sáp nhập năm 2025 sang Tỉnh/Thành → Phường/Xã hiện hành và bỏ cấp Quận/Huyện.</small>
                    </span>
                </label>
                <div class="oc-ai-preview" id="oc-cust-ai-preview" hidden>
                    <img id="oc-cust-ai-preview-img" alt="Ảnh đã chọn">
                    <button type="button" class="oc-btn oc-btn--ghost" id="oc-cust-ai-remove-img">Bỏ ảnh</button>
                </div>
                <div class="oc-inline">
                    <input type="file" id="oc-cust-ai-image" accept="image/jpeg,image/png,image/webp,image/gif">
                    <button type="button" class="oc-btn oc-btn--primary" id="oc-cust-ai-run">Bóc tách &amp; điền</button>
                </div>
                <div class="oc-muted" id="oc-cust-ai-status" aria-live="polite"></div>
            </div>
        </div>
        <?php endif; ?>

        <h4 class="oc-subhead">Thông tin chung</h4>
        <div class="oc-form-grid">
            <div class="oc-cust-field" data-cust="first_name"><label>Họ tên *</label><input type="text" id="oc-cust-first_name"></div>
            <div class="oc-cust-field" data-cust="last_name"><label>Họ / tên đệm</label><input type="text" id="oc-cust-last_name"></div>
            <div class="oc-cust-field" data-cust="email"><label>E-mail</label><input type="email" id="oc-cust-email"></div>
            <div class="oc-cust-field" data-cust="username"><label>Tên đăng nhập</label><input type="text" id="oc-cust-username"></div>
            <div class="oc-cust-field" data-cust="role"><label>Vai trò</label><select id="oc-cust-role"></select></div>
        </div>

        <h4 class="oc-subhead">Địa chỉ</h4>
        <?php require_once get_stylesheet_directory() . '/custom-functions/core/vn-address.php'; ?>
        <div class="oc-form-grid">
            <div class="oc-cust-field" data-cust="phone"><label>SĐT *</label><input type="text" id="oc-cust-phone"></div>
            <div class="oc-cust-field" data-cust="address_1"><label>Địa chỉ 1 * (full địa chỉ giao hàng)</label><input type="text" id="oc-cust-address_1"></div>
            <div class="oc-cust-field" data-cust="address_2"><label>Địa chỉ 2</label><input type="text" id="oc-cust-address_2"></div>
            <div class="oc-cust-field" data-cust="state"><label>Tỉnh/Thành *</label>
                <select id="oc-cust-state">
                    <option value="">— Chọn Tỉnh/Thành —</option>
                    <?php foreach (theme_vn_address_provinces() as $vn_matp => $vn_province) : ?>
                        <option value="<?php echo esc_attr($vn_matp); ?>"><?php echo esc_html($vn_province); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="oc-cust-field" data-cust="city"><label>Phường/Xã</label>
                <select id="oc-cust-city">
                    <option value="">— Chọn Tỉnh/Thành trước —</option>
                </select>
            </div>
        </div>

        <?php $oc_custom_defs = order_creator_customer_custom_field_defs(); ?>
        <?php if ($oc_custom_defs) : ?>
        <h4 class="oc-subhead">Thông tin thêm</h4>
        <div class="oc-form-grid">
            <?php foreach ($oc_custom_defs as $key => $field) : ?>
                <div class="oc-cust-field<?php echo $field['type'] === 'textarea' ? ' oc-form-span' : ''; ?>" data-cust="<?php echo esc_attr($key); ?>">
                    <label for="oc-cust-<?php echo esc_attr($key); ?>"><?php echo esc_html($field['label']); ?></label>
                    <?php if ($field['type'] === 'textarea') : ?>
                        <textarea id="oc-cust-<?php echo esc_attr($key); ?>" rows="3"></textarea>
                    <?php else : ?>
                        <input type="<?php echo esc_attr($field['type']); ?>" id="oc-cust-<?php echo esc_attr($key); ?>">
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="oc-field oc-check"><label><input type="checkbox" id="oc-cust-copy-shipping" checked> Dùng địa chỉ này cho cả giao hàng</label></div>

        <div class="oc-modal__actions">
            <button type="button" class="oc-btn oc-btn--ghost" data-oc-close="1">Hủy</button>
            <button type="button" class="oc-btn oc-btn--primary" id="oc-new-save">Lưu khách hàng</button>
        </div>
        <div class="oc-modal__result" id="oc-new-result"></div>
    </div>
</div>

<!-- Modal xác nhận thanh toán: eim chạy → mở widget hub (window.hubPay), không thì confirm_order_payment -->
<div class="oc-modal" id="oc-pay-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <h3>Xác nhận thanh toán</h3>
        <div class="oc-modal__summary"><textarea id="oc-pay-info" rows="2" readonly></textarea></div>
        <div class="oc-form-grid">
            <div><label>Tài khoản nhận</label><select id="oc-pay-bank"></select></div>
            <div><label>Ngày nhận</label><input type="date" id="oc-pay-date"></div>
            <div><label>Số tiền nhận</label><input type="number" id="oc-pay-amount" step="1000"></div>
            <div><label>Người chuyển khoản</label>
                <select id="oc-pay-payer">
                    <option value="customer">Khách hàng</option>
                    <option value="shipper">Shipper TT COD</option>
                    <option value="self">Nhân viên TT COD</option>
                </select>
            </div>
            <div class="oc-form-span" id="oc-pay-codnote-wrap" style="display:none;"><label>Ghi chú</label><textarea id="oc-pay-codnote"></textarea></div>
        </div>
        <div class="oc-modal__actions">
            <button type="button" class="oc-btn oc-btn--ghost" data-oc-close="1">Hủy</button>
            <button type="button" class="oc-btn oc-btn--primary" id="oc-pay-confirm">Xác nhận</button>
        </div>
        <div class="oc-modal__result" id="oc-pay-result"></div>
    </div>
</div>

<!-- Modal kết quả khách xác nhận COD -->
<div class="oc-modal" id="oc-customer-confirm-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <h3 id="oc-customer-confirm-title">Khách đã xác nhận</h3>
        <div id="oc-customer-confirm-body"></div>
        <div class="oc-modal__actions">
            <a href="#" class="oc-btn oc-btn--ghost" id="oc-customer-confirm-edit" target="_blank" rel="noopener" hidden>Mở đơn hàng</a>
            <button type="button" class="oc-btn oc-btn--primary" data-oc-close="1">Đóng</button>
        </div>
    </div>
</div>

<!-- Modal mã ưu đãi (thông báo lỗi thân thiện + xem chi tiết) -->
<div class="oc-modal" id="oc-coupon-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <h3 id="oc-coupon-modal-title">Mã ưu đãi</h3>
        <div id="oc-coupon-modal-body"></div>
        <div class="oc-modal__actions">
            <a href="#" class="oc-btn oc-btn--ghost" id="oc-coupon-modal-edit" target="_blank" rel="noopener" hidden>Mở trang quản trị mã</a>
            <button type="button" class="oc-btn oc-btn--primary" data-oc-close="1">Đóng</button>
        </div>
    </div>
</div>

<!-- Modal xem hóa đơn -->
<div class="oc-modal" id="oc-invoice-modal" hidden>
    <div class="oc-modal__backdrop" data-oc-close="1"></div>
    <div class="oc-modal__dialog oc-modal__dialog--wide" role="dialog" aria-modal="true">
        <button type="button" class="oc-modal__close" data-oc-close="1" aria-label="Đóng">&times;</button>
        <div class="oc-invoice-bar">
            <h3>Hóa đơn</h3>
            <div class="oc-invoice-actions">
                <button type="button" class="oc-btn oc-btn--ghost" id="oc-invoice-jpg">Xuất JPG</button>
                <button type="button" class="oc-btn oc-btn--ghost" id="oc-invoice-copy">Copy ảnh (gửi chat)</button>
            </div>
        </div>
        <div id="oc-invoice-render">
            <iframe id="oc-invoice-frame" style="width:800px;max-width:none;height:70vh;border:0;display:block;"></iframe>
        </div>
        <div class="oc-muted" id="oc-invoice-msg"></div>
    </div>
</div>

<script>window.OrderCreator = <?php echo $config; // phpcs:ignore ?>;</script>
<script src="<?php echo esc_url(get_stylesheet_directory_uri() . '/custom-functions/woocommerce/orders/assets/invoice-image-export.js'); ?>?ver=<?php echo esc_attr(filemtime(__DIR__ . '/../assets/invoice-image-export.js')); ?>"></script>
<script src="<?php echo esc_url(order_creator_assets_uri('create-order.js')); ?>?ver=<?php echo esc_attr($js_ver); ?>"></script>
<?php if (($_GET['thean_order_embed'] ?? '') === '1') { if (function_exists('child_theme_payment_hub_link_script')) child_theme_payment_hub_link_script(); wp_print_footer_scripts(); } else { wp_footer(); } ?>
</body>
</html>
    <?php
}
