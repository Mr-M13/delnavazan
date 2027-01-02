<?php
/**
 * Disposable WordPress/MariaDB integration proof for DZN-BCP-001 emergency continuity.
 *
 * Run only inside the disposable runtime database:
 *   DZN_EMERGENCY_CONTINUITY_RUNTIME=authority wp eval-file .../emergency-continuity-runtime.php --user=1
 */
if (getenv('DZN_EMERGENCY_CONTINUITY_RUNTIME') !== 'authority' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Emergency continuity runtime refused.\n");
    exit(1);
}

use Delnavazan\Platform\Core\Application\AdminAttendanceConfirmationService;
use Delnavazan\Platform\Core\Application\EmergencySuspensionPolicy;
use Delnavazan\Platform\Core\Application\EmergencySuspensionService;
use Delnavazan\Platform\Core\Application\PostIntroPreparationService;
use Delnavazan\Platform\Core\Application\TeacherDeliveryConfirmationService;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalContinuationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CanonicalLessonAuthorityRepository;

global $wpdb;
$p = $wpdb->prefix . 'dzn_';
function dzn_bcp_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Emergency continuity runtime failed: ' . $message);
}

wp_set_current_user(1);
delete_option(EmergencySuspensionPolicy::OPTION);
dzn_bcp_assert(!EmergencySuspensionService::isActive(), 'No suspension exists before start');

$fixture = get_option('dzn_phase_2a2j_fixture');
dzn_bcp_assert(is_array($fixture) && count($fixture['sources'] ?? array()) >= 1, 'Phase-J fixture required');
$teacherId = (int) ($fixture['sources'][0]['teacher_id'] ?? 0);
dzn_bcp_assert($teacherId > 0, 'Fixture teacher required');
$auditTable = $p . 'platform_audit_events';
$auditBefore = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$auditTable} WHERE aggregate_type=%s", 'bcp_suspension'));

$started = EmergencySuspensionService::start(1, 'Synthetic runtime emergency suspension');
dzn_bcp_assert(EmergencySuspensionService::isActive(), 'Suspension is active after start');
dzn_bcp_assert(EmergencySuspensionService::deadlinesDeferred(), 'Deadlines deferred while active');
dzn_bcp_assert(EmergencySuspensionService::notificationsPaused(), 'Notices paused while active');
dzn_bcp_assert(EmergencySuspensionService::intakePaused(), 'Public intake paused while active');
dzn_bcp_assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', gmdate('Y-m-d H:i:s')) === false, 'Past deadline does not pass while active');
$auditAfterStart = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$auditTable} WHERE aggregate_type=%s AND event_type=%s AND reason_code=%s", 'bcp_suspension', 'bcp_suspension.started', 'bcp_suspension_started'));
dzn_bcp_assert($auditAfterStart === $auditBefore + 1, 'Start writes exactly one audit event');
dzn_bcp_assert(str_starts_with($started['id'], 'BCP-'), 'Suspension id is generated');

