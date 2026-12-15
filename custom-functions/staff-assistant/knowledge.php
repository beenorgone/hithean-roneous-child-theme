<?php
/**
 * Trợ lý hướng dẫn nhân sự — phần THUẦN (không gọi WordPress), test bằng `php tests/staff-assistant.php`.
 *
 * Mô hình chung cho mọi nguồn kiến thức: một "mục" (section) =
 *   ['id', 'title', 'roles' => string[] (rỗng = mọi vai trò), 'pages' => string[] (đường dẫn, rỗng = mọi trang),
 *    'keywords' => string[], 'text' => markdown, 'url' => đường dẫn tương đối (tuỳ chọn), 'source' => id nguồn]
 * Nguồn (sources.php) chỉ cần trả mảng mục theo khuôn này; xếp hạng, prompt và giao diện dùng chung.
 */
if (!defined('ABSPATH')) exit;

/**
 * Vai trò mặc định — một chỗ khai. Thêm vai trò: thêm ở đây hoặc filter `thean_staff_assistant_roles`
 * (staff-assistant.php), rồi gắn `roles: [<khóa>]` vào file kiến thức.
 */
function thean_sa_role_defs(): array
{
    // File dùng chung theanmarket ↔ hithean: phần Shopee chỉ hiện ở site có module Xuất kho Shopee.
    $shopee = is_file(dirname(__DIR__) . '/woocommerce/shipping/shopee-export/guide.php');

    return [
        'cskh' => [
            'label'       => '💬 CSKH',
            'title'       => 'Chăm sóc khách hàng',
            'description' => 'Tư vấn sản phẩm, chat với khách, tạo đơn hộ khách, tra cứu đơn và gửi thông tin thanh toán cho khách.',
            'starters'    => [
                'Khách hỏi thành phần và cách dùng một sản phẩm, tôi tra ở đâu?',
                'Dùng ✨ AI tư vấn để soạn tin nhắn trả lời khách thế nào?',
                'Tạo đơn hộ khách từ tin nhắn Zalo bằng AI',
                'Khách muốn chuyển khoản, gửi mã QR cho khách thế nào?',
            ],
        ],
        'logistics' => [
            'label'       => '🚚 Giao hàng & kho vận',
            'title'       => 'Giao hàng, kho vận',
            'description' => 'Gọi xác nhận đơn, xác nhận thanh toán / thu COD, ' . ($shopee ? 'xuất kho và đối soát Shopee, ' : '') . 'xử lý sự cố giao hàng, hủy và hoàn hàng.',
            'starters'    => [
                'Gọi khách xác nhận đơn COD rồi ghi nhận ở đâu?',
                'Khi nào được bấm Xác nhận thanh toán?',
                'Đơn giao không được (khách không nghe máy) thì làm gì?',
                $shopee ? 'Đối soát file Order.all của Shopee mỗi ngày thế nào?' : 'Đơn khách hủy có phát sinh phí thì ghi thế nào?',
            ],
        ],
        'order_ops' => [
            'label'       => '📦 Xử lý đơn',
            'title'       => 'Nhân viên xử lý đơn',
            'description' => 'Thao tác ở trang Tiện ích admin và tab 📤 Xuất kho: soạn / lấy hàng, up ảnh xuất kho, xác nhận xuất kho, nhận hàng hoàn.',
            'starters'    => [
                'Up ảnh lấy hàng cho nhiều đơn một lần thế nào?',
                $shopee ? 'Nhận hàng hoàn Shopee về kho làm những bước nào?' : 'Nhận hàng hoàn về kho làm những bước nào?',
                'Đơn bị khóa nút in phiếu vì HSD thì xử lý sao?',
                'Cuối ngày cần kiểm tra những gì?',
            ],
        ],
    ];
}

/** Chữ thường, bỏ dấu tiếng Việt, chỉ giữ a-z0-9 và khoảng trắng đơn. */
function thean_sa_norm(string $text): string
{
    static $map = null;
    if ($map === null) {
        $groups = [
            'a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ', 'o' => 'òóọỏõôồốộổỗơờớợởỡ',
            'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ', 'd' => 'đ',
        ];
        $map = [];
        foreach ($groups as $to => $chars) {
            foreach (preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                $map[$ch] = $to;
            }
        }
    }
    $text = strtr(mb_strtolower($text, 'UTF-8'), $map);
    $text = (string) preg_replace('/[^a-z0-9]+/', ' ', $text);

    return trim($text);
}

