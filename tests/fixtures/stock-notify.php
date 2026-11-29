<?php
/** CLI-only stock subscription domain/markup fixture; never connects to WordPress or sends mail. */
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', $GLOBALS['test_wp_root'] ?? __DIR__);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
function add_action(...$args) {}
function get_option($key, $default = false) {
    if ($key === 'hithean_stock_notify_schema') return $GLOBALS['schema'] ?? '2';
    if ($key === 'hithean_stock_notify_storage') return $GLOBALS['storage'] ?? [];
    return $GLOBALS['rules'] ?? [];
}
function get_object_taxonomies(...$args) { return ['product_tag' => (object) ['name'=>'product_tag', 'label'=>'Tag', 'show_ui'=>true], 'product_cat' => (object) ['name'=>'product_cat','label'=>'Danh mục','show_ui'=>true], 'product_visibility' => (object) ['name'=>'product_visibility','show_ui'=>true]]; }
function has_term($ids, $taxonomy, $id) { return count(array_intersect($ids, $GLOBALS['terms'][$id][$taxonomy] ?? [])) > 0; }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES); }
function esc_url($value) { return esc_attr($value); }
function esc_html($value) { return esc_attr($value); }
function admin_url($path) { return 'https://example.test/' . $path; }
function is_email($value) { return filter_var($value, FILTER_VALIDATE_EMAIL); }
function wc_get_product($id) { return $GLOBALS['products'][$id] ?? null; }
function wp_next_scheduled(...$args) { return false; }
function wp_schedule_single_event(...$args) { $GLOBALS['scheduled'][] = $args; }
function post_password_required(...$args) { return false; }
function get_permalink($id) { return 'https://example.test/product/' . $id; }
function wp_mail(...$args) { $GLOBALS['mail'][] = $args; return $GLOBALS['mail_success'] ?? true; }
class WC_Product {
    public $stock = false, $backorders = false, $status = 'publish', $type = 'simple', $id = 7, $parent = 7;
    function get_status() { return $this->status; }
    function get_id() { return $this->id; }
    function get_parent_id() { return $this->parent; }
    function is_type($types) { return in_array($this->type, (array) $types, true); }
    function is_in_stock() { return $this->stock; }
    function backorders_allowed() { return $this->backorders; }
    function get_name() { return 'Sản phẩm thử nghiệm'; }
    function get_stock_status() { return $this->stock ? 'instock' : 'outofstock'; }
    function is_purchasable() { return true; }
}
require dirname(__DIR__, 2) . '/custom-functions/woocommerce/products/stock-notify.php';
if (($argv[1] ?? '') === 'render') {
    $p = new WC_Product();
    if (($argv[2] ?? '') === 'discontinued') { $GLOBALS['rules'] = ['product_tag' => [3]]; $GLOBALS['terms'][7]['product_tag'] = [3]; }
    hithean_stock_notify_render($p);
}
function absint($v) { return abs((int) $v); }
function nocache_headers() {}
function wp_create_nonce($action) { return 'fresh-test-token'; }
function check_ajax_referer(...$args) { return $GLOBALS['valid_nonce'] ?? true; }
function wp_unslash($v) { return stripslashes($v); }
function wp_salt(...$args) { return 'test-salt'; }
function get_transient($key) { return $GLOBALS['rate'] ?? 0; }
function set_transient($key, $value, $ttl) { $GLOBALS['rate'] = $value; }
class StockJson extends RuntimeException {
    public function __construct(public $data, public $status = 200) { parent::__construct(); }
}
function wp_send_json_success($data) { throw new StockJson($data); }
function wp_send_json_error($data, $status = 400) { throw new StockJson($data, $status); }

class WP_Error {
    public function __construct(public $code = '', public $message = '') {}
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }

if (($argv[1] ?? '') === 'render-storage') {
    function current_user_can($cap) { return true; }
    function wp_nonce_field(...$args) {}
    function selected($a, $b, $echo = true) { return $a === $b ? ' selected' : ''; }
    $GLOBALS['storage'] = ['mode' => $argv[2] ?? 'database', 'sheet_url'=>'', 'tab'=>'Báo hàng', 'endpoint'=>'', 'secret'=>''];
    hithean_stock_notify_storage_settings();
}

function wp_generate_uuid4() { return 'test-generation-' . uniqid(); }
