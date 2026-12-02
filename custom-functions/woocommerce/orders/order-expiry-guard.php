<?php
/**
 * Hàng cận date / thiếu HSD trong đơn — GIỐNG HỆT theanmarket ↔ hithean (sửa cả 2, test tests/order-expiry-guard.php giữ byte).
 *
 * - Nguồn HSD duy nhất: meta sản phẩm `product_expiry_date` / biến thể `product_expiry_date_variation` (biến thể trống → HSD
 *   sản phẩm cha). Mức: còn < đỏ (mặc định 90) ngày = đỏ (gồm đã hết hạn), < vàng (120) = vàng, trống / không đọc được =
 *   "chưa có HSD" → kiểm HSD thực tế trên bao bì.
 * - Bảng điều phối đơn (order-workspace.php gọi thean_expiry_workspace_box()): khung cảnh báo + ô tích từng SP — thiếu HSD
 *   "Đã kiểm HSD trên bao bì", cận date "Đã xác nhận với khách". Chưa tích đủ → khóa mờ nút in phiếu GHTK / Nhanh, PXK,
 *   nút Đăng GHTK và khung GHTK của plugin (assets/order-expiry-guard.js); máy chủ cũng chặn tạo vận đơn GHTK
 *   (filter devvn_ghtk_create_order_products) và in phiếu (admin-ajax inhoadon_ghtk) — mọi đường vào đi qua
 *   thean_expiry_blockers(). Xác nhận lưu ở meta đơn `_thean_expiry_ack` [key SP => exp, need, by, at]: HSD trên bản ghi
 *   đổi → phải tích lại. Chỉ áp cho đơn chưa giao đi (thean_expiry_guard_applies()).
 * - Báo Lark kênh `han_dung` (trống webhook = nhóm kho) khi phát sinh đơn: cron `thean_expiry_order_check` 60s sau khi tạo
 *   đơn (chờ lưu xong dòng hàng), 1 lần / đơn (meta `_thean_expiry_notified`). Trạng thái nhắc theo SP + HSD ở meta SP
 *   `_thean_expiry_alert` (+ cờ truy vấn `_thean_expiry_alert_open`); nhắc lại mỗi sáng (cron `thean_expiry_digest`) tới khi
 *   shop manager / admin bấm "Đã kiểm kê & dán nhãn" → không nhắc nữa cho đúng HSD đó (HSD đổi = lô mới, nhắc lại từ đầu).
 *   Không có kênh Telegram trong theme — chỉ Lark.
 * - Bật/tắt + ngưỡng: Cài đặt ERP → Xử lý đơn (option `thean_expiry_guard`); chưa lưu = THEAN_EXPIRY_GUARD_DEFAULT do
 *   core/module-loader.php của từng site khai (theanmarket bật, hithean tạm tắt). Tắt = không khung, không khóa, không báo.
 * Nạp mọi request (general loader): AJAX thean_expiry_guard, cron, guard GHTK / in phiếu.
 */
if (!defined('ABSPATH')) exit;

const THEAN_EXPIRY_ACK_META = '_thean_expiry_ack';
const THEAN_EXPIRY_NOTIFIED_META = '_thean_expiry_notified';
const THEAN_EXPIRY_ALERT_META = '_thean_expiry_alert';
const THEAN_EXPIRY_ALERT_OPEN = '_thean_expiry_alert_open';
const THEAN_EXPIRY_NONCE = 'thean_expiry_guard';
const THEAN_EXPIRY_DIGEST_LIMIT = 40; // SP / tin nhắc mỗi sáng, giữ tin dưới giới hạn Lark

child_theme_lark_register_channel('han_dung', [
    'label' => 'Hàng cận date / thiếu HSD', 'fallback' => 'kho', 'default_active' => true,
    'description' => 'Đơn mới có SP cận date hoặc chưa có HSD trên bản ghi → nhắc kiểm kê, dán nhãn; nhắc mỗi sáng tới khi quản lý bấm Đã xử lý',
]);

/* ------------------------------------------------------------------ */
/* Cấu hình                                                             */
/* ------------------------------------------------------------------ */

