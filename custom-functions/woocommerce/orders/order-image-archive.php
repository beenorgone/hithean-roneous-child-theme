<?php
/**
 * ☁️ Dời ảnh đơn cũ sang Google Drive (plugin Storage Link) — GIỐNG HỆT theanmarket ↔ hithean (sửa cả 2, test
 * tests/order-image-archive.php giữ byte). Plan: ivarvietnam plans/file-storage.md, mục "Bản gọn cho ecom — E1".
 *
 * - Phạm vi: ảnh chứng từ đơn do thean_/hithean_/ost_upload_internal_order_image() tạo (ảnh mới: một ảnh gốc; ảnh cũ có
 *   thumbnail WP, và plugin tối ưu — EWWW — sinh thêm WebP + bản backup),
 *   nhận theo tiền tố tên file ở THEAN_ARCHIVE_KINDS (xuất kho, lô xuất kho, hoàn hàng / sự cố, Shopee). Chỉ ảnh đã
 *   gắn vào đơn (post_parent là đơn) và cũ hơn N ngày (mặc định 30). File đối soát Shopee (uploads/thean-spx-reconcile)
 *   không thuộc phạm vi: đã có hạn giữ 180 ngày ở reconcile-history.php.
 * - Đích: `<thư mục>/<site>/<loại>/<YYYY-MM>/<mã đơn>_<tên file>` trong tài khoản Drive chọn ở cài đặt.
 * - Luồng: cron thean_10min, CHỈ 0h–6h giờ site, ≤ THEAN_ARCHIVE_BATCH ảnh / lượt → stl_upload() (hàng đợi plugin:
 *   resumable, thử lại, so checksum). stl_job_done → so lại SHA-256 file trên server với kết quả → ghi meta attachment →
 *   đổi URL trong meta đơn (THEAN_ARCHIVE_URL_META) sang proxy → xoá file gốc + bản phụ (thean_archive_purge_derived:
 *   thumbnail, WebP/AVIF, backup EWWW; `sizes` trong metadata về rỗng để WP không dựng URL thumbnail đã mất). Thứ tự này để không lúc nào meta đơn trỏ
 *   vào file đã mất. Lệch checksum / việc lỗi hẳn → `failed` + error_log, KHÔNG xoá; số lỗi hiện ở màn cài đặt.
 * - Xem lại: wp_get_attachment_url() của ảnh đã dời → `/?thean_archived_image=<id>`: chỉ người có manage_woocommerce;
 *   lấy từ Drive qua stl_send_file() (bản tạm trên server 24 giờ + cache trình duyệt 24 giờ). _wp_attached_file giữ
 *   nguyên (bộ khôi phục chứng từ XK đọc tên file). Code cần file trên đĩa (AI kiểm ảnh XK, AI Shopee) đọc qua
 *   thean_archive_local_path() (ảnh đã dời → bản tạm tải từ Drive) và thean_archive_url_to_id() (hiểu URL proxy).
 * - Dữ liệu (meta của attachment, xoá cùng attachment): `_thean_archive_state` queued|archived|failed|skip,
 *   `_thean_archive` [account, remote_id, rel_path, name, sha256, size, job, at, error], `_thean_archive_bytes` (chỉ
 *   ảnh đã dời — tổng dung lượng giải phóng = SUM). Ảnh đã có state không bị chọn lại; "Thử lại lỗi" xoá state failed.
 * - Mặc định TẮT (xoá file gốc trên server). Bật / tài khoản / thư mục / số ngày / Chạy thử 5 file: Cài đặt ERP →
 *   Xử lý đơn → ☁️ Dời ảnh đơn cũ sang Drive (option thean_image_archive). Thiếu plugin Storage Link = không làm gì.
 * Nạp mọi request (general loader): cron, hook stl_job_done/failed, filter URL ảnh, proxy.
 */
if (!defined('ABSPATH')) exit;

