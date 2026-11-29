<?php
/** Regression: out-of-stock CTA, taxonomy retirement and bounded email/phone delivery states. */
require __DIR__ . '/fixtures/stock-notify.php';
function ok($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$p = new WC_Product();
ok(hithean_stock_notify_state($p) === 'outofstock', 'Out of stock allows registration');
$p->stock = true; ok(hithean_stock_notify_state($p) === '', 'In stock keeps ATC');
$p->stock = false; $p->backorders = true; ok(hithean_stock_notify_state($p) === '', 'Backorders keep ATC');
$p->backorders = false;
$GLOBALS['rules'] = ['product_tag' => [3]]; $GLOBALS['terms'][7]['product_tag'] = [3];
ok(hithean_stock_notify_state($p) === 'discontinued' && !hithean_stock_notify_needed($p), 'Tag retirement excludes form');
$p->type = 'variation'; $p->id = 8;
ok(hithean_stock_notify_state($p) === 'discontinued', 'Variation uses parent taxonomy');
$GLOBALS['rules'] = ['product_cat' => [4]];
ok(hithean_stock_notify_state($p) === 'outofstock', 'Unmatched taxonomy stays temporary');
$GLOBALS['terms'][7]['product_cat'] = [4];
ok(hithean_stock_notify_state($p) === 'discontinued', 'Category retirement works');
$GLOBALS['rules'] = ['product_visibility' => [5]]; $GLOBALS['terms'][7]['product_visibility'] = [5];
ok(hithean_stock_notify_state($p) === 'outofstock', 'Internal taxonomies cannot retire products');
$GLOBALS['rules'] = [];
ok(hithean_stock_notify_contact(' User@example.com ') === ['email', 'user@example.com'], 'Normalize email');
ok(hithean_stock_notify_contact('+84 912-345-678') === ['phone','0912345678'], 'Normalize VN phone');
foreach (['bad', '012345', '<script>', str_repeat('a', 191), 'user@@example.com'] as $contact) ok(hithean_stock_notify_contact($contact) === [], 'Reject invalid contact');
class FakeStockDB {
    public $prefix = 'wp_', $last_error = '', $updates = [], $queries = [], $rows = [], $lock = true;
    function prepare($sql, ...$args) { return $sql; }
    function get_var($sql) { $this->queries[] = $sql; return str_contains($sql, 'GET_LOCK') ? $this->lock : null; }
    function query($sql) { $this->queries[] = $sql; return 1; }
    function get_results($sql) { $this->queries[] = $sql; return $this->rows; }
    function update($table, $data, $where) { $this->updates[$where['id']] = array_merge($this->updates[$where['id']] ?? [], $data); return 1; }
}
$wpdb = new FakeStockDB();
$p->type = 'simple'; $p->id = 7; $p->stock = true;
$GLOBALS['products'][7] = $p;
$wpdb->rows = [(object) ['id'=>1,'product_id'=>7,'channel'=>'email','contact'=>'user@example.com','attempts'=>0], (object) ['id'=>2,'product_id'=>7,'channel'=>'phone','contact'=>'0912345678','attempts'=>0]];
hithean_stock_notify_tick();
ok($wpdb->updates[1]['state'] === 'sent' && $wpdb->updates[2]['state'] === 'ready', 'Send email; queue phone for staff');
ok(count($GLOBALS['mail']) === 1, 'Phone never sends email');
ok(count(array_filter($wpdb->queries, fn($q) => str_contains($q, 'ORDER BY checked_at,id LIMIT 50'))) === 1, 'Fair bounded queue query');
$GLOBALS['mail_success'] = false; $wpdb->rows[0]->attempts = 2;
hithean_stock_notify_tick(); ok($wpdb->updates[1]['state'] === 'failed', 'Stop after three email attempts');
$wpdb->rows[0]->attempts = 0;
hithean_stock_notify_tick(); ok($wpdb->updates[1]['state'] === 'waiting', 'Retry transient mail failure');
$wpdb->updates = []; $p->stock = false;
hithean_stock_notify_tick(); ok(!isset($wpdb->updates[1]['state']), 'Never notify while unavailable');
$p->stock = true; $GLOBALS['rules'] = ['product_tag'=>[3]];
hithean_stock_notify_tick(); ok(!isset($wpdb->updates[1]['state']), 'Retirement also stops existing subscriptions');
$wpdb->lock = false; $before = count($wpdb->queries); hithean_stock_notify_tick();
ok(count($wpdb->queries) === $before + 1, 'Busy worker lock prevents duplicate sending');
echo "PASS: stock notification states, contacts and worker delivery\n";
$GLOBALS['rules'] = []; $p->stock = false;
$_REQUEST = ['product_id'=>7]; $_SERVER['REQUEST_METHOD'] = 'GET';
function ajax_result() { try { hithean_stock_notify_ajax(); } catch (StockJson $e) { return $e; } throw new RuntimeException('Missing response'); }
ok(ajax_result()->data['nonce'] === 'fresh-test-token', 'Fresh nonce outside page cache');
$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['contact'=>'user@example.com','consent'=>'on'];
$GLOBALS['valid_nonce'] = false;
ok(ajax_result()->status === 403, 'Reject missing/expired nonce');
$GLOBALS['valid_nonce'] = true; $_POST['contact'] = 'invalid';
ok(ajax_result()->status === 400, 'Reject bad contact server-side');
$_POST['contact'] = 'user@example.com'; $_POST['website'] = 'bot';
ok(ajax_result()->status === 400, 'Honeypot rejects bots');
unset($_POST['website']); unset($_POST['consent']);
ok(ajax_result()->status === 400, 'Require consent');
$_POST['consent'] = 'on'; $GLOBALS['rate'] = 5;
ok(ajax_result()->status === 429, 'Rate-limit anonymous writes');
$GLOBALS['rate'] = 0;
ok(ajax_result()->status === 200, 'Valid subscription stored');
ok(count(array_filter($wpdb->queries, fn($q) => str_contains($q, 'ON DUPLICATE KEY UPDATE'))) === 1, 'Atomic subscription upsert');
$GLOBALS['rules'] = ['product_tag'=>[3]];
ok(ajax_result()->status === 409, 'Reject stale cached form on retired product');
echo "PASS: subscription nonce, validation, consent, honeypot, quota and stale-state guards\n";
function current_user_can($cap) { return $GLOBALS['can_manage'] ?? true; }
function check_admin_referer(...$args) { $GLOBALS['rules_nonce_checked'] = true; }
function wp_nonce_field(...$args) {}
function get_terms($args) {
    $valid = $args['taxonomy'] === 'product_tag' ? [3] : [4];
    if (($args['fields'] ?? '') === 'ids') return array_values(array_intersect($args['include'] ?? [], $valid));
    return array_map(fn($id) => (object) ['term_id'=>$id,'name'=>'Term ' . $id], $valid);
}
function update_option($key, $value, ...$args) { $GLOBALS['saved'][$key] = $value; if ($key === 'hithean_stock_discontinued_terms') $GLOBALS['rules'] = $value; }
function selected($a, $b, $echo = true) { return $a === $b ? ' selected' : ''; }
$_POST = ['hsn_save_rules'=>1, 'hsn_terms'=>['product_tag'=>[3,999], 'product_cat'=>[4], 'product_visibility'=>[5], 'unknown'=>[3]]];
ob_start(); hithean_stock_notify_settings(); $html = ob_get_clean();
ok($GLOBALS['rules_nonce_checked'] && $GLOBALS['saved']['hithean_stock_discontinued_terms'] === ['product_tag'=>[3], 'product_cat'=>[4]], 'Save only valid terms in allowed taxonomies');
ok(str_contains($html, 'product_tag') && str_contains($html, 'product_cat') && !str_contains($html, 'product_visibility'), 'Render existing merchandising terms only');
$GLOBALS['can_manage'] = false; $GLOBALS['saved'] = [];
ob_start(); hithean_stock_notify_settings(); ob_end_clean();
ok(!$GLOBALS['saved'], 'Staff without WooCommerce management cannot change rules');
$tokens = array_merge(token_get_all(file_get_contents(__DIR__ . '/../custom-functions/woocommerce/products/stock-notify.php')), token_get_all(file_get_contents(__DIR__ . '/../custom-functions/woocommerce/products/stock-notify-backup.php')));
$strings = [];
foreach ($tokens as $token) if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) $strings[] = trim($token[1], "'\"");
$loader = token_get_all(file_get_contents(__DIR__ . '/../custom-functions/core/module-loader.php'));
$declared = [];
foreach ($loader as $token) if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) $declared[] = trim($token[1], "'\"");
foreach ($strings as $value) if (str_starts_with($value, 'wp_ajax_')) {
    $action = preg_replace('/^wp_ajax_(?:nopriv_)?/', '', $value);
    ok(in_array($action, $declared, true), 'AJAX action has a loader declaration');
}
ok(in_array('hithean_stock_notify_tick', $declared, true) && in_array('hithean_stock_notify_backup_tick', $declared, true), 'Both cron callbacks have a loader path');
echo "PASS: protected taxonomy settings and reverse loader checks\n";
