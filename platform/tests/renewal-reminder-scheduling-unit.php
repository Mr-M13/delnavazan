<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics {
    final class WorkerHealthService { public static function heartbeat(string $hook):void {} }
}
namespace Delnavazan\Platform\Core\Application {
    final class OperationalNotificationReceipt {
        public static function claim(string $eventKey,int $sourceId,string $audience,string $channel):bool {
            $key=$eventKey.':'.$sourceId.':'.$audience.':'.$channel;
            if(!empty($GLOBALS['dzn_reminder_claim_denied'])) return false;
            if(isset($GLOBALS['dzn_reminder_claims'][$key])) return false;
            $GLOBALS['dzn_reminder_claims'][$key]=true; return true;
        }
    }
    final class PortalNotificationRecorder {
        public static function student(int $studentId,string $eventKey,string $sourceKind,int $sourceId,array $variables,?string $link=null):?int {
            $key=$eventKey.':'.$sourceKind.':'.$sourceId;
            if(isset($GLOBALS['dzn_reminder_portal'][$key])) return (int)$GLOBALS['dzn_reminder_portal'][$key];
            $id=count($GLOBALS['dzn_reminder_portal'])+1;
            $GLOBALS['dzn_reminder_portal'][$key]=$id;
            $GLOBALS['dzn_reminder_portal_rows'][]=array('id'=>$id,'event_key'=>$eventKey,'audience'=>'student','source_kind'=>$sourceKind,'source_id'=>$sourceId,'student_id'=>$studentId);
            return $id;
        }
    }
}
namespace Delnavazan\Platform\Integrations\Notifications {
    final class NotificationCatalogue {
        public static function normaliseLocale(string $locale):string { return str_starts_with($locale,'fa')?'fa-IR':'en'; }
    }
}
namespace {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
    $GLOBALS['dzn_reminder_portal'] = array();
    $GLOBALS['dzn_reminder_portal_rows'] = array();
    $GLOBALS['dzn_reminder_claims'] = array();
    $GLOBALS['dzn_reminder_emails'] = array();
    $GLOBALS['dzn_reminder_scheduled'] = array();
    $GLOBALS['dzn_reminder_schedule_calls'] = array();
    function wp_mail($to,$subject,$body,$headers=array()){ $GLOBALS['dzn_reminder_emails'][]=array('to'=>$to,'subject'=>$subject,'body'=>$body); return true; }
    function home_url(string $path=''):string{ return 'https://example.invalid'.$path; }
    function add_query_arg(string $key,$value,string $url):string{ return $url.'?'.$key.'='.rawurlencode((string)$value); }
    function add_action(...$args):void {}
    function do_action(...$args):void {}
    function wp_get_environment_type():string { return 'production'; }
    function apply_filters(string $hook,$value,...$args){ return $GLOBALS['dzn_reminder_filters'][$hook] ?? $value; }
    function is_email(string $email):bool { return filter_var($email,FILTER_VALIDATE_EMAIL)!==false; }
    function wp_next_scheduled(string $hook,$args=array()){ return $GLOBALS['dzn_reminder_scheduled'][$hook] ?? false; }
    function wp_schedule_event($timestamp,string $recurrence,string $hook,$args=array()):bool { $GLOBALS['dzn_reminder_schedule_calls'][]=$hook; $GLOBALS['dzn_reminder_scheduled'][$hook]=$timestamp; return true; }
    function get_option($key,$default=false){ return $GLOBALS['dzn_options'][$key] ?? $default; }
    function update_option($key,$value,$autoload=null):bool { $GLOBALS['dzn_options'][$key]=$value; return true; }
    require_once dirname(__DIR__) . '/src/Core/Support/CalendarPreference.php';

