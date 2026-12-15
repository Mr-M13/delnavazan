<?php
declare( strict_types=1 );

/**
 * Offline tests for the feature-flagged Phase 2 Setar pilot: route gating,
 * title/canonical behaviour, asset gating, localized public-safe config and
 * fail-closed rendered states. No WordPress bootstrap or browser is needed.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'DZN_PLATFORM_DIR', dirname( __DIR__ ) );

class WP_Post {
	public $post_status;
	public function __construct( $post_status = 'publish' ) { $this->post_status = $post_status; }
}

$GLOBALS['dzn_tuner_filter_enabled'] = false;
$GLOBALS['dzn_tuner_catalogue_path_override'] = '';
$GLOBALS['dzn_tuner_actions'] = array();
$GLOBALS['dzn_tuner_enqueued'] = array();
$GLOBALS['dzn_tuner_localized'] = array();

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['dzn_tuner_actions'][] = array( $hook, $callback, $priority );
}
function add_filter( ...$args ) {}
function apply_filters( $tag, $value, ...$args ) {
	if ( 'dzn_theme_tuner_pilot_enabled' === $tag ) {
		return $GLOBALS['dzn_tuner_filter_enabled'];
	}
	if ( 'dzn_tuner_catalogue_path' === $tag && $GLOBALS['dzn_tuner_catalogue_path_override'] !== '' ) {
		return $GLOBALS['dzn_tuner_catalogue_path_override'];
	}
	return $value;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_unslash( $value ) { return $value; }
function status_header( $status ) {}
function home_url( $path = '' ) { return 'https://delnavazan.com' . $path; }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function selected( $selected, $current = true, $echo = true ) {
	$result = (string) $selected === (string) $current ? ' selected="selected"' : '';
	if ( $echo ) { echo $result; }
	return $result;
}
function get_page_by_path( $path ) { return null; }
function get_post_status( $post ) { return $post instanceof WP_Post ? $post->post_status : false; }
function dzn_theme_legal_pending_slug_for_path( $path ) { return ''; }
function get_template_directory() { return dirname( __DIR__, 2 ) . '/theme'; }
function get_theme_file_path( $relative = '' ) { return get_template_directory() . '/' . ltrim( (string) $relative, '/' ); }
function get_theme_file_uri( $relative = '' ) { return 'https://delnavazan.com/wp-content/themes/delnavazan/' . ltrim( (string) $relative, '/' ); }
function wp_get_theme() {
	return new class {
		public function get( $key ) { return '1.0.0'; }
	};
}
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
	$GLOBALS['dzn_tuner_enqueued'][ $handle ] = array( 'type' => 'style', 'src' => $src, 'version' => $ver );
}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
	$GLOBALS['dzn_tuner_enqueued'][ $handle ] = array( 'type' => 'script', 'src' => $src, 'version' => $ver, 'args' => $args );
}
function wp_localize_script( $handle, $object_name, $data ) {
	$GLOBALS['dzn_tuner_localized'][ $handle ] = array( 'object_name' => $object_name, 'data' => $data );
}

require_once dirname( __DIR__, 2 ) . '/platform/src/Tuner/TuningMath.php';
require_once dirname( __DIR__, 2 ) . '/platform/src/Tuner/TunerCatalogue.php';
require_once dirname( __DIR__, 2 ) . '/platform/src/Tuner/TunerFeatureFlags.php';
require_once dirname( __DIR__, 2 ) . '/theme/inc/tuner.php';
require_once dirname( __DIR__, 2 ) . '/theme/inc/routes.php';

use Delnavazan\Platform\Tuner\TunerCatalogue;

$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};
$request = static function ( string $path ): void {
	$_SERVER['REQUEST_URI'] = $path;
};

$request( '/tuner/' );
$GLOBALS['dzn_tuner_filter_enabled'] = false;
$assert( dzn_theme_tuner_pilot_enabled() === false, 'pilot flag off by default' );
$assert( dzn_theme_route() === '', 'flag off has no tuner route' );
$assert( dzn_theme_virtual_route_canonical() === '', 'flag off has no tuner canonical' );
$assert( dzn_theme_virtual_route_document_title( 'Base' ) === 'Base', 'flag off keeps base title' );

$GLOBALS['dzn_tuner_filter_enabled'] = true;
$assert( dzn_theme_tuner_pilot_enabled() === true, 'filter can enable pilot for internal testing' );
$assert( dzn_theme_route() === 'tuner', 'flag on resolves tuner route' );
$assert( dzn_theme_is_route( 'tuner' ) === true, 'flag on is route' );
$assert( dzn_theme_virtual_route_canonical() === '', 'pilot route is non-indexable and owns no canonical' );
$assert( dzn_theme_virtual_route_document_title( 'Base' ) === 'کوک‌سنج سه‌تار – دلنوازان', 'pilot document title' );

$request( '/enrol/' );
$assert( dzn_theme_route() === 'booking', 'existing booking alias unchanged' );
$assert( dzn_theme_virtual_route_canonical() === 'https://delnavazan.com/enrol/', 'existing canonical unchanged' );
$request( '/login/' );
$assert( dzn_theme_virtual_route_canonical() === '', 'protected route canonical unchanged' );

/* Asset gating and localized config. */
$request( '/tuner/' );
$GLOBALS['dzn_tuner_filter_enabled'] = false;
$GLOBALS['dzn_tuner_enqueued'] = array();
dzn_theme_enqueue_tuner_assets();
$assert( $GLOBALS['dzn_tuner_enqueued'] === array(), 'flag off enqueues no tuner assets' );

