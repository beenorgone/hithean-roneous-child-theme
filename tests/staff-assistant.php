<?php
/**
 * Trợ lý hướng dẫn nhân sự (custom-functions/staff-assistant/): hàm thuần + kiểm file kiến thức.
 *  - Mọi file knowledge/*.md đọc được, id mục không trùng, vai trò hợp lệ, ui_sources tồn tại.
 *  - Đối chiếu ngược: mọi nhãn **in đậm** trong file kiến thức phải còn trong mã nguồn ui_sources của file đó —
 *    đổi tên nút mà quên sửa hướng dẫn thì test đỏ (cùng cách tests/warehouse-guide.php).
 *  - Nguồn board / Shopee đọc từ hàm có sẵn: kiểm các hàm đó còn ở đúng file.
 * Chạy: php tests/staff-assistant.php
 */
define('ABSPATH', '/');
$root = dirname(__DIR__) . '/custom-functions/';
require $root . 'staff-assistant/knowledge.php';
$n = 0;
function ok($c, string $m): void { global $n; $n++; if (!$c) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } }

// --- Chuẩn hóa + từ khóa
ok(thean_sa_norm('Xác nhận XUẤT KHO — Đơn #123') === 'xac nhan xuat kho don 123', 'bỏ dấu + chữ thường');
ok(thean_sa_norm('Đặt trước') === 'dat truoc', 'đ → d');
$t = thean_sa_terms('Làm sao để nhận hàng hoàn Shopee?');
ok(in_array('hoan', $t['uni'], true) && in_array('shopee', $t['uni'], true) && !in_array('sao', $t['uni'], true), 'từ đơn bỏ từ chung');
ok(in_array('hang hoan', $t['bi'], true), 'cụm 2 từ');

// --- Markdown
$md = "---\nid: Demo Guide\ntitle: Demo\nroles: [cskh, logistics]\npages: [/quan-ly-don]\nkeywords: [a, b]\n---\nGiới thiệu chung.\n\n## Bước một\nNội dung 1\n\n## Bước hai\n<!-- roles: order_ops -->\n<!-- keywords: riêng -->\nNội dung 2\n\n## Bước một\nTrùng tiêu đề\n\n## Rỗng\n\n";
$p = thean_sa_parse_markdown($md, 'x');
ok($p['meta']['id'] === 'demo-guide' && $p['meta']['roles'] === ['cskh', 'logistics'], 'front matter');
$ids = array_column($p['sections'], 'id');
ok($ids === ['demo-guide#tong-quan', 'demo-guide#buoc-mot', 'demo-guide#buoc-hai', 'demo-guide#buoc-mot-2'], 'id mục: tổng quan, slug, chống trùng, bỏ mục rỗng — ' . implode(',', $ids));
ok($p['sections'][1]['title'] === 'Demo › Bước một', 'tiêu đề mục kèm tiêu đề file');
ok($p['sections'][2]['roles'] === ['order_ops'] && in_array('riêng', $p['sections'][2]['keywords'], true) && strpos($p['sections'][2]['text'], '<!--') === false, 'ghi đè roles / keywords theo mục');

// --- HTML → chữ
$txt = thean_sa_html_to_text('<h2>Tab A</h2><p>Mở <b>Nút X</b> rồi</p><ol><li>Một</li><li>Hai <code>c</code></li></ol><table><tr><td><b>1</b></td><td>Up</td></tr></table><button>bỏ</button><script>x()</script>');
ok(strpos($txt, '## Tab A') !== false && strpos($txt, '**Nút X**') !== false, 'h2 + in đậm');
ok(strpos($txt, "1. Một\n2. Hai `c`") !== false, 'ol đánh số: ' . $txt);
ok(strpos($txt, '**1** | Up') !== false && strpos($txt, 'bỏ') === false && strpos($txt, 'x()') === false, 'bảng + bỏ nút/script');

