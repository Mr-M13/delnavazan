<?php
/**
 * Shared Student Portal shell.
 *
 * @package DelnavazanTheme
 */

$screen = isset( $args['screen'] ) && in_array( $args['screen'], array( 'home', 'account', 'schedule', 'payments' ), true ) ? $args['screen'] : 'home';
$model  = isset( $args['model'] ) && is_array( $args['model'] ) ? $args['model'] : array();
$state  = isset( $model['state'] ) && in_array( (string) $model['state'], array( 'ok', 'signed_out', 'not_linked', 'error', 'no_data' ), true )
	? (string) $model['state']
	: ( ! empty( $model['available'] ) ? 'ok' : 'error' );
$available = 'ok' === $state;
$student = isset( $model['student'] ) && is_array( $model['student'] ) ? $model['student'] : array();
// Identity is only ever read for a working portal, so a non-ok state can never
// greet the visitor with a name from another principal.
$first_name = ( 'ok' === $state && isset( $student['first_name'] ) ) ? (string) $student['first_name'] : '';
$navigation = isset( $model['navigation'] ) && is_array( $model['navigation'] ) ? $model['navigation'] : array();
$screen_title = 'account' === $screen ? 'حساب کاربری' : ( 'payments' === $screen ? 'پرداخت' : 'کلاس‌ها' );
$heading = 'account' === $screen ? 'حساب کاربری' : ( 'payments' === $screen ? 'پرداخت و اشتراک' : ( 'درود بر شما' . ( '' !== $first_name ? '، ' . $first_name : '' ) ) );
$provisioning = isset( $model['provisioning'] ) && is_array( $model['provisioning'] ) ? $model['provisioning'] : array();
$support = function_exists( 'dzn_theme_support_view_context' ) ? dzn_theme_support_view_context() : null;
$support_active = null !== $support && 'student' === (string) ( $support['kind'] ?? '' );
// The instalment-due notice is actionable only on the payments destination. Repeating it on
// the classes and account tabs asks the student to act somewhere they cannot.
$show_provisioning = 'ok' === $state && $provisioning
	&& ( 'payments' === $screen || 'next_instalment_due' !== (string) ( $provisioning['message_code'] ?? '' ) );
$reschedule_status = 'ok' === $state && function_exists( 'dzn_theme_student_reschedule_status' ) ? dzn_theme_student_reschedule_status() : null;
$reschedule_pending_count = 'ok' === $state && ! empty( $model['reschedule_proposals'] ) && is_array( $model['reschedule_proposals'] )
	? count( $model['reschedule_proposals'] )
	: 0;