/** Cấu hình: enabled, red (ngày), yellow (ngày). Chưa lưu → mặc định của site (THEAN_EXPIRY_GUARD_DEFAULT). */
function thean_expiry_settings(): array
{
    $saved = get_option('thean_expiry_guard', null);
    $enabled = is_array($saved) ? !empty($saved['enabled']) : (defined('THEAN_EXPIRY_GUARD_DEFAULT') && THEAN_EXPIRY_GUARD_DEFAULT);
    $red = is_array($saved) && (int) ($saved['red'] ?? 0) > 0 ? (int) $saved['red'] : 90;
    $yellow = is_array($saved) && (int) ($saved['yellow'] ?? 0) > 0 ? (int) $saved['yellow'] : 120;
    return ['enabled' => $enabled, 'red' => $red, 'yellow' => max($red, $yellow)];
}

function thean_expiry_enabled(): bool
{
    return thean_expiry_settings()['enabled'];
}

/** Chỉ shop manager / admin được tắt nhắc (bấm Đã kiểm kê & dán nhãn). */
function thean_expiry_can_handle(): bool
{
    if (current_user_can('manage_options')) return true;
    $user = wp_get_current_user();
    return $user && in_array('shop_manager', (array) $user->roles, true);
}

/* ------------------------------------------------------------------ */
/* Hàm thuần                                                            */
/* ------------------------------------------------------------------ */

/** Đọc HSD dạng Y-m-d / d/m/Y / d-m-Y / Y/m/d → 'Y-m-d', không đọc được → ''. */
function thean_expiry_parse(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y', '!Y/m/d', '!Y-m-d H:i:s'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $raw, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) return $date->format('Y-m-d');
    }
    return '';
}

/**
 * Mức cảnh báo của 1 HSD so với hôm nay ('Y-m-d' theo giờ website).
 * @return array{level: string, days: ?int, date: string} level = red | yellow | missing | ok
 */
function thean_expiry_level(string $raw, string $today, int $red, int $yellow): array
{
    $ymd = thean_expiry_parse($raw);
    if ($ymd === '') return ['level' => 'missing', 'days' => null, 'date' => ''];
    $utc = new DateTimeZone('UTC');
    $days = (int) floor(((new DateTimeImmutable($ymd, $utc))->getTimestamp() - (new DateTimeImmutable($today, $utc))->getTimestamp()) / 86400);
    $level = $days < $red ? 'red' : ($days < $yellow ? 'yellow' : 'ok');
    return ['level' => $level, 'days' => $days, 'date' => DateTimeImmutable::createFromFormat('Y-m-d', $ymd, $utc)->format('d/m/Y')];
}

/** Loại xác nhận cần cho 1 mức: thiếu HSD → kiểm bao bì, cận date → xác nhận với khách. */
function thean_expiry_need(string $level): string
{
    return $level === 'missing' ? 'checked' : 'customer';
}

/** SP còn chưa được xác nhận (chưa tích, hoặc tích khi HSD / loại xác nhận khác hiện tại). */
function thean_expiry_pending(array $items, array $acks): array
{
    return array_filter($items, static function ($item) use ($acks) {
        $ack = $acks[$item['key']] ?? null;
        return !is_array($ack) || (string) ($ack['exp'] ?? '') !== $item['exp'] || ($ack['need'] ?? '') !== $item['need'];
    });
}

/** Trạng thái nhắc của SP còn hiệu lực với HSD hiện tại (HSD đổi = lô mới → trạng thái cũ bỏ). */
function thean_expiry_alert_valid(array $state, string $exp): array
{
    return isset($state['exp']) && (string) $state['exp'] === $exp ? $state : [];
}

/** Có cần báo / nhắc nữa không: chưa được quản lý đánh dấu đã xử lý cho đúng HSD này. */
function thean_expiry_alert_should_notify(array $state, string $exp): bool
{
    return empty(thean_expiry_alert_valid($state, $exp)['handled_at']);
}

/** Dòng mô tả 1 SP (dùng cả UI lẫn Lark). */
function thean_expiry_describe(array $item): string
{
    if ($item['level'] === 'missing') {
        return 'Chưa có HSD trên bản ghi' . ($item['exp'] !== '' ? ' (ghi "' . $item['exp'] . '" không đọc được)' : '') . ' — kiểm HSD thực tế trên bao bì';
    }
    $days = (int) $item['days'];
    return 'HSD ' . $item['date'] . ($item['inherited'] ? ' (HSD sản phẩm cha)' : '') . ' — ' . ($days < 0 ? 'ĐÃ HẾT HẠN ' . abs($days) . ' ngày' : 'còn ' . $days . ' ngày');
}

/* ------------------------------------------------------------------ */
/* Đọc dữ liệu                                                          */
/* ------------------------------------------------------------------ */

