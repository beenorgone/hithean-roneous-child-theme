<?php
// php tests/order-expiry-guard.php — hàng cận date / thiếu HSD (order-expiry-guard.php): mức, xác nhận, khóa, nhắc, parity 2 site.
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
define('THEAN_EXPIRY_GUARD_DEFAULT', true);
$GLOBALS['opt'] = [];
$GLOBALS['pm'] = [];
$GLOBALS['parent'] = [];
$GLOBALS['ptype'] = [];
$GLOBALS['actions'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['opt']) ? $GLOBALS['opt'][$k] : $d; }
function add_action($hook, $cb, ...$a) { $GLOBALS['actions'][$hook][] = $cb; }
function add_filter($hook, $cb, ...$a) { $GLOBALS['actions'][$hook][] = $cb; }
function child_theme_lark_register_channel($k, $d) { $GLOBALS['channels'][$k] = $d; }
function wp_timezone() { return new DateTimeZone('Asia/Ho_Chi_Minh'); }
function get_post_meta($id, $k, $single = false) { return $GLOBALS['pm'][$id][$k] ?? ''; }
function wp_get_post_parent_id($id) { return $GLOBALS['parent'][$id] ?? 0; }
function get_post_type($id) { return $GLOBALS['ptype'][$id] ?? 'product'; }
class WC_Order_Item_Product {
    public function __construct(public int $pid, public int $vid, public string $name, public float $qty = 1) {}
    public function get_product() { return new class { public function get_sku() { return 'SKU'; } }; }
    public function get_product_id() { return $this->pid; }
    public function get_variation_id() { return $this->vid; }
    public function get_name() { return $this->name; }
    public function get_quantity() { return $this->qty; }
}
class WC_Order {
    public array $meta = [];
    public function __construct(public array $items = [], public string $status = 'processing') {}
    public function get_items() { return $this->items; }
    public function get_meta($k) { return $this->meta[$k] ?? ''; }
    public function get_type() { return 'shop_order'; }
    public function get_status() { return $this->status; }
    public function get_order_number() { return '123'; }
}
require __DIR__ . '/../custom-functions/woocommerce/orders/order-expiry-guard.php';
$n = 0;
function ok($c, $m) { global $n; if (!$c) { fwrite(STDERR, "FAIL $m\n"); exit(1); } $n++; }

// Mức: < 90 đỏ, < 120 vàng, trống / không đọc được = thiếu HSD.
$today = '2026-12-02';
ok(thean_expiry_level('2027-03-01', $today, 90, 120)['level'] === 'red', '89 ngày → đỏ');
ok(thean_expiry_level('2027-03-02', $today, 90, 120)['level'] === 'yellow', '90 ngày → vàng (đỏ là DƯỚI 90)');
ok(thean_expiry_level('2027-03-31', $today, 90, 120)['level'] === 'yellow', '119 ngày → vàng');
ok(thean_expiry_level('2027-04-01', $today, 90, 120)['level'] === 'ok', '120 ngày → không cảnh báo');
$past = thean_expiry_level('2026-11-30', $today, 90, 120);
ok($past['level'] === 'red' && $past['days'] === -2, 'đã hết hạn → đỏ, số ngày âm');
ok(thean_expiry_level('01/03/2027', $today, 90, 120)['date'] === '01/03/2027', 'đọc d/m/Y');
ok(thean_expiry_level('', $today, 90, 120)['level'] === 'missing', 'trống → thiếu HSD');
ok(thean_expiry_level('T3/2027', $today, 90, 120)['level'] === 'missing', 'không đọc được → thiếu HSD (không đoán)');
ok(thean_expiry_level('2027-02-30', $today, 90, 120)['level'] === 'missing', 'ngày không có thật → thiếu HSD');
ok(thean_expiry_need('missing') === 'checked' && thean_expiry_need('red') === 'customer' && thean_expiry_need('yellow') === 'customer', 'loại xác nhận theo mức');

