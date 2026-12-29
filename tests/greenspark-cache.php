<?php
// php tests/greenspark-cache.php — widget Greenspark: khách không chờ API, lỗi không in ra trang, bản cũ được giữ.
define('ABSPATH', __DIR__); define('MINUTE_IN_SECONDS', 60); define('HOUR_IN_SECONDS', 3600); define('HITHEAN_GREENSPARK_API_KEY', 'test');
ini_set('error_log', '/dev/null');
$opt = $tr = $cron = []; $calls = []; $reply = ['code' => 200, 'body' => '<div class="gs-a">1</div>'];
class WP_Error { public function get_error_code() { return 'http_request_failed'; } }
function add_action() {} function is_wp_error($x) { return $x instanceof WP_Error; } function wp_json_encode($x) { return json_encode($x); }
function get_option($k, $d = false) { return $GLOBALS['opt'][$k] ?? $d; }
function update_option($k, $v, $auto = null) { $GLOBALS['opt'][$k] = $v; $GLOBALS['autoload'] = $auto; }
function get_transient($k) { return $GLOBALS['tr'][$k] ?? false; } function set_transient($k, $v, $t) { $GLOBALS['tr'][$k] = $v; } function delete_transient($k) { unset($GLOBALS['tr'][$k]); }
function wp_next_scheduled($h, $a) { return isset($GLOBALS['cron'][$h . $a[0]]); } function wp_schedule_single_event($t, $h, $a) { $GLOBALS['cron'][$h . $a[0]] = $t; }
function wp_remote_post($url, $args) { $GLOBALS['calls'][] = [$url, $args]; return $GLOBALS['reply']; }
function wp_remote_retrieve_response_code($r) { return $r['code']; } function wp_remote_retrieve_body($r) { return $r['body']; }
require __DIR__ . '/../custom-functions/integrations/greenspark.php';
$fail = 0; function check($ok, $m) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$ok) $fail++; }
$w = 'by-percentage-of-revenue-widget'; $o = 'hithean_greenspark_' . $w;

$reply = new WP_Error();
check(hithean_greenspark_html($w) === '' && count($calls) === 1 && $calls[0][1]['timeout'] === 4, 'chưa có bản nào, API lỗi → rỗng, chờ tối đa 4 giây');
hithean_greenspark_html($w); check(count($calls) === 1, 'vừa lỗi → 10 phút không gọi lại');
$tr = []; $reply = ['code' => 200, 'body' => '<div class="gs-a">1</div>'];
check(hithean_greenspark_html($w) === '<div class="gs-a">1</div>' && $autoload === false && !$tr, 'API tốt → cất, không autoload, gỡ tạm dừng');
$calls = []; for ($i = 0; $i < 100; $i++) $h = hithean_greenspark_html($w);
check($h !== '' && !$calls && !$cron, '100 lượt mở trang → 0 lần gọi API');
$opt[$o]['time'] = time() - 13 * 3600; $h = hithean_greenspark_html($w); hithean_greenspark_html($w);
check($h !== '' && !$calls && count($cron) === 1, 'quá 12 giờ → vẫn trả bản cũ ngay, đặt đúng 1 việc nền');
foreach ([['code' => 500, 'body' => '<b>x</b>'], ['code' => 200, 'body' => '{"error":1}'], ['code' => 401, 'body' => 'no'], ['code' => 200, 'body' => '']] as $bad) { $tr = []; $reply = $bad; hithean_greenspark_fetch($w); }
check($opt[$o]['html'] === '<div class="gs-a">1</div>', 'API trả lỗi / không phải HTML → giữ bản cũ');
$calls = []; $tr = []; hithean_greenspark_fetch('../x'); check(!$calls, 'widget lạ → không gọi');
ob_start(); include __DIR__ . '/../woocommerce/single-product/add-to-cart/greenspark-revenue-percentage-widget.php'; check(ob_get_clean() === '<div class="gs-a">1</div>', 'file mẫu in đúng HTML');
echo $fail ? "\n$fail lỗi\n" : "\nTất cả ok\n"; exit($fail ? 1 : 0);
