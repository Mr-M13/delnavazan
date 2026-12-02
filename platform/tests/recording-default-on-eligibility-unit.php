<?php
/**
 * Unit contract: recording is not a Student choice, research use is.
 *
 * Every class is recorded so the Academy can review teaching quality and settle a dispute over what
 * was taught. A Student decide/decline row stays in the ledger as history but must never disable
 * capture; the only remaining Student choice is whether those recordings may be used for research.
 */
final class DznDefaultOnEligibilityDb {
    public string $prefix = 'wp_';
    public ?object $lesson;
    /** @var array<string,object> newest decision per purpose, student subject */
    public array $decisions = array();

    public function __construct() {
        $this->lesson = (object) array('id' => 9, 'student_id' => 21, 'teacher_id' => 34);
    }
    public function prepare(string $query, mixed ...$args): array { return array($query, $args); }
    public function get_row(array $query): ?object {
        [$sql, $args] = $query;
        if (str_contains($sql, 'FROM wp_dzn_lessons')) return $this->lesson;
        return $this->decisions[(string) ($args[2] ?? '')] ?? null;
    }
}

require_once dirname(__DIR__) . '/src/Core/Application/ConsentPurposeRegistry.php';
require_once dirname(__DIR__) . '/src/Core/Application/RecordingDecisionAuthorityService.php';

use Delnavazan\Platform\Core\Application\RecordingDecisionAuthorityService;

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$wpdb = new DznDefaultOnEligibilityDb();
$GLOBALS['wpdb'] = $wpdb;
$service = new RecordingDecisionAuthorityService();

$default = $service->lessonRecordingEligibility(9);
$assert(($default['eligible'] ?? false) === true, 'Recording must be eligible with no Student decision at all.');
$assert(($default['reason'] ?? '') === 'lesson_recording_required', 'The reason must name recording as required, not as a default the Student may keep.');
$assert(($default['research_allowed'] ?? true) === false, 'Research must stay off without an explicit opt-in.');

$wpdb->decisions['lesson_recording'] = (object) array('id' => 1, 'decision_code' => 'decline', 'decided_at' => '2026-11-07 00:00:00', 'notice_uid' => 'NOTICE-ONE', 'notice_version_number' => 1);
$declined = $service->lessonRecordingEligibility(9);
$assert(($declined['eligible'] ?? false) === true, 'An earlier Student recording decline must no longer disable capture.');
$assert(($declined['reason'] ?? '') === 'lesson_recording_required', 'A recorded decline must not become the eligibility reason.');
$assert(($declined['research_allowed'] ?? true) === false, 'A recording decline says nothing about research use.');

$wpdb->decisions['research_model_training'] = (object) array('id' => 2, 'decision_code' => 'opt_in', 'decided_at' => '2026-11-08 00:00:00', 'notice_uid' => 'NOTICE-TWO', 'notice_version_number' => 1);
$assert($service->researchUseAllowed(21) === true, 'An explicit research opt-in must allow research use.');
$assert(($service->lessonRecordingEligibility(9)['research_allowed'] ?? false) === true, 'Eligibility must report the research opt-in.');

$wpdb->decisions['research_model_training'] = (object) array('id' => 3, 'decision_code' => 'withdraw', 'decided_at' => '2026-11-09 00:00:00', 'notice_uid' => 'NOTICE-THREE', 'notice_version_number' => 1);
$assert($service->researchUseAllowed(21) === false, 'A research withdrawal must stop research use.');
$assert(($service->lessonRecordingEligibility(9)['eligible'] ?? false) === true, 'A research withdrawal must never stop capture.');

$wpdb->decisions['research_model_training'] = (object) array('id' => 4, 'decision_code' => 'allow', 'decided_at' => '2026-11-10 00:00:00', 'notice_uid' => 'NOTICE-FOUR', 'notice_version_number' => 1);
$assert($service->researchUseAllowed(21) === true, 'A legacy allow decision must still count as research consent.');

$wpdb->lesson = null;
$missing = $service->lessonRecordingEligibility(9);
$assert(($missing['eligible'] ?? true) === false && ($missing['reason'] ?? '') === 'lesson_not_found', 'A missing lesson must stay ineligible.');

echo "Recording required eligibility unit passed\n";
