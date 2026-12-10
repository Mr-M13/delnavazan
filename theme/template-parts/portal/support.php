<?php
/**
 * Student support contact on the first portal tab.
 *
 * @package DelnavazanTheme
 */

$brand   = dzn_theme_brand_identity();
$message = 'درود، از پرتال هنرجو دلنوازان پیام می‌دهم و به راهنمایی نیاز دارم.';
$support = isset( $args['support'] ) && is_array( $args['support'] ) ? $args['support'] : array();
$group   = ! empty( $support['group_available'] ) ? (string) ( $support['group_url'] ?? '' ) : '';
$default = 'برای هماهنگی زمان کلاس، جلسهٔ جبرانی یا هر پرسش دربارهٔ حساب، از واتس‌اپ با پشتیبانی در تماس باشید.';
$help    = '' !== $group && ! empty( $support['group_help'] ) ? (string) $support['group_help'] : (string) ( $support['direct_help'] ?? $default );
?>
<section class="dzn-portal-section dzn-support" aria-labelledby="dzn-support-title">
	<div class="dzn-portal-section__heading">
		<div>
			<p class="dzn-portal-kicker"><?php esc_html_e( 'پشتیبانی دلنوازان', 'delnavazan-theme' ); ?></p>
			<h2 id="dzn-support-title"><?php esc_html_e( 'نیاز به کمک دارید؟', 'delnavazan-theme' ); ?></h2>
		</div>
	</div>
	<p class="dzn-portal-help"><?php echo esc_html( $help ); ?></p>
	<?php if ( '' !== $group ) : ?>
		<p class="dzn-support__actions"><a class="dzn-button" href="<?php echo esc_url( $group ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'گروه واتس‌اپ کلاس', 'delnavazan-theme' ); ?></a></p>
	<?php endif; ?>
	<p class="dzn-support__actions"><a class="dzn-button dzn-button--secondary" href="<?php echo esc_url( dzn_theme_whatsapp_link( $message ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'گفتگو در واتس‌اپ', 'delnavazan-theme' ); ?></a></p>
	<p class="dzn-portal-help" dir="ltr"><a href="<?php echo esc_url( $brand['phone_href'] ); ?>"><?php echo esc_html( $brand['phone_display'] ); ?></a> · <a href="<?php echo esc_url( $brand['support_mailto'] ); ?>"><?php echo esc_html( $brand['support_email'] ); ?></a></p>
</section>
