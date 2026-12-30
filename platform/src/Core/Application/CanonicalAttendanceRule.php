<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Locked Phase 2A.2-P attendance assessment rules (owner-locked policy).
 *
 * These rules decide when ordinary delivery may settle automatically. Nothing here is canonical
 * delivery truth: Phase O owns that.
 *
 * v3 (current owner policy, `canonical_attendance_presence_v3`):
 *  - presence is the evidence, not identity: any two or more participants other than the
 *    organizer/liaison session, simultaneously present for at least 1200 seconds (20 minutes),
 *    settle the class as delivered;
 *  - the qualifying window is [scheduled_start − 1800s, scheduled_end + 1800s); a meeting held on
 *    any other date through the same link never qualifies;
 *  - exactly 1200 seconds pass, 1199 do not;
 *  - multiple sessions for one participant are unioned (devices are never double-counted), open or
 *    missing leave times never qualify, and a participant swap does not break a continuous run.
 *
 * v2 (`canonical_attendance_overlap_v2`) is retained only so cases admitted under it keep
 * validating and reading identically. It required verified Teacher and Student identities and one
 * hour of grace either side.
 *
 * v1 (`canonical_attendance_overlap_v1`) is the first cutover policy ever recorded. A policy row is
 * immutable authority, and the case freezes the version of the policy that covered its occurrence,
 * so dropping v1 from this table would make every occurrence admitted under it permanently
 * unassessable — the case insert throws and no evidence can ever settle. It therefore keeps the same
 * frozen limits as v2 (180 s tolerance era, 1200 s threshold, one hour either side, identity
 * required) and is routed to the legacy identity assessment.
 */
final class CanonicalAttendanceRule {
    public const RULE_VERSION='canonical_attendance_presence_v3';
    public const LEGACY_RULE_VERSION='canonical_attendance_overlap_v1';
    public const RULE_VERSIONS=array(self::LEGACY_RULE_VERSION,'canonical_attendance_overlap_v2','canonical_attendance_presence_v3');
    public const THRESHOLD_SECONDS=1200;
    public const PRE_GRACE_SECONDS=1800;
    public const POST_GRACE_SECONDS=1800;
    public const MIN_PARTICIPANTS=2;
    public const EXCLUDED_IMPOSSIBLE_INTERVAL='impossible_interval';
    public const EXCLUDED_OUTSIDE_WINDOW='outside_qualifying_window';
    public const EXCLUDED_OPEN_INTERVAL='open_interval';
    public const EXCLUDED_INVALID_INTERVAL='invalid_interval';

    /** True for the identity-assessment versions that predate the presence rule. */
    public static function isLegacy(string $ruleVersion):bool{
        return $ruleVersion===self::LEGACY_RULE_VERSION||$ruleVersion==='canonical_attendance_overlap_v2';
    }

    /** Frozen numeric policy for one rule version; null for an unknown version. */
    public static function policy(string $ruleVersion):?array{
        if(self::isLegacy($ruleVersion))return array(
            'threshold_seconds'=>1200,'pre_grace_seconds'=>3600,'post_grace_seconds'=>3600,
            'min_participants'=>0,'presence'=>false,
        );
        if($ruleVersion==='canonical_attendance_presence_v3')return array(
            'threshold_seconds'=>self::THRESHOLD_SECONDS,'pre_grace_seconds'=>self::PRE_GRACE_SECONDS,
            'post_grace_seconds'=>self::POST_GRACE_SECONDS,'min_participants'=>self::MIN_PARTICIPANTS,
            'presence'=>true,
        );
        return null;
    }

    /** Qualifying window bounds as UTC instants: [start − pre grace, end + post grace). */
    public static function window(string $occurrenceStartUtc,string $occurrenceEndUtc,?string $ruleVersion=null):array{
        $limits=self::policy($ruleVersion??self::RULE_VERSION);
        if($limits===null)throw new \InvalidArgumentException('Unknown attendance rule version');
        $start=(int)strtotime($occurrenceStartUtc.' UTC');
        $end=(int)strtotime($occurrenceEndUtc.' UTC');
        return array(
            'window_start_utc'=>gmdate('Y-m-d H:i:s',$start-(int)$limits['pre_grace_seconds']),
            'window_end_utc'=>gmdate('Y-m-d H:i:s',$end+(int)$limits['post_grace_seconds']),
            'window_start_ts'=>$start-(int)$limits['pre_grace_seconds'],
            'window_end_ts'=>$end+(int)$limits['post_grace_seconds'],
        );
    }