// Cấu hình: chưa lưu → mặc định site; vàng không nhỏ hơn đỏ.
ok(thean_expiry_settings() === ['enabled' => true, 'red' => 90, 'yellow' => 120], 'mặc định theo THEAN_EXPIRY_GUARD_DEFAULT');
$GLOBALS['opt']['thean_expiry_guard'] = ['enabled' => '', 'red' => 100, 'yellow' => 50];
ok(thean_expiry_settings() === ['enabled' => false, 'red' => 100, 'yellow' => 100], 'đã lưu tắt → tắt; vàng ≥ đỏ');
$GLOBALS['opt'] = [];

// Xác nhận: lệch HSD hoặc loại xác nhận → phải tích lại.
$items = ['p1' => ['key' => 'p1', 'exp' => '2027-01-01', 'need' => 'customer'], 'p2' => ['key' => 'p2', 'exp' => '', 'need' => 'checked']];
ok(count(thean_expiry_pending($items, [])) === 2, 'chưa tích → chặn cả 2');
ok(array_keys(thean_expiry_pending($items, ['p1' => ['exp' => '2027-01-01', 'need' => 'customer']])) === ['p2'], 'tích 1 → còn 1');
ok(array_keys(thean_expiry_pending($items, ['p1' => ['exp' => '2026-12-20', 'need' => 'customer'], 'p2' => ['exp' => '', 'need' => 'checked']])) === ['p1'], 'HSD đổi sau khi tích → phải tích lại');
ok(array_keys(thean_expiry_pending($items, ['p1' => ['exp' => '2027-01-01', 'need' => 'customer'], 'p2' => ['exp' => '', 'need' => 'customer']])) === ['p2'], 'sai loại xác nhận → chưa tính');

// Nhắc: tắt theo SP + HSD; HSD đổi (lô mới) → nhắc lại.
ok(thean_expiry_alert_should_notify([], '2027-01-01'), 'chưa có trạng thái → báo');
ok(!thean_expiry_alert_should_notify(['exp' => '2027-01-01', 'handled_at' => 5], '2027-01-01'), 'đã xử lý cùng HSD → không nhắc');
ok(thean_expiry_alert_should_notify(['exp' => '2027-01-01', 'handled_at' => 5], '2027-02-01'), 'HSD đổi → nhắc lại');
ok(thean_expiry_alert_should_notify(['exp' => '2027-01-01', 'handled_at' => 0], '2027-01-01'), 'chưa xử lý → vẫn nhắc');

