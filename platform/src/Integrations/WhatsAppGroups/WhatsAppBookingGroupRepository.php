<?php
namespace Delnavazan\Platform\Integrations\WhatsAppGroups;

use Delnavazan\Platform\Core\Support\Identifier;

/** Durable, one-row-per-confirmation ledger for WhatsApp booking groups. */
final class WhatsAppBookingGroupRepository {
    private string $table;
    public function __construct(){global $wpdb;$this->table=$wpdb->prefix.'dzn_whatsapp_booking_groups';}
    public function table():string{return $this->table;}

    /** Insert-if-absent; the unique confirmation key is the duplicate-group defence. */
    public function ensure(int $confirmationId,int $deliveryId,int $requestId,string $subject):object{
        global $wpdb;$now=gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$this->table}(uid,confirmation_id,delivery_id,booking_request_id,subject,state,attempt_count,created_at,updated_at) VALUES(%s,%d,%d,%d,%s,'pending',0,%s,%s)",
            Identifier::uid(),$confirmationId,$deliveryId,$requestId,$subject,$now,$now
        ));
        $row=$this->byConfirmation($confirmationId);
        if(!$row)throw new \RuntimeException('WhatsApp group ledger row is unavailable');
        return $row;
    }

    public function byConfirmation(int $confirmationId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE confirmation_id=%d LIMIT 1",$confirmationId))?:null;}
    public function byId(int $id):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id=%d LIMIT 1",$id))?:null;}
    public function byRequestId(string $requestId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE request_id=%s ORDER BY id DESC LIMIT 1",$requestId))?:null;}
    public function byGroupId(string $groupId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE group_id=%s ORDER BY id DESC LIMIT 1",$groupId))?:null;}

    /**
     * A webhook may omit both identifiers in practice. Bind by subject only when exactly one
     * pending confirmation owns that subject, so two learners with the same name and instrument
     * can never swap group identities.
     */
    public function uniquePendingBySubject(string $subject):?object{
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE subject=%s AND state IN ('creating','awaiting_webhook','retryable') ORDER BY id DESC LIMIT 2",
            $subject
        ));
        return is_array($rows)&&count($rows)===1?$rows[0]:null;
    }

    /**
     * Atomically claim one creation attempt. Two cron/webhook workers must never send two create
     * requests for the same confirmation, so the state transition is the concurrency gate. An
     * awaiting webhook is never re-created: Meta may have already accepted the first request.
     */
    public function claimCreate(int $id,int $maxAttempts):?object{
        global $wpdb;$now=gmdate('Y-m-d H:i:s');
        $updated=$wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='creating',attempt_count=attempt_count+1,next_attempt_at=NULL,last_error_code=NULL,updated_at=%s WHERE id=%d AND attempt_count<%d AND state IN ('pending','retryable')",
            $now,$id,$maxAttempts
        ));
        return $updated===1?$this->byId($id):null;
    }

    /** @return array<int,object> */
    public function due(int $limit=10):array{
        global $wpdb;$now=gmdate('Y-m-d H:i:s');$claimStale=gmdate('Y-m-d H:i:s',time()-WhatsAppGroupPolicy::CLAIM_STALE_SECONDS);
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE (state IN ('pending','retryable') AND (next_attempt_at IS NULL OR next_attempt_at<=%s)) OR (state='creating' AND updated_at<=%s) ORDER BY id ASC LIMIT %d",
            $now,$claimStale,$limit
        ));
        return is_array($rows)?$rows:array();
    }

    /** A create response must never overwrite a group already completed by a racing webhook. */
    public function markAwaiting(int $id,?string $requestId,string $now):bool{
        global $wpdb;
        if($requestId===null)return $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='awaiting_webhook',request_id=NULL,last_error_code=NULL,updated_at=%s WHERE id=%d AND state='creating'",
            $now,$id
        ))===1;
        return $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='awaiting_webhook',request_id=%s,last_error_code=NULL,updated_at=%s WHERE id=%d AND state='creating'",
            $requestId,$now,$id
        ))===1;
    }

    /** A provider failure must not overwrite a group already completed by a racing webhook. */
    public function markRetryable(int $id,string $error,string $next,string $now):bool{
        global $wpdb;
        return $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='retryable',last_error_code=%s,next_attempt_at=%s,updated_at=%s WHERE id=%d AND state='creating'",
            $error,$next,$now,$id
        ))===1;
    }

    /** Terminal failure is recorded only while the webhook has not already completed the group. */
    public function markFailed(int $id,string $error,string $now):bool{
        global $wpdb;
        return $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='failed',last_error_code=%s,next_attempt_at=NULL,updated_at=%s WHERE id=%d AND state<>'created'",
            $error,$now,$id
        ))===1;
    }

    /** @param array<string,mixed> $fields */
    public function update(int $id,array $fields):void{
        global $wpdb;$allowed=array('state','request_id','group_id','invite_link','attempt_count','next_attempt_at','last_error_code','welcome_state','student_invite_state','teacher_invite_state','admin_alerted_at','updated_at');
        $clean=array();foreach($fields as $key=>$value)if(in_array($key,$allowed,true))$clean[$key]=$value;
        if($clean===array())return;
        if($wpdb->update($this->table,$clean,array('id'=>$id))===false)throw new \RuntimeException('WhatsApp group update failed');
    }

    /**
     * Canonical confirmed-intro context for naming, invitations and the welcome message.
     * This reads the confirmation and its accepted delivery; it never trusts a webhook payload.
     */
    public function context(int $confirmationId):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return $wpdb->get_row($wpdb->prepare(
            "SELECT c.id confirmation_id,c.delivery_id,c.booking_request_id,c.teacher_id,c.local_wall_date,c.local_wall_time,c.schedule_timezone,
                    d.state delivery_state,r.student_id,r.privacy_erased_at,r.selected_intro_course_id,
                    rt.starts_at_utc,rt.ends_at_utc,rt.timezone request_timezone,
                    s.full_name,s.whatsapp_number snapshot_whatsapp,s.mobile snapshot_mobile,
                    COALESCE(NULLIF(i.name_en,''),NULLIF(i.name_fa,''),NULLIF(ci.name_en,''),NULLIF(ci.name_fa,''),'') instrument,
                    COALESCE(NULLIF(co.name_en,''),NULLIF(co.name_fa,''),'') course,
                    COALESCE(NULLIF(st.first_name,''),NULLIF(st.display_name,''),'') student_first_name,
                    COALESCE(NULLIF(st.display_name,''),NULLIF(st.first_name,''),'') student_name,
                    COALESCE(NULLIF(st.whatsapp_phone,''),NULLIF(st.phone,''),NULLIF(s.whatsapp_number,''),NULLIF(s.mobile,''),'') student_phone,
                    COALESCE(NULLIF(st.country_code,''),'IR') student_country,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),NULLIF(t.persian_name,''),'') teacher_name,
                    COALESCE(NULLIF(t.whatsapp_phone,''),NULLIF(t.phone,''),'') teacher_phone,
                    COALESCE(NULLIF(t.country_code,''),'IR') teacher_country
               FROM {$p}booking_request_confirmations c
               INNER JOIN {$p}booking_request_teacher_deliveries d ON d.id=c.delivery_id
               INNER JOIN {$p}booking_requests r ON r.id=c.booking_request_id
               INNER JOIN {$p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               INNER JOIN {$p}booking_request_requested_times rt ON rt.id=c.requested_time_id AND rt.booking_request_id=c.booking_request_id
               LEFT JOIN {$p}students st ON st.id=r.student_id
               LEFT JOIN {$p}teachers t ON t.id=c.teacher_id
               LEFT JOIN {$p}instruments i ON i.id=r.requested_instrument_id
               LEFT JOIN {$p}courses co ON co.id=r.selected_intro_course_id
               LEFT JOIN {$p}instruments ci ON ci.id=co.instrument_id
              WHERE c.id=%d AND c.state='confirmed' AND r.privacy_erased_at IS NULL LIMIT 1",
            $confirmationId
        ))?:null;
    }

    public function projectionSecret(int $confirmationId):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}provider_projection_secrets WHERE mapping_kind='booking_calendar' AND mapping_id=%d AND state='active' AND active_slot=1 LIMIT 1",$confirmationId))?:null;
    }
}
