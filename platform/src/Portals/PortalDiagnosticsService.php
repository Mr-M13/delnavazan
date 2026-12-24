<?php
namespace Delnavazan\Platform\Portals;

final class PortalDiagnosticsService {
    private bool $failed = false;

    public function summary():array {
        global $wpdb;
        $p = $wpdb->prefix . 'dzn_';
        $this->failed = false;
        $rows = function (string $sql) use ($wpdb): ?array {
            $result = $wpdb->get_results($sql, ARRAY_A);
            if (!is_array($result) || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
                $this->failed = true;
                return null;
            }
            return $result;
        };
        $count = function (string $sql) use ($wpdb): ?int {
            $value = $wpdb->get_var($sql);
            if ($value === null || !is_numeric($value) || (isset($wpdb->last_error) && (string) $wpdb->last_error !== '')) {
                $this->failed = true;
                return null;
            }
            return (int) $value;
        };
        $summary = array(
            'capabilities_by_purpose_state' => $rows("SELECT purpose,state,COUNT(*) total FROM {$p}portal_public_capabilities GROUP BY purpose,state"),
            'live_generations' => $rows("SELECT lesson_id,purpose,generation FROM {$p}portal_public_capabilities WHERE active_slot=1 AND state='active'"),
            'expired_not_rotated' => $count("SELECT COUNT(*) FROM {$p}portal_public_capabilities WHERE state='active' AND expires_at<=UTC_TIMESTAMP()"),
            'redemptions_by_outcome' => $rows("SELECT purpose,action_state,COUNT(*) total FROM {$p}portal_public_action_events GROUP BY purpose,action_state"),
            'refusals_by_reason' => $rows("SELECT reason_code,COUNT(*) total FROM {$p}portal_public_capability_commands WHERE result_state='refused' GROUP BY reason_code"),
            'action_refusals_by_reason' => $rows("SELECT outcome_reason_code,COUNT(*) total FROM {$p}portal_public_action_events WHERE action_state='refused' GROUP BY outcome_reason_code"),
            'denials_by_surface_reason' => $rows("SELECT surface,reason_code,COUNT(*) total FROM {$p}portal_access_denials GROUP BY surface,reason_code"),
            'refusals_by_surface' => $rows("SELECT 'portal_capability_admin' surface,operation,reason_code,COUNT(*) total FROM {$p}portal_public_capability_commands WHERE result_state='refused' GROUP BY operation,reason_code"),
            // §12/§15.8: a confirmed claim with no recorded terminal outcome past the declared delegation
            // lease bound is the first-class abandoned-claim count; a lease inside the bound is in flight.
            'confirmed_unresolved' => $count("SELECT COUNT(*) FROM {$p}portal_public_action_events c WHERE c.action_state='confirmed_submitting' AND c.occurred_at < DATE_SUB(UTC_TIMESTAMP(),INTERVAL " . PortalRule::DELEGATION_LEASE_SECONDS . " SECOND) AND NOT EXISTS (SELECT 1 FROM {$p}portal_public_action_events t WHERE t.capability_id=c.capability_id AND t.confirmation_digest=c.confirmation_digest AND t.action_state IN ('submitted','refused'))"),
            'delegations_in_flight' => $count("SELECT COUNT(*) FROM {$p}portal_public_action_events WHERE action_state='delegating' AND occurred_at > DATE_SUB(UTC_TIMESTAMP(),INTERVAL " . PortalRule::DELEGATION_LEASE_SECONDS . " SECOND)"),
            'delegations_abandoned' => $count("SELECT COUNT(*) FROM {$p}portal_public_action_events d WHERE d.action_state='delegating' AND d.occurred_at <= DATE_SUB(UTC_TIMESTAMP(),INTERVAL " . PortalRule::DELEGATION_LEASE_SECONDS . " SECOND) AND NOT EXISTS (SELECT 1 FROM {$p}portal_public_action_events t WHERE t.capability_id=d.capability_id AND t.confirmation_digest=d.confirmation_digest AND t.action_state IN ('submitted','refused'))"),
            'access_denials' => $count("SELECT COUNT(*) FROM {$p}portal_access_denials"),
            'public_actions_enabled' => (string) get_option(PortalRule::PUBLIC_ACTION_OPTION, '') === PortalRule::PUBLIC_ACTION_ENABLED_VALUE,
            'structural_invariants' => array('provider_calls' => PortalRule::PROVIDER_CALLS, 'outbox_writes' => PortalRule::OUTBOX_WRITES, 'theme_writes' => PortalRule::THEME_WRITES),
        );
        $summary['available'] = !$this->failed;
        return $summary;
    }
}
