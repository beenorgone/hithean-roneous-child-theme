<?php
/** Regression: local-first backup must survive Google errors, old ACKs, state changes and destination changes. */
require __DIR__ . '/fixtures/stock-notify.php';
function ok($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function home_url($path='') { return 'https://example.test' . $path; }
function wp_json_encode($value) { return json_encode($value); }
function wp_safe_remote_post($url,$args) {
    $p=json_decode($args['body'],true); $GLOBALS['http'][]=$p;
    if (!empty($GLOBALS['race'])) { $GLOBALS['race']=false; $row=&$GLOBALS['wpdb']->rows[$p['local_id']]; $row['backup_revision']++; $row['backup_state']='pending'; $row['state']='sent'; }
    if (($GLOBALS['response_kind']??'ok')==='network') return new WP_Error('timeout');
    return ['code'=>200,'body'=>json_encode(['ok'=>true,'spreadsheet_id'=>$p['spreadsheet_id'],'tab'=>$p['tab'],'subscription_key'=>$p['subscription_key'],'backup_revision'=>($GLOBALS['response_kind']??'')==='wrong_revision' ? 0 : ($p['backup_revision']??0)])];
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_remote_retrieve_header($r,$key) { return ''; }
class BackupDB {
    public $prefix='wp_', $last_error='', $rows=[], $bindings=[], $queries=[], $lock=true, $releases=0;
    function prepare($sql,...$args) { $id=count($this->bindings); $this->bindings[$id]=$args; return $sql.' /*bind:'.$id.'*/'; }
    function args($sql) { preg_match('~/\*bind:(\d+)\*/~',$sql,$m); return $m ? $this->bindings[(int)$m[1]] : []; }
    function get_var($sql) {
        $this->queries[]=$sql;
        if(str_contains($sql,'GET_LOCK')) return $this->lock;
        if(str_contains($sql,'RELEASE_LOCK')) { $this->releases++; return 1; }
        $args=$this->args($sql);
        foreach($this->rows as $r) {
            if(str_contains($sql,"backup_state='pending'") && $r['backup_state']==='pending') return $r['id'];
            if(str_contains($sql,'backup_target<>') && $r['backup_target']!==$args[0] && $r['expires_at']>=gmdate('Y-m-d H:i:s')) return $r['id'];
            if(str_contains($sql,"WHERE state='waiting'") && $r['state']==='waiting') return $r['id'];
        }
        return null;
    }
    function query($sql) {
        $this->queries[]=$sql; $a=$this->args($sql);
        if(str_contains($sql,'INSERT INTO')) {
            [$product,$channel,$contact,$now,$expiry]=$a;
            foreach($this->rows as &$r) if($r['product_id']===$product&&$r['channel']===$channel&&$r['contact']===$contact) { $r['backup_revision']++; $r['backup_state']='pending'; $r['backup_next_at']='2000-01-01 00:00:00'; $r['backup_attempts']=0; $r['state']='waiting'; return 1; }
            $id=count($this->rows)+1; $this->rows[$id]=fixture_row($id); $this->rows[$id]['contact']=$contact; $this->rows[$id]['channel']=$channel; return 1;
        }
        if(str_contains($sql,'DELETE FROM')) { foreach($this->rows as $id=>$r) if($r['expires_at']<$a[0]) unset($this->rows[$id]); return 1; }
        if(str_contains($sql,'SET backup_target=')) {
            $changed=0;
            foreach($this->rows as &$r) if($r['backup_target']!==$a[0]&&$r['expires_at']>=$a[3]&&$changed<100) { $r['backup_target']=$a[0]; $r['backup_state']='pending'; $r['backup_attempts']=0; $r['backup_next_at']=$a[1]; $changed++; }
            return $changed;
        }
        if(str_contains($sql,'SET backup_revision=')) { $r=&$this->rows[$a[1]]; $r['backup_revision']++; $r['backup_state']='pending'; $r['backup_next_at']=$a[0]; $r['backup_attempts']=0; return 1; }
        if(str_contains($sql,'AND backup_revision=')) {
            [$next,$id,$revision,$target]=$a; $r=&$this->rows[$id];
            if($r['backup_revision']!==$revision||$r['backup_target']!==$target) return 0;
            $r['backup_state']=str_contains($sql,"SET backup_state='synced'")?'synced':'pending';
            $r['backup_attempts']=$r['backup_state']==='synced'?0:$r['backup_attempts']+1; $r['backup_next_at']=$next; return 1;
        }
        throw new RuntimeException('Unexpected query: '.$sql);
    }
    function get_results($sql) {
        $this->queries[]=$sql; $a=$this->args($sql); $rows=[];
        foreach($this->rows as $r) {
            if(str_contains($sql,"backup_state='pending'")) {
                if($r['backup_state']==='pending'&&$r['backup_next_at']<=$a[0]&&$r['expires_at']>=$a[1]&&$r['backup_target']===$a[2]) $rows[]=$r;
            } elseif($r['state']==='waiting') $rows[]=$r;
        }
        usort($rows,fn($x,$y)=>[$x['backup_next_at'],$x['id']]<=>[$y['backup_next_at'],$y['id']]);
        return array_map(fn($r)=>(object)$r,array_slice($rows,0,str_contains($sql,'LIMIT 5')&&!str_contains($sql,'LIMIT 50')?5:50));
    }
    function update($table,$values,$where) { $this->rows[$where['id']]=array_merge($this->rows[$where['id']],$values); return 1; }
}
function fixture_row($id) { return ['id'=>$id,'product_id'=>7,'channel'=>'email','contact'=>'user'.$id.'@example.com','state'=>'waiting','attempts'=>0,'updated_at'=>gmdate('Y-m-d H:i:s'),'expires_at'=>gmdate('Y-m-d H:i:s',time()+86400),'checked_at'=>'2000-01-01 00:00:00','backup_revision'=>1,'backup_state'=>'pending','backup_target'=>'','backup_attempts'=>0,'backup_next_at'=>'2000-01-01 00:00:00','backup_error'=>'']; }
$GLOBALS['storage']=['mode'=>'database_sheets','sheet_url'=>'https://docs.google.com/spreadsheets/d/abcdefghijklmnopqrstuv/edit','tab'=>'Báo hàng','endpoint'=>'https://script.google.com/macros/s/abcdefghijklmnop/exec','secret'=>str_repeat('s',32),'backup_generation'=>'run-one'];
$p=new WC_Product(); $GLOBALS['products'][7]=$p; $wpdb=new BackupDB();
$_REQUEST=['product_id'=>7]; $_SERVER['REQUEST_METHOD']='POST'; $_POST=['contact'=>'user1@example.com','consent'=>'on'];
try { hithean_stock_notify_ajax(); } catch(StockJson $e) { ok($e->status===200,'Local signup succeeds'); }
ok(count($wpdb->rows)===1&&empty($GLOBALS['http']),'Signup is durable locally before any Google request');
$GLOBALS['response_kind']='network'; hithean_stock_notify_backup_tick();
ok($wpdb->rows[1]['backup_state']==='pending'&&$wpdb->rows[1]['backup_attempts']===1&&count($wpdb->rows)===1,'Timeout retains original signup and retry state');
ok($wpdb->rows[1]['backup_next_at']>gmdate('Y-m-d H:i:s'),'Retry uses backoff');
$GLOBALS['response_kind']='ok'; $wpdb->rows[1]['backup_next_at']='2000-01-01 00:00:00'; hithean_stock_notify_backup_tick();
ok($wpdb->rows[1]['backup_state']==='synced','Only matching acknowledgement marks synced');
$p->stock=true; hithean_stock_notify_tick();
ok($wpdb->rows[1]['state']==='sent'&&$wpdb->rows[1]['backup_state']==='pending','Customer notification marks its new state for backup');
hithean_stock_notify_backup_tick(); ok(end($GLOBALS['http'])['local_state']==='sent','Backup mirrors actual notification state');
hithean_stock_notify_backup_dirty(1); $GLOBALS['race']=true; hithean_stock_notify_backup_tick();
ok($wpdb->rows[1]['backup_state']==='pending','An old acknowledgement cannot swallow a concurrent local edit');
hithean_stock_notify_backup_tick(); ok($wpdb->rows[1]['backup_state']==='synced','Updated revision is retried');
$GLOBALS['storage']['tab']='Backup mới'; hithean_stock_notify_backup_tick();
ok($wpdb->rows[1]['backup_target']===hithean_stock_notify_backup_target(hithean_stock_notify_storage())&&end($GLOBALS['http'])['tab']==='Backup mới','Changing destination requeues existing contacts');
$GLOBALS['storage']['backup_generation']='run-two'; hithean_stock_notify_backup_tick(); ok(end($GLOBALS['http'])['backup_generation']==='run-two','Manual rebackup uses a new run');
hithean_stock_notify_backup_dirty(1); $GLOBALS['response_kind']='wrong_revision'; hithean_stock_notify_backup_tick();
ok($wpdb->rows[1]['backup_state']==='pending','Wrong revision acknowledgement remains pending');
$GLOBALS['response_kind']='ok'; $GLOBALS['storage']['endpoint']=''; $calls=count($GLOBALS['http']); hithean_stock_notify_backup_tick();
ok(count($GLOBALS['http'])===$calls&&count($wpdb->rows)===1,'Incomplete connection preserves rows and never sends');
$GLOBALS['storage']['endpoint']='https://script.google.com/macros/s/abcdefghijklmnop/exec';
$wpdb->lock=false; hithean_stock_notify_backup_tick(); ok(count($GLOBALS['http'])===$calls,'Busy lock prevents overlapping backups'); $wpdb->lock=true;
$GLOBALS['storage']['mode']='sheets'; $queries=count($wpdb->queries); hithean_stock_notify_backup_tick();
ok(count($wpdb->queries)===$queries,'Direct Sheets still never touches local rows');
$GLOBALS['storage']['mode']='database_sheets'; $wpdb=new BackupDB(); for($i=1;$i<=120;$i++)$wpdb->rows[$i]=fixture_row($i); $GLOBALS['http']=[];
hithean_stock_notify_backup_tick();
ok(count(array_filter($wpdb->rows,fn($r)=>$r['backup_target']!==''))===100&&count($GLOBALS['http'])===5,'Seed 100 rows and send at most five per job');
$wpdb->rows[121]=fixture_row(121);$wpdb->rows[121]['expires_at']='2000-01-01 00:00:00';hithean_stock_notify_backup_tick();
ok($wpdb->rows[121]['backup_target']==='','Expired contacts are excluded from backup');
ok(hithean_stock_notify_backup_retry_delay(20)===DAY_IN_SECONDS,'Retry delay caps at one day');
ok($wpdb->releases===2,'Worker always releases its advisory lock');
echo "PASS: durable backup, local-first success, bounded seeding, backoff, revisions, destination changes and mode isolation\n";
