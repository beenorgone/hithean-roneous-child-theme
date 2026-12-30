<?php
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/frontend-settings.php';

/**
 * Module loader — TOÀN BỘ logic "what-loads-when":
 *  - $general_includes: nạp mọi request.
 *  - tpc_loader_*: nạp có điều kiện theo path / conditional tag / shortcode / admin / ajax.
 *  - social-display + editor-tools: nạp theo ngữ cảnh nội dung.
 *
 * Path module dựa trên hằng HITHEAN_THEME_DIR (thư mục theme), không dùng __DIR__
 * vì file này nằm trong core/. File module được tổ chức theo nhóm:
 *   core/  woocommerce/{products,orders,checkout}/  auth/  shortcodes/  admin/  marketing/  integrations/
 */

// =====================================================================
// 1) General includes — nạp mọi request
// =====================================================================
/*
 * Lark (core/lark.php) — CHỈ nạp sẵn ở wp-admin (gồm admin-ajax / admin-post) và trang ERP / công cụ nội bộ (/tien-ich-admin, /tao-don, /quan-ly-don).
 * Trang khách không nạp. Việc nền cần gửi tin (cron nhắc xuất kho, ưu đãi, CRO, REST…) gọi child_theme_lark_load()
 * ngay trước khi dùng → nạp đúng lúc gửi. Tính năng khai kênh bằng child_theme_lark_register_channel() (chỉ ghi khai báo,
 * không cần core) để file tính năng không kéo core theo khi include.
 */
function child_theme_lark_register_channel(string $key, array $def): void
{
    $GLOBALS['child_theme_lark_channel_defs'][$key] = $def + ['label' => $key, 'description' => '', 'fallback' => '', 'default_active' => false];
    // Có Ops Notify: kênh cũng là chủ đề cùng tên, đích ban đầu = chính kênh đó (integrations/ops-notify-adapter.php).
    if (function_exists('opsn_topic_register')) {
        $d = $GLOBALS['child_theme_lark_channel_defs'][$key];
        opsn_topic_register($key, ['label' => (string) $d['label'], 'group' => 'Thông báo site', 'description' => (string) $d['description'], 'channels' => ['lark:' . $key]]);
    }
}
function child_theme_lark_load(): bool
{
    if (!function_exists('child_theme_lark_send')) {
        require_once __DIR__ . '/lark.php';
    }
    return true;
}
function child_theme_lark_should_preload(): bool
{
    if (erp_settings_request_is('theme-erp-settings') || erp_settings_request_is('erp-settings')) return is_user_logged_in();
    if (is_admin()) {
        return true;
    }
    $segments = array_values(array_filter(explode('/', (string) tpc_loader_current_path()), 'strlen'));
    return in_array($segments[0] ?? '', ['tien-ich-admin', 'tao-don', 'quan-ly-don'], true);
}
if (child_theme_lark_should_preload()) {
    child_theme_lark_load();
}

// Tên shop trong SMS gửi khách (plugin Messaging Hub, biến {shop}): mặc định "THE AN" khi ô "Tên shop trong tin" để
// trống — không lấy tên site (có thể là tên miền → Ops Notify chặn tin có link). Điền tên khác ở cài đặt thì theo đó.
function child_theme_mkh_sms_shop_default($v)
{
    $v = is_array($v) ? $v : [];
    if (trim((string) ($v['shop_name'] ?? '')) === '') $v['shop_name'] = 'THE AN';
    return $v;
}
add_filter('option_mkh_sms_settings', 'child_theme_mkh_sms_shop_default');
add_filter('default_option_mkh_sms_settings', 'child_theme_mkh_sms_shop_default');

// Cảnh báo HSD trong đơn (order-expiry-guard.php): mặc định khi chưa lưu Cài đặt ERP → Xử lý đơn. hithean TẠM TẮT.
if (!defined('THEAN_EXPIRY_GUARD_DEFAULT')) {
    define('THEAN_EXPIRY_GUARD_DEFAULT', false);
}

