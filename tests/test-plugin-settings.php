<?php
/** Regression: active-plugin settings links use the frontend registry without loading screen renderers. */
define('ABSPATH', __DIR__);
$allowed = true;
$pages = [];
function current_user_can($cap) { global $allowed; return $allowed; }
function home_url($path = '') { return 'https://example.test' . $path; }
function erp_settings_pages() { global $pages; return $pages; }
function add_query_arg($args, $url, $base = null) {
    if ($base !== null) { $args = [$args => $url]; $url = $base; }
    return $url . '?' . http_build_query($args);
}
require dirname(__DIR__) . '/custom-functions/core/erp-plugin-settings.php';
foreach (erp_plugin_settings_entries() as $entry) {
    if ($entry['links']) throw new RuntimeException('Inactive plugin has links');
}
foreach ([['eim-satellite', 'cdh-source', 'opsn-site', 'opsn-notify', 'mkh-source'], ['cdh', 'opsn-settings', 'opsn-notify', 'mkh-source', 'mkh']] as $screens) {
    $pages = array_fill_keys($screens, ['capability' => 'manage_options']);
    $entries = erp_plugin_settings_entries();
    $all = [];
    foreach ($entries as $entry) $all = array_merge($all, array_values($entry['links']));
    foreach ($screens as $screen) {
        $match = array_filter($all, static function ($url) use ($screen) {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            return ($query['page'] ?? '') === $screen && ($query['erp_settings'] ?? '') === '1';
        });
        if (!$match) throw new RuntimeException('Missing frontend screen: ' . $screen);
    }
    foreach ($all as $url) if (strpos($url, '/wp-admin/') !== false) throw new RuntimeException('Admin settings URL');
}
// EIM hub retains its existing frontend app and accounting capability guard.
eval('function eim_get_mode() { return "hub"; }
function eim_app_home() { return "https://example.test/ke-toan/"; }
function eim_user_can($cap) { return current_user_can($cap); }');
if (strpos(implode(' ', erp_plugin_settings_entries()['EIM']['links']), 'eim_view=eim-settings') === false) throw new RuntimeException('EIM app missing');
$allowed = false;
foreach (erp_plugin_settings_entries() as $entry) {
    if ($entry['links']) throw new RuntimeException('Unauthorized links');
}
echo "Plugin frontend settings: OK\n";
