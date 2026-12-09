<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Provider-neutral persistence for WhatsApp/SMS delivery evidence (Schema 057; template text in
 * migration 079). The physical tables retain their historical `telnyx_` names so existing delivery
 * evidence is never destroyed; rows are keyed by `provider` and new Meta evidence is `provider=meta`.
 *
 * Provider message ids are stored only as keyed digests. No contact value, rendered message body or
 * raw provider payload is ever written here; the only template copy is the provider's static
 * template text with positional placeholders. Webhook receipts are keyed by the provider
 * event digest so a replayed delivery converges on the same row instead of producing a second side
 * effect.
 */
class NotificationProviderRepository {
    private string $p;
    public function __construct(){global $wpdb;$this->p=$wpdb->prefix.'dzn_';}
    public function begin():void{global $wpdb;if($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED')===false||$wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('Transaction start failed');}
    public function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('Transaction commit failed');}
    public function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}

    // ---------------------------------------------------------------- discovered templates

    public function templateForEvent(string $provider,string $eventKey,string $language):?object{
        return $this->one("SELECT * FROM {$this->p}telnyx_templates WHERE provider=%s AND event_key=%s AND language=%s AND status='APPROVED' ORDER BY id DESC LIMIT 1",$provider,$eventKey,$language);
    }
    /** @return object[] */
    public function templatesForEvent(string $provider,string $eventKey,string $language):array{
        return $this->rows("SELECT * FROM {$this->p}telnyx_templates WHERE provider=%s AND event_key=%s AND language=%s ORDER BY id DESC",$provider,$eventKey,$language);
    }
    public function templateByName(string $provider,string $name,string $language):?object{
        return $this->one("SELECT * FROM {$this->p}telnyx_templates WHERE provider=%s AND template_name=%s AND language=%s LIMIT 1",$provider,$name,$language);
    }
    /** @return object[] */
    public function templates(string $provider='meta'):array{return $this->rows("SELECT * FROM {$this->p}telnyx_templates WHERE provider=%s ORDER BY template_name,language",$provider);}
    /**
     * Drop the event claim of a provider record that no longer exists at the provider.
     *
     * A retired provider template is never returned by discovery again, so the
     * event_key it was discovered with would otherwise outlive it and keep claiming the event.
     * The row itself is kept as evidence; only the claim is cleared.
     */
    public function clearTemplateMapping(int $id,string $now):void{
        $this->update('telnyx_templates',array('event_key'=>null,'audience'=>null,'variable_order'=>'','updated_at'=>$now),array('id'=>$id));
    }
    public function upsertTemplate(array $data):void{
        $existing=$this->templateByName((string)$data['provider'],(string)$data['template_name'],(string)$data['language']);
        if($existing){
            unset($data['uid'],$data['created_at']);
            $this->update('telnyx_templates',$data,array('id'=>(int)$existing->id));
            return;
        }
        $this->insert('telnyx_templates',$data);
    }

    // ---------------------------------------------------------------- outbound message correlation