$general_includes = [
    'custom-functions/woocommerce/orders/order-ghtk-popup.php',
    'custom-functions/core/admin-chrome/admin-chrome.php', // compact backend navigation toggle; no frontend assets
    'custom-functions/core/backend-optimize.php',
    'custom-functions/core/functional.php',
    'custom-functions/core/metabox-html-sanitize.php', // field HTML của Meta Box: unslash trước kses
    'custom-functions/core/theme-code-cache.php',
    'custom-functions/woocommerce/orders/payment-hub-link.php', // link sang công cụ xác nhận TT ở hub cho mọi form xác nhận
    'custom-functions/core/swiper-slider.php',

    'custom-functions/woocommerce/products/woocommerce-settings.php',
    'custom-functions/marketing/popup-widget.php',
    'custom-functions/shortcodes/shortcode-field-content.php',
    'custom-functions/integrations/greenspark.php', // HTML widget Greenspark giữ sẵn, cron làm mới
    'custom-functions/shortcodes/shortcode-greenspark-banner.php',
    // product-page.php, product-linking.php → conditional (xem tpc_loader_modules)
    'custom-functions/woocommerce/products/product-nutrition-label.php',
    'custom-functions/woocommerce/products/product-list-page.php',
    'custom-functions/woocommerce/products/out-of-stock-loop.php',
    'custom-functions/shortcodes/pos-post-type.php',
    // 'custom-functions/woocommerce/products/recipe-post-type.php',
    'custom-functions/shortcodes/shortcode-recipes.php',
    'custom-functions/shortcodes/shortcode-posts.php',
    'custom-functions/shortcodes/shortcode-pos.php',
    // shortcode-bank-transfer-confirmation, shortcode-payment-pending-confirm,
    // shortcode-order-shipped, shortcode-order-export-confirm → conditional (tpc_loader_modules)
    'custom-functions/shortcodes/shortcode-google-docs.php',
    'custom-functions/shortcodes/shortcode-embed.php',
    'custom-functions/shortcodes/shortcode-certifications.php',
    'custom-functions/woocommerce/products/product-tab-post-type.php',
    'custom-functions/woocommerce/products/product-navigation-settings.php',
    // Widget QC / Hồ sơ pháp lý của IVAR: cache HTML phía server, in sẵn vào trang.
    'custom-functions/woocommerce/products/proof-embed-cache.php',
    // Landing Tuyển dụng: nội dung soạn ở ERP ivarvietnam, lấy về + giữ bản tốt cuối ([ivar_tuyen_dung], REST làm mới).
    'custom-functions/integrations/ivar-recruitment.php',
    'custom-functions/core/company-info-settings.php',
    'custom-functions/admin/blogpost-metabox.php',
    'custom-functions/woocommerce/products/product-metabox.php',
    // Lượt bán theo nhãn hiệu (Shopee + website): nút Shopee, modal, dưới giá, thẻ SP, [hithean_sales_count].
    // Admin + AJAX bóc tách ở sales-count-admin.php, chỉ nạp khi cần.
    'custom-functions/woocommerce/products/sales-count.php',

    /* I18N */
    // Nút "Eng"/"Vi" toàn site, dịch bằng Google Website Translator (client-side).
    // Xem plans/multi-language-google-translate-switch.md.
    'custom-functions/core/language-switcher.php',

    /* WOO UI */
    'custom-functions/marketing/lucky-wheel.php',
    'custom-functions/marketing/offers.php',
    // Weekly GA4/WooCommerce landing-page CRO analysis. Registers only hooks;
    // expensive collection runs from its scheduled action, never on front-end requests.
    'custom-functions/marketing/cro-landing-agent.php',

    /* ORDER */
    // TK nhận tiền (đọc WooCommerce BACS + plugin eim) — dùng ở metabox, tạo đơn, QR, trang cảm ơn.
    'custom-functions/woocommerce/checkout/bank-accounts.php',
    'custom-functions/woocommerce/orders/order-admin-error-solver.php',
    'custom-functions/woocommerce/orders/order-shipper.php', // nhãn đơn vị vận chuyển — nguồn duy nhất (metabox, eim, ô tìm đơn)
    'custom-functions/woocommerce/orders/order-issues-site.php', // site field/tag adapter for the shared incidents module
    'custom-functions/woocommerce/orders/order-metabox.php',
    'custom-functions/woocommerce/orders/customer-note-templates.php',
    'custom-functions/woocommerce/orders/order-number.php',
    'custom-functions/woocommerce/orders/order-status.php',
    'custom-functions/woocommerce/orders/order-tracking.php',
    'custom-functions/woocommerce/orders/warehouse-export-workflow.php',
    'custom-functions/woocommerce/orders/order-creator/create-order-for-customer.php', // Trang /tao-don/ — tạo đơn hộ khách

    // Checkout validation must also load for wc-ajax=checkout (before the wp hook).
    'custom-functions/woocommerce/checkout/checkout-blocklist-policy.php',
    'custom-functions/woocommerce/checkout/checkout-blocklist.php',

    // checkout-page.php → conditional (tpc_loader_modules)
    'custom-functions/woocommerce/orders/order-age-lock.php', // khóa đổi trạng thái đơn tạo >365 ngày (người dùng không phải admin + mọi tiến trình tự động)
    'custom-functions/woocommerce/orders/order-payment-status-guard.php', // payment confirmation before manual delivery/completion
    'custom-functions/woocommerce/orders/order-auto-tasks.php',
    'custom-functions/woocommerce/orders/order-hpos-compat.php', // HPOS: link sửa đơn, bảng meta đơn, get_post_meta() trên đơn đọc từ HPOS
    'custom-functions/woocommerce/orders/order-legacy-meta-sync.php', // HPOS: post meta do code cũ ghi → HPOS + khôi phục chứng từ XK bị mất
    'custom-functions/woocommerce/orders/order-ops-step.php', // bước vận hành lưu sẵn (meta) cho board "Cần xử lý"
    'custom-functions/woocommerce/orders/order-issues.php', // shared incidents: AJAX + cron + save policy, always loaded
    'custom-functions/woocommerce/orders/order-expiry-guard.php', // hàng cận date / thiếu HSD: khung + khóa GHTK/in vận đơn ở bảng điều phối, báo Lark kênh han_dung
    'custom-functions/woocommerce/orders/order-image-archive.php', // ☁️ dời ảnh đơn cũ sang Drive (Storage Link): cron đêm, proxy xem ảnh, mặc định tắt
    'custom-functions/woocommerce/orders/order-vat-request.php', // nhập thông tin xuất VAT (ảnh tin nhắn khách + AI) → eim / VAT chờ khớp
    'custom-functions/woocommerce/orders/order-anxu-fee.php', // 💸 phí phát sinh đơn hủy / thu hồi → phải thu, cộng vào đơn sau cùng SĐT / email (AJAX thean_anxu_fee)
    'custom-functions/woocommerce/checkout/thank-you-page.php', // order admin page, thank you page, and emails can use this
    'custom-functions/auth/firebase-sms-login.php',
    'custom-functions/auth/email-issue.php',
    'custom-functions/auth/email-login.php',
    'custom-functions/auth/email-tasks.php',
    'custom-functions/woocommerce/products/product-taxonomies.php',

    /* Plugins */
    'custom-functions/integrations/plugin-devvn-ghtk-tweaks.php',
    'custom-functions/integrations/ghtk-daily-sync.php', // GHTK: cron + khóa webhook + cài đặt ERP, mặc định tắt
    // Cross-site MCP nằm ở plugin mcp-site-link; theme chỉ thêm policy.
    'custom-functions/integrations/erp-mesh-adapter.php',
    'custom-functions/integrations/app-shell-adapter.php', // màu + font của site cho màn đăng nhập App Shell
    'custom-functions/integrations/ops-notify-adapter.php', // cách gửi lark cho plugin Ops Notify (tin vận hành định tuyến theo chủ đề)
    // Đơn vị vận chuyển + mã vận đơn + map meta xuất kho cho hóa đơn eim (REST pull → phải luôn nạp).
    'custom-functions/integrations/eim-order-shipper.php',

    /* Site */
    'custom-functions/core/site-guards.php', // CSP cho hub nhúng /tien-ich-admin
    'custom-functions/staff-assistant/notify.php', // kênh / chủ đề huong_dan + cron báo câu trợ lý chưa trả lời được / bị báo sai
];

