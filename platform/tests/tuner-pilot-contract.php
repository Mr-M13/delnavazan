<?php
declare( strict_types=1 );

/**
 * DelKook tuner Phase 2 Setar pilot source contract.
 *
 * Static/offline verification of default-off gating, synthetic-only fixture
 * boundaries, Persian copy/accessibility markup, privacy constraints and
 * absence of a production rollout or data migration.
 */

$root = dirname( __DIR__, 2 );
$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};
$read = static function ( string $relative ) use ( $root, &$failures ): string {
	$path = $root . '/' . $relative;
	if ( ! is_file( $path ) ) {
		$failures[] = 'missing file ' . $relative;
		return '';
	}
	return (string) file_get_contents( $path );
};
$stripComments = static function ( string $source ): string {
	$stripped = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $source );
	return is_string( $stripped ) ? $stripped : $source;
};

$requiredFiles = array(
	'platform/src/Tuner/TunerFeatureFlags.php',
	'platform/src/Tuner/TunerCatalogue.php',
	'theme/inc/tuner.php',
	'theme/assets/js/tuner-pilot.js',
	'theme/assets/js/tuner/pilot-model.js',
	'theme/assets/css/tuner-pilot.css',
	'theme/template-parts/tuner/pilot.php',
	'platform/tests/fixtures/tuner-setar-pilot-draft.json',
	'platform/tests/fixtures/tuner-setar-pilot-projection.json',
	'docs/engineering/DELKOOK-TUNER-PHASE2-SETAR-PILOT-20261215.md',
);
foreach ( $requiredFiles as $relative ) {
	$assert( is_file( $root . '/' . $relative ), 'required Phase 2 file exists: ' . $relative );
}

$flags = $read( 'platform/src/Tuner/TunerFeatureFlags.php' );
$assert( str_contains( $flags, "const PILOT_ENABLED = 'DZN_TUNER_PILOT_ENABLED';" ), 'flag constant name' );
$assert( str_contains( $flags, "const PILOT_OPTION = 'dzn_tuner_pilot_enabled';" ), 'flag option name' );
$assert( str_contains( $flags, 'resolve( self::PILOT_ENABLED, false, self::PILOT_OPTION )' ), 'pilot defaults off' );
$assert( str_contains( $flags, "(string) \$value === '1'" ), 'option requires exact literal 1' );
$assert( str_contains( $flags, "'source' => 'constant'" ) && str_contains( $flags, "'source' => 'environment'" ) && str_contains( $flags, "'source' => 'application_option'" ) && str_contains( $flags, "'source' => 'default'" ), 'flag report sources' );

$functions = $read( 'theme/functions.php' );
$tunerPos = strpos( $functions, "/inc/tuner.php" );
$routesPos = strpos( $functions, "/inc/routes.php" );
$assert( false !== $tunerPos && false !== $routesPos && $tunerPos < $routesPos, 'tuner.php loads before routes.php' );

$routes = $read( 'theme/inc/routes.php' );
$assert( str_contains( $routes, "function_exists( 'dzn_theme_tuner_pilot_enabled' ) && dzn_theme_tuner_pilot_enabled()" ), 'tuner route only registered behind flag with standalone-test guard' );
$assert( str_contains( $routes, "\$routes[] = 'tuner';" ), 'tuner route appended conditionally' );
$assert( str_contains( $routes, "if ( 'tuner' === \$route ) { return 'کوک‌سنج سه‌تار – دلنوازان'; }" ), 'tuner pilot title' );
$assert( str_contains( $routes, "elseif ( 'tuner' === \$route && function_exists( 'dzn_theme_send_tuner_pilot_headers' ) )" ), 'tuner pilot headers branch' );
$assert( str_contains( $routes, "case 'tuner':" ) && str_contains( $routes, 'dzn_theme_render_tuner_route();' ), 'tuner renderer switch case' );
$assert( ! preg_match( "/'tuner'\s*=>/", $routes ), 'pilot route has no canonical entry' );
$assert( str_contains( $routes, "array( 'login', 'dashboard', 'student-portal', 'teacher-portal', 'teacher-invitation', 'student-account-claim', 'admin-operations', 'music-classroom' )" ), 'existing protected route list unchanged' );
$assert( ! str_contains( $routes, "'tuner', 'login'" ) && ! str_contains( $routes, "'music-classroom', 'tuner'" ), 'pilot does not alter existing public/protected lists' );

