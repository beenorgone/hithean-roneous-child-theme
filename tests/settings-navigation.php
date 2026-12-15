<?php
/** Regression: switching a subtab must run only its owning renderer/POST handler. */
$source = file_get_contents(__DIR__ . '/../custom-functions/woocommerce/orders/order-ops-step.php');
$tokens = token_get_all($source);
$start = null; $matched = false; $depth = 0; $opened = false; $body = '';
foreach ($tokens as $token) {
    $text = is_array($token) ? $token[1] : $token;
    if (is_array($token) && $token[0] === T_FUNCTION && !$matched) { $start = true; $body = ''; }
    if ($start) $body .= $text;
    if ($start && is_array($token) && $token[0] === T_STRING && $text === 'thean_order_ops_settings_section') $matched = true;
    if ($matched && $token === '{') { $depth++; $opened = true; }
    if ($matched && $token === '}' && --$depth === 0 && $opened) break;
}
if (!$matched || !$opened || $depth !== 0) throw new RuntimeException('Dispatcher not found');
eval($body);
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
function add_query_arg($args) { return '/?page=theme-erp-settings&erp_settings=1&' . http_build_query($args); }
$called = [];
function thean_internal_domains_settings_section() { $GLOBALS['called'][] = 'internal'; }
function thean_status_change_settings_section() { $GLOBALS['called'][] = 'permissions'; }
function thean_flow_note_templates_settings_section() { $GLOBALS['called'][] = 'notes'; }
function quick_log_ecom_settings_section() { $GLOBALS['called'][] = 'ecommerce'; }
function thean_archive_settings_section() { $GLOBALS['called'][] = 'archive'; }
function thean_expiry_settings_section() { $GLOBALS['called'][] = 'expiry'; }
function thean_order_age_lock_settings_section() { $GLOBALS['called'][] = 'age-lock'; }
foreach (['internal', 'permissions', 'notes', 'ecommerce', 'archive', 'expiry', 'age-lock', 'checklist', 'invalid'] as $slug) {
    $_GET = ['subtab' => $slug]; $called = [];
    ob_start(); thean_order_ops_settings_section(['checklist' => 'Checklist']); $html = ob_get_clean();
    $expected = $slug === 'checklist' ? [] : [$slug === 'invalid' ? 'internal' : $slug];
    if ($called !== $expected) throw new RuntimeException('Wrong renderer invoked for ' . $slug);
    if (substr_count($html, 'aria-current="page"') !== 1) throw new RuntimeException('Ambiguous active section');
    if (!str_contains($html, 'subtab=archive')) throw new RuntimeException('Missing direct section URL');
}
echo "PASS: isolated section dispatch, direct links, extra sections and invalid-tab fallback.\n";
