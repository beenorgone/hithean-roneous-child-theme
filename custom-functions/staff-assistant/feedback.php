<?php
/**
 * Trợ lý hướng dẫn — phản hồi cần quản lý xử lý: câu AI không trả lời được (covered=false, tự ghi) và câu nhân viên bấm
 * 👎 Chưa đúng. Mỗi lượt một dòng ở bảng {prefix}thean_sa_feedback (không dùng option — nhiều người ghi cùng lúc).
 *
 *  - Gộp: câu "chưa có hướng dẫn" trùng (cùng vai trò, cùng câu sau khi bỏ dấu) còn mở trong 7 ngày → tăng `hits`,
 *    không báo lại. Báo sai luôn là dòng mới (hạn mức mềm 10 lượt / giờ / người).
 *  - Dữ liệu cá nhân trong câu hỏi / ghi chú bị che (thean_sa_redact) trước khi lưu và gửi.
 *  - Thông báo: cron một lần `thean_sa_feedback_notify` (khai ở notify.php, nạp mọi request) → kênh / chủ đề Lark
 *    `huong_dan`. Có Ops Notify: quản trị chuyển chủ đề sang nhóm Telegram ở 🔔 Thông báo. Gửi lỗi → lưu notify_error +
 *    error_log, quản lý thấy ở danh sách 📥 và bấm Gửi lại.
 *  - Quản lý (quyền `manage_woocommerce`, filter `thean_staff_assistant_manager_cap`) xem / đánh dấu đã xử lý ở 📥 trong widget.
 */
if (!defined('ABSPATH')) exit;

defined('THEAN_SA_WRONG_PER_HOUR') || define('THEAN_SA_WRONG_PER_HOUR', 10);

function thean_sa_can_manage(): bool
{
    return current_user_can((string) apply_filters('thean_staff_assistant_manager_cap', 'manage_woocommerce'));
}

/** Link mở thẳng danh sách 📥 (widget đọc ?thean_sa=inbox). */
function thean_sa_inbox_url(): string
{
    return home_url('/quan-ly-don/?thean_workspace=assistant&thean_sa=inbox');
}

/** Bảng phản hồi — tạo / nâng qua thean_sa_db_install() (db.php, một chỗ cho mọi bảng của trợ lý). */
function thean_sa_feedback_install(): void
{
    thean_sa_db_install();
}

/**
 * Ghi một phản hồi. $f: kind, role, page, question, answer, source_ids[], staff_note.
 * @return array{id:int, new:bool}|WP_Error
 */
function thean_sa_feedback_record(array $f)
{
    global $wpdb;
    $kinds = thean_sa_feedback_kinds();
    $kind = (string) ($f['kind'] ?? '');
    if (!isset($kinds[$kind])) {
        return new WP_Error('thean_sa_kind', 'Loại phản hồi không hợp lệ.');
    }
    thean_sa_feedback_install();
    $table = thean_sa_feedback_table();
    $question = thean_sa_redact(thean_sa_clean((string) ($f['question'] ?? ''), 1500));
    $role = sanitize_key((string) ($f['role'] ?? ''));
    $hash = thean_sa_feedback_hash($kind, $role, $question);
    $now = current_time('mysql');

    $lock = 'thean_sa_' . md5($wpdb->prefix . '|' . $hash);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock))) {
        return new WP_Error('thean_sa_lock', 'Hệ thống bận, thử lại.');
    }
    try {
        if ($kind === 'uncovered') {
            $since = gmdate('Y-m-d H:i:s', strtotime($now) - 7 * DAY_IN_SECONDS);
            $id = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE qhash = %s AND status = 'open' AND created_at >= %s ORDER BY id DESC LIMIT 1",
                $hash,
                $since
            ));
            if ($id) {
                $wpdb->query($wpdb->prepare("UPDATE {$table} SET hits = hits + 1, last_at = %s WHERE id = %d", $now, $id));
                return ['id' => $id, 'new' => false];
            }
        }
        $ok = $wpdb->insert($table, [
            'kind'       => $kind,
            'status'     => 'open',
            'qhash'      => $hash,
            'role'       => $role,
            'page'       => thean_sa_page_path((string) ($f['page'] ?? '')),
            'question'   => $question,
            'answer'     => thean_sa_redact(thean_sa_clean((string) ($f['answer'] ?? ''), 4000)),
            'source_ids' => mb_substr(implode(',', array_map('strval', (array) ($f['source_ids'] ?? []))), 0, 500, 'UTF-8'),
            'staff_note' => thean_sa_redact(thean_sa_clean((string) ($f['staff_note'] ?? ''), 1500)),
            'user_id'    => get_current_user_id(),
            'hits'       => 1,
            'created_at' => $now,
            'last_at'    => $now,
            'resolution' => '',
        ]);
        if (!$ok) {
            error_log('[staff-assistant] ghi phản hồi lỗi: ' . $wpdb->last_error);
            return new WP_Error('thean_sa_db', 'Không lưu được phản hồi.');
        }
        $id = (int) $wpdb->insert_id;
    } finally {
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    wp_schedule_single_event(time(), 'thean_sa_feedback_notify', [$id]);
    if (wp_rand(1, 50) === 1) {
        // Dọn: mục đã xử lý > 180 ngày, mọi mục > 365 ngày.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE (status = 'done' AND created_at < %s) OR created_at < %s",
            gmdate('Y-m-d H:i:s', strtotime($now) - 180 * DAY_IN_SECONDS),
            gmdate('Y-m-d H:i:s', strtotime($now) - 365 * DAY_IN_SECONDS)
        ));
    }

    return ['id' => $id, 'new' => true];
}