$themeTuner = $read( 'theme/inc/tuner.php' );
$assert( str_contains( $themeTuner, "if ( ! defined( 'ABSPATH' ) ) { exit; }" ), 'ABSPATH guard' );
$assert( str_contains( $themeTuner, 'TunerFeatureFlags::pilotEnabled()' ), 'theme delegates flag to platform' );
$assert( str_contains( $themeTuner, "header( 'X-Robots-Tag: noindex, nofollow', true );" ), 'pilot noindex header' );
$assert( str_contains( $themeTuner, "header( 'Cache-Control: no-store, private, max-age=0', true );" ), 'pilot no-store header' );
$assert( str_contains( $themeTuner, "header( 'Referrer-Policy: same-origin', true );" ), 'pilot referrer policy' );
$assert( str_contains( $themeTuner, "header( \"Content-Security-Policy: frame-ancestors 'self'\", true );" ), 'pilot frame ancestors' );
$assert( str_contains( $themeTuner, "if ( ! dzn_theme_is_route( 'tuner' ) )" ), 'assets enqueued only on tuner route' );
$assert( str_contains( $themeTuner, "wp_enqueue_style(\n\t\t'delnavazan-tuner-pilot'" ) || str_contains( $themeTuner, "'delnavazan-tuner-pilot'" ), 'tuner stylesheet handle' );
$assert( str_contains( $themeTuner, "'assets/js/tuner-pilot.js'" ), 'tuner module entry asset' );
$assert( str_contains( $themeTuner, "add_action( 'wp_enqueue_scripts', 'dzn_theme_enqueue_tuner_assets', 22 );" ), 'route-scoped asset hook' );
$assert( str_contains( $themeTuner, "add_filter( 'script_loader_tag', 'dzn_theme_tuner_script_module_tag', 10, 3 );" ), 'module script tag filter' );
$assert( str_contains( $themeTuner, '<script type="module" ' ), 'module type injection' );
$assert( ! str_contains( $themeTuner, 'get_permalink' ) && ! str_contains( $themeTuner, 'wp_nav_menu' ), 'pilot adds no navigation entry' );
$assert( str_contains( $themeTuner, 'dzn_theme_tuner_pilot_catalogue()' ), 'catalogue read through validator' );

$catalogue = $read( 'platform/src/Tuner/TunerCatalogue.php' );
foreach ( array( 'catalogue_not_teacher_approved', 'teacher_review_incomplete', 'instrument_must_be_preselected', 'illustration_not_reviewed', 'copy_contains_mechanical_instruction', 'invalid_or_duplicate_preset_id', 'duplicate_revision_id', 'unit_coverage_mismatch', 'unstable_unit_peg_mapping' ) as $code ) {
	$assert( str_contains( $catalogue, $code ), 'catalogue fail-closed code ' . $code );
}
$assert( str_contains( $catalogue, 'expected_unit_count' ) && str_contains( $catalogue, 'TuningMath::validatePresetRevision' ), 'catalogue reuses single authoritative revision validation' );
$assert( str_contains( $catalogue, "'/content/tuner/setar-approved.php'" ), 'approved data path is separate from tests' );
$deployment = $read( 'deployment/production-deploy.sh' );
$assert( str_contains( $deployment, 'platform/content' ), 'deployment package preserves platform/content approved catalogue source' );
$assert( str_contains( $catalogue, 'TARGET_FIELDS' ) && str_contains( $catalogue, 'projectTarget' ), 'catalogue projection uses explicit target allowlist' );
$assert( ! preg_match( '/INSERT\s+INTO|UPDATE\s+|DELETE\s+FROM|CREATE\s+TABLE/i', $catalogue ), 'no database writes in read-only catalogue' );

$draftPath = $root . '/platform/tests/fixtures/tuner-setar-pilot-draft.json';
$draft = json_decode( (string) @file_get_contents( $draftPath ), true );
$assert( is_array( $draft ), 'synthetic draft fixture parses' );
$assert( str_starts_with( (string) ( $draft['description'] ?? '' ), 'SYNTHETIC developer fixture' ), 'draft fixture clearly labelled synthetic' );
$assert( ( $draft['teacher_review']['reviewed_by'] ?? '' ) === 'fixture-synthetic-teacher', 'draft review identity is synthetic' );
$assert( count( $draft['modes'] ?? array() ) >= 2, 'synthetic fixture demonstrates a mode with multiple presets' );
$assert( count( $draft['modes'][0]['presets'] ?? array() ) >= 2, 'fixture demonstrates multiple presets in one mode' );
$assert( ! is_file( $root . '/platform/content/tuner/setar-approved.json' ), 'no synthetic/approved catalogue is shipped as production teacher data' );