function thean_expiry_today(): string
{
    return (new DateTimeImmutable('now', wp_timezone()))->format('Y-m-d');
}

/** HSD trên bản ghi của SP / biến thể: [raw, inherited] — biến thể trống thì đọc HSD sản phẩm cha. */
function thean_expiry_target_raw(int $target): array
{
    $parent = (int) wp_get_post_parent_id($target);
    if ($parent && get_post_type($target) === 'product_variation') {
        $raw = trim((string) get_post_meta($target, 'product_expiry_date_variation', true));
        if ($raw !== '') return [$raw, false];
        return [trim((string) get_post_meta($parent, 'product_expiry_date', true)), true];
    }
    return [trim((string) get_post_meta($target, 'product_expiry_date', true)), false];
}

/** SP của đơn cần chú ý HSD (đỏ / vàng / thiếu), gộp dòng trùng SP. Key = 'p' . ID SP/biến thể. */
function thean_expiry_order_items(WC_Order $order): array
{
    $cfg = thean_expiry_settings();
    $today = thean_expiry_today();
    $out = [];
    foreach ($order->get_items() as $item) {
        if (!$item instanceof WC_Order_Item_Product) continue;
        $product = $item->get_product();
        if (!$product) continue;
        $target = (int) ($item->get_variation_id() ?: $item->get_product_id());
        if (!$target) continue;
        $key = 'p' . $target;
        if (isset($out[$key])) { $out[$key]['qty'] += (float) $item->get_quantity(); continue; }
        [$raw, $inherited] = thean_expiry_target_raw($target);
        $level = thean_expiry_level($raw, $today, $cfg['red'], $cfg['yellow']);
        if ($level['level'] === 'ok') continue;
        $out[$key] = [
            'key' => $key, 'target' => $target, 'name' => $item->get_name(), 'sku' => (string) $product->get_sku(),
            'qty' => (float) $item->get_quantity(), 'exp' => $raw, 'inherited' => $inherited && $raw !== '',
            'need' => thean_expiry_need($level['level']),
        ] + $level;
    }
    uasort($out, static function ($a, $b) {
        $rank = ['red' => 0, 'missing' => 1, 'yellow' => 2];
        return ($rank[$a['level']] <=> $rank[$b['level']]) ?: (($a['days'] ?? 0) <=> ($b['days'] ?? 0));
    });
    return $out;
}

function thean_expiry_acks(WC_Order $order): array
{
    $acks = $order->get_meta(THEAN_EXPIRY_ACK_META);
    return is_array($acks) ? $acks : [];
}

/** Khóa chỉ áp cho đơn chưa giao đi / chưa đóng (đơn gộp Shopee không áp). */
function thean_expiry_guard_applies(WC_Order $order): bool
{
    return thean_expiry_enabled() && $order->get_type() === 'shop_order' && (string) $order->get_meta('_spx_date') === ''
        && !in_array($order->get_status(), ['shipping', 'partial-shipping', 'delivered', 'partial-shipped', 'completed', 'cancelled', 'failed', 'refunded', 'chua-ghi-nhan', 'da-ghi-nhan', 'trash', 'checkout-draft', 'auto-draft'], true);
}

/** SP còn chặn đăng GHTK / in vận đơn của đơn. Rỗng = cho phép. Mọi đường chặn (UI + máy chủ) đi qua đây. */
function thean_expiry_blockers(WC_Order $order): array
{
    if (!thean_expiry_guard_applies($order)) return [];
    return thean_expiry_pending(thean_expiry_order_items($order), thean_expiry_acks($order));
}

function thean_expiry_block_message(WC_Order $order, array $pending): string
{
    $names = array_map(static fn($i) => $i['name'], array_slice(array_values($pending), 0, 5));
    return 'Đơn #' . $order->get_order_number() . ' có hàng cận date / chưa có HSD chưa xác nhận: ' . implode('; ', $names)
        . '. Mở bảng điều phối đơn, tích "Đã kiểm HSD" / "Đã xác nhận với khách" trước khi đăng GHTK hoặc in vận đơn.';
}

/* ------------------------------------------------------------------ */
/* Chặn ở máy chủ                                                       */
/* ------------------------------------------------------------------ */

add_filter('devvn_ghtk_create_order_products', function ($products, $main, $order) {
    if ($order instanceof WC_Order && ($pending = thean_expiry_blockers($order))) {
        $message = thean_expiry_block_message($order, $pending);
        if (wp_doing_ajax()) wp_send_json_error(['message' => $message]);
        throw new WC_Data_Exception('thean_expiry_blocked', $message);
    }
    return $products;
}, 2, 3);

