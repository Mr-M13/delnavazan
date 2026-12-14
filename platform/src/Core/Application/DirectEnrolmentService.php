<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\DirectEnrolmentRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Administrator-attested authority for establishing a canonical enrolment WITHOUT the
 * booking→coordination→proposal→final-acceptance→conversion chain. This is the direct
 * (no-intro) renewal prerequisite: it produces the canonical_student_course_v1 row that
 * CommercialOfferService::issueDirect and the funding/renewal authorities anchor on.
 *
 * The produced enrolment is marked with a dedicated `direct_source` column (not inferred
 * from accepted_service_arrangement_id IS NULL), carries no accepted_service_arrangement_id,
 * and opens with a `direct_term_enrolment_established` lifecycle event.
 */
final class DirectEnrolmentService {
    public const CAPABILITY = 'dzn_create_direct_enrolments';
    public const DIRECT_SOURCE = 'operator_term_renewal';
    public function __construct(private ?DirectEnrolmentRepository $repository=null){$this->repository??=new DirectEnrolmentRepository();}

    public function establish(array $input, string $idempotencyKey): array {
        if(!current_user_can(self::CAPABILITY))throw new \RuntimeException('Unauthorized');
        $actor=get_current_user_id();if($actor<1)throw new \RuntimeException('Direct enrolment actor is unavailable');
        $studentId=(int)($input['student_id']??0);$courseId=(int)($input['course_id']??0);$teacherId=(int)($input['teacher_id']??0);
        $directSource=(string)($input['direct_source']??self::DIRECT_SOURCE);
        if($studentId<1||$courseId<1||$teacherId<1)throw new \InvalidArgumentException('Direct enrolment Student, Course and Teacher identities required');
        if($directSource===''||strlen($directSource)>32||!preg_match('/^[a-z0-9_]{3,32}$/D',$directSource))throw new \InvalidArgumentException('Valid direct_source required');
        $key=DirectEnrolmentIdempotency::keyDigest($idempotencyKey);$payload=DirectEnrolmentIdempotency::payloadDigest($studentId,$courseId,$teacherId,$directSource);
        if($command=$this->repository->commandForDigest($key))return$this->replay($command,$payload,$studentId,$courseId,$teacherId,$directSource);
        $this->repository->begin();
        try{
            if($command=$this->repository->commandForDigest($key)){ $result=$this->replay($command,$payload,$studentId,$courseId,$teacherId,$directSource);$this->repository->commit();return$result; }
            $now=gmdate('Y-m-d H:i:s');$this->repository->materializeAndLockIdentityRoot($studentId,$courseId,$actor,$now);
            $student=$this->repository->student($studentId,true);$course=$this->repository->course($courseId,true);$teacher=$this->repository->teacher($teacherId,true);
            if(!$student||!$course||!$teacher)throw new \InvalidArgumentException('direct_identity_unavailable');
            if($legacy=$this->repository->activeLegacyEnrolment($studentId,$courseId,$teacherId,true))throw new \InvalidArgumentException('active_legacy_enrolment_exists');
            if($existing=$this->repository->canonicalEnrolment($studentId,$courseId,true)){ $result=$this->alreadyEstablished($existing);$this->repository->commit();return$result; }
            $enrolmentId=$this->repository->insertCanonical(array('uid'=>Identifier::uid(),'reference_code'=>null,'student_id'=>$studentId,'teacher_id'=>$teacherId,'course_id'=>$courseId,'status'=>'canonical','record_model'=>'canonical_student_course_v1','accepted_service_arrangement_id'=>null,'direct_source'=>$directSource,'lifecycle_state'=>'authorised','applicable_slot'=>1,'predecessor_enrolment_id'=>null,'lineage_meaning'=>null,'created_at'=>$now,'updated_at'=>$now,'created_by'=>$actor,'updated_by'=>$actor));
            $this->repository->assignReference($enrolmentId,Identifier::reference('ENR',$enrolmentId));
            $this->repository->insertLifecycleEvent(array('uid'=>Identifier::uid(),'enrolment_id'=>$enrolmentId,'event_sequence'=>1,'from_state'=>null,'to_state'=>'authorised','lineage_meaning'=>null,'reason_code'=>'direct_term_enrolment_established','evidence_channel'=>'direct_term_authority','evidence_reference'=>hash_hmac('sha256','direct-enrolment:'.$studentId.':'.$courseId,wp_salt('dzn_direct_enrolment_evidence')),'occurred_at'=>$now,'recorded_at'=>$now,'recorded_by'=>$actor,'created_at'=>$now,'created_by'=>$actor));
            $this->repository->insertCommand(array('uid'=>Identifier::uid(),'command_key_digest'=>$key,'command_payload_digest'=>$payload,'enrolment_id'=>$enrolmentId,'operation'=>'establish_direct_canonical_enrolment_v1','direct_source'=>$directSource,'created_at'=>$now,'created_by'=>$actor));
            $this->repository->commit();return array('enrolment_id'=>$enrolmentId,'created'=>true,'idempotent'=>false,'already_established'=>false);
        }catch(\Throwable$e){$this->repository->rollback();if($this->repository->isDuplicate($e)){if($winner=$this->repository->commandForDigest($key))return$this->replay($winner,$payload,$studentId,$courseId,$teacherId,$directSource);if($existing=$this->repository->canonicalEnrolment($studentId,$courseId,false))return$this->alreadyEstablished($existing);}throw$e;}
    }

    private function replay(object$command,string$payload,int$studentId,int$courseId,int$teacherId,string$directSource):array{
        if(!hash_equals((string)$command->command_payload_digest,$payload))throw new IdempotencyConflictException('Idempotency conflict');
        if((string)$command->direct_source!==$directSource)throw new \RuntimeException('Contaminated Direct enrolment result');
        $enrolment=$this->repository->enrolmentById((int)$command->enrolment_id);
        if(!$enrolment||(int)$enrolment->student_id!==$studentId||(int)$enrolment->course_id!==$courseId||(int)$enrolment->teacher_id!==$teacherId)throw new \RuntimeException('Contaminated Direct enrolment result');
        return array('enrolment_id'=>(int)$command->enrolment_id,'created'=>false,'idempotent'=>true,'already_established'=>false);
    }

    private function alreadyEstablished(object$enrolment):array{
        return array('enrolment_id'=>(int)$enrolment->id,'created'=>false,'idempotent'=>false,'already_established'=>true);
    }
}
