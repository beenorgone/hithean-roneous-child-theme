<?php
// php tests/order-image-archive.php — ☁️ dời ảnh đơn cũ sang Drive (order-image-archive.php): danh mục, đường dẫn, đổi URL,
// luồng xong việc (checksum lệch → giữ file; khớp → ghi, đổi URL meta đơn, xoá file), filter URL, parity 2 site.
// Lỗi giữ chặt: không bao giờ xoá file gốc khi checksum trên Drive lệch / thiếu.
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
ini_set('error_log', '/dev/null');
$GLOBALS['pm'] = [];
$GLOBALS['parent'] = [];
$GLOBALS['files'] = [];
$GLOBALS['orders'] = [];
$GLOBALS['order_meta_set'] = [];
$GLOBALS['deleted'] = [];
$GLOBALS['filters'] = [];
function add_action($hook, $cb, ...$a) { $GLOBALS['filters'][$hook][] = $cb; }
function add_filter($hook, $cb, ...$a) { $GLOBALS['filters'][$hook][] = $cb; }
function get_option($k, $d = false) { return $d; }
function home_url($p = '/') { return 'https://shop.test' . $p; }
function add_query_arg($k, $v, $url) { return $url . '?' . $k . '=' . $v; }
function current_time($t) { return '2026-12-15 01:00:00'; }
function get_post_meta($id, $k, $single = false) { return $GLOBALS['pm'][$id][$k] ?? ''; }
function update_post_meta($id, $k, $v) { $GLOBALS['pm'][$id][$k] = $v; return true; }
function delete_post_meta($id, $k) { unset($GLOBALS['pm'][$id][$k]); return true; }
function get_attached_file($id, $raw = false) { return $GLOBALS['files'][$id] ?? ''; }
function wp_get_post_parent_id($id) { return $GLOBALS['parent'][$id] ?? 0; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? false; }
function thean_order_meta_set($id, $k, $v) { $GLOBALS['order_meta_set'][$id][$k] = $v; }
function wp_get_upload_dir() { return ['basedir' => sys_get_temp_dir()]; }
function wp_delete_file_from_directory($file, $dir) { $GLOBALS['deleted'][] = $file; return @unlink($file); }
function absint($v) { return abs((int) $v); }
function attachment_url_to_postid($url) { return $url === 'https://shop.test/wp-content/uploads/2026/10/b.jpg' ? 12 : 0; }
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_Error { public function __construct(public $c = '', public $m = '') {} public function get_error_message() { return $this->m; } }
function stl_local_copy($acc, $remote) { return $GLOBALS['drive'][$acc . '|' . $remote] ?? new WP_Error('x', 'Drive lỗi'); }
class WC_Order {
    public function __construct(public array $meta = []) {}
    public function get_meta($k) { return $this->meta[$k] ?? ''; }
}
require __DIR__ . '/../custom-functions/woocommerce/orders/order-image-archive.php';
$n = 0;
function ok($c, $m) { global $n; if (!$c) { fwrite(STDERR, "FAIL $m\n"); exit(1); } $n++; }

// Danh mục theo tiền tố tên file.
ok(thean_archive_kind('order-export-image-123-20260101-101010-1.jpg') === 'xuat-kho', 'ảnh xuất kho');
ok(thean_archive_kind('xuat-kho-lo-ab12-3.png') === 'xuat-kho', 'ảnh lô xuất kho');
ok(thean_archive_kind('order-return-issue-5-20260101-1.jpeg') === 'hoan-hang', 'ảnh hoàn / sự cố');
ok(thean_archive_kind('spx-hoan-9-1700000000-0.jpg') === 'shopee-hoan', 'Shopee hoàn trước Shopee');
ok(thean_archive_kind('spx-lo-x-1.jpg') === 'shopee', 'Shopee lô');
ok(thean_archive_kind('ORDER-EXPORT-IMAGE-1.JPG') === 'xuat-kho', 'không phân biệt hoa thường');
ok(thean_archive_kind('product-123.jpg') === '', 'ảnh sản phẩm không thuộc phạm vi');
ok(thean_archive_kind('order-export-image-1.pdf') === '', 'chỉ ảnh jpg/png');

