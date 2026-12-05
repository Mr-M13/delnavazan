<?php
/**
 * Post-introductory continuation card.
 *
 * @package DelnavazanTheme
 */

$items = isset( $args['items'] ) && is_array( $args['items'] ) ? $args['items'] : array();
$recording = isset( $args['recording'] ) && is_array( $args['recording'] ) ? $args['recording'] : array();
$status = sanitize_key( (string) ( $_GET['post_intro_status'] ?? '' ) );
$messages = array(
	'adult_attestation_required' => 'برای ادامهٔ ثبت‌نام، تأیید سن هنرجو لازم است.',
	'guardian_required' => 'برای هنرجوی زیر ۱۸ سال، تأیید ولی یا سرپرست لازم است. لطفاً با پشتیبانی تماس بگیرید.',
	'post_intro_invitation_expired' => 'مهلت نگه‌داشتن زمان کلاس گذشته است. لطفاً با پشتیبانی تماس بگیرید.',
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
// The code is optional and belongs to the payment step: it is applied before any hosted
// Checkout session exists and the server never accepts an amount from this form.
$render_promotion = static function ( array $item, string $suffix ): void {
	$reference = (string) ( $item['reference'] ?? '' );
	if ( ! empty( $item['promotion_applied'] ) ) {
		echo '<p class="dzn-portal-help">' . esc_html__( 'کد تخفیف روی این طرح اعمال شده است.', 'delnavazan-theme' ) . '</p>';
		return;
	}
	if ( empty( $item['promotion_eligible'] ) ) {
		return;
	}
	$id = 'dzn-post-intro-promotion-' . ( '' !== $reference ? $reference . '-' : '' ) . $suffix;
	echo '<p class="dzn-portal-control dzn-post-intro__promotion">';
	echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'کد تخفیف (اختیاری)', 'delnavazan-theme' ) . '</label>';
	echo '<input type="text" id="' . esc_attr( $id ) . '" name="promotion_code" maxlength="64" autocomplete="off" spellcheck="false" placeholder="' . esc_attr__( 'کد تخفیف را وارد کنید', 'delnavazan-theme' ) . '" />';
	echo '<span class="dzn-portal-help">' . esc_html__( 'اگر کد تخفیف دارید، پیش از پرداخت آن را وارد کنید. مبلغ نهایی پس از بررسی کد در صفحهٔ پرداخت نمایش داده می‌شود.', 'delnavazan-theme' ) . '</span>';
	echo '</p>';
};
$items = array_values( array_filter( $items, static function ( $item ): bool {
	return is_array( $item ) && ( ! empty( $item['actionable'] ) || ! empty( $item['survey_available'] ) );
} ) );
if ( ! $items && ! isset( $messages[ $status ] ) ) {
	return;
}
?>
<section id="dzn-post-intro-survey" class="dzn-portal-section dzn-post-intro" aria-labelledby="dzn-post-intro-title">
	<div class="dzn-upcoming__heading">
		<div>
			<p class="dzn-portal-kicker">پس از کلاس آشنایی</p>
			<h2 id="dzn-post-intro-title">ادامهٔ کلاس با همین مدرس</h2>
		</div>
	</div>
	<?php if ( isset( $messages[ $status ] ) ) : ?>
		<p class="dzn-portal-action-status" aria-live="polite"><?php echo esc_html( $messages[ $status ] ); ?></p>
	<?php endif; ?>
	<?php if ( $recording ) : ?>
		<?php dzn_theme_portal_component( 'recording-choices', array( 'recording' => $recording ) ); ?>
	<?php endif; ?>
	<p class="dzn-portal-help dzn-post-intro__policies">پیش از پرداخت یا پذیرش ثبت‌نام، <a href="<?php echo esc_url( home_url( '/terms-and-conditions/' ) ); ?>">شرایط و ضوابط استفاده</a>، <a href="<?php echo esc_url( home_url( '/cancellation-and-refunds/' ) ); ?>">سیاست لغو و بازپرداخت</a> و <a href="<?php echo esc_url( home_url( '/privacy-policy/' ) ); ?>">سیاست حفظ حریم خصوصی</a> را بخوانید.</p>
	<?php foreach ( $items as $item ) : ?>
		<article class="dzn-post-intro__card">
			<h3><?php echo esc_html( (string) ( $item['title'] ?? '' ) ); ?></h3>
			<p class="dzn-portal-help">
				<?php echo esc_html( trim( (string) ( $item['teacher_name'] ?? '' ) . ' · ' . (string) ( $item['course_name'] ?? '' ) ) ); ?>
				<?php if ( ! empty( $item['intro_date'] ) ) : ?>
					· <?php echo esc_html( (string) $item['intro_date'] . ' ' . (string) $item['intro_time'] . ' ' . (string) ( $item['timezone'] ?? '' ) ); ?>
				<?php endif; ?>
			</p>
			<p><?php echo esc_html( (string) ( $item['message'] ?? '' ) ); ?></p>
			<?php if ( ! empty( $item['actionable'] ) && ! empty( $item['action_url'] ) ) : ?>
				<?php if ( ! empty( $item['guardian_required'] ) ) : ?>
					<p class="dzn-portal-help">برای ادامه، تأیید ولی یا سرپرست لازم است.</p>
				<?php else : ?>
					<?php
					$format_money = static function ( $minor, $currency ) {
						$class = '\\Delnavazan\\Platform\\Core\\Application\\Finance\\Pricing\\PricingMoney';
						return class_exists( $class ) ? $class::format( (int) $minor, (string) $currency, true ) : number_format( (int) $minor ) . ' ' . (string) $currency;
					};
					$options = array();
					foreach ( (array) ( $item['plan_options'] ?? array() ) as $option ) {
						if ( is_array( $option ) && ! empty( $option['plan_kind'] ) ) { $options[ (string) $option['plan_kind'] ] = $option; }
					}
					$full = $options['full'] ?? null;
					$two = $options['two_instalments'] ?? null;
					$locked = ! empty( $item['plan_locked'] );
					$changeable = ! empty( $item['plan_changeable'] );
					$selected = (string) ( $item['selected_plan_kind'] ?? '' );
					$currency = (string) ( $item['currency'] ?? '' );
					$attestation = ! empty( $item['adult_attestation_required'] );
					?>
					<?php if ( $locked ) : ?>
						<p class="dzn-post-intro__selected"><strong>طرح انتخابی:</strong> <?php echo esc_html( 'two_instalments' === $selected ? 'پرداخت در دو قسط' : 'پرداخت کامل ترم' ); ?></p>
						<form method="post" action="<?php echo esc_url( (string) $item['action_url'] ); ?>">
							<input type="hidden" name="action" value="dzn_post_intro_continue">
							<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
							<?php $render_promotion( $item, 'locked' ); ?>
							<?php if ( $attestation ) : ?>
								<label class="dzn-booking__privacy"><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم هنرجو ۱۸ سال یا بیشتر دارد و می‌تواند این ثبت‌نام را بپذیرد.</label>
							<?php endif; ?>
							<button class="dzn-button" type="submit"><?php echo esc_html( (string) ( $item['action_label'] ?? 'ادامهٔ پرداخت' ) ); ?></button>
						</form>
					<?php elseif ( $full && $two && ( ! empty( $item['quote_token'] ) || $changeable ) ) : ?>
						<?php if ( $changeable ) : ?>
							<p class="dzn-portal-help" role="status">طرح پرداخت قبلی شما هنوز پرداخت نشده است. با انتخاب طرح جدید، لینک پرداخت قبلی لغو می‌شود و طرح جدید برای همین ثبت‌نام ثبت خواهد شد.</p>
						<?php endif; ?>
						<div class="dzn-post-intro__plans">
							<div class="dzn-post-intro__plan dzn-post-intro__plan--full">
								<h4>پرداخت کامل ترم</h4>
								<p class="dzn-post-intro__amount"><?php echo esc_html( $format_money( (int) $full['amount_minor'], $currency ) ); ?></p>
								<p class="dzn-portal-help">۱۲ جلسه · کل ترم</p>
								<form method="post" action="<?php echo esc_url( (string) $item['action_url'] ); ?>">
									<input type="hidden" name="action" value="dzn_post_intro_continue">
									<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
									<input type="hidden" name="plan_kind" value="full">
									<input type="hidden" name="quote_token" value="<?php echo esc_attr( (string) $item['quote_token'] ); ?>">
									<?php $render_promotion( $item, 'full' ); ?>
									<?php if ( $attestation ) : ?>
										<label class="dzn-booking__privacy"><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم هنرجو ۱۸ سال یا بیشتر دارد و می‌تواند این ثبت‌نام را بپذیرد.</label>
									<?php endif; ?>
									<button class="dzn-button" type="submit">پرداخت کامل ترم و ادامهٔ ثبت‌نام</button>
								</form>
							</div>
							<details class="dzn-post-intro__plan dzn-post-intro__plan--instalments">
								<summary>پرداخت در دو قسط (اختیاری)</summary>
								<p class="dzn-portal-help">مبلغ کل: <?php echo esc_html( $format_money( (int) $two['amount_minor'], $currency ) ); ?></p>
								<ul class="dzn-post-intro__instalment-list">
									<?php foreach ( (array) $two['instalments'] as $instalment ) : ?>
										<li>
											<strong>قسط <?php echo esc_html( (string) ( $instalment['sequence'] ?? '' ) ); ?> از ۲</strong>
											<span><?php echo esc_html( $format_money( (int) ( $instalment['amount_minor'] ?? 0 ), $currency ) ); ?></span>
											<small>جلسات <?php echo esc_html( (string) ( $instalment['sessions_from'] ?? '' ) . ' تا ' . (string) ( $instalment['sessions_to'] ?? '' ) ); ?> · سررسید: پیش از شروع جلسهٔ ۷</small>
										</li>
									<?php endforeach; ?>
								</ul>
								<form method="post" action="<?php echo esc_url( (string) $item['action_url'] ); ?>">
									<input type="hidden" name="action" value="dzn_post_intro_continue">
									<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
									<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
									<input type="hidden" name="plan_kind" value="two_instalments">
									<input type="hidden" name="quote_token" value="<?php echo esc_attr( (string) $item['quote_token'] ); ?>">
									<?php $render_promotion( $item, 'two' ); ?>
									<label class="dzn-booking__privacy"><input type="checkbox" name="instalments_opt_in" value="1" required> پرداخت در دو قسط را انتخاب می‌کنم و مبلغ و زمان‌بندی آن را پذیرفته‌ام.</label>
									<?php if ( $attestation ) : ?>
										<label class="dzn-booking__privacy"><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم هنرجو ۱۸ سال یا بیشتر دارد و می‌تواند این ثبت‌نام را بپذیرد.</label>
									<?php endif; ?>
									<button class="dzn-button dzn-button--secondary" type="submit">ادامه با دو قسط</button>
								</form>
							</details>
						</div>
					<?php else : ?>
						<p class="dzn-portal-help" role="status">امکان نمایش طرح پرداخت اکنون در دسترس نیست. لطفاً کمی بعد دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.</p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $item['survey_available'] ) ) : ?>
				<div class="dzn-post-intro__survey">
					<h4>چه چیزی باعث شد پس از جلسه معارفه ثبت‌نام خود را ادامه ندهید؟</h4>
					<p class="dzn-portal-help">پاسخ شما به ما کمک می‌کند تا زمان، هزینه یا مدرس مناسب‌تری پیدا کنیم. ثبت نظر به‌تنهایی ثبت‌نام یا زمان کلاس شما را تغییر نمی‌دهد.</p>
					<form method="post" action="<?php echo esc_url( (string) ( $item['survey_action_url'] ?? '' ) ); ?>">
						<input type="hidden" name="action" value="dzn_post_intro_survey">
						<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['survey_nonce'] ?? '' ) ); ?>">
						<fieldset class="dzn-post-intro__survey-fieldset">
							<legend>دلیل اصلی</legend>
							<ul class="dzn-post-intro__survey-options">
								<?php foreach ( (array) ( $item['survey_options'] ?? array() ) as $survey_option ) : ?>
									<li>
										<label>
											<input type="radio" name="feedback_reason" value="<?php echo esc_attr( (string) ( $survey_option['value'] ?? '' ) ); ?>" required>
											<?php echo esc_html( (string) ( $survey_option['label'] ?? '' ) ); ?>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
						</fieldset>
						<fieldset class="dzn-post-intro__survey-fieldset">
							<legend>در ادامه چه کاری برای شما بهتر است؟</legend>
							<ul class="dzn-post-intro__survey-options">
								<?php foreach ( (array) ( $item['survey_choices'] ?? array() ) as $survey_choice ) : ?>
									<li>
										<label>
											<input type="radio" name="continuation_choice" value="<?php echo esc_attr( (string) ( $survey_choice['value'] ?? '' ) ); ?>" required>
											<?php echo esc_html( (string) ( $survey_choice['label'] ?? '' ) ); ?>
										</label>
									</li>
								<?php endforeach; ?>
							</ul>
						</fieldset>
						<p class="dzn-portal-control">
							<label for="dzn-post-intro-comment-<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">توضیح اختیاری</label>
							<textarea id="dzn-post-intro-comment-<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>" name="feedback_comment" rows="3" maxlength="1000" placeholder="اگر مایل هستید، کمی بیشتر توضیح دهید."></textarea>
						</p>
						<button class="dzn-button dzn-button--secondary" type="submit">ثبت پاسخ</button>
					</form>
				</div>
			<?php endif; ?>
		</article>
	<?php endforeach; ?>
</section>
