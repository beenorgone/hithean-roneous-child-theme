<?php
/** Render the real return UI for the chained-dialog regression; no WordPress or live requests. */
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function current_user_can(...$args) { return true; }
function get_current_screen() { return (object) ['id' => 'edit-shop_order', 'base' => 'edit']; }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function wp_create_nonce($action) { return 'fixture_' . $action; }
function wp_json_encode($value) { return json_encode($value); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
require dirname(__DIR__, 2) . '/custom-functions/woocommerce/orders/orders-admin.php';
$render = function_exists('hithean_order_admin_render_return_action_modals') ? 'hithean_order_admin_render_return_action_modals' : 'thean_order_admin_render_return_action_modals';
$render();
