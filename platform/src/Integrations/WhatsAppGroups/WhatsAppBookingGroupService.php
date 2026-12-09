<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

use Delnavazan\Platform\Core\Application\IntegrationSettingsService;
use Delnavazan\Platform\Core\Application\ProviderReferenceVault;
use Delnavazan\Platform\Integrations\Notifications\PhoneNumberNormalizer;

/**
 * Orchestrates group creation, invite delivery and the welcome message.
 *
 * Meta reports creation asynchronously. The ledger row is written when the booking confirms, so a
 * webhook, a cron retry and a duplicate booking notification can never create a second group for
 * the same confirmation.
 */
final class WhatsAppBookingGroupService {
    public function __construct(
        private ?WhatsAppBookingGroupRepository $repository=null,
        private ?WhatsAppGroupClient $client=null,
        private ?ProviderReferenceVault $vault=null,
        private ?IntegrationSettingsService $settings=null
    ){$this->repository??=new WhatsAppBookingGroupRepository();$this->client??=new WhatsAppGroupClient();$this->vault??=new ProviderReferenceVault();$this->settings??=new IntegrationSettingsService();}

    /** Called after the booking confirmation transaction commits. No provider call is made here. */
    public function enqueue(int $deliveryId,int $confirmationId):array{
        if($deliveryId<1||$confirmationId<1)return array('state'=>'skipped','reason'=>'invalid_confirmation');
        if(!$this->client->configured())return array('state'=>'skipped','reason'=>'groups_not_configured');
        $context=$this->repository->context($confirmationId);
        if(!$context||(string)$context->delivery_state!=='confirmed')return array('state'=>'skipped','reason'=>'confirmation_not_confirmed');
        $instrument=(string)$context->instrument;if($instrument==='')$instrument=(string)$context->course;
        $subject=WhatsAppGroupPolicy::subject((string)$context->student_first_name,(string)$context->full_name,$instrument);
        $row=$this->repository->ensure($confirmationId,$deliveryId,(int)$context->booking_request_id,$subject);
        return array('state'=>(string)$row->state,'id'=>(int)$row->id,'subject'=>(string)$row->subject);
    }

    public function process(int $id):array{
        $row=$this->repository->byId($id);if(!$row)return array('state'=>'skipped','reason'=>'ledger_missing');
        if(!$this->client->configured())return array('state'=>'skipped','id'=>$id,'reason'=>'groups_not_configured');
        $state=(string)$row->state;
        if(in_array($state,array(WhatsAppGroupPolicy::STATE_CREATED,WhatsAppGroupPolicy::STATE_FAILED),true))return array('state'=>$state,'id'=>$id);
        if($state===WhatsAppGroupPolicy::STATE_AWAITING){
            // Meta may already have accepted the create call. Re-creating would risk a duplicate
            // group, so a missing webhook is surfaced to the administrator and never retried here.
            if(strtotime((string)$row->updated_at.' UTC')<=time()-1800)$this->notifyAdminOnce($row,'group_webhook_not_received');
            return array('state'=>$state,'id'=>$id);
        }
        if($state===WhatsAppGroupPolicy::STATE_CREATING){
            if(strtotime((string)$row->updated_at.' UTC')>time()-WhatsAppGroupPolicy::CLAIM_STALE_SECONDS)return array('state'=>$state,'id'=>$id);
            // The worker died after claiming, possibly after Meta accepted the create. A second
            // create could produce a duplicate group, so this outcome stays unknown until the
            // authoritative webhook arrives and is surfaced to the administrator.
            $moved=$this->repository->markAwaiting($id,null,gmdate('Y-m-d H:i:s'));
            $fresh=$this->repository->byId($id);
            if($moved&&$fresh)$this->notifyAdminOnce($fresh,'group_create_outcome_unknown');
            return array('state'=>$fresh?(string)$fresh->state:'awaiting_webhook','id'=>$id,'reason'=>'group_create_outcome_unknown');
        }
        return $this->create($row);
    }

