<?php
/** Source guards for ORP-DATA-001 migration completion ordering, atomic locking and required wiring. */
$root=dirname(__DIR__);
$migrator=(string)file_get_contents($root.'/src/Core/Infrastructure/Migration/Migrator.php');
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$advance='update_option( self::OPTION, DZN_PLATFORM_SCHEMA_VERSION, false );';
$assert(substr_count($migrator,$advance)===1,'the schema option must advance exactly once, after every migration and verifier completes');
$advanceAt=strpos($migrator,$advance);
$after103=strpos($migrator,"\$done[]='103_notification_rule_engine'");
$assert($advanceAt!==false&&$after103!==false&&$after103<$advanceAt,'the schema option must advance only after migration 103 is recorded');
foreach(array('verify_canonical_attendance_correction_authority_schema','verify_remuneration_agreements_schema','verify_notification_rule_engine','verify_booking_allocation_schema','verify_confirmed_intro_cancellation_schema','verify_recording_decision_authority_schema','verify_direct_term_renewal_authority_schema','verify_direct_enrolment_authority_schema','verify_direct_term_activation_schema','verify_meet_conference_occurrence_binding','verify_post_intro_slot_conflict','verify_teacher_principal_role_backfill','verify_booking_waiting_list_schema')as$verifier){
    $call='self::'.$verifier.'();';
    $at=strpos($migrator,$call,$after103);
    $assert($at!==false&&$at<$advanceAt,'final verification must run before the schema option advances: '.$verifier);
}
// Atomic lock helpers: conditional insert, value-matched delete/release, bounded wait and lease refresh.
$assert(!str_contains($migrator,"if ( ! add_option( self::LOCK, array( 'token' => \$token, 'at' => time() ), '', 'no' ) ) { return; }"),'migration lock failure must never return silently');
$assert(!str_contains($migrator,'delete_option( self::LOCK )')&&!str_contains($migrator,'delete_option(self::LOCK)'),'migration lock must never be deleted by option name alone');
$assert(!str_contains($migrator,'add_option( self::LOCK'),'migration lock acquisition must use the atomic conditional insert helper');
$assert(str_contains($migrator,'LOCK_WAIT_SECONDS = 5')&&str_contains($migrator,'LOCK_TTL_SECONDS = 900'),'migration lock must declare bounded wait and lease TTL constants');
$assert(str_contains($migrator,'Migration lock unavailable; schema upgrade did not complete'),'migration lock contention must fail closed after a bounded wait');
foreach(array('invalidate_migration_lock_cache','migration_lock_value','read_migration_lock_raw','try_acquire_migration_lock','delete_migration_lock_if_raw','acquire_migration_lock','refresh_migration_lock','release_migration_lock','migration_session_lock_name','try_acquire_migration_session_lock','session_holds_migration_lock','release_migration_session_lock','assert_migration_lock_owned','record_completed_migration')as$helper){
    $assert(str_contains($migrator,'private static function '.$helper.'('),'migration lock helper missing: '.$helper);
}
$assert(str_contains($migrator,'SELECT GET_LOCK(%s, 0)')&&str_contains($migrator,'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()')&&str_contains($migrator,'SELECT RELEASE_LOCK(%s)'),'migration exclusion must use a database session advisory lock with active-session proof');
$assert(str_contains($migrator,"if ( ! self::session_holds_migration_lock() )")&&str_contains($migrator,'self::release_migration_session_lock();'),'migration lease refresh and failure cleanup must require/release session proof');
$assert(substr_count($migrator,'update_option(self::COMPLETED,$done,false)')===0&&substr_count($migrator,'record_completed_migration($token,$done)')>=60,'every completed-marker publication must pass through the lock-fenced helper');
$assert(str_contains($migrator,'self::assert_migration_lock_owned($token); update_option( self::OPTION, DZN_PLATFORM_SCHEMA_VERSION, false );'),'schema option advancement must be fenced by current lock ownership');
$assert(str_contains($migrator,'INSERT IGNORE INTO {$wpdb->options}')&&str_contains($migrator,'option_name = %s AND option_value = %s'),'lock acquisition and compare-and-delete must use database single-winner/value-matched SQL');
$assert(str_contains($migrator,'UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s'),'lock lease refresh must be ownership/value matched');
$assert(substr_count($migrator,'self::refresh_migration_lock($token);')>=60,'migration progress must refresh the lease for each migration step and final verification');
$assert(str_contains($migrator,'self::acquire_migration_lock( $token );')&&str_contains($migrator,'} finally { self::release_migration_lock( $token ); }'),'maybe_upgrade must acquire and finally compare-and-release the lock');
$acquire=$migrator;
$startAcquire=strpos($acquire,'private static function acquire_migration_lock(');
$endAcquire=strpos($acquire,'private static function refresh_migration_lock(',$startAcquire);
$acquireBody=substr($acquire,$startAcquire,$endAcquire-$startAcquire);
$assert(substr_count($acquireBody,'continue;')===0,'lock wait loop must not continue around the deadline or backoff');
$assert(str_contains($acquireBody,'$deadline')&&str_contains($acquireBody,'usleep('),'lock wait loop must always enforce its deadline and back off');
$assert(str_contains($migrator,"\$required[] = '093_teacher_principal_role_backfill';"),'migration 093 must be in the current-schema required ledger');
$verifyStart=strpos($migrator,'private static function verify_current_schema(): void {');
$verifyEnd=strpos($migrator,'private static function verify_portal_notification_buttons(): void {',$verifyStart);
$verify=substr($migrator,$verifyStart,$verifyEnd-$verifyStart);
foreach(array('verify_booking_allocation_schema();','verify_confirmed_intro_cancellation_schema();','verify_recording_decision_authority_schema();','verify_direct_term_renewal_authority_schema();','verify_direct_enrolment_authority_schema();','verify_direct_term_activation_schema();','verify_meet_conference_occurrence_binding();','verify_post_intro_slot_conflict();','verify_teacher_principal_role_backfill();','verify_booking_waiting_list_schema();','verify_remuneration_agreements_schema();')as$verifier){
    $assert(str_contains($verify,$verifier),'current-schema verification must invoke every dedicated verifier: '.$verifier);
}
$runner=$root.'/runtime/bin/run-migrator-readiness-runtime.sh';
$runnerSource=(string)file_get_contents($runner);
$assert(is_file($runner)&&str_contains($runnerSource,'migrator-readiness-runtime.php'),'the migration readiness runtime needs its disposable runner');
$assert(str_contains($runnerSource,'migrator-readiness-lock-worker.php')&&str_contains($runnerSource,'unremovable'),'the migration readiness runtime must execute the two-process lock race and bounded stale-lock failure proof');
$assert(str_contains($runnerSource,'expire-active')&&str_contains($runnerSource,'DZN_MIGRATOR_LOCK_RACE_SIGNAL')&&str_contains($runnerSource,'worker-stolen-token')&&str_contains($runnerSource,'verify-stolen'),'the migration readiness runtime must prove active-runner lease expiry exclusion and fenced progress publication');
$lockWorker=(string)file_get_contents($root.'/tests/migrator-readiness-lock-worker.php');
$assert(str_contains($lockWorker,'expire-active')&&str_contains($lockWorker,'worker-stolen-token')&&str_contains($lockWorker,'stolen-runner')&&str_contains($lockWorker,'verify-stolen'),'the lock worker fixture must support active-runner lease expiry and stolen-token fencing scenarios');
$assert(is_file($root.'/tests/migrator-readiness-runtime.php'),'the migration readiness runtime fixture is missing');
$assert(is_file($root.'/tests/migrator-readiness-lock-worker.php'),'the migration lock race worker fixture is missing');
$gate=(string)file_get_contents($root.'/../.github/workflows/pr-runtime-gate.yml');
$postIntro=substr($gate,strpos($gate,'  post-intro-runtime:'),strpos($gate,'  direct-term-runtime:')-strpos($gate,'  post-intro-runtime:'));
$assert(str_contains($postIntro,'run-migrator-readiness-runtime.sh'),'the migration readiness runtime must ride the required Post-intro runtime lifecycle job');
$assert(str_contains($gate,'php platform/tests/migrator-readiness-contract.php'),'the migration readiness contract must run in PHP source contracts');
echo "migrator-readiness-contract: pass\n";