/** In phiếu GHTK / Nhanh (admin-ajax inhoadon_ghtk — mọi nút in: bảng điều phối, danh sách đơn, board, xem nhanh). */
function thean_expiry_print_guard(): void
{
    if (!thean_expiry_enabled()) return;
    $ids = array_filter(array_map('absint', preg_split('/[\s,]+/', (string) wp_unslash($_REQUEST['order_id'] ?? ''))));
    $messages = [];
    foreach (array_slice($ids, 0, 200) as $id) {
        $order = wc_get_order($id);
        if ($order instanceof WC_Order && ($pending = thean_expiry_blockers($order))) {
            $messages[] = '<li>' . esc_html(thean_expiry_block_message($order, $pending)) . ' <a href="' . esc_url($order->get_edit_order_url() . '#thean-expiry-guard') . '">Mở đơn</a></li>';
        }
    }
    if (!$messages) return;
    status_header(403);
    nocache_headers();
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Chưa xác nhận HSD</title><body style="font:15px/1.5 system-ui,sans-serif;max-width:760px;margin:40px auto;padding:0 16px">'
        . '<h2 style="color:#b42318">🔒 Chưa in được vận đơn</h2><ul>' . implode('', $messages) . '</ul></body>';
    exit;
}
add_action('wp_ajax_inhoadon_ghtk', 'thean_expiry_print_guard', 0);

/* ------------------------------------------------------------------ */
/* Bảng điều phối                                                       */
/* ------------------------------------------------------------------ */

function thean_expiry_user_name(int $id): string
{
    $user = $id ? get_userdata($id) : null;
    return $user ? (string) $user->display_name : ($id ? '#' . $id : 'hệ thống');
}

/** HTML khung cảnh báo HSD (cũng trả qua AJAX để thay tại chỗ). '' khi tắt / đơn không có SP cần chú ý. */
function thean_expiry_box_html(WC_Order $order): string
{
    if (!thean_expiry_enabled()) return '';
    $items = thean_expiry_order_items($order);
    if (!$items) return '';
    $acks = thean_expiry_acks($order);
    $applies = thean_expiry_guard_applies($order);
    $pending = $applies ? thean_expiry_pending($items, $acks) : [];
    $can_handle = thean_expiry_can_handle();
    $tone = reset($items)['level']; // đã xếp đỏ → thiếu HSD → vàng
    $icons = ['red' => '🔴', 'yellow' => '🟡', 'missing' => '⚪'];
    $labels = ['red' => 'Cận date', 'yellow' => 'Sắp cận date', 'missing' => 'Chưa có HSD'];

    $html = '<div id="thean-expiry-guard" class="texp texp--' . esc_attr($tone) . '" data-order="' . esc_attr($order->get_id()) . '" data-locked="' . ($pending ? '1' : '0') . '"'
        . ' data-nonce="' . esc_attr(wp_create_nonce(THEAN_EXPIRY_NONCE)) . '" data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '">';
    $html .= '<div class="texp__head"><strong>⚠️ Hạn sử dụng cần kiểm tra</strong> ';
    if (!$applies) $html .= '<span class="texp__state">Đơn đã giao đi / đã đóng — không khóa</span>';
    elseif ($pending) $html .= '<span class="texp__state is-locked">🔒 Đang khóa đăng GHTK &amp; in vận đơn — tích xác nhận đủ ' . count($pending) . ' SP để mở</span>';
    else $html .= '<span class="texp__state is-ok">✅ Đã xác nhận đủ — mở khóa đăng GHTK &amp; in vận đơn</span>';
    $html .= '</div><ul class="texp__list">';
    foreach ($items as $item) {
        $ack = $acks[$item['key']] ?? null;
        $done = is_array($ack) && !isset($pending[$item['key']]) && (string) ($ack['exp'] ?? '') === $item['exp'] && ($ack['need'] ?? '') === $item['need'];
        $html .= '<li class="texp__item is-' . esc_attr($item['level']) . '">';
        $html .= '<div class="texp__line"><span class="texp__badge">' . $icons[$item['level']] . ' ' . esc_html($labels[$item['level']]) . '</span> <strong>' . esc_html($item['name']) . '</strong>'
            . ' <small>' . ($item['sku'] !== '' ? esc_html($item['sku']) . ' · ' : '') . '×' . esc_html(wc_stock_amount($item['qty'])) . '</small></div>';
        $html .= '<div class="texp__desc">' . esc_html(thean_expiry_describe($item)) . '</div>';
        $ack_label = $item['need'] === 'checked' ? 'Đã kiểm HSD thực tế trên bao bì' : 'Đã xác nhận với khách hàng về hàng cận date';
        $html .= '<label class="texp__ack"><input type="checkbox" data-texp-ack="' . esc_attr($item['key']) . '"' . ($done ? ' checked' : '') . '> ' . esc_html($ack_label) . '</label>';
        if ($done) $html .= ' <small class="texp__muted">· ' . esc_html(thean_expiry_user_name((int) ($ack['by'] ?? 0)) . ' ' . wp_date('d/m H:i', (int) ($ack['at'] ?? 0))) . '</small>';
        // Nhắc kho kiểm kê / dán nhãn theo SP + HSD (không theo đơn).
        $state = thean_expiry_alert_valid((array) get_post_meta($item['target'], THEAN_EXPIRY_ALERT_META, true), $item['exp']);
        $html .= '<div class="texp__alert">';
        if (!empty($state['handled_at'])) {
            $html .= '✅ Đã kiểm kê &amp; dán nhãn — ' . esc_html(thean_expiry_user_name((int) $state['handled_by']) . ' ' . wp_date('d/m/Y H:i', (int) $state['handled_at'])) . ' · không nhắc nữa';
        } else {
            $html .= '📦 Kho: kiểm kê' . ($item['level'] === 'missing' ? ', cập nhật HSD lên bản ghi' : ', dán nhãn hàng cận date') . ' — đang nhắc Lark mỗi sáng. ';
            $html .= $can_handle
                ? '<button type="button" class="button button-small" data-texp-handled="' . esc_attr($item['key']) . '">✅ Đã kiểm kê &amp; dán nhãn — tắt nhắc</button>'
                : '<span class="texp__muted">Shop manager / admin bấm "Đã xử lý" để tắt nhắc.</span>';
        }
        $html .= '</div></li>';
    }
    return $html . '</ul></div>';
}

