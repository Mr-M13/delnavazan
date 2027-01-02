<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalAcademyObligationRepository,CanonicalLessonAuthorityRepository,CanonicalLessonDeliveryRepository};
use Delnavazan\Platform\Portals\PortalReadQuery;

/**
 * Provenance gate for an explicit academy-owed replacement Lesson.
 *
 * This is deliberately separate from Phase-M Student replacement eligibility: an owed replacement
 * uses its own Lesson type (`owed_replacement`) and its own append-only command operation, never
 * the Student's replacement allowance path. It is valid only while the source Lesson has an intact
 * canonical academy obligation and the exact `create_owed_replacement` command names this Lesson.
 */
final class CanonicalOwedReplacementValidator {
    public const LESSON_TYPE='owed_replacement';
    public const OPERATION='create_owed_replacement';
    public const EVENT_REASON='canonical_owed_replacement_issued';
    private const CHANNELS=array('staff_record','authenticated_platform','document_reference');

    /** Active origin ids prevent an unbounded walk on corrupted cyclic replacement lineage. */
    private static array $activeOrigins=array();

    public static function valid(object $lesson,array $lessonEvents,object $origin,array $originEvents,?CanonicalLessonAuthorityRepository $repository=null,?object $command=null):bool{
        $repository??=new CanonicalLessonAuthorityRepository();
        if((string)($lesson->record_model??'')!=='canonical_term_lesson_v1')return false;
        if((string)($lesson->lesson_type??'')!==self::LESSON_TYPE)return false;
        $lessonId=(int)($lesson->id??0);$originId=(int)($origin->id??0);
        if($lessonId<1||$originId<1||$lessonId===$originId)return false;
        if((int)($lesson->canonical_replacement_origin_lesson_id??0)!==$originId)return false;
        if(!in_array((string)($origin->lesson_type??''),array('standard','replacement',self::LESSON_TYPE),true))return false;
        if((int)($origin->term_id??0)!==(int)($lesson->term_id??0))return false;
        if(isset(self::$activeOrigins[$originId]))return false;
        self::$activeOrigins[$originId]=true;
        try{
            if(!CanonicalLessonAuthorityValidator::valid($origin,$originEvents,$repository))return false;
            if($command===null){
                $rows=PortalReadQuery::guard(fn()=>$repository->replacementCreationCommands($lessonId));
                if(count($rows)!==1)return false;
                $command=$rows[0];
            }
            if(!$command||(string)($command->command_domain??'')!=='canonical_lesson_v1'||(string)($command->operation??'')!==self::OPERATION)return false;
            if((int)($command->result_lesson_id??0)!==$lessonId||(int)($command->replacement_origin_lesson_id??0)!==$originId)return false;
            if((string)($command->result_state??'')!=='authorised')return false;
            if((int)($command->term_id??0)!==(int)($lesson->term_id??0)||(int)($command->enrolment_id??0)!==(int)($lesson->enrolment_id??0))return false;
            if((int)($command->expected_teacher_assignment_id??0)!==(int)($lesson->teacher_assignment_id??0))return false;
            if(($command->expected_lesson_id??null)!==null||($command->expected_from_state??null)!==null)return false;
            foreach(array('command_key_digest','command_payload_digest')as$column)if(!preg_match('/^[a-f0-9]{64}$/D',(string)($command->{$column}??'')))return false;
            $createdAt=(string)($command->created_at??'');
            if(!CanonicalLessonDeliveryValidator::utc($createdAt)||(int)($command->created_by??0)<1)return false;
            if(!$lessonEvents)return false;
            $first=$lessonEvents[0];
            if((int)($first->event_sequence??0)!==1||$first->from_state!==null||(string)($first->to_state??'')!=='authorised')return false;
            if((string)($first->reason_code??'')!==self::EVENT_REASON)return false;
            if((string)($first->recorded_at??'')!==$createdAt||(int)($first->recorded_by??0)!==(int)$command->created_by||(int)($first->created_by??0)!==(int)$command->created_by)return false;
            if(!in_array((string)($first->evidence_channel??''),self::CHANNELS,true)||!preg_match('/^[a-f0-9]{64}$/D',(string)($first->evidence_reference_digest??'')))return false;
            if(!CanonicalLessonDeliveryValidator::utc($first->occurred_at??null))return false;
            $obligations=PortalReadQuery::guard(fn()=>(new CanonicalAcademyObligationRepository())->forLesson($originId));
            $outcomes=PortalReadQuery::guard(fn()=>(new CanonicalLessonDeliveryRepository())->outcomesForLesson($originId));
            if(!CanonicalAcademyObligationValidator::valid($origin,$obligations,$outcomes,$originEvents,$repository))return false;
            if(count($obligations)!==1)return false;
            $obligation=$obligations[0];
            if((string)($obligation->state??'')!=='owed'||(int)($obligation->source_lesson_id??0)!==$originId)return false;
            return true;
        }finally{
            unset(self::$activeOrigins[$originId]);
        }
    }
}
