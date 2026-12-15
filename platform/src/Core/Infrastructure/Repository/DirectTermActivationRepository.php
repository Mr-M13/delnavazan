<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Persistence for the direct-Term renewal activation automation.
 *
 * This repository holds only automation workflow state (the lease/retry dispatch jobs) plus the
 * read-only commercial lookups the activation needs (entitlement and purchase). Canonical
 * Enrolment, Term, Lesson, schedule, claim, funding-plan and recurring-enrolment truth remain owned
 * by their existing authorities; nothing here writes those tables.
 */
final class DirectTermActivationRepository {
    private string $p;

    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    public function begin(): void { global $wpdb; $wpdb->query('START TRANSACTION'); }
    public function commit(): void { global $wpdb; $wpdb->query('COMMIT'); }
    public function rollback(): void { global $wpdb; $wpdb->query('ROLLBACK'); }

    public function entitlement(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_entitlements WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function purchase(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_purchases WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function offer(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_offers WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function term(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}terms WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function job(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}direct_term_activation_jobs WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function activeJobForEntitlement(int $entitlementId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}direct_term_activation_jobs WHERE entitlement_id=%d" . ($lock ? ' FOR UPDATE' : ''), $entitlementId));
    }

    public function insertJob(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->p . 'direct_term_activation_jobs', $data) === false) throw new \RuntimeException('direct_term_activation_job_persistence_failed');
        return (int) $wpdb->insert_id;
    }

    public function updateJob(int $id, array $changes): void {
        global $wpdb;
        if ($wpdb->update($this->p . 'direct_term_activation_jobs', $changes, array('id' => $id)) === false) throw new \RuntimeException('direct_term_activation_job_update_failed');
    }

    /** @return list<object> */
    public function dueJobs(int $limit = 10): array {
        global $wpdb;
        $limit = max(1, min(50, $limit));
        $now = gmdate('Y-m-d H:i:s');
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}direct_term_activation_jobs
             WHERE (state IN ('queued','retryable') AND (next_attempt_at IS NULL OR next_attempt_at<=%s))
                OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s)
             ORDER BY id LIMIT {$limit}",
            $now, $now
        )) ?: array();
    }

    public function claimJob(int $id, string $leaseDigest, string $now, string $leaseUntil): bool {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}direct_term_activation_jobs
             SET state='running',attempt_count=attempt_count+1,lease_token_digest=%s,lease_expires_at=%s,updated_at=%s
             WHERE id=%d AND (state IN ('queued','retryable') OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s))",
            $leaseDigest, $leaseUntil, $now, $id, $now
        ));
        return $changed === 1;
    }

    public function requeueJob(int $id, string $now): bool {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}direct_term_activation_jobs
             SET state='queued',attempt_count=0,next_attempt_at=%s,last_error_code=NULL,last_error_detail=NULL,
                 lease_token_digest=NULL,lease_expires_at=NULL,updated_at=%s
             WHERE id=%d AND state IN ('failed','retryable') AND lease_token_digest IS NULL",
            $now, $now, $id
        ));
        return $changed === 1;
    }

    public function releaseJob(int $id, string $state, array $changes, ?string $leaseDigest = null): void {
        global $wpdb;
        $changes = array_merge($changes, array(
            'state' => $state,
            'lease_token_digest' => null,
            'lease_expires_at' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        $where = array('id' => $id);
        if ($leaseDigest !== null) $where['lease_token_digest'] = $leaseDigest;
        $updated = $wpdb->update($this->p . 'direct_term_activation_jobs', $changes, $where);
        if ($updated === false) throw new \RuntimeException('direct_term_activation_job_release_failed');
        if ($leaseDigest !== null && $updated !== 1) throw new \RuntimeException('direct_term_job_lease_lost');
    }

    /** @return list<object> */
    public function failedJobs(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        return $wpdb->get_results(
            "SELECT j.*,t.reference_code term_reference,e.reference_code enrolment_reference,
                    COALESCE(NULLIF(s.display_name,''),'Learner') learner_name
               FROM {$this->p}direct_term_activation_jobs j
               LEFT JOIN {$this->p}terms t ON t.id=j.term_id
               LEFT JOIN {$this->p}enrolments e ON e.id=t.enrolment_id
               LEFT JOIN {$this->p}students s ON s.id=e.student_id
              WHERE j.state IN ('failed','retryable')
              ORDER BY j.id DESC LIMIT {$limit}"
        ) ?: array();
    }
}
