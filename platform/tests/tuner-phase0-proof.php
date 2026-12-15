<?php
/**
 * Phase 0 technical proof for the DelKook tuner.
 *
 * This is a plan proof, not production code. It fixes the pitch arithmetic
 * contract and validation rules in one executable reference so Phase 1/2 can
 * share the same fixture expectations between PHP validation and browser
 * calculation. It touches no WordPress, database, network or production
 * surface.
 */

declare( strict_types=1 );

const DZN_TUNER_PHASE0_NATURAL_SEMITONES = array(
	'C' => 0,
	'D' => 2,
	'E' => 4,
	'F' => 5,
	'G' => 7,
	'A' => 9,
	'B' => 11,
);

const DZN_TUNER_PHASE0_CONVENTIONAL_ACCIDENTALS = array(
	'natural' => 0,
	'sharp'   => 100,
	'flat'    => -100,
);

const DZN_TUNER_PHASE0_CONFIRMED_ACCIDENTALS = array( 'koron', 'sori' );

function dzn_tuner_phase0_fail( string $message ): never {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
}

function dzn_tuner_phase0_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		dzn_tuner_phase0_fail( $message );
	}
}

function dzn_tuner_phase0_require( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new InvalidArgumentException( $message );
	}
}

function dzn_tuner_phase0_assert_close( float $actual, float $expected, string $message, float $epsilon = 0.000001 ): void {
	if ( ! is_finite( $actual ) || abs( $actual - $expected ) > $epsilon ) {
		dzn_tuner_phase0_fail( sprintf( '%s (expected %.9f, got %.9f)', $message, $expected, $actual ) );
	}
}

/**
 * Normalise a natural note + octave to a MIDI-style semitone index (A4 = 69).
 */
function dzn_tuner_phase0_semitone_index( string $note, int $octave ): int {
	if ( ! array_key_exists( $note, DZN_TUNER_PHASE0_NATURAL_SEMITONES ) ) {
		throw new InvalidArgumentException( 'invalid_note' );
	}
	if ( $octave < -1 || $octave > 9 ) {
		throw new InvalidArgumentException( 'invalid_octave' );
	}
	return ( 12 * ( $octave + 1 ) ) + DZN_TUNER_PHASE0_NATURAL_SEMITONES[ $note ];
}

/**
 * Resolve the effective signed adjustment once, from the natural note.
 *
 * @return array{offset_cents: ?float, source: string}
 */
function dzn_tuner_phase0_adjustment( string $accidental, ?float $explicitOffset, bool $hasTargetHz ): array {
	if ( $explicitOffset !== null && ! is_finite( $explicitOffset ) ) {
		throw new InvalidArgumentException( 'non_finite_offset' );
	}

	if ( in_array( $accidental, DZN_TUNER_PHASE0_CONFIRMED_ACCIDENTALS, true ) ) {
		if ( $explicitOffset !== null ) {
			return array( 'offset_cents' => $explicitOffset, 'source' => 'confirmed_offset' );
		}
		if ( $hasTargetHz ) {
			return array( 'offset_cents' => null, 'source' => 'explicit_target_hz' );
		}
		throw new InvalidArgumentException( 'confirmed_offset_required' );
	}

	if ( array_key_exists( $accidental, DZN_TUNER_PHASE0_CONVENTIONAL_ACCIDENTALS ) ) {
		if ( $explicitOffset !== null ) {
			return array( 'offset_cents' => $explicitOffset, 'source' => 'explicit_offset' );
		}
		return array( 'offset_cents' => (float) DZN_TUNER_PHASE0_CONVENTIONAL_ACCIDENTALS[ $accidental ], 'source' => 'conventional_accidental' );
	}

	throw new InvalidArgumentException( 'invalid_accidental' );
}

/**
 * Resolve one target frequency from a natural note, accidental, optional
 * confirmed offset, optional explicit Hz and reference A4.
 */