// --- Xếp hạng + chọn
$secs = [
    ['id' => 'a', 'title' => 'Xuất kho Shopee › 3. Tab Hoàn hàng', 'roles' => ['logistics', 'order_ops'], 'pages' => ['/xuat-kho-shopee'], 'keywords' => ['shopee'], 'text' => 'Nhận hàng hoàn, up ảnh tem.'],
    ['id' => 'b', 'title' => 'CSKH › Tạo đơn hộ khách', 'roles' => ['cskh'], 'pages' => ['/tao-don'], 'keywords' => ['tạo đơn'], 'text' => 'Dán tin nhắn khách.'],
    ['id' => 'c', 'title' => 'HDSD kho › Đơn website — 1 đơn', 'roles' => ['order_ops'], 'pages' => ['/tien-ich-admin'], 'keywords' => ['ảnh xuất kho'], 'text' => 'Upload ảnh xuất kho, hàng hoàn không ở đây.'],
];
$r = thean_sa_rank($secs, 'nhận hàng hoàn shopee thế nào', 'order_ops', '/tien-ich-admin');
ok($r[0]['id'] === 'a', 'hoàn Shopee lên đầu');
$r2 = thean_sa_rank($secs, 'tạo đơn cho khách', 'order_ops', '');
ok($r2[0]['id'] === 'b' && $r2[0]['score'] > 0, 'mục vai trò khác vẫn trả nếu khớp');
$r3 = thean_sa_rank($secs, 'xyz', 'cskh', '/tao-don');
ok($r3[0]['id'] === 'b', 'không khớp → mục của vai trò + trang');
$pick = thean_sa_pick($secs, $r, 2, 100000);
ok(count($pick) === 2 && $pick[0]['id'] === 'a', 'pick theo hạng + giới hạn');
$pick = thean_sa_pick($secs, [['id' => 'a', 'score' => 5]], 6, 10);
ok(mb_strlen($pick[0]['text']) <= 11, 'mục đầu quá ngân sách bị cắt');

// --- Đọc JSON AI
$reply = thean_sa_parse_reply(['answer' => "<b>Bước</b> 1\x07", 'source_ids' => ['a', 'zzz', 'a'], 'need_section_ids' => ['c'], 'follow_ups' => ['Q1', 'Q1', '', 'Q2'], 'covered' => 'false'], ['a', 'b', 'c']);
ok($reply['answer'] === 'Bước 1' && $reply['source_ids'] === ['a'] && $reply['need_section_ids'] === ['c'], 'lọc id + bỏ HTML / ký tự điều khiển');
ok($reply['follow_ups'] === ['Q1', 'Q2'] && $reply['covered'] === false, 'follow_ups + covered');
ok(thean_sa_parse_reply(['answer' => 'x'], [])['covered'] === true, 'thiếu covered → true');

// --- Phản hồi: che dữ liệu cá nhân, gộp câu, nội dung thông báo
ok(thean_sa_redact('Khách 0912 345 678, +84 912345678, mail a.b@x.vn, đơn #123456') === 'Khách [SĐT], [SĐT], mail [email], đơn #123456', 'che SĐT / email, giữ mã đơn: ' . thean_sa_redact('Khách 0912 345 678, +84 912345678, mail a.b@x.vn, đơn #123456'));
ok(thean_sa_feedback_hash('uncovered', 'cskh', 'Hoàn hàng thế nào?') === thean_sa_feedback_hash('uncovered', 'cskh', 'hoan hang the nao'), 'gộp câu bỏ dấu / hoa thường');
ok(thean_sa_feedback_hash('uncovered', 'cskh', 'a b c') !== thean_sa_feedback_hash('wrong', 'cskh', 'a b c'), 'khác loại không gộp');
$card = thean_sa_feedback_card(['kind' => 'wrong', 'role' => 'cskh', 'page' => '/tao-don', 'question' => 'Q?', 'answer' => str_repeat('x', 900), 'staff_note' => 'Sai nút', 'hits' => 3, 'user_name' => 'An'], thean_sa_role_defs(), 'https://x/inbox');
ok($card['status'] === 'danger' && strpos($card['title'], '👎') !== false && strpos($card['body'], '**Nhân viên ghi:** Sai nút') !== false, 'thẻ báo sai');
ok(mb_strlen($card['body']) < 700 && in_array(['label' => 'Số lần hỏi', 'value' => '3'], $card['fields'], true) && $card['actions'][0]['url'] === 'https://x/inbox', 'thẻ cắt câu trả lời, có số lần + link 📥');
ok(count(thean_sa_feedback_card(['kind' => 'uncovered', 'hits' => 1], [], 'u')['fields']) === 3, 'hỏi 1 lần → không hiện số lần');

