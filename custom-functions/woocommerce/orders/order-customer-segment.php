<?php
/**
 * Phân loại khách của đơn: B2B (đại lý / bán sỉ) hay bán lẻ. Nguồn duy nhất cho "khách B2B" — tạo đơn hộ khách
 * (PTTT mặc định), ghi chú đơn gửi SMS (plans/order-sms-notify.md ở repo ivar) và các luồng sau gọi hàm ở đây.
 * Luôn nạp (require từ order-ops-step.php). Bản chép giống hệt ở theanmarket + hithean.
 */
if (!defined('ABSPATH')) exit;

/** Cụm chữ trong khóa hoặc tên role đánh dấu khách B2B (so không phân biệt hoa thường). */
function order_customer_b2b_role_fragments(): array
{
    return ['dai-ly', 'wholesale'];
}

/** User có role (khóa hoặc tên hiển thị) chứa một trong các cụm $needles không. */
function order_customer_has_role_fragment(WP_User $user, array $needles): bool
{
    $role_names = wp_roles()->get_names();
    foreach ((array) $user->roles as $role) {
        $haystacks = [strtolower((string) $role)];
        if (isset($role_names[$role])) {
            $haystacks[] = strtolower((string) $role_names[$role]);
        }
        foreach ($needles as $needle) {
            $needle = strtolower((string) $needle);
            if ($needle === '') {
                continue;
            }
            foreach ($haystacks as $haystack) {
                if (strpos($haystack, $needle) !== false) {
                    return true;
                }
            }
        }
    }
    return false;
}

/** Khách là B2B? Nhận WP_User hoặc user ID; khách vãng lai (0 / không tồn tại) = bán lẻ. */
function order_customer_is_b2b($user): bool
{
    if (!$user instanceof WP_User) {
        $user = (int) $user > 0 ? get_userdata((int) $user) : null;
    }
    return $user instanceof WP_User && order_customer_has_role_fragment($user, order_customer_b2b_role_fragments());
}

/** Đơn của khách B2B? (theo tài khoản khách đặt đơn). */
function order_is_b2b(WC_Order $order): bool
{
    return order_customer_is_b2b((int) $order->get_customer_id());
}
