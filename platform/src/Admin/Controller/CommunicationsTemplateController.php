<?php
namespace Delnavazan\Platform\Admin\Controller;

use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

/** Retired copy page: the Teacher invitation email now lives in the notification catalogue. */
final class CommunicationsTemplateController {
    public static function register(): void {}
    public static function screen(): void {
        self::authorize();
        wp_safe_redirect(self::catalogueUrl()); exit;
    }
    private static function catalogueUrl(): string {
        return add_query_arg(array(
            'page'=>'dzn-notifications',
            'tab'=>'templates',
            'template'=>'teacher.invitation_issued.teacher',
            'channel'=>'email',
            'locale'=>NotificationCatalogue::PRIMARY_LOCALE,
        ),admin_url('admin.php'));
    }
    private static function authorize(): void { if(!current_user_can('manage_options')&&!current_user_can('dzn_manage_provider_integrations'))wp_die('Forbidden',403); }
}
