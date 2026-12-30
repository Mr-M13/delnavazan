<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\NotificationHandoffAmbiguity;
use Delnavazan\Platform\Core\Application\NotificationRetry;
use Delnavazan\Platform\Core\Application\NotificationRule;
use Delnavazan\Platform\Core\Application\NotificationSuppressionGuard;
use Delnavazan\Platform\Core\Application\NotificationSupport;
use Delnavazan\Platform\Core\Application\PortalNotificationRecorder;
use Delnavazan\Platform\Core\Infrastructure\ReadModel\StudentNotificationRecipientReadModel;
use Delnavazan\Platform\Integrations\Notifications\DelnavazanEmailRenderer;
use Delnavazan\Platform\Integrations\MetaWhatsAppAdapter;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator;
use Delnavazan\Platform\Integrations\SmsIrAdapter;

require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';
require_once __DIR__ . '/../../../Core/Application/NotificationHandoffAmbiguity.php';
require_once __DIR__ . '/../../../Core/Application/NotificationRetry.php';
require_once __DIR__ . '/../../../Core/Application/NotificationRule.php';
require_once __DIR__ . '/../../../Core/Application/NotificationSuppressionGuard.php';
require_once __DIR__ . '/../../../Core/Application/IntegrationSettingsService.php';
require_once __DIR__ . '/../../../Core/Application/PortalNotificationRecorder.php';
require_once __DIR__ . '/../../../Core/Infrastructure/ReadModel/StudentNotificationRecipientReadModel.php';
require_once __DIR__ . '/../DelnavazanEmailRenderer.php';
require_once __DIR__ . '/../../MetaWhatsAppAdapter.php';
require_once __DIR__ . '/../../SmsIrAdapter.php';
require_once __DIR__ . '/../MetaWhatsAppTemplateRegistry.php';
require_once __DIR__ . '/../NotificationCatalogue.php';
require_once __DIR__ . '/../SmsIrTemplateRegistry.php';
require_once __DIR__ . '/../SmsParameterValidator.php';
require_once __DIR__ . '/NotificationEventRegistry.php';
require_once __DIR__ . '/NotificationConditionEvaluator.php';
require_once __DIR__ . '/NotificationRuleScheduler.php';
require_once __DIR__ . '/NotificationRuleCopyRenderer.php';
require_once __DIR__ . '/NotificationRuleRepository.php';
require_once __DIR__ . '/NotificationRuleDeliveryRepository.php';
require_once __DIR__ . '/NotificationRuleReconciliationService.php';
require_once __DIR__ . '/NotificationRuleCutoverService.php';
require_once __DIR__ . '/TeacherNotificationContactReadModel.php';

/**
 * The configurable notification engine.
 *
 * Inbound: published domain events (NotificationRuleEventPublisher) land in the outbox and are
 * expanded into per-recipient deliveries by active rules whose conditions hold. Delivery is durable
 * and idempotent; every hand-off records an attempt and every failure re-arms through the same
 * NotificationRetry closure mathematics the S engine uses.
 *
 * Outbound: after the rule copy renders, each channel hands off through the production adapters —
 * DelnavazanEmailRenderer for email, MetaWhatsAppAdapter for WhatsApp (approved Meta templates
 * only), SmsIrAdapter for SMS, PortalNotificationRecorder for the website inbox. The rule engine
 * never invents a provider path; every hand-off reuses the shipped, reviewed adapters.
 */
final class NotificationRuleEngine {
    public const CAPABILITY = 'dzn_manage_notification_rules';
    private const RULE_STATES = array('draft', 'active', 'inactive');
    private const LOCALES = array('fa-IR', 'en');

    public function __construct(
        private NotificationRuleRepository $rules = new NotificationRuleRepository(),
        private NotificationRuleDeliveryRepository $deliveries = new NotificationRuleDeliveryRepository(),
        private NotificationRuleReconciliationService $reconciliation = new NotificationRuleReconciliationService(),
        private NotificationRuleCutoverService $cutover = new NotificationRuleCutoverService(),
        private ?StudentNotificationRecipientReadModel $studentContacts = null,
        private ?TeacherNotificationContactReadModel $teacherContacts = null
    ) {
        $this->studentContacts ??= new StudentNotificationRecipientReadModel();
        $this->teacherContacts ??= new TeacherNotificationContactReadModel();
    }

    /* ============================================================ inbound event processing */

    /**
     * Process the oldest pending outbox events. Each event is processed in its own transaction:
     * reconciliation first (suppress/recalculate older deliveries), then expansion into deliveries.
     * @return int number of events processed
     */
    public function processPendingEvents(int $limit = 50): int {
        $processed = 0;
        foreach ($this->deliveries->pendingEvents($limit) as $event) {
            try {
                $this->processEvent((int) $event->id);
                $processed++;
            } catch (\Throwable $e) {
                $this->logEventFailure((int) $event->id, $e->getMessage());
            }
        }
        return $processed;
    }

    /** Expand one outbox event into deliveries and mark it processed. */
    public function processEvent(int $eventId): void {
        $this->deliveries->begin();
        try {
            $event = $this->deliveries->event($eventId, true);
            if ($event === null || (string) $event->state !== 'pending') {
                $this->deliveries->commit();
                return;
            }
            $payload = $this->decodeJson((string) $event->payload);
            $facts = (array) ($payload['facts'] ?? $payload);
            $eventKey = (string) $event->event_key;
            $subjectKind = (string) $event->subject_kind;
            $subjectId = (int) $event->subject_id;
            $now = (string) $event->observed_at;

            // Compensating events run before new deliveries so an obsolete queued delivery never
            // races its own suppression.
            $this->deliveries->commit();
            $this->reconciliation->reconcile($eventKey, $facts);
            $this->deliveries->begin();
            $event = $this->deliveries->event($eventId, true);
            if ($event === null || (string) $event->state !== 'pending') {
                $this->deliveries->commit();
                return;
            }

            foreach ($this->rules->activeForEvent($eventKey) as $definition) {
                if (!$this->cutover->engineOwns($eventKey)) continue;
                $version = $this->rules->version((int) $definition->active_version_id);
                if ($version === null || (string) $version->state !== 'active') continue;
                $this->expandRule($definition, $version, $event, $facts, $subjectKind, $subjectId, $now);
            }
            $this->deliveries->markEventProcessed($eventId, gmdate('Y-m-d H:i:s'));
            $this->deliveries->commit();
        } catch (\Throwable $e) {
            $this->deliveries->rollback();
            throw $e;
        }
    }

    private function expandRule(object $definition, object $version, object $event, array $facts, string $subjectKind, int $subjectId, string $now): void {
        $eventKey = (string) $event->event_key;
        $tree = $this->decodeJson((string) $version->condition_tree);
        $fields = NotificationEventRegistry::conditionFields($eventKey);
        if (!NotificationConditionEvaluator::evaluate($tree, $fields, $facts)) return;

        $recipientConfig = $this->decodeJson((string) $version->recipient_config);
        $allowedRecipients = (array) ($recipientConfig['recipients'] ?? NotificationEventRegistry::recipients($eventKey));
        foreach ($allowedRecipients as $recipientKind) {
            $recipientId = $this->recipientIdFor($recipientKind, $facts, $subjectKind, $subjectId);
            $this->createDelivery($definition, $version, $event, $facts, $recipientKind, $recipientId, $now);
        }
    }