    /**
     * Assess simultaneous presence of distinct participants inside the qualifying window.
     *
     * @param array<string,array<int,array{join_at_utc:string,leave_at_utc:?string}>> $participants
     *        keyed by the provider account or session identity; the liaison/organizer must already
     *        be excluded by the caller.
     * @return array{seconds:int,threshold_seconds:int,min_participants:int,participants:int,eligible:bool,segments:array,excluded:array,window:array}
     */
    public static function presence(array $participants,string $occurrenceStartUtc,string $occurrenceEndUtc):array{
        $window=self::window($occurrenceStartUtc,$occurrenceEndUtc,self::RULE_VERSION);
        $excluded=array();$merged=array();
        foreach($participants as$key=>$intervals){
            $clipped=self::union(self::clip((array)$intervals,$window,$excluded,(string)$key),$window,$excluded,(string)$key);
            if($clipped)$merged[(string)$key]=$clipped;
        }
        $delta=array();
        foreach($merged as$intervals)foreach($intervals as$interval){
            $delta[$interval['start_ts']]=($delta[$interval['start_ts']]??0)+1;
            $delta[$interval['end_ts']]=($delta[$interval['end_ts']]??0)-1;
        }
        ksort($delta);
        $active=0;$seconds=0;$segments=array();$open=null;$previous=null;
        foreach($delta as$instant=>$change){
            if($previous!==null&&$instant>$previous){
                if($active>=self::MIN_PARTICIPANTS){
                    if($open===null)$open=(int)$previous;
                    $seconds+=(int)$instant-(int)$previous;
                }elseif($open!==null){
                    $segments[]=array('start_ts'=>$open,'end_ts'=>(int)$previous);$open=null;
                }
            }
            $active+=(int)$change;$previous=(int)$instant;
        }
        if($open!==null&&$previous!==null)$segments[]=array('start_ts'=>$open,'end_ts'=>(int)$previous);
        $count=count($merged);
        return array(
            'seconds'=>$seconds,
            'threshold_seconds'=>self::THRESHOLD_SECONDS,
            'min_participants'=>self::MIN_PARTICIPANTS,
            'participants'=>$count,
            'eligible'=>$count>=self::MIN_PARTICIPANTS&&$seconds>=self::THRESHOLD_SECONDS,
            'segments'=>array_map(static fn(array $s):array=>array('start_utc'=>gmdate('Y-m-d H:i:s',$s['start_ts']),'end_utc'=>gmdate('Y-m-d H:i:s',$s['end_ts'])),$segments),
            'excluded'=>$excluded,
            'window'=>$window,
        );
    }

    /**
     * Resolve the verified provider conference / room-instance scope of one evidence row.
     *
     * The scope is deliberately carried separately from immutable event provenance:
     *  - google_meet: a new row stores its verified conference scope digest in
     *    provider_session_digest (equal to provenance_digest when both carry the authorized
     *    conference record reference). Pre-upgrade Meet rows stored the participant session digest
     *    there; their provenance digest is the authorized conference record digest and remains the
     *    only usable legacy scope.
     *  - livekit: provider_session_digest is the verified room-instance scope digest; an unverified
     *    or missing room instance has no scope and can never combine with another row.
     *  - other providers: the verified scope digest stored in provider_session_digest, or null.
     */
    public static function providerScope(object $row): ?string{
        $provider=(string)($row->provider_code??'');
        if($provider==='')return null;
        $provenance=trim((string)($row->provenance_digest??''));
        $session=trim((string)($row->provider_session_digest??''));
        $validScope=static fn(string $digest):bool=>preg_match('/^s[a-f0-9]{63}$/D',$digest)===1;
        $validLegacy=static fn(string $digest):bool=>preg_match('/^[a-f0-9]{64}$/D',$digest)===1;
        // New scope metadata is a marked keyed digest and is authoritative for every provider; it is
        // never overridden by immutable per-event provenance. The marked tail is the normalized scope
        // key, matching the legacy Meet authorized conference-reference digest prefix for the same
        // conference reference so mixed legacy+marked evidence stays in one group.
        if($validScope($session))return $provider.':'.substr($session,1);
        // Pre-upgrade Meet rows only stored the participant session digest in provider_session_digest;
        // their provenance digest is the authorized conference-record reference and is the sole
        // legacy grouping scope. Digest shape alone is never proof that the organizer was excluded;
        // automatic assessment requires independently corroborated organizer exclusion for these rows.
        if($provider==='google_meet'&&$validLegacy($session)&&$validLegacy($provenance))return 'google_meet:'.substr($provenance,0,63);
        return null;
    }

