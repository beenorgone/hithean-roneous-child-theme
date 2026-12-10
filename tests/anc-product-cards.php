<?php
// php tests/anc-product-cards.php — [anc_product_switcher] / [anc_product_card]: hành vi cũ (link), mua tại chỗ
// (buy="cart": trạng thái kho, chọn biến thể), soldout_last, thông báo SP không tìm thấy.
// GIỐNG HỆT hithean ↔ theanmarket (chép bằng hithean tools/anc-landing-sync.php).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require __DIR__ . '/fixtures/anc-wp-stubs.php';
require $root . '/custom-functions/shortcodes/shortcode-wc-product-field.php';
require $root . '/custom-functions/shortcodes/shortcode-anc-product-cards.php';
add_shortcode('product_nutrition_label', static fn() => '<div class="nutrition">NL</div>');

$n = 0;
function ok($cond, string $msg): void { global $n; $n++; if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); exit(1); } }
function payload_of(string $html): array {
    preg_match('#<script type="application/json" data-anc-payload>(.*?)</script>#s', $html, $m);
    return json_decode($m[1] ?? 'null', true) ?: [];
}
function panel_order(string $html): array { preg_match_all('/class="anc-pf anc-pf-panel[^"]*" data-card="([^"]+)"/', $html, $m); return $m[1]; }
function chip_order(string $html): array { preg_match_all('/anc-pf-thumbnav-item[^"]*"[^>]*data-card="([^"]+)"/', $html, $m); return $m[1]; }

anc_fixture_terms('pa_vi', ['socola' => 'Sô cô la', 'vani' => 'Vani', 'dau' => 'Dâu']);
anc_fixture_terms('pa_khoi-luong', ['375g' => '375g', '750g' => '750g']);
anc_fixture_product(['id' => 1, 'name' => 'Yeast Original', 'sku' => 'YH-1', 'price' => 690000, 'image' => 11]);
anc_fixture_product(['id' => 2, 'name' => 'Yeast Matcha', 'sku' => 'YH-2', 'price' => 720000, 'stock_status' => 'outofstock']);
anc_fixture_product(['id' => 3, 'name' => 'Yeast Overnight', 'sku' => 'YH-3', 'price' => 750000, 'stock_status' => 'onbackorder', 'backorders' => 'notify', 'qty' => 0, 'manage' => true]);
anc_fixture_product(['id' => 4, 'name' => 'Warrior Blend', 'sku' => 'SW-4', 'image' => 40, 'variations' => [
    ['attrs' => ['attribute_pa_vi' => 'socola', 'attribute_pa_khoi-luong' => '375g'], 'price' => 590000, 'stock_status' => 'outofstock'],
    ['attrs' => ['attribute_pa_vi' => 'socola', 'attribute_pa_khoi-luong' => '750g'], 'price' => 990000, 'stock_status' => 'onbackorder', 'backorders' => 'notify', 'qty' => 0, 'manage' => true],
    ['attrs' => ['attribute_pa_vi' => 'vani', 'attribute_pa_khoi-luong' => '375g'], 'price' => 590000, 'image' => 41],
    ['attrs' => ['attribute_pa_vi' => 'dau', 'attribute_pa_khoi-luong' => '375g'], 'price' => 590000, 'visible' => false],
]]);
anc_fixture_product(['id' => 5, 'name' => 'Classic Plus', 'sku' => 'SW-5', 'variations' => [
    ['attrs' => ['attribute_pa_vi' => 'socola'], 'price' => 650000, 'stock_status' => 'outofstock'],
    ['attrs' => ['attribute_pa_vi' => 'vani'], 'price' => 650000, 'stock_status' => 'outofstock'],
]]);

/* ---------- 1. Hành vi cũ: chưa có child_theme_product_stock_info → buy="cart" quay về link ---------- */
$legacy = do_shortcode('[anc_product_card sku="YH-1" card="a" active="1" buy="cart"]');
ok(str_contains($legacy, 'class="button--dark-blue anc-pf-cta"'), 'Không có hàm trạng thái kho: giữ CTA link cũ');
ok(!str_contains($legacy, 'data-anc-buy'), 'Không có hàm trạng thái kho: không bật mua tại chỗ');
ok(str_contains($legacy, 'Xem &amp; Mua ngay →'), 'CTA cũ giữ nguyên chữ');
$sw = do_shortcode('[anc_product_switcher id="x"][anc_product_card sku="YH-2" card="b" active="1"][anc_product_card sku="YH-1" card="a"]<div class="tail">T</div>[/anc_product_switcher]');
ok(panel_order($sw) === ['b', 'a'], 'Switcher thường giữ thứ tự biên tập');
ok(str_contains($sw, 'data-card="b" role="tabpanel"') && preg_match('/anc-pf-panel is-active" data-card="b"/', $sw) === 1, 'Switcher thường: card active="1" mở');
ok(do_shortcode('[anc_product_card sku="KHONG-CO"]') === '', 'Khách không thấy gì khi SP không tìm thấy');
$GLOBALS['anc_fx']['can_edit'] = true;
ok(str_contains(do_shortcode('[anc_product_card sku="KHONG-CO"]'), 'sku=KHONG-CO'), 'Người sửa trang thấy thông báo SP không tìm thấy');
$GLOBALS['anc_fx']['can_edit'] = false;

