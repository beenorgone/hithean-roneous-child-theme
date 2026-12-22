<?php
/** Popup GHTK dùng giao diện và endpoint gốc DevVN, không sao chép luồng tạo vận đơn. */
if (!defined('ABSPATH')) exit;

/** Trả nút mở GHTK cho người có quyền sửa đơn; plugin vắng thì không hiện. */
function thean_ghtk_order_button(WC_Order $order): string
{
    if (!function_exists('devvn_ghtk') || !current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $order->get_id())) return '';
    return '<button type="button" class="thean-ous-btn thean-ous-btn--kho" data-ghtk-order="' . esc_attr($order->get_id()) . '" data-ghtk-url="' . esc_url($order->get_edit_order_url()) . '">🚚 GHTK</button>';
}

/** Nạp nhẹ giao diện trên portal và màn đơn WooCommerce, iframe chỉ tải khi chọn thao tác. */
function thean_ghtk_order_assets(): void
{
    if (!function_exists('devvn_ghtk') || !current_user_can('manage_woocommerce')) return;
    $portal = function_exists('thean_order_portal_is_route') && thean_order_portal_is_route();
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$portal && (!$screen || !in_array($screen->id, ['shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders'], true))) return;
    $relative = '/custom-functions/woocommerce/orders/assets/order-ghtk-popup';
    foreach (['css', 'js'] as $ext) {
        $url = get_stylesheet_directory_uri() . $relative . '.' . $ext;
        $ver = (string) filemtime(get_stylesheet_directory() . $relative . '.' . $ext);
        if ($ext === 'css') wp_enqueue_style('thean-ghtk-order', $url, [], $ver);
        else wp_enqueue_script('thean-ghtk-order', $url, [], $ver, true);
    }
}
add_action('wp_enqueue_scripts', 'thean_ghtk_order_assets');
add_action('admin_enqueue_scripts', 'thean_ghtk_order_assets');
