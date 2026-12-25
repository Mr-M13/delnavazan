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
$service = (string) file_get_contents($root . '/platform/src/Core/Application/Finance/Pricing/RegionalPricingService.php');
$theme = (string) file_get_contents($root . '/theme/inc/pricing.php');
$script = (string) file_get_contents($root . '/theme/assets/js/pricing-region.js');
$failures = array();
$check = static function (string $name, bool $ok) use (&$failures): void {
    if (!$ok) $failures[] = $name;
};

foreach (array('detectUrl', 'ipwho', 'http://', 'https://') as $needle) {
    $check('pricing authority exposes no ' . $needle, stripos($service, $needle) === false);
    $check('theme fallback exposes no ' . $needle, stripos($theme, $needle) === false);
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
