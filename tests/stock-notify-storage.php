<?php
/** Regression: Sheets is a direct, acknowledged destination with no local subscription table or fallback. */
require __DIR__ . '/fixtures/stock-notify.php';
function ok($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function home_url($path = '') { return 'https://example.test' . $path; }
function wp_json_encode($value) { return json_encode($value); }
function ack($payload) { return ['ok'=>true, 'spreadsheet_id'=>$payload['spreadsheet_id'], 'subscription_key'=>$payload['subscription_key'], 'tab'=>$payload['tab']]; }
function wp_safe_remote_post($url, $args) {
    $GLOBALS['requests'][] = ['POST', $url, $args];
    $payload = json_decode($args['body'], true); $GLOBALS['payload'] = $payload;
    $kind = $GLOBALS['response_kind'] ?? 'ok';
    if ($kind === 'network') return new WP_Error('timeout');
    if ($kind === 'redirect' || $kind === 'evil_redirect') return ['code'=>302,'headers'=>['location'=>$kind === 'redirect' ? 'https://script.googleusercontent.com/macros/echo?user_content_key=test' : 'https://evil.test/steal']];
    $body = ack($payload);
    if ($kind === 'wrong_sheet') $body['spreadsheet_id'] = 'wrong';
    if ($kind === 'wrong_key') $body['subscription_key'] = 'wrong';
    if ($kind === 'wrong_tab') $body['tab'] = 'wrong';
    if ($kind === 'rejected') $body['ok'] = false;
    return ['code'=>$kind === 'http_error' ? 500 : 200,'body'=>$kind === 'html' ? '<html>Sign in</html>' : json_encode($body)];
}
function wp_safe_remote_get($url, $args) { $GLOBALS['requests'][] = ['GET', $url, $args]; return ['code'=>200,'body'=>json_encode(ack($GLOBALS['payload']))]; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_header($response, $header) { return $response['headers'][$header] ?? ''; }
function wp_remote_retrieve_body($response) { return $response['body'] ?? ''; }
$settings = ['mode'=>'sheets','sheet_url'=>'https://docs.google.com/spreadsheets/d/abcdefghijklmnopqrstuv/edit','tab'=>'Báo hàng','endpoint'=>'https://script.google.com/macros/s/abcdefghijklmnop/exec','secret'=>str_repeat('s',32)];
$p = new WC_Product(); $GLOBALS['products'][7] = $p;
$GLOBALS['storage'] = $settings;
$wpdb = new class { public $prefix = 'wp_'; function __call($name, $args) { throw new RuntimeException('Sheets must not touch SQL: ' . $name); } };
$GLOBALS['schema'] = '';
hithean_stock_notify_install(); hithean_stock_notify_tick(); hithean_stock_notify_schedule();
ok(empty($GLOBALS['scheduled']) && empty($GLOBALS['mail']), 'No table install, queue, mail or cron in Sheets mode');
ok(hithean_stock_notify_storage_ready($settings), 'Complete configuration is ready');
foreach (['endpoint','sheet_url','secret'] as $field) { $invalid = $settings; $invalid[$field] = ''; ok(!hithean_stock_notify_storage_ready($invalid), 'Incomplete configuration stays disabled'); }
foreach (['https://evil.test/exec','http://script.google.com/macros/s/abcdefghijklmnop/exec','https://script.google.com.evil.test/macros/s/abcdefghijklmnop/exec','https://script.google.com/macros/s/abcdefghijklmnop/exec?secret=leak'] as $url) ok(!hithean_stock_notify_endpoint_valid($url), 'Reject unsafe endpoint');
ok(is_wp_error(hithean_stock_notify_validate_storage(['mode'=>'sheets','endpoint'=>'https://evil.test/'], $settings)), 'Invalid settings rejected');
$draft = hithean_stock_notify_validate_storage(['mode'=>'sheets'], array_merge($settings, ['secret'=>'']));
ok(is_array($draft) && !hithean_stock_notify_storage_ready($draft), 'Allow draft for external setup later');
$preserved = hithean_stock_notify_validate_storage(array_merge($settings,['secret'=>'']), $settings);
ok($preserved['secret'] === $settings['secret'], 'Blank password preserves existing secret');
ok(hithean_stock_notify_validate_storage(array_merge($settings,['clear_secret'=>1]),$settings)['secret'] === '', 'Explicit secret clearing works');
ok(hithean_stock_notify_send_to_sheets($p,['email','user@example.com'],$settings) === true, 'Accept matching durable receipt');
$key = $GLOBALS['payload']['subscription_key'];
hithean_stock_notify_send_to_sheets($p,['email','user@example.com'],$settings);
ok($key === $GLOBALS['payload']['subscription_key'], 'Stable subscription key supports deduplication after a timeout');
foreach (['network','wrong_sheet','wrong_key','wrong_tab','rejected','http_error','html','evil_redirect'] as $kind) {
    $GLOBALS['response_kind'] = $kind;
    ok(is_wp_error(hithean_stock_notify_send_to_sheets($p,['email','user@example.com'],$settings)), 'Never claim success on ' . $kind);
}
$GLOBALS['response_kind'] = 'redirect'; $GLOBALS['requests'] = [];
ok(hithean_stock_notify_send_to_sheets($p,['email','user@example.com'],$settings) === true, 'Accept ContentService redirect');
ok($GLOBALS['requests'][1][0] === 'GET' && !isset($GLOBALS['requests'][1][2]['body']) && !isset($GLOBALS['requests'][1][2]['headers']), 'Redirect never forwards secret or contact');
$_REQUEST = ['product_id'=>7]; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['contact'=>'user@example.com','consent'=>'on'];
try { hithean_stock_notify_ajax(); } catch (StockJson $e) { ok($e->status === 200, 'Sheets AJAX succeeds without SQL'); }
$GLOBALS['response_kind'] = 'network'; $GLOBALS['rate'] = 0;
try { hithean_stock_notify_ajax(); } catch (StockJson $e) { ok($e->status === 503, 'Sheets failure does not fall back to DB'); }
$GLOBALS['storage']['endpoint'] = ''; $_SERVER['REQUEST_METHOD'] = 'GET';
try { hithean_stock_notify_ajax(); } catch (StockJson $e) { ok($e->status === 503, 'Unconfigured external connection blocks signup'); }
ok(str_contains(hithean_stock_notify_help(), 'Chúng tôi sẽ liên hệ') && !str_contains(hithean_stock_notify_help(), 'tự động'), 'External mode does not promise site automation');
echo "PASS: destination configuration, safe delivery, receipts, idempotency and zero SQL in Sheets mode\n";

function current_user_can($cap) { return $GLOBALS['can_manage'] ?? true; }
function check_admin_referer(...$args) { $GLOBALS['admin_nonce'] = true; }
function wp_nonce_field(...$args) {}
function selected($a, $b, $echo = true) { return $a === $b ? ' selected' : ''; }
function get_terms($args) { return []; }
function update_option($key, $value, ...$args) { $GLOBALS['saved'][$key] = $value; if ($key === 'hithean_stock_notify_storage') $GLOBALS['storage'] = $value; }
function wp_clear_scheduled_hook($hook) { $GLOBALS['cleared'][] = $hook; }
$GLOBALS['storage'] = $settings; $_POST = ['done'=>123];
ob_start(); hithean_stock_notify_admin(); $html = ob_get_clean();
ok(!str_contains($html, $settings['secret']) && str_contains($html, 'Đăng ký được xử lý bên ngoài'), 'Sheets admin never queries a local table or reveals saved secret');
$before = count($GLOBALS['requests']);
$_POST = ['hsn_save_storage'=>1, 'hsn_storage'=>['mode'=>'sheets']];
ob_start(); hithean_stock_notify_storage_settings(); ob_end_clean();
ok($GLOBALS['admin_nonce'] && $GLOBALS['saved']['hithean_stock_notify_storage']['mode'] === 'sheets', 'Save a connection draft behind admin nonce');
ok(count($GLOBALS['requests']) === $before && $GLOBALS['cleared'] === ['hithean_stock_notify_tick', 'hithean_stock_notify_backup_tick'], 'Saving does not send external data and stops local jobs');
ok(is_wp_error(hithean_stock_notify_validate_storage(array_merge($settings,['tab'=>str_repeat('a',101)]),$settings)), 'Reject Google tab names longer than 100 characters');
$GLOBALS['can_manage'] = false; $GLOBALS['saved'] = [];
ob_start(); hithean_stock_notify_storage_settings(); ob_end_clean();
ok(!$GLOBALS['saved'], 'Unprivileged staff cannot change destination');
echo "PASS: private destination UI, draft saving, permissions, no external writes and no local table access\n";

// Exercise a real settings round trip, then send a signup through the selected local branch.
$GLOBALS['can_manage'] = true; $GLOBALS['storage'] = $settings; $GLOBALS['schema'] = '';
$GLOBALS['scheduled'] = []; $GLOBALS['requests'] = [];
$_POST = ['hsn_save_storage'=>1, 'hsn_storage'=>['mode'=>'database']];
ob_start(); hithean_stock_notify_admin(); $html = ob_get_clean();
ok(hithean_stock_notify_storage()['mode'] === 'database' && str_contains($html, 'Bảng chỉ được tạo'), 'Database option saves without creating a table');
ok(hithean_stock_notify_storage()['sheet_url'] === $settings['sheet_url'] && hithean_stock_notify_storage()['endpoint'] === $settings['endpoint'], 'Switching to database preserves external configuration');
ok(!$GLOBALS['requests'] && !$GLOBALS['scheduled'], 'Selecting empty database neither contacts Google nor starts a useless job');
$wpdb = new class {
    public $prefix='wp_', $last_error='simulated write failure', $queries=[], $args=[], $fail=false;
    function prepare($sql,...$args) { $this->args[]=$args; return $sql; }
    function query($sql) { $this->queries[]=$sql; return $this->fail ? false : 1; }
};
$GLOBALS['schema'] = '2'; $GLOBALS['rate'] = 0;
$_REQUEST = ['product_id'=>7]; $_SERVER['REQUEST_METHOD']='POST'; $_POST=['contact'=>'0912345678','consent'=>'on'];
try { hithean_stock_notify_ajax(); } catch (StockJson $e) { ok($e->status === 200 && str_contains($e->data['message'],'Nhân sự'), 'Database signup stores phone for manual follow-up'); }
ok(count($wpdb->queries) === 1 && str_contains($wpdb->queries[0], 'ON DUPLICATE KEY UPDATE'), 'Database uses one atomic deduplicated write');
ok(count($GLOBALS['scheduled']) === 1 && !$GLOBALS['requests'], 'Local signup schedules the worker without external HTTP');
$wpdb->fail=true; $before=count($GLOBALS['scheduled']);
try { hithean_stock_notify_ajax(); } catch (StockJson $e) { ok($e->status === 503, 'Database failure is visible to the customer'); }
ok(count($GLOBALS['scheduled']) === $before && !$GLOBALS['requests'], 'Failed local write never starts a job or falls back to Sheets');
$_POST=['hsn_save_storage'=>1,'hsn_storage'=>['mode'=>'sheets']];
ob_start(); hithean_stock_notify_storage_settings(); ob_end_clean();
ok(hithean_stock_notify_storage_ready(hithean_stock_notify_storage()), 'Switching back to Sheets retains its complete connection');
$queries=count($wpdb->queries); hithean_stock_notify_tick();
ok(count($wpdb->queries) === $queries, 'Old local cron stops after switching back to Sheets');
echo "PASS: database option, mode round trip, preserved settings, local writes and isolated failures\n";

$backup_settings = array_merge($settings, ['mode'=>'database_sheets']);
ok(hithean_stock_notify_storage_ready(array_merge($backup_settings,['secret'=>''])) && !hithean_stock_notify_sheets_ready(array_merge($backup_settings,['secret'=>''])), 'Backup connectivity never blocks local registration readiness');
$enabled = hithean_stock_notify_validate_storage($backup_settings, array_merge($settings,['mode'=>'database']));
ok($enabled['backup_generation'] !== '', 'Enabling backup requests a fresh bounded backfill');
$again = hithean_stock_notify_validate_storage(array_merge($enabled,['rebackup'=>1]),$enabled);
ok($again['backup_generation'] !== $enabled['backup_generation'], 'Manual rebackup changes its generation');
echo "PASS: combined storage mode readiness and explicit rebackup configuration\n";
