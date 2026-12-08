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
    // API tuỳ chọn: plugin vắng mặt thì không tạo đường dẫn chết.
    if (function_exists('eim_get_mode')) {
        if (eim_get_mode() === 'satellite') {
            $entries['EIM']['links']['Cấu hình site vệ tinh'] = admin_url('options-general.php?page=eim-satellite');
        } elseif (function_exists('eim_app_home') && function_exists('eim_user_can') && eim_user_can('eim_manage_connections')) {
            $entries['EIM']['links']['Cấu hình kế toán'] = add_query_arg('eim_view', 'eim-settings', eim_app_home());
        }
    }
    if (function_exists('cdh_is_hub')) {
        if (cdh_is_hub() && function_exists('cdh_admin_url') && current_user_can(cdh_manage_capability())) {
            $entries['CDH']['links']['Kết nối và đồng bộ'] = cdh_admin_url();
        } elseif (!cdh_is_hub()) {
            $entries['CDH']['links']['Cấu hình nguồn dữ liệu'] = admin_url('options-general.php?page=cdh-source');
        }
    }
    if (function_exists('opsn_is_hub')) {
        $entries['OPS']['links'][opsn_is_hub() ? 'Cấu hình cổng SMS' : 'Kết nối hub'] = admin_url('admin.php?page=' . (opsn_is_hub() ? 'opsn-settings' : 'opsn-site'));
        $entries['OPS']['links']['Thông báo vận hành'] = admin_url('admin.php?page=opsn-notify');
    }
    if (function_exists('mkh_source_settings_page')) {
        $entries['MKH']['links']['Cấu hình Messaging Hub'] = admin_url('options-general.php?page=mkh-source');
        if (function_exists('mkh_admin_url') && current_user_can('mkh_manage')) {
            $entries['MKH']['links']['Cấu hình marketing hub'] = mkh_admin_url(['tab' => 'settings']);
        }
    }
    return $entries;
}

/** Hiển thị điểm cấu hình EIM, CDH, OPS và MKH bằng renderer/lưu trữ gốc của plugin. */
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