/** Gọi trong thean_ow_render_inner (bảng điều phối) — in khung + nạp CSS/JS khóa nút. */
function thean_expiry_workspace_box(WC_Order $order): void
{
    if (!thean_expiry_enabled()) return;
    $base = '/custom-functions/woocommerce/orders/assets/order-expiry-guard';
    $dir = get_stylesheet_directory();
    wp_enqueue_style('thean-expiry-guard', get_stylesheet_directory_uri() . $base . '.css', [], (string) @filemtime($dir . $base . '.css'));
    wp_enqueue_script('thean-expiry-guard', get_stylesheet_directory_uri() . $base . '.js', [], (string) @filemtime($dir . $base . '.js'), true);
    echo thean_expiry_box_html($order); // phpcs:ignore — đã escape từng phần
}

/** Ghi dưới khóa MySQL theo đơn / SP — không khóa bằng option. */
function thean_expiry_locked(string $name, callable $callback)
{
    global $wpdb;
    $key = 'texp_' . md5($wpdb->prefix . '|' . $name);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $key)) !== 1) return new WP_Error('texp_busy', 'Đang có thao tác khác trên đơn này, thử lại.');
    try {
        return $callback();
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

/** AJAX: ack / unack (người xử lý đơn), handled (shop manager / admin). Trả HTML khung mới. */
function thean_expiry_ajax(): void
{
    check_ajax_referer(THEAN_EXPIRY_NONCE, 'nonce');
    if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message' => 'Không có quyền.'], 403);
    if (!thean_expiry_enabled()) wp_send_json_error(['message' => 'Tính năng cảnh báo HSD đang tắt.'], 400);
    $id = absint($_POST['order_id'] ?? 0);
    $op = sanitize_key($_POST['op'] ?? '');
    $key = sanitize_key($_POST['key'] ?? '');
    if ($op === 'handled' && !thean_expiry_can_handle()) wp_send_json_error(['message' => 'Chỉ shop manager / admin được đánh dấu đã xử lý.'], 403);
    $result = thean_expiry_locked('o' . $id, function () use ($id, $op, $key) {
        $order = wc_get_order($id);
        if (!$order instanceof WC_Order) return new WP_Error('texp_order', 'Không tìm thấy đơn.');
        $items = thean_expiry_order_items($order);
        $item = $items[$key] ?? null;
        if (!$item) return new WP_Error('texp_item', 'SP không còn cần xác nhận HSD (HSD vừa đổi?). Tải lại trang.');
        $uid = get_current_user_id();
        if ($op === 'ack' || $op === 'unack') {
            $acks = thean_expiry_acks($order);
            if ($op === 'ack') $acks[$key] = ['exp' => $item['exp'], 'need' => $item['need'], 'by' => $uid, 'at' => time()];
            else unset($acks[$key]);
            if ($acks) $order->update_meta_data(THEAN_EXPIRY_ACK_META, $acks); else $order->delete_meta_data(THEAN_EXPIRY_ACK_META);
            $order->save_meta_data();
            $what = $item['need'] === 'checked' ? 'đã kiểm HSD thực tế trên bao bì' : 'đã xác nhận với khách về hàng cận date';
            $order->add_order_note(($op === 'ack' ? '✅ HSD: ' . $what : '↩️ HSD: bỏ xác nhận') . ' — ' . $item['name'] . ' (' . thean_expiry_describe($item) . ')', false, true);
        } elseif ($op === 'handled') {
            $state = thean_expiry_locked('t' . $item['target'], function () use ($item, $uid, $id) {
                $state = thean_expiry_alert_valid((array) get_post_meta($item['target'], THEAN_EXPIRY_ALERT_META, true), $item['exp']);
                $state = ($state ?: ['exp' => $item['exp'], 'first_at' => time(), 'orders' => 0, 'last_order' => $id]) + ['handled_at' => 0];
                $state['level'] = $item['level']; $state['handled_at'] = time(); $state['handled_by'] = $uid;
                update_post_meta($item['target'], THEAN_EXPIRY_ALERT_META, $state);
                delete_post_meta($item['target'], THEAN_EXPIRY_ALERT_OPEN);
                return $state;
            });
            if (is_wp_error($state)) return $state;
            $order->add_order_note('📦 HSD: đã kiểm kê & dán nhãn — tắt nhắc cho ' . $item['name'] . ' (' . thean_expiry_describe($item) . ')', false, true);
        } else {
            return new WP_Error('texp_op', 'Thao tác không hợp lệ.');
        }
        return ['html' => thean_expiry_box_html($order), 'locked' => (bool) thean_expiry_blockers($order)];
    });
    if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 409);
    wp_send_json_success($result);
}
add_action('wp_ajax_thean_expiry_guard', 'thean_expiry_ajax');