/** Từ khóa của câu hỏi: từ đơn (bỏ từ chung) + cặp từ liền nhau (khớp cụm như "hoan hang", "xuat kho"). */
function thean_sa_terms(string $text): array
{
    static $stop = [
        'la', 'va', 'cua', 'cho', 'khi', 'thi', 'nao', 'gi', 'the', 'nhu', 'toi', 'em', 'anh', 'chi', 'ban', 'minh', 'co', 'khong',
        'duoc', 'de', 'o', 'tren', 'trong', 'mot', 'cac', 'nhung', 'voi', 'bi', 'lam', 'sao', 'can', 'phai', 'nay', 'do', 'roi',
        'thi', 'ma', 'hay', 'hoac', 'neu', 'vay', 'a', 'oi', 'nhe', 'nha', 'dau', 'cai', 'viec', 'ra', 'vao', 'len', 'xuong',
    ];
    $words = array_values(array_filter(explode(' ', thean_sa_norm($text)), 'strlen'));
    $uni = [];
    foreach ($words as $w) {
        if (strlen($w) >= 2 && !in_array($w, $stop, true)) {
            $uni[$w] = true;
        }
    }
    $bi = [];
    for ($i = 0, $n = count($words) - 1; $i < $n; $i++) {
        if (!in_array($words[$i], $stop, true) || !in_array($words[$i + 1], $stop, true)) {
            $bi[$words[$i] . ' ' . $words[$i + 1]] = true;
        }
    }

    return ['uni' => array_keys($uni), 'bi' => array_keys($bi)];
}

/** Chuỗi định danh từ tiêu đề (dùng cho id mục). */
function thean_sa_slug(string $text): string
{
    return trim((string) preg_replace('/\s+/', '-', thean_sa_norm($text)), '-') ?: 'muc';
}

/** Danh sách trong front matter: "[a, b]" hoặc "a, b" → ['a','b']. */
function thean_sa_list($value): array
{
    if (is_array($value)) {
        return array_values(array_filter(array_map('trim', array_map('strval', $value)), 'strlen'));
    }
    $value = trim((string) $value);
    if ($value !== '' && $value[0] === '[' && substr($value, -1) === ']') {
        $value = substr($value, 1, -1);
    }

    return array_values(array_filter(array_map(static function ($v) {
        return trim($v, " \t\"'");
    }, explode(',', $value)), 'strlen'));
}

/**
 * Đọc file kiến thức Markdown: front matter (`key: value`, danh sách `[a, b]`) + thân chia mục theo `## `.
 * Trong một mục, dòng `<!-- roles: a, b -->` / `<!-- keywords: … -->` / `<!-- pages: … -->` ghi đè / bổ sung riêng mục đó.
 * Comment HTML khác là ghi chú cho người viết, bị bỏ. Phần trước `## ` đầu tiên (nếu có chữ) thành mục tổng quan mang tiêu đề file.
 *
 * @return array{meta: array, sections: array[]}
 */
function thean_sa_parse_markdown(string $raw, string $fallback_id = 'guide'): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $meta = [];
    if (strpos($raw, "---\n") === 0 && ($end = strpos($raw, "\n---", 4)) !== false) {
        foreach (explode("\n", substr($raw, 4, $end - 4)) as $line) {
            if (preg_match('/^([a-z_]+):\s*(.*)$/', trim($line), $m)) {
                $meta[$m[1]] = $m[2];
            }
        }
        $raw = (string) substr($raw, $end + 4);
    }
    $id = thean_sa_slug((string) ($meta['id'] ?? $fallback_id));
    $title = trim((string) ($meta['title'] ?? $id));
    foreach (['roles', 'pages', 'keywords', 'ui_sources'] as $key) {
        $meta[$key] = thean_sa_list($meta[$key] ?? '');
    }
    $meta['id'] = $id;
    $meta['title'] = $title;

    return ['meta' => $meta, 'sections' => thean_sa_split_markdown($raw, $meta)];
}

