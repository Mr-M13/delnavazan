<?php
declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once __DIR__ . '/../src/Tuner/TuningMath.php';
require_once __DIR__ . '/../src/Tuner/TunerCatalogue.php';

use Delnavazan\Platform\Tuner\TunerCatalogue;
use Delnavazan\Platform\Tuner\TuningMath;

$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};
$expectCode = static function ( callable $fn, string $code, string $label ) use ( &$failures ): void {
	try {
		$fn();
		$failures[] = $label . ' (no exception)';
	} catch ( \InvalidArgumentException $error ) {
		if ( $error->getMessage() !== $code ) {
			$failures[] = $label . ' (got ' . $error->getMessage() . ', expected ' . $code . ')';
		}
	}
};

$fixturePath = __DIR__ . '/fixtures/tuner-setar-pilot-draft.json';
$raw = json_decode( (string) file_get_contents( $fixturePath ), true, 512, JSON_THROW_ON_ERROR );
$clone = static function ( callable $mutator ) use ( $raw ): array {
	$doc = $raw;
	$mutator( $doc );
	return $doc;
};

$projection = TunerCatalogue::loadOrFail( $fixturePath );
$assert( $projection['schema_version'] === 1, 'schema version' );
$assert( $projection['teacher_approved'] === true, 'projection approved' );
$assert( $projection['instrument']['preselected'] === true, 'instrument preselected' );
$assert( $projection['instrument']['string_count'] === 4, 'four strings' );
$assert( $projection['illustration']['orientation'] === 'fixed' && $projection['illustration']['reviewed'] === true, 'fixed reviewed illustration' );
$assert( $projection['copy']['teacher_reviewed'] === true, 'reviewed copy' );
$assert( count( $projection['modes'] ) === 2, 'two modes' );
$assert( $projection['modes'][0]['mode_id'] === 'fixture-dastgah-shur', 'first mode id' );
$assert( count( $projection['modes'][0]['presets'] ) === 2, 'two presets in shur' );
$assert( $projection['modes'][1]['mode_id'] === 'fixture-dastgah-mahur', 'second mode id' );

$first = $projection['modes'][0]['presets'][0];
$assert( $first['preset_id'] === 'fixture-shur-standard', 'first preset id' );
$assert( $first['revision_id'] === 'fixture-shur-standard-r1', 'first revision id' );
$assert( count( $first['revision']['units'] ) === 4, 'four units' );
$mapping = array();
foreach ( $first['revision']['units'] as $unit ) {
	$mapping[ $unit['unit_id'] ] = $unit['peg_id'];
	$assert(
		abs( (float) $unit['resolved_hz'] - TuningMath::targetHz( $unit['target'] ) ) < 1e-9,
		'resolved hz agrees with math for ' . $unit['unit_id']
	);
}
$assert( ( $mapping['setar-string-4'] ?? '' ) === 'setar-peg-4', 'string 4 maps peg 4' );
$assert( ( $mapping['setar-string-1'] ?? '' ) === 'setar-peg-1', 'string 1 maps peg 1' );
$labels = array();
foreach ( $first['revision']['units'] as $unit ) {
	$labels[ $unit['unit_id'] ] = $unit['note_label_fa'];
}
$assert( $labels['setar-string-4'] === 'دو بکار', 'C4 label' );
$assert( $labels['setar-string-3'] === 'سل بکار', 'G3 label' );

$koron = $projection['modes'][0]['presets'][1];
$assert( $koron['revision_id'] === 'fixture-shur-koron-r1', 'koron revision' );
$assert( str_contains( (string) $koron['revision']['units'][3]['note_label_fa'], 'کرن' ), 'koron written label' );
$mahur = $projection['modes'][1]['presets'][0];
$assert( str_contains( (string) $mahur['revision']['units'][2]['note_label_fa'], 'دیز' ), 'sharp written label' );

