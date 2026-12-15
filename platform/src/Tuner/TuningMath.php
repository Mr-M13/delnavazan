<?php
declare( strict_types=1 );

namespace Delnavazan\Platform\Tuner;

/**
 * Server-side pitch arithmetic and revision validation for the DelKook tuner.
 *
 * Pure PHP, no WordPress dependency. The browser counterpart is
 * theme/assets/js/tuner/tuning-math.js; both validate the shared synthetic
 * fixtures in platform/tests/fixtures/tuner-tuning-cases.json.
 */
final class TuningMath {
	public const NATURAL_SEMITONES = array(
		'C' => 0,
		'D' => 2,
		'E' => 4,
		'F' => 5,
		'G' => 7,
		'A' => 9,
		'B' => 11,
	);
	public const CONVENTIONAL_ACCIDENTALS = array(
		'natural' => 0,
		'sharp' => 100,
		'flat' => -100,
	);
	public const CONFIRMED_ACCIDENTALS = array( 'koron', 'sori' );
	public const PERSIAN_NATURAL_NOTES = array(
		'C' => 'دو',
		'D' => 'ر',
		'E' => 'می',
		'F' => 'فا',
		'G' => 'سل',
		'A' => 'لا',
		'B' => 'سی',
	);
	public const PERSIAN_ACCIDENTAL_LABELS = array(
		'natural' => 'بکار',
		'sharp' => 'دیز',
		'flat' => 'بمل',
		'koron' => 'کرن',
		'sori' => 'سری',
	);

	/**
	 * Persian fixed-do display label. Accidentals are written out explicitly,
	 * including بکار for natural notes.
	 */
	public static function persianNoteLabel( array $target ): string {
		$note = $target['base_note'] ?? null;
		$accidental = $target['accidental'] ?? null;
		if ( ! is_string( $note ) || ! array_key_exists( $note, self::PERSIAN_NATURAL_NOTES ) ) {
			throw new \InvalidArgumentException( 'invalid_note' );
		}
		if ( ! is_string( $accidental ) || ! array_key_exists( $accidental, self::PERSIAN_ACCIDENTAL_LABELS ) ) {
			throw new \InvalidArgumentException( 'invalid_accidental' );
		}
		return self::PERSIAN_NATURAL_NOTES[ $note ] . ' ' . self::PERSIAN_ACCIDENTAL_LABELS[ $accidental ];
	}

	public static function semitoneIndex( string $note, int $octave ): int {
		if ( ! array_key_exists( $note, self::NATURAL_SEMITONES ) ) {
			throw new \InvalidArgumentException( 'invalid_note' );
		}
		if ( $octave < -1 || $octave > 9 ) {
			throw new \InvalidArgumentException( 'invalid_octave' );
		}
		return 12 * ( $octave + 1 ) + self::NATURAL_SEMITONES[ $note ];
	}

	/** @return array{offset_cents: ?float, source: string} */
	public static function resolveAdjustment( string $accidental, ?float $explicitOffset, bool $hasTargetHz ): array {
		if ( $explicitOffset !== null && ! is_finite( $explicitOffset ) ) {
			throw new \InvalidArgumentException( 'non_finite_offset' );
		}
		if ( in_array( $accidental, self::CONFIRMED_ACCIDENTALS, true ) ) {
			if ( $explicitOffset !== null ) {
				return array( 'offset_cents' => $explicitOffset, 'source' => 'confirmed_offset' );
			}
			if ( $hasTargetHz ) {
				return array( 'offset_cents' => null, 'source' => 'explicit_target_hz' );
			}
			throw new \InvalidArgumentException( 'confirmed_offset_required' );
		}
		if ( array_key_exists( $accidental, self::CONVENTIONAL_ACCIDENTALS ) ) {
			if ( $explicitOffset !== null ) {
				return array( 'offset_cents' => $explicitOffset, 'source' => 'explicit_offset' );
			}
			return array(
				'offset_cents' => (float) self::CONVENTIONAL_ACCIDENTALS[ $accidental ],
				'source' => 'conventional_accidental',
			);
		}
		throw new \InvalidArgumentException( 'invalid_accidental' );
	}

