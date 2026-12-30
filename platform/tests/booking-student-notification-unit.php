<?php
namespace Delnavazan\Platform\Core\Application {
    final class ProviderReferenceVault { public function open(string $kind,int $mappingId,object|array $row): array { return array(); } }
    final class IntegrationSettingsService { public function verified(string $provider): bool { return true; } }
    final class NotificationSuppressionGuard { public function suppressed(string $audience,int $id,string $event): bool { return false; } }
    final class SmsProviderRoutingPolicy { public static string $provider='sms_ir'; public static function select(string $e164): string { return self::$provider; } }
    final class PortalNotificationRecorder {
        public static array $calls=array();
        public static function student(int $id,string $event,string $kind,int $source,array $variables=array(),?string $link=null):?int{self::$calls[]=compact('id','event','kind','source','variables','link')+array('audience'=>'student');return 1;}
        public static function teacher(int $id,string $event,string $kind,int $source,array $variables=array(),?string $link=null):?int{self::$calls[]=compact('id','event','kind','source','variables','link')+array('audience'=>'teacher');return 1;}
    }
}
namespace Delnavazan\Platform\Integrations {
    final class SmsIrAdapter {
        public static array $result=array('acknowledged'=>true);
        public static array $calls=array();
        public function __construct(object $settings=null) {}
        public function sendBookingNotification(string $to,int $notificationId,string $text,string $eventKey='',array $variables=array()):array{
            self::$calls[]=compact('to','notificationId','eventKey');
            return self::$result;
        }
    }
    final class BookingNotificationMobileDispatcher {
        public static array $calls=array();
        public static array $result=array('state'=>'accepted','channel'=>'whatsapp');
        public static bool $throw=false;
        public function dispatch(object $row,string $eventKey,array $variables):array{
            self::$calls[]=array('notification_id'=>(int)$row->id,'event_key'=>$eventKey,'variables'=>$variables);
            if(self::$throw)throw new \RuntimeException('mobile transport exception');
            return self::$result;
        }
    }
}
namespace Delnavazan\Platform\Core\Infrastructure\Repository {
    final class BookingTeacherResponseRepository {
        public object $row;
        public function __construct(string $state='queued',int $attempts=0) {
            $this->row=(object)array(
                'id'=>81,'uid'=>'01ARZ3NDEKTSV4RRFFQ69G5FAX','delivery_id'=>41,'confirmation_id'=>null,
                'notification_kind'=>'confirmed','state'=>$state,'attempt_count'=>$attempts,'next_attempt_at'=>null,
                'lease_token_digest'=>$state==='sending'?hash('sha256','old-lease'):null,
                'lease_expires_at'=>$state==='sending'?gmdate('Y-m-d H:i:s',time()-60):null,
                'last_error_code'=>null,'handed_off_at'=>null,'updated_at'=>gmdate('Y-m-d H:i:s'),
                'delivery_state'=>'confirmed','lifecycle_status'=>'closed','resolution_state'=>'teacher_confirmed','confirmation_state'=>'confirmed',
                'email'=>'student@example.test','student_email'=>'student@example.test','student_id'=>55,'full_name'=>'Student','teacher_name'=>'Teacher','course_name'=>'Course',
                'confirmation_record_id'=>44,'student_timezone'=>'Australia/Brisbane','schedule_timezone'=>'Australia/Brisbane',
                'starts_at_utc'=>'2026-11-10 13:30:00','ends_at_utc'=>'2026-11-10 14:30:00',
            );
        }
        public function begin(): void {}
        public function commit(): void {}
        public function rollback(): void {}
        public function notificationPayload(int $id,bool $lock=false): ?object { return in_array($id,array(81,82),true)?$this->row:null; }
        public function updateNotification(int $id,string $from,array $data,?string $leaseTokenDigest=null): void {
            if(!in_array($id,array(81,82),true)||(string)$this->row->state!==$from)throw new \RuntimeException('state mismatch');
            if($leaseTokenDigest!==null&&!hash_equals($leaseTokenDigest,(string)$this->row->lease_token_digest))throw new \RuntimeException('lease mismatch');
            foreach($data as $key=>$value)$this->row->{$key}=$value;
        }
        public function projectionSecret(int $confirmationId): ?object { return null; }
    }
    final class BookingAllocationRepository {
        public object $row;
        public function __construct(string $state='queued') {
            $this->row=(object)array(
                'id'=>91,'state'=>$state,'attempt_count'=>0,'offer_state'=>'pending','active_slot'=>1,
                'deadline_at'=>gmdate('Y-m-d H:i:s',time()+3600),'lifecycle_status'=>'submitted','resolution_state'=>'unresolved','privacy_erased_at'=>null,
                'teacher_timezone'=>'UTC','starts_at_utc'=>gmdate('Y-m-d H:i:s',time()+7200),'teacher_id'=>12,'offer_id'=>77,'wordpress_user_id'=>31,
                'teacher_name'=>'Teacher','course_name'=>'Course','full_name'=>'Student','teacher_phone'=>'+989121234567','teacher_country_code'=>'IR',
            );
        }
        public function begin(): void {}
        public function commit(): void {}
        public function rollback(): void {}
        public function dueNotifications(string $now): array { return array(); }
        public function notification(int $id,bool $lock=false): ?object { return $id===91?$this->row:null; }
        public function updateNotification(int $id,string $from,array $data): void {
            if($id!==91||(string)$this->row->state!==$from)throw new \RuntimeException('allocation notification state mismatch');
            foreach($data as $key=>$value)$this->row->{$key}=$value;
        }
    }
}
namespace Delnavazan\Platform\Integrations\Notifications {
    final class NotificationTemplateLibrary {
        public static bool $emailEnabled = true;
        public function eventChannelEnabled(string $eventKey, string $channel): bool {
            return $channel !== 'email' || self::$emailEnabled;
        }
    }
    final class NotificationChannelPolicy {
        public static bool $smsEnabled = true;
        public static function allows(string $eventKey, string $channel): bool { return $channel !== 'sms' || self::$smsEnabled; }
    }
    final class PhoneNumberNormalizer {
        public static function toE164(string $phone, string $country = 'IR'): string { return $phone; }
    }
    final class NotificationCopyResolver {
        public static function email(string $eventKey, string $locale, array $variables, array $fallback = array()): array { return $fallback; }
    }
    final class DelnavazanEmailRenderer {
        public static array $sent = array();
        public static function send(string $to, string $subject, string $body, array $options = array(), array $headers = array()): bool {
            self::$sent[] = compact('to', 'subject', 'body', 'options', 'headers');
            return wp_mail($to, $subject, $body, $headers);
        }
    }
}
namespace {
    $mailCalls=array();
    function is_email(string $email): bool { return filter_var($email,FILTER_VALIDATE_EMAIL)!==false; }
    function home_url(string $path=''): string { return 'https://academy.example'.$path; }
    function wp_parse_url(string $url,int $component=-1): mixed { return parse_url($url,$component); }
    function wp_mail(string $to,string $subject,string $body,array $headers=array()): bool { global $mailCalls;if(!empty($GLOBALS['mailThrows']))throw new \RuntimeException('mail transport failure');$mailCalls[]=compact('to','subject','body','headers');return $GLOBALS['mailAccepts']??true; }
    function get_userdata(int $id): object { return (object)array('ID'=>$id,'user_email'=>'teacher@example.test'); }
    function do_action(string $hook,...$args): void { if(!empty($GLOBALS['dzn_do_action_throws']))throw new \RuntimeException('failure listener exception'); }

