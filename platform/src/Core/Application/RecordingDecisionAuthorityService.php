<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Canonical append-only consent decision authority.
 *
 * The service records evidence only. It owns no capture, provider, asset, export or user-interface
 * action. Public controllers call the principal methods below; teacher, student, guardian and actor
 * identifiers are always resolved from authenticated server-side links, never from the browser.
 *
 * Recording and machine-learning research are independent purposes. Neither grant implies the other.
 * A later choice is a new decision row; it never rewrites an earlier decision.
 */
final class RecordingDecisionAuthorityService {
    public const DOMAIN='recording_decision_v3';
    public const EVIDENCE_KEY_VERSION='recording_decision_evidence_v3';
    public const AUDIENCE_TEACHER_TERMS='teacher_terms';
    public const AUDIENCE_TEACHER_RECORDING='teacher_lesson_recording';
    public const AUDIENCE_TEACHER_RESEARCH='teacher_research_model_training';
    public const AUDIENCE_STUDENT_RECORDING='student_lesson_recording';
    public const AUDIENCE_STUDENT_RESEARCH='student_research_model_training';
    public const AUDIENCE_PRIVACY_TERMS='privacy_terms';
    public const PURPOSES=array(
        ConsentPurposeRegistry::TEACHER_TERMS,
        ConsentPurposeRegistry::TEACHER_RECORDING,
        ConsentPurposeRegistry::TEACHER_RESEARCH,
        ConsentPurposeRegistry::STUDENT_RECORDING,
        ConsentPurposeRegistry::STUDENT_RESEARCH,
        ConsentPurposeRegistry::PRIVACY_TERMS,
    );
    /** Capture and research export remain disabled until explicitly approved. This slice builds the enforced gates only. */
    public const CAPTURE_ENABLED=false;
    public const RESEARCH_EXPORT_ENABLED=false;
    public const GUARDIAN_SCOPE='service_acceptance';

    public function acceptTeacherTerms(string $noticeUid,string $language,string $key):array {
        return $this->recordTeacherChoice(ConsentPurposeRegistry::TEACHER_TERMS,'accepted',$noticeUid,$language,$key,'teacher_onboarding','teacher_onboarding');
    }

    /** Teacher recording or research decision. The Teacher is resolved from the authenticated principal. */
    public function recordTeacherChoice(string $purpose,string $choice,string $noticeUid,string $language,string $key,string $channel='portal_settings',string $workflow='teacher_portal'):array {
        $this->assertPurposeSubject($purpose,'teacher');
        if(!ConsentPurposeRegistry::isChoice($purpose,$choice))throw new \InvalidArgumentException('recording_decision_choice_invalid');
        $actor=$this->actor();$teacher=$this->resolveTeacher($actor);
        return $this->record('teacher',$teacher,null,null,null,$purpose,$choice,$noticeUid,$language,$key,$actor,$channel,$workflow);
    }

    /** Adult Student's own explicit prospective choice. No student ID is accepted from a caller. */
    public function recordOwnStudentChoice(string $purpose,string $choice,string $noticeUid,string $language,string $key,string $channel='portal_settings',string $workflow='student_portal'):array {
        $this->assertPurposeSubject($purpose,'student');
        if(!ConsentPurposeRegistry::isChoice($purpose,$choice))throw new \InvalidArgumentException('recording_decision_choice_invalid');
        $actor=$this->actor();
        [$studentId,$guardianActor,$grantId,$grantVersion]=$this->resolveStudentDecisionAuthority($actor);
        return $this->record('student',$studentId,$guardianActor,$grantId,$grantVersion,$purpose,$choice,$noticeUid,$language,$key,$actor,$channel,$workflow);
    }

    /**
     * Guardian decision for the minor Student resolved from the active guardian grant.
     * The browser supplies no student or guardian identifier.
     */
    public function recordGuardianChoiceForResolvedStudent(string $purpose,string $choice,string $noticeUid,string $language,string $key,string $channel='portal_settings',string $workflow='guardian_portal'):array {
        $this->assertPurposeSubject($purpose,'student');
        if(!ConsentPurposeRegistry::guardianAllowed($purpose))throw new \RuntimeException('recording_guardian_scope_unavailable');
        if(!ConsentPurposeRegistry::isChoice($purpose,$choice))throw new \InvalidArgumentException('recording_decision_choice_invalid');
        $actor=$this->actor();$grant=$this->resolveGuardianGrant($actor);
        return $this->record('student',(int)$grant->student_id,$actor,(int)$grant->id,(int)$grant->version,$purpose,$choice,$noticeUid,$language,$key,$actor,$channel,$workflow);
    }