foreach ($general_includes as $include) {
    if (is_file(HITHEAN_THEME_DIR . '/' . $include)) {
        require_once HITHEAN_THEME_DIR . '/' . $include;
    } elseif (defined('WP_DEBUG') && WP_DEBUG) {
        // File bị đổi tên / xoá mà quên sửa danh sách → báo thay vì bỏ qua im lặng.
        error_log('[hithean] general include thiếu file: ' . $include);
    }
}
unset($general_includes, $include);

if (is_admin() && (!function_exists('wp_doing_ajax') || !wp_doing_ajax())) {
    $shortcodes_guide_file = HITHEAN_THEME_DIR . '/custom-functions/admin/shortcodes-guide.php';
    if (file_exists($shortcodes_guide_file)) {
        require_once $shortcodes_guide_file;
    }

    // Settings → Cài đặt ERP (mục AI: bật/tắt tính năng, provider/model mặc định)
    require_once HITHEAN_THEME_DIR . '/custom-functions/core/ai-settings.php';
}

// =====================================================================
// 2) Social display shortcodes — nạp theo trang
// =====================================================================
/**
 * Social display shortcodes ([social_fan] / [social_marquee] / [social_collage] / [social_coverflow])
 * chỉ nạp ở: trang chủ, page "an-new-chapter", page "ve-chung-toi", và trang sản phẩm.
 *
 * Thêm/bớt page (theo slug) qua filter nếu cần:
 *   add_filter('hithean_social_display_page_slugs', fn($slugs) => [...$slugs, 'lien-he']);
 */
function hithean_social_display_allowed(): bool
{
    // Trang chủ.
    if (is_front_page()) {
        return true;
    }

    // Trang sản phẩm đơn.
    if (function_exists('is_product') && is_product()) {
        return true;
    }

    // Các page chỉ định (theo slug).
    $page_slugs = (array) apply_filters('hithean_social_display_page_slugs', [
        'an-new-chapter',
        'an-new-chapter-b2b',
        'an-new-chapter-b2b-organic',
        'an-new-chapter-affiliate',
        've-chung-toi',
    ]);
    if (!empty($page_slugs) && is_page($page_slugs)) {
        return true;
    }

    return false;
}