// Đường dẫn + cài đặt.
ok(thean_archive_clean_path(' /Lưu trữ//ecom/ ') === 'Lưu trữ/ecom', 'chuẩn hoá đường dẫn');
ok(thean_archive_clean_path('a/../b') === '', 'chặn ..');
$s = thean_archive_sanitize_settings([], 'shop.test');
ok(!$s['enabled'] && $s['days'] === 30 && $s['site'] === 'shop.test' && $s['account'] === 0, 'mặc định tắt, 30 ngày, nhãn site = host');
ok(thean_archive_sanitize_settings(['days' => 1], 'x')['days'] === THEAN_ARCHIVE_MIN_DAYS, 'số ngày có sàn');
ok(thean_archive_sanitize_settings(['site' => 'a/b'], 'x')['site'] === 'x', 'nhãn site không chứa /');
ok(thean_archive_in_window(0) && thean_archive_in_window(5) && !thean_archive_in_window(6) && !thean_archive_in_window(23), 'chỉ 0h–6h');
$loc = thean_archive_location(['folder' => 'Ecom', 'site' => 'shop.test'] + $s, 'xuat-kho', '2026-10-03 08:00:00', '#12 345', 'a.jpg');
ok($loc === ['rel_path' => 'Ecom/shop.test/xuat-kho/2026-10', 'name' => '-12-345_a.jpg'], 'nơi lưu theo loại / tháng, mã đơn an toàn');
ok(thean_archive_location(['folder' => '', 'site' => 's'] + $s, 'shopee', '', '7', 'b.png')['rel_path'] === 's/shopee/khac', 'thư mục gốc trống + thiếu ngày');

// Đổi URL trong meta đơn: theo đuôi đường dẫn, giữ dòng khác.
$raw = "http://old.test/wp-content/uploads/2026/10/a.jpg\r\nhttps://shop.test/wp-content/uploads/2026/10/b.jpg\nhttps://shop.test/wp-content/uploads/2026/10/a.jpg?v=2";
$got = thean_archive_replace_url($raw, '2026/10/a.jpg', 'P');
ok($got === "P\nhttps://shop.test/wp-content/uploads/2026/10/b.jpg\nP", 'đổi mọi URL của đúng file');
ok(thean_archive_replace_url('https://x/uploads/2026/10/xa.jpg', '2026/10/a.jpg', 'P') === 'https://x/uploads/2026/10/xa.jpg', 'không khớp nhầm tên chứa đuôi');
ok(thean_archive_replace_url('', '2026/10/a.jpg', 'P') === '', 'meta trống giữ trống');

// Luồng xong việc.
$tmp = tempnam(sys_get_temp_dir(), 'arch');
file_put_contents($tmp, 'img-bytes');
$sha = hash_file('sha256', $tmp);
$GLOBALS['files'][10] = $tmp;
$GLOBALS['parent'][10] = 77;
$GLOBALS['pm'][10] = ['_thean_archive_state' => 'queued', '_wp_attached_file' => '2026/10/a.jpg'];
$GLOBALS['orders'][77] = new WC_Order(['warehouse_export_images' => "https://shop.test/wp-content/uploads/2026/10/a.jpg\nhttps://shop.test/wp-content/uploads/2026/10/b.jpg"]);
$GLOBALS['pm'][77] = ['issue_result_images' => 'https://shop.test/wp-content/uploads/2026/10/a.jpg'];
$job = ['caller' => THEAN_ARCHIVE_CALLER, 'op' => 'upload', 'caller_ref' => '10', 'account_id' => 3];

thean_archive_on_done($job, ['remote_id' => 'R1', 'sha256' => str_repeat('0', 64)]);
ok(thean_archive_state(10) === 'failed' && is_file($tmp) && !$GLOBALS['deleted'], 'checksum lệch → failed, giữ file gốc');
thean_archive_on_done($job, ['remote_id' => 'R1', 'sha256' => '']);
ok(is_file($tmp) && !$GLOBALS['deleted'], 'thiếu checksum → giữ file gốc');
ok(!isset($GLOBALS['pm'][10]['_thean_archive_bytes']) && !$GLOBALS['order_meta_set'], 'chưa ghi dung lượng / URL khi lỗi');

