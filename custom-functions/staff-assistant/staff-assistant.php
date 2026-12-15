<?php
/**
 * Trợ lý hướng dẫn nhân sự (🧭 Hỏi cách dùng) — chat AI hướng dẫn nhân viên dùng tính năng website theo vai trò:
 * 💬 CSKH, 🚚 Giao hàng & kho vận, 📦 Xử lý đơn. Nút nổi ở trang nội bộ (/tien-ich-admin, /quan-ly-don, /xuat-kho-shopee,
 * /tao-don — gate ở tpc_loader_modules(), id `staff_assistant`), AJAX `thean_staff_assistant_ask`.
 *
 * AI chỉ trả lời từ kho kiến thức (sources.php): HDSD đang hiện trên giao diện (board 📖 Quy trình, HDSD kho, HDSD Shopee)
 * + file Markdown theo vai trò (knowledge/*.md). Không đọc / ghi dữ liệu đơn, không thao tác thay nhân viên.
 *
 * Mở rộng (không sửa file này):
 *  - Thêm chủ đề: thêm file knowledge/<tên>.md (front matter: id, title, roles, pages, keywords, ui_sources).
 *  - Thêm vai trò: thean_sa_role_defs() (knowledge.php) hoặc filter `thean_staff_assistant_roles`.
 *  - Thêm nguồn từ module khác: filter `thean_staff_assistant_sources`.
 *  - Thêm trang có nút: thêm đường dẫn vào mục `staff_assistant` của tpc_loader_modules() + nhãn ở filter `thean_staff_assistant_pages`.
 * Nhân viên gửi kèm ≤ 4 ảnh chụp màn hình (dán Ctrl+V / chọn / chụp) — kiểm qua theme_ai_uploaded_images(), không lưu ảnh.
 * Phản hồi (câu chưa có hướng dẫn / nhân viên báo sai → bảng + thông báo kênh `huong_dan` + 📥 cho quản lý): feedback.php.
 * Feature AI: `staff_assistant_ai` (Cài đặt ERP → AI); ghi đè provider: THEAN_SA_AI_PROVIDER / THEAN_SA_AI_MODEL.
 * Tài liệu: docs/staff-assistant.md. Test: php tests/staff-assistant.php, node tests/staff-assistant-ui.cjs.
 */
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/knowledge.php';
require_once __DIR__ . '/sources.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/feedback.php';
require_once __DIR__ . '/library.php';

defined('THEAN_SA_RATE_PER_MIN') || define('THEAN_SA_RATE_PER_MIN', 12); // hạn mức mềm / người / phút
defined('THEAN_SA_MAX_IMAGES') || define('THEAN_SA_MAX_IMAGES', 4); // ảnh chụp màn hình gửi kèm mỗi câu hỏi

function thean_sa_can_use(): bool
{
    return current_user_can('manage_woocommerce') || current_user_can('edit_shop_orders');
}

/** Vai trò (đã qua filter). */
function thean_sa_roles(): array
{
    return (array) apply_filters('thean_staff_assistant_roles', thean_sa_role_defs());
}

/** Trang nội bộ: đường dẫn => [nhãn, vai trò mặc định khi người dùng chưa chọn]. */
function thean_sa_pages(): array
{
    return (array) apply_filters('thean_staff_assistant_pages', [
        '/tien-ich-admin'  => ['label' => 'Tiện ích admin', 'role' => 'order_ops'],
        '/quan-ly-don'     => ['label' => 'Quản lý đơn', 'role' => 'logistics'],
        '/xuat-kho-shopee' => ['label' => 'Xuất kho Shopee', 'role' => 'logistics'], // chỉ theanmarket; site khác không có trang này
        '/tao-don'         => ['label' => 'Tạo đơn hộ khách', 'role' => 'cskh'],
    ]);
}

/** Đường dẫn trang an toàn từ client: chỉ a-z0-9-/ , không đuôi '/'. */
function thean_sa_page_path(string $path): string
{
    $path = strtolower((string) preg_replace('/[^a-zA-Z0-9\/-]/', '', $path));

    return '/' . trim(substr($path, 0, 120), '/');
}