// Visibility and truthful public/portal emergency presentation while suspension is active.
ob_start();
\Delnavazan\Platform\Admin\Controller\EmergencyContinuityController::render();
$bcpAdminHtml = ob_get_clean();
dzn_bcp_assert(str_contains($bcpAdminHtml, 'ACTIVE SUSPENSION') && str_contains($bcpAdminHtml, 'Emergency continuity — DZN-BCP-001'), 'Emergency Continuity page must render its active state');
$indicator = new ReflectionMethod('Delnavazan\\Platform\\Admin\\Controller\\AcademyOperationsController', 'emergencySuspensionIndicator');
$indicator->setAccessible(true);
ob_start();
$indicator->invoke(null);
$indicatorHtml = ob_get_clean();
dzn_bcp_assert(str_contains($indicatorHtml, 'data-dzn-emergency-indicator="active"') && str_contains($indicatorHtml, 'Open Emergency Continuity') && str_contains($indicatorHtml, 'page=dzn-emergency-continuity'), 'Academy dashboard indicator must show active suspension with direct link');
$_GET['page'] = 'dzn-emergency-continuity';
ob_start();
\Delnavazan\Platform\Admin\Controller\AdminShellController::renderNavigation();
$shellHtml = ob_get_clean();
dzn_bcp_assert(str_contains($shellHtml, 'page=dzn-emergency-continuity') && str_contains($shellHtml, 'page=dzn-configuration') && str_contains($shellHtml, 'dzn-admin-shell__subtabs'), 'Admin shell must show Emergency Continuity under Configuration Centre');
unset($_GET['page']);
\Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::reset();
ob_start();
\Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::renderPublicAnnouncements();
$publicAnnouncement = ob_get_clean();
dzn_bcp_assert(str_contains($publicAnnouncement, 'data-dzn-emergency-announcement="public"') && str_contains($publicAnnouncement, 'ثبت درخواست کلاس آشنایی موقتاً متوقف شده است'), 'Public site must render the emergency suspension announcement');
$studentAnnouncement = \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::portalAnnouncement('student');
$teacherAnnouncement = \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::portalAnnouncement('teacher');
dzn_bcp_assert(is_array($studentAnnouncement) && ($studentAnnouncement['id'] ?? '') === 'dzn-emergency-continuity-suspension' && str_contains((string) ($studentAnnouncement['title'] ?? ''), 'محافظت'), 'Student portal must render the emergency suspension announcement');
dzn_bcp_assert(is_array($teacherAnnouncement) && ($teacherAnnouncement['id'] ?? '') === 'dzn-emergency-continuity-suspension' && str_contains((string) ($teacherAnnouncement['title'] ?? ''), 'تعلیق'), 'Teacher portal must render the emergency suspension announcement');

$now = gmdate('Y-m-d H:i:s');
$startInterval = gmdate('Y-m-d H:i:s', strtotime($now) - 3600);
$endInterval = gmdate('Y-m-d H:i:s', strtotime($now) + 3600);
dzn_bcp_assert(EmergencySuspensionService::occurrenceSuspended($teacherId, $startInterval, $endInterval), 'Active suspension protects the occurrence');

// Executable guard coverage on protected occurrences before any exemption is authorised.
$guardLesson = $wpdb->get_row($wpdb->prepare(
    "SELECT l.id lesson_id,l.teacher_id,v.id version_id,v.uid version_uid,v.starts_at_utc,v.ends_at_utc,tpl.wordpress_user_id
       FROM {$p}lessons l
       INNER JOIN {$p}canonical_lesson_schedule_versions v ON v.lesson_id=l.id AND v.applicable_slot=1 AND v.superseded_at IS NULL
       INNER JOIN {$p}teacher_principal_links tpl ON tpl.teacher_id=l.teacher_id AND tpl.status='active' AND tpl.revoked_at IS NULL
      WHERE l.record_model='canonical_term_lesson_v1' AND l.archived_at IS NULL AND l.lifecycle_state IN ('authorised','completed')
        AND l.teacher_id=%d AND v.starts_at_utc>%s
      ORDER BY v.starts_at_utc ASC LIMIT 1",
    $teacherId, $now
));
dzn_bcp_assert($guardLesson !== null, 'A future canonical lesson for the fixture Teacher is required for guard coverage');
$teacherUser = (int) $guardLesson->wordpress_user_id;
wp_set_current_user($teacherUser);
$guardCode = null;
try {
    (new TeacherDeliveryConfirmationService())->confirm((int) $guardLesson->lesson_id, (string) $guardLesson->version_uid, 'bcp-guard-teacher-' . (int) $guardLesson->lesson_id);
} catch (Throwable $error) {
    $guardCode = $error->getMessage();
}
dzn_bcp_assert($guardCode === 'lesson_suspended_under_bcp_001', 'Teacher delivery confirmation must refuse a protected occurrence');

