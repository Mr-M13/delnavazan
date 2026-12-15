<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\{CanonicalLessonAuthorityRepository,CanonicalLessonScheduleRepository,TeacherBookingOccupancyQuery};

/** Validated read seam for committed canonical Teacher occupancy used by booking guidance. */
final class CanonicalTeacherOccupancyReadService {
    public function __construct(private ?CanonicalLessonScheduleRepository $schedules=null,private ?CanonicalLessonAuthorityRepository $lessons=null){
        $this->schedules??=new CanonicalLessonScheduleRepository();
        $this->lessons??=new CanonicalLessonAuthorityRepository();
    }

    /** @return list<array{lesson_id:int,starts_at_utc:string,occupied_ends_at_utc:string}> */
    public function overlapping(int $teacherId,string $startsAtUtc,string $occupiedEndUtc,int $excludeLessonId=0,int $excludeBookingRequestId=0):array{
        return $this->inRange($teacherId,$startsAtUtc,$occupiedEndUtc,$excludeLessonId,$excludeBookingRequestId);
    }

    /**
     * Batched committed occupancy for one Teacher in a UTC range. The coverage
     * clock reads a whole day/week once instead of querying every 15-minute
     * segment. Every current fact is still validated before it is trusted.
     *
     * @return list<array{lesson_id:int,starts_at_utc:string,occupied_ends_at_utc:string}>
     */
    public function inRange(int $teacherId,string $fromUtc,string $untilUtc,int $excludeLessonId=0,int $excludeBookingRequestId=0):array{
        if($teacherId<1||!CanonicalLessonScheduleValidator::utc($fromUtc)||!CanonicalLessonScheduleValidator::utc($untilUtc)||$untilUtc<=$fromUtc)throw new \InvalidArgumentException('canonical_occupancy_interval_invalid');
        $startsAtUtc=$fromUtc;$occupiedEndUtc=$untilUtc;
        $result=array();
        // Validate every current fact for this Teacher before trusting the subset selected by
        // interval comparison. Corrupt endpoints must not disappear from a SQL overlap filter.
        foreach($this->schedules->applicableForTeacher($teacherId) as $version){
            $lessonId=(int)($version->lesson_id??0);
            if($lessonId<1||!CanonicalLessonScheduleValidator::validForLesson($lessonId,$this->schedules,$this->lessons))throw new \RuntimeException('canonical_schedule_integrity_conflict');
            $lesson=$this->lessons->lesson($lessonId);
            if(!$lesson||!CanonicalLessonAuthorityValidator::valid($lesson,$this->lessons->events($lessonId),$this->lessons))throw new \RuntimeException('canonical_lesson_integrity_conflict');
            // Applicable schedule facts remain authoritative until an explicit release.
            // Cancellation/completion state alone does not release Teacher capacity.
            if((int)$version->teacher_id!==$teacherId||!CanonicalLessonScheduleValidator::utc($version->starts_at_utc??null)||!CanonicalLessonScheduleValidator::utc($version->occupied_ends_at_utc??null)||$version->occupied_ends_at_utc<=$version->starts_at_utc)throw new \RuntimeException('canonical_schedule_integrity_conflict');
            if($lessonId!==$excludeLessonId&&!self::belongsToBooking($version,$excludeBookingRequestId)&&self::overlaps((string)$version->starts_at_utc,(string)$version->occupied_ends_at_utc,$startsAtUtc,$occupiedEndUtc))$result[]=array('kind'=>'lesson','lesson_id'=>$lessonId,'starts_at_utc'=>(string)$version->starts_at_utc,'occupied_ends_at_utc'=>(string)$version->occupied_ends_at_utc);
        }
        foreach($this->schedules->legacyApplicableForTeacher($teacherId) as $version){
            $lessonId=(int)($version->lesson_id??0);
            if($lessonId<1||(int)($version->teacher_id??0)!==$teacherId||!CanonicalLessonScheduleValidator::utc($version->starts_at_utc??null)||!CanonicalLessonScheduleValidator::utc($version->ends_at_utc??null)||!CanonicalLessonScheduleValidator::utc($version->occupied_ends_at_utc??null)||$version->ends_at_utc<=$version->starts_at_utc||$version->occupied_ends_at_utc<=$version->ends_at_utc)throw new \RuntimeException('legacy_schedule_integrity_conflict');
            if($lessonId!==$excludeLessonId&&!self::belongsToBooking($version,$excludeBookingRequestId)&&self::overlaps((string)$version->starts_at_utc,(string)$version->occupied_ends_at_utc,$startsAtUtc,$occupiedEndUtc))$result[]=array('kind'=>'lesson','lesson_id'=>$lessonId,'starts_at_utc'=>(string)$version->starts_at_utc,'occupied_ends_at_utc'=>(string)$version->occupied_ends_at_utc);
        }
        // A settled (or free-accepted) introductory confirmation predates the canonical
        // Lesson. It is committed Teacher capacity again — but only in the committed
        // states. An `awaiting_payment` acceptance and a pending offer reserve nothing.
        foreach(TeacherBookingOccupancyQuery::committedConfirmationConflicts($teacherId,$startsAtUtc,$occupiedEndUtc,$excludeBookingRequestId) as $conflict)$result[]=array('kind'=>'booking_confirmation','lesson_id'=>(int)$conflict['conflict_id'],'starts_at_utc'=>$conflict['starts_at_utc'],'occupied_ends_at_utc'=>$conflict['occupied_ends_at_utc']);
        usort($result,static fn(array $a,array $b):int=>($a['starts_at_utc']<=>$b['starts_at_utc'])?:($a['lesson_id']<=>$b['lesson_id']));
        return $result;
    }

    /**
     * A Lesson created from the booking request under review is that request's own work, not a
     * competing commitment: post-intro preparation stores the introductory Lesson with the
     * request's `booking_request_id`, and a legacy import does the same. Excluding the request
     * therefore hides the class from its own case page without hiding any other Teacher commitment.
     */
    private static function belongsToBooking(object $version,int $excludeBookingRequestId):bool{
        return $excludeBookingRequestId>0&&(int)($version->booking_request_id??0)===$excludeBookingRequestId;
    }

    /** Canonical UTC half-open interval collision; presentation timezone is intentionally absent. */
    public static function overlaps(string $existingStart,string $existingOccupiedEnd,string $candidateStart,string $candidateOccupiedEnd):bool{
        foreach(array($existingStart,$existingOccupiedEnd,$candidateStart,$candidateOccupiedEnd) as $instant)if(!CanonicalLessonScheduleValidator::utc($instant))throw new \InvalidArgumentException('canonical_occupancy_interval_invalid');
        if($existingOccupiedEnd<=$existingStart||$candidateOccupiedEnd<=$candidateStart)throw new \InvalidArgumentException('canonical_occupancy_interval_invalid');
        return $existingStart<$candidateOccupiedEnd&&$existingOccupiedEnd>$candidateStart;
    }
}
