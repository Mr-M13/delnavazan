<?php
/**
 * Disposable runtime fixture/helper for the read-only production release diagnostic.
 *
 * Synthetic local data only. The fixture setup and snapshot/assertion helpers run with
 * --skip-plugins --skip-themes so the stale-schema fixture never triggers plugin bootstrap repair
 * paths; the diagnostic itself is executed separately by the runner script under the same flags.
 */
if (getenv('DZN_RELEASE_DIAGNOSTIC_RUNTIME') === false
    || !defined('WP_CLI') || !WP_CLI
    || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Release diagnostic runtime refused.\n");
    exit(1);
}

global $wpdb;
$mode = (string) getenv('DZN_RELEASE_DIAGNOSTIC_RUNTIME');
$p = $wpdb->prefix . 'dzn_';

function dzn_release_diagnostic_runtime_assert(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException('Release diagnostic runtime failed: ' . $message);
}

if ($mode === 'setup') {
    // Stale schema plus a partial completed-migration marker: if delnavazan-platform.php were
    // loaded, plugins_loaded would call Migrator::maybe_upgrade() and mutate the schema/options.
    update_option('dzn_platform_schema_version', '58', false);
    update_option('dzn_platform_completed_migrations', array('052_payment_plan_choice'), false);
    update_option('dzn_financial_reconciliation_cursors', array(), false);
    $inserted = $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
        'dzn_platform_migration_lock',
        ''
    ));
    dzn_release_diagnostic_runtime_assert($inserted !== false, 'could not seed empty migration lock option row');
    delete_option('dzn_provider_evidence_system_user_id');
    delete_option('dzn_attendance_settlement_system_user_id');
    echo json_encode(array('setup' => true, 'schema' => (string) get_option('dzn_platform_schema_version'))), "\n";
} elseif ($mode === 'provision_actors') {
    require_once dirname(__DIR__) . '/src/Core/Application/ProviderEvidenceSystemActor.php';
    require_once dirname(__DIR__) . '/src/Core/Application/CanonicalAttendanceSettlementSystemActor.php';
    wp_set_current_user(1);
    $providerId = \Delnavazan\Platform\Core\Application\ProviderEvidenceSystemActor::provision();
    $settlementId = \Delnavazan\Platform\Core\Application\CanonicalAttendanceSettlementSystemActor::provision();
    dzn_release_diagnostic_runtime_assert($providerId > 0 && $settlementId > 0, 'actor provisioning failed');
    echo json_encode(array('provider_actor_id' => $providerId, 'settlement_actor_id' => $settlementId)), "\n";
} elseif ($mode === 'tamper_settlement_actor') {
    $settlementId = (int) get_option('dzn_attendance_settlement_system_user_id', 0);
    dzn_release_diagnostic_runtime_assert($settlementId > 0, 'settlement actor must exist before tamper');
    update_user_meta($settlementId, 'dzn_attendance_settlement_system_actor', '0');
    if (function_exists('clean_user_cache')) clean_user_cache($settlementId);
    echo json_encode(array('tampered_user_id' => $settlementId)), "\n";
} elseif ($mode === 'break_reads') {
    $renames = array(
        $p . 'commercial_payment_evidence' => $p . 'commercial_payment_evidence_hidden',
        $p . 'commercial_exceptions' => $p . 'commercial_exceptions_hidden',
        $p . 'finance_exceptions' => $p . 'finance_exceptions_hidden',
        $p . 'commercial_commands' => $p . 'commercial_commands_hidden',
        $p . 'canonical_attendance_cases' => $p . 'canonical_attendance_cases_hidden',
        $p . 'teacher_principal_links' => $p . 'teacher_principal_links_hidden',
    );
    $broken = array();
    foreach ($renames as $from => $to) {
        $existsFrom = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $from));
        if ((string) $existsFrom !== $from) continue;
        $existsTo = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $to));
        dzn_release_diagnostic_runtime_assert((string) $existsTo !== $to, 'hidden table already exists: ' . $to);
        $renamed = $wpdb->query("RENAME TABLE `{$from}` TO `{$to}`");
        dzn_release_diagnostic_runtime_assert($renamed !== false, 'could not hide table: ' . $from);
        $broken[] = $from;
    }
    dzn_release_diagnostic_runtime_assert(count($broken) === count($renames), 'all expected tables must be hidden');
    echo json_encode(array('broken_tables' => $broken)), "\n";
} elseif ($mode === 'snapshot') {
    $tables = $wpdb->get_col('SHOW TABLES');
    sort($tables);
    $snapshot = array();
    foreach ((array) $tables as $table) {
        $quoted = str_replace('`', '``', (string) $table);
        $row = $wpdb->get_row("CHECKSUM TABLE `{$quoted}`", ARRAY_A);
        $snapshot[(string) $table] = is_array($row) ? ($row['Checksum'] ?? null) : null;
    }
    echo json_encode($snapshot, JSON_UNESCAPED_SLASHES), "\n";
} else {
    fwrite(STDERR, "Unknown release diagnostic runtime mode.\n");
    exit(1);
}
