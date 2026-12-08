<?php
/** Regression: plugin settings links must follow hub/source mode and original capabilities. */
define('ABSPATH', __DIR__);
$allowed = true;
$hub = true;
function current_user_can($cap) { global $allowed; return $allowed; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
require dirname(__DIR__) . '/custom-functions/core/erp-plugin-settings.php';
// Optional plugins absent: no fatal errors and no broken links.
foreach (erp_plugin_settings_entries() as $entry) {
    if ($entry['links']) throw new RuntimeException('Inactive plugin has links');
}
// Define APIs only after testing the absent-plugin case.
eval('function eim_get_mode() { global $hub; return $hub ? "hub" : "satellite"; }
function eim_app_home() { return "https://example.test/ke-toan/"; }
function eim_user_can($cap) { return current_user_can($cap); }
function cdh_is_hub() { global $hub; return $hub; }
function cdh_admin_url() { return admin_url("tools.php?page=cdh"); }
function cdh_manage_capability() { return "manage_options"; }
function opsn_is_hub() { global $hub; return $hub; }
function mkh_source_settings_page() {}
function mkh_admin_url($args) { return admin_url("admin.php?page=mkh&tab=" . $args["tab"]); }');
foreach ([true, false] as $mode) {
    $hub = $mode;
    $entries = erp_plugin_settings_entries();
    foreach ($entries as $entry) {
        if (!$entry['links']) throw new RuntimeException('Active plugin missing settings');
    }
    $links = implode(' ', $entries['EIM']['links']) . ' ' . implode(' ', $entries['CDH']['links']) . ' ' . implode(' ', $entries['OPS']['links']);
    foreach ($hub ? ['eim_view=eim-settings', 'tools.php?page=cdh', 'page=opsn-settings'] : ['page=eim-satellite', 'page=cdh-source', 'page=opsn-site'] as $expected) {
        if (strpos($links, $expected) === false) throw new RuntimeException('Incorrect mode: ' . $expected);
    }
}
$allowed = false;
foreach (erp_plugin_settings_entries() as $entry) {
    if ($entry['links']) throw new RuntimeException('Unauthorized links');
}
echo "Plugin settings: OK\n";
