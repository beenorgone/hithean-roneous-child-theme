<?php
/**
 * 📝 Ghi nhật ký — LÕI DÙNG CHUNG: xem trước, ghi (chống ghi đôi), ảnh.
 *
 * quick_log_commit() là đường ghi DUY NHẤT (popup, tab, sau này MCP): bản ghi → quyền → chỗ ghi → hàm ghi sẵn có của
 * site (adapter `quick_log_resolve()` / `quick_log_write()`). Xem trước dựng đúng chuỗi sẽ ghi và không ghi gì.
 *
 * GIỐNG HỆT ở 3 repo — sửa ở ivarvietnam `erp/modules/quick-log/core/`, chạy `php tools/quick-log-sync.php`.
 *
 * Bản ghi đã resolve (adapter trả): ['type','id','kind','code','title','url','type_label','store' => ['label','format',…]].
 * `kind` = 'post' thì ảnh được gắn post_parent = bản ghi.
 *
 * @package quick-log
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Thông tin bản ghi gửi về popup (không lộ cấu trúc nội bộ). */
function quick_log_record_payload(array $rec): array
{
    return [
        'token'     => $rec['type'] . ':' . $rec['id'],
        'type'      => $rec['type'],
        'id'        => $rec['id'],
        'code'      => $rec['code'],
        'title'     => $rec['title'],
        'url'       => $rec['url'],
        'typeLabel' => $rec['type_label'],
        'where'     => $rec['store']['label'],
    ];
}

/**
 * Ảnh đã tải lên popup bởi chính người này, chưa ghi vào đâu. ID lạ / của người khác → lỗi.
 *
 * @param int[] $ids
 * @return int[]|WP_Error
 */
function quick_log_pending_images(array $ids)
{
    $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
    $max = quick_log_get_settings()['max_images'];
    if (count($ids) > $max) {
        return new WP_Error('quick_log_images', sprintf('Tối đa %d ảnh mỗi lần ghi.', $max));
    }
    foreach ($ids as $id) {
        $post = get_post($id);
        if (!$post || $post->post_type !== 'attachment' || (int) $post->post_author !== get_current_user_id()
            || get_post_meta($id, QUICK_LOG_PENDING_META, true) === '') {
            return new WP_Error('quick_log_images', 'Ảnh #' . $id . ' không hợp lệ hoặc đã dùng — tải lại ảnh.');
        }
    }

    return $ids;
}

/**
 * Dựng nội dung theo chỗ ghi của bản ghi. Trả [thân đã định dạng, link ảnh].
 *
 * @return array{0:string,1:string[]}|WP_Error
 */
function quick_log_build_body(array $rec, string $text, bool $report, array $image_ids)
{
    $text = trim(sanitize_textarea_field($text));
    $urls = array_map(static fn(int $id): string => (string) wp_get_attachment_url($id), $image_ids);
    $body = quick_log_compose($text, $urls);
    if ($body === '') {
        return new WP_Error('quick_log_empty', 'Nhập nội dung hoặc thêm ảnh.');
    }
    $body = quick_log_format_body($rec['store']['format'], $body, $report);
    if ((function_exists('mb_strlen') ? mb_strlen($body) : strlen($body)) > QUICK_LOG_TEXT_MAX) {
        return new WP_Error('quick_log_long', sprintf('Nội dung quá dài (tối đa %s ký tự).', number_format(QUICK_LOG_TEXT_MAX, 0, ',', '.')));
    }

    return [$body, $urls];
}

/**
 * Xem trước: đúng chuỗi sẽ ghi + nơi ghi. Không ghi, không gửi.
 *
 * @return array|WP_Error
 */
function quick_log_preview(string $type_key, int $id, string $text, bool $report, array $image_ids)
{
    $rec = quick_log_resolve($type_key, $id);
    if (is_wp_error($rec)) {
        return $rec;
    }
    $images = quick_log_pending_images($image_ids);
    if (is_wp_error($images)) {
        return $images;
    }
    $built = quick_log_build_body($rec, $text, $report, $images);
    if (is_wp_error($built)) {
        return $built;
    }
    [$body] = $built;

    return [
        'record'  => quick_log_record_payload($rec),
        'where'   => $rec['store']['label'] . ' của ' . $rec['code'],
        'entry'   => quick_log_entry_preview($rec['store']['format'], $body, current_time('Y-m-d H:i:s'), quick_log_site_actor()),
        'images'  => count($images),
    ];
}

