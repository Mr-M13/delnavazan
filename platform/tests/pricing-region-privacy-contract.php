<?php
/**
 * ORP-SEC-004 / A-15.3: public pricing presentation must perform no browser-side external
 * region lookup. The authority and theme fallback expose only authored region data and the
 * browser script selects stored/manual/default region locally.
 *
 * Environment: native PHP 8.3 (source assertions only; no network, WordPress bootstrap or DB).
 */
error_reporting(E_ALL);

$root = dirname(__DIR__, 2);
$paths = array(
    'service' => $root . '/platform/src/Core/Application/Finance/Pricing/RegionalPricingService.php',
    'theme' => $root . '/theme/inc/pricing.php',
    'script' => $root . '/theme/assets/js/pricing-region.js',
    'assets' => $root . '/theme/inc/assets.php',
);
$contents = array();
foreach ($paths as $name => $path) {
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Pricing region privacy contract source missing: ' . $name);
    }
    $data = file_get_contents($path);
    if (!is_string($data) || $data === '') {
        throw new RuntimeException('Pricing region privacy contract source unreadable or empty: ' . $name);
    }
    $contents[$name] = $data;
}
$service = $contents['service'];
$theme = $contents['theme'];
$script = $contents['script'];
$assets = $contents['assets'];
$failures = array();
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) $failures[] = $name;
};

foreach (array('final class RegionalPricingService', 'public function publicConfig', "'storageKey' => 'dzn-pricing-region'", "'regions' => \$regions", 'RegionalPricingRule::DEFAULT_REGION') as $needle) {
    $check('pricing authority retains ' . $needle, strpos($service, $needle) !== false);
}
foreach (array('function dzn_theme_pricing_presentation_config', "'storageKey' => 'dzn-pricing-region'", "'defaultRegion' => 'US'") as $needle) {
    $check('theme pricing fallback retains ' . $needle, strpos($theme, $needle) !== false);
}
foreach (array('dzn_theme_pricing_presentation_config()', "wp_localize_script( 'delnavazan-pricing-region', 'dznThemePricing'") as $needle) {
    $check('theme asset loader retains ' . $needle, strpos($assets, $needle) !== false);
}
foreach (array('detectUrl', 'ipwho', 'http://', 'https://') as $needle) {
    $check('pricing authority exposes no ' . $needle, stripos($service, $needle) === false);
    $check('theme fallback exposes no ' . $needle, stripos($theme, $needle) === false);
}
foreach (array('detectUrl', 'ipwho') as $needle) {
    $check('theme asset loader exposes no ' . $needle, stripos($assets, $needle) === false);
}
foreach (array('fetch(', 'XMLHttpRequest', 'sendBeacon', 'navigator.geolocation', 'detectUrl', 'ipwho', 'countryToRegion', 'http://', 'https://') as $needle) {
    $check('pricing browser script contains no ' . $needle, stripos($script, $needle) === false);
}
foreach (array('dznThemePricing', 'localStorage', 'dzn-pricing-region', 'config.defaultRegion', 'showDefault', 'showRegion', 'instalmentDisplayPersian', 'item.currency || code', "addEventListener('change'") as $needle) {
    $check('pricing browser script retains ' . $needle, strpos($script, $needle) !== false);
}
if ($failures !== array()) {
    throw new RuntimeException('Pricing region privacy contract failed: ' . implode('; ', $failures));
}
echo "pricing-region-privacy-contract: OK\n";
