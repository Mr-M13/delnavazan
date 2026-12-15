<?php
namespace Delnavazan\Platform\Admin\Controller;

/** Retired copy page: notification copy now lives in the notification workspace. */
final class CommunicationsTemplateController {
    public static function register(): void {}
    public static function screen(): void {
        self::authorize();
        wp_safe_redirect(self::catalogueUrl()); exit;
    }
    private static function catalogueUrl(): string {
        return add_query_arg(array('page'=>'dzn-notifications'),admin_url('admin.php'));
    }
    private static function authorize(): void { if(!current_user_can('manage_options')&&!current_user_can('dzn_manage_provider_integrations'))wp_die('Forbidden',403); }
}
