<?php
if (!defined('ABSPATH')) exit;

/**
 * 💸 Phí phát sinh đơn hủy / thu hồi hàng → trừ Anxu (nếu site có Anxu) + phải thu khách cộng vào đơn sau.
 * GIỐNG HỆT theanmarket ↔ hithean (sửa thì chép cả 2 site). Anxu chỉ có ở The An Market (coupons/anxu-coupon-lifecycle.php);
 * site không có Anxu (Hithean) → thean_anxu_fee_enabled() = false: không trừ Anxu, toàn bộ phí thành phải thu.
 *
 * Khi đơn phát sinh hoàn hàng do khách hủy / thu hồi / không nhận (return_status thuộc thean_anxu_fee_return_statuses(),
 * hoặc đã nhận hàng hoàn mà đơn đã Hủy / Thất bại), nhân viên có thể trừ phí phát sinh (ship 2 chiều, phí hoàn…)
 * vào Anxu của tài khoản khách: nhập số tiền (đ) + lý do → trừ ceil(tiền / ANXU_CONVERSION_RATE) Anxu.
 *  - Số dư không đủ / khách không có tài khoản: trừ hết phần Anxu đang có (không âm), phần thiếu (đ) thành PHẢI THU khách
 *    (THEAN_ANXU_DUE_META trên đơn gốc), nhận diện theo SĐT / email của đơn gốc — không cần tài khoản → đơn tiếp theo cùng
 *    SĐT hoặc email (checkout / Trang Tạo đơn) tự có dòng phí "Phí phát sinh chưa thu — đơn #…".
 *    Xem khối "Phải thu" cuối file.
 *  - Mỗi đơn trừ 1 lần (meta THEAN_ANXU_FEE_META trên đơn). Sai → "Hoàn lại" cộng trả đúng số đã trừ + xóa phải thu rồi trừ lại.
 *  - Ghi: ghi chú đơn (nội bộ) + ghi chú riêng của khách (private_about_note, như đổi Anxu ở /tien-ich-admin).
 *
 * Đường vào (cùng AJAX `thean_anxu_fee`, op preview | apply | revert):
 *  - /quan-ly-don: nút ở cột Thao tác tiếp theo + Xem nhanh (order-universal-search.php, nhóm Hoàn).
 *  - Bảng điều phối trang sửa đơn: box ↩️ Hoàn hàng (order-workspace.php).
 * Popup: assets/order-anxu-fee.js qua window.theanFlow.prompt (order-flow-popup.js). Số dư ghi qua anxu_adjust_points().
 */

const THEAN_ANXU_FEE_META  = '_thean_anxu_fee';
const THEAN_ANXU_FEE_NONCE = 'thean_anxu_fee';
const THEAN_ANXU_FEE_MAX   = 10000000; // trần 1 lần nhập (đ) — chặn gõ thừa số 0
const THEAN_ANXU_DUE_META       = '_thean_anxu_due';       // đơn gốc: số đ còn phải thu khách
const THEAN_ANXU_DUE_ORDER_META = '_thean_anxu_due_order'; // đơn gốc: đơn đã cộng khoản phải thu (trống = còn mở)
const THEAN_ANXU_DUE_PHONE_META = '_thean_anxu_due_phone'; // đơn gốc: SĐT chuẩn 0xxxxxxxxx (khóa tra cứu phải thu)
const THEAN_ANXU_DUE_EMAIL_META = '_thean_anxu_due_email'; // đơn gốc: email chữ thường (khóa tra cứu phải thu)
const THEAN_ANXU_DUE_ITEM_META  = '_thean_anxu_due_from';  // dòng phí trên đơn sau: ID đơn gốc
const THEAN_ANXU_DUE_FEE_PREFIX = 'thean-anxu-due-';       // id phí giỏ hàng = tiền tố + ID đơn gốc

/** Trạng thái hoàn hàng do khách hủy / thu hồi / không nhận — được trừ phí vào Anxu. */
function thean_anxu_fee_return_statuses(): array
{
    return ['Cần thu hồi', 'Chờ hoàn (Thu hồi)', 'Chờ hoàn (Hủy)', 'Chờ hoàn (Không giao được)'];
}

/** Số Anxu cần trừ cho $amount đồng (làm tròn lên). Hàm thuần. */
function thean_anxu_fee_points(int $amount, int $rate): int
{
    return $amount > 0 && $rate > 0 ? (int) ceil($amount / $rate) : 0;
}