/** Vai trò mặc định của người dùng: đã chọn lần trước → theo trang → vai trò đầu tiên. */
function thean_sa_default_role(string $page): string
{
    $roles = thean_sa_roles();
    $saved = (string) get_user_meta(get_current_user_id(), 'thean_sa_role', true);
    if (isset($roles[$saved])) {
        return $saved;
    }
    $by_page = (string) (thean_sa_pages()[$page]['role'] ?? '');

    return isset($roles[$by_page]) ? $by_page : (string) array_key_first($roles);
}

function thean_sa_ai_config(): array
{
    require_once dirname(__DIR__) . '/core/ai-settings.php';
    $provider = defined('THEAN_SA_AI_PROVIDER') ? (string) THEAN_SA_AI_PROVIDER : theme_ai_default_provider();
    $model = defined('THEAN_SA_AI_MODEL') ? (string) THEAN_SA_AI_MODEL : theme_ai_default_model();

    return (array) apply_filters('thean_sa_ai_config', [
        'provider' => $provider === 'auto' ? 'gemini' : $provider,
        'model'    => $model,
        'pinned'   => defined('THEAN_SA_AI_PROVIDER'),
    ]);
}

function thean_sa_system_prompt(array $role, string $page_label): string
{
    return 'Bạn là trợ lý hướng dẫn nội bộ của ' . get_bloginfo('name') . ' (bán thực phẩm bổ sung). Bạn giúp nhân viên biết CÁCH DÙNG các tính năng '
        . 'trên website và công cụ nội bộ để làm đúng việc của họ. '
        . 'Người hỏi thuộc vai trò: ' . $role['label'] . ' — ' . $role['description'] . ' '
        . 'Họ đang mở trang: ' . $page_label . '. '
        . 'QUY TẮC: (1) Chỉ trả lời dựa trên TÀI LIỆU HƯỚNG DẪN được cung cấp. Không bịa tên nút, tab, trạng thái, quy định hay số liệu. '
        . '(2) Tài liệu không đủ để trả lời → nói rõ "chưa có hướng dẫn cho việc này", gợi ý hỏi quản lý, đặt covered=false. '
        . 'Cần nội dung một mục trong MỤC LỤC mà chưa có ở TÀI LIỆU → ghi id vào need_section_ids và để answer rỗng. '
        . '(3) Trả lời theo các bước đánh số, nói rõ ở trang / tab nào, ghi tên nút / tab đúng như tài liệu và in đậm (**Tên nút**). '
        . '(4) Nhắc lưu ý quan trọng khi liên quan: chỉ xác nhận thanh toán khi thực nhận tiền; AI chỉ hỗ trợ, người bấm xác nhận chịu trách nhiệm; '
        . 'thao tác nào trừ / cộng tồn kho. (5) Câu hỏi nằm ngoài việc dùng công cụ (vd tư vấn sức khỏe cho khách, giá, chính sách chưa có trong tài liệu) → '
        . 'chỉ cách dùng công cụ phù hợp (vd ✨ AI tư vấn, 📚 Thư viện tư vấn), không tự trả lời nội dung đó. '
        . '(6) Nhân viên có thể gửi kèm ảnh chụp màn hình: đọc ảnh để biết họ đang ở trang / tab / thông báo lỗi nào rồi hướng dẫn theo TÀI LIỆU; '
        . 'không đoán chữ không đọc rõ; ảnh có thể chứa thông tin khách — không nhắc lại SĐT, email, địa chỉ trong câu trả lời. '
        . '(7) Ngắn gọn, tiếng Việt có dấu, xưng "mình", gọi "bạn". Chỉ dùng định dạng: **đậm**, dòng bắt đầu bằng "1." hoặc "-". '
        . 'Trả về DUY NHẤT JSON hợp lệ: {"need_section_ids": [id mục cần xem thêm, thường là []], "answer": "câu trả lời", '
        . '"source_ids": [id các mục tài liệu đã dùng], "follow_ups": ["câu hỏi tiếp theo nhân viên có thể cần", …tối đa 3], "covered": true|false}.';
}

