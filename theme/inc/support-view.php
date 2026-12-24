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

/**
 * The live Support View context. The service enforces the signed-cookie server
 * expiry, the server-side target session binding and the request guard enforces
 * containment; the theme only reads it and never swaps sessions itself.
 *
 * @return array<string,mixed>|null
 */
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
	// Close folds the banner to one small arrow instead of hiding it: the arrow
	// stays at the top of the portal (and turns red in full access), one tap
	// restores the mode switch and Exit, and a refused action reopens the bar.
	echo '<div id="dzn-support-view-banner" class="dzn-support-view-banner' . ( $full ? ' is-full' : '' ) . '" dir="rtl" data-dzn-support-allow>';
	echo '<div class="dzn-support-view-banner__inner" id="dzn-support-view-banner-inner">';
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
	echo '<button type="button" class="dzn-support-view-banner__toggle" data-dzn-support-toggle aria-expanded="true" aria-controls="dzn-support-view-banner-inner" aria-label="بستن نوار نمای پشتیبانی" title="بستن نوار نمای پشتیبانی"><svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M7.4 14.4 12 9.8l4.6 4.6 1.4-1.4-6-6-6 6z"/></svg></button>';
	echo '</div>';
	echo '</div>';
	echo '<button type="button" class="dzn-support-view-banner__open" data-dzn-support-toggle aria-expanded="false" aria-controls="dzn-support-view-banner-inner" aria-label="باز کردن نوار نمای پشتیبانی" title="باز کردن نوار نمای پشتیبانی"><svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M7.4 9.6 12 14.2l4.6-4.6 1.4 1.4-6 6-6-6z"/></svg></button>';
	echo '</div>';
	// Restore the folded state before the rest of the portal paints, so a screen
	// that is already closed does not flash the full bar on every navigation.
	echo '<script>(function(){try{if(window.sessionStorage.getItem("dznSupportViewCollapsed")!=="1"){return;}var b=document.getElementById("dzn-support-view-banner");if(b){b.classList.add("is-collapsed");}}catch(e){}})();</script>';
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
	.dzn-support-view-banner__toggle,.dzn-support-view-banner__open{display:flex;align-items:center;justify-content:center;border:0;border-radius:.35rem;background:#334155;color:#f8fafc;width:2.25rem;height:2.25rem;padding:0;font-family:inherit;cursor:pointer}
	.dzn-support-view-banner__toggle:hover,.dzn-support-view-banner__open:hover{background:#475569}
	.dzn-support-view-banner__open{display:none;margin:.5rem;border-radius:999px;background:#0f172a;box-shadow:0 .15rem .5rem rgba(15,23,42,.35)}
	.dzn-support-view-banner.is-full .dzn-support-view-banner__open{background:#b91c1c}
	.dzn-support-view-banner.is-collapsed{position:static;background:transparent;border:0}
	.dzn-support-view-banner.is-collapsed .dzn-support-view-banner__inner{display:none}
	.dzn-support-view-banner.is-collapsed .dzn-support-view-banner__open{display:flex}
	@media (max-width:640px){
		.dzn-support-view-banner__inner{padding:.55rem .75rem;gap:.5rem}
		.dzn-support-view-banner__title{font-size:.92rem}
		.dzn-support-view-banner__hint{font-size:.78rem;line-height:1.5}
		.dzn-support-view-banner__actions{gap:.45rem}
		.dzn-support-view-banner__exit,.dzn-support-view-banner__mode{padding:.4rem .6rem;font-size:.82rem}
	}
	</style>
	<script>
	(function(){
		var banner=document.getElementById('dzn-support-view-banner');
		if(!banner){return;}
		var key='dznSupportViewCollapsed';
		var buttons=banner.querySelectorAll('[data-dzn-support-toggle]');
		function persist(state){
			try{
				if(state){window.sessionStorage.setItem(key,'1');}
				else{window.sessionStorage.removeItem(key);}
			}catch(e){}
		}
		function paint(state){
			banner.classList.toggle('is-collapsed',state);
			Array.prototype.forEach.call(buttons,function(button){
				button.setAttribute('aria-expanded',state?'false':'true');
			});
		}
		// A refused action calls this: the operator must see the banner that
		// explains why nothing happened, so a closed bar reopens and stays open.
		window.dznSupportViewExpand=function(){paint(false);persist(false);};
		Array.prototype.forEach.call(buttons,function(button){
			button.addEventListener('click',function(){
				var state=!banner.classList.contains('is-collapsed');
				paint(state);
				persist(state);
			});
		});
		paint(banner.classList.contains('is-collapsed'));
		// Exit and the mode switch are real state changes: show the full warning
		// for whatever this browser lands on next.
		Array.prototype.forEach.call(banner.querySelectorAll('.dzn-support-view-mode,.dzn-support-view-exit'),function(form){
			form.addEventListener('submit',function(){persist(false);});
		});
	})();
	</script>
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
			if(window.dznSupportViewExpand){window.dznSupportViewExpand();}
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
