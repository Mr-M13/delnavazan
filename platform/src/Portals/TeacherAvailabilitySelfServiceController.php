<?php
namespace Delnavazan\Platform\Portals;
use Delnavazan\Platform\Core\Application\TeacherAvailabilityService;
use Delnavazan\Platform\Core\Application\TeacherOnboardingService;
use Delnavazan\Platform\Core\Application\TeachingEligibilityService;
/** Authenticated boundary for approved teachers maintaining canonical availability. */
final class TeacherAvailabilitySelfServiceController {
 public static function register():void{add_action('admin_post_dzn_teacher_availability_rule',[self::class,'rule']);add_action('admin_post_dzn_teacher_availability_schedule',[self::class,'schedule']);add_action('admin_post_dzn_teacher_availability_copy_all',[self::class,'copyAll']);add_action('admin_post_dzn_teacher_availability_instrument_empty',[self::class,'instrumentEmpty']);add_action('admin_post_dzn_teacher_availability_range_remove',[self::class,'rangeRemove']);add_action('admin_post_dzn_teacher_availability_retire',[self::class,'retire']);add_action('admin_post_dzn_teacher_day_off',[self::class,'dayOff']);add_action('admin_post_dzn_teacher_day_off_remove',[self::class,'removeDayOff']);add_action('admin_post_dzn_teacher_instruments',[self::class,'instruments']);add_action('admin_post_dzn_teacher_accepting',[self::class,'accepting']);}
 public static function rule():never{
  if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_rule');
  try{
   $p=wp_unslash($_POST);
   $input=['id'=>$p['id']??null,'weekday'=>$p['weekday']??'','instrument_id'=>$p['instrument_id']??null,'local_start_time'=>self::time($p['local_start_time']??''),'local_end_time'=>self::time($p['local_end_time']??''),'state'=>$p['state']??'requestable','timezone'=>$p['timezone']??''];
   $availability=new TeacherAvailabilityService();
   // The shared account form is also used by invitation-linked, not-yet-approved teachers.
   // Only the onboarding authority may edit their rules; it must not grant booking eligibility.
   if((new TeacherOnboardingService())->requiresOnboarding()){
    $availability->setOwnProfile(['timezone'=>$input['timezone']]);
    $availability->setOwnRecurringRule($input);
    (new TeacherOnboardingService())->refreshOwnProgress();
   }else{
    $availability->setActiveOwnRecurringRule($input);
   }
   self::go('زمان تدریس ذخیره شد.',false,'tp-availability');
  }
  catch(\Throwable $error){self::go(self::availabilityError($error,'زمان تدریس ذخیره نشد. زمان‌ها و منطقهٔ زمانی را بررسی کنید.'),true,'tp-availability');}
 }
 public static function schedule():never{
  if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_schedule');
  try{
   $ranges=self::schedulePayload(wp_unslash($_POST));
   $availability=new TeacherAvailabilityService();
   $timezone=sanitize_text_field(wp_unslash((string)($_POST['timezone']??'')));
   // Invitation-linked Teachers may not have an availability profile yet. The
   // planner save must still create one from the profile timezone before the
   // atomic range replacement, without granting booking eligibility.
   if(''!==$timezone&&(new TeacherOnboardingService())->requiresOnboarding())$availability->setOwnProfile(['timezone'=>$timezone]);
   $availability->replaceOwnWeeklySchedule((int)($_POST['instrument_id']??0),$ranges);
   self::go('برنامهٔ هفتگی ذخیره شد.',false,'tp-availability');
  }catch(\Throwable $error){self::go(self::availabilityError($error,'برنامهٔ هفتگی ذخیره نشد. بازه‌ها و منطقهٔ زمانی را بررسی کنید.'),true,'tp-availability');}
 }
 public static function copyAll():never{
  if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_copy_all');
  try{$copied=(new TeacherAvailabilityService())->copyOwnScheduleToAllInstruments((int)($_POST['instrument_id']??0));self::go('برنامهٔ این ساز روی '.number_format_i18n($copied).' ساز دیگر کپی شد.',false,'tp-availability');}
  catch(\Throwable $error){self::go(self::availabilityError($error,'کپی برنامه روی همهٔ سازها انجام نشد. برنامهٔ ساز مبدأ را بررسی کنید.'),true,'tp-availability');}
 }
 public static function instrumentEmpty():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_instrument_empty');try{(new TeacherAvailabilityService())->configureOwnInstrument((int)($_POST['instrument_id']??0));self::go('برنامهٔ این ساز عمداً خالی ذخیره شد.',false,'tp-availability');}catch(\Throwable){self::go('برنامهٔ ساز ذخیره نشد.',true,'tp-availability');}}
 public static function rangeRemove():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_range_remove');try{(new TeacherAvailabilityService())->removeOwnRecurringRangePart((int)($_POST['rule_id']??0),self::time($_POST['local_start_time']??''),self::time($_POST['local_end_time']??''),(int)($_POST['instrument_id']??0)?:null);self::go('بخشی از زمان حذف شد.',false,'tp-availability');}catch(\Throwable $error){self::go(self::availabilityError($error,'حذف بخشی از زمان انجام نشد. بازهٔ انتخابی را بررسی کنید.'),true,'tp-availability');}}
 public static function retire():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_availability_retire');try{$availability=new TeacherAvailabilityService();$id=(int)($_POST['rule_id']??0);$instrument=(int)($_POST['instrument_id']??0)?:null;if((new TeacherOnboardingService())->requiresOnboarding())$availability->retireOwnRecurringRule($id,$instrument);else $availability->retireActiveOwnRecurringRule($id,$instrument);self::go('بازهٔ تدریس حذف شد.',false,'tp-availability');}catch(\Throwable){self::go('حذف بازهٔ تدریس انجام نشد.',true,'tp-availability');}}
 public static function dayOff():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_day_off');try{(new TeacherAvailabilityService())->setOwnDayOff(sanitize_text_field(wp_unslash($_POST['local_date']??'')));self::go('روز تعطیل ذخیره شد.',false,'tp-exceptions');}catch(\Throwable){self::go('روز تعطیل ذخیره نشد. تاریخ را بررسی کنید.',true,'tp-exceptions');}}
 public static function removeDayOff():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_day_off_remove');try{(new TeacherAvailabilityService())->retireActiveOwnException((int)($_POST['exception_id']??0));self::go('استثنای روز تعطیل حذف شد.',false,'tp-exceptions');}catch(\Throwable){self::go('حذف روز تعطیل انجام نشد.',true,'tp-exceptions');}}
 public static function instruments():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_instruments');try{$ids=isset($_POST['instrument_ids'])?(array)wp_unslash($_POST['instrument_ids']):array();(new TeachingEligibilityService())->setOwnInstruments($ids);self::go('سازهای قابل تدریس ذخیره شدند.',false,'tp-instruments');}catch(\Throwable){self::go('سازها ذخیره نشدند. فقط گزینه‌های آکادمی را انتخاب کنید.',true,'tp-instruments');}}
 public static function accepting():never{if(!is_user_logged_in())wp_die('Access denied.','Delnavazan',['response'=>403]);check_admin_referer('dzn_teacher_accepting');try{(new TeachingEligibilityService())->setOwnAcceptingState(sanitize_key(wp_unslash($_POST['state']??'')));self::go('وضعیت پذیرش هنرجو ذخیره شد.');}catch(\Throwable){self::go('وضعیت پذیرش ذخیره نشد.',true);}}
 /** Validate the guarded planner payload before any service/profile mutation. */
 public static function schedulePayload(array $post):array{
  if(!isset($post['ranges'])||is_array($post['ranges'])||(string)($post['planner_ready']??'')!=='1')throw new \InvalidArgumentException('Invalid availability ranges');
  $ranges=json_decode((string)$post['ranges'],true);
  if(!is_array($ranges))throw new \InvalidArgumentException('Invalid availability ranges');
  return $ranges;
 }
 /** Turn a domain refusal into an actionable sentence instead of one generic failure. */
 private static function availabilityError(\Throwable $error,string $fallback):string{
  return match($error->getMessage()){
   'Recurring availability overlaps an existing interval on this weekday',
   'Available interval overlaps another availability window on this weekday' => 'این بازه با بازهٔ دیگری در همین روز هم‌پوشانی دارد.',
   'Active availability profile required',
   'Active Teacher availability profile with matching timezone required' => 'منطقهٔ زمانی دسترس‌پذیری ثبت نشده یا با زمان ارسالی هم‌خوان نیست. نخست منطقهٔ زمانی را ذخیره کنید.',
   'Timezone cannot change while availability facts exist' => 'تا زمانی که بازه‌های دسترس‌پذیری ثبت شده‌اند، منطقهٔ زمانی قابل تغییر نیست.',
   'Instrument is not eligible for this Teacher' => 'این ساز برای تدریس شما تأیید نشده است. با مدیریت آکادمی تماس بگیرید.',
   'Invalid local time','Local time required' => 'زمان‌ها را به شکل ۲۴ساعتهٔ HH:MM وارد کنید؛ برای پایان روز 24:00 بگذارید.',
   'Availability end must follow start',
   'Availability end must follow start on the same weekday' => 'پایان بازه باید بعد از شروع باشد. برای بازهٔ شبانه دو بازه ثبت کنید: 12:00 تا 24:00 و 00:00 تا 01:00.',
   'Unauthorized' => 'نشست شما منقضی شده است. دوباره وارد شوید.',
   'Linked Teacher required','Active ready Teacher required','Teacher onboarding is not editable' => 'وضعیت حساب معلم اجازهٔ این تغییر را نمی‌دهد. با مدیریت آکادمی تماس بگیرید.',
   'Invalid availability ranges','Availability range must be an object','Availability weekday must be between 1 and 7','Availability time must be a local wall-clock time','Availability time must align to 15 minutes' => 'بازهٔ ارسالی معتبر نیست. صفحه را تازه کنید و دوباره ثبت کنید.',
   default => $fallback,
  };
 }
 private static function time(mixed $v):string{$v=trim((string)$v);return preg_match('/^\d{2}:\d{2}$/',$v)?$v.':00':$v;}
 private static function go(string $m,bool $e=false,string $fragment=''):never{
  $view='settings';try{if((new TeacherOnboardingService())->requiresOnboarding())$view='onboarding';}catch(\Throwable){$view='onboarding';}
  $u=add_query_arg(['teacher-view'=>$view,'dzn_notice'=>$m,'dzn_error'=>$e?'1':'0'],home_url('/teacher-portal/'));if(''!==$fragment)$u.='#'.$fragment;nocache_headers();if(wp_safe_redirect($u))exit;wp_die(esc_html($m),'Delnavazan',['response'=>$e?400:200]);
 }
}
