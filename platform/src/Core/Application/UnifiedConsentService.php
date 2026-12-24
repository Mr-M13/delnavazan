<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Bundled consent interaction with separate append-only purpose decisions.
 *
 * The append-only ledger stores one decision per purpose with its own notice evidence. Under the
 * approved consent-first policy, recording is optional and requires an explicit affirmative choice;
 * research/AI model training remains a separate, unchecked opt-in and never follows from recording
 * consent. Privacy acknowledgement is recorded separately.
 *
 * Teacher recording consent is mandatory (they cannot work without it).
 */
final class UnifiedConsentService {
    public const TEACHER_PURPOSES=array(
        ConsentPurposeRegistry::TEACHER_TERMS=>'accepted',
        ConsentPurposeRegistry::TEACHER_RECORDING=>'allow',
        ConsentPurposeRegistry::PRIVACY_TERMS=>'accepted',
    );
    public const STUDENT_PURPOSES=array(
        ConsentPurposeRegistry::STUDENT_RECORDING=>'allow',
        ConsentPurposeRegistry::PRIVACY_TERMS=>'accepted',
    );

    private RecordingDecisionAuthorityService $authority;
    private ConsentWithdrawalService $withdrawals;

    public function __construct(?RecordingDecisionAuthorityService $authority=null,?ConsentWithdrawalService $withdrawals=null){
        $this->authority=$authority??new RecordingDecisionAuthorityService();
        $this->withdrawals=$withdrawals??new ConsentWithdrawalService($this->authority);
    }

    public function acceptTeacherUnified(string $baseKey,string $preferredLanguage='en',string $channel='portal_unified',string $workflow='teacher_unified',bool $researchOptIn=false):array{
        $language=$this->language($preferredLanguage);
        $purposes=self::TEACHER_PURPOSES;
        // Research requires a separate, unchecked opt-in. Missing research notice
        // cannot block compulsory teaching terms, recording or privacy.
        if($researchOptIn)$purposes[ConsentPurposeRegistry::TEACHER_RESEARCH]='opt_in';
        $notices=$this->resolveNotices(array_keys($purposes),$language);
        return $this->recordBundle($purposes,$notices,$baseKey,$channel,$workflow,true);
    }

    /**
     * Record explicit Student/guardian choices.
     *
     * `$recordingOptIn` defaults to true for existing consent-first callers; callers whose form
     * only collects research consent (for example booking intake) must pass false so recording
     * consent is never fabricated. Research is only recorded when its separate opt-in is true.
     */
    public function acceptStudentUnified(string $baseKey,string $preferredLanguage='en',string $channel='portal_unified',string $workflow='student_unified',bool $researchOptIn=false,bool $recordingOptIn=true):array{
        $language=$this->language($preferredLanguage);
        $purposes=array();
        if($recordingOptIn)$purposes[ConsentPurposeRegistry::STUDENT_RECORDING]='allow';
        if($researchOptIn)$purposes[ConsentPurposeRegistry::STUDENT_RESEARCH]='opt_in';
        $purposes[ConsentPurposeRegistry::PRIVACY_TERMS]='accepted';
        $notices=$this->resolveNotices(array_keys($purposes),$language);
        return $this->recordBundle($purposes,$notices,$baseKey,$channel,$workflow,false);
    }

    /**
     * Each authority call owns its own database transaction. Do not wrap these in an
     * outer START TRANSACTION: that would be implicitly committed by the inner call.
     * Stable per-purpose keys make retries replay committed decisions without duplication.
     * On failure, report exactly which purposes committed, which failed, and which
     * were not attempted. The caller must not claim the entire bundle succeeded.
     */
    private function recordBundle(array $purposes,array $notices,string $baseKey,string $channel,string $workflow,bool $teacher):array{
        $out=array();
        foreach($purposes as $purpose=>$choice){
            $notice=$notices[$purpose];
            try{
                // A new form render uses a new key. Reuse an already-current positive
                // decision instead of appending duplicate evidence on a human retry.
                $current=$this->currentChoice($teacher,$purpose);
                if(!empty($current['positive']) && (string)($current['notice_uid']??'')===(string)$notice['uid']){
                    $out[$purpose]=array('decision_id'=>(int)$current['decision_id'],'state'=>$choice,
                        'decided_at'=>$current['decided_at'],'idempotent'=>true);
                    continue;
                }
                $out[$purpose]=$teacher
                    ?$this->authority->recordTeacherChoice($purpose,$choice,$notice['uid'],$notice['language'],$this->key($baseKey,$purpose),$channel,$workflow)
                    :$this->authority->recordOwnStudentChoice($purpose,$choice,$notice['uid'],$notice['language'],$this->key($baseKey,$purpose),$channel,$workflow);
            }catch(\Throwable $error){
                $outcomes=array();
                foreach($purposes as $name=>$_choice){
                    $outcomes[$name]=isset($out[$name])?'recorded':($name===$purpose?'failed':'not_attempted');
                }
                throw new UnifiedConsentPartialFailure($outcomes,$purpose,$error);
            }
        }
        // A stale idempotency replay must never claim a withdrawn decision was
        // restored. Re-read the canonical latest decisions before reporting success.
        foreach($purposes as $purpose=>$choice){
            $current=$this->currentChoice($teacher,$purpose);
            if(empty($current['positive']) || (string)($current['notice_uid']??'')!==(string)$notices[$purpose]['uid']){
                $outcomes=array_fill_keys(array_keys($purposes),'recorded');
                $outcomes[$purpose]='failed';
                throw new UnifiedConsentPartialFailure($outcomes,$purpose,new \RuntimeException('unified_consent_final_state_unavailable'));
            }
        }
        return $out;
    }

