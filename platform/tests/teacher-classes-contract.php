<?php
/**
 * Package 6 contract: teacher Today, Classes and Finance.
 *
 * Renders the real teacher shell/model with minimal stubs to prove that an
 * in-progress canonical class stays first on the Classes screen, the four-item
 * navigation marks Classes current, and no fabricated private note appears.
 *
 * Run: php platform/tests/teacher-classes-contract.php
 */

namespace Delnavazan\Platform\Integrations\GoogleWorkspace {
	final class MeetClassroomJoinService {
		public function readyForRow( array $row, bool $is_booking ): bool { return ! empty( $row['join_available'] ); }
		public function readinessForRow( array $row, bool $is_booking ): array {
			return ! empty( $row['join_available'] ) ? array( 'state' => 'ready', 'reason' => 'ready' ) : array( 'state' => 'missing', 'reason' => 'classroom_missing' );
		}
	}
}

namespace Delnavazan\Platform\Portals {
	final class PortalAuthenticatedReadService {
		public static ?int $fixture_now = null;
		public function teacher(): array {
			$now = self::$fixture_now ??= time();
			$lesson = static fn( int $start, int $end, string $ref ): array => array(
				'version' => 'portal_lesson_v1',
				'lesson_uid' => 'UID-' . $ref,
				'reference_code' => 'REF-' . $ref,
				'lesson_kind' => 'regular',
				'lifecycle_state' => 'authorised',
				'enrolment_uid' => 'ENR-1',
				'course_reference' => 'Setar',
				'course_name' => 'سه‌تار',
				'term_reference' => 'Term 1',
				'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $start ),
				'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $end ),
				'schedule_timezone' => 'Asia/Tehran',
				'schedule_version_uid' => 'SCH-' . $ref,
				'delivery_state_summary' => 'not_recorded',
				'attendance_state_summary' => 'not_recorded',
				'join_available' => true,
				'absence_available' => false,
				'student_display_reference' => 'Student ' . $ref,
			);
			return array(
				'lessons' => array(
					array_merge( $lesson( $now + 3600, $now + 7200, 'FUTURE' ), array( 'term_sequence' => 1, 'term_lesson_total' => 12, 'term_lesson_completed' => 2, 'term_lesson_remaining' => 10 ) ),
					$lesson( $now - 7200, $now - 3600, 'RECENT' ),
					$lesson( $now - 600, $now + 600, 'ACTIVE' ),
					$lesson( $now - 36 * 3600, $now - 35 * 3600, 'YESTERDAY' ),
					array_merge( $lesson( $now - 10 * 86400, $now - 10 * 86400 + 3600, 'COMPLETED' ), array(
						'lifecycle_state' => 'completed',
						'delivery_state_summary' => 'delivered',
						'canonical_sequence' => 2,
						'term_sequence' => 1,
						'term_lesson_total' => 12,
						'term_lesson_completed' => 2,
						'term_lesson_remaining' => 10,
						'student_name' => 'Student Completed',
					) ),
					$lesson( $now + 24 * 3600, $now + 25 * 3600, 'TOMORROW' ),
					$lesson( $now + 2 * 86400, $now + 2 * 86400 + 3600, 'DAY2' ),
					$lesson( $now + 4 * 86400, $now + 4 * 86400 + 3600, 'DAY4' ),
					$lesson( $now + 6 * 86400, $now + 6 * 86400 + 3600, 'DAY6' ),
					$lesson( $now + 8 * 86400, $now + 8 * 86400 + 3600, 'DAY8' ),
					array_merge( $lesson( $now - 5400, $now - 3600, 'CLAIMED' ), array( 'completion_claimed' => true ) ),
					$lesson( $now + 30 * 86400, $now + 30 * 86400 + 3600, 'DAY30' ),
					$lesson( $now + 32 * 86400, $now + 32 * 86400 + 3600, 'DAY32' ),
				),
				'assignments' => array(),
				'booking_classes' => array(
					array(
						'version' => 'teacher_booking_class_v1',
						'confirmation_uid' => 'CONF-ACTIVE',
						'confirmation_state' => 'confirmed',
						'course_name' => 'سه‌تار',
						'teacher_display_reference' => 'استاد',
						'student_display_reference' => 'Student ACTIVE',
						'student_country' => 'AU',
						'student_timezone' => 'Australia/Sydney',
						'student_whatsapp' => '+61 400 000 000',
						'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now - 600 ),
						'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $now + 600 ),
						'join_available' => true,
					),
					array(
						'version' => 'teacher_booking_class_v1',
						'confirmation_uid' => 'CONF-LATE',
						'confirmation_state' => 'confirmed',
						'course_name' => 'سه‌تار',
						'teacher_display_reference' => 'استاد',
						'student_display_reference' => 'Student LATE',
						'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now - 5400 ),
						'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $now - 1800 ),
						'join_available' => true,
					),
					array(
						'version' => 'teacher_booking_class_v1',
						'confirmation_uid' => 'CONF-EXPIRED',
						'confirmation_state' => 'confirmed',
						'course_name' => 'سه‌تار',
						'teacher_display_reference' => 'استاد',
						'student_display_reference' => 'Student EXPIRED',
						'starts_at_utc' => gmdate( 'Y-m-d H:i:s', $now - 7200 ),
						'ends_at_utc' => gmdate( 'Y-m-d H:i:s', $now - 5400 ),
						'join_available' => true,
					),
				),
			);
		}
	}
}

