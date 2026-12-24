<?php
/**
 * Unit contract: consent-first lesson recording eligibility.
 *
 * Recording is optional and requires affirmative, current Teacher and Student/guardian consent.
 * Missing, declined or superseded consent is ineligible; research remains an independent opt-in.
 */
final class DznDefaultOnEligibilityDb {
    public string $prefix = 'wp_';
    public ?object $lesson;
    public string $studentCapacity = 'adult';
    public bool $guardianGrantActive = false;
    public bool $studentNoticeCurrent = true;
    /** @var array<string,object> newest decision keyed by subjectType|subjectId|purpose|guardianFlag */
    public array $decisions = array();

    public function __construct() {
        $this->lesson = (object) array('id' => 9, 'student_id' => 21, 'teacher_id' => 34, 'record_model' => 'canonical_term_lesson_v1', 'lifecycle_state' => 'authorised', 'archived_at' => null);
        $this->decisions['teacher|34|teacher_terms|0'] = (object) array('id' => 10, 'decision_code' => 'accepted', 'notice_version_id' => 1, 'decided_at' => '2026-11-01 00:00:00', 'notice_uid' => 'NOTICETWO00000000000000001', 'notice_version_number' => 1);
        $this->decisions['teacher|34|teacher_lesson_recording|0'] = (object) array('id' => 11, 'decision_code' => 'allow', 'notice_version_id' => 2, 'decided_at' => '2026-11-01 00:00:00', 'notice_uid' => 'NOTICETWO00000000000000002', 'notice_version_number' => 1);
    }
    public function prepare(string $query, mixed ...$args): string {
        // Encode arguments so get_row/get_var can answer with exact subject/purpose identity.
        return $query . ' --ARGS-- ' . implode('|', array_map(static fn($v) => (string) $v, $args));
    }
    public function get_row(string $query): ?object {
        $args = array();
        if (str_contains($query, ' --ARGS-- ')) { [$query, $raw] = explode(' --ARGS-- ', $query, 2); $args = explode('|', $raw); }
        if (str_contains($query, 'FROM wp_dzn_lessons')) {
            if (!$this->lesson) return null;
            // buildConditions for archived_at IS NULL remain true in this fixture.
            return $this->lesson;
        }
        if (str_contains($query, 'FROM wp_dzn_students s')) {
            if (($args[0] ?? '') !== '21') return null;
            return (object) array('id' => 21, 'status' => 'active', 'archived_at' => null, 'classification' => $this->studentCapacity);
        }
        if (str_contains($query, 'FROM wp_dzn_recording_decisions')) {
            $subjectType = (string) ($args[0] ?? '');
            $subjectId = (string) ($args[1] ?? '');
            $purpose = (string) ($args[2] ?? '');
            $guardian = str_contains($query, 'guardian_actor_user_id IS NOT NULL') ? '1' : '0';
            return $this->decisions[$subjectType . '|' . $subjectId . '|' . $purpose . '|' . $guardian] ?? null;
        }
        if (str_contains($query, 'FROM wp_dzn_recording_notice_versions WHERE id=')) {
            $noticeId = (int) ($args[0] ?? 0);
            if ($noticeId === 3 && !$this->studentNoticeCurrent) return null;
            return (object) array('audience_code' => $noticeId === 3 ? 'student_lesson_recording' : 'teacher_terms', 'language_code' => 'en', 'version_number' => 1);
        }
        return null;
    }
    public function get_var(string $query): mixed {
        if (str_contains($query, 'FROM wp_dzn_recording_notice_versions')) {
            // Superseded student notice: a newer published version exists for the student audience.
            if (!$this->studentNoticeCurrent && str_contains($query, "'student_lesson_recording'")) return 1;
            return 0;
        }
        if (str_contains($query, 'FROM wp_dzn_student_acceptance_authority_grants')) return $this->guardianGrantActive ? 1 : 0;
        return 0;
    }
}

require_once dirname(__DIR__) . '/src/Core/Application/ConsentPurposeRegistry.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingConsentPolicy.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingAuthorisationGate.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingDecisionAuthorityService.php';