/* ---------- 2. Bật mua tại chỗ ---------- */
$stock_info_file = $root . '/custom-functions/woocommerce/products/stock-info.php';
if (is_file($stock_info_file)) {
    require $stock_info_file; // theanmarket: hàm thật
} else {
    function child_theme_product_stock_info(WC_Product $p): array { // hithean: hàm thử, chữ chỉ để kiểm card truyền đúng
        $state = !$p->is_in_stock() ? 'soldout' : ($p->backorders_require_notification() && (int) $p->get_stock_quantity() <= 0 ? 'preorder' : 'available');
        return ['state' => $state, 'class' => $state, 'label' => 'L-' . $state, 'desc' => 'D-' . $state];
    }
}
$labels = static fn(string $state): string => child_theme_product_stock_info(new WC_Product(
    $state === 'soldout' ? ['stock_status' => 'outofstock'] : ($state === 'preorder' ? ['stock_status' => 'onbackorder', 'backorders' => 'notify', 'qty' => 0] : [])
))['label'];

$card = do_shortcode('[anc_product_card sku="SW-4" card="wb" active="1" buy="cart"]');
$p = payload_of($card);
ok($p && $p['type'] === 'variable', 'Payload SP biến thể');
ok(count($p['items']) === 3, 'Biến thể ẩn không vào payload');
ok($p['selected'] === 403, 'Mặc định chọn biến thể còn bán đầu tiên (vani 375g)');
ok($p['soldout'] === false, 'Có biến thể còn bán → không hết sạch');
ok(array_column($p['attrs'], 'key') === ['attribute_pa_vi', 'attribute_pa_khoi-luong'], 'Hai nhóm thuộc tính: vị, khối lượng');
ok(array_column($p['attrs'][0]['options'], 'label') === ['Sô cô la', 'Vani'], 'Tuỳ chọn theo thứ tự term, bỏ giá trị chỉ có ở biến thể ẩn');
$states = array_column($p['items'], 'state', 'id');
ok($states === [401 => 'soldout', 402 => 'preorder', 403 => 'available'], 'Trạng thái từng biến thể');
ok($p['items'][1]['label'] === $labels('preorder') && $p['items'][1]['cta'] === 'Đặt trước', 'Biến thể đặt trước: chữ từ hàm trạng thái + nút Đặt trước');
ok($p['items'][0]['cta'] === 'Hết hàng', 'Biến thể hết: nút Hết hàng');
ok(str_contains($p['items'][2]['image'], 'img41'), 'Ảnh riêng của biến thể');
ok(str_contains($card, 'data-anc-buy data-product-id="4"'), 'Panel đánh dấu mua tại chỗ');
ok(str_contains($card, '>' . esc_html($labels('available')) . '</strong>'), 'Khối trạng thái render sẵn biến thể được chọn');
ok(preg_match('/anc-pf-variant is-active" data-value="vani"/', $card) === 1, 'Nút vị đang chọn được đánh dấu');
ok(str_contains($card, 'data-anc-add data-product-id="403"') && str_contains($card, '>Thêm vào giỏ</a>'), 'Nút thêm giỏ trỏ biến thể chọn');
ok(!str_contains($card, '</script><script'), 'Payload không phá thẻ script');
ok(!str_contains($card, 'class="button--dark-blue anc-pf-cta"'), 'Không còn CTA link cũ khi mua tại chỗ');

$simple = do_shortcode('[anc_product_card sku="YH-3" card="ov" buy="cart"]');
ok(payload_of($simple)['items'][0]['state'] === 'preorder', 'SP đơn đặt trước có báo khách → preorder');
$sold = do_shortcode('[anc_product_card sku="YH-2" card="m" buy="cart"]');
ok(str_contains($sold, 'aria-disabled="true"') && str_contains($sold, 'is-soldout'), 'SP đơn hết hàng: nút khoá + panel hết sạch');
ok(payload_of(do_shortcode('[anc_product_card sku="SW-5" buy="cart"]'))['soldout'] === true, 'Mọi biến thể hết → hết sạch');

/* ---------- 3. soldout_last ---------- */
$GLOBALS['anc_fx']['can_edit'] = true;
$sw = do_shortcode('[anc_product_switcher id="sw" soldout_last="1"][anc_product_card sku="SW-5" card="cp" active="1" buy="cart"][anc_product_card sku="SW-4" card="wb" buy="cart"][anc_product_card sku="KHONG-CO" card="z"][anc_product_card sku="YH-3" card="ov" buy="cart"]<div class="tail">T</div>[/anc_product_switcher]');
$GLOBALS['anc_fx']['can_edit'] = false;
ok(panel_order($sw) === ['wb', 'ov', 'cp'], 'Card hết sạch xuống cuối, còn lại giữ thứ tự biên tập');
ok(chip_order($sw) === ['wb', 'ov', 'cp'], 'Menu ảnh cùng thứ tự');
ok(preg_match('/anc-pf-panel is-active" data-card="wb"/', $sw) === 1, 'Card hết sạch không được mở đầu → card còn bán đầu tiên');
ok(preg_match('/anc-pf-panel is-soldout" data-card="cp" role="tabpanel" data-section-bg="" hidden/', $sw) === 1, 'Card hết sạch ẩn, đánh dấu is-soldout');
ok(str_contains($sw, 'thumbnav-item is-soldout'), 'Chip ảnh hết sạch được đánh dấu');
ok(str_contains($sw, 'data-soldout-last'), 'Switcher báo JS sắp lại sau khi làm mới kho');
ok(strpos($sw, 'sku=KHONG-CO') > strpos($sw, 'data-card="cp"') && strpos($sw, 'class="tail"') > strpos($sw, 'sku=KHONG-CO'), 'Thông báo SP thiếu sau các card, nội dung còn lại giữ cuối');
ok(substr_count($sw, 'data-card="wb" role="tabpanel"') === 1, 'Mỗi card render đúng 1 lần');

echo "PASS: $n anc-product-cards assertions\n";