const THEAN_ARCHIVE_OPTION = 'thean_image_archive';
const THEAN_ARCHIVE_CRON = 'thean_image_archive_tick';
const THEAN_ARCHIVE_CALLER = 'thean_image_archive';
const THEAN_ARCHIVE_QUERY_VAR = 'thean_archived_image';
const THEAN_ARCHIVE_BATCH = 20;           // ảnh / lượt cron (10 phút) — cùng ngân sách 20 việc / lượt của hàng đợi plugin
const THEAN_ARCHIVE_TRIAL = 5;            // nút "Chạy thử"
const THEAN_ARCHIVE_HOUR_FROM = 0;        // chỉ xếp việc trong [0h, 6h) giờ site
const THEAN_ARCHIVE_HOUR_TO = 6;
const THEAN_ARCHIVE_MIN_DAYS = 7;
const THEAN_ARCHIVE_CACHE_SECONDS = 86400;

/** Tiền tố tên file → loại (thư mục trên Drive). Thứ tự có nghĩa: tiền tố dài trước. Một chỗ khai danh mục. */
const THEAN_ARCHIVE_KINDS = [
    'order-export-image-' => 'xuat-kho',
    'xuat-kho-lo-'        => 'xuat-kho',
    'order-return-'       => 'hoan-hang',
    'spx-hoan-'           => 'shopee-hoan',
    'spx-'                => 'shopee',
];

/** Meta đơn lưu URL ảnh mỗi dòng một URL — đổi sang URL proxy khi ảnh được dời. */
const THEAN_ARCHIVE_URL_META = ['warehouse_export_images', 'issue_report_images', 'issue_result_images'];

/* ───────────── Hàm thuần ───────────── */

/** Loại ảnh theo tên file ('' = không thuộc phạm vi). */
function thean_archive_kind(string $basename): string
{
    $name = strtolower($basename);
    if (!preg_match('/\.(jpe?g|png)$/', $name)) {
        return '';
    }
    foreach (THEAN_ARCHIVE_KINDS as $prefix => $kind) {
        if (strpos($name, $prefix) === 0) {
            return $kind;
        }
    }
    return '';
}

/** Chuẩn hoá đường dẫn thư mục tương đối ('' nếu có `..` hoặc ký tự điều khiển). */
function thean_archive_clean_path(string $path): string
{
    if (preg_match('/[\x00-\x1F\x7F]/', $path)) {
        return '';
    }
    $out = [];
    foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
        $seg = trim((string) preg_replace('/\s+/u', ' ', $seg));
        if ($seg === '') {
            continue;
        }
        if ($seg === '.' || $seg === '..') {
            return '';
        }
        $out[] = $seg;
    }
    return implode('/', $out);
}

/** Cài đặt đã chuẩn hoá. `$default_site` = nhãn site khi chưa đặt (host của site, không viết cứng). */
function thean_archive_sanitize_settings(array $raw, string $default_site): array
{
    $site = thean_archive_clean_path((string) ($raw['site'] ?? ''));
    return [
        'enabled' => !empty($raw['enabled']),
        'account' => max(0, (int) ($raw['account'] ?? 0)),
        'folder'  => thean_archive_clean_path((string) ($raw['folder'] ?? '')),
        'site'    => $site !== '' && strpos($site, '/') === false ? $site : $default_site,
        'days'    => max(THEAN_ARCHIVE_MIN_DAYS, min(3650, (int) ($raw['days'] ?? 30) ?: 30)),
    ];
}

/** Đang trong khung giờ được xếp việc. */
function thean_archive_in_window(int $hour): bool
{
    return $hour >= THEAN_ARCHIVE_HOUR_FROM && $hour < THEAN_ARCHIVE_HOUR_TO;
}

/** Nơi lưu trên Drive: ['rel_path' => …, 'name' => …]. `$post_date` dạng 'Y-m-d H:i:s'. */
function thean_archive_location(array $settings, string $kind, string $post_date, string $order_number, string $basename): array
{
    $month = preg_match('/^(\d{4})-(\d{2})/', $post_date, $m) ? $m[1] . '-' . $m[2] : 'khac';
    $rel = thean_archive_clean_path(implode('/', [$settings['folder'], $settings['site'], $kind, $month]));
    $number = preg_replace('/[^A-Za-z0-9._-]+/', '-', $order_number);
    return ['rel_path' => $rel, 'name' => ($number !== '' ? $number . '_' : '') . $basename];
}

/**
 * Thay mọi dòng URL trỏ tới file `$rel_file` (đường dẫn trong uploads, vd 2026/10/a.jpg) bằng `$proxy`.
 * So theo đuôi đường dẫn nên khớp cả http/https, domain cũ, query cache. Giữ nguyên dòng khác.
 */
