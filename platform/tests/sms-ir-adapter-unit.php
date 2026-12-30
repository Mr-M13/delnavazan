<?php
function is_wp_error($value): bool { return false; }
function wp_remote_retrieve_response_code($value): int { return (int)($value['code']??0); }
function wp_remote_retrieve_body($value): string { return (string)($value['body']??''); }
function wp_json_encode($value): string { return json_encode($value, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); }
require_once dirname(__DIR__).'/src/Integrations/Notifications/PhoneNumberNormalizer.php';
require_once dirname(__DIR__).'/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once dirname(__DIR__).'/src/Integrations/SmsIrAdapter.php';
require_once dirname(__DIR__).'/src/Integrations/Notifications/SmsParameterValidator.php';

use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;
use Delnavazan\Platform\Integrations\SmsIrAdapter;
use Delnavazan\Platform\Integrations\Notifications\SmsParameterValidator;

final class SmsIrSettingsFixture {
    public function __construct(private array $values, private bool $ready = true) {}
    public function ready(string $provider): bool { return $provider === 'sms_ir' && $this->ready; }
    public function value(string $provider, string $field): string { return (string)($this->values[$provider][$field] ?? ''); }
}

$calls = array();
$settings = new SmsIrSettingsFixture(array('sms_ir'=>array('api_key'=>'write-only','sender_id'=>'3000xxxx','endpoint'=>'https://sms-ir.example.test/send')));
$http = static function(string $url, array $args) use (&$calls): array { $calls[] = array($url, $args); return array('code'=>200, 'body'=>'{"IsSuccessful":true,"Message":"accepted"}'); };
$adapter = new SmsIrAdapter($settings, $http);
$result = $adapter->sendBookingNotification('+989121234567', 81, 'پیام آزمایشی');
if (empty($result['acknowledged']) || ($calls[0][0]??'') !== 'https://sms-ir.example.test/send') throw new RuntimeException('SMS.ir booking hand-off failed');
$payload = json_decode((string)($calls[0][1]['body']??''), true);
if (($payload['lineNumber']??'') !== '3000xxxx' || ($payload['MessageText']??'') !== 'پیام آزمایشی' || ($payload['Mobiles']??array()) !== array('+989121234567') || !array_key_exists('SendDateTime',$payload)) throw new RuntimeException('SMS.ir payload routing contract failed');
$errorAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"IsSuccessful":false,"Message":"rejected"}'));
if (($errorAdapter->sendBookingNotification('+989121234567', 83, 'rejected')['reason']??'') !== 'provider_response_not_successful') throw new RuntimeException('SMS.ir must reject a 2xx error response');
$timeoutAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>408, 'body'=>''));
$timeoutResult = $timeoutAdapter->sendBookingNotification('+989121234567', 98, 'timeout');
if (empty($timeoutResult['ambiguous']) || !array_key_exists('permanent_failure',$timeoutResult) || $timeoutResult['permanent_failure'] !== null) throw new RuntimeException('SMS.ir HTTP 408 must be an ambiguous outcome, not a confirmed refusal');
$emptyAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>''));
$emptyResult = $emptyAdapter->sendBookingNotification('+989121234567', 99, 'empty');
if (empty($emptyResult['ambiguous']) || !array_key_exists('permanent_failure',$emptyResult) || $emptyResult['permanent_failure'] !== null) throw new RuntimeException('An empty SMS.ir 2xx response must be an ambiguous outcome');
$malformedAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'not-json'));
$malformedResult = $malformedAdapter->sendBookingNotification('+989121234567', 100, 'malformed');
if (empty($malformedResult['ambiguous']) || !array_key_exists('permanent_failure',$malformedResult) || $malformedResult['permanent_failure'] !== null) throw new RuntimeException('A malformed SMS.ir 2xx response must be an ambiguous outcome');
$nullOutcomeAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"IsSuccessful":null}'));
$nullOutcomeResult = $nullOutcomeAdapter->sendBookingNotification('+989121234567', 101, 'null');
if (empty($nullOutcomeResult['ambiguous']) || !array_key_exists('permanent_failure',$nullOutcomeResult) || $nullOutcomeResult['permanent_failure'] !== null) throw new RuntimeException('An SMS.ir 2xx with a null outcome must be ambiguous, not a confirmed refusal');
$stringStatusAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"status":"1"}'));
$stringStatusResult = $stringStatusAdapter->sendBookingNotification('+989121234567', 102, 'string-status');
if (empty($stringStatusResult['ambiguous']) || !array_key_exists('permanent_failure',$stringStatusResult) || $stringStatusResult['permanent_failure'] !== null) throw new RuntimeException('An SMS.ir 2xx with an unrecognized status type must be ambiguous, not a confirmed refusal');
$explicitZeroAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"status":0}'));
$explicitZeroResult = $explicitZeroAdapter->sendBookingNotification('+989121234567', 103, 'zero-status');
if (($explicitZeroResult['permanent_failure']??'') !== 'send_refused' || !empty($explicitZeroResult['ambiguous'])) throw new RuntimeException('An explicit SMS.ir zero status must remain a confirmed refusal');
$ambiguous114Adapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>503, 'body'=>'{"message":"Upstream request 114 timed out"}'));
$ambiguous114Result = $ambiguous114Adapter->sendBookingNotification('+989121234567', 104, 'ambiguous-114');
if (empty($ambiguous114Result['ambiguous']) || !array_key_exists('permanent_failure',$ambiguous114Result) || $ambiguous114Result['permanent_failure'] !== null || ($ambiguous114Result['reason']??'') !== 'provider_status_ambiguous') throw new RuntimeException('An ambiguous HTTP status with incidental 114 text must stay unknown');
$conflictingAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"IsSuccessful":false,"status":1}'));
$conflictingResult = $conflictingAdapter->sendBookingNotification('+989121234567', 105, 'conflicting');
if (empty($conflictingResult['ambiguous']) || !array_key_exists('permanent_failure',$conflictingResult) || $conflictingResult['permanent_failure'] !== null || ($conflictingResult['reason']??'') !== 'provider_response_conflicting') throw new RuntimeException('Contradictory SMS.ir 2xx success/failure fields must stay unknown');
$conflicting114Adapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"status":1,"errorCode":114}'));
$conflicting114Result = $conflicting114Adapter->sendBookingNotification('+989121234567', 107, 'conflicting-114');
if (empty($conflicting114Result['ambiguous']) || !array_key_exists('permanent_failure',$conflicting114Result) || $conflicting114Result['permanent_failure'] !== null || ($conflicting114Result['reason']??'') !== 'provider_response_conflicting') throw new RuntimeException('A 2xx success with a structured 114 error code must be an ambiguous conflict, not a definite rejection');
$accepted114TextAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"status":1,"message":"Request 114 accepted"}'));
$accepted114TextResult = $accepted114TextAdapter->sendBookingNotification('+989121234567', 108, 'accepted-114-text');
if (empty($accepted114TextResult['acknowledged']) || !empty($accepted114TextResult['ambiguous'])) throw new RuntimeException('A recognized 2xx success must not be misclassified by incidental 114 text in the message');
$genuine114Adapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"errorCode":114,"message":"too long"}'));
$genuine114Result = $genuine114Adapter->sendBookingNotification('+989121234567', 106, 'genuine-114');
if (($genuine114Result['permanent_failure']??'') !== 'parameter_validation' || (int)($genuine114Result['provider_code']??0) !== 114 || !empty($genuine114Result['ambiguous'])) throw new RuntimeException('A genuine unambiguous 114 rejection must remain parameter_validation');
$notReady = new SmsIrAdapter(new SmsIrSettingsFixture(array('sms_ir'=>array()), false), $http);
if (($notReady->sendBookingNotification('+989121234567', 82, 'blocked')['reason']??'') !== 'sms_ir_not_configured') throw new RuntimeException('SMS.ir must fail closed when unconfigured');

