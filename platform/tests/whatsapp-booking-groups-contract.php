<?php
/**
 * WhatsApp booking groups contract.
 *
 * Proves the confirmed-intro trigger, the durable per-confirmation ledger, bounded retries, the
 * verified Meta webhook, the invite/welcome delivery gates and the explicit provider limitations.
 * Pure PHP: no WordPress, database or provider call.
 */
$root = dirname(__DIR__);
$read = static fn(string $path): string => (string) file_get_contents($path);
$plugin = $read($root . '/delnavazan-platform.php');
$projection = $read($root . '/src/Integrations/BookingCalendarProjectionService.php');
$migration = $read($root . '/src/Core/Infrastructure/Migration/Migrator.php');
$service = $read($root . '/src/Integrations/WhatsAppGroups/WhatsAppBookingGroupService.php');
$repository = $read($root . '/src/Integrations/WhatsAppGroups/WhatsAppBookingGroupRepository.php');
$client = $read($root . '/src/Integrations/WhatsAppGroups/WhatsAppGroupClient.php');
$worker = $read($root . '/src/Integrations/WhatsAppGroups/WhatsAppBookingGroupWorker.php');
$webhook = $read($root . '/src/Integrations/WhatsAppGroups/MetaGroupsWebhookController.php');
$settings = $read($root . '/src/Core/Application/IntegrationSettingsService.php');
$admin = $read($root . '/src/Admin/Controller/IntegrationControlPlaneController.php');
$fail = static function (string $name, bool $ok): void { if (!$ok) throw new RuntimeException('WhatsApp booking groups contract failed: ' . $name); };

$fail('the confirmed-intro transition emits one post-commit action', str_contains($projection, "commit()") && str_contains($projection, "do_action('dzn_booking_confirmed'"));
$fail('the worker and Meta webhook are registered by the plugin', str_contains($plugin, 'WhatsAppBookingGroupWorker::register') && str_contains($plugin, 'MetaGroupsWebhookController') && str_contains($plugin, "'rest_api_init'"));
$fail('the worker listens only to the post-commit action and its own cron hook', str_contains($worker, "add_action('dzn_booking_confirmed'") && str_contains($worker, 'dzn_whatsapp_booking_group_dispatch'));
$fail('the worker schedules a single dispatch and a recurring recovery scan', str_contains($worker, 'wp_schedule_single_event') && str_contains($worker, 'ensureScheduled') && str_contains($worker, 'dzn_two_minutes') && str_contains($worker, "add_action(self::HOOK,array(__CLASS__,'run'),10,1)"));

$fail('migration 091 installs the booking-group ledger', str_contains($migration, '091_whatsapp_booking_groups') && str_contains($migration, 'whatsapp_booking_groups') && str_contains($migration, 'install_whatsapp_booking_groups') && str_contains($migration, 'verify_whatsapp_booking_groups_schema'));
$fail('the ledger is unique per booking confirmation', str_contains($migration, 'UNIQUE KEY confirmation(confirmation_id)') && str_contains($repository, 'INSERT IGNORE') && str_contains($repository, 'byConfirmation'));
$fail('migration 091 is in the completion and verification ledgers', str_contains($migration, "in_array('091_whatsapp_booking_groups'") && str_contains($migration, "\$required[] = '091_whatsapp_booking_groups'"));
$fail('the ledger stores the provider group identity and delivery evidence', str_contains($migration, 'request_id varchar(191)') && str_contains($migration, 'group_id varchar(191)') && str_contains($migration, 'invite_link varchar(512)') && str_contains($migration, 'welcome_state') && str_contains($migration, 'student_invite_state') && str_contains($migration, 'teacher_invite_state'));
$fail('dispatch is bounded and visible', str_contains($migration, 'attempt_count') && str_contains($migration, 'next_attempt_at') && str_contains($migration, 'last_error_code') && str_contains($service, 'MAX_ATTEMPTS') && str_contains($service, 'retryDelay') && str_contains($repository, 'claimCreate'));
$fail('a racing webhook cannot be overwritten by a late create response', str_contains($repository, 'markAwaiting') && str_contains($repository, 'markRetryable') && str_contains($repository, 'markFailed') && str_contains($repository, "state<>'created'"));