    /** Reserved for a future approved legal default-on policy; never available in this slice. */
    public function recordApprovedOptOutBasisForResolvedStudent(string $noticeUid,string $key):array {
        $this->actor(); throw new \RuntimeException('recording_default_on_policy_unavailable');
    }

    /** Current Teacher terms state for the authenticated principal. */
    public function teacherTermsState():array {
        $state=$this->teacherConsentState();
        return array(
            'available'=>(bool)$state['available'],
            'reason'=>$state['reason'],
            'accepted'=>(bool)$state['terms']['current']&&$state['terms']['decision']==='accepted',
            'accepted_at'=>$state['terms']['decided_at'],
            'notice_uid'=>$state['terms']['notice_uid'],
            'notice_version'=>$state['terms']['notice_version'],
            'language'=>$state['terms']['language'],
        );
    }

    /** Current Teacher terms, recording and research state. */
    public function teacherConsentState():array {
        $actor=$this->actor();
        try{$teacher=$this->resolveTeacher($actor);}catch(\RuntimeException $e){
            return $this->emptyTeacherState($e->getMessage());
        }
        return $this->teacherState($teacher);
    }

    /**
     * Mandatory teacher consent check for an arbitrary teacher id (e.g. admin review).
     * Requires current positive decisions for both teacher_terms and teacher_lesson_recording.
     */
    public function isTeacherMandatoryConsentAccepted(int $teacherId):bool {
        if($teacherId<1)return false;
        $terms=$this->latestDecision('teacher',$teacherId,ConsentPurposeRegistry::TEACHER_TERMS,false);
        $recording=$this->latestDecision('teacher',$teacherId,ConsentPurposeRegistry::TEACHER_RECORDING,false);
        return $terms!==null&&(string)$terms->decision_code==='accepted'&&$this->noticeIsCurrent((int)$terms->notice_version_id)
            &&$recording!==null&&(string)$recording->decision_code==='allow'&&$this->noticeIsCurrent((int)$recording->notice_version_id);
    }

    /**
     * Current Student recording and research choices for the authenticated principal.
     * Adult Students act for themselves; minors act only through a valid guardian grant.
     */
    public function studentDecisionState():array {
        $actor=$this->actor();
        try{$link=$this->studentLink($actor);}catch(\RuntimeException $e){return $this->emptyStudentState($e->getMessage());}
        if($link!==null&&(string)$link->classification==='adult'){
            return $this->studentState((int)$link->student_id,'student',null);
        }
        if($link===null&&$this->hasAnyStudentLink($actor))return $this->emptyStudentState('recording_student_principal_required');
        try{$grant=$this->resolveGuardianGrant($actor);}
        catch(\RuntimeException $e){
            if($link!==null&&in_array((string)$link->classification,array('minor','unknown'),true)){
                return $this->emptyStudentState('recording_student_capacity_unavailable');
            }
            return $this->emptyStudentState($link!==null?'recording_student_capacity_unavailable':'recording_student_principal_required');
        }
        return $this->studentState((int)$grant->student_id,'guardian',$grant);
    }

