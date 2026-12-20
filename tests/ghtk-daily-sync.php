<?php
/** Lỗi giữ chặt: mất webhook không được kéo lùi đơn, thu COD, nhập hoàn, gọi lặp hoặc nhận nhầm vận đơn đổi tuyến. */
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
$hooks = [];
function add_action($name, $cb, ...$rest) { $GLOBALS['hooks'][$name][] = $cb; }
function add_filter($name, $cb, ...$rest) { $GLOBALS['hooks'][$name][] = $cb; }
class WP_Error {
    private $code; private $msg; private $data;
    function __construct($code, $msg, $data = []) { $this->code=$code; $this->msg=$msg; $this->data=$data; }
    function get_error_code() { return $this->code; }
    function get_error_message() { return $this->msg; }
    function get_error_data() { return $this->data; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
class WC_Order {
    public $status = 'shipping'; public $old=false; public $meta=['_ghtk_ordercode'=>'S123.AB.456'];
    function get_type() { return 'shop_order'; }
    function get_id() { return 42; }
    function get_status() { return $this->status; }
    function get_meta($key, $single=true) { return $this->meta[$key] ?? ''; }
}
function thean_order_is_old($o) { return $o->old; }
function thean_issue_field_values($o,$field) {
    foreach (thean_issue_site_fields()[$field] as $key) if ($o->get_meta($key)) return (array) $o->get_meta($key);
    return [];
}
function thean_order_is_internal($o) { return $o->get_meta('_eim_internal') === '1'; }
function thean_ops_excluded_statuses() { return ['completed','cancelled','failed','refunded','chua-ghi-nhan','da-ghi-nhan']; }
function thean_ops_order_cache_bust(array $ids) {}
$stored = new WC_Order();
function wc_get_order($id) { return clone $GLOBALS['stored']; }
function wc_get_order_statuses() { return ['wc-shipping'=>'Đang giao','wc-completed'=>'Hoàn thành','wc-delivered'=>'Đã giao']; }
class TestPlugin {
    public $calls = 0;
    public $block = false;
    public $mapping = [3=>'shipping',4=>'shipping',5=>'completed',6=>'completed',45=>'completed'];
    function get_options($key) { return ['sync_ghtk_status_woo'=>$this->mapping,'token_key'=>'dummy','is_sandbox'=>0][$key] ?? ''; }
    function set_sync_ghtk_status($code, $order) {
        $this->calls++;
        if (!$this->block) { $order->status=$this->mapping[$code]; $GLOBALS['stored']=clone $order; }
    }
    function ghtk_status() { return array_fill_keys([-1,1,2,3,4,5,6,7,9,10,11,13,20,21,45,123,127,49], 'status'); }
}
$plugin = new TestPlugin();
function devvn_ghtk() { return $GLOBALS['plugin']; }
function ghtk_api() { return $GLOBALS['plugin']; }
$config = ['enabled'=>true,'hour'=>6];
function get_option($key, $default=false) {
    if ($key === 'hithean_ghtk_sync_config') return $GLOBALS['config'] ?? $default;
    if ($key === 'hithean_ghtk_sync_run') return $GLOBALS['fake_run'] ?? $default;
    return $default;
}
class TestDB {
    public $updates = [];
    function update($table, $data, $where) { $this->updates[]=$data; return 1; }
    public $prefix='wp_'; public $last_error=''; public $scanning=false;
    function prepare($q,...$args) { return $q; }
    function get_col($q) { return [42]; }
    function query($q) { return 1; }
}
$wpdb = new TestDB();
$http = ['code'=>200,'body'=>'','headers'=>[]]; $during_fetch=null;
function wp_remote_get($url, $args) {
    if ($args['timeout'] !== 15 || $args['redirection'] !== 0 || empty($args['headers']['Token'])) throw new RuntimeException('Unsafe transport');
    if ($GLOBALS['during_fetch']) { ($GLOBALS['during_fetch'])(); $GLOBALS['during_fetch']=null; }
    return $GLOBALS['http'];
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_header($r,$k) { return $r['headers'][$k] ?? ''; }
require __DIR__ . '/../custom-functions/woocommerce/orders/order-issues-site.php';
require __DIR__ . '/../custom-functions/integrations/ghtk-daily-sync.php';
$n=0;
function check($v,$msg) { $GLOBALS['n']++; if (!$v) throw new RuntimeException($msg); }
function decide($before,$code,$ret=false) { return hithean_ghtk_sync_decide($before,(string)$code,devvn_ghtk()->mapping,ghtk_api()->ghtk_status(),$ret); }
check(decide('shipping',6)[0]==='synced', 'settled shipment repairs missing webhook');
foreach (['completed','delivered','cancelled','failed','refunded','on-hold','pre-order','partial-shipped'] as $status) check(decide($status,3)[0]==='review', 'must never regress '.$status);
check(decide('shipping',5,true)[0]==='review','return workflow blocks auto completion');
check(decide('shipping',20)[0]==='review','returns need review without mutating sale/stock');
check(decide('shipping',10)[0]==='unchanged','delay leaves order unchanged');
check(decide('shipping',999)[0]==='review','unknown code fails closed');
check(decide('completed',6)[0]==='unchanged','repeat completion is idempotent');
check(hithean_ghtk_sync_identity('S123.NEW.ROUTE.456')===hithean_ghtk_sync_identity('S123.AB.456'),'route suffix changes are supported');
check(hithean_ghtk_sync_identity('S999.AB.456')!==hithean_ghtk_sync_identity('S123.AB.456'),'shop is part of identity');
function response($partner='42',$label='S123.NEW.ROUTE.456',$status=6) { return ['success'=>true,'order'=>['partner_id'=>$partner,'label_id'=>$label,'status'=>$status,'modified'=>null]]; }
check(hithean_ghtk_sync_validate(response(),'S123.AB.456','42')['status']==='6','null modified is not invented or required');
check(is_wp_error(hithean_ghtk_sync_validate(response('43'),'S123.AB.456','42')),'cross-site/order identity rejected');
check(is_wp_error(hithean_ghtk_sync_validate(response('42','S999.AB.456'),'S123.AB.456','42')),'other shop rejected');
check(is_wp_error(hithean_ghtk_sync_validate(response('42','S123.AB.457'),'S123.AB.456','42')),'other package rejected');
check(is_wp_error(hithean_ghtk_sync_validate(response('42','S123.AB.456',[]),'S123.AB.456','42')),'malformed status rejected');
check(is_wp_error(hithean_ghtk_sync_validate(['success'=>false],'S123.AB.456','42')),'unsuccessful API rejected');
$job=['id'=>1,'order_id'=>42,'attempts'=>0]; $run=['dry'=>true];
$http['body']=json_encode(response());
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='preview' && end($wpdb->updates)['after_status']==='completed' && $plugin->calls===0,'dry run cannot write order');
$run['dry']=false; hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='synced' && $plugin->calls===1 && $stored->status==='completed','live uses DevVN transition once');
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='skipped' && $plugin->calls===1,'restart after write does not replay completion');
$stored->status='shipping'; $plugin->block=true;
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='review' && end($wpdb->updates)['after_status']==='shipping','guard-blocked write is not reported successful');
$plugin->block=false;
$during_fetch=function() { $GLOBALS['stored']->status='cancelled'; };
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='review' && $plugin->calls===2,'concurrent manual closure is respected');
$stored->status='shipping';
$during_fetch=function() { $GLOBALS['stored']->meta['_ghtk_ordercode']='S123.NEW.777'; };
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='review' && $plugin->calls===2,'replacement shipment during request cannot be overwritten');
$stored->meta['_ghtk_ordercode']='S123.AB.456';
$during_fetch=function() { $GLOBALS['config']['enabled']=false; };
hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='skipped' && $plugin->calls===2,'disable before save prevents writing');
$config['enabled']=true;
$http['code']=429; $http['headers']=['retry-after'=>'1200'];
hithean_ghtk_sync_process($job,$run);
$last=end($wpdb->updates);
check($last['state']==='retry' && $last['due_at']>=time()+1199,'429 respects Retry-After');
$job['attempts']=2; hithean_ghtk_sync_process($job,$run);
check(end($wpdb->updates)['state']==='error','retries are finite');
$http['code']=401; $thrown=false;
try { hithean_ghtk_sync_process($job,$run); } catch(RuntimeException $e) { $thrown=true; }
check($thrown && end($wpdb->updates)['state']==='error','bad token stops run');
$http=['code'=>200,'body'=>'not json','headers'=>[]];
check(is_wp_error(hithean_ghtk_sync_fetch('S123.AB.456','42')),'bad JSON fails closed');
$stored->old=true; check(!hithean_ghtk_sync_eligible($stored),'old orders excluded'); $stored->old=false;
$stored->meta['_spx_date']='2026-01-01'; check(!hithean_ghtk_sync_eligible($stored),'Shopee aggregate excluded'); unset($stored->meta['_spx_date']);
$stored->meta['_eim_internal']='1'; check(!hithean_ghtk_sync_eligible($stored),'internal orders excluded');
$loader=file_get_contents(__DIR__.'/../custom-functions/core/module-loader.php');
check(str_contains($loader,"'custom-functions/integrations/ghtk-daily-sync.php'") || str_contains($loader,"'integrations/ghtk-daily-sync.php'"),'cron/webhook code is always loaded');
check(isset($hooks[HITHEAN_GHTK_SYNC_HOOK],$hooks['wp_ajax_nopriv_update_shipping_status']),'worker and webhook share an explicit bootstrap');
echo "PASS: $n GHTK synchronization checks.\n";
// Guard thực chỉ áp dụng trong webhook đã vào pipeline plugin, không đổi thao tác tay.
class GuardOrder extends WC_Order {
    public $changes = ['status'=>'shipping']; public $original=['status'=>'completed','date_paid'=>100,'date_completed'=>200];
    public $dates=[]; public $notes=0; protected $status_transition=true;
    function get_changes() { return $this->changes; }
    function get_data() { return $this->original; }
    function set_status($v) { $this->status=$v; }
    function set_date_paid($v) { $this->dates['date_paid']=$v; }
    function set_date_completed($v) { $this->dates['date_completed']=$v; }
    function add_order_note(...$args) { $this->notes++; }
    function transition() { return $this->status_transition; }
}
$guard=new GuardOrder(); $guard->status='shipping';
hithean_ghtk_sync_webhook_guard($guard);
check($guard->status==='shipping','manual operation unaffected by webhook guard');
$GLOBALS['hithean_ghtk_sync_webhook']=true;
$guard->changes['date_paid']=999; $guard->changes['date_completed']=999;
hithean_ghtk_sync_webhook_guard($guard);
check($guard->status==='completed' && !$guard->transition(),'late webhook cannot regress terminal status or fire transition');
check($guard->dates===['date_paid'=>100,'date_completed'=>200],'guard restores date side effects');
hithean_ghtk_sync_webhook_guard($guard);
check($guard->notes===1,'blocked webhook note is bounded per request');
$guard=new GuardOrder(); $guard->original['status']='shipping'; $guard->changes=['status'=>'completed'];
hithean_ghtk_sync_webhook_guard($guard);
check($guard->status==='shipping' && $guard->transition(),'valid normal webhook leaves native transition intact');
echo "PASS: $n total checks including late-webhook guard.\n";
// WC_Order_Query dùng post__in trên cả CPT/HPOS; include có thể bị bỏ qua âm thầm.
function wc_get_orders($args) {
    if (($args['post__in'] ?? []) !== [42]) throw new RuntimeException('Missing exact WC ID selection');
    return [clone $GLOBALS['stored']];
}
function thean_ops_step_tables() { return ['orders'=>'wp_posts','id'=>'ID','type'=>'post_type','date'=>'post_date_gmt']; }
function thean_order_lock_cutoff_ts() { return 100; }
function update_option($key,$value,...$args) { $GLOBALS['saved_run']=$value; return true; }
$stored->meta=[]; $scan=['id'=>'test','scan_done'=>false,'cursor'=>0,'max'=>100];
hithean_ghtk_sync_scan($scan);
check($scan['cursor']===42 && $scan['scan_done'],'keyset scan passes exact IDs to WC then advances checkpoint');
$stored->meta=['_ghtk_ordercode'=>'S123.AB.456',thean_issue_site_fields()['shipper'][0]=>['ahamove']];
check(!hithean_ghtk_sync_eligible($stored),'explicit replacement carrier excludes stale GHTK label');
echo "PASS: $n total checks.\n";

