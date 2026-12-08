<?php
/**
 * 📝 Ghi nhật ký (site bán hàng) — phần LUÔN NẠP: cấu hình, quyền, tab ở /quan-ly-don, mục cài đặt, đăng ký AI.
 * Nạp từ order-ops-step.php (mọi request). Logic tìm / ghi + trang khung ở quick-log.php (module-loader: /quan-ly-don
 * + AJAX thean_quick_log_*).
 *
 * GIỐNG HỆT theanmarket ↔ hithean (bản gốc: theanmarket). Lõi core/ + assets/quick-log.* chép từ ivarvietnam bằng
 * `php tools/quick-log-sync.php` của repo ivarvietnam — đừng sửa ở đây. Plan: ivarvietnam plans/quick-log.md (P4).
 *
 * Mặc định BẬT (QUICK_LOG_DEFAULT_ENABLED): tab chỉ ghi ghi chú nội bộ vào đơn, không gửi khách. Báo kênh (Ops Notify)
 * chỉ hiện khi admin bật "Cho gửi tay" cho kênh ở 🔔 Thông báo; tick sẵn theo chủ đề quick_log.note.
 * Tắt ở Cài đặt ERP → Xử lý đơn → 📝 Ghi nhật ký.
 *
 * @package quick-log
 */

if (!defined('ABSPATH')) {
    exit;
}

const QUICK_LOG_DEFAULT_ENABLED = true;
require_once __DIR__ . '/core/settings.php';

/** Tiền tố AJAX (khai đủ 6 action trong module-loader). */
const QUICK_LOG_ECOM_AJAX_PREFIX = 'thean_quick_log_';

/** Người này dùng được 📝 Ghi nhật ký: module bật + quản lý WooCommerce (plans/quick-log.md §10 câu 4). */
function quick_log_user_can_use(): bool
{
    return is_user_logged_in() && quick_log_get_settings()['enabled'] && current_user_can('manage_woocommerce');
}

/** URL trang khung (iframe của tab, hoặc mở riêng). */
function quick_log_ecom_page_url(array $args = []): string
{
    return add_query_arg(['thean_quick_log' => '1'] + $args, home_url('/quan-ly-don/'));
}

/** Tab 📝 Nhật ký có hiện ở trang này không (chỉ /quan-ly-don, người dùng được). */
function quick_log_ecom_tab_visible(): bool
{
    return function_exists('thean_order_portal_is_route') && thean_order_portal_is_route() && quick_log_user_can_use();
}

/** Khung tab 📝 Nhật ký trong /quan-ly-don: iframe tải khi mở tab (order-workspace-tabs.js), giữ nguyên khi đổi tab. */
function quick_log_ecom_render_tab(): void
{
    if (!quick_log_ecom_tab_visible()) {
        return;
    }
    $url = quick_log_ecom_page_url();
    ?>
    <section id="thean-ous-log-panel" class="thean-products-workspace" role="tabpanel" aria-labelledby="thean-workspace-log" hidden>
        <section data-product-panel="log">
            <div class="thean-portal-tool-head"><h2>📝 Ghi nhật ký</h2><button type="button" class="thean-ous__more-btn" data-product-reload="log" title="Tải lại; nội dung chưa ghi sẽ mất">↻ Tải lại</button><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Mở riêng ↗</a></div>
            <p data-product-status role="status" aria-live="polite">Mở tab để ghi nhật ký vào đơn.</p>
            <iframe title="Ghi nhật ký" data-src="<?php echo esc_url($url); ?>" referrerpolicy="same-origin" allow="clipboard-read; clipboard-write"></iframe>
        </section>
    </section>
    <?php
}

// ✨ AI bóc tách xuất hiện ở Cài đặt ERP → AI (bật/tắt theo tính năng như các AI khác của site).
add_filter('theme_ai_feature_registry', static function (array $features): array {
    $features['quick_log_ai'] = [
        'label'       => '📝 Ghi nhật ký — AI bóc tách',
        'description' => 'Tab 📝 Nhật ký ở /quan-ly-don: gọn ghi chú / báo cáo ngắn từ chữ + ảnh đã nhập. Chỉ là nháp — người ghi xem trước rồi mới lưu vào đơn.',
    ];
    return $features;
});

