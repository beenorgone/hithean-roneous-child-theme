<?php
/**
 * Đối chiếu GHTK hằng ngày, dùng cấu hình và bộ ánh xạ công khai của DevVN.
 * GIỐNG HỆT Hithean ↔ Theanmarket; sửa bản gốc Hithean rồi chạy tools/ghtk-sync.php.
 * Giữ tên hithean_* để tương thích dữ liệu/lịch cũ; mỗi site có DB/options riêng.
 * Hàng đợi/kết quả theo đơn nằm trong bảng riêng (UTC epoch, giữ 90 ngày).
 * Option chỉ giữ cấu hình và một con trỏ lượt chạy, không chứa hàng đợi/lịch sử.
 */
if (!defined('ABSPATH')) exit;

const HITHEAN_GHTK_SYNC_HOOK = 'hithean_ghtk_sync_tick';
const HITHEAN_GHTK_SYNC_VERSION = '1'; // v1: hàng đợi bền vững + kết quả một dòng/đơn/lượt.

/** Trả cấu hình nhỏ, mặc định tắt; không sao chép token hoặc mapping của DevVN. */
function hithean_ghtk_sync_config(): array
{
    return array_merge(['enabled' => false, 'hour' => 6], (array) get_option('hithean_ghtk_sync_config', []));
}

/** Tên bảng hàng đợi/kết quả do module này sở hữu. */
function hithean_ghtk_sync_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'hithean_ghtk_sync';
}

/** Cài schema idempotent khi bắt đầu lượt, không kiểm bảng trên mọi request. */
function hithean_ghtk_sync_install(): bool
{
    global $wpdb;
    if (get_option('hithean_ghtk_sync_schema') === HITHEAN_GHTK_SYNC_VERSION) return true;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = hithean_ghtk_sync_table();
    // Truy vấn: run_id + state + id; state + due_at + id; created_at để dọn log.
    dbDelta("CREATE TABLE {$table} (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        run_id varchar(36) NOT NULL,
        order_id bigint unsigned NOT NULL,
        state varchar(16) NOT NULL DEFAULT 'pending',
        attempts tinyint unsigned NOT NULL DEFAULT 0,
        due_at bigint unsigned NOT NULL DEFAULT 0,
        created_at bigint unsigned NOT NULL,
        updated_at bigint unsigned NOT NULL,
        before_status varchar(32) NOT NULL DEFAULT '',
        after_status varchar(32) NOT NULL DEFAULT '',
        carrier_status varchar(12) NOT NULL DEFAULT '',
        message varchar(191) NOT NULL DEFAULT '',
        PRIMARY KEY  (id),
        UNIQUE KEY run_order (run_id,order_id),
        KEY run_state (run_id,state,id),
        KEY state_due (state,due_at,id),
        KEY created_at (created_at,id)
    ) {$wpdb->get_charset_collate()};");
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($exists !== $table) {
        error_log('GHTK sync schema: ' . $wpdb->last_error);
        return false;
    }
    update_option('hithean_ghtk_sync_schema', HITHEAN_GHTK_SYNC_VERSION, false);
    return true;
}

/** Khóa dùng chung worker/webhook; MySQL tự nhả khi kết nối chết. */
function hithean_ghtk_sync_lock(bool $release = false): bool
{
    global $wpdb;
    $name = 'ghtk_sync_' . md5($wpdb->prefix . '|' . get_current_blog_id());
    return (int) $wpdb->get_var($wpdb->prepare($release ? 'SELECT RELEASE_LOCK(%s)' : 'SELECT GET_LOCK(%s, 0)', $name)) === 1;
}

/** Xác nhận phụ thuộc thật; thiếu plugin/config thì từ chối tự đổi trạng thái. */
function hithean_ghtk_sync_ready(): bool
{
    return function_exists('devvn_ghtk') && function_exists('ghtk_api')
        && is_callable([devvn_ghtk(), 'get_options'])
        && is_callable([devvn_ghtk(), 'set_sync_ghtk_status'])
        && is_callable([ghtk_api(), 'ghtk_status'])
        && (bool) devvn_ghtk()->get_options('token_key');
}

/** Định danh giữ nguyên khi GHTK đổi tuyến: mã shop + số cuối mã vận đơn. */
function hithean_ghtk_sync_identity(string $label): string
{
    return preg_match('/^(S\d+)\.[A-Za-z0-9.\-]+\.(\d+)$/D', trim($label), $m) ? $m[1] . '.' . $m[2] : '';
}

/**
 * Đọc vận đơn DevVN qua WC CRUD (HPOS-safe), không ghi metadata nội bộ plugin.
 * Bản 2.4.4 không có getter mã vận đơn riêng; key đã đối chiếu template công khai/đơn thật.
 */
function hithean_ghtk_sync_label(WC_Order $order): string
{
    return trim((string) $order->get_meta('_ghtk_ordercode', true));
}

/** Xác định phạm vi theo đơn thật, không theo nhãn shipper đơn lẻ. */
function hithean_ghtk_sync_eligible(WC_Order $order): bool
{
    if ($order->get_type() !== 'shop_order' || thean_order_is_old($order)) return false;
    if (thean_order_is_internal($order) || (string) $order->get_meta('_spx_date') !== '') return false;
    if (!hithean_ghtk_sync_identity(hithean_ghtk_sync_label($order))) return false;
    $shippers = array_map('strtolower', thean_issue_field_values($order, 'shipper'));
    if ($shippers && !in_array('ghtk', $shippers, true)) return false;
    $status = $order->get_status();
    if (in_array($status, ['chua-ghi-nhan', 'da-ghi-nhan', 'checkout-draft'], true)) return false;
    // Hoàn dở được theo dõi nhưng không mở lại đơn bán đã đóng.
    $ret = trim((string) $order->get_meta('return_status'));
    $returning = $ret !== '' && $ret !== 'Hủy yêu cầu' && strpos($ret, 'Đã nhận') !== 0;
    return !in_array($status, array_merge(thean_ops_excluded_statuses(), ['checkout-draft']), true) || $returning;
}