/* Event-owned SMS uses the reviewed template for that event, never arbitrary catalogue text. */
$adapter->sendBookingNotification('+989121234567', 84, 'ignored by the approved template', 'booking.new.teacher', array(
    'teacher'=>'ندا','course'=>'تار','student'=>'باران',
    'when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰ تا ۱۸:۰۰ به وقت Asia/Tehran',
    'response_window'=>'۲۴ ساعت','teacher_portal_url'=>'https://example.invalid/teacher-portal/',
));
$introPayload = json_decode((string)($calls[1][1]['body']??''), true);
$introText = (string)($introPayload['MessageText']??'');
if ($introText !== "دلنوازان: ندا عزیز\nشما یک درخواست معارفه جدید دارید.\nDelnavazan.com"
    || str_contains($introText, '#')
    || str_contains($introText, 'کلاس آشنایی')) {
    throw new RuntimeException('SMS.ir new-booking template mapping failed');
}
$adapter->sendBookingNotification('+989121234567', 87, 'ignored by the approved template', 'lesson.cancelled.teacher', array(
    'teacher'=>'ندا','course'=>'تار','student'=>'باران','when'=>'2026-11-05 17:00',
));
$classCancelledPayload = json_decode((string)($calls[2][1]['body']??''), true);
if (($classCancelledPayload['MessageText']??'') !== 'دلنوازان: کلاس «تار» شما با باران در 2026-11-05 17:00 لغو شد.') {
    throw new RuntimeException('SMS.ir class-cancelled template mapping failed');
}
$callCountBefore = count($calls);
$unmappedResult = $adapter->sendBookingNotification('+989121234567', 85, 'ignored by the approved template', 'lesson.reminder.student', array(
    'name'=>'باران','course'=>'تار','teacher'=>'ندا','when'=>'شنبه ۱۰ آبان ۱۴۰۵، ساعت ۱۷:۰۰',
));
if (count($calls) !== $callCountBefore
    || !empty($unmappedResult['acknowledged'])
    || empty($unmappedResult['permanent_failure'])
    || ($unmappedResult['reason']??'') !== 'sms_template_not_mapped') {
    throw new RuntimeException('SMS.ir must fail closed for an event without an approved template');
}
if (SmsIrTemplateRegistry::keyForEvent('booking.new.teacher') !== 'teacher_new_booking'
    || SmsIrTemplateRegistry::keyForEvent('teacher.onboarding_invitation.teacher') !== 'teacher_onboarding_invitation'
    || SmsIrTemplateRegistry::keyForEvent('post_intro.term_payment.teacher') !== 'teacher_term_payment'
    || SmsIrTemplateRegistry::keyForEvent('reschedule.replacement.rejected.teacher') !== 'teacher_replacement_rejected'
    || SmsIrTemplateRegistry::keyForEvent('lesson.reminder.student') !== '') {
    throw new RuntimeException('SMS.ir event-to-template mapping is not deterministic');
}

