<?php
/**
 * Trợ lý hướng dẫn nhân sự — nguồn kiến thức.
 *
 * Mỗi nguồn: ['label' => tên, 'files' => [đường dẫn tuyệt đối — đổi file thì cache tự làm mới], 'load' => callable(): array mục,
 *             'version' => callable(): string (tùy chọn — nguồn từ DB: đổi chuỗi này thì cache tự làm mới)]
 * (khuôn mục: knowledge.php). Thêm nguồn = filter `thean_staff_assistant_sources` (vd module khác đưa HDSD của nó vào):
 *
 *   add_filter('thean_staff_assistant_sources', function (array $s): array {
 *       $s['my_tool'] = ['label' => 'Công cụ X', 'files' => [__FILE__], 'load' => 'my_tool_guide_sections'];
 *       return $s;
 *   });
 *
 * Nguyên tắc một nguồn sự thật: HDSD đang hiện trên giao diện được ĐỌC từ chính hàm render / dữ liệu của nó, không chép sang
 * file kiến thức. File Markdown trong knowledge/ chỉ viết phần chưa có HDSD trên giao diện.
 */
if (!defined('ABSPATH')) exit;

defined('THEAN_SA_KB_VERSION') || define('THEAN_SA_KB_VERSION', '1'); // đổi khuôn mục / adapter → tăng để bỏ cache cũ

function thean_sa_sources(): array
{
    $cf = dirname(__DIR__);
    $sources = [
        'guides' => [
            'label' => 'Hướng dẫn theo vai trò',
            'files' => glob(__DIR__ . '/knowledge/*.md') ?: [],
            'load'  => 'thean_sa_source_guides',
        ],
        'board' => [
            'label' => '📖 Quy trình xử lý đơn (board /quan-ly-don)',
            'files' => [$cf . '/woocommerce/orders/order-ops-step.php'],
            'load'  => 'thean_sa_source_board',
        ],
        'warehouse' => [
            'label' => '📖 HDSD kho (Upload ảnh đơn hàng, Quản lý hoàn hàng)',
            'files' => [$cf . '/woocommerce/shipping/warehouse-guide.php'],
            'load'  => 'thean_sa_source_warehouse',
        ],
        'shopee' => [
            'label' => '📖 HDSD Xuất kho Shopee',
            'files' => [$cf . '/woocommerce/shipping/shopee-export/guide.php', $cf . '/woocommerce/shipping/shopee-export/orders.php'],
            'load'  => 'thean_sa_source_shopee',
        ],
        // Câu trả lời đã duyệt trong 📚 thư viện (library.php) — dữ liệu trong DB nên đổi theo 'version', không theo file.
        'library' => [
            'label'   => '📚 Thư viện câu trả lời',
            'files'   => [],
            'version' => 'thean_sa_library_version',
            'load'    => 'thean_sa_source_library',
        ],
    ];

    // File dùng chung theanmarket ↔ hithean: nguồn của tính năng site này không có (HDSD kho tách file, Xuất kho Shopee
    // chỉ ở theanmarket) thì bỏ — xét theo file khai báo. Đây là khác biệt giữa hai site, không phải lỗi.
    return array_filter((array) apply_filters('thean_staff_assistant_sources', $sources), static function (array $src): bool {
        foreach ((array) ($src['files'] ?? []) as $file) {
            if (!is_file($file)) {
                return false;
            }
        }
        return true;
    });
}

/** Chữ ký nội dung mọi nguồn (đường dẫn + thời điểm sửa) — khóa cache kho kiến thức và cache câu trả lời. */
function thean_sa_kb_signature(?array $sources = null): string
{
    $parts = [THEAN_SA_KB_VERSION];
    foreach ($sources ?? thean_sa_sources() as $id => $src) {
        $parts[] = $id;
        if (is_callable($src['version'] ?? null)) {
            $parts[] = 'v:' . (string) call_user_func($src['version']);
        }
        foreach ((array) ($src['files'] ?? []) as $file) {
            $parts[] = $file . ':' . (is_file($file) ? (int) filemtime($file) : 0);
        }
    }

    return md5(implode('|', $parts));
}

