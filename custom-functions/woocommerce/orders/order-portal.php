<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/order-navigation.php';

/** Danh sách đơn WooCommerce gốc (đường lui, không bị chuyển hướng) — nút "Phiên bản cũ" ở hàng tab. */
function thean_order_portal_legacy_url(): string
{
    $hpos = function_exists('thean_ous_hpos_enabled') && thean_ous_hpos_enabled();
    return admin_url($hpos ? 'admin.php?page=wc-orders&thean_wc_list=1' : 'edit.php?post_type=shop_order&thean_wc_list=1');
}

function thean_order_portal_render_create_tab(): void
{
    if (!function_exists('thean_order_portal_is_route') || !thean_order_portal_is_route()) return;
    $args = ['thean_order_embed' => '1'];
    if (!empty($_GET['order_id']) && is_scalar($_GET['order_id'])) $args['order_id'] = absint($_GET['order_id']);
    $url = add_query_arg($args, home_url('/' . (defined('ORDER_CREATOR_ROUTE') ? ORDER_CREATOR_ROUTE : 'tao-don') . '/'));
    ?>
    <section id="thean-ous-create-panel" class="thean-products-workspace" role="tabpanel" aria-labelledby="thean-workspace-create" hidden>
        <section data-product-panel="create">
            <div class="thean-portal-tool-head"><h2>Tạo đơn hàng</h2><button type="button" class="thean-ous__more-btn" data-product-reload="create" title="Tải lại biểu mẫu; nội dung chưa lưu sẽ mất">↻ Tải lại</button><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Mở riêng ↗</a></div>
            <p data-product-status role="status" aria-live="polite">Mở tab để bắt đầu tạo đơn. Dữ liệu đang nhập được giữ khi chuyển tab.</p>
            <iframe title="Tạo đơn hàng" data-src="<?php echo esc_url($url); ?>" referrerpolicy="same-origin" allow="clipboard-write"></iframe>
        </section>
    </section>
    <?php
}

/** Tab 🏦 Sepay: chỉ ở /quan-ly-don, cần plugin eim (widget hub) + quyền xác nhận thanh toán. */
function thean_order_portal_sepay_enabled(): bool
{
    return function_exists('thean_order_portal_is_route') && thean_order_portal_is_route()
        && function_exists('child_theme_hub_pay_enabled') && child_theme_hub_pay_enabled()
        && current_user_can('manage_woocommerce');
}

/**
 * Hàng đợi Sepay của hub (widget eim, tab sepay_all = đủ mọi giao dịch, không lọc theo site). URL iframe mang token
 * dùng 1 lần nên không in sẵn: order-workspace-tabs.js gọi AJAX child_theme_hub_sepay_url khi mở tab / bấm Tải lại.
 */
function thean_order_portal_render_sepay_tab(): void
{
    if (!thean_order_portal_sepay_enabled()) return;
    ?>
    <section id="thean-ous-sepay-panel" class="thean-products-workspace" role="tabpanel" aria-labelledby="thean-workspace-sepay" hidden>
        <section data-product-panel="queue" data-src-action="child_theme_hub_sepay_url" data-src-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-src-nonce="<?php echo esc_attr(wp_create_nonce('child_theme_hub_pay')); ?>">
            <div class="thean-portal-tool-head"><h2>🏦 Hàng đợi Sepay</h2><button type="button" class="thean-ous__more-btn" data-product-reload="queue" title="Mở phiên mới ở hub (dùng khi khung báo hết phiên)">↻ Tải lại</button></div>
            <p data-product-status role="status" aria-live="polite">Mở tab để tải hàng đợi Sepay.</p>
            <iframe title="Hàng đợi Sepay (hub)" referrerpolicy="no-referrer" allow="clipboard-write"></iframe>
        </section>
    </section>
    <?php
}

/**
 * Tab con của 🚚 Đối soát vận chuyển: Tiêu chuẩn + Ahamove (trang nhúng hub eim /eim-embed/shipping/, cần plugin eim)
 * và Shopee (chỉ phần Đối soát của module shopee-export — /xuat-kho-shopee/?spx_only=reconcile, chỉ site có module).
 * @return array<string,array{label:string,hub:bool,src?:string}>
 */
