<?php
/** Authorised failed-booking-notification recovery contract. */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
$service = $read('src/Core/Application/BookingNotificationRecoveryService.php');
$ambiguity = $read('src/Core/Application/NotificationHandoffAmbiguity.php');
$mobileDispatcher = $read('src/Integrations/BookingNotificationMobileDispatcher.php');
$metaAdapter = $read('src/Integrations/MetaWhatsAppAdapter.php');
$smsAdapter = $read('src/Integrations/SmsIrAdapter.php');
$postIntroAdmin = $read('src/Core/Application/PostIntroNotificationAdministrationService.php');
$allocationWorker = $read('src/Integrations/BookingAllocationNotificationWorker.php');
$relevance = $read('src/Core/Application/BookingNotificationRelevance.php');
$recipient = $read('src/Core/Application/BookingNotificationRecipient.php');
$worker = $read('src/Integrations/BookingStudentNotificationWorker.php');
$repository = $read('src/Core/Infrastructure/Repository/BookingTeacherResponseRepository.php');
$controller = $read('src/Admin/Controller/EnrolmentWorkspaceController.php');
$view = $read('src/Admin/View/EnrolmentWorkspaceView.php');
$readModel = $read('src/Core/Application/EnrolmentWorkspaceReadService.php');
$expect = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };

$expect(str_contains($service, "CAPABILITY='dzn_operate_notification_dispatch'") && str_contains($service, 'current_user_can'), 'Recovery must be capability-gated.');
$expect(str_contains($service, 'notificationForUpdate') && str_contains($service, "state!=='failed'") && str_contains($service, 'BookingNotificationRelevance::isStillRelevant') && str_contains($service, 'BookingNotificationRecipient::email'), 'Recovery must lock, revalidate relevance and resolve the current recipient.');
$expect(str_contains($service, 'auditByDigest') && str_contains($service, 'insertAudit') && str_contains($service, "'queued'") && str_contains($service, 'notification_not_retryable') && str_contains($service, 'invitation_stale') && str_contains($service, 'recipient_contact_unusable'), 'Recovery must be idempotent, audited and refuse stale/unusable recipients.');
$expect(str_contains($service, 'NotificationHandoffAmbiguity::permitsManualRequeue') && str_contains($service, 'notification_ambiguity_review_required'), 'Ordinary recovery must refuse unknown/ambiguous or unproven legacy hand-offs for Level 3 review.');
$expect(str_contains($ambiguity, 'outcome_unknown') && str_contains($ambiguity, 'mobile_unknown') && str_contains($ambiguity, 'mobile_retryable') && str_contains($ambiguity, "'ambiguous'") && str_contains($ambiguity, "'conflicting'") && str_contains($ambiguity, "'unconfirmed'") && str_contains($ambiguity, 'function combine('), 'The shared ambiguity predicate must cover normalized/legacy/provider-diagnostic unknown codes and preserve secondary diagnostic evidence.');
$expect(str_contains($mobileDispatcher, "'state' => 'unknown'") && str_contains($mobileDispatcher, "'ambiguous' => true") && str_contains($mobileDispatcher, 'receipt_persistence_failed'), 'The mobile dispatcher must normalize unknown outcomes and surface receipt failures.');
$expect(str_contains($metaAdapter, 'receipt_persistence_failed') && str_contains($metaAdapter, 'catch(\\Throwable $error){$receiptFailure=true;}') && str_contains($metaAdapter, 'provider_acknowledgement_unconfirmed'), 'Meta acceptance requires a valid message id; receipt-write failure after acceptance must stay accepted and surface the failure.');
$expect(str_contains($smsAdapter, '$ambiguousStatus') && str_contains($smsAdapter, 'provider_status_ambiguous') && str_contains($smsAdapter, 'provider_response_conflicting') && str_contains($smsAdapter, 'provider_response_unconfirmed') && str_contains($smsAdapter, 'providerStructuredErrorCode') && str_contains($smsAdapter, "array(false,0,'0')"), 'SMS.ir ambiguous statuses, conflicting 2xx evidence and unrecognized outcomes must stay unknown; structured 2xx evidence is evaluated before 114 refusal and only explicit rejections are terminal.');
$expect(str_contains($ambiguity, 'hasPositiveRetryEvidence') && str_contains($ambiguity, 'permitsManualRequeue') && str_contains($ambiguity, 'requeued_after_verified_sms_114_refusal') && str_contains($worker, 'hasPositiveRetryEvidence') && str_contains($worker, "'refused_'.") && str_contains($allocationWorker, 'hasPositiveRetryEvidence'), 'Legacy booking retries must require explicit positive retry evidence and preserve diagnostic codes.');
$expect(str_contains($worker, '$emailUnknown=true') && str_contains($worker, 'if(!$accepted){$accepted=false;$emailUnknown=true;}') && str_contains($worker, 'email_outcome_unknown') && str_contains($worker, 'NotificationHandoffAmbiguity::combine('), 'Student worker mail exceptions/false returns must persist a recognized unknown email outcome even with SMS parameter validation.');
$expect(str_contains($allocationWorker, 'email_outcome_unknown') && str_contains($allocationWorker, 'if(!$accepted){$accepted=false;$emailUnknown=true;}') && str_contains($allocationWorker, 'NotificationHandoffAmbiguity::combine('), 'Allocation worker mail exceptions/false returns must persist a recognized unknown email outcome even with SMS parameter validation.');
$expect(str_contains($postIntroAdmin, 'permitsManualRequeue') && str_contains($postIntroAdmin, 'notification_ambiguity_review_required'), 'Post-intro resend/reminder must refuse ambiguous or unproven legacy hand-offs for Level 3 review.');
$expect(str_contains($service, 'updateNotification') && !str_contains($service, 'transitionDelivery') && !str_contains($service, 'closeRequest'), 'Recovery must never change booking or Teacher delivery state.');
$expect(str_contains($relevance, "pending_request") && str_contains($relevance, "cancelled") && str_contains($relevance, "teacher_declined") && str_contains($relevance, "'confirmed'"), 'The shared relevance rule must cover pending, cancelled and declined invitations.');
$expect(str_contains($recipient, 'student_account_email') && str_contains($recipient, 'student_email') && str_contains($recipient, 'teacher_email'), 'Recipient resolution must prefer current canonical contact while retaining legacy fallback.');
$expect(str_contains($worker, 'BookingNotificationRelevance::isStillRelevant') && str_contains($worker, 'BookingNotificationRecipient::email') && !str_contains($worker, 'transitionDelivery('), 'Worker must use shared relevance/recipient rules and never mutate delivery state.');
$expect(str_contains($repository, 'notificationForUpdate') && str_contains($repository, 'auditByDigest') && str_contains($repository, 'insertAudit') && str_contains($repository, 'student_account_email'), 'Recovery persistence seams are missing.');
$expect(str_contains($controller, "'recover_booking_notification'") && str_contains($view, 'Recover notification') && str_contains($readModel, 'recovery_available'), 'Admin workspace recovery action is missing.');
echo "Booking notification recovery contract passed\n";