$assert( TunerCatalogue::defaultPath() === dirname( __DIR__ ) . '/content/tuner/setar-approved.php', 'default approved path is server-only PHP wrapper' );
$assert( is_file( dirname( __DIR__ ) . '/content/tuner/.htaccess' ), 'tuner content directory has deny-all guard' );
// The unlisted pilot activates the Shur preset through the default
// server-only PHP wrapper; private owner/reviewer metadata stays server-side.
$activePath = dirname( __DIR__ ) . '/content/tuner/setar-approved.php';
$assert( is_file( $activePath ), 'default approved wrapper exists for unlisted pilot' );
TunerCatalogue::clearCache();
$activeProjection = TunerCatalogue::load();
$assert( is_array( $activeProjection ) && ( $activeProjection['teacher_approved'] ?? false ) === true, 'default approved wrapper loads validated projection' );
$activePreset = $activeProjection['modes'][0]['presets'][0] ?? array();
$assert( ( $activePreset['preset_id'] ?? '' ) === 'shur-doo-sol-doo-doo' && ( $activePreset['revision_id'] ?? '' ) === 'shur-doo-sol-doo-doo-r1', 'active unlisted preset identity' );
$activeUnits = $activePreset['revision']['units'] ?? array();
$assert( count( $activeUnits ) === 4, 'active unlisted preset has four strings' );
$assert( ( $activeUnits[0]['unit_id'] ?? '' ) === 'setar-string-1' && ( $activeUnits[0]['display_label'] ?? '' ) === 'سیم ۱ — سیم سفید', 'active unlisted string 1 label' );
$assert( ( $activeUnits[3]['unit_id'] ?? '' ) === 'setar-string-4' && ( $activeUnits[3]['display_label'] ?? '' ) === 'سیم ۴ — سیم بم', 'active unlisted string 4 label' );
$assert( $activeUnits[2]['resolved_hz'] === $activeUnits[3]['resolved_hz'] && $activeUnits[2]['unit_id'] !== $activeUnits[3]['unit_id'], 'active unlisted unison strings stay separately selectable' );
$activePayload = json_encode( $activeProjection, JSON_UNESCAPED_UNICODE );
foreach ( array( 'Hamed', 'owner_pilot_approval', 'owner_confirmation', 'teacher_verification_pending', '"teacher_review"', 'reviewed_by' ) as $privateKey ) {
	$assert( ! str_contains( (string) $activePayload, $privateKey ), 'active unlisted browser projection omits private metadata: ' . $privateKey );
}
$assert( TunerCatalogue::defaultPath() !== dirname( __DIR__ ) . '/content/tuner/setar-shur-doo-sol-doo-doo-pending.php', 'pending source is not the active path' );