    private function create(object $row):array{
        $id=(int)$row->id;
        $claimed=$this->repository->claimCreate($id,WhatsAppGroupPolicy::MAX_ATTEMPTS);
        if(!$claimed){
            $fresh=$this->repository->byId($id);
            if($fresh&&(int)$fresh->attempt_count>=WhatsAppGroupPolicy::MAX_ATTEMPTS&&in_array((string)$fresh->state,array(WhatsAppGroupPolicy::STATE_RETRYABLE,WhatsAppGroupPolicy::STATE_CREATING),true)){
                $this->terminal($id,'retry_exhausted');return array('state'=>'failed','id'=>$id,'reason'=>'retry_exhausted');
            }
            return array('state'=>$fresh?(string)$fresh->state:'skipped','id'=>$id,'reason'=>'dispatch_already_claimed');
        }
        $attempt=(int)$claimed->attempt_count;$now=gmdate('Y-m-d H:i:s');
        $result=$this->client->createGroup((string)$claimed->subject,WhatsAppGroupPolicy::DESCRIPTION);
        if(!$result['ok']){
            if($result['retryable']&&$attempt<WhatsAppGroupPolicy::MAX_ATTEMPTS){
                $next=gmdate('Y-m-d H:i:s',time()+WhatsAppGroupPolicy::retryDelay($attempt));
                $this->repository->markRetryable($id,$result['error'],$next,$now);
                $fresh=$this->repository->byId($id);
                return array('state'=>$fresh?(string)$fresh->state:'retryable','id'=>$id,'reason'=>$result['error']);
            }
            $this->terminal($id,$result['error']);
            return array('state'=>'failed','id'=>$id,'reason'=>$result['error']);
        }
        $requestId=trim((string)$result['request_id']);$groupId=trim((string)$result['group_id']);$invite=trim((string)$result['invite_link']);
        if($groupId!==''){
            return $this->created($row,$groupId,$invite,$requestId);
        }
        // A successful create with an empty body is normal: Meta reports the identifiers in the
        // asynchronous webhook. Wait for it (matching a unique subject if needed) instead of
        // marking the create failed or sending a second create.
        $this->repository->markAwaiting($id,$requestId!==''?$requestId:null,$now);
        $fresh=$this->repository->byId($id);
        return array('state'=>$fresh?(string)$fresh->state:'awaiting_webhook','id'=>$id,'request_id'=>$requestId);
    }

    /** Apply one canonical group_lifecycle_update entry from the verified webhook. */
    public function applyLifecycle(array $group):array{
        $type=trim((string)($group['type']??''));
        if($type!==''&&$type!=='group_create')return array('state'=>'ignored','reason'=>'lifecycle_not_create');
        $requestId=trim((string)($group['request_id']??''));
        $groupId=trim((string)($group['group_id']??''));
        $subject=trim((string)($group['subject']??''));
        $invite=trim((string)($group['invite_link']??''));
        $row=$requestId!==''?$this->repository->byRequestId($requestId):null;
        if(!$row&&$groupId!=='')$row=$this->repository->byGroupId($groupId);
        // A create response may omit identifiers, so a subject fallback is allowed only when one
        // pending confirmation owns it. Two learners with the same name never swap groups.
        if(!$row&&$subject!=='')$row=$this->repository->uniquePendingBySubject($subject);
        if(!$row)return array('state'=>'ignored','reason'=>'group_not_known');
        $id=(int)$row->id;
        $errors=(array)($group['errors']??array());
        if($errors!==array()){
            $code=WhatsAppGroupPolicy::safeError('graph_'.$this->firstErrorCode($errors));
            $this->terminal($id,$code);
            return array('state'=>'failed','id'=>$id,'reason'=>$code);
        }
        if($groupId==='')return array('state'=>'ignored','id'=>$id,'reason'=>'group_id_missing');
        return $this->created($row,$groupId,$invite,$requestId);
    }

    private function created(object $row,string $groupId,string $invite,string $requestId):array{
        $id=(int)$row->id;$fresh=$this->repository->byId($id);if(!$fresh)return array('state'=>'ignored','id'=>$id);
        $fields=array('state'=>WhatsAppGroupPolicy::STATE_CREATED,'next_attempt_at'=>null,'last_error_code'=>null,'updated_at'=>gmdate('Y-m-d H:i:s'));
        if($groupId!=='')$fields['group_id']=$groupId;
        if($invite!=='')$fields['invite_link']=$invite;
        if($requestId!=='')$fields['request_id']=$requestId;
        $this->repository->update($id,$fields);
        $fresh=$this->repository->byId($id);
        if(!$fresh)return array('state'=>'created','id'=>$id);
        $this->deliver($fresh);
        return array('state'=>'created','id'=>$id,'group_id'=>(string)$fresh->group_id);
    }