    private function currentChoice(bool $teacher,string $purpose):array{
        $state=$teacher?$this->authority->teacherConsentState():$this->authority->studentDecisionState();
        $slot=match($purpose){
            ConsentPurposeRegistry::TEACHER_TERMS=>'terms',
            ConsentPurposeRegistry::TEACHER_RECORDING,ConsentPurposeRegistry::STUDENT_RECORDING=>'recording',
            ConsentPurposeRegistry::TEACHER_RESEARCH,ConsentPurposeRegistry::STUDENT_RESEARCH=>'research',
            ConsentPurposeRegistry::PRIVACY_TERMS=>'privacy',
            default=>throw new \InvalidArgumentException('consent_purpose_invalid'),
        };
        return (array)($state[$slot]??array());
    }

    /**
     * Withdraw every withdrawable Student choice.
     *
     * Under consent-first policy both recording and research are withdrawable. Privacy
     * acknowledgement is not. Withdrawal stops future capture/playback authorisations, queues
     * disposition and quarantines affected research dataset items without deleting history.
     */
    public function withdrawStudentAll(string $baseKey,string $preferredLanguage='en'):array{
        $language=$this->language($preferredLanguage);
        $notices=$this->resolveNotices(array(ConsentPurposeRegistry::STUDENT_RECORDING,ConsentPurposeRegistry::STUDENT_RESEARCH),$language);
        $recordingNotice=$notices[ConsentPurposeRegistry::STUDENT_RECORDING];
        $researchNotice=$notices[ConsentPurposeRegistry::STUDENT_RESEARCH];
        $out=array();
        $out[ConsentPurposeRegistry::STUDENT_RESEARCH]=$this->withdrawals->withdrawStudentResearch($researchNotice['uid'],$researchNotice['language'],$this->key($baseKey,ConsentPurposeRegistry::STUDENT_RESEARCH));
        $out[ConsentPurposeRegistry::STUDENT_RECORDING]=$this->withdrawals->withdrawStudentRecording($recordingNotice['uid'],$recordingNotice['language'],$this->key($baseKey,ConsentPurposeRegistry::STUDENT_RECORDING));
        return $out;
    }

    /** Whether the current teacher has both mandatory positive decisions on current notices. */
    public function teacherMandatoryAccepted():bool{
        try{$state=$this->authority->teacherConsentState();}
        catch(\Throwable){return false;}
        return !empty($state['terms']['positive'])&&!empty($state['recording']['positive']);
    }

    /** Whether the current student has current recording and privacy consent (research is independent). */
    public function studentConsentActive():bool{
        try{$state=$this->authority->studentDecisionState();}
        catch(\Throwable){return false;}
        return !empty($state['recording']['positive'])&&!empty($state['privacy']['positive']);
    }

    private function resolveNotices(array $purposes,string $language):array{
        $out=array();
        foreach($purposes as $purpose){
            $audience=ConsentPurposeRegistry::audience($purpose);
            $notice=$this->authority->publishedNotice($audience,$language);
            if($notice===null){
                $other=$language==='fa'?'en':'fa';
                $notice=$this->authority->publishedNotice($audience,$other);
            }
            if($notice===null)throw new \RuntimeException('recording_notice_unavailable');
            $out[$purpose]=$notice;
        }
        return $out;
    }

    private function language(string $value):string{return str_starts_with(strtolower($value),'fa')?'fa':'en';}
    private function key(string $base,string $purpose):string{return $base.':'.$purpose;}
}