namespace Delnavazan\Platform\Core\Application {
	final class TeacherOnboardingService {
		public function currentForUser(): array {
			return array(
				'teacher_id' => 14,
				'state' => 'active',
				'readiness_state' => 'ready',
				'profile_state' => 'complete',
				'availability_state' => 'complete',
				'profile' => array( 'display_name' => 'Teacher Example', 'timezone' => 'Asia/Tehran' ),
				'availability_rules' => array(),
			);
		}
	}
}

namespace {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	function add_filter( ...$args ): void {}
	function add_action( ...$args ): void {}
	function is_user_logged_in(): bool { return true; }
	function wp_get_current_user(): object { return (object) array( 'display_name' => 'Teacher Example', 'user_login' => 'teacher', 'first_name' => 'Teacher', 'user_email' => 'teacher@example.invalid' ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Asia/Tehran' ); }
	function wp_timezone_string(): string { return 'Asia/Tehran'; }
	function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null ): string {
		return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( $timezone ?? wp_timezone() )->format( $format );
	}
	function home_url( string $path = '' ): string { return 'https://example.invalid' . $path; }
	function admin_url( string $path = '' ): string { return 'https://example.invalid/wp-admin/' . $path; }
	function add_query_arg( $key, $value = null, $url = null ): string {
		if ( is_array( $key ) ) { $base = (string) $value; return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . http_build_query( $key ); }
		return rtrim( (string) $url, '/' ) . '/?' . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}
	function wp_create_nonce( string $action ): string { return 'nonce-' . $action; }
	function wp_generate_uuid4(): string { return '11111111-2222-4333-8444-555555555555'; }
	function selected( $a, $b = true, $echo = true ): string { return (string) $a === (string) $b ? ' selected' : ''; }
	function number_format_i18n( float $number, int $decimals = 0 ): string { return number_format( $number, $decimals, '.', '' ); }
	function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function wp_get_environment_type(): string { return 'production'; }
	function wp_logout_url( $r = '' ): string { return 'https://example.invalid/logout'; }
	function wp_login_url( $r = '' ): string { return 'https://example.invalid/login'; }
	function get_template_part( string $slug, $name = null, array $args = array() ): void {
		$file = ABSPATH . 'theme/' . $slug . '.php';
		( static function () use ( $file, $args ) { include $file; } )();
	}

	require_once dirname( __DIR__, 2 ) . '/theme/inc/brand.php';
	require_once dirname( __DIR__, 2 ) . '/theme/inc/platform-bridge.php';
	require_once dirname( __DIR__, 2 ) . '/theme/inc/template-tags.php';
	require_once dirname( __DIR__, 2 ) . '/theme/inc/teacher-portal.php';

	$failures = array();
	$check = static function ( string $name, bool $ok ) use ( &$failures ): void {
		if ( ! $ok ) { $failures[] = $name; }
	};

	$model = dzn_theme_platform_teacher_model( 'classes' );
	$check( 'classes screen model keeps its own screen key', 'classes' === ( $model['screen'] ?? '' ) );
	$classes_by_ref = array();
	foreach ( (array) ( $model['classes'] ?? array() ) as $class ) {
		if ( is_array( $class ) ) { $classes_by_ref[ (string) ( $class['ref'] ?? '' ) ] = $class; }
	}
	$today_starts = array_map( static fn( array $row ) => (string) ( $row['starts_at_utc'] ?? '' ), (array) ( $model['today_classes'] ?? array() ) );
	$sorted_starts = $today_starts;
	usort( $sorted_starts, static fn( string $a, string $b ) => strcmp( $a, $b ) );
	$check( 'today classes are chronological', $today_starts === $sorted_starts );
	$check( 'today and next-days sections do not overlap', ! array_intersect( array_column( (array) ( $model['today_classes'] ?? array() ), 'starts_at_utc' ), array_column( (array) ( $model['next_classes'] ?? array() ), 'starts_at_utc' ) ) );
	$today_refs = array_column( (array) ( $model['today_classes'] ?? array() ), 'ref' );
	$next_refs = array_column( (array) ( $model['next_classes'] ?? array() ), 'ref' );
	$intro_refs = array_column( (array) ( $model['intro_classes'] ?? array() ), 'ref' );
	$check( 'previous-day classes are excluded from every section', ! in_array( 'REF-YESTERDAY', $today_refs, true ) && ! in_array( 'REF-YESTERDAY', $next_refs, true ) && ! in_array( 'REF-YESTERDAY', $intro_refs, true ) );
	$check( 'the next section spans the seven days after today', in_array( 'REF-TOMORROW', $next_refs, true ) && in_array( 'REF-DAY2', $next_refs, true ) && in_array( 'REF-DAY4', $next_refs, true ) && in_array( 'REF-DAY6', $next_refs, true ) && ! in_array( 'REF-DAY8', $next_refs, true ) && ! in_array( 'REF-DAY30', $next_refs, true ) && ! in_array( 'REF-DAY30', $today_refs, true ) );
	$check( 'farther classes stay in the calendar and out of the lists', in_array( 'REF-DAY8', array_column( (array) ( $model['classes'] ?? array() ), 'ref' ), true ) && in_array( 'REF-DAY30', array_column( (array) ( $model['classes'] ?? array() ), 'ref' ), true ) && in_array( 'REF-DAY32', array_column( (array) ( $model['classes'] ?? array() ), 'ref' ), true ) && ! in_array( 'REF-DAY32', $today_refs, true ) && ! in_array( 'REF-DAY32', $next_refs, true ) );
	$check( 'intro classes have their own section and never repeat in today', in_array( 'CONF-ACTIVE', $intro_refs, true ) && ! in_array( 'CONF-ACTIVE', $today_refs, true ) && ! in_array( 'CONF-ACTIVE', $next_refs, true ) );
	$intro_class = $classes_by_ref['CONF-ACTIVE'] ?? array();
	$check( 'intro rows carry the Student country, local time and WhatsApp', 'استرالیا' === ( $intro_class['student_country_label'] ?? '' ) && '' !== ( $intro_class['student_local_time'] ?? '' ) && 'Australia/Sydney' === ( $intro_class['student_timezone'] ?? '' ) && '' !== ( $intro_class['student_whatsapp'] ?? '' ) );
	$fixture_date_today = wp_date( 'Y-m-d', \Delnavazan\Platform\Portals\PortalAuthenticatedReadService::$fixture_now, wp_timezone() );
	$calendar_today = array_values( array_filter( (array) ( $model['calendar'] ?? array() ), static fn( array $row ) => (string) ( $row['date'] ?? '' ) === $fixture_date_today ) );
	$check( 'the calendar carries a machine date for every class', (bool) $calendar_today && '' !== (string) ( $calendar_today[0]['starts_at_utc'] ?? '' ) );
	$fixture_now = \Delnavazan\Platform\Portals\PortalAuthenticatedReadService::$fixture_now;
	$day_window = dzn_theme_platform_teacher_day_window( 'Asia/Tehran' );
	$recent_is_today = ( $fixture_now - 7200 ) >= dzn_theme_platform_utc_timestamp( $day_window['today_start'] );
	$recent_present = isset( $classes_by_ref['REF-RECENT'] );
	$check( 'future row remains present and recently ended row follows the local-day boundary', isset( $classes_by_ref['REF-FUTURE'] ) && $recent_present === $recent_is_today );
	$claimed_starts_today = ( $fixture_now - 5400 ) >= dzn_theme_platform_utc_timestamp( $day_window['today_start'] );
	$past_refs = array_column( (array) ( $model['past_classes'] ?? array() ), 'ref' );
	$check( 'a confirmed class awaiting review leaves today for history', ! $claimed_starts_today || ( in_array( 'REF-CLAIMED', $past_refs, true ) && ! in_array( 'REF-CLAIMED', $today_refs, true ) && ! in_array( 'REF-CLAIMED', $next_refs, true ) && ! in_array( 'REF-CLAIMED', $intro_refs, true ) ) );
	$past_by_ref = array();
	foreach ( (array) ( $model['past_classes'] ?? array() ) as $past_row ) {
		if ( is_array( $past_row ) ) { $past_by_ref[ (string) ( $past_row['ref'] ?? '' ) ] = $past_row; }
	}
	$check( 'a past class reports its own Term position, never the live Term counters', 'جلسهٔ ۲ از ۱۲' === ( $past_by_ref['REF-COMPLETED']['term_progress_label'] ?? '' ) );
	$check( 'history never repeats the remaining-class counter', ! str_contains( (string) ( $past_by_ref['REF-COMPLETED']['term_progress_label'] ?? '' ), 'باقی‌مانده' ) );
	$check( 'the live Term counters stay on the current card', '۲ از ۱۲ جلسه · ۱۰ جلسه باقی‌مانده' === ( $classes_by_ref['REF-FUTURE']['term_progress_label'] ?? '' ) );
	$check( 'a row without a canonical sequence carries no Term position', '' === dzn_theme_platform_term_position_label( 0, 12 ) && '' === dzn_theme_platform_term_position_label( 13, 12 ) && '' === dzn_theme_platform_term_position_label( 2, 0 ) );
	$check( 'a completed history row keeps its Student name', 'Student Completed' === ( $past_by_ref['REF-COMPLETED']['student'] ?? '' ) );
	$check( 'today statuses remain accurate', 'in_progress' === ( $classes_by_ref['REF-ACTIVE']['state'] ?? '' ) && in_array( 'REF-ACTIVE', $today_refs, true ) && ( ! $recent_is_today || ( 'ended' === ( $classes_by_ref['REF-RECENT']['state'] ?? '' ) && in_array( 'REF-RECENT', $today_refs, true ) ) ) );
	// The fixture is relative to wall-clock time. Near Tehran midnight its start
	// belongs to yesterday, which the Classes view intentionally excludes.
	$active_intro_starts_today = ( $fixture_now - 600 ) >= dzn_theme_platform_utc_timestamp( $day_window['today_start'] );
	$check( 'an in-progress intro stays on the today screen with its class button', ! $active_intro_starts_today || ( ! empty( $classes_by_ref['CONF-ACTIVE']['is_today'] ) && true === ( $classes_by_ref['CONF-ACTIVE']['start_available'] ?? null ) ) );
	$late_intro_starts_today = ( $fixture_now - 5400 ) >= dzn_theme_platform_utc_timestamp( $day_window['today_start'] );
	$check( 'a just-ended intro keeps the teacher late join window when it starts today', ! $late_intro_starts_today || true === ( $classes_by_ref['CONF-LATE']['start_available'] ?? null ) );
	$check( 'a previous-day intro does not leak into today', $late_intro_starts_today || ! isset( $classes_by_ref['CONF-LATE'] ) );
	$expired_intro_starts_today = ( $fixture_now - 7200 ) >= dzn_theme_platform_utc_timestamp( $day_window['today_start'] );
	$check( 'an intro more than 30 minutes after its end loses the join action', ! $expired_intro_starts_today || empty( $classes_by_ref['CONF-EXPIRED']['start_available'] ) );
	$check( 'navigation has three destinations', 3 === count( $model['navigation'] ?? array() ) );
	$check( 'classes is the first and current navigation item', ! empty( $model['navigation'][0]['current'] ) && 'classes' === ( $model['navigation'][0]['screen'] ?? '' ) );
	$check( 'the Today tab is removed', ! array_filter( (array) ( $model['navigation'] ?? array() ), static fn( $item ) => 'home' === ( $item['screen'] ?? '' ) ) );
	$check( 'the classes model passes its display contract', dzn_theme_teacher_portal_validate_model( $model, 'classes' ) );
	$model['post_intro_outcomes'] = array(
		array(
			'confirmation_uid' => 'CONF-OUTCOME',
			'student' => 'Student Outcome',
			'course' => 'Setar',
			'when' => 'Saturday 3 October، 10:00–10:30',
			'timezone' => 'Asia/Tehran',
			'action_url' => 'https://example.invalid/wp-admin/admin-post.php?action=dzn_post_intro_outcome',
			'nonce' => 'nonce-intro-outcome',
		),
	);

	$fixture_date_tomorrow = wp_date( 'Y-m-d', dzn_theme_platform_utc_timestamp( $day_window['tomorrow_start'] ), wp_timezone() );
	// The calendar renders one month at a time, so the selected day must be asked for inside its
	// own displayed month. Without this the contract only passes while tomorrow is in the current
	// month and fails on the last day of every month.
	$_GET['tp-month'] = substr( $fixture_date_tomorrow, 0, 7 );
	$_GET['tp-day'] = $fixture_date_tomorrow;
	ob_start();
	dzn_theme_render_teacher_portal( 'classes', $model );
	$html = (string) ob_get_clean();
	unset( $_GET['tp-day'], $_GET['tp-month'] );
	$check( 'the classes screen renders its list', str_contains( $html, 'dzn-tp-class-list' ) );
	$check( 'the classes screen offers the post-intro outcome form', str_contains( $html, 'id="dzn-tp-post-intro"' ) && str_contains( $html, 'name="confirmation_uid" value="CONF-OUTCOME"' ) && str_contains( $html, 'name="outcome"' ) );
	$check( 'actionable today cards expose the reschedule form', str_contains( $html, 'dzn-tp-reschedule' ) && str_contains( $html, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule"' ) );
	$check( 'next-days classes are restored with their reschedule action', str_contains( $html, 'tp-classes-next' ) && str_contains( $html, '۷ روز آینده' ) && str_contains( $html, 'dzn-tp-class__reschedule' ) && str_contains( $html, 'action="https://example.invalid/wp-admin/admin-post.php?action=dzn_teacher_propose_reschedule"' ) );
	$check( 'reschedule form exposes the outside-availability confirmation', str_contains( $html, 'name="confirm_outside_availability"' ) );
	$intro_section = substr( $html, (int) strpos( $html, 'tp-classes-intro' ), 6000 );
	$check( 'the intro row shows the country, the Student time and a WhatsApp action', str_contains( $intro_section, 'استرالیا' ) && str_contains( $intro_section, 'به وقت هنرجو' ) && str_contains( $intro_section, 'https://wa.me/61400000000' ) );
	$check( 'the calendar replaces the removed future lists', str_contains( $html, 'tp-classes-intro' ) && str_contains( $html, 'tp-classes-today' ) && str_contains( $html, 'tp-classes-next' ) && str_contains( $html, 'tp-classes-calendar' ) && ! str_contains( $html, 'تقویم کلاس‌های آینده' ) && ! str_contains( $html, 'dzn-tp-calendar__item' ) );
	$check( 'the calendar renders its grid', str_contains( $html, 'dzn-tp-month__grid' ) );
	$check( 'the calendar links the selected day', str_contains( $html, 'tp-day=' . $fixture_date_tomorrow ) && str_contains( $html, 'id="tp-calendar-day"' ) );
	$check( 'the calendar renders one visible day and hides the other days', 1 === substr_count( $html, 'data-dzn-tp-filter-scope>' ) && str_contains( $html, 'id="tp-day-' . $fixture_date_tomorrow . '" data-dzn-tp-day="' . $fixture_date_tomorrow . '" data-dzn-tp-filter-scope>' ) && str_contains( $html, 'data-dzn-tp-filter-scope hidden>' ) );
	$check( 'the selected day keeps the student filter', str_contains( $html, 'data-dzn-tp-student-filter-select' ) );
	$check( 'student cards receive stable highlight classes', str_contains( $html, 'is-student-' ) && str_contains( $html, 'data-dzn-tp-student="Student TOMORROW"' ) );
	$check( 'no fabricated private note is rendered', ! str_contains( $html, 'یادداشت خصوصی در این نمای خواندنی' ) );
	$check( 'no private-note heading appears without a source', ! str_contains( $html, 'یادداشت خصوصی پیشین' ) );
	$check( 'the mobile tab bar is rendered for a ready teacher', str_contains( $html, 'id="dzn-tp-nav-mobile"' ) );
	$check( 'an in-progress intro renders its classroom re-entry action', ! $active_intro_starts_today || ( str_contains( $html, 'confirmation_uid=CONF-ACTIVE' ) && str_contains( $html, 'ورود به کلاس Google Meet' ) ) );
	$check( 'a today intro keeps its classroom re-entry action', ! $late_intro_starts_today || ( str_contains( $html, 'confirmation_uid=CONF-LATE' ) && str_contains( $html, 'ورود به کلاس Google Meet' ) ) );
	$teacherCss = (string) file_get_contents( ABSPATH . 'theme/assets/css/teacher-portal.css' );
	$check( 'intro management spans the full class card', str_contains( $teacherCss, '.dzn-tp-intro-actions {' ) && str_contains( $teacherCss, 'grid-column: 1 / -1;' ) && str_contains( $teacherCss, '.dzn-tp-intro-actions__body {' ) && str_contains( $teacherCss, 'grid-template-columns: repeat(2, minmax(0, 1fr));' ) );
	$check( 'teacher first tab ends with WhatsApp support', str_contains( (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/home.php' ), "'support'" ) && str_contains( (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/support.php' ), 'dzn_theme_whatsapp_link' ) );
	$check( 'teacher pending tasks query student absence reports', str_contains( (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' ), 'TeacherAbsenceAttentionReadService' ) );
	$check( 'teacher absence prompt explains the replacement conversation', str_contains( (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' ), 'زمان تازه را پیشنهاد دهید' ) || str_contains( (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' ), 'زمان جلسهٔ جبرانی را پیشنهاد دهید' ) );
	$check( 'teacher absence task exposes the reschedule form', str_contains( (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/attention.php' ), "'reschedule-form'" ) );
	$check( 'teacher pending tasks include rejected reschedule proposals', str_contains( (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' ), 'TeacherRescheduleAttentionReadService' ) && str_contains( (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' ), 'با هنرجو صحبت کنید و زمان تازه' ) );
	$check( 'three rejections escalate to the administrator queue', str_contains( (string) file_get_contents( ABSPATH . 'platform/src/Admin/Controller/AcademyOperationsController.php' ), 'Class time changes needing a decision' ) );
	$check( 'teacher shell greets the teacher by first name', str_contains( (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/shell.php' ), "'درود بر شما' . ( '' !== \$teacher_first_name" ) );

	$check( 'teacher can propose a reschedule for a class that starts within the hour', true === ( $classes_by_ref['REF-ACTIVE']['reschedule_available'] ?? false ) );
	$check( 'teacher can propose a reschedule for a future class', true === ( $classes_by_ref['REF-FUTURE']['reschedule_available'] ?? false ) );

	$homeModel = dzn_theme_platform_teacher_model( 'home' );
	ob_start();
	dzn_theme_render_teacher_portal( 'home', $homeModel );
	$homeHtml = (string) ob_get_clean();
	$check( 'today renders only the current local day', str_contains( $homeHtml, 'کلاس‌های امروز' ) && ! str_contains( $homeHtml, 'کلاس‌های آینده' ) );
	$check( 'today does not render the calendar or the future sections', ! str_contains( $homeHtml, 'tp-classes-calendar' ) && ! str_contains( $homeHtml, 'tp-classes-next' ) && ! str_contains( $homeHtml, 'tp-classes-intro' ) && ! str_contains( $homeHtml, '۷ روز آینده' ) );

	$financeModel = dzn_theme_platform_teacher_model( 'finance' );
	ob_start();
	dzn_theme_render_teacher_portal( 'finance', $financeModel );
	$financeHtml = (string) ob_get_clean();
	$financeTemplate = (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/finance.php' );
	$check( 'finance renders its operational snapshot and statements together', str_contains( $financeHtml, 'وضعیت این ماه' ) && str_contains( $financeHtml, 'صورت‌حساب‌ها' ) && str_contains( $financeTemplate, 'هنرجویان فعال' ) && str_contains( $financeTemplate, 'ساعت تدریس این ماه' ) && str_contains( $financeTemplate, 'ترم‌های نزدیک به پایان' ) );
	$check( 'finance explains a refused snapshot instead of guessing', str_contains( $financeHtml, 'نمای کاری این ماه در دسترس نیست' ) );
	$financeSummarySource = (string) file_get_contents( ABSPATH . 'platform/src/Core/Application/Finance/Read/TeacherFinanceSummaryReadService.php' );
	$check( 'finance summary reads active students, monthly minutes, ending terms and pending reschedules from the Platform', str_contains( $financeSummarySource, 'active_students' ) && str_contains( $financeSummarySource, 'minutes_month' ) && str_contains( $financeSummarySource, 'ending_terms' ) && str_contains( $financeSummarySource, 'pending_reschedules' ) );
	$rescheduleService = (string) file_get_contents( ABSPATH . 'platform/src/Core/Application/LessonRescheduleService.php' );
	$check( 'reschedule no longer hides proposals behind a notice window', ! str_contains( $rescheduleService, 'MIN_NOTICE_MINUTES' ) && ! str_contains( $rescheduleService, 'reschedule_notice_too_short' ) );

	$attendanceSummary = (string) file_get_contents( ABSPATH . 'platform/src/Integrations/GoogleWorkspace/MeetAttendanceSummaryService.php' );
	$attendanceEvidence = (string) file_get_contents( ABSPATH . 'platform/src/Integrations/GoogleWorkspace/IntroAttendanceEvidenceService.php' );
	$classesTemplate = (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/classes.php' );
	$bridgeSource = (string) file_get_contents( ABSPATH . 'theme/inc/platform-bridge.php' );
	$classRowTemplate = (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/class-row.php' );
	$check( 'the class card shows recorded attendance evidence', str_contains( $classRowTemplate, 'data-dzn-attendance-evidence' ) && str_contains( $bridgeSource, "'attendance_evidence' =>" ) );
	$check( 'attendance evidence states the presence minutes against the locked threshold', str_contains( $attendanceSummary, 'assessmentForSessionsByConference' ) && str_contains( $attendanceEvidence, 'CanonicalAttendanceRule::presence' ) && str_contains( $attendanceEvidence, "function assessmentForSessionsByConference(" ) && str_contains( $attendanceSummary, "'threshold_minutes'" ) && str_contains( $attendanceSummary, "'participants_below_two'" ) );
	$check( 'attendance evidence is read-only, role-mapped and owner-scoped', str_contains( $attendanceSummary, 'participantSessionsForClassroom' ) && str_contains( $attendanceSummary, 'mappingsForAccount' ) && str_contains( $attendanceSummary, "!==\$viewerId)return \$empty;" ) && ! str_contains( $attendanceSummary, 'insert' ) && ! str_contains( $attendanceSummary, 'update' ) );

	$routes = (string) file_get_contents( ABSPATH . 'theme/inc/routes.php' );
	$check( 'classes is an allowlisted teacher screen', str_contains( $routes, "array( 'home', 'classes', 'finance', 'settings', 'onboarding', 'induction' )" ) );
	$finance = (string) file_get_contents( ABSPATH . 'theme/template-parts/teacher-portal/finance.php' );
	$check( 'withdrawn statements map to a known label', str_contains( $finance, "'withdrawn' =>" ) && ! str_contains( $finance, "'void'" ) );

	if ( $failures ) {
		throw new RuntimeException( 'Teacher classes contract failed: ' . implode( '; ', $failures ) );
	}
	echo "Teacher classes contract passed\n";
}
