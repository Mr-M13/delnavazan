<?php
/**
 * Phase 2 Setar pilot view (internal, feature-flagged, noindex/no-store).
 * Renders only a validated teacher-approved projection; absent/invalid data
 * fails closed to an unavailable state with no controls or audio requests.
 *
 * @package DelnavazanTheme
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$catalogue = isset( $args['catalogue'] ) && is_array( $args['catalogue'] ) ? $args['catalogue'] : null;
$messages  = function_exists( 'dzn_theme_tuner_messages' ) ? dzn_theme_tuner_messages() : array();
?>
<main id="main-content" class="site-main dzn-container dzn-tuner" tabindex="-1" aria-labelledby="dzn-tuner-title" data-dzn-tuner data-tuner-state="<?php echo $catalogue ? 'approved' : 'unavailable'; ?>">
	<header class="dzn-tuner__header">
		<p class="dzn-tuner__brand">دل‌کوک · نسخهٔ آزمایشی</p>
		<h1 id="dzn-tuner-title">کوک‌سنج سه‌تار</h1>
	</header>
	<?php if ( ! $catalogue ) : ?>
		<section class="dzn-tuner__state dzn-tuner__state--unavailable" aria-labelledby="dzn-tuner-unavailable-title">
			<h2 id="dzn-tuner-unavailable-title">کوک‌سنج سه‌تار در دسترس نیست</h2>
			<p>دادهٔ تأییدشدهٔ کوک سه‌تار هنوز برای این پایلوت منتشر نشده است. هیچ صدایی از میکروفون درخواست نمی‌شود.</p>
		</section>
	<?php else : ?>
		<?php
		$illustration = $catalogue['illustration'];
		$copy         = $catalogue['copy'];
		$modes        = $catalogue['modes'];
		$first_mode   = $modes[0];
		$first_preset = $first_mode['presets'][0];
		$units        = $first_preset['revision']['units'];
		$first_unit   = $units[0];
		$perspective  = (string) $illustration['perspective_fa'];
		?>
		<section class="dzn-tuner__tuner-panel" aria-labelledby="dzn-tuner-current-title">
			<h2 id="dzn-tuner-current-title">نت هدف</h2>
			<p class="dzn-tuner__selected" data-tuner-selected-summary><?php echo esc_html( $first_unit['display_label'] ); ?></p>
			<p class="dzn-tuner__target-note" data-tuner-target-note><?php echo esc_html( $first_unit['note_label_fa'] ); ?></p>
			<div class="dzn-tuner__meter" dir="ltr" aria-hidden="true" data-tuner-meter data-tuner-direction>
				<div class="dzn-tuner__scale"><i></i></div>
				<div class="dzn-tuner__legend"><span>بم‌تر</span><span>کوک</span><span>زیرتر</span></div>
			</div>
			<p class="dzn-tuner__listening-status" data-tuner-listening-status>یک سیم انتخاب کنید و «شروع شنیدن» را بزنید.</p>
		</section>
		<section class="dzn-tuner__stage-panel" aria-labelledby="dzn-tuner-illustration-title">
			<h2 id="dzn-tuner-illustration-title">کدام سیم را می‌نوازید؟</h2>
			<ol class="dzn-tuner__unit-list" aria-label="سیم‌های سه‌تار">
				<?php foreach ( $units as $index => $unit ) : ?>
					<li>
						<button type="button" class="dzn-tuner__unit-button" data-tuner-select="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-tuner-unit-button data-unit-id="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-peg-id="<?php echo esc_attr( $unit['peg_id'] ); ?>" aria-pressed="false">
							<span class="dzn-tuner__unit-index">سیم <?php echo esc_html( dzn_theme_tuner_persian_index( $index + 1 ) ); ?></span>
							<span class="dzn-tuner__unit-name"><?php echo esc_html( $unit['display_label'] ); ?></span>
							<span class="dzn-tuner__unit-note"><?php echo esc_html( $unit['note_label_fa'] ); ?></span>
							<span class="dzn-tuner__unit-status" data-tuner-unit-status>شروع نشده</span>
						</button>
					</li>
				<?php endforeach; ?>
			</ol>
			<div class="dzn-tuner__actions">
				<button type="button" class="dzn-tuner__button dzn-tuner__button--primary" data-tuner-listen aria-pressed="false">شروع شنیدن</button>
				<button type="button" class="dzn-tuner__button dzn-tuner__button--secondary" data-tuner-reference>پخش نت مرجع</button>
			</div>
			<div class="dzn-tuner__stage" dir="ltr" data-tuner-stage>
				<svg class="dzn-tuner__svg" viewBox="0 0 600 180" role="group" aria-labelledby="dzn-tuner-illustration-title dzn-tuner-perspective" focusable="true">
					<path class="dzn-tuner__body" d="M12 24 Q12 10 34 12 L142 23 L600 29 V151 L142 157 L34 168 Q12 170 12 155 Z" aria-hidden="true"/>
					<path class="dzn-tuner__frets" d="M142 24v132 M194 24v132 M264 25v130 M343 26v128 M434 27v126 M538 28v124" aria-hidden="true"/>
					<?php foreach ( $units as $index => $unit ) : ?>
						<?php
						$y = 42 + ( $index * 32 );
						$label = $unit['display_label'] . '، ' . $unit['note_label_fa'] . '، گوشی ' . dzn_theme_tuner_persian_index( $index + 1 );
						?>
						<g class="dzn-tuner__peg" data-tuner-peg data-tuner-select="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-unit-id="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-peg-id="<?php echo esc_attr( $unit['peg_id'] ); ?>" role="button" tabindex="0" aria-pressed="false" aria-label="<?php echo esc_attr( $label ); ?>">
							<circle class="dzn-tuner__peg-hit" cx="56" cy="<?php echo esc_attr( (string) $y ); ?>" r="15" fill="transparent"></circle>
							<circle class="dzn-tuner__peg-head" cx="56" cy="<?php echo esc_attr( (string) $y ); ?>" r="12"></circle>
							<circle class="dzn-tuner__peg-dot" cx="56" cy="<?php echo esc_attr( (string) $y ); ?>" r="4"></circle>
						</g>
						<g class="dzn-tuner__string-unit" data-tuner-string data-tuner-select="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-unit-id="<?php echo esc_attr( $unit['unit_id'] ); ?>" data-peg-id="<?php echo esc_attr( $unit['peg_id'] ); ?>" role="button" tabindex="-1" aria-pressed="false" aria-label="<?php echo esc_attr( $label ); ?>">
							<rect class="dzn-tuner__string-hit" x="116" y="<?php echo esc_attr( (string) ( $y - 14 ) ); ?>" width="432" height="28" rx="12" fill="transparent"></rect>
							<line class="dzn-tuner__string" x1="116" y1="<?php echo esc_attr( (string) $y ); ?>" x2="598" y2="<?php echo esc_attr( (string) $y ); ?>"></line>
						</g>
					<?php endforeach; ?>
				</svg>
			</div>
		</section>
		<div class="dzn-tuner__progress">
			<h3>پیشرفت کوک</h3>
			<p class="dzn-tuner__progress-text" data-tuner-progress>۰ از ۴ سیم کوک شده</p>
			<p class="dzn-tuner__completion" data-tuner-completion role="status" aria-live="polite" hidden></p>
			<button type="button" class="dzn-tuner__button dzn-tuner__button--secondary" data-tuner-recheck>بازبینی همهٔ سیم‌ها</button>
		</div>
		<div class="dzn-tuner__advanced">
			<button type="button" class="dzn-tuner__button dzn-tuner__button--link" data-tuner-advanced-toggle aria-expanded="false" aria-controls="dzn-tuner-advanced">نمای پیشرفته</button>
			<div id="dzn-tuner-advanced" class="dzn-tuner__advanced-panel" data-tuner-advanced hidden>
				<dl>
					<dt>فرکانس هدف</dt>
					<dd><span dir="ltr" data-tuner-target-hz><?php echo esc_html( number_format( (float) $first_unit['resolved_hz'], 2, '.', '' ) ); ?></span> هرتز</dd>
					<dt>فرکانس اندازه‌گیری‌شده</dt>
					<dd><span dir="ltr" data-tuner-measured-hz>—</span> هرتز</dd>
					<dt>اکتاو</dt>
					<dd><span dir="ltr" data-tuner-octave>—</span></dd>
					<dt>سنت</dt>
					<dd><span dir="ltr" data-tuner-cents>—</span></dd>
				</dl>
			</div>
		</div>
		<details class="dzn-tuner__settings">
			<summary>تنظیم کوک و راهنما</summary>
			<section class="dzn-tuner__controls" aria-label="انتخاب ساز و کوک">
				<div class="dzn-tuner__field">
					<span class="dzn-tuner__label">ساز</span>
					<output id="dzn-tuner-instrument" class="dzn-tuner__instrument" aria-label="ساز انتخاب‌شده"><?php echo esc_html( $catalogue['instrument']['variant_name_fa'] ); ?></output>
				</div>
				<div class="dzn-tuner__field">
					<label class="dzn-tuner__label" for="dzn-tuner-mode">دستگاه یا آواز</label>
					<select id="dzn-tuner-mode" data-tuner-mode>
						<?php foreach ( $modes as $mode ) : ?>
							<option value="<?php echo esc_attr( $mode['mode_id'] ); ?>"<?php selected( $mode['mode_id'], $first_mode['mode_id'] ); ?>><?php echo esc_html( $mode['name_fa'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="dzn-tuner__field">
					<label class="dzn-tuner__label" for="dzn-tuner-preset">کوک</label>
					<select id="dzn-tuner-preset" data-tuner-preset>
						<?php foreach ( $first_mode['presets'] as $preset ) : ?>
							<option value="<?php echo esc_attr( $preset['preset_id'] ); ?>"<?php selected( $preset['preset_id'], $first_preset['preset_id'] ); ?>><?php echo esc_html( $preset['name_fa'] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</section>
			<p class="dzn-tuner__message" data-tuner-preset-message role="status" aria-live="polite"></p>

			<section class="dzn-tuner__notes-section" aria-labelledby="dzn-tuner-notes-title">
				<h2 id="dzn-tuner-notes-title">نت‌های چهار سیم</h2>
				<p class="dzn-tuner__hint">پیش از آغاز شنیدن، هر چهار نت هدف را ببینید.</p>
				<ul id="dzn-tuner-notes" class="dzn-tuner__note-list" data-tuner-note-list>
					<?php foreach ( $units as $unit ) : ?>
						<li class="dzn-tuner__note-row" data-tuner-note-unit="<?php echo esc_attr( $unit['unit_id'] ); ?>">
							<span class="dzn-tuner__note-label"><?php echo esc_html( $unit['note_label_fa'] ); ?></span>
							<span class="dzn-tuner__unit-label"><?php echo esc_html( $unit['display_label'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
			<p class="dzn-tuner__perspective" id="dzn-tuner-perspective">زاویهٔ دید: <?php echo esc_html( $perspective ); ?></p>
			<p class="dzn-tuner__guidance" data-tuner-guidance>
				<span data-tuner-copy-isolated><?php echo esc_html( $copy['isolated_string'] ); ?></span>
				<span data-tuner-copy-verify><?php echo esc_html( $copy['verify_string_peg'] ); ?></span>
			</p>
			<p class="dzn-tuner__microphone-note">برای شنیدن، مرورگر اجازهٔ میکروفون را درخواست می‌کند. صدا ضبط یا ارسال نمی‌شود.</p>
		</details>
		<div class="dzn-tuner__live" data-tuner-live role="status" aria-live="polite" aria-atomic="true"></div>
		<noscript><p>برای استفاده از کوک‌سنج، جاوااسکریپت لازم است.</p></noscript>
	<?php endif; ?>
</main>
