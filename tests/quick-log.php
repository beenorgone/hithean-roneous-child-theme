<?php
// php tests/quick-log.php — 📝 Ghi nhật ký (woocommerce/orders/quick-log/): đường nạp, tab /quan-ly-don, cấu hình, định dạng.
// GIỐNG HỆT theanmarket ↔ hithean. Lõi core/ được test đầy đủ ở repo ivarvietnam (tests/test-quick-log.php).
define('ABSPATH', __DIR__);
$GLOBALS['options'] = []; $GLOBALS['filters'] = [];
function add_action(...$a) {}
function add_filter($hook, $cb) { $GLOBALS['filters'][$hook][] = $cb; }
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function check($ok, $message) { if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } $GLOBALS['checks']++; }
$checks = 0;
$dir = __DIR__ . '/../custom-functions/woocommerce/orders/';
require $dir . 'quick-log/boot.php';
require $dir . 'quick-log/core/format.php';
require $dir . 'quick-log/core/ajax.php';

// Mặc định BẬT ở site bán hàng; lưu tắt thì tắt.
check(quick_log_get_settings()['enabled'] === true, 'chưa lưu gì → bật');
$GLOBALS['options'][QUICK_LOG_OPTION] = ['enabled' => '0'];
check(quick_log_get_settings()['enabled'] === false, 'đã lưu tắt → tắt');
check(quick_log_sanitize_settings(['types' => ['order' => ['enabled' => 1, 'store' => 'x']]], ['order' => ['wc_note']])['types']['order']['store'] === 'wc_note', 'chỗ ghi lạ → ghi chú nội bộ');

// Đủ 6 action AJAX có đường nạp trong module-loader (bootstrap-ajax.php bỏ qua action dựng động).
$loader = (string) file_get_contents(__DIR__ . '/../custom-functions/core/module-loader.php');
foreach (quick_log_ajax_actions(QUICK_LOG_ECOM_AJAX_PREFIX) as $action) {
    check(strpos($loader, "'" . $action . "'") !== false, "module-loader khai $action");
}
check(strpos($loader, "woocommerce/orders/quick-log/quick-log.php'") !== false, 'module-loader nạp quick-log.php');

// Tab 📝 Nhật ký: nút + khung + chân trang + JS tab.
$ui = (string) file_get_contents($dir . 'order-universal-search.php');
check(substr_count($ui, 'data-order-workspace="log"') === 2, 'nút tab + nút chân trang');
check(strpos($ui, 'quick_log_ecom_render_tab()') !== false, 'in khung tab');
$js = (string) file_get_contents($dir . 'assets/order-workspace-tabs.js');
check(strpos($js, "log: { panel: qlog") !== false && strpos($js, "getElementById('thean-ous-log-panel')") !== false, 'JS tab biết khung log');
check(strpos((string) file_get_contents($dir . 'order-ops-step.php'), "quick-log/boot.php") !== false, 'boot nạp mọi request');

// Ghi chú nội bộ của đơn: nhiều dòng, báo cáo có tiêu đề; xem trước kiểu "người · giờ".
check(quick_log_format_body('wc_note', "Đã gọi khách\nHẹn giao 9h", true) === "📋 Báo cáo nhanh\nĐã gọi khách\nHẹn giao 9h", 'báo cáo nhiều dòng');
check(quick_log_entry_preview('wc_note', 'a', '2026-12-08 09:00:00', 'Lan') === "Lan · 2026-12-08 09:00:00\na", 'xem trước ghi chú đơn');

// AI: prompt lõi có chỗ điền bản ghi + hình JSON; tính năng có ở Cài đặt ERP → AI.
check(strpos(quick_log_ai_prompt_template(), '{{record}}') !== false && strpos(quick_log_ai_json_shape(), '"buoc_tiep"') !== false, 'prompt AI');
$features = [];
foreach ($GLOBALS['filters']['theme_ai_feature_registry'] ?? [] as $cb) { $features = $cb($features); }
check(isset($features['quick_log_ai']), 'đăng ký quick_log_ai');

echo "OK ($checks quick-log checks)\n";
