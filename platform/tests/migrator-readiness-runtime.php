<?php
/**
 * Disposable WordPress/MariaDB proof for ORP-DATA-001 migration readiness and recovery.
 *
 * Synthetic local data only. It deliberately induces late migration/verifier failures,
 * lock contention and damaged fast-path storage, then proves the schema option never advances
 * before every migration and verifier has completed and that a fresh request converges.
 */
if(getenv('DZN_MIGRATOR_READINESS_RUNTIME')!=='authority'||!defined('WP_CLI')||!WP_CLI||!in_array(wp_get_environment_type(),array('local','development'),true)){fwrite(STDERR,"Migrator readiness runtime refused.\n");exit(1);}
use Delnavazan\Platform\Core\Infrastructure\Migration\Migrator;

global $wpdb;$p=$wpdb->prefix.'dzn_';
function dzn_mr_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('Migrator readiness runtime failed: '.$message);}
function dzn_mr_rejected(callable $call,string $expected,string $message):Throwable{
    $caught=null;try{$call();}catch(Throwable$e){$caught=$e;}
    dzn_mr_assert($caught instanceof RuntimeException,$message.' was accepted');
    dzn_mr_assert(str_contains($caught->getMessage(),$expected),$message.' rejected with an unexpected error: '.$caught->getMessage());
    return $caught;
}
wp_set_current_user(1);
$option='dzn_platform_schema_version';$lock='dzn_platform_migration_lock';$completedOption='dzn_platform_completed_migrations';
$markers=static fn():array=>(array)get_option($completedOption,array());
$setMarkers=static function(array $markers) use($completedOption):void{update_option($completedOption,array_values(array_unique($markers)),false);};
$removeMarker=static function(string $marker) use($markers,$setMarkers):void{$setMarkers(array_values(array_filter($markers(),static fn($id)=>$id!==$marker)));};
$hasTable=static function(string $table) use($wpdb,$p):bool{return (string)$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$p.$table))===$p.$table;};
$verifyCurrent=static function():void{$method=new ReflectionMethod(Migrator::class,'verify_current_schema');$method->setAccessible(true);$method->invoke(null);};
$failFilter=null;
$injectFailure=static function(string $needle,int $occurrence=1) use(&$failFilter):void{
    $seen=0;
    $failFilter=static function(string $query) use($needle,$occurrence,&$seen):string{
        if(!str_contains($query,$needle))return $query;
        $seen++;
        if($occurrence===0||$seen===$occurrence)return 'THIS IS NOT VALID SQL FOR THE MIGRATOR READINESS FIXTURE';
        return $query;
    };
    add_filter('query',$failFilter,10,1);
};
$clearFailure=static function() use(&$failFilter):void{if($failFilter!==null){remove_filter('query',$failFilter,10);$failFilter=null;}};

dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'fresh install must be at the current schema option');
dzn_mr_assert($hasTable('booking_request_waiting_entries'),'fresh install must contain the waiting-list table');
$verifyCurrent();
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'repeat migration must retain the current schema option');
$baselineMarkers=$markers();
dzn_mr_assert(in_array('093_teacher_principal_role_backfill',$baselineMarkers,true),'fresh install must record migration 093');
dzn_mr_assert(in_array('099_booking_waiting_list',$baselineMarkers,true),'fresh install must record migration 099 waiting list');
dzn_mr_assert(!get_option($lock,false),'no migration lock may remain after a completed run');

// 0. Lock ownership helpers: compare-and-delete preserves another token, and an ownership-checked
//    refresh updates the lease timestamp without changing the token.
update_option($lock,array('token'=>'foreign-token','at'=>time()-30),false);
$releaseLock=new ReflectionMethod(Migrator::class,'release_migration_lock');$releaseLock->setAccessible(true);$releaseLock->invoke(null,'own-token');
$held=get_option($lock,array());
dzn_mr_assert(is_array($held)&&($held['token']??'')==='foreign-token','compare-and-delete must preserve a lock owned by another token');
$refreshLock=new ReflectionMethod(Migrator::class,'refresh_migration_lock');$refreshLock->setAccessible(true);
dzn_mr_rejected(fn()=>$refreshLock->invoke(null,'foreign-token'),'Migration lock unavailable; schema upgrade did not complete','lock lease refresh without the session advisory lock must fail closed');
$sessionNameMethod=new ReflectionMethod(Migrator::class,'migration_session_lock_name');$sessionNameMethod->setAccessible(true);
$sessionName=(string)$sessionNameMethod->invoke(null);
dzn_mr_assert((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$sessionName))==='1','session advisory lock must be acquirable for the lease helper fixture');
$refreshLock->invoke(null,'foreign-token');
$held=get_option($lock,array());
dzn_mr_assert(is_array($held)&&($held['token']??'')==='foreign-token'&&(int)($held['at']??0)>=time()-1,'lock lease refresh must preserve the token and update its timestamp');
dzn_mr_assert((string)$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$sessionName))==='1','session advisory lock must release after the lease helper fixture');
delete_option($lock);
dzn_mr_assert(!get_option($lock,false),'lock helper fixture cleanup must remove the lock option');