	public static function targetHz( array $target ): float {
		if ( ! isset( $target['base_note'], $target['octave'], $target['accidental'] ) ) {
			throw new \InvalidArgumentException( 'invalid_target' );
		}
		if ( ! is_string( $target['base_note'] ) ) {
			throw new \InvalidArgumentException( 'invalid_note' );
		}
		if ( ! is_int( $target['octave'] ) ) {
			throw new \InvalidArgumentException( 'invalid_octave' );
		}
		if ( ! is_string( $target['accidental'] ) ) {
			throw new \InvalidArgumentException( 'invalid_accidental' );
		}
		$index = self::semitoneIndex( $target['base_note'], $target['octave'] );

		$explicitOffset = null;
		if ( array_key_exists( 'offset_cents', $target ) && $target['offset_cents'] !== null ) {
			if ( ( ! is_int( $target['offset_cents'] ) && ! is_float( $target['offset_cents'] ) ) ) {
				throw new \InvalidArgumentException( 'non_finite_offset' );
			}
			$explicitOffset = (float) $target['offset_cents'];
			if ( ! is_finite( $explicitOffset ) ) {
				throw new \InvalidArgumentException( 'non_finite_offset' );
			}
		}

		$a4 = 440.0;
		if ( array_key_exists( 'a4_hz', $target ) && $target['a4_hz'] !== null ) {
			if ( ( ! is_int( $target['a4_hz'] ) && ! is_float( $target['a4_hz'] ) ) ) {
				throw new \InvalidArgumentException( 'invalid_a4' );
			}
			$a4 = (float) $target['a4_hz'];
		}
		if ( ! is_finite( $a4 ) || $a4 <= 0.0 ) {
			throw new \InvalidArgumentException( 'invalid_a4' );
		}

		$hasTargetHz = array_key_exists( 'target_hz', $target ) && $target['target_hz'] !== null;
		$explicitHz = null;
		if ( $hasTargetHz ) {
			if ( ( ! is_int( $target['target_hz'] ) && ! is_float( $target['target_hz'] ) ) ) {
				throw new \InvalidArgumentException( 'invalid_target_hz' );
			}
			$explicitHz = (float) $target['target_hz'];
			if ( ! is_finite( $explicitHz ) || $explicitHz <= 0.0 ) {
				throw new \InvalidArgumentException( 'invalid_target_hz' );
			}
		}

		self::resolveAdjustment( $target['accidental'], $explicitOffset, $hasTargetHz );
		if ( $hasTargetHz ) {
			return $explicitHz;
		}
		$adjustment = self::resolveAdjustment( $target['accidental'], $explicitOffset, false );
		return $a4 * ( 2.0 ** ( ( $index - 69 + ( $adjustment['offset_cents'] / 100.0 ) ) / 12.0 ) );
	}

	public static function deltaCents( float $detectedHz, float $targetHz ): float {
		if ( ! is_finite( $detectedHz ) || $detectedHz <= 0.0 || ! is_finite( $targetHz ) || $targetHz <= 0.0 ) {
			throw new \InvalidArgumentException( 'invalid_frequency' );
		}
		return 1200.0 * log( $detectedHz / $targetHz, 2 );
	}