/** Quyết định thuần: giữ mapping duy nhất ở plugin, không suy đoán thứ tự mã trạng thái. */
function hithean_ghtk_sync_decide(string $before, string $carrier, array $mapping, array $known, bool $returning): array
{
    if (!array_key_exists($carrier, $known)) return ['review', '', 'Mã GHTK chưa được plugin hỗ trợ.'];
    $target = (string) ($mapping[$carrier] ?? '');
    if ($target === '') {
        $needs_review = in_array($carrier, ['-1', '7', '9', '11', '13', '20', '21', '127', '49'], true);
        return [$needs_review ? 'review' : 'unchanged', '', $needs_review ? 'Kiểm tra vận đơn / luồng hoàn; mapping đang để không đồng bộ.' : 'Mapping đang để không đồng bộ.'];
    }
    if ($before === $target) return ['unchanged', $target, 'Trạng thái đã khớp.'];
    if ($returning || in_array($before, ['on-hold', 'pre-order', 'partial-shipping', 'partial-shipped', 'delivered', 'completed', 'cancelled', 'failed', 'refunded', 'chua-ghi-nhan', 'da-ghi-nhan'], true)) {
        return ['review', $target, 'Đơn đã chốt, tạm giữ, giao một phần hoặc có luồng hoàn; kiểm tra thủ công.'];
    }
    // Chỉ các chuyển giao hàng đã có trong nghiệp vụ hiện hành; không tự hủy/hoàn/trả tồn.
    if (!in_array($before, ['pending', 'processing', 'paid', 'partial-paid', 'packaging', 'shipping', 'local-shipping'], true)
        || !in_array($target, ['shipping', 'delivered', 'completed'], true)
        || !in_array($carrier, ['3', '4', '5', '6', '45', '123'], true)) {
        return ['review', $target, 'Mapping này cần kiểm tra trước khi tự động áp dụng.'];
    }
    return ['synced', $target, 'Áp mapping DevVN hiện hành.'];
}

/** Chuẩn hóa và xác thực GET; modified rỗng được giữ là chưa biết, không bịa thời điểm. */
function hithean_ghtk_sync_validate(array $data, string $label, string $partner)
{
    $r = $data['order'] ?? null;
    if (($data['success'] ?? null) !== true || !is_array($r)) return new WP_Error('api_response', 'GHTK không trả trạng thái hợp lệ.');
    if (!is_scalar($r['label_id'] ?? null) || !is_scalar($r['partner_id'] ?? null)
        || hithean_ghtk_sync_identity((string) $r['label_id']) !== hithean_ghtk_sync_identity($label)
        || hithean_ghtk_sync_identity($label) === '' || (string) $r['partner_id'] !== $partner) {
        return new WP_Error('identity', 'Mã vận đơn hoặc mã đơn đối tác không khớp; kiểm tra shop / nhiều kiện.');
    }
    if (!is_int($r['status'] ?? null) && !(is_string($r['status'] ?? null) && preg_match('/^-?\d+$/D', $r['status']))) {
        return new WP_Error('api_response', 'Thiếu mã trạng thái GHTK.');
    }
    return ['status' => (string) $r['status']];
}

/** Lấy trạng thái bằng GET có timeout/TLS, dùng token và sandbox từ API cấu hình DevVN. */
function hithean_ghtk_sync_fetch(string $label, string $partner)
{
    $plugin = devvn_ghtk();
    $host = $plugin->get_options('is_sandbox') ? 'https://services-staging.ghtklab.com' : 'https://services.giaohangtietkiem.vn';
    $response = wp_remote_get($host . '/services/shipment/v2/' . rawurlencode($label), [
        'headers' => ['Token' => $plugin->get_options('token_key')],
        'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 262144,
    ]);
    if (is_wp_error($response)) return new WP_Error('retry', 'Lỗi kết nối GHTK; sẽ thử lại.', ['delay' => 300]);
    $http = (int) wp_remote_retrieve_response_code($response);
    if (in_array($http, [401, 403], true)) return new WP_Error('auth', 'GHTK từ chối token/quyền truy cập; kiểm tra cấu hình plugin.');
    if ($http === 429 || $http >= 500) {
        $retry = wp_remote_retrieve_header($response, 'retry-after');
        $delay = is_numeric($retry) ? (int) $retry : max(0, (int) strtotime((string) $retry) - time());
        return new WP_Error('retry', 'GHTK giới hạn hoặc lỗi dịch vụ; sẽ thử lại.', ['delay' => max(300, $delay)]);
    }
    if ($http !== 200) return new WP_Error('api_http', 'GHTK trả HTTP ' . $http . '; kiểm tra vận đơn.');
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return is_array($data) ? hithean_ghtk_sync_validate($data, $label, $partner) : new WP_Error('api_response', 'Phản hồi GHTK không phải JSON hợp lệ.');
}

/** Lưu tiến độ hữu hạn của đúng một lượt chạy; mọi nơi gọi nằm trong khóa MySQL. */
function hithean_ghtk_sync_save_run(array $run): void
{
    update_option('hithean_ghtk_sync_run', $run, false);
}

/** Bắt đầu lượt dưới khóa; không thay lượt đang chạy hoặc kích hoạt ghi khi cấu hình tắt. */
function hithean_ghtk_sync_start(bool $dry = true, bool $manual = false)
{
    global $wpdb;
    if ($manual && !hithean_ghtk_sync_can_run()) return new WP_Error('forbidden', 'Không có quyền đồng bộ hàng loạt.');
    if (!$dry && !$manual && !hithean_ghtk_sync_config()['enabled']) return new WP_Error('disabled', 'Hãy bật đồng bộ trước khi chạy ghi.');
    if (!hithean_ghtk_sync_lock()) return new WP_Error('busy', 'Đang có tiến trình GHTK khác; thử lại sau.');
    try {
        $previous = (array) get_option('hithean_ghtk_sync_run', []);
        if (($previous['state'] ?? '') === 'running') return new WP_Error('busy', 'Lượt trước đang chạy; xem tiến độ bên dưới.');
        if (!$dry && !$manual && !hithean_ghtk_sync_config()['enabled']) return new WP_Error('disabled', 'Hãy bật đồng bộ trước khi chạy ghi.');
        if (!hithean_ghtk_sync_ready() || !hithean_ghtk_sync_install()) return new WP_Error('config', 'Plugin GHTK hoặc bảng hàng đợi chưa sẵn sàng.');
        $t = thean_ops_step_tables();
        $max = (int) $wpdb->get_var("SELECT {$t['id']} FROM {$t['orders']} WHERE {$t['type']} = 'shop_order' ORDER BY {$t['id']} DESC LIMIT 1");
        if ($wpdb->last_error) return new WP_Error('database', 'Không đọc được danh sách đơn.');
        $run = ['id' => wp_generate_uuid4(), 'dry' => $dry, 'manual' => $manual, 'initiated_by' => get_current_user_id(), 'state' => 'running', 'started' => time(), 'updated' => time(),
            'cursor' => 0, 'max' => $max, 'scan_done' => false, 'message' => '',
            'last_success' => (int) ($previous['last_success'] ?? 0),
            'daily_date' => ($dry || $manual) ? ($previous['daily_date'] ?? '') : wp_date('Y-m-d')];
        hithean_ghtk_sync_save_run($run);
        return $run;
    } finally { hithean_ghtk_sync_lock(true); }
}

