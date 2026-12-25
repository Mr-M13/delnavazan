<?php
/** Source guards for ORP-DATA-001 migration completion ordering, lock behavior and required wiring. */
$root=dirname(__DIR__);
$migrator=(string)file_get_contents($root.'/src/Core/Infrastructure/Migration/Migrator.php');
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$advance='update_option( self::OPTION, DZN_PLATFORM_SCHEMA_VERSION, false );';
$assert(substr_count($migrator,$advance)===1,'the schema option must advance exactly once, after every migration and verifier completes');
$advanceAt=strpos($migrator,$advance);
$after103=strpos($migrator,"\$done[]='103_notification_rule_engine'");
$assert($advanceAt!==false&&$after103!==false&&$after103<$advanceAt,'the schema option must advance only after migration 103 is recorded');
foreach(array('verify_notification_rule_engine','verify_booking_allocation_schema','verify_confirmed_intro_cancellation_schema','verify_recording_decision_authority_schema','verify_direct_term_renewal_authority_schema','verify_direct_enrolment_authority_schema','verify_direct_term_activation_schema','verify_meet_conference_occurrence_binding','verify_post_intro_slot_conflict','verify_teacher_principal_role_backfill','verify_booking_waiting_list_schema')as$verifier){
    $call='self::'.$verifier.'();';
    $at=strpos($migrator,$call,$after103);
    $assert($at!==false&&$at<$advanceAt,'final verification must run before the schema option advances: '.$verifier);
}
$assert(!str_contains($migrator,"if ( ! add_option( self::LOCK, array( 'token' => \$token, 'at' => time() ), '', 'no' ) ) { return; }"),'migration lock failure must never return silently');
$assert(str_contains($migrator,'LOCK_WAIT_SECONDS = 5')&&str_contains($migrator,'Migration lock unavailable; schema upgrade did not complete'),'migration lock contention must fail closed after a bounded wait');
$assert(str_contains($migrator,"\$required[] = '093_teacher_principal_role_backfill';"),'migration 093 must be in the current-schema required ledger');
$verifyStart=strpos($migrator,'private static function verify_current_schema(): void {');
$verifyEnd=strpos($migrator,'private static function verify_portal_notification_buttons(): void {',$verifyStart);
$verify=substr($migrator,$verifyStart,$verifyEnd-$verifyStart);
foreach(array('verify_booking_allocation_schema();','verify_confirmed_intro_cancellation_schema();','verify_recording_decision_authority_schema();','verify_direct_term_renewal_authority_schema();','verify_direct_enrolment_authority_schema();','verify_direct_term_activation_schema();','verify_meet_conference_occurrence_binding();','verify_post_intro_slot_conflict();','verify_teacher_principal_role_backfill();','verify_booking_waiting_list_schema();')as$verifier){
    $assert(str_contains($verify,$verifier),'current-schema verification must invoke every dedicated verifier: '.$verifier);
}
$runner=$root.'/runtime/bin/run-migrator-readiness-runtime.sh';
$assert(is_file($runner)&&str_contains((string)file_get_contents($runner),'migrator-readiness-runtime.php'),'the migration readiness runtime needs its disposable runner');
$assert(is_file($root.'/tests/migrator-readiness-runtime.php'),'the migration readiness runtime fixture is missing');
$gate=(string)file_get_contents($root.'/../.github/workflows/pr-runtime-gate.yml');
$postIntro=substr($gate,strpos($gate,'  post-intro-runtime:'),strpos($gate,'  direct-term-runtime:')-strpos($gate,'  post-intro-runtime:'));
$assert(str_contains($postIntro,'run-migrator-readiness-runtime.sh'),'the migration readiness runtime must ride the required Post-intro runtime lifecycle job');
$assert(str_contains($gate,'php platform/tests/migrator-readiness-contract.php'),'the migration readiness contract must run in PHP source contracts');
echo "migrator-readiness-contract: pass\n";
