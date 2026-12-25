<?php
namespace Delnavazan\Platform\Core\Application;

/**
 * Narrow server-owned settlement principal for already-admitted provider evidence.
 *
 * A signed webhook has no administrator. The webhook principal may record provider evidence but
 * must not complete a Lesson. This second actor holds only the capabilities the existing staged
 * settlement coordinator already requires, is explicitly provisioned by an operator command and
 * never adjudicates attendance or chooses an outcome. `CanonicalAttendanceSettlementService`,
 * `CanonicalLessonDeliveryService` and `CanonicalLessonAuthorityService` each revalidate the durable
 * case, aggregate, immutable schedule version and lifecycle before mutating anything.
 */
final class CanonicalAttendanceSettlementSystemActor {
    public const USER_OPTION='dzn_attendance_settlement_system_user_id';
    public const USER_MARKER='dzn_attendance_settlement_system_actor';
    public const ROLE='dzn_attendance_settlement';
    public const LOGIN='dzn_attendance_settlement';
    public const CAPABILITIES=array(
        'read',
        'dzn_ingest_canonical_attendance_evidence',
        'dzn_manage_canonical_lesson_delivery',
        'dzn_manage_canonical_lessons',
    );
    private const FORBIDDEN_CAPABILITIES=array(
        'manage_options',
        'dzn_manage_provider_integrations',
        'dzn_manage_canonical_attendance_review',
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

    /**
     * Explicitly provision or repair the dedicated settlement principal.
     *
     * Ordinary runtime, webhook and cron paths never call this; an authenticated administrator
     * invokes it through the audited operator provisioning command.
     */
    public static function provision():int{
        if(!function_exists('current_user_can')||!current_user_can('manage_options'))throw new \RuntimeException('attendance_settlement_system_actor_unauthorized');
        $role=get_role(self::ROLE);
        if(!$role){
            $role=add_role(self::ROLE,'Delnavazan Attendance Settlement',array_fill_keys(self::CAPABILITIES,true));
            if(!$role)throw new \RuntimeException('attendance_settlement_system_actor_role_unavailable');
        }
        foreach((array)($role->capabilities??array()) as$capability=>$granted)if($granted&&!in_array((string)$capability,self::CAPABILITIES,true))$role->remove_cap((string)$capability);
        foreach(self::CAPABILITIES as$capability)if(!$role->has_cap($capability))$role->add_cap($capability);
        $user=get_user_by('login',self::LOGIN);
        if($user instanceof \WP_User){
            $configured=(int)get_option(self::USER_OPTION,0);
            if(get_user_meta((int)$user->ID,self::USER_MARKER,true)!=='1'&&$configured!==(int)$user->ID)throw new \RuntimeException('attendance_settlement_system_actor_conflict');
            $user->set_role(self::ROLE);
            foreach((array)($user->caps??array()) as$capability=>$granted)if($granted&&(string)$capability!==self::ROLE)$user->remove_cap((string)$capability);
            $userId=(int)$user->ID;
        }else{
            $created=wp_insert_user(array('user_login'=>self::LOGIN,'user_pass'=>wp_generate_password(64,true,true),'user_email'=>self::LOGIN.'@example.invalid','display_name'=>'Delnavazan Attendance Settlement','role'=>self::ROLE));
            if(is_wp_error($created)||(int)$created<1)throw new \RuntimeException('attendance_settlement_system_actor_user_unavailable');
            $userId=(int)$created;
        }
        update_user_meta($userId,self::USER_MARKER,'1');
        update_option(self::USER_OPTION,$userId,false);
        return self::userId();
    }

    private static function userId():int{
        $userId=(int)get_option(self::USER_OPTION,0);
        if($userId<1)throw new \RuntimeException('attendance_settlement_system_actor_unconfigured');
        $user=get_user_by('id',$userId);
        if(!$user instanceof \WP_User||(int)($user->user_status??0)!==0)throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        if(get_user_meta($userId,self::USER_MARKER,true)!=='1')throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        $roles=array_values(array_unique(array_map('strval',(array)($user->roles??array()))));
        if($roles!==array(self::ROLE))throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        foreach((array)($user->caps??array()) as$capability=>$granted)if($granted&&(string)$capability!==self::ROLE)throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        foreach(self::CAPABILITIES as$capability)if(!user_can($user,$capability))throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        // No capability outside the dedicated settlement allowlist may remain on the effective
        // identity, including widened roles or direct grants. Fail closed before any work runs.
        foreach((array)($user->allcaps??array()) as$capability=>$granted)if($granted&&!in_array((string)$capability,self::CAPABILITIES,true)&&!in_array((string)$capability,array(self::ROLE),true))throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        // No general administration, provider control plane or attendance adjudication.
        foreach(self::FORBIDDEN_CAPABILITIES as$capability)if(user_can($user,$capability))throw new \RuntimeException('attendance_settlement_system_actor_invalid');
        return $userId;
    }
}