/**
 * Gọi AI 1 lượt; $images = theme_ai_uploaded_images() (ảnh chụp màn hình nhân viên gửi kèm).
 * @return array|WP_Error
 */
function thean_sa_call_ai(string $system, string $prompt, array $valid_ids, array $images = [])
{
    require_once dirname(__DIR__) . '/core/ai-providers.php';
    $used = null;
    $raw = theme_ai_feature_call(thean_sa_ai_config(), static function (string $provider, string $model, string $api_key) use ($system, $prompt, $images) {
        return $images
            ? theme_ai_call_provider_with_documents($provider, $system, $prompt, $images, 2500, 90, $model, ['api_key' => $api_key])
            : theme_ai_call_provider($provider, $system, [['role' => 'user', 'content' => $prompt]], 2500, $model, ['api_key' => $api_key]);
    }, $used);
    if (is_wp_error($raw)) {
        return $raw;
    }
    $data = theme_ai_parse_json_object((string) $raw);
    if (is_wp_error($data)) {
        return $data;
    }
    $reply = thean_sa_parse_reply($data, $valid_ids);
    $reply['model'] = trim(($used['provider'] ?? '') . ' ' . ($used['model'] ?? ''));

    return $reply;
}

/** Prompt người dùng: lịch sử ngắn + câu hỏi + mục tài liệu đầy đủ + mục lục phần còn lại. */
function thean_sa_build_prompt(string $question, array $history, array $picked, array $all, int $image_count = 0): string
{
    $prompt = '';
    if ($history) {
        $prompt .= "HỘI THOẠI TRƯỚC:\n";
        foreach ($history as $turn) {
            $prompt .= '- Nhân viên hỏi: ' . $turn['q'] . "\n- Trợ lý đã trả lời: " . $turn['a'] . "\n";
        }
        $prompt .= "\n";
    }
    $prompt .= "CÂU HỎI MỚI:\n" . $question . "\n";
    if ($image_count > 0) {
        $prompt .= '(Nhân viên gửi kèm ' . $image_count . " ảnh chụp màn hình — xem các ảnh đính kèm.)\n";
    }
    $prompt .= "\nTÀI LIỆU HƯỚNG DẪN (nội dung đầy đủ):\n";
    foreach ($picked as $s) {
        $prompt .= "\n=== [" . $s['id'] . '] ' . $s['title'] . " ===\n" . $s['text'] . "\n";
    }
    $picked_ids = array_column($picked, 'id');
    $index = [];
    foreach ($all as $s) {
        if (!in_array($s['id'], $picked_ids, true)) {
            $index[] = '- [' . $s['id'] . '] ' . $s['title'];
        }
    }
    if ($index) {
        $prompt .= "\nMỤC LỤC CÁC MỤC KHÁC (chỉ tiêu đề — cần nội dung thì ghi id vào need_section_ids):\n" . implode("\n", array_slice($index, 0, 200));
    }

    return $prompt;
}