    /** True for pre-upgrade Meet rows whose conference scope digest is not a verified-scope marker. */
    public static function isLegacyMeetEvidence(object $row):bool{
        return (string)($row->provider_code??'')==='google_meet'
            &&(string)($row->evidence_kind??'')==='provider_interval'
            &&preg_match('/^[a-f0-9]{64}$/D',trim((string)($row->provider_session_digest??'')))===1
            &&preg_match('/^[a-f0-9]{64}$/D',trim((string)($row->provenance_digest??'')))===1;
    }

    /**
     * Distinct legacy Meet conference scope keys present in an evidence set.
     *
     * @param array<int,object> $evidence
     * @return list<string>
     */
    public static function legacyMeetScopes(array $evidence):array{
        $scopes=array();
        foreach($evidence as$row){
            if(!is_object($row)||!self::isLegacyMeetEvidence($row))continue;
            $scope=self::providerScope($row);
            if($scope!==null)$scopes[$scope]=true;
        }
        $keys=array_keys($scopes);
        sort($keys);
        return array_values(array_map('strval',$keys));
    }

    /**
     * Decision-time corroboration marker for legacy Meet evidence, or null when no legacy Meet
     * evidence exists. The marker is a deterministic 64-bit mask over the sorted distinct legacy
     * scope keys, encoding exactly which legacy scopes had independently corroborated organizer
     * exclusion at decision time. A later live corroboration change is therefore distinguishable
     * from stored-evidence corruption: readback can recompute the exact decision-time assessment
     * and refuse any overlap that matches neither the stored decision nor the current state.
     * More than 64 distinct legacy scopes in one case cannot be encoded and yield no marker; the
     * legacy compatibility check still compares all/none/current assessments.
     *
     * @param array<int,object> $evidence
     * @param array<string,true> $corroboratedLegacyScopes
     */
    public static function legacyCorroborationMarker(array $evidence,array $corroboratedLegacyScopes):?string{
        $scopes=self::legacyMeetScopes($evidence);
        if($scopes===array()||count($scopes)>64)return null;
        // Build the 64-bit mask as hex nibbles without ever materialising a signed PHP integer or
        // float, so bits 0..63 including bit 63 round-trip exactly on 64-bit PHP.
        $nibbles=array_fill(0,16,'0');
        foreach($scopes as$index=>$scope){
            if(!isset($corroboratedLegacyScopes[$scope]))continue;
            $position=15-intdiv($index,4);
            $bit=$index%4;
            $nibbles[$position]=dechex(hexdec($nibbles[$position])|(1<<$bit));
        }
        return implode('',$nibbles);
    }

    /**
     * Reconstruct the decision-time corroborated legacy scopes from a stored marker mask.
     *
     * Rejects any bit set beyond the known legacy scope count so a malformed or over-wide marker
     * can never silently narrow or widen the corroborated scope set. Decoding is nibble-based to
     * avoid hexdec() converting values above PHP_INT_MAX into a float and losing low bits.
     *
     * @param list<string> $legacyScopes
     * @return array<string,true>|null null when the marker is malformed or has invalid marker bits
     */
    public static function legacyCorroborationScopes(array $legacyScopes,string $mask):?array{
        if(count($legacyScopes)>64||preg_match('/^[a-f0-9]{16}$/D',$mask)!==1)return null;
        $bitSet=static function(string $hex,int $index):bool{
            $position=15-intdiv($index,4);
            $bit=$index%4;
            return ((hexdec($hex[$position])>>$bit)&1)===1;
        };
        $scopes=array();
        foreach($legacyScopes as$index=>$scope){
            if($bitSet($mask,$index))$scopes[$scope]=true;
        }
        for($index=count($legacyScopes);$index<64;$index++){
            if($bitSet($mask,$index))return null;
        }
        return $scopes;
    }

