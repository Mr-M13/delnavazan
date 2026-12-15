<?php
declare( strict_types=1 );

/**
 * Isolated unit checks for the default-off tuner pilot flag.
 * No WordPress bootstrap is loaded; get_option is stubbed locally.
 */
$GLOBALS['dzn_test_tuner_option'] = null;
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = null ) {
		return 'dzn_tuner_pilot_enabled' === $name ? $GLOBALS['dzn_test_tuner_option'] : $default;
	}
}

require_once __DIR__ . '/../src/Tuner/TunerFeatureFlags.php';

use Delnavazan\Platform\Tuner\TunerFeatureFlags;

$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

putenv( 'DZN_TUNER_PILOT_ENABLED' );
$GLOBALS['dzn_test_tuner_option'] = null;
$assert( TunerFeatureFlags::pilotEnabled() === false, 'default off' );
$report = TunerFeatureFlags::report();
$assert( ( $report['pilot_enabled']['source'] ?? '' ) === 'default', 'default source' );
$assert( array_keys( $report ) === array( 'pilot_enabled' ), 'report keys' );
$assert( array_keys( $report['pilot_enabled'] ) === array( 'effective', 'source' ), 'report entry keys only' );

$GLOBALS['dzn_test_tuner_option'] = '1';
$assert( TunerFeatureFlags::pilotEnabled() === true, 'option exact 1 enables' );
$assert( TunerFeatureFlags::report()['pilot_enabled']['source'] === 'application_option', 'option source' );

$GLOBALS['dzn_test_tuner_option'] = 'true';
$assert( TunerFeatureFlags::pilotEnabled() === false, 'option non-1 does not enable' );
$assert( TunerFeatureFlags::report()['pilot_enabled']['source'] === 'application_option', 'option false source' );

$GLOBALS['dzn_test_tuner_option'] = '1';
putenv( 'DZN_TUNER_PILOT_ENABLED=1' );
$assert( TunerFeatureFlags::pilotEnabled() === true, 'environment 1 enables' );
$assert( TunerFeatureFlags::report()['pilot_enabled']['source'] === 'environment', 'environment beats option' );

putenv( 'DZN_TUNER_PILOT_ENABLED=0' );
$assert( TunerFeatureFlags::pilotEnabled() === false, 'environment 0 disables' );
$assert( TunerFeatureFlags::report()['pilot_enabled']['source'] === 'environment', 'environment false source' );

putenv( 'DZN_TUNER_PILOT_ENABLED=' );

if ( $failures ) {
	fwrite( STDERR, "tuner-feature-flags-unit failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-feature-flags-unit: OK\n";