function thean_order_portal_ship_tools(): array
{
    static $tools = null;
    if ($tools !== null) return $tools;
    $tools = [];
    if (!current_user_can('manage_woocommerce')) return $tools;
    if (function_exists('child_theme_hub_ship_enabled') && child_theme_hub_ship_enabled()) {
        $tools['std'] = ['label' => 'Tiêu chuẩn', 'hub' => true];
        $tools['ahamove'] = ['label' => 'Ahamove', 'hub' => true];
    }
    $spx = dirname(__DIR__) . '/shipping/shopee-export/shopee-export.php';
    if (!function_exists('thean_spx_can') && is_file($spx)) require_once $spx;
    if (function_exists('thean_spx_can') && thean_spx_can() && defined('THEAN_SPX_ROUTE')) {
        $tools['shopee'] = ['label' => 'Shopee', 'hub' => false, 'src' => add_query_arg('spx_only', 'reconcile', home_url('/' . THEAN_SPX_ROUTE . '/'))];
    }
    return $tools;
}

/** Tab 🚚 Đối soát vận chuyển: chỉ ở /quan-ly-don, cần ít nhất 1 tab con (hub eim hoặc module Shopee). */
function thean_order_portal_ship_enabled(): bool
{
    return function_exists('thean_order_portal_is_route') && thean_order_portal_is_route()
        && thean_order_portal_ship_tools() !== [];
}

/**
 * Mỗi tab con 1 iframe. Tab hub: URL mang token dùng 1 lần nên không in sẵn — order-workspace-tabs.js gọi AJAX
 * child_theme_hub_ship_url (kèm view) khi mở tab con / bấm Tải lại. Tab Shopee: cùng site, data-src cố định.
 */
function thean_order_portal_render_ship_tab(): void
{
    if (!thean_order_portal_ship_enabled()) return;
    $tools = thean_order_portal_ship_tools();
    $first = (string) array_key_first($tools);
    $ajax = admin_url('admin-ajax.php');
    $nonce = wp_create_nonce('child_theme_hub_pay');
    ?>
    <section class="thean-ous-products thean-products-workspace" id="thean-ous-ship-panel" data-tool-workspace="ship" data-default-tool="<?php echo esc_attr($first); ?>" role="tabpanel" aria-labelledby="thean-workspace-ship" hidden>
        <div class="thean-ous-board__head"><h2>🚚 Đối soát vận chuyển</h2></div>
        <div class="thean-workspace-tabs" role="tablist" aria-label="Đối soát vận chuyển">
            <?php foreach ($tools as $key => $tool) : $on = $key === $first; ?>
                <button type="button" id="thean-ship-tab-<?php echo esc_attr($key); ?>" role="tab" aria-controls="thean-ship-<?php echo esc_attr($key); ?>" aria-selected="<?php echo $on ? 'true' : 'false'; ?>" tabindex="<?php echo $on ? '0' : '-1'; ?>" data-product-tool="<?php echo esc_attr($key); ?>"><?php echo esc_html($tool['label']); ?></button>
            <?php endforeach; ?>
        </div>
        <?php foreach ($tools as $key => $tool) : $label = $tool['label']; ?>
            <?php if ($tool['hub']) : ?>
            <section id="thean-ship-<?php echo esc_attr($key); ?>" role="tabpanel" aria-labelledby="thean-ship-tab-<?php echo esc_attr($key); ?>" data-product-panel="<?php echo esc_attr($key); ?>" data-src-action="child_theme_hub_ship_url" data-src-view="<?php echo esc_attr($key); ?>" data-src-ajax="<?php echo esc_url($ajax); ?>" data-src-nonce="<?php echo esc_attr($nonce); ?>"<?php echo $key !== $first ? ' hidden' : ''; ?>>
                <div class="thean-portal-tool-head"><p class="thean-product-status" role="status" aria-live="polite" data-product-status>Mở tab để tải đối soát <?php echo esc_html($label); ?>.</p><button type="button" class="thean-ous__more-btn" data-product-reload="<?php echo esc_attr($key); ?>" title="Mở phiên mới ở hub (dùng khi khung báo hết phiên)">↻ Tải lại</button></div>
                <iframe title="Đối soát vận chuyển — <?php echo esc_attr($label); ?> (hub)" referrerpolicy="no-referrer" allow="clipboard-write"></iframe>
            </section>
            <?php else : ?>
            <section id="thean-ship-<?php echo esc_attr($key); ?>" role="tabpanel" aria-labelledby="thean-ship-tab-<?php echo esc_attr($key); ?>" data-product-panel="<?php echo esc_attr($key); ?>"<?php echo $key !== $first ? ' hidden' : ''; ?>>
                <div class="thean-portal-tool-head"><p class="thean-product-status" role="status" aria-live="polite" data-product-status>Mở tab để tải đối soát <?php echo esc_html($label); ?>.</p><span><button type="button" class="thean-ous__more-btn" data-product-reload="<?php echo esc_attr($key); ?>">↻ Tải lại</button> <a class="thean-ous__more-btn" href="<?php echo esc_url($tool['src']); ?>" target="_blank" rel="noopener">Mở riêng ↗</a></span></div>
                <iframe title="Đối soát vận chuyển — <?php echo esc_attr($label); ?>" data-src="<?php echo esc_url($tool['src']); ?>" referrerpolicy="same-origin" allow="clipboard-write"></iframe>
            </section>
            <?php endif; ?>
        <?php endforeach; ?>
    </section>
    <?php
}