add_action('template_redirect', function (): void {
    $file = HITHEAN_THEME_DIR . '/custom-functions/shortcode-social-display.php';
    if (hithean_social_display_allowed() && file_exists($file)) {
        require_once($file);
    }
});

/**
 * Đăng ký meta attachment cho 4 shortcode social — LUÔN nạp (kể cả REST upload
 * từ tool TikTok Research), vì file shortcode ở trên chỉ nạp có điều kiện.
 * Định nghĩa cùng tên + guard nên khi file shortcode có nạp cũng không trùng.
 */
if (!function_exists('social_display_register_media_meta')) {
    function social_display_register_media_meta(): void
    {
        foreach (['_social_display', '_social_display_url'] as $meta_key) {
            register_post_meta('attachment', $meta_key, [
                'type'          => 'string',
                'single'        => true,
                'show_in_rest'  => true,
                'auth_callback' => static function (): bool {
                    return current_user_can('upload_files');
                },
            ]);
        }
    }
    add_action('init', 'social_display_register_media_meta');
}

// =====================================================================
// 3) Editor tools — nạp theo nội dung bài viết
// =====================================================================
function child_theme_should_load_post_editor_tools(): bool
{
    if (!is_admin()) {
        return false;
    }

    $admin_page = isset($_SERVER['PHP_SELF']) ? basename((string) wp_unslash($_SERVER['PHP_SELF'])) : '';
    if (!in_array($admin_page, ['post.php', 'post-new.php'], true)) {
        return false;
    }

    if ($admin_page === 'post-new.php') {
        return true;
    }

    $post_id = 0;
    if (isset($_GET['post'])) {
        $post_id = absint($_GET['post']);
    } elseif (isset($_POST['post_ID'])) {
        $post_id = absint($_POST['post_ID']);
    }

    return $post_id > 0;
}

/*
if (child_theme_should_load_post_editor_tools()) {
    require_once(HITHEAN_THEME_DIR . '/custom-functions/admin/editor-tools/editor-tools.php');
}
*/

add_action('wp', function (): void {
    if (!is_singular()) {
        return;
    }

    $post = get_post();
    if (!$post instanceof WP_Post) {
        return;
    }

    $post_content = (string) $post->post_content;
    if (stripos($post_content, '<table') === false && strpos($post_content, 'ivar-content-button') === false) {
        return;
    }

    require_once(HITHEAN_THEME_DIR . '/custom-functions/admin/editor-tools/editor-tools.php');
});

// =====================================================================
// 4) tpc_loader — conditional module system
// =====================================================================
function tpc_loader_require_relative($relative_path)
{
    $path = HITHEAN_THEME_DIR . '/' . ltrim((string) $relative_path, '/');
    if (is_file($path)) {
        require_once $path;
    }
}

function tpc_loader_normalize_path($path)
{
    $path = '/' . ltrim((string) $path, '/');
    return untrailingslashit($path);
}

function tpc_loader_current_path()
{
    static $current_path = null;

    if ($current_path !== null) {
        return $current_path;
    }

    $request_uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
    $parsed_path = $request_uri ? wp_parse_url(home_url($request_uri), PHP_URL_PATH) : '';
    $current_path = tpc_loader_normalize_path((string) $parsed_path);

    return $current_path;
}

function tpc_loader_path_groups()
{
    return apply_filters('tpc_loader_path_groups', [
        'tools' => [
            '/tien-ich',
            '/tien-ich-admin',
        ],
        'compare' => [
            '/tra-cuu',
            '/so-sanh',
            '/tra-cuu/so-sanh',
        ],
        'protein' => [
            '/protein-calculator',
            '/tien-ich/protein-calculator',
            '/an-new-chapter',
            '/an-new-chapter-b2b',
            '/an-new-chapter-b2b-organic',
            '/an-new-chapter-affiliate',
        ],
        'anc_landing' => [
            '/an-new-chapter',
            '/an-new-chapter-b2b',
            '/an-new-chapter-b2b-organic',
            '/an-new-chapter-affiliate',
            '/doi-tac-yeast-hero',
        ],
    ]);
}

function tpc_loader_expand_module_paths(array $module)
{
    $paths = isset($module['paths']) ? (array) $module['paths'] : [];
    $groups = isset($module['path_groups']) ? (array) $module['path_groups'] : [];
    $group_paths = [];
    $group_map = tpc_loader_path_groups();

    foreach ($groups as $group) {
        if (isset($group_map[$group])) {
            $group_paths = array_merge($group_paths, (array) $group_map[$group]);
        }
    }

    $all_paths = array_merge($paths, $group_paths);

    if (!empty($module['paths_filter']) && is_string($module['paths_filter'])) {
        $all_paths = (array) apply_filters($module['paths_filter'], $all_paths, $module);
    }

    return array_values(array_unique(array_filter(array_map('tpc_loader_normalize_path', $all_paths))));
}

