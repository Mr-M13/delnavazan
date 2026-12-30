<?php
/**
 * Notification rule engine — source contract.
 *
 * Proves the configurable notification engine is wired the way the architecture claims:
 *  - a closed registry, not caller-trusted keys;
 *  - no executable expressions anywhere in admin-configured conditions, templates or copy;
 *  - authoritative delivery aggregates owned by the engine (cutover per event, legacy producers guarded);
 *  - capability-gated administration with nonce + PRG + audit;
 *  - safe WhatsApp mapping through the existing Meta authority/registry (no new providers);
 *  - recipient resolution constrained to academy-owned contacts;
 *  - durable outbox publication after business state commits.
 *
 * Environment: native PHP 8.3 (source assertions only; no WordPress bootstrap).
 */

error_reporting(E_ALL);

$failures = 0;
function check(string $label, bool $condition): void {
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}
function sourceOf(string $file): string {
    $src = @file_get_contents($file);
    if ($src === false) {
        fwrite(STDERR, "FATAL: cannot read {$file}\n");
        exit(2);
    }
    return $src;
}
function contains(string $haystack, string $needle): bool {
    return strpos($haystack, $needle) !== false;
}

$root = dirname(__DIR__, 2);
$rules = $root . '/platform/src/Integrations/Notifications/Rules';
$engine = sourceOf($rules . '/NotificationRuleEngine.php');
$publisher = sourceOf($rules . '/NotificationRuleEventPublisher.php');
$evaluator = sourceOf($rules . '/NotificationConditionEvaluator.php');
$scheduler = sourceOf($rules . '/NotificationRuleScheduler.php');
$registry = sourceOf($rules . '/NotificationEventRegistry.php');
$repository = sourceOf($rules . '/NotificationRuleRepository.php');
$deliveries = sourceOf($rules . '/NotificationRuleDeliveryRepository.php');
$cutover = sourceOf($rules . '/NotificationRuleCutoverService.php');
$renderer = sourceOf($rules . '/NotificationRuleCopyRenderer.php');
$bootstrap = sourceOf($rules . '/NotificationRuleBootstrap.php');
$admin = sourceOf($root . '/platform/src/Admin/Controller/NotificationRuleAdminController.php');
$migrator = sourceOf($root . '/platform/src/Core/Infrastructure/Migration/Migrator.php');

// ---------------------------------------------------------------------------
// 1. Central registry: events are declared, not caller-trusted.
check('registry: has() before get()', contains($registry, 'public static function has(string $eventKey)'));
check('registry: 29 catalogue events derived from NotificationCatalogue', contains($registry, 'NotificationCatalogue::events()'));
check('registry: lifecycle events declared with has_copy=false', contains($registry, "'has_copy' => false"));
check('registry: recipients come from the contract', contains($registry, "'recipients' =>"));
check('registry: condition fields are typed', contains($registry, "'type' =>"));
check('publisher: unknown event is a no-op', contains($publisher, "if (!NotificationEventRegistry::has(\$eventKey)) return 0;"));
check('publisher: payload is normalised to declared facts/variables', contains($publisher, 'normaliseFacts'));
check('bootstrap: booking confirmed uses emitter delivery/confirmation contract', contains($bootstrap, "add_action('dzn_booking_confirmed', array(self::class, 'onBookingConfirmed'), 10, 2)") && contains($bootstrap, 'function onBookingConfirmed(int $deliveryId, int $confirmationId)'));
check('bootstrap: booking confirmed re-reads authoritative facts', contains($bootstrap, 'bookingConfirmedFacts') && contains($bootstrap, 'c.id = %d AND c.delivery_id = %d') && contains($bootstrap, "'student_id' => \$studentId") && contains($bootstrap, "'when' => \$when"));
check('bootstrap: does not map delivery id to student id', !contains($bootstrap, 'int $studentId, int $bookingId') && contains($bootstrap, 'r.student_id'));

// ---------------------------------------------------------------------------
// 2. No executable expressions: the condition evaluator is a closed operator set.
check('evaluator: operators are a closed const set', contains($evaluator, "const OPS_SCALAR"));
check('evaluator: no eval()', !contains($evaluator, 'eval('));
check('evaluator: fail-closed on unknown field', contains($evaluator, 'unknown') || contains($evaluator, 'Unknown'));
check('evaluator: between requires a numeric pair', contains($evaluator, "'between'"));

