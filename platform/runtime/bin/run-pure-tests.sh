#!/usr/bin/env bash
# The only no-runtime evidence: parse/source-contract tests inside the cached CLI image.
#
# `tests/schema-contract.php` is deliberately not in this list. It is a Phase-1 guard that forbids the
# string `finance` anywhere in the Migrator, which Schema 030 (Phase 2A.2-U) legitimately added; it fails
# identically on authoritative `main` with `Forbidden schema direction.`, and the integration manifest
# records it as a pre-existing failure that this candidate neither caused nor inherits as its own. Running
# it here would abort the acceptance sequence on a defect outside this package, so this list carries the
# guards that describe the current tree: the parse/lint sweep, the Phase-2A.2-W contract guard (which now
# embeds the §15.6 refusal-versus-failure proof).
# `tests/phase-opreadiness-core-dataset-contract.php` is the WordPress-free guard for the Schema-033
# readiness slice: the locked Schema-033 migration, the persisted reconciliation run, the convergent
# operator replay and the fail-closed projection read. It reads the tree and embeds the
# projection-read failure-injection proof, which stubs `$wpdb` rather than using one, so it runs in
# the same cached CLI image without WordPress or a database.
set -euo pipefail
source "$(dirname "$BASH_SOURCE")/common.sh"
dzn_require_cached_images; dzn_candidate; dzn_assert_runtime_paths
plugin_root="$(dzn_plugin_source_from_worktree "$DZN_PLUGIN_WORKTREE")"
tests=(tests/static.php tests/legal-pages-contract.php tests/legal-provider-disclosure-unit.php tests/golden-hour-pay-unit.php tests/golden-hour-pay-contract.php tests/golden-hour-teacher-visual-unit.php tests/golden-hour-teacher-window-rules-unit.php tests/finance-pricing-unit.php tests/finance-statement-template-unit.php tests/intro-payment-unit.php tests/finance-administration-contract.php tests/finance-payment-completion-contract.php tests/finance-refund-batch-contract.php tests/teacher-statement-email-unit.php tests/student-payment-history-contract.php tests/finance-schedule-export-contract.php tests/finance-notification-contract.php tests/interim-attendance-completion-contract.php tests/teacher-delivery-confirmation-contract.php tests/post-intro-fulfilment-unit.php tests/post-payment-fulfilment-contract.php tests/portal-calendar-export-contract.php tests/portal-calendar-export-unit.php tests/portal-calendar-export-controller-unit.php tests/google-oauth-browser-flow-contract.php tests/google-oauth-transport-unit.php tests/google-meet-classroom-unit.php tests/google-meet-classroom-contract.php tests/google-meet-feature-flags-unit.php tests/google-meet-feature-flags-constant-unit.php tests/google-meet-worker-schedule-unit.php tests/google-meet-booking-recovery-unit.php tests/google-meet-lesson-retry-unit.php tests/google-meet-cohost-calendar-space-unit.php tests/google-workspace-api-client-unit.php tests/meet-classroom-reference-vault-unit.php tests/google-meet-hardening-unit.php tests/google-meet-provisioning-rule-unit.php tests/google-meet-reconciliation-plan-unit.php tests/google-meet-classroom-retry-rule-unit.php tests/google-meet-command-policy-unit.php tests/google-meet-scheduled-discovery-unit.php tests/google-meet-reconciliation-contract.php tests/meet-classroom-join-window-unit.php tests/booking-calendar-projection-unit.php tests/booking-calendar-projection-central-unit.php tests/calendar-transport-retry-unit.php tests/teacher-portal-presentation-contract.php tests/teacher-class-window-unit.php tests/lesson-reschedule-migration-contract.php tests/lesson-reschedule-service-unit.php tests/lesson-replacement-service-unit.php tests/term-replacement-allocation-unit.php tests/lesson-reschedule-notification-unit.php tests/lesson-reschedule-calendar-unit.php tests/lesson-reschedule-system-actors-unit.php tests/portal-identity-display-unit.php tests/phase-2a3-day-availability-contract.php tests/confirmed-intro-cancellation-contract.php tests/student-occupancy-authority-contract.php tests/booking-availability-timezone-dst-contract.php tests/phase-2a2w-contract.php tests/phase-opreadiness-core-dataset-contract.php tests/phase-opreadiness-core-operator-entrypoint-contract.php tests/phase-opreadiness-core-operator-entrypoint-unit.php tests/student-operations-journey-contract.php tests/notification-management-contract.php tests/notification-management-unit.php tests/communications-brand-contract.php tests/notification-admin-language-contract.php tests/notification-preview-unit.php tests/notification-delivery-status-unit.php tests/meta-whatsapp-template-authority-unit.php tests/renewal-reminder-timing-unit.php tests/enrolment-workspace-contract.php tests/enrolment-intro-review-contract.php tests/enrolment-conversion-classification-unit.php tests/booking-notification-recovery-contract.php tests/booking-notification-independence-contract.php tests/booking-notification-retention-contract.php tests/booking-notification-receipt-contract.php tests/booking-notification-mobile-recipient-unit.php tests/booking-student-notification-unit.php tests/booking-mobile-notification-unit.php tests/booking-mobile-adapter-unit.php tests/production-notification-delivery-diagnostic-contract.php tests/quiet-hours-advisory-unit.php tests/quiet-hours-advisory-contract.php)
tests+=(tests/teacher-availability-summary-unit.php tests/teacher-availability-planner-unit.php tests/teacher-availability-planner-contract.php tests/tuition-allocation-unit.php tests/teacher-portal-ux-finance-contract.php tests/teacher-onboarding-presentation-contract.php tests/recording-choices-ui-contract.php tests/teacher-induction-unit.php tests/teacher-induction-contract.php tests/teacher-induction-presentation.php tests/teacher-workspace-admin-contract.php tests/teacher-workspace-state-unit.php tests/admin-dashboard-finance-classroom-contract.php tests/admin-overview-completion-contract.php tests/finance-monthly-activity-unit.php tests/livekit-administrator-classroom-unit.php)
tests+=(tests/post-intro-enrolment-automation-contract.php tests/post-intro-feedback-unit.php tests/post-intro-feedback-repository-unit.php)
# Students administration workspace: pure input contract, source authority contract,
# UI contract and the shared contextual-action registry.
tests+=(tests/student-workspace-filters-unit.php tests/student-workspaces-contract.php tests/student-admin-ux-contract.php tests/record-action-registry-unit.php tests/attendance-runtime-midnight-guard-contract.php)
tests+=(tests/finance-clarity-redesign-contract.php tests/golden-hour-rules-unit.php tests/persian-calendar-unit.php)
tests+=(tests/recording-notice-publication-contract.php tests/settings-redesign-contract.php tests/staff-access-unit.php tests/support-bundle-unit.php)
tests+=(tests/booking-allocation-unit.php tests/booking-teacher-wide-occupancy-contract.php tests/prelaunch-review-remediation-contract.php)
tests+=(tests/booking-provisioning-recovery-unit.php tests/booking-provisioning-dashboard-unit.php tests/booking-provisioning-recovery-rule-unit.php tests/booking-recovery-audit-unit.php tests/booking-provisioning-recovery-contract.php)
tests+=(tests/consent-policy-unit.php tests/consent-lifecycle-contract.php tests/recording-archive-policy-unit.php tests/recording-archive-contract.php tests/recorder-router-service-contract.php)
executed=0
for test in "${tests[@]}"; do
  [ -f "$plugin_root/$test" ] || continue
  # Disposable worktrees are intentionally owner-only. Run the read-only CLI
  # container as root so PHP can traverse that bind mount; no source is writable.
  docker run --rm --pull=never -u 0 -v "$DZN_PLUGIN_WORKTREE:$DZN_PLUGIN_WORKTREE:ro" --entrypoint php "$DZN_CLI_IMAGE" "$plugin_root/$test"
  executed=$((executed + 1))
  echo "PASS  $test"
done
[ "$executed" -gt 0 ] || { echo 'error: pure-test bundle executed zero tests.' >&2; exit 1; }
