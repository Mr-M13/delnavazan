<?php
declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use Delnavazan\Gateway\Config as GatewayConfig;
use Delnavazan\Gateway\SessionStore;

$mode = (string) getenv('DZN_GW_MODE');
$root = (string) getenv('DZN_GW_ROOT');
$barrier = (string) getenv('DZN_GW_BARRIER');
$output = (string) getenv('DZN_GW_OUTPUT');
if ($mode === '' || $root === '' || $barrier === '' || $output === '') exit(2);

$deadline = microtime(true) + 10.0;
while (!is_file($barrier) && microtime(true) < $deadline) usleep(10000);
if (!is_file($barrier)) exit(3);

try {
    $store = new SessionStore(new GatewayConfig([
        'runtime_dir' => $root,
        'sweep_limit' => 50,
        'sweep_scan_limit' => 50,
        'maintenance_interval_seconds' => 60,
    ]));
    if ($mode === 'race') {
        $store->recordJti((string) getenv('DZN_GW_JTI'), (int) getenv('DZN_GW_EXPIRES'));
        file_put_contents($output, 'ok');
        exit(0);
    }
    if ($mode === 'produce') {
        $count = max(1, (int) getenv('DZN_GW_COUNT'));
        $expires = (int) getenv('DZN_GW_EXPIRES');
        for ($i = 0; $i < $count; $i++) $store->recordJti('producer-grant-' . $i, $expires);
        file_put_contents($output, 'ok');
        exit(0);
    }
    if ($mode === 'maintain') {
        $stop = (string) getenv('DZN_GW_STOP');
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline && ($stop === '' || !is_file($stop))) {
            $store->maintenance(time(), true);
            usleep(500);
        }
        file_put_contents($output, 'ok');
        exit(0);
    }
    exit(2);
} catch (Throwable $error) {
    file_put_contents($output, $error->getMessage());
    exit($mode === 'race' && $error->getMessage() === 'playback_grant_replayed' ? 0 : 4);
}
