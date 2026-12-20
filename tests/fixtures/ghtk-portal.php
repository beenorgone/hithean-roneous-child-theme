<?php
function thean_order_portal_is_route() { return true; }
function admin_url($path) { return 'https://example.test/wp-admin/'.$path; }
function wp_create_nonce($action) { return 'test-nonce'; }
function wp_json_encode($value) { return json_encode($value); }
ob_start(); require dirname(__DIR__).'/ghtk-daily-sync.php'; ob_end_clean();
$GLOBALS['allowed']=true;
hithean_ghtk_sync_portal_button();