// --- 📚 Thư viện: so khớp
ok(thean_sa_library_score('Khi nào được bấm Xác nhận thanh toán?', 'khi nào được bấm xác nhận thanh toán') === 1.0, 'cùng câu khác dấu / hoa → 1');
ok(thean_sa_library_score('Hoàn hàng Shopee', 'Hoàn hàng website') < THEAN_SA_LIBRARY_DIRECT, 'khác đối tượng → không trả thẳng');
ok(thean_sa_library_score('', 'abc') === 0.0, 'câu rỗng → 0');
$lib = [
    ['id' => 1, 'question' => 'Cách xác nhận thanh toán chuyển khoản', 'role' => 'logistics', 'status' => 'publish'],
    ['id' => 2, 'question' => 'Xác nhận thanh toán chuyển khoản thế nào?', 'role' => '', 'status' => 'draft'],
    ['id' => 3, 'question' => 'Xác nhận thanh toán chuyển khoản thế nào?', 'role' => 'cskh', 'status' => 'publish'],
    ['id' => 4, 'question' => 'Xác nhận thanh toán COD', 'role' => '', 'status' => 'publish'],
];
$m = thean_sa_library_match($lib, 'xác nhận thanh toán chuyển khoản', 'logistics');
ok(array_column($m, 'id') === [1, 4], 'bỏ nháp + sai vai trò, xếp theo điểm: ' . json_encode($m));
ok($m[0]['score'] >= THEAN_SA_LIBRARY_DIRECT && $m[1]['score'] < THEAN_SA_LIBRARY_DIRECT, 'câu trùng trả thẳng, câu gần chỉ gợi ý');
ok(thean_sa_library_match($lib, 'đổi size', 'logistics') === [], 'không liên quan → rỗng');

// --- File kiến thức thật
$roles = array_keys(thean_sa_role_defs());
$all_ids = [];
$files = glob($root . 'staff-assistant/knowledge/*.md');
ok(count($files) >= 3, 'có file kiến thức');
foreach ($files as $file) {
    $name = basename($file);
    $parsed = thean_sa_parse_markdown(file_get_contents($file), basename($file, '.md'));
    ok($parsed['sections'] !== [], "$name: có mục");
    ok($parsed['meta']['ui_sources'] !== [], "$name: khai ui_sources");
    $src = '';
    foreach ($parsed['meta']['ui_sources'] as $rel) {
        ok(is_file($root . $rel), "$name: ui_source $rel tồn tại");
        $src .= file_get_contents($root . $rel);
    }
    foreach ($parsed['sections'] as $s) {
        ok(!isset($all_ids[$s['id']]), "$name: id mục trùng {$s['id']}");
        $all_ids[$s['id']] = true;
        foreach ($s['roles'] as $role) {
            ok(in_array($role, $roles, true), "$name: vai trò lạ '$role' ở {$s['id']}");
        }
        preg_match_all('/\*\*([^*]+)\*\*/u', $s['text'], $m);
        foreach ($m[1] as $label) {
            $found = strpos($src, $label) !== false || strpos($src, htmlspecialchars($label, ENT_NOQUOTES)) !== false;
            ok($found, "$name: nhãn **$label** ({$s['id']}) không còn trong ui_sources — đổi tên nút thì sửa hướng dẫn");
        }
    }
}
foreach (thean_sa_role_defs() as $key => $def) {
    ok(($def['label'] ?? '') !== '' && ($def['description'] ?? '') !== '' && count($def['starters'] ?? []) >= 2, "vai trò $key đủ nhãn / mô tả / câu gợi ý");
}

