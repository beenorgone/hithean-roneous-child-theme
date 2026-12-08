<?php
/** Register settings screens owned by this component; retain original forms and write handlers. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/settings-router.php';
add_filter('erp_frontend_settings_pages', static function (array $pages): array {
    return array_merge($pages, ['theme-erp-settings' => ['title' => 'Cài đặt ERP', 'capability' => 'manage_options', 'render' => 'theme_erp_settings_render_page']]);
});
