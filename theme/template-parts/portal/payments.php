<?php
/**
 * Billing/subscription presentation with explicit authority separation.
 *
 * When the owner-bound commercial read returns obligations, the existing
 * checkout script renders the interactive plan and posts to the existing REST
 * controller. The server-rendered list remains available without JavaScript.
 * The Theme never calculates a plan, fee or instalment.
 *
 * @package DelnavazanTheme
 */

$payments = isset( $args['payments'] ) && is_array( $args['payments'] ) ? $args['payments'] : array();
$items = isset( $payments['items'] ) && is_array( $payments['items'] ) ? $payments['items'] : array();
$show_summary = ! isset( $args['show_summary'] ) || ! empty( $args['show_summary'] );
$checkout_enabled = ! empty( $payments['checkout_enabled'] );
$disabled = 'disabled' === (string) ( $payments['state'] ?? '' );
$unavailable = 'unavailable' === (string) ( $payments['state'] ?? ( $checkout_enabled ? 'ok' : 'unavailable' ) );
$lapsed = 'lapsed' === (string) ( $payments['state'] ?? '' );
$detail = trim( (string) ( $payments['detail'] ?? '' ) );
$cta = trim( (string) ( $payments['cta'] ?? '' ) );
$deadline = trim( (string) ( $payments['deadline'] ?? '' ) );
$status = trim( (string) ( $payments['status'] ?? '' ) );
$payable = false;
foreach ( $items as $item ) {
	if ( is_array( $item ) && in_array( (string) ( $item['action'] ?? '' ), array( 'pay', 'continue', 'resume', 'retry' ), true ) ) {
		$payable = true;
		break;
	}
}
// A pending continuation registration owns this screen: one card carries the plan selector,
// the discount field and the single payment action, so the commercial checkout list is not
// rendered beside it.
$intro = isset( $args['intro'] ) && is_array( $args['intro'] ) ? $args['intro'] : array();
$has_intro = (bool) $intro;
$history = isset( $args['history'] ) && is_array( $args['history'] ) ? $args['history'] : array();
$history_items = isset( $history['items'] ) && is_array( $history['items'] ) ? $history['items'] : array();
$history_available = 'ok' === (string) ( $history['state'] ?? '' );
$format_history_money = static function ( int $minor, string $currency ): string {
	if ( class_exists( '\Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney' ) ) {
		try { return \Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney::format( $minor, $currency, true ); } catch ( Throwable ) {}
	}
	return number_format( $minor ) . ( $currency !== '' ? ' ' . $currency : '' );
};
$history_labels = array(
	'paid' => 'پرداخت شده',
	'partially_refunded' => 'بازپرداخت جزئی',
	'refunded' => 'بازپرداخت شده',
	'outstanding' => 'در انتظار پرداخت',
	'overdue' => 'سررسید گذشته',
	'lapsed' => 'منقضی شده',
	'open' => 'بازپرداخت — در بررسی',
	'review_required' => 'بازپرداخت — نیازمند تصمیم',
	'resolved' => 'بازپرداخت — تکمیل شده',
	'dismissed' => 'بازپرداخت — رد شده',
	'accepted' => 'بازپرداخت ثبت شده',
);
$render_history = static function ( array $rows ) use ( $format_history_money, $history_labels ): void {
	if ( ! $rows ) {
		echo '<p class="dzn-portal-empty">' . esc_html__( 'سابقهٔ پرداختی برای نمایش ثبت نشده است.', 'delnavazan-theme' ) . '</p>';
		return;
	}
	echo '<div class="dzn-payment-list dzn-payment-history">';
	foreach ( $rows as $row ) {
		$kind = (string) ( $row['kind'] ?? '' );
		$status = (string) ( $row['status'] ?? '' );
		$amount = $format_history_money( (int) ( $row['amount_minor'] ?? 0 ), (string) ( $row['currency'] ?? '' ) );
		$title = 'refund' === $kind ? 'بازپرداخت' : ( 'outstanding' === $kind ? ( ! empty( $row['lapsed'] ) ? 'قسط پرداخت‌نشدهٔ طرح منقضی‌شده' : 'قسط در انتظار پرداخت' ) : 'پرداخت' );
		$meta = array();
		if ( '' !== (string) ( $row['course'] ?? '' ) ) { $meta[] = (string) $row['course']; }
		if ( (int) ( $row['instalment'] ?? 0 ) > 0 ) { $meta[] = 'قسط ' . (int) $row['instalment']; }
		if ( 'payment' === $kind ) { $meta[] = 'manual' === (string) ( $row['method'] ?? '' ) ? 'پرداخت دستی' : 'پرداخت آنلاین'; }
		echo '<div class="dzn-payment-row">';
		echo '<div><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( implode( ' · ', $meta ) ) . '</span>';
		if ( '' !== (string) ( $row['date'] ?? '' ) ) { echo '<span>' . esc_html( (string) $row['date'] ) . '</span>'; }
		echo '</div>';
		echo '<span>' . esc_html( $amount ) . '</span>';
		if ( ! empty( $row['receipt_url'] ) ) { echo '<a href="' . esc_url( (string) $row['receipt_url'] ) . '">' . esc_html__( 'دریافت رسید', 'delnavazan-theme' ) . '</a>'; }
		echo '<span class="dzn-payment-history__status">' . esc_html( $history_labels[ $status ] ?? $status ) . '</span>';
		echo '</div>';
	}
	echo '</div>';
};
$render_items = static function ( array $rows ): void {
	if ( ! $rows ) {
		echo '<p class="dzn-portal-empty">' . esc_html__( 'سابقهٔ پرداخت تازه‌ای برای نمایش ثبت نشده است.', 'delnavazan-theme' ) . '</p>';
		return;
	}
	echo '<div class="dzn-payment-list">';
	foreach ( $rows as $item ) {
		echo '<div class="dzn-payment-row">';
		echo '<div><strong>' . esc_html( (string) ( $item['title'] ?? '' ) ) . '</strong><span>' . esc_html( (string) ( $item['date'] ?? '' ) ) . '</span></div>';
		echo '<span>' . esc_html( (string) ( $item['amount'] ?? '' ) ) . '</span>';
		if ( ! empty( $item['receipt_url'] ) ) {
			echo '<a href="' . esc_url( (string) $item['receipt_url'] ) . '">' . esc_html__( 'دریافت رسید', 'delnavazan-theme' ) . '</a>';
		}
		echo '<span class="dzn-status dzn-status--muted">' . esc_html( (string) ( $item['state'] ?? '' ) ) . '</span>';
		echo '</div>';
	}
	echo '</div>';
};
?>
<section class="dzn-portal-section dzn-payments" aria-labelledby="dzn-payments-title">
	<div class="dzn-portal-section__heading">
		<div>
			<p class="dzn-portal-kicker"><?php esc_html_e( 'مالی', 'delnavazan-theme' ); ?></p>
			<h2 id="dzn-payments-title"><?php esc_html_e( 'پرداخت و اشتراک', 'delnavazan-theme' ); ?></h2>
		</div>
		<?php if ( $disabled || $unavailable ) : ?>
			<span class="dzn-status dzn-status--muted"><?php echo $disabled ? esc_html__( 'پرداخت آنلاین غیرفعال', 'delnavazan-theme' ) : esc_html__( 'در دسترس نیست', 'delnavazan-theme' ); ?></span>
		<?php endif; ?>
	</div>
	<?php if ( $has_intro ) : ?>
		<div class="dzn-payments__intro-card">
			<?php dzn_theme_portal_component( 'post-intro', array( 'items' => $intro ) ); ?>
		</div>
		<section class="dzn-payments__history" aria-labelledby="dzn-payment-history-title">
			<h3 id="dzn-payment-history-title"><?php esc_html_e( 'سابقهٔ پرداخت', 'delnavazan-theme' ); ?></h3>
			<?php $render_history( $history_available ? $history_items : array() ); ?>
		</section>
		<p class="dzn-payments__boundary"><?php esc_html_e( 'لغو ترم، لغو اشتراک و لغو یک کلاس سه اقدام جدا هستند و هیچ‌کدام در این صفحه اجرا نمی‌شود؛ برای هر لغو با پشتیبانی دلنوازان تماس بگیرید.', 'delnavazan-theme' ); ?></p>
	<?php elseif ( $disabled || $unavailable ) : ?>
		<p class="dzn-portal-empty"><?php echo esc_html( $disabled ? 'پرداخت آنلاین برای این حساب فعال نیست و مدیریت مالی از طریق دلنوازان انجام می‌شود. برای هر پرداخت یا صورتحساب با پشتیبانی تماس بگیرید.' : ( $status ?: 'وضعیت پرداخت هنوز از منبع مالی معتبر خوانده نشده است.' ) ); ?></p>
		<section class="dzn-payments__history" aria-labelledby="dzn-payment-history-title">
			<h3 id="dzn-payment-history-title"><?php esc_html_e( 'سابقهٔ پرداخت', 'delnavazan-theme' ); ?></h3>
			<?php $render_history( $history_available ? $history_items : array() ); ?>
		</section>
	<?php else : ?>
	<?php if ( $show_summary ) : ?>
	<div class="dzn-payments__summary">
		<div>
			<p class="dzn-status-row__label"><?php esc_html_e( 'وضعیت پرداخت ترم', 'delnavazan-theme' ); ?></p>
			<p><?php echo esc_html( '' !== $status ? $status : 'از منبع معتبر دریافت نشده' ); ?></p>
			<?php if ( $lapsed && '' !== $detail ) : ?>
				<p class="dzn-payments__detail"><?php echo esc_html( $detail ); ?></p>
			<?php endif; ?>
			<?php if ( $lapsed && '' !== $deadline ) : ?>
				<p class="dzn-payments__detail"><?php echo esc_html( sprintf( 'مهلت پرداخت این طرح: %s', $deadline ) ); ?></p>
			<?php endif; ?>
			<?php if ( $lapsed && '' !== $cta ) : ?>
				<p class="dzn-payments__detail dzn-payments__cta"><?php echo esc_html( $cta ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<?php endif; ?>
	<?php if ( $checkout_enabled ) : ?>
		<div class="dzn-checkout" data-dzn-student-checkout dir="rtl">
			<p class="dzn-checkout__status" data-checkout-status aria-live="polite"><?php esc_html_e( 'در حال دریافت وضعیت پرداخت…', 'delnavazan-theme' ); ?></p>

			<?php
			// Initial server-rendered promotion state is derived only from the authoritative
			// commercial read. The browser never supplies an amount or a discount.
			$promo_rows = isset( $payments['obligations'] ) && is_array( $payments['obligations'] ) ? $payments['obligations'] : array();
			$promo = array( 'enabled' => true, 'applied' => false );
			$promo_applicable = false;
			$promo_started = false;
			foreach ( $promo_rows as $promo_row ) {
				if ( ! is_array( $promo_row ) ) { continue; }
				if ( ! empty( $promo_row['promotion_eligible'] ) ) { $promo_applicable = true; }
				if ( ! empty( $promo_row['action'] ) && (int) ( $promo_row['paid_instalments'] ?? 0 ) > 0 ) { $promo_started = true; }
				if ( empty( $promo_row['offer_has_promotion'] ) ) { continue; }
				$promo = array(
					'enabled'            => true,
					'applied'            => true,
					'original_minor'     => (int) ( $promo_row['offer_base_amount_minor'] ?? 0 ),
					'discount_minor'     => (int) ( $promo_row['offer_promotion_amount_minor'] ?? 0 ),
					'final_minor'        => (int) ( $promo_row['offer_amount_due_minor'] ?? 0 ),
					'percentage'         => isset( $promo_row['offer_promotion_percentage'] ) && $promo_row['offer_promotion_percentage'] !== null ? (float) $promo_row['offer_promotion_percentage'] : null,
					'currency'           => (string) ( $promo_row['offer_currency'] ?? ( $promo_row['currency'] ?? '' ) ),
				);
				break;
			}
			$promoApplied = ! empty( $promo['applied'] );
			$promoDiscount = (int) ( $promo['discount_minor'] ?? 0 );
			$promoOriginal = (int) ( $promo['original_minor'] ?? 0 );
			$promoFinal = (int) ( $promo['final_minor'] ?? 0 );
			$promoPercentage = array_key_exists( 'percentage', $promo ) ? $promo['percentage'] : null;
			$promoCurrency = (string) ( $promo['currency'] ?? '' );
			$format_promo = static function ( int $minor, string $currency ): string {
				if ( $currency !== '' && class_exists( '\Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney' ) ) {
					return \Delnavazan\Platform\Core\Application\Finance\Pricing\PricingMoney::format( $minor, $currency, true );
				}
				return number_format( $minor ) . ( $currency !== '' ? ' ' . $currency : '' );
			};
			?>

			<div class="dzn-checkout__list" data-checkout-list></div>
			<noscript><?php $render_items( $items ); ?></noscript>

			<?php if ( $payable || $promoApplied ) : ?>
				<?php $promo_form_enabled = ! $promoApplied && $promo_applicable; ?>
				<div class="dzn-checkout__promotion" data-promotion>
					<div class="dzn-checkout__promotion-head">
						<label class="dzn-checkout__promotion-label" for="dzn-promotion-code" data-promotion-label><?php echo $promoApplied ? esc_html__( 'کد تخفیف اعمال شده', 'delnavazan-theme' ) : esc_html__( 'کد تخفیف', 'delnavazan-theme' ); ?></label>
						<span class="dzn-checkout__promotion-hint"><?php esc_html_e( 'اگر کد تخفیف دارید، پیش از پرداخت این ترم آن را وارد کنید.', 'delnavazan-theme' ); ?></span>
					</div>
					<div class="dzn-checkout__promotion-inputs">
						<input type="text" id="dzn-promotion-code" class="dzn-checkout__promotion-code" maxlength="64" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e( 'کد تخفیف را وارد کنید', 'delnavazan-theme' ); ?>"<?php echo $promo_form_enabled ? '' : ' disabled'; ?> />
						<button type="button" id="dzn-promotion-apply" class="dzn-button dzn-button--secondary dzn-checkout__promotion-apply"<?php echo $promo_form_enabled ? '' : ' disabled'; ?>>
							<?php echo $promoApplied ? esc_html__( 'اعمال شده', 'delnavazan-theme' ) : esc_html__( 'اعمال', 'delnavazan-theme' ); ?>
						</button>
					</div>
					<p class="dzn-checkout__promotion-status" data-promotion-status aria-live="polite" aria-atomic="true">
						<?php if ( $promoApplied && $promoDiscount > 0 ) : ?>
							<?php
							$promo_label = null !== $promoPercentage
								? sprintf( esc_html__( 'تخفیف %s٪ اعمال شده است.', 'delnavazan-theme' ), esc_html( number_format( $promoPercentage, 0 ) ) )
								: sprintf( esc_html__( 'تخفیف %s اعمال شده است.', 'delnavazan-theme' ), esc_html( $format_promo( $promoDiscount, $promoCurrency ) ) );
							echo $promo_label . ' ' . esc_html( sprintf( __( 'مبلغ اصلی: %1$s · مبلغ قابل پرداخت: %2$s', 'delnavazan-theme' ), $format_promo( $promoOriginal, $promoCurrency ), $format_promo( $promoFinal, $promoCurrency ) ) );
							?>
						<?php elseif ( $payable && ! $promo_applicable ) : ?>
							<?php echo esc_html( $promo_started ? __( 'این طرح آغاز شده است و کد تخفیف فقط پیش از پرداخت اولین قسط قابل اعمال است.', 'delnavazan-theme' ) : __( 'امکان اعمال کد تخفیف برای این طرح وجود ندارد.', 'delnavazan-theme' ) ); ?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>
		</div>
	<?php else : ?>
		<?php if ( $items || ! $lapsed ) { $render_items( $items ); } ?>
	<?php endif; ?>
	<section class="dzn-payments__history" aria-labelledby="dzn-payment-history-title">
		<h3 id="dzn-payment-history-title"><?php esc_html_e( 'سابقهٔ پرداخت', 'delnavazan-theme' ); ?></h3>
		<?php $render_history( $history_available ? $history_items : array() ); ?>
	</section>
	<p class="dzn-payments__boundary"><?php esc_html_e( 'لغو ترم، لغو اشتراک و لغو یک کلاس سه اقدام جدا هستند و هیچ‌کدام در این صفحه اجرا نمی‌شود؛ برای هر لغو با پشتیبانی دلنوازان تماس بگیرید.', 'delnavazan-theme' ); ?></p>
	<?php endif; ?>
</section>