/* Configured provider template IDs use the template endpoint with the registered parameter names. */
$templateCalls = array();
$templateSettings = new SmsIrSettingsFixture(array('sms_ir'=>array(
    'api_key'=>'write-only','sender_id'=>'3000xxxx',
    'template_endpoint'=>'https://sms-ir.example.test/verify',
    'template_teacher_new_booking_id'=>'12345',
    'template_teacher_absence_notice_id'=>'55555',
    'template_teacher_class_cancelled_id'=>'44444',
    'template_teacher_onboarding_invitation_id'=>'673910',
    'template_teacher_term_payment_id'=>'771133',
)));
$templateHttp = static function(string $url, array $args) use (&$templateCalls): array {
    $templateCalls[] = array($url, $args);
    return array('code'=>200, 'body'=>'{"status":1,"message":"accepted"}');
};
$templateAdapter = new SmsIrAdapter($templateSettings, $templateHttp);
$templateResult = $templateAdapter->sendBookingNotification('+989121234567', 86, 'ignored', 'booking.new.teacher', array(
    'teacher'=>'ندا','course'=>'تار','student'=>'باران','when'=>'2026-11-05 17:00:00',
    'response_window'=>'۲۴ ساعت','teacher_portal_url'=>'https://example.invalid/teacher-portal/',
));
$templatePayload = json_decode((string)($templateCalls[0][1]['body']??''), true);
if (empty($templateResult['acknowledged'])
    || ($templateCalls[0][0]??'') !== 'https://sms-ir.example.test/verify'
    || (int)($templatePayload['templateId']??0) !== 12345
    || ($templatePayload['mobile']??'') !== '+989121234567'
    || array_column((array)($templatePayload['parameters']??array()), 'name') !== array('NAME')
    || array_column((array)($templatePayload['parameters']??array()), 'value') !== array('ندا')) {
    throw new RuntimeException('SMS.ir configured template mapping failed');
}
$onboardingResult = $templateAdapter->sendBookingNotification('+989121234567', 88, 'ignored', 'teacher.onboarding_invitation.teacher', array('name'=>'ندا'));
$onboardingPayload = json_decode((string)($templateCalls[1][1]['body']??''), true);
if (empty($onboardingResult['acknowledged'])
    || (int)($onboardingPayload['templateId']??0) !== 673910
    || array_column((array)($onboardingPayload['parameters']??array()), 'name') !== array('NAME')
    || array_column((array)($onboardingPayload['parameters']??array()), 'value') !== array('ندا')) {
    throw new RuntimeException('SMS.ir onboarding invitation template mapping failed');
}
$termResult = $templateAdapter->sendBookingNotification('+989121234567', 89, 'ignored', 'post_intro.term_payment.teacher', array('student'=>'باران'));
$termPayload = json_decode((string)($templateCalls[2][1]['body']??''), true);
if (empty($termResult['acknowledged'])
    || (int)($termPayload['templateId']??0) !== 771133
    || array_column((array)($termPayload['parameters']??array()), 'name') !== array('NAME')
    || array_column((array)($termPayload['parameters']??array()), 'value') !== array('باران')) {
    throw new RuntimeException('SMS.ir term-payment template mapping failed');
}