    /**
     * Canonical v3 presence assessment scoped by verified provider conference / room instance.
     *
     * Presence is measured independently inside each verified scope and only qualifying
     * co-presence intervals are unioned across scopes. Evidence without a verified provider scope
     * is retained but never counted and raises `provider_conference_unverified`; legacy Meet rows
     * require an independently corroborated organizer exclusion before they can contribute.
     */
    public static function assessScopedPresence(array $evidence,string $occurrenceStartUtc,string $occurrenceEndUtc,array $corroboratedLegacyScopes=array()):array{
        $participantsByScope=array();$excluded=array();$anomalies=array();$providerSeen=0;
        foreach($evidence as$row){
            if(!is_object($row)||(string)($row->evidence_kind??'')!=='provider_interval')continue;
            $providerSeen++;
            $scope=self::providerScope($row);
            if(self::isLegacyMeetEvidence($row)&&($scope===null||!isset($corroboratedLegacyScopes[$scope]))){
                $anomalies['provider_organizer_exclusion_unverified']=true;continue;
            }
            if($scope===null){$anomalies['provider_conference_unverified']=true;continue;}
            $digest=(string)($row->provider_account_digest??'');
            $key=$digest!==''?$digest:'session:'.(string)($row->provider_session_digest??$row->id??'');
            $participantsByScope[$scope][$key][]=array('join_at_utc'=>(string)($row->join_at_utc??''),'leave_at_utc'=>$row->leave_at_utc===null?null:(string)$row->leave_at_utc);
        }
        $segments=array();$participants=0;
        foreach($participantsByScope as$participantsForScope){
            if($participantsForScope===array())continue;
            $assessment=self::presence($participantsForScope,$occurrenceStartUtc,$occurrenceEndUtc);
            $participants=max($participants,(int)($assessment['participants']??0));
            foreach((array)($assessment['segments']??array()) as$segment)if(is_array($segment))$segments[]=$segment;
            foreach((array)($assessment['excluded']??array()) as$item){
                if(!is_array($item))continue;
                $excluded[]=$item;
                $reason=(string)($item['reason']??'');
                if(in_array($reason,array(self::EXCLUDED_IMPOSSIBLE_INTERVAL,self::EXCLUDED_OPEN_INTERVAL,self::EXCLUDED_INVALID_INTERVAL),true))$anomalies[$reason]=true;
            }
        }
        $intervals=array();
        foreach($segments as$segment){
            $start=strtotime((string)($segment['start_utc']??'').' UTC');
            $end=strtotime((string)($segment['end_utc']??'').' UTC');
            if($start===false||$end===false||$end<=$start)continue;
            $intervals[]=array('start_ts'=>$start,'end_ts'=>$end);
        }
        if($intervals===array()){
            $merged=array();
        }else{
            usort($intervals,static fn(array $a,array $b):int=>$a['start_ts']<=>$b['start_ts']);
            $merged=array();
            foreach($intervals as$interval){
                $last=count($merged)-1;
                if($last>=0&&$interval['start_ts']<=$merged[$last]['end_ts']){
                    if($interval['end_ts']>$merged[$last]['end_ts'])$merged[$last]['end_ts']=$interval['end_ts'];
                    continue;
                }
                $merged[]=$interval;
            }
        }
        $seconds=0;
        foreach($merged as$interval)$seconds+=$interval['end_ts']-$interval['start_ts'];
        if($providerSeen===0)$anomalies['provider_evidence_missing']=true;
        if($providerSeen>0&&$participants<self::MIN_PARTICIPANTS)$anomalies['participants_below_two']=true;
        if($providerSeen>0&&$participants>=self::MIN_PARTICIPANTS&&$seconds<self::THRESHOLD_SECONDS)$anomalies['presence_below_threshold']=true;
        return array(
            'seconds'=>$seconds,
            'threshold_seconds'=>self::THRESHOLD_SECONDS,
            'min_participants'=>self::MIN_PARTICIPANTS,
            'participants'=>$participants,
            'eligible'=>$participants>=self::MIN_PARTICIPANTS&&$seconds>=self::THRESHOLD_SECONDS,
            'segments'=>array_map(static fn(array $interval):array=>array(
                'start_utc'=>gmdate('Y-m-d H:i:s',$interval['start_ts']),
                'end_utc'=>gmdate('Y-m-d H:i:s',$interval['end_ts']),
            ),$merged),
            'excluded'=>$excluded,
            'window'=>self::window($occurrenceStartUtc,$occurrenceEndUtc,self::RULE_VERSION),
            'provider_seen'=>$providerSeen,
            'anomalies'=>array_keys($anomalies),
        );
    }