    require_once dirname(__DIR__).'/src/Core/Support/BrandIdentity.php';
    require_once dirname(__DIR__).'/src/Core/Application/BookingNotificationRecipient.php';
    require_once dirname(__DIR__).'/src/Core/Application/BookingNotificationRelevance.php';
    require_once dirname(__DIR__).'/src/Core/Support/CalendarPreference.php';
    require_once dirname(__DIR__).'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
    require_once dirname(__DIR__).'/src/Integrations/Notifications/NotificationCatalogue.php';
    require_once dirname(__DIR__).'/src/Integrations/BookingStudentNotificationWorker.php';
    require_once dirname(__DIR__).'/src/Integrations/BookingAllocationNotificationWorker.php';
    $assert=static function(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);};
    $assert(\Delnavazan\Platform\Core\Support\CalendarPreference::resolve('auto')==='gregorian'&&\Delnavazan\Platform\Core\Support\CalendarPreference::resolve('')==='gregorian'&&\Delnavazan\Platform\Core\Support\CalendarPreference::resolve('fa_IR')==='gregorian'&&\Delnavazan\Platform\Core\Support\CalendarPreference::resolve('persian')==='persian','Only an explicit Persian preference may select the Jalali calendar.');

    $repository=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $result=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$repository);
    $assert($result['state']==='handed_off'&&$result['transport_accepted']===true&&$result['recipient_delivery_confirmed']===false,'wp_mail success must record transport handoff without claiming recipient delivery.');
    $assert($repository->row->handed_off_at!==null&&$repository->row->lease_token_digest===null,'A completed handoff must clear its lease and retain explicit handoff evidence.');
    $assert($repository->row->last_error_code==='handed_off_verified','A successful WhatsApp hand-off must record positive verified handoff evidence.');
    $messageIds=array_values(array_filter($mailCalls[0]['headers'],static fn(string $header):bool=>str_starts_with($header,'Message-ID:')));
    $assert(count($messageIds)===1&&str_contains($messageIds[0],strtolower((string)$repository->row->uid)),'Each retry must carry a stable notification Message-ID.');
    $mobile=\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls;
    $assert(count($mobile)===1&&$mobile[0]['notification_id']===81&&$mobile[0]['event_key']==='booking.confirmed.student','Every booking notification must reach the mobile dispatcher with its event key.');
    $studentPortal=\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$calls;
    $assert(count($studentPortal)===1&&$studentPortal[0]['audience']==='student'&&$studentPortal[0]['event']==='booking.confirmed.student'&&$studentPortal[0]['id']===55,'A resolved student must receive a portal notification for a booking update.');

    // The email switch is channel authority for email only. A mobile hand-off that the provider
    // accepted is its own transport acceptance and must never become a cancellation.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=false;
    $disabledEmail=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls=array();
    $disabledResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$disabledEmail);
    $assert($disabledResult['state']==='handed_off'&&$disabledResult['transport_accepted']===true,'A suppressed email must not cancel an accepted mobile hand-off.');
    $assert($disabledEmail->row->last_error_code==='handed_off_verified'&&$disabledEmail->row->handed_off_at!==null,'An accepted mobile hand-off must keep explicit positive hand-off evidence.');
    $assert(count($mailCalls)===1&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===1,'Disabling booking email must not suppress independent mobile and portal channels.');

    // Suppression with no accepted transport is the genuine no-delivery outcome.
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'skipped','reason'=>'channel_disabled');
    $suppressedOnly=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $suppressedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$suppressedOnly);
    $assert($suppressedResult['state']==='cancelled'&&$suppressedOnly->row->last_error_code==='email_disabled_by_administrator','A suppressed email with no accepted mobile transport must remain cancelled.');
    $assert(count($mailCalls)===1,'A suppressed notification must not reach the mailer.');

    // A legacy retry without per-channel proof that email was unaccepted must be preserved for
    // ambiguity review, never replayed (for example after a false mail plus skipped mobile).
    $legacySkipped=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('retryable',1);
    $legacySkipped->row->last_error_code='mobile_no_enabled_mobile_channel';
    $legacySkipped->row->next_attempt_at=null;
    $legacySkippedMailBefore=count($mailCalls);$legacySkippedMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $legacySkippedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$legacySkipped);
    $assert($legacySkippedResult['state']==='failed'&&str_starts_with((string)$legacySkipped->row->last_error_code,'handoff_outcome_unknown')&&str_contains((string)$legacySkipped->row->last_error_code,'no_enabled_mobile_channel')&&$legacySkipped->row->next_attempt_at===null,'A legacy retry with only a generic mobile-skipped diagnostic must block for ambiguity review.');
    $assert(count($mailCalls)===$legacySkippedMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$legacySkippedMobileBefore,'A legacy ambiguous Student retry must produce zero transport calls.');
    $assert((int)$legacySkipped->row->attempt_count===1,'A legacy ambiguous Student retry must preserve recorded attempts.');

    // A queued notification with explicit positive pre-send evidence that is retried after the
    // switch was turned off must not reach the mailer, and the switch must not touch the booking record.
    $retried=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('retryable',1);
    $retried->row->last_error_code='pre_send_retryable_skipped_not_attempted';
    $retried->row->next_attempt_at=null;
    $retriedBefore=clone $retried->row;
    $retriedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$retried);
    $assert($retriedResult['state']==='cancelled'&&$retried->row->last_error_code==='email_disabled_by_administrator','A retrying notification must respect the current email switch.');
    $assert(count($mailCalls)===1,'A retrying notification must not reach the mailer while email is disabled.');
    $assert($retried->row->delivery_state===$retriedBefore->delivery_state&&$retried->row->lifecycle_status===$retriedBefore->lifecycle_status&&$retried->row->resolution_state===$retriedBefore->resolution_state,'Suppression must not alter the booking delivery, lifecycle or resolution state.');

    // Governed SMS-114 recovery requeue marker remains retryable.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    $GLOBALS['mailAccepts']=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');
    $oldMarker=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('retryable',1);
    $oldMarker->row->notification_kind='term_payment_teacher';
    $oldMarker->row->last_error_code='requeued_after_sms_114_fix';
    $oldMarker->row->next_attempt_at=null;
    $oldMarkerMailBefore=count($mailCalls);$oldMarkerMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $oldMarkerResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$oldMarker);
    $assert($oldMarkerResult['state']==='failed'&&str_starts_with((string)$oldMarker->row->last_error_code,'handoff_outcome_unknown')&&str_contains((string)$oldMarker->row->last_error_code,'requeued_after_sms_114_fix'),'An old SMS-114 marker without verified provenance must block for review while preserving the marker diagnostic.');
    $assert(count($mailCalls)===$oldMarkerMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$oldMarkerMobileBefore&&(int)$oldMarker->row->attempt_count===1,'An old SMS-114 marker row must not reach transport or erase attempts.');

    $smsRecovered=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('retryable',3);
    $smsRecovered->row->notification_kind='term_payment_teacher';
    $smsRecovered->row->last_error_code='requeued_after_verified_sms_114_refusal';
    $smsRecovered->row->next_attempt_at=null;
    $smsRecoveredResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$smsRecovered);
    $assert($smsRecoveredResult['state']==='handed_off'&&$smsRecovered->row->handed_off_at!==null,'A governed SMS-114 recovery requeue must remain retryable.');
    $GLOBALS['mailAccepts']=true;

    $reclaimed=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('sending',1);
    $reclaimedMailBefore=count($mailCalls);
    $reclaimedMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $reclaimedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$reclaimed);
    $assert($reclaimedResult['state']==='failed'&&$reclaimed->row->last_error_code==='handoff_outcome_unknown'&&$reclaimed->row->next_attempt_at===null&&$reclaimed->row->lease_token_digest===null,'An expired sending lease must be blocked as an unknown hand-off instead of retried.');
    $assert(count($mailCalls)===$reclaimedMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$reclaimedMobileBefore,'An unknown hand-off must not reach either transport while blocked for review.');
    $assert((int)$reclaimed->row->attempt_count===1&&$reclaimed->row->delivery_state==='confirmed'&&$reclaimed->row->lifecycle_status==='closed'&&$reclaimed->row->resolution_state==='teacher_confirmed','Blocking an unknown hand-off must preserve attempts and the booking record.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$reclaimed);throw new \RuntimeException('A blocked unknown hand-off was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count($mailCalls)===$reclaimedMailBefore,'A blocked unknown hand-off must remain non-dispatchable.');

    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$repository);throw new \RuntimeException('A completed handoff was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count($mailCalls)===1,'A completed handoff must be idempotent.');

    $stale=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('sending',1);
    $staleMailBefore=count($mailCalls);$staleMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $recovered=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$stale);
    $assert($recovered['state']==='failed'&&$stale->row->last_error_code==='handoff_outcome_unknown'&&(int)$stale->row->attempt_count===1,'An expired sending lease must not be reclaimed and resent.');
    $assert(count($mailCalls)===$staleMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$staleMobileBefore,'An unknown hand-off must produce zero duplicate transport calls.');

    $smsStale=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('sending',1);
    $smsStale->row->notification_kind='term_payment_teacher';
    $smsStaleMailBefore=count($mailCalls);$smsStaleMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $smsStaleResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$smsStale);
    $assert($smsStaleResult['state']==='failed'&&$smsStale->row->last_error_code==='handoff_outcome_unknown'&&(int)$smsStale->row->attempt_count===1,'A stale SMS-only term-payment notice must block instead of blindly resending SMS.');
    $assert(count($mailCalls)===$smsStaleMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$smsStaleMobileBefore,'A stale SMS-only row must reach neither mail nor mobile transport.');

    // A changed invalid email must not overwrite the evidence of a prior unknown hand-off.
    $staleInvalid=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('sending',1);
    $staleInvalid->row->student_account_email='not-an-email';
    $staleInvalidMailBefore=count($mailCalls);$staleInvalidMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $staleInvalidResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$staleInvalid);
    $assert($staleInvalidResult['state']==='failed'&&$staleInvalid->row->last_error_code==='handoff_outcome_unknown'&&(int)$staleInvalid->row->attempt_count===1,'A stale unknown hand-off must keep its reason/attempts even when the email is now invalid.');
    $assert(count($mailCalls)===$staleInvalidMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$staleInvalidMobileBefore,'A stale row with invalid email must not call any transport.');

    // Legacy retryable rows written for an ambiguous mobile outcome must block before resend.
    $legacyAmbiguous=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('retryable',1);
    $legacyAmbiguous->row->last_error_code='mobile_retryable_whatsapp';
    $legacyMailBefore=count($mailCalls);$legacyMobileBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $legacyResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$legacyAmbiguous);
    $assert($legacyResult['state']==='failed'&&$legacyAmbiguous->row->last_error_code==='mobile_retryable_whatsapp'&&$legacyAmbiguous->row->next_attempt_at===null,'A legacy retryable ambiguous row must block while preserving its diagnostic code.');
    $assert(count($mailCalls)===$legacyMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$legacyMobileBefore,'A legacy ambiguous row must not reach any transport.');

    $exhausted=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository('sending',3);
    $exhaustedMailBefore=count($mailCalls);
    $failed=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$exhausted);
    $assert($failed['state']==='failed'&&$exhausted->row->last_error_code==='handoff_outcome_unknown'&&count($mailCalls)===$exhaustedMailBefore,'An ambiguous crashed handoff must stop at the bounded retry limit.');

    // Ambiguous mobile outcomes must fail closed for review, not retry or hide behind a
    // cancelled/disabled-email code; an accepted email keeps the unknown diagnostic visible.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    $GLOBALS['mailAccepts']=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'unknown','reason'=>'provider_outcome_unknown','channels'=>array('whatsapp'=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true)));
    $unknownMobile=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $unknownMobileCallsBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $unknownMobileResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unknownMobile);
    $assert($unknownMobileResult['state']==='handed_off'&&$unknownMobile->row->last_error_code==='mobile_unknown_whatsapp'&&$unknownMobile->row->next_attempt_at===null,'Accepted email plus ambiguous mobile must stay handed off with the unknown diagnostic.');
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unknownMobileCallsBefore+1,'Accepted email must attempt mobile once.');

    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=false;
    $unknownDisabledEmail=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $unknownDisabledCallsBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $unknownDisabledResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unknownDisabledEmail);
    $assert($unknownDisabledResult['state']==='failed'&&$unknownDisabledEmail->row->last_error_code==='mobile_unknown_whatsapp'&&$unknownDisabledEmail->row->next_attempt_at===null,'Ambiguous mobile with disabled email must block as failed, not cancel or retry.');
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unknownDisabledCallsBefore+1,'Ambiguous mobile with disabled email must attempt mobile once.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unknownDisabledEmail);throw new \RuntimeException('An unknown mobile hand-off was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unknownDisabledCallsBefore+1,'An unknown mobile hand-off must not be resent by a later worker pass.');

    // A dispatcher result carrying no channel ambiguity flag is still normalized to the same
    // recognized ambiguous diagnostic and blocked for review.
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'unknown','reason'=>'provider_outcome_unknown','channels'=>array('whatsapp'=>array('acknowledged'=>false)));
    $unflaggedUnknown=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $unflaggedCallsBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $unflaggedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unflaggedUnknown);
    $assert($unflaggedResult['state']==='failed'&&$unflaggedUnknown->row->last_error_code==='mobile_unknown_whatsapp'&&$unflaggedUnknown->row->next_attempt_at===null,'An unflagged unknown mobile result must persist a recognized ambiguity code and block.');
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unflaggedCallsBefore+1,'An unflagged unknown mobile result must attempt mobile once.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unflaggedUnknown);throw new \RuntimeException('An unflagged unknown mobile hand-off was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unflaggedCallsBefore+1,'An unflagged unknown mobile hand-off must not be resent.');

    // Known acceptance with a local receipt persistence failure stays handed off and surfaces the receipt failure.
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channels'=>array('whatsapp'=>array('acknowledged'=>true,'permanent_failure'=>null,'receipt_persistence_failed'=>true)),'receipt_persistence_failed'=>true);
    $receiptFailure=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $receiptFailureResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$receiptFailure);
    $assert($receiptFailureResult['state']==='handed_off'&&str_starts_with((string)$receiptFailure->row->last_error_code,'handed_off_verified_')&&str_contains((string)$receiptFailure->row->last_error_code,'mobile_receipt_persistence_failed')&&$receiptFailure->row->next_attempt_at===null,'Known acceptance with receipt failure must hand off with verified marker and surface the receipt failure without retry.');

    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'unknown','reason'=>'provider_outcome_unknown','channels'=>array('sms'=>array('acknowledged'=>false,'permanent_failure'=>null,'ambiguous'=>true)));
    $unknownSmsOnly=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $unknownSmsOnly->row->notification_kind='term_payment_teacher';
    $unknownSmsMailBefore=count($mailCalls);$unknownSmsCallsBefore=count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls);
    $unknownSmsResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unknownSmsOnly);
    $assert($unknownSmsResult['state']==='failed'&&$unknownSmsOnly->row->last_error_code==='mobile_unknown_sms'&&$unknownSmsOnly->row->next_attempt_at===null,'An ambiguous SMS-only term-payment notice must block as failed.');
    $assert(count($mailCalls)===$unknownSmsMailBefore&&count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unknownSmsCallsBefore+1,'An ambiguous SMS-only row must attempt mobile once and send no mail.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unknownSmsOnly);throw new \RuntimeException('An unknown SMS-only hand-off was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count(\Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$calls)===$unknownSmsCallsBefore+1,'An unknown SMS-only hand-off must not be resent by a later worker pass.');
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');

    $confirmed=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $confirmed->row->id=82;
    $confirmed->row->notification_kind='confirmed';$confirmed->row->confirmation_state='confirmed';
    $confirmed->row->confirmation_record_id=44;
    $confirmed->row->course_name='سه تار';
    $confirmed->row->teacher_name='نیما';
    $confirmed->row->full_name='Hamed';
    $confirmed->row->starts_at_utc='2026-11-03 05:45:00';
    $confirmed->row->ends_at_utc='2026-11-03 06:15:00';
    $confirmed->row->student_timezone='Australia/Brisbane';
    $confirmed->row->student_locale='fa_IR';
    $confirmed->row->student_calendar='persian';
    $confirmedBefore=count($mailCalls);
    $confirmedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(82,$confirmed);
    $assert($confirmedResult['state']==='handed_off'&&count($mailCalls)===$confirmedBefore+1,'A confirmed booking must hand off without a Meet secret.');
    $assert(str_contains($mailCalls[$confirmedBefore]['subject'],'کلاس آشنایی')&&str_contains($mailCalls[$confirmedBefore]['body'],class_exists('IntlCalendar')?'آبان':'زمان کلاس')&&str_contains($mailCalls[$confirmedBefore]['body'],'حساب کاربری'),'The confirmation must use the Persian calendar when Intl is available and retain account wording.');
    $assert(!str_contains($mailCalls[$confirmedBefore]['body'],'meet.google.com')&&!str_contains($mailCalls[$confirmedBefore]['body'],'Google Meet'),'The confirmation email must not expose the Google Meet backup link.');

    $auto=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $auto->row->student_locale='fa_IR';
    $auto->row->student_calendar='auto';
    $autoBefore=count($mailCalls);
    $autoResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$auto);
    $assert($autoResult['state']==='handed_off'&&count($mailCalls)===$autoBefore+1,'An automatic-calendar Student notification must still hand off.');
    $assert(str_contains($mailCalls[$autoBefore]['body'],'November')&&!str_contains($mailCalls[$autoBefore]['body'],'آبان'),'An automatic calendar must follow the portal Gregorian presentation even for a Persian locale.');

    $teacher=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $teacher->row->notification_kind='requested_teacher';$teacher->row->delivery_state='pending_request';$teacher->row->lifecycle_status='submitted';$teacher->row->resolution_state='unresolved';$teacher->row->teacher_id=12;$teacher->row->teacher_email='teacher@example.test';$teacher->row->teacher_timezone='Australia/Brisbane';$teacher->row->starts_at_utc='2026-11-04 08:00:00';$teacher->row->ends_at_utc='2026-11-04 08:30:00';
    $teacherResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$teacher);
    $assert($teacherResult['state']==='handed_off'&&end($mailCalls)['to']==='teacher@example.test','A requested booking must hand off the teacher alert to the Teacher address.');
    $portal=array_values(array_filter(\Delnavazan\Platform\Core\Application\PortalNotificationRecorder::$calls,static fn(array $call):bool=>$call['audience']==='teacher'));
    $assert(count($portal)===1&&$portal[0]['event']==='booking.new.teacher'&&$portal[0]['id']===12,'A teacher booking alert must create a separate portal notification before email handoff is recorded.');
    $aliasFree=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    unset($aliasFree->row->email);
    $aliasBefore=count($mailCalls);
    $aliasResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$aliasFree);
    $assert($aliasResult['state']==='handed_off'&&$aliasFree->row->last_error_code==='handed_off_verified','A payload without the legacy email alias must use student_email and remain deliverable.');
    $assert($mailCalls[$aliasBefore]['to']==='student@example.test','The Student recipient must come from student_email.');
    $accountRecipient=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $accountRecipient->row->student_account_email='account@example.test';
    $accountRecipient->row->student_email='snapshot@example.test';
    $accountResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$accountRecipient);
    $assert($accountResult['state']==='handed_off'&&end($mailCalls)['to']==='account@example.test','The current canonical Student account email must win over the legacy snapshot address.');
    $stale=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $stale->row->notification_kind='requested_teacher';$stale->row->delivery_state='cancelled';$stale->row->lifecycle_status='closed';$stale->row->resolution_state='cancelled';
    $staleResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$stale);
    $assert($staleResult['state']==='failed'&&$stale->row->last_error_code==='invitation_stale','A cancelled invitation must be terminally refused, not replayed.');
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'skipped','reason'=>'template_not_mapped');
    $unmapped=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $unmappedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$unmapped);
    $assert($unmappedResult['state']==='handed_off'&&str_starts_with((string)$unmapped->row->last_error_code,'handed_off_verified_')&&str_contains((string)$unmapped->row->last_error_code,'mobile_template_not_mapped'),'An unmapped mobile route must remain visible with verified handoff marker after independent email hand-off.');
    // An email refusal must not turn an accepted mobile hand-off into a retry.
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');
    $GLOBALS['mailAccepts']=false;
    $mobileWins=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $mobileBefore=count($mailCalls);
    $mobileWinsResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mobileWins);
    $assert($mobileWinsResult['state']==='handed_off'&&$mobileWinsResult['transport_accepted']===true,'An accepted mobile hand-off must survive an email transport refusal.');
    $assert($mobileWins->row->last_error_code==='email_outcome_unknown'&&count($mailCalls)===$mobileBefore+1,'A false mail outcome must stay visible as email_outcome_unknown beside an accepted mobile hand-off.');
    $GLOBALS['mailAccepts']=true;

    // Accepted email with a retryable mobile leg stays handed off and keeps the mobile diagnostic.
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'retryable','reason'=>'provider_timeout');
    $partialMobile=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $partialMobileResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$partialMobile);
    $assert($partialMobileResult['state']==='handed_off'&&$partialMobileResult['transport_accepted']===true,'One accepted transport must be enough to hand off the notification.');
    $assert(str_starts_with((string)$partialMobile->row->last_error_code,'handed_off_verified_')&&str_contains((string)$partialMobile->row->last_error_code,'mobile_provider_timeout'),'A retryable mobile leg must stay visible with verified handoff marker beside the accepted email hand-off.');
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');

    // Allocation worker: the SMS leg carries its own outcome and must never be cancelled by an
    // email switch or email refusal.
    $allocation=static function(): \Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository {
        return new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository();
    };
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=false;
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>true);
    $smsWins=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$smsWins);
    $assert($smsWins->row->state==='handed_off'&&$smsWins->row->last_error_code==='handed_off_verified'&&$smsWins->row->handed_off_at!==null,'An accepted teacher SMS must not be cancelled because email is disabled.');

    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    $GLOBALS['mailAccepts']=false;
    $smsAfterEmailFailure=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$smsAfterEmailFailure);
    $assert($smsAfterEmailFailure->row->state==='handed_off'&&$smsAfterEmailFailure->row->last_error_code==='email_outcome_unknown','An accepted SMS must remain a hand-off while a false mail outcome is recorded as email_outcome_unknown.');

    $GLOBALS['mailAccepts']=true;
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false,'permanent_failure'=>'send_refused');
    $emailWins=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$emailWins);
    $assert($emailWins->row->state==='handed_off'&&$emailWins->row->last_error_code==='sms_send_refused','An accepted email must keep a refused SMS visible without retrying the hand-off.');

    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=false;
    $noTransport=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$noTransport);
    $assert($noTransport->row->state==='cancelled'&&$noTransport->row->last_error_code==='email_disabled_by_administrator','Suppression with no accepted teacher transport must remain cancelled.');

    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false);
    $GLOBALS['mailAccepts']=false;
    $retrySms=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$retrySms);
    $assert($retrySms->row->state==='failed'&&$retrySms->row->last_error_code==='email_outcome_unknown'&&$retrySms->row->next_attempt_at===null,'A false mail outcome with a non-accepted SMS must fail closed as email_outcome_unknown, not retry.');
    // An ambiguous SMS outcome (timeout/5xx/transport error) cannot be proven unaccepted and has
    // no provider-side idempotency key; a later pass must never blindly resend it.
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false,'ambiguous'=>true,'failure'=>'transport');
    $ambiguousSms=$allocation();
    $ambiguousSms->row->wordpress_user_id=0;
    $ambiguousCallsBefore=count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls);
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$ambiguousSms);
    $assert($ambiguousSms->row->state==='failed'&&$ambiguousSms->row->last_error_code==='sms_outcome_unknown'&&$ambiguousSms->row->next_attempt_at===null,'An ambiguous SMS outcome must become a durable failed block, not a retryable row.');
    $ambiguousCallsAfter=count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls);
    $assert($ambiguousCallsAfter===$ambiguousCallsBefore+1,'The ambiguous SMS must have been attempted exactly once.');
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$ambiguousSms);
    $assert($ambiguousSms->row->state==='failed'&&count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls)===$ambiguousCallsAfter,'A later worker pass must not resend an ambiguous SMS.');

    // Rows persisted retryable as sms_outcome_unknown by the previous release must block before
    // acquiring a lease or calling the SMS provider.
    $legacyAllocationAmbiguous=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingAllocationRepository('retryable');
    $legacyAllocationAmbiguous->row->last_error_code='sms_outcome_unknown';
    $legacyAllocationCallsBefore=count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls);
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$legacyAllocationAmbiguous);
    $assert($legacyAllocationAmbiguous->row->state==='failed'&&$legacyAllocationAmbiguous->row->last_error_code==='sms_outcome_unknown'&&$legacyAllocationAmbiguous->row->next_attempt_at===null,'A legacy retryable allocation ambiguity row must become failed without resending.');
    $assert(count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls)===$legacyAllocationCallsBefore,'A legacy allocation ambiguity row must not call SMS.');
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$legacyAllocationAmbiguous);
    $assert(count(\Delnavazan\Platform\Integrations\SmsIrAdapter::$calls)===$legacyAllocationCallsBefore,'A blocked legacy allocation ambiguity row must never resend.');
    $GLOBALS['mailAccepts']=true;

    // An ambiguous SMS beside an accepted email remains handed off with the SMS diagnostic visible.
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false,'ambiguous'=>true,'failure'=>'transport');
    $emailWinsUnknownSms=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$emailWinsUnknownSms);
    $assert($emailWinsUnknownSms->row->state==='handed_off'&&$emailWinsUnknownSms->row->last_error_code==='sms_outcome_unknown'&&$emailWinsUnknownSms->row->next_attempt_at===null,'An accepted email must keep an ambiguous SMS visible without scheduling a retry.');
    $GLOBALS['mailAccepts']=false;
    // Permanent SMS parameter validation (provider error 114) is terminal and is not retried.
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false,'permanent_failure'=>'parameter_validation','provider_code'=>114,'reason'=>'provider_parameter_validation');
    $GLOBALS['mailAccepts']=false;
    $invalidSms=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$invalidSms);
    $assert($invalidSms->row->state==='failed'&&$invalidSms->row->next_attempt_at===null&&str_contains((string)$invalidSms->row->last_error_code,'email_outcome_unknown')&&str_contains((string)$invalidSms->row->last_error_code,'parameter_validation'),'Provider parameter validation with unknown email must fail terminal while preserving the email ambiguity marker and SMS diagnostic.');
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'failed','channels'=>array('sms'=>array('acknowledged'=>false,'permanent_failure'=>'parameter_validation','provider_code'=>114)));
    $invalidMobile=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $invalidMobileResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$invalidMobile);
    $assert($invalidMobileResult['state']==='failed'&&$invalidMobile->row->next_attempt_at===null&&str_contains((string)$invalidMobile->row->last_error_code,'email_outcome_unknown')&&str_contains((string)$invalidMobile->row->last_error_code,'parameter_validation')&&str_contains((string)$invalidMobile->row->last_error_code,'114'),'Mobile parameter validation 114 with unknown email must be terminal and preserve both the email ambiguity marker and safe diagnostic.');
    $GLOBALS['mailAccepts']=true;

    // A mail exception can occur after wp_mail invoked the provider; it must persist an unknown
    // outcome and block retry in both workers, including when the other transport accepted.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'skipped','reason'=>'channel_disabled');
    $GLOBALS['mailThrows']=true;
    $mailThrowStudent=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $mailCallBaseline=count($mailCalls);
    $mailThrowStudentResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mailThrowStudent);
    $assert($mailThrowStudentResult['state']==='failed'&&$mailThrowStudent->row->last_error_code==='email_outcome_unknown'&&$mailThrowStudent->row->next_attempt_at===null,'A thrown mail hand-off must fail closed as email_outcome_unknown.');
    $assert(count($mailCalls)===$mailCallBaseline,'A thrown mail attempt must not be recorded as a confirmed send.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mailThrowStudent);throw new \RuntimeException('An email_outcome_unknown row was dispatched again.');}catch(\InvalidArgumentException){}
    $GLOBALS['mailThrows']=false;

    $GLOBALS['mailThrows']=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');
    $mailThrowAccepted=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $mailThrowAcceptedResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mailThrowAccepted);
    $assert($mailThrowAcceptedResult['state']==='handed_off'&&$mailThrowAccepted->row->last_error_code==='email_outcome_unknown'&&$mailThrowAccepted->row->next_attempt_at===null,'Accepted mobile plus thrown email must surface email_outcome_unknown without retry.');
    $GLOBALS['mailThrows']=false;

    // Allocation worker: mail exception with refused SMS is terminal unknown; with accepted SMS
    // it stays handed off but keeps the email ambiguity diagnostic visible.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>false,'permanent_failure'=>'send_refused');
    $GLOBALS['mailThrows']=true;
    $GLOBALS['mailAccepts']=true;
    $mailThrowAllocation=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$mailThrowAllocation);
    $assert($mailThrowAllocation->row->state==='failed'&&$mailThrowAllocation->row->last_error_code==='email_outcome_unknown'&&$mailThrowAllocation->row->next_attempt_at===null,'A thrown allocation mail hand-off must fail closed as email_outcome_unknown.');
    \Delnavazan\Platform\Integrations\SmsIrAdapter::$result=array('acknowledged'=>true);
    $mailThrowAllocationSms=$allocation();
    \Delnavazan\Platform\Integrations\BookingAllocationNotificationWorker::dispatch(91,$mailThrowAllocationSms);
    $assert($mailThrowAllocationSms->row->state==='handed_off'&&$mailThrowAllocationSms->row->last_error_code==='email_outcome_unknown'&&$mailThrowAllocationSms->row->next_attempt_at===null,'Accepted allocation SMS plus thrown email must stay handed off with email_outcome_unknown visible.');
    $GLOBALS['mailThrows']=false;

    // A plain false mail return (no throw) is still not proof of non-acceptance and must block.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'skipped','reason'=>'channel_disabled');
    $GLOBALS['mailAccepts']=false;
    $mailFalseStudent=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $mailFalseStudentResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mailFalseStudent);
    $assert($mailFalseStudentResult['state']==='failed'&&$mailFalseStudent->row->last_error_code==='email_outcome_unknown'&&$mailFalseStudent->row->next_attempt_at===null,'A plain false mail outcome must fail closed as email_outcome_unknown without retry.');
    $GLOBALS['mailAccepts']=true;

    // A mobile exception or throwing failure listener after accepted email must preserve the
    // acceptance, never emit a retry marker, and never cause a second email send.
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    $GLOBALS['mailAccepts']=true;
    \Delnavazan\Platform\Integrations\Notifications\NotificationTemplateLibrary::$emailEnabled=true;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$throw=true;
    $GLOBALS['dzn_do_action_throws']=true;
    $mobileThrow=new \Delnavazan\Platform\Core\Infrastructure\Repository\BookingTeacherResponseRepository();
    $mobileThrowMailBefore=count($mailCalls);
    $mobileThrowResult=\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mobileThrow);
    $assert($mobileThrowResult['state']==='handed_off'&&$mobileThrowResult['transport_accepted']===true&&$mobileThrow->row->handed_off_at!==null,'Email acceptance must survive a later mobile exception and throwing listener.');
    $assert(str_contains((string)$mobileThrow->row->last_error_code,'outcome_unknown')&&!str_starts_with((string)$mobileThrow->row->last_error_code,'pre_send_retryable'),'A mobile exception after accepted email must keep ambiguity visible and never emit a positive retry marker.');
    $assert(count($mailCalls)===$mobileThrowMailBefore+1,'The accepted email must be sent once.');
    try{\Delnavazan\Platform\Integrations\BookingStudentNotificationWorker::dispatch(81,$mobileThrow);throw new \RuntimeException('A mobile-exception handed-off row was dispatched again.');}catch(\InvalidArgumentException){}
    $assert(count($mailCalls)===$mobileThrowMailBefore+1,'A mobile-exception handed-off row must not trigger a second email send.');
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$throw=false;
    $GLOBALS['dzn_do_action_throws']=false;
    \Delnavazan\Platform\Integrations\BookingNotificationMobileDispatcher::$result=array('state'=>'accepted','channel'=>'whatsapp');

    echo "Booking student notification unit passed\n";
}
