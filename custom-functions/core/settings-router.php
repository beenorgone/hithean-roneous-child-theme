<?php
/**
 * Frontend settings router. Canonical source: IVAR custom-functions/core/settings-router.php.
 * Copies are maintained by tools/settings-router-sync.php; do not edit copies.
 * Only registered pages are routed; write endpoints retain their original nonce/capability guards.
 */
defined('ABSPATH') || exit;
if (!function_exists('erp_settings_request_is')) {

/** Match a frontend settings request without loading unrelated screen modules. */
function erp_settings_request_is(string $page): bool
{
    return !is_admin() && isset($_GET['erp_settings'], $_GET['page'])
        && is_string($_GET['erp_settings']) && is_string($_GET['page'])
        && $_GET['erp_settings'] === '1' && $_GET['page'] === $page;
}

/** Settings pages are declared by their owner, including mode and required capability. */
function erp_settings_pages(): array
{
    return apply_filters('erp_frontend_settings_pages', []);
}

/** Convert only registered admin screen URLs, preserving query arguments and fragments. */
function erp_settings_frontend_url(string $url, string $path = ''): string
{
    $parts = wp_parse_url($url);
    if (!is_array($parts)) return $url;
    $file = basename($parts['path'] ?? '');
    if (!in_array($file, ['admin.php', 'options-general.php', 'tools.php'], true)) return $url;
    $local = wp_parse_url(site_url('/wp-admin/'));
    if (($parts['host'] ?? '') !== ($local['host'] ?? '')
        || ($parts['port'] ?? null) !== ($local['port'] ?? null)
        || strpos($parts['path'] ?? '', $local['path']) !== 0) return $url;
    parse_str($parts['query'] ?? '', $args);
    $page = $args['page'] ?? '';
    if (!is_string($page) || !isset(erp_settings_pages()[$page])) return $url;
    $args['erp_settings'] = '1';
    return add_query_arg($args, home_url('/')) . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
}
add_filter('admin_url', 'erp_settings_frontend_url', 30, 2);

/** Render an authenticated, uncached application screen using the owner's existing renderer. */
function erp_settings_frontend_render(): void
{
    $page = $_GET['page'] ?? '';
    if (!is_string($page) || !erp_settings_request_is($page)) return;
    $entry = erp_settings_pages()[$page] ?? null;
    if (!$entry) return;
    if (!is_user_logged_in()) auth_redirect();
    if (!current_user_can($entry['capability'])) wp_die('Không có quyền truy cập cài đặt.', '', ['response' => 403]);
    if (!is_callable($entry['render'])) wp_die('Không tải được trang cài đặt.', '', ['response' => 503]);
    // Màn cài đặt là màn ứng dụng: không thanh admin WordPress (kể cả tài khoản admin). Thanh đã khởi tạo ở
    // template_redirect:0 nên phải tắt + gỡ khoảng đệm 32px và asset của nó ở đây.
    show_admin_bar(false);
    remove_action('wp_head', '_admin_bar_bump_cb');
    remove_action('wp_enqueue_scripts', 'wp_enqueue_admin_bar_bump_styles');
    add_action('wp_enqueue_scripts', static function (): void {
        wp_dequeue_style('admin-bar');
        wp_dequeue_script('admin-bar');
    }, 100);
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow', true);
    status_header(200);
    // Settings API display helpers normally come from the admin template loader.
    require_once ABSPATH . 'wp-admin/includes/template.php';
    if (!empty($entry['prepare'])) call_user_func($entry['prepare']);
    // Render before headers/markup: existing POST handlers may redirect and enqueue assets.
    ob_start();
    call_user_func($entry['render']);
    $content = ob_get_clean();
    wp_enqueue_style('dashicons');
    wp_enqueue_style('buttons');
    wp_enqueue_style('erp-settings-forms', admin_url('css/forms.css'));
    if (!empty($entry['assets'])) call_user_func($entry['assets']);
    ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo esc_html($entry['title']); ?></title><?php wp_head(); ?>
    <style>html{margin-top:0!important}#wpadminbar{display:none!important}body{margin:0;background:var(--erp-color-background,#f5f6f8);color:var(--erp-color-text,#202124);font:var(--erp-fs-md,14px)/1.6 system-ui,sans-serif}.erp-settings-shell{max-width:1440px;margin:auto;padding:16px}.erp-settings-shell>.wrap{margin:0}.erp-settings-shell nav{display:flex;flex-wrap:wrap;gap:8px}.erp-settings-shell .nav-tab{display:inline-block;padding:8px 14px;border-radius:var(--erp-radius-md,8px);background:var(--erp-color-surface,#fff);text-decoration:none}.erp-settings-shell .nav-tab-active{background:var(--erp-color-primary-light,#e0ebff)}.erp-settings-shell .form-table{width:100%;border-collapse:collapse}.erp-settings-shell .form-table th{text-align:left;vertical-align:top;width:220px;padding:12px}.erp-settings-shell .form-table td{padding:12px}.erp-settings-shell .widefat{width:100%;background:var(--erp-color-surface,#fff)}.erp-settings-shell .notice{padding:8px 16px;background:var(--erp-color-surface,#fff);border-left:4px solid var(--erp-color-primary,#2271b1)}.erp-settings-shell input,.erp-settings-shell textarea,.erp-settings-shell select{max-width:100%;box-sizing:border-box}.erp-settings-shell .card{background:var(--erp-color-surface,#fff);padding:16px;margin:12px 0;border-radius:var(--erp-radius-lg,12px)}@media(max-width:600px){.erp-settings-shell{padding:12px}.erp-settings-shell .form-table th,.erp-settings-shell .form-table td{display:block;width:auto;padding:6px 0}}</style></head><body class="erp-settings-frontend"><main class="erp-settings-shell"><a href="<?php echo esc_url(home_url('/')); ?>">← Trang chủ</a><?php echo $content; ?></main><?php wp_footer(); ?></body></html><?php
    exit;
}
add_action('template_redirect', 'erp_settings_frontend_render', 1);

/** Move old bookmarked screen URLs to their frontend equivalent; never redirect write endpoints. */
add_action('admin_init', static function (): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    global $pagenow;
    if (!in_array($pagenow, ['admin.php', 'options-general.php', 'tools.php'], true)) return;
    $page = $_GET['page'] ?? '';
    if (!is_string($page) || !isset(erp_settings_pages()[$page])) return;
    $args = wp_unslash($_GET);
    $args['erp_settings'] = '1';
    wp_safe_redirect(add_query_arg($args, home_url('/')));
    exit;
}, 99);

}
