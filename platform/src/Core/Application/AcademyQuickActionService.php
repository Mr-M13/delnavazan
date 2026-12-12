<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\Identifier;

/**
 * The Academy shell's class, Term and instrument quick actions.
 *
 * These are thin compositions over the existing authorities:
 * - class: CanonicalLessonAuthorityService::createStandard() then
 *   CanonicalLessonScheduleService::schedule(), through the shared creation service;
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
            'evidence_at' => gmdate('Y-m-d H:i:s'),
            'duration_minutes' => ((int) ($input['duration_minutes'] ?? 0)) ?: null,
        );
        return (new CanonicalStandardClassCreationService())->create(
            $termId,
            $assignmentId,
            $scheduleInput,
            $idempotencyKey,
            $referral
        ) + array('message' => 'Standard class created and scheduled through the canonical lesson and schedule authorities.');
    }

    /**
     * Create one canonical Term in its authorised state. The expected latest Term is
     * derived here, server-side, so the caller cannot supply a stale aggregate position.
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
                'evidence_at' => gmdate('Y-m-d H:i:s'),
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
            throw new \InvalidArgumentException('The form expired. Reload the Academy tab and try again.');
        }
        $nameEn = trim((string) ($input['name_en'] ?? ''));
        $result = (new CatalogueService())->setupInstrument(array(
            'name_fa' => trim((string) ($input['name_fa'] ?? '')),
            'name_en' => $nameEn,
            'standard_duration_minutes' => (int) ($input['standard_duration_minutes'] ?? 0),
            'gap_between_lessons_minutes' => (int) ($input['gap_between_lessons_minutes'] ?? 0),
            'introductory_lesson_billing' => (string) ($input['introductory_lesson_billing'] ?? 'free'),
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
