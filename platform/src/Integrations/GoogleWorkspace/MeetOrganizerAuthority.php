<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency;
use Delnavazan\Platform\Core\Application\CanonicalAttendanceRule;
use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Single organizer/liaison safety decision bound to organizer OAuth authority.
 *
 * Operational checks bind to the current verified organizer OAuth connection. Occurrence checks
 * bind to the verified organizer connection whose lifecycle overlapped that occurrence, so a new
 * organizer verification can never be substituted for the organizer of an older conference.
 *
 * A verified liaison account is trusted only when (a) the relevant organizer connection has a
 * verified non-empty identity digest, (b) exactly one verified liaison mapping is bound to that
 * connection identity, and (c) that provider account is not also verified as a Teacher or Student.
 * Legacy timing-derived rows, stale bindings and ambiguous bindings never satisfy the gate. Read
 * failures are distinct from absence.
 */
final class MeetOrganizerAuthority {
    public const PROVIDER='google_meet';
    public const BINDING_PREFIX=GoogleWorkspaceClassroomRule::ORGANIZER_BINDING_PREFIX;
    public const MANUAL_REVIEW_GUIDANCE=GoogleWorkspaceClassroomRule::ORGANIZER_MANUAL_REVIEW_GUIDANCE;
    public const REASON_AUTHORITY='organizer_authority_unavailable';
    public const REASON_STALE='organizer_binding_stale';
    public const REASON_CONFLICT='organizer_liaison_participant_conflict';
    public const REASON_AMBIGUOUS='organizer_liaison_ambiguous';
    public const REASON_REGISTRY='liaison_registry_unavailable';
    public const REASON_RECORDER='recorder_state_unavailable';
    public const REASON_COMPANION='recorder_join_without_liaison';
    public const REASON_OCCURRENCE='organizer_occurrence_identity_unverified';
    public const REASON_POLICY='attendance_policy_unavailable';
    public const REASON_SPACE=GoogleWorkspaceClassroomRule::ORGANIZER_SPACE_OWNERSHIP_UNVERIFIED;
    public const REASON_CONFERENCE='organizer_conference_space_unverified';
    public const REASON_LIAISON='organizer_liaison_unverified';

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null,
        private ?ProviderReferenceVault $vault=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
        $this->vault??=new ProviderReferenceVault();
    }

    /** Canonical reference stored as the liaison mapping's evidence binding. */
    public static function bindingReference(string $connectionUid,string $connectionIdentityDigest):string{
        return GoogleWorkspaceClassroomRule::organizerBindingReference($connectionUid,$connectionIdentityDigest);
    }

    /**
     * Current verified organizer connection binding, or a reason no organizer identity is trusted.
     *
     * @return array{ok:bool,reason:?string,binding_reference:?string,binding_digest:?string,identity_digest:?string,connection_id:int}
     */
    public function currentBinding():array{
        $empty=array('ok'=>false,'reason'=>self::REASON_AUTHORITY,'binding_reference'=>null,'binding_digest'=>null,'identity_digest'=>null,'connection_id'=>0);
        try{$connection=$this->repository->organizerConnection();}
        catch(\Throwable){return $empty;}
        if(!$connection)return $empty;
        $binding=self::connectionBinding($connection);
        if($binding===null)return $empty;
        return array(
            'ok'=>true,'reason'=>null,
            'binding_reference'=>$binding['reference'],'binding_digest'=>$binding['digest'],
            'identity_digest'=>$binding['identity_digest'],'connection_id'=>(int)($connection->id??0),
        );
    }

    /**
     * Resolve current organizer authority without classroom recorder state (operator checkpoint).
     *
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string}
     */
    public function resolveAuthority():array{
        $binding=$this->currentBinding();
        $empty=self::emptyState($binding['binding_digest']);
        if(!$binding['ok']){
            return array_merge($empty,array('defer'=>true,'reason'=>self::REASON_AUTHORITY));
        }
        try{$rows=$this->identities->verifiedLiaisonMappings(self::PROVIDER);}
        catch(\Throwable){
            return array_merge($empty,array('defer'=>true,'reason'=>self::REASON_REGISTRY));
        }
        $state=$this->classify($empty,$rows,(string)$binding['binding_digest']);
        return $this->trustSingleBinding($state);
    }

    /**
     * Resolve the exact frozen assessment rule for a canonical lesson occurrence.
     *
     * An existing case's frozen `rule_version` is authoritative; before a case exists, the immutable
     * cutover policy applicable at the occurrence start selects it. Missing, unreadable, ambiguous
     * or unknown policy/rule resolves to null so callers defer instead of assuming v3 bounds.
     */
    public function canonicalRuleVersion(int $lessonId,int $scheduleVersionId,string $occurrenceStartUtc):?string{
        if($lessonId<1||$scheduleVersionId<1||!GoogleWorkspaceClassroomRule::utc($occurrenceStartUtc))return null;
        try{
            $case=$this->identities->caseForChecked($lessonId,$scheduleVersionId);
            if($case){
                $ruleVersion=(string)($case->rule_version??'');
                return CanonicalAttendanceRule::policy($ruleVersion)!==null?$ruleVersion:null;
            }
            $policy=$this->identities->applicablePolicy($occurrenceStartUtc);
            if(!$policy)return null;
            $ruleVersion=(string)($policy->rule_version??'');
            return CanonicalAttendanceRule::policy($ruleVersion)!==null?$ruleVersion:null;
        }catch(\Throwable){
            return null;
        }
    }

    /**
     * Normalize provider conference record spans for organizer-ownership checking.
     *
     * Missing or malformed bounds remain in the returned span so forOccurrence can defer rather
     * than silently checking only the scheduled window.
     *
     * @param array<int,object> $records
     * @return list<array{start_utc:string,end_utc:string,record_id:int,space_name:string}>
     */
    public static function conferenceSpans(array $records):array{
        $spans=array();
        foreach($records as $record){
            if(!is_object($record))continue;
            $spans[]=array(
                'start_utc'=>trim((string)($record->start_time??'')),
                'end_utc'=>trim((string)($record->end_time??'')),
                'record_id'=>(int)($record->id??0),
                'space_name'=>trim((string)($record->space_name??'')),
            );
        }
        return $spans;
    }

    /**
     * One organizer decision for an occurrence, bound to the organizer connection active then.
     *
     * The organizer connection is resolved from lifecycle rows overlapping the union of the full
     * qualifying attendance window [scheduled start - pre-grace, scheduled end + post-grace) for
     * the exact frozen rule version being assessed (v3 ±30 minutes, frozen v1/v2 ±60 minutes) and
     * every provider conference span being assessed (including historical disconnected/revoked
     * connections). This prevents an organizer that opened a conference before the window and
     * disconnected its grant from being overlooked, and prevents a later organizer from being
     * treated as owner of a retained conference. The returned state includes the exact rule
     * version and qualifying window so claim correlation cannot use sessions outside the verified
     * scope. A liaison mapping is trusted only when its verification binding matches the sole
     * organizer connection over that combined scope, it is unique and not participant-conflicting.
     * A current organizer connection is never substituted for a historical occurrence's organizer
     * identity. If a liaison mapping exists but no overlapping verified connection can be proven,
     * conference span is malformed, or the frozen policy/rule cannot be established, the occurrence
     * defers rather than trusting another organizer's liaison.
     *
     * @param list<array{start_utc?:string,end_utc?:string,record_id?:int,space_name?:string}> $conferenceSpans
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string,rule_version:?string,window_start_utc:?string,window_end_utc:?string,conference_record_ids:array<int,int>}
     */
    public function forOccurrence(int $classroomId,string $startUtc,string $endUtc,string $ruleVersion=CanonicalAttendanceRule::RULE_VERSION,array $conferenceSpans=array()):array{
        $state=self::emptyState(null);
        if($classroomId<1||!GoogleWorkspaceClassroomRule::utc($startUtc)||!GoogleWorkspaceClassroomRule::utc($endUtc)||$endUtc<=$startUtc){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AUTHORITY));
        }
        if(CanonicalAttendanceRule::policy($ruleVersion)===null){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_POLICY,'rule_version'=>$ruleVersion));
        }
        try{$qualifyingWindow=CanonicalAttendanceRule::window($startUtc,$endUtc,$ruleVersion);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_POLICY,'rule_version'=>$ruleVersion));}
        $state=array_merge($state,array(
            'rule_version'=>$ruleVersion,
            'window_start_utc'=>(string)$qualifyingWindow['window_start_utc'],
            'window_end_utc'=>(string)$qualifyingWindow['window_end_utc'],
        ));
        $scopeStart=(string)$qualifyingWindow['window_start_utc'];
        $scopeEnd=(string)$qualifyingWindow['window_end_utc'];
        $conferenceIds=array();
        $conferenceSpaces=array();
        foreach($conferenceSpans as $span){
            $spanStart=trim((string)($span['start_utc']??''));
            $spanEnd=trim((string)($span['end_utc']??''));
            $recordId=(int)($span['record_id']??0);
            $recordSpace=trim((string)($span['space_name']??''));
            if(!GoogleWorkspaceClassroomRule::utc($spanStart)||!GoogleWorkspaceClassroomRule::utc($spanEnd)||$spanEnd<=$spanStart||$recordId<1){
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_OCCURRENCE));
            }
            if($recordSpace===''){
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_CONFERENCE));
            }
            if(isset($conferenceSpaces[$recordId])&&!hash_equals($conferenceSpaces[$recordId],$recordSpace)){
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_CONFERENCE));
            }
            $conferenceSpaces[$recordId]=$recordSpace;
            if($spanStart<$scopeStart)$scopeStart=$spanStart;
            if($spanEnd>$scopeEnd)$scopeEnd=$spanEnd;
            $conferenceIds[]=$recordId;
        }
        $state['conference_record_ids']=$conferenceSpans===array()?array():array_values(array_unique($conferenceIds));
        $ownership=$this->spaceOwnership($classroomId);
        if($ownership===null){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_SPACE));
        }
        try{$rows=$this->identities->verifiedLiaisonMappings(self::PROVIDER);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_REGISTRY));}
        try{$connections=$this->repository->organizerConnectionsForOccurrence($scopeStart,$scopeEnd);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AUTHORITY));}
        $valid=array();
        foreach($connections as $connection){
            $binding=self::connectionBinding($connection);
            if($binding===null){
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AUTHORITY));
            }
            $valid[]=array('connection'=>$connection,'binding'=>$binding);
        }
        if(count($valid)>1){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AMBIGUOUS,'ambiguous'=>true));
        }
        if($valid===array()){
            if($rows!==array()){
                $state=$this->classify($state,$rows,null);
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_STALE));
            }
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_STALE));
        }
        $connection=$valid[0];
        if(!hash_equals($ownership['active'],(string)$connection['binding']['digest'])){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_STALE));
        }
        foreach($conferenceSpaces as $recordSpace){
            if(!isset($ownership['spaces'][$recordSpace])||!hash_equals((string)$ownership['spaces'][$recordSpace],(string)$connection['binding']['digest'])){
                return array_merge($state,array('defer'=>true,'reason'=>self::REASON_CONFERENCE));
            }
        }
        $state['binding_digest']=$connection['binding']['digest'];
        $state=$this->classify($state,$rows,$connection['binding']['digest']);
        if($state['current_digests']!==array()){
            $state=$this->trustSingleBinding($state);
            return $state;
        }
        if($rows!==array()){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_STALE));
        }
        return $this->checkCompanion($state,$classroomId);
    }

    /**
     * Durable organizer-to-space ownership for this classroom's current and historical sealed refs.
     *
     * Returns the active owner digest and every space name this classroom has sealed to a valid
     * app-owned reference with a valid organizer binding. Missing, malformed, conflicting or
     * unreadable active ownership returns null so callers defer.
     *
     * @return array{active:string,spaces:array<string,string>}|null
     */
    private function spaceOwnership(int $classroomId):?array{
        try{
            $classroom=$this->repository->classroomChecked($classroomId);
            if(!$classroom)return null;
            $rows=$this->repository->referencesForClassroom($classroomId);
        }catch(\Throwable){
            return null;
        }
        if($rows===array())return null;
        $classroomSpace=trim((string)($classroom->space_name??''));
        if($classroomSpace==='')return null;
        $active=null;
        foreach($rows as $row){
            if(!is_object($row))return null;
            if((string)($row->state??'')==='active'&&(int)($row->active_slot??0)===1){
                if($active!==null)return null;
                $active=$row;
            }
        }
        if($active===null)return null;
        $activeId=(int)($active->id??0);
        $spaces=array();
        $activeDigest=null;
        foreach($rows as $row){
            $state=(string)($row->state??'');
            if(!in_array($state,array('active','retired'),true))continue;
            $isActive=(int)($row->id??0)===$activeId;
            try{$references=$this->vault->open('meet_classroom',$classroomId,$row);}
            catch(\Throwable){if($isActive)return null;continue;}
            $binding=trim((string)($references['space_organizer_binding']??''));
            $origin=trim((string)($references['space_origin']??''));
            $space=trim((string)($references['space_name']??''));
            if($origin!=='app'||$space===''||!GoogleWorkspaceClassroomRule::validOrganizerBindingReference($binding)){
                if($isActive)return null;
                continue;
            }
            try{$digest=CanonicalAttendanceIdempotency::evidence($binding);}
            catch(\Throwable){if($isActive)return null;continue;}
            if(isset($spaces[$space])&&!hash_equals($spaces[$space],$digest))return null;
            $spaces[$space]=$digest;
            if($isActive){
                if(!hash_equals($classroomSpace,$space))return null;
                $activeDigest=$digest;
            }
        }
        if($activeDigest===null)return null;
        return array('active'=>$activeDigest,'spaces'=>$spaces);
    }

    /** @return array<string,true> captured exclusion map for presence assessment. */
    public function liaisonMap(array $state):array{
        $map=array();
        foreach((array)($state['liaison']??array()) as $digest)$map[(string)$digest]=true;
        return $map;
    }

    /**
     * Validate one connection row and derive its stable verification binding.
     *
     * @return array{reference:string,digest:string,identity_digest:string}|null
     */
    private static function connectionBinding(object $connection):?array{
        $identity=(string)($connection->identity_digest??'');
        if((string)($connection->identity_state??'')!=='verified'||preg_match('/^[a-f0-9]{64}$/D',$identity)!==1){
            return null;
        }
        try{
            $reference=self::bindingReference((string)($connection->uid??''),$identity);
            $digest=CanonicalAttendanceIdempotency::evidence($reference);
        }catch(\Throwable){
            return null;
        }
        return array('reference'=>$reference,'digest'=>$digest,'identity_digest'=>$identity);
    }

    /** @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string,rule_version:?string,window_start_utc:?string,window_end_utc:?string,conference_record_ids:array<int,int>} */
    private static function emptyState(?string $bindingDigest):array{
        return array(
            'defer'=>false,'reason'=>null,'liaison'=>array(),'current_digests'=>array(),'stale_digests'=>array(),
            'conflict_digests'=>array(),'ambiguous'=>false,'current_mapping_ids'=>array(),'stale_mapping_ids'=>array(),
            'binding_digest'=>$bindingDigest,'rule_version'=>null,'window_start_utc'=>null,'window_end_utc'=>null,
            'conference_record_ids'=>array(),
        );
    }

    /**
     * Classify verified liaison rows against one binding digest (null means no occurrence authority).
     *
     * @param array<int,object> $rows
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string}
     */
    private function classify(array $state,array $rows,?string $bindingDigest):array{
        $current=array();$stale=array();$currentIds=array();$staleIds=array();
        foreach($rows as $row){
            if((string)($row->participant_role??'')!=='liaison'||(string)($row->state??'')!=='verified'||($row->revoked_at??null)!==null||(int)($row->recorded_by??0)<1)continue;
            $digest=(string)($row->provider_account_digest??'');
            if(preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)continue;
            $id=(int)($row->id??0);
            if($bindingDigest!==null&&hash_equals($bindingDigest,(string)($row->evidence_reference_digest??''))){
                $current[$digest][]=$row;
                if($id>0)$currentIds[]=$id;
            }else{
                $stale[$digest]=true;
                if($id>0)$staleIds[]=$id;
            }
        }
        return array_merge($state,array(
            'current_digests'=>array_values(array_keys($current)),
            'stale_digests'=>array_values(array_keys($stale)),
            'current_mapping_ids'=>$currentIds,
            'stale_mapping_ids'=>$staleIds,
        ));
    }

    /**
     * Prove the current-authority rows are unique, non-conflicting and trustworthy.
     *
     * @param array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string} $state
     */
    private function trustSingleBinding(array $state):array{
        $current=(array)$state['current_digests'];
        if($current===array())return $state;
        try{$participantDigests=$this->identities->verifiedParticipantDigests(self::PROVIDER,$current);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_REGISTRY));}
        $conflicts=array_values(array_intersect($current,$participantDigests));
        if($conflicts!==array()){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_CONFLICT,'conflict_digests'=>array_map('strval',$conflicts)));
        }
        if(count($current)!==1||count($state['current_mapping_ids'])!==1){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AMBIGUOUS,'ambiguous'=>true));
        }
        return array_merge($state,array('liaison'=>array((string)$current[0])));
    }

    /**
     * Defer on an unreadable companion record, a companion join without a liaison, or any missing
     * verified liaison identity.
     *
     * Absence of a companion event never proves the organizer is absent: a human organizer can join
     * directly with the organizer account. Automatic claims and provider assessment require one
     * trusted occurrence-authority liaison exclusion before they may count participants.
     */
    private function checkCompanion(array $state,int $classroomId):array{
        try{$joined=$this->repository->recorderJoinedAt($classroomId);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_RECORDER));}
        if($joined!==null)return array_merge($state,array('defer'=>true,'reason'=>self::REASON_COMPANION));
        return array_merge($state,array('defer'=>true,'reason'=>self::REASON_LIAISON));
    }
}
