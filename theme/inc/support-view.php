<?php
/**
 * Administrator Support View: the person's own portal, signed in read-only.
 *
 * The administrator enters a real session as the target person so the portal
 * renders exactly what that person sees. SupportViewRequestGuard refuses every
 * state-changing request for the life of the view, the operator's own identity
 * is restored by Exit, and the target's other sessions are untouched.
 *
 * @package DelnavazanTheme
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** @return array<string,mixed>|null */
function dzn_theme_support_view_context(): ?array {
	$class = '\\Delnavazan\\Platform\\Portals\\SupportViewSessionService';
	if ( ! class_exists( $class ) ) { return null; }
	try { return $class::context(); } catch ( Throwable $e ) { return null; }
}

/** @return array<string,mixed>|null */
function dzn_theme_support_view_resolver(): ?object {
	$context = dzn_theme_support_view_context();
	$class = '\\Delnavazan\\Platform\\Portals\\SupportViewSessionService';
	if ( null === $context || ! class_exists( $class ) ) { return null; }
	try { return $class::resolver( $context ); } catch ( Throwable $e ) { return null; }
}

function dzn_theme_support_view_active( string $kind ): bool {
	$context = dzn_theme_support_view_context();
	return null !== $context && (string) ( $context['kind'] ?? '' ) === $kind;
}

function dzn_theme_support_view_record_screen( string $screen ): void {
	$class = '\\Delnavazan\\Platform\\Portals\\SupportViewSessionService';
	if ( ! class_exists( $class ) ) { return; }
	try { $class::recordScreen( $screen ); } catch ( Throwable $e ) {}
}

/** @param array<string,mixed> $context */
function dzn_theme_support_view_remaining_label( array $context ): string {
	$seconds = max( 0, (int) ( $context['expires_at'] ?? 0 ) - time() );
	$minutes = max( 1, (int) ceil( $seconds / 60 ) );
	return sprintf( '%s دقیقه باقی‌مانده', number_format_i18n( $minutes ) );
}

/** @param array<string,mixed> $context */
function dzn_theme_support_view_banner( array $context, string $kind ): void {
	$name = trim( (string) ( $context['display_name'] ?? '' ) );
	if ( '' === $name ) { $name = (string) ( $context['reference_code'] ?? '' ); }
	$return_url = (string) ( $context['return_url'] ?? '' );
	$full = 'full' === (string) ( $context['mode'] ?? '' );
	$person = esc_html( 'teacher' === $kind ? 'مدرس' : 'هنرجو' );
	echo '<div class="dzn-support-view-banner' . ( $full ? ' is-full' : '' ) . '" dir="rtl" data-dzn-support-allow>';
	echo '<div class="dzn-support-view-banner__inner">';
	echo '<div class="dzn-support-view-banner__text">';
	echo '<p class="dzn-support-view-banner__title"><strong>نمای پشتیبانی</strong> — ' . esc_html( $name ) . ' <span class="dzn-support-view-banner__tag">' . esc_html( $full ? 'دسترسی کامل' : 'فقط خواندنی' ) . '</span></p>';
	if ( $full ) {
		echo '<p class="dzn-support-view-banner__hint">دسترسی کامل فعال است: هر اقدامی که انجام دهید واقعی است و مانند اقدام خودِ ' . $person . ' ثبت می‌شود. فقط برای عیب‌یابی استفاده کنید و سپس به «فقط خواندنی» برگردانید. ' . esc_html( dzn_theme_support_view_remaining_label( $context ) ) . '.</p>';
		echo '<p class="dzn-support-view-banner__toast" role="status" aria-live="polite" hidden>دسترسی کامل فعال است؛ اقدامات شما واقعی و ثبت‌شده هستند.</p>';
	} else {
		echo '<p class="dzn-support-view-banner__hint">این نسخه با حساب ' . $person . ' باز شده و فقط خواندنی است. هر اقدامی مسدود می‌شود و حساب ' . $person . ' تغییری نمی‌کند. ' . esc_html( dzn_theme_support_view_remaining_label( $context ) ) . '.</p>';
		echo '<p class="dzn-support-view-banner__toast" role="status" aria-live="polite" hidden>این نما فقط خواندنی است؛ برای تغییر، از خود هنرجو بخواهید انجام دهد.</p>';
	}
	echo '</div>';
	echo '<div class="dzn-support-view-banner__actions">';
	echo '<a class="dzn-support-view-banner__refresh" data-dzn-support-allow href="' . esc_url( add_query_arg( array() ) ) . '">به‌روزرسانی</a>';
	echo \Delnavazan\Platform\Admin\Controller\SupportViewController::modeForm( $context );
	echo \Delnavazan\Platform\Admin\Controller\SupportViewController::exitForm( $return_url );
	echo '</div>';
	echo '</div>';
	echo '</div>';
	dzn_theme_support_view_assets( $full );
}

