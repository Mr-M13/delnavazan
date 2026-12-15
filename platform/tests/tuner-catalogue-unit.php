<?php
declare( strict_types=1 );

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
// Valid approved data loads through a server-only PHP wrapper fixture (the
// production file stays absent until a real teacher approval is recorded).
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

if ( $failures ) {
	fwrite( STDERR, "tuner-catalogue-unit failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-catalogue-unit: OK\n";
