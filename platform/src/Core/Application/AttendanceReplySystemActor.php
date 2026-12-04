<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Narrow server-owned principal for a Student absence reply that arrived by provider message.
 *
 * A signed webhook has no browser session, so a claim it records would otherwise carry no durable
 * actor; canonical attendance refuses a zero-actor row of any shape but the public-capability one.
 * This principal is provisioned by the owner, holds no administrative, provider, attendance-review
 * or portal-capability authority, and is used only to admit the reply as evidence. It never settles
 * attendance, adjudicates a case or creates a replacement.
 */
final class AttendanceReplySystemActor {
    public const USER_OPTION='dzn_absence_reply_system_user_id';
    // Authority that would let a message channel act as an administrator instead of a Student.
    private const REFUSED_CAPABILITIES=array(
        'manage_options',
        'dzn_manage_provider_integrations',
        'dzn_manage_canonical_attendance_review',
        'dzn_manage_portal_capabilities',
    );

    public static function isConfigured():bool{
        try{
            self::userId();
            return true;
        }catch(\Throwable){
            return false;
        }
    }

    public static function run(callable $work):mixed{
        $userId=self::userId();
        $previous=(int)get_current_user_id();
        wp_set_current_user($userId);
        try{
            return $work($userId);
        }finally{
            wp_set_current_user($previous>0?$previous:0);
        }
    }

    private static function userId():int{
        $userId=(int)get_option(self::USER_OPTION,0);
        if($userId<1)throw new \RuntimeException('absence_reply_system_actor_unconfigured');
        $user=get_user_by('id',$userId);
        if(!$user instanceof \WP_User||(int)($user->user_status??0)!==0)throw new \RuntimeException('absence_reply_system_actor_invalid');
        foreach(self::REFUSED_CAPABILITIES as $capability)if(user_can($user,$capability))throw new \RuntimeException('absence_reply_system_actor_invalid');
        return $userId;
    }
}
