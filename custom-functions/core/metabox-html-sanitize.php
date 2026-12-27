<?php
if (!defined('ABSPATH')) exit;

/**
 * Lọc HTML cho field Meta Box (wysiwyg / textarea) đúng quy ước slash.
 *
 * Meta Box đưa thẳng $_POST còn dấu \" vào wp_kses_post(). Từ khi wp_kses_hair() của WordPress dùng
 * WP_HTML_Tag_Processor, chuỗi còn slash bị hiểu sai: class=\"a b\" lưu thành class="&quot;a", mất style, mất class
 * thứ hai, hỏng src ảnh. Phải unslash → lọc → slash lại (update_metadata sẽ unslash lần cuối).
 */
function hithean_metabox_kses_slashed($value)
{
    if (is_array($value)) {
        return array_map('hithean_metabox_kses_slashed', $value);
    }

    return is_string($value) ? wp_slash(wp_kses_post(wp_unslash($value))) : $value;
}

/** Chỉ thay bộ lọc mặc định của Meta Box; field tự khai sanitize_callback (kể cả 'none') giữ nguyên. */
function hithean_metabox_html_field($field)
{
    if (is_array($field) && empty($field['sanitize_callback'])) {
        $field['sanitize_callback'] = 'hithean_metabox_kses_slashed';
    }

    return $field;
}
add_filter('rwmb_normalize_wysiwyg_field', 'hithean_metabox_html_field');
add_filter('rwmb_normalize_textarea_field', 'hithean_metabox_html_field');