function dzn_tuner_phase0_target_hz( array $target ): float {
	$note       = (string) ( $target['base_note'] ?? '' );
	$octave     = (int) ( $target['octave'] ?? 0 );
	$accidental = (string) ( $target['accidental'] ?? '' );
	$offset     = array_key_exists( 'offset_cents', $target ) && $target['offset_cents'] !== null ? (float) $target['offset_cents'] : null;
	$hasHz      = array_key_exists( 'target_hz', $target ) && $target['target_hz'] !== null;
	$targetHz   = $hasHz ? $target['target_hz'] : null;
	$a4         = (float) ( $target['a4_hz'] ?? 440.0 );

	if ( ! is_finite( $a4 ) || $a4 <= 0.0 ) {
		throw new InvalidArgumentException( 'invalid_a4' );
	}
	if ( $hasHz ) {
		if ( ! is_int( $targetHz ) && ! is_float( $targetHz ) ) {
			throw new InvalidArgumentException( 'invalid_target_hz_type' );
		}
		$targetHz = (float) $targetHz;
		if ( ! is_finite( $targetHz ) || $targetHz <= 0.0 ) {
			throw new InvalidArgumentException( 'invalid_target_hz' );
		}
	}

	$index = dzn_tuner_phase0_semitone_index( $note, $octave );
	dzn_tuner_phase0_adjustment( $accidental, $offset, $hasHz );

	if ( $hasHz ) {
		return $targetHz;
	}

	$effective = dzn_tuner_phase0_adjustment( $accidental, $offset, false );
	return $a4 * ( 2.0 ** ( ( $index - 69 + ( $effective['offset_cents'] / 100.0 ) ) / 12.0 ) );
}

function dzn_tuner_phase0_delta_cents( float $detectedHz, float $targetHz ): float {
	if ( ! is_finite( $detectedHz ) || $detectedHz <= 0.0 || ! is_finite( $targetHz ) || $targetHz <= 0.0 ) {
		throw new InvalidArgumentException( 'invalid_frequency' );
	}
	return 1200.0 * log( $detectedHz / $targetHz, 2 );
}

/**
 * Validate a complete preset revision before it can be exposed.
 *
 * @param array<string, mixed> $revision
 * @return array<string, mixed>
 */
function dzn_tuner_phase0_validate_revision( array $revision ): array {
	$required = array( 'instrument_variant', 'mode_id', 'preset_id', 'revision_id', 'units', 'allowed_tolerances_cents' );
	foreach ( $required as $key ) {
		dzn_tuner_phase0_require( array_key_exists( $key, $revision ), "revision missing {$key}" );
	}
	$units = $revision['units'];
	dzn_tuner_phase0_require( is_array( $units ) && count( $units ) === 4, 'Setar revision must define exactly four units' );

	$expectedUnits = (int) ( $revision['expected_unit_count'] ?? 4 );
	dzn_tuner_phase0_require( $expectedUnits === 4, 'Setar expected unit count must be four' );

	$tolerances = $revision['allowed_tolerances_cents'];
	dzn_tuner_phase0_require( is_array( $tolerances ) && count( $tolerances ) > 0, 'revision must define allowed tolerances' );
	foreach ( $tolerances as $tolerance ) {
		dzn_tuner_phase0_require( is_int( $tolerance ) || is_float( $tolerance ), 'tolerance must be numeric' );
		dzn_tuner_phase0_require( is_finite( (float) $tolerance ) && $tolerance > 0 && $tolerance <= 100, 'tolerance must be within 0..100 cents' );
	}

	$unitIds  = array();
	$resolved = array();
	$minHz    = (float) ( $revision['approved_min_hz'] ?? 20.0 );
	$maxHz    = (float) ( $revision['approved_max_hz'] ?? 2000.0 );
	dzn_tuner_phase0_require( is_finite( $minHz ) && is_finite( $maxHz ) && $minHz > 0 && $maxHz > $minHz, 'approved frequency range invalid' );

	foreach ( $units as $unit ) {
		dzn_tuner_phase0_require( is_array( $unit ), 'unit must be an array' );
		foreach ( array( 'unit_id', 'peg_id', 'display_label', 'target', 'tolerance_cents' ) as $key ) {
			dzn_tuner_phase0_require( array_key_exists( $key, $unit ) && $unit[ $key ] !== '', "unit missing {$key}" );
		}
		$unitId = (string) $unit['unit_id'];
		dzn_tuner_phase0_require( ! isset( $unitIds[ $unitId ] ), "duplicate unit id {$unitId}" );
		$unitIds[ $unitId ] = true;

		$tolerance = (float) $unit['tolerance_cents'];
		dzn_tuner_phase0_require( in_array( $tolerance, array_map( 'floatval', $tolerances ), true ), "unit {$unitId} tolerance not allowed" );

		$target = $unit['target'];
		dzn_tuner_phase0_require( is_array( $target ), "unit {$unitId} target must be an array" );
		dzn_tuner_phase0_require( ! empty( $target['teacher_approved'] ), "unit {$unitId} target is not teacher approved" );

		$hz = dzn_tuner_phase0_target_hz( $target );
		dzn_tuner_phase0_require( is_finite( $hz ) && $hz >= $minHz && $hz <= $maxHz, "unit {$unitId} target outside approved range" );
		$resolved[ $unitId ] = $hz;
	}

	dzn_tuner_phase0_require( count( $resolved ) === 4, 'revision must resolve four units' );

	$revision['resolved_targets_hz'] = $resolved;
	return $revision;
}