wp_set_current_user(1);
$adminUser = wp_get_current_user();
$attendanceCap = AdminAttendanceConfirmationService::CAPABILITY;
$hadAttendanceCap = $adminUser->has_cap($attendanceCap);
if (!$hadAttendanceCap) $adminUser->add_cap($attendanceCap);
try {
    $adminGuardCode = null;
    try {
        (new AdminAttendanceConfirmationService())->applyStatus((int) $guardLesson->lesson_id, (int) $guardLesson->version_id, array(
            'attendance_status' => 'record_no_change',
            'evidence_reference' => 'runtime-bcp-guard',
            'correction_reason' => 'Runtime suspension guard refusal',
            'evidence_channel' => 'staff_record',
        ), 'bcp-guard-admin-' . (int) $guardLesson->lesson_id . '-' . wp_generate_uuid4());
    } catch (Throwable $error) {
        $adminGuardCode = $error->getMessage();
    }
    dzn_bcp_assert($adminGuardCode === 'lesson_suspended_under_bcp_001', 'Admin attendance status must refuse a protected occurrence');
} finally {
    if (!$hadAttendanceCap) $adminUser->remove_cap($attendanceCap);
}

$guardConfirmation = $wpdb->get_row($wpdb->prepare(
    "SELECT c.id,c.uid,c.teacher_id,c.starts_at_utc,c.ends_at_utc,c.state
       FROM {$p}booking_request_confirmations c
       INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id
      WHERE c.teacher_id=%d AND r.privacy_erased_at IS NULL
      ORDER BY c.id DESC LIMIT 1",
    $teacherId
));
dzn_bcp_assert($guardConfirmation !== null, 'A confirmation for the fixture Teacher is required for intro outcome guard coverage');
$originalConfirmation = array(
    'starts_at_utc' => (string) $guardConfirmation->starts_at_utc,
    'ends_at_utc' => (string) $guardConfirmation->ends_at_utc,
    'state' => (string) $guardConfirmation->state,
);
$futureStart = gmdate('Y-m-d H:i:s', strtotime($now) + 23 * 3600);
$futureEnd = gmdate('Y-m-d H:i:s', strtotime($now) + 24 * 3600);
$wpdb->update($p . 'booking_request_confirmations', array(
    'starts_at_utc' => $futureStart, 'ends_at_utc' => $futureEnd, 'state' => 'confirmed',
), array('id' => (int) $guardConfirmation->id));
try {
    wp_set_current_user($teacherUser);
    $introGuardCode = null;
    try {
        (new PostIntroPreparationService())->recordTeacherOutcome((string) $guardConfirmation->uid, $teacherId, 'delivered', 'Runtime suspension guard');
    } catch (Throwable $error) {
        $introGuardCode = $error->getMessage();
    }
    dzn_bcp_assert($introGuardCode === 'intro_suspended_under_bcp_001', 'Teacher intro outcome must refuse a protected occurrence');
    $exclusion = EmergencySuspensionService::sqlProtectedExclusion('l.teacher_id', 'v.starts_at_utc', 'v.ends_at_utc');
    $boundedCandidates = (new CanonicalLessonAuthorityRepository())->endedAuthorisedLessonIds($now, 25, $exclusion);
    dzn_bcp_assert(is_array($boundedCandidates), 'Bounded completion query with suspension SQL exclusion must execute cleanly');

    wp_set_current_user(1);
    dzn_bcp_assert(current_user_can('manage_options'), 'Administrator context is required for the exemption mutation');
    $exemption = EmergencySuspensionService::exemptTeacher(1, $teacherId, 'Synthetic runtime exemption');
    dzn_bcp_assert((int) ($exemption['teacher_id'] ?? 0) === $teacherId && (int) ($exemption['authorised_by'] ?? 0) === 1, 'Exemption must be recorded for the fixture Teacher by the administrator');
    dzn_bcp_assert(!EmergencySuspensionService::occurrenceSuspended($teacherId, $startInterval, $endInterval), 'Exempt teacher occurrence is not protected');
    dzn_bcp_assert(EmergencySuspensionService::occurrenceSuspended($teacherId + 900000, $startInterval, $endInterval), 'Non-exempt teacher remains protected');
    wp_set_current_user($teacherUser);
    $exemptTeacherCode = null;
    try {
        (new TeacherDeliveryConfirmationService())->confirm((int) $guardLesson->lesson_id, (string) $guardLesson->version_uid, 'bcp-exempt-teacher-' . (int) $guardLesson->lesson_id);
    } catch (Throwable $error) {
        $exemptTeacherCode = $error->getMessage();
    }
    dzn_bcp_assert($exemptTeacherCode === 'occurrence_not_ended', 'Exempt teacher must pass the suspension guard and reach the exact future-occurrence refusal');
    $exemptIntroCode = null;
    try {
        (new PostIntroPreparationService())->recordTeacherOutcome((string) $guardConfirmation->uid, $teacherId, 'delivered', 'Runtime exempt intro guard');
    } catch (Throwable $error) {
        $exemptIntroCode = $error->getMessage();
    }
    dzn_bcp_assert($exemptIntroCode === 'intro_not_finished', 'Exempt teacher intro outcome must pass suspension guard and stop at future occurrence validation');
} finally {
    wp_set_current_user(1);
    $wpdb->update($p . 'booking_request_confirmations', $originalConfirmation, array('id' => (int) $guardConfirmation->id));
}
$exclusion = EmergencySuspensionService::sqlProtectedExclusion('l.teacher_id', 'v.starts_at_utc', 'v.ends_at_utc');
dzn_bcp_assert(in_array($teacherId, $exclusion['args'], true) && str_contains($exclusion['sql'], 'NOT'), 'SQL exclusion binds the exempt teacher');
$auditAfterExempt = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$auditTable} WHERE aggregate_type=%s AND event_type=%s", 'bcp_suspension', 'bcp_suspension.teacher_exempted'));
dzn_bcp_assert($auditAfterExempt === $auditBefore + 1, 'Exemption writes exactly one audit event');

