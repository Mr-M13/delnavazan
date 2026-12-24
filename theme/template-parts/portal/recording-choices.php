<?php
/**
 * Student/guardian consent choices: optional class recording, separate research/AI opt-in and
 * privacy acknowledgement.
 *
 * Only renders when the authority has resolved one active Student/guardian link and current
 * published notices exist. No decision is written by rendering. Under the approved consent-first
 * policy recording is optional and only explicit affirmative consent enables it.
 *
 * @package DelnavazanTheme
 */

$recording = isset( $args['recording'] ) && is_array( $args['recording'] ) ? $args['recording'] : array();
if ( ! $recording ) {
	return;
}
$context = (string) ( $recording['context'] ?? 'account' );
$context = 'enrolment' === $context ? 'enrolment' : 'account';
$available = ! empty( $recording['available'] );
$recording_state = isset( $recording['recording'] ) && is_array( $recording['recording'] ) ? $recording['recording'] : array();
$research_state = isset( $recording['research'] ) && is_array( $recording['research'] ) ? $recording['research'] : array();
$information_url = (string) ( $recording['information_url'] ?? home_url( '/recording-and-research/' ) );
$authority = (string) ( $recording['authority'] ?? '' );
$status = sanitize_key( (string) ( $recording['status'] ?? '' ) );
$messages = array(
	'unified_saved' => array( 'success', 'رضایت ضبط کلاس و تأیید حریم خصوصی شما ذخیره شد. ضبط فقط برای کلاس‌های آینده و تا زمانی که رضایت را پس نگیرید انجام می‌شود.' ),
	'unified_skipped' => array( 'success', 'رضایت ثبت نشد. ضبط کلاس اختیاری است و بدون رضایت انجام نمی‌شود.' ),
	'unified_withdrawn' => array( 'success', 'رضایت ضبط کلاس و پژوهش شما پس گرفته شد. ضبط کلاس‌های آینده متوقف می‌شود و داده‌های پژوهش قرنطینه می‌شوند.' ),
	'recording_saved' => array( 'success', 'رضایت ضبط کلاس شما ذخیره شد. ضبط کلاس‌های آینده فقط با رضایت فعال شما انجام می‌شود.' ),
	'recording_declined' => array( 'success', 'رضایت ضبط کلاس شما پس گرفته شد. ضبط کلاس‌های آینده متوقف می‌شود؛ برگزاری کلاس و ثبت‌نام ادامه دارد.' ),
	'research_saved' => array( 'success', 'انتخاب پژوهش شما ذخیره شد. این انتخاب جدا از رضایت ضبط کلاس است.' ),
	'research_withdrawn' => array( 'success', 'مشارکت در پژوهش پس گرفته شد.' ),
	'privacy_saved' => array( 'success', 'تأیید حریم خصوصی شما ذخیره شد.' ),
	'capacity_saved' => array( 'success', 'تأیید جدید بزرگسال بودن ثبت شد. اکنون می‌توانید رضایت‌های خود را جداگانه ثبت کنید.' ),
	'capacity_unavailable' => array( 'error', 'ثبت تأیید بزرگسال بودن ممکن نشد. لطفاً با پشتیبانی تماس بگیرید.' ),
	'recording_unavailable' => array( 'error', 'ثبت رضایت کامل نشد. وضعیت فعلی را بررسی کرده و پس از رفع مشکل دوباره تلاش کنید.' ),
);
$unified = isset( $recording['unified'] ) && is_array( $recording['unified'] ) ? $recording['unified'] : array();
$recording_active = ! empty( $recording['recording_active'] ) || 'allow' === (string) ( $recording_state['decision'] ?? '' );
$research_active = ! empty( $recording['research_active'] ) || 'opt_in' === (string) ( $research_state['decision'] ?? '' );
$consent_active = ! empty( $recording['consent_active'] ) || ( ! empty( $recording['recording_active'] ) && ! empty( $recording['privacy_active'] ) );
$policy_urls = isset( $recording['policy_urls'] ) && is_array( $recording['policy_urls'] ) ? $recording['policy_urls'] : array(
	'privacy' => home_url( '/privacy-policy/' ),
	'recording_ai' => home_url( '/recording-and-ai-policy/' ),
	'terms' => home_url( '/terms-and-conditions/' ),
	'recording_research' => home_url( '/recording-and-research/' ),
);
$unified_available = ! empty( $unified['available'] );
$recording_form = isset( $recording['forms']['recording'] ) && is_array( $recording['forms']['recording'] ) ? $recording['forms']['recording'] : array();
$research_form = isset( $recording['forms']['research'] ) && is_array( $recording['forms']['research'] ) ? $recording['forms']['research'] : array();
$format_date = static function ( string $value ): string {
	if ( '' === $value ) { return ''; }
	$timestamp = strtotime( $value . ' UTC' );
	return $timestamp ? wp_date( 'Y-m-d H:i', $timestamp ) : $value;
};
?>
<section class="dzn-portal-section dzn-recording-choices dzn-recording-choices--compact" id="dzn-recording-choices" aria-labelledby="dzn-recording-choices-title">
	<div class="dzn-portal-section__heading">
		<div>
			<p class="dzn-portal-kicker"><?php echo 'enrolment' === $context ? 'پیش از تکمیل ثبت‌نام' : 'حریم خصوصی و رضایت'; ?></p>
			<h2 id="dzn-recording-choices-title"><?php esc_html_e( 'ضبط کلاس، پژوهش و حریم خصوصی', 'delnavazan-theme' ); ?></h2>
			<p class="dzn-portal-help"><?php esc_html_e( 'ضبط کلاس اختیاری است و هر زمان می‌توانید رضایت آن را پس بگیرید. بدون رضایت، کلاس برگزار می‌شود اما ضبط نمی‌شود.', 'delnavazan-theme' ); ?></p>
		</div>
	</div>
	<?php if ( 'guardian' === $authority ) : ?>
		<p class="dzn-portal-help" role="status"><strong>تصمیم از سوی سرپرست دارای اختیار ثبت می‌شود.</strong> این حساب برای هنرجوی زیر ۱۸ سال به یک اختیار سرپرستی فعال متصل است.</p>
	<?php endif; ?>
	<?php if ( isset( $messages[ $status ] ) ) : ?>
		<?php $message = $messages[ $status ]; ?>
		<p class="dzn-portal-action-status<?php echo 'error' === $message[0] ? ' is-error' : ''; ?>" role="<?php echo 'error' === $message[0] ? 'alert' : 'status'; ?>"><span lang="fa" dir="rtl"><?php echo esc_html( $message[1] ); ?></span></p>
	<?php endif; ?>
	<?php if ( ! empty( $recording['capacity_recovery_available'] ) ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php?action=dzn_student_adult_attestation' ) ); ?>">
            <?php dzn_theme_nonce_field( 'dzn_student_adult_attestation' ); ?>
            <input type="hidden" name="return_to" value="<?php echo esc_attr( $context ); ?>">
            <label><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم اکنون ۱۸ سال یا بیشتر دارم. این تأیید جدید است و رضایت‌های گذشته را ایجاد نمی‌کند.</label>
            <button class="dzn-button" type="submit">ثبت تأیید بزرگسال بودن</button>
        </form>
    <?php endif; ?>
	<?php if ( ! $available ) : ?>
		<p class="dzn-portal-help" role="status">انتخاب ضبط و پژوهش برای این حساب در دسترس نیست. هیچ تصمیمی دربارهٔ ضبط ثبت نشده است.</p>
		<p><a href="<?php echo esc_url( $information_url ); ?>" target="_blank" rel="noopener">اطلاعات ضبط و پژوهش</a></p>
		<?php return; ?>
	<?php endif; ?>
	<?php if ( $recording_active ) : ?>
		<p class="dzn-portal-help" role="status"><strong>رضایت ضبط کلاس فعال است.</strong> ضبط فقط تا زمانی انجام می‌شود که این رضایت فعال بماند<?php echo ! empty( $recording_state['decided_at'] ) ? ' · ' . esc_html( $format_date( (string) $recording_state['decided_at'] ) ) : ''; ?>. پس گرفتن رضایت، ضبط کلاس‌های آینده را متوقف می‌کند و برگزاری کلاس ادامه دارد.</p>
		<?php if ( $recording_form && 'account' === $context ) : ?>
			<form class="dzn-recording-choices__form" method="post" action="<?php echo esc_url( (string) ( $recording_form['action_url'] ?? '' ) ); ?>">
				<?php dzn_theme_nonce_field( 'dzn_recording_student_choice' ); ?>
				<input type="hidden" name="purpose" value="lesson_recording">
				<input type="hidden" name="choice" value="decline">
				<input type="hidden" name="notice_uid" value="<?php echo esc_attr( (string) ( $recording_form['notice_uid'] ?? '' ) ); ?>">
				<input type="hidden" name="language" value="<?php echo esc_attr( (string) ( $recording_form['language'] ?? 'fa' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $recording_form['idempotency_key'] ?? '' ) ); ?>">
				<input type="hidden" name="return_to" value="<?php echo esc_attr( (string) ( $recording_form['return_to'] ?? 'account' ) ); ?>">
				<button class="dzn-button dzn-button--secondary" type="submit">پس گرفتن رضایت ضبط کلاس</button>
			</form>
		<?php endif; ?>
	<?php elseif ( $unified_available ) : ?>
		<p class="dzn-portal-help" role="status"><strong>رضایت ضبط کلاس فعال نیست.</strong> کلاس‌ها بدون رضایت شما ضبط نمی‌شوند. برای فعال کردن ضبط کلاس‌های آینده، گزینهٔ رضایت را انتخاب و ثبت کنید.</p>
		<form class="dzn-recording-choices__form" method="post" action="<?php echo esc_url( (string) ( $unified['action_url'] ?? '' ) ); ?>">
			<?php dzn_theme_nonce_field( 'dzn_unified_student_consent' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $unified['idempotency_key'] ?? '' ) ); ?>">
			<input type="hidden" name="return_to" value="<?php echo esc_attr( (string) ( $unified['return_to'] ?? 'account' ) ); ?>">
			<label class="dzn-unified-consent"><input type="checkbox" name="unified_agree" value="1" required> <span>با <strong>ضبط کلاس‌های آینده</strong> موافقم و می‌پذیرم ضبط برای کیفیت آموزش و حل اختلاف استفاده شود. می‌توانم هر زمان این رضایت را پس بگیرم؛ پس گرفتن رضایت برگزاری کلاس را متوقف نمی‌کند. <a href="<?php echo esc_url( $policy_urls['privacy'] ); ?>" target="_blank" rel="noopener">سیاست حریم خصوصی</a>، <a href="<?php echo esc_url( $policy_urls['terms'] ); ?>" target="_blank" rel="noopener">شرایط و ضوابط</a> و <a href="<?php echo esc_url( $policy_urls['recording_ai'] ); ?>" target="_blank" rel="noopener">سیاست ضبط و هوش مصنوعی</a> را خوانده‌ام.</span></label>
			<label class="dzn-unified-consent"><input type="checkbox" name="research_opt_in" value="1"> <span>رضایت <strong>جداگانه و اختیاری</strong> برای پژوهش و آموزش مدل: می‌پذیرم ضبط‌های کلاسم برای پژوهش و آموزش (توسط انسان یا ماشین) استفاده شوند. این گزینه جدا از رضایت ضبط است و بدون آن استفادهٔ پژوهشی انجام نمی‌شود.</span></label>
			<button class="dzn-button" type="submit">ثبت رضایت ضبط کلاس</button>
		</form>
		<?php if ( $recording_form && 'account' === $context ) : ?>
			<form class="dzn-recording-choices__form" method="post" action="<?php echo esc_url( (string) ( $recording_form['action_url'] ?? '' ) ); ?>">
				<?php dzn_theme_nonce_field( 'dzn_recording_student_choice' ); ?>
				<input type="hidden" name="purpose" value="lesson_recording">
				<input type="hidden" name="choice" value="decline">
				<input type="hidden" name="notice_uid" value="<?php echo esc_attr( (string) ( $recording_form['notice_uid'] ?? '' ) ); ?>">
				<input type="hidden" name="language" value="<?php echo esc_attr( (string) ( $recording_form['language'] ?? 'fa' ) ); ?>">
				<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $recording_form['idempotency_key'] ?? '' ) ); ?>">
				<input type="hidden" name="return_to" value="<?php echo esc_attr( (string) ( $recording_form['return_to'] ?? 'account' ) ); ?>">
				<button class="dzn-button dzn-button--secondary" type="submit">ضبط کلاس را نمی‌خواهم</button>
			</form>
		<?php endif; ?>
	<?php else : ?>
		<p class="dzn-portal-help" role="status">ثبت رضایت در دسترس نیست؛ هیچ سابقه‌ای ساخته نمی‌شود.</p>
	<?php endif; ?>
	<hr>
	<h3 class="dzn-recording-choices__subhead">رضایت پژوهش و آموزش مدل (اختیاری و جداگانه)</h3>
	<?php if ( $research_active ) : ?>
		<p class="dzn-portal-help" role="status">رضایت پژوهش شما فعال است<?php echo ! empty( $research_state['decided_at'] ) ? ' · ' . esc_html( $format_date( (string) $research_state['decided_at'] ) ) : ''; ?>. این رضایت جدا از رضایت ضبط کلاس است و هر زمان قابل پس گرفتن است.</p>
	<?php endif; ?>
	<?php if ( $research_form ) : ?>
		<form class="dzn-recording-choices__form" method="post" action="<?php echo esc_url( (string) ( $research_form['action_url'] ?? '' ) ); ?>">
			<?php dzn_theme_nonce_field( 'dzn_recording_student_choice' ); ?>
			<input type="hidden" name="purpose" value="research_model_training">
			<input type="hidden" name="choice" value="<?php echo $research_active ? 'withdraw' : 'opt_in'; ?>">
			<input type="hidden" name="notice_uid" value="<?php echo esc_attr( (string) ( $research_form['notice_uid'] ?? '' ) ); ?>">
			<input type="hidden" name="language" value="<?php echo esc_attr( (string) ( $research_form['language'] ?? 'fa' ) ); ?>">
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $research_form['idempotency_key'] ?? '' ) ); ?>">
			<input type="hidden" name="return_to" value="<?php echo esc_attr( (string) ( $research_form['return_to'] ?? 'account' ) ); ?>">
			<button class="dzn-button dzn-button--secondary" type="submit"><?php echo $research_active ? 'پس گرفتن رضایت پژوهش' : 'موافقت با استفادهٔ پژوهشی'; ?></button>
		</form>
	<?php endif; ?>
	<?php if ( 'account' === $context && $consent_active && $unified_available ) : ?>
		<hr>
		<h3 class="dzn-recording-choices__subhead">پس گرفتن رضایت ضبط و پژوهش</h3>
		<form class="dzn-recording-choices__form" method="post" action="<?php echo esc_url( (string) ( $unified['withdraw_action_url'] ?? '' ) ); ?>">
			<?php dzn_theme_nonce_field( 'dzn_unified_student_withdraw' ); ?>
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( (string) ( $unified['withdraw_idempotency_key'] ?? '' ) ); ?>">
			<input type="hidden" name="return_to" value="account">
			<p class="dzn-portal-help">با پس گرفتن رضایت، ضبط کلاس‌های آینده متوقف می‌شود و استفادهٔ پژوهشی از ضبط‌ها متوقف و داده‌های پژوهش قرنطینه می‌شوند. این کار اختیاری است و ثبت‌نام یا برگزاری کلاس شما را لغو نمی‌کند.</p>
			<button class="dzn-button dzn-button--secondary" type="submit">پس گرفتن رضایت · Withdraw consent</button>
		</form>
	<?php endif; ?>
	<p><a href="<?php echo esc_url( $information_url ); ?>" target="_blank" rel="noopener">اطلاعات ضبط و پژوهش</a></p>
</section>
