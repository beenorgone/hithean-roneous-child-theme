<?php
/**
 * Trợ lý hướng dẫn — 📚 thư viện câu trả lời dùng lại (bảng {prefix}thean_sa_answers, db.php).
 *
 *  - Tìm trước: đang gõ → gợi ý câu đã có (op=search); gửi câu hỏi → câu gần như trùng (≥ THEAN_SA_LIBRARY_DIRECT) trả
 *    thẳng từ thư viện, không gọi AI; câu gần giống (≥ THEAN_SA_LIBRARY_SIMILAR) hiện thành "câu tương tự" cạnh câu AI.
 *    Có ảnh / nhân viên bấm "Vẫn hỏi AI" → bỏ qua thư viện.
 *  - Lưu: nút 💾 dưới câu AI. Nhân viên lưu → nháp chờ quản lý duyệt; quản lý lưu → dùng ngay. Quản lý xử lý mục 📥 có thể
 *    ghi luôn câu trả lời đúng vào thư viện. Nháp không bao giờ được trả cho nhân viên hay đưa vào AI.
 *  - Một câu (theo vai trò + câu hỏi bỏ dấu) = một dòng (UNIQUE qhash). Nhân viên không ghi đè câu đã duyệt.
 *  - Câu đã duyệt cũng là một nguồn kiến thức của AI (nguồn `library`, sources.php), làm mới theo option thean_sa_library_version.
 */
if (!defined('ABSPATH')) exit;

function thean_sa_library_version(): string
{
    return (string) get_option('thean_sa_library_version', '0');
}

/** Ghi nhận thư viện đổi: bỏ cache danh sách + đổi chữ ký kho kiến thức (cache câu trả lời AI cũ tự hết hiệu lực). */
function thean_sa_library_bump(): void
{
    update_option('thean_sa_library_version', (string) microtime(true), false);
    delete_transient('thean_sa_library');
}

function thean_sa_library_hash(string $role, string $question): string
{
    return md5('lib|' . $role . '|' . thean_sa_norm($question));
}

/** Câu đã duyệt (dùng để so khớp + làm nguồn kiến thức). Cache transient theo phiên bản thư viện. */
function thean_sa_library_published(): array
{
    $cached = get_transient('thean_sa_library');
    if (is_array($cached) && ($cached['v'] ?? '') === thean_sa_library_version()) {
        return $cached['items'];
    }
    global $wpdb;
    thean_sa_db_install();
    $rows = (array) $wpdb->get_results('SELECT id, role, question, answer, status FROM ' . thean_sa_answers_table() . " WHERE status = 'publish' ORDER BY uses DESC, id DESC LIMIT 1000", ARRAY_A);
    $items = array_map(static function (array $r): array {
        return ['id' => (int) $r['id'], 'role' => (string) $r['role'], 'question' => (string) $r['question'], 'answer' => (string) $r['answer'], 'status' => 'publish'];
    }, $rows);
    set_transient('thean_sa_library', ['v' => thean_sa_library_version(), 'items' => $items], 12 * HOUR_IN_SECONDS);

    return $items;
}

/** @return array{direct: ?array, similar: array} — direct: câu trả thẳng; similar: [{id, question, answer, score}] */
function thean_sa_library_find(string $question, string $role): array
{
    $items = thean_sa_library_published();
    $by_id = array_column($items, null, 'id');
    $direct = null;
    $similar = [];
    foreach (thean_sa_library_match($items, $question, $role, THEAN_SA_LIBRARY_SIMILAR, 4) as $m) {
        $it = $by_id[$m['id']] + ['score' => $m['score']];
        if (!$direct && $m['score'] >= THEAN_SA_LIBRARY_DIRECT) {
            $direct = $it;
        } else {
            $similar[] = ['id' => $it['id'], 'question' => $it['question'], 'answer' => $it['answer'], 'score' => $m['score']];
        }
    }

    return ['direct' => $direct, 'similar' => array_slice($similar, 0, 3)];
}

function thean_sa_library_use(int $id): void
{
    global $wpdb;
    $wpdb->query($wpdb->prepare('UPDATE ' . thean_sa_answers_table() . " SET uses = uses + 1, last_used_at = %s WHERE id = %d AND status = 'publish'", current_time('mysql'), $id));
}

function thean_sa_library_get(int $id): ?array
{
    global $wpdb;
    thean_sa_db_install();
    $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . thean_sa_answers_table() . ' WHERE id = %d', $id), ARRAY_A);

    return is_array($row) ? $row : null;
}

/**
 * Lưu một câu vào thư viện. $status: publish (quản lý) | draft (nhân viên). $origin: ai | manager | feedback.
 * Câu cùng vai trò + cùng câu hỏi đã có: quản lý ghi đè; nhân viên chỉ ghi đè nháp (câu đã duyệt → lỗi 'exists').
 * @return array{id:int, status:string, updated:bool}|WP_Error
 */