	/**
	 * Validate a complete revision and return resolved target Hz per unit.
	 *
	 * @return array<string, float>
	 */
	public static function validatePresetRevision( array $revision, int $expectedUnitCount = 4 ): array {
		$required = array( 'instrument_variant', 'mode_id', 'preset_id', 'revision_id', 'units', 'allowed_tolerances_cents' );
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $revision ) ) {
				throw new \InvalidArgumentException( 'revision_missing_' . $key );
			}
		}
		foreach ( array( 'instrument_variant', 'mode_id', 'preset_id', 'revision_id' ) as $key ) {
			if ( ! is_string( $revision[ $key ] ) || $revision[ $key ] === '' ) {
				throw new \InvalidArgumentException( 'invalid_' . $key );
			}
		}
		if ( ! is_array( $revision['units'] ) || count( $revision['units'] ) !== $expectedUnitCount ) {
			throw new \InvalidArgumentException( 'unit_coverage_mismatch' );
		}
		$expected = array_key_exists( 'expected_unit_count', $revision ) ? $revision['expected_unit_count'] : $expectedUnitCount;
		if ( ! is_int( $expected ) || $expected !== $expectedUnitCount ) {
			throw new \InvalidArgumentException( 'expected_unit_count_mismatch' );
		}

		$tolerances = $revision['allowed_tolerances_cents'];
		if ( ! is_array( $tolerances ) || count( $tolerances ) === 0 ) {
			throw new \InvalidArgumentException( 'missing_allowed_tolerances' );
		}
		$allowedTolerances = array();
		foreach ( $tolerances as $tolerance ) {
			if ( ( ! is_int( $tolerance ) && ! is_float( $tolerance ) ) || ! is_finite( (float) $tolerance ) || $tolerance <= 0 || $tolerance > 100 ) {
				throw new \InvalidArgumentException( 'invalid_tolerance' );
			}
			$allowedTolerances[] = (float) $tolerance;
		}

		$minHz = array_key_exists( 'approved_min_hz', $revision ) ? $revision['approved_min_hz'] : 20;
		$maxHz = array_key_exists( 'approved_max_hz', $revision ) ? $revision['approved_max_hz'] : 2000;
		if ( ( ! is_int( $minHz ) && ! is_float( $minHz ) ) || ( ! is_int( $maxHz ) && ! is_float( $maxHz ) ) ) {
			throw new \InvalidArgumentException( 'invalid_frequency_range' );
		}
		$minHz = (float) $minHz;
		$maxHz = (float) $maxHz;
		if ( ! is_finite( $minHz ) || ! is_finite( $maxHz ) || $minHz <= 0.0 || $maxHz <= $minHz ) {
			throw new \InvalidArgumentException( 'invalid_frequency_range' );
		}

		$unitIds = array();
		$resolved = array();
		foreach ( $revision['units'] as $unit ) {
			if ( ! is_array( $unit ) ) {
				throw new \InvalidArgumentException( 'invalid_unit' );
			}
			foreach ( array( 'unit_id', 'peg_id', 'display_label', 'target', 'tolerance_cents' ) as $key ) {
				if ( ! array_key_exists( $key, $unit ) || $unit[ $key ] === '' || $unit[ $key ] === null ) {
					throw new \InvalidArgumentException( 'unit_missing_' . $key );
				}
			}
			if ( ! is_string( $unit['unit_id'] ) || isset( $unitIds[ $unit['unit_id'] ] ) ) {
				throw new \InvalidArgumentException( 'duplicate_unit_id' );
			}
			$unitIds[ $unit['unit_id'] ] = true;
			if ( ! is_string( $unit['peg_id'] ) || $unit['peg_id'] === '' ) {
				throw new \InvalidArgumentException( 'invalid_peg_id' );
			}
			if ( ( ! is_int( $unit['tolerance_cents'] ) && ! is_float( $unit['tolerance_cents'] ) ) || ! is_finite( (float) $unit['tolerance_cents'] ) ) {
				throw new \InvalidArgumentException( 'invalid_tolerance' );
			}
			if ( ! in_array( (float) $unit['tolerance_cents'], $allowedTolerances, true ) ) {
				throw new \InvalidArgumentException( 'tolerance_not_allowed' );
			}
			if ( ! is_array( $unit['target'] ) ) {
				throw new \InvalidArgumentException( 'invalid_target' );
			}
			if ( ( $unit['target']['teacher_approved'] ?? false ) !== true ) {
				throw new \InvalidArgumentException( 'target_not_teacher_approved' );
			}
			$unitMinHz = array_key_exists( 'min_hz', $unit ) && $unit['min_hz'] !== null ? $unit['min_hz'] : $minHz;
			$unitMaxHz = array_key_exists( 'max_hz', $unit ) && $unit['max_hz'] !== null ? $unit['max_hz'] : $maxHz;
			if ( ( ! is_int( $unitMinHz ) && ! is_float( $unitMinHz ) ) || ( ! is_int( $unitMaxHz ) && ! is_float( $unitMaxHz ) ) ) {
				throw new \InvalidArgumentException( 'invalid_unit_frequency_range' );
			}
			$unitMinHz = (float) $unitMinHz;
			$unitMaxHz = (float) $unitMaxHz;
			if ( ! is_finite( $unitMinHz ) || ! is_finite( $unitMaxHz ) || $unitMinHz <= 0.0 || $unitMaxHz <= $unitMinHz ) {
				throw new \InvalidArgumentException( 'invalid_unit_frequency_range' );
			}
			if ( $unitMinHz < $minHz || $unitMaxHz > $maxHz ) {
				throw new \InvalidArgumentException( 'unit_range_outside_approved_range' );
			}
			$hz = self::targetHz( $unit['target'] );
			if ( ! is_finite( $hz ) || $hz < $unitMinHz || $hz > $unitMaxHz ) {
				throw new \InvalidArgumentException( 'target_outside_approved_range' );
			}
			$resolved[ $unit['unit_id'] ] = $hz;
		}
		if ( count( $resolved ) !== $expectedUnitCount ) {
			throw new \InvalidArgumentException( 'unit_coverage_mismatch' );
		}
		return $resolved;
	}
}