// Real MariaDB reservation-capacity SQL: a stored expired hold remains effective during active
// suspension and grace, then expires after the grace boundary.
$reservationTeacherId = 900000 + (int) (microtime(true) % 90000);
$reservationStarts = gmdate('Y-m-d H:i:s', strtotime($now) + 3600);
$reservationEnds = gmdate('Y-m-d H:i:s', strtotime($now) + 5400);
$reservationOccupiedEnd = gmdate('Y-m-d H:i:s', strtotime($now) + 6300);
$inserted = $wpdb->insert($p . 'canonical_continuation_reservations', array(
    'uid' => strtoupper(substr(str_replace('-', '', wp_generate_uuid4()), 0, 26)),
    'continuation_case_id' => 999001,
    'decision_id' => 999001,
    'slot_authority_id' => null,
    'teacher_id' => $reservationTeacherId,
    'student_id' => 999001,
    'course_id' => 999001,
    'source_intro_lesson_id' => 999001,
    'source_intro_schedule_version_id' => 999001,
    'starts_at_utc' => $reservationStarts,
    'ends_at_utc' => $reservationEnds,
    'occupied_ends_at_utc' => $reservationOccupiedEnd,
    'duration_minutes' => 30,
    'buffer_minutes' => 15,
    'schedule_timezone' => 'UTC',
    'local_wall_date' => substr($reservationStarts, 0, 10),
    'local_wall_time' => substr($reservationStarts, 11),
    'reserved_at' => gmdate('Y-m-d H:i:s', strtotime($now) - 7200),
    'expires_at' => gmdate('Y-m-d H:i:s', strtotime($now) - 3600),
    'state' => 'active',
    'conflict_detail' => null,
    'rule_version' => 'canonical_continuation_reopen_v1',
    'reservation_version' => 1,
    'created_at' => gmdate('Y-m-d H:i:s', strtotime($now) - 7200),
    'created_by' => 1,
    'updated_at' => gmdate('Y-m-d H:i:s', strtotime($now) - 7200),
    'updated_by' => 1,
), array('%s','%d','%d','%s','%d','%d','%d','%d','%d','%s','%s','%s','%d','%d','%s','%s','%s','%s','%s','%s','%s','%s','%d','%s','%d','%s','%d'));
dzn_bcp_assert($inserted !== false, 'Synthetic reservation row inserted');
$reservationRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}canonical_continuation_reservations WHERE teacher_id=%d ORDER BY id DESC LIMIT 1", $reservationTeacherId));
dzn_bcp_assert($reservationRow && (int) $reservationRow->id > 0, 'Synthetic reservation row readable');
$reservationId = (int) $reservationRow->id;
$repository = new CanonicalContinuationRepository();
$rangeStart = gmdate('Y-m-d H:i:s', strtotime($now) - 3600);
$rangeEnd = gmdate('Y-m-d H:i:s', strtotime($now) + 86400);
$found = static function (string $at) use ($repository, $reservationTeacherId, $rangeStart, $rangeEnd, $reservationId): bool {
    foreach ($repository->effectiveReservationsInRange($reservationTeacherId, $rangeStart, $rangeEnd, $at) as $row) {
        if ((int) $row->id === $reservationId) return true;
    }
    return false;
};
dzn_bcp_assert($found($now), 'Expired stored reservation remains capacity-effective during active suspension');