use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$wpdb = new DznDefaultOnEligibilityDb();
$GLOBALS['wpdb'] = $wpdb;
$service = new RecordingDecisionAuthorityService();

$default = $service->lessonRecordingEligibility(9);
$assert(($default['eligible'] ?? true) === false, 'Recording must be ineligible with no Student decision.');
$assert(($default['reason'] ?? '') === 'student_recording_missing', 'Missing Student consent must deny capture.');
$assert(($default['research_allowed'] ?? true) === false, 'Research must stay off without an explicit opt-in.');

$wpdb->decisions['student|21|lesson_recording|0'] = (object) array('id' => 1, 'decision_code' => 'decline', 'notice_version_id' => 3, 'decided_at' => '2026-11-07 00:00:00', 'notice_uid' => 'NOTICEONE00000000000000001', 'notice_version_number' => 1);
$declined = $service->lessonRecordingEligibility(9);
$assert(($declined['eligible'] ?? true) === false && ($declined['reason'] ?? '') === 'student_recording_declined', 'A Student recording decline must deny capture.');
$assert(($declined['research_allowed'] ?? true) === false, 'A recording decline says nothing about research use.');

$wpdb->decisions['student|21|lesson_recording|0'] = (object) array('id' => 2, 'decision_code' => 'allow', 'notice_version_id' => 3, 'decided_at' => '2026-11-08 00:00:00', 'notice_uid' => 'NOTICEONE00000000000000001', 'notice_version_number' => 1);
$allowed = $service->lessonRecordingEligibility(9);
$assert(($allowed['eligible'] ?? false) === true && ($allowed['reason'] ?? '') === 'authorised', 'Affirmative current Teacher and Student consent must authorise eligibility.');

$wpdb->studentNoticeCurrent = false;
$superseded = $service->lessonRecordingEligibility(9);
$assert(($superseded['eligible'] ?? true) === false && ($superseded['reason'] ?? '') === 'student_policy_superseded', 'A superseded consent notice must deny capture.');
$wpdb->studentNoticeCurrent = true;

$wpdb->decisions['student|21|research_model_training|0'] = (object) array('id' => 3, 'decision_code' => 'opt_in', 'notice_version_id' => 3, 'decided_at' => '2026-11-09 00:00:00', 'notice_uid' => 'NOTICE-TWO', 'notice_version_number' => 1);
$assert(($service->lessonRecordingEligibility(9)['research_allowed'] ?? false) === true, 'Eligibility must report the separate research opt-in.');
$wpdb->decisions['student|21|research_model_training|0']->decision_code = 'withdraw';
$assert(($service->lessonRecordingEligibility(9)['research_allowed'] ?? true) === false && ($service->lessonRecordingEligibility(9)['eligible'] ?? false) === true, 'Research withdrawal must not disable recorded consent or research use.');

// Minor requires an active guardian grant and affirmative guardian decision.
$wpdb->studentCapacity = 'minor';
$wpdb->decisions['student|21|lesson_recording|1'] = (object) array('id' => 4, 'decision_code' => 'allow', 'guardian_authority_grant_id' => 7, 'notice_version_id' => 3, 'decided_at' => '2026-11-10 00:00:00', 'notice_uid' => 'NOTICEONE00000000000000001', 'notice_version_number' => 1);
$assert(($service->lessonRecordingEligibility(9)['eligible'] ?? true) === false, 'Minor without an active guardian grant must be ineligible.');
$wpdb->guardianGrantActive = true;
$assert(($service->lessonRecordingEligibility(9)['eligible'] ?? false) === true, 'Minor with active guardian grant and affirmative guardian decision must be eligible.');
$wpdb->decisions['student|21|lesson_recording|1']->decision_code = 'decline';
$assert(($service->lessonRecordingEligibility(9)['reason'] ?? '') === 'guardian_recording_declined', 'Guardian recording decline must deny capture.');

$wpdb->lesson = null;
$missing = $service->lessonRecordingEligibility(9);
$assert(($missing['eligible'] ?? true) === false && ($missing['reason'] ?? '') === 'lesson_not_found', 'A missing lesson must stay ineligible.');

echo "Consent-first eligibility unit passed\n";