/* ------------------------------------------------------------------ */
/* Báo Lark                                                             */
/* ------------------------------------------------------------------ */

function thean_expiry_schedule_check($order_id): void
{
    $order_id = (int) $order_id;
    if (!$order_id || !thean_expiry_enabled() || wp_next_scheduled('thean_expiry_order_check', [$order_id])) return;
    wp_schedule_single_event(time() + 60, 'thean_expiry_order_check', [$order_id]);
}
add_action('woocommerce_new_order', 'thean_expiry_schedule_check');
// Đơn checkout dạng nháp (Store API) chỉ thành đơn thật khi đổi trạng thái — bắt lượt đổi đầu, đơn tạo ≤ 2 ngày.
add_action('woocommerce_order_status_changed', function ($order_id, $from, $to, $order = null) {
    if (!thean_expiry_enabled() || !$order instanceof WC_Order || $order->get_meta(THEAN_EXPIRY_NOTIFIED_META) !== '') return;
    $created = $order->get_date_created();
    if ($created && $created->getTimestamp() > time() - 2 * DAY_IN_SECONDS) thean_expiry_schedule_check($order_id);
}, 20, 4);

function thean_expiry_lark_line(array $item, string $order_link = ''): string
{
    $icons = ['red' => '🔴', 'yellow' => '🟡', 'missing' => '⚪'];
    return '- ' . $icons[$item['level']] . ' **' . $item['name'] . '**' . ($item['sku'] !== '' ? ' (' . $item['sku'] . ')' : '')
        . (isset($item['qty']) ? ' ×' . wc_stock_amount($item['qty']) : '') . ' — ' . thean_expiry_describe($item) . $order_link;
}

