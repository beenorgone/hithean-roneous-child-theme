<?php
/** CLI-only installer harness: verify version publication and locks, without pretending to execute MySQL. */
if (PHP_SAPI !== 'cli') exit;
$case=$argv[1]??'';
if(!in_array($case,['complete','missing_column','missing_unique','busy'],true))exit(1);
$root=sys_get_temp_dir().'/hithean-stock-schema-'.getmypid();
mkdir($root.'/wp-admin/includes',0700,true);
file_put_contents($root.'/wp-admin/includes/upgrade.php','<?php // Installer dependency is stubbed in this harness.');
$GLOBALS['test_wp_root']=$root.'/';$GLOBALS['schema']='1';
require __DIR__.'/stock-notify.php';
function dbDelta($sql) { $GLOBALS['ddl']=$sql; }
function update_option($key,$value,...$args) { if($key==='hithean_stock_notify_schema')$GLOBALS['schema']=$value; }
$wpdb=new class($case) {
    public $prefix='test_', $last_error='', $released=false;
    function __construct(public $case) {}
    function prepare($sql,...$args) { return $sql; }
    function get_var($sql) { if(str_contains($sql,'GET_LOCK'))return $this->case!=='busy';$this->released=true;return 1; }
    function get_charset_collate(){return 'DEFAULT CHARACTER SET utf8mb4';}
    function get_col($sql){$fields=['id','product_id','channel','contact','state','attempts','updated_at','expires_at','checked_at','backup_revision','backup_state','backup_target','backup_attempts','backup_next_at','backup_error'];if($this->case==='missing_column')array_pop($fields);return $fields;}
    function get_results($sql){$keys=[];foreach(['product_id','channel','contact'] as $i=>$name)$keys[]=(object)['Non_unique'=>$this->case==='missing_unique'?1:0,'Seq_in_index'=>$i+1,'Column_name'=>$name];return $keys;}
};
try {
    hithean_stock_notify_install();
    if(($GLOBALS['schema']==='2')!==($case==='complete'))throw new RuntimeException('Schema version incorrectly published: '.$case);
    if($case==='busy'&&!empty($GLOBALS['ddl']))throw new RuntimeException('Busy schema lock must block DDL');
    if($case!=='busy'&&!$wpdb->released)throw new RuntimeException('Schema lock was not released');
    if(isset($GLOBALS['ddl'])&&(str_contains($GLOBALS['ddl'],'DROP ')||!str_contains($GLOBALS['ddl'],'backup_revision')))throw new RuntimeException('Migration must extend existing rows');
    echo "PASS: schema $case\n";
} finally {
    unlink($root.'/wp-admin/includes/upgrade.php');rmdir($root.'/wp-admin/includes');rmdir($root.'/wp-admin');rmdir($root);
}