function thean_archive_replace_url(string $raw, string $rel_file, string $proxy): string
{
    if ($rel_file === '' || $raw === '') {
        return $raw;
    }
    $needle = '/' . ltrim($rel_file, '/');
    $lines = preg_split('/\r\n|\n|\r/', $raw);
    foreach ($lines as $i => $line) {
        $url = trim($line);
        $path = (string) strtok($url, '?#');
        if ($path !== '' && substr($path, -strlen($needle)) === $needle) {
            $lines[$i] = $proxy;
        }
    }
    return implode("\n", $lines);
}

/**
 * Bản phụ của ảnh gốc `$basename` trong cùng thư mục: thumbnail WP (`<tên>-<R>x<C>.<đuôi>`) và WebP/AVIF do plugin tối ưu
 * sinh (`<file>.webp` kiểu EWWW, `<tên>.webp`), kể cả của thumbnail. `$names` = tên file đang có. Không khớp hậu tố
 * trùng tên của WP (`<tên>-2.jpg` là ảnh khác).
 */
function thean_archive_derived_names(string $basename, array $names): array
{
    if (!preg_match('/^(.+)\.([A-Za-z0-9]+)$/', $basename, $m)) {
        return [];
    }
    $stem = preg_quote($m[1], '/');
    $ext = preg_quote($m[2], '/');
    $re = '/^' . $stem . '(?:-\d+x\d+)?(?:\.' . $ext . '(?:\.(?:webp|avif))?|\.(?:webp|avif))$/i';
    return array_values(array_filter($names, static fn($n) => $n !== $basename && preg_match($re, (string) $n)));
}

/* ───────────── Cài đặt + trạng thái ───────────── */

function thean_archive_settings(): array
{
    $host = (string) parse_url(home_url('/'), PHP_URL_HOST);
    return thean_archive_sanitize_settings((array) get_option(THEAN_ARCHIVE_OPTION, []), $host !== '' ? $host : 'site');
}

/** Plugin Storage Link có mặt và tài khoản đã chọn đang dùng được. */
function thean_archive_account_ready(array $settings): bool
{
    if (!function_exists('stl_accounts') || $settings['account'] <= 0) {
        return false;
    }
    foreach (stl_accounts(true) as $acc) {
        if ((int) $acc['id'] === $settings['account']) {
            return true;
        }
    }
    return false;
}

function thean_archive_state(int $attachment_id): string
{
    return (string) get_post_meta($attachment_id, '_thean_archive_state', true);
}

function thean_archive_proxy_url(int $attachment_id): string
{
    return add_query_arg(THEAN_ARCHIVE_QUERY_VAR, $attachment_id, home_url('/'));
}

/** Ghi trạng thái + chi tiết (gộp vào chi tiết cũ). */
function thean_archive_mark(int $attachment_id, string $state, array $data = []): void
{
    $old = get_post_meta($attachment_id, '_thean_archive', true);
    update_post_meta($attachment_id, '_thean_archive', array_merge(is_array($old) ? $old : [], $data, ['at' => current_time('mysql')]));
    update_post_meta($attachment_id, '_thean_archive_state', $state);
}

/* ───────────── Chọn + xếp việc ───────────── */

/** Điều kiện SQL chung của ảnh đủ điều kiện dời: [mệnh đề FROM … WHERE, tham số]. */
function thean_archive_candidate_sql(int $days): array
{
    global $wpdb;
    $likes = [];
    $args = [];
    foreach (array_keys(THEAN_ARCHIVE_KINDS) as $prefix) {
        $likes[] = 'p.post_title LIKE %s';
        $args[] = $wpdb->esc_like($prefix) . '%';
    }
    $args[] = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
    // type_status_date index: post_type + post_status + post_date.
    $sql = "FROM {$wpdb->posts} p
        LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = '_thean_archive_state'
        WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_parent > 0
          AND p.post_mime_type IN ('image/jpeg', 'image/png')
          AND (" . implode(' OR ', $likes) . ")
          AND p.post_date_gmt < %s AND s.meta_id IS NULL";
    return [$sql, $args];
}