// Đọc HSD đơn: biến thể chỉ dùng HSD của nó (trống = thiếu HSD dù SP cha có); gộp dòng trùng; bỏ SP còn hạn dài; xếp đỏ → thiếu → vàng.
$soon = (new DateTimeImmutable('now', wp_timezone()))->modify('+30 days')->format('Y-m-d');
$mid = (new DateTimeImmutable('now', wp_timezone()))->modify('+100 days')->format('Y-m-d');
$far = (new DateTimeImmutable('now', wp_timezone()))->modify('+400 days')->format('Y-m-d');
$GLOBALS['pm'] = [10 => ['product_expiry_date' => $mid], 20 => ['product_expiry_date' => $soon], 21 => [], 30 => ['product_expiry_date' => $far], 40 => []];
$GLOBALS['parent'] = [21 => 20];
$GLOBALS['ptype'] = [21 => 'product_variation'];
$order = new WC_Order([new WC_Order_Item_Product(10, 0, 'A'), new WC_Order_Item_Product(20, 21, 'B - 1kg', 2), new WC_Order_Item_Product(20, 21, 'B - 1kg', 1), new WC_Order_Item_Product(30, 0, 'C'), new WC_Order_Item_Product(40, 0, 'D')]);
$got = thean_expiry_order_items($order);
ok(array_keys($got) === ['p21', 'p40', 'p10'], 'thiếu HSD → vàng, bỏ SP còn hạn dài');
ok($got['p21']['qty'] == 3 && $got['p21']['level'] === 'missing' && $got['p21']['need'] === 'checked', 'biến thể trống KHÔNG lấy HSD cha (SP cha còn 30 ngày) → thiếu HSD + gộp số lượng');
ok($got['p40']['need'] === 'checked' && $got['p10']['level'] === 'yellow', 'thiếu HSD cần kiểm bao bì; 100 ngày vàng');
ok(count(thean_expiry_blockers($order)) === 3, 'chưa tích → chặn');
$order->meta[THEAN_EXPIRY_ACK_META] = [];
foreach ($got as $k => $i) $order->meta[THEAN_EXPIRY_ACK_META][$k] = ['exp' => $i['exp'], 'need' => $i['need']];
ok(thean_expiry_blockers($order) === [], 'tích đủ → mở khóa');
$GLOBALS['pm'][21]['product_expiry_date_variation'] = (new DateTimeImmutable('now', wp_timezone()))->modify('+20 days')->format('Y-m-d');
ok(array_keys(thean_expiry_blockers($order)) === ['p21'] && thean_expiry_order_items($order)['p21']['level'] === 'red', 'nhập HSD cho biến thể → thành cận date, xác nhận kiểm bao bì cũ hết hiệu lực');
$shipped = new WC_Order($order->items, 'shipping');
ok(thean_expiry_blockers($shipped) === [], 'đơn đã giao đi → không khóa');
$spx = new WC_Order($order->items); $spx->meta['_spx_date'] = '2026-12-01';
ok(thean_expiry_blockers($spx) === [], 'đơn gộp Shopee → không khóa');
$GLOBALS['opt']['thean_expiry_guard'] = ['enabled' => ''];
ok(thean_expiry_blockers(new WC_Order($order->items)) === [], 'tắt tính năng → không khóa');
$GLOBALS['opt'] = [];

// Mọi đường vào có hook: GHTK, in phiếu, AJAX, cron.
foreach (['devvn_ghtk_create_order_products', 'wp_ajax_inhoadon_ghtk', 'wp_ajax_thean_expiry_guard', 'thean_expiry_order_check', 'thean_expiry_digest', 'woocommerce_new_order'] as $hook) {
    ok(!empty($GLOBALS['actions'][$hook]), 'có hook ' . $hook);
}
ok(($GLOBALS['channels']['han_dung']['fallback'] ?? '') === 'kho', 'kênh Lark han_dung dự phòng nhóm kho');

// Parity 2 site + bảng điều phối / Cài đặt ERP gọi module.
$root = dirname(__DIR__);
$sibling = dirname($root) . '/' . (basename($root) === 'hithean-roneous-child-theme' ? 'theanmarket-wr-nitro-child-theme' : 'hithean-roneous-child-theme');
foreach (['order-expiry-guard.php', 'assets/order-expiry-guard.js', 'assets/order-expiry-guard.css'] as $file) {
    if (is_file($sibling . '/custom-functions/woocommerce/orders/' . $file)) {
        ok(file_get_contents($root . '/custom-functions/woocommerce/orders/' . $file) === file_get_contents($sibling . '/custom-functions/woocommerce/orders/' . $file), 'shared parity ' . $file);
    }
}
ok(str_contains(file_get_contents($root . '/custom-functions/woocommerce/orders/order-workspace.php'), 'thean_expiry_workspace_box($order)'), 'bảng điều phối in khung HSD');
ok(str_contains(file_get_contents($root . '/custom-functions/woocommerce/orders/order-ops-step.php'), 'thean_expiry_settings_section()'), 'Cài đặt ERP → Xử lý đơn có mục HSD');
ok(str_contains(file_get_contents($root . '/custom-functions/core/module-loader.php'), "woocommerce/orders/order-expiry-guard.php'"), 'general loader nạp module');
echo "OK ($n checks)\n";