    /**
     * Lesson-scoped recording eligibility used by playback and legacy Google Meet callers.
     *
     * Consumes the single server-side consent gate: affirmative, current Teacher and
     * Student/guardian recording consent is required. Missing, declined, superseded or
     * unverifiable consent is ineligible. Research use remains a separate opt-in reported here.
     */
    public function lessonRecordingEligibility(int $lessonId):array {
        global $wpdb; $p=$wpdb->prefix.'dzn_';
        $lesson=$wpdb->get_row($wpdb->prepare("SELECT id,student_id,teacher_id FROM {$p}lessons WHERE id=%d AND archived_at IS NULL LIMIT 1",$lessonId));
        if(!$lesson)return $this->eligibility(false,'lesson_not_found',null,null);
        $verdict=(new RecordingAuthorisationGate())->playbackConsent((int)$lesson->id);
        $decisions=(array)($verdict['decisions']??array());
        $teacher=$decisions['teacher_recording']??null;
        $student=$decisions['student_recording']??($decisions['guardian_recording']??null);
        $result=$this->eligibility(!empty($verdict['authorised']),(string)($verdict['reason']??'policy_unavailable'),
            is_array($student)?($student['row']??null):null,is_array($teacher)?($teacher['row']??null):null);
        $result['research_allowed']=$this->researchUseAllowed((int)$lesson->student_id);
        return $result;
    }

    /**
     * Whether the Student (or their guardian) opted their class recordings into research use.
     *
     * Research and recording are independent purposes: a research opt-in never enables capture and
     * a recording decision never enables research. A missing decision means "not given", never yes.
     */
    public function researchUseAllowed(int $studentId):bool {
        if($studentId<1)return false;
        $student=$this->latestDecision('student',$studentId,ConsentPurposeRegistry::STUDENT_RESEARCH,false);
        $guardian=$this->latestDecision('student',$studentId,ConsentPurposeRegistry::STUDENT_RESEARCH,true);
        $decision=$student;
        if($guardian!==null&&($decision===null
            ||(string)$guardian->decided_at>(string)$decision->decided_at
            ||((string)$guardian->decided_at===(string)$decision->decided_at&&(int)$guardian->id>(int)$decision->id)))$decision=$guardian;
        if($decision===null)return false;
        return in_array((string)$decision->decision_code,array('opt_in','allow'),true);
    }

    /**
     * Whether an explicit Student or guardian recording decision exists.
     *
     * Under consent-first policy, absence of a decision is not consent. This probe remains useful
     * for surfacing legacy recordings captured before the policy change.
     */
    public function hasExplicitStudentRecordingDecision(int $studentId): bool {
        if ($studentId < 1) return false;
        if ($this->latestDecision('student', $studentId, ConsentPurposeRegistry::STUDENT_RECORDING, false) !== null) return true;
        return $this->latestDecision('student', $studentId, ConsentPurposeRegistry::STUDENT_RECORDING, true) !== null;
    }

    /** Current published notice for a supported audience, or null when none is approved. */
    public function publishedNotice(string $audience,string $language):?array {
        $audiences=array(
            self::AUDIENCE_TEACHER_TERMS,self::AUDIENCE_TEACHER_RECORDING,self::AUDIENCE_TEACHER_RESEARCH,
            self::AUDIENCE_STUDENT_RECORDING,self::AUDIENCE_STUDENT_RESEARCH,self::AUDIENCE_PRIVACY_TERMS,
        );
        if(!in_array($audience,$audiences,true))throw new \InvalidArgumentException('recording_notice_audience_invalid');
        if(!in_array($language,array('en','fa'),true))throw new \InvalidArgumentException('recording_decision_language_invalid');
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $row=$wpdb->get_row($wpdb->prepare("SELECT uid,audience_code,language_code,version_number,body_text,published_at,expires_at FROM {$p}recording_notice_versions WHERE audience_code=%s AND language_code=%s AND publication_state='published' AND approval_state='approved' AND published_at IS NOT NULL AND published_at<=%s AND (expires_at IS NULL OR expires_at>%s) AND withdrawn_at IS NULL ORDER BY version_number DESC LIMIT 1",$audience,$language,$now,$now));
        return $row?array('uid'=>(string)$row->uid,'audience'=>(string)$row->audience_code,'language'=>(string)$row->language_code,'version'=>(int)$row->version_number,'body'=>(string)$row->body_text,'published_at'=>(string)$row->published_at,'expires_at'=>$row->expires_at):null;
    }

    /** Guardian authority reference for the authenticated guardian, without exposing the minor. */
    public function guardianAuthorityState():array {
        $actor=(int)get_current_user_id();
        if($actor<1||!is_user_logged_in())return array('available'=>false,'reason'=>'recording_authenticated_principal_required');
        try{$grant=$this->resolveGuardianGrant($actor);}catch(\RuntimeException $e){return array('available'=>false,'reason'=>$e->getMessage());}
        return array('available'=>true,'reason'=>null,'grant_id'=>(int)$grant->id,'version'=>(int)$grant->version,'student_id'=>(int)$grant->student_id);
    }