// Valid approved data also loads through a server-only PHP wrapper fixture.
TunerCatalogue::clearCache();
$approvedFixturePath = __DIR__ . '/fixtures/tuner-setar-pilot-approved.php';
$approvedFixtureProjection = TunerCatalogue::load( $approvedFixturePath );
$assert( is_array( $approvedFixtureProjection ) && ( $approvedFixtureProjection['teacher_approved'] ?? false ) === true, 'valid approved wrapper fixture loads' );
$assert( $approvedFixtureProjection['modes'][0]['presets'][0]['revision_id'] === 'fixture-shur-standard-r1', 'approved fixture projects reviewed revision' );
$encodedApprovedFixture = json_encode( $approvedFixtureProjection, JSON_UNESCAPED_UNICODE );
$assert( ! str_contains( (string) $encodedApprovedFixture, 'reviewed_by' ) && ! str_contains( (string) $encodedApprovedFixture, 'reviewed_at' ) && ! str_contains( (string) $encodedApprovedFixture, '"teacher_review"' ), 'approved projection strips private review metadata' );
$assert( ! str_contains( (string) $encodedApprovedFixture, 'fixture-synthetic-teacher' ) && ! str_contains( (string) $encodedApprovedFixture, 'SYNTHETIC developer fixture' ), 'approved projection omits fixture provenance and reviewer names' );
$unapprovedFile = sys_get_temp_dir() . '/dzn-unapproved-tuner-catalogue-' . bin2hex( random_bytes( 4 ) ) . '.php';
file_put_contents( $unapprovedFile, "<?php\nreturn array( 'schema_version' => 1, 'status' => 'draft' );\n" );
$assert( TunerCatalogue::load( $unapprovedFile ) === null, 'unapproved wrapper fails closed' );
unlink( $unapprovedFile );
$assert( str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/content/tuner/.htaccess' ), 'Require all denied' ), 'deny-all guard active' );
$assert( TunerCatalogue::load( sys_get_temp_dir() . '/dzn-missing-tuner-catalogue-' . bin2hex( random_bytes( 4 ) ) . '.json' ) === null, 'missing file fails closed' );
$badFile = sys_get_temp_dir() . '/dzn-invalid-tuner-catalogue-' . bin2hex( random_bytes( 4 ) ) . '.json';
file_put_contents( $badFile, '{not json' );
$assert( TunerCatalogue::load( $badFile ) === null, 'invalid JSON fails closed' );
unlink( $badFile );

// A PHP wrapper file is supported for server-only production data; direct
// HTTP requests execute it rather than disclosing source, and .htaccess denies
// access. Loading caches one validated snapshot until the file changes/clears.
$wrapper = sys_get_temp_dir() . '/dzn-approved-tuner-catalogue-' . bin2hex( random_bytes( 4 ) ) . '.php';
$wrapperSource = "<?php\n\$GLOBALS['dzn_tuner_catalogue_requires'] = ( \$GLOBALS['dzn_tuner_catalogue_requires'] ?? 0 ) + 1;\nreturn json_decode( (string) file_get_contents( " . var_export( $fixturePath, true ) . " ), true, 512, JSON_THROW_ON_ERROR );\n";
file_put_contents( $wrapper, $wrapperSource );
TunerCatalogue::clearCache();
$GLOBALS['dzn_tuner_catalogue_requires'] = 0;
$wrappedFirst = TunerCatalogue::load( $wrapper );
$wrappedSecond = TunerCatalogue::load( $wrapper );
$assert( $wrappedFirst === $projection && $wrappedSecond === $projection, 'PHP wrapper projects the validated catalogue' );
$assert( $GLOBALS['dzn_tuner_catalogue_requires'] === 1, 'validated catalogue snapshot is cached per request' );
TunerCatalogue::clearCache();
TunerCatalogue::load( $wrapper );
$assert( $GLOBALS['dzn_tuner_catalogue_requires'] === 2, 'clearing cache reloads the wrapper' );
unlink( $wrapper );

// Extra target fields are never forwarded to the browser projection.
$withExtra = $clone( static function ( array &$d ): void {
	$d['modes'][0]['presets'][0]['units'][0]['target']['harmless_extra'] = 'PRESENT';
	$d['modes'][0]['presets'][0]['units'][0]['target']['reviewer_identity'] = 'private';
} );
$filteredProjection = TunerCatalogue::project( $withExtra );
$filteredTarget = $filteredProjection['modes'][0]['presets'][0]['revision']['units'][0]['target'];
$assert( ! array_key_exists( 'harmless_extra', $filteredTarget ), 'extra target field stripped' );
$assert( ! array_key_exists( 'reviewer_identity', $filteredTarget ), 'private target field stripped' );
$assert( array_keys( $filteredTarget ) === array( 'base_note', 'octave', 'accidental', 'teacher_approved' ), 'explicit target allowlist keys' );
$assert( json_decode( (string) file_get_contents( __DIR__ . '/fixtures/tuner-setar-pilot-projection.json' ), true, 512, JSON_THROW_ON_ERROR ) === $filteredProjection, 'allowlisted projection matches committed fixture' );

// Optional tighter per-unit frequency bounds are exposed and validated.
$boundedDoc = $clone( static function ( array &$d ): void {
	$d['modes'][0]['presets'][0]['units'][3]['min_hz'] = 400;
	$d['modes'][0]['presets'][0]['units'][3]['max_hz'] = 450;
} );
$boundedProjection = TunerCatalogue::project( $boundedDoc );
$boundedUnit = $boundedProjection['modes'][0]['presets'][0]['revision']['units'][3];
$assert( $boundedUnit['min_hz'] === 400 && $boundedUnit['max_hz'] === 450, 'unit bounds projected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][0]['units'][3]['min_hz'] = 50; } ) ), 'unit_range_outside_approved_range', 'unit bounds outside approved range rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][0]['units'][3]['min_hz'] = 500; $d['modes'][0]['presets'][0]['units'][3]['max_hz'] = 600; } ) ), 'target_outside_approved_range', 'unit bounds excluding target rejected' );

