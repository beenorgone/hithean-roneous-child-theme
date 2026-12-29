<?php
/**
 * HPOS: helper + đọc meta đơn từ HPOS. Dùng chung theanmarket + hithean (file giống hệt nhau).
 *
 * - thean_hpos_on()             HPOS là nơi lưu chính?
 * - thean_is_shop_order_id()    ID có phải đơn bán (shop_order)? Đúng cả khi posts chỉ còn bản giữ chỗ shop_order_placehold.
 * - thean_order_edit_url()      Link sửa đơn (HPOS: admin.php?page=wc-orders&action=edit&id=…). KHÔNG dùng
 *                               get_edit_post_link() / post.php?post=… cho đơn: post shop_order_placehold không có màn sửa.
 * - thean_order_list_url()      Link danh sách đơn (+ tìm ?s=).
 * - thean_order_meta_table()    Bảng meta đơn cho SQL tự viết: ['table' => …, 'id' => 'order_id'|'post_id'].
 * - Filter get_post_metadata    Code cũ đọc get_post_meta() trên đơn → trả giá trị HPOS (Meta Box, order API, eim… chỉ
 *                               ghi HPOS). HPOS trống → để WP đọc posts như cũ (order-legacy-meta-sync.php cần đọc bản
 *                               posts để kéo sang HPOS). Chiều ghi do order-legacy-meta-sync.php lo.
 * - thean_hpos_direct()         HPOS bật + đồng bộ sang posts TẮT ("kho mới duy nhất"). Khi đó get/add/update/delete_post_meta
 *                               trên đơn (theme + plugin cũ) đọc / ghi THẲNG HPOS, không tạo dòng ở wp_postmeta; ô Meta Box
 *                               được lưu qua hook của WC. Bật lại đồng bộ → tự về cách cũ.
 */
if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Utilities\OrderUtil;

function thean_hpos_on(): bool
{
    static $on = null;
    if ($on === null) {
        if (!class_exists(OrderUtil::class) || !did_action('woocommerce_loaded')) {
            return false; // chưa chắc chắn → không cache
        }
        $on = OrderUtil::custom_orders_table_usage_is_enabled();
    }
    return $on;
}

/** HPOS là kho duy nhất: đồng bộ sang bảng posts đã tắt (bản ở posts cũ hoặc đã dọn → không đọc, không chép ngược). */
function thean_hpos_direct(): bool
{
    return thean_hpos_on() && get_option('woocommerce_custom_orders_table_data_sync_enabled') !== 'yes';
}

function thean_is_shop_order_id(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    if (class_exists(OrderUtil::class) && method_exists(OrderUtil::class, 'get_order_type')) {
        return OrderUtil::get_order_type($id) === 'shop_order';
    }
    return get_post_type($id) === 'shop_order';
}

function thean_order_edit_url(int $id): string
{
    if ($id <= 0) {
        return '';
    }
    if (class_exists(OrderUtil::class) && method_exists(OrderUtil::class, 'get_order_admin_edit_url')) {
        return (string) OrderUtil::get_order_admin_edit_url($id);
    }
    return admin_url('post.php?post=' . $id . '&action=edit');
}

function thean_order_list_url(array $args = []): string
{
    if (thean_hpos_on()) {
        if (isset($args['post_status'])) {
            $args['status'] = $args['post_status'];
            unset($args['post_status']);
        }
        return add_query_arg(array_merge(['page' => 'wc-orders'], $args), admin_url('admin.php'));
    }
    return add_query_arg(array_merge(['post_type' => 'shop_order'], $args), admin_url('edit.php'));
}

function thean_order_meta_table(): array
{
    global $wpdb;
    return thean_hpos_on()
        ? ['table' => $wpdb->prefix . 'wc_orders_meta', 'id' => 'order_id']
        : ['table' => $wpdb->postmeta, 'id' => 'post_id'];
}