    private function assertPurposeSubject(string $purpose,string $subject):void {
        if(!ConsentPurposeRegistry::has($purpose))throw new \InvalidArgumentException('recording_decision_purpose_invalid');
        $scope=(string)ConsentPurposeRegistry::get($purpose)['subject_scope'];
        if($scope!==$subject&&$scope!=='any')throw new \InvalidArgumentException('recording_decision_purpose_invalid');
    }

    private function record(string $subjectType,int $subjectId,?int $guardianActor,?int $grantId,?int $grantVersion,string $purpose,string $choice,string $noticeUid,string $language,string $key,int $actor,string $channel,string $workflow):array {
        global $wpdb; $p=$wpdb->prefix.'dzn_'; $keyDigest=$this->digest('command:'.$key); $now=gmdate('Y-m-d H:i:s');
        if($key===''||!preg_match('/^[A-Za-z0-9:_-]{12,160}$/D',$key))throw new \InvalidArgumentException('recording_decision_key_required');
        if(!in_array($language,array('en','fa'),true))throw new \InvalidArgumentException('recording_decision_language_invalid');
        if(!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/D',$noticeUid))throw new \RuntimeException('recording_notice_unavailable');
        $channel=$this->code($channel,'portal_settings');
        $workflow=$this->code($workflow,'portal_consent');
        $encoded=wp_json_encode(array('v'=>3,'actor'=>$actor,'subject_type'=>$subjectType,'subject_id'=>$subjectId,'guardian_actor'=>$guardianActor,'guardian_grant'=>$grantId,'guardian_version'=>$grantVersion,'purpose'=>$purpose,'choice'=>$choice,'notice'=>$noticeUid,'language'=>$language,'channel'=>$channel,'workflow'=>$workflow));
        if($encoded===false)throw new \InvalidArgumentException('recording_decision_payload_invalid');
        $payload=$this->digest($encoded);
        if($wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('recording_decision_transaction_failed');
        try {
            if($subjectType==='student'){
                if($guardianActor!==null)$this->lockGuardianStudent($subjectId,$guardianActor,(int)$grantId);
                else $this->lockAdultStudent($subjectId,$actor);
            } else $this->lockTeacher($subjectId,$actor);
            $prior=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_decision_commands WHERE command_key_digest=%s FOR UPDATE",$keyDigest));
            if($prior){
                if(!hash_equals((string)$prior->command_payload_digest,$payload))throw new \RuntimeException('recording_decision_replay_conflict');
                $stored=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_decisions WHERE id=%d FOR UPDATE",(int)$prior->result_decision_id));
                if(!$stored||(string)$prior->result_state!==$choice||(string)$stored->subject_type!==$subjectType||(int)$stored->subject_id!==$subjectId||(string)$stored->purpose_code!==$purpose||(string)$stored->decision_code!==$choice||(string)$stored->notice_uid!==$noticeUid||(string)$stored->notice_language_code!==$language)throw new \RuntimeException('recording_decision_replay_conflict');
                if($wpdb->query('COMMIT')===false)throw new \RuntimeException('recording_decision_transaction_failed');
                return array('decision_id'=>(int)$stored->id,'state'=>(string)$stored->decision_code,'decided_at'=>(string)$stored->decided_at,'idempotent'=>true);
            }
            $notice=$this->noticeForDecision($noticeUid,$language,$subjectType,$purpose);
            $previous=$this->latestDecision($subjectType,$subjectId,$purpose,$guardianActor!==null);
            $withdrawal=ConsentPurposeRegistry::isWithdrawal($purpose,$choice)&&$previous!==null&&ConsentPurposeRegistry::isPositive($purpose,(string)$previous->decision_code)?(int)$previous->id:null;
            $inserted=$wpdb->insert($p.'recording_decisions',array(
                'uid'=>Identifier::uid(),'subject_type'=>$subjectType,'subject_id'=>$subjectId,
                'guardian_actor_user_id'=>$guardianActor,'guardian_authority_grant_id'=>$grantId,'guardian_authority_version'=>$grantVersion,
                'purpose_code'=>$purpose,'decision_code'=>$choice,
                'notice_version_id'=>(int)$notice->id,'notice_uid'=>(string)$notice->uid,
                'notice_audience_code'=>(string)$notice->audience_code,'notice_language_code'=>(string)$notice->language_code,
                'notice_version_number'=>(int)$notice->version_number,'notice_text_digest'=>(string)$notice->text_digest,
                'consent_statement_digest'=>(string)$notice->text_digest,
                'evidence_key_version'=>self::EVIDENCE_KEY_VERSION,'evidence_digest'=>$this->digest('decision:'.$payload.':'.$now),
                'evidence_action'=>'explicit_submission','collection_channel'=>$channel,'workflow_code'=>$workflow,
                'scope_code'=>ConsentPurposeRegistry::scopeCode($purpose),
                'supersedes_decision_id'=>$previous?(int)$previous->id:null,'withdrawal_of_decision_id'=>$withdrawal,
                'effective_from'=>$now,'effective_until'=>null,
                'decided_at'=>$now,'decided_by_user_id'=>$actor,'created_at'=>$now,
            ));
            if($inserted===false)throw new \RuntimeException('recording_decision_persistence_failed');
            $id=(int)$wpdb->insert_id; if($id<1)throw new \RuntimeException('recording_decision_persistence_failed');
            if($wpdb->insert($p.'recording_decision_commands',array('uid'=>Identifier::uid(),'domain'=>self::DOMAIN,'operation'=>'record','command_key_digest'=>$keyDigest,'command_payload_digest'=>$payload,'result_decision_id'=>$id,'result_state'=>$choice,'created_at'=>$now,'created_by'=>$actor))===false)throw new \RuntimeException('recording_decision_command_persistence_failed');
            if((int)$wpdb->insert_id<1)throw new \RuntimeException('recording_decision_command_persistence_failed');
            if($wpdb->query('COMMIT')===false)throw new \RuntimeException('recording_decision_transaction_failed');
            do_action('dzn_consent_decision_recorded',$subjectType,$subjectId,$purpose,$choice,$id);
            return array('decision_id'=>$id,'state'=>$choice,'decided_at'=>$now,'idempotent'=>false);
        } catch(\Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
    }

    private function noticeForDecision(string $noticeUid,string $language,string $subjectType,string $purpose):object {
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $audience=ConsentPurposeRegistry::audience($purpose);
        $notice=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_notice_versions WHERE uid=%s AND language_code=%s AND audience_code=%s AND publication_state='published' AND approval_state='approved' AND published_at IS NOT NULL AND published_at<=%s AND (expires_at IS NULL OR expires_at>%s) AND withdrawn_at IS NULL FOR UPDATE",$noticeUid,$language,$audience,$now,$now));
        if(!$notice||(string)$notice->audience_code!==$audience)throw new \RuntimeException('recording_notice_unavailable');
        if(!$this->noticeVersionIsCurrent($audience,$language,(int)$notice->version_number))throw new \RuntimeException('recording_notice_unavailable');
        return $notice;
    }

    private function noticeVersionIsCurrent(string $audience,string $language,int $version):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        return(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}recording_notice_versions WHERE audience_code=%s AND language_code=%s AND version_number>%d AND publication_state='published' AND approval_state='approved' AND published_at IS NOT NULL AND published_at<=%s AND (expires_at IS NULL OR expires_at>%s) AND withdrawn_at IS NULL",$audience,$language,$version,$now,$now))===0;
    }

    private function actor():int{$id=(int)get_current_user_id();if($id<1||!is_user_logged_in())throw new \RuntimeException('recording_authenticated_principal_required');return $id;}

    private function resolveTeacher(int $user):int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=(array)$wpdb->get_col($wpdb->prepare("SELECT l.teacher_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teachers t ON t.id=l.teacher_id WHERE l.wordpress_user_id=%d AND l.status='active' AND l.revoked_at IS NULL AND t.status='active' AND t.archived_at IS NULL",$user));
        if(count($rows)===0)throw new \RuntimeException('recording_teacher_principal_required');
        if(count($rows)!==1)throw new \RuntimeException('recording_teacher_principal_ambiguous');
        return(int)$rows[0];
    }

    private function studentLink(int $user):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT l.student_id,c.classification FROM {$p}student_principal_links l INNER JOIN {$p}students s ON s.id=l.student_id LEFT JOIN {$p}student_acceptance_capacity_classifications c ON c.id=s.current_acceptance_capacity_classification_id AND c.student_id=s.id WHERE l.wordpress_user_id=%d AND l.status='active' AND l.active_slot=1 AND l.revoked_at IS NULL AND s.status='active' AND s.archived_at IS NULL",$user));
        if(count($rows)===0)return null;
        if(count($rows)!==1)throw new \RuntimeException('recording_student_principal_ambiguous');
        return$rows[0];
    }