$assert( json_decode( (string) file_get_contents( __DIR__ . '/fixtures/tuner-setar-pilot-projection.json' ), true, 512, JSON_THROW_ON_ERROR ) === $projection, 'committed projection fixture matches server projection' );

$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['status'] = 'draft'; } ) ), 'catalogue_not_teacher_approved', 'draft status rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['teacher_review']['copy_reviewed'] = false; } ) ), 'teacher_review_incomplete', 'unreviewed copy metadata rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['teacher_review']['illustration_reviewed'] = false; } ) ), 'teacher_review_incomplete', 'unreviewed illustration metadata rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['instrument']['preselected'] = false; } ) ), 'instrument_must_be_preselected', 'unselected instrument rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['illustration']['orientation'] = 'mirrored'; } ) ), 'illustration_not_reviewed', 'unfixed orientation rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['copy']['isolated_string'] = 'سیم را بچرخان'; } ) ), 'copy_contains_mechanical_instruction', 'mechanical copy rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { array_pop( $d['modes'][0]['presets'][0]['units'] ); } ) ), 'unit_coverage_mismatch', 'missing unit rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][1]['preset_id'] = $d['modes'][0]['presets'][0]['preset_id']; } ) ), 'invalid_or_duplicate_preset_id', 'duplicate preset rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][0]['revision_id'] = $d['modes'][0]['presets'][1]['revision_id']; } ) ), 'duplicate_revision_id', 'duplicate revision rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][0]['units'][0]['target']['teacher_approved'] = false; } ) ), 'target_not_teacher_approved', 'unapproved unit target rejected' );
$expectCode( static fn () => TunerCatalogue::project( $clone( static function ( array &$d ): void { $d['modes'][0]['presets'][0]['units'][0]['target']['target_hz'] = 0; } ) ), 'invalid_target_hz', 'zero target Hz rejected' );
$expectCode(
	static fn () => TunerCatalogue::project(
		$clone(
			static function ( array &$d ): void {
				$u0 = $d['modes'][0]['presets'][1]['units'][0]['peg_id'];
				$d['modes'][0]['presets'][1]['units'][0]['peg_id'] = $d['modes'][0]['presets'][1]['units'][1]['peg_id'];
				$d['modes'][0]['presets'][1]['units'][1]['peg_id'] = $u0;
			}
		)
	),
	'unstable_unit_peg_mapping',
	'unstable variant mapping rejected'
);
$expectCode(
	static fn () => TunerCatalogue::project(
		$clone(
			static function ( array &$d ): void {
				// Same unit->peg pairs but a different physical order in the
				// second preset is not a stable variant presentation order.
				$d['modes'][0]['presets'][1]['units'] = array(
					$d['modes'][0]['presets'][1]['units'][1],
					$d['modes'][0]['presets'][1]['units'][0],
					$d['modes'][0]['presets'][1]['units'][2],
					$d['modes'][0]['presets'][1]['units'][3],
				);
			}
		)
	),
	'unstable_unit_peg_mapping',
	'reordered unit presentation across presets rejected'
);