$reopened = EmergencySuspensionService::reopen(1, 'Synthetic runtime reopen', 7);
dzn_bcp_assert(!EmergencySuspensionService::isActive(), 'Reopening ends the active suspension');
$graceUntil = (string) $reopened['grace_until_utc'];
$insideGrace = gmdate('Y-m-d H:i:s', strtotime($reopened['reopened_at_utc']) + 86400);
$afterGrace = gmdate('Y-m-d H:i:s', strtotime($graceUntil) + 1);
dzn_bcp_assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', $insideGrace) === false, 'Deadline remains deferred inside grace');
dzn_bcp_assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', $graceUntil) === true, 'Deadline passes at the grace boundary');
dzn_bcp_assert(EmergencySuspensionService::effectiveDeadlineUtc('2020-01-01 00:00:00') === $graceUntil, 'Effective deadline equals the grace boundary');
dzn_bcp_assert($found($insideGrace), 'Expired stored reservation remains capacity-effective inside grace');
dzn_bcp_assert(!$found($afterGrace), 'Expired stored reservation lapses after grace');
dzn_bcp_assert(EmergencySuspensionService::occurrenceSuspended($teacherId + 900000, $startInterval, $endInterval), 'Historical protected occurrence remains protected after reopen');
$auditAfterReopen = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$auditTable} WHERE aggregate_type=%s AND event_type=%s", 'bcp_suspension', 'bcp_suspension.reopened'));
dzn_bcp_assert($auditAfterReopen === $auditBefore + 1, 'Reopen writes exactly one audit event');

// Corrupt stored state fails closed and refuses further mutations.
update_option(EmergencySuspensionPolicy::OPTION, 'corrupt-runtime-state', false);
dzn_bcp_assert(EmergencySuspensionService::corrupt(), 'Corrupt option detected');
dzn_bcp_assert(EmergencySuspensionService::isActive(), 'Corrupt state is fail-closed active');
dzn_bcp_assert(EmergencySuspensionService::occurrenceSuspended($teacherId, $startInterval, $endInterval), 'Corrupt state protects every occurrence');
dzn_bcp_assert(EmergencySuspensionService::deadlinePassed('2020-01-01 00:00:00', gmdate('Y-m-d H:i:s')) === false, 'Corrupt state does not let deadlines pass');
$refused = false;
try {
    EmergencySuspensionService::start(1, 'Corrupt state mutation must fail');
} catch (RuntimeException $error) {
    $refused = $error->getMessage() === 'bcp_state_corrupt';
}
dzn_bcp_assert($refused, 'Corrupt state refuses mutation');

$wpdb->delete($p . 'canonical_continuation_reservations', array('id' => $reservationId), array('%d'));
delete_option(EmergencySuspensionPolicy::OPTION);
ob_start();
$indicator->invoke(null);
dzn_bcp_assert(!str_contains((string) ob_get_clean(), 'data-dzn-emergency-indicator'), 'Inactive suspension must hide the dashboard indicator');
\Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::reset();
$inactiveStudentAnnouncement = \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::portalAnnouncement('student');
dzn_bcp_assert(!is_array($inactiveStudentAnnouncement) || ($inactiveStudentAnnouncement['id'] ?? '') !== 'dzn-emergency-continuity-suspension', 'Inactive suspension must not override normal portal announcements');
echo "Emergency continuity runtime passed\n";
