<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$script = $root . '/deployment/qa/production-rollback-decision.sh';
if (!is_file($script)) {
    fwrite(STDERR, "FAIL missing production-rollback-decision.sh\n");
    exit(1);
}

function decision(string $script, string $primary, string $confirmation, string $db, string $committed): array
{
    $cmd = escapeshellarg('bash') . ' ' . escapeshellarg($script) . ' '
        . escapeshellarg($primary) . ' ' . escapeshellarg($confirmation) . ' '
        . escapeshellarg($db) . ' ' . escapeshellarg($committed) . ' 2>&1';
    exec($cmd, $output, $code);
    if ($code !== 0) {
        fwrite(STDERR, "FAIL decision exited {$code}: " . implode("\n", $output) . "\n");
        exit(1);
    }
    $parsed = [];
    foreach ($output as $line) {
        if (preg_match('/^([A-Z_]+)=(.*)$/', $line, $m)) {
            $parsed[$m[1]] = $m[2];
        }
    }
    return $parsed;
}

$cases = [
    ['success', 'skipped', 'unchanged', 'yes', 'none', 'post_deploy_smoke_passed'],
    ['failure', 'success', 'migrated', 'yes', 'none', 'transient_primary_smoke_failure'],
    ['failure', 'failure', 'unchanged', 'no', 'none', 'deployment_not_committed'],
    ['failure', 'failure', 'migrated', 'yes', 'none', 'database_changed_or_unknown_requires_operator_restore'],
    ['failure', 'failure', 'unknown', 'yes', 'none', 'database_changed_or_unknown_requires_operator_restore'],
    ['failure', 'failure', 'unchanged', 'yes', 'app', 'confirmed_smoke_failure_with_unchanged_database'],
    ['failure', 'skipped', 'unchanged', 'yes', 'app', 'confirmed_smoke_failure_with_unchanged_database'],
];
foreach ($cases as [$primary, $confirmation, $db, $committed, $expectedRollback, $expectedReason]) {
    $result = decision($script, $primary, $confirmation, $db, $committed);
    if (($result['ROLLBACK'] ?? '') !== $expectedRollback || ($result['REASON'] ?? '') !== $expectedReason) {
        fwrite(STDERR, "FAIL rollback decision for {$primary}/{$confirmation}/{$db}/{$committed}: got " . json_encode($result) . "\n");
        exit(1);
    }
}

// Invalid inputs must fail closed (non-zero) rather than guessing.
$cmd = escapeshellarg('bash') . ' ' . escapeshellarg($script) . " failure failure maybe yes >/dev/null 2>&1";
exec($cmd, $out, $code);
if ($code === 0) {
    fwrite(STDERR, "FAIL invalid database compatibility must fail closed\n");
    exit(1);
}

echo "PASS production rollback decision unit\n";