// Shur «دو، سل، دو، دو» preset candidate: pending review fails closed,
// calculations use TuningMath with explicit A4=440, and strings 3/4 remain
// separately addressable C3 units despite their identical target frequency.
$shurPendingPath = dirname( __DIR__ ) . '/content/tuner/setar-shur-doo-sol-doo-doo-pending.php';
$assert( is_file( $shurPendingPath ), 'Shur preset candidate source exists' );
$assert( TunerCatalogue::defaultPath() !== $shurPendingPath, 'pending preset is not the active approved path' );
TunerCatalogue::clearCache();
$assert( TunerCatalogue::load( $shurPendingPath ) === null, 'pending Shur preset fails closed until teacher approval' );
$shurPending = require $shurPendingPath;
$assert( is_array( $shurPending ) && $shurPending['status'] === 'pending_teacher_review', 'Shur preset is explicitly pending review' );
$assert( ( $shurPending['owner_confirmation']['confirmed_by'] ?? '' ) === 'Hamed' && ( $shurPending['owner_confirmation']['strings_3_and_4_unison_c3'] ?? false ) === true, 'Hamed unison confirmation recorded in preset source' );
$expectCode( static fn () => TunerCatalogue::project( $shurPending ), 'catalogue_not_teacher_approved', 'pending Shur preset rejected by projection' );
$shurApproved = $shurPending;
$shurApproved['status'] = 'teacher_approved';
$shurApproved['teacher_review'] = array(
	'teacher_approved' => true,
	'copy_reviewed' => true,
	'illustration_reviewed' => true,
	'reviewed_by' => 'pending-test-teacher',
	'reviewed_at' => '2026-12-15',
);
$shurApproved['illustration']['reviewed'] = true;
$shurApproved['copy']['teacher_reviewed'] = true;
$shurProjection = TunerCatalogue::project( $shurApproved );
$shurPreset = $shurProjection['modes'][0]['presets'][0];
$assert( $shurProjection['modes'][0]['mode_id'] === 'dastgah-shur', 'Shur mode id' );
$assert( $shurPreset['preset_id'] === 'shur-doo-sol-doo-doo' && $shurPreset['revision_id'] === 'shur-doo-sol-doo-doo-r1', 'Shur preset/revision ids' );
$assert( $shurPreset['name_fa'] === 'شور ـ دو، سل، دو، دو', 'exact Persian preset name' );
$shurUnits = $shurPreset['revision']['units'];
$assert( count( $shurUnits ) === 4, 'Shur preset has four strings' );
$expectedShur = array(
	array( 'setar-string-1', 'setar-peg-1', 'سیم سفید', 'C4', 261.6255653005986, 'دو بکار' ),
	array( 'setar-string-2', 'setar-peg-2', 'سیم زرد', 'G3', 195.99771799087463, 'سل بکار' ),
	array( 'setar-string-3', 'setar-peg-3', 'سیم مشتاق', 'C3', 130.8127826502993, 'دو بکار' ),
	array( 'setar-string-4', 'setar-peg-4', 'سیم بم', 'C3', 130.8127826502993, 'دو بکار' ),
);
foreach ( $expectedShur as $index => $expected ) {
	$unit = $shurUnits[ $index ];
	$assert( $unit['unit_id'] === $expected[0] && $unit['peg_id'] === $expected[1], 'Shur physical string/peg identity ' . $expected[3] );
	$assert( $unit['display_label'] === $expected[2], 'Shur string label ' . $expected[3] );
	$assert( $unit['note_label_fa'] === $expected[5], 'Shur note label ' . $expected[3] );
	$assert( abs( (float) $unit['resolved_hz'] - $expected[4] ) < 1e-9, 'Shur resolved Hz ' . $expected[3] );
	$assert( abs( TuningMath::targetHz( $unit['target'] ) - $expected[4] ) < 1e-9, 'Shur TuningMath target ' . $expected[3] );
	$assert( ( $unit['target']['a4_hz'] ?? null ) === 440, 'Shur explicit A4=440 ' . $expected[3] );
}
$assert( $shurUnits[2]['resolved_hz'] === $shurUnits[3]['resolved_hz'], 'strings 3 and 4 resolve to identical C3 target Hz' );
$assert( $shurUnits[2]['unit_id'] !== $shurUnits[3]['unit_id'] && $shurUnits[2]['peg_id'] !== $shurUnits[3]['peg_id'], 'unison strings remain separate units and pegs' );
$shurPayload = json_encode( $shurProjection, JSON_UNESCAPED_UNICODE );
$assert( ! str_contains( (string) $shurPayload, 'Hamed' ) && ! str_contains( (string) $shurPayload, 'owner_confirmation' ) && ! str_contains( (string) $shurPayload, 'pending-test-teacher' ), 'Shur browser projection omits owner/reviewer confirmation metadata' );
$assert( json_decode( (string) file_get_contents( __DIR__ . '/fixtures/tuner-setar-shur-doo-sol-doo-doo-projection.json' ), true, 512, JSON_THROW_ON_ERROR ) === $shurProjection, 'Shur committed projection fixture matches server projection' );

if ( $failures ) {
	fwrite( STDERR, "tuner-catalogue-unit failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-catalogue-unit: OK\n";
