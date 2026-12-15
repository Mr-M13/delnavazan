<?php
/**
 * Teacher invitation SMS retirement unit test.
 *
 * Teacher invitation SMS was removed from the notification system. The transactional teacher
 * invitation email remains; this unit proves the SMS methods and catalogue event are gone.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/TeacherInvitationPresentation.php';
require_once $root . '/src/Core/Application/TeacherInvitationDeliveryWorker.php';

use Delnavazan\Platform\Core\Application\TeacherInvitationDeliveryWorker;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

$check = static function (bool $ok, string $msg): void { if (!$ok) throw new RuntimeException('teacher-invitation-sms-unit: ' . $msg); };

$check(!method_exists(TeacherInvitationDeliveryWorker::class, 'smsSkipReason'), 'SMS eligibility helper is retired');
$check(!method_exists(TeacherInvitationDeliveryWorker::class, 'smsBody'), 'SMS body helper is retired');
$check(NotificationCatalogue::get('teacher.invitation_issued.teacher') === null, 'teacher invitation notification event is removed');
$check(!NotificationCatalogue::producesMobileChannel('teacher.invitation_issued.teacher', 'sms'), 'teacher invitation has no SMS producer');
$presentation = file_get_contents($root . '/src/Integrations/Notifications/TeacherInvitationPresentation.php');
$check($presentation !== false && str_contains($presentation, "validate(self::SUBJECT, self::BODY)"), 'teacher invitation email uses the fixed validated onboarding presentation');
$check(!str_contains($presentation, 'activeCopy') && !str_contains($presentation, 'teacher.invitation_issued.teacher'), 'teacher invitation email no longer reads the notification catalogue');

echo "teacher-invitation-sms-unit: pass\n";
