<?php
/** Regression: search and AI must hide orderless matches only when another match has orders. */
define('ABSPATH', __DIR__);
$actions = []; $queries = []; $users = []; $histories = [];
function add_action($hook, $callback) { $GLOBALS['actions'][$hook] = $callback; }
function add_filter(...$args) {}
function apply_filters($hook, $value) { return $value; }
function get_option($key, $default = []) { return $default; }
function get_stylesheet_directory() { return dirname(__DIR__); }
function user_vat_info_metabox($boxes) { return []; }
function get_user_meta(...$args) { return ''; }
function current_user_can($cap) { return true; }
function check_ajax_referer(...$args) { return true; }
function sanitize_text_field($value) { return trim($value); }
function wp_unslash($value) { return $value; }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function esc_attr($value) { return $value; }
function wp_roles() { return new class { function get_names() { return []; } }; }
function absint($value) { return abs((int) $value); }
function get_user_by($field, $id) { return $field === 'id' ? ($GLOBALS['users'][$id] ?? false) : false; }
class WP_User {
    public $ID, $display_name, $user_login, $user_email, $roles = [];
    function __construct($id) { $this->ID=$id; $this->display_name='Customer '.$id; $this->user_login='user'.$id; $this->user_email='user'.$id.'@example.test'; }
}
class WP_User_Query { function __construct($args) {} function get_results() { return array_values($GLOBALS['users']); } }
class WC_Order { function get_payment_method() { return ''; } }
function wc_get_orders($args) {
    $GLOBALS['queries'][] = $args;
    if (!isset($args['customer_id'])) return [];
    if ($args['limit'] !== 1) throw new RuntimeException('Unbounded history query');
    return $GLOBALS['histories'][$args['customer_id']] ?? [];
}
class MatchDB {
    public $usermeta = 'test_usermeta';
    function prepare($sql, ...$args) { return $sql; }
    function get_col($sql) { return array_keys($GLOBALS['users']); }
}
$wpdb = new MatchDB();
class JsonResponse extends RuntimeException { public $data; function __construct($data) { $this->data = $data; } }
function wp_send_json_success($data) { throw new JsonResponse($data); }
require dirname(__DIR__) . '/custom-functions/woocommerce/orders/order-creator/create-order-for-customer.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }
foreach (range(1, 8) as $id) $users[$id] = new WP_User($id);
$histories[7] = [new WC_Order()]; $histories[8] = [new WC_Order()];
check(order_creator_prefer_customers_with_orders([]) === [], 'empty list');
check(array_keys(order_creator_prefer_customers_with_orders([1=>$users[1]])) === [1], 'single new account retained');
check(array_keys(order_creator_prefer_customers_with_orders([1=>$users[1],2=>$users[2]])) === [1,2], 'all new accounts retained');
check(array_keys(order_creator_prefer_customers_with_orders($users)) === [7,8], 'only accounts with orders retained, original order preserved');
$before = count($queries);
check(order_creator_latest_customer_payment_method(7) === '', 'order with empty payment method still proves order history');
order_creator_prefer_customers_with_orders($users);
check(count($queries) === $before, 'negative and positive history lookups reused across filtering and payment defaults');
$result = order_creator_find_existing_customers('0901234567', '');
check(array_column($result['matches'], 'id') === [7,8], 'AI filters before five-account display cap');
$_POST = ['term'=>'0901234567'];
try { $actions['wp_ajax_order_creator_search_customers'](); }
catch (JsonResponse $response) { check(array_column($response->data['customers'], 'id') === [7,8], 'manual search uses same filter'); }