/** Quét keyset ổn định trên bảng WooCommerce, rồi đọc domain qua WC CRUD theo lô. */
function hithean_ghtk_sync_scan(array &$run): void
{
    global $wpdb;
    if ($run['scan_done']) return;
    $t = thean_ops_step_tables();
    $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
        "SELECT {$t['id']} FROM {$t['orders']} WHERE {$t['type']} = 'shop_order' AND {$t['id']} > %d AND {$t['id']} <= %d AND {$t['date']} >= %s ORDER BY {$t['id']} ASC LIMIT 100",
        $run['cursor'], $run['max'], gmdate('Y-m-d H:i:s', thean_order_lock_cutoff_ts())
    )));
    if ($wpdb->last_error) throw new RuntimeException('Không quét được danh sách đơn.');
    $orders = $ids ? wc_get_orders(['post__in' => $ids, 'limit' => count($ids), 'status' => array_keys(wc_get_order_statuses())]) : [];
    if ($wpdb->last_error) throw new RuntimeException('Không nạp được đơn WooCommerce.');
    foreach ($orders as $order) {
        if (!in_array($order->get_id(), $ids, true)) throw new RuntimeException('WooCommerce trả đơn ngoài lô được quét.');
        if (!hithean_ghtk_sync_eligible($order)) continue;
        $ok = $wpdb->query($wpdb->prepare('INSERT INTO ' . hithean_ghtk_sync_table() . ' (run_id,order_id,created_at,updated_at) VALUES (%s,%d,%d,%d) ON DUPLICATE KEY UPDATE order_id=VALUES(order_id)', $run['id'], $order->get_id(), time(), time()));
        if ($ok === false) throw new RuntimeException('Không ghi được hàng đợi GHTK.');
    }
    if ($ids) $run['cursor'] = max($ids);
    $run['scan_done'] = count($ids) < 100;
    hithean_ghtk_sync_save_run($run);
}

/** Ghi kết quả có kiểm tra lỗi; thông điệp được module tạo, không chứa phản hồi API/PII. */
function hithean_ghtk_sync_result(int $id, string $state, string $message, array $fields = []): void
{
    global $wpdb;
    $ok = $wpdb->update(hithean_ghtk_sync_table(), array_merge($fields, ['state' => $state, 'message' => $message, 'updated_at' => time()]), ['id' => $id]);
    if ($ok === false) throw new RuntimeException('Không ghi được kết quả GHTK.');
}

/** Xử lý một đơn qua cùng pipeline cho chạy thử/chạy tay/lịch; luôn đọc lại trước khi ghi. */
function hithean_ghtk_sync_process(array $job, array $run): void
{
    $id = (int) $job['id'];
    $attempt = (int) $job['attempts'] + 1;
    hithean_ghtk_sync_result($id, 'checking', 'Đang kiểm tra.', ['attempts' => $attempt, 'due_at' => time() + 300]);
    $order = wc_get_order((int) $job['order_id']);
    if (!$order || !hithean_ghtk_sync_eligible($order)) {
        hithean_ghtk_sync_result($id, 'skipped', 'Đơn không còn thuộc phạm vi tự động.'); return;
    }
    $label = hithean_ghtk_sync_label($order);
    $before = $order->get_status();
    $result = hithean_ghtk_sync_fetch($label, (string) $order->get_id());
    if (is_wp_error($result)) {
        $code = $result->get_error_code();
        $retry = $code === 'retry' && $attempt < 3;
        $data = (array) $result->get_error_data();
        hithean_ghtk_sync_result($id, $retry ? 'retry' : ($code === 'identity' ? 'review' : 'error'), $result->get_error_message(), [
            'before_status' => $before, 'due_at' => time() + max((int) ($data['delay'] ?? 300), 300 * $attempt),
        ]);
        if ($code === 'auth') throw new RuntimeException($result->get_error_message(), 401);
        return;
    }
    // Loại bỏ object/Redis cũ trước khi đánh giá guard và mapping mới nhất.
    if (function_exists('thean_ops_order_cache_bust')) thean_ops_order_cache_bust([$order->get_id()]);
    $fresh = wc_get_order($order->get_id());
    if (!$fresh || !hithean_ghtk_sync_eligible($fresh) || hithean_ghtk_sync_label($fresh) !== $label || $fresh->get_status() !== $before) {
        hithean_ghtk_sync_result($id, 'review', 'Đơn hoặc vận đơn vừa thay đổi; kiểm tra lại.'); return;
    }
    $plugin = devvn_ghtk();
    $mapping = (array) $plugin->get_options('sync_ghtk_status_woo');
    [$state, $target, $message] = hithean_ghtk_sync_decide($before, $result['status'], $mapping, (array) ghtk_api()->ghtk_status(), trim((string) $fresh->get_meta('return_status')) !== '' && $fresh->get_meta('return_status') !== 'Hủy yêu cầu');
    $fields = ['before_status' => $before, 'after_status' => $before, 'carrier_status' => $result['status']];
    if ($state === 'synced') {
        if ($run['dry']) { $state = 'preview'; $fields['after_status'] = $target; $message = 'Chạy thử: dự kiến áp mapping DevVN.'; }
        elseif (empty($run['manual']) && !hithean_ghtk_sync_config()['enabled']) { $state = 'skipped'; $message = 'Đồng bộ đã tắt trước khi ghi.'; }
        elseif (!isset(wc_get_order_statuses()['wc-' . $target])) { $state = 'review'; $message = 'Trạng thái đích không được WooCommerce đăng ký.'; }
        else {
            // Dùng bộ xử lý plugin thay vì tự chép luật chuyển trạng thái hoặc gọi payment_complete.
            $plugin->set_sync_ghtk_status((int) $result['status'], $fresh);
            if (function_exists('thean_ops_order_cache_bust')) thean_ops_order_cache_bust([$fresh->get_id()]);
            $saved = wc_get_order($fresh->get_id());
            $fields['after_status'] = $saved ? $saved->get_status() : $before;
            if (!$saved || $saved->get_status() !== $target) { $state = 'review'; $message = 'Guard hoặc bộ xử lý plugin không lưu trạng thái dự kiến; kiểm tra đơn.'; }
            else $message = 'Đã áp mapping DevVN; không ghi nhận tiền hoặc xác nhận nhập hoàn.';
        }
    }
    hithean_ghtk_sync_result($id, $state, $message, $fields);
}

