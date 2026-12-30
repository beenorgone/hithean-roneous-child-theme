<?php
/**
 * Phong cách của site cho plugin App Shell: màn đăng nhập /dang-nhap/ giống trang nhân viên /quan-ly-don/.
 * Màu: docs/theme-modules.md mục Màu; nền, font, bo góc: woocommerce/orders/assets/order-portal.css (đổi ở đó thì sửa cả đây).
 * Plugin vắng → file không làm gì.
 */
if (!defined('ABSPATH') || !defined('APP_SHELL_VERSION')) return;

add_filter('app_shell_login_tokens', static function ($tokens) {
    return array_merge(is_array($tokens) ? $tokens : [], [
        '--erp-color-primary'       => '#0047ba',
        '--erp-color-primary-hover' => '#003a99',
        '--erp-color-link'          => '#0047ba',
        '--erp-color-info'          => '#0047ba',
        '--erp-color-info-bg'       => '#e8f0ff',
        '--erp-color-text'          => '#1e293b',
        '--erp-color-page-bg'       => '#f3f6fa',
        '--erp-font-family'         => '"Be Vietnam", system-ui, -apple-system, sans-serif',
        '--erp-font-heading'        => '"Oswald", "Be Vietnam", sans-serif',
        '--erp-radius-md'           => '8px',
        '--erp-radius-xl'           => '12px',
        '--erp-radius-btn'          => '8px',
        '--erp-radius-input'        => '8px',
        '--erp-shadow-card'         => '0 2px 6px rgba(17, 34, 51, .13)',
    ]);
});

add_action('login_enqueue_scripts', 'hithean_enqueue_consolidated_fonts');
