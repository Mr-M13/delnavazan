<?php
$root=dirname(__DIR__);
$service=file_get_contents($root.'/src/Core/Application/IntegrationControlPlaneReadService.php');
$controller=file_get_contents($root.'/src/Admin/Controller/IntegrationControlPlaneController.php');
$settings=file_get_contents($root.'/src/Core/Application/IntegrationSettingsService.php');
$mail=file_get_contents($root.'/src/Integrations/WordPressMailSettings.php');
$runner=file_get_contents($root.'/src/Integrations/IntegrationTestRunner.php');
$meta=file_get_contents($root.'/src/Integrations/MetaWhatsAppAdapter.php');
$google=file_get_contents($root.'/src/Integrations/GoogleOAuthController.php');
$projection=file_get_contents($root.'/src/Integrations/GoogleCalendarProjectionService.php');
$menu=file_get_contents($root.'/src/Admin/Controller/Menu.php');
foreach(array('dzn_view_diagnostics','dzn_notification_transport_bindings','teacher_invitation.delivery_requested','GoogleOAuthController::configured()','not_configured','invitation_delivery_verified','configured_unverified','dzn_teacher_invitation_email_transport_configured','authorized_redirect_uri','GoogleWorkspaceOAuthService::callbackUrl()') as $needle){
    if(strpos($service,$needle)===false)throw new RuntimeException('Control plane service contract missing '.$needle);
}
if ( strpos( $service, "\$outboxTable=\$wpdb->prefix.'dzn_platform_outbox';" ) === false
    || strpos( $service, "\$outboxTable=\$wpdb->prefix.'platform_outbox';" ) !== false ) {
    throw new RuntimeException( 'Invitation diagnostics must query the namespaced platform outbox table.' );
}
foreach(array('dzn_notifications','dzn_notification_deliveries','NotificationRuntimeFactory','$notificationStates','delivery_states') as $needle)if(strpos($service,$needle)!==false)throw new RuntimeException('Notification diagnostics must be owned by NotificationDiagnosticsReadService, not duplicated in '.$needle);
if(strpos($service,'countStates')===false)throw new RuntimeException('Safe google projection aggregate count helper missing');
if(strpos($service,'NotificationDiagnosticsReadService()')!==false||strpos($service,'new NotificationDiagnosticsReadService')!==false)throw new RuntimeException('Integration control-plane service must not expose a second notification diagnostics projection');
foreach(array('Provider configuration and readiness','Credentials stored','Advanced provider controls','Last explicit verification') as $needle)if(strpos($controller,$needle)===false)throw new RuntimeException('Integration card presentation missing '.$needle);
if(strpos($service,'recipient_contact_envelope')!==false||strpos($service,'provider_event_reference_digest')!==false)throw new RuntimeException('Integration diagnostics must not expose sensitive notification fields');
foreach(array('current_user_can','IntegrationControlPlaneReadService::READ_CAPABILITY','Send explicit test','dzn_integration_settings_save','dzn_integration_settings_test','check_admin_referer','manage_options','run_test','dzn_integration_test_') as $needle){
    if(strpos($controller,$needle)===false)throw new RuntimeException('Control plane screen contract missing '.$needle);
}
foreach(array('Safe SMTP runtime evidence','Effective Host','SMTPAutoTLS','TLS verify_peer_name','TLS peer_name','phpmailer_init callbacks','Redacted SMTP protocol trace','payload redacted') as $needle)if(strpos($controller.$runner,$needle)===false)throw new RuntimeException('Safe SMTP runtime evidence contract missing '.$needle);
foreach(array('openssl_encrypt','aes-256-gcm','wp_salt','WhatsApp (Meta Cloud API)','no-reply@delnavazan.com') as $needle)if(strpos($settings.$controller.$mail,$needle)===false)throw new RuntimeException('Integration secret/provider contract missing '.$needle);
foreach(array('wp_mail','Delnavazan TEST','meta_whatsapp_configuration_incomplete','test_template_not_approved','accounts.google.com/.well-known/openid-configuration','google_provider_refused_http_','google_transport_dns_failed','google_transport_tls_failed','google_transport_timeout','destination_invalid') as $needle)if(strpos($runner,$needle)===false)throw new RuntimeException('Explicit provider test contract missing '.$needle);
foreach(array('graph.facebook.com','Authorization','Bearer','messaging_product','recipient_type') as $needle)if(strpos($meta,$needle)===false)throw new RuntimeException('Meta adapter contract missing '.$needle);
if(strpos($meta,'api.telnyx.com')!==false)throw new RuntimeException('Meta adapter must not reference Telnyx');
foreach(array('dzn-integration-email','dzn-integration-whatsapp','dzn-integration-sms','dzn-integration-google','dzn-integration-chatgpt-ads','dzn-integration-meta-pixel','dzn-integrations') as $needle)if(strpos($menu,$needle)===false)throw new RuntimeException('Settings integration workflow missing '.$needle);
foreach(array("'meta_pixel'=>array('pixel_id'=>'text','enabled'=>'text')","if(\$provider==='meta_pixel')") as $needle)if(strpos($settings,$needle)===false)throw new RuntimeException('Meta Pixel provider contract missing '.$needle);
foreach(array('dzn_meta_pixel_save','dzn_meta_pixel_test','metaPixelSettings','Validate configuration (local only)','dzn_marketing_consent=accepted','affirmative consent') as $needle)if(strpos($controller,$needle)===false)throw new RuntimeException('Meta Pixel settings contract missing '.$needle);
if(strpos($mail,'isSMTP()')===false||strpos($mail,"'wp_mail_from'")===false)throw new RuntimeException('Email settings are not bound to WordPress mail');
foreach(array('admin_post_dzn_google_connect','admin_post_dzn_google_disconnect','admin_post_dzn_google_calendar_sync','teacherForPrincipalUser','dzn_google_connect','dzn_google_disconnect','dzn_google_calendar_sync','pendingCalendarMappingsForTeacher','ProviderProjectionWorkerContext') as $needle)if(strpos($google.$controller,$needle)===false)throw new RuntimeException('Legacy Google compatibility surface missing '.$needle);
foreach(array('dzn_meet_connect','dzn_meet_disconnect','dzn_meet_revoke','organizer_classroom','recording_alerts') as $needle)if(strpos($controller.$service,$needle)===false)throw new RuntimeException('Central Google Workspace classroom contract missing '.$needle);
foreach(array('ProviderIntegrationService','schedule_version_id','acknowledgeCalendarProjection') as $needle)if(strpos($projection,$needle)===false)throw new RuntimeException('Google Calendar projection authority contract missing '.$needle);
echo "Integration control plane contract passed\n";