function tpc_loader_front_path_matches(array $module)
{
    if (is_admin()) {
        return false;
    }

    $allowed_paths = tpc_loader_expand_module_paths($module);
    if (empty($allowed_paths)) {
        return false;
    }

    return in_array(tpc_loader_current_path(), $allowed_paths, true);
}

function tpc_loader_current_ajax_action()
{
    if (!wp_doing_ajax()) {
        return '';
    }

    return isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : '';
}

function tpc_loader_modules()
{
    static $modules = null;

    if ($modules !== null) {
        return $modules;
    }

    $modules = [
        [
            'id' => 'product_compare',
            'file' => 'custom-functions/shortcodes/shortcode-product-compare.php',
            'path_groups' => ['tools', 'compare'],
            'paths_filter' => 'tpc_compare_allowed_paths',
            // Modal "So sánh sản phẩm" của sticky footer menu trang danh mục.
            'condition' => 'tpc_cond_is_product_taxonomy',
            'ajax_actions' => [
                'tpc_product_compare_search',
                'tpc_product_compare_browse',
                'tpc_product_compare_get_product',
                'tpc_product_compare_ai_public',
                'tpc_product_compare_ai_generate',
                'tpc_product_compare_ai_list',
                'tpc_product_compare_ai_save',
                'tpc_product_compare_ai_publish',
            ],
        ],
        [
            'id' => 'protein_calculator',
            'file' => 'custom-functions/shortcodes/shortcode-protein-calculator.php',
            'path_groups' => ['tools', 'protein'],
            'condition' => 'is_front_page',
            'ajax_actions' => [
                'protein_calculator_get_products',
            ],
        ],
        [
            'id' => 'wc_product_field',
            'file' => 'custom-functions/shortcodes/shortcode-wc-product-field.php',
            'path_groups' => ['anc_landing'],
            'condition' => 'is_front_page',
        ],
        [
            'id' => 'anc_product_cards',
            'file' => 'custom-functions/shortcodes/shortcode-anc-product-cards.php',
            'path_groups' => ['anc_landing'],
            'condition' => 'is_front_page',
        ],
        [
            'id' => 'anc_new_partner_offer',
            'file' => 'custom-functions/shortcodes/shortcode-anc-new-partner-offer.php',
            'paths' => ['/an-new-chapter-b2b'],
            // Cron purge cache trang khi hết hạn ưu đãi.
            'cron_hooks' => ['hithean_anc_offer_expired'],
        ],

        /* ===== Chuyển từ $general_includes sang conditional (Phase 2) =====
         * 'condition'  : callable, đánh giá ở hook 'wp' (front) để gate theo conditional tag.
         * 'shortcodes' : load nếu is_singular() và nội dung trang (post_content hoặc file HTML landing) có shortcode tương ứng.
         * 'admin'      : load ở include-time khi is_admin() (giữ kịp hook admin_menu/admin_init).
         * 'ajax_actions': load khi admin-ajax có action khớp.
         * 'cron_hooks' : load trong request WP-Cron (callback của event đã hẹn).
         */
        [
            'id' => 'stock_notify',
            'file' => 'custom-functions/woocommerce/products/stock-notify.php',
            'condition' => 'tpc_cond_is_product',
            'admin' => true,
            'ajax_actions' => ['hithean_stock_notify'],
            'cron_hooks' => ['hithean_stock_notify_tick', 'hithean_stock_notify_backup_tick'],
        ],
        [
            'id' => 'product_page',
            'file' => 'custom-functions/woocommerce/products/product-page.php',
            'condition' => 'tpc_cond_is_product',
        ],
        [
            'id' => 'product_purchase',
            'file' => 'custom-functions/woocommerce/products/product-purchase.php',
            'condition' => 'tpc_cond_is_product',
            'ajax_actions' => ['hithean_product_purchase_quote'],
        ],
        [
            'id' => 'add_to_cart_popup',
            'file' => 'custom-functions/woocommerce/products/add-to-cart-popup.php',
            // Trang sản phẩm + mọi trang có product loop (trừ giỏ hàng / thanh toán, tự kiểm trong module).
            'condition' => '__return_true',
            'ajax_actions' => ['hithean_atc_popup', 'hithean_atc_popup_view', 'hithean_atc_popup_remove', 'hithean_atc_popup_qty'],
        ],
        [
            'id' => 'product_navigation',
            'file' => 'custom-functions/woocommerce/products/product-navigation.php',
            'condition' => 'tpc_cond_is_product',
        ],
        [
            // Hồ sơ khoa học — trang khách (nút + popup + slider): SP, danh mục, landing, trang có shortcode.
            'id' => 'research_public',
            'file' => 'custom-functions/woocommerce/products/research/research-public.php',
            'condition' => 'tpc_cond_research_public',
            'path_groups' => ['anc_landing'],
            'shortcodes' => ['hithean_research'],
        ],
        [
            // Hồ sơ khoa học — bảng Kanban (Sản phẩm → Hồ sơ khoa học), metabox SP, AJAX.
            'id' => 'research_admin',
            'file' => 'custom-functions/woocommerce/products/research/research-admin.php',
            'admin' => true,
            'ajax_actions' => [
                'hithean_research_list', 'hithean_research_get', 'hithean_research_ingest', 'hithean_research_extract',
                'hithean_research_save', 'hithean_research_ai', 'hithean_research_status', 'hithean_research_delete',
                'hithean_research_upload', 'hithean_research_targets', 'hithean_research_link',
            ],
        ],
        [
            'id' => 'product_archive_footer_menu',
            'file' => 'custom-functions/woocommerce/products/product-archive-footer-menu.php',
            'condition' => 'tpc_cond_is_product_taxonomy',
        ],
        [
            // Thanh menu đáy toàn site (Trang chủ · Sản phẩm · Giỏ hàng · Nhận ưu đãi · Ưu đãi của tôi) + panel "Ưu đãi của tôi".
            'id' => 'site_footer_menu',
            'file' => 'custom-functions/marketing/site-footer-menu.php',
            'condition' => 'tpc_cond_site_footer_menu',
            'ajax_actions' => ['hithean_my_offers_load', 'hithean_my_offers_lookup', 'hithean_my_offers_forget', 'hithean_my_offers_send', 'hithean_my_offers_apply', 'hithean_sfm_featured',
                'hithean_loop_offers'], // popup nút ưu đãi ở danh sách SP (offers/loop-button.php) dùng hithean_sfm_featured_cards()
        ],
        [
            'id' => 'checkout_page',
            'file' => 'custom-functions/woocommerce/checkout/checkout-page.php',
            'condition' => 'tpc_cond_is_checkout',
        ],
        [
            'id' => 'product_linking',
            'file' => 'custom-functions/woocommerce/products/product-linking.php',
            'admin' => true,
            'condition' => 'tpc_cond_is_product',
            'ajax_actions' => ['hithean_product_linking_search'],
        ],
        [
            'id' => 'bank_transfer_confirm',
            'file' => 'custom-functions/woocommerce/checkout/shortcode-bank-transfer-confirmation.php',
            'shortcodes' => ['order_paid_confirmation'],
            // oppc_confirm_payment: cổng eim btc_eim_payment_gate() nằm ở file này.
            'ajax_actions' => ['confirm_order_payment', 'search_order_ajax', 'oppc_confirm_payment'],
        ],
        [
            'id' => 'payment_pending_confirm',
            'file' => 'custom-functions/woocommerce/checkout/shortcode-payment-pending-confirm.php',
            'shortcodes' => ['order_payment_pending_confirm'],
            'ajax_actions' => ['oppc_confirm_payment', 'oppc_load_orders'],
        ],
        [
            'id' => 'order_shipped',
            'file' => 'custom-functions/shortcodes/shortcode-order-shipped.php',
            'shortcodes' => ['order_shipped_table'],
            'ajax_actions' => ['ajax_load_order_shipped'],
        ],
        [
            'id' => 'order_export_confirm',
            'file' => 'custom-functions/shortcodes/shortcode-order-export-confirm.php',
            'shortcodes' => ['upload_export_images_form', 'list_unconfirmed_exports', 'list_uploaded_not_shipped_exports'],
            'ajax_actions' => ['ajax_confirm_export', 'ajax_upload_images', 'thean_export_images_list', 'hithean_export_ai_check', 'hithean_export_bulk_upload', 'hithean_export_bulk_read', 'hithean_export_bulk_group', 'hithean_export_bulk_assign', 'hithean_export_bulk_discard', 'hithean_export_list_refresh', 'thean_export_missing_images'],
        ],
        [
            // Bảng điều phối đơn (trang sửa đơn — nạp qua edit-order-page.php): AJAX sửa nhanh / render lại.
            'id' => 'order_workspace',
            'file' => 'custom-functions/woocommerce/orders/order-workspace.php',
            'ajax_actions' => ['thean_order_workspace'],
        ],
        [
            // 🧭 Trợ lý hướng dẫn nhân sự (AI chat): nút nổi ở /tien-ich-admin, /tao-don; tab 🤖 ở /quan-ly-don.
            // Dùng chung với theanmarket (docs/staff-assistant.md).
            'id'           => 'staff_assistant',
            'file'         => 'custom-functions/staff-assistant/staff-assistant.php',
            'paths'        => ['/quan-ly-don', '/tao-don'],
            'path_groups'  => ['tools'],
            'ajax_actions' => ['thean_staff_assistant_ask', 'thean_staff_assistant_feedback', 'thean_staff_assistant_inbox', 'thean_staff_assistant_resolve', 'thean_staff_assistant_library'],
        ],
        [
            'id' => 'order_portal',
            'file' => 'custom-functions/woocommerce/orders/order-portal.php',
            'paths' => ['/quan-ly-don'],
        ],
        [
            // 📝 Ghi nhật ký: trang khung /quan-ly-don/?thean_quick_log=1 (iframe của tab 📝 Nhật ký) + 6 AJAX (tiền tố QUICK_LOG_ECOM_AJAX_PREFIX).
            'id' => 'quick_log',
            'file' => 'custom-functions/woocommerce/orders/quick-log/quick-log.php',
            'paths' => ['/quan-ly-don'],
            'ajax_actions' => ['thean_quick_log_search', 'thean_quick_log_record', 'thean_quick_log_upload', 'thean_quick_log_ai', 'thean_quick_log_preview', 'thean_quick_log_commit'],
        ],
        [
            // Tìm đơn nhanh ở danh sách đơn admin (UI nạp qua core/admin.php) — HPOS + legacy.
            'id' => 'order_universal_search',
            'file' => 'custom-functions/woocommerce/orders/order-universal-search.php',
            'ajax_actions' => ['thean_order_usearch', 'thean_order_usearch_preview', 'thean_order_usearch_alerts', 'thean_order_usearch_board', 'thean_order_usearch_bulk', 'thean_order_usearch_flush', 'thean_order_usearch_rows'],
        ],
        [
            'id' => 'bulk_order_status_change',
            'file' => 'custom-functions/woocommerce/orders/shortcode-order-status-change.php',
            'shortcodes' => ['bulk_change_order_status_form'],
        ],
        [
            'id' => 'order_return_manager',
            'file' => 'custom-functions/shortcodes/shortcode-order-return-manager.php',
            'shortcodes' => ['order_return_management'],
            'ajax_actions' => ['load_return_orders', 'upload_return_images', 'return_lookup_order', 'attach_return_order', 'process_return_order'],
        ],
        [
            'id' => 'product_info_search',
            'file' => 'custom-functions/shortcodes/shortcode-product-info-search.php',
            'shortcodes' => ['product_info_search'],
            'ajax_actions' => ['product_info_search'],
        ],
        [
            // Tab "Sản phẩm - Tư vấn" ở /quan-ly-don: kịch bản tư vấn (CPT hithean_consult_flow) + AI tư vấn theo SKU.
            'id' => 'consult_flows',
            'file' => 'custom-functions/shortcodes/shortcode-consult-flows.php',
            'shortcodes' => ['consult_flows'],
            'ajax_actions' => ['hithean_cflow_list', 'hithean_cflow_save', 'hithean_cflow_delete', 'hithean_cflow_import', 'hithean_consult_resolve'],
        ],
        [
            // FAQ tư vấn nội bộ + tài liệu tham khảo chung cho AI + gói xuất / nhập sang site khác (kịch bản + FAQ).
            'id' => 'consult_faqs',
            'file' => 'custom-functions/shortcodes/shortcode-consult-faqs.php',
            'shortcodes' => ['consult_faqs'],
            'ajax_actions' => ['hithean_faq_list', 'hithean_faq_suggest', 'hithean_faq_save', 'hithean_faq_delete', 'hithean_faq_used', 'hithean_consult_export', 'hithean_consult_import', 'hithean_consult_ref_save'],
        ],
        [
            'id' => 'consult_library',
            'file' => 'custom-functions/shortcodes/consult-library.php',
            'shortcodes' => ['consult_library'],
            'ajax_actions' => ['hithean_library_list', 'hithean_library_save', 'hithean_library_delete', 'hithean_library_suggest', 'hithean_library_copy'],
        ],
        [
            'id' => 'product_advisor',
            'file' => 'custom-functions/shortcodes/shortcode-product-advisor.php',
            'shortcodes' => ['product_advisor_ai'],
            'ajax_actions' => ['hithean_advisor_ask'],
        ],
        [
            'id' => 'company_info',
            'file' => 'custom-functions/shortcodes/shortcode-company-info.php',
            'shortcodes' => ['company_info'],
            // Landing tuyển dụng: [company_info] nằm trong HTML lấy từ IVAR (integrations/ivar-recruitment.php),
            // không có trong post_content / file landing nên dò shortcode không thấy.
            'paths' => ['/tuyen-dung'],
        ],
    ];

    return apply_filters('tpc_loader_modules', $modules);
}

