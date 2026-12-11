<?php
/**
 * Post-introductory continuation card.
 *
 * One card per pending registration: one plan selector, one optional discount field,
 * one summary and one primary action. The Theme never calculates a plan, a fee or an
 * instalment; the authoritative quote and the commercial authority remain server-side.
 *
 * @package DelnavazanTheme
 */

$items = isset( $args['items'] ) && is_array( $args['items'] ) ? $args['items'] : array();
// The code is optional and belongs to the payment step: it is applied before any hosted
// Checkout session exists and the server never accepts an amount from this form.
$render_promotion = static function ( array $item ): void {
	$reference = (string) ( $item['reference'] ?? '' );
	if ( ! empty( $item['promotion_applied'] ) ) {
		// A committed code has already changed the price the Student is being asked to pay: it is
		// confirmed prominently rather than as a muted helper, with a remove control that clears the
		// code and re-requests the plan. The code itself is never echoed back on this surface.
		echo '<p class="dzn-post-intro__promotion-applied" role="status">' . esc_html__( 'کد تخفیف روی این طرح اعمال شده است.', 'delnavazan-theme' ) . '</p>';
		echo '<button type="submit" name="remove_promotion" value="1" class="dzn-button dzn-button--secondary dzn-post-intro__promotion-remove">' . esc_html__( 'حذف کد تخفیف', 'delnavazan-theme' ) . '</button>';
		return;
	}
	if ( empty( $item['promotion_eligible'] ) ) {
		return;
	}
	$id = 'dzn-post-intro-promotion' . ( '' !== $reference ? '-' . $reference : '' );
	// The code is optional and secondary: keep it collapsed so the plan and its single
	// payment button remain the dominant, obvious action instead of competing with a field.
	echo '<details class="dzn-post-intro__discount">';
	echo '<summary>' . esc_html__( 'کد تخفیف دارید؟', 'delnavazan-theme' ) . '</summary>';
	echo '<p class="dzn-portal-control dzn-post-intro__promotion">';
	echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'کد تخفیف (اختیاری)', 'delnavazan-theme' ) . '</label>';
	echo '<input type="text" id="' . esc_attr( $id ) . '" name="promotion_code" maxlength="64" autocomplete="off" spellcheck="false" placeholder="' . esc_attr__( 'کد تخفیف را وارد کنید', 'delnavazan-theme' ) . '" />';
	echo '<span class="dzn-portal-help">' . esc_html__( 'اگر کد تخفیف دارید، پیش از پرداخت آن را وارد کنید.', 'delnavazan-theme' ) . '</span>';
	echo '</p>';
	echo '</details>';
};
$items = array_values( array_filter( $items, static function ( $item ): bool {
	return is_array( $item ) && ( ! empty( $item['actionable'] ) || ! empty( $item['survey_available'] ) );
} ) );
if ( ! $items ) {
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
	<?php foreach ( $items as $item ) : ?>
		<article class="dzn-post-intro__card">
			<h3><?php echo esc_html( (string) ( $item['title'] ?? '' ) ); ?></h3>
			<?php
			// The class detail is the Student's own chosen slot: the Teacher and Course from the
			// confirmed booking, plus the wall-clock date/time in the confirmation's own timezone
			// (never a default or UTC zone). Each part is rendered only when the read supplied it.
			$detail_parts = array();
			if ( ! empty( $item['teacher_name'] ) ) { $detail_parts[] = (string) $item['teacher_name']; }
			if ( ! empty( $item['course_name'] ) ) { $detail_parts[] = (string) $item['course_name']; }
			if ( ! empty( $item['intro_date'] ) ) {
				$detail_slot = trim( (string) $item['intro_date'] . ' ' . (string) ( $item['intro_time'] ?? '' ) . ' ' . (string) ( $item['timezone_label'] ?? $item['timezone'] ?? '' ) );
				if ( '' !== $detail_slot ) { $detail_parts[] = $detail_slot; }
			}
			?>
			<?php if ( $detail_parts ) : ?>
				<p class="dzn-post-intro__detail"><?php echo esc_html( implode( ' · ', $detail_parts ) ); ?></p>
			<?php endif; ?>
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
					$committed = (int) ( $item['committed_sessions'] ?? 0 );
					?>
					<?php if ( $locked ) : ?>
						<p class="dzn-post-intro__selected"><strong>طرح انتخابی:</strong> <?php echo esc_html( 'two_instalments' === $selected ? 'پرداخت در دو قسط' : 'پرداخت کامل ترم' ); ?></p>
						<form method="post" action="<?php echo esc_url( (string) $item['action_url'] ); ?>">
							<input type="hidden" name="action" value="dzn_post_intro_continue">
							<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
							<?php $render_promotion( $item ); ?>
							<?php if ( $attestation ) : ?>
								<label class="dzn-booking__privacy"><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم هنرجو ۱۸ سال یا بیشتر دارد و می‌تواند این ثبت‌نام را بپذیرد.</label>
							<?php endif; ?>
							<button class="dzn-button" type="submit"><?php echo esc_html( (string) ( $item['action_label'] ?? 'ادامهٔ پرداخت' ) ); ?></button>
						</form>
					<?php elseif ( $full && ( ! empty( $item['quote_token'] ) || $changeable ) ) : ?>
						<form method="post" action="<?php echo esc_url( (string) $item['action_url'] ); ?>" class="dzn-post-intro__checkout-card">
							<input type="hidden" name="action" value="dzn_post_intro_continue">
							<input type="hidden" name="preparation_uid" value="<?php echo esc_attr( (string) ( $item['reference'] ?? '' ) ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
							<input type="hidden" name="quote_token" value="<?php echo esc_attr( (string) ( $item['quote_token'] ?? '' ) ); ?>">
							<?php if ( $two ) : ?>
								<input type="hidden" name="instalments_opt_in" value="1">
							<?php endif; ?>
							<fieldset class="dzn-post-intro__plan-choice">
								<legend>طرح پرداخت را انتخاب کنید</legend>
								<label class="dzn-post-intro__plan-option">
									<input type="radio" name="plan_kind" value="full" checked required>
									<span>
										<strong>پرداخت کامل ترم</strong>
										<span class="dzn-post-intro__amount"><?php echo esc_html( $format_money( (int) $full['amount_minor'], $currency ) ); ?></span>
										<small><?php echo esc_html( ( $committed > 0 ? $committed : 12 ) . ' جلسه · کل ترم' ); ?></small>
									</span>
								</label>
								<?php if ( $two ) : ?>
									<label class="dzn-post-intro__plan-option">
										<input type="radio" name="plan_kind" value="two_instalments" required>
										<span>
											<strong>پرداخت در دو قسط (اختیاری)</strong>
											<span class="dzn-post-intro__amount"><?php echo esc_html( $format_money( (int) $two['amount_minor'], $currency ) ); ?></span>
											<small>
												<?php
												// Each tranche is listed with its own amount, followed by the total, so the
												// Student sees the real money the two-instalment plan splits into.
												$instalment_bits = array();
												foreach ( (array) ( $two['instalments'] ?? array() ) as $instalment ) {
													$instalment_bits[] = 'قسط ' . dzn_theme_platform_persian_digits( (string) (int) ( $instalment['sequence'] ?? 0 ) ) . ' = ' . $format_money( (int) ( $instalment['amount_minor'] ?? 0 ), $currency );
												}
												$instalment_bits[] = 'جمع = ' . $format_money( (int) $two['amount_minor'], $currency );
												echo esc_html( implode( '، ', $instalment_bits ) );
												?>
											</small>
										</span>
									</label>
								<?php endif; ?>
							</fieldset>
							<?php $render_promotion( $item ); ?>
							<?php if ( $attestation ) : ?>
								<label class="dzn-booking__privacy"><input type="checkbox" name="adult_attested" value="1" required> تأیید می‌کنم هنرجو ۱۸ سال یا بیشتر دارد و می‌تواند این ثبت‌نام را بپذیرد.</label>
							<?php endif; ?>
							<p class="dzn-portal-help">با زدن دکمهٔ زیر به صفحهٔ پرداخت امن منتقل می‌شوید.</p>
							<button class="dzn-button" type="submit">ادامه به پرداخت</button>
						</form>
					<?php else : ?>
						<p class="dzn-portal-help" role="status">امکان نمایش طرح پرداخت اکنون در دسترس نیست. لطفاً کمی بعد دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.</p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $item['actionable'] ) ) : ?>
				<p class="dzn-portal-help dzn-post-intro__policy-links">
					<a href="<?php echo esc_url( home_url( '/privacy-policy/' ) ); ?>">حریم خصوصی</a>
					<span> · </span>
					<a href="<?php echo esc_url( home_url( '/terms-and-conditions/' ) ); ?>">شرایط و ضوابط</a>
					<span> · </span>
					<a href="<?php echo esc_url( home_url( '/cancellation-and-refunds/' ) ); ?>">لغو و بازپرداخت</a>
				</p>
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