add_action('wp_ajax_thean_staff_assistant_ask', 'thean_sa_ajax_ask');
function thean_sa_ajax_ask(): void
{
    if (!check_ajax_referer('thean_sa', 'nonce', false)) {
        wp_send_json_error(['message' => 'Phiên làm việc hết hạn, tải lại trang.'], 403);
    }
    if (!thean_sa_can_use()) {
        wp_send_json_error(['message' => 'Không có quyền.'], 403);
    }
    require_once dirname(__DIR__) . '/core/ai-settings.php';
    if (!theme_ai_feature_enabled('staff_assistant_ai')) {
        wp_send_json_error(['message' => 'Trợ lý hướng dẫn đang tắt (Cài đặt ERP → AI).'], 403);
    }
    $question = thean_sa_clean((string) wp_unslash($_POST['question'] ?? ''), 1500);
    require_once dirname(__DIR__) . '/core/ai-providers.php';
    $images = theme_ai_uploaded_images('images', THEAN_SA_MAX_IMAGES, 'hỏi');
    if (is_wp_error($images)) {
        wp_send_json_error(['message' => $images->get_error_message()], 400);
    }
    if ($images && mb_strlen($question, 'UTF-8') < 3) {
        $question = 'Đây là màn hình mình đang gặp — giải thích và hướng dẫn mình cần làm gì.';
    }
    if (mb_strlen($question, 'UTF-8') < 3) {
        wp_send_json_error(['message' => 'Nhập câu hỏi hoặc gửi kèm ảnh chụp màn hình.'], 400);
    }
    $roles = thean_sa_roles();
    $role_key = sanitize_key(wp_unslash($_POST['role'] ?? ''));
    if (!isset($roles[$role_key])) {
        wp_send_json_error(['message' => 'Chọn vai trò.'], 400);
    }
    $page = thean_sa_page_path((string) wp_unslash($_POST['page'] ?? ''));
    $user_id = get_current_user_id();
    if ((string) get_user_meta($user_id, 'thean_sa_role', true) !== $role_key) {
        update_user_meta($user_id, 'thean_sa_role', $role_key);
    }

    // Hạn mức mềm (đếm rồi ghi — song song có thể vượt một chút): tránh bấm liên tục làm cạn quota AI.
    $rl_key = 'thean_sa_rl_' . $user_id;
    $hits = (int) get_transient($rl_key);
    if ($hits >= THEAN_SA_RATE_PER_MIN) {
        wp_send_json_error(['message' => 'Hỏi quá nhanh, thử lại sau 1 phút.'], 429);
    }
    set_transient($rl_key, $hits + 1, MINUTE_IN_SECONDS);

    $history = [];
    foreach (array_slice((array) json_decode((string) wp_unslash($_POST['history'] ?? '[]'), true), -4) as $turn) {
        if (is_array($turn)) {
            $history[] = ['q' => thean_sa_clean((string) ($turn['q'] ?? ''), 800), 'a' => thean_sa_clean((string) ($turn['a'] ?? ''), 1500)];
        }
    }

    $kb = thean_sa_knowledge();
    $sections = $kb['sections'];
    $admin_note = $kb['errors'] && current_user_can('manage_options')
        ? 'Nguồn hướng dẫn lỗi (xem error_log): ' . implode('; ', array_map(static function ($id, $msg) { return $id . ' — ' . $msg; }, array_keys($kb['errors']), $kb['errors']))
        : '';
    if (!$sections) {
        wp_send_json_error(['message' => 'Chưa có tài liệu hướng dẫn nào để trả lời.' . ($admin_note ? ' ' . $admin_note : '')], 500);
    }

    // 📚 Tìm trong thư viện trước (không áp dụng khi có ảnh, hoặc nhân viên bấm "Vẫn hỏi AI").
    $library = ['direct' => null, 'similar' => []];
    if (!$images) {
        $library = thean_sa_library_find($question, $role_key);
        if ($library['direct'] && empty($_POST['skip_library'])) {
            thean_sa_library_use((int) $library['direct']['id']);
            wp_send_json_success([
                'answer' => (string) $library['direct']['answer'], 'follow_ups' => [], 'covered' => true, 'sources' => [],
                'library' => ['id' => (int) $library['direct']['id'], 'question' => (string) $library['direct']['question'], 'score' => $library['direct']['score']],
                'similar' => $library['similar'], 'cached' => false, 'admin_note' => $admin_note, 'logged' => false,
            ]);
        }
        if ($library['direct']) {
            array_unshift($library['similar'], ['id' => (int) $library['direct']['id'], 'question' => (string) $library['direct']['question'], 'answer' => (string) $library['direct']['answer'], 'score' => $library['direct']['score']]);
        }
    }

    // Cùng câu + ảnh (theo nội dung file) + ngữ cảnh + kho kiến thức → trả lại kết quả cũ, không tốn lượt AI.
    $image_hashes = array_map(static function (array $img): string { return (string) md5_file($img['path']); }, $images);
    $cache_key = 'thean_sa_ans_' . md5((string) wp_json_encode([$question, $history, $role_key, $page, $kb['signature'], $image_hashes]));
    $cached = get_transient($cache_key);
    if (is_array($cached)) {
        wp_send_json_success($cached + ['similar' => array_slice($library['similar'], 0, 3), 'cached' => true, 'admin_note' => $admin_note, 'logged' => thean_sa_log_uncovered($cached, $question, $role_key, $page, count($images))]);
    }

    $role_context = $question . "\n" . implode("\n", array_column($history, 'q'));
    $picked = thean_sa_pick($sections, thean_sa_rank($sections, $role_context, $role_key, $page));
    $valid_ids = array_column($sections, 'id');
    $page_label = (thean_sa_pages()[$page]['label'] ?? '') ? thean_sa_pages()[$page]['label'] . ' (' . $page . ')' : $page;
    $system = thean_sa_system_prompt($roles[$role_key], $page_label);

    $reply = thean_sa_call_ai($system, thean_sa_build_prompt($question, $history, $picked, $sections, count($images)), $valid_ids, $images);
    $picked_ids = array_column($picked, 'id');
    if (!is_wp_error($reply) && array_diff($reply['need_section_ids'], $picked_ids)) {
        // AI xin thêm mục ở mục lục → hỏi lại 1 lượt kèm nội dung các mục đó.
        foreach ($sections as $s) {
            if (in_array($s['id'], $reply['need_section_ids'], true) && !in_array($s['id'], $picked_ids, true)) {
                $picked[] = $s;
            }
        }
        $reply = thean_sa_call_ai($system, thean_sa_build_prompt($question, $history, $picked, $sections, count($images)), $valid_ids, $images);
    }
    if (is_wp_error($reply)) {
        error_log('[staff-assistant] AI lỗi: ' . $reply->get_error_message());
        wp_send_json_error(['message' => 'AI lỗi: ' . $reply->get_error_message()], 502);
    }
    if ($reply['answer'] === '') {
        wp_send_json_error(['message' => 'AI không trả lời được, thử hỏi cụ thể hơn.'], 502);
    }

    $by_id = array_column($sections, null, 'id');
    $sources = [];
    foreach ($reply['source_ids'] as $sid) {
        $s = $by_id[$sid];
        $path = (string) (($s['url'] ?? '') ?: (($s['pages'] ?? [])[0] ?? ''));
        $sources[] = ['id' => $sid, 'title' => (string) $s['title'], 'url' => $path !== '' ? home_url($path) : ''];
    }
    $out = [
        'answer'     => $reply['answer'],
        'follow_ups' => $reply['follow_ups'],
        'covered'    => $reply['covered'],
        'sources'    => $sources,
        'model'      => $reply['model'],
    ];
    set_transient($cache_key, $out, 12 * HOUR_IN_SECONDS);
    wp_send_json_success($out + ['similar' => array_slice($library['similar'], 0, 3), 'cached' => false, 'admin_note' => $admin_note, 'logged' => thean_sa_log_uncovered($out, $question, $role_key, $page, count($images))]);
}

