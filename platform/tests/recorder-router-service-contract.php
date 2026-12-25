<?php
/**
 * Source/unit contract for ORP-INFRA-003: the recorder worker and HTTP/template router
 * are separate systemd services, and the router is loopback-bound and exposes the
 * health/status/metrics/template endpoints used by operations and Egress.
 *
 * This is a static offline guard; live host service inventory remains operator/WP-M1 evidence.
 */
$root = dirname(__DIR__);
$read = static fn(string $relative): string => (string) file_get_contents($root . '/' . $relative);
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$routerUnit = $read('../services/infra/delnavazan-recorder-router.service');
$workerUnit = $read('../services/infra/delnavazan-recorder.service');
$playbackUnit = $read('../services/infra/delnavazan-playback.service');
$router = $read('../services/recorder-archiver/bin/router.php');
$envExample = $read('../services/infra/recorder.env.example');
$readme = $read('../services/infra/README.md');
$recordingDoc = $read('docs/RECORDING-PI-ARCHIVAL.md');

$assert(str_contains($workerUnit, 'ExecStart=/usr/bin/php /opt/delnavazan-recorder/bin/recorder.php work'), 'the recorder worker unit must continue to own the durable worker process');
$assert(!str_contains($workerUnit, 'bin/router.php'), 'the worker unit must not be repurposed to run the router');
$assert(str_contains($routerUnit, 'Description=Delnavazan recorder/template HTTP router'), 'the recorder router service must be declared separately');
$assert(str_contains($routerUnit, "After=network-online.target postgresql.service\nWants=network-online.target"), 'the router service must wait for network and PostgreSQL ordering');
$assert(str_contains($routerUnit, 'RequiresMountsFor=/srv/delnavazan-recordings /mnt/mbox'), 'the router service must require the recording storage and Pi archive mounts');
$assert(str_contains($routerUnit, "Type=simple\nUser=delnavazan-recorder\nGroup=delnavazan-recorder\nEnvironmentFile=/etc/delnavazan/recorder.env\n"), 'the router service must run as the recorder identity with the shared environment');
$assert(str_contains($routerUnit, 'ExecStart=/usr/bin/php -S 127.0.0.1:8091 /opt/delnavazan-recorder/bin/router.php'), 'the router service must invoke the repository router on the fixed loopback address rather than an environment-widened bind');
$assert(!str_contains($routerUnit, '${DZN_RECORDER_HTTP_BIND}'), 'the router service must not let the environment file widen the loopback listener');
$assert(str_contains($routerUnit, 'Restart=always') && str_contains($routerUnit, 'RestartSec=5'), 'the router service must restart on failure with bounded delay');
foreach (['NoNewPrivileges=true', 'PrivateTmp=true', 'ProtectSystem=strict', 'ProtectHome=true', 'ReadWritePaths=/srv/delnavazan-recordings /var/lib/delnavazan-recorder', 'UMask=0077', 'LimitNOFILE=65536'] as $directive) {
    $assert(str_contains($routerUnit, $directive), 'router service hardening missing: ' . $directive);
}
$assert(str_contains($routerUnit, "[Install]\nWantedBy=multi-user.target"), 'router service must be enabled as a normal multi-user unit');
$assert(str_contains($playbackUnit, 'ExecStart=/usr/bin/php -S ${DZN_PLAYBACK_BIND} /opt/delnavazan-playback/bin/router.php'), 'playback gateway unit must retain its independent router');

$assert(str_contains($envExample, 'DZN_RECORDER_HTTP_BIND=127.0.0.1:8091') && str_contains($envExample, 'DZN_EGRESS_TEMPLATE_URL=http://127.0.0.1:8091/egress/template'), 'recorder environment must keep the loopback router bind and template URL aligned');
$assert(str_contains($router, "if (\$path === '/metrics')") && str_contains($router, "if (\$path === '/health' || \$path === '/status')") && str_contains($router, "if (\$path === '/egress/template' || \$path === '/egress/template/')"), 'router must expose /metrics, /health, /status and /egress/template');
$assert(str_contains($router, "dzn_recorder_service_up") && str_contains($router, "dzn_recorder_ready"), 'router metrics must expose service and readiness gauges');
$assert(str_contains($router, 'data-dzn-recording-layout="dzn-two-person"') && str_contains($router, 'data-participant-region="a"') && str_contains($router, 'data-participant-region="b"'), 'router template must expose the approved two-person layout');
$assert(!str_contains($router, 'LIVEKIT_API_SECRET') && !str_contains($router, 'livekit_secret'), 'router must not embed provider secrets in template output');

$assert(str_contains($readme, 'systemctl enable --now delnavazan-recorder.service delnavazan-recorder-router.service delnavazan-playback.service'), 'deploy checklist must enable the worker, router and playback services');
$assert(str_contains($readme, 'systemctl show -p LoadState,UnitFileState,ActiveState,SubState,Restart delnavazan-recorder.service delnavazan-recorder-router.service delnavazan-playback.service'), 'deploy checklist must document the read-only host service inventory check');
$assert(str_contains($readme, 'delnavazan-recorder-router.service') && str_contains($readme, 'http://127.0.0.1:8091/metrics'), 'README must document the router service and loopback metrics endpoint');
$assert(str_contains($recordingDoc, 'delnavazan-recorder-router.service') && str_contains($recordingDoc, 'loopback `:8091`'), 'recording operations documentation must identify the router service and endpoint');

echo "Recorder router service contract passed\n";
