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

/** Build permission-aware ERP links and sibling settings declared by the current component. */
function erp_settings_navigation_links(string $page): array
{
    $pages = erp_settings_pages();
    $entry = $pages[$page] ?? [];
    $context = apply_filters('erp_frontend_settings_context', []);
    $links = [];
    $settings = $context['settings_page'] ?? '';
    if (isset($pages[$settings]) && current_user_can($pages[$settings]['capability'])) {
        $links[] = ['label' => 'Cài đặt ERP', 'url' => add_query_arg(['erp_settings' => '1', 'page' => $settings], home_url('/')), 'current' => $page === $settings];
    }
    if (!empty($context['erp_url']) && current_user_can($context['erp_capability'] ?? 'read')) {
        $links[] = ['label' => $context['erp_label'] ?? 'Trang ERP', 'url' => $context['erp_url'], 'current' => false];
    }
    foreach ($pages as $slug => $sibling) {
        if (empty($entry['group']) || ($sibling['group'] ?? '') !== $entry['group']
            || ($sibling['navigation'] ?? true) === false || $slug === $settings
            || !current_user_can($sibling['capability'])) continue;
        $args = $sibling['navigation_args'] ?? [];
        $current = $slug === $page;
        foreach ($args as $key => $value) {
            if (($_GET[$key] ?? '') !== $value) $current = false;
        }
        if ($current) continue;
        $links[] = ['label' => $sibling['navigation_label'] ?? $sibling['title'], 'url' => add_query_arg(array_merge($args, ['erp_settings' => '1', 'page' => $slug]), home_url('/')), 'current' => false];
    }
    return $links;
}

/** Print compact application navigation without linking back to the public website. */
function erp_settings_print_navigation(string $page): void
{
    $links = erp_settings_navigation_links($page);
    if (!$links) return;
    echo '<nav class="erp-settings-home" aria-label="Điều hướng ERP và plugin">';
    foreach ($links as $link) {
        echo '<a class="erp-btn erp-btn--secondary" href="' . esc_url($link['url']) . '"' . ($link['current'] ? ' aria-current="page"' : '') . '>' . esc_html($link['label']) . '</a>';
    }
    echo '</nav>';
}

/** Recognize registered application screens without enabling any business-module loader. */
function erp_settings_is_frontend_request(): bool
{
    $page = $_GET['page'] ?? '';
    return is_string($page) && erp_settings_request_is($page) && isset(erp_settings_pages()[$page]);
}

/** Resolve the cacheable UI assets next to whichever standalone router copy loaded first. */
function erp_settings_asset_url(string $file): string
{
    $theme = get_stylesheet_directory();
    $themeRoot = realpath($theme) ?: $theme;
    if (strpos(__DIR__ . '/', rtrim($themeRoot, '/') . '/') === 0) {
        $url = get_stylesheet_directory_uri() . substr(__DIR__, strlen($themeRoot)) . '/' . $file;
    } else {
        $url = plugins_url($file, __FILE__);
    }
    return add_query_arg(['ver' => (string) filemtime(__DIR__ . '/' . $file)], $url);
}

/** Keep application pages free of website/theme CSS; native ERP styles remain available. */
function erp_settings_dequeue_website_styles(): void
{
    global $wp_styles;
    if (!$wp_styles instanceof WP_Styles) return;
    $roots = [get_template_directory_uri(), get_stylesheet_directory_uri()];
    $blocked = ['global-styles', 'classic-theme-styles', 'wp-block-library', 'wp-block-library-theme'];
    foreach ($wp_styles->registered as $handle => $style) {
        $src = (string) ($style->src ?? '');
        $source = parse_url($src);
        foreach ($roots as $root) {
            $theme = parse_url($root);
            if ((!isset($source['host']) || $source['host'] === ($theme['host'] ?? ''))
                && strpos($source['path'] ?? '', rtrim($theme['path'] ?? '', '/') . '/') === 0
                && strpos($source['path'] ?? '', '/custom-functions/erp/') === false) {
                $blocked[] = $handle;
                break;
            }
        }
    }
    foreach (array_unique($blocked) as $handle) wp_dequeue_style($handle);
    // Removing only queue entries is insufficient: a plugin dependency can otherwise load the theme again.
    foreach ($wp_styles->registered as $style) {
        $style->deps = array_values(array_diff((array) ($style->deps ?? []), $blocked));
    }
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
    // An application document: no website templates, wp_head/wp_footer or frontend enqueue hooks.
    show_admin_bar(false);
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow', true);
    status_header(200);
    // Settings API display helpers normally come from the admin template loader.
    require_once ABSPATH . 'wp-admin/includes/template.php';
    // Some themes enqueue storefront assets on init. Start with owner-declared application assets only.
    wp_styles()->queue = [];
    wp_scripts()->queue = [];
    if (!empty($entry['prepare'])) call_user_func($entry['prepare']);
    // Render before headers/markup: existing POST handlers may redirect and enqueue assets.
    ob_start();
    call_user_func($entry['render']);
    $content = ob_get_clean();
    wp_enqueue_style('dashicons');
    if (!empty($entry['assets'])) call_user_func($entry['assets']);
    ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo esc_html($entry['title']); ?></title>
    <link rel="stylesheet" href="<?php echo esc_url(erp_settings_asset_url('settings-tokens.css')); ?>">
    <?php
    do_action('erp_settings_head');
    erp_settings_dequeue_website_styles();
    wp_styles()->do_items();
    wp_scripts()->do_head_items();
    ?>
    <link rel="stylesheet" href="<?php echo esc_url(erp_settings_asset_url('erp-fields.css')); ?>">
    <link rel="stylesheet" href="<?php echo esc_url(erp_settings_asset_url('settings-ui.css')); ?>">
    </head><body class="erp-settings-frontend"><main class="post-wrap erp-settings-shell"><?php erp_settings_print_navigation($page); echo $content; ?></main><?php
    do_action('erp_settings_footer');
    wp_scripts()->do_footer_items();
    ?>
    <script src="<?php echo esc_url(erp_settings_asset_url('settings-ui.js')); ?>" data-no-optimize="1" data-no-defer="1"></script>
    </body></html><?php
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