/** Key bắt đầu "_" vẫn đọc từ HPOS (meta riêng, không phải cột lõi của WC). Key "_" khác (khóa _thean_*_lock, cột lõi) đi posts. */
function thean_hpos_read_private_keys(): array
{
    return (array) apply_filters('thean_hpos_read_private_keys', [
        '_order_payment_confirmation_audit', '_thean_vat_order_id', '_thean_preorder_confirm', '_thean_export_proof_skip',
        '_spx_date', '_eim_internal', '_eim_vat_request',
    ]);
}

/** Có đọc key này từ HPOS không? Hàm thuần. */
function thean_hpos_read_key(string $key, array $private_keys): bool
{
    return $key !== '' && ($key[0] !== '_' || in_array($key, $private_keys, true));
}

/**
 * ID các ô Meta Box gắn lên đơn. Meta Box lưu bằng update_post_meta → chỉ vào posts; hook dưới chép sang HPOS bằng
 * hàm của order-legacy-meta-sync.php. Thiếu bước này: filter đọc trả giá trị HPOS cũ → sửa ô mà "không ăn".
 * KHÔNG đưa vào thean_legacy_meta_keys(): reconcile duyệt mọi key đó cho từng đơn (≤2000 đơn khi Xoá cache) → quá nhiều SQL.
 */
function thean_hpos_order_metabox_keys(): array
{
    static $keys = null;
    if ($keys !== null) {
        return $keys;
    }
    if (!function_exists('rwmb_get_registry') || !did_action('init')) {
        return [];
    }
    $out = [];
    foreach (rwmb_get_registry('meta_box')->all() as $box) {
        $mb = is_object($box) && isset($box->meta_box) ? (array) $box->meta_box : [];
        if (!array_intersect((array) ($mb['post_types'] ?? []), ['shop_order', 'woocommerce_page_wc-orders'])) {
            continue;
        }
        foreach ((array) ($mb['fields'] ?? []) as $field) {
            if (!empty($field['id']) && is_string($field['id'])) {
                $out[] = $field['id'];
            }
        }
    }
    if ($out === [] && !did_action('wp_loaded')) {
        return []; // Meta Box chưa đăng ký xong → chưa cache
    }
    return $keys = array_values(array_unique($out));
}

/** Ghi post meta một ô Meta Box của đơn → chép nguyên tập giá trị sang HPOS. */
function thean_hpos_mirror_metabox_meta(int $post_id, string $key): void
{
    if ($post_id <= 0 || thean_hpos_direct() || !function_exists('thean_legacy_order_meta_assign') || thean_legacy_meta_busy()
        || in_array($key, thean_legacy_meta_keys(), true) // order-legacy-meta-sync.php tự lo
        || !in_array($key, thean_hpos_order_metabox_keys(), true) || !thean_hpos_on()
        || !in_array(get_post_type($post_id), ['shop_order', 'shop_order_placehold'], true)) {
        return;
    }
    $order = wc_get_order($post_id);
    if ($order instanceof WC_Order && thean_legacy_order_meta_assign($order, $key, thean_legacy_post_meta_raw($post_id, $key))) {
        thean_legacy_meta_save($order);
    }
}
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $thean_hpc_hook) {
    add_action($thean_hpc_hook, static function ($meta_id, $object_id, $meta_key) {
        thean_hpos_mirror_metabox_meta((int) $object_id, (string) $meta_key);
    }, 20, 3);
}
unset($thean_hpc_hook);

/**
 * Chắc chắn không phải đơn? Nhớ theo ID trong một request: một trang khách đọc meta của menu, sản phẩm, ảnh hàng chục
 * nghìn lần, bộ lọc dưới phải thoát ngay ở những lần đó. ID chưa có post → không nhớ (có thể được tạo sau).
 */
function thean_hpos_is_not_order(int $id): bool
{
    static $known = [];
    if (isset($known[$id])) {
        return true;
    }
    $type = get_post_type($id);
    if (!$type || in_array($type, ['shop_order', 'shop_order_placehold'], true)) {
        return false;
    }
    return $known[$id] = true;
}

