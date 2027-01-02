<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Finance\Intro\IntroCheckoutRebookPreflight;
use Delnavazan\Platform\Core\Application\Finance\Intro\IntroPaymentService;
use Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonScheduleRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Core\Support\Identifier;

/**
 * The Academy ledger's own command surface for one confirmed introduction.
 *
 * These commands are deliberately separate from the workspace and portal
 * controllers. They reuse the booking lifecycle authority for cancellation and
 * rescheduling, and add one total-override Teacher allocation path that the
 * existing workspace never offered. Removing availability and occupancy is an
 * administrator attestation, not an inferred exception: every command requires
 * the total-override capabilities and writes append-only evidence.
 */
final class AcademyIntroCommandService {
    public const CANCEL_CAP = 'dzn_manage_booking_request_coordination';
    public const OVERRIDE_CAPS = array(
        'dzn_manage_booking_request_coordination',
        'dzn_manage_teacher_availability_assent',
        'dzn_override_canonical_lesson_schedule_availability',
    );
    /** The administrator continuation the Enrolments tab already uses to open the payment step. */
    public const ENROLMENT_CAPS = array(
        'dzn_manage_booking_request_coordination',
        'dzn_manage_post_intro_automation',
        'dzn_finalize_service_arrangements',
        'dzn_convert_service_arrangements_to_enrolments',
        'dzn_issue_commercial_offers',
    );
    public const RESEND_CAPS = array('dzn_manage_post_intro_automation');
    public const DECLINE_CAPS = array('dzn_manage_canonical_continuation');
    /** A manual match for an unconfirmed request is the existing matching authority. */
    public const MATCH_CAPS = array(
        'dzn_manage_booking_request_coordination',
        'dzn_manage_teacher_availability_assent',
    );

    private string $p;

    public function __construct(
        private ?IntroLessonLifecycleService $lifecycle = null,
        private ?IntroCheckoutRebookPreflight $checkoutPreflight = null
    ) {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
        $this->lifecycle ??= new IntroLessonLifecycleService();
        $this->checkoutPreflight ??= new IntroCheckoutRebookPreflight();
    }

    public static function canCancel(): bool {
        return current_user_can(self::CANCEL_CAP);
    }