$GLOBALS['pm'][10]['_thean_archive_state'] = 'queued';
thean_archive_on_done($job, ['remote_id' => 'R1', 'sha256' => $sha, 'rel_path' => 'x', 'name' => 'n.jpg']);
ok(thean_archive_state(10) === 'archived', 'khớp → archived');
ok(($GLOBALS['pm'][10]['_thean_archive']['remote_id'] ?? '') === 'R1' && ($GLOBALS['pm'][10]['_thean_archive']['account'] ?? 0) === 3, 'ghi tài khoản + id trên Drive');
ok($GLOBALS['pm'][10]['_thean_archive_bytes'] === 9, 'ghi dung lượng giải phóng');
$proxy = 'https://shop.test/?' . THEAN_ARCHIVE_QUERY_VAR . '=10';
ok($GLOBALS['order_meta_set'][77]['warehouse_export_images'] === $proxy . "\nhttps://shop.test/wp-content/uploads/2026/10/b.jpg", 'meta HPOS đổi sang proxy, giữ ảnh khác');
ok($GLOBALS['order_meta_set'][77]['issue_result_images'] === $proxy, 'meta chỉ còn ở post meta cũng đổi');
ok(!isset($GLOBALS['order_meta_set'][77]['issue_report_images']), 'meta không chứa ảnh thì không ghi');
ok($GLOBALS['deleted'] === [$tmp] && !is_file($tmp), 'xoá file gốc sau cùng');

// Bản phụ (thumbnail, WebP/AVIF của plugin tối ưu) — không đụng ảnh khác cùng tiền tố.
$names = ['a-1.jpeg', 'a-1.jpeg.webp', 'a-1-100x100.jpeg', 'a-1-100x100.jpeg.webp', 'a-1.webp', 'a-1-600x600.avif',
    'a-1-2.jpeg', 'a-10.jpeg', 'a-1-100x100.jpeg.bak', 'a-1-scaled.jpeg'];
ok(thean_archive_derived_names('a-1.jpeg', $names) === ['a-1.jpeg.webp', 'a-1-100x100.jpeg', 'a-1-100x100.jpeg.webp', 'a-1.webp', 'a-1-600x600.avif'], 'nhận đúng bản phụ');
ok(thean_archive_derived_names('x(1).JPG', ['x(1)-150x150.JPG', 'x(1).JPG.webp', 'x11.JPG']) === ['x(1)-150x150.JPG', 'x(1).JPG.webp'], 'tên có ký tự đặc biệt');
$dir = sys_get_temp_dir() . '/arch-' . getmypid();
@mkdir($dir);
foreach (['p.jpg.webp', 'p-100x100.jpg', 'p-2.jpg'] as $f) {
    file_put_contents("$dir/$f", 'x');
}
$GLOBALS['deleted'] = [];
$GLOBALS['pm'][20] = ['_wp_attachment_metadata' => ['file' => 'p.jpg', 'sizes' => ['thumbnail' => ['file' => 'p-100x100.jpg']]]];
ok(thean_archive_purge_derived(20, "$dir/p.jpg") === 2 && !is_file("$dir/p.jpg.webp") && !is_file("$dir/p-100x100.jpg") && is_file("$dir/p-2.jpg"), 'xoá bản phụ, giữ ảnh khác');
ok($GLOBALS['pm'][20]['_wp_attachment_metadata'] === ['file' => 'p.jpg', 'sizes' => []], 'sizes về rỗng, giữ meta khác');
@unlink("$dir/p-2.jpg");
@rmdir($dir);

$before = $GLOBALS['pm'][10];
thean_archive_on_done($job, ['remote_id' => 'R2', 'sha256' => $sha]);
ok($GLOBALS['pm'][10] === $before, 'việc xong lần nữa với ảnh đã dời → bỏ qua');