    /**
     * Frozen legacy (v1/v2) Teacher ∩ Student assessment scoped by verified provider scope.
     *
     * Timing, grace and threshold semantics are unchanged. Cross-conference evidence is never
     * pooled: each verified scope is assessed independently and only a scope that itself meets
     * the frozen threshold qualifies. Missing scope keeps the case in administrator review.
     */
    public static function legacyScopedAssessment(array $evidence,string $occurrenceStartUtc,string $occurrenceEndUtc,int $teacherId,int $studentId,array $corroboratedLegacyScopes=array()):array{
        $scoped=array();$anomalies=array();
        $providerSeen=0;$unverified=0;$unmapped=0;$ambiguous=0;$mismatched=0;
        foreach($evidence as$row){
            if(!is_object($row)||(string)($row->evidence_kind??'')!=='provider_interval')continue;
            $providerSeen++;
            $legacyScope=self::isLegacyMeetEvidence($row)?self::providerScope($row):null;
            if(self::isLegacyMeetEvidence($row)&&($legacyScope===null||!isset($corroboratedLegacyScopes[$legacyScope]))){
                $anomalies['provider_organizer_exclusion_unverified']=true;continue;
            }
            $identity=(string)($row->participant_identity_state??'');
            if((string)($row->verification_state??'')!=='verified'){
                $unverified++;
                if($identity==='ambiguous')$ambiguous++;else $unmapped++;
                continue;
            }
            if($identity!=='resolved'){$unmapped++;continue;}
            $role=(string)$row->participant_role;
            $expected=$role==='teacher'?$teacherId:$studentId;
            $resolved=$role==='teacher'?(int)($row->resolved_teacher_id??0):(int)($row->resolved_student_id??0);
            if($role!=='teacher'&&$role!=='student'){$unmapped++;continue;}
            if($resolved!==$expected){$mismatched++;continue;}
            $scope=self::providerScope($row);
            if($scope===null){$anomalies['provider_conference_unverified']=true;continue;}
            $scoped[$scope][$role][]=array('join_at_utc'=>(string)($row->join_at_utc??''),'leave_at_utc'=>$row->leave_at_utc===null?null:(string)$row->leave_at_utc);
        }
        $best=null;$allExcluded=array();$teacherTotal=0;$studentTotal=0;
        foreach($scoped as$roles){
            $teacherIntervals=isset($roles['teacher'])?(array)$roles['teacher']:array();
            $studentIntervals=isset($roles['student'])?(array)$roles['student']:array();
            $teacherTotal+=count($teacherIntervals);$studentTotal+=count($studentIntervals);
            $assessment=self::assess($teacherIntervals,$studentIntervals,$occurrenceStartUtc,$occurrenceEndUtc);
            foreach((array)($assessment['excluded']??array()) as$item)if(is_array($item))$allExcluded[]=$item;
            if($best===null||(int)$assessment['seconds']>(int)$best['seconds'])$best=$assessment;
        }
        if($best===null)$best=self::assess(array(),array(),$occurrenceStartUtc,$occurrenceEndUtc);
        foreach($allExcluded as$item){
            $reason=(string)($item['reason']??'');
            if(in_array($reason,array(self::EXCLUDED_IMPOSSIBLE_INTERVAL,self::EXCLUDED_OPEN_INTERVAL),true))$anomalies[$reason]=true;
        }
        if($providerSeen===0)$anomalies['provider_evidence_missing']=true;
        if($unverified>0)$anomalies['provider_evidence_incomplete']=true;
        if($unmapped>0)$anomalies['provider_identity_unmapped']=true;
        if($ambiguous>0)$anomalies['participant_ambiguous']=true;
        if($mismatched>0)$anomalies['participant_identity_mismatch']=true;
        if($teacherTotal===0)$anomalies['teacher_participation_unproven']=true;
        if($studentTotal===0)$anomalies['student_participation_unproven']=true;
        $seconds=(int)($best['seconds']??0);
        if($providerSeen>0&&$seconds<self::THRESHOLD_SECONDS&&$teacherTotal>0&&$studentTotal>0)$anomalies['overlap_below_threshold']=true;
        return array(
            'seconds'=>$seconds,
            'threshold_seconds'=>self::THRESHOLD_SECONDS,
            'eligible'=>(bool)($best['eligible']??false),
            'segments'=>(array)($best['segments']??array()),
            'excluded'=>$allExcluded,
            'teacher_intervals'=>(array)($best['teacher_intervals']??array()),
            'student_intervals'=>(array)($best['student_intervals']??array()),
            'window'=>(array)($best['window']??self::window($occurrenceStartUtc,$occurrenceEndUtc,'canonical_attendance_overlap_v2')),
            'participants'=>0,
            'provider_seen'=>$providerSeen,
            'anomalies'=>array_keys($anomalies),
        );
    }

