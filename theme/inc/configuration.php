<?php
/**
 * Safe presentation helpers for the Academy Configuration Centre.
 *
 * Only published configuration is read here. Inputs are validated by the Platform
 * ConfigurationValidator before publication, and output is escaped or allowlisted again.
 *
 * @package DelnavazanTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function dzn_theme_configuration_runtime_available() {
	return class_exists( '\\Delnavazan\\Platform\\Core\\Configuration\\ConfigurationRuntime' );
}

function dzn_theme_config_text( $key, $default = '' ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return $default;
	}
	try {
		$value = \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::text( $key );
		return $value !== '' ? $value : $default;
	} catch ( \Throwable $error ) {
		return $default;
	}
}

function dzn_theme_config_rich_text( $key, $default = '' ) {
	$value = dzn_theme_config_text( $key, $default );
	$lines = preg_split( '/\r\n|\r|\n/', $value );
	return implode( '<br>', array_map( 'esc_html', (array) $lines ) );
}

function dzn_theme_config_translation( $term, $locale = 'fa', $variables = array() ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return '';
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::translation( $term, $locale, $variables );
	} catch ( \Throwable $error ) {
		return '';
	}
}

function dzn_theme_configuration_logo_uri() {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return '';
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::logoUrl();
	} catch ( \Throwable $error ) {
		return '';
	}
}

function dzn_theme_configuration_icon( $key = 'appearance.approved_icon' ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return '';
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::approvedIconSvg( $key );
	} catch ( \Throwable $error ) {
		return '';
	}
}

function dzn_theme_configuration_announcement( $audience ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return null;
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::portalAnnouncement( $audience );
	} catch ( \Throwable $error ) {
		return null;
	}
}

function dzn_theme_configuration_portal_help( $audience ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return '';
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::portalHelp( $audience );
	} catch ( \Throwable $error ) {
		return '';
	}
}

function dzn_theme_configuration_policy_wording( $slug ) {
	if ( ! dzn_theme_configuration_runtime_available() ) {
		return '';
	}
	try {
		return \Delnavazan\Platform\Core\Configuration\ConfigurationRuntime::policyWording( $slug );
	} catch ( \Throwable $error ) {
		return '';
	}
}
