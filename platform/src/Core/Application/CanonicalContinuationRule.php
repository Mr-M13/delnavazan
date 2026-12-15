<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Phase 2A.2-Q post-intro continuation rule (owner decisions Q-D1…Q-D12, revised 2026-12-10).
 *
 * The rule derives the ONE expected first regular class slot from the authoritative introductory
 * occurrence's own wall-clock/timezone provenance — the intro day/time is expected to become the
 * ongoing regular day/time — and gives the Student a five-week payment window measured from the
 * introductory occurrence boundary. The expected slot is a scheduling preference, not a capacity
 * deadline: a later payment keeps the same weekly wall clock and schedules the first regular lesson
 * at the next occurrence after payment. Nothing here creates a Lesson, schedule, Term, payment or
 * entitlement.
 */
final class CanonicalContinuationRule {
    public const RULE_VERSION='canonical_continuation_v1';
    /**
     * The operator-attested re-open rule. The case keeps its one reservation row and its frozen
     * authorised interval; a re-open replaces only the bounded payment window it describes.
     */
    public const REOPEN_RULE_VERSION='canonical_continuation_reopen_v1';
    /** Five-week payment window, measured from the authoritative introductory occurrence boundary. */
    public const HOLD_DAYS=35;
    /** The thirty-day window used before the five-week rule, retained for already-frozen reservations. */
    public const PREVIOUS_HOLD_DAYS=30;
    public const DECISION_CONTINUE='continue_with_teacher';
    public const DECISION_DIFFERENT_TEACHER='different_teacher';
    public const DECISION_CONTACT_ME='contact_me';
    public const DECISION_NOT_CONTINUING='not_continuing';
    public const DECISION_TEACHER_UNSUITABLE='teacher_unsuitable';
    public const STUDENT_DECISIONS=array(
        self::DECISION_CONTINUE,self::DECISION_DIFFERENT_TEACHER,self::DECISION_CONTACT_ME,self::DECISION_NOT_CONTINUING,
    );
    public const ALL_DECISIONS=array(
        self::DECISION_CONTINUE,self::DECISION_DIFFERENT_TEACHER,self::DECISION_CONTACT_ME,self::DECISION_NOT_CONTINUING,self::DECISION_TEACHER_UNSUITABLE,
    );
    /** Only a continuing Student decision may hold capacity (Q-D3/Q-D4). */
    public const HOLDING_DECISIONS=array(self::DECISION_CONTINUE);
    /** Controlled, privacy-minimised optional feedback for not_continuing (Q-D10). */
    public const FEEDBACK_REASONS=array('teacher_fit','schedule','price','changed_mind','technical_experience','other','prefer_not_to_say');
    public const INTERVENTION_REASONS=array(
        'student_requested_different_teacher','student_requested_contact','teacher_match_unsuitable','integrity_conflict',
        'first_regular_slot_authority_required',
    );
    public const RESERVATION_STATES=array('active','expired','released','conflicted');