    /** Invite the recorded contacts and post the welcome message. Every failure stays visible. */
    private function deliver(object $row):void{
        $context=$this->repository->context((int)$row->confirmation_id);
        if(!$context)return;
        $groupId=(string)$row->group_id;$invite=(string)$row->invite_link;
        $template=trim($this->setting('groups_invite_template_name'));$language=trim($this->setting('groups_invite_template_language'));
        foreach(array('student'=>array((string)$context->student_phone,(string)$context->student_country,'student_invite_state'),'teacher'=>array((string)$context->teacher_phone,(string)$context->teacher_country,'teacher_invite_state')) as $role=>$data){
            $field=$data[2];if(in_array((string)$row->$field,array('sent','skipped'),true))continue;
            $phone=PhoneNumberNormalizer::toE164($data[0],$data[1]!==''?$data[1]:'IR');
            if($phone===''){
                $this->repository->update((int)$row->id,array($field=>'contact_missing','updated_at'=>gmdate('Y-m-d H:i:s')));
                continue;
            }
            if($template===''||$language===''){
                $this->repository->update((int)$row->id,array($field=>'template_not_configured','updated_at'=>gmdate('Y-m-d H:i:s')));
                continue;
            }
            $result=$this->client->invite($phone,$groupId,$template,$language);
            $this->repository->update((int)$row->id,array($field=>$result['ok']?'sent':$result['error'],'updated_at'=>gmdate('Y-m-d H:i:s')));
        }
        if((string)$row->welcome_state!=='sent'){
            $join='';
            try{$secret=$this->repository->projectionSecret((int)$row->confirmation_id);if($secret){$opened=$this->vault->open('booking_calendar',(int)$row->confirmation_id,$secret);$join=(string)($opened['join_uri_reference']??'');}}
            catch(\Throwable){}
            $instrument=(string)$context->instrument;if($instrument==='')$instrument=(string)$context->course;
            $text=WhatsAppGroupPolicy::welcomeText((string)$context->student_name,(string)$context->teacher_name,$instrument,(string)$context->local_wall_date,(string)$context->local_wall_time,(string)$context->schedule_timezone,$join);
            $welcome=$this->client->welcome($groupId,$text);
            if(!$welcome['ok']){
                $welcomeTemplate=trim($this->setting('groups_welcome_template_name'));
                $welcomeLanguage=trim($this->setting('groups_welcome_template_language'));
                if($welcomeTemplate!==''&&$welcomeLanguage!==''){
                    $params=WhatsAppGroupPolicy::welcomeTemplateParameters((string)$context->student_name,(string)$context->teacher_name,(string)$context->local_wall_date,(string)$context->local_wall_time,(string)$context->schedule_timezone,$join);
                    $welcome=$this->client->welcomeTemplate($groupId,$welcomeTemplate,$welcomeLanguage,$params);
                }
            }
            $this->repository->update((int)$row->id,array('welcome_state'=>$welcome['ok']?'sent':$welcome['error'],'updated_at'=>gmdate('Y-m-d H:i:s')));
        }
        $fresh=$this->repository->byId((int)$row->id);
        if($fresh&&($this->inviteNeedsAttention((string)$fresh->student_invite_state)||$this->inviteNeedsAttention((string)$fresh->teacher_invite_state)))$this->notifyAdminOnce($fresh,'invite_delivery_failed');
        elseif($fresh&&(string)$fresh->welcome_state!=='sent')$this->notifyAdminOnce($fresh,'welcome_delivery_failed');
    }

    /** Only a sent/skipped invite is a terminal success; configuration and contact gaps must alert. */
    private function inviteNeedsAttention(string $state):bool{
        return !in_array($state,array('sent','skipped'),true);
    }

    private function terminal(int $id,string $code):void{
        $code=WhatsAppGroupPolicy::safeError($code);
        if(!$this->repository->markFailed($id,$code,gmdate('Y-m-d H:i:s')))return;
        $row=$this->repository->byId($id);if($row)$this->notifyAdminOnce($row,$code);
    }

    /** One operational email per ledger row; it contains identifiers, never phone numbers. */
    private function notifyAdminOnce(object $row,string $code):void{
        if((string)$row->admin_alerted_at!=='')return;
        if(!function_exists('wp_mail'))return;
        $to=(string)get_option('admin_email','');
        if($to==='')return;
        $subject='Delnavazan: WhatsApp group needs attention';
        $body="A WhatsApp group automation step failed.\n\nBooking confirmation: ".(int)$row->confirmation_id."\nLedger: ".(int)$row->id."\nSafe reason: ".WhatsAppGroupPolicy::safeError($code)."\n\nReview Integrations → WhatsApp. No phone numbers are included in this alert.";
        try{$sent=wp_mail($to,$subject,$body,array('Content-Type: text/plain; charset=UTF-8'));}catch(\Throwable){$sent=false;}
        if($sent)$this->repository->update((int)$row->id,array('admin_alerted_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')));
    }

    private function firstErrorCode(array $errors):string{
        foreach($errors as $error){if(is_array($error)&&isset($error['code']))return (string)$error['code'];}
        return 'group_create_failed';
    }
    private function setting(string $field):string{
        try{return (string)$this->settings->value('whatsapp',$field);}catch(\Throwable){return '';}
    }
}