/** Chạy một lượt worker hữu hạn, tự phục hồi job checking khi request trước bị dừng. */
function hithean_ghtk_sync_tick(): void
{
    global $wpdb;
    $config = hithean_ghtk_sync_config();
    $run = (array) get_option('hithean_ghtk_sync_run', []);
    if (($run['state'] ?? '') !== 'running' && $config['enabled']
        && (int) wp_date('G') >= (int) $config['hour'] && ($run['daily_date'] ?? '') !== wp_date('Y-m-d')) {
        $new = hithean_ghtk_sync_start(false);
        if (is_wp_error($new)) return;
        $run = $new;
    }
    if (($run['state'] ?? '') !== 'running' || !hithean_ghtk_sync_lock()) return;
    try {
        // Đọc lại dưới khóa: người vận hành/worker có thể vừa dừng lượt.
        $run = (array) get_option('hithean_ghtk_sync_run', []);
        if (($run['state'] ?? '') !== 'running') return;
        if (!$run['dry'] && empty($run['manual']) && !$config['enabled']) { $run['state'] = 'stopped'; hithean_ghtk_sync_save_run($run); return; }
        if (!hithean_ghtk_sync_ready()) throw new RuntimeException('Plugin GHTK/token không sẵn sàng.');
        hithean_ghtk_sync_scan($run);
        $table = hithean_ghtk_sync_table();
        $jobs = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE run_id=%s AND state IN ('pending','retry','checking') AND due_at<=%d ORDER BY id ASC LIMIT 20", $run['id'], time()), ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Không đọc được hàng đợi GHTK.');
        $start = microtime(true);
        foreach ($jobs as $job) {
            if (microtime(true) - $start > 20) break;
            if ((int) $job['attempts'] >= 3) hithean_ghtk_sync_result((int) $job['id'], 'error', 'Đã thử 3 lần; xem đơn và thử lại lỗi.');
            else {
                try { hithean_ghtk_sync_process($job, $run); }
                catch (Throwable $e) {
                    if ($e->getCode() !== 401) hithean_ghtk_sync_result((int) $job['id'], 'error', 'Xử lý bị dừng; kiểm tra cấu hình và nhật ký máy chủ.');
                    throw $e;
                }
            }
            usleep(1000000); // hạn mức mềm, toàn worker được tuần tự hóa bằng khóa MySQL.
        }
        $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE run_id=%s AND state IN ('pending','retry','checking') LIMIT 1", $run['id']));
        if ($wpdb->last_error) throw new RuntimeException('Không kiểm tra được tiến độ GHTK.');
        $run['updated'] = time();
        if ($run['scan_done'] && !$pending) {
            $errors = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE run_id=%s AND state='error' LIMIT 1", $run['id']));
            $run['state'] = $errors ? 'partial' : 'done';
            $run['finished'] = time();
            if (!$errors && !$run['dry']) $run['last_success'] = time();
        }
        hithean_ghtk_sync_save_run($run);
        // Chỉ dọn log module đã kết thúc, UTC epoch, tối đa 500 dòng/lượt, giữ 90 ngày.
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < %d AND run_id<>%s ORDER BY created_at,id LIMIT 500", time() - 90 * DAY_IN_SECONDS, $run['id']));
        if ($wpdb->last_error) throw new RuntimeException('Không dọn được nhật ký GHTK.');
    } catch (Throwable $e) {
        error_log('GHTK daily sync: ' . get_class($e) . ' ' . $e->getMessage() . ' DB=' . $wpdb->last_error);
        $run['state'] = 'error'; $run['message'] = $e->getCode() === 401 ? 'GHTK từ chối token/quyền; sửa cấu hình rồi chọn Tiếp tục / thử lại lỗi.' : 'Lượt chạy bị dừng; kiểm tra plugin/token/kết nối và nhật ký máy chủ.'; $run['updated'] = time();
        hithean_ghtk_sync_save_run($run);
    } finally { hithean_ghtk_sync_lock(true); }
}

/** Đảm bảo runner tồn tại cả khi site ít traffic; cron VPS là bộ đánh thức. */
function hithean_ghtk_sync_schedule(): void
{
    $run = (array) get_option('hithean_ghtk_sync_run', []);
    $manual_preview = ($run['state'] ?? '') === 'running' && (!empty($run['dry']) || !empty($run['manual']));
    if (hithean_ghtk_sync_config()['enabled'] || $manual_preview) {
        if (!wp_next_scheduled(HITHEAN_GHTK_SYNC_HOOK)) wp_schedule_event(time() + 30, 'hithean_ghtk_5min', HITHEAN_GHTK_SYNC_HOOK);
    } else wp_clear_scheduled_hook(HITHEAN_GHTK_SYNC_HOOK);
}
add_filter('cron_schedules', function ($schedules) {
    $schedules['hithean_ghtk_5min'] = ['interval' => 300, 'display' => 'GHTK mỗi 5 phút'];
    return $schedules;
});
add_action('init', 'hithean_ghtk_sync_schedule');
add_action(HITHEAN_GHTK_SYNC_HOOK, 'hithean_ghtk_sync_tick');

/** Tuần tự hóa webhook thật với worker mà không thay xác thực/payload của DevVN. */
add_action('wp_ajax_nopriv_update_shipping_status', function () {
    $run = (array) get_option('hithean_ghtk_sync_run', []);
    $manual_active = ($run['state'] ?? '') === 'running' && !empty($run['manual']);
    if ((!hithean_ghtk_sync_config()['enabled'] && !$manual_active) || !hithean_ghtk_sync_ready()) return;
    $hash = (string) devvn_ghtk()->get_options('ghtk_hash');
    $provided = isset($_GET['hash']) && is_string($_GET['hash']) ? wp_unslash($_GET['hash']) : '';
    if ($hash === '' || !hash_equals($hash, $provided)) return; // Handler gốc trả lỗi xác thực.
    if (!hithean_ghtk_sync_lock()) {
        header('Retry-After: 60');
        wp_send_json_error(['message' => 'Shipping synchronization busy; retry later.'], 503);
    }
    $GLOBALS['hithean_ghtk_sync_webhook'] = true;
    register_shutdown_function('hithean_ghtk_sync_lock', true);
}, 0);

