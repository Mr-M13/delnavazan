<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;

/**
 * Durable boundary for the Teacher WordPress role projection.
 *
 * The canonical authority for an active Teacher portal principal is the active
 * `teacher_principal_links` row plus active onboarding/availability state, not a
 * WordPress role that native wp-admin or third-party plugin code can edit without
 * a platform audit event. WordPress role writes are not transactional with the
 * platform database transaction (WordPress hooks and persistent object caches run
 * immediately), so the role projection is reconciled after the canonical state
 * commits while the same per-principal advisory lock used by link and revoke is
 * held. Revalidation happens under that lock before any grant or removal.
 */
final class TeacherRoleAuthority {
    public const ROLE='dzn_teacher';
    public const SCHEDULE_CAPABILITY='dzn_view_own_portal_schedule';

    public static function register():void{
        if(function_exists('add_action'))add_action('wp_login',array(__CLASS__,'onLogin'),10,2);
    }

    /**
     * Serialize canonical link/revoke transitions and their role projection for
     * one Teacher or WordPress principal using MySQL advisory locks.
     *
     * @param array<int,array{0:string,1:int}> $locks Ordered teacher ('t') then user ('u') locks.
     */
    public static function withLocks(array $locks,callable $callback):mixed{
        $names=array();
        foreach($locks as $lock){
            $scope=(string)($lock[0]??'');
            $id=(int)($lock[1]??0);
            if(!in_array($scope,array('t','u'),true)||$id<1)throw new \RuntimeException('teacher_role_lock_subject_required');
            $names[]='dzn_teacher_role_'.$scope.'_'.$id;
        }
        $acquired=array();
        try{
            foreach($names as $name){
                if(function_exists('do_action'))do_action('dzn_teacher_role_lock_waiting',$name);
                self::acquireLock($name);
                $acquired[]=$name;
                if(function_exists('do_action'))do_action('dzn_teacher_role_lock_acquired',$name);
            }
            return $callback();
        }finally{
            foreach(array_reverse($acquired) as $name)self::releaseLock($name);
        }
    }

    public static function withLock(string $scope,int $id,callable $callback):mixed{
        return self::withLocks(array(array($scope,$id)),$callback);
    }

    /**
     * Reconcile the WordPress role projection from committed canonical authority.
     * The caller must hold the principal lock through both the canonical commit
     * and this call. A failure is recorded durably and never reverts canonical
     * state or throws away a completed invitation claim.
     */
    public static function reconcileLocked(int $wordpressUserId,string $source,?int $actor=null,?string $context=null):string{
        if($wordpressUserId<1)return 'invalid';
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_results')||!method_exists($wpdb,'prepare')){
            self::recordSystemFailure('teacher_role_authority_read_failed','teacher_role_authority_read_failed','source='.self::safeToken($source));
            return 'failed';
        }
        $p=$wpdb->prefix.'dzn_';
        $links=$wpdb->get_results($wpdb->prepare(
            "SELECT id,teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id ASC",
            $wordpressUserId
        ));
        if((string)($wpdb->last_error??'')!==''||!is_array($links)){
            self::recordSystemFailure('teacher_role_authority_read_failed','teacher_role_authority_read_failed','source='.self::safeToken($source));
            return 'failed';
        }
        if(count($links)>1){
            self::recordSystemFailure('teacher_principal_ambiguous','teacher_principal_ambiguous','source='.self::safeToken($source));
            return 'failed';
        }
        if(count($links)===1){
            $teacherId=(int)($links[0]->teacher_id??0);
            if($teacherId<1)return 'failed';
            $user=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
            if(!$user){
                self::recordDriftException($teacherId,'teacher_role_account_missing','missing_teacher_role_account',false);
                return 'failed';
            }
            if(in_array(self::ROLE,self::rolesOf($user),true))return 'present';
            if(!function_exists('get_role')||!get_role(self::ROLE)){
                self::recordDriftException($teacherId,'teacher_role_missing','missing_dzn_teacher_role',true);
                return 'failed';
            }
            if(!method_exists($user,'add_role')){
                self::recordDriftException($teacherId,'teacher_role_grant_failed','missing_dzn_teacher_role',true);
                return 'failed';
            }
            try{
                $user->add_role(self::ROLE);
                self::refreshUserCache($wordpressUserId);
                $fresh=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
                if(!$fresh||!in_array(self::ROLE,self::rolesOf($fresh),true))throw new \RuntimeException('teacher_role_grant_failed');
            }catch(\Throwable $error){
                self::recordDriftException($teacherId,'teacher_role_grant_failed','missing_dzn_teacher_role',true);
                return 'failed';
            }
            self::writeAudit($teacherId,'teacher_role.granted',$actor,'role=dzn_teacher;source='.self::safeToken($source),'granted:'.$wordpressUserId.':'.self::safeToken($source).':'.($context??self::nonce()));
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_reconciled',$teacherId,'granted');
            return 'granted';
        }

