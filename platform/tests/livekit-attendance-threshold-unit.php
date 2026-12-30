<?php
/**
 * Pure locked-policy proof for the LiveKit attendance adapter.
 *
 * The adapter does not own a second attendance rule: these assertions exercise the same
 * `CanonicalAttendanceRule` Phase P uses, including the exact 1200/1199 boundary.
 */
require_once dirname(__DIR__).'/src/Core/Application/CanonicalAttendanceValidator.php';
require_once dirname(__DIR__).'/src/Core/Application/CanonicalAttendanceRule.php';

use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;

function dzn_lk_threshold_assert(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function dzn_lk_threshold_interval(string $join,?string $leave):array{return array('join_at_utc'=>$join,'leave_at_utc'=>$leave);}
function dzn_lk_threshold_assess(array $teacher,array $student,string $start='2026-10-31 10:00:00',string $end='2026-10-31 10:05:00'):array{
    return CanonicalAttendanceRule::assess($teacher,$student,$start,$end);
}

$t=static fn(string $join,?string $leave)=>dzn_lk_threshold_interval($join,$leave);

// Exactly 1200 seconds passes; 1199 does not.
$exact=dzn_lk_threshold_assess(array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($exact['seconds']===1200,'exactly 1200 seconds must measure 1200');
dzn_lk_threshold_assert($exact['eligible']===true,'exactly 1200 seconds must pass');
$below=dzn_lk_threshold_assess(array($t('2026-10-31 10:00:00','2026-10-31 10:19:59')),array($t('2026-10-31 10:00:00','2026-10-31 10:19:59')));
dzn_lk_threshold_assert($below['seconds']===1199,'1199 seconds must measure 1199');
dzn_lk_threshold_assert($below['eligible']===false,'1199 seconds must fail');

// Time before the scheduled start contributes zero.
$preStart=dzn_lk_threshold_assess(array($t('2026-10-31 09:50:00','2026-10-31 10:10:00')),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($preStart['seconds']===600,'an early arrival contributes only the shared minutes (600)');
$fullyBefore=dzn_lk_threshold_assess(array($t('2026-10-31 09:00:00','2026-10-31 10:00:00')),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($fullyBefore['seconds']===0,'an interval ending at the start must contribute zero');

// The v2 window ends exactly at scheduled end + 3600 seconds and is exclusive.
$grace=dzn_lk_threshold_assess(array($t('2026-10-31 11:04:59','2026-10-31 11:20:00')),array($t('2026-10-31 11:04:59','2026-10-31 11:20:00')));
dzn_lk_threshold_assert($grace['seconds']===1,'only the single second before the grace boundary may count');
$afterGrace=dzn_lk_threshold_assess(array($t('2026-10-31 11:05:00','2026-10-31 11:20:00')),array($t('2026-10-31 11:05:00','2026-10-31 11:20:00')));
dzn_lk_threshold_assert($afterGrace['seconds']===0,'the grace boundary is exclusive');

// Separate participant totals cannot substitute for simultaneous overlap.
$totals=dzn_lk_threshold_assess(array($t('2026-10-31 10:00:00','2026-10-31 10:10:00')),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($totals['seconds']===600,'individual totals must never substitute for overlap');

// A disconnected gap contributes zero.
$gap=dzn_lk_threshold_assess(
    array($t('2026-10-31 10:00:00','2026-10-31 10:05:00'),$t('2026-10-31 10:10:00','2026-10-31 10:15:00')),
    array($t('2026-10-31 10:00:00','2026-10-31 10:15:00'))
);
dzn_lk_threshold_assert($gap['seconds']===600,'a disconnected gap must not count');

// Reconnects and duplicate devices are unioned, never double-counted.
$reconnect=dzn_lk_threshold_assess(
    array($t('2026-10-31 10:00:00','2026-10-31 10:10:00'),$t('2026-10-31 10:05:00','2026-10-31 10:20:00')),
    array($t('2026-10-31 10:00:00','2026-10-31 10:20:00'))
);
dzn_lk_threshold_assert($reconnect['seconds']===1200,'overlapping reconnect intervals must be unioned to 1200');
$duplicate=dzn_lk_threshold_assess(
    array($t('2026-10-31 10:00:00','2026-10-31 10:20:00'),$t('2026-10-31 10:00:00','2026-10-31 10:20:00')),
    array($t('2026-10-31 10:00:00','2026-10-31 10:20:00'))
);
dzn_lk_threshold_assert($duplicate['seconds']===1200,'duplicate overlapping intervals must not double-count');

// Missing leave never qualifies, and the reason is reported for review.
$open=dzn_lk_threshold_assess(array($t('2026-10-31 10:00:00',null)),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($open['seconds']===0,'an open interval must never qualify');
dzn_lk_threshold_assert(in_array(CanonicalAttendanceRule::EXCLUDED_OPEN_INTERVAL,array_column($open['excluded'],'reason'),true),'an open interval must be reported as excluded');

// An impossible interval is refused rather than repaired.
$impossible=dzn_lk_threshold_assess(array($t('2026-10-31 10:10:00','2026-10-31 10:05:00')),array($t('2026-10-31 10:00:00','2026-10-31 10:20:00')));
dzn_lk_threshold_assert($impossible['seconds']===0,'an impossible interval must not qualify');
dzn_lk_threshold_assert(in_array(CanonicalAttendanceRule::EXCLUDED_IMPOSSIBLE_INTERVAL,array_column($impossible['excluded'],'reason'),true),'an impossible interval must be reported');

// The rule identity is locked (v3 presence policy).
dzn_lk_threshold_assert(CanonicalAttendanceRule::THRESHOLD_SECONDS===1200,'the locked threshold must remain 1200');
dzn_lk_threshold_assert(CanonicalAttendanceRule::PRE_GRACE_SECONDS===1800,'pre-start grace must remain 30 minutes');
dzn_lk_threshold_assert(CanonicalAttendanceRule::POST_GRACE_SECONDS===1800,'post-end grace must remain 30 minutes');
dzn_lk_threshold_assert(CanonicalAttendanceRule::MIN_PARTICIPANTS===2,'two participants must remain the presence minimum');

// Verified provider scope grouping: immutable per-event provenance is not the conference scope.
$scopeA='s'.str_repeat('a',63);
$scopeB='s'.str_repeat('b',63);
$livekitRow=static function(string $account,?string $scope,string $join='2026-10-31 10:00:00',string $leave='2026-10-31 10:20:00') use($scopeA):object{
    return (object)array(
        'id'=>1,'evidence_kind'=>'provider_interval','provider_code'=>'livekit',
        'provider_account_digest'=>hash('sha256',$account),
        'provider_session_digest'=>$scope,
        'provenance_digest'=>hash('sha256','livekit-interval:room:'.$account.':'.$scope),
        'join_at_utc'=>$join,'leave_at_utc'=>$leave,
    );
};
$sameRoom=CanonicalAttendanceRule::assessScopedPresence(array($livekitRow('teacher',$scopeA),$livekitRow('student',$scopeA)),'2026-10-31 10:00:00','2026-10-31 10:05:00');
dzn_lk_threshold_assert($sameRoom['eligible']===true&&$sameRoom['seconds']===1200,'two distinct connections in one verified room instance must qualify');
$separateRooms=CanonicalAttendanceRule::assessScopedPresence(array($livekitRow('teacher',$scopeA),$livekitRow('student',$scopeB)),'2026-10-31 10:00:00','2026-10-31 10:05:00');
dzn_lk_threshold_assert($separateRooms['eligible']===false&&$separateRooms['seconds']===0,'solo attendees in separate room instances must not qualify');
dzn_lk_threshold_assert(in_array('participants_below_two',$separateRooms['anomalies'],true),'separate scope singles must raise participants_below_two');
$unscopedLivekit=CanonicalAttendanceRule::assessScopedPresence(array($livekitRow('teacher',null),$livekitRow('student',null)),'2026-10-31 10:00:00','2026-10-31 10:05:00');
dzn_lk_threshold_assert($unscopedLivekit['eligible']===false&&in_array('provider_conference_unverified',$unscopedLivekit['anomalies'],true),'unverified room-instance evidence must route to review');
$meetScope=hash('sha256','google-meet-conference:record-1');
$meetRow=static function(string $account,string $session,string $provenance):object{
    return (object)array(
        'id'=>1,'evidence_kind'=>'provider_interval','provider_code'=>'google_meet',
        'provider_account_digest'=>hash('sha256',$account),
        'provider_session_digest'=>$session,'provenance_digest'=>$provenance,
        'join_at_utc'=>'2026-10-31 10:00:00','leave_at_utc'=>'2026-10-31 10:20:00',
    );
};
$explicitMeetScope='s'.str_repeat('c',63);
$sharedMeetProvenance=hash('sha256','shared-meet-provenance');
dzn_lk_threshold_assert(CanonicalAttendanceRule::providerScope($meetRow('t',$explicitMeetScope,$sharedMeetProvenance))==='google_meet:'.substr($explicitMeetScope,1),'explicit marked Meet scope must be authoritative over differing provenance');
$legacyMeetTeacher=$meetRow('t',hash('sha256','session-t'),$meetScope);
$legacyMeetStudent=$meetRow('s',hash('sha256','session-s'),$meetScope);
dzn_lk_threshold_assert(CanonicalAttendanceRule::providerScope($legacyMeetTeacher)==='google_meet:'.substr($meetScope,0,63)&&CanonicalAttendanceRule::providerScope($legacyMeetStudent)==='google_meet:'.substr($meetScope,0,63),'legacy Meet rows must share the authorized conference provenance scope');
$legacyRows=array(
    (object)array('evidence_kind'=>'provider_interval','provider_code'=>'google_meet','participant_role'=>'teacher','verification_state'=>'verified','participant_identity_state'=>'resolved','resolved_teacher_id'=>7,'resolved_student_id'=>null,'provider_account_digest'=>hash('sha256','t'),'provider_session_digest'=>$legacyMeetTeacher->provider_session_digest,'provenance_digest'=>$meetScope,'join_at_utc'=>'2026-10-31 10:00:00','leave_at_utc'=>'2026-10-31 10:20:00'),
    (object)array('evidence_kind'=>'provider_interval','provider_code'=>'google_meet','participant_role'=>'student','verification_state'=>'verified','participant_identity_state'=>'resolved','resolved_teacher_id'=>null,'resolved_student_id'=>8,'provider_account_digest'=>hash('sha256','s'),'provider_session_digest'=>$legacyMeetStudent->provider_session_digest,'provenance_digest'=>$meetScope,'join_at_utc'=>'2026-10-31 10:00:00','leave_at_utc'=>'2026-10-31 10:20:00'),
);
$legacyScope='google_meet:'.substr($meetScope,0,63);
$legacyUncorroborated=CanonicalAttendanceRule::legacyScopedAssessment($legacyRows,'2026-10-31 10:00:00','2026-10-31 10:05:00',7,8);
dzn_lk_threshold_assert($legacyUncorroborated['eligible']===false&&$legacyUncorroborated['seconds']===0&&in_array('provider_organizer_exclusion_unverified',$legacyUncorroborated['anomalies'],true),'uncorroborated legacy Meet rows must stay in review');
$legacySame=CanonicalAttendanceRule::legacyScopedAssessment($legacyRows,'2026-10-31 10:00:00','2026-10-31 10:05:00',7,8,array($legacyScope=>true));
dzn_lk_threshold_assert($legacySame['eligible']===true&&$legacySame['seconds']===1200,'corroborated legacy same-conference Teacher/Student overlap must remain eligible');
$legacySplitRows=$legacyRows;
$legacySplitRows[1]=clone $legacyRows[1];
$legacySplitRows[1]->provenance_digest=hash('sha256','google-meet-conference:record-2');
$splitScope='google_meet:'.substr(hash('sha256','google-meet-conference:record-2'),0,63);
$legacySplit=CanonicalAttendanceRule::legacyScopedAssessment($legacySplitRows,'2026-10-31 10:00:00','2026-10-31 10:05:00',7,8,array($legacyScope=>true,$splitScope=>true));
dzn_lk_threshold_assert($legacySplit['eligible']===false&&$legacySplit['seconds']===0,'corroborated legacy split-conference Teacher/Student presence must stay in review');

echo "LiveKit attendance threshold unit passed\n";