/** Áp lệnh vận hành dưới khóa, không chạy API nặng trong request giao diện. */
function hithean_ghtk_sync_control(string $op)
{
    global $wpdb;
    if (in_array($op, ['preview', 'run'], true)) return hithean_ghtk_sync_start($op === 'preview', $op === 'run');
    if (!hithean_ghtk_sync_lock()) return new WP_Error('busy', 'Worker đang chạy; thử lại sau.');
    try {
        $run = (array) get_option('hithean_ghtk_sync_run', []);
        if ($op === 'save') {
            $hour = filter_var(wp_unslash($_POST['ghtk_hour'] ?? '6'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 23]]);
            if ($hour === false) return new WP_Error('hour', 'Giờ chạy phải từ 0 đến 23.');
            $enabled = !empty($_POST['ghtk_enabled']);
            if ($enabled && !hithean_ghtk_sync_ready()) return new WP_Error('config', 'Plugin GHTK/token chưa sẵn sàng.');
            if ($enabled && empty($_POST['ghtk_ack'])) return new WP_Error('ack', 'Cần xác nhận quyền tự động áp mapping hiện tại.');
            update_option('hithean_ghtk_sync_config', ['enabled' => $enabled, 'hour' => $hour, 'by' => get_current_user_id(), 'at' => time()], false);
            if (!$enabled && !empty($run) && empty($run['manual']) && !$run['dry'] && $run['state'] === 'running') { $run['state'] = 'stopped'; hithean_ghtk_sync_save_run($run); }
        } elseif ($op === 'retry') {
            if (!$run || (!$run['dry'] && empty($run['manual']) && !hithean_ghtk_sync_config()['enabled'])) return new WP_Error('disabled', 'Bật đồng bộ trước khi tiếp tục lượt ghi.');
            $result = $wpdb->query($wpdb->prepare('UPDATE ' . hithean_ghtk_sync_table() . " SET state='pending',attempts=0,due_at=0 WHERE run_id=%s AND state IN ('error','retry','checking')", $run['id']));
            if ($result === false) return new WP_Error('database', 'Không đặt lại được hàng đợi lỗi.');
            $run['state'] = 'running'; $run['message'] = ''; $run['updated'] = time(); hithean_ghtk_sync_save_run($run);
        } elseif ($op === 'stop' && $run) {
            $run['state'] = 'stopped'; $run['updated'] = time(); hithean_ghtk_sync_save_run($run);
        } else return new WP_Error('operation', 'Thao tác không hợp lệ.');
        return true;
    } finally { hithean_ghtk_sync_lock(true); }
}