/* Conditional-tag helpers cho tpc_loader (đánh giá ở hook 'wp'). */
function tpc_cond_is_product()
{
    return function_exists('is_product') && is_product();
}

function tpc_cond_is_product_taxonomy()
{
    return function_exists('is_product_taxonomy') && is_product_taxonomy();
}

/** Hồ sơ khoa học: trang SP + trang danh mục SP (không gồm tag / thương hiệu). */
function tpc_cond_research_public()
{
    return (function_exists('is_product') && is_product())
        || (function_exists('is_product_category') && is_product_category());
}

function tpc_cond_is_checkout()
{
    return function_exists('is_checkout') && is_checkout();
}

/**
 * Thanh menu đáy toàn site: trang chủ + mọi trang trừ trang sản phẩm, cửa hàng / danh mục (đã có thanh riêng),
 * giỏ / thanh toán / cảm ơn (flow mua hàng), landing ANC / Yeast Hero (có thanh đáy riêng), trang nội bộ.
 * /uu-dai/ có thanh, ô "Nhận ưu đãi" thành nút đổi chế độ xem (hithean_sfm_on_offers_page()).
 */
function tpc_cond_site_footer_menu()
{
    if (is_admin() || is_feed() || is_embed() || is_robots()) {
        return false;
    }
    if (function_exists('is_woocommerce') && (is_product() || is_product_taxonomy())) {
        return false;
    }
    if (function_exists('is_cart') && (is_cart() || is_checkout())) {
        return false;
    }
    $groups = tpc_loader_path_groups();
    $excluded = array_merge((array) ($groups['anc_landing'] ?? []), ['/tao-don', '/tien-ich-admin']);
    if (in_array(tpc_loader_current_path(), array_map('tpc_loader_normalize_path', $excluded), true)) {
        return false;
    }
    return (bool) apply_filters('hithean_sfm_enabled', true);
}