/** Cron 60s sau khi tạo đơn: ghi trạng thái nhắc theo SP + báo Lark 1 lần / đơn (chỉ SP chưa được tắt nhắc). */
function thean_expiry_order_check($order_id): void
{
    if (!thean_expiry_enabled()) return;
    $order = wc_get_order((int) $order_id);
    if (!$order instanceof WC_Order || $order->get_meta(THEAN_EXPIRY_NOTIFIED_META) !== '' || !thean_expiry_guard_applies($order)) return;
    $notify = [];
    foreach (thean_expiry_order_items($order) as $item) {
        $state = thean_expiry_locked('t' . $item['target'], function () use ($item, $order) {
            $state = thean_expiry_alert_valid((array) get_post_meta($item['target'], THEAN_EXPIRY_ALERT_META, true), $item['exp'])
                ?: ['exp' => $item['exp'], 'first_at' => time(), 'orders' => 0, 'handled_at' => 0, 'handled_by' => 0];
            $state['orders'] = (int) $state['orders'] + 1;
            $state['last_order'] = $order->get_id();
            $state['level'] = $item['level'];
            update_post_meta($item['target'], THEAN_EXPIRY_ALERT_META, $state);
            if (empty($state['handled_at'])) update_post_meta($item['target'], THEAN_EXPIRY_ALERT_OPEN, '1');
            return $state;
        });
        if (is_wp_error($state)) { error_log('order-expiry-guard: alert lock busy for product ' . $item['target']); continue; }
        if (thean_expiry_alert_should_notify($state, $item['exp'])) $notify[] = $item;
    }
    $order->update_meta_data(THEAN_EXPIRY_NOTIFIED_META, (string) time());
    $order->save_meta_data();
    if (!$notify) return;

    child_theme_lark_load();
    $red = (bool) array_filter($notify, static fn($i) => $i['level'] === 'red');
    $error = child_theme_lark_notify('han_dung', [
        'title' => '⚠️ Đơn #' . $order->get_order_number() . ' có hàng cận date / chưa có HSD',
        'status' => $red ? 'danger' : 'warning',
        'body' => implode("\n", array_map('thean_expiry_lark_line', $notify))
            . "\n\n👉 **Kho:** kiểm kê, dán nhãn hàng cận date; SP chưa có HSD thì kiểm bao bì và cập nhật HSD lên bản ghi."
            . "\nNgười xử lý đơn tích xác nhận trong bảng điều phối trước khi đăng GHTK / in vận đơn. Shop manager / admin bấm **Đã kiểm kê & dán nhãn** để tắt nhắc.",
        'actions' => [['label' => 'Mở đơn', 'url' => $order->get_edit_order_url() . '#thean-expiry-guard', 'type' => 'primary']],
    ]);
    if ($error !== '') {
        error_log('order-expiry-guard: Lark failed for order ' . $order->get_id() . ': ' . $error);
        $order->add_order_note('⚠️ Không gửi được tin Lark cảnh báo HSD: ' . $error, false, false);
    }
}
add_action('thean_expiry_order_check', 'thean_expiry_order_check');

/** Nhắc mỗi sáng: SP còn mở (chưa tắt nhắc, HSD trên bản ghi chưa đổi). HSD đã đổi → bỏ trạng thái cũ. */
function thean_expiry_digest(): void
{
    if (!thean_expiry_enabled()) return;
    $cfg = thean_expiry_settings();
    $today = thean_expiry_today();
    $ids = get_posts(['post_type' => ['product', 'product_variation'], 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => THEAN_EXPIRY_DIGEST_LIMIT,
        'meta_key' => THEAN_EXPIRY_ALERT_OPEN, 'meta_value' => '1', 'orderby' => 'ID', 'order' => 'ASC', 'no_found_rows' => true, 'suppress_filters' => true]);
    $lines = [];
    foreach ($ids as $target) {
        $state = (array) get_post_meta($target, THEAN_EXPIRY_ALERT_META, true);
        [$raw, $inherited] = thean_expiry_target_raw((int) $target);
        $level = thean_expiry_level($raw, $today, $cfg['red'], $cfg['yellow']);
        if (!thean_expiry_alert_valid($state, $raw) || !empty($state['handled_at']) || $level['level'] === 'ok') {
            delete_post_meta($target, THEAN_EXPIRY_ALERT_OPEN); // HSD đã cập nhật (lô mới) / đã xử lý → thôi nhắc
            continue;
        }
        $product = wc_get_product($target);
        $order = !empty($state['last_order']) ? wc_get_order((int) $state['last_order']) : null;
        $link = $order ? ' · [đơn #' . $order->get_order_number() . '](' . $order->get_edit_order_url() . '#thean-expiry-guard)' : '';
        $lines[] = thean_expiry_lark_line(['name' => $product ? $product->get_name() : '#' . $target, 'sku' => $product ? (string) $product->get_sku() : '',
            'exp' => $raw, 'inherited' => $inherited && $raw !== ''] + $level, ' · ' . (int) ($state['orders'] ?? 0) . ' đơn' . $link);
    }
    if (!$lines) return;
    child_theme_lark_load();
    $error = child_theme_lark_notify('han_dung', [
        'title' => '🔁 Nhắc: ' . count($lines) . ' SP cận date / chưa có HSD chưa kiểm kê, dán nhãn',
        'status' => 'warning',
        'body' => implode("\n", $lines) . (count($ids) >= THEAN_EXPIRY_DIGEST_LIMIT ? "\n…(còn nữa)" : '')
            . "\n\nShop manager / admin mở đơn → bảng điều phối → **Đã kiểm kê & dán nhãn** để tắt nhắc.",
    ]);
    if ($error !== '') error_log('order-expiry-guard: Lark digest failed: ' . $error);
}
add_action('thean_expiry_digest', 'thean_expiry_digest');

