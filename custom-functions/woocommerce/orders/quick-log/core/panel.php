<?php
/**
 * 📝 Ghi nhật ký — LÕI DÙNG CHUNG: khung popup / tab (HTML) + cấu hình JS. Bốn bước trên một khung: bản ghi → nội
 * dung (+ảnh, ✨ AI, 📋 báo cáo) → xem trước → ghi. JS: assets/quick-log.js (đọc window.QUICK_LOG).
 * Site lo nạp CSS/JS (cách nạp asset mỗi site một khác); khung dùng class `erp-btn` / `erp-badge` của site.
 *
 * GIỐNG HỆT ở 3 repo — sửa ở ivarvietnam `erp/modules/quick-log/core/`, chạy `php tools/quick-log-sync.php`.
 *
 * @package quick-log
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * In khung. `$o`: tag (main|div), types (key => ['label' => …]), settings (quick_log_get_settings()), ai (bool),
 * placeholder (gợi ý ô tìm).
 */
function quick_log_panel_render(array $o): void
{
    $tag = ($o['tag'] ?? 'main') === 'div' ? 'div' : 'main';
    $types = (array) ($o['types'] ?? []);
    $settings = (array) ($o['settings'] ?? quick_log_get_settings());
    $ai = !empty($o['ai']);
    $placeholder = (string) ($o['placeholder'] ?? '🔎 Tìm bản ghi…');
    ?>
    <<?php echo $tag; ?> class="quick-log" data-quick-log<?php echo $tag === 'main' ? ' data-erp-modal-fit="780"' : ''; // popup co cao theo khung ?>>
        <?php if (!$types) : ?>
            <p class="quick-log__msg is-error">Chưa có loại bản ghi nào bật ghi nhật ký (hoặc loại được yêu cầu không có chỗ ghi chú).</p>
        <?php else : ?>
        <section class="quick-log__step" data-ql-edit>
            <div class="quick-log__record">
                <div class="quick-log__picked" data-ql-picked hidden>
                    <span class="erp-badge erp-badge--info" data-ql-picked-type></span>
                    <a class="quick-log__picked-title" data-ql-picked-link target="_blank" rel="noopener"></a>
                    <span class="quick-log__muted" data-ql-picked-where></span>
                    <button type="button" class="erp-btn erp-btn--secondary quick-log__small" data-ql-change>✏ Đổi bản ghi</button>
                </div>
                <div class="quick-log__search<?php echo count($types) < 2 ? ' is-single' : ''; ?>" data-ql-search>
                    <select class="quick-log__filter" data-ql-filter aria-label="Loại bản ghi"<?php echo count($types) < 2 ? ' hidden' : ''; ?>>
                        <option value="">Mọi loại</option>
                        <?php foreach ($types as $key => $type) : ?>
                            <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($type['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="search" class="quick-log__q" data-ql-q autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr($placeholder); ?>" aria-label="Tìm bản ghi">
                    <ul class="quick-log__results" data-ql-results role="listbox" aria-label="Kết quả tìm" hidden></ul>
                </div>
            </div>

            <div class="quick-log__tools">
                <label class="quick-log__check"><input type="checkbox" data-ql-report> 📋 Viết dạng báo cáo ngắn</label>
                <?php if ($ai) : ?>
                    <button type="button" class="erp-btn erp-btn--secondary quick-log__small" data-ql-ai title="Gọn ghi chú / báo cáo từ chữ và ảnh đã nhập">✨ AI bóc tách</button>
                <?php endif; ?>
            </div>
            <textarea class="quick-log__text" data-ql-text rows="5" maxlength="<?php echo (int) QUICK_LOG_TEXT_MAX; ?>" placeholder="Ghi chú công việc… (dán ảnh Ctrl+V được)"></textarea>
            <p class="quick-log__muted" data-ql-ai-warn hidden></p>

            <?php if ((int) $settings['max_images'] > 0) : ?>
            <div class="quick-log__images">
                <div class="quick-log__thumbs" data-ql-thumbs></div>
                <label class="erp-btn erp-btn--secondary quick-log__small">📷 Thêm ảnh
                    <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple hidden data-ql-file>
                </label>
                <span class="quick-log__muted">Tối đa <?php echo (int) $settings['max_images']; ?> ảnh · ghi chú lưu link ảnh</span>
            </div>
            <?php endif; ?>

            <fieldset class="quick-log__notify" data-ql-notify hidden>
                <legend>📣 Báo kênh <span class="quick-log__muted">(không bắt buộc)</span></legend>
                <div class="quick-log__notify-list" data-ql-notify-list></div>
            </fieldset>

            <p class="quick-log__msg" data-ql-msg role="alert"></p>
            <div class="quick-log__foot">
                <button type="button" class="erp-btn erp-btn--primary" data-ql-preview>👁 Xem trước</button>
            </div>
        </section>

        <section class="quick-log__step" data-ql-confirm hidden>
            <p class="quick-log__where">Ghi vào: <strong data-ql-where></strong></p>
            <pre class="quick-log__entry" data-ql-entry></pre>
            <p class="quick-log__muted" data-ql-images-note hidden></p>
            <p class="quick-log__where" data-ql-notify-note hidden></p>
            <p class="quick-log__msg" data-ql-confirm-msg role="alert"></p>
            <div class="quick-log__foot">
                <button type="button" class="erp-btn erp-btn--secondary" data-ql-back>✏ Sửa lại</button>
                <button type="button" class="erp-btn erp-btn--primary" data-ql-commit>✅ Xác nhận ghi</button>
            </div>
        </section>

        <section class="quick-log__step quick-log__done" data-ql-done hidden>
            <p class="quick-log__msg is-ok" data-ql-done-msg></p>
            <div class="quick-log__foot">
                <a class="erp-btn erp-btn--secondary" data-ql-done-link target="_blank" rel="noopener">👁 Xem bản ghi</a>
                <button type="button" class="erp-btn erp-btn--secondary" data-ql-again>📝 Ghi tiếp</button>
                <button type="button" class="erp-btn erp-btn--primary" data-ql-close hidden>Đóng</button>
            </div>
        </section>
        <?php endif; ?>
    </<?php echo $tag; ?>>
    <?php
}

/**
 * Cấu hình JS (window.QUICK_LOG). `$closable` = khung nằm trong popup iframe có nút Đóng (gửi `quick-log:close`
 * cho trang cha); tab cố định trên trang thì false.
 */
function quick_log_panel_config(string $ajax_prefix, array $types, string $record, bool $closable): array
{
    $settings = quick_log_get_settings();
    $parsed = quick_log_parse_record($record);

    return [
        'ajaxUrl'        => admin_url('admin-ajax.php'),
        'nonce'          => wp_create_nonce(QUICK_LOG_NONCE),
        'actions'        => quick_log_ajax_actions($ajax_prefix),
        'record'         => $parsed !== null && isset($types[$parsed['type']]) ? $record : '',
        'types'          => implode(',', array_keys($types)),
        'reportTemplate' => $settings['report_template'],
        'maxImages'      => $settings['max_images'],
        'maxImageMb'     => $settings['max_image_mb'],
        'closable'       => $closable,
    ];
}