$GLOBALS['dzn_tuner_filter_enabled'] = true;
$GLOBALS['dzn_tuner_enqueued'] = array();
$GLOBALS['dzn_tuner_localized'] = array();
$GLOBALS['dzn_tuner_catalogue_path_override'] = sys_get_temp_dir() . '/dzn-missing-tuner-config-' . bin2hex( random_bytes( 4 ) ) . '.php';
TunerCatalogue::clearCache();
dzn_theme_enqueue_tuner_assets();
$assert( isset( $GLOBALS['dzn_tuner_enqueued']['delnavazan-tuner-pilot'] ), 'flag on enqueues route assets' );
$assert( isset( $GLOBALS['dzn_tuner_localized']['delnavazan-tuner-pilot'] ), 'flag on localizes config' );
$localized = $GLOBALS['dzn_tuner_localized']['delnavazan-tuner-pilot'];
$assert( $localized['object_name'] === 'dznTunerPilot', 'localized object name' );
$assert( $localized['data']['mode'] === 'pilot', 'pilot config mode' );
$assert( $localized['data']['windowSize'] === 4096 && $localized['data']['frameCadenceMs'] === 50, 'pilot buffer and cadence' );
$assert( $localized['data']['catalogue'] === null, 'absent approved catalogue projects null' );
$GLOBALS['dzn_tuner_catalogue_path_override'] = '';
TunerCatalogue::clearCache();
$GLOBALS['dzn_tuner_enqueued'] = array();
$GLOBALS['dzn_tuner_localized'] = array();
dzn_theme_enqueue_tuner_assets();
$localizedApproved = $GLOBALS['dzn_tuner_localized']['delnavazan-tuner-pilot'] ?? array();
$activeCatalogue = $localizedApproved['data']['catalogue'] ?? null;
$assert( is_array( $activeCatalogue ) && ( $activeCatalogue['teacher_approved'] ?? false ) === true, 'shipped unlisted pilot catalogue projects approved payload' );
$assert( ( $activeCatalogue['modes'][0]['presets'][0]['preset_id'] ?? '' ) === 'shur-doo-sol-doo-doo', 'shipped unlisted pilot catalogue selects Shur preset' );
$activeEncoded = json_encode( $activeCatalogue, JSON_UNESCAPED_UNICODE );
foreach ( array( 'Hamed', 'owner_pilot_approval', 'owner_confirmation', 'teacher_verification_pending', '"teacher_review"' ) as $privateKey ) {
	$assert( ! str_contains( (string) $activeEncoded, $privateKey ), 'shipped pilot browser payload omits private metadata: ' . $privateKey );
}
$assert( dzn_theme_tuner_script_module_tag( '<script src="x.js" id="a"></script>', 'other', 'x.js' ) === '<script src="x.js" id="a"></script>', 'other script tags unchanged' );
$moduleTag = dzn_theme_tuner_script_module_tag( '<script src="x.js" id="a"></script>', 'delnavazan-tuner-pilot', 'x.js' );
$assert( str_contains( $moduleTag, '<script type="module" ' ), 'tuner script is a module' );