    private function recipientIdFor(string $recipientKind, array $facts, string $subjectKind, int $subjectId): int {
        if ($recipientKind === 'admin') return 0;
        return (int) ($facts[$recipientKind . '_id'] ?? ($subjectKind === $recipientKind ? $subjectId : 0));
    }

    private function createDelivery(object $definition, object $version, object $event, array $facts, string $recipientKind, int $recipientId, string $now): void {
        $eventKey = (string) $event->event_key;
        $ruleId = (int) $definition->id;
        $versionId = (int) $version->id;

        $contact = $this->resolveContact($recipientKind, $recipientId);
        $skipReason = $contact === null ? 'recipient_unresolvable' : (!$contact['opted_in'] ? 'recipient_not_opted_in' : null);
        if ($skipReason !== null) {
            $this->deliveries->insertLog(array(
                'delivery_id' => 0, 'event_key' => $eventKey, 'rule_id' => $ruleId, 'level' => 'info',
                'code' => 'skipped', 'detail' => $skipReason . ' ' . $recipientKind . ':' . $recipientId, 'created_at' => gmdate('Y-m-d H:i:s'),
            ));
            return;
        }

        $schedule = $this->decodeJson((string) $version->schedule_config);
        $timezone = (string) ($contact['timezone'] ?: 'UTC');
        $resolved = NotificationRuleScheduler::resolve($schedule, $facts, $now, $timezone);
        if (!$resolved['ok']) {
            $this->deliveries->insertLog(array(
                'delivery_id' => 0, 'event_key' => $eventKey, 'rule_id' => $ruleId, 'level' => 'error',
                'code' => 'schedule_error', 'detail' => (string) $resolved['error'], 'created_at' => gmdate('Y-m-d H:i:s'),
            ));
            return;
        }

        $channels = $this->effectiveChannels((string) $version->channel_config, $eventKey);
        if ($channels === array()) {
            $this->deliveries->insertLog(array(
                'delivery_id' => 0, 'event_key' => $eventKey, 'rule_id' => $ruleId, 'level' => 'info',
                'code' => 'skipped', 'detail' => 'no_permitted_channels', 'created_at' => gmdate('Y-m-d H:i:s'),
            ));
            return;
        }

        $idempotencyKey = hash_hmac('sha256', 'rule_delivery:' . $ruleId . ':' . $versionId . ':' . $event->id . ':' . $recipientKind . ':' . $recipientId, NotificationSupport::salt());
        $deliveryId = $this->deliveries->insertDelivery(array(
            'uid' => NotificationSupport::uid(),
            'rule_id' => $ruleId,
            'version_id' => $versionId,
            'event_id' => (int) $event->id,
            'event_key' => $eventKey,
            'recipient_kind' => $recipientKind,
            'recipient_id' => $recipientId,
            'recipient_digest' => (string) $contact['recipient_digest'],
            'contact_digest' => (string) $contact['contact_digest'],
            'contact_envelope' => (string) $contact['contact_envelope'],
            'contact_cipher_version' => (string) $contact['contact_cipher_version'],
            'contact_expires_at' => (string) $contact['contact_expires_at'],
            'locale' => (string) ($contact['locale'] ?: NotificationCatalogue::PRIMARY_LOCALE),
            'timezone' => $timezone,
            'channels' => $this->encodeJson(array_values($channels)),
            'scheduled_for' => (string) $resolved['scheduled_for'],
            'state' => 'scheduled',
            'observed_at' => $now,
            'schedule_anchor_at' => $now,
            'facts_snapshot' => $this->encodeJson($facts),
            'idempotency_key' => $idempotencyKey,
            'created_at' => $now,
            'updated_at' => $now,
            'delivery_version' => 1,
            'attempt_count' => 0,
        ));
        $this->deliveries->insertLog(array(
            'delivery_id' => $deliveryId, 'event_key' => $eventKey, 'rule_id' => $ruleId, 'level' => 'info',
            'code' => 'created', 'detail' => 'channels=' . implode(',', $channels) . ' scheduled_for=' . (string) $resolved['scheduled_for'],
            'created_at' => gmdate('Y-m-d H:i:s'),
        ));
    }

    /* ============================================================ dispatch loop */

    /** @return int number of deliveries handed off this run. */
    public function dispatchDue(int $limit = 25): int {
        $handedOff = 0;
        foreach ($this->deliveries->dueDeliveries(gmdate('Y-m-d H:i:s'), $limit) as $delivery) {
            if ($this->handOffDelivery((int) $delivery->id)) $handedOff++;
        }
        return $handedOff;
    }

