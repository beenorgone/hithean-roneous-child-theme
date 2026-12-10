<?php
/** Vòng quay: product_ids + trần giảm max_value cho mã percent. Không DB, không HTTP. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', __DIR__); define('HOUR_IN_SECONDS', 3600); define('DAY_IN_SECONDS', 86400);
$GLOBALS['options'] = ['thean_lw_settings' => ['enabled' => 0]];
$GLOBALS['filters'] = [];
function add_action(...$args) {}
function add_filter($hook, $cb, ...$args) { $GLOBALS['filters'][$hook][] = $cb; }
function is_admin() { return false; }
function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function get_stylesheet_directory() { return dirname(__DIR__); }
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function sanitize_title($v) { return sanitize_key($v); }
function absint($v) { return abs((int) $v); }
function wc_prices_include_tax() { return false; }

class WC_Coupon {
    public array $props; public array $meta;
    function __construct(array $props = [], array $meta = []) { $this->props = $props + ['product_ids' => []]; $this->meta = $meta; }
    function get_discount_type($context = 'view') { $v = $this->props['discount_type']; return $context === 'view' ? self::f('woocommerce_coupon_get_discount_type', $v, $this) : $v; }
    function get_amount($context = 'view') { $v = $this->props['amount']; return $context === 'view' ? self::f('woocommerce_coupon_get_amount', $v, $this) : $v; }
    function get_product_ids($context = 'view') { return $this->props['product_ids']; }
    function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
    public array $set = [];
    function __call($name, $args) { if (str_starts_with($name, 'set_')) { $this->set[substr($name, 4)] = $args[0]; } }
    function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    function get_code() { return $this->set['code'] ?? ''; }
    static function f($hook, $v, $coupon) { foreach ($GLOBALS['filters'][$hook] ?? [] as $cb) { $v = $cb($v, $coupon); } return $v; }
}
$GLOBALS['cart_items'] = [];
class WC_DateTime { public int $ts = 0; function setTimestamp($t) { $this->ts = $t; return $this; } }
function wp_generate_password($n) { return str_repeat('a', $n); }
function WC() { return (object) ['cart' => new class { function get_cart() { return $GLOBALS['cart_items']; } }]; }

require dirname(__DIR__) . '/custom-functions/marketing/lucky-wheel.php';

$fail = 0;
$check = static function (bool $ok, string $name) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; $fail += $ok ? 0 : 1; };

// Chuẩn hóa: product_ids giữ cho percent/fixed_cart, bỏ cho loại khác; max_value giữ.
$matcha = thean_lw_normalize_reward(['id' => 'matcha', 'label' => 'x', 'type' => 'fixed_cart', 'amount' => 450000, 'min_cart' => 1250000, 'product_ids' => ['6238', 0, 6238], 'frequency' => 5, 'active' => true]);
$check(($matcha['product_ids'] ?? null) === [6238], 'fixed_cart giữ product_ids đã lọc trùng/0');
$ship = thean_lw_normalize_reward(['id' => 's', 'label' => 'x', 'type' => 'free_shipping', 'product_ids' => [1]]);
$check(!isset($ship['product_ids']), 'free_shipping bỏ product_ids');
$p20 = thean_lw_normalize_reward(['id' => 'p', 'label' => 'x', 'type' => 'percent', 'amount' => 20, 'max_value' => 100000]);
$check($p20['max_value'] === 100000.0 && !isset($p20['product_ids']), 'percent giữ max_value, không tự thêm product_ids');

$coupon = static fn (array $config, array $props = []) => new WC_Coupon($props + ['discount_type' => 'percent', 'amount' => (string) $config['amount']], ['_thean_lw_reward_config' => json_encode($config)]);
$cart = static function (array $lines) { $GLOBALS['cart_items'] = array_map(static fn ($l) => ['product_id' => $l[0], 'variation_id' => 0, 'line_subtotal' => $l[1], 'line_subtotal_tax' => 0], $lines); };

// 20% trần 100k: giỏ 400k → 20% (80k) giữ percent; giỏ 1.2tr → fixed_cart 100k.
$c = $coupon($p20);
$cart([[1, 400000]]);
$check($c->get_discount_type() === 'percent' && (float) $c->get_amount() === 20.0, 'dưới trần giữ nguyên percent');
$cart([[1, 700000], [2, 500000]]);
$check($c->get_discount_type() === 'fixed_cart' && (float) $c->get_amount() === 100000.0, 'vượt trần đổi thành fixed_cart = trần');
$check($c->get_discount_type('edit') === 'percent', 'context edit không bị đổi (admin lưu coupon)');
$cart([[1, 500000]]);
$check($c->get_discount_type() === 'percent', 'đúng bằng trần giữ percent (20% × 500k = 100k)');

// 15% trần 225k, hóa đơn 1.6tr → 225k.
$p15 = thean_lw_normalize_reward(['id' => 'p15', 'label' => 'x', 'type' => 'percent', 'amount' => 15, 'max_value' => 225000, 'min_cart' => 1250000]);
$cart([[1, 1600000]]);
$check((float) $coupon($p15)->get_amount() === 225000.0, '15% hóa đơn 1.6tr → 225.000đ');

// Không có trần hoặc không phải mã vòng quay → không đụng.
$cart([[1, 5000000]]);
$check($coupon(thean_lw_normalize_reward(['id' => 'p3', 'label' => 'x', 'type' => 'percent', 'amount' => 3]))->get_discount_type() === 'percent', 'percent không trần giữ nguyên');
$plain = new WC_Coupon(['discount_type' => 'percent', 'amount' => '20']);
$check($plain->get_discount_type() === 'percent' && $plain->get_amount() === '20', 'coupon thường không bị đổi');

// percent có product_ids: cơ sở chỉ tính dòng khớp.
$c = $coupon($p20, ['product_ids' => [7]]);
$cart([[7, 300000], [8, 2000000]]);
$check($c->get_discount_type() === 'percent', 'percent + product_ids: chỉ tính dòng sản phẩm áp dụng');

// Hàm dựng coupon dùng chung (mã khách + mã test): đủ luật của phần thưởng.
$built = thean_lw_build_reward_coupon($matcha, THEAN_LW_TEST_PREFIX, 3600);
$check(str_starts_with($built->get_code(), 'LW-TEST-'), 'mã test có tiền tố LW-TEST-');
$check($built->set['product_ids'] === [6238] && $built->set['minimum_amount'] === '1250000' && $built->set['discount_type'] === 'fixed_cart' && $built->set['amount'] === '450000', 'coupon mang đủ product_ids / đơn tối thiểu / loại / số tiền');
$check($built->set['usage_limit'] === 1 && json_decode($built->meta['_thean_lw_reward_config'], true)['id'] === 'matcha' && isset($built->meta['_thean_lw_claimed_at']), 'dùng 1 lần, chụp cấu hình, có claimed_at để cron dọn');
$built = thean_lw_build_reward_coupon($p20, 'LW-', 3600);
$check($built->set['discount_type'] === 'percent' && json_decode($built->meta['_thean_lw_reward_config'], true)['max_value'] == 100000, 'mã % chụp max_value để áp trần');

if ($fail) { fwrite(STDERR, "$fail check(s) failed\n"); exit(1); }
echo "PASS lucky-wheel-rewards\n";
