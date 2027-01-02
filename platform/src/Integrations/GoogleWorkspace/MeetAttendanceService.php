<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\{CanonicalAttendanceIdempotency,CanonicalAttendanceIdentityService,CanonicalAttendanceIntakeService,CanonicalAttendanceRule,CanonicalAttendanceSettlementSystemActor,ProviderEvidenceSystemActor};
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Maps official Meet participant sessions to the canonical lesson.
 *
 * Signed-in participants expose only `users/{id}`. A Meet account therefore contributes qualifying
 * attendance only after an administrator records that account in the Phase-P participant identity
 * registry. Anonymous/phone guests expose only a display name and are retained as unverified
 * evidence for administrator reconciliation. Nothing here marks a lesson completed.
 */
final class MeetAttendanceService {
    private const MAX_SESSIONS=500;
    /** Codes already raised or resolved in this run, so a busy classroom costs one query each. */
    private array $alertCache=array();

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?GoogleWorkspaceApiClient $api=null,
        private ?CanonicalAttendanceIntakeService $intake=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?MeetIntroAttendanceService $introSettlement=null,
        private ?MeetAlertService $alerts=null,
        private ?MeetOrganizerAuthority $organizer=null,
        private ?IntroAttendanceEvidenceService $evidence=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->api??=new GoogleWorkspaceApiClient($this->repository);
        $this->intake??=new CanonicalAttendanceIntakeService();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->introSettlement??=new MeetIntroAttendanceService();
        $this->alerts??=new MeetAlertService($this->repository);
        $this->organizer??=new MeetOrganizerAuthority($this->repository,$this->identities);
        $this->evidence??=new IntroAttendanceEvidenceService($this->repository,$this->identities);
    }

    /** Discover participants and participant sessions for one reconciled conference. */
    public function reconcileClassroom(int $classroomId,?string $conferenceRecordName=null):array{
        $classroom=$this->repository->classroom($classroomId);
        if(!$classroom)return array('reconciled'=>false,'reason'=>'classroom_required');
        $isBooking=(int)$classroom->lesson_id<1&&(int)($classroom->booking_confirmation_id??0)>0;
        if((int)$classroom->lesson_id<1&&!$isBooking)return array('reconciled'=>false,'reason'=>'classroom_without_lesson');
        $boundRecords=array();
        if($isBooking){
            $occurrence=$this->evidence->occurrenceForClassroom($classroom);
            if($occurrence===null)return array('reconciled'=>false,'reason'=>'booking_occurrence_unavailable');
            $boundRecords=(array)($occurrence['records']??array());
            if($boundRecords===array())return array('reconciled'=>false,'reason'=>'conference_record_required');
            if($conferenceRecordName!==null){
                $requestedName=GoogleWorkspaceClassroomRule::conferenceRecordName($conferenceRecordName);
                $record=null;
                foreach($boundRecords as$candidate){
                    if((string)($candidate->conference_record_name??'')===$requestedName){$record=$candidate;break;}
                }
                if(!$record)return array('reconciled'=>false,'reason'=>'conference_record_not_occurrence_bound');
            }else{
                $record=$boundRecords[count($boundRecords)-1];
            }
        }else{
            $record=$conferenceRecordName!==null
                ?$this->repository->conferenceRecordByName(GoogleWorkspaceClassroomRule::conferenceRecordName($conferenceRecordName))
                :$this->repository->conferenceRecordForClassroom($classroomId);
        }
        if(!$record)return array('reconciled'=>false,'reason'=>'conference_record_required');
        if((int)$record->classroom_id!==$classroomId)return array('reconciled'=>false,'reason'=>'conference_record_classroom_mismatch');
        $participants=$this->api->listParticipants((string)$record->conference_record_name);
        if($participants['status']<200||$participants['status']>=300)return array('reconciled'=>false,'reason'=>'participants_unavailable','response'=>$participants);
        $sessions=0;$ingested=0;$deferred=0;$bookingMapped=0;
        $discovered=array();
        foreach((array)($participants['body']['participants']??array()) as $participant){
            if(!is_array($participant))continue;
            $shape=$this->participantShape($participant);
            if($shape===null)continue;
            $list=$this->api->listParticipantSessions((string)($participant['name']??''));
            if($list['status']<200||$list['status']>=300)continue;
            foreach((array)($list['body']['participantSessions']??array()) as $session){
                if(!is_array($session)||$sessions>=self::MAX_SESSIONS)continue;
                $sessions++;
                $row=$this->upsertSession($classroom,$record,$shape,$session);
                if($row===null)continue;
                $discovered[]=array('row'=>$row,'shape'=>$shape);
            }
        }
        // Retire legacy rows first; a retirement failure blocks claims and evidence until the
        // revocation and its audit commit atomically. Then resolve one organizer decision bound to
        // the organizer connection active during this occurrence and use it for claims/ingestion.
        $retirement=$this->learnLiaison($classroom);
        if(empty($retirement['ok'])){
            $reason=(string)($retirement['reason']??'legacy_liaison_retirement_failed');
            $this->alert($classroom,'attendance_liaison_unresolved',$reason,'Legacy organizer liaison retirement failed; claims and attendance are blocked until retirement and its audit commit.');
            return array('reconciled'=>false,'reason'=>$reason,'blocked'=>true,'sessions'=>$sessions,'conference_record_id'=>(int)$record->id);
        }
        $organizerState=$isBooking
            ?$this->organizer->forOccurrence((int)$classroom->id,(string)$classroom->starts_at_utc,(string)$classroom->ends_at_utc,CanonicalAttendanceRule::RULE_VERSION,MeetOrganizerAuthority::conferenceSpans($boundRecords))
            :$this->organizerState($classroom,$record);
        if(empty($organizerState['defer'])&&!empty($organizerState['liaison']))$this->clearAlert($classroom,'attendance_liaison_unresolved');
        $claimService=new MeetAttendanceClaimService($this->repository,$this->identities,$this->organizer);
        $claimMapping=$claimService->autoMap($classroom,$organizerState);
        foreach($discovered as $item){
            $row=$item['row'];$shape=$item['shape'];
            if($isBooking){
                if($this->mapBookingSession($row,$shape)==='mapped')$bookingMapped++;
                else $deferred++;
                continue;
            }
            $mapping=$this->repository->verifiedAttendanceMapping($shape['account_digest']);
            $intake=$this->maybeIngest($classroom,$row,$shape,$mapping,$organizerState);
            if($intake==='ingested')$ingested++;
            if($intake==='deferred')$deferred++;
        }
        $result=array('reconciled'=>true,'sessions'=>$sessions,'conference_record_id'=>(int)$record->id);
        if($isBooking){
            $result['booking_mapped']=$bookingMapped;
            $result['booking_deferred']=$deferred;
            $result['claim_mapping']=$claimMapping;
            // The booking Lesson does not exist until the outcome is recorded, so the introductory
            // adapter re-assesses the durable participant sessions and records the delivered
            // outcome directly instead of entering Phase P.
            $result['auto_settlement']=$this->introSettlement->settleClassroom((int)$classroom->id);
            return $result;
        }
        $result['canonical_ingested']=$ingested;
        $result['deferred']=$deferred;
        return $result;
    }

    private function participantShape(array $participant):?array{
        $name=trim((string)($participant['name']??''));
        if($name==='')return null;
        $signed=$participant['signedinUser']??null;
        $anonymous=$participant['anonymousUser']??null;
        $phone=$participant['phoneUser']??null;
        if(is_array($signed)&&trim((string)($signed['user']??''))!==''){
            $account=trim((string)$signed['user']);
            // The identity registry is keyed by the canonical attendance evidence digest, never
            // by an adapter-local hash. Using a different digest made every verified Meet mapping
            // unreachable, so automatic attendance was always deferred.
            return array('type'=>'signedin','account_key'=>$account,'account_digest'=>CanonicalAttendanceIdempotency::evidence($account),'display_name'=>trim((string)($signed['displayName']??'')),'participant_name'=>$name);
        }
        if(is_array($anonymous)){
            $display=trim((string)($anonymous['displayName']??''));
            return array('type'=>'anonymous','account_key'=>'anonymous:'.$name,'account_digest'=>hash('sha256','dzn-meet-guest:'.$name),'display_name'=>$display,'participant_name'=>$name);
        }
        if(is_array($phone)){
            $display=trim((string)($phone['displayName']??''));
            return array('type'=>'phone','account_key'=>'phone:'.$name,'account_digest'=>hash('sha256','dzn-meet-phone:'.$name),'display_name'=>$display,'participant_name'=>$name);
        }
        return null;
    }

    private function upsertSession(object $classroom,object $record,array $shape,array $session):?object{
        $name=trim((string)($session['name']??''));
        if($name==='')return null;
        $join=GoogleWorkspaceClassroomRule::fromRfc3339((string)($session['startTime']??''));
        $leave=GoogleWorkspaceClassroomRule::fromRfc3339((string)($session['endTime']??''));
        $existing=$this->repository->participantSession($name);
        if($existing){
            $update=array(
                'leave_at_utc'=>$leave?:$existing->leave_at_utc,
                'observed_at'=>gmdate('Y-m-d H:i:s'),
            );
            if(($existing->join_at_utc===null||$existing->join_at_utc==='')&&$join!==null)$update['join_at_utc']=$join;
            // Repair rows written by the retired adapter digest so a verified mapping recorded
            // before this fix can be re-resolved from the canonical registry.
            if((string)($existing->participant_account_digest??'')!==(string)$shape['account_digest'])$update['participant_account_digest']=$shape['account_digest'];
            if((string)($existing->participant_type??'')!==(string)$shape['type'])$update['participant_type']=$shape['type'];
            $this->repository->updateParticipantSession((int)$existing->id,$update,array('id'=>(int)$existing->id));
            return $this->repository->participantSession($name);
        }
        $id=$this->repository->insertParticipantSession(array(
            'uid'=>Identifier::uid(),'classroom_id'=>(int)$classroom->id,
            'conference_record_id'=>(int)$record->id,'participant_name'=>$shape['participant_name'],
            'participant_type'=>$shape['type'],'participant_account_digest'=>$shape['account_digest'],
            'participant_session_name'=>$name,'join_at_utc'=>$join,'leave_at_utc'=>$leave,
            'observed_at'=>gmdate('Y-m-d H:i:s'),'mapped_role'=>null,'mapped_participant_id'=>null,
            'mapping_state'=>'unverified','created_at'=>gmdate('Y-m-d H:i:s'),
        ));
        $row=$this->repository->participantSession($name);
        return $row?:($id>0?(object)array('id'=>$id,'participant_session_name'=>$name):null);
    }

    /**
     * Map one booking participant session for observability.
     *
     * Booking classrooms never enter Phase P; the introductory settlement re-resolves the exact
     * teacher/student from the durable registry itself. This state is operational visibility only.
     */
    private function mapBookingSession(object $row,array $shape):string{
        $id=(int)$row->id;
        if((string)$shape['type']!=='signedin'){
            $this->repository->updateParticipantSession($id,array('mapping_state'=>'unmapped','mapped_role'=>null,'mapped_participant_id'=>null),array('id'=>$id));
            return 'deferred';
        }
        $teacher=CanonicalAttendanceIdentityService::resolve($this->identities->mappingsForAccount('google_meet',(string)$shape['account_digest'],'teacher'));
        $student=CanonicalAttendanceIdentityService::resolve($this->identities->mappingsForAccount('google_meet',(string)$shape['account_digest'],'student'));
        $teacherResolved=$teacher['state']==='resolved';
        $studentResolved=$student['state']==='resolved';
        if($teacherResolved!==$studentResolved){
            $role=$teacherResolved?'teacher':'student';
            $participantId=(int)($teacherResolved?$teacher['participant_id']:$student['participant_id']);
            $this->repository->updateParticipantSession($id,array('mapping_state'=>'verified_booking','mapped_role'=>$role,'mapped_participant_id'=>$participantId),array('id'=>$id));
            return 'mapped';
        }
        $this->repository->updateParticipantSession($id,array(
            'mapping_state'=>($teacherResolved&&$studentResolved)?'ambiguous':'unmapped',
            'mapped_role'=>null,'mapped_participant_id'=>null,
        ),array('id'=>$id));
        return 'deferred';
    }

    /**
     * Presence policy ingestion: every participant session is admitted as evidence.
     *
     * Identity no longer decides attendance. A verified mapping only supplies the canonical role; an
     * unattributed participant is stored as `attendee`. The organizer/liaison account is never
     * evidence, and a class whose companion join cannot be attributed yet is deferred rather than
     * counted, so the liaison can never help reach the two-person threshold.
     */
    private function maybeIngest(object $classroom,object $row,array $shape,?object $mapping,?array $organizerState=null):string{
        $digest=(string)($shape['account_digest']??'');
        $organizerState??=$this->organizerState($classroom);
        if(!empty($organizerState['defer'])){
            $reason=(string)($organizerState['reason']??MeetOrganizerAuthority::REASON_AUTHORITY);
            $detail=$reason===MeetOrganizerAuthority::REASON_SPACE||$reason===MeetOrganizerAuthority::REASON_CONFERENCE
                ?MeetOrganizerAuthority::MANUAL_REVIEW_GUIDANCE
                :($reason===MeetOrganizerAuthority::REASON_LIAISON
                    ?'Organizer identity for this occurrence is not independently verified, so automatic attendance cannot count participants. Verify the organizer account and record it with organizer liaison mapping, or confirm attendance manually from the class / Attendance review.'
                    :($reason===MeetOrganizerAuthority::REASON_COMPANION||$reason===MeetOrganizerAuthority::REASON_STALE||$reason===MeetOrganizerAuthority::REASON_OCCURRENCE
                        ?'The recording companion joined but the organizer identity for this occurrence is not independently verified, so attendance cannot be counted.'
                        :'Organizer or companion state is not safely verified, so attendance cannot be counted.'));
            $this->alert($classroom,'attendance_liaison_unresolved',$reason,$detail);
            $this->repository->updateParticipantSession((int)$row->id,array(
                'mapping_state'=>'liaison_unresolved','mapped_role'=>null,'mapped_participant_id'=>null,
            ),array('id'=>(int)$row->id));
            return 'deferred';
        }
        $liaison=(array)($organizerState['liaison']??array());
        if($digest!==''&&in_array($digest,$liaison,true)){
            $this->repository->updateParticipantSession((int)$row->id,array(
                'mapping_state'=>'liaison','mapped_role'=>null,'mapped_participant_id'=>null,
            ),array('id'=>(int)$row->id));
            return 'deferred';
        }
        $verified=$mapping&&(string)$mapping->state==='verified'&&in_array((string)$mapping->participant_role,array('teacher','student'),true);
        $role=$verified?(string)$mapping->participant_role:'attendee';
        $participantId=$verified?(int)$mapping->participant_id:null;
        if(!ProviderEvidenceSystemActor::isConfigured()){
            $this->alert($classroom,'attendance_actor_unconfigured','provider_evidence_system_actor_missing','Provision the provider evidence system actor (wp dzn-meet provision) so Meet participant evidence can be ingested.');
            $this->repository->updateParticipantSession((int)$row->id,array(
                'mapping_state'=>'verified_intake_deferred','mapped_role'=>$verified?$role:null,'mapped_participant_id'=>$participantId,
            ),array('id'=>(int)$row->id));
            return 'deferred';
        }
        $this->clearAlert($classroom,'attendance_actor_unconfigured');
        // One Meet session is observed repeatedly: once while it is still open, then again after it
        // ends with a real leave instant. The event key must therefore describe the substantive
        // facts, not just the session name. Keying by name alone made every later observation a
        // changed-context conflict, so only the first — often still-open, hence excluded — reading
        // could ever count and a class could never settle.
        $payloadKey=hash('sha256',(string)wp_json_encode(array($shape['account_digest'],$row->join_at_utc,$row->leave_at_utc),JSON_UNESCAPED_SLASHES) ?: '');
        // Always present the pre-upgrade unsuffixed base identity to canonical intake. Intake
        // validates base ownership, occurrence/schedule binding and frozen policy inside the
        // locked occurrence transaction before deciding exact replay, v3 role enrichment or
        // conflict; the adapter never derives an enrichment suffix from an unscoped lookup.
        $eventKey='meet-session:'.(string)$row->participant_session_name.':'.substr($payloadKey,0,16);
        $key='meet-attendance-'.substr(CanonicalAttendanceIdempotency::key($eventKey),0,40);
        try{
            $result=ProviderEvidenceSystemActor::run(fn()=> $this->intake->ingestProviderEvidence((int)$classroom->lesson_id,(int)$classroom->schedule_version_id,array(
                'provider_code'=>'google_meet','participant_role'=>$role,
                'provider_account_key'=>$shape['account_key'],
                'provider_session_key'=>(string)$row->participant_session_name,
                'provider_event_key'=>$eventKey,
                'provider_payload_key'=>$payloadKey,
                'provider_scope_key'=>'google-meet-conference:'.(string)$row->conference_record_id,
                'provider_scope_verified'=>true,
                // The observation instant is part of the evidence context, so it must be derived
                // from the durable session facts. Using the poll clock would make an identical
                // replay look like a conflicting report.
                'observed_at'=>$row->leave_at_utc!==null&&(string)$row->leave_at_utc!==''?(string)$row->leave_at_utc:(string)$row->join_at_utc,
                'join_at_utc'=>$row->join_at_utc,'leave_at_utc'=>$row->leave_at_utc,
                'provenance_reference'=>'google-meet-conference:'.(string)$row->conference_record_id,
                'evidence_reference'=>'google-meet-session:'.(string)$row->participant_session_name,
            ),$key));
            if(!empty($result['legacy_identity_frozen'])){
                $this->repository->updateParticipantSession((int)$row->id,array(
                    'mapping_state'=>'legacy_identity_frozen','mapped_role'=>null,'mapped_participant_id'=>null,
                ),array('id'=>(int)$row->id));
                return 'deferred';
            }
            if(!empty($result['settlement_pending'])&&!$this->settlePending($classroom,$result)){
                // Phase P evidence is durably admitted; only the Phase-O/Lesson handoff is waiting for
                // the narrow settlement principal or a successful retry.
                $this->repository->updateParticipantSession((int)$row->id,array(
                    'mapping_state'=>'settlement_pending','mapped_role'=>$verified?$role:null,'mapped_participant_id'=>$participantId,
                ),array('id'=>(int)$row->id));
                return 'deferred';
            }
            $this->repository->updateParticipantSession((int)$row->id,array(
                'mapping_state'=>$verified?'verified_ingested':'observed_ingested','mapped_role'=>$verified?$role:null,'mapped_participant_id'=>$participantId,
            ),array('id'=>(int)$row->id));
            $this->clearAlert($classroom,'attendance_intake_failed');
            $this->clearAlert($classroom,'attendance_settlement_failed');
            $this->clearAlert($classroom,'attendance_settlement_actor_unconfigured');
            return 'ingested';
        }catch(\Throwable $error){
            if($error->getMessage()==='lesson_suspended_under_bcp_001'){
                // DZN-BCP-001: a protected occurrence is a controlled deferral, not an intake failure.
                $this->repository->updateParticipantSession((int)$row->id,array(
                    'mapping_state'=>'bcp_suspension_deferred','mapped_role'=>$verified?$role:null,'mapped_participant_id'=>$participantId,
                ),array('id'=>(int)$row->id));
                return 'deferred';
            }
            $this->alert($classroom,'attendance_intake_failed',get_class($error),'lesson '.(string)($classroom->lesson_id??'').' · '.$error->getMessage());
            $this->repository->updateParticipantSession((int)$row->id,array(
                'mapping_state'=>'intake_failed','mapped_role'=>$verified?$role:null,'mapped_participant_id'=>$participantId,
            ),array('id'=>(int)$row->id));
            return 'deferred';
        }
    }

    /**
     * Resolve organizer authority for this classroom occurrence using the exact frozen rule.
     *
     * Booking (introductory) classrooms use the v3 presence rule. Canonical Term Lesson classrooms
     * resolve the existing case's frozen rule version or the immutable cutover policy applicable at
     * the occurrence; a missing/unreadable/unknown policy or rule defers rather than assuming v3
     * grace bounds.
     *
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string,rule_version:?string,window_start_utc:?string,window_end_utc:?string,conference_record_ids:array<int,int>}
     */
    private function organizerState(object $classroom,?object $record=null):array{
        $lessonId=(int)($classroom->lesson_id??0);
        $ruleVersion=CanonicalAttendanceRule::RULE_VERSION;
        if($lessonId>0){
            $resolved=$this->organizer->canonicalRuleVersion(
                $lessonId,
                (int)($classroom->schedule_version_id??0),
                (string)($classroom->starts_at_utc??'')
            );
            $ruleVersion=$resolved??'__policy_unavailable__';
        }
        $spans=$record===null?array():MeetOrganizerAuthority::conferenceSpans(array($record));
        return $this->organizer->forOccurrence(
            (int)($classroom->id??0),
            (string)($classroom->starts_at_utc??''),
            (string)($classroom->ends_at_utc??''),
            $ruleVersion,
            $spans
        );
    }

    /**
     * Explicit authorized handoff of an already-admitted Phase-P case to the narrow settlement
     * principal. The provider evidence actor never gains delivery or Lesson-completion capabilities.
     */
    private function settlePending(object $classroom,array $result):bool{
        if(!CanonicalAttendanceSettlementSystemActor::isConfigured()){
            $this->alert($classroom,'attendance_settlement_actor_unconfigured','attendance_settlement_system_actor_missing','Provision the narrow attendance settlement actor (wp dzn-meet provision_attendance_actor) so eligible Meet attendance can settle.');
            return false;
        }
        $this->clearAlert($classroom,'attendance_settlement_actor_unconfigured');
        $caseId=(int)($result['case_id']??0);
        if($caseId<1)return false;
        try{
            $handoff=CanonicalAttendanceSettlementSystemActor::run(fn()=> $this->intake->settlePending($caseId));
            if(is_array($handoff)&&!empty($handoff['requires_review']))return false;
            $this->clearAlert($classroom,'attendance_settlement_failed');
            return true;
        }catch(\Throwable $error){
            if($error->getMessage()==='lesson_suspended_under_bcp_001')return false;
            if($error->getMessage()==='attendance_settlement_not_pending'){
                $fresh=$this->identities->caseById($caseId);
                if($fresh&&(string)$fresh->state==='settled'){
                    $this->clearAlert($classroom,'attendance_settlement_failed');
                    return true;
                }
            }
            $this->alert($classroom,'attendance_settlement_failed',get_class($error),'lesson '.(string)($classroom->lesson_id??'').' · '.$error->getMessage());
            return false;
        }
    }

    /**
     * Reasons the attendance path cannot settle, surfaced to the operator.
     *
     * These were previously silent: the session row said `verified_intake_deferred` and nothing told
     * the administrator that every class was waiting on an unprovisioned actor or a mis-correlated
     * organizer. The alert is per classroom and code, so a repeated poll never floods the inbox.
     */
    private function alert(object $classroom,string $code,string $detail,?string $detailText=null):void{
        $id=(int)($classroom->id??0);
        if($id<1||isset($this->alertCache['raise:'.$code]))return;
        $this->alertCache['raise:'.$code]=true;
        $this->alerts->raise($id,$code,$detail,$detailText);
    }

    /** Clear an attendance alert once the condition it describes no longer holds. */
    private function clearAlert(object $classroom,string $code):void{
        $id=(int)($classroom->id??0);
        if($id<1||isset($this->alertCache['clear:'.$code]))return;
        $this->alertCache['clear:'.$code]=true;
        $this->alerts->resolve($id,$code);
    }

    /**
     * Retire legacy timing-correlated organizer/liaison rows transactionally and report blocking failure.
     *
     * No organizer identity is ever learned from arrival timing. Each legacy system-created row
     * (recorded_by=0) is retired by exact id/version in the same transaction as its truthful audit
     * event. An independently verified liaison row (recorded_by>0) is preserved. Any read, update,
     * commit or audit failure returns ok=false so reconciliation stops before claims or evidence.
     *
     * @return array{ok:bool,reason:?string}
     */
    private function learnLiaison(object $classroom):array{
        try{$legacy=$this->identities->activeLiaisonMappings('google_meet');}
        catch(\Throwable){return array('ok'=>false,'reason'=>'liaison_registry_unavailable');}
        foreach($legacy as $mapping){
            try{$this->retireLegacyLiaison((int)$classroom->id,$mapping);}
            catch(\Throwable){return array('ok'=>false,'reason'=>'legacy_liaison_retirement_failed');}
        }
        return array('ok'=>true,'reason'=>null);
    }

    /** Atomically revoke one exact legacy timing-derived liaison row and append its truthful audit. */
    private function retireLegacyLiaison(int $classroomId,object $mapping):void{
        if((string)($mapping->participant_role??'')!=='liaison'||(string)($mapping->state??'')!=='verified'||($mapping->revoked_at??null)!==null||(int)($mapping->recorded_by??-1)!==0){
            throw new \RuntimeException('legacy_liaison_mapping_invalid');
        }
        $now=gmdate('Y-m-d H:i:s');
        $this->identities->begin();
        try{
            $this->identities->revokeLegacyLiaisonMapping((int)$mapping->id,(int)$mapping->mapping_version,$now);
            $this->repository->insertEvent(array(
                'uid'=>Identifier::uid(),'classroom_id'=>$classroomId,'operation'=>'attendance_liaison_revoked',
                'command_digest'=>hash('sha256','legacy-liaison-retire:'.(int)$mapping->id.':'.(int)$mapping->mapping_version),
                'result_state'=>'revoked','reason_code'=>'legacy_liaison_attribution_retired',
                'provider_http_status'=>null,'provider_error_class'=>null,
                'provider_detail'=>'legacy timing-correlated liaison attribution retired; organizer identity is not independently verified',
                'payload_digest'=>hash('sha256',(string)($mapping->provider_account_digest??'')),'created_at'=>$now,'created_by'=>0,
            ));
            $this->identities->commit();
        }catch(\Throwable$error){
            $this->identities->rollback();
            throw $error;
        }
    }
}