/** Hiển thị cài đặt/tiến độ trên ERP frontend; form có nonce và chỉ dành cho admin. */
function hithean_ghtk_sync_settings_section(): void
{
    global $wpdb;
    if (!current_user_can('manage_options')) return;
    $notice = '';
    $bad = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ghtk_sync_op'])) {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ghtk_sync_nonce'] ?? '')), 'hithean_ghtk_sync_control')) {
            $bad = true; $notice = 'Phiên xác nhận hết hạn; tải lại trang.';
        } else {
            $result = hithean_ghtk_sync_control(sanitize_key(wp_unslash($_POST['ghtk_sync_op'])));
            $bad = is_wp_error($result);
            $notice = $bad ? $result->get_error_message() : 'Đã ghi nhận. Lượt kiểm tra chạy nền; bấm Làm mới để xem tiến độ.';
            hithean_ghtk_sync_schedule();
        }
    }
    $config = hithean_ghtk_sync_config();
    $run = (array) get_option('hithean_ghtk_sync_run', []);
    $states = ['pending' => 'Chờ kiểm tra', 'checking' => 'Đang kiểm tra', 'retry' => 'Chờ thử lại', 'synced' => 'Đã cập nhật', 'unchanged' => 'Không đổi', 'preview' => 'Dự kiến đổi', 'review' => 'Cần kiểm tra', 'skipped' => 'Bỏ qua', 'error' => 'Lỗi'];
    $run_labels = ['running' => 'Đang chạy', 'done' => 'Đã kiểm tra xong', 'partial' => 'Xong, có lỗi', 'error' => 'Bị dừng do lỗi', 'stopped' => 'Đã dừng'];
    $counts = []; $rows = []; $order_links = [];
    $filter = sanitize_key((string) ($_GET['ghtk_state'] ?? ''));
    if (!isset($states[$filter])) $filter = '';
    $page = max(1, min(100000, (int) ($_GET['ghtk_page'] ?? 1)));
    if ($run && get_option('hithean_ghtk_sync_schema') === HITHEAN_GHTK_SYNC_VERSION) {
        $table = hithean_ghtk_sync_table();
        foreach ($wpdb->get_results($wpdb->prepare("SELECT state,COUNT(*) AS total FROM {$table} WHERE run_id=%s GROUP BY state LIMIT 20", $run['id']), ARRAY_A) as $row) $counts[$row['state']] = (int) $row['total'];
        $where = $wpdb->prepare('run_id=%s', $run['id']);
        if ($filter !== '') $where .= $wpdb->prepare(' AND state=%s', $filter);
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT 50 OFFSET %d", ($page - 1) * 50), ARRAY_A);
        if ($rows) foreach (wc_get_orders(['post__in' => array_map('intval', array_column($rows, 'order_id')), 'limit' => count($rows)]) as $order) $order_links[$order->get_id()] = $order->get_edit_order_url();
        if ($wpdb->last_error) { $bad = true; $notice = 'Không đọc được tiến độ; kiểm tra nhật ký máy chủ.'; }
    }
    $fmt = static function ($timestamp) { return $timestamp ? wp_date('d/m/Y H:i', (int) $timestamp) : 'Chưa có'; };
    $next = (new DateTimeImmutable('today', wp_timezone()))->setTime((int) $config['hour'], 0);
    if ($next->getTimestamp() <= time()) $next = $next->modify('+1 day');
    ?>
    <section class="ghtk-sync-panel">
        <h2>Đồng bộ GHTK hằng ngày</h2>
        <p>Đồng bộ thủ công luôn khả dụng cho người có quyền, độc lập với lịch hằng ngày.</p>
        <p>Đọc trạng thái hiện tại từ GHTK rồi áp bảng ánh xạ của DevVN. Hủy, hoàn hàng và thu COD vẫn theo luồng xử lý đơn.</p>
        <?php if ($notice): ?><p role="status" class="notice notice-<?php echo $bad ? 'error' : 'success'; ?>"><?php echo esc_html($notice); ?></p><?php endif; ?>
        <?php if (!hithean_ghtk_sync_ready()): ?><p role="alert">Plugin GHTK hoặc token chưa sẵn sàng. Kiểm tra Cài đặt GHTK trước khi bật.</p><?php endif; ?>
        <form method="post">
            <?php wp_nonce_field('hithean_ghtk_sync_control', 'ghtk_sync_nonce'); ?>
            <p><label><input type="checkbox" name="ghtk_enabled" value="1" <?php checked(!empty($config['enabled'])); ?>> Bật lịch tự động cập nhật hằng ngày</label></p>
            <p><label>Giờ chạy (<?php echo esc_html(wp_timezone_string()); ?>): <input type="number" name="ghtk_hour" min="0" max="23" value="<?php echo esc_attr($config['hour']); ?>" style="width:72px"> giờ</label></p>
            <p><label><input type="checkbox" name="ghtk_ack" value="1"> Tôi xác nhận tác vụ được đổi trạng thái đơn theo mapping DevVN hiện tại; đã xem kết quả chạy thử.</label></p>
            <button type="submit" class="button button-primary" name="ghtk_sync_op" value="save">Lưu cấu hình</button>
            <button type="submit" class="button" name="ghtk_sync_op" value="preview">Chạy thử chỉ đọc</button>
            <button type="submit" class="button" name="ghtk_sync_op" value="run" >Chạy ngay</button>
            <?php if ($run): ?>
                <button type="submit" class="button" name="ghtk_sync_op" value="retry">Tiếp tục / thử lại lỗi</button>
                <button type="submit" class="button" name="ghtk_sync_op" value="stop">Dừng lượt hiện tại</button>
            <?php endif; ?>
            <a class="button" href="<?php echo esc_url(add_query_arg(['tab' => 'xu-ly-don', 'subtab' => 'ghtk'])); ?>">Làm mới</a>
        </form>
        <p><strong>Lịch:</strong> <?php echo !empty($config['enabled']) ? esc_html($fmt($next->getTimestamp())) : 'Đang tắt'; ?> · Worker kế tiếp: <?php echo esc_html($fmt(wp_next_scheduled(HITHEAN_GHTK_SYNC_HOOK))); ?></p>
        <p><strong>Lượt gần nhất:</strong> <?php echo esc_html($run ? ($run['dry'] ? 'Chạy thử · ' : '') . ($run_labels[$run['state']] ?? $run['state']) . ' · ' . $fmt($run['started']) : 'Chưa chạy'); ?> · Cập nhật tiến độ: <?php echo esc_html($fmt($run['updated'] ?? 0)); ?> · Lượt ghi không lỗi gần nhất: <?php echo esc_html($fmt($run['last_success'] ?? 0)); ?></p>
        <?php if (($run['state'] ?? '') === 'running' && time() - (int) $run['updated'] > 1800): ?><p role="alert">Worker quá 30 phút chưa tiến triển. Kiểm tra cron VPS và hàng đợi thử lại.</p><?php endif; ?>
        <?php if (!empty($config['enabled']) && ($run['daily_date'] ?? '') !== wp_date('Y-m-d') && (int) wp_date('G') > (int) $config['hour']): ?><p role="alert">Chưa có lượt ghi theo lịch hôm nay; kiểm tra cron VPS.</p><?php endif; ?>
        <?php if (!empty($run['message'])): ?><p role="alert"><?php echo esc_html($run['message']); ?></p><?php endif; ?>
        <div class="ghtk-sync-counts"><?php foreach ($states as $key => $label): ?><span><strong><?php echo (int) ($counts[$key] ?? 0); ?></strong> <?php echo esc_html($label); ?></span><?php endforeach; ?></div>
        <p>Luồng: Chờ kiểm tra → Đang kiểm tra → Đã xử lý / Cần kiểm tra / Lỗi. Mỗi trang 50 đơn; dữ liệu kỹ thuật giữ 90 ngày.</p>
        <nav aria-label="Lọc kết quả GHTK"><a href="<?php echo esc_url(add_query_arg(['ghtk_state' => '', 'ghtk_page' => 1])); ?>">Tất cả</a><?php foreach ($states as $key => $label): ?> · <a href="<?php echo esc_url(add_query_arg(['ghtk_state' => $key, 'ghtk_page' => 1])); ?>"><?php echo esc_html($label); ?></a><?php endforeach; ?></nav>
        <div style="overflow:auto"><table class="widefat striped"><thead><tr><th>Đơn</th><th>Kết quả</th><th>GHTK / Trạng thái đơn</th><th>Chi tiết / Việc tiếp theo</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
            <tr><td><a href="<?php echo esc_url($order_links[$row['order_id']] ?? '#'); ?>">#<?php echo (int) $row['order_id']; ?></a></td>
            <td><?php echo esc_html($states[$row['state']] ?? $row['state']); ?></td>
            <td><?php echo esc_html($row['carrier_status'] . ' · ' . $row['before_status'] . ($row['after_status'] !== '' && $row['after_status'] !== $row['before_status'] ? ' → ' . $row['after_status'] : '')); ?></td>
            <td><?php echo esc_html($row['message']); ?><?php if (in_array($row['state'], ['error', 'review'], true)): ?> Mở đơn để kiểm tra vận đơn và luồng xử lý.<?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="4">Chưa có kết quả. Chọn Chạy thử chỉ đọc để kiểm tra.</td></tr><?php endif; ?>
        </tbody></table></div>
        <p>Trang <?php echo (int) $page; ?><?php if ($page > 1): ?> · <a href="<?php echo esc_url(add_query_arg('ghtk_page', $page - 1)); ?>">Trang trước</a><?php endif; ?><?php if (count($rows) === 50): ?> · <a href="<?php echo esc_url(add_query_arg('ghtk_page', $page + 1)); ?>">Trang sau</a><?php endif; ?></p>
    </section>
    <style>.ghtk-sync-panel{max-width:1120px}.ghtk-sync-counts{display:flex;flex-wrap:wrap;gap:8px}.ghtk-sync-counts>span{border:1px solid var(--erp-border,#ddd);border-radius:8px;padding:8px 12px;background:var(--erp-surface,#fff)}.ghtk-sync-panel td{vertical-align:top}.ghtk-sync-panel .notice{padding:10px}</style>
    <?php
}

/** Chặn webhook đến muộn kéo lùi đơn đã chốt hoặc ghi đè luồng nhân sự/hoàn. */
function hithean_ghtk_sync_webhook_guard($order): void
{
    if (empty($GLOBALS['hithean_ghtk_sync_webhook']) || !$order instanceof WC_Order) return;
    $changes = $order->get_changes();
    $original = $order->get_data();
    if (!isset($changes['status']) || $changes['status'] === $original['status']) return;
    $ret = trim((string) $order->get_meta('return_status'));
    $blocked = ($ret !== '' && $ret !== 'Hủy yêu cầu') || in_array($original['status'], ['on-hold', 'pre-order', 'partial-shipping', 'partial-shipped', 'delivered', 'completed', 'cancelled', 'failed', 'refunded', 'chua-ghi-nhan', 'da-ghi-nhan'], true);
    if (!$blocked) return;
    $order->set_status($original['status']);
    foreach (['date_paid', 'date_completed'] as $key) if (array_key_exists($key, $changes)) $order->{'set_' . $key}($original[$key]);
    \Closure::bind(function () { $this->status_transition = false; }, $order, WC_Order::class)();
    static $noted = [];
    if (!isset($noted[$order->get_id()])) {
        $noted[$order->get_id()] = true;
        $order->add_order_note('GHTK: giữ trạng thái hiện tại vì webhook muốn đổi đơn đã chốt / tạm giữ / giao một phần / có luồng hoàn. Kiểm tra vận đơn trước khi đổi tay.', false, false);
    }
}
add_action('woocommerce_before_order_object_save', 'hithean_ghtk_sync_webhook_guard', 0);

/** Quyền thay trạng thái hàng loạt dùng đúng danh sách người được phép của luồng đơn. */
function hithean_ghtk_sync_can_run(): bool
{
    return current_user_can('manage_woocommerce') && thean_can_change_any_status();
}

/** Endpoint điều khiển chỉ tạo lượt; kiểm tra trạng thái không thực thi job/API. */
function hithean_ghtk_sync_portal_ajax(): void
{
    check_ajax_referer('ghtk_portal_bulk', 'nonce');
    if (!hithean_ghtk_sync_can_run()) wp_send_json_error(['message' => 'Không có quyền đồng bộ hàng loạt.'], 403);
    $op = sanitize_key(wp_unslash($_POST['op'] ?? 'status'));
    if ($op === 'start') {
        $result = hithean_ghtk_sync_start(false, true);
        if (is_wp_error($result)) wp_send_json_error(['message' => $result->get_error_message()], 409);
        hithean_ghtk_sync_schedule();
    } elseif ($op !== 'status') wp_send_json_error(['message' => 'Thao tác không hợp lệ.'], 400);
    $run = (array) get_option('hithean_ghtk_sync_run', []);
    $counts = [];
    if ($run && get_option('hithean_ghtk_sync_schema') === HITHEAN_GHTK_SYNC_VERSION) {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare('SELECT state,COUNT(*) AS n FROM ' . hithean_ghtk_sync_table() . ' WHERE run_id=%s GROUP BY state LIMIT 20', $run['id']), ARRAY_A) as $row) $counts[$row['state']] = (int) $row['n'];
        if ($wpdb->last_error) wp_send_json_error(['message' => 'Không đọc được tiến độ.'], 500);
    }
    wp_send_json_success(['state' => $run['state'] ?? 'idle', 'counts' => $counts, 'message' => $run['message'] ?? '', 'daily' => (bool) hithean_ghtk_sync_config()['enabled']]);
}
add_action('wp_ajax_hithean_ghtk_portal_bulk', 'hithean_ghtk_sync_portal_ajax');

