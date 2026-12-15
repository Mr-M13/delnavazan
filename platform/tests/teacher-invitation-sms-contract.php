<?php
/**
 * Source contract for the retired teacher invitation SMS leg.
 *
 * Teacher invitation SMS was removed with the notification cleanup. The transactional invitation
 * email and its outbox state remain; no SMS helper, adapter, catalogue event or audit recorder may
 * remain on the worker or in the runtime bootstrap.
 */
$root = dirname(__DIR__);
$worker = (string) file_get_contents($root . '/src/Core/Application/TeacherInvitationDeliveryWorker.php');
$bootstrap = (string) file_get_contents($root . '/delnavazan-platform.php');
$catalogue = (string) file_get_contents($root . '/src/Integrations/Notifications/NotificationCatalogue.php');

$check = static function (bool $ok, string $msg): void { if (!$ok) throw new RuntimeException('teacher-invitation-sms-contract: ' . $msg); };

$check(str_contains($worker, 'DelnavazanEmailRenderer::send'), 'the transactional invitation email remains');
$check(str_contains($worker, 'finishPreparedDelivery'), 'the email terminal state is still recorded');
$check(!str_contains($worker, 'SmsIrAdapter'), 'the invitation SMS adapter is removed');
$check(!str_contains($worker, 'PhoneNumberNormalizer'), 'the invitation SMS phone normalisation is removed');
$check(!str_contains($worker, 'attemptSms') && !str_contains($worker, 'smsBody') && !str_contains($worker, 'smsSkipReason'), 'all invitation SMS methods are removed');
$check(!str_contains($worker, 'NotificationCatalogue'), 'the invitation worker no longer reads notification templates');
$check(str_contains($bootstrap, 'TeacherInvitationDeliveryWorker::register'), 'the email delivery worker remains registered');
$check(!str_contains($catalogue, "'teacher.invitation_issued.teacher'"), 'the invitation SMS catalogue event is removed');

echo "teacher-invitation-sms-contract: pass\n";