    /** @return array{0:int,1:?int,2:?int,3:?int} studentId, guardianActor, grantId, grantVersion */
    private function resolveStudentDecisionAuthority(int $actor):array{
        $link=$this->studentLink($actor);
        if($link!==null){
            if((string)$link->classification!=='adult')throw new \RuntimeException('recording_student_capacity_unavailable');
            return array((int)$link->student_id,null,null,null);
        }
        if($this->hasAnyStudentLink($actor))throw new \RuntimeException('recording_student_principal_required');
        try{$grant=$this->resolveGuardianGrant($actor);}catch(\RuntimeException $e){
            if($e->getMessage()==='recording_guardian_authority_required'&&!$this->hasAnyGuardianGrant($actor))throw new \RuntimeException('recording_student_principal_required');
            throw $e;
        }
        return array((int)$grant->student_id,$actor,(int)$grant->id,(int)$grant->version);
    }

    private function hasAnyStudentLink(int $user):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}student_principal_links WHERE wordpress_user_id=%d",$user))>0;
    }

    private function hasAnyGuardianGrant(int $user):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$p}student_acceptance_authority_grants WHERE acting_wordpress_user_id=%d AND authority_type='guardian_representative' AND authority_scope=%s",$user,self::GUARDIAN_SCOPE))>0;
    }

    private function resolveGuardianGrant(int $actor):object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT g.id,g.student_id,g.version,c.classification FROM {$p}student_acceptance_authority_grants g INNER JOIN {$p}students s ON s.id=g.student_id LEFT JOIN {$p}student_acceptance_capacity_classifications c ON c.id=s.current_acceptance_capacity_classification_id AND c.student_id=s.id WHERE g.acting_wordpress_user_id=%d AND g.authority_type='guardian_representative' AND g.authority_scope=%s AND g.state='active' AND g.active_slot=1 AND g.effective_from<=%s AND (g.effective_until IS NULL OR g.effective_until>%s) AND s.status='active' AND s.archived_at IS NULL",$actor,self::GUARDIAN_SCOPE,$now,$now));
        if(count($rows)===0)throw new \RuntimeException('recording_guardian_authority_required');
        if(count($rows)!==1)throw new \RuntimeException('recording_guardian_authority_ambiguous');
        if((string)$rows[0]->classification!=='minor')throw new \RuntimeException('recording_guardian_authority_invalid');
        return$rows[0];
    }

    private function lockTeacher(int $teacher,int $actor):void{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=(array)$wpdb->get_col($wpdb->prepare("SELECT l.teacher_id FROM {$p}teacher_principal_links l INNER JOIN {$p}teachers t ON t.id=l.teacher_id WHERE l.wordpress_user_id=%d AND l.teacher_id=%d AND l.status='active' AND l.revoked_at IS NULL AND t.status='active' AND t.archived_at IS NULL FOR UPDATE",$actor,$teacher));
        if(count($rows)===0)throw new \RuntimeException('recording_teacher_principal_required');
        if(count($rows)!==1)throw new \RuntimeException('recording_teacher_principal_ambiguous');
    }

    private function lockAdultStudent(int $student,int $actor):void{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT s.id,c.classification FROM {$p}student_principal_links l INNER JOIN {$p}students s ON s.id=l.student_id LEFT JOIN {$p}student_acceptance_capacity_classifications c ON c.id=s.current_acceptance_capacity_classification_id AND c.student_id=s.id WHERE l.wordpress_user_id=%d AND l.student_id=%d AND l.status='active' AND l.active_slot=1 AND l.revoked_at IS NULL AND s.status='active' AND s.archived_at IS NULL FOR UPDATE",$actor,$student));
        if(count($rows)===0)throw new \RuntimeException('recording_student_principal_required');
        if(count($rows)!==1)throw new \RuntimeException('recording_student_principal_ambiguous');
        if((string)$rows[0]->classification!=='adult')throw new \RuntimeException('recording_student_capacity_unavailable');
    }

    private function lockGuardianStudent(int $student,int $actor,int $grantId):void{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT g.id,g.version,s.id student_id,c.classification FROM {$p}student_acceptance_authority_grants g INNER JOIN {$p}students s ON s.id=g.student_id LEFT JOIN {$p}student_acceptance_capacity_classifications c ON c.id=s.current_acceptance_capacity_classification_id AND c.student_id=s.id WHERE g.id=%d AND g.student_id=%d AND g.acting_wordpress_user_id=%d AND g.authority_type='guardian_representative' AND g.authority_scope=%s AND g.state='active' AND g.active_slot=1 AND g.effective_from<=%s AND (g.effective_until IS NULL OR g.effective_until>%s) AND s.status='active' AND s.archived_at IS NULL FOR UPDATE",$grantId,$student,$actor,self::GUARDIAN_SCOPE,$now,$now));
        if(count($rows)!==1)throw new \RuntimeException('recording_guardian_authority_required');
        if((string)$rows[0]->classification!=='minor')throw new \RuntimeException('recording_guardian_authority_invalid');
    }

    private function eligibility(bool $eligible,?string $reason,?object $student,?object $teacher):array{
        return array(
            'eligible'=>$eligible,'reason'=>$reason,'evaluated_at'=>gmdate('Y-m-d H:i:s'),
            'student_decision_id'=>$student?(int)$student->id:null,
            'student_notice_uid'=>$student?(string)$student->notice_uid:null,
            'student_notice_version'=>$student?(int)$student->notice_version_number:null,
            'teacher_decision_id'=>$teacher?(int)$teacher->id:null,
            'teacher_notice_uid'=>$teacher?(string)$teacher->notice_uid:null,
            'teacher_notice_version'=>$teacher?(int)$teacher->notice_version_number:null,
            'research_export_enabled'=>self::RESEARCH_EXPORT_ENABLED,
        );
    }

    private function latestDecision(string $subjectType,int $subjectId,string $purpose,bool $guardian):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $guardianSql=$guardian?'IS NOT NULL':'IS NULL';
        return$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}recording_decisions WHERE subject_type=%s AND subject_id=%d AND purpose_code=%s AND guardian_actor_user_id {$guardianSql} ORDER BY decided_at DESC,id DESC LIMIT 1",$subjectType,$subjectId,$purpose));
    }

    private function noticeIsCurrent(int $noticeId):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $row=$wpdb->get_row($wpdb->prepare("SELECT audience_code,language_code,version_number FROM {$p}recording_notice_versions WHERE id=%d AND publication_state='published' AND approval_state='approved' AND published_at IS NOT NULL AND published_at<=%s AND (expires_at IS NULL OR expires_at>%s) AND withdrawn_at IS NULL",$noticeId,$now,$now));
        if(!$row)return false;
        return$this->noticeVersionIsCurrent((string)$row->audience_code,(string)$row->language_code,(int)$row->version_number);
    }

    private function teacherState(int $teacher):array{
        $terms=$this->latestDecision('teacher',$teacher,ConsentPurposeRegistry::TEACHER_TERMS,false);
        $recording=$this->latestDecision('teacher',$teacher,ConsentPurposeRegistry::TEACHER_RECORDING,false);
        $research=$this->latestDecision('teacher',$teacher,ConsentPurposeRegistry::TEACHER_RESEARCH,false);
        $privacy=$this->latestDecision('teacher',$teacher,ConsentPurposeRegistry::PRIVACY_TERMS,false);
        return array(
            'available'=>true,'reason'=>null,'teacher_id'=>$teacher,'authority'=>'teacher',
            'terms'=>$this->decisionState($terms,ConsentPurposeRegistry::TEACHER_TERMS),
            'recording'=>$this->decisionState($recording,ConsentPurposeRegistry::TEACHER_RECORDING),
            'research'=>$this->decisionState($research,ConsentPurposeRegistry::TEACHER_RESEARCH),
            'privacy'=>$this->decisionState($privacy,ConsentPurposeRegistry::PRIVACY_TERMS),
        );
    }

    private function studentState(int $studentId,string $authority,?object $grant):array{
        $guardian=$authority==='guardian';
        $recording=$this->latestDecision('student',$studentId,ConsentPurposeRegistry::STUDENT_RECORDING,$guardian);
        $research=$this->latestDecision('student',$studentId,ConsentPurposeRegistry::STUDENT_RESEARCH,$guardian);
        $privacy=$this->latestDecision('student',$studentId,ConsentPurposeRegistry::PRIVACY_TERMS,$guardian);
        return array(
            'available'=>true,'reason'=>null,'student_id'=>$studentId,'authority'=>$authority,
            'guardian_grant_id'=>$grant?(int)$grant->id:null,
            'guardian_grant_version'=>$grant?(int)$grant->version:null,
            'capture_eligible'=>$recording!==null&&(string)$recording->decision_code==='allow'&&$this->noticeIsCurrent((int)$recording->notice_version_id),
            'research_allowed'=>$this->researchUseAllowed($studentId),
            'recording'=>$this->decisionState($recording,ConsentPurposeRegistry::STUDENT_RECORDING),
            'research'=>$this->decisionState($research,ConsentPurposeRegistry::STUDENT_RESEARCH),
            'privacy'=>$this->decisionState($privacy,ConsentPurposeRegistry::PRIVACY_TERMS),
            'research_export_enabled'=>self::RESEARCH_EXPORT_ENABLED,
        );
    }

    private function decisionState(?object $row,string $purpose):array{
        if($row===null)return array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false);
        $current=$this->noticeIsCurrent((int)$row->notice_version_id);
        return array(
            'decision'=>(string)$row->decision_code,'decided_at'=>(string)$row->decided_at,
            'notice_uid'=>(string)$row->notice_uid,'notice_version'=>(int)$row->notice_version_number,
            'language'=>(string)$row->notice_language_code,'decision_id'=>(int)$row->id,
            'current'=>$current,'positive'=>$current&&ConsentPurposeRegistry::isPositive($purpose,(string)$row->decision_code),
            'guardian_actor_user_id'=>$row->guardian_actor_user_id!==null?(int)$row->guardian_actor_user_id:null,
            'guardian_authority_grant_id'=>$row->guardian_authority_grant_id!==null?(int)$row->guardian_authority_grant_id:null,
            'withdrawal_of_decision_id'=>$row->withdrawal_of_decision_id!==null?(int)$row->withdrawal_of_decision_id:null,
        );
    }

    private function emptyTeacherState(string $reason):array{
        return array('available'=>false,'reason'=>$reason,'teacher_id'=>null,'authority'=>'teacher',
            'terms'=>array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false),
            'recording'=>array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false),
            'research'=>array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false),
            'privacy'=>array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false));
    }

    private function emptyStudentState(string $reason):array{
        $empty=array('decision'=>null,'decided_at'=>null,'notice_uid'=>null,'notice_version'=>null,'language'=>null,'decision_id'=>null,'current'=>false,'positive'=>false);
        return array('available'=>false,'reason'=>$reason,'student_id'=>null,'authority'=>null,'guardian_grant_id'=>null,'guardian_grant_version'=>null,'capture_eligible'=>false,'recording'=>$empty,'research'=>$empty,'privacy'=>$empty,'research_export_enabled'=>self::RESEARCH_EXPORT_ENABLED);
    }

    private function code(string $value,string $fallback):string{
        $value=sanitize_key($value);
        return preg_match('/^[a-z0-9_]{3,48}$/D',$value)===1?$value:$fallback;
    }

    private function digest(string $value):string{return hash('sha256',self::EVIDENCE_KEY_VERSION."\n".$value);}
}
