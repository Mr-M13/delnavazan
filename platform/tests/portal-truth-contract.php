<?php
/**
 * Package 2 contract: truthful portal state and actions.
 *
 * Exercises the temporal boundary helper against the shared fixtures and guards
 * the source-level rules that cannot be expressed as a render unit here:
 * explicit absence reporting, active-class continuity, human timezone labels,
 * settings vocabulary for the teacher account entry, and currency formatting.
 *
 * Run: php platform/tests/portal-truth-contract.php
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

function add_filter( ...$args ): void {}
function wp_timezone(): DateTimeZone { return new DateTimeZone( 'UTC' ); }
function wp_timezone_string(): string { return 'UTC'; }

require_once dirname( __DIR__, 2 ) . '/theme/inc/platform-bridge.php';

$root     = dirname( __DIR__, 2 );
$theme    = $root . '/theme';
$fixtures = require $root . '/platform/tests/presentation-state-fixtures.php';
$failures = array();
$check = static function ( string $name, bool $ok ) use ( &$failures ): void {
	if ( ! $ok ) {
		$failures[] = $name;
	}
};
$utc = static fn( string $value ): int => (int) strtotime( $value . ' UTC' );

/* 1. Temporal state follows start/end instants exactly. */
foreach ( $fixtures['lesson_temporal'] as $case => $fixture ) {
	$actual = dzn_theme_platform_lesson_temporal_state( $fixture['lesson'], $utc( $fixture['now'] ) );
	$check( 'temporal ' . $case . ' => ' . $fixture['expected'] . ' (got ' . $actual . ')', $actual === $fixture['expected'] );
}

/* 2. Absence is never inferred from action eligibility. */
$future = array(
	'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() + ( 2 * HOUR_IN_SECONDS ) ),
	'ends_at_utc'   => gmdate( 'Y-m-d H:i:s', time() + ( 3 * HOUR_IN_SECONDS ) ),
	'absence_available' => true,
);
$check( 'eligible but unreported absence shows a normal upcoming state', dzn_theme_platform_lesson_state( $future ) === 'upcoming' );
$check( 'an eligible but unreported absence never claims a report', dzn_theme_platform_lesson_state( $future ) === 'upcoming' );
$not_reported = $future;
$not_reported['absence_available'] = false;
$check( 'ineligible and unreported absence stays neutral', dzn_theme_platform_lesson_state( $not_reported ) === 'upcoming' );

$active = array(
	'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() - 600 ),
	'ends_at_utc'   => gmdate( 'Y-m-d H:i:s', time() + 600 ),
);
$check( 'an active class is in progress', dzn_theme_platform_lesson_state( $active ) === 'in_progress' );
$ended = array(
	'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() - 7200 ),
	'ends_at_utc'   => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
);
$check( 'an ended class is ended', dzn_theme_platform_lesson_state( $ended ) === 'ended' );
$unknown = array(
	'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() - 600 ),
	'ends_at_utc'   => '',
);
$check( 'an unknown end is not guessed', dzn_theme_platform_lesson_state( $unknown ) === 'unknown' );

/* 3. Human timezone labels retain the exact identifier. */
$check( 'known timezone gets a human label and identifier', dzn_theme_platform_timezone_label( 'Asia/Tehran' ) === 'تهران · Asia/Tehran' );
$check( 'unknown timezone falls back to the identifier', dzn_theme_platform_timezone_label( 'Pacific/Chatham' ) === 'Pacific/Chatham' );
$check( 'empty timezone is empty', dzn_theme_platform_timezone_label( '' ) === '' );

/* 4. Source guards for the fixes that need the full render stack. */
$bridge   = (string) file_get_contents( $theme . '/inc/platform-bridge.php' );
$upcoming = (string) file_get_contents( $theme . '/template-parts/portal/upcoming-lesson.php' );
$finance  = (string) file_get_contents( $theme . '/template-parts/teacher-portal/finance.php' );
$classes  = (string) file_get_contents( $theme . '/template-parts/teacher-portal/classes.php' );
$classRow = (string) file_get_contents( $theme . '/template-parts/teacher-portal/class-row.php' );
$account  = (string) file_get_contents( $theme . '/page-templates/teacher-portal-account.php' );
$portal   = (string) file_get_contents( $theme . '/inc/portal.php' );
$readService = (string) file_get_contents( $root . '/platform/src/Portals/PortalAuthenticatedReadService.php' );