/* Copy and messages: exact guidance, accidentals, no mechanical directions. */
$messages = dzn_theme_tuner_messages();
foreach ( array( 'micDenied', 'micNoDevice', 'micBusy', 'micSuspended', 'micInsecure', 'micInterrupted', 'micUnavailable', 'belowTarget', 'aboveTarget', 'inTolerance', 'tuned', 'recheckAll' ) as $key ) {
	$assert( isset( $messages[ $key ] ) && is_string( $messages[ $key ] ) && $messages[ $key ] !== '', 'message exists: ' . $key );
}
$assert( count( array_unique( array( $messages['micDenied'], $messages['micNoDevice'], $messages['micBusy'], $messages['micSuspended'], $messages['micInsecure'], $messages['micInterrupted'], $messages['micUnavailable'] ) ) ) === 7, 'microphone failures remain distinct' );
foreach ( $messages as $key => $message ) {
	$assert( ! preg_match( '/(tighten|loosen|turn the peg|clockwise|counterclockwise|بچرخان|سفت کن|شل کن)/iu', $message ), 'no mechanical instruction in message ' . $key );
}
$assert( dzn_theme_tuner_persian_index( 2 ) === '۲', 'Persian index' );

$projection = TunerCatalogue::loadOrFail( __DIR__ . '/fixtures/tuner-setar-pilot-draft.json' );
$config = dzn_theme_tuner_scripts_config( $projection );
$assert( $config['catalogue'] === $projection, 'config carries public-safe projection' );
$encodedConfig = json_encode( $config, JSON_UNESCAPED_UNICODE );
$assert( ! str_contains( $encodedConfig, 'reviewed_by' ) && ! str_contains( $encodedConfig, 'reviewed_at' ), 'config omits internal reviewer identities' );
$assert( $config['copy']['isolated_string'] === 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید', 'isolated string copy' );
$assert( $config['copy']['verify_string_peg'] === 'سیم و گوشی مشخص‌شده را بررسی کنید', 'verify string peg copy' );

/* Approved template renders the complete accessible shell. */
$render = static function ( ?array $catalogue ): string {
	$args = array( 'catalogue' => $catalogue );
	ob_start();
	include dirname( __DIR__, 2 ) . '/theme/template-parts/tuner/pilot.php';
	return (string) ob_get_clean();
};
$shippedHtml = $render( $activeCatalogue );
$assert( str_contains( $shippedHtml, 'data-tuner-state="approved"' ) && str_contains( $shippedHtml, 'data-tuner-listen' ), 'shipped catalogue renders working signed-out pilot controls' );
$assert( str_contains( $shippedHtml, 'شور ـ دو، سل، دو، دو' ), 'shipped catalogue renders exact preset name' );
$assert( str_contains( $shippedHtml, 'سیم ۱ — سیم سفید' ) && str_contains( $shippedHtml, 'سیم ۴ — سیم بم' ), 'shipped catalogue renders numbered string choices' );
$html = $render( $projection );
$assert( str_contains( $html, 'data-tuner-state="approved"' ), 'approved state attribute' );
$assert( substr_count( $html, 'data-tuner-string' ) === 4, 'four string SVG groups' );
$assert( substr_count( $html, 'data-tuner-peg' ) === 4, 'four peg SVG groups' );
$assert( substr_count( $html, 'data-tuner-unit-button' ) === 4, 'four large keyboard list buttons' );
$assert( substr_count( $html, 'data-tuner-note-unit=' ) === 4, 'all four target notes shown before listening' );
$assert( str_contains( $html, 'data-tuner-stage' ) && str_contains( $html, 'dir="ltr"' ), 'fixed physical stage is isolated LTR' );
$assert( str_contains( $html, 'دو بکار' ), 'target note label shown' );
$assert( str_contains( $html, 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید' ), 'isolated guidance rendered' );
$assert( str_contains( $html, 'سیم و گوشی مشخص‌شده را بررسی کنید' ), 'verify guidance rendered' );
$assert( str_contains( $html, '۰ از ۴ سیم کوک شده' ), 'initial Persian progress rendered' );
$assert( str_contains( $html, 'data-tuner-reference' ), 'reference tone control rendered' );
$assert( str_contains( $html, 'data-tuner-listen' ), 'listening control rendered' );
$assert( str_contains( $html, 'data-tuner-recheck' ), 'recheck control rendered' );
$assert( str_contains( $html, 'data-tuner-advanced' ) && str_contains( $html, 'hidden' ), 'advanced panel starts hidden' );
$assert( str_contains( $html, 'data-tuner-target-hz' ), 'advanced target Hz available read-only' );
$assert( str_contains( $html, 'role="status"' ) && str_contains( $html, 'aria-live="polite"' ), 'polite live status region present' );
$assert( ! preg_match( '/(tighten|loosen|turn the peg|clockwise|counterclockwise|بچرخان|سفت کن|شل کن)/iu', $html ), 'rendered pilot copy has no mechanical instruction' );
/* Missing catalogue fails closed with no audio controls. */
$htmlUnavailable = $render( null );
$assert( str_contains( $htmlUnavailable, 'data-tuner-state="unavailable"' ), 'unavailable state fails closed' );
$assert( ! str_contains( $htmlUnavailable, 'data-tuner-listen' ), 'unavailable state has no listen control' );
$assert( ! str_contains( $htmlUnavailable, 'data-tuner-reference' ), 'unavailable state has no reference control' );
$assert( ! str_contains( $htmlUnavailable, 'data-tuner-string' ), 'unavailable state has no SVG string controls' );
$assert( str_contains( $htmlUnavailable, 'هیچ صدایی از میکروفون درخواست نمی‌شود' ), 'unavailable state declares no microphone request' );

/* The theme loader honours a valid approved wrapper and fails closed for
 * missing, invalid and unapproved catalogue data. */
$withCatalogue = static function ( string $path, callable $assertion ) use ( &$failures, $render ): void {
	$GLOBALS['dzn_tuner_catalogue_path_override'] = $path;
	TunerCatalogue::clearCache();
	$loaded = dzn_theme_tuner_pilot_catalogue();
	$html = $render( $loaded );
	$assertion( $loaded, $html );
	$GLOBALS['dzn_tuner_catalogue_path_override'] = '';
};

$withCatalogue( __DIR__ . '/fixtures/tuner-setar-pilot-approved.php', static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( ! is_array( $loaded ) || ( $loaded['teacher_approved'] ?? false ) !== true ) { $failures[] = 'valid approved wrapper loads through theme loader'; return; }
	if ( ! str_contains( $html, 'data-tuner-state="approved"' ) || ! str_contains( $html, 'data-tuner-listen' ) ) { $failures[] = 'valid approved catalogue renders working controls'; }
	if ( str_contains( $html, 'reviewed_by' ) || str_contains( json_encode( $loaded, JSON_UNESCAPED_UNICODE ), 'reviewed_by' ) ) { $failures[] = 'browser payload omits reviewer identity'; }
} );
$withCatalogue( sys_get_temp_dir() . '/dzn-missing-tuner-pilot-' . bin2hex( random_bytes( 4 ) ) . '.php', static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( $loaded !== null ) { $failures[] = 'missing approved catalogue returns null'; }
	if ( ! str_contains( $html, 'data-tuner-state="unavailable"' ) || str_contains( $html, 'data-tuner-listen' ) || str_contains( $html, 'data-tuner-reference' ) ) { $failures[] = 'missing catalogue renders unavailable without audio controls'; }
} );
$invalidPath = sys_get_temp_dir() . '/dzn-invalid-tuner-pilot-' . bin2hex( random_bytes( 4 ) ) . '.json';
file_put_contents( $invalidPath, '{not json' );
$withCatalogue( $invalidPath, static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( $loaded !== null ) { $failures[] = 'invalid approved catalogue returns null'; }
	if ( ! str_contains( $html, 'data-tuner-state="unavailable"' ) || str_contains( $html, 'data-tuner-listen' ) ) { $failures[] = 'invalid catalogue renders unavailable without audio controls'; }
} );
unlink( $invalidPath );
$unapprovedPath = sys_get_temp_dir() . '/dzn-unapproved-tuner-pilot-' . bin2hex( random_bytes( 4 ) ) . '.php';
file_put_contents( $unapprovedPath, "<?php\nreturn array( 'schema_version' => 1, 'status' => 'draft' );\n" );
$withCatalogue( $unapprovedPath, static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( $loaded !== null ) { $failures[] = 'unapproved approved catalogue returns null'; }
	if ( ! str_contains( $html, 'data-tuner-state="unavailable"' ) || str_contains( $html, 'data-tuner-listen' ) ) { $failures[] = 'unapproved catalogue renders unavailable without audio controls'; }
} );
unlink( $unapprovedPath );

