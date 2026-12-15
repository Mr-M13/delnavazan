<?php
namespace Delnavazan\Platform\Integrations;

use Delnavazan\Platform\Core\Application\Finance\Statements\TeacherStatementEmailService;

/** Cron/one-shot worker for durable teacher-statement email intents. */
final class TeacherStatementEmailWorker {
    public const HOOK = 'dzn_teacher_statement_email_dispatch';
    public static function register(): void {
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_action('init', array(__CLASS__, 'schedule'), 20);
    }
    public static function schedule(): void {
        if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event') && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time() + 300, 'hourly', self::HOOK);
        }
    }
    public static function run(): void {
        try {
            $result = (new TeacherStatementEmailService())->processDue(20);
            if ((int) ($result['failed'] ?? 0) > 0) do_action('dzn_teacher_statement_email_failed', 'delivery_failed');
            elseif ((int) ($result['retryable'] ?? 0) > 0) do_action('dzn_teacher_statement_email_retryable', 'delivery_retryable');
        } catch (\Throwable $error) {
            do_action('dzn_teacher_statement_email_failed', get_class($error));
        }
    }
}