$check( 'absence inference from attendance_state_summary is gone', ! str_contains( $bridge, "'attendance_state_summary' ?? '' ) === 'open'" ) );
$check( 'the theme renders a persisted absence report only from the Platform fact', str_contains( $bridge, "\$row['absence_reported']" ) && ! str_contains( $bridge, 'absence_notified' ) );
$check( 'student partition keeps in-progress rows', str_contains( $bridge, "'in_progress' === \$temporal" ) && str_contains( $bridge, '$active[] = $lesson' ) );
$check( 'an upcoming intro booking does not hide the active term timeline', ! str_contains( $bridge, '$term_progress = $is_booking ? array() :' ) && str_contains( $bridge, 'An upcoming introductory booking must not suppress the active Term timeline.' ) );
$check( 'teacher partition keeps in-progress rows', str_contains( $bridge, '// An active canonical class must remain reachable' ) );
$check( 'teacher navigation no longer exposes a Today tab', ! str_contains( $bridge, "'screen' => 'home', 'label' => 'امروز'" ) && ! str_contains( $bridge, "'screen' => 'home', 'label' => 'حساب کاربری'" ) );
$check( 'teacher account page template uses settings', str_contains( $account, "dzn_theme_render_teacher_portal( 'settings'" ) && ! str_contains( $account, "'account'" ) );
$check( 'fake teacher private-note sentence is gone', ! str_contains( $bridge, 'یادداشت خصوصی در این نمای خواندنی ارائه نشده است.' ) );
$check( 'finance formats minor units with the currency exponent', str_contains( $finance, 'PricingMoney::format' ) && ! str_contains( $finance, 'واحد خرد ارز' ) );
$check( 'teacher classes only show a sourced private note', str_contains( $classRow, "isset( \$item['previous_private_note'] )" ) );
$check( 'student payment block no longer claims a demo view', ! str_contains( (string) file_get_contents( $theme . '/template-parts/portal/payments.php' ), 'نمایش آزمایشی' ) );
$check( 'student account reads notifications from the owned inbox', str_contains( $bridge, 'dzn_theme_platform_notification_model' ) && str_contains( $bridge, "\$model['notification_unread_count']" ) );
$check( 'student account still distinguishes an unavailable source from no notifications', str_contains( (string) file_get_contents( $theme . '/template-parts/portal/notifications.php' ), 'منبع اعلان معتبر متصل نشده' ) );
$check( 'unavailable join is not a disabled primary button', ! str_contains( $upcoming, 'disabled aria-describedby="dzn-join-pending"' ) );
$check( 'unavailable absence is not a disabled button', ! str_contains( $upcoming, "disabled><?php esc_html_e( 'اطلاع غیبت'" ) );
$check( 'one unprojectable teacher assignment is skipped instead of blanking the portal', str_contains( $readService, 'private static function skippedAssignment(' ) && str_contains( $readService, "'dzn_portal_assignment_skipped'" ) );
$check( 'a skipped teacher assignment re-checks the SELECT before normalising to empty', str_contains( $readService, "self::assertDbRead();\n                self::skippedAssignment(" ) );
$check( 'one unprojectable student enrolment is skipped instead of blanking the portal', str_contains( $readService, 'private static function skippedEnrolment(' ) && str_contains( $readService, "'dzn_portal_enrolment_skipped'" ) );
$check( 'a skipped student enrolment re-checks the SELECT before normalising to empty', str_contains( $readService, "self::assertDbRead();\n                self::skippedEnrolment(" ) );
$check( 'one unprojectable legacy class is skipped instead of blanking the schedule', str_contains( $readService, 'An imported legacy class that fails its read-only projection' ) && str_contains( $readService, "self::skippedLesson(\$kind, (int) \$id, \$error);" ) );
$policy = (string) file_get_contents( $root . '/platform/src/Portals/PortalOwnerPorts.php' );
$readPorts = (string) file_get_contents( $root . '/platform/src/Core/Application/PortalOwnerReadPorts.php' );
$studentPort = (string) file_get_contents( $root . '/platform/src/Core/Application/CanonicalStudentEnrolmentPortalReadPort.php' );
$termAssessment = (string) file_get_contents( $root . '/platform/src/Core/Application/TermApplicabilityAssessment.php' );
$scheduleValidator = (string) file_get_contents( $root . '/platform/src/Core/Application/CanonicalLessonScheduleValidator.php' );
$deliveryValidator = (string) file_get_contents( $root . '/platform/src/Core/Application/CanonicalLessonDeliveryValidator.php' );
$attendanceValidator = (string) file_get_contents( $root . '/platform/src/Core/Application/CanonicalAttendanceValidator.php' );
$assignmentAssessment = (string) file_get_contents( $root . '/platform/src/Core/Application/TeacherAssignmentAssessment.php' );
$scheduleRepository = (string) file_get_contents( $root . '/platform/src/Core/Infrastructure/Repository/CanonicalLessonScheduleRepository.php' );
$assignmentRepository = (string) file_get_contents( $root . '/platform/src/Core/Infrastructure/Repository/TeacherAssignmentRepository.php' );
$rescheduleRepository = (string) file_get_contents( $root . '/platform/src/Core/Infrastructure/Repository/LessonRescheduleRepository.php' );
$conversionRepository = (string) file_get_contents( $root . '/platform/src/Core/Infrastructure/Repository/EnrolmentConversionRepository.php' );
$authorityValidator = (string) file_get_contents( $root . '/platform/src/Core/Application/CanonicalLessonAuthorityValidator.php' );
$check( 'a database failure is detected before the denial audit clears the error', str_contains( $policy, 'instanceof PortalReadFailure' ) && str_contains( $policy, 'self::deny(' ) );
$check( 'a database failure survives the denial audit unchanged', str_contains( $policy, 'if($dbFailure)throw new PortalReadFailure();' ) && ! str_contains( $policy, 'throw $e;' . "\n" . '            if' ) );
$check( 'canonical portal reads assert a clean database immediately after the read', substr_count( $readPorts, 'PortalReadQuery::guard(' ) >= 20 && substr_count( $studentPort, 'PortalReadQuery::guard(' ) >= 10 && substr_count( $termAssessment, 'PortalReadQuery::guard(' ) >= 3 );
$check( 'a guarded portal read is never a static closure over $this', ! preg_match( '/PortalReadQuery::guard\( static fn[^\n]*\$this/', $readPorts ) && ! preg_match( '/PortalReadQuery::guard\( static fn[^\n]*\$this/', $studentPort ) );
$check( 'the student term projection does not downgrade a database failure', str_contains( $studentPort, 'catch (\InvalidArgumentException | PortalReadFailure $error)' ) );
$check( 'the row-level skips catch refusals only, never database failures', substr_count( $readService, 'catch (\InvalidArgumentException $error)' ) >= 4 && ! str_contains( $readService, 'catch (\PortalReadFailure' ) );
$check( 'every validator read asserts a clean database before the next query', substr_count( $scheduleValidator, 'PortalReadQuery::guard(' ) >= 4 && substr_count( $deliveryValidator, 'PortalReadQuery::guard(' ) >= 7 && substr_count( $attendanceValidator, 'PortalReadQuery::guard(' ) >= 10 && substr_count( $assignmentAssessment, 'PortalReadQuery::guard(' ) >= 4 );
$check( 'the schedule repository surfaces a failed version or event read with the controlled code', substr_count( $scheduleRepository, 'PortalReadQuery::assertClean();' ) >= 2 && ! str_contains( $scheduleRepository, 'Canonical schedule version read failed' ) && ! str_contains( $scheduleRepository, 'Canonical schedule event read failed' ) );

$check( 'the assignment repository checks every SELECT before the next one', substr_count( $assignmentRepository, 'PortalReadQuery::assertClean();' ) >= 7 );
$check( 'the reschedule repository checks every SELECT before the next one', substr_count( $rescheduleRepository, 'PortalReadQuery::assertClean();' ) >= 3 && ! str_contains( $rescheduleRepository, "'Reschedule read failed'" ) );
$check( 'the conversion repository checks every SELECT before the next one', substr_count( $conversionRepository, 'PortalReadQuery::assertClean();' ) >= 8 );
$check( 'the lesson authority validator guards every read of its aggregate', substr_count( $authorityValidator, 'PortalReadQuery::guard(' ) >= 9 );

if ( $failures ) {
	throw new RuntimeException( 'Portal truth contract failed: ' . implode( '; ', $failures ) );
}
echo "Portal truth contract passed\n";