/** Kế hoạch trừ theo số dư: need / take / short (Anxu) + due (đ phải thu = phí − phần Anxu trừ được). Hàm thuần. */
function thean_anxu_fee_plan(int $amount, int $rate, int $balance): array
{
    $need = thean_anxu_fee_points($amount, $rate);
    $take = min($need, max(0, $balance));
    return ['need' => $need, 'take' => $take, 'short' => $need - $take, 'due' => thean_anxu_fee_due($amount, $rate, $need, $take)];
}

/** Số đ còn phải thu sau khi trừ $take Anxu. Trừ đủ → 0 (kể cả phần lẻ do làm tròn lên). Hàm thuần. */
function thean_anxu_fee_due(int $amount, int $rate, int $need, int $take): int
{
    return $take >= $need ? 0 : max(0, $amount - $take * $rate);
}

/** Lần trừ đã ghi trên đơn (mảng) hoặc null. */
function thean_anxu_fee_record(WC_Order $order): ?array
{
    $record = $order->get_meta(THEAN_ANXU_FEE_META);
    return is_array($record) && !empty($record['amount']) ? $record : null;
}

/**
 * Lý do đơn KHÔNG được trừ phí ('' = được). Đơn đã trừ vẫn trả '' để còn hoàn lại.
 * $return_status / $status / $has_contact (đơn có SĐT hoặc email) tách riêng để test không cần WC_Order.
 */
function thean_anxu_fee_block_reason(string $return_status, string $status, bool $has_contact): string
{
    if (!$has_contact) return 'Đơn không có SĐT / email khách — không ghi được phải thu.';
    $return_status = trim($return_status);
    if (in_array($return_status, thean_anxu_fee_return_statuses(), true)) return '';
    $received = strpos($return_status, 'Đã nhận hàng hoàn') === 0 || strpos($return_status, 'Có sự cố') !== false;
    if ($received && in_array($status, ['cancelled', 'failed'], true)) return '';
    return 'Chỉ trừ phí cho đơn hoàn do khách hủy / thu hồi / không nhận hàng.';
}

function thean_anxu_fee_order_block_reason(WC_Order $order): string
{
    if (thean_anxu_fee_record($order)) return '';
    return thean_anxu_fee_block_reason((string) $order->get_meta('return_status'), $order->get_status(), (bool) array_filter(thean_anxu_due_order_contact($order)));
}

/** Site có Anxu? (The An Market: có; Hithean: không — không có file lifecycle). */
function thean_anxu_fee_enabled(): bool
{
    return thean_anxu_fee_load_lifecycle();
}

function thean_anxu_fee_load_lifecycle(): bool
{
    if (!function_exists('anxu_adjust_points')) {
        $file = get_stylesheet_directory() . '/custom-functions/coupons/anxu-coupon-lifecycle.php';
        if (is_readable($file)) require_once $file;
    }
    return function_exists('anxu_adjust_points');
}

/** Nút ở /quan-ly-don + bảng điều phối. '' khi đơn không thuộc diện. */
function thean_anxu_fee_button(WC_Order $order, string $class = 'thean-ous-btn thean-ous-btn--hoan'): string
{
    if (!current_user_can('manage_woocommerce') || thean_anxu_fee_order_block_reason($order) !== '') return '';
    $record = thean_anxu_fee_record($order);
    $due    = !empty($record['due']) ? 'phải thu ' . number_format_i18n((int) $record['due']) . 'đ' : '';
    if (!$record) $label = thean_anxu_fee_enabled() ? '💸 Trừ phí vào Anxu' : '💸 Ghi phí phát sinh';
    elseif ((int) $record['points'] > 0) $label = '💸 Đã trừ ' . number_format_i18n((int) $record['points']) . ' Anxu' . ($due !== '' ? ' + ' . $due : '');
    else $label = '💸 ' . ($due !== '' ? ucfirst($due) : 'Phí phát sinh');
    return '<button type="button" class="' . esc_attr($class) . '" data-thean-anxu-fee data-order-id="' . esc_attr($order->get_id()) . '">' . esc_html($label) . '</button>';
}

function thean_anxu_fee_preview(WC_Order $order): array
{
    $customer_id = (int) $order->get_customer_id();
    $user   = $customer_id ? get_userdata($customer_id) : null;
    $loaded = thean_anxu_fee_load_lifecycle();
    return [
        'anxu'     => $loaded, // site có Anxu (theanmarket) — Hithean: chỉ ghi phải thu
        'block'    => thean_anxu_fee_order_block_reason($order),
        'customer' => $user ? trim($user->display_name . ' · #' . $customer_id) : trim($order->get_formatted_billing_full_name() . ($loaded ? ' (không có tài khoản — không trừ Anxu)' : '')),
        'balance'  => $loaded && $customer_id ? anxu_get_points_balance($customer_id) : 0,
        'rate'     => defined('ANXU_CONVERSION_RATE') ? (int) ANXU_CONVERSION_RATE : 0,
        'record'   => thean_anxu_fee_record($order),
        'return'   => (string) $order->get_meta('return_status'),
        'due'      => thean_anxu_due_state($order), // phải thu của chính đơn này
        'dues'     => array_sum(thean_anxu_due_open(thean_anxu_due_order_contact($order))), // tổng phải thu đang mở cùng SĐT / email
    ];
}