function tpc_loader_front_module_matches(array $module)
{
    if (is_admin()) {
        return false;
    }

    // 1) Khớp theo URL path.
    if (tpc_loader_front_path_matches($module)) {
        return true;
    }

    // 2) Khớp theo conditional tag (is_product / is_checkout ...).
    if (!empty($module['condition']) && is_callable($module['condition']) && call_user_func($module['condition'])) {
        return true;
    }

    // 3) Khớp khi trang đơn có chứa shortcode tương ứng.
    if (!empty($module['shortcodes']) && is_singular()) {
        $content = hithean_singular_raw_content();
        if ($content !== '') {
            foreach ((array) $module['shortcodes'] as $shortcode) {
                if (tpc_loader_content_has_shortcode($content, $shortcode)) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Phát hiện shortcode trong nội dung mà KHÔNG dùng has_shortcode().
 * has_shortcode() yêu cầu shortcode đã được đăng ký, nhưng file đăng ký lại
 * chính là file ta đang quyết định có nạp hay không → sẽ không bao giờ nạp.
 */
function tpc_loader_content_has_shortcode($content, $shortcode)
{
    if ($content === '' || strpos($content, '[') === false) {
        return false;
    }

    return (bool) preg_match('/\[\s*' . preg_quote($shortcode, '/') . '(?=[\s\]\/])/', $content);
}

function tpc_loader_load_front_modules()
{
    foreach (tpc_loader_modules() as $module) {
        if (!empty($module['file']) && tpc_loader_front_module_matches($module)) {
            tpc_loader_require_relative($module['file']);
        }
    }
}
add_action('wp', 'tpc_loader_load_front_modules', PHP_INT_MAX - 1);

/**
 * Module gắn cờ 'admin' được nạp ngay ở include-time (không qua hook) để kịp
 * đăng ký admin_menu/admin_init. Bỏ qua trong admin-ajax (đã có ajax loader lo).
 */
function tpc_loader_load_admin_modules()
{
    if (!is_admin() || wp_doing_ajax()) {
        return;
    }

    foreach (tpc_loader_modules() as $module) {
        if (!empty($module['file']) && !empty($module['admin'])) {
            tpc_loader_require_relative($module['file']);
        }
    }
}
tpc_loader_load_admin_modules();

function tpc_loader_load_ajax_modules()
{
    $action = tpc_loader_current_ajax_action();
    if ($action === '') {
        return;
    }

    foreach (tpc_loader_modules() as $module) {
        $ajax_actions = isset($module['ajax_actions']) ? (array) $module['ajax_actions'] : [];
        if (!empty($module['file']) && in_array($action, $ajax_actions, true)) {
            tpc_loader_require_relative($module['file']);
        }
    }
}
add_action('init', 'tpc_loader_load_ajax_modules', 1);

/**
 * Module có 'cron_hooks' được nạp trong request WP-Cron (ngoài ngữ cảnh 'wp')
 * để callback của event đã hẹn tồn tại khi cron chạy.
 */
function tpc_loader_load_cron_modules()
{
    if (!wp_doing_cron()) {
        return;
    }

    foreach (tpc_loader_modules() as $module) {
        if (!empty($module['file']) && !empty($module['cron_hooks'])) {
            tpc_loader_require_relative($module['file']);
        }
    }
}
add_action('init', 'tpc_loader_load_cron_modules', 1);

// Frontend settings route shares the original renderer and Settings API forms.
if (erp_settings_request_is('theme-erp-settings')) {
    require_once __DIR__ . '/ai-settings.php';
}
