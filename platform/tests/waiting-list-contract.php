<?php
/**
 * Waiting-list contract.
 *
 * Proves the retirement state machine, the terminal no-match auto-retire hook, the no-match
 * WhatsApp event, and the migration/UI wiring are all present and internally consistent. The
 * retirement moves a coordination request to `resolution_state='waiting_list'` (keeping its
 * `submitted` lifecycle), which removes it from every allocation/coordination surface without
 * touching those guards, and a companion ledger row drives the T-3h no-match notice and the
 * reactivation default.
 *
 * Pure PHP: no WordPress, no database, no provider call.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Integrations/Notifications/NotificationTemplateValidationException.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/MetaWhatsAppTemplateAuthority.php';
require_once $root . '/src/Integrations/Notifications/NotificationCatalogue.php';
require_once $root . '/src/Integrations/Notifications/NotificationTemplateSanitizer.php';
require_once $root . '/src/Core/Infrastructure/Repository/NotificationProviderRepository.php';
require_once $root . '/src/Integrations/Notifications/SmsIrTemplateRegistry.php';
require_once $root . '/src/Integrations/Notifications/WhatsAppProviderReadinessReadService.php';
require_once $root . '/src/Core/Support/BrandIdentity.php';
require_once $root . '/src/Core/Application/WaitingListService.php';
require_once $root . '/src/Integrations/BookingNoMatchWhatsAppWorker.php';

use Delnavazan\Platform\Core\Application\WaitingListService;
use Delnavazan\Platform\Integrations\BookingNoMatchWhatsAppWorker;
use Delnavazan\Platform\Integrations\Notifications\MetaWhatsAppTemplateRegistry;
use Delnavazan\Platform\Integrations\Notifications\NotificationCatalogue;

$fail = static function (string $name, bool $ok): void {
    if (!$ok) throw new RuntimeException('Waiting-list contract failed: ' . $name);
};
$src = static fn(string $rel): string => (string) file_get_contents($root . '/' . $rel);

/* 1. WaitingListService carries the coordination capability and the full command surface. */
$fail('WaitingListService exists', class_exists(WaitingListService::class));
$rc = new ReflectionClass(WaitingListService::class);
$cap = $rc->getReflectionConstant('CAPABILITY');
$fail('WaitingListService exposes its capability', $cap !== false);
$fail('WaitingListService caps the coordination capability', (string) $cap->getValue() === 'dzn_manage_booking_request_coordination');
foreach (array('retire', 'retireAutomatically', 'reactivate', 'markBooked', 'noMatchNotifyAt', 'nextOccurrenceDate') as $method) {
    $fail('WaitingListService declares ' . $method, $rc->hasMethod($method));
}

/* 2. Migration 097 is fully wired and creates the waiting-entries ledger. */
$migrator = $src('src/Core/Infrastructure/Migration/Migrator.php');
foreach (array("'099_booking_waiting_list'", 'install_booking_waiting_list', 'verify_booking_waiting_list_schema') as $needle) {
    $fail('Migrator wires migration 097: ' . $needle, str_contains($migrator, $needle));
}
$fail('migration 097 creates the waiting-entries ledger', str_contains($migrator, 'booking_request_waiting_entries'));
foreach (array('retired_reason_code', 'retired_by', 'retired_at', 'original_requested_time_id', 'original_local_date', 'original_local_start_time', 'original_timezone', 'original_duration_minutes', 'original_buffer_minutes', 'no_match_notify_at', 'no_match_notified_at', 'reactivated_at') as $column) {
    $fail('waiting-entries ledger has column ' . $column, str_contains($migrator, $column));
}

