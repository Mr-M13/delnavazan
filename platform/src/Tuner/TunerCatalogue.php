<?php
declare( strict_types=1 );

namespace Delnavazan\Platform\Tuner;

/**
 * Validated, read-only Setar pilot catalogue for Phase 2.
 *
 * Only a fully teacher-reviewed document with four unique strings mapped 1:1
 * to four unique pegs is exposed. Missing, malformed or incomplete data fails
 * closed (load() returns null). The synthetic fixture under platform/tests is
 * never loaded automatically and is excluded from the production package.
 */
final class TunerCatalogue {
    public const SCHEMA_VERSION = 1;
    public const EXPECTED_UNIT_COUNT = 4;
    private const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{1,63}$/D';
    /** Explicit allowlist of target fields exposed to the browser. */
    private const TARGET_FIELDS = array( 'base_note', 'octave', 'accidental', 'offset_cents', 'a4_hz', 'target_hz', 'teacher_approved' );
    /** @var array<string,?array<string,mixed>> One validated snapshot per request. */
    private static array $cache = array();

    public static function defaultPath(): string {
        return dirname( __DIR__, 2 ) . '/content/tuner/setar-approved.php';
    }

    public static function clearCache(): void {
        self::$cache = array();
    }

    public static function load( ?string $path = null ): ?array {
        $file = $path ?? self::defaultPath();
        $key = $file . '|' . ( is_file( $file ) ? (string) filemtime( $file ) . '|' . (string) filesize( $file ) : 'missing' );
        if ( array_key_exists( $key, self::$cache ) ) {
            return self::$cache[ $key ];
        }
        try {
            $projection = self::loadOrFail( $file );
        } catch ( \Throwable $error ) {
            $projection = null;
        }
        self::$cache[ $key ] = $projection;
        return $projection;
    }