/** Tab 🤝 B2B: chỉ ở /quan-ly-don, site có link nhúng bảng giá IVAR (payment-hub-link.php của theanmarket) + quản lý. */
function thean_order_portal_b2b_enabled(): bool
{
    return function_exists('thean_order_portal_is_route') && thean_order_portal_is_route()
        && function_exists('child_theme_hub_b2b_enabled') && child_theme_hub_b2b_enabled()
        && current_user_can('manage_woocommerce');
}

/**
 * Bảng giá đại lý IVAR (chỉ xem, phiên bản đã chốt). URL iframe mang token dùng 1 lần nên không in sẵn:
 * order-workspace-tabs.js gọi AJAX child_theme_hub_b2b_price_url khi mở tab / bấm Tải lại.
 */
function thean_order_portal_render_b2b_tab(): void
{
    if (!thean_order_portal_b2b_enabled()) return;
    ?>
    <section id="thean-ous-b2b-panel" class="thean-products-workspace" role="tabpanel" aria-labelledby="thean-workspace-b2b" hidden>
        <section data-product-panel="price" data-src-action="child_theme_hub_b2b_price_url" data-src-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-src-nonce="<?php echo esc_attr(wp_create_nonce('child_theme_hub_pay')); ?>">
            <div class="thean-portal-tool-head"><h2>🤝 Bảng giá đại lý IVAR</h2><button type="button" class="thean-ous__more-btn" data-product-reload="price" title="Tải lại bảng giá (lấy phiên bản mới nhất)">↻ Tải lại</button></div>
            <p data-product-status role="status" aria-live="polite">Mở tab để tải bảng giá đại lý IVAR.</p>
            <iframe title="Bảng giá đại lý IVAR" referrerpolicy="no-referrer"></iframe>
        </section>
    </section>
    <?php
}

/**
 * Board tab Hoàn hàng → khung [order_return_management] (iframe công cụ ?thean_order_tool=returns) ngay dưới danh sách
 * đơn hoàn. JS chuyển khung xuống sau #thean-ous-board, hiện khi board đang mở tab 'return' ở khu Đơn hàng; iframe
 * chỉ tải lần đầu hiện. Không sửa order-universal-search.js (dùng chung hithean): theo dõi tab đang active bằng
 * MutationObserver.
 */