/**
 * Kho kiến thức đã gom: ['sections' => mục[], 'errors' => [id nguồn => lỗi], 'signature' => chuỗi].
 * Cache transient theo chữ ký (sửa file nào → chữ ký đổi). Nguồn lỗi KHÔNG bị bỏ qua lặng lẽ: ghi error_log, trả về
 * 'errors' để giao diện báo cho quản trị, và cache ngắn để lần sau thử lại.
 */
function thean_sa_knowledge(): array
{
    static $kb = null;
    if ($kb !== null) {
        return $kb;
    }
    $sources = thean_sa_sources();
    $signature = thean_sa_kb_signature($sources);
    $cached = get_transient('thean_sa_kb');
    if (is_array($cached) && ($cached['signature'] ?? '') === $signature) {
        return $kb = $cached;
    }
    $sections = [];
    $errors = [];
    $seen = [];
    foreach ($sources as $id => $src) {
        try {
            if (!is_callable($src['load'] ?? null)) {
                throw new RuntimeException('nguồn không có hàm load');
            }
            $list = call_user_func($src['load']);
            if (!is_array($list)) {
                throw new RuntimeException('load không trả mảng mục');
            }
            foreach ($list as $s) {
                $sid = (string) ($s['id'] ?? '');
                if ($sid === '' || trim((string) ($s['text'] ?? '')) === '') {
                    continue;
                }
                if (isset($seen[$sid])) {
                    throw new RuntimeException('trùng id mục ' . $sid . ' với nguồn ' . $seen[$sid]);
                }
                $seen[$sid] = $id;
                $s['source'] = $id;
                $sections[] = $s;
            }
        } catch (Throwable $e) {
            $errors[$id] = $e->getMessage();
            error_log('[staff-assistant] nguồn ' . $id . ' lỗi: ' . $e->getMessage());
        }
    }
    $kb = ['sections' => $sections, 'errors' => $errors, 'signature' => $signature];
    set_transient('thean_sa_kb', $kb, $errors ? 5 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS);

    return $kb;
}

/** Nguồn 1: file Markdown trong knowledge/ (front matter + mục `## `). */
function thean_sa_source_guides(): array
{
    $out = [];
    foreach (glob(__DIR__ . '/knowledge/*.md') ?: [] as $file) {
        $parsed = thean_sa_parse_markdown((string) file_get_contents($file), basename($file, '.md'));
        $out = array_merge($out, $parsed['sections']);
    }

    return $out;
}

/** Vai trò phụ trách từng tab board — tab không có ở đây áp cho cả hai vai trò vận hành. */
function thean_sa_board_tab_roles(): array
{
    return [
        'confirm'  => ['logistics', 'cskh'],
        'picking'  => ['order_ops'],
        'export'   => ['order_ops', 'logistics'],
        'cod'      => ['logistics'],
        'issue'    => ['logistics'],
        'return'   => ['logistics', 'order_ops'],
        'preorder' => ['logistics', 'cskh'],
    ];
}

