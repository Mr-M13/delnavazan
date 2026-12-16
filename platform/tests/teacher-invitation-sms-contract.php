<?php
/**
 * Source contract for the teacher invitation notification-only SMS leg.
 *
 * The transactional invitation email still carries the one-time code and claim link and records
 * its terminal delivery state. SMS is a notification-only reminder that the Gmail invitation was
 * sent; it never receives the one-time secret and uses its own reviewed SMS.ir template.
 */
$root = dirname(__DIR__);
$worker = (string) file_get_contents($root . '/src/Core/Application/TeacherInvitationDeliveryWorker.php');
$bootstrap = (string) file_get_contents($root . '/delnavazan-platform.php');
$catalogue = (string) file_get_contents($root . '/src/Integrations/Notifications/NotificationCatalogue.php');
$registry = (string) file_get_contents($root . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php');

$check = static function (bool $ok, string $msg): void { if (!$ok) throw new RuntimeException('teacher-invitation-sms-contract: ' . $msg); };

$check(str_contains($worker, 'DelnavazanEmailRenderer::send'), 'the transactional invitation email remains');
$check(str_contains($worker, 'finishPreparedDelivery'), 'the email terminal state is still recorded');
$check(str_contains($worker, "SMS_EVENT='teacher.onboarding_invitation.teacher'"), 'the notification-only SMS event is wired');
$check(str_contains($worker, 'SmsIrAdapter'), 'the invitation SMS adapter is wired');
$check(str_contains($worker, 'PhoneNumberNormalizer'), 'the invitation SMS phone normalisation is wired');
$check(str_contains($worker, 'attemptSms') && str_contains($worker, 'smsBody') && str_contains($worker, 'smsSkipReason'), 'the invitation SMS helpers are present');
$check(str_contains($worker, 'sendBookingNotification'), 'the invitation SMS uses the event template adapter');
$check(str_contains($worker, 'recordSmsDelivery'), 'SMS delivery outcomes are audited');
$check(str_contains($worker, 'NotificationCatalogue'), 'the invitation SMS body is read from the reviewed catalogue');
$check(str_contains($bootstrap, 'TeacherInvitationDeliveryWorker::register'), 'the email delivery worker remains registered');
$check(!str_contains($catalogue, "'teacher.invitation_issued.teacher'"), 'the retired invitation SMS catalogue event remains removed');
$check(str_contains($catalogue, "'teacher.onboarding_invitation.teacher'"), 'the notification-only invitation SMS catalogue event is present');
$check(str_contains($registry, "'teacher_onboarding_invitation'"), 'the onboarding invitation SMS.ir template is registered');
$smsAttempt = (string) (strpos($worker, 'private static function attemptSms') !== false ? substr($worker, (int) strpos($worker, 'private static function attemptSms')) : '');
$smsBody = (string) (strpos($worker, 'private static function smsBody') !== false ? substr($worker, (int) strpos($worker, 'private static function smsBody')) : '');
$smsSection = $smsAttempt . "\n" . $smsBody;
$check($smsSection !== '' && !str_contains($smsSection, 'claimUrl') && !str_contains($smsSection, "'secret'") && !str_contains($smsSection, 'invitation_code'), 'the SMS leg never carries the one-time claim link or code');

echo "teacher-invitation-sms-contract: pass\n";