/**
 * Ghi thật. `$uid` = mã một lần mở popup: bấm lại / mạng chập chờn không ghi hai lần.
 *
 * @return array|WP_Error
 */
function quick_log_commit(string $type_key, int $id, string $text, bool $report, array $image_ids, string $uid)
{
    global $wpdb;
    $uid = (string) preg_replace('/[^a-z0-9]/', '', strtolower($uid));
    if (strlen($uid) < 8) {
        return new WP_Error('quick_log_uid', 'Thiếu mã phiên ghi — tải lại popup.');
    }
    $key = 'quick_log_' . md5(get_current_user_id() . '|' . $uid);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $key)) !== '1') {
        return new WP_Error('quick_log_busy', 'Đang ghi lần trước, chờ vài giây.');
    }
    try {
        $done = get_transient($key);
        if (is_array($done)) {
            return $done + ['duplicate' => true];
        }
        $rec = quick_log_resolve($type_key, $id);
        if (is_wp_error($rec)) {
            return $rec;
        }
        $images = quick_log_pending_images($image_ids);
        if (is_wp_error($images)) {
            return $images;
        }
        $built = quick_log_build_body($rec, $text, $report, $images);
        if (is_wp_error($built)) {
            return $built;
        }
        $written = quick_log_write($rec, $built[0]);
        if (is_wp_error($written)) {
            error_log(sprintf('[quick-log] ghi %s:%d lỗi: %s', $type_key, $id, $written->get_error_message()));
            return $written;
        }
        foreach ($images as $image_id) {
            delete_post_meta($image_id, QUICK_LOG_PENDING_META);
            update_post_meta($image_id, QUICK_LOG_RECORD_META, $type_key . ':' . $id);
            if ($rec['kind'] === 'post') {
                wp_update_post(['ID' => $image_id, 'post_parent' => $id]);
            }
        }
        $result = [
            'record'  => quick_log_record_payload($rec),
            'message' => 'Đã ghi vào ' . $rec['store']['label'] . ' của ' . $rec['code'] . '.',
        ];
        set_transient($key, $result, 10 * MINUTE_IN_SECONDS);

        return $result;
    } finally {
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }
}

/**
 * Tải một ảnh lên Media cho popup (chưa gắn bản ghi; cờ chờ để cron dọn nếu bỏ dở).
 *
 * @return array{id:int,url:string,thumb:string}|WP_Error
 */
function quick_log_upload_image(string $field)
{
    $file = $_FILES[$field] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nơi gọi đã check_ajax_referer
    if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        return new WP_Error('quick_log_upload', 'Tải ảnh thất bại.');
    }
    $settings = quick_log_get_settings();
    if ($settings['max_images'] < 1) {
        return new WP_Error('quick_log_upload', 'Ghi nhật ký đang tắt phần ảnh.');
    }
    if ((int) $file['size'] > $settings['max_image_mb'] * MB_IN_BYTES) {
        return new WP_Error('quick_log_upload', sprintf('Ảnh vượt quá %d MB.', $settings['max_image_mb']));
    }
    $info = @getimagesize((string) $file['tmp_name']);
    $mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
    if (!isset($mimes[$mime])) {
        return new WP_Error('quick_log_upload', 'Chỉ nhận ảnh JPG, PNG, WEBP hoặc GIF.');
    }
    // Tên trên đĩa ngẫu nhiên: link ảnh nằm trong ghi chú, không đoán được tên file của người khác.
    $_FILES[$field]['name'] = 'nhat-ky-' . strtolower(wp_generate_password(12, false)) . '.' . $mimes[$mime];
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $attachment_id = media_handle_upload($field, 0, ['post_title' => 'Ảnh nhật ký'], [
        'test_form' => false,
        'mimes'     => ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'],
    ]);
    if (is_wp_error($attachment_id)) {
        return $attachment_id;
    }
    update_post_meta($attachment_id, QUICK_LOG_PENDING_META, (string) time());
    $thumb = wp_get_attachment_image_url($attachment_id, 'thumbnail') ?: wp_get_attachment_url($attachment_id);

    return ['id' => (int) $attachment_id, 'url' => (string) wp_get_attachment_url($attachment_id), 'thumb' => (string) $thumb];
}