/**
 * Câu AI báo chưa có hướng dẫn (covered=false) → ghi cho quản lý (feedback.php gộp câu trùng, gửi thông báo).
 * Lỗi ghi không chặn câu trả lời của nhân viên nhưng có error_log (trong thean_sa_feedback_record). true = đã ghi.
 */
function thean_sa_log_uncovered(array $out, string $question, string $role, string $page, int $image_count = 0): bool
{
    if (!empty($out['covered'])) {
        return false;
    }
    $r = thean_sa_feedback_record([
        'kind'       => 'uncovered',
        'role'       => $role,
        'page'       => $page,
        'question'   => $question,
        'answer'     => (string) ($out['answer'] ?? ''),
        'source_ids' => array_column((array) ($out['sources'] ?? []), 'id'),
        'staff_note' => $image_count ? '(kèm ' . $image_count . ' ảnh chụp màn hình — ảnh không lưu)' : '',
    ]);
    if (is_wp_error($r)) {
        error_log('[staff-assistant] không ghi được câu chưa có hướng dẫn: ' . $r->get_error_message());
        return false;
    }

    return true;
}

/**
 * In nút + khung chat ở cuối trang. Hook `wp_print_footer_scripts` chạy cả ở trang WordPress thường (qua wp_footer)
 * lẫn các trang tự dựng (/quan-ly-don gọi thẳng wp_print_footer_scripts()). Trong iframe (tab nhúng) JS tự không hiện.
 */