/** Chia markdown theo `## ` thành mục; $meta: id, title, roles, pages, keywords, url (tuỳ chọn), source (tuỳ chọn). */
function thean_sa_split_markdown(string $body, array $meta): array
{
    $chunks = preg_split('/^## +/m', "\n" . str_replace("\r\n", "\n", $body));
    $sections = [];
    $seen = [];
    foreach ($chunks as $i => $chunk) {
        if ($i === 0) {
            $heading = (string) ($meta['title'] ?? '');
            $text = $chunk;
        } else {
            [$heading, $text] = array_pad(explode("\n", $chunk, 2), 2, '');
        }
        $heading = trim($heading);
        $over = [];
        $text = (string) preg_replace_callback('/<!--\s*(roles|keywords|pages)\s*:\s*(.*?)\s*-->\s*/', static function ($m) use (&$over) {
            $over[$m[1]] = thean_sa_list($m[2]);
            return '';
        }, $text);
        $text = (string) preg_replace('/<!--.*?-->/s', '', $text); // ghi chú cho người viết, không gửi AI
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
        if ($text === '') {
            continue;
        }
        $base = (string) ($meta['id'] ?? 'guide') . '#' . ($i === 0 ? 'tong-quan' : thean_sa_slug($heading));
        $sid = $base;
        for ($n = 2; isset($seen[$sid]); $n++) {
            $sid = $base . '-' . $n;
        }
        $seen[$sid] = true;
        $doc_title = (string) ($meta['title'] ?? '');
        $sections[] = [
            'id'       => $sid,
            'title'    => $i === 0 || $doc_title === '' ? $heading : $doc_title . ' › ' . $heading,
            'roles'    => $over['roles'] ?? (array) ($meta['roles'] ?? []),
            'pages'    => $over['pages'] ?? (array) ($meta['pages'] ?? []),
            'keywords' => array_values(array_unique(array_merge((array) ($meta['keywords'] ?? []), $over['keywords'] ?? []))),
            'text'     => $text,
            'url'      => (string) ($meta['url'] ?? ''),
            'source'   => (string) ($meta['source'] ?? ''),
        ];
    }

    return $sections;
}

/**
 * HTML hướng dẫn có sẵn trên giao diện → markdown gọn cho AI: h2 → `## `, h3/h4 → `### `, <b> → **…**,
 * <ol> đánh số, <ul> gạch đầu dòng, hàng bảng nối bằng " | ". Bỏ script/style/thẻ khác.
 */
function thean_sa_html_to_text(string $html): string
{
    if (trim($html) === '' || !class_exists('DOMDocument')) {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
    }
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="thean-sa-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $doc->getElementById('thean-sa-root');
    $out = $root ? thean_sa_dom_text($root) : strip_tags($html);
    $lines = array_map(static function ($l) {
        return rtrim((string) preg_replace('/[ \t]+/', ' ', $l));
    }, explode("\n", $out));
    $out = implode("\n", array_map(static function ($l) { return preg_replace('/^ (?=\S)/', '', $l); }, $lines));
    $out = (string) preg_replace(['/\*\* +(?=[.,;:!?)])/u', '/\( \*\*/u'], ['**', '(**'], $out); // " **Nút** ." → " **Nút**."

    return trim((string) preg_replace("/\n{3,}/", "\n\n", $out));
}

