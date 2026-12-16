<?php
namespace Delnavazan\Platform\Integrations\Notifications\Rules;

use Delnavazan\Platform\Core\Application\NotificationSystemActor;
use Delnavazan\Platform\Core\Application\NotificationSupport;

require_once __DIR__ . '/../../../Core/Application/NotificationSystemActor.php';
require_once __DIR__ . '/../../../Core/Application/NotificationSupport.php';
require_once __DIR__ . '/NotificationRuleEngine.php';
require_once __DIR__ . '/NotificationRuleReconciliationService.php';

/**
 * WP-Cron worker for the rule engine. One run:
 *   1. process pending outbox events into deliveries (conditions + scheduling),
 *   2. dispatch due deliveries through the shared transport seams.
 * Runs inside the system actor, matching every other notification worker.
 */
final class NotificationRuleDispatchWorker {
    public const HOOK = 'dzn_notification_rule_dispatch';
    public const INTERVAL = 120; // two minutes

    public function __construct(
        private NotificationRuleEngine $engine = new NotificationRuleEngine(),
    ) {
    }

    public function runOnce(): void {
        NotificationSystemActor::run(function (): void {
            $this->engine->processPendingEvents(50);
            $this->engine->dispatchDue(25);
        });
    }

    public function run(): void {
        $this->runOnce();
    }

    public static function register(): void {
        add_action(self::HOOK, function (): void {
            (new self())->runOnce();
        });
    }
}