function thean_sa_library_save(string $question, string $answer, string $role, string $status, string $origin = 'ai', int $feedback_id = 0)
{
    global $wpdb;
    $question = thean_sa_redact(thean_sa_clean($question, 1500));
    $answer = thean_sa_redact(thean_sa_clean($answer, 6000));
    $role = isset(thean_sa_roles()[$role]) ? $role : '';
    $status = $status === 'publish' ? 'publish' : 'draft';
    if (mb_strlen($question, 'UTF-8') < 3 || mb_strlen($answer, 'UTF-8') < 3) {
        return new WP_Error('thean_sa_library_empty', 'Thiếu câu hỏi hoặc câu trả lời.');
    }
    thean_sa_db_install();
    $table = thean_sa_answers_table();
    $hash = thean_sa_library_hash($role, $question);
    $now = current_time('mysql');
    $uid = get_current_user_id();
    $lock = 'thean_sa_lib_' . md5($wpdb->prefix . '|' . $hash);
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock))) {
        return new WP_Error('thean_sa_lock', 'Hệ thống bận, thử lại.');
    }
    try {
        $existing = $wpdb->get_row($wpdb->prepare("SELECT id, status FROM {$table} WHERE qhash = %s", $hash), ARRAY_A);
        if ($existing) {
            if ($existing['status'] === 'publish' && $status !== 'publish') {
                return new WP_Error('thean_sa_library_exists', 'Câu này đã có trong thư viện (đã duyệt). Thấy chưa đúng thì bấm 👎 để báo quản lý.');
            }
            $ok = $wpdb->update($table, ['question' => $question, 'answer' => $answer, 'status' => $status, 'updated_by' => $uid, 'updated_at' => $now] + ($feedback_id ? ['feedback_id' => $feedback_id] : []), ['id' => (int) $existing['id']]);
            $id = (int) $existing['id'];
            $updated = true;
        } else {
            $ok = $wpdb->insert($table, [
                'qhash' => $hash, 'role' => $role, 'question' => $question, 'answer' => $answer, 'status' => $status,
                'origin' => in_array($origin, ['ai', 'manager', 'feedback'], true) ? $origin : 'ai', 'feedback_id' => $feedback_id,
                'created_by' => $uid, 'created_at' => $now, 'updated_by' => $uid, 'updated_at' => $now,
            ]);
            $id = (int) $wpdb->insert_id;
            $updated = false;
        }
        if ($ok === false) {
            error_log('[staff-assistant] lưu thư viện lỗi: ' . $wpdb->last_error);
            return new WP_Error('thean_sa_db', 'Không lưu được vào thư viện.');
        }
    } finally {
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
    thean_sa_library_bump();

    return ['id' => $id, 'status' => $status, 'updated' => $updated];
}

/** Nguồn kiến thức `library` (sources.php): mỗi câu đã duyệt là một mục. */
function thean_sa_source_library(): array
{
    return array_map(static function (array $it): array {
        return [
            'id'       => 'library#' . $it['id'],
            'title'    => '📚 Thư viện câu trả lời › ' . mb_substr($it['question'], 0, 120, 'UTF-8'),
            'roles'    => $it['role'] !== '' ? [$it['role']] : [],
            'pages'    => [],
            'keywords' => [$it['question']],
            'text'     => "Câu hỏi: " . $it['question'] . "\nCâu trả lời đã duyệt: " . $it['answer'],
        ];
    }, thean_sa_library_published());
}

/** Danh sách cho quản lý (📚 trong 📥): status draft | publish | all, tìm theo chữ. */
function thean_sa_library_list(string $status, string $search, int $limit = 100): array
{
    global $wpdb;
    thean_sa_db_install();
    $table = thean_sa_answers_table();
    $where = in_array($status, ['draft', 'publish'], true) ? $wpdb->prepare('status = %s', $status) : '1=1';
    if ($search !== '') {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $where .= $wpdb->prepare(' AND (question LIKE %s OR answer LIKE %s)', $like, $like);
    }
    $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY status = 'draft' DESC, updated_at DESC LIMIT %d", $limit), ARRAY_A);
    $roles = thean_sa_roles();
    $names = [];

    return array_map(static function (array $r) use ($roles, &$names): array {
        $uid = (int) $r['updated_by'];
        if ($uid && !isset($names[$uid])) {
            $u = get_userdata($uid);
            $names[$uid] = $u ? $u->display_name : '#' . $uid;
        }
        return [
            'id' => (int) $r['id'], 'question' => (string) $r['question'], 'answer' => (string) $r['answer'],
            'role' => (string) $r['role'], 'role_label' => (string) ($roles[$r['role']]['label'] ?? 'Mọi vai trò'),
            'status' => (string) $r['status'], 'uses' => (int) $r['uses'], 'updated_at' => (string) $r['updated_at'],
            'updated_by' => (string) ($names[$uid] ?? ''),
        ];
    }, $rows);
}