    /**
     * Shared read-only automatic eligibility used by both assessment and settlement recovery.
     *
     * @return array{eligible:bool,rule_version:string,anomalies:array,assessment:array}
     */
    public static function automaticEligibility(object $case,array $evidence,array $corroboratedLegacyScopes=array()):array{
        $ruleVersion=(string)($case->rule_version??self::RULE_VERSION);
        if(self::isLegacy($ruleVersion)){
            $assessment=self::legacyScopedAssessment($evidence,(string)$case->occurrence_start_utc,(string)$case->occurrence_end_utc,(int)$case->teacher_id,(int)$case->student_id,$corroboratedLegacyScopes);
        }else{
            $assessment=self::assessScopedPresence($evidence,(string)$case->occurrence_start_utc,(string)$case->occurrence_end_utc,$corroboratedLegacyScopes);
        }
        $anomalies=array_values((array)($assessment['anomalies']??array()));
        return array(
            'eligible'=>(bool)($assessment['eligible']??false)&&$anomalies===array(),
            'rule_version'=>$ruleVersion,
            'anomalies'=>$anomalies,
            'assessment'=>$assessment,
        );
    }

    /**
     * Assess the qualifying simultaneous overlap of two already-identity-resolved interval sets.
     *
     * @param array $teacherIntervals array of array{join_at_utc:string,leave_at_utc:?string}
     * @param array $studentIntervals same shape
     * @return array{seconds:int,threshold_seconds:int,eligible:bool,segments:array,excluded:array,excluded_teacher:int,excluded_student:int}
     */
    public static function assess(array $teacherIntervals,array $studentIntervals,string $occurrenceStartUtc,string $occurrenceEndUtc):array{
        // Legacy v2 assessment: retained for cases admitted under the identity-based rule.
        $window=self::window($occurrenceStartUtc,$occurrenceEndUtc,'canonical_attendance_overlap_v2');
        $excluded=array();
        $teacher=self::union(self::clip($teacherIntervals,$window,$excluded,'teacher'),$window,$excluded,'teacher');
        $student=self::union(self::clip($studentIntervals,$window,$excluded,'student'),$window,$excluded,'student');
        $segments=self::intersect($teacher,$student);
        $seconds=0;
        foreach($segments as$segment)$seconds+=$segment['end_ts']-$segment['start_ts'];
        return array(
            'seconds'=>$seconds,
            'threshold_seconds'=>self::THRESHOLD_SECONDS,
            'eligible'=>$seconds>=self::THRESHOLD_SECONDS,
            'segments'=>array_map(static fn($s)=>array('start_utc'=>gmdate('Y-m-d H:i:s',$s['start_ts']),'end_utc'=>gmdate('Y-m-d H:i:s',$s['end_ts'])),$segments),
            'excluded'=>$excluded,
            'teacher_intervals'=>self::describe($teacher),
            'student_intervals'=>self::describe($student),
            'window'=>$window,
        );
    }

