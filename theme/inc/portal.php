<?php
/**
 * Student Portal presentation boundary.
 *
 * The Theme renders display-ready arrays only. Authentication, protected reads,
 * mutations and canonical state remain the responsibility of Platform code.
 *
 * @package DelnavazanTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/nonce.php';
require_once __DIR__ . '/reschedule-notice.php';

/**
 * Portal templates owned by this presentation increment.
 *
 * @return array
 */
function dzn_theme_portal_templates() {
	return array(
		'page-templates/student-portal-home.php',
		'page-templates/student-portal-account.php',
		'page-templates/student-portal-preview.php',
	);
}

/**
 * Determine whether the current request uses a Portal template.
 *
 * @return bool
 */
function dzn_theme_is_portal_template() {
	if ( dzn_theme_is_route( 'student-portal' ) || dzn_theme_is_route( 'dashboard' ) ) {
		return true;
	}
	foreach ( dzn_theme_portal_templates() as $template ) {
		if ( is_page_template( $template ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Load Portal assets only for Portal pages.
 */
function dzn_theme_enqueue_portal_assets() {
	if ( ! dzn_theme_is_portal_template() ) {
		return;
	}

	$style_path = get_theme_file_path( 'assets/css/portal.css' );
	$script_path = get_theme_file_path( 'assets/js/portal.js' );
	$checkout_script_path = get_theme_file_path( 'assets/js/checkout.js' );
	$intro_checkout_script_path = get_theme_file_path( 'assets/js/intro-checkout.js' );
	$version = wp_get_theme()->get( 'Version' );

	wp_enqueue_style(
		'delnavazan-student-portal',
		get_theme_file_uri( 'assets/css/portal.css' ),
		array( 'delnavazan-theme' ),
		file_exists( $style_path ) ? (string) filemtime( $style_path ) : $version
	);

	wp_enqueue_script(
		'delnavazan-student-portal',
		get_theme_file_uri( 'assets/js/portal.js' ),
		array(),
		file_exists( $script_path ) ? (string) filemtime( $script_path ) : $version,
		array( 'strategy' => 'defer', 'in_footer' => true )
	);

	if ( is_user_logged_in() ) {
		wp_enqueue_script(
			'delnavazan-student-checkout',
			get_theme_file_uri( 'assets/js/checkout.js' ),
			array(),
			file_exists( $checkout_script_path ) ? (string) filemtime( $checkout_script_path ) : $version,
			array( 'strategy' => 'defer', 'in_footer' => true )
		);
		wp_enqueue_script(
			'delnavazan-intro-checkout',
			get_theme_file_uri( 'assets/js/intro-checkout.js' ),
			array(),
			file_exists( $intro_checkout_script_path ) ? (string) filemtime( $intro_checkout_script_path ) : $version,
			array( 'strategy' => 'defer', 'in_footer' => true )
		);
		wp_localize_script(
			'delnavazan-student-checkout',
			'dznStudentCheckout',
			array(
				'apiRoot' => esc_url_raw( rest_url( 'delnavazan-platform/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			)
		);
		wp_localize_script(
			'delnavazan-intro-checkout',
			'dznStudentCheckout',
			array(
				'apiRoot' => esc_url_raw( rest_url( 'delnavazan-platform/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			)
		);
	}
}
add_action( 'wp_enqueue_scripts', 'dzn_theme_enqueue_portal_assets', 20 );

/**
 * Obtain a display-ready Portal model from an integration owner.
 *
 * The filter deliberately defaults to null. The Theme never queries Platform
 * storage or infers protected Student truth.
 *
 * @param string $screen home|account.
 * @return array
 */
function dzn_theme_student_portal_view_model( $screen ) {
	$screen = in_array( $screen, array( 'home', 'account', 'schedule', 'payments' ), true ) ? $screen : 'home';
	$model  = apply_filters(
		'dzn_theme_student_portal_view_model',
		null,
		$screen,
		get_queried_object_id()
	);

	if ( ! is_array( $model ) ) {
		return dzn_theme_student_portal_state_model( $screen, 'error' );
	}

	$state = isset( $model['state'] ) && is_string( $model['state'] ) ? $model['state'] : '';
	if ( ! in_array( $state, array( 'ok', 'signed_out', 'not_linked', 'error', 'no_data' ), true ) ) {
		$state = ! empty( $model['available'] ) ? 'ok' : 'error';
	}

	// Fail closed by rebuilding, not by removing keys: an adapter can supply any
	// shape, so no partial student payload may survive a non-ok state.
	if ( 'ok' !== $state ) {
		return dzn_theme_student_portal_state_model( $screen, $state );
	}

	$model['state']     = 'ok';
	$model['screen']    = $screen;
	$model['available'] = true;

	return $model;
}

/**
 * A Student Portal model for a state that carries no student data.
 *
 * The Theme fails closed on its own: if no adapter supplies a model at all, or
 * the supplied state is not a recognised one, the portal reports that it is not
 * available rather than rendering an empty-but-working shell.
 *
 * @param string $screen home|account.
 * @param string $state  signed_out|not_linked|error|no_data.
 * @return array
 */
function dzn_theme_student_portal_state_model( $screen, $state ) {
	if ( ! in_array( $state, array( 'signed_out', 'not_linked', 'error', 'no_data' ), true ) ) {
		$state = 'error';
	}

	return array(
		'available'  => false,
		'state'      => $state,
		'reason'     => function_exists( 'dzn_theme_platform_portal_read_reason' ) ? dzn_theme_platform_portal_read_reason() : '',
		'screen'     => $screen,
		'student'    => array(),
		'navigation' => function_exists( 'dzn_theme_platform_student_navigation' )
			? dzn_theme_platform_student_navigation( $screen )
			: array(),
	);
}

/**
 * Whether synthetic preview data may be rendered on this request.
 *
 * Fake Student data is limited to authenticated Theme administrators outside
 * production. It cannot silently become production truth.
 *
 * @return bool
 */
function dzn_theme_student_portal_preview_allowed() {
	return 'production' !== wp_get_environment_type()
		&& is_user_logged_in()
		&& current_user_can( 'edit_theme_options' );
}

/**
 * Development-only synthetic Portal fixtures.
 *
 * These values are never persisted. They exist solely to exercise Theme
 * components until an authoritative protected-read adapter supplies a model.
 *
 * @param string $screen      home|account.
 * @param string $preview_url Preview page permalink.
 * @return array
 */
function dzn_theme_student_portal_demo_model( $screen, $preview_url ) {
	$screen = in_array( $screen, array( 'home', 'account' ), true ) ? $screen : 'home';
	$navigation = array(
		array(
			'label'   => 'خانه',
			'url'     => add_query_arg( array( 'portal-view' => 'home' ), $preview_url ),
			'current' => 'home' === $screen,
		),
		array(
			'label'   => 'حساب کاربری',
			'url'     => add_query_arg( array( 'portal-view' => 'account' ), $preview_url ),
			'current' => 'account' === $screen,
		),
	);

	$history = array(
		array(
			'date'    => '۲۲ شهریور ۱۴۰۵',
			'title'   => 'سه‌تار با نازنین رستگار',
			'outcome' => 'برگزار شد',
			'tone'    => 'success',
			'detail'  => 'جلسهٔ هفتم ترم جاری',
		),
		array(
			'date'    => '۱۵ شهریور ۱۴۰۵',
			'title'   => 'سه‌تار با نازنین رستگار',
			'outcome' => 'غیبت هنرجو ثبت شده',
			'tone'    => 'muted',
			'detail'  => 'جلسهٔ ششم ترم جاری',
		),
		array(
			'date'    => '۸ شهریور ۱۴۰۵',
			'title'   => 'سه‌تار با نازنین رستگار',
			'outcome' => 'جلسهٔ جبرانی برگزار شد',
			'tone'    => 'information',
			'detail'  => 'جایگزین جلسهٔ تغییرزمان‌یافتهٔ ۲ شهریور',
		),
	);

	$base = array(
		'available'  => true,
		'screen'     => $screen,
		'is_demo'    => true,
		'navigation' => $navigation,
		'student'    => array(
			'first_name' => 'باران',
			'full_name'  => 'باران فرهمند',
		),
	);

	if ( 'account' === $screen ) {
		return array_merge(
			$base,
			array(
				'profile' => array(
					'full_name'      => 'باران فرهمند',
					'email'          => 'baran@example.invalid',
					'mobile'         => '+61 000 000 000',
					'timezone_label' => 'زمان بریزبن',
					'timezone'       => 'Australia/Brisbane',
					'password_url'   => '',
				),
				'history' => $history,
				'payments' => array(
					'state'      => 'unavailable',
					'status'     => 'نمایش وضعیت پرداخت ترم پس از اتصال امن',
					'next_term'  => '',
					'items'      => array(),
					'checkout_enabled' => false,
				),
				'notifications_available' => true,
				'notifications' => array(
					array( 'date' => '۲۴ شهریور', 'title' => 'یادآوری کلاس فردا', 'message' => 'زمان کلاس بر پایهٔ منطقهٔ زمانی انتخابی شما نمایش داده می‌شود.' ),
					array( 'date' => '۲۰ شهریور', 'title' => 'برنامهٔ ماه مهر', 'message' => 'تقویم آموزشی ماه آینده به‌زودی اعلام می‌شود.' ),
					array( 'date' => '۱ شهریور', 'title' => 'پیام دلنوازان', 'message' => 'از همراهی شما با جمع موسیقی دلنوازان سپاسگزاریم.' ),
				),
				'notification_archive_url' => '',
			)
		);
	}

	return array_merge(
		$base,
		array(
			'announcement' => dzn_theme_configuration_announcement( 'student' ) ?? array(
				'id'      => 'demo-mehr-1405',
				'eyebrow' => 'پیام دلنوازان',
				'title'   => 'برنامهٔ آموزشی ماه مهر',
				'message' => 'برنامهٔ کامل ماه آینده پس از نهایی‌شدن زمان‌ها در همین صفحه نمایش داده می‌شود.',
			),
			'upcoming_lesson' => array(
				'presentation_state' => 'starting_soon',
				'lifecycle_state'    => 'scheduled',
				'schedule_state'     => 'confirmed',
				'attendance_state'   => 'not_recorded',
				'entitlement_state'  => 'standard',
				'course'             => 'سه‌تار — ترم پاییز',
				'teacher'            => 'نازنین رستگار',
				'date'               => 'شنبه ۲۸ شهریور ۱۴۰۵',
				'time'               => '۱۸:۳۰ تا ۱۹:۱۵',
				'timezone_label'     => 'زمان بریزبن',
				'join_url'           => '',
				'notice'             => 'کلاس تا کمتر از ۳۰ دقیقه دیگر آغاز می‌شود.',
				'owed_session_label' => '',
			),
			'term' => array(
				'title'                   => 'ترم پاییز سه‌تار',
				'completed'               => 7,
				'total'                   => 12,
				'current_label'           => 'جلسهٔ ۸ از ۱۲',
				'next_label'              => 'جلسهٔ بعد: شنبه ۴ مهر',
				'normal_replacement'      => 'یک جلسهٔ جبرانی برنامه‌ریزی شده',
				'academy_owed_remedial'   => 'جلسهٔ بدهکارِ آموزشگاه وجود ندارد',
				'academy_owed_tone'       => 'success',
			),
			'history' => $history,
		)
	);
}

/**
 * Render one Portal screen through its shared shell.
 *
 * @param string $screen home|account.
 * @param array  $model  Display-ready view model.
 */
function dzn_theme_render_student_portal( $screen, array $model ) {
	get_template_part(
		'template-parts/portal/shell',
		null,
		array(
			'screen' => $screen,
			'model'  => $model,
		)
	);
}

/**
 * Render a Portal presentation component.
 *
 * @param string $component Component filename without extension.
 * @param array  $args      Display-ready values escaped by the component.
 */
function dzn_theme_portal_component( $component, array $args = array() ) {
	$component = sanitize_key( $component );
	get_template_part( 'template-parts/portal/' . $component, null, $args );
}

/**
 * Status messages a continuation attempt can leave on the Student Portal.
 *
 * One map, one place: the shell renders the current status at the top of the page and the
 * post-introductory card reads the same list, so the two can never disagree.
 *
 * @return array<string, string>
 */
function dzn_theme_post_intro_status_messages() {
	return array(
		'adult_attestation_required' => 'برای ادامهٔ ثبت‌نام، تأیید سن هنرجو لازم است.',
		'guardian_required' => 'برای هنرجوی زیر ۱۸ سال، تأیید ولی یا سرپرست لازم است. لطفاً با پشتیبانی تماس بگیرید.',
		'post_intro_invitation_expired' => 'مهلت نگه‌داشتن زمان کلاس گذشته است. لطفاً با پشتیبانی تماس بگیرید.',
		'post_intro_academy_review_required' => 'برای تکمیل ثبت‌نام، پروندهٔ آموزشی شما باید توسط آکادمی بررسی شود. لطفاً با پشتیبانی تماس بگیرید.',
		'post_intro_invitation_not_found' => 'این دعوت ثبت‌نام در دسترس نیست.',
		'post_intro_invitation_not_ready' => 'این دعوت ثبت‌نام هنوز آمادهٔ پرداخت نیست.',
		'checkout_temporarily_unavailable' => 'پرداخت موقتاً در دسترس نیست. لطفاً چند دقیقهٔ دیگر دوباره تلاش کنید.',
		'checkout_pending' => 'پرداخت شما در انتظار تکمیل است. برای ادامه دوباره تلاش کنید.',
		'post_intro_retryable' => 'ثبت پرداخت کامل نشد. اطلاعات شما محفوظ است؛ لطفاً دوباره تلاش کنید.',
		'plan_choice_conflict' => 'طرح پرداخت این ثبت‌نام قبلاً نهایی شده است و قابل تغییر نیست.',
		'plan_change_unavailable' => 'تغییر طرح پرداخت اکنون ممکن نیست، چون پرداخت قبلی هنوز در حال بررسی است یا لینک آن بسته نشده است. چند دقیقهٔ دیگر دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.',
		'plan_quote_stale' => 'مبلغ طرح پرداخت تغییر کرده است. لطفاً صفحه را تازه‌سازی کنید و دوباره انتخاب کنید.',
		'plan_quote_required' => 'برای ادامه، لطفاً یکی از طرح‌های پرداخت را انتخاب کنید.',
		'plan_unavailable' => 'این طرح پرداخت اکنون برای شما در دسترس نیست. لطفاً طرح دیگر را انتخاب کنید یا با پشتیبانی تماس بگیرید.',
		'plan_selection_in_progress' => 'انتخاب طرح پرداخت شما در حال ثبت است. لطفاً چند لحظهٔ دیگر دوباره تلاش کنید.',
		'instalment_due_date_policy_invalid' => 'تنظیم سررسید قسط دوم در حال حاضر معتبر نیست. لطفاً با پشتیبانی تماس بگیرید.',
		'instalment_due_date_schedule_unavailable' => 'محاسبهٔ سررسید قسط دوم برای برنامهٔ زمانی شما ممکن نشد. لطفاً با پشتیبانی تماس بگیرید.',
		'payment_received' => 'پرداخت شما تأیید شد و ثبت‌نام در حال فعال‌سازی است.',
		'activated' => 'ثبت‌نام شما فعال شد.',
		'post_intro_unavailable' => 'انجام این اقدام در حال حاضر ممکن نیست. لطفاً با پشتیبانی تماس بگیرید.',
		'post_intro_survey_unavailable' => 'ثبت این پاسخ در حال حاضر ممکن نیست. اگر مایل به ادامه هستید، از گزینه‌های پرداخت استفاده کنید یا با پشتیبانی تماس بگیرید.',
		'post_intro_survey_reason_required' => 'لطفاً یکی از دلیل‌های پیشنهادی را انتخاب کنید.',
		'post_intro_survey_choice_required' => 'لطفاً مشخص کنید مایل به تماس هستید، فعلاً ادامه نمی‌دهید یا فقط نظرتان را ثبت می‌کنید.',
		'survey_recorded' => 'پاسخ شما ثبت شد. همکاران ما برای بررسی و پیگیری با شما تماس می‌گیرند.',
		'continuation_closed' => 'این پروندهٔ ثبت‌نام قبلاً بسته شده است. برای پیگیری با پشتیبانی تماس بگیرید.',
		'teacher_match_suppressed' => 'این مسیر ثبت‌نام توسط مدرس برای بررسی به مدیر ارجاع شده است. برای پیگیری با پشتیبانی تماس بگیرید.',
		'post_intro_promotion_invalid' => 'کد تخفیف واردشده معتبر نیست یا برای این ثبت‌نام قابل استفاده نیست. کد را بررسی کنید و دوباره تلاش کنید.',
		'post_intro_promotion_already_applied' => 'برای این طرح از قبل یک کد تخفیف اعمال شده است. برای تکمیل ثبت‌نام، پرداخت را ادامه دهید.',
		'post_intro_promotion_offer_closed' => 'این طرح دیگر قابل تغییر با کد تخفیف نیست. اگر پرداخت را تکمیل نکرده‌اید، با پشتیبانی تماس بگیرید.',
		'post_intro_promotion_rate_limited' => 'تعداد تلاش‌های کد تخفیف زیاد است. لطفاً چند دقیقهٔ دیگر دوباره تلاش کنید.',
		'post_intro_promotion_unavailable' => 'اعمال کد تخفیف اکنون ممکن نیست. لطفاً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.',
	);
}

/**
 * The continuation status message carried by the current URL, or '' when there is none.
 *
 * The status is a display key chosen by the server after a redirect; it never drives authority.
 *
 * @return string
 */
function dzn_theme_post_intro_status_message() {
	$status = isset( $_GET['post_intro_status'] ) && is_string( $_GET['post_intro_status'] )
		? sanitize_key( wp_unslash( $_GET['post_intro_status'] ) )
		: '';
	$messages = dzn_theme_post_intro_status_messages();

	return (string) ( $messages[ $status ] ?? '' );
}

/**
 * The rule that refused a retryable continuation, carried beside the calm notice.
 *
 * The refusal is internal vocabulary (a snake_case rule name), never a free-text message, so it is
 * safe to show and it is the only thing that makes a silent retry diagnosable from the screen.
 */
function dzn_theme_post_intro_status_reference() {
	$code = isset( $_GET['post_intro_code'] ) && is_string( $_GET['post_intro_code'] )
		? sanitize_key( wp_unslash( $_GET['post_intro_code'] ) )
		: '';

	return (string) preg_match( '/^[a-z0-9_]{1,64}$/', $code ) === 1 ? $code : '';
}