?>
<main id="main-content" class="site-main dzn-portal dzn-portal--<?php echo esc_attr( $screen ); ?>" tabindex="-1"<?php echo $support_active ? ' data-dzn-support-view="1"' : ''; ?>>
	<?php if ( $support_active ) { dzn_theme_support_view_banner( $support, 'student' ); } ?>
	<header class="dzn-appbar">
		<div class="dzn-appbar__inner">
			<p class="dzn-appbar__title"><?php echo function_exists( 'dzn_theme_configuration_icon' ) ? dzn_theme_configuration_icon() : ''; // Allowlisted static SVG from ConfigurationRuntime. ?><?php echo esc_html( $screen_title ); ?></p>
			<?php if ( is_user_logged_in() ) : ?>
				<a class="dzn-appbar__action" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'خروج', 'delnavazan-theme' ); ?></a>
			<?php endif; ?>
		</div>
	</header>
	<div class="dzn-portal__masthead">
		<div class="dzn-container dzn-portal__masthead-inner">
			<h1 class="dzn-portal__title"><?php echo esc_html( $heading ); ?></h1>
			<?php dzn_theme_portal_component( 'navigation', array( 'items' => $navigation, 'id' => 'dzn-portal-nav-desktop' ) ); ?>
			<?php if ( is_user_logged_in() ) : ?>
				<p class="dzn-portal__account"><a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'خروج', 'delnavazan-theme' ); ?></a></p>
			<?php endif; ?>
		</div>
	</div>

	<?php if ( function_exists( 'dzn_theme_pwa_install_banner' ) ) { dzn_theme_pwa_install_banner(); } ?>

	<div class="dzn-container dzn-portal__content">
		<?php
		// A continuation attempt always redirects back here with its outcome in the URL. The notice
		// is rendered first, above the class list, so a refused payment can never land below the
		// fold where the Student would see a silent return to the portal.
		$post_intro_status = 'ok' === $state && function_exists( 'dzn_theme_post_intro_status_message' ) ? dzn_theme_post_intro_status_message() : '';
		$post_intro_reference = 'ok' === $state && function_exists( 'dzn_theme_post_intro_status_reference' ) ? dzn_theme_post_intro_status_reference() : '';
		?>
		<?php if ( '' !== $post_intro_status ) : ?>
			<div class="dzn-portal-action-status dzn-portal-action-status--warning dzn-portal__status" role="alert" dir="rtl">
				<p><?php echo esc_html( $post_intro_status ); ?></p>
				<?php if ( '' !== $post_intro_reference ) : ?>
					<p class="dzn-portal__status-reference">کد پیگیری: <code><?php echo esc_html( $post_intro_reference ); ?></code></p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( is_array( $reschedule_status ) ) : ?>
			<?php $reschedule_tone = (string) ( $reschedule_status['tone'] ?? 'error' ); ?>
			<div class="dzn-portal-action-status<?php echo 'error' === $reschedule_tone ? ' dzn-portal-action-status--warning' : ''; ?> dzn-portal__status" role="<?php echo 'error' === $reschedule_tone ? 'alert' : 'status'; ?>" dir="rtl">
				<p><?php echo esc_html( (string) ( $reschedule_status['message'] ?? '' ) ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( $reschedule_pending_count > 0 ) : ?>
			<?php
			$reschedule_count_label = function_exists( 'dzn_theme_platform_persian_digits' )
				? dzn_theme_platform_persian_digits( (string) $reschedule_pending_count )
				: (string) $reschedule_pending_count;
			$reschedule_link = in_array( $screen, array( 'home', 'schedule' ), true )
				? '#dzn-student-reschedule'
				: home_url( '/student-portal/' ) . '#dzn-student-reschedule';
			?>
			<div class="dzn-reschedule-alert" role="status" dir="rtl">
				<p><strong><?php echo esc_html( sprintf( '%s پیشنهاد تغییر زمان کلاس در انتظار پاسخ شماست.', $reschedule_count_label ) ); ?></strong></p>
				<p><?php esc_html_e( 'برای دیدن زمان پیشنهادی و پذیرش یا رد آن، بخش «درخواست تغییر زمان کلاس» را باز کنید.', 'delnavazan-theme' ); ?></p>
				<p><a class="dzn-button" href="<?php echo esc_url( $reschedule_link ); ?>"><?php esc_html_e( 'مشاهده و پاسخ به پیشنهاد', 'delnavazan-theme' ); ?></a></p>
			</div>
		<?php endif; ?>
		<?php if ( $show_provisioning ) : ?>
			<div class="dzn-portal__provisioning" role="status">
				<strong><?php echo esc_html( (string) ( $provisioning['title'] ?? '' ) ); ?></strong>
				<p><?php echo esc_html( (string) ( $provisioning['message'] ?? '' ) ); ?></p>
				<?php if ( ! empty( $provisioning['course_reference'] ) || ! empty( $provisioning['course_name'] ) ) : ?><p class="dzn-portal__provisioning-course"><?php echo esc_html( (string) ( ! empty( $provisioning['course_name'] ) ? $provisioning['course_name'] : $provisioning['course_reference'] ) ); ?></p><?php endif; ?>
			</div>
		<?php endif; ?>
		<?php $portal_help = 'ok' === $state && function_exists( 'dzn_theme_configuration_portal_help' ) ? trim( (string) dzn_theme_configuration_portal_help( 'student' ) ) : ''; ?>
		<?php if ( '' !== $portal_help ) : ?>
			<div class="dzn-portal__help" role="note" dir="rtl"><p><?php echo nl2br( esc_html( $portal_help ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( ! empty( $model['is_demo'] ) ) : ?>
			<p class="dzn-portal__demo-label" role="status"><?php esc_html_e( 'پیش‌نمایش نمایشی — اطلاعات ساختگی و غیرقابل ذخیره', 'delnavazan-theme' ); ?></p>
		<?php endif; ?>

		<?php
		$unavailable_sections = array();
		foreach ( array( 'post_intro' => 'اطلاعات ادامهٔ ثبت‌نام و پرداخت', 'reschedule_proposals' => 'درخواست‌های تغییر زمان کلاس', 'support_group' => 'گروه واتس‌اپ کلاس' ) as $service => $label ) {
			if ( 'unavailable' === ( $model['read_health'][ $service ]['state'] ?? '' ) ) { $unavailable_sections[] = $label; }
		}
		?>
		<?php if ( $available && $unavailable_sections ) : ?>
			<div class="dzn-portal-action-status dzn-portal-action-status--warning" role="alert" dir="rtl">
				<p><?php echo esc_html( implode( ' و ', $unavailable_sections ) . ' موقتاً در دسترس نیست. این وضعیت به معنی نبود درخواست نیست.' ); ?></p>
				<a href="<?php echo esc_url( home_url( '/student-portal/' ) ); ?>"><?php esc_html_e( 'تلاش دوباره', 'delnavazan-theme' ); ?></a>
			</div>
		<?php endif; ?>
		<?php if ( 'signed_out' === $state ) : ?>
			<?php
			dzn_theme_component(
				'state',
				array(
					'state'   => 'empty',
					'title'   => 'برای دیدن پرتال هنرجو وارد شوید',
					'message' => 'این صفحه اطلاعات حساب هنرجو را نشان می‌دهد. با حساب خود وارد شوید تا کلاس‌ها، مسیر ترم و مشخصات شما نمایش داده شود.',
				)
			);
			?>
			<p class="dzn-portal__state-actions">
				<a class="dzn-button" href="<?php echo esc_url( wp_login_url( home_url( '/student-portal/' ) ) ); ?>"><?php esc_html_e( 'ورود به حساب', 'delnavazan-theme' ); ?></a>
			</p>
		<?php elseif ( 'not_linked' === $state ) : ?>
			<?php
			dzn_theme_component(
				'state',
				array(
					'state'   => 'empty',
					'title'   => 'این حساب هنوز به پرتال هنرجو متصل نشده است',
					'message' => 'ورود شما موفق بود، اما پروندهٔ هنرجویی به این حساب متصل نیست. اگر فکر می‌کنید این اشتباه است، از راه‌های ارتباطی پایین همین صفحه با دلنوازان در تماس باشید.',
				)
			);
			?>
		<?php elseif ( 'no_data' === $state ) : ?>
			<?php
			dzn_theme_component(
				'state',
				array(
					'state'   => 'empty',
					'title'   => 'هنوز ثبت‌نام فعالی برای این حساب ثبت نشده است',
					'message' => 'پس از ثبت‌نام و تأیید کلاس آشنایی، کلاس‌ها، مسیر ترم و سابقهٔ شما در همین صفحه نمایش داده می‌شود.',
				)
			);
			?>
			<p class="dzn-portal__state-actions">
				<a class="dzn-button" href="<?php echo esc_url( home_url( '/enrol/' ) ); ?>"><?php esc_html_e( 'شروع ثبت‌نام', 'delnavazan-theme' ); ?></a>
			</p>
		<?php elseif ( 'error' === $state ) : ?>
			<?php
			dzn_theme_component(
				'state',
				array(
					'state'   => 'error',
					'title'   => 'نمایش پرتال در این لحظه ممکن نیست',
					'message' => 'اطلاعات هنرجو خوانده نشد. لطفاً کمی بعد دوباره تلاش کنید؛ اگر ادامه داشت از راه‌های ارتباطی پایین همین صفحه اطلاع دهید.',
				)
			);
			?>
			<?php if ( $support_active && ! empty( $model['reason'] ) ) : ?>
				<p class="dzn-support-view-reason">کد خطا: <code><?php echo esc_html( (string) $model['reason'] ); ?></code></p>
			<?php endif; ?>
			<p class="dzn-portal__state-actions">
				<a class="dzn-button dzn-button--secondary" href="<?php echo esc_url( home_url( '/student-portal/' ) ); ?>"><?php esc_html_e( 'تلاش دوباره', 'delnavazan-theme' ); ?></a>
			</p>
		<?php elseif ( 'schedule' === $screen ) : ?>
			<?php if ( ! empty( $model['replacement_limit_message'] ) ) : ?><p class="dzn-portal-action-status dzn-portal-action-status--warning" role="status"><?php echo esc_html( (string) $model['replacement_limit_message'] ); ?></p><?php endif; ?>
			<?php dzn_theme_portal_component( 'reschedule', array( 'items' => $model['reschedule_proposals'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'term-timeline', array( 'term' => $model['term'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'schedule', array( 'items' => $model['schedule'] ?? array(), 'timezone_label' => $model['timezone_label'] ?? '' ) ); ?>
		<?php elseif ( 'payments' === $screen ) : ?>
			<?php
			// One card owns the pending registration. The plan chooser is rendered inside the
			// billing card, and the commercial checkout list is suppressed while it is present,
			// so the Student never sees two plan selectors, two discount fields or two buttons.
			$payable_intro = array_values( array_filter(
				(array) ( $model['post_intro'] ?? array() ),
				static function ( $row ): bool {
					return is_array( $row ) && ! empty( $row['actionable'] );
				}
			) );
			?>
			<?php dzn_theme_portal_component( 'payments', array( 'payments' => $model['payments'] ?? array(), 'history' => $model['payment_history'] ?? array(), 'intro' => $payable_intro, 'show_summary' => ! $payable_intro && 'next_instalment_due' !== (string) ( $provisioning['message_code'] ?? '' ) ) ); ?>
		<?php elseif ( 'account' === $screen ) : ?>
			<?php dzn_theme_portal_component( 'profile', array( 'profile' => $model['profile'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'account-status', array( 'status' => $model['account_status'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'recording-choices', array( 'recording' => $model['recording_choices'] ?? array() ) ); ?>
			<?php dzn_theme_component( 'tuition-allocation', array( 'id' => 'student-tuition-allocation' ) ); ?>
		<?php else : ?>
			<?php
			// A pending continuation payment is the Student's next actionable decision after the
			// introductory lesson, so the same card that appears on the billing screen leads this
			// tab instead of sitting below the whole class list.
			?>
			<?php
			// Home shows one link to the billing card instead of a second payment form. The
			// survey stays here because it is not a payment action.
			$home_payable_intro = array_values( array_filter(
				(array) ( $model['post_intro'] ?? array() ),
				static function ( $row ): bool {
					return is_array( $row ) && ! empty( $row['actionable'] );
				}
			) );
			$home_survey_intro = array_values( array_filter(
				(array) ( $model['post_intro'] ?? array() ),
				static function ( $row ): bool {
					return is_array( $row ) && empty( $row['actionable'] ) && ! empty( $row['survey_available'] );
				}
			) );
			if ( $home_payable_intro ) :
				?>
				<section class="dzn-portal-section dzn-post-intro__home-link" aria-labelledby="dzn-post-intro-home-title">
					<div class="dzn-upcoming__heading">
						<div>
							<p class="dzn-portal-kicker">پس از کلاس آشنایی</p>
							<h2 id="dzn-post-intro-home-title">ادامهٔ کلاس با همین مدرس</h2>
						</div>
					</div>
					<p class="dzn-portal-help">طرح و مبلغ پرداخت، کد تخفیف و پرداخت امن در صفحهٔ «پرداخت و اشتراک» آماده است.</p>
					<p><a class="dzn-button" href="<?php echo esc_url( add_query_arg( 'portal-view', 'payments', home_url( '/student-portal/' ) ) ); ?>">رفتن به پرداخت</a></p>
				</section>
			<?php endif; ?>
			<?php if ( $home_survey_intro ) : ?>
				<?php dzn_theme_portal_component( 'post-intro', array( 'items' => $home_survey_intro ) ); ?>
			<?php endif; ?>
			<?php dzn_theme_portal_component( 'reschedule', array( 'items' => $model['reschedule_proposals'] ?? array() ) ); ?>
			<?php
			$term_timelines = isset( $model['terms'] ) && is_array( $model['terms'] ) ? $model['terms'] : array();
			if ( ! $term_timelines && ! empty( $model['term'] ) && is_array( $model['term'] ) ) {
				$term_timelines = array( $model['term'] );
			}
			foreach ( $term_timelines as $term_index => $term_timeline ) {
				dzn_theme_portal_component(
					'term-timeline',
					array(
						'term' => $term_timeline,
						'id'   => 'dzn-term-' . ( (int) $term_index + 1 ),
					)
				);
			}
			?>
			<?php dzn_theme_portal_component( 'schedule', array( 'items' => $model['schedule'] ?? array(), 'timezone_label' => $model['timezone_label'] ?? '' ) ); ?>
			<?php dzn_theme_portal_component( 'booking-requests', array( 'requests' => $model['booking_requests'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'announcement', array( 'announcement' => $model['announcement'] ?? array() ) ); ?>
			<?php dzn_theme_portal_component( 'support', array( 'support' => $model['support'] ?? array() ) ); ?>
			<?php /* The Student's notices surface through the single notification banner below. */ ?>
		<?php endif; ?>
	</div>
	<?php dzn_theme_portal_component( 'notification-banner', array( 'items' => $model['notifications'] ?? array(), 'actions' => $model['notification_actions'] ?? array(), 'role' => 'student' ) ); ?>
	<?php if ( $navigation ) : ?>
		<nav id="dzn-portal-nav-mobile" class="dzn-portal-tabs" aria-label="<?php esc_attr_e( 'پیمایش هنرجو', 'delnavazan-theme' ); ?>">
			<ul>
				<?php foreach ( array_slice( $navigation, 0, 4 ) as $item ) : ?>
					<?php
					$label = isset( $item['label'] ) ? (string) $item['label'] : '';
					$url = isset( $item['url'] ) ? (string) $item['url'] : '';
					$current = ! empty( $item['current'] );
					if ( ! $label || ! $url ) { continue; }
					?>
					<li>
						<a class="dzn-portal-tabs__link<?php echo $current ? ' is-current' : ''; ?>" href="<?php echo esc_url( $url ); ?>"<?php echo $current ? ' aria-current="page"' : ''; ?>>
							<span class="dzn-portal-tabs__label"><?php echo esc_html( $label ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
	<?php endif; ?>
</main>
