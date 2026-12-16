<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalTermAuthorityRepository;

/**
 * The Academy shell's class, direct renewal and instrument quick actions.
 *
 * These are thin compositions over the existing authorities:
 * - class: CanonicalLessonAuthorityService::createStandard() then
 *   CanonicalLessonScheduleService::schedule(), through the shared creation service;
 * - direct renewal: DirectTermProvisioningService::provision() (canonical direct
 *   Enrolment, current Term, teacher assignment, 12 sessions, recurring pattern);
 * - Term: CanonicalTermAuthorityService::create() only (activation stays separate);
 * - instrument: CatalogueService::setupInstrument().
 * No table is written here and no pricing, funding, attendance or payment rule is
 * re-derived. The controller owns the nonce, capability refusal and safe redirect.
 */
final class AcademyQuickActionService {
    public const CLASS_CAPABILITIES = array(
        'dzn_manage_canonical_lessons',
        'dzn_manage_canonical_lesson_schedules',
    );
    public const TERM_CAPABILITIES = array('dzn_manage_canonical_terms');
    public const DIRECT_RENEWAL_CAPABILITIES = array(
        'dzn_create_direct_enrolments',
        'dzn_manage_canonical_terms',
        'dzn_manage_canonical_enrolment_lifecycle',
        'dzn_manage_canonical_lessons',
        'dzn_manage_canonical_lesson_schedules',
        'dzn_manage_teacher_assignments',
        'dzn_manage_commercial_capacity',
        'dzn_issue_commercial_offers',
    );
    public const INSTRUMENT_CAPABILITIES = array(
        'dzn_manage_courses',
        'dzn_manage_teaching_eligibility',
        'dzn_manage_commercial_catalogue',
    );

    public static function canCreateClass(): bool {
        return self::canAll(self::CLASS_CAPABILITIES);
    }

    public static function canCreateTerm(): bool {
        return self::canAll(self::TERM_CAPABILITIES);
    }

    public static function canCreateDirectRenewal(): bool {
        return self::canAll(self::DIRECT_RENEWAL_CAPABILITIES);
    }