add_action('wp_print_footer_scripts', 'thean_sa_print_widget', 30);
function thean_sa_print_widget(): void
{
    static $done = false;
    if ($done || is_admin() || !is_user_logged_in() || !thean_sa_can_use()) {
        return;
    }
    $done = true;
    $path = function_exists('tpc_loader_current_path') ? (string) tpc_loader_current_path() : thean_sa_page_path((string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
    $page = thean_sa_page_path($path);
    $roles = [];
    foreach (thean_sa_roles() as $key => $r) {
        $roles[] = ['key' => (string) $key, 'label' => (string) $r['label'], 'description' => (string) $r['description'], 'starters' => array_values((array) ($r['starters'] ?? []))];
    }
    $cfg = [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('thean_sa'),
        'maxImages' => THEAN_SA_MAX_IMAGES,
        'page'    => $page,
        'role'    => thean_sa_default_role($page),
        'manage'  => thean_sa_can_manage() ? ['open' => thean_sa_feedback_open_count(), 'drafts' => thean_sa_library_draft_count(), 'start' => sanitize_key(wp_unslash($_GET['thean_sa'] ?? '')) === 'inbox'] : null,
        'canSave' => true,
        'roles'   => $roles,
    ];
    $dir = __DIR__ . '/assets/';
    $uri = get_stylesheet_directory_uri() . '/custom-functions/staff-assistant/assets/';
    printf('<link rel="stylesheet" href="%s">' . "\n", esc_url($uri . 'staff-assistant.css?ver=' . (int) @filemtime($dir . 'staff-assistant.css')));
    echo '<script>window.theanStaffAssistant=' . wp_json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script>' . "\n";
    printf('<script src="%s" defer></script>' . "\n", esc_url($uri . 'staff-assistant.js?ver=' . (int) @filemtime($dir . 'staff-assistant.js')));
}

/**
 * /quan-ly-don: trợ lý là một tab 🤖 ngay bên trái tab 📋 Đơn hàng (order-universal-search.php in nút + khung,
 * order-workspace-tabs.js bật / tắt). Có tab thì widget gắn vào khung tab, không hiện nút nổi.
 */
function thean_sa_tab_enabled(): bool
{
    return function_exists('thean_order_portal_is_route') && thean_order_portal_is_route()
        && is_user_logged_in() && thean_sa_can_use();
}

function thean_sa_render_tab_button(): void
{
    if (!thean_sa_tab_enabled()) {
        return;
    }
    $count = thean_sa_can_manage() ? thean_sa_feedback_open_count() + thean_sa_library_draft_count() : 0;
    echo '<button type="button" id="thean-workspace-assistant" class="thean-sa-tab" role="tab" aria-controls="thean-ous-assistant-panel" aria-selected="false" tabindex="-1" data-order-workspace="assistant" title="Trợ lý AI hướng dẫn cách dùng">'
        . '🤖<span class="thean-sa-tab__label"> Trợ lý AI</span>'
        . '<b class="thean-sa-tab__badge" data-thean-sa-badge' . ($count ? '' : ' hidden') . '>' . (int) $count . '</b></button>';
}

function thean_sa_render_tab_panel(): void
{
    if (!thean_sa_tab_enabled()) {
        return;
    }
    echo '<section id="thean-ous-assistant-panel" class="thean-sa-tabpanel" role="tabpanel" aria-labelledby="thean-workspace-assistant" hidden><div id="thean-sa-mount"></div></section>';
}
