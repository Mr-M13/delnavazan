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
        if(!$row)throw new \RuntimeException('whatsapp_group_ledger_unavailable');
        return $row;
    }

    public function byConfirmation(int $confirmationId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE confirmation_id=%d LIMIT 1",$confirmationId))?:null;}
    public function byId(int $id):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE id=%d LIMIT 1",$id))?:null;}
    public function byRequestId(string $requestId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE request_id=%s ORDER BY id DESC LIMIT 1",$requestId))?:null;}
    public function byGroupId(string $groupId):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE group_id=%s ORDER BY id DESC LIMIT 1",$groupId))?:null;}
    public function pendingBySubject(string $subject):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table} WHERE subject=%s AND state IN ('creating','awaiting_webhook','retryable') ORDER BY id DESC LIMIT 1",$subject))?:null;}

    /**
     * Atomically claim one creation attempt. Two cron/webhook workers must never send two create
     * requests for the same confirmation, so the state transition is the concurrency gate.
     */
    public function claimCreate(int $id,int $maxAttempts,string $staleBefore):?object{
        global $wpdb;$now=gmdate('Y-m-d H:i:s');
        $updated=$wpdb->query($wpdb->prepare(
            "UPDATE {$this->table} SET state='creating',attempt_count=attempt_count+1,next_attempt_at=NULL,last_error_code=NULL,updated_at=%s WHERE id=%d AND attempt_count<%d AND (state IN ('pending','retryable','awaiting_webhook') OR (state='creating' AND updated_at<=%s))",
            $now,$id,$maxAttempts,$staleBefore
        ));
        return $updated===1?$this->byId($id):null;
    }

    /** @return array<int,object> */
    public function due(int $limit=10):array{
        global $wpdb;$now=gmdate('Y-m-d H:i:s');$stale=gmdate('Y-m-d H:i:s',time()-1800);$claimStale=gmdate('Y-m-d H:i:s',time()-WhatsAppGroupPolicy::CLAIM_STALE_SECONDS);
        $rows=$wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE (state IN ('pending','retryable') AND (next_attempt_at IS NULL OR next_attempt_at<=%s)) OR (state='awaiting_webhook' AND updated_at<=%s) OR (state='creating' AND updated_at<=%s) ORDER BY id ASC LIMIT %d",
            $now,$stale,$claimStale,$limit
        ));
        return is_array($rows)?$rows:array();
    }

    /** @param array<string,mixed> $fields */
    public function update(int $id,array $fields):void{
        global $wpdb;$allowed=array('state','request_id','group_id','invite_link','attempt_count','next_attempt_at','last_error_code','welcome_state','student_invite_state','teacher_invite_state','admin_alerted_at','updated_at');
        $clean=array();foreach($fields as $key=>$value)if(in_array($key,$allowed,true))$clean[$key]=$value;
        if($clean===array())return;
        if($wpdb->update($this->table,$clean,array('id'=>$id))===false)throw new \RuntimeException('whatsapp_group_update_failed');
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
                    COALESCE(NULLIF(i.name_en,''),NULLIF(i.name_fa,''),'') instrument,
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
              WHERE c.id=%d AND c.state='confirmed' AND r.privacy_erased_at IS NULL LIMIT 1",
            $confirmationId
        ))?:null;
    }

    public function projectionSecret(int $confirmationId):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}provider_projection_secrets WHERE mapping_kind='booking_calendar' AND mapping_id=%d AND state='active' AND retired_at IS NULL ORDER BY id DESC LIMIT 1",$confirmationId))?:null;
    }
}