    /** Claim, re-validate and hand off one delivery. @return bool true when a provider was contacted. */
    public function handOffDelivery(int $deliveryId): bool {
        try {
            $this->deliveries->begin();
            $row = $this->deliveries->delivery($deliveryId, true);
            if ($row === null) {
                $this->deliveries->commit();
                return false;
            }
            $state = (string) $row->state;
            $now = gmdate('Y-m-d H:i:s');
            if ($state === 'dispatching' || $state === 'dispatched' || $state === 'delivered') {
                $this->deliveries->commit();
                return false;
            }
            if (!in_array($state, array('scheduled', 'queued'), true)) {
                $this->deliveries->commit();
                return false;
            }
            if ((string) $row->scheduled_for > $now) {
                $this->deliveries->commit();
                return false;
            }
            $guardReason = $this->claimGuardReason($row);
            if ($guardReason !== null) {
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'suppressed', array('last_error_code' => $guardReason), $now);
                $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'info', 'code' => 'suppressed', 'detail' => $guardReason, 'created_at' => $now));
                $this->deliveries->commit();
                return false;
            }
            $priorAttempts = $this->deliveries->attemptsForDelivery($deliveryId, true);
            $retryReviewReason = $this->priorHandoffReviewReason($priorAttempts, $row);
            if ($retryReviewReason !== null) {
                // A queued/legacy retry is only safe when every prior attempt proves no channel could
                // have accepted. Accepted, ambiguous or unknown legacy evidence blocks before any
                // provider transport call, including explicit test deliveries that bypass cutover.
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'failed', array(
                    'last_error_code' => 'handoff_outcome_unknown',
                    'next_attempt_at' => null,
                ), $now);
                $this->deliveries->insertLog(array(
                    'delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'error',
                    'code' => 'handoff_review_required', 'detail' => $retryReviewReason, 'created_at' => $now,
                ));
                $this->deliveries->commit();
                return false;
            }
            $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'dispatching', array(), $now);
            $version = $this->rules->version((int) $row->version_id);
            $payloadFacts = $this->decodeJson((string) $row->facts_snapshot);
            $variables = $this->variablesFor((string) $row->event_key, $payloadFacts);
            $contact = NotificationSupport::decryptEnvelope((string) $row->contact_envelope, (string) $row->contact_cipher_version);
            if (!is_array($contact)) {
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version + 1, 'failed', array('last_error_code' => 'contact_unusable'), $now);
                $this->deliveries->commit();
                return false;
            }
            $this->deliveries->commit();
        } catch (\Throwable $e) {
            $this->deliveries->rollback();
            $this->logDeliveryFailure($deliveryId, 'claim_error', $e->getMessage());
            return false;
        }

        // Hand-off outside the lock: provider calls never run inside a transaction.
        return $this->performHandOff($deliveryId);
    }

    private function performHandOff(int $deliveryId): bool {
        $row = $this->deliveries->delivery($deliveryId);
        if ($row === null || (string) $row->state !== 'dispatching') return false;
        $version = $this->rules->version((int) $row->version_id);
        if ($version === null) {
            $this->failDelivery($deliveryId, 'rule_version_missing');
            return false;
        }
        $eventKey = (string) $row->event_key;
        $facts = $this->decodeJson((string) $row->facts_snapshot);
        $contact = NotificationSupport::decryptEnvelope((string) $row->contact_envelope, (string) $row->contact_cipher_version);
        if (!is_array($contact)) {
            $this->failDelivery($deliveryId, 'contact_unusable');
            return false;
        }
        $channels = $this->decodeJson((string) $row->channels);
        $copyOverrides = $this->decodeJson((string) $version->copy_overrides);
        $variables = $this->variablesFor($eventKey, $facts);
        $now = gmdate('Y-m-d H:i:s');
        $attemptSequence = (int) $row->attempt_count + 1;
        $attempted = false;
        $results = array();
        $terminalReason = null;
        $ambiguityCode = null;
        $failureReason = null;
        $channels = array_values(array_filter(array_map('strval', (array) $channels), static fn(string $channel): bool => $channel !== ''));

        $attemptIds = array();
        foreach ($channels as $channel) {
            try {
                $attemptIds[$channel] = $this->deliveries->insertAttempt(array(
                    'delivery_id' => $deliveryId,
                    'attempt_sequence' => $attemptSequence,
                    'channel' => $channel,
                    'state' => 'handed_off',
                    'attempted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ));
            } catch (\Throwable $e) {
                $this->failDelivery($deliveryId, 'attempt_start_failed', true);
                $this->logDeliveryFailure($deliveryId, 'attempt_start_failed', 'channel=' . $channel . ';attempt_persistence_failed');
                return false;
            }
        }

        $finalizationFailures = array();
        foreach ($channels as $channel) {
            $attemptId = (int) ($attemptIds[$channel] ?? 0);
            $result = null;
            try {
                $result = $this->handOffChannel($channel, $row, $version, $contact, $variables, $copyOverrides, $facts, $attemptId);
            } catch (\Throwable $e) {
                // An adapter exception after entering hand-off cannot prove non-acceptance. Keep the
                // channel as an unknown provider outcome and block automatic retry for review.
                $result = array('acknowledged' => false, 'ambiguous' => true, 'failure' => $channel . '_handoff_exception');
            }
            $attempted = $attempted || !empty($result['provider_attempted']) || !empty($result['acknowledged']);
            $acknowledged = !empty($result['acknowledged']);
            $ambiguous = !$acknowledged && (!empty($result['ambiguous']) || (trim((string) ($result['permanent_failure'] ?? '')) === '' && !empty($result['provider_attempted'])));
            if ($ambiguous) {
                $normalised = $this->ambiguityCode($channel);
                if ($ambiguityCode === null) $ambiguityCode = $normalised;
                $result['acknowledged'] = false;
                $result['ambiguous'] = true;
                $result['ambiguity_code'] = $normalised;
                $outcome = $this->attemptOutcomeCode($channel, $result);
            } elseif ($acknowledged) {
                $outcome = !empty($result['receipt_persistence_failed']) ? 'acknowledged_receipt_persistence_failed' : 'acknowledged';
            } else {
                $failure = trim((string) ($result['permanent_failure'] ?? ''));
                $outcome = $failure !== '' ? $failure : (string) ($result['reason'] ?? 'unknown');
                if (!empty($result['terminal'])) {
                    // New verified terminal refusals are explicitly prefixed; legacy bare
                    // parameter_validation codes are diagnostic only and never authorize retry.
                    $terminalCode = 'parameter_validation' . (!empty($result['provider_code']) ? '_' . (int) $result['provider_code'] : '');
                    $outcome = 'refused_' . $terminalCode;
                    $terminalReason = $outcome;
                } else {
                    // Mark a newly established confirmed refusal distinctly from legacy bare
                    // send_refused, which did not prove non-acceptance before this release.
                    $outcome = 'refused_' . $outcome;
                    if ($failureReason === null) {
                        $failureReason = $failure !== '' ? $failure : (string) ($result['reason'] ?? $outcome);
                    }
                }
            }
            $results[$channel] = $result;
            try {
                $this->deliveries->finishAttempt($attemptId, $acknowledged ? 'acknowledged' : 'failed', array(
                    'outcome_code' => mb_substr($outcome, 0, 64), 'finished_at' => $now, 'updated_at' => $now,
                ));
            } catch (\Throwable $e) {
                // The provider outcome is already known. Never replace known acceptance (or a
                // known refusal) with a provider failure when local attempt finalization fails;
                // leave the handed_off attempt unresolved and surface a terminal reconciliation state.
                $finalizationFailures[] = $channel . ':' . ($acknowledged ? 'acknowledged' : ($ambiguous ? 'ambiguous' : 'refused'));
            }
        }

        if ($finalizationFailures !== array()) {
            $this->failDelivery($deliveryId, 'attempt_finalization_failed', true);
            $this->logDeliveryFailure($deliveryId, 'attempt_finalization_failed', 'known_outcomes=' . implode(',', $finalizationFailures));
            return $attempted;
        }

        $anyAcknowledged = in_array(true, array_map(static fn($r) => !empty($r['acknowledged']), $results), true);
        $allAcknowledged = $channels !== array() && !in_array(false, array_map(static fn($r) => !empty($r['acknowledged']), $results), true);
        if ($allAcknowledged) {
            $this->completeDelivery($deliveryId);
            return $attempted;
        }
        // Unknown/ambiguous provider outcomes are terminal: never replay a delivery when any channel
        // may already have reached the provider. Partial acceptance is also terminal so a rule can
        // never re-send an already accepted sibling channel while attempting to recover one leg.
        if ($ambiguityCode !== null) {
            $this->failDelivery($deliveryId, $ambiguityCode, true);
        } elseif ($anyAcknowledged) {
            $this->failDelivery($deliveryId, 'channel_partial_acceptance', true);
        } else {
            $this->failDelivery($deliveryId, $terminalReason ?? $failureReason ?? 'channel_failed', $terminalReason !== null);
        }
        return $attempted;
    }

    /** @return array{acknowledged:bool,provider_attempted?:bool,reason?:string} */
    private function handOffChannel(string $channel, object $row, object $version, array $contact, array $variables, array $copyOverrides, array $facts, int $attemptId): array {
        $eventKey = (string) $row->event_key;
        $locale = (string) $row->locale;
        $deliveryId = (int) $row->id;
        switch ($channel) {
            case 'website':
                if (!NotificationCatalogue::get($eventKey)) return array('acknowledged' => false, 'reason' => 'website_unavailable');
                $rendered = NotificationRuleCopyRenderer::render($eventKey, 'website', $locale, $copyOverrides, $variables);
                if (!$rendered['ok']) return array('acknowledged' => false, 'reason' => (string) ($rendered['error'] ?? 'website_render_failed'));
                $recipientId = (int) $row->recipient_id;
                $audience = (string) $row->recipient_kind;
                $linkUrl = (string) ($variables['portal_url'] ?? ($variables['teacher_portal_url'] ?? ''));
                $recorded = match ($audience) {
                    'teacher' => PortalNotificationRecorder::teacher($recipientId, $eventKey, 'rule_delivery', $deliveryId, $variables, $linkUrl !== '' ? $linkUrl : null),
                    'admin' => PortalNotificationRecorder::admin($eventKey, 'rule_delivery', $deliveryId, $variables, $linkUrl !== '' ? $linkUrl : null),
                    default => PortalNotificationRecorder::student($recipientId, $eventKey, 'rule_delivery', $deliveryId, $variables, $linkUrl !== '' ? $linkUrl : null),
                };
                return array('acknowledged' => $recorded !== null, 'provider_attempted' => $recorded !== null, 'reason' => $recorded !== null ? 'recorded' : 'inbox_refused');

            case 'email':
                $email = (string) ($contact['email'] ?? '');
                if ($email === '' || !is_email($email)) return array('acknowledged' => false, 'reason' => 'contact_unusable');
                $rendered = NotificationRuleCopyRenderer::render($eventKey, 'email', $locale, $copyOverrides, $variables);
                if (!$rendered['ok']) return array('acknowledged' => false, 'reason' => (string) $rendered['error']);
                try {
                    $sent = DelnavazanEmailRenderer::send($email, (string) $rendered['subject'], (string) $rendered['body']);
                } catch (\Throwable $error) {
                    return array('acknowledged' => false, 'ambiguous' => true, 'provider_attempted' => true, 'failure' => 'email_outcome_unknown', 'reason' => 'email_outcome_unknown');
                }
                if ($sent) return array('acknowledged' => true, 'provider_attempted' => true, 'reason' => 'sent');
                return array('acknowledged' => false, 'ambiguous' => true, 'provider_attempted' => true, 'failure' => 'email_outcome_unknown', 'reason' => 'email_outcome_unknown');

            case 'whatsapp':
                $wa = (string) ($contact['whatsapp'] ?? '');
                if ($wa === '' || !MetaWhatsAppTemplateRegistry::allowlisted($eventKey)) return array('acknowledged' => false, 'reason' => 'template_not_mapped');
                $parameters = $this->metaParameters($eventKey, $variables, $facts, $locale);
                if ($parameters === null) return array('acknowledged' => false, 'reason' => 'variable_contract_mismatch');
                $adapter = new MetaWhatsAppAdapter(new IntegrationSettingsService());
                $result = $adapter->sendBookingNotification($wa, $deliveryId, $eventKey, $parameters, 'rule_engine');
                return $this->normaliseProviderResult($result);

            case 'sms':
                $phone = (string) ($contact['sms'] ?? '');
                if ($phone === '' || empty($contact['sms_opted_in'])) return array('acknowledged' => false, 'reason' => 'contact_unusable');
                $text = $this->smsBody($eventKey, $channel, $locale, $copyOverrides, $variables, $facts);
                if ($text === null) return array('acknowledged' => false, 'reason' => 'sms_render_failed');
                $adapter = new SmsIrAdapter();
                $result = $adapter->sendBookingNotification($phone, $deliveryId, $text, $eventKey, $variables);
                return $this->normaliseProviderResult($result);
        }
        return array('acknowledged' => false, 'reason' => 'unknown_channel');
    }

    private function smsBody(string $eventKey, string $channel, string $locale, array $copyOverrides, array $variables, array $facts): ?string {
        $rendered = NotificationRuleCopyRenderer::render($eventKey, 'sms', $locale, $copyOverrides, $variables);
        if ($rendered['ok']) return (string) $rendered['body'];
        // Only a lifecycle event with no rule copy may fall through to the shipped SmsIr body;
        // missing/empty variable values must fail closed rather than substitute placeholders.
        if ((string) ($rendered['error'] ?? '') !== 'copy_missing_for_lifecycle_event') return null;
        // Parity fallback for teacher events without rule copy: the shipped SmsIr dedicated body.
        if (NotificationCatalogue::get($eventKey) !== null && SmsIrTemplateRegistry::keyForEvent($eventKey) !== '') {
            $definition = SmsIrTemplateRegistry::forEvent($eventKey);
            if (!empty($definition['body'])) return SmsIrTemplateRegistry::renderForEvent($eventKey, $this->smsVariables($eventKey, $variables, $facts));
        }
        return null;
    }

    private function smsVariables(string $eventKey, array $variables, array $facts): array {
        if (SmsIrTemplateRegistry::keyForEvent($eventKey) === '') return array();
        $definition = SmsIrTemplateRegistry::forEvent($eventKey);
        $out = array();
        foreach ((array) ($definition['variables'] ?? array()) as $code) {
            $out[$code] = (string) ($variables[$code] ?? ($facts[$code] ?? ''));
        }
        return $out;
    }

    private function metaParameters(string $eventKey, array $variables, array $facts, string $locale): ?array {
        $order = MetaWhatsAppTemplateRegistry::variableOrder($eventKey);
        if ($order === array()) return null;
        $parameters = array();
        foreach ($order as $code) {
            $value = (string) ($variables[$code] ?? ($facts[$code] ?? ''));
            if (trim($value) === '') return null;
            $parameters[$code] = $value;
        }
        return $parameters;
    }

    /** @param object[] $attempts */
    private function priorHandoffReviewReason(array $attempts, object $row): ?string {
        $last = strtolower(trim((string) ($row->last_error_code ?? '')));
        if (NotificationHandoffAmbiguity::isCode($last) || in_array($last, array('channel_partial_acceptance', 'attempt_finalization_failed', 'attempt_start_failed'), true)) {
            return 'prior_delivery_requires_review';
        }
        $attemptCount = (int) ($row->attempt_count ?? 0);
        $decodedChannels = json_decode((string) ($row->channels ?? ''), true);
        $channels = is_array($decodedChannels)
            ? array_values(array_unique(array_filter(array_map('strval', $decodedChannels), static fn(string $channel): bool => $channel !== '')))
            : array();
        if ($channels === array()) return 'delivery_channels_unreadable';
        if ($attemptCount < 0) return 'attempt_count_invalid';
        if ($attempts === array()) return $attemptCount > 0 ? 'attempt_history_missing' : null;
        if ($attemptCount === 0) return 'attempt_history_unexpected';
        $expected = array();
        for ($sequence = 1; $sequence <= $attemptCount; $sequence++) {
            foreach ($channels as $channel) $expected[$sequence . ':' . $channel] = true;
        }
        $actual = array();
        foreach ($attempts as $attempt) {
            $sequence = (int) ($attempt->attempt_sequence ?? 0);
            $channel = (string) ($attempt->channel ?? '');
            $key = $sequence . ':' . $channel;
            if ($sequence < 1 || $sequence > $attemptCount || !in_array($channel, $channels, true) || isset($actual[$key])) {
                return 'attempt_history_incomplete_or_mismatched';
            }
            $actual[$key] = true;
        }
        if (array_diff_key($expected, $actual) !== array() || array_diff_key($actual, $expected) !== array()) {
            return 'attempt_history_incomplete_or_mismatched';
        }
        foreach ($attempts as $attempt) {
            $state = strtolower(trim((string) ($attempt->state ?? '')));
            $outcome = strtolower(trim((string) ($attempt->outcome_code ?? '')));
            if ($state === 'acknowledged') return 'prior_channel_acknowledged';
            if ($state !== 'failed') return 'prior_attempt_unresolved';
            if (!$this->attemptProvesNonAcceptance($outcome)) return 'prior_attempt_not_proven_non_accepted';
        }
        return null;
    }

    private function attemptProvesNonAcceptance(string $outcome): bool {
        if ($outcome === '') return false;
        if (NotificationHandoffAmbiguity::isCode($outcome)) return false;
        if (str_contains($outcome, 'acknowledged') || str_contains($outcome, 'accepted')) return false;
        if (in_array($outcome, array('wp_mail_failed', 'provider_failed', 'handoff_error', 'unknown', 'channel_failed', 'retry_exhausted', 'retry_window_exhausted', 'send_refused'), true)) return false;
        if (str_starts_with($outcome, 'handoff_error')) return false;
        // New attempts explicitly mark confirmed refusals with the refused_ prefix; legacy
        // pre-send/pre-provider refusals remain safe only for these exact codes/prefixes.
        if (str_starts_with($outcome, 'refused_')) return true;
        $confirmed = array(
            'contact_unusable', 'website_unavailable', 'website_render_failed', 'sms_render_failed',
            'sms_copy_unavailable', 'template_not_mapped', 'variable_contract_mismatch', 'unknown_channel',
            'inbox_refused', 'copy_unavailable', 'copy_missing_for_lifecycle_event', 'empty_body',
            'whatsapp_body_too_long', 'sms_exceeds_two_segments', 'website_body_too_long',
        );
        if (in_array($outcome, $confirmed, true)) return true;
        foreach (array('required_variable_empty:', 'template_variable_missing:', 'unknown_variable:', 'render_failed (') as $prefix) {
            if (str_starts_with($outcome, $prefix)) return true;
        }
        return false;
    }

    private function normaliseProviderResult(array $result): array {
        if (!empty($result['idempotent']) || !empty($result['acknowledged'])) {
            $reason = (string) ($result['reason'] ?? 'acknowledged');
            if (!empty($result['receipt_persistence_failed'])) $reason = 'acknowledged_receipt_persistence_failed';
            return array('acknowledged' => true, 'provider_attempted' => !empty($result['provider_attempted']) || !empty($result['idempotent']), 'reason' => $reason, 'receipt_persistence_failed' => !empty($result['receipt_persistence_failed']));
        }
        if (!empty($result['ambiguous']) || (!empty($result['permanent_failure']) === false && !empty($result['failure']))) {
            return array('acknowledged' => false, 'ambiguous' => true, 'reason' => (string) ($result['reason'] ?? $result['failure'] ?? 'provider_outcome_unknown'));
        }
        if (!empty($result['permanent_failure'])) {
            $terminal = SmsParameterValidator::isParameterValidationFailure($result);
            return array('acknowledged' => false, 'reason' => (string) $result['permanent_failure'], 'terminal' => $terminal, 'provider_code' => (int) ($result['provider_code'] ?? 0));
        }
        // Any result that is neither acknowledged nor an explicit permanent refusal is an unknown
        // provider outcome and must not be retried automatically.
        return array('acknowledged' => false, 'ambiguous' => true, 'reason' => (string) ($result['reason'] ?? $result['failure'] ?? 'provider_outcome_unknown'));
    }

    private function ambiguityCode(string $channel): string {
        $channel = preg_replace('/[^a-z0-9_]+/', '_', strtolower($channel)) ?? '';
        $channel = trim((string) $channel, '_');
        return $channel !== '' ? substr($channel . '_outcome_unknown', 0, 64) : 'provider_outcome_unknown';
    }

    /** Safe attempt evidence code: channel plus the bounded provider/transport diagnostic. */
    private function attemptOutcomeCode(string $channel, array $result): string {
        $channel = trim((string) (preg_replace('/[^a-z0-9_]+/', '_', strtolower($channel)) ?? ''), '_');
        $reason = trim((string) (preg_replace('/[^a-z0-9_]+/', '_', strtolower((string) ($result['failure'] ?? $result['reason'] ?? ''))) ?? ''), '_');
        if ($reason === '') $reason = 'outcome_unknown';
        if ($channel !== '' && !str_starts_with($reason, $channel . '_')) $reason = $channel . '_' . $reason;
        return substr($reason !== '' ? $reason : 'provider_outcome_unknown', 0, 64);
    }

    /* ============================================================ delivery closure */

    private function completeDelivery(int $deliveryId): void {
        $this->deliveries->begin();
        try {
            $row = $this->deliveries->delivery($deliveryId, true);
            if ($row === null || !in_array((string) $row->state, array('dispatching', 'queued', 'scheduled'), true)) {
                $this->deliveries->commit();
                return;
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'dispatched', array('attempt_count' => (int) $row->attempt_count + 1, 'next_attempt_at' => null, 'last_error_code' => null), $now);
            $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'info', 'code' => 'dispatched', 'detail' => 'provider hand-off acknowledged', 'created_at' => $now));
            $this->deliveries->commit();
        } catch (\Throwable) {
            $this->deliveries->rollback();
        }
    }

    private function failDelivery(int $deliveryId, string $reason, bool $terminal = false): void {
        $this->deliveries->begin();
        try {
            $row = $this->deliveries->delivery($deliveryId, true);
            if ($row === null || !in_array((string) $row->state, array('dispatching', 'queued', 'scheduled'), true)) {
                $this->deliveries->commit();
                return;
            }
            $version = $this->rules->version((int) $row->version_id);
            $decodedPolicy = $version === null ? array() : $this->decodeJson((string) $version->retry_policy);
            $policy = NotificationRetry::validatePolicy((array) $decodedPolicy);
            $closure = NotificationRetry::closure($policy, array(
                'attempt_sequence' => (int) $row->attempt_count + 1,
                'finished_at' => gmdate('Y-m-d H:i:s'),
                'expires_at' => $row->expires_at ? (string) $row->expires_at : null,
                'notification_key_digest' => (string) $row->idempotency_key,
                'workflow_version' => (int) $row->version_id,
            ));
            $now = gmdate('Y-m-d H:i:s');
            if ($terminal) {
                $terminalReason = mb_substr($reason, 0, 64);
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'failed', array(
                    'attempt_count' => (int) $row->attempt_count + 1,
                    'last_error_code' => $terminalReason,
                    'next_attempt_at' => null,
                ), $now);
                $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'error', 'code' => 'failed', 'detail' => $terminalReason, 'created_at' => $now));
            } elseif (!empty($closure['re_arm'])) {
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'queued', array(
                    'attempt_count' => (int) $row->attempt_count + 1,
                    'next_attempt_at' => (string) $closure['next_available_at'],
                    'scheduled_for' => (string) $closure['next_available_at'],
                    'last_error_code' => $reason,
                ), $now);
                $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'warning', 'code' => 'retry_armed', 'detail' => $reason, 'created_at' => $now));
            } else {
                $exhaustionReason = NotificationRetry::exhaustionReasonCode($closure) ?? $reason;
                $this->deliveries->updateDeliveryState($deliveryId, (int) $row->delivery_version, 'failed', array(
                    'attempt_count' => (int) $row->attempt_count + 1,
                    'last_error_code' => $exhaustionReason,
                    'next_attempt_at' => null,
                ), $now);
                $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $row->event_key, 'level' => 'error', 'code' => 'failed', 'detail' => $exhaustionReason, 'created_at' => $now));
            }
            $this->deliveries->commit();
        } catch (\Throwable) {
            $this->deliveries->rollback();
        }
    }

    private function logDeliveryFailure(int $deliveryId, string $code, string $detail): void {
        try {
            $row = $this->deliveries->delivery($deliveryId);
            $this->deliveries->insertLog(array(
                'delivery_id' => $deliveryId, 'event_key' => $row ? (string) $row->event_key : '', 'level' => 'error',
                'code' => $code, 'detail' => $detail, 'created_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (\Throwable) {
            // Logging must never take down dispatch.
        }
    }

    private function logEventFailure(int $eventId, string $detail): void {
        try {
            $row = $this->deliveries->event($eventId);
            $this->deliveries->insertLog(array(
                'delivery_id' => 0, 'event_key' => $row ? (string) $row->event_key : '', 'level' => 'error',
                'code' => 'event_error', 'detail' => $detail, 'created_at' => gmdate('Y-m-d H:i:s'),
            ));
        } catch (\Throwable) {
            // Logging must never take down dispatch.
        }
    }

    /* ============================================================ guards and helpers */

    /** Claim-time re-validation; returns the reason a delivery must be suppressed, or null to proceed. */
    private function claimGuardReason(object $row): ?string {
        $eventKey = (string) $row->event_key;
        $isTest = (int) $row->event_id === 0; // administrator test delivery
        // event_id 0 marks an administrator test delivery; cutover and rule state never gate an explicit
        // test — the operator deliberately pressed "Test delivery" on this exact configuration.
        if (!$isTest) {
            if (!$this->cutover->engineOwns($eventKey)) return 'cutover_disabled';
            $definition = $this->rules->definition((int) $row->rule_id);
            if ($definition === null || (string) $definition->state !== 'active') return 'rule_inactive';
            if ((int) $definition->active_version_id !== (int) $row->version_id) return 'rule_version_superseded';
        }
        $audience = (string) $row->recipient_kind;
        $recipientId = (int) $row->recipient_id;
        if ($recipientId > 0 && (new NotificationSuppressionGuard())->suppressed($audience, $recipientId, $eventKey)) return 'recipient_opted_out';
        if (!empty($row->expires_at) && (string) $row->expires_at <= gmdate('Y-m-d H:i:s')) return 'expired';
        return null;
    }

    private function resolveContact(string $recipientKind, int $recipientId): ?array {
        if ($recipientKind === 'admin') return $this->adminContact();
        if ($recipientId < 1) return null;
        return match ($recipientKind) {
            'teacher' => $this->teacherContacts->recipient('teacher', 'teacher', $recipientId),
            default => $this->studentContacts->recipient('student', 'student', $recipientId),
        };
    }

    /** Academy-owned fixed contacts only — never caller-supplied addresses. */
    private function adminContact(): ?array {
        $email = (string) get_option('admin_email');
        if ($email === '' || !is_email($email)) return null;
        $wa = (new IntegrationSettingsService())->value('whatsapp', 'admin_whatsapp_number');
        $contact = array(
            'route' => 'email',
            'email' => $email, 'email_eligible' => true,
            'sms' => '', 'sms_eligible' => false, 'sms_opted_in' => false,
            'whatsapp' => $wa, 'whatsapp_eligible' => $wa !== '',
            'locale' => 'fa-IR',
        );
        $envelope = NotificationSupport::encryptEnvelope($contact);
        return array(
            'resolvable' => is_array($envelope),
            'opted_in' => true,
            'sms_opted_in' => false,
            'guardian_authority_present' => false,
            'recipient_digest' => hash_hmac('sha256', 'recipient:admin:0', NotificationSupport::salt()),
            'contact_digest' => hash_hmac('sha256', 'contact:admin:' . strtolower($email), NotificationSupport::salt()),
            'contact_envelope' => $envelope['envelope'] ?? null,
            'contact_cipher_version' => $envelope['cipher_version'] ?? null,
            'contact_expires_at' => gmdate('Y-m-d H:i:s', time() + 900),
            'timezone' => (string) (function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC'),
            'academy_timezone' => (string) (function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC'),
            'locale' => 'fa-IR',
        );
    }

    private function effectiveChannels(string $channelConfigJson, string $eventKey): array {
        $config = $this->decodeJson($channelConfigJson);
        $requested = (array) ($config['channels'] ?? array());
        $contract = NotificationEventRegistry::contract($eventKey);
        $eventChannels = (array) ($contract['channels'] ?? array());
        $out = array();
        foreach ($requested as $channel) {
            if (!in_array($channel, $eventChannels, true)) continue;
            if ($channel === 'whatsapp' && !MetaWhatsAppTemplateRegistry::allowlisted($eventKey)) continue;
            $out[] = $channel;
        }
        return $out;
    }

    private function variablesFor(string $eventKey, array $facts): array {
        $contract = NotificationEventRegistry::contract($eventKey);
        if ($contract === null) return array();
        $variables = array();
        foreach ((array) $contract['variables'] as $code) {
            $variables[$code] = (string) ($facts[$code] ?? '');
        }
        return $variables;
    }

    private function decodeJson(string $json): array {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : array();
    }
    private function encodeJson(array $value): string {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /* ============================================================ admin configuration */

    /**
     * Authoring validation for a complete rule configuration. Every field is constrained by the
     * selected event's contract: conditions may only use allowlisted typed fields, recipients must
     * come from the contract's recipient kinds, channels from the contract's channels, reference
     * scheduling from the contract's reference fields, and copy must satisfy the sanitizer.
     *
     * @return array{ok:bool,errors:string[],normalised:array}
     */
    public static function validateRuleConfig(string $eventKey, array $input): array {
        $errors = array();
        $contract = NotificationEventRegistry::contract($eventKey);
        if ($contract === null) return array('ok' => false, 'errors' => array('event_not_registered'), 'normalised' => array());

        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) $errors[] = 'name must be 3-120 characters';
        $category = trim((string) ($input['category'] ?? ''));
        if (mb_strlen($category) < 2 || mb_strlen($category) > 60) $errors[] = 'category must be 2-60 characters';
        $state = (string) ($input['state'] ?? 'draft');
        if (!in_array($state, array('draft', 'active', 'inactive'), true)) $errors[] = 'state must be draft, active or inactive';

        $tree = is_array($input['condition_tree'] ?? null) ? $input['condition_tree'] : array();
        $condition = NotificationConditionEvaluator::validate($tree, NotificationEventRegistry::conditionFields($eventKey));
        foreach ($condition['errors'] as $conditionError) $errors[] = 'condition: ' . $conditionError;

        $recipients = array_values(array_unique(array_filter((array) ($input['recipients'] ?? NotificationEventRegistry::recipients($eventKey)), 'is_string')));
        if ($recipients === array()) $errors[] = 'at least one recipient is required';
        foreach ($recipients as $recipient) if (!in_array($recipient, NotificationEventRegistry::recipients($eventKey), true)) $errors[] = 'recipient not allowed for this event: ' . $recipient;

        $channels = array_values(array_unique(array_filter((array) ($input['channels'] ?? (array) $contract['channels']), 'is_string')));
        if ($channels === array()) $errors[] = 'at least one delivery channel is required';
        foreach ($channels as $channel) {
            if (!in_array($channel, (array) $contract['channels'], true)) $errors[] = 'channel not offered for this event: ' . $channel;
            if ($channel === 'whatsapp' && !MetaWhatsAppTemplateRegistry::allowlisted($eventKey)) $errors[] = 'whatsapp requires an approved Meta template mapping; this event has none';
        }

        $schedule = is_array($input['schedule'] ?? null) ? $input['schedule'] : array('mode' => 'immediate');
        $scheduleCheck = NotificationRuleScheduler::validate($schedule, NotificationEventRegistry::referenceFields($eventKey));
        foreach ($scheduleCheck['errors'] as $scheduleError) $errors[] = 'schedule: ' . $scheduleError;

        $overrides = is_array($input['copy_overrides'] ?? null) ? $input['copy_overrides'] : array();
        $renderable = false;
        foreach ($channels as $channel) {
            foreach (array('fa-IR', 'en') as $locale) {
                $override = (array) ($overrides[$channel][$locale] ?? array());
                if ($override === array()) continue;
                $copyCheck = NotificationRuleCopyRenderer::validate($eventKey, $channel, $locale, (string) ($override['subject'] ?? ''), (string) ($override['body'] ?? ''));
                if (empty($copyCheck['ok'])) foreach ($copyCheck['errors'] as $copyError) $errors[] = 'copy ' . $channel . '/' . $locale . ': ' . $copyError;
                else if ($channel !== 'website') $renderable = true;
            }
        }
        if (empty($contract['has_copy']) && !$renderable) $errors[] = 'this lifecycle event has no catalogue copy; author copy for at least one channel';

        $retryPolicy = is_array($input['retry_policy'] ?? null) ? $input['retry_policy'] : array();
        try {
            if ($retryPolicy !== array()) NotificationRetry::validatePolicy($retryPolicy);
        } catch (\Throwable $e) {
            $errors[] = 'retry policy: ' . $e->getMessage();
        }

        $normalised = array(
            'name' => $name,
            'category' => $category,
            'state' => $state,
            'condition_tree' => $tree,
            'recipients' => $recipients,
            'channels' => $channels,
            'schedule' => $schedule,
            'copy_overrides' => $overrides,
            'retry_policy' => $retryPolicy,
        );
        return array('ok' => $errors === array(), 'errors' => $errors, 'normalised' => $normalised);
    }

    /** Create a rule from a validated configuration. @return int the new definition id */
    public function createRule(array $normalised, int $actor): int {
        $this->rules->begin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $definitionId = $this->rules->insertDefinition(array(
                'uid' => NotificationSupport::uid(),
                'reference_code' => 'RULE-' . strtoupper(substr(NotificationSupport::uid(), 10)),
                'event_key' => (string) $normalised['event_key'],
                'name' => (string) $normalised['name'],
                'category' => (string) $normalised['category'],
                'state' => (string) $normalised['state'],
                'active_version_id' => 0,
                'rule_version' => 1,
                'created_at' => $now,
                'created_by' => $actor,
                'updated_at' => $now,
                'updated_by' => $actor,
            ));
            $versionId = $this->insertRuleVersion($definitionId, (string) $normalised['event_key'], $normalised, 1, $now, $actor);
            $this->rules->updateDefinition($definitionId, 1, array('active_version_id' => $versionId), $now, $actor);
            $this->auditRule('notification_rule.created', (string) $definitionId, (string) $normalised['name'], $actor);
            $this->rules->commit();
            return $definitionId;
        } catch (\Throwable $e) {
            $this->rules->rollback();
            throw $e;
        }
    }

    /** Update a rule: the previous active version is superseded, never rewritten. @return int the new version id */
    public function updateRule(int $ruleId, array $normalised, int $actor): int {
        $this->rules->begin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $definition = $this->rules->definition($ruleId, true);
            if ($definition === null) throw new \RuntimeException('rule_not_found');
            $previousState = (string) $definition->state;
            $nextNumber = $this->rules->nextVersionNumber($ruleId);
            if ((int) $definition->active_version_id > 0) $this->rules->supersedeVersion((int) $definition->active_version_id);
            $versionId = $this->insertRuleVersion($ruleId, (string) $definition->event_key, $normalised, $nextNumber, $now, $actor);
            $this->rules->updateDefinition($ruleId, (int) $definition->rule_version, array(
                'name' => (string) $normalised['name'],
                'category' => (string) $normalised['category'],
                'state' => (string) $normalised['state'],
                'active_version_id' => $versionId,
            ), $now, $actor);
            if ($previousState === 'active' && (string) $normalised['state'] !== 'active') $this->cancelPendingForRule($ruleId, 'rule_deactivated', $now);
            $this->auditRule('notification_rule.updated', (string) $ruleId, (string) $normalised['name'] . ' → v' . $nextNumber, $actor);
            $this->rules->commit();
            return $versionId;
        } catch (\Throwable $e) {
            $this->rules->rollback();
            throw $e;
        }
    }

    /** Lifecycle transitions only: activate, deactivate or return to draft. */
    public function setState(int $ruleId, string $state, int $actor): void {
        if (!in_array($state, array('draft', 'active', 'inactive'), true)) throw new \RuntimeException('rule_state_invalid');
        $this->rules->begin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $definition = $this->rules->definition($ruleId, true);
            if ($definition === null) throw new \RuntimeException('rule_not_found');
            if ((string) $definition->state === $state) { $this->rules->commit(); return; }
            $this->rules->updateDefinition($ruleId, (int) $definition->rule_version, array('state' => $state), $now, $actor);
            if ((string) $definition->state === 'active') $this->cancelPendingForRule($ruleId, 'rule_deactivated', $now);
            $this->auditRule('notification_rule.state_' . $state, (string) $ruleId, (string) $definition->name, $actor);
            $this->rules->commit();
        } catch (\Throwable $e) {
            $this->rules->rollback();
            throw $e;
        }
    }

    /** Rollback: the chosen historical version is copied into a fresh active version. @return int the new version id */
    public function rollbackToVersion(int $ruleId, int $versionId, int $actor): int {
        $this->rules->begin();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $definition = $this->rules->definition($ruleId, true);
            if ($definition === null) throw new \RuntimeException('rule_not_found');
            $source = $this->rules->version($versionId);
            if ($source === null || (int) $source->rule_id !== $ruleId) throw new \RuntimeException('rule_version_not_found');
            $nextNumber = $this->rules->nextVersionNumber($ruleId);
            if ((int) $definition->active_version_id > 0 && (int) $definition->active_version_id !== $versionId) {
                $this->rules->supersedeVersion((int) $definition->active_version_id);
            }
            $restored = array(
                'event_key' => (string) $definition->event_key,
                'name' => (string) $definition->name,
                'category' => (string) $definition->category,
                'state' => (string) $definition->state,
                'condition_tree' => $this->decodeJson((string) $source->condition_tree),
                'recipients' => (array) ($this->decodeJson((string) $source->recipient_config)['recipients'] ?? array()),
                'channels' => (array) ($this->decodeJson((string) $source->channel_config)['channels'] ?? array()),
                'schedule' => $this->decodeJson((string) $source->schedule_config),
                'copy_overrides' => $this->decodeJson((string) $source->copy_overrides),
                'retry_policy' => $this->decodeJson((string) $source->retry_policy),
            );
            $versionId = $this->insertRuleVersion($ruleId, (string) $definition->event_key, $restored, $nextNumber, $now, $actor);
            $this->rules->updateDefinition($ruleId, (int) $definition->rule_version, array('active_version_id' => $versionId), $now, $actor);
            $this->auditRule('notification_rule.rollback', (string) $ruleId, 'v' . (int) $source->version_number . ' → v' . $nextNumber, $actor);
            $this->rules->commit();
            return $versionId;
        } catch (\Throwable $e) {
            $this->rules->rollback();
            throw $e;
        }
    }

    /** Cancel every open delivery of one rule (deactivation). @return int deliveries cancelled */
    public function cancelPendingForRule(int $ruleId, string $reason, ?string $now = null): int {
        $now ??= gmdate('Y-m-d H:i:s');
        $cancelled = 0;
        foreach ($this->deliveries->pendingForRule($ruleId, 1000) as $row) {
            try {
                $this->deliveries->updateDeliveryState((int) $row->id, (int) $row->delivery_version, 'cancelled', array('last_error_code' => $reason), $now);
                $this->deliveries->insertLog(array('delivery_id' => (int) $row->id, 'event_key' => (string) $row->event_key, 'rule_id' => $ruleId, 'level' => 'info', 'code' => 'cancelled', 'detail' => $reason, 'created_at' => $now));
                $cancelled++;
            } catch (\Throwable) {
                // The delivery moved on concurrently; it is no longer pending and needs no cancellation.
            }
        }
        return $cancelled;
    }

    /**
     * Read-only simulation: evaluate a draft configuration against sample facts without touching the
     * database. Never sends anything.
     *
     * @return array{ok:bool,errors:string[],conditions_match:bool,condition_failures:string[],deliveries:array[]}
     */
    public static function dryRun(string $eventKey, array $input, array $sampleFacts): array {
        $validated = self::validateRuleConfig($eventKey, $input);
        if (empty($validated['ok'])) return array('ok' => false, 'errors' => $validated['errors'], 'conditions_match' => false, 'condition_failures' => array(), 'deliveries' => array());
        $normalised = $validated['normalised'];
        $fields = NotificationEventRegistry::conditionFields($eventKey);
        $matched = NotificationConditionEvaluator::evaluate($normalised['condition_tree'], $fields, $sampleFacts);
        $failures = $matched ? array() : NotificationConditionEvaluator::failures($normalised['condition_tree'], $fields, $sampleFacts);
        $deliveries = array();
        if ($matched) {
            $observed = gmdate('Y-m-d H:i:s');
            foreach ($normalised['recipients'] as $recipient) {
                $resolution = NotificationRuleScheduler::resolve($normalised['schedule'], $sampleFacts, $observed, 'UTC');
                $deliveries[] = array(
                    'recipient_kind' => $recipient,
                    'scheduled_for' => $resolution['scheduled_for'] ?? null,
                    'error' => $resolution['error'] ?? null,
                    'reference_field' => $resolution['reference_field'] ?? null,
                );
            }
        }
        return array('ok' => true, 'errors' => array(), 'conditions_match' => $matched, 'condition_failures' => $failures, 'deliveries' => $deliveries);
    }

    /**
     * Explicit test delivery. The recipient is always the academy's own administrator contact — never
     * a caller-supplied address — and the send runs through the exact same claim → hand-off path as a
     * real delivery, with event_id 0 marking it as a test (cutover does not gate tests).
     *
     * @return array{ok:bool,delivery_id?:int,error?:string}
     */
    public function testDelivery(int $ruleId, int $actor): array {
        $definition = $this->rules->definition($ruleId);
        if ($definition === null) return array('ok' => false, 'error' => 'rule_not_found');
        $version = $this->rules->version((int) $definition->active_version_id);
        if ($version === null) return array('ok' => false, 'error' => 'rule_version_not_found');
        $contact = $this->adminContact();
        if ($contact === null) return array('ok' => false, 'error' => 'admin_contact_unavailable');
        $channels = array_values(array_intersect($this->effectiveChannels((string) $version->channel_config, (string) $definition->event_key), array('email', 'whatsapp')));
        if ($channels === array()) return array('ok' => false, 'error' => 'no_delivery_channel_for_admin');
        $now = gmdate('Y-m-d H:i:s');
        $facts = array();
        if (NotificationEventRegistry::isCatalogue((string) $definition->event_key)) {
            foreach (NotificationCatalogue::previewVariables((string) $definition->event_key) as $code => $value) $facts[$code] = (string) $value;
        }
        $this->deliveries->begin();
        try {
            $deliveryId = $this->deliveries->insertDelivery(array(
                'uid' => NotificationSupport::uid(),
                'rule_id' => $ruleId,
                'version_id' => (int) $definition->active_version_id,
                'event_id' => 0,
                'event_key' => (string) $definition->event_key,
                'recipient_kind' => 'admin',
                'recipient_id' => 0,
                'recipient_digest' => (string) $contact['recipient_digest'],
                'contact_digest' => (string) $contact['contact_digest'],
                'contact_envelope' => (string) $contact['contact_envelope'],
                'contact_cipher_version' => (string) $contact['contact_cipher_version'],
                'contact_expires_at' => (string) $contact['contact_expires_at'],
                'locale' => 'fa-IR',
                'timezone' => (string) $contact['timezone'],
                'channels' => $this->encodeJson($channels),
                'scheduled_for' => $now,
                'state' => 'scheduled',
                'observed_at' => $now,
                'schedule_anchor_at' => $now,
                'expires_at' => null,
                'facts_snapshot' => $this->encodeJson($facts),
                'idempotency_key' => hash_hmac('sha256', 'rule_test:' . $ruleId . ':' . time(), NotificationSupport::salt()),
                'attempt_count' => 0,
                'next_attempt_at' => null,
                'last_error_code' => null,
                'delivery_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ));
            $this->deliveries->insertLog(array('delivery_id' => $deliveryId, 'event_key' => (string) $definition->event_key, 'rule_id' => $ruleId, 'level' => 'info', 'code' => 'test_delivery_created', 'detail' => 'test send to ' . (string) get_option('admin_email'), 'created_at' => $now));
            $this->deliveries->commit();
        } catch (\Throwable $e) {
            $this->deliveries->rollback();
            return array('ok' => false, 'error' => $e->getMessage());
        }
        $sent = $this->handOffDelivery($deliveryId);
        return array('ok' => $sent, 'delivery_id' => $deliveryId);
    }

    private function insertRuleVersion(int $ruleId, string $eventKey, array $normalised, int $number, string $now, int $actor): int {
        return $this->rules->insertVersion(array(
            'uid' => NotificationSupport::uid(),
            'rule_id' => $ruleId,
            'version_number' => $number,
            'condition_tree' => $this->encodeJson($normalised['condition_tree']),
            'recipient_config' => $this->encodeJson(array('recipients' => $normalised['recipients'])),
            'channel_config' => $this->encodeJson(array('channels' => $normalised['channels'])),
            'schedule_config' => $this->encodeJson($normalised['schedule']),
            'copy_overrides' => $this->encodeJson($normalised['copy_overrides']),
            'retry_policy' => $this->encodeJson($normalised['retry_policy']),
            'state' => 'active',
            'created_at' => $now,
            'created_by' => $actor,
        ));
    }

    /** Every configuration change is audited; a failed audit aborts the change. */
    private function auditRule(string $eventType, string $aggregateId, string $safeDetail, int $actor): void {
        global $wpdb;
        $key = hash_hmac('sha256', 'notification_rule:' . $eventType . ':' . $aggregateId . ':' . time(), wp_salt('dzn_platform_audit'));
        $inserted = $wpdb->insert($wpdb->prefix . 'dzn_platform_audit_events', array(
            'aggregate_type' => 'notification_rule',
            'aggregate_id' => $aggregateId,
            'event_type' => $eventType,
            'actor_type' => $actor > 0 ? 'administrator' : 'system',
            'actor_id' => $actor > 0 ? $actor : NotificationSupport::actor(),
            'reason_code' => 'rule_configuration',
            'safe_detail' => (string) json_encode(array('note' => mb_substr($safeDetail, 0, 300)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'idempotency_key' => $key,
            'occurred_at' => gmdate('Y-m-d H:i:s'),
        ));
        if ($inserted === false) throw new \RuntimeException('notification_rule_audit_failed');
    }
}
