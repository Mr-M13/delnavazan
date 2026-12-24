<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Support\Identifier;

/**
 * Durable consent processing worker.
 *
 * Jobs are claimed under a row lock, attempted with bounded retries and leased so a crashed worker
 * cannot hold work forever. Dataset exclusion is idempotent. A recording disposition is truthful:
 * this build creates no capture asset, so completion records `no_capture_assets` rather than
 * pretending media was deleted.
 */
final class ConsentLifecycleWorker {
    public const CRON_HOOK='dzn_consent_processing';
    private MlDatasetEligibilityService $datasets;

    public function __construct(?MlDatasetEligibilityService $datasets=null){$this->datasets=$datasets??new MlDatasetEligibilityService();}

    /** Durable scheduler registration; processing is idempotent and safe with capture disabled. */
    public static function register():void{
        add_action(self::CRON_HOOK,static function():void{
            try{(new self())->run(20);}catch(\Throwable $error){do_action('dzn_consent_processing_failed',$error->getMessage());}
        });
        add_action('init',static function():void{
            if(function_exists('wp_next_scheduled')&&!wp_next_scheduled(self::CRON_HOOK))wp_schedule_event(time()+300,'hourly',self::CRON_HOOK);
        });
    }

    public function run(int $limit=20):array{
        return $this->withTransactionSession(function() use($limit):array{
            $out=array('processed'=>0,'completed'=>0,'failed'=>0,'retried'=>0,'lease_lost'=>0);
            for($i=0;$i<$limit;$i++){
                $claimed=$this->claim();
                if($claimed===null)break;
                $out['processed']++;
                $outcome=$this->processClaimed($claimed['job'],$claimed['token']);
                if($outcome==='completed')$out['completed']++;
                elseif($outcome==='retried')$out['retried']++;
                elseif($outcome==='failed')$out['failed']++;
                else$out['lease_lost']++;
            }
            return $out;
        });
    }

    /**
     * Run one bounded worker pass on a dedicated database session whose wordpress reconnect/replay
     * path is disabled. A dropped connection therefore fails closed instead of silently reconnecting
     * and autocommitting a retried statement outside the transaction that verified the lease.
     *
     * Driver-conditional boundary (documented residual): the dedicated reconnect-disabled session
     * is created only when the WordPress database handle is a mysqli instance. Other drivers (or
     * fake wpdb unit doubles) run on the caller's shared session. Production WordPress uses mysqli;
     * non-mysqli runtime compatibility remains unverified and tracked as an ORP-C3 advisory, not
     * evidence that the reconnect-disabled transaction boundary was exercised on another driver.
     */
    private function withTransactionSession(callable $work):mixed{
        global $wpdb;
        if(!class_exists('wpdb')||!($wpdb instanceof \wpdb)||!isset($wpdb->dbh)||!($wpdb->dbh instanceof \mysqli)){
            return $work();
        }
        $source=$wpdb;
        $session=new class($source) extends \wpdb {
            public function __construct($source){
                $this->charset=(string)$source->charset;
                $this->collate=(string)$source->collate;
                $this->prefix=(string)$source->prefix;
                $this->base_prefix=(string)($source->base_prefix??$source->prefix);
                parent::__construct((string)$source->dbuser,(string)$source->dbpassword,(string)$source->dbname,(string)$source->dbhost);
            }
            public function check_connection($allow_bail=true){return false;}
        };
        if(!isset($session->dbh)||!($session->dbh instanceof \mysqli)){
            throw new \RuntimeException('consent_processing_job_persistence_failed');
        }
        $previous=$GLOBALS['wpdb']??null;
        $GLOBALS['wpdb']=$session;
        try{return $work();}
        finally{
            if($previous!==null)$GLOBALS['wpdb']=$previous;else unset($GLOBALS['wpdb']);
            if(isset($session->dbh)&&$session->dbh instanceof \mysqli)@mysqli_close($session->dbh);
            $session->dbh=null;
        }
    }

    /**
     * Execute one claimed job under the same transaction as its completion transition and event.
     * The claimed job row is locked and lease-verified before any effect runs; persistence failures
     * propagate instead of being converted into an execution failure. An execution failure rolls the
     * work effects back first, then records its bounded retry/terminal outcome through fail().
     */
    private function processClaimed(object $job,string $leaseToken):string{
        $this->begin();
        $workError=null;$locked=null;$result=null;
        try{
            $locked=$this->lockLease((int)$job->id,$leaseToken);
            if($locked===null){$this->rollback();return 'lease_lost';}
            try{
                $result=$this->execute($locked);
            }catch(\Throwable $error){
                $this->rollback();
                $workError=$error;
            }
            if($workError===null){
                if(!$this->completeLocked((int)$locked->id,$locked,(array)$result,$leaseToken)){$this->rollback();return 'lease_lost';}
                $this->commit();
                return 'completed';
            }
        }catch(\Throwable $error){$this->rollback();throw $error;}
        $retry=$this->fail($locked,$workError,$leaseToken);
        if($retry===null)return 'lease_lost';
        return $retry?'retried':'failed';
    }

