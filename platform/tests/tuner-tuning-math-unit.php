<?php
declare( strict_types=1 );

require_once __DIR__ . '/../src/Tuner/TuningMath.php';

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

$fixtures = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/tuner-tuning-cases.json' ), true, 512, JSON_THROW_ON_ERROR );

foreach ( $fixtures['targetCases'] as $case ) {
	try {
		$actual = TuningMath::targetHz( $case['target'] );
		$tolerance = max( 1e-7, abs( (float) $case['expected_hz'] ) * 1e-9 );
		$assert(
			is_finite( $actual ) && abs( $actual - (float) $case['expected_hz'] ) <= $tolerance,
			'target ' . $case['name'] . ': ' . $actual . ' vs ' . $case['expected_hz']
		);
	} catch ( \Throwable $error ) {
		$failures[] = 'target ' . $case['name'] . ' threw ' . $error->getMessage();
	}
}

foreach ( $fixtures['invalidTargets'] as $case ) {
	$expectCode(
		static function () use ( $case ): void {
			TuningMath::targetHz( $case['target'] );
		},
		$case['expected_code'],
		'invalid target ' . $case['name']
	);
}

foreach ( $fixtures['centCases'] as $case ) {
	$actual = TuningMath::deltaCents( (float) $case['detected_hz'], (float) $case['target_hz'] );
	$assert(
		abs( $actual - (float) $case['expected_cents'] ) < 1e-9,
		'cents ' . $case['name'] . ': ' . $actual . ' vs ' . $case['expected_cents']
	);
}
$assert( TuningMath::deltaCents( 439.0, 440.0 ) < 0, 'cents sign below' );
$assert( TuningMath::deltaCents( 441.0, 440.0 ) > 0, 'cents sign above' );
$expectCode( static fn () => TuningMath::deltaCents( 0.0, 440.0 ), 'invalid_frequency', 'cents zero detected' );
$expectCode( static fn () => TuningMath::deltaCents( 440.0, NAN ), 'invalid_frequency', 'cents NaN target' );

$assert( TuningMath::targetHz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'sori', 'target_hz' => 250 ) ) === 250.0, 'explicit Hz wins over sori' );
$expectCode(
	static fn () => TuningMath::targetHz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'quarter', 'target_hz' => 250 ) ),
	'invalid_accidental',
	'explicit Hz still validates accidental'
);
$expectCode(
	static fn () => TuningMath::targetHz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'natural', 'target_hz' => 250, 'offset_cents' => INF ) ),
	'non_finite_offset',
	'reject infinite offset'
);

foreach ( $fixtures['noteLabelCases'] as $case ) {
	$assert(
		TuningMath::persianNoteLabel( $case['target'] ) === $case['expected_label'],
		'note label ' . $case['name']
	);
}

$resolved = TuningMath::validatePresetRevision( $fixtures['validRevision'] );
$assert( array_keys( $resolved ) === array( 'fixture.string.1', 'fixture.string.2', 'fixture.string.3', 'fixture.string.4' ), 'resolved unit keys' );
$assert( abs( $resolved['fixture.string.1'] - 261.6255653005986 ) < 1e-9, 'resolved string 1 C4' );
$assert( abs( $resolved['fixture.string.2'] - 195.9977179908746 ) < 1e-9, 'resolved string 2 G3' );
$assert( abs( $resolved['fixture.string.3'] - 293.6647679174076 ) < 1e-9, 'resolved string 3 D4' );
$assert( abs( $resolved['fixture.string.4'] - 440.0 ) < 1e-9, 'resolved string 4 A4' );

$base = static fn (): array => json_decode( (string) file_get_contents( __DIR__ . '/fixtures/tuner-tuning-cases.json' ), true, 512, JSON_THROW_ON_ERROR )['validRevision'];
$clone = static function ( callable $mutator ) use ( $base ): array {
	$revision = $base();
	$mutator( $revision );
	return $revision;
};

$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'] = array_slice( $r['units'], 0, 3 ); } ) ), 'unit_coverage_mismatch', 'three units' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][1]['unit_id'] = $r['units'][0]['unit_id']; } ) ), 'duplicate_unit_id', 'duplicate unit id' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][0]['target']['teacher_approved'] = false; } ) ), 'target_not_teacher_approved', 'unapproved target' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][0]['tolerance_cents'] = 10; } ) ), 'tolerance_not_allowed', 'disallowed tolerance' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][0]['target'] = array( 'base_note' => 'C', 'octave' => 2, 'accidental' => 'natural', 'teacher_approved' => true ); } ) ), 'target_outside_approved_range', 'target outside range' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { unset( $r['mode_id'] ); } ) ), 'revision_missing_mode_id', 'missing mode' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { unset( $r['units'][0]['peg_id'] ); } ) ), 'unit_missing_peg_id', 'missing peg id' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][] = array_merge( $r['units'][0], array( 'unit_id' => 'fixture.string.5', 'peg_id' => 'fixture.peg.5' ) ); } ) ), 'unit_coverage_mismatch', 'five units' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['allowed_tolerances_cents'] = array(); } ) ), 'missing_allowed_tolerances', 'missing tolerances' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['approved_min_hz'] = 2000; $r['approved_max_hz'] = 100; } ) ), 'invalid_frequency_range', 'inverted range' );

$bounded = $clone( static function ( array &$r ): void { $r['units'][3]['min_hz'] = 400; $r['units'][3]['max_hz'] = 450; } );
$boundedResolved = TuningMath::validatePresetRevision( $bounded );
$assert( abs( $boundedResolved['fixture.string.4'] - 440.0 ) < 1e-9, 'tighter unit bounds accept target inside range' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][3]['min_hz'] = 450; $r['units'][3]['max_hz'] = 400; } ) ), 'invalid_unit_frequency_range', 'inverted unit range' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][3]['min_hz'] = 0; } ) ), 'invalid_unit_frequency_range', 'zero unit range' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][3]['min_hz'] = 50; $r['units'][3]['max_hz'] = 450; } ) ), 'unit_range_outside_approved_range', 'unit range outside approved bounds' );
$expectCode( static fn () => TuningMath::validatePresetRevision( $clone( static function ( array &$r ): void { $r['units'][3]['min_hz'] = 500; $r['units'][3]['max_hz'] = 600; } ) ), 'target_outside_approved_range', 'unit range excludes target' );

if ( $failures ) {
	fwrite( STDERR, "tuner-tuning-math-unit failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-tuning-math-unit: OK\n";