/** Khóa theo đơn: bấm 2 lần / 2 người cùng lúc không trừ 2 lần. */
function thean_anxu_fee_with_lock(int $order_id, callable $fn, int $wait = 0): array
{
    global $wpdb;
    $lock = 'thean_anxu_fee_' . md5($wpdb->prefix . '|' . $order_id);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait))) return [false, 'Đơn đang được xử lý, thử lại sau vài giây.'];
    try {
        return $fn();
    } finally {
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function thean_anxu_fee_actor(): string
{
    $user = wp_get_current_user();
    return $user && $user->exists() ? $user->display_name : 'Hệ thống';
}

function thean_anxu_fee_apply(int $order_id, int $amount, string $reason): array
{
    if ($amount <= 0 || $amount > THEAN_ANXU_FEE_MAX) return [false, 'Nhập số tiền phí từ 1đ tới ' . number_format_i18n(THEAN_ANXU_FEE_MAX) . 'đ.'];
    if ($reason === '') return [false, 'Nhập lý do / khoản phí.'];
    return thean_anxu_fee_with_lock($order_id, static function () use ($order_id, $amount, $reason) {
        $order = wc_get_order($order_id); // đọc lại trong khóa
        if (!$order instanceof WC_Order) return [false, 'Không tìm thấy đơn hàng.'];
        if (thean_anxu_fee_record($order)) return [false, 'Đơn đã ghi phí phát sinh — hủy / hoàn lại trước nếu cần ghi lại.'];
        if (($block = thean_anxu_fee_order_block_reason($order)) !== '') return [false, $block];
        $customer_id = (int) $order->get_customer_id();
        $anxu = thean_anxu_fee_enabled();
        $rate = $anxu ? (int) ANXU_CONVERSION_RATE : 1; // không có Anxu: số dư 0 → toàn bộ phí thành phải thu
        $plan = thean_anxu_fee_plan($amount, $rate, $anxu && $customer_id ? anxu_get_points_balance($customer_id) : 0);
        $no   = $order->get_order_number();
        $when = current_time('mysql');
        $taken = 0;
        $res   = null;
        if ($plan['take'] > 0) {
            $res = anxu_adjust_points($customer_id, -$plan['take'], "{$when} - " . thean_anxu_fee_actor() . " - trừ {$plan['take']} Anxu phí phát sinh đơn #{$no}: {$reason}");
            if (is_wp_error($res)) return [false, $res->get_error_message()];
            $taken = -$res['applied'];
        }
        $due = thean_anxu_fee_due($amount, $rate, $plan['need'], $taken); // tính lại theo số thực trừ (số dư có thể vừa đổi)
        $order->update_meta_data(THEAN_ANXU_FEE_META, [
            'points' => $taken, 'need' => $plan['need'], 'amount' => $amount, 'rate' => $rate, 'due' => $due,
            'reason' => $reason, 'user_id' => $customer_id, 'by' => get_current_user_id(), 'at' => $when,
        ]);
        $msg = $res
            ? sprintf('💸 Trừ %s Anxu (phí phát sinh %sđ) của khách #%d: %s. Số dư %s → %s Anxu.',
                number_format_i18n($taken), number_format_i18n($amount), $customer_id, $reason, number_format_i18n($res['before']), number_format_i18n($res['after']))
            : sprintf('💸 Phí phát sinh %sđ: %s.%s', number_format_i18n($amount), $reason, !$anxu ? '' : ($customer_id ? ' Khách #' . $customer_id . ' có 0 Anxu.' : ' Khách không có tài khoản Anxu.'));
        if ($due > 0) {
            $contact = thean_anxu_due_order_contact($order);
            $order->update_meta_data(THEAN_ANXU_DUE_META, $due);
            $order->update_meta_data(THEAN_ANXU_DUE_PHONE_META, $contact['phone']); // khóa tra cứu đã chuẩn hóa (SĐT gốc vẫn ở billing)
            $order->update_meta_data(THEAN_ANXU_DUE_EMAIL_META, $contact['email']);
            $order->delete_meta_data(THEAN_ANXU_DUE_ORDER_META);
            $msg .= sprintf(' Phải thu khách %sđ — tự cộng vào đơn tiếp theo cùng %s.', number_format_i18n($due), implode(' / ', array_filter([$contact['phone'] ? 'SĐT ' . $contact['phone'] : '', $contact['email'] ? 'email ' . $contact['email'] : ''])));
            if ($customer_id && function_exists('anxu_append_private_note')) {
                anxu_append_private_note($customer_id, "{$when} - " . thean_anxu_fee_actor() . " - phải thu {$due}đ phí phát sinh đơn #{$no} (cộng vào đơn tiếp theo)");
            }
        }
        $order->add_order_note($msg, false, true);
        $order->save();
        return [true, $msg];
    });
}

function thean_anxu_fee_revert(int $order_id, string $reason): array
{
    if ($reason === '') return [false, 'Nhập lý do hoàn lại.'];
    return thean_anxu_fee_with_lock($order_id, static function () use ($order_id, $reason) {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) return [false, 'Không tìm thấy đơn hàng.'];
        $record = thean_anxu_fee_record($order);
        if (!$record) return [false, 'Đơn chưa ghi phí phát sinh.'];
        $due = thean_anxu_due_state($order);
        if ($due['order']) {
            return [false, sprintf('Phần phải thu %sđ đã cộng vào đơn #%s — gỡ dòng phí ở đơn đó trước rồi hoàn lại.', number_format_i18n($due['amount']), $due['order_number'])];
        }
        $points = (int) $record['points'];
        $user_id = (int) $record['user_id'];
        $no  = $order->get_order_number();
        $msg = '↩️ Hủy trừ phí phát sinh: ' . $reason . '.';
        if ($points > 0) {
            if (!thean_anxu_fee_enabled()) return [false, 'Thiếu module Anxu — không hoàn được ' . $points . ' Anxu.'];
            $res = anxu_adjust_points($user_id, $points, current_time('mysql') . ' - ' . thean_anxu_fee_actor() . " - hoàn {$points} Anxu đã trừ phí đơn #{$no}: {$reason}");
            if (is_wp_error($res)) return [false, $res->get_error_message()];
            $msg .= sprintf(' Hoàn lại %s Anxu cho khách #%d (số dư %s → %s Anxu).',
                number_format_i18n($points), $user_id, number_format_i18n($res['before']), number_format_i18n($res['after']));
        }
        if ($due['amount'] > 0) $msg .= sprintf(' Xóa phải thu %sđ.', number_format_i18n($due['amount']));
        $order->delete_meta_data(THEAN_ANXU_FEE_META);
        $order->delete_meta_data(THEAN_ANXU_DUE_META);
        $order->delete_meta_data(THEAN_ANXU_DUE_PHONE_META);
        $order->delete_meta_data(THEAN_ANXU_DUE_EMAIL_META);
        $order->add_order_note($msg, false, true);
        $order->save();
        return [true, $msg];
    });
}