/* New templates require only NAME; DATE values are ignored, long Unicode names shorten safely. */
$missingDateCalls = array();
$missingDateAdapter = new SmsIrAdapter($templateSettings, static function(string $url, array $args) use (&$missingDateCalls): array {
    $missingDateCalls[] = array($url, $args);
    return array('code'=>200, 'body'=>'{"status":1}');
});
$missingDate = $missingDateAdapter->sendBookingNotification('+989121234567', 91, 'ignored', 'attendance.absence_reported.teacher', array('teacher'=>'ندا','student'=>'باران'));
$missingDatePayload = json_decode((string)($missingDateCalls[0][1]['body']??''), true);
if (empty($missingDate['acknowledged']) || array_column((array)($missingDatePayload['parameters']??array()), 'name') !== array('NAME')) {
    throw new RuntimeException('Absence SMS must require only NAME and never require DATE');
}
$longPersian = $missingDateAdapter->sendBookingNotification('+989121234567', 92, 'ignored', 'attendance.absence_reported.teacher', array('student'=>'باران سادات موسوی حسینی کرمانی'));
$longPayload = json_decode((string)($missingDateCalls[1][1]['body']??''), true);
$longName = (string)($longPayload['parameters'][0]['value']??'');
if (empty($longPersian['acknowledged']) || mb_strlen($longName, 'UTF-8') > 25 || !str_ends_with($longName, '…') || mb_check_encoding($longName, 'UTF-8') !== true) {
    throw new RuntimeException('Long Persian display names must shorten to 25 Unicode characters with an ellipsis');
}
$longEnglish = $missingDateAdapter->sendBookingNotification('+989121234567', 93, 'ignored', 'booking.new.teacher', array('teacher'=>'Alexandria Montgomery-Wellington'));
$longEnglishPayload = json_decode((string)($missingDateCalls[2][1]['body']??''), true);
$longEnglishName = (string)($longEnglishPayload['parameters'][0]['value']??'');
if (empty($longEnglish['acknowledged']) || mb_strlen($longEnglishName, 'UTF-8') > 25) {
    throw new RuntimeException('Long English display names must shorten to 25 characters');
}
$callCountBeforeBulk = count($calls);
$bulkLongCourse = $adapter->sendBookingNotification('+989121234567', 94, 'ignored', 'lesson.cancelled.teacher', array('course'=>'این نام دوره بسیار طولانی است و بیش از حد مجاز است','student'=>'باران','when'=>'2026-11-05 17:00'));
if (empty($bulkLongCourse['acknowledged']) || count($calls) !== $callCountBeforeBulk + 1) {
    throw new RuntimeException('Bulk-endpoint SMS must remain available for long non-template variables');
}
$longCourseCalls = array();
$strictAdapter = new SmsIrAdapter($templateSettings, static function(string $url, array $args) use (&$longCourseCalls): array {
    $longCourseCalls[] = array($url, $args);
    return array('code'=>200, 'body'=>'{"status":1}');
});
$longCourse = $strictAdapter->sendBookingNotification('+989121234567', 94, 'ignored', 'lesson.cancelled.teacher', array('course'=>'این نام دوره بسیار طولانی است و بیش از حد مجاز است','student'=>'باران','when'=>'2026-11-05 17:00'));
if (($longCourse['permanent_failure']??'') !== 'parameter_validation' || count($longCourseCalls) !== 0) {
    throw new RuntimeException('Template-endpoint SMS parameters longer than 25 characters must fail before any provider request');
}
$errorCode114 = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"errorCode":114,"message":"too long"}'));
if ((int)($errorCode114->sendBookingNotification('+989121234567', 97, 'ignored', 'booking.new.teacher', array('teacher'=>'ندا'))['provider_code']??0) !== 114) {
    throw new RuntimeException('errorCode 114 must be recognised');
}
$persian114 = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"message":"طول رشته مقدار پارامتر، بیش از حد مجاز (25 کاراکتر) میباشد"}'));
$persian114Result=$persian114->sendBookingNotification('+989121234567', 98, 'ignored', 'booking.new.teacher', array('teacher'=>'ندا'));
if (($persian114Result['permanent_failure']??'') !== 'send_refused' || (int)($persian114Result['provider_code']??0) !== 0 || !empty($persian114Result['ambiguous'])) {
    throw new RuntimeException('Free-text-only 114 must not be promoted to verified parameter validation');
}
$missingStatusAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('body'=>''));
$missingStatusResult = $missingStatusAdapter->sendBookingNotification('+989121234567', 113, 'missing-status');
if (empty($missingStatusResult['ambiguous']) || !array_key_exists('permanent_failure',$missingStatusResult) || $missingStatusResult['permanent_failure'] !== null || ($missingStatusResult['reason']??'') !== 'provider_status_unconfirmed') throw new RuntimeException('SMS.ir missing HTTP status must stay unknown');
$missingStatus114Adapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('body'=>'{"errorCode":114,"message":"too long"}'));
$missingStatus114Result = $missingStatus114Adapter->sendBookingNotification('+989121234567', 114, 'missing-status-114');
if (empty($missingStatus114Result['ambiguous']) || !array_key_exists('permanent_failure',$missingStatus114Result) || $missingStatus114Result['permanent_failure'] !== null || ($missingStatus114Result['reason']??'') !== 'provider_status_unconfirmed') throw new RuntimeException('SMS.ir missing HTTP status with structured 114 must stay unknown, not verified refusal');
$non2xxSuccessAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"status":1}'));
$non2xxSuccessResult = $non2xxSuccessAdapter->sendBookingNotification('+989121234567', 110, 'non2xx-success');
if (empty($non2xxSuccessResult['ambiguous']) || !array_key_exists('permanent_failure',$non2xxSuccessResult) || $non2xxSuccessResult['permanent_failure'] !== null || ($non2xxSuccessResult['reason']??'') !== 'provider_response_conflicting') throw new RuntimeException('HTTP 400 with a recognized success body must be a conflicting ambiguous response');
$non2xxSuccess114Adapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"status":1,"errorCode":114}'));
$non2xxSuccess114Result = $non2xxSuccess114Adapter->sendBookingNotification('+989121234567', 111, 'non2xx-success-114');
if (empty($non2xxSuccess114Result['ambiguous']) || !array_key_exists('permanent_failure',$non2xxSuccess114Result) || $non2xxSuccess114Result['permanent_failure'] !== null || ($non2xxSuccess114Result['reason']??'') !== 'provider_response_conflicting') throw new RuntimeException('HTTP 400 success body with structured 114 must stay conflicting and not become verified 114 evidence');
$non2xxConflictAdapter = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"IsSuccessful":true,"status":0}'));
$non2xxConflictResult = $non2xxConflictAdapter->sendBookingNotification('+989121234567', 112, 'non2xx-conflict');
if (empty($non2xxConflictResult['ambiguous']) || !array_key_exists('permanent_failure',$non2xxConflictResult) || $non2xxConflictResult['permanent_failure'] !== null) throw new RuntimeException('HTTP 400 with contradictory success/failure body must stay ambiguous');
foreach (array('', '   ', "bad\nvalue", "\xFF\xFE") as $badValue) {
    $check = SmsParameterValidator::validateParameters(array(array('name'=>'NAME','value'=>$badValue)));
    if ($check['ok']) throw new RuntimeException('Empty, control-character and invalid UTF-8 SMS parameters must fail validation');
}
$error114 = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>400, 'body'=>'{"status":114,"message":"طول رشته مقدار پارامتر، بیش از حد مجاز (25 کاراکتر) میباشد"}'));
$error114Result = $error114->sendBookingNotification('+989121234567', 95, 'ignored', 'booking.new.teacher', array('teacher'=>'ندا'));
if (($error114Result['permanent_failure']??'') !== 'parameter_validation' || (int)($error114Result['provider_code']??0) !== 114 || !empty($error114Result['ambiguous']) || str_contains(json_encode($error114Result, JSON_UNESCAPED_UNICODE), 'باران')) {
    throw new RuntimeException('Provider error 114 must be a permanent safe parameter-validation failure');
}
$error114HttpOk = new SmsIrAdapter($settings, static fn(string $url, array $args): array => array('code'=>200, 'body'=>'{"status":114,"message":"parameter too long"}'));
$error114OkResult = $error114HttpOk->sendBookingNotification('+989121234567', 96, 'ignored', 'booking.new.teacher', array('teacher'=>'ندا'));
if (($error114OkResult['permanent_failure']??'') !== 'parameter_validation' || (int)($error114OkResult['provider_code']??0) !== 114) {
    throw new RuntimeException('Provider error 114 in a 2xx response must be a parameter-validation failure');
}
$unicodeBoundary = SmsParameterValidator::validateParameters(array(array('name'=>'NAME','value'=>str_repeat('ب', 25))));
$unicodeTooLong = SmsParameterValidator::validateParameters(array(array('name'=>'NAME','value'=>str_repeat('ب', 26))));
if (!$unicodeBoundary['ok'] || $unicodeTooLong['ok']) {
    throw new RuntimeException('SMS parameter length must count Persian Unicode characters at the 25 character boundary');
}

echo "SMS.ir adapter unit passed\n";
