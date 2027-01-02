<?php
/** Teacher Portal presentation boundary. @package DelnavazanTheme */
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/nonce.php';
require_once __DIR__ . '/brand.php';

function dzn_theme_teacher_portal_templates() {
	return array( 'page-templates/teacher-portal-home.php', 'page-templates/teacher-portal-account.php', 'page-templates/teacher-portal-onboarding.php', 'page-templates/teacher-portal-preview.php' );
}
function dzn_theme_is_teacher_portal_template() {
	if ( dzn_theme_is_route( 'teacher-portal' ) ) {
		return true;
	}
	foreach ( dzn_theme_teacher_portal_templates() as $template ) { if ( is_page_template( $template ) ) { return true; } }
	return false;
}
function dzn_theme_enqueue_teacher_portal_assets() {
	if ( ! dzn_theme_is_teacher_portal_template() ) { return; }
	$css = get_theme_file_path( 'assets/css/teacher-portal.css' );
	$js  = get_theme_file_path( 'assets/js/teacher-portal.js' );
	wp_enqueue_style( 'delnavazan-teacher-portal', get_theme_file_uri( 'assets/css/teacher-portal.css' ), array( 'delnavazan-theme' ), file_exists( $css ) ? (string) filemtime( $css ) : wp_get_theme()->get( 'Version' ) );
	wp_enqueue_script( 'delnavazan-teacher-portal', get_theme_file_uri( 'assets/js/teacher-portal.js' ), array(), file_exists( $js ) ? (string) filemtime( $js ) : wp_get_theme()->get( 'Version' ), array( 'strategy' => 'defer', 'in_footer' => true ) );
	$planner_css = get_theme_file_path( 'assets/css/availability-planner.css' );
	$planner_js  = get_theme_file_path( 'assets/js/availability-planner.js' );
	wp_enqueue_style( 'delnavazan-availability-planner', get_theme_file_uri( 'assets/css/availability-planner.css' ), array( 'delnavazan-teacher-portal' ), file_exists( $planner_css ) ? (string) filemtime( $planner_css ) : wp_get_theme()->get( 'Version' ) );
	wp_enqueue_script( 'delnavazan-availability-planner', get_theme_file_uri( 'assets/js/availability-planner.js' ), array(), file_exists( $planner_js ) ? (string) filemtime( $planner_js ) : wp_get_theme()->get( 'Version' ), array( 'strategy' => 'defer', 'in_footer' => true ) );
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_enqueue_teacher_portal_assets', 20 );

function dzn_theme_teacher_portal_view_model( $screen ) {
	$allowed = array( 'home', 'classes', 'finance', 'settings', 'onboarding', 'induction' );
	$followups_authority = '\\Delnavazan\\Platform\\Core\\Application\\OwnerFollowupAuthority';
	if ( class_exists( $followups_authority ) && $followups_authority::isOperator() ) { $allowed[] = 'followups'; }
	$screen = in_array( $screen, $allowed, true ) ? $screen : 'classes';
	$model = apply_filters( 'dzn_theme_teacher_portal_view_model', null, $screen, get_queried_object_id() );
	if ( is_array( $model ) && false === ( $model['available'] ?? null ) && $screen === ( $model['screen'] ?? null ) && in_array( $model['state'] ?? null, array( 'not_linked', 'onboarding_required', 'signed_out', 'error' ), true ) ) {
		return $model;
	}
	return dzn_theme_teacher_portal_validate_model( $model, $screen ) ? $model : array( 'available' => false, 'state' => 'error', 'screen' => $screen );
}
/** Validate only the display contract; this establishes no domain truth. */
function dzn_theme_teacher_portal_validate_model( $model, $screen ) {
	if ( ! is_array( $model ) || true !== ( $model['available'] ?? false ) || $screen !== ( $model['screen'] ?? null ) ) { return false; }
	if ( ! dzn_theme_teacher_portal_teacher_valid( $model['teacher'] ?? null ) || ! dzn_theme_teacher_portal_navigation_valid( $model['navigation'] ?? null, $screen ) ) { return false; }
	if ( 'home' === $screen ) {
		// A malformed optional class or calendar row must not disable the whole home screen.
		// The templates render such rows as an explicit, action-less failure while healthy rows
		// remain usable. Core teacher identity and navigation above stay mandatory.
		return is_array( $model['attention'] ?? null ) && is_array( $model['classes'] ?? null ) && is_array( $model['calendar'] ?? null );
	}
	if ( 'followups' === $screen ) { return is_array( $model['owner_followups'] ?? null ); }
	if ( 'finance' === $screen ) { return in_array( $model['finance_state'] ?? null, array( 'available', 'empty', 'unavailable' ), true ) && is_array( $model['statements'] ?? null ); }
	if ( 'classes' === $screen ) { return is_array( $model['classes'] ?? null ) && is_array( $model['calendar'] ?? null ); }
	if ( 'settings' === $screen ) {
		return dzn_theme_teacher_portal_profile_valid( $model['profile'] ?? null )
			&& ( false === ( $model['availability_available'] ?? true ) || dzn_theme_teacher_portal_availability_valid( $model['availability'] ?? null, $model['exceptions'] ?? null ) )
			&& dzn_theme_teacher_portal_statistics_valid( $model['statistics'] ?? null )
			&& in_array( $model['google_state'] ?? null, array( 'managed_centrally', 'not_connected', 'connected', 'needs_attention', 'unavailable' ), true )
			&& in_array( $model['payment_state'] ?? null, array( 'pending_verification', 'confirmed', 'paid', 'unavailable' ), true );
	}
	if ( 'induction' === $screen ) {
		$induction = $model['induction'] ?? null;
		if ( ! is_array( $induction ) || ! is_array( $induction['modules'] ?? null ) || ! $induction['modules'] ) { return false; }
		if ( ! is_int( $induction['completed_count'] ?? null ) || ! is_int( $induction['total_count'] ?? null ) || $induction['total_count'] < 1 || $induction['completed_count'] < 0 || $induction['completed_count'] > $induction['total_count'] ) { return false; }
		if ( ! in_array( $induction['state'] ?? null, array( 'not_started', 'in_progress', 'completed' ), true ) ) { return false; }
		foreach ( $induction['modules'] as $step ) {
			if ( ! is_array( $step ) || ! dzn_theme_teacher_portal_text( $step['id'] ?? null ) || ! dzn_theme_teacher_portal_text( $step['title'] ?? null ) || ! dzn_theme_teacher_portal_text( $step['description'] ?? null ) || ! dzn_theme_teacher_portal_text( $step['student_side'] ?? null ) || ! is_int( $step['order'] ?? null ) ) { return false; }
		}
		return dzn_theme_teacher_portal_text( $model['induction_hub_url'] ?? null )
			&& dzn_theme_teacher_portal_text( $model['induction_continue_url'] ?? null );
	}
	if ( 'onboarding' !== $screen || ! is_int( $model['current_step'] ?? null ) || $model['current_step'] < 1 || $model['current_step'] > 5 ) { return false; }
	$onboarding = $model['onboarding'] ?? null; $actions = $model['actions'] ?? null;
	return is_array( $onboarding ) && is_array( $actions ) && is_array( $onboarding['profile'] ?? null ) && is_array( $onboarding['availability_rules'] ?? null )
		&& in_array( $onboarding['state'] ?? null, array( 'linked_pending', 'in_progress', 'pending_review', 'returned', 'rejected', 'active', 'offboarded' ), true )
		&& in_array( $onboarding['readiness_state'] ?? null, array( 'not_ready', 'ready' ), true )
		&& in_array( $model['google_state'] ?? null, array( 'managed_centrally', 'not_connected', 'connected', 'needs_attention', 'unavailable' ), true )
		&& is_bool( $onboarding['can_edit'] ?? null ) && is_bool( $onboarding['can_submit'] ?? null )
		&& ! array_filter( array( 'profile', 'availability_profile', 'availability_rule', 'instruments', 'submit' ), static fn( $key ) => ! dzn_theme_teacher_portal_text( $actions[ $key ] ?? null ) );
}
function dzn_theme_teacher_portal_text( $value ) { return is_string( $value ) && '' !== trim( $value ); }
function dzn_theme_teacher_portal_teacher_valid( $teacher ) {
	return is_array( $teacher ) && dzn_theme_teacher_portal_text( $teacher['first_name'] ?? null ) && dzn_theme_teacher_portal_text( $teacher['full_name'] ?? null );
}
function dzn_theme_teacher_portal_navigation_valid( $navigation, $screen ) {
	// The Today destination is retired from the product navigation. A four-item model with a
	// legacy `home` entry is still accepted for older bookmarks and the induction preview.
	if ( ! is_array( $navigation ) || ! in_array( count( $navigation ), array( 3, 4 ), true ) ) { return false; }
	$current = 0;
	$seen = array();
	$allowed = array( 'classes', 'finance', 'settings', 'home', 'followups' );
	foreach ( $navigation as $item ) {
		if ( ! is_array( $item ) ) { return false; }
		$item_screen = $item['screen'] ?? null;
		if ( ! in_array( $item_screen, $allowed, true ) || isset( $seen[ $item_screen ] ) || ! dzn_theme_teacher_portal_text( $item['label'] ?? null ) || ! dzn_theme_teacher_portal_text( $item['url'] ?? null ) || ! is_bool( $item['current'] ?? null ) ) { return false; }
		$seen[ $item_screen ] = true;
		if ( $item['current'] ) { ++$current; if ( $item_screen !== $screen ) { return false; } }
	}
	if ( array_diff( array( 'classes', 'finance', 'settings' ), array_keys( $seen ) ) ) { return false; }
	return 0 === $current || ( 1 === $current && count( $seen ) === count( $navigation ) );
}
function dzn_theme_teacher_portal_profile_valid( $profile ) {
	if ( ! is_array( $profile ) ) { return false; }
	foreach ( array( 'name', 'email', 'timezone', 'timezone_label' ) as $field ) { if ( ! dzn_theme_teacher_portal_text( $profile[ $field ] ?? null ) ) { return false; } }
	return in_array( $profile['calendar'] ?? null, array( 'auto', 'gregorian', 'persian' ), true )
		&& in_array( $profile['timezone'], timezone_identifiers_list(), true );
}
function dzn_theme_teacher_portal_availability_valid( $availability, $exceptions ) {
	if ( ! is_array( $availability ) || ! $availability || ! is_array( $exceptions ) ) { return false; }
	foreach ( $availability as $day ) {
		if ( ! is_array( $day ) || ! dzn_theme_teacher_portal_text( $day['day'] ?? null ) || ! is_array( $day['blocks'] ?? null ) || ! $day['blocks'] || ! is_string( $day['booked'] ?? null ) ) { return false; }
		foreach ( $day['blocks'] as $block ) { if ( ! dzn_theme_teacher_portal_text( $block ) ) { return false; } }
	}
	foreach ( $exceptions as $exception ) { if ( ! dzn_theme_teacher_portal_text( $exception ) ) { return false; } }
	return true;
}
function dzn_theme_teacher_portal_statistics_valid( $statistics ) {
	if ( ! is_array( $statistics ) ) { return false; }
	foreach ( array( 'active_students', 'lessons_month', 'hours_month', 'upcoming', 'year_total' ) as $field ) { if ( ! dzn_theme_teacher_portal_text( $statistics[ $field ] ?? null ) ) { return false; } }
	return true;
}
function dzn_theme_teacher_portal_attention_valid( $item ) {
	$states = array( 'intro_request', 'intro_open_request', 'booking_provisioning', 'student_absence', 'reschedule_declined', 'reschedule_pending', 'teacher_disruption', 'replacement', 'paid_term_review', 'flexible_term_dates', 'google_problem', 'availability_conflict', 'admin_request' );
	if ( ! is_array( $item ) || ! in_array( $item['state'] ?? null, $states, true ) ) { return false; }
	foreach ( array( 'ref', 'title', 'context', 'message', 'due', 'primary' ) as $field ) { if ( ! dzn_theme_teacher_portal_text( $item[ $field ] ?? null ) ) { return false; } }
	if ( true !== ( $item['action_available'] ?? false ) ) { return false; }
	$markers = array( 'replacement' => 'authorized_replacement', 'paid_term_review' => 'schedule_review_authorized', 'flexible_term_dates' => 'lesson_entitlement_authorized' );
	return ! isset( $markers[ $item['state'] ] ) || true === ( $item[ $markers[ $item['state'] ] ] ?? false );
}
function dzn_theme_teacher_portal_class_valid( $item ) {
	$states = array( 'upcoming', 'starting_soon', 'in_progress', 'student_absence', 'replacement', 'intro', 'flexible', 'ended' );
	if ( ! is_array( $item ) || ! in_array( $item['state'] ?? null, $states, true ) ) { return false; }
	foreach ( array( 'ref', 'time', 'student', 'course', 'progress', 'status', 'student_summary', 'schedule_summary' ) as $field ) { if ( ! dzn_theme_teacher_portal_text( $item[ $field ] ?? null ) ) { return false; } }
	// Private notes are an optional display field: canonical lessons do not expose one.
	if ( isset( $item['previous_private_note'] ) && ! is_string( $item['previous_private_note'] ) ) { return false; }
	return is_bool( $item['start_available'] ?? null ) && is_bool( $item['details_available'] ?? null );
}
function dzn_theme_teacher_portal_calendar_valid( $item ) {
	return is_array( $item ) && in_array( $item['state'] ?? null, array( 'regular', 'intro', 'replacement', 'student_absence', 'flexible' ), true )
		&& dzn_theme_teacher_portal_text( $item['day'] ?? null ) && dzn_theme_teacher_portal_text( $item['time'] ?? null ) && dzn_theme_teacher_portal_text( $item['label'] ?? null );
}
function dzn_theme_teacher_portal_preview_allowed() {
	return 'production' !== wp_get_environment_type() && is_user_logged_in() && current_user_can( 'edit_theme_options' );
}
function dzn_theme_teacher_portal_demo_model( $screen, $url ) {
	$nav = array(
		array( 'screen' => 'classes', 'label' => 'کلاس‌ها', 'url' => add_query_arg( 'teacher-view', 'classes', $url ), 'current' => 'classes' === $screen ),
		array( 'screen' => 'finance', 'label' => 'مالی', 'url' => add_query_arg( 'teacher-view', 'finance', $url ), 'current' => 'finance' === $screen ),
		array( 'screen' => 'settings', 'label' => 'تنظیمات', 'url' => add_query_arg( 'teacher-view', 'settings', $url ), 'current' => 'settings' === $screen ),
	);
	$base = array( 'available' => true, 'screen' => $screen, 'is_demo' => true, 'teacher' => array( 'first_name' => 'سارا', 'full_name' => 'سارا نمونه' ), 'teacher_timezone' => 'Asia/Tehran', 'navigation' => $nav );
	if ( 'settings' === $screen ) {
		return array_merge( $base, array(
			'profile' => array( 'name' => 'سارا نمونه', 'email' => 'teacher@example.invalid', 'mobile' => '+00 000 000 000', 'timezone' => 'Asia/Tehran', 'timezone_label' => 'زمان تهران', 'calendar' => 'persian' ),
			'google_state' => 'managed_centrally',
			'availability' => array(
				array( 'day' => 'شنبه', 'blocks' => array( '۱۶:۰۰–۱۸:۰۰', '۱۹:۰۰–۲۱:۰۰' ), 'booked' => '۱۸:۳۰–۱۹:۱۵' ),
				array( 'day' => 'دوشنبه', 'blocks' => array( '۱۷:۰۰–۲۱:۰۰' ), 'booked' => '۱۹:۰۰–۱۹:۴۵' ),
				array( 'day' => 'چهارشنبه', 'blocks' => array( '۱۵:۰۰–۱۸:۰۰' ), 'booked' => '' ),
			),
			'exceptions' => array( '۲ مهر — در دسترس نیست', '۱۲ مهر — ۱۸:۰۰ تا ۲۱:۰۰' ),
			'payment_state' => 'pending_verification',
			'statistics' => array( 'active_students' => '۸', 'lessons_month' => '۲۶', 'hours_month' => '۱۹٫۵', 'upcoming' => '۱۲', 'year_total' => '۱۹۴' ),
		) );
	}
	if ( 'finance' === $screen ) { return array_merge( $base, array( 'finance_state' => 'unavailable', 'statements' => array() ) ); }
	if ( 'onboarding' === $screen ) { return array_merge( $base, array( 'current_step' => 4 ) ); }
	$attention = array(
		array( 'ref'=>'ATT-01','action_available'=>true,'state' => 'intro_request', 'title' => 'درخواست تازهٔ کلاس آشنایی', 'context' => 'نیلا · سه‌تار', 'message' => 'شنبه ۲۸ شهریور، ۱۸:۳۰ زمان شما · ۱۱:۰۰ زمان هنرجو', 'due' => 'پاسخ تا ۱۸ ساعت دیگر', 'primary' => 'بررسی درخواست', 'secondary' => 'زمان‌های جایگزین' ),
		array( 'ref'=>'ATT-02','action_available'=>true,'state' => 'student_absence', 'title' => 'هنرجو غیبت را اطلاع داده', 'context' => 'آرین · پیانو · امروز ۱۷:۰۰', 'message' => 'این اطلاع به‌تنهایی وضعیت حضور یا جایگزینی را تعیین نمی‌کند.', 'due' => 'اطلاع تازه', 'primary' => 'تأیید مشاهده' ),
		array( 'ref'=>'ATT-03','action_available'=>true,'state' => 'teacher_disruption', 'title' => 'نمی‌توانید در کلاس حاضر شوید؟', 'context' => 'مهسا · سنتور · فردا ۱۹:۰۰', 'message' => 'مشکل را گزارش کنید؛ این پیش‌نمایش کلاس را لغو نمی‌کند.', 'due' => 'پیش از شروع کلاس', 'primary' => 'گزارش مشکل' ),
		array( 'ref'=>'ATT-04','action_available'=>true,'authorized_replacement'=>true,'state' => 'replacement', 'title' => 'جلسهٔ جبرانی مجاز نیاز به زمان دارد', 'context' => 'کیان · تار', 'message' => 'مجوز جایگزینی از مدل نمایشی دریافت شده؛ پوسته آن را ایجاد نمی‌کند.', 'due' => 'تا ۵ مهر', 'primary' => 'انتخاب زمان' ),
		array( 'ref'=>'ATT-05','action_available'=>true,'schedule_review_authorized'=>true,'state' => 'paid_term_review', 'title' => 'برنامهٔ ترم پرداخت‌شده آمادهٔ بازبینی است', 'context' => 'رها · کمانچه · ۱۲ جلسه', 'message' => 'بازبینی ایمنی برنامه است، نه پذیرش دوبارهٔ هنرجو.', 'due' => 'شروع: ۳ مهر', 'primary' => 'برنامه درست است', 'secondary' => 'اصلاح برنامه' ),
		array( 'ref'=>'ATT-06','action_available'=>true,'lesson_entitlement_authorized'=>true,'state' => 'flexible_term_dates', 'title' => '۱۲ جلسه مجاز؛ تاریخ‌ها هنوز تعیین نشده‌اند', 'context' => 'سام · تنبک', 'message' => 'جلسه‌های ترم انعطاف‌پذیر به هماهنگی تاریخ نیاز دارند.', 'due' => 'پیش از شروع ترم', 'primary' => 'چیدن تاریخ‌ها' ),
		array( 'ref'=>'ATT-07','action_available'=>true,'state' => 'google_problem', 'title' => 'اتصال Google نیاز به توجه دارد', 'context' => 'حساب نمایشی', 'message' => 'هیچ اتصال واقعی در این پیش‌نمایش انجام نمی‌شود.', 'due' => 'مشکل فنی', 'primary' => 'مشاهدهٔ راهنما' ),
		array( 'ref'=>'ATT-08','action_available'=>true,'state' => 'availability_conflict', 'title' => 'تداخل با زمان در دسترس', 'context' => 'پنجشنبه ۱۸:۰۰', 'message' => 'یک کلاس نمایشی خارج از بازهٔ ترجیحی دیده می‌شود.', 'due' => 'بررسی تا فردا', 'primary' => 'بررسی تداخل' ),
		array( 'ref'=>'ATT-09','action_available'=>true,'state' => 'admin_request', 'title' => 'درخواست مدیر آموزشگاه', 'context' => 'تکمیل اطلاعات حساب', 'message' => 'منطقهٔ زمانی خود را بازبینی کنید.', 'due' => 'تا ۲ مهر', 'primary' => 'باز کردن حساب' ),
	);
	$demo_today = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
	$demo_tomorrow = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', strtotime( '+1 day' ) ) : gmdate( 'Y-m-d', strtotime( '+1 day' ) );
	$classes = array(
		array( 'ref'=>'CLS-01','start_available'=>true,'details_available'=>true,'student_summary'=>'هنرجوی ترم نخست','schedule_summary'=>'امروز ۱۰:۰۰، زمان تهران','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'upcoming', 'time' => '۱۰:۰۰', 'date' => 'امروز', 'local_date' => $demo_today, 'is_intro' => false, 'student' => 'هلیا', 'course' => 'سه‌تار', 'progress' => 'ترم ۱ · جلسهٔ ۲/۱۲', 'status' => 'پیش رو' ),
		array( 'ref'=>'CLS-02','start_available'=>true,'details_available'=>true,'student_summary'=>'خلاصهٔ هنرجوی نمایشی','schedule_summary'=>'زمان قطعی نمایشی در منطقهٔ زمانی مدرس','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'starting_soon', 'time' => '۱۱:۳۰', 'date' => 'امروز', 'local_date' => $demo_today, 'is_intro' => false, 'student' => 'پارسا', 'course' => 'پیانو', 'progress' => 'ترم ۲ · جلسهٔ ۷/۱۲', 'status' => 'به‌زودی شروع می‌شود' ),
		array( 'ref'=>'CLS-03','start_available'=>false,'details_available'=>true,'student_summary'=>'خلاصهٔ هنرجوی نمایشی','schedule_summary'=>'زمان قطعی نمایشی در منطقهٔ زمانی مدرس','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'student_absence', 'time' => '۱۴:۰۰', 'date' => 'امروز', 'local_date' => $demo_today, 'is_intro' => false, 'student' => 'مهتاب', 'course' => 'سنتور', 'progress' => 'ترم ۱ · جلسهٔ ۵/۱۲', 'status' => 'غیبت اطلاع داده شده' ),
		array( 'ref'=>'CLS-04','start_available'=>true,'details_available'=>true,'student_summary'=>'خلاصهٔ هنرجوی نمایشی','schedule_summary'=>'زمان قطعی نمایشی در منطقهٔ زمانی مدرس','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'replacement', 'time' => '۱۶:۳۰', 'date' => 'فردا', 'local_date' => $demo_tomorrow, 'is_intro' => false, 'student' => 'نوید', 'course' => 'تار', 'progress' => 'جلسهٔ جبرانی مجاز', 'status' => 'جایگزین' ),
		array( 'ref'=>'CLS-05','start_available'=>true,'details_available'=>true,'student_summary'=>'خلاصهٔ هنرجوی نمایشی','schedule_summary'=>'زمان قطعی نمایشی در منطقهٔ زمانی مدرس','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'intro', 'time' => '۱۸:۰۰', 'date' => 'دوشنبه', 'local_date' => $demo_tomorrow, 'is_intro' => true, 'student' => 'ساغر', 'course' => 'کمانچه', 'progress' => 'کلاس آشنایی', 'status' => 'آشنایی' ),
		array( 'ref'=>'CLS-06','start_available'=>true,'details_available'=>true,'student_summary'=>'خلاصهٔ هنرجوی نمایشی','schedule_summary'=>'زمان قطعی نمایشی در منطقهٔ زمانی مدرس','previous_private_note'=>'تمرکز روی ریتم آرام','state' => 'flexible', 'time' => '۲۰:۰۰', 'date' => 'سه‌شنبه', 'local_date' => $demo_tomorrow, 'is_intro' => false, 'student' => 'آوا', 'course' => 'دف', 'progress' => 'ترم انعطاف‌پذیر', 'status' => 'زمان هماهنگ‌شده' ),
	);
	return array_merge( $base, array(
		'announcement' => dzn_theme_configuration_announcement( 'teacher' ) ?? array( 'state' => 'technical', 'title' => 'یادآوری فنی', 'message' => 'پیش از نخستین کلاس، صدا و تنظیمات موسیقی را بررسی کنید.' ),
		'attention' => $attention, 'classes' => $classes,
		'intro_classes' => array( $classes[4] ), 'today_classes' => array( $classes[0], $classes[1], $classes[2] ), 'next_classes' => array( $classes[3], $classes[5] ),
		'calendar' => array( array( 'day' => 'فردا', 'time' => '۱۷:۰۰', 'label' => 'کلاس معمول · سه‌تار', 'state' => 'regular' ), array( 'day' => 'دوشنبه', 'time' => '۱۸:۳۰', 'label' => 'کلاس آشنایی · پیانو', 'state' => 'intro' ), array( 'day' => 'سه‌شنبه', 'time' => '۲۰:۰۰', 'label' => 'جلسهٔ جبرانی · تار', 'state' => 'replacement' ), array( 'day' => 'چهارشنبه', 'time' => '۱۶:۰۰', 'label' => 'غیبت اطلاع‌داده‌شده · سنتور', 'state' => 'student_absence' ) ),
	) );
}
function dzn_theme_render_teacher_portal( $screen, array $model ) { dzn_theme_teacher_portal_context( $model ); get_template_part( 'template-parts/teacher-portal/shell', null, array( 'screen' => $screen, 'model' => $model ) ); }
function dzn_theme_teacher_portal_component( $component, array $args = array() ) { get_template_part( 'template-parts/teacher-portal/' . sanitize_key( $component ), null, $args ); }

/**
 * Presentation context shared with template parts without widening their view-model arguments.
 * Demo-only controls may render only outside production, so a mislabelled model cannot show fake actions to a real teacher.
 */
function dzn_theme_teacher_portal_context( $model = null ) {
	static $context = array( 'demo' => false, 'settings_url' => '' );
	if ( is_array( $model ) ) {
		$settings = '';
		foreach ( (array) ( $model['navigation'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'settings' === ( $item['screen'] ?? null ) && is_string( $item['url'] ?? null ) ) { $settings = $item['url']; }
		}
		$context = array( 'demo' => ! empty( $model['is_demo'] ) && 'production' !== wp_get_environment_type(), 'settings_url' => $settings );
	}
	return $context;
}
/** Exact outcome messages issued by TeacherBookingResponseController; anything else in the query string is never echoed. */
function dzn_theme_teacher_portal_response_notice_allowlist() {
	return array(
		'کلاس تأیید شد و جزئیات برای هنرجو در صف ارسال قرار گرفت.',
		'درخواست رد شد و اطلاع‌رسانی هنرجو در صف قرار گرفت.',
		'ساخت کلاس Google Meet کامل نشد؛ درخواست برای تلاش دوباره باز شد.',
		'پذیرش ثبت شد اما ساخت کلاس Google Meet کامل نشد. مورد برای بررسی مدیر ثبت شد و با رفع علت، بدون پذیرش دوباره قابل بازیابی است.',
		'پذیرش ثبت شد. ساخت تقویم و کلاس Google Meet در صف تلاش مجدد است؛ وضعیت در پرتال مدرس به‌روز می‌شود.',
		'پذیرش ثبت شد؛ کلاس تا ساخته‌شدن تقویم و پیوند Meet تأیید نمی‌شود.',
		'پذیرش ثبت شد. این کلاس آشنایی پرداختی است؛ رویداد تقویم و پیوند Meet پس از پرداخت موفق هنرجو ساخته می‌شود.',
		'ساخت کلاس با حساب سازمانی دلنوازان ممکن نشد؛ لطفاً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.',
		'پاسخ شما ثبت شد؛ درخواست به مدرس بعدی یا هماهنگی آکادمی ارجاع شد.',
		'ساخت تقویم کامل نشد؛ درخواست برای پیگیری به هماهنگی آکادمی ارجاع شد.',
		'این زمان با کلاس یا درخواست دیگری از این هنرجو تداخل دارد؛ درخواست پذیرفته نشد.',
		'مهلت ۲۴ ساعتهٔ پاسخ به پایان رسیده است. این درخواست برای ارجاع به مدرس در دسترس بعدی در اختیار آموزشگاه است.',
		'پاسخ ثبت نشد یا درخواست دیگر در انتظار پاسخ نیست.',
		'برای رد درخواست، دلیل را انتخاب کنید.',
		'برای گزینهٔ «دلیل دیگر»، توضیح دلیل را بنویسید.',
		'این فرصت برای شما رد شد و برای مدرسان دیگر باقی می‌ماند.',
		'این فرصت دیگر در دسترس نیست؛ ممکن است مدرس دیگری آن را پذیرفته باشد.',
		'این درخواست برای سازی نیست که تدریس آن را در حساب شما تأیید شده است.',
		'مهلت پاسخ به پایان رسیده است. این درخواست دیگر برای شما قابل پذیرش نیست.',
		'پاسخ ثبت نشد یا فرصت دیگر در دسترس نیست.',
		'مهلت پاسخ به پایان رسیده است. این درخواست دیگر برای شما قابل پذیرش یا رد نیست و برای ارجاع به مدرس در دسترس بعدی در اختیار آموزشگاه است.',
		'درخواست تغییر زمان ثبت شد و در بخش «درخواست تغییر زمان کلاس» در پرتال هنرجو نمایش داده می‌شود.',
		'این درخواست پیش‌تر پذیرفته شده و زمان کلاس تغییر کرده است؛ نیازی به ارسال دوباره نیست.',
		'مهلت پاسخ هنرجو به این پیشنهاد به پایان رسیده است و دیگر در پرتال او نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.',
		'این درخواست دیگر در انتظار پاسخ هنرجو نیست و در پرتال هنرجو نمایش داده نمی‌شود؛ برای این کلاس زمان تازه‌ای پیشنهاد دهید.',
		'زمان انتخاب‌شده با کلاس دیگری از شما تداخل دارد.',
		'مهلت پرداخت این هنرجو گذشته است؛ این جایگاه آزاد شده و نیازی به پاسخ نیست.',
		'این زمان پیش از نهایی‌شدن پرداخت توسط رزرو دیگری گرفته شد؛ پرداخت هنرجو به‌عنوان اعتبار نگه داشته شده و آموزشگاه برای زمان تازه هماهنگی می‌کند.',
		'زمان انتخاب‌شده با کلاس دیگری از هنرجو تداخل دارد.',
		'برای تغییر زمان، دست‌کم یک ساعت پیش از شروع کلاس اقدام کنید.',
		'زمان جدید باید در آینده باشد.',
		'این زمان خارج از زمان‌های در دسترس شماست. زمان دیگری انتخاب کنید.',
		'زمان انتخاب‌شده خارج از ساعات در دسترس شماست. اگر می‌خواهید این زمان به‌صورت استثنایی ثبت شود، گزینهٔ «تأیید زمان خارج از ساعات در دسترس» را انتخاب کنید و دوباره بفرستید.',
		'این زمان با یک روز تعطیل یا محدودیت دیگری در ساعات در دسترس شما تداخل دارد و به‌صورت استثنایی قابل ثبت نیست. ابتدا محدودیت را از تنظیمات بردارید یا زمان دیگری انتخاب کنید.',
		'این کلاس در حال برگزاری است و زمان آن قابل تغییر نیست.',
		'این جلسه قابل تغییر زمان یا ثبت جلسهٔ جبرانی نیست.',
		'این کلاس دیگر قابل تغییر زمان نیست.',
		'زمان کلاس هم‌زمان تغییر کرده است. صفحه را تازه کنید و دوباره تلاش کنید.',
		'این زمان در حال هماهنگی با پاسخ دیگری است. چند لحظه بعد دوباره تلاش کنید؛ پاسخ شما ثبت نشده است.',
		'این درخواست در حال هماهنگی با پاسخ دیگری است. چند لحظه بعد دوباره تلاش کنید؛ پذیرش شما ثبت نشده است.',
		'تغییر زمان برای این نوع کلاس از پرتال فعال نیست.',
		'برای این کلاس یک درخواست تغییر زمان در انتظار پاسخ هنرجو است.',
		'درخواست جلسهٔ جبرانی ثبت شد و در بخش «درخواست تغییر زمان کلاس» در پرتال هنرجو نمایش داده می‌شود.',
		'جلسهٔ جبرانی پذیرفته شد و زمان آن قطعی شد.',
		'زمان جدید کلاس پذیرفته شد.',
		'پیشنهاد جلسهٔ جبرانی رد شد.',
		'پیشنهاد تغییر زمان رد شد.',
		'برای ثبت جلسهٔ جبرانی، نخست باید اطلاع غیبت هنرجو برای همین جلسه ثبت شده باشد.',
		'سهمیهٔ جلسات جبرانی این ترم تمام شده است؛ مورد برای بررسی مدیر ثبت شد.',
		'برای این جلسه پیش‌تر یک جلسهٔ جبرانی صادر شده است.',
		'زمان جلسهٔ جبرانی این جلسه پیش‌تر تأیید شده است.',
		'بر اساس گزارش معتبر، این کلاس برگزار شده و جلسهٔ جبرانی برای آن مجاز نیست.',
		'این جلسه باید از مسیر جبران آموزشگاه بررسی شود؛ مورد برای مدیر ثبت شد.',
		'وضعیت حضور این جلسه قطعی یا مورد اعتراض است؛ مورد برای بررسی مدیر ثبت شد.',
		'برای این جلسه گزارش برگزاری ثبت شده و تغییر زمان آن مجاز نیست.',
		'سهمیهٔ جلسات جبرانی این ترم تمام شده است.',
		'این جلسه شرایط صدور جلسهٔ جبرانی را ندارد.',
		'برای این جلسه پیش‌تر جلسهٔ جبرانی ایجاد شده است.',
		'درخواست تغییر زمان ثبت نشد. زمان و سیاست‌های کلاس را بررسی کنید.',
		'بخش بعدی راهنما در پرتال مشخص شد.',
		'این بخش را قبلاً دیده‌اید. همان بخش در پرتال مشخص شده است.',
		'این بخش در راهنمای سریع وجود ندارد.',
		'ثبت پیشرفت انجام نشد. اگر حساب شما هنوز آماده نیست، ابتدا راه‌اندازی حساب را کامل کنید.',
	);
}
/** Outcome notices for the home screen: array of array( 'success'|'error', message ). Only allowlisted, server-issued text is rendered. */
function dzn_theme_teacher_portal_notices( $screen ) {
	$notices = array();
	if ( ! in_array( $screen, array( 'home', 'classes' ), true ) ) { return $notices; }
	$status = isset( $_GET['class_status'] ) ? sanitize_key( (string) wp_unslash( $_GET['class_status'] ) ) : '';
	$class_messages = array(
		'delivery_recorded'          => array( 'success', 'گزارش برگزاری کلاس ثبت شد و برای بررسی مدیر در دسترس است.' ),
		'delivery_issue_recorded'    => array( 'success', 'گزارش مشکل برگزاری کلاس ثبت شد.' ),
		'delivery_issue_unavailable' => array( 'error', 'ثبت گزارش برای این کلاس در حال حاضر امکان‌پذیر نیست.' ),
		'class_completed'            => array( 'success', 'کلاس به‌عنوان برگزارشده ثبت شد و از فهرست کلاس‌های امروز خارج شد.' ),
		'class_already_recorded'     => array( 'success', 'وضعیت این کلاس پیش‌تر ثبت شده است؛ نیازی به تأیید دوباره نیست.' ),
		'class_auto_recorded'        => array( 'success', 'حضور این کلاس پیش‌تر به‌صورت خودکار از شواهد Google Meet ثبت شده است؛ نیازی به تأیید دوباره نیست.' ),
		'completion_too_early'       => array( 'error', 'ثبت برگزاری پیش از پایان زمان برنامه‌ریزی‌شدهٔ کلاس امکان‌پذیر نیست.' ),
		'completion_not_allowed'     => array( 'error', 'این کلاس در وضعیت فعلی قابل تأیید نیست؛ ممکن است حضور آن قبلاً ثبت شده یا نیازمند بررسی مدیر باشد.' ),
		'completion_suspended_emergency' => array( 'error', 'این کلاس تحت تعلیق سراسری اضطراری آموزشگاه محافظت شده است؛ ثبت نتیجه موقتاً متوقف شده تا پس از بازگشایی یا مجوز استثنای مدرس دوباره بررسی شود.' ),
		'manual_window_expired'      => array( 'error', 'مهلت ثبت دستی این کلاس (۷ روز پس از پایان) گذشته است؛ برای اصلاح با پشتیبانی تماس بگیرید.' ),
		'attendance_settlement_in_progress' => array( 'error', 'شواهد خودکار حضور در حال نهایی‌شدن است؛ چند دقیقه بعد دوباره بررسی کنید.' ),
		'attendance_conflict_review_required' => array( 'error', 'شواهد حضور این کلاس متناقض یا نیازمند بررسی مدیر است؛ تأیید مدرس آن را بازنویسی نمی‌کند.' ),
		'completion_unavailable'     => array( 'error', 'تأیید برگزاری کلاس ثبت نشد. صفحه را تازه کنید و دوباره تلاش کنید.' ),
		'join_unavailable'           => array( 'error', 'پیوند امن Meet در دسترس نیست یا زمان ورود به کلاس نرسیده است. لطفاً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.' ),
		'classroom_preparing'        => array( 'error', 'کلاس هنوز آماده نشده است و برای آن پروندهٔ پشتیبانی ثبت شد. یک دقیقهٔ دیگر دوباره «ورود به کلاس» را بزنید؛ اگر باز نشد با پشتیبانی دلنوازان تماس بگیرید.' ),
		'cohost_blocked'             => array( 'error', 'دسترسی هم‌میزبان این کلاس تأیید نشده است؛ پیش از شروع کلاس با پشتیبانی دلنوازان تماس بگیرید تا دسترسی اصلاح شود.' ),
		'livekit_unavailable'        => array( 'error', 'کلاس Google Meet در این لحظه در دسترس نیست. زمان ورود یا وضعیت کلاس را بررسی کنید.' ),
		'meet_unavailable'           => array( 'error', 'گزینهٔ پشتیبان گوگل میت برای این جلسه در دسترس نیست. لطفاً زمان ورود را بررسی کنید یا با پشتیبانی دلنوازان تماس بگیرید.' ),
	);
	if ( isset( $class_messages[ $status ] ) ) { $notices[] = $class_messages[ $status ]; }
	if ( isset( $_GET['dzn_notice'] ) ) {
		$text = sanitize_text_field( (string) wp_unslash( $_GET['dzn_notice'] ) );
		if ( in_array( $text, dzn_theme_teacher_portal_response_notice_allowlist(), true ) ) {
			$notices[] = array( '1' === (string) wp_unslash( $_GET['dzn_error'] ?? '' ) ? 'error' : 'success', $text );
		}
	}
	return $notices;
}

/**
 * Presentation helpers for the Teacher month calendar.
 *
 * The grid is calendar-only arithmetic in the Teacher's local timezone; it never changes a
 * scheduled instant or claims an authority. Persian months use the dependency-free
 * platform converter when it is autoloaded, and degrade to the Gregorian grid otherwise.
 */
function dzn_theme_teacher_portal_calendar_zone( $timezone ) {
	$name = trim( (string) $timezone );
	if ( '' === $name && function_exists( 'wp_timezone_string' ) ) { $name = (string) wp_timezone_string(); }
	if ( '' === $name ) { $name = 'Asia/Tehran'; }
	try { return new DateTimeZone( $name ); } catch ( Throwable $e ) { return new DateTimeZone( 'UTC' ); }
}

/** Persian digits when the platform formatter is loaded; plain digits in isolated fixtures. */
function dzn_theme_teacher_portal_digits( $value ) {
	return function_exists( 'dzn_theme_platform_persian_digits' ) ? dzn_theme_platform_persian_digits( $value ) : (string) $value;
}

/** Localized month/day label with a dependency-free fallback for isolated renders. */
function dzn_theme_teacher_portal_format_day( DateTimeImmutable $instant, DateTimeZone $zone, $calendar, $locale, $kind ) {
	if ( function_exists( 'dzn_theme_platform_calendar_time' ) ) {
		return (string) dzn_theme_platform_calendar_time( $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ), $zone->getName(), (string) $calendar, (string) $locale, $kind );
	}
	return 'year_month' === $kind ? $instant->format( 'F Y' ) : $instant->format( 'l j F' );
}

function dzn_theme_teacher_portal_month_key_for_date( DateTimeImmutable $date, $calendar ) {
	$class = '\\Delnavazan\\Platform\\Core\\Support\\PersianCalendar';
	if ( 'persian' === $calendar && class_exists( $class ) ) {
		$jalali = $class::toJalali( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), (int) $date->format( 'j' ) );
		return sprintf( '%04d-%02d', $jalali[0], $jalali[1] );
	}
	return $date->format( 'Y-m' );
}

function dzn_theme_teacher_portal_current_month_key( $calendar, $timezone ) {
	return dzn_theme_teacher_portal_month_key_for_date( new DateTimeImmutable( 'now', dzn_theme_teacher_portal_calendar_zone( $timezone ) ), $calendar );
}

function dzn_theme_teacher_portal_shift_month_key( $key, $delta, $calendar ) {
	if ( ! preg_match( '/^(\d{4})-(\d{2})$/', (string) $key, $matches ) ) { return (string) $key; }
	$class = '\\Delnavazan\\Platform\\Core\\Support\\PersianCalendar';
	if ( 'persian' === $calendar && class_exists( $class ) ) {
		$year = (int) $matches[1];
		$month = (int) $matches[2] + (int) $delta;
		while ( $month > 12 ) { $month -= 12; $year++; }
		while ( $month < 1 ) { $month += 12; $year--; }
		return sprintf( '%04d-%02d', $year, $month );
	}
	$month = (int) $matches[2];
	if ( $month < 1 || $month > 12 ) { return (string) $key; }
	$first = DateTimeImmutable::createFromFormat( '!Y-m-d', sprintf( '%04d-%02d-01', (int) $matches[1], $month ), new DateTimeZone( 'UTC' ) );
	if ( ! $first ) { return (string) $key; }
	return $first->modify( ( $delta < 0 ? '-' : '+' ) . abs( (int) $delta ) . ' months' )->format( 'Y-m' );
}

/**
 * One month of the Teacher calendar: labelled cells with the day numbers of the selected
 * calendar (Persian or Gregorian) and a Gregorian `date` key for matching model rows.
 *
 * @return array{key:string,label:string,prev:string,next:string,cell_count:int,first_date:string,last_date:string,weekdays:array<int,string>,cells:array<int,array<string,mixed>|null>}
 */
function dzn_theme_teacher_portal_month_grid( $month_key, $calendar, $timezone, $locale ) {
	$class = '\\Delnavazan\\Platform\\Core\\Support\\PersianCalendar';
	$calendar = 'persian' === $calendar ? 'persian' : 'gregorian';
	$persian = 'persian' === $calendar && class_exists( $class );
	$zone = dzn_theme_teacher_portal_calendar_zone( $timezone );
	$today = ( new DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' );
	$current = dzn_theme_teacher_portal_current_month_key( $calendar, $timezone );
	$key = preg_match( '/^(\d{4})-(\d{2})$/', (string) $month_key, $matches ) ? (string) $month_key : $current;
	$year = (int) substr( $key, 0, 4 );
	$month = (int) substr( $key, 5, 2 );
	if ( $month < 1 || $month > 12 ) { $key = $current; $year = (int) substr( $key, 0, 4 ); $month = (int) substr( $key, 5, 2 ); }
	if ( $persian && $month < 1 ) { $persian = false; }
	$days = 30;
	$label = '';
	$first = null;
	if ( $persian ) {
		$days = $class::monthLength( $year, $month );
		$gregorian = $class::toGregorian( $year, $month, 1 );
		$first = new DateTimeImmutable( sprintf( '%04d-%02d-%02d 00:00:00', $gregorian[0], $gregorian[1], $gregorian[2] ), $zone );
		$label = $class::PERSIAN_MONTHS[ $month ] . ' ' . dzn_theme_teacher_portal_digits( $year );
	}
	if ( ! $first ) {
		$persian = false;
		$first = new DateTimeImmutable( sprintf( '%04d-%02d-01 00:00:00', $year, $month ), $zone );
		$days = (int) $first->format( 't' );
		$label = dzn_theme_teacher_portal_format_day( $first, $zone, 'gregorian', (string) $locale, 'year_month' );
	}
	$start_column = ( ( (int) $first->format( 'w' ) ) + 1 ) % 7; // Saturday is the first column.
	$cells = array_fill( 0, $start_column, null );
	$first_date = '';
	$last_date = '';
	for ( $day = 1; $day <= $days; $day++ ) {
		if ( $persian ) {
			$gregorian = $class::toGregorian( $year, $month, $day );
			$date = sprintf( '%04d-%02d-%02d', $gregorian[0], $gregorian[1], $gregorian[2] );
			$instant = new DateTimeImmutable( $date . ' 00:00:00', $zone );
		} else {
			$instant = $first->modify( '+' . ( $day - 1 ) . ' days' );
			$date = $instant->format( 'Y-m-d' );
		}
		if ( '' === $first_date ) { $first_date = $date; }
		$last_date = $date;
		$cells[] = array(
			'date' => $date,
			'day' => dzn_theme_teacher_portal_digits( $day ),
			'today' => $date === $today,
			'label' => dzn_theme_teacher_portal_format_day( $instant, $zone, $calendar, (string) $locale, 'weekday_month_day' ),
		);
	}
	$prev = dzn_theme_teacher_portal_shift_month_key( $key, -1, $calendar );
	return array(
		'key' => $key,
		'label' => $label,
		'prev' => strcmp( $prev, $current ) >= 0 ? $prev : '',
		'next' => dzn_theme_teacher_portal_shift_month_key( $key, 1, $calendar ),
		'cell_count' => count( $cells ),
		'first_date' => $first_date,
		'last_date' => $last_date,
		'today' => $today,
		'weekdays' => array( 'شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه' ),
		'cells' => $cells,
	);
}