function thean_sa_feedback_get(int $id): ?array
{
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . thean_sa_feedback_table() . ' WHERE id = %d', $id), ARRAY_A);

    return is_array($row) ? $row : null;
}

/** Gửi thông báo cho một dòng (cron hoặc nút Gửi lại). '' = đã gửi, ngược lại là lỗi (đã lưu vào dòng). */
function thean_sa_feedback_send(int $id): string
{
    global $wpdb;
    $row = thean_sa_feedback_get($id);
    if (!$row) {
        return 'Không tìm thấy phản hồi #' . $id;
    }
    $user = $row['user_id'] ? get_userdata((int) $row['user_id']) : null;
    $row['user_name'] = $user ? $user->display_name : '';
    child_theme_lark_load();
    $error = child_theme_lark_notify('huong_dan', thean_sa_feedback_card($row, thean_sa_roles(), thean_sa_inbox_url()));
    $wpdb->update(thean_sa_feedback_table(), $error === ''
        ? ['notified_at' => current_time('mysql'), 'notify_error' => '']
        : ['notify_error' => mb_substr($error, 0, 250, 'UTF-8')], ['id' => $id]);
    if ($error !== '') {
        error_log('[staff-assistant] gửi thông báo phản hồi #' . $id . ' lỗi: ' . $error);
    }

    return $error;
}

function thean_sa_feedback_open_count(): int
{
    global $wpdb;
    thean_sa_feedback_install();

    return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . thean_sa_feedback_table() . " WHERE status = 'open'");
}

/** Danh sách cho quản lý: mục mở (mới nhất trước), hoặc đã xử lý 30 ngày gần nhất. */
function thean_sa_feedback_list(string $status, int $limit = 50): array
{
    global $wpdb;
    thean_sa_feedback_install();
    $table = thean_sa_feedback_table();
    $rows = $status === 'done'
        ? $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE status = 'done' AND resolved_at >= %s ORDER BY resolved_at DESC LIMIT %d", gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - 30 * DAY_IN_SECONDS), $limit), ARRAY_A)
        : $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE status = 'open' ORDER BY last_at DESC LIMIT %d", $limit), ARRAY_A);
    $kinds = thean_sa_feedback_kinds();
    $roles = thean_sa_roles();
    $names = [];
    $out = [];
    foreach ((array) $rows as $r) {
        foreach (['user_id', 'resolved_by'] as $k) {
            $uid = (int) $r[$k];
            if ($uid && !isset($names[$uid])) {
                $u = get_userdata($uid);
                $names[$uid] = $u ? $u->display_name : '#' . $uid;
            }
        }
        $out[] = [
            'id'           => (int) $r['id'],
            'kind'         => (string) $r['kind'],
            'kind_label'   => (string) ($kinds[$r['kind']]['label'] ?? $r['kind']),
            'role'         => (string) ($roles[$r['role']]['label'] ?? $r['role']),
            'page'         => (string) $r['page'],
            'question'     => (string) $r['question'],
            'answer'       => (string) $r['answer'],
            'staff_note'   => (string) $r['staff_note'],
            'user'         => (string) ($names[(int) $r['user_id']] ?? ''),
            'hits'         => (int) $r['hits'],
            'created_at'   => (string) $r['created_at'],
            'last_at'      => (string) $r['last_at'],
            'notified'     => !empty($r['notified_at']),
            'notify_error' => (string) $r['notify_error'],
            'resolution'   => (string) $r['resolution'],
            'resolved_by'  => (string) ($names[(int) $r['resolved_by']] ?? ''),
            'resolved_at'  => (string) ($r['resolved_at'] ?? ''),
        ];
    }

    return $out;
}

/** Kiểm nonce + quyền chung cho AJAX phản hồi. */
function thean_sa_feedback_guard(bool $manager): void
{
    if (!check_ajax_referer('thean_sa', 'nonce', false)) {
        wp_send_json_error(['message' => 'Phiên làm việc hết hạn, tải lại trang.'], 403);
    }
    if (!thean_sa_can_use() || ($manager && !thean_sa_can_manage())) {
        wp_send_json_error(['message' => 'Không có quyền.'], 403);
    }
}