    /** Validate one raw participant interval and clip it to the qualifying window. */
    private static function clip(array $intervals,array $window,array &$excluded,string $role):array{
        $clipped=array();
        foreach($intervals as$interval){
            $join=(string)($interval['join_at_utc']??'');
            $leave=$interval['leave_at_utc']??null;
            if(!CanonicalAttendanceValidator::utc($join)){$excluded[]=array('role'=>$role,'reason'=>'invalid_interval');continue;}
            if($leave===null||$leave===''){$excluded[]=array('role'=>$role,'reason'=>self::EXCLUDED_OPEN_INTERVAL,'join_at_utc'=>$join);continue;}
            $leave=(string)$leave;
            if(!CanonicalAttendanceValidator::utc($leave)){$excluded[]=array('role'=>$role,'reason'=>'invalid_interval','join_at_utc'=>$join);continue;}
            $joinTs=(int)strtotime($join.' UTC');
            $leaveTs=(int)strtotime($leave.' UTC');
            if($leaveTs<=$joinTs){$excluded[]=array('role'=>$role,'reason'=>self::EXCLUDED_IMPOSSIBLE_INTERVAL,'join_at_utc'=>$join,'leave_at_utc'=>$leave);continue;}
            $start=max($joinTs,(int)$window['window_start_ts']);
            $end=min($leaveTs,(int)$window['window_end_ts']);
            if($end<=$start){$excluded[]=array('role'=>$role,'reason'=>self::EXCLUDED_OUTSIDE_WINDOW,'join_at_utc'=>$join,'leave_at_utc'=>$leave);continue;}
            $clipped[]=array('start_ts'=>$start,'end_ts'=>$end);
        }
        return $clipped;
    }

    /** Union overlapping or adjacent intervals so multiple devices never double-count. */
    private static function union(array $intervals,array $window,array &$excluded,string $role):array{
        if(!$intervals)return array();
        usort($intervals,static fn($a,$b)=>$a['start_ts']<=>$b['start_ts']);
        $merged=array();
        foreach($intervals as$interval){
            $last=count($merged)-1;
            if($last>=0&&$interval['start_ts']<=$merged[$last]['end_ts']){
                if($interval['end_ts']>$merged[$last]['end_ts'])$merged[$last]['end_ts']=$interval['end_ts'];
                continue;
            }
            $merged[]=$interval;
        }
        return $merged;
    }

    /** Intersect two unioned interval sets and merge the resulting segments. */
    private static function intersect(array $left,array $right):array{
        $segments=array();
        foreach($left as$a){
            foreach($right as$b){
                $start=max($a['start_ts'],$b['start_ts']);
                $end=min($a['end_ts'],$b['end_ts']);
                if($end>$start)$segments[]=array('start_ts'=>$start,'end_ts'=>$end);
            }
        }
        if(!$segments)return array();
        usort($segments,static fn($a,$b)=>$a['start_ts']<=>$b['start_ts']);
        $merged=array();
        foreach($segments as$segment){
            $last=count($merged)-1;
            if($last>=0&&$segment['start_ts']<=$merged[$last]['end_ts']){
                if($segment['end_ts']>$merged[$last]['end_ts'])$merged[$last]['end_ts']=$segment['end_ts'];
                continue;
            }
            $merged[]=$segment;
        }
        return $merged;
    }

    private static function describe(array $intervals):array{
        return array_map(static fn($i)=>array('start_utc'=>gmdate('Y-m-d H:i:s',$i['start_ts']),'end_utc'=>gmdate('Y-m-d H:i:s',$i['end_ts'])),$intervals);
    }
}
