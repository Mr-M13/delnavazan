<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Infrastructure\Repository\PrincipalInvitationRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\TeacherRepository;
use Delnavazan\Platform\Core\Support\Identifier;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;

/**
 * 2A.0 owns Core-side invitation authority. WordPress account provisioning is
 * intentionally outside its transaction; finalisation is never attempted on
 * an uncertain external result. WordPress role projection is reconciled after
 * the canonical claim/link/revocation transaction commits under the same
 * per-principal lock, never inside the database transaction.
 */
final class PrincipalInvitationService {
    public function __construct(private ?PrincipalInvitationRepository $repo=null){$this->repo??=new PrincipalInvitationRepository();}

    /** Stable browser-retry command for one invitation secret; never stores the raw secret. */
    public static function claimCommandForSecret(string $secret):string{
        return 'teacher-claim-'.hash('sha256',$secret);
    }

    /**
     * Queues a generation and its delivery intent. Issuance deliberately
     * neither creates nor returns a reusable invitation secret.
     */
    public function issue(int $teacherId,string $recipient,int $ttl=604800,?string $command=null):array{
        $this->admin('dzn_issue_teacher_invitations');$recipient=$this->recipient($recipient);$command=$this->key($command??'issue:'.$teacherId.':'.$recipient);
        return $this->withInvitationTeacherLock($teacherId,'issue',function() use ($teacherId,$recipient,$ttl,$command):array{
            $now=current_time('mysql',true);
            $this->repo->begin();try{if($this->repo->eventExists($command)){$this->repo->commit();return['idempotent'=>true];}$result=$this->queueWithinTransaction($teacherId,$recipient,$ttl,$command,$now);$this->repo->commit();return$result;}catch(\Throwable $e){$this->repo->rollback();throw$e;}
        });
    }

    /**
     * Create a blank canonical Teacher only when no active profile already owns this email, and persist
     * the invitation phone on that Teacher record inside the same transaction. The phone is validated
     * here (E.164) and refused when present but invalid; when omitted the email-only issuance path is
     * preserved (the invitation form requires the phone at the UI layer). Never creates a second
     * Teacher row.
     */
    public function issueForEmail(string $recipient,int $ttl=604800,?string $command=null,?string $phone=null):array{
        $this->admin('dzn_issue_teacher_invitations');$recipient=$this->recipient($recipient);$phone=$this->normalizePhone($phone);$command=$this->key($command??'issue-email:'.$recipient);
        for($attempt=0;$attempt<4;$attempt++){
            $existingTeacher=$this->repo->activeTeacherIdForEmailRead($recipient);
            if(function_exists('do_action'))do_action('dzn_teacher_invitation_recipient_lookup_completed',$recipient,$existingTeacher);
            try{
                if($existingTeacher>0)return $this->withInvitationTeacherLock($existingTeacher,'issue_for_email',function() use ($recipient,$ttl,$command,$phone,$existingTeacher):array{
                    return $this->issueForEmailTransaction($recipient,$ttl,$command,$phone,$existingTeacher);
                });
                return $this->issueForEmailTransaction($recipient,$ttl,$command,$phone,null);
            }catch(TeacherInvitationIssuanceRetry $retry){continue;}
        }
        throw new \RuntimeException('Invitation issuance changed concurrently');
    }

    private function issueForEmailTransaction(string $recipient,int $ttl,string $command,?string $phone,?int $lockedTeacherId):array{
        $now=current_time('mysql',true);
        $this->repo->begin();
        try{
            if($this->repo->eventExists($command)){$this->repo->commit();return['idempotent'=>true];}
            $teacherId=$this->teacherForEmail($recipient);
            if($lockedTeacherId===null&&$teacherId>0)throw new TeacherInvitationIssuanceRetry('Teacher appeared after unlocked email lookup');
            if($lockedTeacherId!==null&&$teacherId!==$lockedTeacherId)throw new TeacherInvitationIssuanceRetry('Teacher identity changed under lock');
            $created=false;if(!$teacherId){$teacherId=$this->createInvitedTeacher($recipient,$now,$phone);$created=true;}elseif($phone!==null){$this->repo->update('teachers',['phone'=>$phone,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$teacherId]);}$result=$this->queueWithinTransaction($teacherId,$recipient,$ttl,$command,$now);$this->repo->commit();return$result+array('teacher_id'=>$teacherId,'teacher_created'=>$created);
        }catch(\Throwable $e){$this->repo->rollback();throw$e;}
    }