    public static function canOverride(): bool {
        foreach (self::OVERRIDE_CAPS as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    /** A coordination match does not require the total schedule-override capability. */
    public static function canManualMatch(): bool {
        foreach (self::MATCH_CAPS as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    public static function canStartEnrolment(): bool {
        foreach (self::ENROLMENT_CAPS as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    public static function canResendPaymentLink(): bool {
        foreach (self::RESEND_CAPS as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    public static function canDeclineContinuation(): bool {
        foreach (self::DECLINE_CAPS as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return true;
    }

    /** Re-opening a lapsed payment window needs the same authority as opening the enrolment. */
    public static function canReopenContinuation(): bool {
        return self::canStartEnrolment();
    }

    /** Retiring a coordination request to the waiting list needs the coordination authority. */
    public static function canRetire(): bool {
        return self::canManualMatch();
    }

    /** Reactivating a waiting-list request (and booking it) needs the same matching authority. */
    public static function canReactivate(): bool {
        return self::canManualMatch();
    }

    /** The step-resume action needs the enrolment authority. */
    public static function canResumeEnrolment(): bool {
        return self::canStartEnrolment();
    }

    /** Moving the first regular class needs enrolment, continuation and commercial-capacity authority. */
    public static function canMoveFirstClass(): bool {
        foreach (array('dzn_manage_canonical_continuation', 'dzn_manage_commercial_capacity') as $capability) {
            if (!current_user_can($capability)) return false;
        }
        return self::canStartEnrolment();
    }

    /** @param list<string> $capabilities */
    private static function requireAll(array $capabilities): void {
        foreach ($capabilities as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
    }

    /**
     * Cancel one confirmed introduction. The lifecycle authority owns the
     * cancellation record, slot release, notices, provider retraction and audit.
     *
     * @return array<string,mixed>
     */
    public function cancel(int $requestId, int $confirmationId, int $confirmationVersion): array {
        if (!current_user_can(self::CANCEL_CAP)) throw new \RuntimeException('Unauthorized');
        if ($confirmationVersion < 1) throw new \InvalidArgumentException('A current booking confirmation version is required');
        $key = 'academy-cancel:' . $requestId . ':' . $confirmationId . ':' . $confirmationVersion . ':' . (int) get_current_user_id();
        return $this->lifecycle->cancel($requestId, 'admin', 'operational_change', $key, $confirmationId, $confirmationVersion);
    }

    /**
     * Move one confirmed introduction to a new local time in any timezone.
     *
     * The administrator's submission is the attestation: the lifecycle service
     * still validates a real local date/time and a future instant, then runs the
     * ordinary notification, requested-time, recurring-slot and provider paths.
     *
     * @return array<string,mixed>
     */
    public function reschedule(int $requestId, int $confirmationId, int $confirmationVersion, string $localDate, string $localTime, string $timezone): array {
        foreach (self::OVERRIDE_CAPS as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
        if ($confirmationVersion < 1) throw new \InvalidArgumentException('A current booking confirmation version is required');
        $key = 'academy-reschedule:' . $requestId . ':' . $confirmationId . ':' . $confirmationVersion . ':' . hash('sha256', $localDate . '|' . $localTime . '|' . $timezone);
        return $this->lifecycle->administratorTotalOverrideReschedule(
            $requestId,
            array('local_date' => $localDate, 'local_start_time' => $localTime, 'timezone' => $timezone),
            'operational_change',
            $key,
            $confirmationId,
            $confirmationVersion
        );
    }

    /**
     * Allocate a confirmed introduction to another active Teacher.
     *
     * Total override: the new Teacher does not need to teach the instrument, be
     * available, be ready, or be free at that instant. The previously promised
     * Student and Teacher agreement is the administrator's evidence. The absolute
     * UTC class instant does not move; only the Teacher, the Teacher-clock wall
     * representation, the payment obligation's Teacher, the classroom co-host
     * repair marker and the Student notice change.
     *
     * @return array{teacher_id:int,teacher_name:string,state:string,provider_sync:string,message:string}
     */
    public function allocate(int $requestId, int $teacherId, int $confirmationId = 0, int $expectedVersion = 0): array {
        foreach (self::OVERRIDE_CAPS as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
        if ($requestId < 1 || $teacherId < 1) throw new \InvalidArgumentException('Choose an introduction and a Teacher');
        global $wpdb;
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $now = gmdate('Y-m-d H:i:s');

        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Teacher allocation transaction start failed');
        }
        try {
            $request = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL FOR UPDATE",
                $requestId
            ));
            if (!$request) throw new \InvalidArgumentException('Introductory booking not found');
            $confirmation = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->p}booking_request_confirmations WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1 FOR UPDATE",
                $requestId
            ));
            if (!$confirmation) throw new \InvalidArgumentException('intro_booking_confirmation_required');
            if ($confirmationId > 0 && (int) $confirmation->id !== $confirmationId) {
                throw new \InvalidArgumentException('The booking changed. Reload the Enrolments tab and retry.');
            }
            if ($expectedVersion > 0 && (int) $confirmation->version !== $expectedVersion) {
                throw new \InvalidArgumentException('The booking changed. Reload the Enrolments tab and retry.');
            }
            if (!in_array((string) $confirmation->state, array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true)) {
                throw new \InvalidArgumentException('intro_lesson_not_allocatable');
            }
            $delivery = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->p}booking_request_teacher_deliveries WHERE id=%d FOR UPDATE",
                (int) $confirmation->delivery_id
            ));
            if (!$delivery) throw new \RuntimeException('Booking delivery not found');
            $teacher = $wpdb->get_row($wpdb->prepare(
                "SELECT id,reference_code,display_name,english_name,persian_name,email,timezone,status,archived_at FROM {$this->p}teachers WHERE id=%d",
                $teacherId
            ));
            if (!$teacher || (string) $teacher->status !== 'active' || $teacher->archived_at !== null) {
                throw new \InvalidArgumentException('Choose an active Teacher');
            }
            $timezone = trim((string) $teacher->timezone);
            if (!in_array($timezone, timezone_identifiers_list(), true)) {
                throw new \InvalidArgumentException('The Teacher needs a valid timezone before an allocation can be confirmed');
            }
            $priorTeacherId = (int) $confirmation->teacher_id;
            $teacherName = self::teacherName($teacher);
            if ($priorTeacherId === $teacherId) {
                $wpdb->query('COMMIT');
                return array('teacher_id' => $teacherId, 'teacher_name' => $teacherName, 'state' => 'already_allocated', 'provider_sync' => 'not_required', 'message' => $teacherName . ' already owns this introduction.');
            }

            $studentId = (int) ($request->student_id ?? 0);
            if ($studentId < 1) throw new \InvalidArgumentException('Resolved Student required');
            $schedules = new CanonicalLessonScheduleRepository();
            $schedules->ensureAndLockStudentRoot($studentId, $now, $actor);
            $schedules->ensureAndLockTeacherRoot($teacherId, $now, $actor);

            $utc = new \DateTimeImmutable((string) $confirmation->starts_at_utc, new \DateTimeZone('UTC'));
            $zone = new \DateTimeZone($timezone);
            $local = $utc->setTimezone($zone);
            $connectionId = 0;
            if (!class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceClassroomService')) {
                $connection = (new BookingTeacherResponseRepository())->activeConnection($teacherId, true);
                $connectionId = $connection ? (int) $connection->id : 0;
            }

            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}booking_request_confirmations SET teacher_id=%d,connection_id=%d,schedule_timezone=%s,local_wall_date=%s,local_wall_time=%s,version=version+1,updated_at=%s,updated_by=%d WHERE id=%d AND version=%d",
                $teacherId,
                $connectionId,
                $timezone,
                $local->format('Y-m-d'),
                $local->format('H:i:s'),
                $now,
                $actor,
                (int) $confirmation->id,
                (int) $confirmation->version
            ));
            if ($updated !== 1) throw new \RuntimeException('Booking confirmation changed concurrently');
            $deliveryUpdated = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}booking_request_teacher_deliveries SET teacher_id=%d,updated_at=%s WHERE id=%d",
                $teacherId,
                $now,
                (int) $delivery->id
            ));
            if ($deliveryUpdated !== 1) throw new \RuntimeException('Booking delivery changed concurrently');
            if ((int) ($confirmation->requested_time_id ?? 0) > 0) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->p}booking_request_requested_times SET timezone=%s,local_date=%s,local_start_time=%s,version=version+1 WHERE id=%d",
                    $timezone,
                    $local->format('Y-m-d'),
                    $local->format('H:i:s'),
                    (int) $confirmation->requested_time_id
                ));
            }

            // A pending or failed introduction obligation follows the Teacher. A paid,
            // refunded or cancelled obligation is financial history and is never rewritten.
            $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}intro_payment_obligations SET teacher_id=%d,version=version+1,updated_at=%s,updated_by=%d WHERE confirmation_id=%d AND state IN ('pending','failed')",
                $teacherId,
                $now,
                $actor,
                (int) $confirmation->id
            ));
            $continuationCaseId = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT cc.id FROM {$this->p}canonical_continuation_cases cc
                 INNER JOIN {$this->p}post_intro_preparations pi ON pi.continuation_case_id=cc.id
                 WHERE pi.booking_request_id=%d ORDER BY cc.id DESC LIMIT 1",
                $requestId
            ));
            if ($continuationCaseId > 0) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$this->p}canonical_continuation_cases SET teacher_id=%d,updated_at=%s,updated_by=%d WHERE id=%d",
                    $teacherId,
                    $now,
                    $actor,
                    $continuationCaseId
                ));
            }

            $this->markClassroomForCoHostRepair((int) $confirmation->id, $teacherId, $timezone, $now, $actor);
            $this->queueStudentNotice((int) $confirmation->id, (int) $delivery->id, $now);
            $this->audit($requestId, $priorTeacherId, $teacherId, (string) $confirmation->starts_at_utc, $timezone, $actor, $now);

            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Teacher allocation commit failed');
        } catch (\Throwable $exception) {
            $wpdb->query('ROLLBACK');
            throw $exception;
        }

        // The local allocation is authoritative. The class/Meet repair is an
        // idempotent follow-up; a provider outage leaves the co-host marker for the
        // existing Google Workspace worker instead of failing or reversing the move.
        $providerSync = 'queued';
        if (class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceClassroomService')) {
            try {
                (new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceClassroomService())->replaceBookingTeacher((int) $confirmation->id, $teacherId);
                $providerSync = 'updated';
            } catch (\Throwable) {
                $providerSync = 'queued';
            }
        }
        return array(
            'teacher_id' => $teacherId,
            'teacher_name' => $teacherName,
            'state' => (string) $confirmation->state,
            'provider_sync' => $providerSync,
            'message' => 'Introduction allocated to ' . $teacherName . '. The Student notice and the class co-host repair are queued.',
        );
    }

    /**
     * Coordinate one unconfirmed request by matching it to a Teacher.
     *
     * This is deliberately distinct from allocate(): there is no confirmation yet, so the request
     * is matched through the manual-match authority, which re-checks the requested time, identity,
     * Course, Teacher eligibility, occupancy, continuation holds and availability unless the
     * operator records the authority's own availability-preference override. Allocate() remains
     * the reallocation command for an existing confirmation and never runs this path.
     *
     * @return array<string,mixed>
     */
    public function manualMatch(int $requestId, int $requestedTimeId, int $teacherId, string $channel, string $reference, string $agreementAt, string $staffReason, string $overrideReason = ''): array {
        self::requireAll(self::MATCH_CAPS);
        if ($requestId < 1 || $requestedTimeId < 1 || $teacherId < 1) {
            throw new \InvalidArgumentException('Choose the request, one requested time and a Teacher.');
        }
        $channel = sanitize_key($channel);
        $reference = trim($reference);
        $agreementAt = trim($agreementAt);
        $staffReason = trim($staffReason);
        if ($reference === '') throw new \InvalidArgumentException('Record an attributable Teacher agreement reference.');
        if (mb_strlen($staffReason) < 3 || mb_strlen($staffReason) > 1000) throw new \InvalidArgumentException('Record the staff reason for this manual match (3 to 1000 characters).');
        $overrideReason = sanitize_key($overrideReason);
        $key = 'academy-manual-match:' . $requestId . ':' . $requestedTimeId . ':' . $teacherId . ':'
            . hash('sha256', $channel . '|' . $reference . '|' . $agreementAt . '|' . $staffReason . '|' . $overrideReason);
        $result = (new AdministratorBookingMatchService())->confirm(
            $requestId,
            $requestedTimeId,
            $teacherId,
            array(
                'agreement_channel' => $channel,
                'agreement_reference' => $reference,
                'agreement_at' => $agreementAt,
                'staff_reason' => $staffReason,
                'override_reason_code' => $overrideReason,
            ),
            $key,
            false
        );
        return $result + array(
            'message' => 'The request was matched to the Teacher and confirmed through the normal booking path. The Student notice and the provider projection follow the normal confirmation flow.',
        );
    }

    /** @return WaitingListService */
    private function waitingList(): WaitingListService {
        return new WaitingListService();
    }

    /**
     * Move a coordination request to the waiting list.
     *
     * The request keeps its submitted lifecycle but leaves the allocation queue; the no-match
     * WhatsApp notice is scheduled against the original requested time.
     *
     * @return array<string,mixed>
     */
    public function retire(int $requestId, string $reasonCode, string $commandKey): array {
        self::requireAll(self::MATCH_CAPS);
        return $this->waitingList()->retire($requestId, $reasonCode, $commandKey) + array(
            'message' => 'The request was retired to the waiting list.',
        );
    }

    /**
     * Reactivate a waiting-list request, defaulting to the next occurrence of its original
     * weekday and time.
     *
     * @return array<string,mixed>
     */
    public function reactivate(int $requestId, string $commandKey): array {
        self::requireAll(self::MATCH_CAPS);
        return $this->waitingList()->reactivate($requestId, $commandKey) + array(
            'message' => 'The request was reactivated for coordination at its original weekday and time.',
        );
    }

    /**
     * Book a waiting-list request for a chosen Teacher and a chosen date/time.
     *
     * This is the second of the deliberate two steps: the request is reactivated to 'unresolved'
     * with the chosen requested time, then confirmed through the normal manual-match authority so
     * the confirmation, Student notice and provider projection take over from there. No Teacher
     * offer is sent (the manual-match authority never sends offers).
     *
     * @return array<string,mixed>
     */
    public function confirmBooking(int $requestId, int $teacherId, string $channel, string $reference, string $agreementAt, string $staffReason, string $overrideReason, string $localDate, string $localStartTime): array {
        self::requireAll(self::MATCH_CAPS);
        if ($requestId < 1 || $teacherId < 1) throw new \InvalidArgumentException('Choose the request and a Teacher.');
        $channel = sanitize_key($channel);
        $reference = trim($reference);
        $agreementAt = trim($agreementAt);
        $staffReason = trim($staffReason);
        $localDate = trim($localDate);
        $localStartTime = trim($localStartTime);
        if ($reference === '') throw new \InvalidArgumentException('Record an attributable Teacher agreement reference.');
        if (mb_strlen($staffReason) < 3 || mb_strlen($staffReason) > 1000) throw new \InvalidArgumentException('Record the staff reason for this booking (3 to 1000 characters).');
        if ($localDate === '' || $localStartTime === '') throw new \InvalidArgumentException('Choose the date and time for the introduction.');
        $overrideReason = sanitize_key($overrideReason);
        $commandKey = wp_generate_uuid4();
        $reactivation = $this->waitingList()->reactivate($requestId, 'academy-confirm-booking:' . $commandKey, $localDate, $localStartTime);
        $requestedTimeId = (int) ($reactivation['requested_time_id'] ?? 0);
        if ($requestedTimeId < 1) throw new \RuntimeException('The reactivated request did not produce a requested time.');
        $key = 'academy-confirm-booking:' . $requestId . ':' . $requestedTimeId . ':' . $teacherId . ':'
            . hash('sha256', $channel . '|' . $reference . '|' . $agreementAt . '|' . $staffReason . '|' . $overrideReason);
        $result = (new AdministratorBookingMatchService())->confirm(
            $requestId,
            $requestedTimeId,
            $teacherId,
            array(
                'agreement_channel' => $channel,
                'agreement_reference' => $reference,
                'agreement_at' => $agreementAt,
                'staff_reason' => $staffReason,
                'override_reason_code' => $overrideReason,
            ),
            $key,
            false
        );
        $this->waitingList()->markBooked($requestId, gmdate('Y-m-d H:i:s'));
        return $result + array(
            'message' => 'The waiting-list request was booked for the chosen Teacher, date and time. The normal booking path took over from confirmation.',
        );
    }

    /** @return list<array{id:int,name:string,reference:string,timezone:string}> */
    public static function activeTeachers(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT id,reference_code,display_name,english_name,persian_name,timezone
             FROM {$wpdb->prefix}dzn_teachers
             WHERE status='active' AND archived_at IS NULL
             ORDER BY COALESCE(NULLIF(display_name,''),NULLIF(english_name,''),persian_name),id"
        );
        $teachers = array();
        foreach ((array) $rows as $row) {
            $teachers[] = array(
                'id' => (int) $row->id,
                'name' => self::teacherName($row),
                'reference' => (string) ($row->reference_code ?? ''),
                'timezone' => (string) ($row->timezone ?? ''),
            );
        }
        return $teachers;
    }

    /**
     * Create one introduction for an existing Student with a total scheduling override.
     *
     * The booking authority still owns the request, the identity evidence, the
     * confirmation and the provider projection; this command only supplies the
     * operator's attestation that the Teacher and Student are already organised.
     * The Teacher's published availability, existing classes, continuation holds
     * and capacity claims are bypassed; the active Student, the active introductory
     * Course, an eligible active Teacher, a future instant, the Student's own class
     * conflict and the recorded Teacher agreement are not.
     *
     * @return array<string,mixed>
     */
    public function create(
        int $studentId,
        int $courseId,
        int $teacherId,
        string $localDate,
        string $localTime,
        string $timezone,
        string $staffReason,
        string $agreementChannel,
        string $agreementReference,
        string $agreementAt,
        string $idempotencyKey
    ): array {
        foreach (self::OVERRIDE_CAPS as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
        $staffReason = trim($staffReason);
        if (mb_strlen($staffReason) < 3) throw new \InvalidArgumentException('Record the staff reason for this total override');
        $key = trim($idempotencyKey);
        if ($key === '') $key = 'academy-create:' . $studentId . ':' . $courseId . ':' . $teacherId . ':' . hash('sha256', $localDate . '|' . $localTime . '|' . $timezone);
        $result = (new AdministratorIntroBookingService())->create(
            $studentId,
            $courseId,
            $teacherId,
            array('local_date' => $localDate, 'local_start_time' => $localTime, 'timezone' => $timezone),
            array(
                'agreement_channel' => $agreementChannel,
                'agreement_reference' => $agreementReference,
                'agreement_at' => $agreementAt,
                'staff_reason' => $staffReason,
                'override_reason_code' => 'operational_exception',
            ),
            $key,
            true
        );
        $reference = (string) ($result['request_reference'] ?? '');
        return $result + array(
            'message' => 'Introduction created for the Student'
                . ($reference !== '' ? ' (' . $reference . ')' : '')
                . '. The Student notice and the provider projection follow the normal booking path.',
        );
    }

    /**
     * Open the post-intro enrolment and queue the payment link.
     *
     * This is the same administrator continuation the Enrolments tab uses: it records the
     * agreement, the arrangement and the canonical continuation, then issues the offer and the
     * payment obligation. No class, no charge and no verified payment is created here.
     *
     * @return array<string,mixed>
     */
    public function startEnrolment(int $requestId, string $planKind, string $note): array {
        self::requireAll(self::ENROLMENT_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 1000) throw new \InvalidArgumentException('Record what was agreed and by whom before opening the payment step.');
        $planKind = $planKind === 'two_instalments' ? 'two_instalments' : 'full';
        $preparation = (new PostIntroRepository())->preparationByBooking($requestId);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        $result = (new PostIntroContinuationService())->continueAsAdministrator(
            (string) $preparation->uid,
            (int) get_current_user_id(),
            array('plan_kind' => $planKind, 'payment_mode' => 'pending', 'note' => $note)
        );
        $state = (string) ($result['state'] ?? 'unknown');
        return $result + array(
            'message' => 'The enrolment was opened (' . $state . '). The offer is issued and the payment link is queued; '
                . 'no class exists until the payment is verified. The Student chooses full payment or instalments in their account.',
        );
    }

    /**
     * Re-queue the existing post-intro payment link.
     *
     * The notification authority owns the transport policy: it refuses a second send inside
     * 24 hours, a Student decision and a verified payment, and it never claims delivery.
     *
     * @return array<string,mixed>
     */
    public function resendPaymentLink(int $requestId): array {
        self::requireAll(self::RESEND_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $key = 'academy-resend:' . $requestId . ':' . (int) get_current_user_id() . ':'
            . (function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('academy', true));
        $result = (new PostIntroNotificationAdministrationService())->resendPaymentLink($requestId, $key);
        return $result + array(
            'message' => 'The payment link is queued again. Delivery is not confirmed until transport evidence exists.',
        );
    }

    /**
     * Record that the Student is not continuing, through the canonical continuation authority.
     *
     * This is the same decision the Student can record in the portal, written with the
     * administrator attestation. It releases any held first regular slot, closes the case and
     * keeps the append-only decision history; it never deletes an introduction.
     *
     * @return array<string,mixed>
     */
    public function declineContinuation(int $requestId, string $note): array {
        self::requireAll(self::DECLINE_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('Record why the introduction is not converting (3 to 500 characters).');
        $preparation = (new PostIntroRepository())->preparationByBooking($requestId);
        $lessonId = $preparation ? (int) ($preparation->intro_lesson_id ?? 0) : 0;
        if ($lessonId < 1) $lessonId = $this->introLessonId($requestId);
        if ($lessonId < 1) throw new \InvalidArgumentException('introductory_lesson_required');
        $key = 'academy-decline:' . $requestId . ':' . $lessonId . ':' . (int) get_current_user_id();
        $result = (new CanonicalContinuationService())->stopContinuationAsAdministrator(
            $lessonId,
            array(
                'evidence_channel' => 'staff_record',
                'evidence_at' => gmdate('Y-m-d H:i:s'),
                'evidence_reference' => trim('academy-decline:' . $requestId . ':' . $note),
            ),
            $key
        );
        $this->auditDecline($requestId, $lessonId, $note);
        $already = !empty($result['already_closed']);
        return $result + array(
            'message' => $already
                ? 'This introduction was already recorded as not converting.'
                : 'The introduction was recorded as not converting and it left the Completed list.',
        );
    }

    /**
     * Re-open one lapsed, never-paid continuation payment window for a bounded number of days.
     *
     * The case owns exactly one reservation; this command re-opens that same hold under a fresh
     * operator-attested window (never a second row), expires the stale plan that was bound to the
     * lapsed hold, closes its hosted Checkout attempts, and returns the preparation to the plan
     * chooser. The Teacher's next weekly occurrence is checked first, so a slot that is now
     * occupied is refused rather than sold twice. No class, charge or verified payment is created;
     * the Student chooses the plan and pays in their own account.
     *
     * @return array<string,mixed>
     */
    public function reopenContinuation(int $requestId, string $note, int $days = 7): array {
        self::requireAll(self::ENROLMENT_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('Record why the payment window is being reopened (3 to 500 characters).');
        if ($days < 3 || $days > 14) throw new \InvalidArgumentException('continuation_reopen_days_invalid');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        if (!in_array((string) $preparation->state, array('prepared', 'checkout_pending', 'expired', 'exception'), true)) {
            throw new \InvalidArgumentException('continuation_reopen_not_eligible');
        }
        $caseId = (int) ($preparation->continuation_case_id ?? 0);
        if ($caseId < 1) throw new \InvalidArgumentException('continuation_reopen_not_eligible');
        global $wpdb;
        $delivered = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}booking_request_intro_outcomes WHERE booking_request_id=%d AND outcome='delivered' LIMIT 1",
            $requestId
        ));
        if ($delivered === null) throw new \InvalidArgumentException('continuation_reopen_not_eligible');
        $offer = $repository->offerByContinuationCase($caseId);
        if (!$offer) throw new \InvalidArgumentException('continuation_reopen_offer_required');
        $now = gmdate('Y-m-d H:i:s');
        if ((string) $offer->state !== 'issued') {
            throw new \InvalidArgumentException('continuation_reopen_not_lapsed');
        }
        // A healthy continuation needs no repair: refuse while the hold itself is still live. The
        // repair case is a closed hold whose offer is still open (an earlier operator reopened only
        // the offer deadline), so the offer's own expiry is not the eligibility test.
        $hold = $wpdb->get_row($wpdb->prepare(
            "SELECT state,expires_at FROM {$this->p}canonical_continuation_reservations WHERE continuation_case_id=%d",
            $caseId
        ));
        if ($hold !== null && (string) $hold->state === 'active' && !EmergencySuspensionService::deadlinePassed((string) $hold->expires_at, $now)) {
            throw new \InvalidArgumentException('continuation_reopen_not_lapsed');
        }
        // Refuse before anything moves: a plan that already took money is never reopened.
        $settled = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->p}commercial_obligation_settlements settlement INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id WHERE obligation.offer_id=%d",
            (int) $offer->id
        ));
        if ($settled > 0) throw new \InvalidArgumentException('continuation_reopen_payment_exists');
        // The re-open is the canonical hold moving under its own rule; the expired plan is retired
        // so the Student sees the plan chooser again instead of a stale "continue" action. Closing
        // the old Checkout attempts first keeps every write retryable until the commercial authority
        // has authoritatively closed the offer; that close is also the guard against a concurrent
        // accepted payment, so the preparation is detached only after it succeeds.
        $reopened = (new CanonicalContinuationService())->reopenReservation($caseId, $days, $actor);
        $commercial = new CommercialOfferService();
        $commercial->closeActiveCheckoutSessions((int) $offer->id, $now);
        $commercial->expire(
            (int) $offer->id,
            array(
                'reason_code' => 'academy_reopen',
                'evidence_channel' => 'staff_record',
                'evidence_reference' => 'academy-reopen:' . $requestId . ':' . (string) $offer->uid,
                'evidence_at' => $now,
            ),
            'academy-reopen-expire:' . $requestId . ':' . (string) $offer->uid
        );
        $repository->updatePreparation((int) $preparation->id, array(
            'state' => 'prepared',
            'offer_id' => 0,
            'offer_uid' => '',
            'exception_code' => null,
            'exception_detail' => null,
            'updated_at' => $now,
        ));
        $this->auditReopen($requestId, $caseId, (int) $offer->id, (string) $offer->expires_at, $reopened, $days, $note, $actor);
        return array(
            'message' => 'The payment window was reopened until ' . (string) $reopened['expires_at'] . ' UTC ('
                . $days . ' days). The Student now chooses the full or two-instalment plan and completes payment in their own account; no class exists until the payment is verified.',
            'reservation_id' => (int) $reopened['reservation_id'],
            'expires_at' => (string) $reopened['expires_at'],
        );
    }

    /**
     * Controlled administrator correction for a legacy delivered introduction whose original
     * occurrence can no longer be reconstructed from the records.
     *
     * The attested occurrence freezes the historical fact used by the continuation preparation;
     * the attestation is append-only (one per booking request) and the delivery outcome's recorded
     * end remains the occurrence end, so a later confirmation edit can never rewrite history.
     */
    public function attestIntroOccurrence(int $requestId, string $timezone, string $localDate, string $localStartTime, string $note): array {
        self::requireAll(self::ENROLMENT_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('Record the evidence for this historical occurrence (3 to 500 characters).');
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $localDate) !== 1) throw new \InvalidArgumentException('intro_occurrence_attestation_date_required');
        if (preg_match('/^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$/', $localStartTime) !== 1) throw new \InvalidArgumentException('intro_occurrence_attestation_time_required');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $repository = new PostIntroRepository();
        $outcome = $repository->outcomeByBooking($requestId);
        if (!$outcome) throw new \InvalidArgumentException('intro_occurrence_attestation_outcome_required');
        $confirmation = $repository->confirmationByBooking($requestId);
        if (!$confirmation) throw new \InvalidArgumentException('confirmed_intro_booking_required');
        $timezone = \Delnavazan\Platform\Core\Application\Normalizer::timezone($timezone);
        $localTime = strlen($localStartTime) === 5 ? $localStartTime . ':00' : $localStartTime;
        $startsAtUtc = $this->wallClockToUtc($timezone, $localDate, $localTime);
        $endsAtUtc = (string) $outcome->occurred_at;
        if ($startsAtUtc >= $endsAtUtc) throw new \InvalidArgumentException('intro_occurrence_attestation_out_of_order');
        $preparation = $repository->preparationByBooking($requestId);
        $now = gmdate('Y-m-d H:i:s');
        $digest = hash_hmac('sha256', implode('|', array('intro-occurrence-attestation', $requestId, $startsAtUtc, $endsAtUtc, $timezone, $localDate, $localTime, $actor)), wp_salt('dzn_platform_audit'));
        $repository->insertOccurrenceAttestation(array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
            'booking_request_id' => $requestId,
            'confirmation_id' => (int) $confirmation->id,
            'intro_lesson_id' => $preparation ? (int) ($preparation->intro_lesson_id ?? 0) : null,
            'teacher_id' => (int) $confirmation->teacher_id,
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'schedule_timezone' => $timezone,
            'local_wall_date' => $localDate,
            'local_wall_time' => $localTime,
            'starts_at_utc' => $startsAtUtc,
            'ends_at_utc' => $endsAtUtc,
            'note' => $note,
            'evidence_reference_digest' => $digest,
            'recorded_at' => $now,
            'created_at' => $now,
        ));
        $this->auditAttestedOccurrence($requestId, (int) $confirmation->id, $startsAtUtc, $endsAtUtc, $timezone, $note, $actor);
        (new PostIntroPreparationService())->prepare((int) $outcome->id);
        return array(
            'message' => 'The historical occurrence was attested and the continuation preparation restarted from it.',
            'starts_at_utc' => $startsAtUtc,
            'ends_at_utc' => $endsAtUtc,
        );
    }

    /**
     * Set or move the first regular class to an explicit date, time and timezone.
     *
     * Before activation this moves the continuation hold and the recurring pattern in place
     * (never the introductory occurrence); after activation it revises the first canonical
     * lesson through the canonical schedule authority, which moves its satisfied capacity
     * interval with it.
     */
    public function moveFirstClass(int $requestId, string $timezone, string $localDate, string $localStartTime, string $note): array {
        self::requireAll(array_merge(self::ENROLMENT_CAPS, array('dzn_manage_canonical_continuation', 'dzn_manage_commercial_capacity')));
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) throw new \InvalidArgumentException('Record why the first regular class is moving (3 to 500 characters).');
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $localDate) !== 1) throw new \InvalidArgumentException('first_regular_class_date_required');
        if (preg_match('/^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$/', $localStartTime) !== 1) throw new \InvalidArgumentException('first_regular_class_time_required');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_invitation_not_found');
        $timezone = \Delnavazan\Platform\Core\Application\Normalizer::timezone($timezone);
        $localTime = strlen($localStartTime) === 5 ? $localStartTime . ':00' : $localStartTime;
        $key = 'academy-move-first-class:' . $requestId . ':' . $actor . ':' . \Delnavazan\Platform\Core\Support\Identifier::uid();
        $input = array(
            'schedule_timezone' => $timezone,
            'local_wall_date' => $localDate,
            'local_wall_time' => $localTime,
            'evidence_channel' => 'staff_record',
            'evidence_reference' => 'academy-move-first-class:' . $requestId . ':' . $note,
            'evidence_at' => gmdate('Y-m-d H:i:s'),
        );
        $moved = null;
        global $wpdb;
        $enrolmentId = (int) ($preparation->enrolment_id ?? 0);
        $firstLesson = null;
        if ($enrolmentId > 0) {
            $term = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$this->p}terms WHERE enrolment_id=%d AND archived_at IS NULL ORDER BY sequence_number ASC LIMIT 1", $enrolmentId));
            if ($term) {
                $firstLesson = $wpdb->get_row($wpdb->prepare("SELECT id,teacher_assignment_id FROM {$this->p}lessons WHERE term_id=%d AND lesson_type='standard' AND canonical_sequence=1 AND archived_at IS NULL LIMIT 1", (int) $term->id));
            }
            if (!$firstLesson) throw new \InvalidArgumentException('first_regular_class_not_found');
        }
        if ($firstLesson !== null) {
            $scheduleRepository = new CanonicalLessonScheduleRepository();
            $applicable = $scheduleRepository->applicableVersion((int) $firstLesson->id);
            if (!$applicable) throw new \InvalidArgumentException('first_regular_class_not_found');
            $moved = (new CanonicalLessonScheduleService())->revise(
                (int) $firstLesson->id,
                (int) $firstLesson->teacher_assignment_id,
                array(
                    'schedule_timezone' => $timezone,
                    'local_wall_date' => $localDate,
                    'local_wall_time' => $localTime,
                    'expected_schedule_version_id' => (int) $applicable->id,
                    'reason_code' => 'agreed_replacement_slot',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'academy-move-first-class:' . $requestId,
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                    'availability_override' => false,
                ),
                $key
            );
        } else {
            $introLessonId = (int) ($preparation->intro_lesson_id ?? 0);
            if ($introLessonId < 1) $introLessonId = $this->introLessonId($requestId);
            if ($introLessonId < 1) throw new \InvalidArgumentException('introductory_lesson_required');
            $continuation = new CanonicalContinuationService();
            $moved = $continuation->moveFirstRegularSlot($introLessonId, $input, $key);
            $patternId = (int) ($preparation->pattern_id ?? 0);
            if ($patternId > 0) {
                (new CommercialPatternService())->reschedule($patternId, $input, $key . ':pattern');
            }
        }
        $this->auditFirstClassMoved($requestId, (int) ($preparation->intro_lesson_id ?? 0), $timezone, $localDate, $localTime, $note, $actor);
        return $moved + array(
            'message' => 'The first regular class was moved to ' . $localDate . ' ' . substr($localTime, 0, 5) . ' (' . $timezone . '). The introductory occurrence and its history were not changed.',
        );
    }

    /**
     * The single Academy recovery action: resume the enrolment from the first incomplete step.
     *
     * Delegates to the step-resume engine; every attempt is recorded in the append-only
     * recovery history with a correlation id.
     */
    public function resumeEnrolment(int $requestId, string $note): array {
        self::requireAll(self::ENROLMENT_CAPS);
        if ($requestId < 1) throw new \InvalidArgumentException('Choose a completed introduction first.');
        $note = trim($note);
        if (mb_strlen($note) < 1 || mb_strlen($note) > 1000) throw new \InvalidArgumentException('Record a note for the resume (1 to 1000 characters).');
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        return (new PostIntroEnrolmentResumeService())->resume($requestId, $actor, $note);
    }

    /** @return array<string,mixed> */
    private function auditAttestedOccurrence(int $requestId, int $confirmationId, string $startsAtUtc, string $endsAtUtc, string $timezone, string $note, int $actor): array {
        $now = gmdate('Y-m-d H:i:s');
        $key = hash_hmac('sha256', 'intro-attest-occurrence:' . $requestId . ':' . $startsAtUtc . ':' . $endsAtUtc, wp_salt('dzn_platform_audit'));
        global $wpdb;
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'post_intro.occurrence_attested',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'staff_record',
            'safe_detail' => wp_json_encode(array('confirmation_id' => $confirmationId, 'starts_at_utc' => $startsAtUtc, 'ends_at_utc' => $endsAtUtc, 'timezone' => $timezone, 'note' => $note)),
            'idempotency_key' => $key,
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_occurrence_attestation_audit_failed');
        return array('audited' => true);
    }

    /** @return array<string,mixed> */
    private function auditFirstClassMoved(int $requestId, int $introLessonId, string $timezone, string $localDate, string $localTime, string $note, int $actor): array {
        $now = gmdate('Y-m-d H:i:s');
        $key = hash_hmac('sha256', 'intro-move-first-class:' . $requestId . ':' . $timezone . ':' . $localDate . ':' . $localTime, wp_salt('dzn_platform_audit'));
        global $wpdb;
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'post_intro.first_class_moved',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'agreed_replacement_slot',
            'safe_detail' => wp_json_encode(array('intro_lesson_id' => $introLessonId, 'timezone' => $timezone, 'local_wall_date' => $localDate, 'local_wall_time' => $localTime, 'note' => $note)),
            'idempotency_key' => $key,
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_first_class_move_audit_failed');
        return array('audited' => true);
    }

    /** Convert a wall date/time in an IANA timezone to a verified UTC instant. */
    private function wallClockToUtc(string $timezone, string $date, string $time): string {
        try {
            $zone = new \DateTimeZone($timezone);
            $local = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time, $zone);
            if ($local === false) throw new \Exception('Invalid wall clock');
            $roundTrip = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local->format('Y-m-d H:i:s'), $zone);
            if ($roundTrip === false || $roundTrip->format('U') !== $local->format('U')) throw new \Exception('Ambiguous wall clock');
            return $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('intro_occurrence_attestation_time_invalid');
        }
    }

    /**
     * Replace one introduction atomically at a time the administrator agreed with the Student.
     *
     * The replacement is created inside the same database transaction that closes the original
     * confirmation (or continuation) and the unpaid post-intro plan. A collision, invalid time,
     * concurrent claim or any authority refusal rolls the whole transaction back, so the original
     * confirmation, continuation hold and payment link survive exactly as they were. A
     * connection-scoped named lock serialises rebooks of the same request, and the stable audit key
     * makes a duplicate or concurrent retry replay the one committed replacement instead of
     * creating a second one.
     *
     * Provider projection is deferred until after commit; notification rows are transactional.
     *
     * @return array<string,mixed>
     */
    public function rebook(int $requestId, int $confirmationId, int $confirmationVersion, int $teacherId, string $localDate, string $localTime, string $timezone): array {
        self::requireAll(self::OVERRIDE_CAPS);
        if ($requestId < 1 || $teacherId < 1) throw new \InvalidArgumentException('Choose an introduction and a Teacher');
        global $wpdb;
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $localDate = trim($localDate);
        $localTime = trim($localTime);
        $timezone = trim($timezone);
        $now = gmdate('Y-m-d H:i:s');
        $lockName = 'dzn_academy_rebook_' . $requestId;
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)', $lockName, 5));
        if ((string) $locked !== '1') throw new \RuntimeException('intro_rebook_in_progress');
        $bookingLockStudentId = 0;

        try {
            // A retry of the same replacement replays its committed audit evidence before any new
            // work. The key intentionally excludes the new request id, which does not exist yet.
            $auditDigest = $this->rebookAuditDigest($requestId, $teacherId, $localDate, $localTime, $timezone);
            $committed = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$this->p}platform_audit_events
                  WHERE event_type='booking_request.intro_rebooked' AND idempotency_key=%s LIMIT 1",
                $auditDigest
            ));
            if ($committed) return $this->replayRebook($committed);
            // A second, different replacement for the same original is never allowed. The named
            // lock serialises the two attempts, so this committed audit is authoritative.
            $different = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$this->p}platform_audit_events
                  WHERE event_type='booking_request.intro_rebooked' AND aggregate_id=%d LIMIT 1",
                $requestId
            ));
            if ($different !== null) throw new \RuntimeException('intro_rebook_already_replaced');

            // Prove a hosted Checkout is no longer payable before the transaction starts. This is a
            // provider read only; the original page is never expired here, so a later refusal cannot
            // leave the original lesson alive with a dead payment link.
            $checkoutProof = $this->checkoutPreflight->resolve($requestId, $now);
            if (empty($checkoutProof['eligible'])) {
                $reason = (string) ($checkoutProof['reason'] ?? 'intro_rebook_checkout_unverified');
                if ($reason === 'intro_rebook_payment_exists') throw new \InvalidArgumentException($reason);
                throw new \RuntimeException($reason);
            }

            $observed = $this->originalRow(
                "SELECT id,student_id,selected_intro_course_id,reference_code FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL",
                array($requestId)
            );
            if (!$observed) throw new \InvalidArgumentException('Introductory booking not found');
            $studentId = (int) ($observed->student_id ?? 0);
            $courseId = (int) ($observed->selected_intro_course_id ?? 0);
            if ($studentId < 1) throw new \InvalidArgumentException('Resolved Student required');
            if ($courseId < 1) throw new \InvalidArgumentException('The introduction has no selected instrument course to rebook');
            $observedConfirmation = $this->originalRow(
                "SELECT id,teacher_id FROM {$this->p}booking_request_confirmations
                  WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
                array($requestId)
            );
            if (!$observedConfirmation) throw new \InvalidArgumentException('intro_rebook_not_eligible');
            $originalTeacherId = (int) ($observedConfirmation->teacher_id ?? 0);
            $rootTeacherIds = array_values(array_unique(array_filter(
                array($originalTeacherId, $teacherId),
                static fn(int $id): bool => $id > 0
            )));
            sort($rootTeacherIds, SORT_NUMERIC);

            // Announce the wait before taking the shared booking lock (the cancellation race
            // observes this marker), then serialize with cancellation before any row lock.
            do_action('dzn_academy_rebook_root_waiting', $requestId, $studentId);
            PostIntroBookingLock::acquire($studentId);
            $bookingLockStudentId = $studentId;
            if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false
                || $wpdb->query('START TRANSACTION') === false) {
                throw new \RuntimeException('intro_rebook_transaction_start_failed');
            }
            try {
                // Global order: Student root, then every relevant Teacher root in ascending order,
                // then the original rows. Cancellation uses the same Student -> Teacher order, and
                // the target/original Teacher roots are the contested resources for rebook versus
                // cancellation, so no command can hold a row while waiting behind the other root.
                $roots = new CanonicalLessonScheduleRepository();
                // The commercial serialization root precedes the scheduling chain: the atomic
                // cancellation and unpaid-plan closure inside this transaction expire commercial
                // offers, and commercial commands hold this root before Teacher roots.
                (new \Delnavazan\Platform\Core\Infrastructure\Repository\CommercialAuthorityRepository())->lockAccountRoot($studentId, $actor);
                $roots->ensureAndLockStudentRoot($studentId, $now, $actor);
                do_action('dzn_academy_rebook_teacher_lock_waiting', $requestId, implode(',', $rootTeacherIds));
                foreach ($rootTeacherIds as $rootTeacherId) $roots->ensureAndLockTeacherRoot($rootTeacherId, $now, $actor);
                do_action('dzn_academy_rebook_transaction_started', $requestId, $teacherId);

                // Re-read under the roots and prove the original did not change between the first
                // read and the lock.
                $request = $this->originalRow(
                    "SELECT * FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL FOR UPDATE",
                    array($requestId)
                );
                if (!$request) throw new \InvalidArgumentException('Introductory booking not found');
                if ((int) ($request->student_id ?? 0) !== $studentId
                    || (int) ($request->selected_intro_course_id ?? 0) !== $courseId) {
                    throw new \RuntimeException('intro_rebook_original_changed');
                }
                $reference = trim((string) ($request->reference_code ?? ''));

                // A plan that already recorded money is an escalated case, not a rebooking.
                $this->assertRebookable($requestId);

                $confirmation = $this->originalRow(
                    "SELECT * FROM {$this->p}booking_request_confirmations
                      WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1 FOR UPDATE",
                    array($requestId)
                );
                // A rebook target always has a confirmation. Treat a failed/null read as a
                // refusal before touching the payment link or any other original record.
                if ($confirmation === null) throw new \InvalidArgumentException('intro_rebook_not_eligible');
                if ((int) $confirmation->id !== (int) $observedConfirmation->id
                    || (int) $confirmation->teacher_id !== $originalTeacherId) {
                    // The Teacher root set was chosen from the preview; a changed confirmation
                    // means those roots no longer cover the aggregate. Refuse before any write.
                    throw new \RuntimeException('intro_rebook_original_changed');
                }
                $live = in_array((string) $confirmation->state, array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true)
                    && (string) $confirmation->starts_at_utc > $now;

                $lessonId = 0;
                if ($live) {
                    if ($confirmationVersion < 1) throw new \InvalidArgumentException('A current booking confirmation version is required');
                    if ($confirmationId > 0 && (int) $confirmation->id !== $confirmationId) {
                        throw new \RuntimeException('The booking changed. Reload the Enrolments tab and retry.');
                    }
                    if ((int) $confirmation->version !== $confirmationVersion) {
                        throw new \RuntimeException('The booking changed. Reload the Enrolments tab and retry.');
                    }
                } else {
                    // The introduction already happened. Validate its continuation authority and
                    // lesson before the payment link is touched.
                    $this->assertContinuationRebookable($requestId);
                    $lessonId = $this->introLessonId($requestId);
                    if ($lessonId < 1) throw new \InvalidArgumentException('intro_rebook_continuation_required');
                }

                // The original introductory payment link is resolved under its own row lock after
                // the confirmation/continuation eligibility is known. A paid/refunded original is
                // refused; a pending one is closed only when the preflight proved its Checkout can
                // no longer take money.
                $payment = (new IntroPaymentService())->closeForRebookWithinTransaction(
                    $requestId,
                    'superseded_by_rebook',
                    $now,
                    array(
                        'session_id' => (int) ($checkoutProof['session_id'] ?? 0),
                        'not_payable' => !empty($checkoutProof['not_payable']),
                        'history_digest' => (string) ($checkoutProof['history_digest'] ?? ''),
                    )
                );
                if (!empty($payment['paid'])) throw new \InvalidArgumentException('intro_rebook_payment_exists');

                $cancelled = false;
                if ($live) {
                    $this->lifecycle->cancelWithinTransaction(
                        $requestId,
                        'admin',
                        'superseded_by_rebook',
                        'academy-rebook-cancel:' . $requestId . ':' . $confirmationId . ':' . $confirmationVersion . ':' . $actor,
                        $confirmationId,
                        $confirmationVersion
                    );
                    $this->assertLiveClosure($requestId, (int) $confirmation->id);
                    $cancelled = true;
                } else {
                    $continuationResult = (new CanonicalContinuationService())->stopContinuationAsAdministratorWithinTransaction(
                        $lessonId,
                        array(
                            'evidence_channel' => 'staff_record',
                            'evidence_at' => $now,
                            'evidence_reference' => 'academy-rebook:' . ($reference !== '' ? $reference : (string) $requestId),
                        ),
                        'academy-rebook-continuation:' . $requestId . ':' . $actor
                    );
                    // Rebook requires a verified closure. The continuation authority keeps its
                    // audited override for the Not converted path, but a rebook must not commit
                    // a replacement over an aggregate it could only close by overriding.
                    if (!empty($continuationResult['aggregate_conflict'])) {
                        throw new \RuntimeException('intro_rebook_continuation_integrity_conflict');
                    }
                    $this->assertContinuationClosure($requestId, $continuationResult);
                    $cancelled = true;
                }

                $planClosed = $this->closeUnpaidPlanWithinTransaction($requestId);
                // Capacity is checked by the existing occupancy, continuation-hold and commercial
                // claim authorities under the shared Student/Teacher scheduling locks. The only
                // bypass is the explicit availability-preference attestation; a real collision
                // still refuses and rolls the whole replacement back.
                $result = (new AdministratorIntroBookingService())->createWithinTransaction(
                    $studentId,
                    $courseId,
                    $teacherId,
                    array('local_date' => $localDate, 'local_start_time' => $localTime, 'timezone' => $timezone),
                    array(
                        'agreement_channel' => 'other_verified',
                        'agreement_reference' => 'academy-rebook:' . $requestId,
                        'agreement_at' => $now,
                        'staff_reason' => trim('Rebooked introduction ' . ($reference !== '' ? $reference : '#' . $requestId) . ' with the Student.'),
                        'override_reason_code' => 'teacher_agreed_outside_preference',
                    ),
                    // The booking-intake idempotency contract accepts only [A-Za-z0-9._~-], so the
                    // key uses dots: a colon is refused as 'Invalid idempotency key'.
                    'academy-rebook.' . $requestId . '.' . $teacherId . '.' . hash('sha256', $localDate . '|' . $localTime . '|' . $timezone),
                    false
                );
                $newRequestId = (int) ($result['request_id'] ?? 0);
                $newReference = (string) ($result['request_reference'] ?? '');
                if ($newRequestId < 1) throw new \RuntimeException('intro_rebook_replacement_missing');
                $this->auditRebook($requestId, $newRequestId, $newReference, $teacherId, $localDate, $localTime, $timezone, $cancelled, $planClosed, $actor, $now);
                if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('intro_rebook_commit_failed');
            } catch (\Throwable $error) {
                $wpdb->query('ROLLBACK');
                throw $error;
            }

            $newConfirmationId = (int) ($result['confirmation_id'] ?? 0);
            $newDeliveryId = (int) ($result['delivery_id'] ?? 0);
            $projection = array(
                'state' => (string) ($result['state'] ?? ''),
                'failure_reason_code' => null,
                'attempted' => false,
            );
            $projectionDecision = self::replacementProjectionDecision((string) $projection['state']);
            if ($projectionDecision === 'project' && $newConfirmationId > 0 && $newDeliveryId > 0) {
                try {
                    $projector = class_exists(\Delnavazan\Platform\Integrations\BookingCalendarProjectionService::class)
                        ? new \Delnavazan\Platform\Integrations\BookingCalendarProjectionService()
                        : null;
                    $projected = (new BookingTeacherResponseService(null, $projector))->resumeProjection($newDeliveryId, $newConfirmationId);
                    $projection = array(
                        'state' => (string) ($projected['state'] ?? 'retryable'),
                        'failure_reason_code' => isset($projected['failure_reason_code']) ? (string) $projected['failure_reason_code'] : null,
                        'attempted' => true,
                    );
                } catch (\Throwable) {
                    $projection = array(
                        'state' => 'retryable',
                        'failure_reason_code' => 'projection_dispatch_failed',
                        'attempted' => true,
                    );
                }
            } elseif ($projectionDecision === 'await_payment') {
                $projection['state'] = 'awaiting_payment';
            }
            $providerSync = match ((string) $projection['state']) {
                'confirmed' => 'confirmed',
                'awaiting_payment' => 'awaiting_payment',
                'retryable', 'pending_projection', 'awaiting_conference' => 'queued',
                default => 'not_required',
            };
            $projectionNote = match ((string) $projection['state']) {
                'awaiting_payment' => ' The replacement is awaiting the introductory payment; its Meet projection starts after payment.',
                'retryable', 'pending_projection' => ' The Meet projection is queued for retry'
                    . (!empty($projection['failure_reason_code']) ? ' (' . (string) $projection['failure_reason_code'] . ')' : '') . '.',
                'awaiting_conference' => ' The Meet projection is awaiting conference evidence.',
                'confirmed' => ' The Meet projection is confirmed.',
                default => '',
            };
            try {
                AdminIntroWhatsAppNotifier::schedule($newRequestId);
            } catch (\Throwable) {
                // The booking is already committed; the admin alert is a best-effort side channel.
            }

            return $result + array(
                'provider_sync' => $providerSync,
                'projection_state' => (string) $projection['state'],
                'projection_attempted' => (bool) $projection['attempted'],
                'projection_failure_code' => $projection['failure_reason_code'],
                'message' => 'The introduction was rebooked'
                    . ($newReference !== '' ? ' as ' . $newReference : '')
                    . ($reference !== '' ? ', replacing ' . $reference : '')
                    . '. The previous introduction, its notices and any unpaid payment link were closed; '
                    . 'the new introduction follows the normal confirmation and notice path.' . $projectionNote,
            );
        } finally {
            if ($bookingLockStudentId > 0) PostIntroBookingLock::release($bookingLockStudentId);
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    /** Refuse a rebooking whose introduction already recorded commercial money. */
    private function assertRebookable(int $requestId): void {
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$preparation) return;
        // A paid or activated preparation is commercial money already recorded. Rebooking it
        // would sell a second introduction to the same Student.
        if (in_array((string) $preparation->state, array('payment_received', 'activated', 'pending', 'preparing'), true)) {
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId < 1) return;
        $offer = $repository->offer($offerId);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if ($offer && ((string) $offer->state === 'accepted' || (string) $offer->state === 'settled')) {
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
        if ($repository->purchaseForOffer($offerId) !== null) {
            if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        $settled = (int) $this->originalVar(
            "SELECT COUNT(*) FROM {$this->p}commercial_obligation_settlements settlement
               INNER JOIN {$this->p}commercial_offer_obligations obligation ON obligation.id=settlement.obligation_id
              WHERE obligation.offer_id=%d",
            array($offerId)
        );
        if ($settled > 0) throw new \InvalidArgumentException('intro_rebook_payment_exists');
    }

    /** The completed-introduction branch is the canonical continuation decision, not a private flag. */
    private function assertContinuationRebookable(int $requestId): void {
        if (!current_user_can(self::DECLINE_CAPS[0])) throw new \RuntimeException('Unauthorized');
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$preparation) throw new \InvalidArgumentException('intro_rebook_not_eligible');
        if (!in_array((string) $preparation->state, array('prepared', 'checkout_pending', 'exception'), true)) {
            throw new \InvalidArgumentException('intro_rebook_not_eligible');
        }
    }

    /**
     * Close one unpaid post-intro plan inside the caller's transaction and verify the result.
     *
     * The preparation is written through the existing post-intro repository, then read back. A
     * refused write or an offer that remains live refuses the whole rebook rather than committing
     * a replacement over an intact old plan.
     *
     * @return bool whether a commercial plan existed and was closed
     */
    private function closeUnpaidPlanWithinTransaction(int $requestId): bool {
        global $wpdb;
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId, true);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$preparation) return false;
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId > 0) {
            PostIntroSystemActor::run(fn() => (new CommercialOfferService())->expireWithinTransaction(
                $offerId,
                array(
                    'reason_code' => 'superseded_by_rebook',
                    'evidence_channel' => 'staff_record',
                    'evidence_reference' => 'academy-rebook:' . $requestId,
                    'evidence_at' => gmdate('Y-m-d H:i:s'),
                ),
                'academy-rebook-offer-' . $requestId
            ));
            $offer = $repository->offer($offerId);
            if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
            if ($offer && !in_array((string) $offer->state, array('expired', 'superseded', 'withdrawn'), true)) {
                throw new \RuntimeException('intro_rebook_offer_still_live');
            }
        }
        $updated = $repository->updatePreparation((int) $preparation->id, array(
            'state' => 'expired',
            'exception_code' => 'superseded_by_rebook',
            'exception_detail' => 'Replaced by a rebooked introduction.',
            'offer_id' => null,
            'offer_uid' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        if (!$updated) throw new \RuntimeException('intro_rebook_preparation_close_failed');
        $verified = $repository->preparationByBooking($requestId, true);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$verified || (string) $verified->state !== 'expired' || (int) ($verified->offer_id ?? 0) !== 0) {
            throw new \RuntimeException('intro_rebook_preparation_close_failed');
        }
        return true;
    }

    /**
     * Verify the live confirmation really closed through the cancellation authority.
     */
    private function assertLiveClosure(int $requestId, int $confirmationId): void {
        $confirmation = $this->originalRow(
            "SELECT state FROM {$this->p}booking_request_confirmations WHERE id=%d",
            array($confirmationId)
        );
        if (!$confirmation || (string) $confirmation->state !== 'cancelled') {
            throw new \RuntimeException('intro_rebook_original_closure_failed');
        }
        $cancellation = $this->originalVar(
            "SELECT id FROM {$this->p}booking_request_cancellations WHERE confirmation_id=%d ORDER BY id DESC LIMIT 1",
            array($confirmationId)
        );
        if ($cancellation === null) throw new \RuntimeException('intro_rebook_original_closure_failed');
        $request = $this->originalRow(
            "SELECT lifecycle_status,resolution_state FROM {$this->p}booking_requests WHERE id=%d",
            array($requestId)
        );
        if (!$request || (string) $request->lifecycle_status !== 'closed' || (string) $request->resolution_state !== 'cancelled') {
            throw new \RuntimeException('intro_rebook_original_closure_failed');
        }
    }

    /**
     * Verify the canonical continuation decision closed and its hold was released.
     *
     * @param array<string,mixed> $result
     */
    private function assertContinuationClosure(int $requestId, array $result): void {
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId, true);
        if ($repository->lastReadFailed()) throw new \RuntimeException('intro_rebook_read_failed');
        if (!$preparation) throw new \RuntimeException('intro_rebook_preparation_close_failed');
        $caseId = (int) ($preparation->continuation_case_id ?? 0);
        if ($caseId < 1) throw new \RuntimeException('intro_rebook_continuation_required');
        if ((string) ($result['decision'] ?? '') !== 'not_continuing') {
            throw new \RuntimeException('intro_rebook_original_closure_failed');
        }
        $case = $this->originalRow(
            "SELECT current_decision FROM {$this->p}canonical_continuation_cases WHERE id=%d",
            array($caseId)
        );
        if (!$case || (string) $case->current_decision !== 'not_continuing') {
            throw new \RuntimeException('intro_rebook_original_closure_failed');
        }
        $activeHold = $this->originalVar(
            "SELECT id FROM {$this->p}canonical_continuation_reservations
              WHERE continuation_case_id=%d AND state='active' LIMIT 1",
            array($caseId)
        );
        if ($activeHold !== null) throw new \RuntimeException('intro_rebook_hold_still_active');
    }

    /**
     * Whether the committed replacement may be projected now.
     *
     * A paid-but-unpaid replacement is never sent to the Calendar/Meet projector before its
     * introductory payment; its confirmation state is the authority. A retryable or pending
     * confirmation is projected and its actual result is reported.
     */
    public static function replacementProjectionDecision(string $confirmationState): string {
        $state = trim($confirmationState);
        if ($state === 'awaiting_payment') return 'await_payment';
        if (in_array($state, array('pending_projection', 'retryable', 'awaiting_conference'), true)) return 'project';
        return 'not_required';
    }

    /** Stable duplicate-retry key; deliberately independent of the replacement id. */
    private function rebookAuditDigest(int $requestId, int $teacherId, string $localDate, string $localTime, string $timezone): string {
        $key = 'academy-rebook:' . $requestId . ':' . $teacherId . ':' . $localDate . '|' . $localTime . '|' . $timezone;
        return hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
    }

    /**
     * Return the one committed replacement for a duplicate/concurrent retry.
     *
     * @return array<string,mixed>
     */
    private function replayRebook(object $audit): array {
        global $wpdb;
        $detail = json_decode((string) ($audit->safe_detail ?? ''), true);
        if (!is_array($detail)) throw new \RuntimeException('intro_rebook_replay_unavailable');
        $replacementId = (int) ($detail['replacement_request_id'] ?? 0);
        if ($replacementId < 1) throw new \RuntimeException('intro_rebook_replay_unavailable');
        $replacement = $wpdb->get_row($wpdb->prepare(
            "SELECT id,reference_code FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL",
            $replacementId
        ));
        if (!$replacement) throw new \RuntimeException('intro_rebook_replay_unavailable');
        $confirmation = $wpdb->get_row($wpdb->prepare(
            "SELECT id,state FROM {$this->p}booking_request_confirmations
              WHERE booking_request_id=%d ORDER BY id DESC LIMIT 1",
            $replacementId
        ));
        return array(
            'request_id' => $replacementId,
            'request_reference' => (string) ($replacement->reference_code ?? ''),
            'confirmation_id' => (int) ($confirmation->id ?? 0),
            'state' => (string) ($confirmation->state ?? ''),
            'idempotent' => true,
            'message' => 'This introduction was already rebooked'
                . ((string) ($replacement->reference_code ?? '') !== '' ? ' as ' . (string) $replacement->reference_code : '')
                . '. No second replacement was created.',
        );
    }

    /** Append-only operator evidence for one replacement introduction. */
    private function auditRebook(int $requestId, int $newRequestId, string $newReference, int $teacherId, string $localDate, string $localTime, string $timezone, bool $cancelled, bool $planClosed, int $actor, string $now): void {
        global $wpdb;
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'booking_request.intro_rebooked',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'superseded_by_rebook',
            'safe_detail' => function_exists('wp_json_encode') ? wp_json_encode(array(
                'previous_request_id' => $requestId,
                'replacement_request_id' => $newRequestId,
                'replacement_request_reference' => $newReference,
                'teacher_id' => $teacherId,
                'local_date' => $localDate,
                'local_start_time' => $localTime,
                'timezone' => $timezone,
                'confirmation_cancelled' => $cancelled,
                'unpaid_plan_closed' => $planClosed,
            )) : json_encode(array('previous_request_id' => $requestId, 'replacement_request_id' => $newRequestId)),
            'idempotency_key' => $this->rebookAuditDigest($requestId, $teacherId, $localDate, $localTime, $timezone),
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_rebook_audit_write_failed');
    }

    /** @return list<array{id:int,name:string,reference:string,email:string,timezone:string}> */
    public static function studentOptions(int $limit = 300): array {
        global $wpdb;
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,reference_code,display_name,first_name,last_name,email,timezone
             FROM {$wpdb->prefix}dzn_students
             WHERE status<>'archived' AND archived_at IS NULL
             ORDER BY COALESCE(NULLIF(display_name,''),NULLIF(CONCAT_WS(' ',first_name,last_name),''),reference_code),id
             LIMIT %d",
            $limit
        ));
        $students = array();
        foreach ((array) $rows as $row) {
            $name = trim((string) ($row->display_name ?? ''));
            if ($name === '') $name = trim((string) ($row->first_name ?? '') . ' ' . (string) ($row->last_name ?? ''));
            if ($name === '') $name = (string) ($row->reference_code ?? 'Student');
            $students[] = array(
                'id' => (int) $row->id,
                'name' => $name,
                'reference' => (string) ($row->reference_code ?? ''),
                'email' => (string) ($row->email ?? ''),
                'timezone' => (string) ($row->timezone ?? ''),
            );
        }
        return $students;
    }

    /** @return list<array{id:int,name:string,reference:string,instrument:string}> */
    public static function introCourseOptions(int $limit = 300): array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $limit = max(1, min(1000, $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.id,c.reference_code,COALESCE(NULLIF(c.name_en,''),NULLIF(c.name_fa,''),'Introductory Course') course_name,
                    COALESCE(NULLIF(i.name_en,''),NULLIF(i.name_fa,''),'') instrument_name
               FROM {$p}courses c
               LEFT JOIN {$p}instruments i ON i.id=c.instrument_id
              WHERE c.course_type='introductory' AND c.status='active' AND c.archived_at IS NULL
              ORDER BY course_name,c.id
              LIMIT %d",
            $limit
        ));
        $courses = array();
        foreach ((array) $rows as $row) {
            $courses[] = array(
                'id' => (int) $row->id,
                'name' => (string) $row->course_name,
                'reference' => (string) ($row->reference_code ?? ''),
                'instrument' => (string) $row->instrument_name,
            );
        }
        return $courses;
    }

    private function markClassroomForCoHostRepair(int $confirmationId, int $teacherId, string $timezone, string $now, int $actor): void {
        if (!class_exists('Delnavazan\\Platform\\Integrations\\GoogleWorkspace\\GoogleWorkspaceRepository')) return;
        $repository = new \Delnavazan\Platform\Integrations\GoogleWorkspace\GoogleWorkspaceRepository();
        $classroom = $repository->activeClassroomForBooking($confirmationId, true);
        if (!$classroom) return;
        $email = trim((string) $repository->teacherEmail($teacherId));
        $data = array(
            'teacher_id' => $teacherId,
            'cohost_state' => 'pending',
            'cohost_verified_at' => null,
            'cohost_error_code' => null,
            'cohost_error_detail' => null,
            'cohost_attempt_count' => 0,
            'cohost_next_attempt_at' => $now,
            'schedule_timezone' => $timezone,
            'version' => (int) $classroom->version + 1,
            'updated_at' => $now,
            'updated_by' => $actor,
        );
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $data['teacher_email_digest'] = hash('sha256', 'dzn-meet-participant:' . strtolower($email));
        }
        $repository->updateClassroom((int) $classroom->id, $data, array('id' => (int) $classroom->id));
    }

    private function queueStudentNotice(int $confirmationId, int $deliveryId, string $now): void {
        global $wpdb;
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$this->p}booking_request_student_notifications WHERE delivery_id=%d AND notification_kind='rescheduled'",
            $deliveryId
        ));
        if ($existing) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$this->p}booking_request_student_notifications SET confirmation_id=%d,state='queued',attempt_count=0,next_attempt_at=%s,lease_token_digest=NULL,lease_expires_at=NULL,last_error_code=NULL,handed_off_at=NULL,updated_at=%s WHERE id=%d",
                $confirmationId,
                $now,
                $now,
                (int) $existing->id
            ));
            return;
        }
        $inserted = $wpdb->insert($this->p . 'booking_request_student_notifications', array(
            'uid' => Identifier::uid(),
            'delivery_id' => $deliveryId,
            'confirmation_id' => $confirmationId,
            'notification_kind' => 'rescheduled',
            'state' => 'queued',
            'attempt_count' => 0,
            'next_attempt_at' => $now,
            'lease_token_digest' => null,
            'lease_expires_at' => null,
            'last_error_code' => null,
            'handed_off_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_allocation_notification_queue_failed: ' . $wpdb->last_error);
    }

    private function audit(int $requestId, int $priorTeacherId, int $teacherId, string $startsAtUtc, string $timezone, int $actor, string $now): void {
        global $wpdb;
        $key = 'academy-teacher-allocation:' . $requestId . ':' . $priorTeacherId . ':' . $teacherId . ':' . $startsAtUtc;
        $digest = hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'booking_request.intro_teacher_allocated',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'total_override',
            'safe_detail' => function_exists('wp_json_encode') ? wp_json_encode(array(
                'prior_teacher_id' => $priorTeacherId,
                'teacher_id' => $teacherId,
                'starts_at_utc' => $startsAtUtc,
                'timezone' => $timezone,
                'bypassed' => array('teacher_eligibility', 'teacher_availability', 'teacher_occupancy', 'student_occupancy', 'notice_window', 'teacher_readiness'),
                'student_notice' => 'queued',
                'classroom_repair' => 'queued',
            )) : json_encode(array('prior_teacher_id' => $priorTeacherId, 'teacher_id' => $teacherId)),
            'idempotency_key' => $digest,
            'occurred_at' => $now,
        ));
        if ($inserted === false) throw new \RuntimeException('intro_allocation_audit_write_failed');
    }

    /** The canonical introductory lesson for one booking request, when the preparation has no link. */
    private function introLessonId(int $requestId): int {
        return (int) $this->originalVar(
            "SELECT id FROM {$this->p}lessons
              WHERE booking_request_id=%d AND lesson_type='introductory' AND archived_at IS NULL
              ORDER BY id DESC LIMIT 1",
            array($requestId)
        );
    }

    /**
     * Read one original-side row and refuse on SQL failure instead of treating it as absent.
     *
     * @param list<int|string> $args
     */
    private function originalRow(string $sql, array $args): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare($sql, ...$args));
        if ((string) ($wpdb->last_error ?? '') !== '') throw new \RuntimeException('intro_rebook_read_failed');
        return $row;
    }

    /** @param list<int|string> $args */
    private function originalVar(string $sql, array $args): mixed {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare($sql, ...$args));
        if ((string) ($wpdb->last_error ?? '') !== '') throw new \RuntimeException('intro_rebook_read_failed');
        return $value;
    }

    /** Append-only operator evidence for a staff-recorded decline. */
    private function auditDecline(int $requestId, int $lessonId, string $note): void {
        global $wpdb;
        $key = 'academy-decline:' . $requestId . ':' . $lessonId . ':' . hash('sha256', $note);
        $digest = hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}platform_audit_events WHERE idempotency_key=%s",
            $digest
        ));
        if ($existing !== null) return;
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'post_intro.declined',
            'actor_type' => 'administrator',
            'actor_id' => (int) get_current_user_id(),
            'reason_code' => 'staff_record',
            'safe_detail' => function_exists('wp_json_encode') ? wp_json_encode(array(
                'intro_lesson_id' => $lessonId,
                'note' => $note,
                'recorded_by' => (int) get_current_user_id(),
            )) : json_encode(array('intro_lesson_id' => $lessonId)),
            'idempotency_key' => $digest,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        if ($inserted === false) throw new \RuntimeException('intro_decline_audit_write_failed');
    }

    /** Append-only operator evidence for one reopened payment window. */
    private function auditReopen(int $requestId, int $caseId, int $offerId, string $previousOfferExpiry, array $reopened, int $days, string $note, int $actor): void {
        global $wpdb;
        $reservationId = (int) ($reopened['reservation_id'] ?? 0);
        $reservationExpiresAt = (string) ($reopened['expires_at'] ?? '');
        $key = 'academy-reopen:' . $requestId . ':' . $caseId . ':' . $reservationId . ':' . $offerId . ':' . $reservationExpiresAt;
        $digest = hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}platform_audit_events WHERE idempotency_key=%s",
            $digest
        ));
        if ($existing !== null) return;
        $detail = function_exists('wp_json_encode') ? wp_json_encode(array(
            'continuation_case_id' => $caseId,
            'reservation_id' => $reservationId,
            'reservation_previous_expires_at' => (string) ($reopened['previous_expires_at'] ?? ''),
            'reservation_expires_at' => $reservationExpiresAt,
            'reservation_rule_version' => CanonicalContinuationRule::REOPEN_RULE_VERSION,
            'offer_id' => $offerId,
            'previous_offer_expires_at' => $previousOfferExpiry,
            'days' => $days,
            'next_occurrence_utc' => (string) ($reopened['next_occurrence_utc'] ?? ''),
            'note' => $note,
            'recorded_by' => $actor,
        )) : json_encode(array('offer_id' => $offerId));
        $inserted = $wpdb->insert($this->p . 'platform_audit_events', array(
            'aggregate_type' => 'booking_request',
            'aggregate_id' => $requestId,
            'event_type' => 'post_intro.reopened',
            'actor_type' => 'administrator',
            'actor_id' => $actor,
            'reason_code' => 'staff_record',
            'safe_detail' => $detail,
            'idempotency_key' => $digest,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        if ($inserted === false) throw new \RuntimeException('post_intro_reopen_audit_failed');
    }

    private static function teacherName(object $teacher): string {
        foreach (array('display_name', 'english_name', 'persian_name') as $field) {
            $value = trim((string) ($teacher->{$field} ?? ''));
            if ($value !== '') return $value;
        }
        return 'Teacher #' . (int) ($teacher->id ?? 0);
    }
}
