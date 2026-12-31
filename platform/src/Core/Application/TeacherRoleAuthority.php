<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;

/**
 * Durable boundary for the Teacher WordPress role projection.
 *
 * The canonical authority for an active Teacher portal principal is the active
 * `teacher_principal_links` row plus active onboarding/availability state, not a
 * WordPress role that native wp-admin or third-party plugin code can edit without
 * a platform audit event. This class closes three gaps around that projection:
 *  - initial role grant belongs to the same database transaction as claim/link;
 *  - removal is refused while another active Teacher principal link still owns
 *    the WordPress account;
 *  - read-only schedule access survives an unexpected role drift through the
 *    canonical authority, while a durable operational exception records it.
 */
final class TeacherRoleAuthority {
    public const ROLE='dzn_teacher';
    public const SCHEDULE_CAPABILITY='dzn_view_own_portal_schedule';
    /** @var array<int,bool> Per-request fallback decision cache. */
    private static array $authorityCache=array();

    public static function register():void{
        if(function_exists('add_filter'))add_filter('user_has_cap',array(__CLASS__,'allowCanonicalScheduleCapability'),20,4);
        if(function_exists('add_action'))add_action('wp_login',array(__CLASS__,'onLogin'),10,2);
    }

    /** Clear the process-local fallback cache (tests and long-running workers). */
    public static function resetRequestCache():void{
        self::$authorityCache=array();
    }

    /** Grant the Teacher role inside the caller-owned database transaction. */
    public static function grantWithinTransaction(int $wordpressUserId):bool{
        if($wordpressUserId<1)throw new \RuntimeException('teacher_role_account_required');
        if(!function_exists('get_role')||!get_role(self::ROLE))throw new \RuntimeException('teacher_role_missing');
        $user=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
        if(!$user)throw new \RuntimeException('teacher_role_account_unavailable');
        $roles=self::rolesOf($user);
        if(in_array(self::ROLE,$roles,true))return false;
        if(!method_exists($user,'add_role'))throw new \RuntimeException('teacher_role_grant_failed');
        $user->add_role(self::ROLE);
        self::refreshUserCache($wordpressUserId);
        $fresh=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
        if(!$fresh||!in_array(self::ROLE,self::rolesOf($fresh),true))throw new \RuntimeException('teacher_role_grant_failed');
        return true;
    }

    /**
     * Whether removing the Teacher role is safe after the canonical link/state
     * transition committed. Any remaining active Teacher principal link wins.
     */
    public static function mayRemoveTeacherRole(int $wordpressUserId):bool{
        if($wordpressUserId<1)return false;
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_results'))return false;
        $p=$wpdb->prefix.'dzn_';
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL LIMIT 1",$wordpressUserId));
        if($wpdb->last_error!=='')return false;
        return empty($rows);
    }

    /** Whether the user is an active canonical Teacher principal with full authority. */
    public static function hasActiveCanonicalAuthority(int $wordpressUserId):bool{
        if($wordpressUserId<1)return false;
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_results'))return false;
        $p=$wpdb->prefix.'dzn_';
        $links=$wpdb->get_results($wpdb->prepare("SELECT teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",$wordpressUserId));
        if($wpdb->last_error!==''||!is_array($links)||count($links)!==1)return false;
        $teacherId=(int)($links[0]->teacher_id??0);
        if($teacherId<1)return false;
        $repo=new PrincipalInvitationRepository();
        $active=$repo->hasActiveTeacherAuthority($wordpressUserId,$teacherId);
        return $active&&(string)($wpdb->last_error??'')==='';
    }

    /**
     * A WordPress role downgrade must not remove read-only access to the
     * Teacher's own scheduled classes while the canonical authority is intact.
     *
     * @param array<string,bool> $allcaps
     * @param string[] $caps
     * @param array<int,mixed> $args
     */
    public static function allowCanonicalScheduleCapability(array $allcaps,array $caps,array $args,object $user):array{
        $requested=(string)($args[0]??'');
        if($requested!==self::SCHEDULE_CAPABILITY||!empty($allcaps[$requested]))return $allcaps;
        $userId=(int)($user->ID??0);
        if($userId<1)return $allcaps;
        if(!array_key_exists($userId,self::$authorityCache)){
            $active=false;
            try{$active=self::hasActiveCanonicalAuthority($userId);}catch(\Throwable){$active=false;}
            self::$authorityCache[$userId]=$active;
            if($active)self::recordDriftForUser($userId);
        }
        if(!empty(self::$authorityCache[$userId]))$allcaps[$requested]=true;
        return $allcaps;
    }

    /** Detect a missing Teacher role when the affected account signs in. */
    public static function onLogin(mixed $userLogin,mixed $user):void{
        if(!is_object($user))return;
        $userId=(int)($user->ID??0);
        if($userId<1||in_array(self::ROLE,self::rolesOf($user),true))return;
        try{
            if(self::hasActiveCanonicalAuthority($userId))self::recordDriftForUser($userId);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
        }
    }

    /** Record one durable, PII-free operational exception for canonical active drift. */
    public static function recordDriftForUser(int $wordpressUserId):void{
        if($wordpressUserId<1||!class_exists(ExceptionService::class))return;
        try{
            $user=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
            if(!$user||in_array(self::ROLE,self::rolesOf($user),true))return;
            global $wpdb;
            if(!is_object($wpdb)||!method_exists($wpdb,'get_results'))return;
            $p=$wpdb->prefix.'dzn_';
            $links=$wpdb->get_results($wpdb->prepare("SELECT teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL",$wordpressUserId));
            if($wpdb->last_error!==''||!is_array($links)||count($links)!==1)return;
            $teacherId=(int)($links[0]->teacher_id??0);
            if($teacherId<1)return;
            (new ExceptionService())->recordTrusted(array(
                'exception_type'=>'teacher_role_integrity_drift',
                'severity'=>'warning',
                'entity_type'=>'teacher',
                'entity_id'=>$teacherId,
                'fingerprint_key'=>'missing_dzn_teacher_role',
                'summary'=>'Active Teacher principal is missing the dzn_teacher role',
                'safe_detail'=>'canonical_teacher_authority=active;wordpress_role=dzn_teacher_missing',
                'error_code'=>'teacher_role_missing',
                'retry_available'=>false,
            ));
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_drift',$teacherId);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
        }
    }

    /** @return string[] */
    private static function rolesOf(object $user):array{
        return array_values(array_unique(array_map('strval',(array)($user->roles??array()))));
    }

    private static function refreshUserCache(int $wordpressUserId):void{
        if(function_exists('clean_user_cache'))clean_user_cache($wordpressUserId);
    }
}