function thean_sa_library_draft_count(): int
{
    global $wpdb;
    thean_sa_db_install();

    return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . thean_sa_answers_table() . " WHERE status = 'draft'");
}

/** AJAX một cửa: op = search | use | save (nhân viên) · list | update | delete (quản lý). */
add_action('wp_ajax_thean_staff_assistant_library', 'thean_sa_ajax_library');
function thean_sa_ajax_library(): void
{
    global $wpdb;
    $op = sanitize_key(wp_unslash($_POST['op'] ?? ''));
    $manager_ops = ['list', 'update', 'delete'];
    thean_sa_feedback_guard(in_array($op, $manager_ops, true));
    $role = sanitize_key(wp_unslash($_POST['role'] ?? ''));

    if ($op === 'search') {
        $q = thean_sa_clean((string) wp_unslash($_POST['q'] ?? ''), 300);
        wp_send_json_success(['items' => mb_strlen($q, 'UTF-8') < 6 ? [] : thean_sa_library_find($q, $role)['similar'] + []]);
    }
    if ($op === 'use') {
        thean_sa_library_use(absint($_POST['id'] ?? 0));
        wp_send_json_success([]);
    }
    if ($op === 'save') {
        $manager = thean_sa_can_manage();
        $r = thean_sa_library_save((string) wp_unslash($_POST['question'] ?? ''), (string) wp_unslash($_POST['answer'] ?? ''), $role, $manager ? 'publish' : 'draft', $manager ? 'manager' : 'ai');
        if (is_wp_error($r)) {
            wp_send_json_error(['message' => $r->get_error_message()], $r->get_error_code() === 'thean_sa_library_exists' ? 409 : 400);
        }
        wp_send_json_success($r + ['message' => $r['status'] === 'publish' ? 'Đã lưu vào thư viện.' : 'Đã gửi vào thư viện — chờ quản lý duyệt.']);
    }
    if ($op === 'list') {
        wp_send_json_success([
            'items'  => thean_sa_library_list(sanitize_key(wp_unslash($_POST['status'] ?? 'all')), thean_sa_clean((string) wp_unslash($_POST['q'] ?? ''), 200)),
            'drafts' => thean_sa_library_draft_count(),
        ]);
    }
    $id = absint($_POST['id'] ?? 0);
    $row = $id ? thean_sa_library_get($id) : null;
    if (!$row) {
        wp_send_json_error(['message' => 'Không tìm thấy câu này.'], 404);
    }
    if ($op === 'delete') {
        $wpdb->delete(thean_sa_answers_table(), ['id' => $id]);
        thean_sa_library_bump();
        wp_send_json_success(['drafts' => thean_sa_library_draft_count()]);
    }
    if ($op === 'update') {
        $question = thean_sa_redact(thean_sa_clean((string) wp_unslash($_POST['question'] ?? $row['question']), 1500));
        $answer = thean_sa_redact(thean_sa_clean((string) wp_unslash($_POST['answer'] ?? $row['answer']), 6000));
        $new_role = isset(thean_sa_roles()[$role]) ? $role : '';
        if (mb_strlen($question, 'UTF-8') < 3 || mb_strlen($answer, 'UTF-8') < 3) {
            wp_send_json_error(['message' => 'Thiếu câu hỏi hoặc câu trả lời.'], 400);
        }
        $hash = thean_sa_library_hash($new_role, $question);
        $clash = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM ' . thean_sa_answers_table() . ' WHERE qhash = %s AND id <> %d', $hash, $id));
        if ($clash) {
            wp_send_json_error(['message' => 'Đã có câu hỏi giống hệt (#' . $clash . ') — sửa câu đó hoặc xóa bớt một câu.'], 409);
        }
        $ok = $wpdb->update(thean_sa_answers_table(), [
            'qhash' => $hash, 'role' => $new_role, 'question' => $question, 'answer' => $answer,
            'status' => sanitize_key(wp_unslash($_POST['status'] ?? '')) === 'draft' ? 'draft' : 'publish',
            'updated_by' => get_current_user_id(), 'updated_at' => current_time('mysql'),
        ], ['id' => $id]);
        if ($ok === false) {
            error_log('[staff-assistant] sửa thư viện #' . $id . ' lỗi: ' . $wpdb->last_error);
            wp_send_json_error(['message' => 'Không lưu được.'], 500);
        }
        thean_sa_library_bump();
        wp_send_json_success(['drafts' => thean_sa_library_draft_count()]);
    }
    wp_send_json_error(['message' => 'Thao tác không hợp lệ.'], 400);
}