// 1. Natural-note indexing and octave boundaries (A4 = 69).
dzn_tuner_phase0_assert( 69 === dzn_tuner_phase0_semitone_index( 'A', 4 ), 'A4 must be 69' );
dzn_tuner_phase0_assert( 60 === dzn_tuner_phase0_semitone_index( 'C', 4 ), 'C4 must be 60' );
dzn_tuner_phase0_assert( 59 === dzn_tuner_phase0_semitone_index( 'B', 3 ), 'B3 must be 59' );
dzn_tuner_phase0_assert( 72 === dzn_tuner_phase0_semitone_index( 'C', 5 ), 'C5 must be 72' );

// 2. Formula, sign, octave and explicit precedence.
dzn_tuner_phase0_assert_close( 440.0, dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'natural' ) ), 'A4 natural must be 440 Hz' );
dzn_tuner_phase0_assert_close( 880.0, dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 5, 'accidental' => 'natural' ) ), 'A5 natural must be 880 Hz' );
dzn_tuner_phase0_assert_close( 220.0, dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 3, 'accidental' => 'natural' ) ), 'A3 natural must be 220 Hz' );
dzn_tuner_phase0_assert_close( 440.0 * ( 2.0 ** ( 1.0 / 12.0 ) ), dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'sharp' ) ), 'A#4 default must be +100 cents from A4' );
dzn_tuner_phase0_assert_close( 440.0 * ( 2.0 ** ( 1.0 / 12.0 ) ), dzn_tuner_phase0_target_hz( array( 'base_note' => 'B', 'octave' => 4, 'accidental' => 'flat' ) ), 'Bb4 default must be -100 cents from B4' );
dzn_tuner_phase0_assert_close( 440.0 * ( 2.0 ** ( ( -9.0 - 0.5 ) / 12.0 ) ), dzn_tuner_phase0_target_hz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'sharp', 'offset_cents' => -50 ) ), 'Explicit offset must replace, not add to, conventional +100' );
dzn_tuner_phase0_assert_close( 261.0, dzn_tuner_phase0_target_hz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'natural', 'target_hz' => 261.0 ) ), 'Explicit target Hz must win' );

// 3. Custom A4 reference pitch still applies the adjustment once.
dzn_tuner_phase0_assert_close( 432.0, dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'natural', 'a4_hz' => 432.0 ) ), 'A4 policy reference must scale target' );
dzn_tuner_phase0_assert_close( 432.0 * ( 2.0 ** ( 1.0 / 12.0 ) ), dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'sharp', 'a4_hz' => 432.0 ) ), 'A4 policy reference with accidental' );

// 4. Koron/Sori require a confirmed offset unless an explicit Hz target exists.
$rejectedKoron = false;
try {
	dzn_tuner_phase0_target_hz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'koron' ) );
} catch ( InvalidArgumentException $error ) {
	$rejectedKoron = 'confirmed_offset_required' === $error->getMessage();
}
dzn_tuner_phase0_assert( $rejectedKoron, 'Koron without confirmed offset or explicit Hz must fail closed' );

$rejectedSori = false;
try {
	dzn_tuner_phase0_target_hz( array( 'base_note' => 'D', 'octave' => 4, 'accidental' => 'sori' ) );
} catch ( InvalidArgumentException $error ) {
	$rejectedSori = 'confirmed_offset_required' === $error->getMessage();
}
dzn_tuner_phase0_assert( $rejectedSori, 'Sori without confirmed offset or explicit Hz must fail closed' );

dzn_tuner_phase0_assert_close( 440.0 * ( 2.0 ** ( ( -9.0 - 0.35 ) / 12.0 ) ), dzn_tuner_phase0_target_hz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'koron', 'offset_cents' => -35.0 ) ), 'Koron uses its teacher-confirmed offset' );
dzn_tuner_phase0_assert_close( 260.5, dzn_tuner_phase0_target_hz( array( 'base_note' => 'C', 'octave' => 4, 'accidental' => 'koron', 'target_hz' => 260.5 ) ), 'Koron may use explicit Hz without offset' );

foreach ( array( 0.0, -1.0, NAN, INF ) as $badHz ) {
	$rejected = false;
	try {
		dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'natural', 'target_hz' => $badHz ) );
	} catch ( InvalidArgumentException $error ) {
		$rejected = 'invalid_target_hz' === $error->getMessage();
	}
	dzn_tuner_phase0_assert( $rejected, 'Non-positive or non-finite explicit Hz must fail closed' );
}