    public function messageForReference(string $digest):?object{
        return $this->one("SELECT * FROM {$this->p}telnyx_messages WHERE message_reference_digest=%s LIMIT 1",$digest);
    }
    /**
     * A provider hand-off is idempotent per notification + attempt + channel + correlation scope.
     *
     * Several independent queues reuse small numeric ids (booking notifications, reschedule
     * notifications, renewal terms, portal notices, allocation notices). Scope keeps one queue's id
     * from making another queue's send look already delivered. WhatsApp and SMS remain independent
     * delivery methods and may share the same notification row.
     */
    public function messageForAttempt(int $notificationId,int $attemptId,?string $channel=null,?string $scope=null):?object{
        if($channel!==null&&$scope!==null)return $this->one("SELECT * FROM {$this->p}telnyx_messages WHERE notification_id=%d AND attempt_id=%d AND channel=%s AND correlation_scope=%s ORDER BY id DESC LIMIT 1",$notificationId,$attemptId,$channel,$scope);
        if($channel!==null)return $this->one("SELECT * FROM {$this->p}telnyx_messages WHERE notification_id=%d AND attempt_id=%d AND channel=%s ORDER BY id DESC LIMIT 1",$notificationId,$attemptId,$channel);
        if($scope!==null)return $this->one("SELECT * FROM {$this->p}telnyx_messages WHERE notification_id=%d AND attempt_id=%d AND correlation_scope=%s ORDER BY id DESC LIMIT 1",$notificationId,$attemptId,$scope);
        return $this->one("SELECT * FROM {$this->p}telnyx_messages WHERE notification_id=%d AND attempt_id=%d ORDER BY id DESC LIMIT 1",$notificationId,$attemptId);
    }
    public function insertMessage(array $data):int{return $this->insert('telnyx_messages',$data);}
    public function updateMessageState(string $digest,string $state,string $now):void{
        $this->update('telnyx_messages',array('state'=>$state,'updated_at'=>$now),array('message_reference_digest'=>$digest));
    }
    public function messageCounts(string $provider='meta'):array{
        $rows=$this->rows("SELECT state,COUNT(*) AS total FROM {$this->p}telnyx_messages WHERE provider=%s GROUP BY state",$provider);
        $out=array();foreach($rows as $row)$out[(string)$row->state]=(int)$row->total;return $out;
    }

    // ---------------------------------------------------------------- webhook receipts

    public function event(string $digest):?object{
        return $this->one("SELECT * FROM {$this->p}telnyx_events WHERE event_reference_digest=%s LIMIT 1",$digest);
    }
    public function insertEvent(array $data):int{return $this->insert('telnyx_events',$data);}
    public function updateEvent(int $id,array $fields):void{$this->update('telnyx_events',$fields,array('id'=>$id));}
    public function incrementReplay(int $id):void{
        global $wpdb;
        $changed=$wpdb->query($wpdb->prepare("UPDATE {$this->p}telnyx_events SET replay_count=replay_count+1 WHERE id=%d",$id));
        if($changed===false)throw new \RuntimeException('Notification provider event replay persistence failed');
    }
    /** @return object[] */
    public function recentEvents(string $provider='meta',int $limit=20):array{
        $limit=max(1,min($limit,100));
        return $this->rows("SELECT id,event_type,delivery_state,outcome_code,failure_code,occurred_at,received_at,replay_count FROM {$this->p}telnyx_events WHERE provider=%s ORDER BY id DESC LIMIT {$limit}",$provider);
    }
    public function eventOutcomeCounts(string $provider='meta'):array{
        $rows=$this->rows("SELECT outcome_code,COUNT(*) AS total FROM {$this->p}telnyx_events WHERE provider=%s GROUP BY outcome_code",$provider);
        $out=array();foreach($rows as $row)$out[(string)$row->outcome_code]=(int)$row->total;return $out;
    }

    private function rows(string $sql,...$args):array{global $wpdb;return $wpdb->get_results($wpdb->prepare($sql,...$args))?:array();}
    private function one(string $sql,...$args):?object{global $wpdb;return $wpdb->get_row($wpdb->prepare($sql,...$args));}
    private function insert(string $table,array $data):int{
        global $wpdb;
        $old=$wpdb->suppress_errors(true);$ok=$wpdb->insert($this->p.$table,$data);$error=$wpdb->last_error;$wpdb->suppress_errors($old);
        if($ok===false)throw new \RuntimeException('Notification provider persistence failed: '.$error);
        return (int)$wpdb->insert_id;
    }
    private function update(string $table,array $data,array $where):void{
        global $wpdb;
        $old=$wpdb->suppress_errors(true);$ok=$wpdb->update($this->p.$table,$data,$where);$error=$wpdb->last_error;$wpdb->suppress_errors($old);
        if($ok===false)throw new \RuntimeException('Notification provider persistence failed: '.$error);
    }
}
