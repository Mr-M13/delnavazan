<?php
/** Dispatch must always close a prepared invitation with an honest terminal status. */
$root=dirname(__DIR__);
$worker=(string)file_get_contents($root.'/src/Core/Application/TeacherInvitationDeliveryWorker.php');
$repository=(string)file_get_contents($root.'/src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php');
$screen=(string)file_get_contents($root.'/src/Admin/Controller/ScreenController.php').(string)file_get_contents($root.'/src/Admin/View/TeacherWorkspaceView.php').(string)file_get_contents($root.'/src/Core/Application/TeacherWorkspaceReadService.php');
$renderer=(string)file_get_contents($root.'/src/Integrations/Notifications/DelnavazanEmailRenderer.php');
foreach(['dispatchNow','DelnavazanEmailRenderer::send','finishPreparedDelivery','delivery_preparation_failed','not_prepared','dispatch_state_unverified','return \'failed\'','recordKnownDeliveryOutcome','accepted_by_transport_outcome_unrecorded'] as $needle)if(!str_contains($worker,$needle))throw new RuntimeException('Invitation dispatch terminal-outcome regression: '.$needle);
if(str_contains($worker,'failPreparedDelivery'))throw new RuntimeException('A dispatcher must not terminalize a prepared row it did not prepare.');
if(!(strpos($worker,'delivery_preparation_failed') < strpos($worker,'DelnavazanEmailRenderer::send') && strpos($worker,'DelnavazanEmailRenderer::send') < strpos($worker,'recordKnownDeliveryOutcome($repository,$generationId,$outcome)')))throw new RuntimeException('Invitation dispatch must separate pending-only preparation failure from transport handoff and post-send outcome persistence.');
if(!str_contains($renderer,'wp_mail'))throw new RuntimeException('Invitation email transport regression: wp_mail');
foreach(['function failPreparedDelivery','delivery_failure_reason','processed_at'] as $needle)if(!str_contains($repository,$needle))throw new RuntimeException('Invitation failure persistence regression: '.$needle);
foreach(['Send invitation','invitation_dispatch_failed','invitation_dispatch_outcome_unrecorded','invitation_dispatch_state_unverified','failureNotice','The invitation was saved, but immediate dispatch could not be verified.','recorded status below is authoritative','Onboarding and invitation status'] as $needle)if(!str_contains($screen,$needle))throw new RuntimeException('Invitation admin truthfulness regression: '.$needle);
if(str_contains($screen,'no status was changed'))throw new RuntimeException('Invitation dispatch warning must not claim no status changed after issuance committed.');
echo "teacher-invitation-dispatch-regression-contract: pass\n";