/** Nút đồng bộ tất cả đơn GHTK đủ điều kiện trên portal, không phụ thuộc lịch ngày. */
function hithean_ghtk_sync_portal_button(): void
{
    if (!function_exists('thean_order_portal_is_route') || !thean_order_portal_is_route() || !hithean_ghtk_sync_can_run()) return;
    ?>
    <style>
    .ghtk-bulk-trigger{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:36px;padding:7px 12px;border:1px solid var(--ous-border,#b9cdf0);border-radius:8px;background:#fff;color:var(--ous-primary,#0047ba);font:inherit;font-size:13px;font-weight:600;line-height:1.4;white-space:nowrap;cursor:pointer}
    .ghtk-bulk-trigger:hover{background:var(--ous-primary-light,#e8f0ff)}
    dialog.ghtk-bulk{box-sizing:border-box;width:min(560px,calc(100vw - 24px));max-height:calc(100dvh - 32px);margin:auto;padding:0;border:1px solid #d6dfeb;border-radius:16px;background:#fff;color:#1e293b;box-shadow:0 18px 60px #001f3f40;font:14px/1.5 "Be Vietnam",system-ui,-apple-system,sans-serif;overflow:auto;white-space:normal;text-align:left}
    .ghtk-bulk::backdrop{background:#001f3f88}
    .ghtk-bulk *{box-sizing:border-box}
    .ghtk-bulk__head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 20px;border-bottom:1px solid #e2e8f0}
    .ghtk-bulk .ghtk-bulk__title{margin:0;font:600 18px/1.4 "Be Vietnam",system-ui,sans-serif;color:#1e293b;letter-spacing:0;text-transform:none}
    .ghtk-bulk__body{padding:16px 20px}
    .ghtk-bulk .ghtk-bulk__intro{margin:0 0 12px;color:#475569;font-size:14px;line-height:1.6}
    .ghtk-bulk .ghtk-bulk__hint{margin:12px 0 0;color:#64748b;font-size:12px;line-height:1.5}
    .ghtk-bulk__status{margin:0;padding:12px;border:1px solid #b9cdf0;border-radius:8px;background:#f3f7ff;color:#003a99;overflow-wrap:anywhere;min-height:46px}
    .ghtk-bulk[data-state="error"] .ghtk-bulk__status{border-color:#efb9b9;background:#fff1f2;color:#9f1239}
    .ghtk-bulk__stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin:12px 0 0}
    .ghtk-bulk__stats>div{padding:10px 12px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc}
    .ghtk-bulk__stats dt{margin:0;color:#64748b;font-size:12px;font-weight:400;line-height:1.5}
    .ghtk-bulk__stats dd{margin:3px 0 0;color:#1e293b;font-size:20px;font-weight:600;line-height:1.3;font-variant-numeric:tabular-nums}
    .ghtk-bulk__stats .is-success dd{color:#167344}.ghtk-bulk__stats .is-review dd{color:#975a16}.ghtk-bulk__stats .is-error dd{color:#b42318}
    .ghtk-bulk__actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap;padding:14px 20px;border-top:1px solid #e2e8f0;background:#f8fafc}
    .ghtk-bulk .ghtk-bulk__btn{display:inline-flex;align-items:center;justify-content:center;min-height:40px;margin:0;padding:9px 14px;border:1px solid #b9cdf0;border-radius:8px;background:#fff;color:#0047ba;font:600 13px/1.4 "Be Vietnam",system-ui,sans-serif;text-transform:none;letter-spacing:0;box-shadow:none;cursor:pointer}
    .ghtk-bulk .ghtk-bulk__btn:hover{background:#e8f0ff}
    .ghtk-bulk .ghtk-bulk__btn--primary{border-color:#0047ba;background:#0047ba;color:#fff}
    .ghtk-bulk .ghtk-bulk__btn--primary:hover{background:#003a99}
    .ghtk-bulk .ghtk-bulk__btn--quiet{border-color:transparent;background:transparent;color:#475569}
    .ghtk-bulk .ghtk-bulk__btn--icon{width:36px;min-height:36px;padding:0;font-size:24px;font-weight:400;flex-shrink:0}
    .ghtk-bulk .ghtk-bulk__btn:disabled{opacity:.5;cursor:not-allowed}
    .ghtk-bulk .ghtk-bulk__btn:focus-visible,.ghtk-bulk-trigger:focus-visible{outline:3px solid #80b0ff;outline-offset:2px}
    @media(max-width:480px){.ghtk-bulk__head{padding:14px 16px}.ghtk-bulk__body{padding:14px 16px}.ghtk-bulk__stats{grid-template-columns:repeat(2,minmax(0,1fr))}.ghtk-bulk__actions{padding:12px 16px;display:grid;grid-template-columns:1fr 1fr}.ghtk-bulk__actions .ghtk-bulk__btn--primary{grid-column:1/-1;grid-row:1}.ghtk-bulk .ghtk-bulk__title{font-size:17px}}
    </style>
    <button type="button" class="ghtk-bulk-trigger" data-ghtk-bulk-open><span aria-hidden="true">🚚</span> Đồng bộ GHTK</button>
    <dialog class="ghtk-bulk" data-ghtk-bulk-dialog aria-labelledby="ghtk-bulk-title">
        <header class="ghtk-bulk__head">
            <h2 id="ghtk-bulk-title" class="ghtk-bulk__title">Đồng bộ GHTK hàng loạt</h2>
            <button type="button" class="ghtk-bulk__btn ghtk-bulk__btn--quiet ghtk-bulk__btn--icon" data-ghtk-bulk-close aria-label="Đóng cửa sổ đồng bộ">×</button>
        </header>
        <div class="ghtk-bulk__body">
            <p class="ghtk-bulk__intro">Kiểm tra tất cả đơn GHTK còn cần theo dõi, không chỉ các đơn đang hiển thị. Trạng thái được cập nhật theo cấu hình hiện tại; giữ nguyên luồng COD, hoàn kho và khóa đơn cũ.</p>
            <p class="ghtk-bulk__status" data-ghtk-bulk-status role="status" aria-live="polite">Đang tải tiến độ…</p>
            <dl class="ghtk-bulk__stats" aria-label="Kết quả đồng bộ">
                <div class="is-success"><dt>Đã cập nhật</dt><dd data-ghtk-count="synced">—</dd></div>
                <div><dt>Không đổi</dt><dd data-ghtk-count="unchanged">—</dd></div>
                <div><dt>Còn chờ</dt><dd data-ghtk-count="pending">—</dd></div>
                <div class="is-review"><dt>Cần kiểm tra</dt><dd data-ghtk-count="review">—</dd></div>
                <div class="is-error"><dt>Lỗi</dt><dd data-ghtk-count="error">—</dd></div>
                <div><dt>Bỏ qua</dt><dd data-ghtk-count="skipped">—</dd></div>
            </dl>
            <p class="ghtk-bulk__hint">Có thể đóng cửa sổ trong khi xử lý. Đồng bộ thủ công không bật lịch hằng ngày.</p>
        </div>
        <footer class="ghtk-bulk__actions">
            <button type="button" class="ghtk-bulk__btn ghtk-bulk__btn--quiet" data-ghtk-bulk-close>Đóng</button>
            <button type="button" class="ghtk-bulk__btn" data-ghtk-bulk-refresh>Làm mới tiến độ</button>
            <button type="button" class="ghtk-bulk__btn ghtk-bulk__btn--primary" data-ghtk-bulk-start>Bắt đầu đồng bộ</button>
        </footer>
    </dialog>
    <script>
    (() => {
        const dialog = document.querySelector('[data-ghtk-bulk-dialog]');
        if (!dialog || dialog.dataset.ready) return;
        dialog.dataset.ready = '1';
        const cfg = <?php echo wp_json_encode(['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('ghtk_portal_bulk')]); ?>;
        const status = dialog.querySelector('[data-ghtk-bulk-status]');
        const start = dialog.querySelector('[data-ghtk-bulk-start]');
        let timer, busy = false;
        async function request(op) {
            if (busy) return;
            busy = true; start.disabled = true; clearTimeout(timer);
            try {
                const body = new URLSearchParams({action:'hithean_ghtk_portal_bulk', nonce:cfg.nonce, op});
                const response = await fetch(cfg.url, {method:'POST', credentials:'same-origin', body});
                const result = await response.json();
                if (!result.success) throw new Error(result.data?.message || 'Không thể đồng bộ.');
                const data = result.data, c = data.counts;
                const running = data.state === 'running';
                dialog.dataset.state = data.state;
                dialog.querySelectorAll('[data-ghtk-count]').forEach(el => {
                    const key = el.dataset.ghtkCount;
                    el.textContent = key === 'pending' ? (c.pending||0)+(c.retry||0)+(c.checking||0) : (c[key]||0);
                });
                status.textContent = (running ? 'Đang xử lý nền, có thể đóng cửa sổ. ' : 'Trạng thái: ' + ({idle:'Chưa chạy',done:'Đã xong',partial:'Xong, có lỗi',error:'Lỗi',stopped:'Đã dừng'}[data.state] || data.state) + '. ')
                    + (data.message || '');
                start.disabled = running;
                if (running && dialog.open) timer = setTimeout(() => request('status'), 8000);
            } catch (e) { dialog.dataset.state = 'error'; status.textContent = e.message; start.disabled = false; }
            finally { busy = false; }
        }
        document.querySelector('[data-ghtk-bulk-open]').addEventListener('click', () => { dialog.showModal(); request('status'); });
        start.addEventListener('click', () => request('start'));
        dialog.querySelector('[data-ghtk-bulk-refresh]').addEventListener('click', () => request('status'));
        dialog.querySelectorAll('[data-ghtk-bulk-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('close', () => clearTimeout(timer));
    })();
    </script>
    <?php
}
add_action('thean_order_portal_bulk_tools', 'hithean_ghtk_sync_portal_button');