// --- Nguồn đọc từ hàm có sẵn: hàm còn ở đúng file, giao diện dùng chung hàm đó
$ops = file_get_contents($root . 'woocommerce/orders/order-ops-step.php');
$ous = file_get_contents($root . 'woocommerce/orders/order-universal-search.php');
ok(strpos($ops, 'function thean_ops_step_guide(') !== false && strpos($ous, '$instructions = thean_ops_step_guide();') !== false, 'board: modal 📖 Quy trình và trợ lý cùng đọc thean_ops_step_guide()');
// File test dùng chung theanmarket ↔ hithean: Xuất kho Shopee chỉ ở theanmarket.
if (is_file($root . 'woocommerce/shipping/shopee-export/guide.php')) {
    $guide = file_get_contents($root . 'woocommerce/shipping/shopee-export/guide.php');
    ok(strpos($guide, 'function thean_spx_render_guide(') !== false && strpos($guide, "require_once __DIR__ . '/orders.php'") !== false, 'shopee: guide.php tự nạp phụ thuộc');
    ok(strpos(file_get_contents($root . 'woocommerce/shipping/shopee-export/ui.php'), 'function thean_spx_render_guide(') === false, 'shopee: không còn bản thứ hai trong ui.php');
}
$ml = file_get_contents($root . 'core/module-loader.php');
ok(strpos($ml, "staff-assistant/staff-assistant.php'") !== false && strpos($ml, "'thean_staff_assistant_ask'") !== false, 'loader khai module + AJAX');
foreach (['thean_staff_assistant_feedback', 'thean_staff_assistant_inbox', 'thean_staff_assistant_resolve'] as $a) {
    ok(strpos($ml, "'$a'") !== false, "loader khai AJAX $a");
}
ok(strpos($ml, "'thean_staff_assistant_library'") !== false, 'loader khai AJAX thư viện');
$ous = file_get_contents($root . 'woocommerce/orders/order-universal-search.php');
$p_tab = strpos($ous, 'thean_sa_render_tab_button()');
ok($p_tab !== false && $p_tab < strpos($ous, 'id="thean-workspace-orders"') && $p_tab > strpos($ous, 'thean-ous-bar__brand'), 'tab 🤖 ngay trái 📋 Đơn hàng');
ok(strpos($ous, 'thean_sa_render_tab_panel()') !== false && strpos(file_get_contents($root . 'woocommerce/orders/assets/order-workspace-tabs.js'), "assistant: { panel: assistant, plain: true }") !== false, 'khung tab + JS chuyển tab');
ok(strpos(file_get_contents($root . 'staff-assistant/sources.php'), "'load'    => 'thean_sa_source_library'") !== false, 'thư viện là nguồn kiến thức của AI');
ok(strpos($ml, "staff-assistant/notify.php'") !== false, 'notify.php nạp mọi request (kênh huong_dan + cron)');
$notify = file_get_contents($root . 'staff-assistant/notify.php');
ok(strpos($notify, "child_theme_lark_register_channel('huong_dan'") !== false && strpos($notify, "add_action('thean_sa_feedback_notify'") !== false, 'khai kênh + cron gửi');
ok(strpos(file_get_contents($root . 'staff-assistant/feedback.php'), "child_theme_lark_notify('huong_dan'") !== false, 'gửi đúng kênh huong_dan');
$oc = file_get_contents($root . (is_file($root . 'woocommerce/orders/create-order-for-customer.php') ? 'woocommerce/orders/create-order-for-customer.php' : 'woocommerce/orders/order-creator/create-order-for-customer.php'));
ok(strpos($oc, "return theme_ai_uploaded_images(\$field, \$max, 'bóc tách');") !== false && substr_count($oc, 'mime_content_type') === 0, 'Tạo đơn dùng chung bộ kiểm ảnh AI');
ok(strpos(file_get_contents($root . 'staff-assistant/staff-assistant.php'), "theme_ai_uploaded_images('images', THEAN_SA_MAX_IMAGES") !== false, 'trợ lý dùng chung bộ kiểm ảnh AI');
ok(strpos(file_get_contents($root . 'core/ai-settings.php'), "'staff_assistant_ai'") !== false, 'feature AI có trong registry Cài đặt ERP');

echo "OK staff-assistant ($n kiểm tra)\n";
