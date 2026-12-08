<?php
/**
 * 📝 Ghi nhật ký — LÕI DÙNG CHUNG, hàm thuần: định dạng nội dung theo chỗ ghi, nhận diện trường ghi chú, đọc mã bản ghi.
 * Không gọi DB / WP — tests/test-quick-log.php.
 *
 * GIỐNG HỆT ở 3 repo — sửa ở ivarvietnam `erp/modules/quick-log/core/`, chạy `php tools/quick-log-sync.php`.
 *
 * @package quick-log
 */

if (!defined('ABSPATH')) {
    exit;
}

/** Độ dài tối đa (ký tự) của một lần ghi, sau khi ghép ảnh. */
const QUICK_LOG_TEXT_MAX = 2000;

/** Chỗ ghi chỉ nhận một dòng / mục — xuống dòng gom thành " / ". */
function quick_log_one_line_formats(): array
{
    return ['po_history', 'ir_log'];
}

/**
 * Gom xuống dòng thành " / " cho chỗ ghi một dòng. ivar: dùng luật của domain (`ivar_erp_note_one_line`, cùng luật
 * với popup ghi chú bảng đơn mua); site khác: cùng biểu thức.
 */
function quick_log_one_line(string $text): string
{
    if (function_exists('ivar_erp_note_one_line')) {
        return ivar_erp_note_one_line($text);
    }

    return trim((string) preg_replace('/\s*(?:\r\n|\r|\n)+\s*/u', ' / ', $text));
}

/** `type_key:id` → ['type' => …, 'id' => …]; sai dạng → null. */
function quick_log_parse_record(string $token): ?array
{
    if (!preg_match('/^([a-z0-9_]+):(\d+)$/', trim($token), $m) || (int) $m[2] <= 0) {
        return null;
    }

    return ['type' => $m[1], 'id' => (int) $m[2]];
}

/**
 * Trường Meta Box có phải chỗ ghi chú người dùng nối thêm được không: textarea / wysiwyg, không chỉ đọc, không phải CSV,
 * tên hoặc mã có "ghi chú / note / nhật ký". Nhật ký hệ thống chỉ đọc (vd QTBM `nhat_ky_tu_dong`) bị loại.
 */
function quick_log_is_note_field(string $id, array $field): bool
{
    $type = (string) ($field['type'] ?? '');
    if (!in_array($type, ['textarea', 'wysiwyg'], true) || !empty($field['readonly']) || !empty($field['disabled'])) {
        return false;
    }
    if (stripos($id, 'csv') !== false || !empty($field['clone'])) {
        return false;
    }
    $name = (string) ($field['name'] ?? '');

    return (bool) preg_match('/(^|_)(notes?|ghi_chu|nhat_ky)(_|$)/i', $id)
        || (bool) preg_match('/ghi chú|nhật ký|\bnotes?\b/iu', $name);
}

/**
 * Ghép nội dung người nhập + link ảnh thành thân ghi chú (chưa có tiêu đề báo cáo, chưa định dạng theo chỗ ghi).
 *
 * @param string[] $image_urls
 */
function quick_log_compose(string $text, array $image_urls): string
{
    $text = trim((string) preg_replace('/\r\n|\r/u', "\n", $text));
    $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);
    $urls = array_values(array_filter(array_map('trim', $image_urls), static fn(string $u): bool => (bool) preg_match('#^https?://#', $u)));
    if ($urls) {
        $lines = [];
        foreach ($urls as $i => $url) {
            $lines[] = 'Ảnh ' . ($i + 1) . ': ' . $url;
        }
        $text = trim($text . "\n" . implode("\n", $lines));
    }

    return $text;
}

/**
 * Thân ghi chú theo chỗ ghi: chỗ một dòng thì có tiền tố "📝 Ghi chú:" / "📋 Báo cáo:" (như popup ghi chú của bảng đơn
 * mua), chỗ nhiều dòng thì báo cáo có dòng đầu "📋 Báo cáo nhanh".
 */
function quick_log_format_body(string $format, string $body, bool $report): string
{
    $body = trim($body);
    if ($body === '') {
        return '';
    }
    if (in_array($format, quick_log_one_line_formats(), true)) {
        return ($report ? '📋 Báo cáo: ' : '📝 Ghi chú: ') . quick_log_one_line($body);
    }

    return $report ? "📋 Báo cáo nhanh\n" . $body : $body;
}

/**
 * Đúng chuỗi sẽ nằm trong bản ghi (phần xem trước). Cùng khuôn với hàm ghi của từng chỗ:
 * PO `[giờ] người việc`, nhật ký chữ / đơn `[giờ] người: việc`, bình luận = nội dung (tác giả + giờ là thông tin riêng).
 */
function quick_log_entry_preview(string $format, string $body, string $now, string $actor): string
{
    switch ($format) {
        case 'po_history':
            return sprintf('[%s] %s %s', $now, $actor, $body);
        case 'ir_log':
        case 'text':
        case 'order':
            return sprintf('[%s] %s: %s', $now, $actor, $body);
        case 'html':
            return sprintf("[%s] %s:\n%s", $now, $actor, $body);
        default: // comment, task, wc_note (tác giả + giờ hiện riêng)
            return sprintf("%s · %s\n%s", $actor, $now, $body);
    }
}

/** Báo cáo 4 ý của AI → chữ theo mẫu "Việc / Kết quả / Vấn đề / Bước tiếp"; ý rỗng bỏ qua. */
function quick_log_report_text(array $report): string
{
    $labels = ['viec' => 'Việc', 'ket_qua' => 'Kết quả', 'van_de' => 'Vấn đề', 'buoc_tiep' => 'Bước tiếp'];
    $lines = [];
    foreach ($labels as $key => $label) {
        $value = trim((string) ($report[$key] ?? ''));
        if ($value !== '') {
            $lines[] = $label . ': ' . $value;
        }
    }

    return implode("\n", $lines);
}

/** Cắt theo ký tự (không cắt nát chữ có dấu). */
function quick_log_clip(string $text, int $max = QUICK_LOG_TEXT_MAX): string
{
    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}