foreach ( array( 0.0, -1.0, NAN, INF ) as $badA4 ) {
	$rejected = false;
	try {
		dzn_tuner_phase0_target_hz( array( 'base_note' => 'A', 'octave' => 4, 'accidental' => 'natural', 'a4_hz' => $badA4 ) );
	} catch ( InvalidArgumentException $error ) {
		$rejected = 'invalid_a4' === $error->getMessage();
	}
	dzn_tuner_phase0_assert( $rejected, 'Non-positive or non-finite A4 must fail closed' );
}

// 5. Cent delta sign and scale, independent of displayed note.
dzn_tuner_phase0_assert_close( 0.0, dzn_tuner_phase0_delta_cents( 440.0, 440.0 ), 'Equal frequency means zero cents' );
dzn_tuner_phase0_assert_close( -1200.0, dzn_tuner_phase0_delta_cents( 220.0, 440.0 ), 'Octave below means -1200 cents' );
dzn_tuner_phase0_assert_close( 1200.0, dzn_tuner_phase0_delta_cents( 880.0, 440.0 ), 'Octave above means +1200 cents' );
dzn_tuner_phase0_assert_close( 10.0, dzn_tuner_phase0_delta_cents( 440.0 * ( 2.0 ** ( 10.0 / 1200.0 ) ), 440.0 ), '+10 cents ratio must measure +10 cents' );
dzn_tuner_phase0_assert_close( -5.0, dzn_tuner_phase0_delta_cents( 440.0 * ( 2.0 ** ( -5.0 / 1200.0 ) ), 440.0 ), '-5 cents ratio must measure -5 cents' );

$rejectedDelta = false;
try {
	dzn_tuner_phase0_delta_cents( 0.0, 440.0 );
} catch ( InvalidArgumentException $error ) {
	$rejectedDelta = 'invalid_frequency' === $error->getMessage();
}
dzn_tuner_phase0_assert( $rejectedDelta, 'Non-positive detected frequency must fail closed' );

// 6. Complete revision validation: one target per unit, fail closed otherwise.
$validRevision = array(
	'instrument_variant'      => 'setar-standard-4string-v1',
	'mode_id'                 => 'fixture-mode',
	'preset_id'               => 'fixture-preset',
	'revision_id'             => 'fixture-preset-r1',
	'expected_unit_count'     => 4,
	'allowed_tolerances_cents' => array( 5 ),
	'approved_min_hz'         => 100.0,
	'approved_max_hz'         => 1000.0,
	'units'                   => array(),
);
for ( $i = 1; $i <= 4; $i++ ) {
	$validRevision['units'][] = array(
		'unit_id'        => "setar.string.{$i}",
		'peg_id'         => "setar.peg.{$i}",
		'display_label'  => "سیم {$i}",
		'tolerance_cents' => 5.0,
		'target'         => array(
			'base_note'       => 'A',
			'octave'          => 4,
			'accidental'      => 'natural',
			'a4_hz'           => 440.0,
			'teacher_approved' => true,
		),
	);
}
$resolved = dzn_tuner_phase0_validate_revision( $validRevision );
dzn_tuner_phase0_assert( 4 === count( $resolved['resolved_targets_hz'] ) && 440.0 === $resolved['resolved_targets_hz']['setar.string.1'], 'Valid revision must resolve every unit' );

$invalidCases = array(
	'missing unit' => static function ( array $revision ): array {
		array_pop( $revision['units'] );
		return $revision;
	},
	'duplicate unit id' => static function ( array $revision ): array {
		$revision['units'][3]['unit_id'] = $revision['units'][0]['unit_id'];
		return $revision;
	},
	'unapproved target' => static function ( array $revision ): array {
		$revision['units'][0]['target']['teacher_approved'] = false;
		return $revision;
	},
	'out of range target' => static function ( array $revision ): array {
		$revision['units'][0]['target']['target_hz'] = 5000.0;
		return $revision;
	},
	'disallowed tolerance' => static function ( array $revision ): array {
		$revision['units'][0]['tolerance_cents'] = 25.0;
		return $revision;
	},
	'non-finite target Hz' => static function ( array $revision ): array {
		$revision['units'][0]['target']['target_hz'] = INF;
		return $revision;
	},
);

foreach ( $invalidCases as $label => $mutate ) {
	$rejected = false;
	try {
		dzn_tuner_phase0_validate_revision( $mutate( $validRevision ) );
	} catch ( InvalidArgumentException $error ) {
		$rejected = true;
	}
	dzn_tuner_phase0_assert( $rejected, "Invalid revision accepted: {$label}" );
}

echo "Tuner phase 0 proof passed\n";