/* Shur preset candidate: pending source fails closed; after teacher approval
 * it renders four distinct physical strings/pegs, including separate
 * selectable C3 units for سیم مشتاق and سیم بم, without private metadata. */
$shurPendingPath = dirname( __DIR__ ) . '/content/tuner/setar-shur-doo-sol-doo-doo-pending.php';
$withCatalogue( $shurPendingPath, static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( $loaded !== null ) { $failures[] = 'pending Shur preset fails closed through theme loader'; }
	if ( ! str_contains( $html, 'data-tuner-state="unavailable"' ) || str_contains( $html, 'data-tuner-listen' ) || str_contains( $html, 'data-tuner-string' ) ) { $failures[] = 'pending Shur preset renders unavailable without audio controls'; }
} );
$shurDoc = require $shurPendingPath;
$shurDoc['status'] = 'teacher_approved';
$shurDoc['teacher_review'] = array(
	'teacher_approved' => true,
	'copy_reviewed' => true,
	'illustration_reviewed' => true,
	'reviewed_by' => 'pending-shur-teacher',
	'reviewed_at' => '2026-12-15',
);
$shurDoc['illustration']['reviewed'] = true;
$shurDoc['copy']['teacher_reviewed'] = true;
$shurApprovedTemp = sys_get_temp_dir() . '/dzn-shur-approved-' . bin2hex( random_bytes( 4 ) ) . '.php';
file_put_contents( $shurApprovedTemp, "<?php\nreturn " . var_export( $shurDoc, true ) . ";\n" );
$withCatalogue( $shurApprovedTemp, static function ( ?array $loaded, string $html ) use ( &$failures ): void {
	if ( ! is_array( $loaded ) || ( $loaded['teacher_approved'] ?? false ) !== true ) { $failures[] = 'approved-shape Shur preset loads through theme loader'; return; }
	$encoded = json_encode( $loaded, JSON_UNESCAPED_UNICODE );
	if ( str_contains( $html, 'data-tuner-state="approved"' ) !== true || ! str_contains( $html, 'شور ـ دو، سل، دو، دو' ) ) { $failures[] = 'Shur template shows exact preset name in approved state'; }
	foreach ( array( 'سیم سفید', 'سیم زرد', 'سیم مشتاق', 'سیم بم' ) as $label ) {
		if ( ! str_contains( $html, $label ) ) { $failures[] = 'Shur template shows string label ' . $label; }
	}
	foreach ( array( 'setar-string-1', 'setar-string-2', 'setar-string-3', 'setar-string-4' ) as $unitId ) {
		if ( substr_count( $html, 'data-tuner-select="' . $unitId . '"' ) !== 3 ) { $failures[] = 'Shur template renders peg, string and list controls for ' . $unitId; }
		if ( substr_count( $html, 'data-unit-id="' . $unitId . '"' ) !== 3 ) { $failures[] = 'Shur template renders peg/string/list controls for ' . $unitId; }
	}
	foreach ( array( 'setar-peg-1', 'setar-peg-2', 'setar-peg-3', 'setar-peg-4' ) as $pegId ) {
		if ( ! str_contains( $html, 'data-peg-id="' . $pegId . '"' ) ) { $failures[] = 'Shur template renders peg id ' . $pegId; }
	}
	if ( substr_count( $html, 'data-tuner-peg' ) !== 4 || substr_count( $html, 'data-tuner-string' ) !== 4 || substr_count( $html, 'data-tuner-unit-button' ) !== 4 ) { $failures[] = 'Shur template keeps four separate pegs, SVG strings and buttons'; }
	if ( ! str_contains( $html, '261.63' ) ) { $failures[] = 'Shur template advanced target shows rounded C4 display Hz'; }
	if ( str_contains( (string) $encoded, 'Hamed' ) || str_contains( (string) $encoded, 'owner_confirmation' ) || str_contains( (string) $encoded, 'pending-shur-teacher' ) || str_contains( (string) $encoded, 'teacher_verification_pending' ) ) { $failures[] = 'Shur browser payload omits owner/reviewer/pending metadata'; }
} );
unlink( $shurApprovedTemp );

if ( $failures ) {
	fwrite( STDERR, "tuner-pilot-unit failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-pilot-unit: OK\n";