/** Nguồn 2: hướng dẫn từng tab board (thean_ops_step_guide — cùng nguồn modal 📖 Quy trình). */
function thean_sa_source_board(): array
{
    if (!function_exists('thean_ops_step_guide') || !function_exists('thean_ops_step_tabs') || !function_exists('thean_ops_step_flow')) {
        throw new RuntimeException('order-ops-step.php chưa nạp');
    }
    $labels = thean_ops_step_tabs();
    $guide = thean_ops_step_guide();
    $flow = thean_ops_step_flow();
    $roles = thean_sa_board_tab_roles();
    $main = [];
    foreach ($flow['main'] as $i => $key) {
        $main[] = ($i + 1) . '. ' . $labels[$key];
    }
    $out = [[
        'id'       => 'board#tong-quan',
        'title'    => 'Board đơn hàng (/quan-ly-don → 📋 Đơn hàng) › Thứ tự vận hành',
        'roles'    => [],
        'pages'    => ['/quan-ly-don'],
        'keywords' => ['board', 'quy trình', 'luồng đơn', 'tab'],
        'text'     => "Luồng chính, đơn đi lần lượt: " . implode(' → ', $main) . " → Hoàn thành.\n"
            . 'Ngoại lệ / song song (kiểm tra thêm mỗi ngày, không phải bước kế tiếp): '
            . implode(', ', array_map(static function ($k) use ($labels) { return $labels[$k]; }, $flow['side'])) . ".\n"
            . 'Mở tab có việc cần làm, xử lý bằng nút trên từng đơn; lưu xong dòng đơn và số đếm tự chuyển sang bước phù hợp. '
            . 'Nút 👁 Xem nhanh & Thao tác mở popup đủ thao tác của đơn. Nút 📖 Quy trình ở đầu khung Đơn cần xử lý có sơ đồ bấm được.',
        'url'      => '/quan-ly-don/',
    ]];
    foreach ($labels as $key => $label) {
        if (empty($guide[$key])) {
            continue;
        }
        $pos = array_search($key, $flow['main'], true);
        $out[] = [
            'id'       => 'board#' . $key,
            'title'    => 'Board đơn hàng › Tab ' . ($pos !== false ? ($pos + 1) . '. ' : '') . $label,
            'roles'    => $roles[$key] ?? ['logistics', 'order_ops'],
            'pages'    => ['/quan-ly-don'],
            'keywords' => [$label, 'board'],
            'text'     => (string) $guide[$key],
            'url'      => '/quan-ly-don/?thean_board=' . $key,
        ];
    }

    return $out;
}

/** Nguồn 3: HDSD kho trên [upload_export_images_form] / [order_return_management] (thean_wh_guide_sections). */
function thean_sa_source_warehouse(): array
{
    require_once dirname(__DIR__) . '/woocommerce/shipping/warehouse-guide.php';
    $meta = [
        'export' => ['keywords' => ['ảnh lấy hàng', 'ảnh xuất kho', 'upload ảnh', 'xác nhận xuất kho', 'AI kiểm tra ảnh']],
        'return' => ['keywords' => ['hoàn hàng', 'hàng hoàn', 'mã vận đơn hoàn', 'sự cố hoàn', 'nhận hàng hoàn']],
    ];
    $out = [];
    foreach (thean_wh_guide_sections() as $which => [$title, $groups]) {
        foreach ($groups as [$heading, $steps, $note]) {
            $html = '<ol><li>' . implode('</li><li>', $steps) . '</li></ol>' . ($note !== '' ? '<p>⚠️ ' . $note . '</p>' : '');
            $out[] = [
                'id'       => 'warehouse#' . $which . '-' . thean_sa_slug($heading),
                'title'    => $title . ' › ' . $heading,
                'roles'    => ['order_ops', 'logistics'],
                'pages'    => ['/tien-ich-admin', '/quan-ly-don'],
                'keywords' => $meta[$which]['keywords'] ?? [],
                'text'     => thean_sa_html_to_text($html),
                'url'      => '/tien-ich-admin/',
            ];
        }
    }

    return $out;
}

/** Nguồn 4: tab HDSD ở /xuat-kho-shopee/ (render thean_spx_render_guide rồi chuyển sang chữ). */
function thean_sa_source_shopee(): array
{
    require_once dirname(__DIR__) . '/woocommerce/shipping/shopee-export/guide.php';
    ob_start();
    try {
        thean_spx_render_guide();
    } finally {
        $html = (string) ob_get_clean();
    }

    return thean_sa_split_markdown(thean_sa_html_to_text($html), [
        'id'       => 'shopee',
        'title'    => 'Xuất kho Shopee (/xuat-kho-shopee/)',
        'roles'    => ['logistics', 'order_ops'],
        'pages'    => ['/xuat-kho-shopee', '/quan-ly-don', '/tien-ich-admin'],
        'keywords' => ['shopee', 'spx', 'kiện', 'tem', 'order.all', 'đối soát'],
        'url'      => '/xuat-kho-shopee/',
    ]);
}