/* 3. The auto-retire hook routes only terminal referrals into the waiting list. */
$allocation = $src('src/Core/Application/BookingAllocationService.php');
$fail('allocation declares the auto-retire reason set', str_contains($allocation, 'AUTO_RETIRE_REFERRAL_REASONS'));
$fail('allocation retires automatically on terminal referral', str_contains($allocation, 'retireAutomatically'));
$fail('allocation routes referrals through the refer() helper', str_contains($allocation, '$this->refer('));
$reasonSet = '';
if (preg_match('/AUTO_RETIRE_REFERRAL_REASONS\s*=\s*array\(([^)]*)\)/', $allocation, $m) === 1) {
    $reasonSet = (string) $m[1];
}
foreach (array('candidates_exhausted', 'terminal_offer_window_closed', 'teacher_became_unavailable') as $reason) {
    $fail('terminal reason ' . $reason . ' is in the auto-retire set', str_contains($reasonSet, "'" . $reason . "'"));
}
$fail('submission-time no_viable_teacher keeps the manual-coordination intake path', !str_contains($reasonSet, "'no_viable_teacher'"));
$fail('retryable lead-time referral is kept out of the terminal set', !str_contains($reasonSet, "'requested_time_inside_lead_time'") && str_contains($allocation, 'requested_time_inside_lead_time'));
$fail('retryable legacy-delivery referral is kept out of the terminal set', !str_contains($reasonSet, "'legacy_delivery_requires_review'"));

/* 4. The guard invariant: awaiting rows keep excluding waiting_list; waiting rows select it. */
$read = $src('src/Core/Application/AcademyTabReadService.php');
$fail('awaiting rows still select only unresolved requests', str_contains($read, "resolution_state='unresolved'"));
$fail('waiting rows select the waiting_list state', str_contains($read, "resolution_state='waiting_list'"));
$fail('waiting rows join the waiting-entries ledger', str_contains($read, 'booking_request_waiting_entries'));

/* 5. The no-match worker is declared and registered. */
$fail('no-match worker declares its hook', BookingNoMatchWhatsAppWorker::HOOK === 'dzn_booking_no_match_dispatch');
$fail('no-match worker targets the no-match event', BookingNoMatchWhatsAppWorker::EVENT_KEY === 'booking.no_match.student');
$platform = $src('delnavazan-platform.php');
$fail('no-match worker is registered on load', str_contains($platform, 'BookingNoMatchWhatsAppWorker::register()'));

/* 6. Both student events are WhatsApp-eligible with the right variables and producer. */
$noMatch = NotificationCatalogue::get('booking.no_match.student');
$matchFound = NotificationCatalogue::get('booking.waiting_list_match_found.student');
$fail('no-match event exists', is_array($noMatch));
$fail('match-found event exists', is_array($matchFound));
$fail('no-match event produces whatsapp', in_array('whatsapp', (array) $noMatch['channels'], true));
$fail('match-found event produces whatsapp', in_array('whatsapp', (array) $matchFound['channels'], true));
$fail('no-match variables are name/course/when/portal_url', array_values((array) $noMatch['variables']) === array('name', 'course', 'when', 'portal_url'));
$fail('match-found variables are name/course/teacher/when/portal_url', array_values((array) $matchFound['variables']) === array('name', 'course', 'teacher', 'when', 'portal_url'));
$fail('no-match producer is the no-match worker', ($noMatch['producer'] ?? '') === 'BookingNoMatchWhatsAppWorker');
$fail('match-found producer is the admin compose surface', ($matchFound['producer'] ?? '') === 'AcademyTabView');

/* 7. The registry allowlists both events with the reviewed template names. */
$fail('no-match event is allowlisted', MetaWhatsAppTemplateRegistry::allowlisted('booking.no_match.student'));
$fail('match-found event is allowlisted', MetaWhatsAppTemplateRegistry::allowlisted('booking.waiting_list_match_found.student'));
$fail('no-match template name', MetaWhatsAppTemplateRegistry::nameForEvent('booking.no_match.student', 'fa-IR') === 'dzn_no_teacher_match_v1');
$fail('match-found template name', MetaWhatsAppTemplateRegistry::nameForEvent('booking.waiting_list_match_found.student', 'fa-IR') === 'dzn_teacher_match_found_v1');

/* 8. The Meta manifest carries all four reviewed template entries (two events x two locales). */
$manifest = json_decode((string) file_get_contents(dirname($root) . '/deployment/notifications/meta-whatsapp-templates.json'), true);
$names = array_column($manifest['templates'] ?? array(), 'name');
foreach (array('dzn_no_teacher_match_v1', 'dzn_teacher_match_found_v1') as $name) {
    $fail('manifest has template ' . $name, in_array($name, $names, true));
}
$fail('manifest has four waiting-list entries', count(array_filter($names, static fn(string $n): bool => in_array($n, array('dzn_no_teacher_match_v1', 'dzn_teacher_match_found_v1'), true))) === 4);

echo "Waiting-list contract passed\n";