    public static function canCreateInstrument(): bool {
        return self::canAll(self::INSTRUMENT_CAPABILITIES);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createClass(array $input, string $idempotencyKey): array {
        self::requireAll(self::CLASS_CAPABILITIES);
        $choice = trim((string) ($input['term_assignment'] ?? ''));
        $parts = $choice === '' ? array() : explode(':', $choice);
        $termId = (int) ($parts[0] ?? 0);
        $assignmentId = (int) ($parts[1] ?? 0);
        $recordModel = (string) ($parts[2] ?? '');
        if ($termId < 1 || $assignmentId < 1) {
            throw new \InvalidArgumentException('Choose an active Enrolment with a current Term and assigned Teacher');
        }
        if ($recordModel !== 'canonical_student_course_v1') {
            throw new \InvalidArgumentException('Only a current canonical enrolment can receive a standard class from the Academy dashboard.');
        }
        $wallTime = trim((string) ($input['local_wall_time'] ?? ''));
        if (preg_match('/^\d{2}:\d{2}$/D', $wallTime)) $wallTime .= ':00';
        $referral = trim((string) ($input['evidence_reference'] ?? ''));
        if ($referral === '') $referral = 'manual-standard-class';
        $scheduleInput = array(
            'schedule_timezone' => trim((string) ($input['schedule_timezone'] ?? '')),
            'local_wall_date' => trim((string) ($input['local_wall_date'] ?? '')),
            'local_wall_time' => $wallTime,
            'evidence_reference' => $referral,
            'evidence_at' => $this->evidenceAt($input),
            'duration_minutes' => ((int) ($input['duration_minutes'] ?? 0)) ?: null,
        );
        return (new CanonicalStandardClassCreationService())->create(
            $termId,
            $assignmentId,
            $scheduleInput,
            $idempotencyKey,
            $referral,
            $scheduleInput['evidence_at']
        ) + array('message' => 'Standard class created and scheduled through the canonical lesson and schedule authorities.');
    }

    /**
     * Create one canonical Term in its authorised state. The expected latest Term is
     * derived here, server-side, so the caller cannot supply a stale aggregate position.
     * A durable creation command is replayed before that check so a lost response cannot
     * turn a retry into a second Term or an applicable-Term refusal.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createTerm(array $input, string $idempotencyKey): array {
        self::requireAll(self::TERM_CAPABILITIES);
        $enrolmentId = (int) ($input['enrolment_id'] ?? 0);
        if ($enrolmentId < 1) throw new \InvalidArgumentException('Choose an active canonical enrolment');
        $reference = trim((string) ($input['evidence_reference'] ?? ''));
        if (mb_strlen($reference) < 3 || mb_strlen($reference) > 191) {
            throw new \InvalidArgumentException('Record an audit reference of 3 to 191 characters for the new Term.');
        }
        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
        }
        $evidenceAt = $this->evidenceAt($input);
        // A retry after a lost response must return the original Term. The first attempt
        // moved the latest Term to authorised, so deriving the expected position again
        // would otherwise refuse before the authority can replay its command.
        $replay = $this->existingTermCreation($enrolmentId, $idempotencyKey, $reference, $evidenceAt);
        if ($replay !== null) {
            $replay['message'] = 'Term ' . Identifier::reference('DZN-TRM-', (int) $replay['term_id'])
                . ' was already created; the original result is unchanged. Activation is a separate step.';
            return $replay;
        }
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $latest = $wpdb->get_row($wpdb->prepare(
            "SELECT id,lifecycle_state FROM {$p}terms
              WHERE enrolment_id=%d
              ORDER BY sequence_number DESC,id DESC LIMIT 1",
            $enrolmentId
        ));
        if ((string) $wpdb->last_error !== '') {
            throw new \RuntimeException('The current Term position could not be read. Nothing was created; retry in a moment.');
        }
        $expectedId = $latest ? (int) $latest->id : null;
        $expectedState = $latest ? (string) $latest->lifecycle_state : null;
        if ($latest && !in_array($expectedState, array('closed', 'cancelled'), true)) {
            throw new \InvalidArgumentException('applicable_term_exists');
        }
        $result = (new CanonicalTermAuthorityService())->create(
            $enrolmentId,
            $expectedId,
            $expectedState,
            array(
                'evidence_channel' => 'staff_record',
                'evidence_reference' => 'academy-create-term:' . $enrolmentId . ':' . $reference,
                'evidence_at' => $evidenceAt,
            ),
            $idempotencyKey
        );
        $termId = (int) ($result['term_id'] ?? 0);
        $created = !empty($result['created']);
        $result['message'] = ($created ? 'Term ' : 'Term already exists: ')
            . Identifier::reference('DZN-TRM-', $termId)
            . ' created in authorised state. Activation is a separate step; no funding, class or payment was created.';
        return $result;
    }

    /**
     * Create a no-intro direct renewal: the canonical direct Enrolment, its current
     * Term, the Teacher assignment, 12 scheduled sessions and the recurring pattern,
     * through DirectTermProvisioningService, then issue the first payment offer and
     * deliver the payment link through DirectTermContinuationService. Every command
     * key derives from the durable enrolment identity, so a retry converges instead
     * of duplicating.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createDirectRenewal(array $input, string $idempotencyKey): array {
        self::requireAll(self::DIRECT_RENEWAL_CAPABILITIES);
        $studentId = (int) ($input['student_id'] ?? 0);
        $courseId = (int) ($input['course_id'] ?? 0);
        $teacherId = (int) ($input['teacher_id'] ?? 0);
        if ($studentId < 1 || $courseId < 1 || $teacherId < 1) {
            throw new \InvalidArgumentException('Choose a verified Student, an active Course and an active Teacher.');
        }
        $timezone = trim((string) ($input['schedule_timezone'] ?? ''));
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            throw new \InvalidArgumentException('Choose a valid service-area timezone.');
        }
        $date = trim((string) ($input['local_wall_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            throw new \InvalidArgumentException('Choose the first class date.');
        }
        $time = trim((string) ($input['local_wall_time'] ?? ''));
        if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/D', $time) !== 1) {
            throw new \InvalidArgumentException('Choose the first class time.');
        }
        if (strlen($time) === 5) $time .= ':00';
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 1000) {
            throw new \InvalidArgumentException('Record what was agreed (1 to 1000 characters) before creating the direct renewal.');
        }
        $planKind = (string) ($input['plan_kind'] ?? 'full');
        if (!in_array($planKind, CommercialRule::PLAN_KINDS, true)) {
            throw new \InvalidArgumentException('plan_unavailable');
        }
        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
        }
        $result = (new DirectTermProvisioningService())->provision(array(
            'student_id' => $studentId,
            'course_id' => $courseId,
            'teacher_id' => $teacherId,
            'schedule_timezone' => $timezone,
            'first_local_wall_date' => $date,
            'first_local_wall_time' => $time,
            'duration_minutes' => ((int) ($input['duration_minutes'] ?? 0)) ?: null,
        ), $idempotencyKey);
        $payment = (new DirectTermContinuationService())->sendPaymentLink(
            (int) ($result['term_id'] ?? 0),
            (int) get_current_user_id(),
            array('plan_kind' => $planKind, 'note' => $note)
        );
        $result['payment_link'] = $payment;
        $result['offer_id'] = (int) ($payment['offer_id'] ?? 0);
        $result['offer_uid'] = (string) ($payment['offer_uid'] ?? '');
        $result['plan_kind'] = (string) ($payment['plan_kind'] ?? $planKind);
        $result['payment_link_delivered'] = !empty($payment['delivery']['recorded']);
        $result['message'] = 'Direct renewal created: Enrolment ' . (int) ($result['enrolment_id'] ?? 0)
            . ', Term ' . (int) ($result['term_id'] ?? 0)
            . ' with ' . (int) ($result['session_count'] ?? 0)
            . ' scheduled sessions. '
            . ($result['plan_kind'] === 'two_instalments' ? 'The two-instalment payment link was issued' : 'The payment link was issued')
            . ($result['payment_link_delivered']
                ? ' and delivered to the Student.'
                : ', but the notification could not be recorded; send it again from the Term record.');
        return $result;
    }

    /**
     * The authority refuses a non-terminal expected latest Term before it can replay a
     * creation command, so a retry is resolved from the durable command record first.
     *
     * @return array<string,mixed>|null
     */
    private function existingTermCreation(int $enrolmentId, string $idempotencyKey, string $reference, string $evidenceAt): ?array {
        $repository = new CanonicalTermAuthorityRepository();
        $command = $repository->commandForDigest(CanonicalTermIdempotency::keyDigest($idempotencyKey));
        if (!$command) return null;
        if ((string) $command->command_domain !== 'canonical_term_v1'
            || (string) $command->operation !== 'create'
            || (int) $command->enrolment_id !== $enrolmentId
            || (string) $command->result_state !== 'authorised') {
            throw new \RuntimeException('Idempotency conflict');
        }
        // Rebuild the exact payload digest the authority recorded, using the durable
        // expected position and the submitted evidence. A changed reference or evidence
        // instant under the same key is a conflict, not a replay.
        $expectedPayload = CanonicalTermIdempotency::payloadDigest(array(
            'domain' => 'canonical_term_v1',
            'operation' => 'create',
            'enrolment_id' => $enrolmentId,
            'facts' => array(
                'expected_latest_term_id' => $command->expected_term_id === null ? null : (int) $command->expected_term_id,
                'expected_latest_state' => $command->expected_from_state === null ? null : (string) $command->expected_from_state,
                'reason_code' => 'canonical_term_created',
                'evidence_channel' => 'staff_record',
                'evidence_reference_digest' => CanonicalTermIdempotency::evidenceDigest('academy-create-term:' . $enrolmentId . ':' . $reference),
                'evidence_at' => $evidenceAt,
            ),
        ));
        if (!hash_equals((string) $command->command_payload_digest, $expectedPayload)) {
            throw new \RuntimeException('Idempotency conflict');
        }
        $termId = (int) $command->result_term_id;
        $term = $repository->term($termId);
        if (!$term || (int) $term->enrolment_id !== $enrolmentId) {
            throw new \RuntimeException('Contaminated canonical Term result');
        }
        return array(
            'term_id' => $termId,
            'operation' => 'create',
            'created' => false,
            'idempotent' => true,
            'already_applied' => false,
        );
    }

    /**
     * The evidence instant is part of every command payload. Keeping it in the submitted
     * form makes an identical retry byte-identical instead of producing a stale payload.
     *
     * @param array<string,mixed> $input
     */
    private function evidenceAt(array $input): string {
        $value = trim((string) ($input['evidence_at'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)
            || strtotime($value . ' UTC') === false
            || $value > gmdate('Y-m-d H:i:s')) {
            throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
        }
        return $value;
    }

    /**
     * Create an instrument and its reviewed introductory/standard catalogue rows.
     * setupInstrument is idempotent by instrument slug and its own lock, so a retry
     * returns the same catalogue instead of a duplicate; the POST key guards the
     * browser submission and is validated by the controller.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createInstrument(array $input, string $idempotencyKey): array {
        self::requireAll(self::INSTRUMENT_CAPABILITIES);
        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('The form expired. Reload the Enrolments tab and try again.');
        }
        $nameEn = trim((string) ($input['name_en'] ?? ''));
        $result = (new CatalogueService())->setupInstrument(array(
            'name_fa' => trim((string) ($input['name_fa'] ?? '')),
            'name_en' => $nameEn,
            'standard_duration_minutes' => (int) ($input['standard_duration_minutes'] ?? 0),
            'gap_between_lessons_minutes' => (int) ($input['gap_between_lessons_minutes'] ?? 0),
        ));
        $result['message'] = 'Instrument ' . ($nameEn !== '' ? $nameEn : 'setup') . ' is ready: its introductory and standard Courses, standard product and public booking offer exist.';
        return $result;
    }

    /** @param list<string> $capabilities */
    private static function canAll(array $capabilities): bool {
        foreach ($capabilities as $capability) if (!current_user_can($capability)) return false;
        return true;
    }

    /** @param list<string> $capabilities */
    private static function requireAll(array $capabilities): void {
        foreach ($capabilities as $capability) {
            if (!current_user_can($capability)) throw new \RuntimeException('Unauthorized');
        }
    }
}