add_filter('get_post_metadata', static function ($value, $object_id, $meta_key, $single) {
    static $busy = false;
    $object_id = (int) $object_id;
    if ($value !== null || $busy || $object_id <= 0 || !is_string($meta_key) || thean_hpos_is_not_order($object_id)
        || !(thean_hpos_read_key($meta_key, thean_hpos_read_private_keys()) || (thean_hpos_direct() && thean_hpos_direct_key($meta_key)))
        || !thean_hpos_on()
        || !in_array(get_post_type($object_id), ['shop_order', 'shop_order_placehold'], true)) {
        return $value;
    }
    $busy = true;
    try {
        $order = wc_get_order($object_id);
        if (!$order instanceof WC_Order) {
            return $value;
        }
        $values = [];
        $getter = thean_hpos_core_method($order, $meta_key, 'get');
        if ($getter !== '') {
            $core = $order->$getter('edit');
            $values = $core === null || $core === '' ? [] : [is_scalar($core) ? (string) $core : $core];
        } else {
            foreach ($order->get_meta($meta_key, false) as $meta) {
                $values[] = $meta->value;
            }
        }
    } finally {
        $busy = false;
    }
    if ($values === [] || ($single && function_exists('thean_legacy_meta_empty') && thean_legacy_meta_empty($values[0]))) {
        return $value; // HPOS trống → đọc posts như cũ
    }
    return $values; // WP tự lấy [0] khi $single
}, 5, 4);

/** Key đọc / ghi thẳng HPOS khi đồng bộ tắt: mọi key trừ khóa tạm (*_lock) và meta nội bộ của WP. Hàm thuần. */
function thean_hpos_direct_key(string $key): bool
{
    return $key !== '' && substr($key, -5) !== '_lock' && strpos($key, '_wp_') !== 0 && $key !== '_edit_last';
}

/** Key là CỘT lõi của WC (không nằm trong wc_orders_meta) → tên hàm get_ / set_ của đơn; '' nếu là meta thường. */
function thean_hpos_core_method($order, string $key, string $op): string
{
    static $map = [
        '_customer_user' => 'customer_id', '_order_key' => 'order_key', '_order_currency' => 'currency', '_order_total' => 'total',
        '_order_shipping' => 'shipping_total', '_order_shipping_tax' => 'shipping_tax', '_order_tax' => 'cart_tax',
        '_cart_discount' => 'discount_total', '_cart_discount_tax' => 'discount_tax', '_payment_method' => 'payment_method',
        '_payment_method_title' => 'payment_method_title', '_transaction_id' => 'transaction_id', '_created_via' => 'created_via',
        '_customer_ip_address' => 'customer_ip_address', '_customer_user_agent' => 'customer_user_agent', '_cart_hash' => 'cart_hash',
    ];
    static $address = '/^_(?:billing|shipping)_(?:first_name|last_name|company|address_1|address_2|city|state|postcode|country|email|phone)$/';
    $prop = $map[$key] ?? (preg_match($address, $key) ? substr($key, 1) : '');
    return $prop !== '' && is_callable([$order, $op . '_' . $prop]) ? $op . '_' . $prop : '';
}

/** Đơn bán nếu lượt ghi post meta này phải đi thẳng HPOS; null = để WP xử lý như thường. */
function thean_hpos_direct_order(int $id, $key): ?WC_Order
{
    if ($id <= 0 || !is_string($key) || !thean_hpos_direct_key($key) || !thean_hpos_direct()
        || !function_exists('thean_legacy_meta_save') || !in_array(get_post_type($id), ['shop_order', 'shop_order_placehold'], true)) {
        return null;
    }
    $order = wc_get_order($id);
    return $order instanceof WC_Order ? $order : null;
}

/**
 * add / update / delete_post_meta trên đơn → HPOS, rồi phát lại hook *_post_meta cũ (bump danh sách xuất kho, bước board…).
 * Trả về đúng kiểu của hàm WP tương ứng.
 */
