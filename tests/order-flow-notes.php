<?php
// php tests/order-flow-notes.php — mẫu ghi chú thao tác + cờ sự cố giao hàng (order-flow-notes.php).
define('ABSPATH', __DIR__);
$GLOBALS['opt'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['opt']) ? $GLOBALS['opt'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['opt'][$k] = $v; return true; }
function add_action(...$a) {}
function add_filter(...$a) {}
function get_userdata($id) { return null; }
class WC_Order {
    public array $meta = [];
    public function get_meta($k) { return $this->meta[$k] ?? ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function delete_meta_data($k) { unset($this->meta[$k]); }
}
require __DIR__ . '/../custom-functions/woocommerce/orders/order-flow-notes.php';
$n = 0;
function ok($c, $m) { global $n; if (!$c) { fwrite(STDERR, "FAIL $m\n"); exit(1); } $n++; }

ok(thean_flow_note_parse_lines("  a  b \n\n a  b\r\nc") === ['a b', 'c'], 'tách dòng, gộp khoảng trắng, bỏ trùng');
ok(count(thean_flow_note_parse_lines(implode("\n", range(1, 30)))) === 20, 'tối đa 20 mẫu');
$t = thean_flow_note_templates();
ok(array_keys($t) === array_keys(thean_flow_note_kinds()), 'mọi kind đều có khóa');
ok($t['issue'] === thean_flow_note_templates_defaults()['issue'], 'chưa lưu → mặc định');
ok(in_array(THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT, $t['note'], true), 'mặc định có mẫu hủy vận đơn');
ok(thean_flow_note_parse_lines(THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT) === [THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT], 'mẫu dài không bị cắt');
$GLOBALS['opt']['thean_flow_note_templates'] = ['issue' => [], 'note' => ['X']];
$t = thean_flow_note_templates();
ok($t['issue'] === [] && $t['note'] === ['X', THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT, THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED], 'đã lưu (kể cả trống) → giữ giá trị lưu + chèn mẫu mới một lần');
ok((int) $GLOBALS['opt']['thean_flow_note_templates_rev'] === 3, 'ghi rev sau khi chèn');
$GLOBALS['opt']['thean_flow_note_templates']['note'] = ['X'];
ok(thean_flow_note_templates()['note'] === ['X'], 'đã xóa mẫu sau rev → không chèn lại');

// Tiêu đề :: nội dung
$sp = thean_flow_note_template_split(THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT);
ok($sp['label'] === 'Hủy vận đơn, phí hoàn tính đơn sau' && strpos($sp['text'], 'The An đã hủy đơn') === 0, 'tách tiêu đề / nội dung');
ok(thean_flow_note_template_split('Ngắn gọn.') === ['label' => 'Ngắn gọn.', 'text' => 'Ngắn gọn.'], 'không tiêu đề, ngắn → label = nội dung');
$long = str_repeat('a', 50);
ok(thean_flow_note_template_split($long) === ['label' => str_repeat('a', 40) . '…', 'text' => $long], 'không tiêu đề, dài → label cắt 40 + …');
ok(thean_flow_note_template_split('Chỉ tiêu đề ::') === ['label' => 'Chỉ tiêu đề', 'text' => 'Chỉ tiêu đề'], 'nội dung trống → dùng tiêu đề làm nội dung');
// rev 2: site đã có bản rev 1 (chưa tiêu đề) → thay tại chỗ, không trùng
$GLOBALS['opt']['thean_flow_note_templates'] = ['note' => ['X', $sp['text'], 'Y']];
$GLOBALS['opt']['thean_flow_note_templates_rev'] = 1;
ok(thean_flow_note_templates()['note'] === ['X', THEAN_FLOW_NOTE_TPL_CANCEL_SHIPMENT, 'Y', THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED], 'rev 2 thêm tiêu đề tại chỗ');
$pop = thean_flow_note_templates_for_popup();
ok($pop['note'][1] === $sp && array_keys($pop) === array_keys(thean_flow_note_kinds()), 'cfg popup = [{label, text}] theo kind');
ok($t['hold'] === thean_flow_note_templates_defaults()['hold'], 'kind chưa có trong option → mặc định');

// Site đã ở rev 2 vẫn nhận mẫu đặt trước; chạy lại không thêm trùng.
$GLOBALS['opt']['thean_flow_note_templates'] = ['note' => ['Mẫu riêng']];
$GLOBALS['opt']['thean_flow_note_templates_rev'] = 2;
$expected = ['Mẫu riêng', THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED];
ok(thean_flow_note_templates()['note'] === $expected, 'rev 3 giữ mẫu riêng và thêm xác nhận đặt trước');
ok(thean_flow_note_templates()['note'] === $expected, 'rev 3 không thêm trùng khi đọc lại');
$preorder = thean_flow_note_template_split(THEAN_FLOW_NOTE_TPL_PREORDER_CONFIRMED);
ok($preorder['label'] === 'Xác nhận đơn đặt trước' && strpos($preorder['text'], 'thông tin đến bạn') !== false, 'mẫu đặt trước tách tiêu đề và nội dung email');

$o = new WC_Order();
ok(!thean_delivery_issue($o)['on'], 'chưa có cờ');
[$okf, $msg] = thean_delivery_issue_apply($o, 'flag', '  ');
ok(!$okf && strpos($msg, 'ghi chú') !== false, 'gắn cờ bắt buộc ghi chú');
ok(!thean_delivery_issue_apply($o, 'resolve', '')[0], 'không có cờ → không gỡ được');
$o->meta = [THEAN_DELIVERY_ISSUE_META => '1', THEAN_DELIVERY_ISSUE_META . '_note' => 'x', THEAN_DELIVERY_ISSUE_META . '_at' => '1'];
thean_delivery_issue_clear($o);
ok($o->meta === [], 'gỡ cờ xóa hết meta');
ok(in_array('shipping', thean_delivery_issue_steps(), true) && in_array('delivery', thean_delivery_issue_steps(), true), 'tách từ Chờ giao VC + Đang giao');
echo "OK ($n checks)\n";