    private function queueWithinTransaction(int $teacherId,string $recipient,int $ttl,string $command,string $now):array{
        $teacher=$this->repo->teacherForUpdate($teacherId);if(!$teacher||$teacher->archived_at!==null||$teacher->status!=='active')throw new \InvalidArgumentException('Teacher is not onboarding eligible');$parent=$this->repo->invitationForTeacher($teacherId);if(!$parent){$parentId=$this->repo->insert('teacher_invitations',['teacher_id'=>$teacherId,'recipient_digest'=>hash('sha256',$recipient),'current_generation_number'=>0,'status'=>'active','version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>get_current_user_id(),'updated_by'=>get_current_user_id()]);$parent=$this->repo->invitationForTeacher($teacherId);}else{$parentId=(int)$parent->id;$this->repo->supersedeUnclaimedGenerations($parentId,$now);$this->repo->cancelPendingDeliveryOutboxes($parentId,$now);}
        $number=(int)$parent->current_generation_number+1;$recipientDigest=hash('sha256',$recipient);$generation=$this->repo->insert('teacher_invitation_generations',['invitation_id'=>$parentId,'generation_number'=>$number,'recipient_snapshot'=>$recipient,'recipient_digest'=>$recipientDigest,'secret_digest'=>null,'status'=>'queued_for_delivery','expires_at'=>gmdate('Y-m-d H:i:s',time()+max(300,$ttl)),'delivery_key'=>$this->key('delivery:'.$parentId.':'.$number),'created_at'=>$now,'created_by'=>get_current_user_id()]);$this->repo->update('teacher_invitations',['recipient_digest'=>$recipientDigest,'current_generation_number'=>$number,'status'=>'active','version'=>(int)$parent->version+1,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$parentId]);$this->repo->audit('teacher_invitation',$parentId,'teacher_invitation.queued',get_current_user_id(),$command);$this->repo->outbox($parentId,$generation,'teacher_invitation.delivery_requested',$this->key('outbox:'.$command));return array('invitation_id'=>$parentId,'generation_id'=>$generation,'status'=>'queued_for_delivery');
    }

    private function teacherForEmail(string $recipient):int{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$rows=$wpdb->get_results($wpdb->prepare("SELECT id,status,archived_at FROM {$p}teachers WHERE email=%s AND archived_at IS NULL AND status<>'archived' ORDER BY id FOR UPDATE",$recipient));if($rows===null&&$wpdb->last_error!=='')throw new \RuntimeException('Persistence failed: active teacher lookup');
        if(count((array)$rows)>1)throw new \InvalidArgumentException('Multiple active teacher profiles match this email');
        if(!$rows)return 0;$teacher=$rows[0];if((string)$teacher->status!=='active')throw new \InvalidArgumentException('Teacher is not onboarding eligible');
        $linked=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}teacher_principal_links WHERE teacher_id=%d AND status='active' LIMIT 1",(int)$teacher->id));if($linked===null&&$wpdb->last_error!=='')throw new \RuntimeException('Persistence failed: teacher principal lookup');if($linked)throw new \InvalidArgumentException('Teacher already has a linked account');
        return(int)$teacher->id;
    }

    private function createInvitedTeacher(string $recipient,string $now,?string $phone=null):int{
        $teachers=new TeacherRepository();$data=array('uid'=>Identifier::uid(),'reference_code'=>null,'status'=>'active','persian_name'=>null,'english_name'=>null,'display_name'=>'مدرس جدید','email'=>$recipient,'phone'=>$phone,'whatsapp_phone'=>null,'country_code'=>null,'city'=>null,'timezone'=>null,'timezone_source'=>null,'locale'=>null,'calendar_preference'=>null,'wordpress_user_id'=>null);
        $data=array_replace($data,$teachers->creationAuditValues($now,(int)get_current_user_id()?:null));$id=$teachers->insert($data);try{$teachers->assignReference($id,Identifier::reference('DZN-TCH-',$id));}catch(\Throwable $e){throw new \RuntimeException('Persistence failed: teacher reference assignment',0,$e);}return$id;
    }

    /** Normalise an invitation phone to E.164; empty input stays empty, an invalid value is refused. */
    private function normalizePhone(?string $phone):?string{
        $raw=trim((string)$phone);
        if($raw==='')return null;
        $normalized=PhoneNumberNormalizer::toE164($raw);
        if($normalized==='')throw new \InvalidArgumentException('Valid teacher phone number required');
        return $normalized;
    }

    /**
     * Internal delivery-boundary contract. No route or admin action invokes
     * this method. The recipient is resolved only from the frozen Core-owned
     * generation snapshot; the worker receives it only in the ephemeral send
     * payload. A lost payload is recovered by a replacement generation, never
     * reuse.
     */
    public function prepareDelivery(int $generationId):array{
        $teacherId=$this->repo->teacherIdForGenerationRead($generationId);
        if($teacherId<1)throw new \InvalidArgumentException('Invitation generation not found');
        return $this->withInvitationTeacherLock($teacherId,'prepare_delivery',function() use ($generationId):array{
            $this->repo->begin();
            try{
                $generation=$this->repo->generationForUpdate($generationId);if(!$generation)throw new \InvalidArgumentException('Invitation generation not found');
                $parent=$this->repo->invitationForIdForUpdate((int)$generation->invitation_id);$teacher=$parent?$this->repo->teacherForUpdate((int)$parent->teacher_id):null;$outbox=$this->repo->deliveryOutboxForGenerationForUpdate($generationId);$recipient=$generation->recipient_snapshot===null?null:$this->recipient((string)$generation->recipient_snapshot);
                $now=current_time('mysql',true);
                if(!$parent||!$teacher||$recipient===null||$teacher->archived_at!==null||$teacher->status!=='active'||$parent->status!=='active'||(int)$parent->current_generation_number!==(int)$generation->generation_number||$generation->status!=='queued_for_delivery'||$generation->secret_digest!==null||$this->expired((string)$generation->expires_at,$now)||!$outbox||$outbox->status!=='pending'||$generation->recipient_digest===null||!hash_equals($generation->recipient_digest,hash('sha256',$recipient))||!hash_equals($parent->recipient_digest,hash('sha256',$recipient)))throw new \InvalidArgumentException('Invitation generation is not deliverable');
                $secret=bin2hex(random_bytes(32));$digest=hash_hmac('sha256',$secret,wp_salt('auth'));
                if($this->repo->activateQueuedGeneration($generationId,$digest,$now)!==1)throw new \RuntimeException('Invitation generation changed during delivery preparation');
                if($this->repo->markDeliveryPrepared((int)$outbox->id,$now)!==1)throw new \RuntimeException('Delivery intent changed during preparation');
                $this->repo->commit();return['invitation_id'=>(int)$parent->id,'generation_id'=>$generationId,'teacher_id'=>(int)$parent->teacher_id,'recipient'=>$recipient,'secret'=>$secret,'delivery_key'=>$generation->delivery_key];
            }catch(\Throwable $e){$this->repo->rollback();throw$e;}
        });
    }

    public function revoke(int $teacherId,string $reason,?string $command=null):void{
        $this->admin('dzn_revoke_teacher_invitations');$command=$this->key($command??'revoke:'.$teacherId.':'.$reason);
        $this->withInvitationTeacherLock($teacherId,'revoke',function() use ($teacherId,$reason,$command):void{
            $now=current_time('mysql',true);
            $this->repo->begin();try{$parent=$this->repo->invitationForTeacher($teacherId);if(!$parent){$this->repo->commit();return;}$this->repo->revokeUnclaimedGenerations((int)$parent->id,$now);$this->repo->cancelPendingDeliveryOutboxes((int)$parent->id,$now);$this->repo->update('teacher_invitations',['status'=>'revoked','version'=>(int)$parent->version+1,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$parent->id]);$this->repo->audit('teacher_invitation',(int)$parent->id,'teacher_invitation.revoked',get_current_user_id(),$command,$this->safeReason($reason));$this->repo->commit();}catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    public function beginExistingClaim(string $secret,int $wordpressUserId,string $command):int{
        $principal=get_userdata($wordpressUserId);
        if($wordpressUserId<1||get_current_user_id()!==$wordpressUserId||!$principal)throw new \InvalidArgumentException('Authenticated principal ownership and recipient binding required');
        $claim=$this->beginClaim($secret,$wordpressUserId,$command,'authenticated_principal_pending',null,$this->recipient((string)$principal->user_email));
        return$claim['attempt_id'];
    }

    public function beginProvisioning(string $secret,string $command):array{$claim=$this->beginClaim($secret,null,$command,'provisioning_pending',bin2hex(random_bytes(16)));return['attempt_id'=>(int)$claim['attempt_id'],'provisioning_marker'=>$claim['provisioning_marker'],'recipient'=>$claim['recipient'],'outcome'=>(string)($claim['outcome']??'already_pending')];}

    /** Check the recipient binding without creating the generation's durable claim owner. */
    public function requiresExistingAccountAuthentication(string $secret):bool{
        $digest=hash_hmac('sha256',$secret,wp_salt('auth'));
        $teacherId=$this->repo->teacherIdForSecretRead($digest);
        if($teacherId<1)throw new \InvalidArgumentException('Invitation is invalid or unavailable');
        return $this->withInvitationTeacherLock($teacherId,'require_existing_account',function() use ($digest):bool{
            $this->repo->begin();
            try{$generation=$this->repo->generationForSecretForUpdate($digest);$now=current_time('mysql',true);$recipient=$this->claimRecipient($generation,$now);$exists=(bool)email_exists($recipient);$this->repo->commit();return$exists;}catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    /** Records one controlled external provisioning result; it is not a relink/recovery API. */
    public function recordProvisioningResult(string $command,?int $wordpressUserId,bool $certain):void{
        $command=$this->key($command);
        $pre=$this->repo->attemptForCommandRead($command);
        if(!$pre||$pre->domain!=='teacher'||$pre->state!=='provisioning_pending'||$pre->wordpress_user_id!==null)throw new \InvalidArgumentException('Provisioning result is not applicable');
        $teacherId=$this->repo->invitationTeacherIdRead((int)$pre->invitation_id);
        if($teacherId<1)throw new \InvalidArgumentException('Provisioning result is not applicable');
        $generationId=(int)$pre->generation_id;
        $this->withInvitationTeacherLock($teacherId,'record_provisioning_result',function() use ($command,$wordpressUserId,$certain,$generationId):void{
            $now=current_time('mysql',true);
            $this->repo->begin();
            try{
                $generation=$generationId>0?$this->repo->generationForUpdate($generationId):null;
                $attempt=$this->repo->attemptForCommand($command);
                if(!$attempt||$attempt->domain!=='teacher'||$attempt->state!=='provisioning_pending'||$attempt->wordpress_user_id!==null||(int)$attempt->generation_id!==$generationId||!$generation||(int)$generation->invitation_id!==(int)$attempt->invitation_id)throw new \InvalidArgumentException('Provisioning result is not applicable');
                if($certain){
                    if($wordpressUserId===null||$wordpressUserId<1||!get_userdata($wordpressUserId))throw new \InvalidArgumentException('Established WordPress principal required');
                    if($generation->recipient_snapshot===null||$generation->recipient_digest===null)throw new \InvalidArgumentException('Invitation recipient unavailable');
                    $recipient=$this->recipient((string)$generation->recipient_snapshot);
                    if(!hash_equals((string)$generation->recipient_digest,hash('sha256',$recipient)))throw new \InvalidArgumentException('Invitation recipient unavailable');
                    $boundUser=get_userdata($wordpressUserId);
                    $boundEmail=$this->recipient((string)($boundUser->user_email??''));
                    if(!hash_equals($recipient,$boundEmail))throw new \InvalidArgumentException('Established WordPress principal does not match invitation recipient');
                    $state='principal_ready';$reason=null;
                }else{
                    if($wordpressUserId!==null)throw new \InvalidArgumentException('Uncertain provisioning cannot establish a principal');
                    $state='recovery_required';$reason='uncertain_wordpress_result';
                }
                $changed=$this->repo->transitionProvisioningAttempt((int)$attempt->id,$state,$wordpressUserId,$reason,$now);if($changed!==1)throw new \RuntimeException('Provisioning result changed concurrently');
                $this->repo->commit();
            }catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    public function recordExistingAccountRequired(string $command):void{
        $command=$this->key($command);
        $pre=$this->repo->attemptForCommandRead($command);
        if(!$pre||$pre->domain!=='teacher'||$pre->state!=='provisioning_pending'||$pre->wordpress_user_id!==null)throw new \InvalidArgumentException('Existing-account transition is not applicable');
        $teacherId=$this->repo->invitationTeacherIdRead((int)$pre->invitation_id);
        if($teacherId<1)throw new \InvalidArgumentException('Existing-account transition is not applicable');
        $this->withInvitationTeacherLock($teacherId,'record_existing_account_required',function() use ($command):void{
            $now=current_time('mysql',true);
            $this->repo->begin();
            try{$attempt=$this->repo->attemptForCommand($command);if(!$attempt||$attempt->domain!=='teacher'||$attempt->state!=='provisioning_pending'||$attempt->wordpress_user_id!==null)throw new \InvalidArgumentException('Existing-account transition is not applicable');if($this->repo->transitionProvisioningAttempt((int)$attempt->id,'existing_account_required',null,'existing_account_authentication_required',$now)!==1)throw new \RuntimeException('Existing-account transition changed concurrently');$this->repo->commit();}catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    /**
     * The durable attempt principal, not a fresh caller value, receives authority.
     * A finalized attempt replay is strictly non-mutating. The role projection is
     * reconciled only after the canonical transaction commits, under the same
     * principal lock used by link and revoke.
     */
    public function finalizeClaim(string $command,int $wordpressUserId,?int $attemptId=null):void{
        $command=$this->key($command);
        $pre=$attemptId!==null?$this->repo->attemptForIdRead($attemptId):$this->repo->attemptForCommandRead($command);
        if(!$pre)throw new \InvalidArgumentException('Claim attempt not found');
        $principalId=(int)$pre->wordpress_user_id;
        if($principalId<1||$wordpressUserId<1||$principalId!==$wordpressUserId)throw new \InvalidArgumentException('Claim principal conflicts with durable attempt');
        if(($pre->domain??'')!=='teacher')throw new \InvalidArgumentException('Claim attempt domain invalid');
        $teacherLockId=$this->repo->invitationTeacherIdRead((int)$pre->invitation_id);
        if($teacherLockId<1)throw new \InvalidArgumentException('Claim attempt invitation missing');
        $attemptPk=(int)$pre->id;$generationPk=(int)$pre->generation_id;$invitationPk=(int)$pre->invitation_id;
        TeacherRoleAuthority::withLocks(array(array('t',$teacherLockId),array('u',$principalId)),function() use ($command,$wordpressUserId,$attemptId,$attemptPk,$generationPk,$invitationPk,$teacherLockId):void{
            if(function_exists('do_action'))do_action('dzn_teacher_invitation_teacher_lock_held','finalize_claim',$teacherLockId);
            $actor=get_current_user_id()?:null;
            $this->repo->begin();
            try{
                // Fixed row-lock order shared with claim start/result recording:
                // generation -> invitation -> teacher -> attempt.
                $generation=$this->repo->generationForUpdate($generationPk);
                if(!$generation)throw new \InvalidArgumentException('Invitation generation is no longer claimable');
                $parent=$this->repo->invitationForIdForUpdate($invitationPk);
                if(!$parent||(int)$parent->id!==$invitationPk)throw new \InvalidArgumentException('Invitation has been superseded');
                if((int)$parent->teacher_id!==$teacherLockId)throw new \RuntimeException('Teacher role lock subject changed');
                $teacher=$this->repo->teacherForUpdate($teacherLockId);
                $attempt=$this->repo->attemptForIdForUpdate($attemptPk);
                if(!$attempt)throw new \InvalidArgumentException('Claim attempt not found');
                if($attemptId===null&&!hash_equals((string)$attempt->command_key,$command))throw new \InvalidArgumentException('Claim attempt not found');
                if(($attempt->domain??'')!=='teacher')throw new \InvalidArgumentException('Claim attempt domain invalid');
                $principalId=(int)$attempt->wordpress_user_id;
                if($principalId<1||$wordpressUserId<1||$principalId!==$wordpressUserId)throw new \InvalidArgumentException('Claim principal conflicts with durable attempt');
                if((int)$attempt->generation_id!==$generationPk||(int)$attempt->invitation_id!==$invitationPk)throw new \InvalidArgumentException('Claim attempt context changed');
                if($attempt->state==='finalized'){$this->repo->commit();return;}
                if(!in_array($attempt->state,['authenticated_principal_pending','principal_ready','finalization_pending'],true))throw new \InvalidArgumentException('Claim is not finalisable');
                $now=current_time('mysql',true);
                if($generation->status!=='active'||$this->expired((string)$generation->expires_at,$now)||(int)$generation->invitation_id!==$invitationPk)throw new \InvalidArgumentException('Invitation generation is no longer claimable');
                if($parent->status!=='active'||(int)$parent->current_generation_number!==(int)$generation->generation_number)throw new \InvalidArgumentException('Invitation has been superseded');
                if(!$teacher||$teacher->status!=='active'||$teacher->archived_at!==null)throw new \InvalidArgumentException('Teacher is no longer eligible');
                $this->establishTeacherLink((int)$teacher->id,$principalId,$now,$actor);
                $onboarding=$this->repo->onboardingForTeacher((int)$teacher->id);$from=$onboarding?(string)$onboarding->state:null;
                if($onboarding)$this->repo->update('teacher_onboarding_states',['state'=>'linked_pending','readiness_state'=>'not_ready','profile_state'=>'incomplete','availability_state'=>'incomplete','agreement_state'=>'not_required','submitted_at'=>null,'reviewed_at'=>null,'reviewed_by'=>null,'review_reason_code'=>null,'activated_at'=>null,'version'=>(int)$onboarding->version+1,'updated_at'=>$now,'updated_by'=>$principalId],['id'=>$onboarding->id]);
                else$this->repo->insert('teacher_onboarding_states',['teacher_id'=>$teacher->id,'state'=>'linked_pending','readiness_state'=>'not_ready','profile_state'=>'incomplete','availability_state'=>'incomplete','agreement_state'=>'not_required','version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>$principalId,'updated_by'=>$principalId]);
                $this->repo->appendOnboardingEvent((int)$teacher->id,$from,'linked_pending',$principalId,$now);
                $this->repo->update('teacher_invitation_generations',['status'=>'claimed','claimed_at'=>$now],['id'=>$generation->id,'status'=>'active']);
                $this->repo->update('account_claim_attempts',['state'=>'finalized','finalized_at'=>$now,'updated_at'=>$now],['id'=>$attempt->id,'wordpress_user_id'=>$principalId]);
                $this->repo->audit('teacher',(int)$teacher->id,'teacher_principal.claim_finalized',$actor,$this->key('audit:'.$command));
                $this->repo->commit();
            }catch(\Throwable $e){$this->repo->rollback();throw$e;}
            TeacherRoleAuthority::reconcileLocked($principalId,'claim_finalized',$actor,'claim:'.$command);
        });
    }

    /** Admin-assisted binding skips email delivery only; it grants no onboarding approval. */
    public function linkExistingPrincipal(int $teacherId,int $wordpressUserId):void{
        $this->admin('dzn_manage_onboarding');
        if($teacherId<1||$wordpressUserId<1||!get_userdata($wordpressUserId))throw new \InvalidArgumentException('Existing Teacher and WordPress user are required');
        $actor=(int)get_current_user_id();if($actor<1)throw new \RuntimeException('Authenticated administrator required');
        TeacherRoleAuthority::withLocks(array(array('t',$teacherId),array('u',$wordpressUserId)),function() use ($teacherId,$wordpressUserId,$actor):void{
            if(function_exists('clean_user_cache'))clean_user_cache($wordpressUserId);
            if(!get_userdata($wordpressUserId))throw new \InvalidArgumentException('Existing Teacher and WordPress user are required');
            $now=current_time('mysql',true);
            $this->repo->begin();
            try{
                $teacher=$this->repo->teacherForUpdate($teacherId);
                if(!$teacher)throw new \InvalidArgumentException('Teacher not found');
                if(function_exists('clean_user_cache'))clean_user_cache($wordpressUserId);
                if(!get_userdata($wordpressUserId))throw new \InvalidArgumentException('Existing Teacher and WordPress user are required');
                if($teacher->status!=='active'||$teacher->archived_at!==null)throw new \InvalidArgumentException('Teacher is not onboarding eligible');
                if($this->repo->activeTeacherLinkForTeacher($teacherId))throw new \InvalidArgumentException('Teacher principal link already exists');
                if($this->repo->activeTeacherLinkForUser($wordpressUserId))throw new \InvalidArgumentException('WordPress user is already linked to a Teacher');
                $onboarding=$this->repo->onboardingForTeacher($teacherId);
                if($onboarding&&!in_array((string)$onboarding->state,array('offboarded','reset_pending'),true))throw new \InvalidArgumentException('Teacher onboarding state is incompatible with a new principal link');
                $invitation=$this->repo->invitationForTeacher($teacherId);
                if($invitation){
                    $this->repo->revokeUnclaimedGenerations((int)$invitation->id,$now);
                    $this->repo->cancelPendingDeliveryOutboxes((int)$invitation->id,$now);
                    $this->repo->update('teacher_invitations',['status'=>'revoked','version'=>(int)$invitation->version+1,'updated_at'=>$now,'updated_by'=>$actor],['id'=>$invitation->id]);
                }
                $this->establishTeacherLink($teacherId,$wordpressUserId,$now,$actor);
                if($onboarding)$this->repo->update('teacher_onboarding_states',['state'=>'linked_pending','readiness_state'=>'not_ready','profile_state'=>'incomplete','availability_state'=>'incomplete','agreement_state'=>'not_required','submitted_at'=>null,'reviewed_at'=>null,'reviewed_by'=>null,'review_reason_code'=>null,'activated_at'=>null,'version'=>(int)$onboarding->version+1,'updated_at'=>$now,'updated_by'=>$actor],['id'=>(int)$onboarding->id]);
                else$this->repo->insert('teacher_onboarding_states',['teacher_id'=>$teacherId,'state'=>'linked_pending','readiness_state'=>'not_ready','profile_state'=>'incomplete','availability_state'=>'incomplete','agreement_state'=>'not_required','version'=>1,'created_at'=>$now,'updated_at'=>$now,'created_by'=>$actor,'updated_by'=>$actor]);
                $this->repo->appendOnboardingEvent($teacherId,$onboarding?(string)$onboarding->state:null,'linked_pending',$actor,$now);
                $this->repo->audit('teacher',$teacherId,'teacher_principal.admin_linked',$actor,$this->key('admin-link:'.$teacherId.':'.$wordpressUserId.':'.$actor.':'.$now),'admin_assisted_existing_user_link');
                $this->repo->commit();
            }catch(\Throwable $e){$this->repo->rollback();throw$e;}
            TeacherRoleAuthority::reconcileLocked($wordpressUserId,'admin_link',$actor,'admin-link:'.$this->key($teacherId.':'.$wordpressUserId.':'.$actor.':'.$now));
        });
    }

    public function offboard(int $teacherId,string $reason):void{
        $this->admin('dzn_relink_teacher_principal');
        if($teacherId<1)throw new \InvalidArgumentException('Teacher not found');
        TeacherRoleAuthority::withLock('t',$teacherId,function() use ($teacherId,$reason):void{
            $preLink=$this->repo->latestTeacherLinkForTeacherRead($teacherId);
            $lockUserId=(int)($preLink->wordpress_user_id??0);
            $run=function() use ($teacherId,$reason,$lockUserId):void{
                $actor=get_current_user_id()?:null;$userId=0;$now=current_time('mysql',true);
                $this->repo->begin();
                try{
                    $teacher=$this->repo->teacherForUpdate($teacherId);
                    if(!$teacher)throw new \InvalidArgumentException('Teacher not found');
                    $link=$this->repo->activeTeacherLinkForTeacher($teacherId);$userId=(int)($link->wordpress_user_id??0);
                    if($userId>0&&$userId!==$lockUserId)throw new \RuntimeException('Teacher role lock subject changed');
                    $parent=$this->repo->invitationForTeacher($teacherId);
                    if($parent){$this->repo->revokeUnclaimedGenerations((int)$parent->id,$now);$this->repo->cancelPendingDeliveryOutboxes((int)$parent->id,$now);$this->repo->update('teacher_invitations',['status'=>'revoked','version'=>(int)$parent->version+1,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$parent->id]);}
                    $this->repo->update('teacher_principal_links',['status'=>'revoked','revoked_at'=>$now,'revoked_by'=>get_current_user_id(),'reason_code'=>$this->safeReason($reason)],['teacher_id'=>$teacherId,'status'=>'active']);
                    $this->repo->update('teachers',['wordpress_user_id'=>null,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$teacherId]);
                    $state=$this->repo->onboardingForTeacher($teacherId);
                    if($state){$this->repo->update('teacher_onboarding_states',['state'=>'offboarded','readiness_state'=>'not_ready','version'=>(int)$state->version+1,'updated_at'=>$now,'updated_by'=>get_current_user_id()],['id'=>$state->id]);$this->repo->appendOnboardingEvent($teacherId,(string)$state->state,'offboarded',get_current_user_id(),$now);}
                    $this->repo->audit('teacher',$teacherId,'teacher_principal.offboarded',get_current_user_id(),$this->key('offboard:'.$teacherId.':'.$reason),$this->safeReason($reason));
                    $this->repo->commit();
                }catch(\Throwable$e){$this->repo->rollback();throw$e;}
                if($userId>0)TeacherRoleAuthority::reconcileLocked($userId,'offboard',$actor,'offboard:'.$teacherId.':'.$now);
            };
            if($lockUserId>0)TeacherRoleAuthority::withLock('u',$lockUserId,$run);else$run();
        });
    }

    public function anonymizeTerminalInvitationRecipient(int $teacherId,string $reason):void{
        $this->admin('dzn_relink_teacher_principal');
        $this->withInvitationTeacherLock($teacherId,'anonymize_recipient',function() use ($teacherId,$reason):void{
            $this->repo->begin();
            try{$parent=$this->repo->invitationForTeacher($teacherId);if(!$parent){$this->repo->commit();return;}if($this->repo->hasNonterminalGeneration((int)$parent->id))throw new \InvalidArgumentException('Nonterminal invitation recipient cannot be anonymized');$this->repo->anonymizeTerminalRecipientSnapshots((int)$parent->id);$this->repo->anonymizeInvitationRecipientDigest((int)$parent->id);$this->repo->audit('teacher_invitation',(int)$parent->id,'teacher_invitation.recipient_anonymized',get_current_user_id(),$this->key('recipient-anonymized:'.$teacherId.':'.$reason),$this->safeReason($reason));$this->repo->commit();}catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    private function beginClaim(string $secret,?int $user,string $command,string $state,?string $marker,?string $authenticatedRecipient=null):array{
        $command=$this->key($command);$digest=hash_hmac('sha256',$secret,wp_salt('auth'));
        $teacherId=$this->repo->teacherIdForSecretRead($digest);
        if($teacherId<1)throw new \InvalidArgumentException('Invitation is invalid or unavailable');
        return $this->withInvitationTeacherLock($teacherId,'claim_start',function() use ($user,$command,$state,$marker,$authenticatedRecipient,$digest):array{
            $this->repo->begin();
            try{
                $generation=$this->repo->generationForSecretForUpdate($digest);
                $now=current_time('mysql',true);
                // Same authenticated principal may resume a finalized claim while the
                // invitation and Teacher are still valid. This makes a post-commit role
                // projection failure recoverable without mutating canonical state on replay.
                if($generation&&$user!==null&&(string)$generation->status==='claimed'){
                    $claimedRecipient=$this->claimedRecipientForResume($generation,$now);
                    if($claimedRecipient!==null){
                        if($authenticatedRecipient!==null&&!hash_equals($claimedRecipient,$authenticatedRecipient))throw new TeacherInvitationAccountMismatch('Invitation belongs to a different account');
                        $existing=$this->repo->attemptForGeneration((int)$generation->id);
                        if($existing&&$existing->domain==='teacher'&&$existing->state==='finalized'&&(int)$existing->wordpress_user_id===$user){
                            $parent=$this->repo->invitationForIdForUpdate((int)$existing->invitation_id);
                            if(!$parent||$parent->status!=='active'||(int)$parent->current_generation_number!==(int)$generation->generation_number)throw new \InvalidArgumentException('Invitation is invalid or unavailable');
                            $teacher=$this->repo->teacherForUpdate((int)$parent->teacher_id);
                            if(!$teacher||$teacher->status!=='active'||$teacher->archived_at!==null)throw new \InvalidArgumentException('Invitation is invalid or unavailable');
                            $this->repo->commit();
                            return array('attempt_id'=>(int)$existing->id,'provisioning_marker'=>null,'recipient'=>null,'outcome'=>'authenticated_resume');
                        }
                    }
                }
                $recipient=$this->claimRecipient($generation,$now);
                if($authenticatedRecipient!==null&&!hash_equals($recipient,$authenticatedRecipient))throw new TeacherInvitationAccountMismatch('Invitation belongs to a different account');
                $existing=$this->repo->attemptForCommand($command);
                if($existing){
                    if((int)$existing->invitation_id!==(int)$generation->invitation_id||(int)$existing->generation_id!==(int)$generation->id||$existing->domain!=='teacher')throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                    $existingUser=(int)$existing->wordpress_user_id;
                    if($user===null){
                        if($existingUser>0)return $this->commitClaimOutcome($existing,'existing_account_required');
                        if($existing->state==='provisioning_pending')return $this->commitClaimOutcome($existing,'already_pending');
                        if($existing->state==='existing_account_required')return $this->commitClaimOutcome($existing,'existing_account_required');
                        if($existing->state==='recovery_required')return $this->commitClaimOutcome($existing,'recovery_required');
                        return $this->commitClaimOutcome($existing,'already_pending');
                    }
                    if($existingUser>0&&$existingUser!==$user)throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                    if($existingUser<1){
                        if(!in_array($existing->state,['provisioning_pending','recovery_required','existing_account_required'],true))throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                        if($this->repo->adoptAttemptForAuthenticatedPrincipal((int)$existing->id,$command,$user,$now)!==1)throw new \InvalidArgumentException('Invitation claim is already in progress');
                        $this->repo->commit();
                        return array('attempt_id'=>(int)$existing->id,'provisioning_marker'=>null,'recipient'=>null,'outcome'=>'authenticated_resume');
                    }
                    if(!in_array($existing->state,['authenticated_principal_pending','principal_ready','finalization_pending','finalized'],true))throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                    $this->repo->commit();
                    return array('attempt_id'=>(int)$existing->id,'provisioning_marker'=>$existing->provisioning_marker,'recipient'=>null,'outcome'=>'authenticated_resume');
                }
                $generationOwner=$this->repo->attemptForGeneration((int)$generation->id);
                if($generationOwner){
                    if($user===null)throw new \InvalidArgumentException('Invitation claim already requires account authentication');
                    if((int)$generationOwner->invitation_id!==(int)$generation->invitation_id||$generationOwner->domain!=='teacher')throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                    $ownerId=(int)$generationOwner->wordpress_user_id;
                    if($ownerId===$user&&in_array($generationOwner->state,['authenticated_principal_pending','principal_ready','finalization_pending'],true)){
                        $this->repo->commit();
                        return array('attempt_id'=>(int)$generationOwner->id,'provisioning_marker'=>$generationOwner->provisioning_marker,'recipient'=>null,'outcome'=>'authenticated_resume');
                    }
                    if($ownerId>0&&$ownerId!==$user)throw new \InvalidArgumentException('Claim command key conflicts with durable context');
                    if($this->repo->adoptAttemptForAuthenticatedPrincipal((int)$generationOwner->id,$command,$user,$now)!==1)throw new \InvalidArgumentException('Invitation claim is already in progress');
                    $this->repo->commit();return['attempt_id'=>(int)$generationOwner->id,'provisioning_marker'=>null,'recipient'=>null,'outcome'=>'authenticated_resume'];
                }
                $id=$this->repo->insert('account_claim_attempts',['invitation_id'=>$generation->invitation_id,'generation_id'=>$generation->id,'domain'=>'teacher','command_key'=>$command,'wordpress_user_id'=>$user,'state'=>$state,'provisioning_marker'=>$marker,'created_at'=>$now,'updated_at'=>$now]);$this->repo->commit();return['attempt_id'=>$id,'provisioning_marker'=>$marker,'recipient'=>$recipient,'outcome'=>$user===null?'new_provisioning':'new_authenticated'];
            }catch(\Throwable$e){$this->repo->rollback();throw$e;}
        });
    }

    private function commitClaimOutcome(object $existing,string $outcome):array{
        $this->repo->commit();
        return array('attempt_id'=>(int)$existing->id,'provisioning_marker'=>$existing->provisioning_marker,'recipient'=>null,'outcome'=>$outcome);
    }

    /** Recipient binding for a claimed generation that can still be resumed by its owner. */
    private function claimedRecipientForResume(?object $generation,string $now):?string{
        $recipient=$generation&&$generation->recipient_snapshot!==null?$this->recipient((string)$generation->recipient_snapshot):null;
        if(!$generation||$recipient===null||$generation->recipient_digest===null||(string)$generation->status!=='claimed'||(string)$generation->parent_status!=='active'||(int)$generation->current_generation_number!==(int)$generation->generation_number||$this->expired((string)$generation->expires_at,$now)||!hash_equals($generation->recipient_digest,hash('sha256',$recipient))||!hash_equals($generation->parent_recipient_digest,hash('sha256',$recipient)))return null;
        return $recipient;
    }

    private function claimRecipient(?object $generation,string $now):string{
        $recipient=$generation&&$generation->recipient_snapshot!==null?$this->recipient((string)$generation->recipient_snapshot):null;
        if(!$generation||$recipient===null||$generation->recipient_digest===null||$generation->status!=='active'||$generation->parent_status!=='active'||(int)$generation->current_generation_number!==(int)$generation->generation_number||$this->expired((string)$generation->expires_at,$now)||!hash_equals($generation->recipient_digest,hash('sha256',$recipient))||!hash_equals($generation->parent_recipient_digest,hash('sha256',$recipient)))throw new \InvalidArgumentException('Invitation is invalid or unavailable');
        return $recipient;
    }

    private function establishTeacherLink(int $teacherId,int $wordpressUserId,string $now,?int $actor):void{
        $teacherLink=$this->repo->teacherLinkForTeacher($teacherId);$userLink=$this->repo->teacherLinkForUser($wordpressUserId);
        if($teacherLink&&((int)$teacherLink->wordpress_user_id!==$wordpressUserId||($userLink&&(int)$userLink->id!==(int)$teacherLink->id)))throw new \InvalidArgumentException('Teacher principal history belongs to a different account');
        if($userLink&&((int)$userLink->teacher_id!==$teacherId||($teacherLink&&(int)$teacherLink->id!==(int)$userLink->id)))throw new \InvalidArgumentException('WordPress user is already linked to a different Teacher');
        $link=$teacherLink?:$userLink;
        if($link){if((string)$link->status==='active')throw new \InvalidArgumentException('Teacher principal link already exists');$this->repo->update('teacher_principal_links',['status'=>'active','linked_at'=>$now,'linked_by'=>$actor,'revoked_at'=>null,'revoked_by'=>null,'reason_code'=>null],['id'=>(int)$link->id,'status'=>'revoked']);}
        else $this->repo->insert('teacher_principal_links',['teacher_id'=>$teacherId,'wordpress_user_id'=>$wordpressUserId,'status'=>'active','linked_at'=>$now,'linked_by'=>$actor]);
        // The link is authoritative; this column remains synchronised for old
        // operator/read integrations that still project it from Teachers.
        $this->repo->update('teachers',['wordpress_user_id'=>$wordpressUserId,'updated_at'=>$now,'updated_by'=>$actor],['id'=>$teacherId]);
    }

    private function teacherForInvitation(int $id):object{global$wpdb;$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}dzn_teacher_invitations WHERE id=%d FOR UPDATE",$id));if(!$row)throw new \InvalidArgumentException('Invitation not found');return$row;}
    private function withInvitationTeacherLock(int $teacherId,string $operation,callable $callback):mixed{
        if($teacherId<1)throw new \InvalidArgumentException('Teacher is not onboarding eligible');
        return TeacherRoleAuthority::withLock('t',$teacherId,static function() use ($operation,$teacherId,$callback):mixed{
            if(function_exists('do_action'))do_action('dzn_teacher_invitation_teacher_lock_held',$operation,$teacherId);
            return $callback();
        });
    }
    private function admin(string $cap):void{if(!current_user_can($cap))throw new \RuntimeException('Unauthorized');}
    private function recipient(string $value):string{$value=strtolower(trim($value));if(!is_email($value))throw new \InvalidArgumentException('Valid recipient email required');return$value;}
    private function key(string $value):string{return hash('sha256',$value);}
    private function expired(string $expiresAt,string $now):bool{return $expiresAt<=$now;}
    private function safeReason(string $reason):string{return substr(sanitize_key($reason),0,64);}
}
final class TeacherInvitationIssuanceRetry extends \RuntimeException {}