function thean_hpos_direct_write(WC_Order $order, string $op, string $key, $value, $prev = '')
{
    $id     = $order->get_id();
    $setter = thean_hpos_core_method($order, $key, 'set');
    $rows   = $setter !== '' ? [] : $order->get_meta($key, false);
    $filter = $prev !== '' && $prev !== null && $prev !== false; // chỉ đụng dòng có giá trị này (như tham số cuối của WP)
    $same   = static fn($meta, $want): bool => maybe_serialize($meta->value) === maybe_serialize($want);

    if ($setter !== '') {
        $order->$setter($op === 'delete' ? '' : $value);
        $order->save();
    } elseif ($op === 'add') {
        if ($prev === true && $rows) {
            return false; // $unique
        }
        $order->add_meta_data($key, $value, false);
        thean_legacy_meta_save($order);
    } elseif ($op === 'delete') {
        $hit = array_filter($rows, static fn($m) => !$filter || (string) maybe_serialize($m->value) === (string) maybe_serialize($prev));
        if (!$hit) {
            return false;
        }
        foreach ($hit as $meta) {
            $order->delete_meta_data_by_mid($meta->id);
        }
        thean_legacy_meta_save($order);
    } else {
        $hit = array_values(array_filter($rows, static fn($m) => !$filter || $same($m, $prev)));
        if ($rows && !$hit) {
            return false;
        }
        if (count($rows) === 1 && $same($rows[array_key_first($rows)], $value)) {
            return false; // không đổi, như WP
        }
        if (!$rows) {
            $op = 'add';
            $order->add_meta_data($key, $value, false);
        }
        foreach ($hit as $meta) {
            $order->update_meta_data($key, $value, $meta->id);
        }
        thean_legacy_meta_save($order);
    }
    clean_post_cache($id);
    $past = ['add' => 'added', 'update' => 'updated', 'delete' => 'deleted'][$op];
    do_action($past . '_post_meta', $op === 'delete' ? [0] : 0, $id, $key, $value);
    return $op === 'add' ? 1 : true;
}

add_filter('add_post_metadata', static function ($check, $id, $key, $value, $unique) {
    $order = $check === null ? thean_hpos_direct_order((int) $id, $key) : null;
    return $order ? thean_hpos_direct_write($order, 'add', $key, $value, (bool) $unique) : $check;
}, 5, 5);
add_filter('update_post_metadata', static function ($check, $id, $key, $value, $prev) {
    $order = $check === null ? thean_hpos_direct_order((int) $id, $key) : null;
    return $order ? thean_hpos_direct_write($order, 'update', $key, $value, $prev) : $check;
}, 5, 5);
add_filter('delete_post_metadata', static function ($check, $id, $key, $value, $delete_all) {
    $order = $check === null && !$delete_all ? thean_hpos_direct_order((int) $id, $key) : null;
    return $order ? thean_hpos_direct_write($order, 'delete', $key, $value, $value) : $check;
}, 5, 5);

/**
 * Ô Meta Box ở trang sửa đơn: Meta Box lưu ở save_post_shop_order — hook này chỉ chạy khi WC chép đơn sang posts (đồng bộ
 * bật). Đồng bộ tắt → tự gọi lưu sau khi WC lưu đơn (ưu tiên 40). save_post() của Meta Box tự kiểm nonce.
 */
add_action('woocommerce_process_shop_order_meta', static function ($order_id) {
    if (!thean_hpos_direct() || !function_exists('rwmb_get_registry') || !current_user_can('edit_shop_orders')) {
        return;
    }
    foreach (rwmb_get_registry('meta_box')->all() as $box) {
        $types = is_object($box) && isset($box->meta_box) ? (array) ($box->meta_box['post_types'] ?? []) : [];
        if (array_intersect($types, ['shop_order', 'woocommerce_page_wc-orders']) && method_exists($box, 'save_post')) {
            $box->save_post((int) $order_id);
        }
    }
}, 60);