// Lỗi hẳn từ hàng đợi.
$GLOBALS['pm'][11] = ['_thean_archive_state' => 'queued'];
thean_archive_on_failed(['caller_ref' => '11'], 'quota');
ok(thean_archive_state(11) === 'failed' && $GLOBALS['pm'][11]['_thean_archive']['error'] === 'quota', 'lỗi hẳn → failed kèm lý do');

// Filter URL: ảnh đã dời → proxy, ảnh khác giữ nguyên.
$f = $GLOBALS['filters']['wp_get_attachment_url'][0];
ok($f('https://shop.test/u/a.jpg', 10) === $proxy && $f('https://shop.test/u/c.jpg', 11) === 'https://shop.test/u/c.jpg', 'filter URL ảnh');
foreach (['init', 'stl_job_done', 'stl_job_failed', THEAN_ARCHIVE_CRON] as $hook) {
    ok(!empty($GLOBALS['filters'][$hook]), 'có hook ' . $hook);
}

// AI đọc ảnh: URL proxy → id; ảnh đã dời → bản tạm từ Drive (kiểm SHA-256); ảnh thường → file gốc.
ok(thean_archive_url_to_id($proxy) === 10, 'URL proxy → id ảnh đã dời');
ok(thean_archive_url_to_id('https://shop.test/?' . THEAN_ARCHIVE_QUERY_VAR . '=11') === 0, 'URL proxy của ảnh chưa dời → 0');
ok(thean_archive_url_to_id('https://shop.test/wp-content/uploads/2026/10/b.jpg') === 12, 'URL thường → attachment_url_to_postid');
$copy = tempnam(sys_get_temp_dir(), 'copy');
file_put_contents($copy, 'img-bytes');
$GLOBALS['drive']['3|R1'] = $copy;
ok(thean_archive_local_path(10) === $copy, 'ảnh đã dời → bản tạm từ Drive');
file_put_contents($copy, 'khac');
ok(thean_archive_local_path(10) === '', 'bản trên Drive khác checksum → không dùng');
unset($GLOBALS['drive']['3|R1']);
ok(thean_archive_local_path(10) === '', 'Drive lỗi → rỗng, không fatal');
@unlink($copy);
$plain = tempnam(sys_get_temp_dir(), 'plain');
$GLOBALS['files'][13] = $plain;
ok(thean_archive_local_path(13) === $plain && thean_archive_local_path(14) === '', 'ảnh chưa dời → file gốc / thiếu file → rỗng');
@unlink($plain);
foreach (['custom-functions/woocommerce/shipping/shortcode-order-export-confirm.php', 'custom-functions/shortcodes/shortcode-order-export-confirm.php', 'custom-functions/woocommerce/shipping/shopee-export/ai-recognize.php'] as $file) {
    if (is_file(dirname(__DIR__) . '/' . $file)) {
        $src = file_get_contents(dirname(__DIR__) . '/' . $file);
        ok(str_contains($src, 'thean_archive_local_path($attachment_id)'), 'AI đọc ảnh qua thean_archive_local_path: ' . $file);
    }
}

// Parity 2 site + loader + Cài đặt ERP.
$root = dirname(__DIR__);
$sibling = dirname($root) . '/' . (basename($root) === 'hithean-roneous-child-theme' ? 'theanmarket-wr-nitro-child-theme' : 'hithean-roneous-child-theme');
foreach (['custom-functions/woocommerce/orders/order-image-archive.php', 'tests/order-image-archive.php'] as $file) {
    if (is_file($sibling . '/' . $file)) {
        ok(file_get_contents($root . '/' . $file) === file_get_contents($sibling . '/' . $file), 'shared parity ' . $file);
    }
}
ok(str_contains(file_get_contents($root . '/custom-functions/core/module-loader.php'), "woocommerce/orders/order-image-archive.php'"), 'general loader nạp module');
ok(str_contains(file_get_contents($root . '/custom-functions/woocommerce/orders/order-ops-step.php'), "'thean_archive_settings_section'"), 'Cài đặt ERP → Xử lý đơn có mục dời ảnh');
ok(str_contains(file_get_contents($root . '/custom-functions/woocommerce/orders/order-ops-step.php'), "'thean_10min'"), 'lịch thean_10min có ở site');
echo "OK ($n checks)\n";
