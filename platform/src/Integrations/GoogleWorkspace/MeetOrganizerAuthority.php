<?php
namespace Delnavazan\Platform\Integrations\GoogleWorkspace;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceIdempotency;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalAttendanceRepository;

/**
 * Single organizer/liaison safety decision bound to the current organizer OAuth authority.
 *
 * A verified liaison account is trusted only when (a) the active organizer connection has a
 * verified non-empty identity digest, (b) the liaison mapping's evidence digest is bound to that
 * current connection identity, (c) exactly one such binding exists and (d) that provider account is
 * not also verified as a Teacher or Student. Legacy timing-derived rows and stale rows bound to an
 * older organizer identity never satisfy the gate. Read failures are distinct from absence.
 */
final class MeetOrganizerAuthority {
    public const PROVIDER='google_meet';
    public const BINDING_PREFIX='meet-organizer-authority:';
    public const REASON_AUTHORITY='organizer_authority_unavailable';
    public const REASON_STALE='organizer_binding_stale';
    public const REASON_CONFLICT='organizer_liaison_participant_conflict';
    public const REASON_AMBIGUOUS='organizer_liaison_ambiguous';
    public const REASON_REGISTRY='liaison_registry_unavailable';
    public const REASON_RECORDER='recorder_state_unavailable';
    public const REASON_COMPANION='recorder_join_without_liaison';

    public function __construct(
        private ?GoogleWorkspaceRepository $repository=null,
        private ?CanonicalAttendanceRepository $identities=null
    ){
        $this->repository??=new GoogleWorkspaceRepository();
        $this->identities??=new CanonicalAttendanceRepository();
    }

    /** Canonical reference stored as the liaison mapping's evidence binding. */
    public static function bindingReference(string $connectionUid,string $connectionIdentityDigest):string{
        if(preg_match('/^[A-Za-z0-9]{26}$/D',$connectionUid)!==1||preg_match('/^[a-f0-9]{64}$/D',$connectionIdentityDigest)!==1){
            throw new \InvalidArgumentException('meet_organizer_identity_invalid');
        }
        return self::BINDING_PREFIX.$connectionUid.':'.$connectionIdentityDigest;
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
        $identity=(string)($connection->identity_digest??'');
        if((int)($connection->active_slot??0)!==1||(string)($connection->identity_state??'')!=='verified'||preg_match('/^([a-f0-9]{64})$/D',$identity)!==1){
            return $empty;
        }
        try{
            $reference=self::bindingReference((string)($connection->uid??''),$identity);
            $binding=CanonicalAttendanceIdempotency::evidence($reference);
        }catch(\Throwable){
            return $empty;
        }
        return array('ok'=>true,'reason'=>null,'binding_reference'=>$reference,'binding_digest'=>$binding,'identity_digest'=>$identity,'connection_id'=>(int)($connection->id??0));
    }

    /**
     * Resolve organizer authority without classroom recorder state.
     *
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string}
     */
    public function resolveAuthority():array{
        $binding=$this->currentBinding();
        $empty=array(
            'defer'=>false,'reason'=>null,'liaison'=>array(),'current_digests'=>array(),'stale_digests'=>array(),
            'conflict_digests'=>array(),'ambiguous'=>false,'current_mapping_ids'=>array(),'stale_mapping_ids'=>array(),
            'binding_digest'=>$binding['binding_digest'],
        );
        if(!$binding['ok']){
            return array_merge($empty,array('defer'=>true,'reason'=>self::REASON_AUTHORITY));
        }
        try{$rows=$this->identities->verifiedLiaisonMappings(self::PROVIDER);}
        catch(\Throwable){
            return array_merge($empty,array('defer'=>true,'reason'=>self::REASON_REGISTRY));
        }
        $current=array();$stale=array();$currentIds=array();$staleIds=array();
        foreach($rows as $row){
            if((string)($row->participant_role??'')!=='liaison'||(string)($row->state??'')!=='verified'||($row->revoked_at??null)!==null||(int)($row->recorded_by??0)<1)continue;
            $digest=(string)($row->provider_account_digest??'');
            if(preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)continue;
            $id=(int)($row->id??0);
            if(hash_equals((string)$binding['binding_digest'],(string)($row->evidence_reference_digest??''))){
                $current[$digest]=true;
                if($id>0)$currentIds[]=$id;
            }else{
                $stale[$digest]=true;
                if($id>0)$staleIds[]=$id;
            }
        }
        $state=array_merge($empty,array(
            'current_digests'=>array_values(array_keys($current)),
            'stale_digests'=>array_values(array_keys($stale)),
            'current_mapping_ids'=>$currentIds,
            'stale_mapping_ids'=>$staleIds,
        ));
        if($current===array())return $state;
        try{$participantDigests=$this->identities->verifiedParticipantDigests(self::PROVIDER,array_keys($current));}
        catch(\Throwable){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_REGISTRY));
        }
        $conflicts=array_values(array_intersect(array_keys($current),$participantDigests));
        if($conflicts!==array()){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_CONFLICT,'conflict_digests'=>array_map('strval',$conflicts)));
        }
        if(count($current)!==1){
            return array_merge($state,array('defer'=>true,'reason'=>self::REASON_AMBIGUOUS,'ambiguous'=>true));
        }
        $trusted=(string)array_key_first($current);
        return array_merge($state,array('liaison'=>array($trusted)));
    }

    /**
     * One organizer decision for a classroom. Safe no-liaison state is returned only when the
     * organizer authority is valid, no conflicting/ambiguous binding exists, and no companion join
     * needs exclusion. A stale binding never passes as the current organizer.
     *
     * @return array{defer:bool,reason:?string,liaison:array<int,string>,current_digests:array<int,string>,stale_digests:array<int,string>,conflict_digests:array<int,string>,ambiguous:bool,current_mapping_ids:array<int,int>,stale_mapping_ids:array<int,int>,binding_digest:?string}
     */
    public function forClassroom(int $classroomId):array{
        $state=$this->resolveAuthority();
        if($state['defer'])return $state;
        if($state['liaison']!==array())return $state;
        try{$joined=$this->repository->recorderJoinedAt($classroomId);}
        catch(\Throwable){return array_merge($state,array('defer'=>true,'reason'=>self::REASON_RECORDER));}
        if($joined!==null){
            $reason=$state['stale_digests']!==array()?self::REASON_STALE:self::REASON_COMPANION;
            return array_merge($state,array('defer'=>true,'reason'=>$reason));
        }
        return $state;
    }

    /** @return array<string,true> captured exclusion map for presence assessment. */
    public function liaisonMap(array $state):array{
        $map=array();
        foreach((array)($state['liaison']??array()) as $digest)$map[(string)$digest]=true;
        return $map;
    }

    /** @param array<int,int> $classroomIds @return array<int,true> checked classroom ids with a companion join. */
    public function recorderJoinedClassrooms(array $classroomIds):array{
        global $wpdb;
        $ids=array();
        foreach($classroomIds as $id){$id=(int)$id;if($id>0)$ids[$id]=$id;}
        if($ids===array())return array();
        $p=$wpdb->prefix.'dzn_';
        $in=implode(',',array_fill(0,count($ids),'%d'));
        $wpdb->last_error='';
        $rows=$wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT classroom_id FROM {$p}meet_classroom_events WHERE classroom_id IN ({$in}) AND operation='recorder_join' AND result_state='joined'",
            ...array_values($ids)
        ));
        if($wpdb->last_error!==''||!is_array($rows))throw new \RuntimeException('meet_recorder_status_read_failed');
        $joined=array();
        foreach($rows as $id)$joined[(int)$id]=true;
        return $joined;
    }
}