/** Mục "📝 Ghi nhật ký" trong Cài đặt ERP → Xử lý đơn (gọi từ thean_order_ops_settings_section()). */
function quick_log_ecom_settings_section(): void
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $saved = false;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['quick_log_nonce'])
        && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['quick_log_nonce'])), 'quick_log_save')) {
        $raw = isset($_POST['quick_log']) && is_array($_POST['quick_log']) ? wp_unslash($_POST['quick_log']) : [];
        update_option(QUICK_LOG_OPTION, quick_log_sanitize_settings($raw, ['order' => ['wc_note']]), false);
        $saved = true;
    }
    $s = quick_log_get_settings();
    $ai_on = function_exists('theme_ai_feature_enabled') ? theme_ai_feature_enabled('quick_log_ai') : true;
    ?>
    <?php if ($saved) : ?><div class="notice notice-success is-dismissible"><p>✅ Đã lưu cài đặt Ghi nhật ký.</p></div><?php endif; ?>
    <form method="post">
        <?php wp_nonce_field('quick_log_save', 'quick_log_nonce'); ?>
        <h2>📝 Ghi nhật ký</h2>
        <p class="description">Tab <strong>📝 Nhật ký</strong> ở <a href="<?php echo esc_url(home_url('/quan-ly-don/')); ?>">/quan-ly-don</a>: tìm đơn → chữ + ảnh (✨ AI, 📋 báo cáo ngắn) → xem trước → ghi.
            Ai thấy: người có quyền quản lý WooCommerce. Tạm thời chỉ lưu vào đơn, không gửi khách, không gửi kênh Lark/Telegram (gửi khách / SMS / sự cố: nút 📝 Ghi chú trên board).</p>
        <table class="form-table" role="presentation"><tbody>
            <tr>
                <th scope="row">Bật</th>
                <td><input type="hidden" name="quick_log[enabled]" value="0"><label><input type="checkbox" name="quick_log[enabled]" value="1" <?php checked($s['enabled']); ?>> Hiện tab 📝 Nhật ký</label></td>
            </tr>
            <tr>
                <th scope="row">Ghi vào đâu</th>
                <td>Đơn hàng → <strong>ghi chú nội bộ của đơn</strong> (như 📝 Ghi chú → Nội bộ; người ghi + giờ do WooCommerce lưu). Ảnh lưu vào Media, ghi chú chứa link ảnh.</td>
            </tr>
            <tr>
                <th scope="row"><label for="quick-log-template">Mẫu báo cáo ngắn (📋)</label></th>
                <td><textarea id="quick-log-template" class="large-text" rows="4" style="max-width:520px" name="quick_log[report_template]"><?php echo esc_textarea($s['report_template']); ?></textarea></td>
            </tr>
            <tr>
                <th scope="row">✨ AI bóc tách</th>
                <td><input type="hidden" name="quick_log[ai]" value="0"><label><input type="checkbox" name="quick_log[ai]" value="1" <?php checked($s['ai']); ?>> Cho dùng AI (<?php echo (int) QUICK_LOG_AI_PER_HOUR; ?> lượt/người/giờ)</label><?php echo $ai_on ? '' : ' — <strong>đang tắt ở Cài đặt ERP → AI</strong>'; ?></td>
            </tr>
            <tr>
                <th scope="row">Ảnh</th>
                <td>Tối đa <input type="number" min="0" max="10" name="quick_log[max_images]" value="<?php echo (int) $s['max_images']; ?>" style="width:70px"> ảnh / lần (0 = tắt ảnh), mỗi ảnh ≤ <input type="number" min="1" max="20" name="quick_log[max_image_mb]" value="<?php echo (int) $s['max_image_mb']; ?>" style="width:70px"> MB. Ảnh tải lên mà không ghi tự xoá sau 24 giờ.</td>
            </tr>
        </tbody></table>
        <?php submit_button('Lưu cài đặt Ghi nhật ký'); ?>
    </form>
    <?php
}
