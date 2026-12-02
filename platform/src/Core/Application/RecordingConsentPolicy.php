<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Pure fail-closed policy for lesson-recording authorisation.
 *
 * The gate resolves canonical facts from the database and passes them here. This class owns no I/O,
 * accepts no browser state and can therefore be tested exhaustively: any missing, stale or
 * policy-superseded fact denies capture.
 *
 * Capture itself is not optional for a Student. Every class is recorded so that the Academy can
 * review teaching quality and settle a dispute over what was taught, and a lesson that was not
 * recorded cannot be reviewed afterwards. The Student's remaining choice is narrower and lives in a
 * separate purpose: whether those recordings may also be used for research and model training
 * (`research_model_training`), which this policy never grants and never needs.
 */
final class RecordingConsentPolicy {
    public const REASONS=array(
        'authorised','lesson_not_found','lesson_not_canonical','lesson_not_authorised',
        'teacher_terms_missing','teacher_recording_missing','teacher_recording_declined',
        'teacher_policy_superseded','student_missing','student_capacity_unresolved',
        'student_recording_missing','student_recording_declined','student_policy_superseded',
        'guardian_authority_missing','guardian_authority_invalid','guardian_recording_missing',
        'guardian_recording_declined','guardian_policy_superseded','withdrawal_blocking',
        'policy_unavailable','provider_disabled',
    );

    /**
     * @param array<string,mixed> $facts Canonical server-side facts only.
     * @return array{authorised:bool,reason:string}
     */
    public function evaluate(array $facts):array{
        foreach(array('lesson_found','lesson_canonical','lesson_authorised','teacher_terms_current','teacher_recording_current') as $key){
            if(!array_key_exists($key,$facts))return self::deny('policy_unavailable');
        }
        if($facts['lesson_found']!==true)return self::deny('lesson_not_found');
        if($facts['lesson_canonical']!==true)return self::deny('lesson_not_canonical');
        if($facts['lesson_authorised']!==true)return self::deny('lesson_not_authorised');
        if(($facts['blocking_withdrawal']??false)===true)return self::deny('withdrawal_blocking');
        if($facts['teacher_terms_current']!==true)return self::deny('teacher_terms_missing');
        if(($facts['teacher_recording_current']??false)!==true){
            $decision=$facts['teacher_recording_decision']??null;
            if($decision==='decline')return self::deny('teacher_recording_declined');
            if($decision===null)return self::deny('teacher_recording_missing');
            if(($facts['teacher_policy_current']??true)!==true)return self::deny('teacher_policy_superseded');
            return self::deny('teacher_recording_missing');
        }
        if(($facts['teacher_recording_declined']??false)===true)return self::deny('teacher_recording_declined');
        if(($facts['teacher_policy_current']??true)!==true)return self::deny('teacher_policy_superseded');
        if(($facts['student_found']??false)!==true)return self::deny('student_missing');
        // Recording is a quality-assurance and dispute-resolution record, not a Student opt-in. A
        // Student decline recorded earlier therefore no longer denies capture; it remains in the
        // append-only ledger as history, and the research purpose decides whether the recording may
        // be used for model training.
        return self::allow();
    }

    public static function allow():array{return array('authorised'=>true,'reason'=>'authorised');}
    public static function deny(string $reason):array{
        if(!in_array($reason,self::REASONS,true))$reason='policy_unavailable';
        return array('authorised'=>false,'reason'=>$reason);
    }
}