    /**
     * Resolve one EXPLICITLY AUTHORISED local wall-clock slot into exact UTC instants.
     *
     * This helper performs no recurrence reasoning and invents no future class: the slot, its
     * timezone and its wall clock must already come from an authoritative record (the Phase-Q
     * first-regular-slot authority). It only converts an authoritative wall clock into the exact UTC
     * interval plus wall-clock provenance, failing closed on an invalid, nonexistent or ambiguous
     * local time.
     *
     * @return array{starts_at_utc:string,ends_at_utc:string,occupied_ends_at_utc:string,duration_minutes:int,buffer_minutes:int,schedule_timezone:string,local_wall_date:string,local_wall_time:string}
     */
    public static function resolveWallClock(string $timezone,string $localDate,string $localTime,int $durationMinutes,int $bufferMinutes):array{
        if($timezone===''||$localDate===''||$localTime==='')throw new \InvalidArgumentException('continuation_intro_provenance_required');
        try{$zone=new \DateTimeZone($timezone);}catch(\Throwable$e){throw new \InvalidArgumentException('continuation_intro_provenance_required');}
        $local=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$localDate.' '.$localTime,$zone);
        if(!$local||$local->format('Y-m-d H:i:s')!==$localDate.' '.$localTime)throw new \InvalidArgumentException('continuation_slot_wall_clock_invalid');
        $duration=$durationMinutes;
        $buffer=max(0,min(240,$bufferMinutes));
        if($duration<5||$duration>480)throw new \InvalidArgumentException('continuation_course_duration_required');
        $end=$local->modify('+'.$duration.' minutes');
        if($end<=$local)throw new \InvalidArgumentException('continuation_slot_wall_clock_invalid');
        // Reject a wall clock the zone skips or repeats (DST gap / ambiguity): the authority must be
        // unambiguous before capacity can be held against it.
        $offsets=array();
        foreach($zone->getTransitions($local->getTimestamp()-172800,$end->getTimestamp()+172800)as$transition){
            $candidate=(new \DateTimeImmutable('@'.(strtotime($localDate.' '.$localTime.' UTC')-(int)$transition['offset'])))->setTimezone($zone);
            if($candidate->format('Y-m-d H:i:s')===$localDate.' '.$localTime)$offsets[(int)$transition['offset']]=true;
        }
        if(count($offsets)>1)throw new \InvalidArgumentException('continuation_slot_wall_clock_ambiguous');
        $utc=new \DateTimeZone('UTC');
        $starts=$local->setTimezone($utc)->format('Y-m-d H:i:s');
        $ends=$end->setTimezone($utc)->format('Y-m-d H:i:s');
        $occupied=$end->modify('+'.$buffer.' minutes')->setTimezone($utc)->format('Y-m-d H:i:s');
        return array(
            'starts_at_utc'=>$starts,'ends_at_utc'=>$ends,'occupied_ends_at_utc'=>$occupied,
            'duration_minutes'=>$duration,'buffer_minutes'=>$buffer,
            'schedule_timezone'=>$timezone,'local_wall_date'=>$localDate,'local_wall_time'=>$localTime,
        );
    }

    /**
     * Frozen payment-window expiry: five weeks after the authoritative introductory occurrence
     * boundary. The expected first regular slot is a scheduling preference and no longer shortens
     * the window; paying later schedules the first lesson at the next occurrence after payment.
     */
    public static function expiresAt(string $introOccurrenceEndUtc):string{
        if(!CanonicalContinuationValidator::utc($introOccurrenceEndUtc))throw new \InvalidArgumentException('continuation_expiry_source_required');
        return gmdate('Y-m-d H:i:s',strtotime($introOccurrenceEndUtc.' UTC')+self::HOLD_DAYS*86400);
    }

    /**
     * The operator re-open window: a fresh bounded period measured from the re-open instant. The
     * caller validates the 3–14 day bound; this helper only converts the exact UTC boundary.
     */
    public static function reopenExpiresAt(string $now,int $days):string{
        if(!CanonicalContinuationValidator::utc($now))throw new \InvalidArgumentException('continuation_expiry_source_required');
        return gmdate('Y-m-d H:i:s',strtotime($now.' UTC')+$days*86400);
    }

    /**
     * The previous thirty-day expiry, retained only so reservations frozen before the five-week
     * window keep validating and reusing their original boundary. New holds must use expiresAt().
     */
    public static function previousExpiresAt(string $introOccurrenceEndUtc):string{
        if(!CanonicalContinuationValidator::utc($introOccurrenceEndUtc))throw new \InvalidArgumentException('continuation_expiry_source_required');
        return gmdate('Y-m-d H:i:s',strtotime($introOccurrenceEndUtc.' UTC')+self::PREVIOUS_HOLD_DAYS*86400);
    }

    /**
     * Legacy six-day hold, retained only so reservations recorded before the thirty-day window stay
     * intelligible to the integrity validator. New holds must use expiresAt().
     */
    public static function legacyExpiresAt(string $introOccurrenceEndUtc,string $slotStartUtc):string{
        if(!CanonicalContinuationValidator::utc($introOccurrenceEndUtc)||!CanonicalContinuationValidator::utc($slotStartUtc))throw new \InvalidArgumentException('continuation_expiry_source_required');
        $boundary=gmdate('Y-m-d H:i:s',strtotime($introOccurrenceEndUtc.' UTC')+6*86400);
        return $slotStartUtc<$boundary?$slotStartUtc:$boundary;
    }

    /** Whether a frozen reservation expiry is valid under the current or an earlier frozen rule. */
    public static function acceptsFrozenExpiry(string $expiry,string $introOccurrenceEndUtc,string $slotStartUtc):bool{
        return $expiry===self::expiresAt($introOccurrenceEndUtc)
            ||$expiry===self::previousExpiresAt($introOccurrenceEndUtc)
            ||$expiry===self::legacyExpiresAt($introOccurrenceEndUtc,$slotStartUtc);
    }

    /** Controlled authority basis for an explicit post-intro first regular slot record. */
    public const SLOT_AUTHORITY_BASES=array('administrator_attestation','confirmed_booking_recurrence');
    public const SLOT_REASON_CODES=array('agreed_regular_slot','intro_slot_becomes_regular','rescheduled_agreement','confirmed_booking_weekly_slot');

    /** A reservation is capacity-effective only while it is active AND its frozen expiry has not passed. */
    public static function capacityEffective(string $state,string $expiresAt,string $now):bool{
        return $state==='active'&&$expiresAt>$now;
    }

    /**
     * A reservation may still proceed to an offer even when its anchor slot is
     * conflicted: a `conflicted` reservation holds no capacity (it is excluded from
     * `capacityEffective`) but the continuation may issue the offer and payment link
     * while the slot awaits resolution, provided its frozen expiry has not passed.
     */
    public static function proceedsToOffer(string $state,string $expiresAt,string $now):bool{
        if($state==='conflicted')return $expiresAt>$now;
        return self::capacityEffective($state,$expiresAt,$now);
    }
}