/**
 * Print the banner styles, and — only while the view is read-only — the layer
 * that visually disables the portal's controls.
 */
function dzn_theme_support_view_assets( bool $full = false ): void {
	static $printed = false;
	if ( $printed ) { return; }
	$printed = true;
	?>
	<style>
	.dzn-support-view-banner{position:sticky;top:0;z-index:99999;background:#0f172a;color:#f8fafc;border-bottom:3px solid #f59e0b;font-family:inherit}
	.dzn-support-view-banner.is-full{border-bottom-color:#ef4444}
	.dzn-support-view-banner__inner{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;max-width:1200px;margin:0 auto;padding:.7rem 1rem}
	.dzn-support-view-banner p{margin:0;line-height:1.6}
	.dzn-support-view-banner__title{font-size:1rem}
	.dzn-support-view-banner__tag{display:inline-block;margin-inline-start:.4rem;padding:.1rem .5rem;border-radius:999px;background:#f59e0b;color:#0f172a;font-size:.78rem;font-weight:700}
	.dzn-support-view-banner.is-full .dzn-support-view-banner__tag{background:#ef4444;color:#fff}
	.dzn-support-view-banner__hint{font-size:.85rem;color:#cbd5e1}
	.dzn-support-view-banner__toast{margin-top:.25rem!important;font-size:.82rem;color:#fca5a5;font-weight:600}
	.dzn-support-view-banner__actions{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap}
	.dzn-support-view-banner__refresh{color:#f8fafc;text-decoration:underline;font-size:.9rem}
	.dzn-support-view-banner__exit,.dzn-support-view-banner__mode{border:0;border-radius:.35rem;padding:.45rem .9rem;font-weight:700;cursor:pointer;font-family:inherit}
	.dzn-support-view-banner__exit{background:#f8fafc;color:#0f172a}
	.dzn-support-view-banner__exit:hover{background:#fde68a}
	.dzn-support-view-banner__mode{background:#f59e0b;color:#0f172a}
	.dzn-support-view-banner__mode.is-full{background:#ef4444;color:#fff}
	</style>
	<?php
	if ( $full ) {
		// Full access is a real session: no blockers and no automatic reload, which
		// would discard a payment or booking form while the operator is using it.
		return;
	}
	?>
	<style>
	[data-dzn-support-view] [data-dzn-support-inert]{cursor:not-allowed!important}
	[data-dzn-support-view] form:not(.dzn-support-view-exit):not(.dzn-support-view-mode) button,
	[data-dzn-support-view] form:not(.dzn-support-view-exit):not(.dzn-support-view-mode) input[type=submit],
	[data-dzn-support-view] form:not(.dzn-support-view-exit):not(.dzn-support-view-mode) input[type=button]{pointer-events:none;opacity:.55;filter:grayscale(.35)}
	[data-dzn-support-view] form{position:relative}
	</style>
	<script>
	(function(){
		var root=document.querySelector('[data-dzn-support-view]');
		if(!root){return;}
		var toast=root.querySelector('.dzn-support-view-banner__toast');
		var timer=null;
		function tell(){
			if(!toast){return;}
			toast.hidden=false;
			if(timer){clearTimeout(timer);}
			timer=setTimeout(function(){toast.hidden=true;},3200);
		}
		function allowed(el){
			return !!(el.closest('[data-dzn-support-allow]')||el.closest('nav'));
		}
		document.addEventListener('click',function(event){
			var el=event.target.closest('a,button,input,select,textarea,label');
			if(!el||allowed(el)){return;}
			event.preventDefault();
			event.stopPropagation();
			tell();
		},true);
		document.addEventListener('submit',function(event){
			if(!event.target.closest('[data-dzn-support-view]')){return;}
			if(event.target.closest('[data-dzn-support-allow]')){return;}
			event.preventDefault();
			event.stopPropagation();
			tell();
		},true);
		document.addEventListener('change',function(event){
			var el=event.target.closest('input,select,textarea');
			if(!el||allowed(el)){return;}
			event.preventDefault();
			event.stopPropagation();
			tell();
		},true);
		setInterval(function(){
			if(document.visibilityState==='visible'){window.location.reload();}
		},60000);
	})();
	</script>
	<?php
}