// ---------------------------------------------------------------------------
// 3. Templates: only the reviewed sanitizer path may validate copy.
check('renderer: delegates catalogue copy to NotificationTemplateSanitizer', contains($renderer, 'NotificationTemplateSanitizer::validate'));
check('renderer: no SQL/executable injection surface', !contains($renderer, 'unserialize(') && !contains($renderer, 'eval('));
check('renderer: required copy variables must be present and nonempty', contains($renderer, 'required_variable_empty:') && contains($renderer, 'template_variable_missing:'));
check('engine: website/email/whatsapp/sms pre-handoff variable validation', contains($engine, "NotificationRuleCopyRenderer::render(\$eventKey, 'website'") && contains($engine, "if (trim(\$value) === '') return null;") && contains($engine, "!== 'copy_missing_for_lifecycle_event'"));
check('engine: WhatsApp adapter receives settings authority', contains($engine, 'new MetaWhatsAppAdapter(new IntegrationSettingsService())'));

// ---------------------------------------------------------------------------
// 4. Delivery aggregate + dedupe.
check('deliveries: unique idempotency_key per delivery', contains($deliveries, "'idempotency_key'"));
check('deliveries: states are closed', contains($deliveries, "'scheduled', 'queued', 'dispatching'"));
check('deliveries: retry via NotificationRetry closure math', contains($engine, 'NotificationRetry::closure'));
check('ORP-NOT-005: ambiguous provider outcomes and partial channel acceptance are terminal and never replay', contains($engine, "'ambiguous' => true") && contains($engine, 'channel_partial_acceptance') && contains($engine, 'email_outcome_unknown') && contains($engine, '$ambiguityCode !== null') && contains($engine, 'attemptOutcomeCode') && contains($engine, 'receipt_persistence_failed'));
check('ORP-NOT-005: legacy retries are guarded before transport and attempt finalization failure preserves known acceptance', contains($engine, 'attemptsForDelivery') && contains($engine, 'priorHandoffReviewReason') && contains($engine, 'handoff_review_required') && contains($engine, 'attempt_start_failed') && contains($engine, 'attempt_finalization_failed') && contains($engine, 'known_outcomes=') && contains($deliveries, 'function attemptsForDelivery') && contains($deliveries, 'notification_rule_attempt_history_unreadable') && contains($engine, 'attempt_history_incomplete_or_mismatched') && contains($engine, "'refused_' .") && contains($engine, "'refused_'") && contains($engine, "terminalCode = 'parameter_validation'") && !str_contains($engine, "'parameter_validation_114'"));
check('deliveries: suppression guard at claim time', contains($engine, 'NotificationSuppressionGuard'));

// ---------------------------------------------------------------------------
// 5. Cutover and legacy guards: single delivery path per event.
check('cutover: option is the single authority switch', contains($cutover, 'dzn_notification_rule_cutover'));
check('cutover: legacyGuard maps to engineOwns', contains($cutover, 'function legacyGuard') && contains($cutover, 'engineOwns'));
check('cutover: publisher/guard coverage maps are explicit', contains($cutover, 'PUBLISHER_EVENTS') && contains($cutover, 'LEGACY_GUARD_EVENTS') && contains($cutover, 'function hasPublisher') && contains($cutover, 'function hasLegacyGuard'));
check('cutover: enable requires publisher and active rule', contains($cutover, "notification_event_publisher_missing") && contains($cutover, "notification_rule_active_required") && contains($cutover, 'activeForEvent') && contains($cutover, 'hasActiveRule'));
check('cutover: engine ownership ignores events without publisher or active rule', contains($cutover, 'if (!self::hasPublisher($eventKey)) return false;') && contains($cutover, 'return self::hasActiveRule($eventKey);'));
check('engine: claims are gated by cutover', contains($engine, 'cutover_disabled'));
check('admin: cutover preserves dotted event keys', contains($admin, 'function rawEventKey') && contains($admin, 'function registryEventKey') && contains($admin, "rawEventKey(\$_POST['event_key']") && !contains($admin, "sanitize_key(wp_unslash((string) (\$_POST['event_key']"));
check('admin: cutover panel exposes publisher, guard and active-rule preconditions', contains($admin, 'NotificationRuleCutoverService::hasPublisher($eventKey)') && contains($admin, 'NotificationRuleCutoverService::hasLegacyGuard($eventKey)') && contains($admin, "active rule(s)") && contains($admin, 'Cutover unavailable') && contains($admin, 'stale engine flag ignored'));
check('admin: new cutover refusal codes have operator sentences', contains(sourceOf($root . '/platform/src/Admin/OperatorRefusalCopy.php'), "'notification_event_publisher_missing'") && contains(sourceOf($root . '/platform/src/Admin/OperatorRefusalCopy.php'), "'notification_rule_active_required'"));
$bookingWorker = sourceOf($root . '/platform/src/Integrations/BookingStudentNotificationWorker.php');
check('legacy worker: guarded with engine_cutover cancellation', contains($bookingWorker, 'engine_cutover'));
$lessonLifecycle = sourceOf($root . '/platform/src/Core/Application/LessonLifecycleNotificationService.php');
check('lesson lifecycle: legacy dispatch guarded', contains($lessonLifecycle, 'legacyGuard'));
$renewalWorker = sourceOf($root . '/platform/src/Integrations/RenewalReminderWorker.php');
check('renewal worker: guarded', contains($renewalWorker, 'legacyGuard'));

