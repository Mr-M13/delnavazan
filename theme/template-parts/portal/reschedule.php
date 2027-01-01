<?php
/**
 * Student-owned reschedule proposals awaiting acceptance or rejection.
 *
 * @package DelnavazanTheme
 */

$items = isset( $args['items'] ) && is_array( $args['items'] ) ? $args['items'] : array();
if ( ! $items ) {
	return;
}
?>
<section class="dzn-portal-section dzn-reschedule" id="dzn-student-reschedule" aria-labelledby="dzn-reschedule-title">
	<div class="dzn-portal-section__heading">
		<div>
			<p class="dzn-portal-kicker"><?php esc_html_e( 'پیشنهاد زمان تازه', 'delnavazan-theme' ); ?></p>
			<h2 id="dzn-reschedule-title"><?php esc_html_e( 'درخواست تغییر زمان کلاس', 'delnavazan-theme' ); ?></h2>
		</div>
	</div>
	<ul class="dzn-reschedule-list">
			<?php foreach ( $items as $item ) : ?>
				<li class="dzn-reschedule-card">
					<div class="dzn-reschedule-card__facts">
						<h3><?php echo esc_html( (string) ( $item['instrument'] ?? '' ) ); ?> <span class="dzn-status dzn-status--information"><?php echo esc_html( (string) ( $item['kind_label'] ?? 'تغییر زمان کلاس' ) ); ?></span></h3>
						<p><?php echo esc_html( sprintf( 'مدرس: %s', (string) ( $item['teacher'] ?? '' ) ) ); ?></p>
						<?php if ( ! empty( $item['original_date'] ) ) : ?><p class="dzn-reschedule-card__original"><span><?php esc_html_e( 'زمان اصلی:', 'delnavazan-theme' ); ?></span> <time datetime="<?php echo esc_attr( (string) ( $item['original_starts_at_iso'] ?? '' ) ); ?>"><?php echo esc_html( (string) $item['original_date'] . ' · ' . (string) ( $item['original_time'] ?? '' ) ); ?></time></p><?php endif; ?>
						<p class="dzn-reschedule-card__proposed"><strong><?php esc_html_e( 'زمان پیشنهادی:', 'delnavazan-theme' ); ?></strong> <time datetime="<?php echo esc_attr( (string) ( $item['starts_at_iso'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $item['date'] ?? '' ) . ' · ' . (string) ( $item['time'] ?? '' ) ); ?></time></p>
						<?php if ( ! empty( $item['timezone_label'] ) ) : ?><p class="dzn-timezone-label"><span aria-hidden="true">◷</span> <?php echo esc_html( (string) $item['timezone_label'] ); ?></p><?php endif; ?>
					</div>
					<div class="dzn-reschedule-card__actions">
						<form method="post" action="<?php echo esc_url( (string) ( $item['action_url'] ?? '' ) ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
							<input type="hidden" name="proposal_uid" value="<?php echo esc_attr( (string) ( $item['proposal_uid'] ?? '' ) ); ?>">
							<input type="hidden" name="decision_key" value="<?php echo esc_attr( (string) ( $item['decision_key'] ?? '' ) ); ?>">
							<input type="hidden" name="decision" value="accept">
							<button class="dzn-button" type="submit"><?php esc_html_e( 'پذیرش زمان جدید', 'delnavazan-theme' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( (string) ( $item['action_url'] ?? '' ) ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( (string) ( $item['nonce'] ?? '' ) ); ?>">
							<input type="hidden" name="proposal_uid" value="<?php echo esc_attr( (string) ( $item['proposal_uid'] ?? '' ) ); ?>">
							<input type="hidden" name="decision_key" value="<?php echo esc_attr( hash( 'sha256', 'reschedule-reject|' . (string) ( $item['proposal_uid'] ?? '' ) ) ); ?>">
							<input type="hidden" name="decision" value="reject">
							<button class="dzn-button dzn-button--secondary" type="submit"><?php esc_html_e( 'رد پیشنهاد', 'delnavazan-theme' ); ?></button>
						</form>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
</section>