function thean_order_portal_render_returns_panel(): void
{
    if (!current_user_can('manage_woocommerce') || !function_exists('thean_order_product_tool_url')) return;
    $url = thean_order_product_tool_url('returns');
    if ($url === '') return;
    ?>
    <section class="thean-ous-products" id="thean-ous-returns-panel" aria-label="Quản lý hoàn hàng" hidden>
        <div class="thean-ous-board__head">
            <h2 class="thean-ous-modal__title">↩️ Quản lý hoàn hàng</h2>
            <button type="button" class="thean-ous__more-btn" data-returns-reload>↻ Tải lại</button>
            <a class="thean-ous__more-btn" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Mở tab mới</a>
        </div>
        <iframe title="Quản lý hoàn hàng" data-src="<?php echo esc_url($url); ?>" referrerpolicy="same-origin" allow="clipboard-write"></iframe>
    </section>
    <script>
    (function () {
        var panel = document.getElementById('thean-ous-returns-panel'), board = document.getElementById('thean-ous-board');
        if (!panel || !board) return;
        board.after(panel);
        var frame = panel.querySelector('iframe');
        function sync() {
            var tab = board.querySelector('.thean-ous-tab.is-active');
            var on = !board.hidden && !document.body.classList.contains('thean-tools-workspace')
                && !!tab && tab.dataset.theanOusTab === 'return';
            if (panel.hidden === !on) return;
            panel.hidden = !on;
            if (on && !frame.getAttribute('src')) frame.src = frame.dataset.src;
        }
        new MutationObserver(sync).observe(board, { attributes: true, attributeFilter: ['hidden', 'class'], subtree: true, childList: true });
        document.addEventListener('thean:workspace-changed', sync);
        panel.querySelector('[data-returns-reload]').addEventListener('click', function () { frame.src = frame.dataset.src; });
        // Xử lý hoàn trong khung → board đơn đọc lại (đơn rời / vào tab Hoàn hàng).
        frame.addEventListener('load', function () {
            try {
                var w = frame.contentWindow;
                if (w.jQuery) w.jQuery(w.document).ajaxSuccess(function (e, xhr, opt) {
                    var data = opt && opt.data, act = data instanceof w.FormData ? String(data.get('action') || '') : String(data || '');
                    if (/(^|action=)(process_return_order|attach_return_order|upload_return_images|update_return_code)\b/.test(act)) {
                        var r = board.querySelector('[data-thean-ous-board-refresh]');
                        if (r) setTimeout(function () { r.click(); }, 300);
                    }
                });
            } catch (e) {}
        });
        sync();
    })();
    </script>
    <?php
}