    /** @return array<string,mixed> Public-safe projection of an approved catalogue. */
    public static function loadOrFail( ?string $path = null ): array {
        $file = $path ?? self::defaultPath();
        if ( ! is_file( $file ) || ! is_readable( $file ) ) {
            throw new \InvalidArgumentException( 'catalogue_unavailable' );
        }
        if ( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) === 'php' ) {
            $document = ( static function ( string $dataFile ) {
                return require $dataFile;
            } )( $file );
        } else {
            $raw = file_get_contents( $file );
            if ( ! is_string( $raw ) ) {
                throw new \InvalidArgumentException( 'catalogue_unavailable' );
            }
            try {
                $document = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
            } catch ( \JsonException $error ) {
                throw new \InvalidArgumentException( 'catalogue_invalid_json' );
            }
        }
        if ( ! is_array( $document ) ) {
            throw new \InvalidArgumentException( 'catalogue_invalid_document' );
        }
        return self::project( $document );
    }

    /** Copy only explicitly allowed target fields to the public projection. */
    private static function projectTarget( array $target ): array {
        foreach ( array( 'base_note', 'octave', 'accidental' ) as $required ) {
            if ( ! array_key_exists( $required, $target ) ) {
                throw new \InvalidArgumentException( 'invalid_target' );
            }
        }
        $projected = array();
        foreach ( self::TARGET_FIELDS as $field ) {
            if ( array_key_exists( $field, $target ) && null !== $target[ $field ] ) {
                $projected[ $field ] = $target[ $field ];
            }
        }
        $projected['teacher_approved'] = ( $target['teacher_approved'] ?? null ) === true;
        return $projected;
    }

    /** Validate an approved document and return the public-safe projection. */
    public static function project( array $document ): array {
        if ( ( $document['schema_version'] ?? null ) !== self::SCHEMA_VERSION ) {
            throw new \InvalidArgumentException( 'unsupported_schema_version' );
        }
        if ( ( $document['status'] ?? null ) !== 'teacher_approved' ) {
            throw new \InvalidArgumentException( 'catalogue_not_teacher_approved' );
        }
        $review = $document['teacher_review'] ?? null;
        if ( ! is_array( $review ) || ( $review['teacher_approved'] ?? null ) !== true
            || ( $review['copy_reviewed'] ?? null ) !== true
            || ( $review['illustration_reviewed'] ?? null ) !== true ) {
            throw new \InvalidArgumentException( 'teacher_review_incomplete' );
        }
        foreach ( array( 'reviewed_by', 'reviewed_at' ) as $key ) {
            if ( ! isset( $review[ $key ] ) || ! is_string( $review[ $key ] ) || trim( $review[ $key ] ) === '' ) {
                throw new \InvalidArgumentException( 'teacher_review_missing_' . $key );
            }
        }

        $instrument = $document['instrument'] ?? null;
        if ( ! is_array( $instrument ) ) {
            throw new \InvalidArgumentException( 'instrument_missing' );
        }
        foreach ( array( 'instrument_id', 'variant_id', 'name_fa', 'variant_name_fa' ) as $key ) {
            if ( ! is_string( $instrument[ $key ] ?? null ) || trim( $instrument[ $key ] ) === '' ) {
                throw new \InvalidArgumentException( 'instrument_invalid_' . $key );
            }
        }
        if ( ! preg_match( self::ID_PATTERN, $instrument['instrument_id'] ) || ! preg_match( self::ID_PATTERN, $instrument['variant_id'] ) ) {
            throw new \InvalidArgumentException( 'instrument_invalid_id' );
        }
        if ( ( $instrument['preselected'] ?? null ) !== true ) {
            throw new \InvalidArgumentException( 'instrument_must_be_preselected' );
        }
        if ( ( $instrument['string_count'] ?? null ) !== self::EXPECTED_UNIT_COUNT ) {
            throw new \InvalidArgumentException( 'unsupported_variant_string_count' );
        }
        if ( isset( $instrument['catalogue_slug'] ) && ( ! is_string( $instrument['catalogue_slug'] ) || ! preg_match( '/^[a-z0-9-]{2,64}$/D', $instrument['catalogue_slug'] ) ) ) {
            throw new \InvalidArgumentException( 'instrument_invalid_catalogue_slug' );
        }

        $illustration = $document['illustration'] ?? null;
        if ( ! is_array( $illustration ) ) {
            throw new \InvalidArgumentException( 'illustration_missing' );
        }
        if ( ! is_string( $illustration['perspective_fa'] ?? null ) || trim( $illustration['perspective_fa'] ) === '' ) {
            throw new \InvalidArgumentException( 'illustration_missing_perspective' );
        }
        if ( ( $illustration['orientation'] ?? null ) !== 'fixed' || ( $illustration['reviewed'] ?? null ) !== true ) {
            throw new \InvalidArgumentException( 'illustration_not_reviewed' );
        }
        if ( ( $illustration['string_count'] ?? null ) !== self::EXPECTED_UNIT_COUNT ) {
            throw new \InvalidArgumentException( 'illustration_string_count_mismatch' );
        }

        $copy = $document['copy'] ?? null;
        if ( ! is_array( $copy ) || ( $copy['teacher_reviewed'] ?? null ) !== true ) {
            throw new \InvalidArgumentException( 'copy_not_teacher_reviewed' );
        }
        foreach ( array( 'isolated_string', 'verify_string_peg' ) as $key ) {
            if ( ! is_string( $copy[ $key ] ?? null ) || trim( $copy[ $key ] ) === '' ) {
                throw new \InvalidArgumentException( 'copy_missing_' . $key );
            }
            if ( preg_match( '/(tighten|loosen|turn the peg|clockwise|counterclockwise|بچرخان|سفت کن|شل کن)/iu', $copy[ $key ] ) ) {
                throw new \InvalidArgumentException( 'copy_contains_mechanical_instruction' );
            }
        }

        $modesIn = $document['modes'] ?? null;
        if ( ! is_array( $modesIn ) || count( $modesIn ) === 0 ) {
            throw new \InvalidArgumentException( 'modes_missing' );
        }
        $modeIds = array();
        $presetIds = array();
        $revisionIds = array();
        $modes = array();
        $variantMapping = null;
        $v = $instrument['variant_id'];
        foreach ( $modesIn as $mode ) {
            if ( ! is_array( $mode ) ) {
                throw new \InvalidArgumentException( 'invalid_mode' );
            }
            if ( ! is_string( $mode['mode_id'] ?? null ) || ! preg_match( self::ID_PATTERN, $mode['mode_id'] ) || isset( $modeIds[ $mode['mode_id'] ] ) ) {
                throw new \InvalidArgumentException( 'invalid_or_duplicate_mode_id' );
            }
            if ( ! is_string( $mode['name_fa'] ?? null ) || trim( $mode['name_fa'] ) === '' ) {
                throw new \InvalidArgumentException( 'mode_missing_name' );
            }
            $modeIds[ $mode['mode_id'] ] = true;
            $presetsIn = $mode['presets'] ?? null;
            if ( ! is_array( $presetsIn ) || count( $presetsIn ) === 0 ) {
                throw new \InvalidArgumentException( 'presets_missing' );
            }
            $presets = array();
            foreach ( $presetsIn as $preset ) {
                if ( ! is_array( $preset ) ) {
                    throw new \InvalidArgumentException( 'invalid_preset' );
                }
                foreach ( array( 'preset_id', 'name_fa', 'revision_id' ) as $key ) {
                    if ( ! is_string( $preset[ $key ] ?? null ) || trim( $preset[ $key ] ) === '' ) {
                        throw new \InvalidArgumentException( 'preset_missing_' . $key );
                    }
                }
                if ( ! preg_match( self::ID_PATTERN, $preset['preset_id'] ) || isset( $presetIds[ $preset['preset_id'] ] ) ) {
                    throw new \InvalidArgumentException( 'invalid_or_duplicate_preset_id' );
                }
                if ( isset( $revisionIds[ $preset['revision_id'] ] ) ) {
                    throw new \InvalidArgumentException( 'duplicate_revision_id' );
                }
                if ( ( $preset['mode_id'] ?? $mode['mode_id'] ) !== $mode['mode_id'] ) {
                    throw new \InvalidArgumentException( 'preset_mode_mismatch' );
                }
                $unitsIn = $preset['units'] ?? null;
                if ( ! is_array( $unitsIn ) || count( $unitsIn ) !== self::EXPECTED_UNIT_COUNT ) {
                    throw new \InvalidArgumentException( 'unit_coverage_mismatch' );
                }
                $unitIds = array();
                $pegIds = array();
                $units = array();
                foreach ( $unitsIn as $unit ) {
                    if ( ! is_array( $unit ) ) {
                        throw new \InvalidArgumentException( 'invalid_unit' );
                    }
                    foreach ( array( 'unit_id', 'peg_id', 'display_label', 'target' ) as $key ) {
                        if ( ! array_key_exists( $key, $unit ) || $unit[ $key ] === '' || $unit[ $key ] === null ) {
                            throw new \InvalidArgumentException( 'unit_missing_' . $key );
                        }
                    }
                    if ( ! is_string( $unit['unit_id'] ) || ! preg_match( self::ID_PATTERN, $unit['unit_id'] ) || isset( $unitIds[ $unit['unit_id'] ] ) ) {
                        throw new \InvalidArgumentException( 'invalid_or_duplicate_unit_id' );
                    }
                    if ( ! is_string( $unit['peg_id'] ) || ! preg_match( self::ID_PATTERN, $unit['peg_id'] ) || isset( $pegIds[ $unit['peg_id'] ] ) ) {
                        throw new \InvalidArgumentException( 'invalid_or_duplicate_peg_id' );
                    }
                    if ( ! is_string( $unit['display_label'] ) || trim( $unit['display_label'] ) === '' ) {
                        throw new \InvalidArgumentException( 'unit_missing_display_label' );
                    }
                    $unitIds[ $unit['unit_id'] ] = true;
                    $pegIds[ $unit['peg_id'] ] = true;
                    if ( ! is_array( $unit['target'] ) ) {
                        throw new \InvalidArgumentException( 'invalid_target' );
                    }
                    $target = self::projectTarget( $unit['target'] );
                    $unitRow = array(
                        'unit_id' => $unit['unit_id'],
                        'peg_id' => $unit['peg_id'],
                        'display_label' => $unit['display_label'],
                        'note_label_fa' => TuningMath::persianNoteLabel( $target ),
                        'tolerance_cents' => $unit['tolerance_cents'] ?? null,
                        'target' => $target,
                    );
                    if ( array_key_exists( 'min_hz', $unit ) && null !== $unit['min_hz'] ) {
                        $unitRow['min_hz'] = $unit['min_hz'];
                    }
                    if ( array_key_exists( 'max_hz', $unit ) && null !== $unit['max_hz'] ) {
                        $unitRow['max_hz'] = $unit['max_hz'];
                    }
                    $units[] = $unitRow;
                }
                $mapping = array();
                foreach ( $units as $unitRow ) {
                    $mapping[] = $unitRow['unit_id'] . '=>' . $unitRow['peg_id'];
                }
                if ( null === $variantMapping ) {
                    $variantMapping = $mapping;
                } elseif ( $variantMapping !== $mapping ) {
                    throw new \InvalidArgumentException( 'unstable_unit_peg_mapping' );
                }
                $revision = array(
                    'instrument_variant' => $v,
                    'mode_id' => $mode['mode_id'],
                    'preset_id' => $preset['preset_id'],
                    'revision_id' => $preset['revision_id'],
                    'expected_unit_count' => self::EXPECTED_UNIT_COUNT,
                    'allowed_tolerances_cents' => $preset['allowed_tolerances_cents'] ?? null,
                    'approved_min_hz' => $preset['approved_min_hz'] ?? null,
                    'approved_max_hz' => $preset['approved_max_hz'] ?? null,
                    'units' => $units,
                );
                if ( ! is_array( $revision['allowed_tolerances_cents'] ) || ! is_int( $revision['approved_min_hz'] ) || ! is_int( $revision['approved_max_hz'] ) ) {
                    throw new \InvalidArgumentException( 'preset_missing_validation_bounds' );
                }
                $resolved = TuningMath::validatePresetRevision( $revision, self::EXPECTED_UNIT_COUNT );
                $projectedUnits = array();
                foreach ( $revision['units'] as $unitRow ) {
                    $projectedUnit = array(
                        'unit_id' => $unitRow['unit_id'],
                        'peg_id' => $unitRow['peg_id'],
                        'display_label' => $unitRow['display_label'],
                        'note_label_fa' => TuningMath::persianNoteLabel( $unitRow['target'] ),
                        'tolerance_cents' => $unitRow['tolerance_cents'],
                        'target' => self::projectTarget( $unitRow['target'] ),
                        'resolved_hz' => $resolved[ $unitRow['unit_id'] ],
                    );
                    if ( array_key_exists( 'min_hz', $unitRow ) ) {
                        $projectedUnit['min_hz'] = $unitRow['min_hz'];
                    }
                    if ( array_key_exists( 'max_hz', $unitRow ) ) {
                        $projectedUnit['max_hz'] = $unitRow['max_hz'];
                    }
                    $projectedUnits[] = $projectedUnit;
                }
                $preset = array(
                    'preset_id' => $preset['preset_id'],
                    'name_fa' => $preset['name_fa'],
                    'revision_id' => $preset['revision_id'],
                    'revision' => array(
                        'instrument_variant' => $v,
                        'mode_id' => $mode['mode_id'],
                        'preset_id' => $preset['preset_id'],
                        'revision_id' => $preset['revision_id'],
                        'expected_unit_count' => self::EXPECTED_UNIT_COUNT,
                        'allowed_tolerances_cents' => $revision['allowed_tolerances_cents'],
                        'approved_min_hz' => $revision['approved_min_hz'],
                        'approved_max_hz' => $revision['approved_max_hz'],
                        'units' => $projectedUnits,
                    ),
                );
                $presets[] = $preset;
                $presetIds[ $preset['preset_id'] ] = true;
                $revisionIds[ $preset['revision_id'] ] = true;
            }
            $modes[] = array(
                'mode_id' => $mode['mode_id'],
                'name_fa' => $mode['name_fa'],
                'presets' => $presets,
            );
        }

        return array(
            'schema_version' => self::SCHEMA_VERSION,
            'teacher_approved' => true,
            'instrument' => array(
                'instrument_id' => $instrument['instrument_id'],
                'catalogue_slug' => $instrument['catalogue_slug'] ?? null,
                'variant_id' => $instrument['variant_id'],
                'name_fa' => $instrument['name_fa'],
                'variant_name_fa' => $instrument['variant_name_fa'],
                'preselected' => true,
                'string_count' => self::EXPECTED_UNIT_COUNT,
            ),
            'illustration' => array(
                'perspective_fa' => $illustration['perspective_fa'],
                'orientation' => 'fixed',
                'reviewed' => true,
                'string_count' => self::EXPECTED_UNIT_COUNT,
            ),
            'copy' => array(
                'isolated_string' => $copy['isolated_string'],
                'verify_string_peg' => $copy['verify_string_peg'],
                'teacher_reviewed' => true,
            ),
            'modes' => $modes,
        );
    }
}
