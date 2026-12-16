<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

require_once __DIR__ . '/../MetaWhatsAppTemplateRegistry.php';
require_once __DIR__ . '/../NotificationCatalogue.php';
require_once __DIR__ . '/NotificationEventRegistry.php';
require_once __DIR__ . '/NotificationRuleEngine.php';
require_once __DIR__ . '/NotificationRuleRepository.php';

/**
 * Migration seeds: one draft rule per catalogue event, mirroring the legacy producer's timing and
 * channels so cutover can happen per event without changing behaviour.
 *
 * Seeded rules are always drafts: they never dispatch until an administrator reviews and activates
 * them, and the legacy producer keeps owning delivery until the per-event cutover flag is turned on.
 * The seed is idempotent — it only creates definitions for events that have none.
 */
final class NotificationRuleSeedService {
    public const OPTION = 'dzn_notification_rule_seeded';

    /** Legacy timing per event key. @var array<string,array> */
    private const LEGACY_SCHEDULES = array(
        'booking.confirmed.student' => array('mode' => 'immediate'),
        'booking.rescheduled.student' => array('mode' => 'immediate'),
        'post_intro.invitation.student' => array('mode' => 'immediate'),
        'post_intro.survey.student' => array('mode' => 'immediate'),
        'renewal.reminder.student' => array('mode' => 'immediate'),
        'booking.intro_reminder.student' => array('mode' => 'reference', 'reference_field' => 'start_at', 'offset_seconds' => -86400),
        'lesson.reminder.student' => array('mode' => 'reference', 'reference_field' => 'start_at', 'offset_seconds' => -86400),
        'lesson.cancelled.student' => array('mode' => 'immediate'),
        'booking.no_match.student' => array('mode' => 'reference', 'reference_field' => 'requested_at', 'offset_seconds' => -10800),
        'booking.waiting_list_match_found.student' => array('mode' => 'immediate'),
        'attendance.absence_reported.teacher' => array('mode' => 'immediate'),
        'booking.new.teacher' => array('mode' => 'immediate'),
        'booking.cancelled.teacher' => array('mode' => 'immediate'),
        'lesson.cancelled.teacher' => array('mode' => 'immediate'),
        'reschedule.change.rejected.teacher' => array('mode' => 'immediate'),
        'reschedule.replacement.rejected.teacher' => array('mode' => 'immediate'),
        'booking.referral.admin' => array('mode' => 'immediate'),
        'booking.payment_unreconciled.admin' => array('mode' => 'immediate'),
        'booking.submitted.admin' => array('mode' => 'immediate'),
        'attendance.absence_reported.admin' => array('mode' => 'immediate'),
        'renewal.manual_payment_required.student' => array('mode' => 'reference', 'reference_field' => 'due_at', 'offset_seconds' => -259200),
        'renewal.guarantee_deadline_approaching.student' => array('mode' => 'reference', 'reference_field' => 'due_at', 'offset_seconds' => -259200),
        'renewal.term_lapsed.student' => array('mode' => 'immediate'),
        'renewal.reminder_14d.student' => array('mode' => 'reference', 'reference_field' => 'term_end_at', 'offset_seconds' => -1209600),
        'renewal.reminder_7d.student' => array('mode' => 'reference', 'reference_field' => 'term_end_at', 'offset_seconds' => -604800),
        'renewal.reminder_due.student' => array('mode' => 'reference', 'reference_field' => 'term_end_at', 'offset_seconds' => 0),
        'direct_term.payment_link.student' => array('mode' => 'immediate'),
    );

    /**
     * The legacy producer's timing for an event (empty default = immediate). Used by the rule
     * builder to prefill a parity rule's schedule.
     */
    public static function legacySchedule(string $eventKey): array {
        return self::LEGACY_SCHEDULES[$eventKey] ?? array('mode' => 'immediate');
    }

    /**
     * Create missing parity drafts. Returns the number of rules created.
     */
    public function prepareParityRules(int $actor = 0): int {        $engine = new NotificationRuleEngine();
        $created = 0;
        foreach (NotificationEventRegistry::events() as $eventKey => $contract) {
            // Parity preserves the shipped catalogue producers; registry-only lifecycle events have
            // no legacy path to keep in parity, so they are authored fresh by an administrator.
            if (empty($contract['has_copy'])) continue;
            if (!$this->needsSeed($eventKey, $engine)) continue;
            $channels = array();
            foreach ((array) $contract['channels'] as $channel) {
                if ($channel === 'whatsapp' && !MetaWhatsAppTemplateRegistry::allowlisted($eventKey)) continue;
                $channels[] = $channel;
            }
            if ($channels === array()) continue;
            $normalised = array(
                'event_key' => $eventKey,
                'name' => (string) $contract['label'] . ' — parity',
                'category' => (string) $contract['category'],
                'state' => 'draft',
                'condition_tree' => array(),
                'recipients' => (array) $contract['recipients'],
                'channels' => $channels,
                'schedule' => self::LEGACY_SCHEDULES[$eventKey] ?? array('mode' => 'immediate'),
                'copy_overrides' => array(),
                'retry_policy' => array(),
            );
            try {
                $engine->createRule($normalised, $actor);
                $created++;
            } catch (\Throwable) {
                // A concurrent seed may have won the unique event/name race; the next run catches up.
            }
        }
        if ($created > 0) update_option(self::OPTION, gmdate('Y-m-d H:i:s'), false);
        return $created;
    }

    private function needsSeed(string $eventKey, NotificationRuleEngine $engine): bool {
        $repository = new NotificationRuleRepository();
        foreach ($repository->definitionsForEvent($eventKey) as $definition) {
            if ((string) $definition->name === NotificationEventRegistry::label($eventKey) . ' — parity') return false;
        }
        return true;
    }
}