    final class FakeRenewalReminderWpdb {
       public string $prefix='wp_';
       public array $rows=array();
       public array $lastSql=array();
       public function prepare(string $sql,...$args):string { $i=0; return preg_replace_callback('/%[sd]/', function($m) use($args,&$i){$v=$args[$i++]??'';return $m[0]==='%d'?(string)(int)$v:"'".addslashes((string)$v)."'";},$sql); }
       public function get_results(string $sql):array { $this->lastSql[]=$sql; return $this->rows; }
       public function get_var(string $sql) {
          if (str_contains($sql,'wp_dzn_portal_notifications')) {
             if (preg_match("/event_key='([^']+)'/",$sql,$m) && preg_match('/source_id=(\d+)/',$sql,$source)) {
                foreach($GLOBALS['dzn_reminder_portal_rows'] as $row) if($row['event_key']===$m[1] && $row['audience']==='student' && $row['source_kind']==='renewal_reminder' && (int)$row['source_id']===(int)$source[1]) return (string)$row['id'];
             }
             return null;
          }
          return null;
       }
    }
    require_once dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionPolicy.php';
    require_once dirname(__DIR__) . '/src/Core/Application/EmergencySuspensionService.php';
    require_once dirname(__DIR__) . '/src/Integrations/RenewalReminderWorker.php';
    use Delnavazan\Platform\Integrations\RenewalReminderWorker;
    $assert = static function(string $name,bool $ok):void{ if(!$ok) throw new RuntimeException('Renewal reminder scheduling unit failed: '.$name); };
    $GLOBALS['wpdb']=new FakeRenewalReminderWpdb();
    $termEnd=gmdate('Y-m-d 12:00:00', time()+14*86400);
    $row=(object)array('term_id'=>70,'student_id'=>8,'display_name'=>'Sara','email'=>'student@example.invalid','locale'=>'fa-IR','calendar_preference'=>'auto','timezone'=>'UTC','student_phone'=>'','student_whatsapp'=>'','student_country_code'=>'IR','course_name_fa'=>'تار','course_name_en'=>'Tar','term_end_utc'=>$termEnd);
    $GLOBALS['wpdb']->rows=array($row);
    RenewalReminderWorker::ensureScheduled();
    $assert('scheduler creates one reminder hook when absent', $GLOBALS['dzn_reminder_schedule_calls']===array(RenewalReminderWorker::HOOK));
    RenewalReminderWorker::ensureScheduled();
    $assert('existing scheduled reminder hook is not duplicated', $GLOBALS['dzn_reminder_schedule_calls']===array(RenewalReminderWorker::HOOK));
    $first=RenewalReminderWorker::run();
    $assert('SQL derives fallback term end from occupied lesson end, not instructional end', $GLOBALS['wpdb']->lastSql!==array() && str_contains($GLOBALS['wpdb']->lastSql[0],'COALESCE(term.ends_at') && str_contains($GLOBALS['wpdb']->lastSql[0],'MAX(version.occupied_ends_at_utc)') && !str_contains($GLOBALS['wpdb']->lastSql[0],'MAX(version.ends_at_utc)'));
    $assert('first run sends one reminder', $first['examined']===1 && $first['sent']===1 && count($GLOBALS['dzn_reminder_emails'])===1 && count($GLOBALS['dzn_reminder_portal_rows'])===1 && $GLOBALS['dzn_reminder_portal_rows'][0]['event_key']==='renewal.reminder_14d.student');
    $second=RenewalReminderWorker::run();
    $assert('repeat run does not duplicate an existing reminder', $second['examined']===1 && $second['sent']===0 && $second['skipped']===1 && count($GLOBALS['dzn_reminder_emails'])===1 && count($GLOBALS['dzn_reminder_portal_rows'])===1);
    $GLOBALS['dzn_reminder_portal_rows'][]=array('id'=>99,'event_key'=>'renewal.reminder_7d.student','audience'=>'student','source_kind'=>'renewal_reminder','source_id'=>70,'student_id'=>8);
    $GLOBALS['wpdb']->rows=array((object)array_merge((array)$row,array('term_end_utc'=>gmdate('Y-m-d 12:00:00',time()+7*86400))));
    $third=RenewalReminderWorker::run();
    $assert('existing recorded 7d reminder prevents duplicate email after term-end shift', $third['examined']===1 && $third['sent']===0 && $third['skipped']===1 && count($GLOBALS['dzn_reminder_emails'])===1 && count(array_filter($GLOBALS['dzn_reminder_portal_rows'],fn($r)=>$r['event_key']==='renewal.reminder_7d.student' && $r['source_id']===70))===1);
    $GLOBALS['wpdb']->rows=array((object)array_merge((array)$row,array('term_id'=>71,'student_id'=>9,'email'=>'student2@example.invalid','term_end_utc'=>gmdate('Y-m-d 12:00:00',time()+7*86400))));
    $fourth=RenewalReminderWorker::run();
    $assert('existing reminder for one Term does not suppress the same interval for another Term', $fourth['examined']===1 && $fourth['sent']===1 && $fourth['skipped']===0 && count($GLOBALS['dzn_reminder_emails'])===2 && count($GLOBALS['dzn_reminder_portal_rows'])===3 && count(array_filter($GLOBALS['dzn_reminder_portal_rows'],fn($r)=>$r['event_key']==='renewal.reminder_7d.student' && (int)$r['source_id']===71))===1);
    echo "renewal reminder scheduling unit passed\n";
}
