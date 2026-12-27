<?php
/**
 * Run with php tests/metabox-html-sanitize.php. No WordPress bootstrap needed —
 * field HTML của Meta Box phải unslash trước khi qua kses, nếu không class/src bị hỏng (class="&quot;a").
 */
define('ABSPATH', __DIR__);
$GLOBALS['filters'] = [];
function add_filter($hook, $cb) { $GLOBALS['filters'][$hook] = $cb; }
function wp_slash($v) { return addslashes($v); }
function wp_unslash($v) { return stripslashes($v); }
// Như kses thật: chỉ đúng với chuỗi KHÔNG còn slash.
function wp_kses_post($v)
{
    if (str_contains($v, '\\"')) throw new RuntimeException('kses nhận chuỗi còn slash');
    return preg_replace('~</?script[^>]*>~i', '', $v);
}
require dirname(__DIR__) . '/custom-functions/core/metabox-html-sanitize.php';

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail) { echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; $fail += $ok ? 0 : 1; };

$html = '<div class="section-ingredients b-media-section-right"><img src="https://x.test/a.jpg" alt=""></div>';
foreach (['wysiwyg', 'textarea'] as $type) {
    $field = $GLOBALS['filters']["rwmb_normalize_{$type}_field"](['type' => $type, 'sanitize_callback' => null]);
    // update_metadata() unslash lần cuối trước khi ghi DB.
    $check("$type giữ nguyên HTML", wp_unslash($field['sanitize_callback'](wp_slash($html))) === $html);
}
$check('vẫn lọc script', wp_unslash(hithean_metabox_kses_slashed(wp_slash('<script src="x">a</script>'))) === 'a');
$check('field clone (mảng)', hithean_metabox_kses_slashed([wp_slash($html)]) === [wp_slash($html)]);
$check("giữ 'none'", hithean_metabox_html_field(['sanitize_callback' => 'none'])['sanitize_callback'] === 'none');
$check('giữ callback riêng', hithean_metabox_html_field(['sanitize_callback' => 'absint'])['sanitize_callback'] === 'absint');

exit($fail ? 1 : 0);