$projection = json_decode( (string) @file_get_contents( $root . '/platform/tests/fixtures/tuner-setar-pilot-projection.json' ), true );
$assert( is_array( $projection ) && count( $projection['modes'][0]['presets'][0]['revision']['units'] ?? array() ) === 4, 'projection fixture has four units' );
$assert( ! str_contains( (string) @file_get_contents( $root . '/platform/tests/fixtures/tuner-setar-pilot-projection.json' ), 'reviewed_by' ), 'public projection fixture omits reviewer identity' );

$template = $read( 'theme/template-parts/tuner/pilot.php' );
foreach ( array(
	'data-dzn-tuner',
	'data-tuner-mode',
	'data-tuner-preset',
	'data-tuner-note-list',
	'data-tuner-stage',
	'dir="ltr"',
	'data-tuner-string',
	'data-tuner-peg',
	'data-tuner-unit-button',
	'data-tuner-target-note',
	'data-tuner-reference',
	'data-tuner-listen',
	'data-tuner-listening-status',
	'data-tuner-direction',
	'data-tuner-progress',
	'data-tuner-recheck',
	'data-tuner-advanced-toggle',
	'data-tuner-advanced',
	'data-tuner-target-hz',
	'data-tuner-measured-hz',
	'data-tuner-octave',
	'data-tuner-cents',
	'data-tuner-live',
	'aria-live="polite"',
	'aria-pressed="false"',
	'role="button"',
	'data-tuner-copy-isolated',
	'data-tuner-copy-verify',
	'بازبینی همهٔ سیم‌ها',
	'دستگاه یا آواز',
	'کوک',
	'پخش نت مرجع',
	'شروع شنیدن',
	'نمای پیشرفته',
	'۰ از ۴ سیم کوک شده',
) as $needle ) {
	$assert( str_contains( $template, $needle ), 'template contains ' . $needle );
}
$templateExec = $stripComments( $template );
$assert( ! preg_match( '/(tighten|loosen|turn the peg|clockwise|counterclockwise|بچرخان|سفت کن|شل کن)/iu', $templateExec ), 'template has no mechanical peg instructions' );
$assert( ! str_contains( $template, 'getUserMedia' ) && ! str_contains( $template, '<audio' ) && ! str_contains( $template, 'src="http' ), 'template performs no capture or external loading' );
$assert( ! str_contains( $template, 'https://' ) && ! str_contains( $template, 'http://' ), 'template has no external URLs' );
foreach ( array( 'data-tuner-peg', 'data-tuner-string', 'data-tuner-unit-button' ) as $marker ) {
	$matchedLine = false;
	foreach ( preg_split( '/\R/', $template ) as $line ) {
		if ( str_contains( $line, $marker ) && str_contains( $line, 'data-tuner-select=' ) ) {
			$matchedLine = true;
			break;
		}
	}
	$assert( $matchedLine, 'strings, pegs and list buttons share selector attribute: ' . $marker );
}
$assert( str_contains( $themeTuner, 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید' ) && str_contains( $themeTuner, 'سیم و گوشی مشخص‌شده را بررسی کنید' ), 'theme fallback copy matches teacher-review draft copy' );
$draftCopy = $draft['copy'] ?? array();
$assert( ( $draftCopy['isolated_string'] ?? '' ) === 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید', 'fixture isolated string copy exact' );
$assert( ( $draftCopy['verify_string_peg'] ?? '' ) === 'سیم و گوشی مشخص‌شده را بررسی کنید', 'fixture verify string peg copy exact' );
$assert( str_contains( $template, 'data-tuner-state="<?php echo $catalogue ? \'approved\' : \'unavailable\'; ?>"' ), 'template fails closed when catalogue absent' );
$assert( str_contains( $template, 'هیچ صدایی از میکروفون درخواست نمی‌شود' ), 'unavailable state avoids microphone request' );

$entry = $read( 'theme/assets/js/tuner-pilot.js' );
$entryExec = $stripComments( $entry );
foreach ( array( 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource', 'localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'MediaRecorder', 'AudioWorkletNode', 'getUserMedia' ) as $needle ) {
	$assert( ! str_contains( $entryExec, $needle ), 'pilot entry must not use network/persistence/capture API directly: ' . $needle );
}
foreach ( array( 'createPilotModel', 'TuningSession', 'CaptureController', 'ReferenceTonePlayer', 'createFrameAnalyzer', 'createDetectorAdapter' ) as $needle ) {
	$assert( str_contains( $entry, $needle ), 'pilot entry uses ' . $needle );
}
$referenceStart = strpos( $entry, 'function handleReferenceClick()' );
$referenceEnd = strpos( $entry, 'function stopCaptureForChange(' , $referenceStart ?: 0 );
$referenceBody = ( false !== $referenceStart && false !== $referenceEnd ) ? substr( $entry, $referenceStart, $referenceEnd - $referenceStart ) : '';
$assert( $referenceBody !== '' && str_contains( $referenceBody, 'referencePlayer.play(' ) && ! str_contains( $referenceBody, 'ensureCapture' ) && ! str_contains( $referenceBody, 'controller.start' ), 'reference tone path never requests microphone' );
$assert( str_contains( $entry, 'handleModeChange' ) && str_contains( $entry, 'handlePresetChange' ), 'mode and preset controls are separate handlers' );
$assert( str_contains( $entry, 'handleUnitSelect' ) && str_contains( $entry, 'session.selectUnit(' ), 'selecting a unit updates session without resetting progress' );
$assert( str_contains( $entry, 'session.recheckAll()' ), 'recheck all action drives session' );
$assert( str_contains( $entry, "addEventListener('pagehide'" ), 'entry stops audio on pagehide' );
$assert( str_contains( $entry, 'setPlaybackActive(true' ) && str_contains( $entry, 'setPlaybackActive(false' ), 'reference playback suppresses and settles tuning evidence' );
$assert( str_contains( $entry, "referencePlayer.isPlaying()" ) && str_contains( $entry, "stopReferenceForChange(" ), 'target changes stop overlapping reference playback' );
$assert( str_contains( $entry, "el.advancedPanel.hidden = expanded;" ), 'advanced view toggle is read-only and does not restart audio' );
foreach ( array( 'clockwise', 'counterclockwise', 'tighten', 'loosen', 'turn the peg', 'بچرخان', 'سفت کن', 'شل کن' ) as $needle ) {
	$assert( stripos( $entryExec, $needle ) === false, 'pilot entry must not emit mechanical instruction: ' . $needle );
}
$assert( ! preg_match( '/identif(y|ies)\s+string|string\s+identity\s+from\s+(sound|audio)/i', $entryExec ), 'UI never claims to identify the string from audio' );

$model = $read( 'theme/assets/js/tuner/pilot-model.js' );
foreach ( array( 'catalogue_not_teacher_approved', 'copy_not_teacher_reviewed', 'illustration_not_reviewed', 'unstable_unit_peg_mapping', 'server_browser_frequency_mismatch', 'presetCleared', 'incompatible_preset', 'formatProgressFa', 'noteLabelFa' ) as $needle ) {
	$assert( str_contains( $model, $needle ), 'pilot model contains ' . $needle );
}
$assert( str_contains( $model, 'PERSIAN_ACCIDENTAL_LABELS' ) || str_contains( $model, 'persianNoteLabel' ), 'pilot model shares fixed-do note labels' );

$css = $read( 'theme/assets/css/tuner-pilot.css' );
$assert( str_contains( $css, 'direction: rtl;' ), 'pilot root is RTL' );
$assert( str_contains( $css, '.dzn-tuner__stage {' ) && str_contains( $css, 'direction: ltr;' ), 'physical stage isolates fixed LTR orientation' );
$assert( str_contains( $css, ':focus-visible' ), 'visible keyboard focus styles' );
$assert( str_contains( $css, 'min-height: 3.25rem;' ), 'large touch target for unit buttons' );
$assert( str_contains( $css, '[data-unit-status="tuned"]' ) && str_contains( $css, '[data-unit-status="recheck"]' ), 'status text and visual treatment paired' );

$assert( ! is_file( $root . '/package.json' ) && ! is_file( $root . '/composer.json' ), 'no package manager/build pipeline introduced' );
// Schema 66 adds migration 103 (notification rule engine) on top of migration 101 (Academy Configuration Centre) and must not advance further without the matching migration contract.
$assert( preg_match( "/DZN_PLATFORM_SCHEMA_VERSION', '67'/", $read( 'platform/delnavazan-platform.php' ) ) === 1 && ! preg_match( '/DZN_PLATFORM_SCHEMA_VERSION.*(?:6[8-9]|[7-9][0-9])/', $read( 'platform/delnavazan-platform.php' ) ), 'current additive schema 67 must include the attendance correction migration' );

echo $failures
	? "tuner-pilot-contract failures:\n - " . implode( "\n - ", array_unique( $failures ) ) . "\n"
	: "tuner-pilot-contract: OK\n";
exit( $failures ? 1 : 0 );
