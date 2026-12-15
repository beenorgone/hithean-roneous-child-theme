<?php
// php tests/order-anxu-fee.php — phí đơn hủy / thu hồi: trừ Anxu + phải thu (order-anxu-fee.php): hàm thuần. GIỐNG HỆT theanmarket ↔ hithean.
define('ABSPATH', __DIR__);
function add_action(...$a) {}
function add_filter(...$a) {}
class WC_Order {}
require __DIR__ . '/../custom-functions/woocommerce/orders/order-internal-flow.php'; // thean_phone_variants()
require __DIR__ . '/../custom-functions/woocommerce/orders/order-anxu-fee.php';
$n = 0;
function ok($c, $m) { global $n; if (!$c) { fwrite(STDERR, "FAIL $m\n"); exit(1); } $n++; }

ok(thean_anxu_fee_points(35000, 20) === 1750, '35.000đ = 1.750 Anxu');
ok(thean_anxu_fee_points(35001, 20) === 1751, 'làm tròn lên — không thu thiếu');
ok(thean_anxu_fee_points(0, 20) === 0 && thean_anxu_fee_points(100, 0) === 0, 'tiền / tỷ lệ 0 → 0');
ok(thean_anxu_fee_plan(35000, 20, 5000) === ['need' => 1750, 'take' => 1750, 'short' => 0, 'due' => 0], 'đủ số dư → không phải thu');
ok(thean_anxu_fee_plan(35000, 20, 1000) === ['need' => 1750, 'take' => 1000, 'short' => 750, 'due' => 15000], 'thiếu: trừ hết phần có, phần thiếu thành phải thu (đ)');
ok(thean_anxu_fee_plan(35000, 20, 0)['due'] === 35000, '0 Anxu → phải thu cả khoản phí');
ok(thean_anxu_fee_plan(35000, 1, 0) === ['need' => 35000, 'take' => 0, 'short' => 35000, 'due' => 35000], 'site không có Anxu (rate 1, số dư 0) → phải thu đủ');
ok(thean_anxu_fee_due(35001, 20, 1751, 1751) === 0, 'trừ đủ (làm tròn lên) → không phải thu phần lẻ');
ok(thean_anxu_fee_due(35001, 20, 1751, 1750) === 1, 'thiếu 1 Anxu → phải thu đúng phần đ còn lại');
ok(thean_anxu_due_fee_source('thean-anxu-due-123') === 123, 'id phí → đơn gốc');
ok(thean_anxu_due_fee_source('thean-anxu-due-12x') === 0 && thean_anxu_due_fee_source('dieu-chinh') === 0, 'phí khác → 0');
ok(in_array('cancelled', thean_anxu_due_void_statuses(), true) && !in_array('completed', thean_anxu_due_void_statuses(), true), 'đơn sau hủy → mở lại; hoàn thành thì không');
ok(thean_anxu_fee_plan(35000, 20, -5)['take'] === 0, 'số dư âm (dữ liệu lỗi) → không trừ');

foreach (thean_anxu_fee_return_statuses() as $s) ok(thean_anxu_fee_block_reason($s, 'processing', true) === '', "được trừ: $s");
ok(thean_anxu_fee_block_reason('Chờ hoàn (Hủy)', 'processing', false) !== '', 'không có SĐT / email → chặn');
ok(thean_anxu_fee_block_reason('Cần đổi trả', 'processing', true) !== '', 'đổi trả không thuộc diện');
ok(thean_anxu_fee_block_reason('Chờ hoàn (Giao 1 phần)', 'processing', true) !== '', 'giao 1 phần không thuộc diện');
ok(thean_anxu_fee_block_reason('', 'cancelled', true) !== '', 'hủy không có hoàn hàng → chặn');
ok(thean_anxu_fee_block_reason('Đã nhận hàng hoàn', 'failed', true) === '', 'đã nhận hoàn + Thất bại → được');
ok(thean_anxu_fee_block_reason('Đã nhận hàng hoàn', 'completed', true) !== '', 'đã nhận hoàn nhưng đơn chưa hủy / thất bại → chặn');
// Nhận diện phải thu theo SĐT / email, không cần tài khoản: mọi cách viết cùng 1 khóa.
$k = thean_anxu_due_contact('0912 345 678', ' An@Example.COM ');
ok($k === ['phone' => '0912345678', 'email' => 'an@example.com'], 'chuẩn hóa SĐT + email');
ok(thean_anxu_due_contact('+84912345678', '')['phone'] === '0912345678' && thean_anxu_due_contact('84912345678', '')['phone'] === '0912345678', '+84 / 84 / 0 cùng khóa');
ok(thean_anxu_due_contact('abc', 'khong-phai-email') === ['phone' => '', 'email' => ''], 'không hợp lệ → rỗng');
echo "OK ($n checks)\n";
