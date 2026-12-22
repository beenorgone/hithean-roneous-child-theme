<?php
/** Giữ chặt: quyền sửa từng đơn phải được kiểm tra trước khi hiện nút GHTK. */
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function devvn_ghtk() { return new stdClass(); }
function current_user_can($cap, ...$args) { return $GLOBALS['caps'][$cap] ?? false; }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
class WC_Order {
    function get_id() { return 42; }
    function get_edit_order_url() { return 'https://example.test/wp-admin/post.php?post=42&action=edit'; }
}
require __DIR__ . '/../custom-functions/woocommerce/orders/order-ghtk-popup.php';
$order = new WC_Order();
foreach ([[], ['manage_woocommerce'=>true], ['edit_shop_order'=>true]] as $caps) {
    $GLOBALS['caps'] = $caps;
    if (thean_ghtk_order_button($order) !== '') throw new RuntimeException('Thiếu quyền vẫn hiện nút');
}
$GLOBALS['caps'] = ['manage_woocommerce'=>true, 'edit_shop_order'=>true];
$html = thean_ghtk_order_button($order);
if (!str_contains($html, 'data-ghtk-order="42"') || !str_contains($html, '&amp;action=edit')) throw new RuntimeException('ID hoặc URL không đúng');
echo "PASS GHTK button: manage permission, per-order edit permission, ID and escaped URL.\n";

// Portal tự dựng HTML tại template_redirect: phải nạp trực tiếp trước khi in assets.
$portal = file_get_contents(__DIR__ . '/../custom-functions/woocommerce/orders/order-portal.php');
$enqueue = strpos($portal, '    thean_ghtk_order_assets();');
$print = strpos($portal, 'wp_print_styles();');
if ($enqueue === false || $print === false || $enqueue > $print) throw new RuntimeException('Portal thiếu enqueue GHTK trước khi in assets');
function thean_order_portal_is_route() { return true; }
function get_stylesheet_directory() { return dirname(__DIR__); }
function get_stylesheet_directory_uri() { return 'https://example.test/theme'; }
function wp_enqueue_style($handle, $url, $deps, $version) { $GLOBALS['assets']['css'] = [$handle, $url, $version]; }
function wp_enqueue_script($handle, $url, $deps, $version, $footer) { $GLOBALS['assets']['js'] = [$handle, $url, $version, $footer]; }
thean_ghtk_order_assets();
foreach (['css', 'js'] as $ext) {
    if (!str_contains($GLOBALS['assets'][$ext][1] ?? '', 'order-ghtk-popup.' . $ext)) throw new RuntimeException('Không nạp asset ' . $ext);
}
if (!$GLOBALS['assets']['js'][3]) throw new RuntimeException('Script phải in ở footer');
echo "PASS GHTK portal: explicit enqueue before printing, stylesheet and footer script.\n";