/** Id ảnh đủ điều kiện (cũ nhất trước), chưa có trạng thái. */
function thean_archive_candidates(int $days, int $limit): array
{
    global $wpdb;
    [$sql, $args] = thean_archive_candidate_sql($days);
    $args[] = $limit;
    return array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT p.ID {$sql} ORDER BY p.post_date ASC LIMIT %d", ...$args)));
}

/** Số ảnh còn chờ dời (chỉ màn cài đặt gọi). */
function thean_archive_backlog(int $days): int
{
    global $wpdb;
    [$sql, $args] = thean_archive_candidate_sql($days);
    return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$sql}", ...$args));
}

/**
 * Xếp việc tải lên cho tối đa `$limit` ảnh. `$force` = bỏ qua công tắc bật + khung giờ (nút Chạy thử).
 * Trả ['queued' => n, 'skipped' => n, 'error' => ''].
 */
function thean_archive_enqueue(int $limit, bool $force = false): array
{
    $out = ['queued' => 0, 'skipped' => 0, 'error' => ''];
    $s = thean_archive_settings();
    if (!$force && (!$s['enabled'] || !thean_archive_in_window((int) current_time('G')))) {
        return $out;
    }
    if (!thean_archive_account_ready($s)) {
        $out['error'] = 'Chưa chọn tài khoản Drive, hoặc tài khoản đang tắt / lỗi (Storage Link).';
        return $out;
    }
    $lock = 'thean_arch_' . md5($GLOBALS['wpdb']->prefix);
    if ((int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
        $out['error'] = 'Đang có lượt khác chạy.';
        return $out;
    }
    try {
        foreach (thean_archive_candidates($s['days'], $limit) as $id) {
            $file = (string) get_attached_file($id, true);
            $kind = thean_archive_kind(wp_basename($file));
            $parent = (int) wp_get_post_parent_id($id);
            $order = $parent > 0 && function_exists('wc_get_order') ? wc_get_order($parent) : null;
            if ($kind === '' || !$order instanceof WC_Order || !is_readable($file)) {
                thean_archive_mark($id, 'skip', ['error' => $kind === '' ? 'tên không thuộc phạm vi' : (!$order ? 'không gắn đơn' : 'không thấy file trên server')]);
                $out['skipped']++;
                continue;
            }
            $loc = thean_archive_location($s, $kind, (string) get_post_field('post_date', $id), (string) $order->get_order_number(), wp_basename($file));
            $job = stl_upload($s['account'], $loc['rel_path'], ['attachment_id' => $id, 'name' => $loc['name']], THEAN_ARCHIVE_CALLER, (string) $id);
            if ($job <= 0) {
                $out['error'] = 'Storage Link không nhận việc (xem tài khoản kho).';
                error_log('thean_image_archive: stl_upload trả 0 cho attachment ' . $id);
                break;
            }
            thean_archive_mark($id, 'queued', ['account' => $s['account'], 'job' => $job, 'rel_path' => $loc['rel_path'], 'name' => $loc['name'], 'error' => '']);
            $out['queued']++;
        }
    } finally {
        $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    return $out;
}

/* ───────────── Kết quả từ hàng đợi ───────────── */

/** Việc tải lên xong: kiểm checksum → ghi → đổi URL meta đơn → xoá file gốc. */
function thean_archive_on_done(array $job, array $result): void
{
    $id = (int) $job['caller_ref'];
    // failed: việc được bấm "thử lại" ở màn Storage Link sau khi đã báo lỗi hẳn — xong thì vẫn ghi nhận.
    if ($id <= 0 || !in_array(thean_archive_state($id), ['queued', 'failed'], true)) {
        return;
    }
    $file = (string) get_attached_file($id, true);
    $sha = is_readable($file) ? (string) hash_file('sha256', $file) : '';
    $remote_sha = (string) ($result['sha256'] ?? '');
    if ($sha === '' || $remote_sha === '' || !hash_equals($sha, $remote_sha) || empty($result['remote_id'])) {
        $why = $sha === '' ? 'không đọc được file trên server' : 'checksum lệch với bản trên Drive';
        thean_archive_mark($id, 'failed', ['error' => $why]);
        error_log('thean_image_archive: attachment ' . $id . ' — ' . $why . ', giữ nguyên file gốc');
        return;
    }
    $size = (int) filesize($file);
    thean_archive_mark($id, 'archived', [
        'account' => (int) $job['account_id'], 'remote_id' => (string) $result['remote_id'], 'sha256' => $sha,
        'size' => $size, 'rel_path' => (string) ($result['rel_path'] ?? ''), 'name' => (string) ($result['name'] ?? ''), 'error' => '',
    ]);
    update_post_meta($id, '_thean_archive_bytes', $size);
    thean_archive_rewrite_order_urls($id);
    if (!wp_delete_file_from_directory($file, wp_get_upload_dir()['basedir'])) {
        error_log('thean_image_archive: không xoá được file gốc ' . $file . ' (attachment ' . $id . ')');
    }
    thean_archive_purge_derived($id, $file);
}

/**
 * Xoá bản phụ trên server của ảnh đã dời (bản trên Drive chỉ là ảnh gốc — bản phụ sinh lại được, không cần giữ):
 * EWWW tự dọn WebP, backup (wp-content/ewww/image-backup) và dòng DB của nó; còn sót (thumbnail, WebP/AVIF plugin khác)
 * thì xoá theo tên; cuối cùng `sizes` về rỗng. Trả số file đã xoá. Xoá lỗi → error_log.
 */
function thean_archive_purge_derived(int $id, string $file): int
{
    if (function_exists('ewww_image_optimizer_delete') && !empty($GLOBALS['eio_backup'])) {
        ewww_image_optimizer_delete($id);
    }
    $dir = dirname($file);
    $stem = (string) preg_replace('/\.[^.\/]+$/', '', basename($file));
    $found = glob($dir . '/' . preg_replace('/([*?\[])/', '[$1]', $stem) . '*') ?: [];
    $deleted = 0;
    foreach (thean_archive_derived_names(basename($file), array_map('basename', $found)) as $name) {
        if (wp_delete_file_from_directory($dir . '/' . $name, wp_get_upload_dir()['basedir'])) {
            $deleted++;
        } else {
            error_log('thean_image_archive: không xoá được bản phụ ' . $dir . '/' . $name . ' (attachment ' . $id . ')');
        }
    }
    $meta = get_post_meta($id, '_wp_attachment_metadata', true);
    if (is_array($meta) && !empty($meta['sizes'])) {
        $meta['sizes'] = [];
        update_post_meta($id, '_wp_attachment_metadata', $meta);
    }
    return $deleted;
}

/** Đổi URL ảnh trong meta đơn (cả HPOS lẫn post meta) sang proxy. */
function thean_archive_rewrite_order_urls(int $id): void
{
    $order_id = (int) wp_get_post_parent_id($id);
    $order = $order_id > 0 ? wc_get_order($order_id) : null;
    $rel = (string) get_post_meta($id, '_wp_attached_file', true);
    if (!$order instanceof WC_Order || $rel === '') {
        return;
    }
    $proxy = thean_archive_proxy_url($id);
    foreach (THEAN_ARCHIVE_URL_META as $key) {
        $hpos = (string) $order->get_meta($key);
        $post = (string) get_post_meta($order_id, $key, true);
        $base = trim($hpos) !== '' ? $hpos : $post;
        $new = thean_archive_replace_url($base, $rel, $proxy);
        if ($new !== $base || thean_archive_replace_url($post, $rel, $proxy) !== $post) {
            thean_order_meta_set($order_id, $key, $new);
        }
    }
}

function thean_archive_on_failed(array $job, string $message): void
{
    $id = (int) $job['caller_ref'];
    if ($id > 0 && thean_archive_state($id) === 'queued') {
        thean_archive_mark($id, 'failed', ['error' => $message]);
        error_log('thean_image_archive: tải lên lỗi hẳn, attachment ' . $id . ' — ' . $message);
    }
}

/* ───────────── Đọc ảnh cho AI / code cần file trên đĩa ───────────── */

/** Id attachment từ URL ảnh — nhận cả URL proxy của ảnh đã dời (attachment_url_to_postid() không biết). 0 = không thấy. */
function thean_archive_url_to_id(string $url): int
{
    $query = (string) parse_url($url, PHP_URL_QUERY);
    parse_str($query, $q);
    if (!empty($q[THEAN_ARCHIVE_QUERY_VAR])) {
        $id = absint($q[THEAN_ARCHIVE_QUERY_VAR]);
        return $id > 0 && thean_archive_state($id) === 'archived' ? $id : 0;
    }
    return (int) attachment_url_to_postid($url);
}

/**
 * Đường dẫn đọc được của ảnh: file gốc trên server, hoặc — ảnh đã dời — bản tạm tải từ Drive (stl_local_copy, giữ 24 giờ,
 * kiểm SHA-256 với bản đã dời). '' = không có (plugin tắt, Drive lỗi, checksum lệch → error_log).
 */
function thean_archive_local_path(int $attachment_id): string
{
    $data = thean_archive_state($attachment_id) === 'archived' ? get_post_meta($attachment_id, '_thean_archive', true) : null;
    if (!is_array($data)) {
        $path = (string) get_attached_file($attachment_id);
        return $path !== '' && is_readable($path) ? $path : '';
    }
    if (!function_exists('stl_local_copy')) {
        return '';
    }
    $path = stl_local_copy((int) $data['account'], (string) $data['remote_id']);
    if (is_wp_error($path)) {
        error_log('thean_image_archive: không tải được bản tạm từ Drive, attachment ' . $attachment_id . ' — ' . $path->get_error_message());
        return '';
    }
    if (!empty($data['sha256']) && !hash_equals((string) $data['sha256'], (string) hash_file('sha256', $path))) {
        error_log('thean_image_archive: bản trên Drive khác bản đã dời, attachment ' . $attachment_id);
        return '';
    }
    return (string) $path;
}

/* ───────────── Proxy xem ảnh ───────────── */

function thean_archive_serve(): void
{
    if (!isset($_GET[THEAN_ARCHIVE_QUERY_VAR])) {
        return;
    }
    $id = absint($_GET[THEAN_ARCHIVE_QUERY_VAR]);
    if (!is_user_logged_in()) {
        auth_redirect();
    }
    if (!current_user_can('manage_woocommerce')) {
        wp_die('Không có quyền xem ảnh này.', '', ['response' => 403]);
    }
    $data = get_post_meta($id, '_thean_archive', true);
    if (thean_archive_state($id) !== 'archived' || !is_array($data) || empty($data['remote_id'])) {
        wp_die('Không tìm thấy ảnh.', '', ['response' => 404]);
    }
    if (!function_exists('stl_send_file')) {
        wp_die('Plugin Storage Link chưa bật — chưa xem được ảnh đã dời sang Drive.', '', ['response' => 503]);
    }
    stl_send_file((int) $data['account'], (string) $data['remote_id'], 'inline', THEAN_ARCHIVE_CACHE_SECONDS);
}

/* ───────────── Hook ───────────── */

add_filter('wp_get_attachment_url', static function ($url, $id) {
    return thean_archive_state((int) $id) === 'archived' ? thean_archive_proxy_url((int) $id) : $url;
}, 10, 2);

add_action('init', 'thean_archive_serve', 1);

add_action('stl_job_done', static function ($job, $result) {
    if (is_array($job) && ($job['caller'] ?? '') === THEAN_ARCHIVE_CALLER && ($job['op'] ?? '') === 'upload') {
        thean_archive_on_done($job, (array) $result);
    }
}, 10, 2);

add_action('stl_job_failed', static function ($job, $message) {
    if (is_array($job) && ($job['caller'] ?? '') === THEAN_ARCHIVE_CALLER) {
        thean_archive_on_failed($job, (string) $message);
    }
}, 10, 2);

add_action(THEAN_ARCHIVE_CRON, static function () {
    $r = thean_archive_enqueue(THEAN_ARCHIVE_BATCH);
    if ($r['error'] !== '' && thean_archive_settings()['enabled']) {
        error_log('thean_image_archive: ' . $r['error']);
    }
});

add_action('init', static function () {
    if (!wp_next_scheduled(THEAN_ARCHIVE_CRON)) {
        wp_schedule_event(time() + 300, 'thean_10min', THEAN_ARCHIVE_CRON); // lịch thean_10min: order-ops-step.php
    }
});

/* ───────────── Cài đặt ERP → Xử lý đơn ───────────── */

/** Số ảnh theo trạng thái + dung lượng đã giải phóng (byte). */
function thean_archive_stats(): array
{
    global $wpdb;
    $rows = (array) $wpdb->get_results("SELECT meta_value AS st, COUNT(*) AS n FROM {$wpdb->postmeta} WHERE meta_key = '_thean_archive_state' GROUP BY meta_value LIMIT 10", ARRAY_A);
    $out = ['queued' => 0, 'archived' => 0, 'failed' => 0, 'skip' => 0];
    foreach ($rows as $r) {
        $out[(string) $r['st']] = (int) $r['n'];
    }
    $out['bytes'] = (int) $wpdb->get_var("SELECT COALESCE(SUM(meta_value), 0) FROM {$wpdb->postmeta} WHERE meta_key = '_thean_archive_bytes'");
    return $out;
}

/** Bỏ trạng thái `failed` (tối đa 500 ảnh) để lượt sau chọn lại. Trả số ảnh. */
function thean_archive_retry_failed(): int
{
    global $wpdb;
    $ids = array_map('intval', (array) $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thean_archive_state' AND meta_value = 'failed' LIMIT 500"));
    foreach ($ids as $id) {
        delete_post_meta($id, '_thean_archive_state');
    }
    return count($ids);
}

/** Lỗi gần nhất (tối đa 10) để hiện ở màn cài đặt. */
function thean_archive_recent_failures(): array
{
    global $wpdb;
    $ids = array_map('intval', (array) $wpdb->get_col("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thean_archive_state' AND meta_value = 'failed' ORDER BY meta_id DESC LIMIT 10"));
    $out = [];
    foreach ($ids as $id) {
        $d = get_post_meta($id, '_thean_archive', true);
        $out[] = ['id' => $id, 'file' => wp_basename((string) get_post_meta($id, '_wp_attached_file', true)), 'error' => is_array($d) ? (string) ($d['error'] ?? '') : ''];
    }
    return $out;
}

/** Mục "☁️ Dời ảnh đơn cũ sang Drive" (gọi từ thean_order_ops_settings_section()). */
function thean_archive_settings_section(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $notice = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['thean_archive_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['thean_archive_nonce'])), 'thean_archive_save')) {
        $do = sanitize_key(wp_unslash($_POST['thean_archive_do'] ?? 'save'));
        if ($do === 'save') {
            $raw = isset($_POST['thean_archive']) && is_array($_POST['thean_archive']) ? wp_unslash($_POST['thean_archive']) : [];
            update_option(THEAN_ARCHIVE_OPTION, thean_archive_sanitize_settings($raw, thean_archive_settings()['site']), false);
            $notice = '✅ Đã lưu cài đặt dời ảnh.';
        } elseif ($do === 'trial') {
            $r = thean_archive_enqueue(THEAN_ARCHIVE_TRIAL, true);
            $notice = $r['error'] !== '' ? '⚠️ ' . $r['error'] : sprintf('✅ Đã xếp %d ảnh vào hàng đợi Storage Link (bỏ qua %d). Hàng đợi chạy mỗi 5 phút — tải lại trang để xem kết quả.', $r['queued'], $r['skipped']);
        } elseif ($do === 'retry') {
            $notice = sprintf('✅ %d ảnh lỗi sẽ được thử lại ở lượt sau.', thean_archive_retry_failed());
        }
    }
    $s = thean_archive_settings();
    $plugin = function_exists('stl_accounts');
    $accounts = $plugin ? stl_accounts(true) : [];
    $stats = thean_archive_stats();
    ?>
    <?php if ($notice !== '') : ?><div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
    <form method="post">
        <?php wp_nonce_field('thean_archive_save', 'thean_archive_nonce'); ?>
        <h2>☁️ Dời ảnh đơn cũ sang Drive</h2>
        <p class="description">Ảnh xuất kho, hoàn hàng / sự cố, Shopee cũ hơn số ngày dưới đây được chép lên Google Drive, so checksum rồi <strong>xoá bản trên server</strong>.
            Ảnh vẫn xem được trong đơn (lấy từ Drive, chỉ nhân viên quản lý đơn). Chạy nền 0h–6h, tối đa <?php echo (int) THEAN_ARCHIVE_BATCH; ?> ảnh / 10 phút.</p>
        <?php if (!$plugin) : ?>
            <p><strong>Chưa bật plugin Storage Link</strong> — cài và kết nối tài khoản Drive trước (Cài đặt ERP → Plugins → Storage Link).</p>
        <?php endif; ?>
        <table class="form-table" role="presentation"><tbody>
            <tr>
                <th scope="row">Bật</th>
                <td><input type="hidden" name="thean_archive[enabled]" value="0"><label><input type="checkbox" name="thean_archive[enabled]" value="1" <?php checked($s['enabled']); ?>> Tự dời ảnh mỗi đêm</label></td>
            </tr>
            <tr>
                <th scope="row"><label for="thean-archive-account">Tài khoản Drive</label></th>
                <td><select id="thean-archive-account" name="thean_archive[account]">
                    <option value="0">— chọn —</option>
                    <?php foreach ($accounts as $acc) : ?>
                        <option value="<?php echo (int) $acc['id']; ?>" <?php selected($s['account'], (int) $acc['id']); ?>><?php echo esc_html($acc['label'] . ((string) $acc['identity'] !== '' ? ' (' . $acc['identity'] . ')' : '')); ?></option>
                    <?php endforeach; ?>
                </select><?php if ($s['account'] > 0 && !thean_archive_account_ready($s)) : ?> <strong>⚠️ tài khoản đã chọn đang tắt / lỗi</strong><?php endif; ?></td>
            </tr>
            <tr>
                <th scope="row"><label for="thean-archive-folder">Thư mục</label></th>
                <td><input id="thean-archive-folder" type="text" class="regular-text" name="thean_archive[folder]" value="<?php echo esc_attr($s['folder']); ?>" placeholder="để trống = thư mục gốc của tài khoản">
                    / <input type="text" name="thean_archive[site]" value="<?php echo esc_attr($s['site']); ?>" style="width:180px" aria-label="Nhãn site"> / loại / YYYY-MM / mã đơn_tên file
                    <p class="description">Đường dẫn tính từ thư mục gốc đã đặt ở Storage Link; thư mục thiếu sẽ được tạo.</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="thean-archive-days">Ảnh cũ hơn</label></th>
                <td><input id="thean-archive-days" type="number" min="<?php echo (int) THEAN_ARCHIVE_MIN_DAYS; ?>" max="3650" name="thean_archive[days]" value="<?php echo (int) $s['days']; ?>" style="width:80px"> ngày</td>
            </tr>
            <tr>
                <th scope="row">Tình hình</th>
                <td>Đã dời <strong><?php echo (int) $stats['archived']; ?></strong> ảnh, giải phóng <strong><?php echo esc_html(size_format($stats['bytes'], 1) ?: '0 B'); ?></strong>
                    · đang chờ tải <?php echo (int) $stats['queued']; ?> · lỗi <strong><?php echo (int) $stats['failed']; ?></strong> · bỏ qua <?php echo (int) $stats['skip']; ?>
                    · còn <?php echo (int) thean_archive_backlog($s['days']); ?> ảnh đủ điều kiện.
                    <?php $fails = $stats['failed'] ? thean_archive_recent_failures() : []; ?>
                    <?php if ($fails) : ?><ul style="margin:6px 0 0 18px;list-style:disc"><?php foreach ($fails as $f) : ?><li>#<?php echo (int) $f['id']; ?> <?php echo esc_html($f['file'] . ' — ' . $f['error']); ?></li><?php endforeach; ?></ul><?php endif; ?></td>
            </tr>
        </tbody></table>
        <p>
            <button type="submit" class="button button-primary" name="thean_archive_do" value="save">Lưu cài đặt dời ảnh</button>
            <button type="submit" class="button" name="thean_archive_do" value="trial" <?php disabled(!thean_archive_account_ready($s)); ?>>Chạy thử <?php echo (int) THEAN_ARCHIVE_TRIAL; ?> ảnh ngay</button>
            <?php if ($stats['failed']) : ?><button type="submit" class="button" name="thean_archive_do" value="retry">Thử lại ảnh lỗi</button><?php endif; ?>
        </p>
        <p class="description">Chạy thử: xếp <?php echo (int) THEAN_ARCHIVE_TRIAL; ?> ảnh cũ nhất ngay (bỏ qua công tắc và khung giờ) — bản trên server sẽ bị xoá sau khi lên Drive. Mở một đơn có ảnh đó để kiểm ảnh vẫn xem được.</p>
    </form>
    <?php
}