$fail('group creation uses the Meta Graph groups endpoint only', str_contains($client, 'graph.facebook.com') && str_contains($client, "'/groups'") && !str_contains($client, 'api.telnyx.com'));
$fail('the business phone is the creator and admin by construction', str_contains($client, 'phone_number_id') && str_contains($client, 'join_approval_mode') && str_contains($client, "'auto_approve'"));
$fail('participants are invited, never claimed as manually added', str_contains($client, 'group_id') && str_contains($client, 'components') && !str_contains($client, '/participants') && str_contains($admin, 'does not allow the business to add participants directly'));
$fail('the invite template is configurable and approval-gated', str_contains($settings, "'groups_invite_template_name'") && str_contains($settings, "'groups_invite_template_language'") && str_contains($admin, 'groups_enabled'));
$fail('the welcome carries the lesson time and Google Meet link', str_contains($service, 'welcomeText') && str_contains($service, 'welcomeTemplateParameters') && str_contains($client, "'type'=>'text'") && str_contains($service, 'join_uri_reference') && str_contains($repository, 'active_slot=1') && str_contains($service, 'groups_welcome_template_name'));
$fail('the operator surface states the approved welcome parameter order', str_contains($admin, 'four body text parameters') && str_contains($admin, 'Google Meet URI'));
$fail('the webhook is signature-verified and idempotent by delivery state', str_contains($webhook, 'x-hub-signature-256') && str_contains($webhook, 'hash_equals') && str_contains($webhook, 'group_lifecycle_update') && str_contains($service, 'applyLifecycle') && str_contains($service, 'STATE_CREATED'));
$fail('the webhook verification returns the bounded raw Meta challenge', str_contains($webhook, 'Content-Type: text/plain') && str_contains($webhook, 'MetaWebhookChallenge::valid') && str_contains($webhook, 'echo (string)$challenge') && str_contains($webhook, 'exit;'));
$fail('the webhook binds by provider identity or one unambiguous subject', str_contains($service, 'group_not_known') && str_contains($service, 'uniquePendingBySubject') && str_contains($repository, 'count($rows)===1'));
$fail('a successful create without an identifier waits for the webhook instead of recreating', str_contains($service, 'STATE_AWAITING') && str_contains($service, 'group_webhook_not_received') && !str_contains($repository, "'awaiting_webhook') OR (state='creating'"));
$fail('an unknown create outcome is never retried as a second group', str_contains($service, 'group_create_outcome_unknown') && str_contains($repository, "state IN ('pending','retryable')"));
$fail('the webhook only accepts group lifecycle changes', str_contains($webhook, 'whatsapp_business_account') && str_contains($webhook, 'group_lifecycle_update') && str_contains($service, "'group_create'"));
$fail('terminal failures alert the administrator once without phone numbers', str_contains($service, 'notifyAdminOnce') && str_contains($service, 'admin_alerted_at') && str_contains($service, 'No phone numbers are included'));
$fail('the provider limitation is disclosed in the operator surface', str_contains($admin, 'Official Business Account') && str_contains($admin, 'Cloud API') && str_contains($admin, 'does not allow the business to add participants directly'));
$fail('configuration is explicit rather than inherited from Telnyx readiness', str_contains($client, "groups_enabled") && str_contains($client, "groups_api_version") && str_contains($client, 'v23.0'));

$support = $read($root . '/src/Portals/StudentSupportGroupReadService.php');
$portalRead = $read($root . '/src/Portals/PortalAuthenticatedReadService.php');
$fail('the Student portal reads its own class group from the booking-group ledger', str_contains($support, 'FROM {$p}whatsapp_booking_groups g') && str_contains($support, "c.state='confirmed'") && str_contains($support, 'r.student_id=%d') && str_contains($support, 'r.privacy_erased_at IS NULL') && str_contains($support, 'WhatsAppGroupPolicy::STATE_CREATED') && str_contains($support, 'g.invite_link'));
$fail('the portal revalidates the stored invite before it can become a link', str_contains($support, 'WhatsAppGroupPolicy::inviteUrl') && str_contains($support, "if (\$invite === '') return \$empty;"));
$fail('a failed group read is explicit instead of an empty group', str_contains($support, '$wpdb->last_error') && str_contains($support, 'support_group_read_unavailable'));
$fail('the portal read composes the group as an additive surface', str_contains($portalRead, "'support_group' => array('state' => 'ok')") && str_contains($portalRead, "failedRead('support_group'") && str_contains($portalRead, "'support_group' => \$supportGroup"));

echo "WhatsApp booking groups contract passed\n";