// Mặc định tắt phải chặn cả đường gọi trực tiếp, không chỉ ẩn nút.
function wp_next_scheduled($hook) { return $GLOBALS['scheduled'] ?? false; }
function wp_schedule_event($time,$recurrence,$hook) { $GLOBALS['scheduled']=$time; }
function wp_clear_scheduled_hook($hook) { $GLOBALS['scheduled']=false; }
unset($GLOBALS['config']);
check(hithean_ghtk_sync_config()['enabled']===false,'fresh site defaults to disabled');
check(hithean_ghtk_sync_start(false)->get_error_code()==='disabled','disabled manual write stops before DB/plugin work');
$fake_run=[]; $updates=count($wpdb->updates);
hithean_ghtk_sync_tick();
check(count($wpdb->updates)===$updates,'disabled worker performs no shipment work');
$scheduled=123; hithean_ghtk_sync_schedule();
check($scheduled===false,'disabled configuration clears scheduled polling');
$fake_run=['state'=>'running','dry'=>false]; $scheduled=123; hithean_ghtk_sync_schedule();
check($scheduled===false,'stale live run does not restart polling while disabled');
$fake_run=['state'=>'running','dry'=>true]; hithean_ghtk_sync_schedule();
check($scheduled>time(),'explicit manual preview may run without enabling writes');
$fake_run=[]; $config=['enabled'=>true,'hour'=>6]; $scheduled=false; hithean_ghtk_sync_schedule();
check($scheduled>time(),'explicit opt in registers polling');
$peer=dirname(__DIR__,2).'/'.(basename(dirname(__DIR__))==='hithean-roneous-child-theme'?'theanmarket-wr-nitro-child-theme':'hithean-roneous-child-theme');
if (is_file($peer.'/custom-functions/integrations/ghtk-daily-sync.php')) {
    check(file_get_contents($peer.'/custom-functions/integrations/ghtk-daily-sync.php')===file_get_contents(__DIR__.'/../custom-functions/integrations/ghtk-daily-sync.php'),'shared implementation must stay byte identical');
}
echo "PASS: $n total checks including disabled defaults and shared source parity.\n";

function current_user_can($cap) { return $GLOBALS['allowed'] ?? false; }
function thean_can_change_any_status() { return $GLOBALS['allowed'] ?? false; }
$config=['enabled'=>false,'hour'=>6]; $allowed=false;
check(hithean_ghtk_sync_start(false,true)->get_error_code()==='forbidden','manual bulk requires status permission');
$fake_run=['state'=>'running','dry'=>false,'manual'=>true];$scheduled=false;hithean_ghtk_sync_schedule();
check($scheduled>time(),'manual live run is scheduled independently of daily opt in');
$stored=new WC_Order();$http=['code'=>200,'body'=>json_encode(response()),'headers'=>[]];$job=['id'=>1,'order_id'=>42,'attempts'=>0];
hithean_ghtk_sync_process($job,['dry'=>false,'manual'=>true]);
check(end($wpdb->updates)['state']==='synced','manual job may update while daily schedule is off');
check(hithean_ghtk_sync_config()['enabled']===false,'manual execution does not enable daily schedule');
check(isset($hooks['wp_ajax_hithean_ghtk_portal_bulk'],$hooks['thean_order_portal_bulk_tools']),'portal endpoint and button hooks are registered');
echo "PASS: $n total checks including manual bulk synchronization.\n";
