<?php
/**
 * Run with php tests/order-customer-segment.php. No WordPress bootstrap needed —
 * phân loại khách B2B theo role (order-customer-segment.php).
 */
define('ABSPATH', __DIR__);
class WP_User { public function __construct(public int $ID = 0, public array $roles = []) {} }
class WP_Roles_Fake { public function get_names() { return ['nhom-a' => 'Đại lý cấp 1 (dai-ly)', 'customer' => 'Customer', 'daily_buyer' => 'Daily buyer']; } }
function wp_roles() { return new WP_Roles_Fake(); }
$GLOBALS['users'] = [];
function get_userdata($id) { return $GLOBALS['users'][$id] ?? false; }
class WC_Order { public function __construct(private int $cid) {} public function get_customer_id() { return $this->cid; } }

require dirname(__DIR__) . '/custom-functions/woocommerce/orders/order-customer-segment.php';

$checks = 0;
function check($cond, string $msg): void { global $checks; $checks++; if (!$cond) throw new RuntimeException('FAIL: ' . $msg); }

$GLOBALS['users'] = [
    1 => new WP_User(1, ['dai-ly-ivar']),
    2 => new WP_User(2, ['wholesale_brand_sunwarrior_only']),
    3 => new WP_User(3, ['customer']),
    4 => new WP_User(4, ['nhom-a']),
    5 => new WP_User(5, ['daily_buyer']),
    6 => new WP_User(6, ['WHOLESALE']),
];
check(order_customer_is_b2b(1), 'role chứa dai-ly là B2B');
check(order_customer_is_b2b(2), 'role chứa wholesale là B2B');
check(!order_customer_is_b2b(3), 'customer là bán lẻ');
check(order_customer_is_b2b(4), 'tên role chứa dai-ly là B2B');
check(!order_customer_is_b2b(5), 'daily KHÔNG tính là B2B');
check(order_customer_is_b2b(6), 'không phân biệt hoa thường');
check(!order_customer_is_b2b(0), 'khách vãng lai là bán lẻ');
check(!order_customer_is_b2b(99), 'user không tồn tại là bán lẻ');
check(order_customer_is_b2b($GLOBALS['users'][1]), 'nhận WP_User');
check(order_is_b2b(new WC_Order(2)) && !order_is_b2b(new WC_Order(0)), 'đơn theo khách đặt');
echo "OK {$checks} checks\n";