// 1. A late failure during 099_booking_waiting_list must not advance the schema option, and a
//    fresh request must resume from the recorded ledger without rerunning earlier migrations.
$lateMarkers=array('099_booking_waiting_list','099_post_intro_recovery_diagnostics','100_portal_notification_buttons','101_configuration_centre','102_meet_recording_retention','103_notification_rule_engine','104_canonical_attendance_correction_authority','105_remuneration_agreements','106_statement_lifecycle_authority');
$remaining=array_values(array_filter($markers(),static fn($id)=>!in_array($id,$lateMarkers,true)));
$setMarkers($remaining);
$wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
update_option($option,'65',false);
$wpdb->suppress_errors(true);
$injectFailure('booking_request_waiting_entries',0);
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Waiting list migration failed','late waiting-list migration failure');
$wpdb->suppress_errors(false);
$clearFailure();
dzn_mr_assert((string)get_option($option)==='65','a failed late migration must not advance the schema option');
dzn_mr_assert(!in_array('099_booking_waiting_list',$markers(),true),'a failed migration must not record its completion marker');
foreach($lateMarkers as $marker)dzn_mr_assert(!in_array($marker,$markers(),true),'late markers must remain absent after the failed pass: '.$marker);
dzn_mr_assert(!get_option($lock,false),'a failed migration must release its own lock');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'resumed migration must reach the current schema option');
foreach($lateMarkers as $marker)dzn_mr_assert(in_array($marker,$markers(),true),'resumed migration must record late marker: '.$marker);
dzn_mr_assert($hasTable('booking_request_waiting_entries'),'resumed migration must create the waiting-list table');
dzn_mr_assert(!get_option($lock,false),'completed resumed migration must release its lock');

// 2. Verifier-before-marker: 096 direct-term activation verifier failure must leave option/marker unset.
$removeMarker('096_direct_term_activation');
$wpdb->query("DROP TABLE IF EXISTS {$p}direct_term_activation_jobs");
update_option($option,'65',false);
$wpdb->suppress_errors(true);
$injectFailure("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$p."direct_term_activation_jobs'");
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Migration verification failed: missing direct_term_activation_jobs','direct-term activation verifier failure');
$wpdb->suppress_errors(false);
$clearFailure();
dzn_mr_assert((string)get_option($option)==='65'&&!in_array('096_direct_term_activation',$markers(),true),'096 verifier failure must not advance option or marker');
dzn_mr_assert(!get_option($lock,false),'096 verifier failure must release its lock');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&in_array('096_direct_term_activation',$markers(),true)&&$hasTable('direct_term_activation_jobs'),'096 retry must converge and verify');

// 3. Verifier-before-marker: 093 role backfill verifier failure must not record 093 or advance.
$removeMarker('093_teacher_principal_role_backfill');
update_option($option,'65',false);
$wpdb->suppress_errors(true);
$injectFailure('SELECT DISTINCT l.wordpress_user_id',2);
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Teacher principal role backfill verification read failed','teacher principal role backfill verifier failure');
$wpdb->suppress_errors(false);
$clearFailure();
dzn_mr_assert((string)get_option($option)==='65'&&!in_array('093_teacher_principal_role_backfill',$markers(),true),'093 verifier failure must not advance option or marker');
dzn_mr_assert(!get_option($lock,false),'093 verifier failure must release its lock');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&in_array('093_teacher_principal_role_backfill',$markers(),true),'093 retry must converge and verify');

// 4. Verifier-before-marker: 041 schema-40 projection verifier failure must not record 041 or advance.
update_option($option,'40',false);
$wpdb->suppress_errors(true);
$injectFailure('SELECT COUNT(*) FROM '.$p.'teacher_principal_links l INNER JOIN');
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Migration verification failed: Teacher principal projection','041 projection verifier failure');
$wpdb->suppress_errors(false);
$clearFailure();
dzn_mr_assert((string)get_option($option)==='40','041 verifier failure must not advance the schema option');
dzn_mr_assert(!in_array('041_teacher_principal_projection_repair',$markers(),true),'041 verifier failure must not record its marker');
dzn_mr_assert(!get_option($lock,false),'041 verifier failure must release its lock');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'041 retry must reach the current schema option');
dzn_mr_assert(in_array('041_teacher_principal_projection_repair',$markers(),true),'041 retry must record its projection repair marker');

