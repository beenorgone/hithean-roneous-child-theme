<?php
/** Register settings screens owned by this component; retain original forms and write handlers. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/settings-router.php';
add_filter('erp_frontend_settings_pages', static function (array $pages): array {
    return array_merge($pages, ['theme-erp-settings' => ['group' => 'erp', 'title' => 'Cài đặt ERP', 'capability' => 'manage_options', 'render' => 'theme_erp_settings_render_page']]);
});

// The active theme owns its ERP destinations; plugins do not invent site routes.
add_filter('erp_frontend_settings_context', static function (array $context): array {
    return array_merge($context, ['settings_page' => 'theme-erp-settings', 'erp_url' => home_url('/quan-ly-don/'), 'erp_label' => 'Trang ERP · Quản lý đơn', 'erp_capability' => 'manage_woocommerce']);
});
