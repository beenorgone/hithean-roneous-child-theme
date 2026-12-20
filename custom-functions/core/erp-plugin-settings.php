<?php
/**
 * Điểm truy cập cấu hình plugin ERP, không sao chép form hoặc dữ liệu của plugin.
 * Bản gốc: ivarvietnam-wr-nitro-child-theme; hai theme còn lại giữ giống hệt.
 */
defined('ABSPATH') || exit;

/** Các trang cấu hình công khai đang có, theo chế độ và quyền của plugin tuỳ chọn. */
function erp_plugin_settings_entries(): array
{
    $entries = [
        'EIM' => ['label' => 'Kế toán / Hóa đơn', 'links' => []],
        'CDH' => ['label' => 'Commerce Data Hub', 'links' => []],
        'OPS' => ['label' => 'Ops Notify', 'links' => []],
        'MKH' => ['label' => 'Marketing / Messaging Hub', 'links' => []],
    ];
    if (!current_user_can('manage_options')) return $entries;
    // Registry is supplied by each active plugin; screen renderers remain lazily loaded.
    $pages = erp_settings_pages();
    if (isset($pages['storage-link'])) {
        $entries['STL'] = ['label' => 'Storage Link', 'links' => []];
    }
    $links = [
        'EIM' => ['eim-satellite' => 'Cấu hình site vệ tinh'],
        'CDH' => ['cdh' => 'Kết nối và đồng bộ', 'cdh-source' => 'Cấu hình nguồn dữ liệu'],
        'OPS' => ['opsn-settings' => 'Cấu hình cổng SMS', 'opsn-site' => 'Kết nối hub', 'opsn-notify' => 'Thông báo vận hành'],
        'STL' => ['storage-link' => 'Tài khoản kho và hàng đợi', 'ivar-storage-groups' => 'Thư mục theo nhóm PO'],
        'MKH' => ['mkh-source' => 'Cấu hình Messaging Hub', 'mkh' => 'Cấu hình marketing hub'],
    ];
    foreach ($links as $code => $screens) {
        if (!isset($entries[$code])) continue;
        foreach ($screens as $page => $label) {
            if (isset($pages[$page]) && current_user_can($pages[$page]['capability'])) {
                $args = ['erp_settings' => '1', 'page' => $page];
                if ($page === 'mkh') $args['tab'] = 'settings';
                $entries[$code]['links'][$label] = add_query_arg($args, home_url('/'));
            }
        }
    }
    // Optional plugins declare their own card metadata alongside their screen renderer.
    foreach ($pages as $page => $screen) {
        $card = $screen['plugin_settings'] ?? null;
        if (!is_array($card) || empty($card['code']) || empty($card['label']) || empty($card['link_label'])
            || !current_user_can($screen['capability'])) continue;
        $code = (string) $card['code'];
        if (!isset($entries[$code])) $entries[$code] = ['label' => (string) $card['label'], 'links' => []];
        $entries[$code]['links'][(string) $card['link_label']] = add_query_arg(['erp_settings' => '1', 'page' => $page], home_url('/'));
    }
    // The EIM hub already owns its frontend accounting application.
    if (function_exists('eim_get_mode') && eim_get_mode() !== 'satellite'
        && function_exists('eim_app_home') && function_exists('eim_user_can') && eim_user_can('eim_manage_connections')) {
        $entries['EIM']['links']['Cấu hình kế toán'] = add_query_arg('eim_view', 'eim-settings', eim_app_home());
    }
    return $entries;
}

/** Hiển thị điểm cấu hình plugin bằng renderer/lưu trữ gốc của plugin. */
function erp_render_plugin_settings_tab(): void
{
    if (!current_user_can('manage_options')) return;
    echo '<h2>Plugins</h2><p>Chọn cấu hình cần thay đổi. Mỗi plugin lưu và kiểm tra cấu hình tại trang quản lý của mình.</p>';
    foreach (erp_plugin_settings_entries() as $code => $entry) {
        echo '<section class="card erp-card"><h3>' . esc_html($code . ' — ' . $entry['label']) . '</h3>';
        if (!$entry['links']) {
            echo '<p>Không có trang cấu hình khả dụng. Kiểm tra plugin đã bật và quyền truy cập.</p>';
        } else {
            foreach ($entry['links'] as $label => $url) {
                echo '<p><a class="button" href="' . esc_url($url) . '">' . esc_html($label) . '</a></p>';
            }
        }
        echo '</section>';
    }
}