add_action('wp_ajax_thean_anxu_fee', 'thean_anxu_fee_ajax');
function thean_anxu_fee_ajax(): void
{
    check_ajax_referer(THEAN_ANXU_FEE_NONCE, 'nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'Không có quyền.'], 403);
    $order_id = absint($_POST['order_id'] ?? 0);
    $order    = $order_id ? wc_get_order($order_id) : null;
    if (!$order instanceof WC_Order) wp_send_json_error(['message' => 'Không tìm thấy đơn hàng.'], 404);
    $reason = sanitize_text_field(wp_unslash($_POST['reason'] ?? ''));
    switch (sanitize_key($_POST['op'] ?? '')) {
        case 'preview':
            wp_send_json_success(thean_anxu_fee_preview($order));
        case 'apply':
            [$ok, $message] = thean_anxu_fee_apply($order_id, absint(preg_replace('/\D+/', '', (string) wp_unslash($_POST['amount'] ?? ''))), $reason);
            break;
        case 'revert':
            [$ok, $message] = thean_anxu_fee_revert($order_id, $reason);
            break;
        default:
            wp_send_json_error(['message' => 'Thao tác không hợp lệ.']);
    }
    $ok ? wp_send_json_success(['message' => $message]) : wp_send_json_error(['message' => $message]);
}

/** Nạp popup — gọi từ thean_flow_popup_enqueue() (order-ops-step.php), cần window.theanFlow. */
function thean_anxu_fee_enqueue(bool $reload): void
{
    $dir = get_stylesheet_directory() . '/custom-functions/woocommerce/orders/assets/';
    $uri = get_stylesheet_directory_uri() . '/custom-functions/woocommerce/orders/assets/';
    wp_enqueue_script('thean-order-anxu-fee', $uri . 'order-anxu-fee.js', ['thean-order-flow-popup'], (string) @filemtime($dir . 'order-anxu-fee.js'), true);
    wp_add_inline_script('thean-order-anxu-fee', 'window.theanAnxuFeeCfg = ' . wp_json_encode([
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce(THEAN_ANXU_FEE_NONCE),
        'reload'  => $reload,
    ]) . ';', 'before');
}

// ================= Phải thu khách: phần phí Anxu không đủ trừ =================
//
// Một sự thật: meta trên ĐƠN GỐC (đơn hủy / thu hồi có phí):
//   THEAN_ANXU_DUE_META (đ phải thu) · THEAN_ANXU_DUE_ORDER_META (đơn đã cộng khoản này) · THEAN_ANXU_DUE_SETTLED_META (lúc tất toán).
// Vòng đời: mở (chỉ có DUE) → đã cộng vào đơn Y (DUE_ORDER = Y) → tất toán khi Y đã thanh toán / hoàn thành (SETTLED)
// — tất toán xong không còn là phải thu, không cộng vào đơn nào nữa.
// Y Hủy / Thất bại / Hoàn tiền / xóa, hoặc gỡ dòng phí khỏi Y (chưa tất toán) → mở lại, đơn sau của khách tự cộng lại.
//
// Cộng vào đơn: phí giỏ hàng (woocommerce_cart_calculate_fees) cho khách đang đăng nhập ở checkout và cho khách đích ở Trang
// Tạo đơn (mạo danh khách lúc tính giỏ). Phí id = THEAN_ANXU_DUE_FEE_PREFIX + ID đơn gốc → dòng phí trên đơn mang meta
// THEAN_ANXU_DUE_ITEM_META (hook woocommerce_checkout_create_order_fee_item — Trang Tạo đơn gọi cả khi sửa đơn) → ghi nhận
// ở woocommerce_after_order_object_save.

const THEAN_ANXU_DUE_SETTLED_META = '_thean_anxu_due_settled';

/** Trạng thái đơn sau làm khoản phải thu mở lại (tiền chưa / không thu được). */
function thean_anxu_due_void_statuses(): array
{
    return ['cancelled', 'failed', 'refunded', 'trash'];
}

/** Trạng thái phải thu của 1 đơn gốc: amount (đ), order (ID đơn đã cộng, 0 = còn mở), order_number, settled (thời điểm). */
function thean_anxu_due_state(WC_Order $order): array
{
    $amount = (int) $order->get_meta(THEAN_ANXU_DUE_META);
    $to     = (int) $order->get_meta(THEAN_ANXU_DUE_ORDER_META);
    $target = $to ? wc_get_order($to) : null;
    return [
        'amount'       => $amount,
        'order'        => $to,
        'order_number' => $target instanceof WC_Order ? $target->get_order_number() : ($to ? (string) $to : ''),
        'settled'      => (string) $order->get_meta(THEAN_ANXU_DUE_SETTLED_META),
    ];
}

/** ID đơn gốc từ id phí giỏ hàng ('' / không đúng dạng → 0). Hàm thuần. */
function thean_anxu_due_fee_source(string $fee_id): int
{
    return preg_match('/^' . preg_quote(THEAN_ANXU_DUE_FEE_PREFIX, '/') . '(\d+)$/', $fee_id, $m) ? (int) $m[1] : 0;
}

/** Đơn đã thanh toán / hoàn thành? Dùng chung luật của bảng điều phối (thean_ow_payment_state). */
function thean_anxu_due_order_paid(WC_Order $order): bool
{
    if (!function_exists('thean_ow_payment_state')) require_once __DIR__ . '/order-workspace.php';
    return $order->get_status() === 'completed' || !empty(thean_ow_payment_state($order)['done']);
}

/**
 * Khoản phải thu cần cộng vào giỏ: [ID đơn gốc => đ]. Gồm khoản đang mở của khách + khoản đã cộng vào đơn đang sửa
 * ($editing_id, Trang Tạo đơn) để lưu lại đơn không làm rơi dòng phí. Không lấy khoản của chính đơn đang sửa.
 */
function thean_anxu_due_for_cart(array $contact, int $editing_id = 0): array
{
    $dues = thean_anxu_due_open($contact);
    if ($editing_id > 0) {
        $ids = wc_get_orders(['limit' => 20, 'return' => 'ids', 'type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses()),
            'meta_query' => [['key' => THEAN_ANXU_DUE_ORDER_META, 'value' => (string) $editing_id]]]);
        foreach ($ids as $id) {
            $src = wc_get_order($id);
            if ($src instanceof WC_Order && ($amount = (int) $src->get_meta(THEAN_ANXU_DUE_META)) > 0) $dues[(int) $id] = $amount;
        }
        unset($dues[$editing_id]);
    }
    ksort($dues);
    return $dues;
}

/**
 * Khóa nhận diện khách: SĐT chuẩn 0xxxxxxxxx (thean_phone_variants — order-internal-flow.php) + email chữ thường.
 * Không hợp lệ → ''. Hàm thuần (trừ thean_phone_variants cũng thuần).
 */
function thean_anxu_due_contact(string $phone, string $email): array
{
    $variants = function_exists('thean_phone_variants') ? thean_phone_variants($phone) : [];
    $email = strtolower(trim($email));
    return ['phone' => $variants[0] ?? '', 'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : ''];
}

function thean_anxu_due_order_contact(WC_Order $order): array
{
    return thean_anxu_due_contact($order->get_billing_phone() ?: $order->get_shipping_phone(), $order->get_billing_email());
}

/**
 * Khóa nhận diện của giỏ đang tính: [phones[], emails[]]. Nguồn: form checkout đang gửi (billing_phone / billing_email, hoặc
 * post_data của update_order_review) → WC()->customer (Trang Tạo đơn đặt từ payload) → tài khoản đang đăng nhập.
 */
function thean_anxu_due_cart_contacts(): array
{
    $pairs = [];
    $posted = [];
    if (isset($_POST['post_data']) && is_string($_POST['post_data'])) parse_str(wp_unslash($_POST['post_data']), $posted);
    foreach ([$_POST, $posted] as $src) {
        if (isset($src['billing_phone']) || isset($src['billing_email'])) {
            $pairs[] = [sanitize_text_field(wp_unslash((string) ($src['billing_phone'] ?? ''))), sanitize_email(wp_unslash((string) ($src['billing_email'] ?? '')))];
        }
    }
    if (function_exists('WC') && WC()->customer) $pairs[] = [(string) WC()->customer->get_billing_phone(), (string) WC()->customer->get_billing_email()];
    $user_id = get_current_user_id();
    if ($user_id && ($user = get_userdata($user_id))) $pairs[] = [(string) get_user_meta($user_id, 'billing_phone', true), (string) $user->user_email];
    $out = ['phones' => [], 'emails' => []];
    foreach ($pairs as [$phone, $email]) {
        $c = thean_anxu_due_contact($phone, $email);
        if ($c['phone'] !== '') $out['phones'][$c['phone']] = true;
        if ($c['email'] !== '') $out['emails'][$c['email']] = true;
    }
    return ['phones' => array_keys($out['phones']), 'emails' => array_keys($out['emails'])];
}

/**
 * Khoản phải thu đang mở theo SĐT / email: [ID đơn gốc => đ]. $contact: ['phone' => '', 'email' => ''] (1 khách) hoặc
 * ['phones' => [], 'emails' => []]. Cache trong request (giỏ tính lại nhiều lần).
 */
function thean_anxu_due_open(array $contact, bool $fresh = false): array
{
    static $cache = [];
    $phones = array_values(array_filter(array_merge((array) ($contact['phones'] ?? []), [(string) ($contact['phone'] ?? '')])));
    $emails = array_values(array_filter(array_merge((array) ($contact['emails'] ?? []), [(string) ($contact['email'] ?? '')])));
    if (!$phones && !$emails) return [];
    $key = md5(wp_json_encode([$phones, $emails]));
    if (!$fresh && isset($cache[$key])) return $cache[$key];
    $match = ['relation' => 'OR'];
    if ($phones) $match[] = ['key' => THEAN_ANXU_DUE_PHONE_META, 'value' => $phones, 'compare' => 'IN'];
    if ($emails) $match[] = ['key' => THEAN_ANXU_DUE_EMAIL_META, 'value' => $emails, 'compare' => 'IN'];
    $ids = wc_get_orders(['limit' => 20, 'return' => 'ids', 'type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses()),
        'meta_query' => [
            'relation' => 'AND',
            ['key' => THEAN_ANXU_DUE_META, 'compare' => 'EXISTS'],
            ['key' => THEAN_ANXU_DUE_ORDER_META, 'compare' => 'NOT EXISTS'],
            $match,
        ]]);
    $dues = [];
    foreach ($ids as $id) {
        $src = wc_get_order($id);
        if ($src instanceof WC_Order && ($amount = (int) $src->get_meta(THEAN_ANXU_DUE_META)) > 0) $dues[(int) $id] = $amount;
    }
    return $cache[$key] = $dues;
}

function thean_anxu_due_fee_name(int $source_id): string
{
    $src = wc_get_order($source_id);
    return 'Phí phát sinh chưa thu — đơn #' . ($src instanceof WC_Order ? $src->get_order_number() : $source_id);
}

// Cộng phải thu vào giỏ (sau phí tay của Trang Tạo đơn, ưu tiên 1000).
add_action('woocommerce_cart_calculate_fees', function ($cart) {
    if (!$cart instanceof WC_Cart || $cart->is_empty()) return;
    $editing = function_exists('order_creator_state') ? (int) (order_creator_state()['editing_order_id'] ?? 0) : 0;
    foreach (thean_anxu_due_for_cart(thean_anxu_due_cart_contacts(), $editing) as $source_id => $amount) {
        $cart->fees_api()->add_fee(['id' => THEAN_ANXU_DUE_FEE_PREFIX . $source_id, 'name' => thean_anxu_due_fee_name($source_id), 'amount' => $amount, 'taxable' => false]);
    }
}, 1010);

// Checkout cổ điển: WooCommerce chỉ tính lại giỏ khi đổi địa chỉ — đổi SĐT / email cũng tính lại để hiện / bỏ dòng phải thu.
add_action('wp_footer', function () {
    if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page()) return;
    echo "<script>jQuery(function($){ $(document.body).on('change', '#billing_phone, #billing_email', function(){ $(document.body).trigger('update_checkout'); }); });</script>";
}, 50);

// Dòng phí trên đơn nhớ đơn gốc (checkout cổ điển / Store API / Trang Tạo đơn).
add_action('woocommerce_checkout_create_order_fee_item', function ($item, $fee_key, $fee) {
    $source = thean_anxu_due_fee_source((string) (is_object($fee) && isset($fee->id) ? $fee->id : $fee_key));
    if ($source && $item instanceof WC_Order_Item_Fee) $item->update_meta_data(THEAN_ANXU_DUE_ITEM_META, $source);
}, 30, 3);

/** [ID đơn gốc => item id] các dòng phải thu trên đơn. */
function thean_anxu_due_fee_items(WC_Order $order): array
{
    $out = [];
    foreach ($order->get_items('fee') as $item_id => $item) {
        $source = (int) $item->get_meta(THEAN_ANXU_DUE_ITEM_META);
        if ($source) $out[$source] = (int) $item_id;
    }
    return $out;
}

/** Ghi nhận / tất toán khoản phải thu theo đơn sau $order. Chạy sau mỗi lần lưu đơn có dòng phải thu. */
function thean_anxu_due_sync(WC_Order $order): void
{
    static $running = [];
    $id = $order->get_id();
    if (!$id || isset($running[$id]) || $order->get_type() !== 'shop_order') return;
    $items = thean_anxu_due_fee_items($order);
    // Đơn nháp checkout (Store API lưu nháp liên tục khi khách đang điền) chưa giữ khoản phải thu — bỏ giỏ thì không bị kẹt.
    if (!$items || in_array($order->get_status(), array_merge(thean_anxu_due_void_statuses(), ['checkout-draft', 'auto-draft', 'draft']), true)) return;
    $running[$id] = true;
    try {
        $paid = thean_anxu_due_order_paid($order);
        foreach ($items as $source_id => $item_id) {
            [$ok, $msg] = thean_anxu_fee_with_lock($source_id, static function () use ($source_id, $order, $item_id, $paid) {
                $src = wc_get_order($source_id);
                if (!$src instanceof WC_Order || $src->get_id() === $order->get_id()) return [true, ''];
                $amount = (int) $src->get_meta(THEAN_ANXU_DUE_META);
                $to     = (int) $src->get_meta(THEAN_ANXU_DUE_ORDER_META);
                $no     = $order->get_order_number();
                if ($amount <= 0) return [true, ''];
                if ($to && $to !== $order->get_id()) {
                    // Đã cộng vào đơn khác (2 đơn tạo cùng lúc): gỡ khỏi đơn này để khách không trả 2 lần.
                    $order->remove_item($item_id);
                    $order->calculate_totals(false);
                    $order->add_order_note(sprintf('⚠️ Gỡ dòng phải thu %sđ của đơn #%s: khoản này đã cộng vào đơn #%d.', number_format_i18n($amount), $src->get_order_number(), $to));
                    $order->save();
                    return [true, ''];
                }
                if (!$to) {
                    $src->update_meta_data(THEAN_ANXU_DUE_ORDER_META, $order->get_id());
                    $src->add_order_note(sprintf('💸 Phải thu %sđ đã cộng vào đơn #%s.', number_format_i18n($amount), $no));
                    $order->add_order_note(sprintf('💸 Đơn có dòng phải thu %sđ (phí phát sinh đơn #%s).', number_format_i18n($amount), $src->get_order_number()));
                }
                if ($paid && (string) $src->get_meta(THEAN_ANXU_DUE_SETTLED_META) === '') {
                    $src->update_meta_data(THEAN_ANXU_DUE_SETTLED_META, current_time('mysql'));
                    $src->add_order_note(sprintf('✅ Đã thu %sđ phải thu qua đơn #%s (đã thanh toán / hoàn thành) — xóa khỏi phải thu khách.', number_format_i18n($amount), $no));
                }
                $src->save();
                return [true, ''];
            }, 5);
            if (!$ok) error_log(sprintf('[anxu-due] không ghi nhận được phải thu đơn #%d → đơn #%d: %s', $source_id, $id, $msg));
        }
    } finally {
        unset($running[$id]);
    }
}
add_action('woocommerce_after_order_object_save', function ($order) {
    if ($order instanceof WC_Order) thean_anxu_due_sync($order);
}, 30);

/** Mở lại các khoản đã cộng vào đơn $order_id (chưa tất toán; $force = cả đã tất toán — đơn sau bị hủy / hoàn tiền). */
function thean_anxu_due_release(int $order_id, string $why, bool $force = false, array $only = []): void
{
    if ($order_id <= 0) return;
    $ids = wc_get_orders(['limit' => 20, 'return' => 'ids', 'type' => 'shop_order', 'status' => array_keys(wc_get_order_statuses()),
        'meta_query' => [['key' => THEAN_ANXU_DUE_ORDER_META, 'value' => (string) $order_id]]]);
    foreach ($ids as $source_id) {
        if ($only && !in_array((int) $source_id, $only, true)) continue;
        thean_anxu_fee_with_lock((int) $source_id, static function () use ($source_id, $order_id, $why, $force) {
            $src = wc_get_order($source_id);
            if (!$src instanceof WC_Order || (int) $src->get_meta(THEAN_ANXU_DUE_ORDER_META) !== $order_id) return [true, ''];
            if (!$force && (string) $src->get_meta(THEAN_ANXU_DUE_SETTLED_META) !== '') return [true, ''];
            $src->delete_meta_data(THEAN_ANXU_DUE_ORDER_META);
            $src->delete_meta_data(THEAN_ANXU_DUE_SETTLED_META);
            $src->add_order_note(sprintf('↩️ Phải thu %sđ mở lại (đơn #%d %s) — sẽ cộng vào đơn tiếp theo của khách.', number_format_i18n((int) $src->get_meta(THEAN_ANXU_DUE_META)), $order_id, $why));
            $src->save();
            return [true, ''];
        }, 5);
    }
}

add_action('woocommerce_order_status_changed', function ($order_id, $from, $to) {
    if (in_array($to, thean_anxu_due_void_statuses(), true)) thean_anxu_due_release((int) $order_id, 'chuyển ' . $to, true);
}, 30, 3);
add_action('woocommerce_before_delete_order', function ($order_id) { thean_anxu_due_release((int) $order_id, 'bị xóa', true); });
add_action('woocommerce_trash_order', function ($order_id) { thean_anxu_due_release((int) $order_id, 'vào thùng rác', true); });

// Gỡ dòng phải thu khỏi đơn (sửa đơn / xóa dòng): nhớ lại, cuối request mới mở lại nếu đơn không còn dòng đó
// (Trang Tạo đơn xóa hết dòng rồi thêm lại khi lưu — không mở / cộng lại vô ích).
add_action('woocommerce_before_delete_order_item', function ($item_id) {
    $source = function_exists('wc_get_order_item_meta') ? (int) wc_get_order_item_meta($item_id, THEAN_ANXU_DUE_ITEM_META, true) : 0;
    if (!$source || !class_exists('WC_Order_Factory')) return;
    $item = WC_Order_Factory::get_order_item($item_id);
    if (!$item) return;
    $GLOBALS['thean_anxu_due_removed'][(int) $item->get_order_id()][] = $source;
    if (empty($GLOBALS['thean_anxu_due_shutdown'])) {
        $GLOBALS['thean_anxu_due_shutdown'] = true;
        add_action('shutdown', 'thean_anxu_due_check_removed', 5);
    }
});
function thean_anxu_due_check_removed(): void
{
    foreach ((array) ($GLOBALS['thean_anxu_due_removed'] ?? []) as $order_id => $sources) {
        $order = wc_get_order($order_id);
        $still = $order instanceof WC_Order ? array_keys(thean_anxu_due_fee_items($order)) : [];
        $gone  = array_values(array_diff(array_map('intval', $sources), $still));
        if ($gone) thean_anxu_due_release((int) $order_id, 'đã gỡ dòng phí', false, $gone);
    }
    $GLOBALS['thean_anxu_due_removed'] = [];
}