/** Lịch nhắc 9:00 sáng (giờ website) — đặt ở admin_init, không ở hook chạy mọi request. */
add_action('admin_init', function () {
    $next = wp_next_scheduled('thean_expiry_digest');
    if (!thean_expiry_enabled()) { if ($next) wp_clear_scheduled_hook('thean_expiry_digest'); return; }
    if ($next) return;
    $at = new DateTimeImmutable('today 09:00', wp_timezone());
    if ($at->getTimestamp() <= time()) $at = $at->modify('+1 day');
    wp_schedule_event($at->getTimestamp(), 'daily', 'thean_expiry_digest');
});

/* ------------------------------------------------------------------ */
/* Cài đặt ERP → Xử lý đơn                                              */
/* ------------------------------------------------------------------ */

/** Mục "Cảnh báo HSD trong đơn" (gọi từ thean_order_ops_settings_section ở order-ops-step.php). */
function thean_expiry_settings_section(): void
{
    if (!current_user_can('manage_woocommerce')) return;
    $saved = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['thean_expiry_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['thean_expiry_nonce'])), 'thean_expiry_save')) {
        $red = max(1, absint($_POST['thean_expiry_red'] ?? 90));
        update_option('thean_expiry_guard', ['enabled' => !empty($_POST['thean_expiry_enabled']), 'red' => $red, 'yellow' => max($red, absint($_POST['thean_expiry_yellow'] ?? 120))], false);
        $saved = true;
    }
    $cfg = thean_expiry_settings();
    if ($saved) echo '<div class="notice notice-success is-dismissible"><p>✅ Đã lưu cảnh báo HSD.</p></div>';
    ?>
    <form method="post">
        <?php wp_nonce_field('thean_expiry_save', 'thean_expiry_nonce'); ?>
        <h2>Cảnh báo HSD trong đơn</h2>
        <p class="description">Bảng điều phối đơn cảnh báo SP cận date / chưa có HSD trên bản ghi, khóa đăng GHTK &amp; in vận đơn tới khi tích xác nhận;
            đơn mới có SP như vậy → báo kênh Lark "Hàng cận date / thiếu HSD" (tab Lark, trống webhook = nhóm kho), nhắc mỗi sáng tới khi shop manager / admin bấm Đã xử lý.</p>
        <table class="form-table" role="presentation"><tbody>
            <tr><th scope="row">Bật</th><td><label><input type="checkbox" name="thean_expiry_enabled" value="1" <?php checked($cfg['enabled']); ?>> Bật cảnh báo, khóa và báo Lark</label></td></tr>
            <tr><th scope="row"><label for="thean-expiry-red">Đỏ khi còn dưới</label></th><td><input type="number" min="1" id="thean-expiry-red" name="thean_expiry_red" value="<?php echo esc_attr($cfg['red']); ?>" class="small-text"> ngày</td></tr>
            <tr><th scope="row"><label for="thean-expiry-yellow">Vàng khi còn dưới</label></th><td><input type="number" min="1" id="thean-expiry-yellow" name="thean_expiry_yellow" value="<?php echo esc_attr($cfg['yellow']); ?>" class="small-text"> ngày</td></tr>
        </tbody></table>
        <?php submit_button('Lưu cảnh báo HSD'); ?>
    </form>
    <?php
}