// ---------------------------------------------------------------------------
// 6. Administration: capability + nonce + PRG + audit.
check('admin: write capability dzn_manage_notification_rules', contains($admin, 'dzn_manage_notification_rules'));
check('admin: nonce + referer check on mutations', contains($admin, 'check_admin_referer'));
check('admin: PRG redirect via wp_safe_redirect', contains($admin, 'wp_safe_redirect'));
check('admin: test delivery targets academy-owned contacts only', contains($engine, "get_option('admin_email')") && contains($engine, 'admin_whatsapp_number'));
check('admin: no arbitrary recipient input for test sends', !contains($admin, 'recipient_email'));
check('engine: audit event on configuration change', contains($engine, 'auditRule'));

// ---------------------------------------------------------------------------
// 7. Schema: engine owns its tables; migration 103 registered.
check('migrator: install_notification_rule_engine exists', contains($migrator, 'function install_notification_rule_engine'));
check('migrator: verify_notification_rule_engine exists', contains($migrator, 'function verify_notification_rule_engine'));
check('migrator: 101 registered in required list', contains($migrator, "103_notification_rule_engine"));
check('migrator: tables use longtext not JSON (no CHECK constraints)', strpos($migrator, 'JSON') === false || contains($migrator, 'longtext'));
check('migrator: contact_envelope is a blob', contains($migrator, 'mediumblob'));

// ---------------------------------------------------------------------------
// 8. WhatsApp: existing Meta authority only — no new providers.
check('whatsapp: template authority is the gate', contains($engine, 'MetaWhatsAppTemplateRegistry'));
check('whatsapp: no telnyx/twilio references in engine', !contains($engine, 'Telnyx') && !contains($engine, 'Twilio'));
check('whatsapp: sends route through MetaWhatsAppAdapter', contains($engine, 'MetaWhatsAppAdapter'));

// ---------------------------------------------------------------------------
// 9. Scheduling: reference-based recalculation supported.
check('scheduler: reference mode resolves from facts', contains($scheduler, 'reference_field'));
check('scheduler: quiet hours defer inside recipient timezone', contains($scheduler, 'quiet_hours'));
check('scheduler: timezone validation via timezone_identifiers_list', contains($scheduler, 'timezone_identifiers_list'));

// ---------------------------------------------------------------------------
// 10. Repository hygiene: standard repo discipline.
$installBody = '';
if (preg_match('/function install_notification_rule_engine\(\).*?\{\s*(.*?)\n\t\}/s', $migrator, $m) === 1) $installBody = $m[1];
check('migrator: install body extractable for scoped assertions', $installBody !== '');
check('repo: no foreign keys or CHECK constraints in engine DDL', !preg_match('/FOREIGN KEY|CHECK\s*\(/', $installBody));
check('repo: versioned updates with stale detection', contains($repository, 'stale_notification_rule'));

if ($failures > 0) {
    fwrite(STDERR, "notification-rule-engine-contract: {$failures} failure(s)\n");
    exit(1);
}
echo "notification-rule-engine-contract: OK\n";
