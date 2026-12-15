<?php
require_once dirname(__DIR__).'/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once dirname(__DIR__).'/src/Integrations/Notifications/NotificationCatalogue.php';

use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

$expect=static function(string $event,string $task):void{
    if(NotificationCatalogue::taskKey($event)!==$task)throw new RuntimeException($event.' was not assigned to '.$task);
};
foreach(array('enrolment_booking','classes_scheduling','finance_payments','renewals','accounts_onboarding','support','system') as $task){
    if(NotificationCatalogue::task($task)===null)throw new RuntimeException('Missing task metadata for '.$task);
}
$expect('booking.confirmed.student','enrolment_booking');
$expect('post_intro.invitation.student','enrolment_booking');
$expect('lesson.reminder.student','classes_scheduling');
$expect('reschedule.change.rejected.teacher','classes_scheduling');
$expect('renewal.manual_payment_required.student','renewals');
$expect('renewal.reminder.student','renewals');
if(NotificationCatalogue::categoryPolicy('renewal.manual_payment_required.student')!=='financial')throw new RuntimeException('Task projection changed financial policy');
if(NotificationCatalogue::isMandatory('direct_term.payment_link.student')!==true)throw new RuntimeException('Task projection changed payment mandatory status');
foreach(array('post_intro.activated.teacher','payment.recovered.student','account.claim_issued.student','teacher.invitation_issued.teacher','consent.student_required.student','system.inbox_check.admin') as $removed) if(NotificationCatalogue::get($removed)!==null) throw new RuntimeException('Removed event remains in the catalogue: '.$removed);
echo "Notification task taxonomy unit passed\n";
