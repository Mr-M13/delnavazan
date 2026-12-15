<?php
namespace Delnavazan\Platform\Tuner;

/**
 * Effective tuner feature flags and their configuration source.
 *
 * The Setar pilot is disabled by default and only an explicit constant,
 * environment value or exact application option value "1" enables it. Raw
 * values are never returned by report().
 */
final class TunerFeatureFlags {
    public const PILOT_ENABLED = 'DZN_TUNER_PILOT_ENABLED';
    public const PILOT_OPTION = 'dzn_tuner_pilot_enabled';

    public static function pilotEnabled(): bool {
        return self::report()['pilot_enabled']['effective'];
    }

    /** @return array{pilot_enabled:array{effective:bool,source:string}} */
    public static function report(): array {
        return array( 'pilot_enabled' => self::resolve( self::PILOT_ENABLED, false, self::PILOT_OPTION ) );
    }

    /** @return array{effective:bool,source:string} */
    private static function resolve( string $name, bool $default, string $option ): array {
        if ( defined( $name ) ) {
            return array( 'effective' => self::normalise( (string) constant( $name ) ), 'source' => 'constant' );
        }
        $environment = getenv( $name );
        if ( is_string( $environment ) && trim( $environment ) !== '' ) {
            return array( 'effective' => self::normalise( $environment ), 'source' => 'environment' );
        }
        if ( function_exists( 'get_option' ) ) {
            // Only the exact literal string "1" enables the pilot through the option.
            $value = get_option( $option, null );
            if ( $value !== null ) {
                return array( 'effective' => (string) $value === '1', 'source' => 'application_option' );
            }
        }
        return array( 'effective' => $default, 'source' => 'default' );
    }

    private static function normalise( string $value ): bool {
        $value = strtolower( trim( $value ) );
        if ( $value === '' ) return false;
        return ! in_array( $value, array( '0', 'false', 'off', 'no' ), true );
    }
}
