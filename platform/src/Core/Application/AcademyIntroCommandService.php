<?php
namespace Delnavazan\Platform\Core\Application;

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
    /** The administrator continuation the Enrolment desk already uses to open the payment step. */
    public const ENROLMENT_CAPS = array(
        'dzn_manage_booking_request_coordination',
        'dzn_manage_post_intro_automation',
        'dzn_finalize_service_arrangements',
        'dzn_convert_service_arrangements_to_enrolments',
        'dzn_issue_commercial_offers',
    );
    public const RESEND_CAPS = array('dzn_manage_post_intro_automation');
    public const DECLINE_CAPS = array('dzn_manage_canonical_continuation');

    private string $p;

    public function __construct(private ?IntroLessonLifecycleService $lifecycle = null) {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
        $this->lifecycle ??= new IntroLessonLifecycleService();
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
                throw new \InvalidArgumentException('The booking changed. Reload the Academy tab and retry.');
            }
            if ($expectedVersion > 0 && (int) $confirmation->version !== $expectedVersion) {
                throw new \InvalidArgumentException('The booking changed. Reload the Academy tab and retry.');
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
     * This is the same administrator continuation the Enrolment desk uses: it records the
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
        if ($hold !== null && (string) $hold->state === 'active' && (string) $hold->expires_at > $now) {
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
     * Replace one introduction with a new one at a time the administrator agreed with the Student.
     *
     * The operator names only the Teacher, the local date, the time and the timezone; submitting
     * the form is the attestation, so no separate evidence upload exists. The command cancels the
     * live confirmation through the booking lifecycle authority, closes an unpaid post-intro plan
     * so no stale payment link survives, then books the replacement through the ordinary creation
     * authority. Nothing is deleted: the previous introduction keeps its cancellation history and
     * one audit event names the replacement. An introduction whose plan already holds money or an
     * accepted settlement is refused, because rebooking it could charge the Student twice.
     *
     * @return array<string,mixed>
     */
    public function rebook(int $requestId, int $confirmationId, int $confirmationVersion, int $teacherId, string $localDate, string $localTime, string $timezone): array {
        self::requireAll(self::OVERRIDE_CAPS);
        if ($requestId < 1 || $teacherId < 1) throw new \InvalidArgumentException('Choose an introduction and a Teacher');
        if ($confirmationVersion < 1) throw new \InvalidArgumentException('A current booking confirmation version is required');
        global $wpdb;
        $actor = (int) get_current_user_id();
        if ($actor < 1) throw new \RuntimeException('Unauthorized');
        $request = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}booking_requests WHERE id=%d AND privacy_erased_at IS NULL",
            $requestId
        ));
        if (!$request) throw new \InvalidArgumentException('Introductory booking not found');
        $studentId = (int) ($request->student_id ?? 0);
        $courseId = (int) ($request->selected_intro_course_id ?? 0);
        if ($studentId < 1) throw new \InvalidArgumentException('Resolved Student required');
        if ($courseId < 1) throw new \InvalidArgumentException('The introduction has no selected instrument course to rebook');
        $reference = trim((string) ($request->reference_code ?? ''));
        $now = gmdate('Y-m-d H:i:s');

        // Refuse before anything moves: a plan that already recorded money is an escalated case,
        // not a rebooking.
        $this->assertRebookable($requestId);

        $confirmation = (new BookingTeacherResponseRepository())->confirmation($confirmationId);
        $startsAtUtc = $confirmation ? (string) $confirmation->starts_at_utc : '';
        $cancelled = false;
        if ($confirmation
            && (int) $confirmation->booking_request_id === $requestId
            && $startsAtUtc > $now
            && in_array((string) $confirmation->state, array('confirmed', 'awaiting_payment', 'pending_projection', 'retryable', 'awaiting_conference'), true)
        ) {
            $this->lifecycle->cancel(
                $requestId,
                'admin',
                'superseded_by_rebook',
                'academy-rebook-cancel:' . $requestId . ':' . $confirmationId . ':' . $confirmationVersion . ':' . $actor,
                $confirmationId,
                $confirmationVersion
            );
            $cancelled = true;
        } else {
            // The introduction already happened: close the continuation instead of cancelling a
            // class that cannot be cancelled.
            $lessonId = $this->introLessonId($requestId);
            if ($lessonId > 0) {
                try {
                    (new CanonicalContinuationService())->stopContinuationAsAdministrator(
                        $lessonId,
                        array(
                            'evidence_channel' => 'staff_record',
                            'evidence_at' => $now,
                            'evidence_reference' => 'academy-rebook:' . ($reference !== '' ? $reference : (string) $requestId),
                        ),
                        'academy-rebook-continuation:' . $requestId . ':' . $actor
                    );
                    $cancelled = true;
                } catch (\Throwable $e) {
                    if (trim($e->getMessage()) !== 'continuation_already_stopped' && trim($e->getMessage()) !== 'continuation_case_not_found' && trim($e->getMessage()) !== 'canonical_continuation_integrity_conflict') throw $e;
                }
            }
        }

        $planClosed = $this->closeUnpaidPlan($requestId);

        $result = $this->create(
            $studentId,
            $courseId,
            $teacherId,
            $localDate,
            $localTime,
            $timezone,
            trim('Rebooked introduction ' . ($reference !== '' ? $reference : '#' . $requestId) . ' with the Student.'),
            'other_verified',
            'academy-rebook:' . $requestId,
            $now,
            // The booking-intake idempotency contract accepts only [A-Za-z0-9._~-], so the key uses
            // dots: a colon here is refused as 'Invalid idempotency key' before anything is booked.
            'academy-rebook.' . $requestId . '.' . $teacherId . '.' . hash('sha256', $localDate . '|' . $localTime . '|' . $timezone)
        );

        $newRequestId = (int) ($result['request_id'] ?? 0);
        $newReference = (string) ($result['request_reference'] ?? '');
        $this->auditRebook($requestId, $newRequestId, $teacherId, $localDate, $localTime, $timezone, $cancelled, $planClosed, $actor, $now);

        return $result + array(
            'message' => 'The introduction was rebooked'
                . ($newReference !== '' ? ' as ' . $newReference : '')
                . ($reference !== '' ? ', replacing ' . $reference : '')
                . '. The previous introduction, its notices and any unpaid payment link were closed; '
                . 'the new introduction follows the normal confirmation and notice path.',
        );
    }

    /** Refuse a rebooking whose introduction already recorded commercial money. */
    private function assertRebookable(int $requestId): void {
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if (!$preparation) return;
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId < 1) return;
        $offer = $repository->offer($offerId);
        if ($offer && ((string) $offer->state === 'accepted' || (string) $offer->state === 'settled')) {
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
        if ($repository->purchaseForOffer($offerId) !== null) {
            throw new \InvalidArgumentException('intro_rebook_payment_exists');
        }
    }

    /**
     * Close one unpaid post-intro plan so the replacement introduction starts without a live link.
     *
     * @return bool whether a commercial plan existed and was closed
     */
    private function closeUnpaidPlan(int $requestId): bool {
        global $wpdb;
        $repository = new PostIntroRepository();
        $preparation = $repository->preparationByBooking($requestId);
        if (!$preparation) return false;
        $offerId = (int) ($preparation->offer_id ?? 0);
        if ($offerId > 0) {
            try {
                PostIntroSystemActor::run(fn() => (new CommercialOfferService())->expire(
                    $offerId,
                    array(
                        'reason_code' => 'superseded_by_rebook',
                        'evidence_channel' => 'staff_record',
                        'evidence_reference' => 'academy-rebook:' . $requestId,
                        'evidence_at' => gmdate('Y-m-d H:i:s'),
                    ),
                    'academy-rebook-offer-' . $requestId
                ));
            } catch (\Throwable $e) {
                // A historical snapshot that is already closed is not a failure.
                if (trim($e->getMessage()) !== 'commercial_offer_superseded') throw $e;
            }
        }
        $wpdb->update($this->p . 'post_intro_preparations', array(
            'state' => 'expired',
            'exception_code' => 'superseded_by_rebook',
            'exception_detail' => 'Replaced by a rebooked introduction.',
            'offer_id' => null,
            'offer_uid' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ), array('id' => (int) $preparation->id));
        return true;
    }

    /** Append-only operator evidence for one replacement introduction. */
    private function auditRebook(int $requestId, int $newRequestId, int $teacherId, string $localDate, string $localTime, string $timezone, bool $cancelled, bool $planClosed, int $actor, string $now): void {
        global $wpdb;
        $key = 'academy-rebook:' . $requestId . ':' . $newRequestId . ':' . $teacherId . ':' . $localDate . '|' . $localTime . '|' . $timezone;
        $digest = hash_hmac('sha256', $key, function_exists('wp_salt') ? wp_salt('dzn_platform_audit') : 'dzn-platform-audit');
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
                'teacher_id' => $teacherId,
                'local_date' => $localDate,
                'local_start_time' => $localTime,
                'timezone' => $timezone,
                'confirmation_cancelled' => $cancelled,
                'unpaid_plan_closed' => $planClosed,
            )) : json_encode(array('previous_request_id' => $requestId, 'replacement_request_id' => $newRequestId)),
            'idempotency_key' => $digest,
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
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}lessons
              WHERE booking_request_id=%d AND lesson_type='introductory' AND archived_at IS NULL
              ORDER BY id DESC LIMIT 1",
            $requestId
        ));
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
        $key = 'academy-reopen:' . $requestId . ':' . $caseId . ':' . $reservationId . ':' . $reservationExpiresAt;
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