    /** Lock the claimed row and verify ownership before any durable work effect executes. */
    private function lockLease(int $jobId,string $leaseToken):?object{
        global $wpdb;$p=$wpdb->prefix.'dzn_';
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}consent_processing_jobs WHERE id=%d LIMIT 1 FOR UPDATE",$jobId));
        if($row===false||$this->dbError())throw new \RuntimeException('consent_processing_job_persistence_failed');
        if(!$row||(string)$row->state!=='running')return null;
        if(!hash_equals((string)($row->lease_token_digest??''),hash('sha256',$leaseToken)))return null;
        return $row;
    }

    /** Authorised administrator retry of a failed job. Never fabricates consent or eligibility. */
    public function retry(int $jobId,int $actor):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $updated=$wpdb->query($wpdb->prepare("UPDATE {$p}consent_processing_jobs SET state='pending',available_at=%s,last_error_code=NULL,lease_token_digest=NULL,leased_at=NULL,lease_expires_at=NULL,updated_at=%s,updated_by=%d WHERE id=%d AND state='failed'",$now,$now,$actor,$jobId));
        if($updated===false)throw new \RuntimeException('consent_processing_retry_failed');
        return $updated===1;
    }

    /** @return array{job:object,token:string}|null */
    private function claim():?array{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');$leaseExpires=gmdate('Y-m-d H:i:s',time()+900);
        // Reclaim expired running leases as well as due pending jobs. An expired job that already
        // reached max_attempts is closed as failed rather than reclaimed forever.
        for($scan=0;$scan<50;$scan++){
            $this->begin();
            try{
                $job=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}consent_processing_jobs WHERE (state='pending' AND available_at<=%s) OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s) ORDER BY id ASC LIMIT 1 FOR UPDATE",$now,$now));
                if($job===false||$this->dbError())throw new \RuntimeException('consent_processing_job_persistence_failed');
                if(!$job){$this->commit();return null;}
                $attempts=(int)$job->attempts;$max=max(1,(int)$job->max_attempts);
                $expired=(string)$job->state==='running'&&(string)$job->lease_expires_at!==''&&strcmp((string)$job->lease_expires_at,$now)<=0;
                if($expired&&$attempts>=$max){
                    $failed=$wpdb->update($p.'consent_processing_jobs',array('state'=>'failed','available_at'=>$now,'last_error_code'=>'lease_expired_attempts_exhausted','lease_token_digest'=>null,'leased_at'=>null,'lease_expires_at'=>null,'updated_at'=>$now),array('id'=>(int)$job->id,'state'=>'running','attempts'=>$attempts));
                    if($failed===false)throw new \RuntimeException('consent_processing_job_persistence_failed');
                    if($failed!==1){$this->rollback();return null;}
                    $this->event((int)$job->id,$job,'failed','lease_expired_attempts_exhausted');
                    $this->commit();
                    continue;
                }
                $token=Identifier::uid();$digest=hash('sha256',$token);
                $updated=$wpdb->update($p.'consent_processing_jobs',array('state'=>'running','attempts'=>$attempts+1,'lease_token_digest'=>$digest,'leased_at'=>$now,'lease_expires_at'=>$leaseExpires,'updated_at'=>$now),array('id'=>(int)$job->id,'state'=>(string)$job->state,'attempts'=>$attempts));
                if($updated===false)throw new \RuntimeException('consent_processing_job_persistence_failed');
                if($updated!==1){$this->rollback();return null;}
                $this->commit();
                $job->state='running';$job->attempts=$attempts+1;$job->lease_token_digest=$digest;$job->leased_at=$now;$job->lease_expires_at=$leaseExpires;
                return array('job'=>$job,'token'=>$token);
            }catch(\Throwable $error){$this->rollback();throw $error;}
        }
        return null;
    }

    private function execute(object $job):array{
        $type=(string)$job->job_type;
        if($type==='dataset_exclusion'){
            $reason=(string)$job->purpose_code===(string)ConsentPurposeRegistry::TEACHER_RESEARCH||(string)$job->purpose_code===(string)ConsentPurposeRegistry::STUDENT_RESEARCH?'research_consent_withdrawn':'consent_withdrawn';
            $this->datasets->markExcluded((int)$job->source_id,$reason,(int)$job->created_by);
            return array('result'=>'excluded','reason'=>$reason);
        }
        if($type==='policy_reevaluation'){
            $result=$this->datasets->reEvaluateItem((int)$job->source_id,(int)$job->created_by);
            return array('result'=>$result['eligible']?'eligible':'quarantined','reason'=>$result['reason']);
        }
        if($type==='recording_disposition'){
            // Lesson-scoped withdrawal jobs are durable retries for the consent withdrawal listener.
            // Execute inside the worker's leased transaction so job completion, recording
            // quarantine/deletion state, events and provider commands remain atomic and fenced.
            if((string)($job->source_kind??'')==='lesson'&&(int)($job->source_id??0)>0){
                $result=(new \Delnavazan\Platform\Core\Application\Recording\RecordingControlPlane())
                    ->withdrawForLessonWithinTransaction((int)$job->source_id,max(0,(int)($job->created_by??0)),'recording_consent_withdrawn');
                if(!empty($result['recordings']))return array('result'=>'recording_disposition_applied','reason'=>'consent_withdrawn');
            }
            // No captured asset exists for this job (or the legacy non-lesson source kind). The
            // truthful result is that there is no capture asset to dispose of.
            return array('result'=>'no_capture_assets','reason'=>'provider_disabled');
        }
        throw new \RuntimeException('consent_processing_job_type_unknown');
    }

    /** Locked completion: caller owns the transaction and has already locked/verified the lease row. */
    private function completeLocked(int $jobId,object $job,array $result,string $leaseToken):bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $updated=$wpdb->update($p.'consent_processing_jobs',array('state'=>'completed','result_code'=>substr((string)$result['result'],0,64),'last_error_code'=>null,'completed_at'=>$now,'lease_token_digest'=>null,'leased_at'=>null,'lease_expires_at'=>null,'updated_at'=>$now),array('id'=>$jobId,'state'=>'running','lease_token_digest'=>hash('sha256',$leaseToken)));
        if($updated===false)throw new \RuntimeException('consent_processing_job_persistence_failed');
        if($updated!==1)return false;
        $this->event($jobId,$job,'completed',(string)$result['reason']);
        return true;
    }

    /** Fenced completion wrapper retained for direct callers/tests; owns its transaction. */
    private function complete(int $jobId,array $result,string $leaseToken):bool{
        $this->begin();
        try{
            $locked=$this->lockLease($jobId,$leaseToken);
            if($locked===null){$this->rollback();return false;}
            if(!$this->completeLocked($jobId,$locked,$result,$leaseToken)){$this->rollback();return false;}
            $this->commit();
            return true;
        }catch(\Throwable $error){$this->rollback();throw $error;}
    }

    /** Fenced failure: stale workers cannot overwrite a newer attempt or emit a stale event. */
    private function fail(object $job,\Throwable $error,string $leaseToken):?bool{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $code=$this->code($error->getMessage());
        $attempts=(int)$job->attempts;$max=max(1,(int)$job->max_attempts);
        $retry=$attempts<$max;
        $state=$retry?'pending':'failed';
        $available=$retry?gmdate('Y-m-d H:i:s',time()+min(3600,60*(2**max(0,$attempts-1)))):$now;
        $this->begin();
        try{
            $updated=$wpdb->update($p.'consent_processing_jobs',array('state'=>$state,'available_at'=>$available,'last_error_code'=>$code,'lease_token_digest'=>null,'leased_at'=>null,'lease_expires_at'=>null,'updated_at'=>$now),array('id'=>(int)$job->id,'state'=>'running','lease_token_digest'=>hash('sha256',$leaseToken)));
            if($updated===false)throw new \RuntimeException('consent_processing_job_persistence_failed');
            if($updated!==1){$this->rollback();return null;}
            $this->event((int)$job->id,$job,$retry?'retry_scheduled':'failed',$code);
            $this->commit();
            return $retry;
        }catch(\Throwable $error){$this->rollback();throw $error;}
    }

    private function begin():void{global $wpdb;if($wpdb->query('START TRANSACTION')===false)throw new \RuntimeException('consent_processing_job_persistence_failed');}
    private function commit():void{global $wpdb;if($wpdb->query('COMMIT')===false)throw new \RuntimeException('consent_processing_job_persistence_failed');}
    private function rollback():void{global $wpdb;$wpdb->query('ROLLBACK');}
    private function dbError():bool{global $wpdb;return isset($wpdb->last_error)&&(string)$wpdb->last_error!=='';}

    private function event(int $jobId,?object $job,string $eventType,string $reason):void{
        global $wpdb;$p=$wpdb->prefix.'dzn_';$now=gmdate('Y-m-d H:i:s');
        $inserted=$wpdb->insert($p.'consent_processing_events',array('uid'=>Identifier::uid(),'job_id'=>$jobId,'dataset_item_id'=>(string)($job->source_kind??'')==='dataset_item'?(int)$job->source_id:null,'subject_type'=>(string)($job->subject_type??'system'),'subject_id'=>(int)($job->subject_id??0),'purpose_code'=>(string)($job->purpose_code??''),'event_type'=>$eventType,'reason_code'=>$this->code($reason),'evidence_digest'=>hash('sha256',$eventType.'|'.$reason.'|'.$jobId),'occurred_at'=>$now,'created_at'=>$now,'created_by'=>max(0,(int)($job->created_by??0))));
        if($inserted===false)throw new \RuntimeException('consent_processing_job_persistence_failed');
    }

    private function code(string $value):string{$value=sanitize_key($value);return $value!==''?substr($value,0,64):'consent_processing_failed';}
}
