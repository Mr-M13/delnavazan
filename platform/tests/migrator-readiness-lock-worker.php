<?php
/**
 * Two-process migration lock race and bounded stale-lock failure fixture for ORP-DATA-001.
 *
 * Run only through platform/runtime/bin/run-migrator-readiness-runtime.sh. Each worker is a
 * separate WP-CLI process with its own database connection. Synthetic local data only.
 */
if(getenv('DZN_MIGRATOR_READINESS_RUNTIME')!=='authority'||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),array('local','development'),true)){fwrite(STDERR,"Migrator lock worker refused.\n");exit(1);}
// The runner invokes this fixture with --skip-plugins=delnavazan-platform so WordPress does not
// auto-run maybe_upgrade() before the query filter and two-process barrier are installed. Load the
// plugin bootstrap after that point to provide its schema constant and autoloader; plugins_loaded
// has already fired, so its registration hook does not execute an uncontrolled migration.
require_once dirname(__DIR__).'/delnavazan-platform.php';
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;

global $wpdb;$p=$wpdb->prefix.'dzn_';
$option='dzn_platform_schema_version';$lock='dzn_platform_migration_lock';$completedOption='dzn_platform_completed_migrations';
$mode=(string)getenv('DZN_MIGRATOR_READINESS_LOCK_MODE');
function dzn_mlw_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('Migrator lock worker failed: '.$message);}

if($mode==='prepare-race'||$mode==='prepare-stale'){
    $done=array_values(array_filter((array)get_option($completedOption,array()),static fn($id)=>$id!=='099_booking_waiting_list'));
    update_option($completedOption,$done,false);
    $wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
    update_option($option,'65',false);
    delete_option($lock);
    if($mode==='prepare-stale')update_option($lock,array('token'=>'stale-runner','at'=>time()-901),false);
    echo wp_json_encode(array('result'=>'prepared','mode'=>$mode))."\n";
    exit(0);
}

if($mode==='expire-active'){
    $held=get_option($lock,false);
    dzn_mlw_assert(is_array($held)&&($held['token']??'')!=='','an active migration lock row must exist to expire');
    $held['at']=time()-901;
    update_option($lock,$held,false);
    $after=get_option($lock,array());
    dzn_mlw_assert(is_array($after)&&($after['token']??'')===$held['token']&&(int)($after['at']??0)===(int)$held['at'],'lease-expiry fixture must preserve the active token while expiring the timestamp');
    echo wp_json_encode(array('result'=>'expired','token'=>$held['token']))."\n";
    exit(0);
}

if(in_array($mode,array('worker-race','worker-stale','worker-unremovable','worker-stolen-token'),true)){
    $wpdb->suppress_errors(true);
    $wpdb->last_error='';
    if($mode==='worker-unremovable'){
        $filter=static function(string $query):string{
            return (str_contains($query,'DELETE FROM')&&str_contains($query,'dzn_platform_migration_lock'))?'THIS IS NOT VALID SQL FOR THE MIGRATOR LOCK WORKER':$query;
        };
    }elseif($mode==='worker-stolen-token'){
        $tampered=false;
        $filter=static function(string $query)use(&$tampered):string{
            if(!$tampered&&str_contains($query,'booking_request_waiting_entries')){
                $tampered=true;
                global $wpdb;
                $stolen=maybe_serialize(array('token'=>'stolen-runner','at'=>time()));
                $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s",$stolen,'dzn_platform_migration_lock'));
            }
            return $query;
        };
    }else{
        $delayed=false;
        $signal=(string)getenv('DZN_MIGRATOR_LOCK_RACE_SIGNAL');
        $filter=static function(string $query)use(&$delayed,$signal):string{
            if(!$delayed&&str_contains($query,'booking_request_waiting_entries')){
                $delayed=true;
                if($signal!==''){@file_put_contents($signal,'delayed');}
                usleep(12000000);
            }
            return $query;
        };
    }
    add_filter('query',$filter,10,1);
    $started=microtime(true);$result='migrated';$error=null;
    try{Migrator::maybe_upgrade();}catch(Throwable$e){$result='failed';$error=$e->getMessage();}
    $elapsed=microtime(true)-$started;
    echo wp_json_encode(array('result'=>$result,'error'=>$error,'elapsed'=>round($elapsed,3),'schema'=>(string)get_option($option)),JSON_UNESCAPED_UNICODE)."\n";
    exit(0);
}

if($mode==='verify-stolen'){
    $done=(array)get_option($completedOption,array());
    $held=(array)get_option($lock,array());
    dzn_mlw_assert((string)get_option($option)==='65','a stolen lock token must fence schema option advancement');
    dzn_mlw_assert(!in_array('099_booking_waiting_list',$done,true),'a stolen lock token must fence completed-marker publication');
    dzn_mlw_assert(is_array($held)&&($held['token']??'')==='stolen-runner','fenced progress must preserve the foreign lock row instead of deleting it');
    delete_option($lock);
    echo "lock_progress_fence_verify=pass\n";
    exit(0);
}

if($mode==='verify-race'||$mode==='verify-unremovable'){
    $done=(array)get_option($completedOption,array());
    $hasTable=(string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.'booking_request_waiting_entries'))===$p.'booking_request_waiting_entries';
    $held=(array)get_option($lock,array());
    if($mode==='verify-race'){
        dzn_mlw_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'race winner must reach the current schema');
        dzn_mlw_assert(in_array('099_booking_waiting_list',$done,true),'race winner must record migration 099 waiting list');
        dzn_mlw_assert($hasTable,'race winner must create the waiting-list table');
        dzn_mlw_assert(!get_option($lock,false),'race winner must release the migration lock');
        echo "lock_race_verify=pass\n";
        exit(0);
    }
    dzn_mlw_assert((string)get_option($option)==='65','unremovable stale lock must not advance the schema option');
    dzn_mlw_assert(!in_array('099_booking_waiting_list',$done,true),'unremovable stale lock must not record the waiting-list marker');
    dzn_mlw_assert(!$hasTable,'unremovable stale lock must not run the waiting-list migration');
    dzn_mlw_assert(is_array($held)&&($held['token']??'')==='stale-runner','unremovable stale lock must preserve the stale lock value');
    echo "lock_unremovable_verify=pass\n";
    exit(0);
}

fwrite(STDERR,"Migrator lock worker mode refused: ".$mode."\n");
exit(1);