/** Nhân viên bấm 👎 Chưa đúng dưới một câu trả lời. */
add_action('wp_ajax_thean_staff_assistant_feedback', 'thean_sa_ajax_feedback');
function thean_sa_ajax_feedback(): void
{
    thean_sa_feedback_guard(false);
    $question = thean_sa_clean((string) wp_unslash($_POST['question'] ?? ''), 1500);
    $note = thean_sa_clean((string) wp_unslash($_POST['note'] ?? ''), 1500);
    if (mb_strlen($question, 'UTF-8') < 3) {
        wp_send_json_error(['message' => 'Thiếu câu hỏi cần báo.'], 400);
    }
    $rl_key = 'thean_sa_fb_' . get_current_user_id();
    $hits = (int) get_transient($rl_key);
    if ($hits >= THEAN_SA_WRONG_PER_HOUR) {
        wp_send_json_error(['message' => 'Bạn đã báo nhiều lần trong giờ này — nhắn trực tiếp quản lý giúp mình.'], 429);
    }
    set_transient($rl_key, $hits + 1, HOUR_IN_SECONDS); // hạn mức mềm
    $result = thean_sa_feedback_record([
        'kind'       => 'wrong',
        'role'       => sanitize_key(wp_unslash($_POST['role'] ?? '')),
        'page'       => (string) wp_unslash($_POST['page'] ?? ''),
        'question'   => $question,
        'answer'     => (string) wp_unslash($_POST['answer'] ?? ''),
        'source_ids' => array_slice(array_map('sanitize_text_field', (array) json_decode((string) wp_unslash($_POST['source_ids'] ?? '[]'), true)), 0, 6),
        'staff_note' => $note,
    ]);
    if (is_wp_error($result)) {
        wp_send_json_error(['message' => $result->get_error_message()], 500);
    }
    wp_send_json_success(['id' => $result['id']]);
}

/** Quản lý: danh sách 📥 (status=open|done). */
add_action('wp_ajax_thean_staff_assistant_inbox', 'thean_sa_ajax_inbox');
function thean_sa_ajax_inbox(): void
{
    thean_sa_feedback_guard(true);
    $status = sanitize_key(wp_unslash($_POST['status'] ?? 'open')) === 'done' ? 'done' : 'open';
    wp_send_json_success(['items' => thean_sa_feedback_list($status), 'open' => thean_sa_feedback_open_count()]);
}

/** Quản lý: op=resolve (đánh dấu đã xử lý + ghi chú) | resend (gửi lại thông báo lỗi). */
add_action('wp_ajax_thean_staff_assistant_resolve', 'thean_sa_ajax_resolve');
function thean_sa_ajax_resolve(): void
{
    global $wpdb;
    thean_sa_feedback_guard(true);
    $id = absint($_POST['id'] ?? 0);
    $row = $id ? thean_sa_feedback_get($id) : null;
    if (!$row) {
        wp_send_json_error(['message' => 'Không tìm thấy mục này.'], 404);
    }
    if (sanitize_key(wp_unslash($_POST['op'] ?? '')) === 'resend') {
        $error = thean_sa_feedback_send($id);
        if ($error !== '') {
            wp_send_json_error(['message' => 'Gửi lỗi: ' . $error], 502);
        }
        wp_send_json_success(['message' => 'Đã gửi lại.']);
    }
    if ($row['status'] !== 'open') {
        wp_send_json_error(['message' => 'Mục này đã được xử lý.'], 409);
    }
    $note = thean_sa_redact(thean_sa_clean((string) wp_unslash($_POST['resolution'] ?? ''), 1500));
    // Tùy chọn: ghi luôn câu trả lời đúng vào 📚 thư viện (đã duyệt) — lần sau hỏi giống thì trả thẳng.
    $lib_answer = trim((string) wp_unslash($_POST['library_answer'] ?? ''));
    $saved = null;
    if ($lib_answer !== '') {
        $saved = thean_sa_library_save((string) $row['question'], $lib_answer, (string) $row['role'], 'publish', 'feedback', $id);
        if (is_wp_error($saved)) {
            wp_send_json_error(['message' => 'Chưa lưu được vào thư viện: ' . $saved->get_error_message()], 400);
        }
        $note = trim($note . ' 📚 Đã thêm vào thư viện #' . $saved['id'] . '.');
    }
    $done = $wpdb->query($wpdb->prepare(
        'UPDATE ' . thean_sa_feedback_table() . " SET status = 'done', resolved_by = %d, resolved_at = %s, resolution = %s WHERE id = %d AND status = 'open'",
        get_current_user_id(),
        current_time('mysql'),
        $note,
        $id
    ));
    if (!$done) {
        wp_send_json_error(['message' => 'Mục này vừa được người khác xử lý.'], 409);
    }
    wp_send_json_success(['open' => thean_sa_feedback_open_count(), 'library_id' => $saved['id'] ?? 0]);
}