        // No active link: only clean a role that has historical Teacher-link
        // evidence. An unrelated manually assigned role is left untouched.
        $history=$wpdb->get_results($wpdb->prepare(
            "SELECT id,teacher_id,status FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d ORDER BY id DESC",
            $wordpressUserId
        ));
        if((string)($wpdb->last_error??'')!==''||!is_array($history)){
            self::recordSystemFailure('teacher_role_authority_read_failed','teacher_role_authority_read_failed','source='.self::safeToken($source));
            return 'failed';
        }
        if(count($history)===0)return 'not_applicable';
        $teacherId=(int)($history[0]->teacher_id??0);
        $user=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
        if(!$user)return 'absent';
        if(!in_array(self::ROLE,self::rolesOf($user),true))return 'absent';
        if(!method_exists($user,'remove_role')){
            self::recordDriftException(max(1,$teacherId),'teacher_role_removal_failed','teacher_role_cleanup_pending',true);
            return 'failed';
        }
        try{
            $user->remove_role(self::ROLE);
            self::refreshUserCache($wordpressUserId);
            $fresh=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
            if($fresh&&in_array(self::ROLE,self::rolesOf($fresh),true))throw new \RuntimeException('teacher_role_removal_failed');
        }catch(\Throwable $error){
            self::recordDriftException(max(1,$teacherId),'teacher_role_removal_failed','teacher_role_cleanup_pending',true);
            return 'failed';
        }
        self::writeAudit(max(1,$teacherId),'teacher_role.removed',$actor,'role=dzn_teacher;source='.self::safeToken($source),'removed:'.$wordpressUserId.':'.self::safeToken($source).':'.($context??self::nonce()));
        if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_reconciled',$teacherId,'removed');
        return 'removed';
    }

    /** Reconcile one principal under its own lock; never throws to callers. */
    public static function reconcileForUser(int $wordpressUserId,string $source='reconcile',?int $actor=null,?string $context=null):string{
        if($wordpressUserId<1)return 'invalid';
        try{
            return self::withLock('u',$wordpressUserId,static function() use ($wordpressUserId,$source,$actor,$context):string{
                return self::reconcileLocked($wordpressUserId,$source,$actor,$context);
            });
        }catch(\Throwable $error){
            self::recordSystemFailure('teacher_role_reconcile_failed','teacher_role_reconcile_failed','source='.self::safeToken($source));
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
            return 'failed';
        }
    }

    /** Whether this WordPress user is the single active canonical Teacher principal. */
    public static function hasActiveCanonicalAuthorityFor(int $wordpressUserId,int $teacherId):bool{
        if($wordpressUserId<1||$teacherId<1)return false;
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_results')||!method_exists($wpdb,'prepare'))return false;
        $p=$wpdb->prefix.'dzn_';
        $links=$wpdb->get_results($wpdb->prepare("SELECT teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id ASC",$wordpressUserId));
        if((string)($wpdb->last_error??'')!==''||!is_array($links)||count($links)!==1)return false;
        if((int)($links[0]->teacher_id??0)!==$teacherId)return false;
        try{
            $active=(new PrincipalInvitationRepository())->hasActiveTeacherAuthority($wordpressUserId,$teacherId);
            return $active&&(string)($wpdb->last_error??'')==='';
        }catch(\Throwable){return false;}
    }

    /** Whether the user is an active canonical Teacher principal with full authority. */
    public static function hasActiveCanonicalAuthority(int $wordpressUserId):bool{
        if($wordpressUserId<1)return false;
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_results')||!method_exists($wpdb,'prepare'))return false;
        $p=$wpdb->prefix.'dzn_';
        $links=$wpdb->get_results($wpdb->prepare("SELECT teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id ASC",$wordpressUserId));
        if((string)($wpdb->last_error??'')!==''||!is_array($links)||count($links)!==1)return false;
        $teacherId=(int)($links[0]->teacher_id??0);
        return $teacherId>0&&self::hasActiveCanonicalAuthorityFor($wordpressUserId,$teacherId);
    }

    /**
     * Owner-scoped schedule read authorization. The normal path is the Teacher
     * portal capability. If the role was removed unexpectedly, access is granted
     * only for the exact active canonical principal when the role is genuinely
     * absent; an explicitly denied capability on an account still holding the
     * role is respected and no authorization-time database writes occur.
     */
    public static function canReadOwnSchedule(int $wordpressUserId,int $teacherId):bool{
        if($wordpressUserId<1||$teacherId<1)return false;
        if(function_exists('user_can')&&user_can($wordpressUserId,self::SCHEDULE_CAPABILITY))return true;
        $user=function_exists('get_userdata')?get_userdata($wordpressUserId):false;
        if(!$user)return false;
        if(in_array(self::ROLE,self::rolesOf($user),true))return false;
        // Never invent a grant over a stored or direct capability value: if the
        // capability exists on the account while user_can() is false, a stored
        // denial, meta-cap mapping or filter denied it and must be respected.
        $allcaps=is_array($user->allcaps??null)?$user->allcaps:array();
        $caps=is_array($user->caps??null)?$user->caps:array();
        if(array_key_exists(self::SCHEDULE_CAPABILITY,$allcaps)||array_key_exists(self::SCHEDULE_CAPABILITY,$caps))return false;
        // Honor WordPress meta-cap mapping, including do_not_allow and filters that
        // map this capability to a different requirement.
        if(function_exists('map_meta_cap')){
            $mapped=map_meta_cap(self::SCHEDULE_CAPABILITY,$wordpressUserId);
            if(!is_array($mapped)||count($mapped)!==1||(string)$mapped[0]!==self::SCHEDULE_CAPABILITY)return false;
        }
        // An explicit user_has_cap filter denial on a roleless account is visible in
        // the actual filtered caps; pass the native hook arguments (capability and
        // subject user ID) and never pass a synthetic granted capability. Invalid
        // filter output fails closed.
        if(function_exists('apply_filters')){
            $filtered=apply_filters('user_has_cap',$allcaps,array(self::SCHEDULE_CAPABILITY),array(self::SCHEDULE_CAPABILITY,$wordpressUserId),$user);
            if(!is_array($filtered)||array_key_exists(self::SCHEDULE_CAPABILITY,$filtered))return false;
        }
        return self::hasActiveCanonicalAuthorityFor($wordpressUserId,$teacherId);
    }

    /** Reconcile drift when an account signs in; this is separate from authorization. */
    public static function onLogin(mixed $userLogin,mixed $user):void{
        if(!is_object($user))return;
        $userId=(int)($user->ID??0);
        if($userId<1)return;
        try{
            $result=self::reconcileForUser($userId,'login_reconciliation',null,null);
            if($result==='failed')self::recordDriftForUser($userId);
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
            if(!is_object($wpdb)||!method_exists($wpdb,'get_results')||!method_exists($wpdb,'prepare'))return;
            $p=$wpdb->prefix.'dzn_';
            $links=$wpdb->get_results($wpdb->prepare("SELECT teacher_id FROM {$p}teacher_principal_links WHERE wordpress_user_id=%d AND status='active' AND revoked_at IS NULL ORDER BY id ASC",$wordpressUserId));
            if((string)($wpdb->last_error??'')!==''||!is_array($links)||count($links)!==1)return;
            $teacherId=(int)($links[0]->teacher_id??0);
            if($teacherId<1)return;
            self::recordDriftException($teacherId,'teacher_role_missing','missing_dzn_teacher_role',true);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
        }
    }

    private static function acquireLock(string $name):void{
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_var')||!method_exists($wpdb,'prepare'))throw new \RuntimeException('teacher_role_lock_unavailable');
        $timeout=(int)apply_filters('dzn_teacher_role_lock_timeout',10);
        $timeout=max(0,min(30,$timeout));
        $result=$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,%d)',$name,$timeout));
        if($result===null||(string)$result!=='1'||(string)($wpdb->last_error??'')!=='')throw new \RuntimeException('teacher_role_lock_unavailable');
    }

    private static function releaseLock(string $name):void{
        global $wpdb;
        if(!is_object($wpdb)||!method_exists($wpdb,'get_var')||!method_exists($wpdb,'prepare'))return;
        try{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}catch(\Throwable){}
    }

    private static function refreshUserCache(int $wordpressUserId):void{
        if(function_exists('clean_user_cache'))clean_user_cache($wordpressUserId);
    }

    /** @return string[] */
    private static function rolesOf(object $user):array{
        return array_values(array_unique(array_map('strval',(array)($user->roles??array()))));
    }

    private static function writeAudit(int $teacherId,string $event,?int $actor,string $detail,string $seed):void{
        if($teacherId<1)return;
        try{
            $key=hash('sha256','teacher-role:'.$event.':'.$seed);
            (new PrincipalInvitationRepository())->audit('teacher',$teacherId,$event,$actor,$key,$detail);
        }catch(\Throwable $error){
            self::recordSystemFailure('teacher_role_audit_failed','teacher_role_audit_failed','event='.self::safeToken($event));
        }
    }

    private static function recordDriftException(int $teacherId,string $errorCode,string $fingerprintKey,bool $retry):void{
        if($teacherId<1||!class_exists(ExceptionService::class))return;
        try{
            (new ExceptionService())->recordTrusted(array(
                'exception_type'=>'teacher_role_integrity_drift',
                'severity'=>'warning',
                'entity_type'=>'teacher',
                'entity_id'=>$teacherId,
                'fingerprint_key'=>$fingerprintKey,
                'summary'=>'Teacher role projection requires reconciliation for an active canonical principal',
                'safe_detail'=>'controlling_authority=teacher_principal_link;role=dzn_teacher;error_code='.$errorCode,
                'error_code'=>$errorCode,
                'retry_available'=>$retry,
            ));
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_drift',$teacherId);
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
        }
    }

    private static function recordSystemFailure(string $errorCode,string $fingerprintKey,string $safeDetail):void{
        if(!class_exists(ExceptionService::class))return;
        try{
            (new ExceptionService())->recordTrusted(array(
                'exception_type'=>'teacher_role_integrity_drift',
                'severity'=>'warning',
                'entity_type'=>'system',
                'fingerprint_key'=>$fingerprintKey,
                'summary'=>'Teacher role authority could not complete reconciliation',
                'safe_detail'=>$safeDetail,
                'error_code'=>$errorCode,
                'retry_available'=>true,
            ));
        }catch(\Throwable $error){
            if(function_exists('do_action'))do_action('dzn_teacher_role_integrity_detection_failed',get_class($error));
        }
    }

    private static function safeToken(string $value):string{
        $token=strtolower((string)preg_replace('/[^a-zA-Z0-9_\-]/','', $value));
        return $token!==''?substr($token,0,64):'manual';
    }

    private static function nonce():string{
        if(function_exists('wp_generate_uuid4'))return (string)wp_generate_uuid4();
        return bin2hex(random_bytes(8));
    }
}