/** @internal duyệt cây DOM cho thean_sa_html_to_text(). */
function thean_sa_dom_text(DOMNode $node): string
{
    if ($node->nodeType === XML_TEXT_NODE) {
        return (string) preg_replace('/\s+/u', ' ', $node->nodeValue);
    }
    if ($node->nodeType !== XML_ELEMENT_NODE) {
        return '';
    }
    $tag = strtolower($node->nodeName);
    if (in_array($tag, ['script', 'style', 'svg', 'button', 'input', 'select', 'textarea'], true)) {
        return '';
    }
    $inner = static function (DOMNode $n): string {
        $s = '';
        foreach ($n->childNodes as $c) {
            $s .= thean_sa_dom_text($c);
        }
        return $s;
    };
    switch ($tag) {
        case 'h1':
        case 'h2':
            return "\n\n## " . trim($inner($node)) . "\n";
        case 'h3':
        case 'h4':
            return "\n\n### " . trim($inner($node)) . "\n";
        case 'b':
        case 'strong':
            $t = trim($inner($node));
            return $t === '' ? '' : ' **' . $t . '** ';
        case 'code':
            return '`' . trim($inner($node)) . '`';
        case 'br':
            return "\n";
        case 'ol':
        case 'ul':
            $s = "\n";
            $i = 0;
            foreach ($node->childNodes as $c) {
                if (strtolower($c->nodeName) === 'li') {
                    $i++;
                    $s .= ($tag === 'ol' ? $i . '. ' : '- ') . trim((string) preg_replace('/\s*\n\s*/', ' ', $inner($c))) . "\n";
                }
            }
            return $s . "\n";
        case 'tr':
            $cells = [];
            foreach ($node->childNodes as $c) {
                if (in_array(strtolower($c->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim((string) preg_replace('/\s+/', ' ', $inner($c)));
                }
            }
            return "\n" . implode(' | ', $cells);
        case 'p':
        case 'div':
        case 'section':
        case 'details':
        case 'summary':
        case 'table':
        case 'li':
            return "\n" . $inner($node) . "\n";
        default:
            return $inner($node);
    }
}

/**
 * Xếp hạng mục theo câu hỏi (hàm thuần). Điểm: cụm/từ khớp tiêu đề ×3, từ khóa ×3, nội dung ×1 (cụm 2 từ nhân đôi);
 * mục khớp vai trò được cộng, mục chỉ dành cho vai trò khác bị giảm nửa (vẫn có thể đúng — CSKH hỏi về hoàn hàng);
 * mục gắn trang đang mở được cộng. Câu hỏi không khớp gì → mục của vai trò + trang hiện tại lên đầu.
 *
 * @return array<int,array{id:string,score:float}> giảm dần theo điểm
 */
function thean_sa_rank(array $sections, string $question, string $role, string $page): array
{
    $terms = thean_sa_terms($question);
    $page = rtrim($page, '/');
    $scored = [];
    foreach ($sections as $s) {
        $title = ' ' . thean_sa_norm((string) ($s['title'] ?? '')) . ' ';
        $keys = ' ' . thean_sa_norm(implode(' , ', (array) ($s['keywords'] ?? []))) . ' ';
        $text = ' ' . thean_sa_norm((string) ($s['text'] ?? '')) . ' ';
        $score = 0.0;
        foreach (['uni' => 1, 'bi' => 2] as $kind => $weight) {
            foreach ($terms[$kind] as $t) {
                $needle = ' ' . $t . ' ';
                $hit = 0;
                if (strpos($title, $needle) !== false) $hit += 3;
                if (strpos($keys, $needle) !== false) $hit += 3;
                if (strpos($text, $needle) !== false) $hit += 1;
                $score += $hit * $weight;
            }
        }
        $roles = (array) ($s['roles'] ?? []);
        $role_ok = !$roles || in_array($role, $roles, true);
        $pages = array_map(static function ($p) { return rtrim((string) $p, '/'); }, (array) ($s['pages'] ?? []));
        $page_ok = $page !== '' && in_array($page, $pages, true);
        if ($score > 0) {
            $score = $role_ok ? $score + ($roles ? 2 : 0) : $score * 0.5;
            $score += $page_ok ? 1.5 : 0;
        } else {
            $score = ($role_ok && $roles ? 0.2 : 0) + ($page_ok ? 0.1 : 0);
        }
        $scored[] = ['id' => (string) $s['id'], 'score' => round($score, 2)];
    }
    usort($scored, static function ($a, $b) {
        return $b['score'] <=> $a['score'];
    });

    return $scored;
}

/**
 * Chọn mục gửi nguyên văn cho AI theo thứ hạng, dừng khi đủ $limit mục hoặc chạm ngân sách ký tự
 * (mục đầu luôn lấy, cắt bớt nếu quá dài). Mục điểm 0 không lấy trừ khi chưa có mục nào.
 */
function thean_sa_pick(array $sections, array $ranked, int $limit = 6, int $budget = 16000): array
{
    $by_id = [];
    foreach ($sections as $s) {
        $by_id[(string) $s['id']] = $s;
    }
    $picked = [];
    $used = 0;
    foreach ($ranked as $r) {
        if (count($picked) >= $limit || ($r['score'] <= 0 && $picked)) {
            break;
        }
        $s = $by_id[$r['id']] ?? null;
        if (!$s) continue;
        $len = mb_strlen((string) $s['text'], 'UTF-8');
        if ($picked && $used + $len > $budget) {
            continue;
        }
        if (!$picked && $len > $budget) {
            $s['text'] = mb_substr((string) $s['text'], 0, $budget, 'UTF-8') . '…';
            $len = $budget;
        }
        $picked[] = $s;
        $used += $len;
    }

    return $picked;
}

/** Làm sạch chuỗi một dòng / nhiều dòng từ AI hoặc người dùng (không HTML). */
function thean_sa_clean(string $text, int $max): string
{
    $text = str_replace("\r\n", "\n", strip_tags($text));
    $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);

    return trim(mb_substr(trim($text), 0, $max, 'UTF-8'));
}

/**
 * Đọc JSON AI trả về (hàm thuần). $valid_ids: id mục được phép trích dẫn / xin thêm.
 * @return array{answer:string, source_ids:string[], need_section_ids:string[], follow_ups:string[], covered:bool}
 */
function thean_sa_parse_reply(array $data, array $valid_ids): array
{
    $ids = static function ($v, int $max) use ($valid_ids): array {
        $out = [];
        foreach (is_array($v) ? $v : [] as $id) {
            $id = (string) $id;
            if (in_array($id, $valid_ids, true) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return array_slice($out, 0, $max);
    };
    $follow = [];
    foreach (is_array($data['follow_ups'] ?? null) ? $data['follow_ups'] : [] as $q) {
        $q = thean_sa_clean((string) $q, 200);
        if ($q !== '' && !in_array($q, $follow, true)) {
            $follow[] = $q;
        }
    }

    return [
        'answer'           => thean_sa_clean((string) ($data['answer'] ?? ''), 6000),
        'source_ids'       => $ids($data['source_ids'] ?? [], 6),
        'need_section_ids' => $ids($data['need_section_ids'] ?? [], 4),
        'follow_ups'       => array_slice($follow, 0, 3),
        'covered'          => !isset($data['covered']) || filter_var($data['covered'], FILTER_VALIDATE_BOOLEAN),
    ];
}

// ---------------------------------------------------------------------------------------------
// Phản hồi: câu trợ lý chưa trả lời được / nhân viên báo sai (feedback.php lưu + gửi; đây là phần thuần)
// ---------------------------------------------------------------------------------------------

/** Loại phản hồi — một chỗ khai nhãn cho bảng, thông báo và giao diện. */
function thean_sa_feedback_kinds(): array
{
    return [
        'uncovered' => ['label' => 'Chưa có hướng dẫn', 'title' => '🧭 Trợ lý chưa trả lời được', 'status' => 'warning'],
        'wrong'     => ['label' => 'Nhân viên báo sai', 'title' => '👎 Nhân viên báo câu trả lời chưa đúng', 'status' => 'danger'],
    ];
}

/**
 * Che dữ liệu cá nhân trước khi lưu / gửi đi: email → [email], SĐT Việt Nam (0… / +84… / 84…, 9–11 số, có thể có
 * dấu cách / chấm / gạch) → [SĐT]. Nhân viên CSKH hay dán nguyên đoạn chat của khách vào câu hỏi.
 */
function thean_sa_redact(string $text): string
{
    $text = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text);

    return (string) preg_replace('/(?<![\d])(?:\+?84|0)(?:[\s.\-]?\d){8,10}(?![\d])/', '[SĐT]', $text);
}

/** Khóa gộp: cùng loại + vai trò + câu hỏi (bỏ dấu, chữ thường) = một mục, lần hỏi sau chỉ tăng số lần. */
function thean_sa_feedback_hash(string $kind, string $role, string $question): string
{
    return md5($kind . '|' . $role . '|' . thean_sa_norm($question));
}

/**
 * Nội dung thông báo cho quản lý (dạng child_theme_lark_notify: title, status, body, fields, url) từ một dòng phản hồi.
 * $row: kind, role, page, question, answer, staff_note, hits, user_name. Hàm thuần.
 */
function thean_sa_feedback_card(array $row, array $roles, string $inbox_url): array
{
    $kind = thean_sa_feedback_kinds()[$row['kind'] ?? ''] ?? thean_sa_feedback_kinds()['uncovered'];
    $cut = static function ($s, int $max): string {
        $s = trim((string) $s);
        return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') . '…' : $s;
    };
    $body = '**Câu hỏi:** ' . $cut($row['question'] ?? '', 600);
    if (trim((string) ($row['staff_note'] ?? '')) !== '') {
        $body .= "\n**Nhân viên ghi:** " . $cut($row['staff_note'], 600);
    }
    if (trim((string) ($row['answer'] ?? '')) !== '') {
        $body .= "\n**Trợ lý đã trả lời:** " . $cut($row['answer'], 500);
    }
    $role = (string) ($row['role'] ?? '');

    return [
        'title'   => $kind['title'],
        'status'  => $kind['status'],
        'body'    => $body,
        'fields'  => array_values(array_filter([
            ['label' => 'Vai trò', 'value' => (string) ($roles[$role]['label'] ?? $role)],
            ['label' => 'Trang', 'value' => (string) ($row['page'] ?? '')],
            ['label' => 'Người hỏi', 'value' => (string) ($row['user_name'] ?? '')],
            (int) ($row['hits'] ?? 1) > 1 ? ['label' => 'Số lần hỏi', 'value' => (string) (int) $row['hits']] : null,
        ])),
        'actions' => [['label' => '📥 Mở danh sách cần bổ sung', 'url' => $inbox_url, 'type' => 'primary']],
    ];
}

// ---------------------------------------------------------------------------------------------
// Thư viện câu trả lời (library.php lưu; đây là phần thuần)
// ---------------------------------------------------------------------------------------------

defined('THEAN_SA_LIBRARY_DIRECT') || define('THEAN_SA_LIBRARY_DIRECT', 0.8);  // ≥ → trả thẳng câu trong thư viện, không gọi AI
defined('THEAN_SA_LIBRARY_SIMILAR') || define('THEAN_SA_LIBRARY_SIMILAR', 0.4); // ≥ → gợi ý "câu tương tự"

/**
 * Độ giống hai câu hỏi 0–1: từ chung / tổng từ khác nhau của cả hai câu (Jaccard, bỏ dấu, bỏ từ chung), cộng 0,03 mỗi
 * cụm 2 từ trùng (tối đa +0,1, không quá 1). Mỗi từ chỉ có ở một câu đều kéo điểm xuống, nên khác một chi tiết then chốt
 * ("chuyển khoản" vs "COD", "Shopee" vs "website") thì chỉ được gợi ý, không trả thẳng.
 */
function thean_sa_library_score(string $a, string $b): float
{
    $ta = thean_sa_terms($a);
    $tb = thean_sa_terms($b);
    $union = count(array_unique(array_merge($ta['uni'], $tb['uni'])));
    if ($union === 0) {
        return 0.0;
    }
    $score = count(array_intersect($ta['uni'], $tb['uni'])) / $union;
    $score += min(0.1, 0.03 * count(array_intersect($ta['bi'], $tb['bi'])));

    return round(min(1.0, $score), 3);
}

/**
 * Câu trong thư viện khớp câu hỏi (hàm thuần). $items: [{id, question, role ('' = mọi vai trò), status}]; chỉ xét
 * `publish` và đúng vai trò. @return array<int,array{id:int,score:float}> giảm dần, score ≥ $min
 */
function thean_sa_library_match(array $items, string $question, string $role, float $min = THEAN_SA_LIBRARY_SIMILAR, int $limit = 3): array
{
    $out = [];
    foreach ($items as $it) {
        if (($it['status'] ?? 'publish') !== 'publish' || (($it['role'] ?? '') !== '' && $it['role'] !== $role)) {
            continue;
        }
        $score = thean_sa_library_score($question, (string) ($it['question'] ?? ''));
        if ($score >= $min) {
            $out[] = ['id' => (int) $it['id'], 'score' => $score];
        }
    }
    usort($out, static function ($x, $y) { return $y['score'] <=> $x['score']; });

    return array_slice($out, 0, $limit);
}
