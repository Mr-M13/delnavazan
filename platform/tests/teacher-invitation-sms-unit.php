<?php
/**
 * Teacher invitation SMS unit test.
 *
 * The transactional invitation email remains fixed and carries the one-time code and claim link.
 * The SMS leg is notification-only and uses the reviewed onboarding-invitation template.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Integrations/Notifications/PhoneNumberNormalizer.php';
require_once $root . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/TeacherInvitationPresentation.php';
require_once $root . '/src/Core/Application/TeacherInvitationDeliveryWorker.php';

use Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;
use Delnavazan\Platform\Integrations\Notifications\SmsIrTemplateRegistry;

$check = static function (bool $ok, string $msg): void { if (!$ok) throw new RuntimeException('teacher-invitation-sms-unit: ' . $msg); };

$check(defined(TeacherInvitationDeliveryWorker::class . '::SMS_EVENT') && TeacherInvitationDeliveryWorker::SMS_EVENT === 'teacher.onboarding_invitation.teacher', 'the onboarding invitation SMS event is the active reviewed event');
$check(method_exists(TeacherInvitationDeliveryWorker::class, 'smsSkipReason'), 'SMS eligibility helper is present');
$check(method_exists(TeacherInvitationDeliveryWorker::class, 'smsBody'), 'SMS body helper is present');
$check(method_exists(TeacherInvitationDeliveryWorker::class, 'attemptSms'), 'SMS delivery helper is present');
$event = NotificationCatalogue::get('teacher.onboarding_invitation.teacher');
$check($event !== null, 'teacher onboarding invitation notification event exists');
$check(in_array('sms', (array)($event['channels'] ?? array()), true), 'teacher onboarding invitation offers SMS');
$check(NotificationCatalogue::producesMobileChannel('teacher.onboarding_invitation.teacher', 'sms'), 'teacher onboarding invitation has an SMS producer');
$check(!NotificationCatalogue::producesMobileChannel('teacher.onboarding_invitation.teacher', 'whatsapp'), 'teacher onboarding invitation is not a WhatsApp event');
$check(SmsIrTemplateRegistry::keyForEvent('teacher.onboarding_invitation.teacher') === 'teacher_onboarding_invitation', 'teacher onboarding invitation maps to its own SMS.ir template');
$expected = (string) (NotificationCatalogue::exactCopy('teacher.onboarding_invitation.teacher', 'sms', NotificationCatalogue::PRIMARY_LOCALE)['body'] ?? '');
$check($expected !== '' && strtr($expected, array('{{name}}' => '#NAME#')) === (string) (SmsIrTemplateRegistry::definitions()['teacher_onboarding_invitation']['body'] ?? ''), 'teacher onboarding invitation SMS body matches the reviewed catalogue copy');
$check(NotificationCatalogue::get('teacher.invitation_issued.teacher') === null, 'the retired teacher invitation event remains removed');
$check(!NotificationCatalogue::producesMobileChannel('teacher.invitation_issued.teacher', 'sms'), 'the retired invitation event has no SMS producer');
$presentation = file_get_contents($root . '/src/Integrations/Notifications/TeacherInvitationPresentation.php');
$check($presentation !== false && str_contains($presentation, "validate(self::SUBJECT, self::BODY)"), 'teacher invitation email uses the fixed validated onboarding presentation');
$check(!str_contains($presentation, 'activeCopy') && !str_contains($presentation, 'teacher.invitation_issued.teacher'), 'teacher invitation email does not read the notification catalogue');
$skip = new ReflectionMethod(TeacherInvitationDeliveryWorker::class, 'smsSkipReason');
$skip->setAccessible(true);
$check($skip->invoke(null, '', 'IR', true) === 'no_phone', 'empty phone is skipped');
$check($skip->invoke(null, '09121234567', 'IR', true) === null, 'Iranian phone is eligible');
$check($skip->invoke(null, '09121234567', 'IR', false) === 'sms_ir_not_configured', 'unconfigured SMS.ir is skipped');
$check($skip->invoke(null, '+61400123997', 'AU', true) === 'non_iranian', 'non-Iranian destination is skipped');

echo "teacher-invitation-sms-unit: pass\n";