// 5. Verifier-before-marker: 099 waiting-list verifier failure must leave option/marker unset.
$removeMarker('099_booking_waiting_list');
$wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
update_option($option,'65',false);
$wpdb->suppress_errors(true);
$injectFailure("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='".$p."booking_request_waiting_entries'");
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Migration verification failed: missing booking_request_waiting_entries','waiting-list verifier failure');
$wpdb->suppress_errors(false);
$clearFailure();
dzn_mr_assert((string)get_option($option)==='65'&&!in_array('099_booking_waiting_list',$markers(),true),'099 verifier failure must not advance option or marker');
dzn_mr_assert(!get_option($lock,false),'099 verifier failure must release its lock');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&$hasTable('booking_request_waiting_entries')&&in_array('099_booking_waiting_list',$markers(),true),'099 verifier retry must converge and verify');

// 6. Fresh-request fast path with option 66 must fail closed on damaged storage, then a missing
//    marker must let the request repair the storage and record the marker before advancing.
$wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
$wpdb->suppress_errors(true);
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Migration verification failed','fast-path damaged waiting-list storage');
$wpdb->suppress_errors(false);
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&!$hasTable('booking_request_waiting_entries'),'damaged fast-path storage must be rejected without mutating option or table');
dzn_mr_assert(!get_option($lock,false),'fast-path rejection must not leave a lock');
$removeMarker('099_booking_waiting_list');
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert($hasTable('booking_request_waiting_entries')&&in_array('099_booking_waiting_list',$markers(),true),'missing marker must drive repair of damaged storage');
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'repaired schema must remain at current option');

// 7. Concurrent lock contention must wait boundedly and fail closed without deleting the other
//    runner's lock; a stale lock must be reclaimed and let a fresh request converge.
$removeMarker('099_booking_waiting_list');
$wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
update_option($option,'65',false);
$otherLock=array('token'=>'other-runner','at'=>time());
update_option($lock,$otherLock,false);
$started=microtime(true);
$wpdb->suppress_errors(true);
dzn_mr_rejected(fn()=>Migrator::maybe_upgrade(),'Migration lock unavailable; schema upgrade did not complete','concurrent migration lock contention');
$wpdb->suppress_errors(false);
$elapsed=microtime(true)-$started;
dzn_mr_assert($elapsed>=4.0&&$elapsed<20.0,'lock contention must wait within the bounded window, elapsed='.round($elapsed,2));
dzn_mr_assert((string)get_option($option)==='65'&&!in_array('099_booking_waiting_list',$markers(),true),'lock contention must not advance option or marker');
$held=get_option($lock,array());
dzn_mr_assert(is_array($held)&&($held['token']??'')==='other-runner','a waiting request must not delete the active runner lock');
delete_option($lock);
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&$hasTable('booking_request_waiting_entries'),'migration after lock release must converge');
dzn_mr_assert(!get_option($lock,false),'completed migration after contention must release its lock');
$removeMarker('099_booking_waiting_list');
$wpdb->query("DROP TABLE IF EXISTS {$p}booking_request_waiting_entries");
update_option($option,'65',false);
update_option($lock,array('token'=>'stale-runner','at'=>time()-901),false);
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION&&$hasTable('booking_request_waiting_entries')&&in_array('099_booking_waiting_list',$markers(),true),'stale lock must be reclaimed and migration converge');
dzn_mr_assert(!get_option($lock,false),'stale lock must be removed after completion');

// 8. Repeat migration remains idempotent and preserves the complete ledger.
$finalMarkers=$markers();
Migrator::maybe_upgrade();
$verifyCurrent();
dzn_mr_assert($markers()===$finalMarkers,'repeat migration must not alter the completed ledger');
dzn_mr_assert((string)get_option($option)===(string)DZN_PLATFORM_SCHEMA_VERSION,'repeat migration must retain the current schema option');

echo "migrator_option_after_all_migrations=pass\nlate_failure_retry=pass\nverifier_before_marker=pass cases=4\nfast_path_fail_closed=pass\nlock_ownership_helpers=pass\nlock_contention_fail_closed=pass\nstale_lock_recovery=pass\nMigrator readiness runtime passed\n";