add_action('template_redirect', function (): void {
    if (!thean_order_portal_is_route()) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    send_frame_options_header();
    if (!is_user_logged_in()) { auth_redirect(); exit; }
    if (!thean_order_portal_can()) wp_die('Bạn không có quyền quản lý đơn hàng.', 'Không có quyền', ['response' => 403]);
    if (!function_exists('wc_get_orders')) wp_die('WooCommerce chưa sẵn sàng.', '', ['response' => 503]);
    require_once __DIR__ . '/order-list-lazy.php';
    require_once __DIR__ . '/orders-admin.php';
    require_once __DIR__ . '/order-universal-search.php';
    require_once __DIR__ . '/order-export-review.php'; // order-ops-step chỉ nạp nó ở wp-admin
    // Row actions come from woocommerce_admin_order_actions; keep pre-rendered rows identical to the admin-ajax ones.
    $pxk = dirname(__DIR__) . '/shipping/print-pxk.php';
    if (is_file($pxk)) require_once $pxk;
    $spx = dirname(__DIR__) . '/shipping/shopee-export/admin-embed.php';
    if (current_user_can('manage_woocommerce') && is_file($spx)) require_once $spx;
    wp_enqueue_style('dashicons');
    // Font chữ của website (Be Vietnam + Oswald) — đúng URL storefront nên dùng lại cache trình duyệt.
    foreach (['theanmarket_enqueue_brand_fonts', 'hithean_enqueue_consolidated_fonts'] as $font_fn) {
        if (function_exists($font_fn)) { $font_fn(); break; }
    }
    thean_ous_enqueue_assets();
    thean_ghtk_order_assets(); // Portal tự in assets, không chạy wp_head/wp_enqueue_scripts.
    thean_export_review_enqueue();
    if (function_exists('thean_spx_embed_enqueue')) thean_spx_embed_enqueue();
    $asset = '/custom-functions/woocommerce/orders/assets/order-portal.css';
    wp_enqueue_style('thean-order-portal', get_stylesheet_directory_uri() . $asset, ['thean-ous'], (string) filemtime(get_stylesheet_directory() . $asset));
    $timings = ['wp_boot' => (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000];
    $initial = thean_order_portal_board_initial();
    if ($initial) {
        $timings += $initial['timings'];
        wp_add_inline_script('thean-ous', 'window.theanOusCfg.boardInitial = ' . wp_json_encode($initial['config']) . ';', 'before');
    }
    status_header(200);
    header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
    $render_started = microtime(true);
    ob_start(); // render cả trang trước để Server-Timing có thời gian render
    ?>
    <!doctype html>
    <html <?php language_attributes(); ?>>
    <head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Quản lý đơn hàng</title><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><?php wp_print_styles(); if (function_exists('custom_order_status_styles')) custom_order_status_styles(); /* màu trạng thái tuỳ chỉnh — ở wp-admin in qua admin_head */ wp_print_head_scripts(); ?></head>
    <body class="thean-order-portal<?php echo function_exists('thean_spx_embed_enabled') && thean_spx_embed_enabled() ? ' thean-spx-has-foot' : ''; // Shopee toast clears the footer menu ?>"><main class="wrap" id="thean-order-portal">
        <h1 class="screen-reader-text">Quản lý đơn hàng</h1><div class="wp-header-end"></div>
        <?php thean_ous_render_ui(); ?>
        <?php thean_order_portal_render_returns_panel(); ?>
        <?php if (function_exists('thean_spx_embed_render')) thean_spx_embed_render(); ?>
    </main>
    <?php
    thean_qm_render();
    $returns = function_exists('hithean_order_admin_render_return_action_modals') ? 'hithean_order_admin_render_return_action_modals' : 'thean_order_admin_render_return_action_modals';
    if (function_exists($returns)) $returns();
    thean_export_review_render();
    if (function_exists('child_theme_payment_hub_link_script')) child_theme_payment_hub_link_script();
    wp_print_footer_scripts();
    ?>
    </body></html>
    <?php
    $html = (string) ob_get_clean();
    $timings['portal_render'] = (microtime(true) - $render_started) * 1000;
    $timings['portal_total'] = (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $render_started)) * 1000;
    thean_ous_timing_header($timings);
    echo $html; // phpcs:ignore
    exit;
}, 3);

/**
 * Trang đầu board in sẵn vào trang (bỏ 1 lượt admin-ajax). Tab = ?thean_board, không có thì tab đã xem lần trước
 * (cookie thean_ous_tab do JS ghi cùng localStorage). Mở thẳng tab Tạo đơn → board hoãn tới khi về tab Đơn hàng: bỏ qua.
 * Lỗi bất kỳ → null, client tự gọi AJAX như cũ.
 */
function thean_order_portal_board_initial(): ?array
{
    if (($_GET['thean_workspace'] ?? '') === 'create' || !function_exists('thean_ous_board_payload')) return null;
    $requested = (string) (isset($_GET['thean_board']) && is_scalar($_GET['thean_board'])
        ? wp_unslash($_GET['thean_board'])
        : (isset($_COOKIE['thean_ous_tab']) && is_scalar($_COOKIE['thean_ous_tab']) ? wp_unslash($_COOKIE['thean_ous_tab']) : ''));
    $requested = sanitize_key($requested);
    $range = thean_ous_range(isset($_GET['thean_range']) && is_scalar($_GET['thean_range']) ? (string) wp_unslash($_GET['thean_range']) : 'auto');
    try {
        $out = thean_ous_board_payload(['tab' => $requested, 'range' => $range]);
    } catch (Throwable $e) {
        return null;
    }
    return ['config' => ['requested' => $requested, 'range' => $range, 'data' => $out['data']], 'timings' => $out['timings']];
}
