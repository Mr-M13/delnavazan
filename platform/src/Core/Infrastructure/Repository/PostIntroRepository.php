<?php
namespace Delnavazan\Platform\Core\Infrastructure\Repository;

/**
 * Persistence for the post-introductory continuation automation.
 *
 * This repository deliberately holds only automation workflow state. Canonical Lesson,
 * Enrolment, Term, commercial, continuation and provider truth remain owned by their existing
 * authorities; nothing here writes those tables.
 */
final class PostIntroRepository {
    /** Only intros completed on or after the automation release are eligible. */
    public const ELIGIBLE_FROM = '2026-10-21 00:00:00';
    private string $p;

    public function __construct() {
        global $wpdb;
        $this->p = $wpdb->prefix . 'dzn_';
    }

    public function begin(): void {
        global $wpdb;
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') === false || $wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('post_intro_transaction_start_failed');
        }
    }
    public function commit(): void {
        global $wpdb;
        if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('post_intro_transaction_commit_failed');
    }
    public function rollback(): void { global $wpdb; $wpdb->query('ROLLBACK'); }

    /**
     * The Student's canonical profile country, used when a booking contact snapshot
     * carries no supported country and the regional price would otherwise default.
     */
    public function studentCountry(int $studentId): ?string {
        global $wpdb;
        if ($studentId < 1) return null;
        $value = $wpdb->get_var($wpdb->prepare("SELECT country_code FROM {$this->p}students WHERE id=%d", $studentId));
        return is_string($value) ? $value : null;
    }

    public function confirmationByUid(string $uid, bool $lock = false): ?object {
        global $wpdb;
        $sql = "SELECT c.*, d.booking_request_id, d.state delivery_state,
                       r.student_id, r.requested_instrument_id, r.selected_intro_course_id, r.reference_code request_reference,
                       s.full_name, s.email, s.country, s.timezone contact_timezone, s.communication_language,
                       s.adult_self_attested, r.privacy_erased_at,
                       t.status teacher_status, t.archived_at teacher_archived_at
                FROM {$this->p}booking_request_confirmations c
                INNER JOIN {$this->p}booking_request_teacher_deliveries d ON d.id=c.delivery_id
                INNER JOIN {$this->p}booking_requests r ON r.id=d.booking_request_id
                LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
                LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id
                WHERE c.uid=%s LIMIT 1" . ($lock ? ' FOR UPDATE' : '');
        return $wpdb->get_row($wpdb->prepare($sql, $uid));
    }

    public function confirmationById(int $id, bool $lock = false): ?object {
        global $wpdb;
        $sql = "SELECT c.*, d.booking_request_id, d.state delivery_state,
                       r.student_id, r.requested_instrument_id, r.selected_intro_course_id, r.reference_code request_reference,
                       s.full_name, s.email, s.country, s.timezone contact_timezone, s.communication_language,
                       s.adult_self_attested, r.privacy_erased_at
                FROM {$this->p}booking_request_confirmations c
                INNER JOIN {$this->p}booking_request_teacher_deliveries d ON d.id=c.delivery_id
                INNER JOIN {$this->p}booking_requests r ON r.id=d.booking_request_id
                LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
                WHERE c.id=%d LIMIT 1" . ($lock ? ' FOR UPDATE' : '');
        return $wpdb->get_row($wpdb->prepare($sql, $id));
    }

    public function outcomeByBooking(int $bookingRequestId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_request_intro_outcomes WHERE booking_request_id=%d" . ($lock ? ' FOR UPDATE' : ''), $bookingRequestId));
    }

    public function confirmationByBooking(int $bookingRequestId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, r.student_id, s.adult_self_attested, r.privacy_erased_at,
                    COALESCE(NULLIF(course.name_fa,''),course.name_en) course_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name) teacher_name
             FROM {$this->p}booking_request_confirmations c
             LEFT JOIN {$this->p}booking_requests r ON r.id=c.booking_request_id
             LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
             LEFT JOIN {$this->p}courses course ON course.id=COALESCE(r.selected_intro_course_id,0)
             LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id
             WHERE c.booking_request_id=%d AND c.state='confirmed' ORDER BY c.id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            $bookingRequestId
        ));
    }

    public function recurringSlotOverrideForConfirmation(int $confirmationId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}booking_request_recurring_slot_overrides WHERE confirmation_id=%d ORDER BY id DESC LIMIT 1",
            $confirmationId
        ));
    }

    public function outcomeByUid(string $uid): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_request_intro_outcomes WHERE uid=%s", $uid));
    }

    public function insertOutcome(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->p . 'booking_request_intro_outcomes', $data) === false) throw new \RuntimeException('intro_outcome_persistence_failed');
        return (int) $wpdb->insert_id;
    }

    /** Replace a wrong outcome in place, guarded by the value it replaces. */
    public function correctOutcome(int $id, string $fromOutcome, string $toOutcome, string $note, string $source, int $actor, string $now): void {
        global $wpdb;
        $changed = $wpdb->update(
            $this->p . 'booking_request_intro_outcomes',
            array('outcome' => $toOutcome, 'note' => $note, 'source' => $source, 'recorded_by' => $actor, 'recorded_at' => $now),
            array('id' => $id, 'outcome' => $fromOutcome)
        );
        if ($changed !== 1) throw new \RuntimeException('intro_outcome_changed_concurrently');
    }

    /** Append-only audit event; a correction that cannot be audited must not commit. */
    public function insertAuditEvent(array $data): void {
        global $wpdb;
        if ($wpdb->insert($this->p . 'platform_audit_events', $data) === false) throw new \RuntimeException('intro_correction_audit_failed');
    }

    /** A recorded audit event for this idempotency key, so a replayed command reports the first result. */
    public function auditEventByKey(string $key): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}platform_audit_events WHERE idempotency_key=%s LIMIT 1", $key));
    }

    public function preparation(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function preparationByUid(string $uid, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE uid=%s" . ($lock ? ' FOR UPDATE' : ''), $uid));
    }

    public function preparationByBooking(int $bookingRequestId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE booking_request_id=%d" . ($lock ? ' FOR UPDATE' : ''), $bookingRequestId));
    }
    /** Distinguish a successful empty read from one whose statement failed. */
    public function lastReadFailed(): bool {
        global $wpdb;
        return (string) ($wpdb->last_error ?? '') !== '';
    }

    public function preparationByArrangement(int $arrangementId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE arrangement_id=%d" . ($lock ? ' FOR UPDATE' : ''), $arrangementId));
    }

    public function preparationByEnrolment(int $enrolmentId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE enrolment_id=%d ORDER BY id DESC LIMIT 1", $enrolmentId));
    }

    /**
     * A preparation must still resolve to its booking request and recorded outcome.
     * Deletion of that source graph leaves a historical automation row with no
     * reference or learner; it is residual storage, never operator work.
     */
    private function livePreparationJoinSql(string $alias = 'p'): string {
        return "INNER JOIN {$this->p}booking_requests r ON r.id={$alias}.booking_request_id
               INNER JOIN {$this->p}booking_request_intro_outcomes o ON o.id={$alias}.outcome_id";
    }

    /** @return list<object> */
    public function recentPreparations(int $limit = 25): array {
        global $wpdb;
        $limit = max(1, min(100, $limit));
        return $wpdb->get_results(
            "SELECT p.* FROM {$this->p}post_intro_preparations p
             {$this->livePreparationJoinSql('p')}
             ORDER BY p.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    public function purchaseForOffer(int $offerId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_purchases WHERE offer_id=%d ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            $offerId
        ));
    }

    /**
     * Prove a paid-offer lookup succeeded before deciding no purchase exists.
     *
     * WordPress get_row()/get_results() can return an empty result buffer when query()
     * returns false without populating last_error. Execute the prepared SELECT once and
     * require a positive statement result before treating zero rows as unpaid.
     */
    public function purchaseForOfferChecked(int $offerId, bool $lock = false): ?object {
        global $wpdb;
        $wpdb->last_error = '';
        $prepared = $wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_purchases WHERE offer_id=%d ORDER BY id DESC LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            $offerId
        );
        $result = $wpdb->query($prepared);
        if ($result === false || (string) $wpdb->last_error !== '') {
            throw new \RuntimeException('post_intro_purchase_lookup_failed');
        }
        // Production WordPress exposes the selected rows in last_result after query().
        // SQLite/fake wpdb harnesses may return a statement object instead; fetch once.
        if (is_object($result)) {
            $row = $wpdb->get_row($prepared);
            if ($row === null && (string) $wpdb->last_error !== '') {
                throw new \RuntimeException('post_intro_purchase_lookup_failed');
            }
            return $row ?: null;
        }
        if (!is_int($result) || $result < 0) {
            throw new \RuntimeException('post_intro_purchase_lookup_failed');
        }
        if (!property_exists($wpdb, 'last_result') || !is_array($wpdb->last_result)) {
            throw new \RuntimeException('post_intro_purchase_lookup_failed');
        }
        $rows = $wpdb->last_result;
        if ($rows === array()) {
            if ($result > 0) throw new \RuntimeException('post_intro_purchase_lookup_failed');
            return null;
        }
        $first = reset($rows);
        return is_object($first) ? $first : (object) $first;
    }

    public function insertPreparation(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->p . 'post_intro_preparations', $data) === false) throw new \RuntimeException('post_intro_preparation_persistence_failed');
        return (int) $wpdb->insert_id;
    }

    public function updatePreparation(int $id, array $changes): bool {
        global $wpdb;
        if ($wpdb->update($this->p . 'post_intro_preparations', $changes, array('id' => $id)) === false) throw new \RuntimeException('post_intro_preparation_update_failed');
        return true;
    }

    public function activePlanChoice(int $preparationId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}post_intro_plan_choices WHERE preparation_id=%d AND active_slot=1" . ($lock ? ' FOR UPDATE' : ''),
            $preparationId
        ));
    }

    public function planChoiceByOffer(int $offerId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}post_intro_plan_choices WHERE offer_id=%d" . ($lock ? ' FOR UPDATE' : ''),
            $offerId
        ));
    }

    public function insertPlanChoice(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->p . 'post_intro_plan_choices', $data) === false) throw new \RuntimeException('post_intro_plan_choice_persistence_failed');
        return (int) $wpdb->insert_id;
    }

    public function supersedeActivePlanChoice(int $preparationId): void {
        global $wpdb;
        if ($wpdb->query($wpdb->prepare("UPDATE {$this->p}post_intro_plan_choices SET active_slot=NULL WHERE preparation_id=%d AND active_slot=1", $preparationId)) === false) {
            throw new \RuntimeException('post_intro_plan_choice_supersede_failed');
        }
    }

    public function updatePlanChoice(int $id, array $changes): void {
        global $wpdb;
        if ($wpdb->update($this->p . 'post_intro_plan_choices', $changes, array('id' => $id)) === false) {
            throw new \RuntimeException('post_intro_plan_choice_update_failed');
        }
    }

    /** Persist the Student's first action instant once and return that immutable value. */
    public function claimStudentActionAt(int $id, string $now): string {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}post_intro_preparations SET student_action_at=%s,updated_at=%s WHERE id=%d AND student_action_at IS NULL",
            $now, $now, $id
        ));
        $row = $this->preparation($id);
        if (!$row || trim((string) ($row->student_action_at ?? '')) === '') throw new \RuntimeException('post_intro_action_time_unavailable');
        return (string) $row->student_action_at;
    }

    /** @return list<object> */
    public function preparationsForStudent(int $studentId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT p.* FROM {$this->p}post_intro_preparations p
             INNER JOIN {$this->p}booking_requests r ON r.id=p.booking_request_id
             WHERE p.student_id=%d AND r.privacy_erased_at IS NULL AND p.state NOT IN ('closed','cancelled')
             ORDER BY p.id DESC LIMIT 20",
            $studentId
        )) ?: array();
    }

    /** @return list<object> */
    public function exceptionPreparations(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        $terminal = $this->terminalOutcomeSql('p');
        $complete = $this->provisioningCompleteSql('p');
        return $wpdb->get_results(
            "SELECT p.id,p.booking_request_id,p.enrolment_id,p.state,p.exception_code,p.exception_detail,p.updated_at,
                    r.reference_code,
                    COALESCE(NULLIF(s.full_name,''),'Learner') learner_name,
                    e.reference_code enrolment_reference
               FROM {$this->p}post_intro_preparations p
               {$this->livePreparationJoinSql('p')}
               LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               LEFT JOIN {$this->p}enrolments e ON e.id=p.enrolment_id
              WHERE p.state='exception'
                AND {$terminal}
                AND NOT {$complete}
              ORDER BY p.updated_at DESC,p.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    /**
     * Preparations whose continuation holds a `conflicted` reservation: the anchor is kept and
     * the offer/payment link may proceed, but the weekly classes await a slot resolution. The
     * reservation's occupant detail is surfaced verbatim as `conflict_detail`.
     *
     * @return list<object>
     */
    public function conflictedPreparations(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        $terminal = $this->terminalOutcomeSql('p');
        $complete = $this->provisioningCompleteSql('p');
        return $wpdb->get_results(
            "SELECT p.id,p.booking_request_id,p.enrolment_id,p.state,p.exception_code,p.exception_detail,p.updated_at,
                    res.conflict_detail AS conflict_detail,
                    r.reference_code,
                    COALESCE(NULLIF(s.full_name,''),'Learner') learner_name,
                    e.reference_code enrolment_reference
               FROM {$this->p}post_intro_preparations p
               INNER JOIN {$this->p}canonical_continuation_reservations res
                 ON res.continuation_case_id=p.continuation_case_id AND res.state='conflicted'
               {$this->livePreparationJoinSql('p')}
               LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               LEFT JOIN {$this->p}enrolments e ON e.id=p.enrolment_id
              WHERE p.state IN ('prepared','checkout_pending','payment_received')
                AND {$terminal}
                AND NOT {$complete}
              ORDER BY p.updated_at DESC,p.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    /**
     * Preparations that never reached `activated` but already own an applicable canonical
     * Term and Teacher Assignment. Their academic provisioning is complete, so a leftover
     * automation exception is history and must not be presented as work an operator can finish.
     */
    private function provisioningCompleteSql(string $alias = 'p'): string {
        return "EXISTS (SELECT 1
                   FROM {$this->p}enrolments pc_enrolment
                   INNER JOIN {$this->p}terms pc_term ON pc_term.enrolment_id=pc_enrolment.id
                     AND pc_term.record_model='canonical_enrolment_term_v1'
                     AND pc_term.applicable_slot=1
                     AND pc_term.archived_at IS NULL
                     AND pc_term.lifecycle_state IN ('current','authorised')
                   INNER JOIN {$this->p}teacher_assignments pc_assignment
                     ON pc_assignment.enrolment_id=pc_enrolment.id AND pc_assignment.applicable_slot=1
                  WHERE pc_enrolment.id={$alias}.enrolment_id
                    AND pc_enrolment.archived_at IS NULL)";
    }

    /**
     * A non-delivered introduction (no-show or cancellation) is a closed outcome. The
     * preparation keeps its exception for audit, but there is no continuation to retry.
     */
    private function terminalOutcomeSql(string $alias = 'p'): string {
        return "NOT EXISTS (SELECT 1 FROM {$this->p}booking_request_intro_outcomes terminal_outcome
                  WHERE terminal_outcome.id={$alias}.outcome_id AND terminal_outcome.outcome<>'delivered')";
    }

    public function activeJobForPurchase(int $purchaseId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_activation_jobs WHERE purchase_id=%d" . ($lock ? ' FOR UPDATE' : ''), $purchaseId));
    }

    public function job(int $id, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_activation_jobs WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    public function insertJob(array $data): int {
        global $wpdb;
        if ($wpdb->insert($this->p . 'post_intro_activation_jobs', $data) === false) throw new \RuntimeException('post_intro_activation_job_persistence_failed');
        return (int) $wpdb->insert_id;
    }

    public function updateJob(int $id, array $changes): void {
        global $wpdb;
        if ($wpdb->update($this->p . 'post_intro_activation_jobs', $changes, array('id' => $id)) === false) throw new \RuntimeException('post_intro_activation_job_update_failed');
    }

    /** @return list<object> */
    public function dueJobs(int $limit = 10): array {
        global $wpdb;
        $limit = max(1, min(50, $limit));
        $now = gmdate('Y-m-d H:i:s');
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}post_intro_activation_jobs
             WHERE (state IN ('queued','retryable') AND (next_attempt_at IS NULL OR next_attempt_at<=%s))
                OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s)
             ORDER BY id LIMIT {$limit}",
            $now, $now
        )) ?: array();
    }

    public function claimJob(int $id, string $leaseDigest, string $now, string $leaseUntil): bool {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}post_intro_activation_jobs
             SET state='running',attempt_count=attempt_count+1,lease_token_digest=%s,lease_expires_at=%s,updated_at=%s
             WHERE id=%d AND (state IN ('queued','retryable') OR (state='running' AND lease_expires_at IS NOT NULL AND lease_expires_at<=%s))",
            $leaseDigest, $leaseUntil, $now, $id, $now
        ));
        return $changed === 1;
    }

    /** Atomically requeue an unleased failed/retryable job; never clear a live worker's lease. */
    public function requeueJob(int $id, string $now): bool {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}post_intro_activation_jobs
             SET state='queued',attempt_count=0,next_attempt_at=%s,last_error_code=NULL,last_error_detail=NULL,
                 lease_token_digest=NULL,lease_expires_at=NULL,updated_at=%s
             WHERE id=%d AND state IN ('failed','retryable') AND lease_token_digest IS NULL",
            $now, $now, $id
        ));
        return $changed === 1;
    }

    public function releaseJob(int $id, string $state, array $changes, ?string $leaseDigest = null): void {        global $wpdb;
        $changes = array_merge($changes, array(
            'state' => $state,
            'lease_token_digest' => null,
            'lease_expires_at' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));
        $where = array('id' => $id);
        if ($leaseDigest !== null) $where['lease_token_digest'] = $leaseDigest;
        $updated = $wpdb->update($this->p . 'post_intro_activation_jobs', $changes, $where);
        if ($updated === false) throw new \RuntimeException('post_intro_activation_job_release_failed');
        if ($leaseDigest !== null && $updated !== 1) throw new \RuntimeException('post_intro_job_lease_lost');
    }

    /** @return list<object> */
    public function failedJobs(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        $terminal = $this->terminalOutcomeSql('p');
        $complete = $this->provisioningCompleteSql('p');
        return $wpdb->get_results(
            "SELECT j.*,p.booking_request_id,p.enrolment_id,p.state preparation_state,
                    p.updated_at preparation_updated_at,r.reference_code,
                    COALESCE(NULLIF(s.full_name,''),'Learner') learner_name,
                    e.reference_code enrolment_reference
               FROM {$this->p}post_intro_activation_jobs j
               INNER JOIN {$this->p}post_intro_preparations p ON p.id=j.preparation_id
               {$this->livePreparationJoinSql('p')}
               LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               LEFT JOIN {$this->p}enrolments e ON e.id=p.enrolment_id
              WHERE j.id=(SELECT MAX(latest.id) FROM {$this->p}post_intro_activation_jobs latest WHERE latest.preparation_id=j.preparation_id)
                AND (j.state IN ('failed','retryable')
                  OR (j.state='queued' AND (j.next_attempt_at IS NULL OR j.next_attempt_at<UTC_TIMESTAMP() - INTERVAL 15 MINUTE)))
                AND p.state NOT IN ('activated','expired')
                AND {$terminal}
                AND NOT {$complete}
              ORDER BY j.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    /**
     * Paid preparations that have no activation job at all. The settlement hook normally creates
     * the job; when it did not, an operator can queue it from the protected diagnostics surface.
     *
     * @return list<object>
     */
    public function paidPreparationsWithoutActivationJob(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        $terminal = $this->terminalOutcomeSql('p');
        $complete = $this->provisioningCompleteSql('p');
        return $wpdb->get_results(
            "SELECT p.id,p.booking_request_id,p.enrolment_id,p.state,p.exception_code,p.exception_detail,p.updated_at,
                    r.reference_code,
                    COALESCE(NULLIF(s.full_name,''),'Learner') learner_name,
                    e.reference_code enrolment_reference
               FROM {$this->p}post_intro_preparations p
               {$this->livePreparationJoinSql('p')}
               LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
               LEFT JOIN {$this->p}enrolments e ON e.id=p.enrolment_id
              WHERE p.state='payment_received'
                AND NOT EXISTS (SELECT 1 FROM {$this->p}post_intro_activation_jobs any_job WHERE any_job.preparation_id=p.id)
                AND EXISTS (SELECT 1 FROM {$this->p}commercial_purchases pc_purchase WHERE pc_purchase.offer_id=p.offer_id)
                AND {$terminal}
                AND NOT {$complete}
              ORDER BY p.updated_at DESC,p.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    public function purchase(int $purchaseId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_purchases WHERE id=%d", $purchaseId));
    }

    /** The immutable provider occurrence instant for the purchase's verified payment. */
    public function paymentOccurredAt(int $purchaseId): ?string {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(occurred_at) FROM {$this->p}commercial_payment_facts WHERE purchase_id=%d",
            $purchaseId
        ));
        return is_string($value) && $value !== '' ? $value : null;
    }

    public function offer(int $offerId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_offers WHERE id=%d", $offerId));
    }

    public function offerByContinuationCase(int $caseId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_offers WHERE continuation_case_id=%d ORDER BY id DESC LIMIT 1", $caseId));
    }

    public function entitlementForPurchase(int $purchaseId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_entitlements WHERE purchase_id=%d", $purchaseId));
    }

    /** Locking read of the exact purchase entitlement; a read failure fails closed. */
    public function entitlementForPurchaseChecked(int $purchaseId, bool $lock = false): ?object {
        global $wpdb;
        $wpdb->last_error = '';
        $prepared = $wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_entitlements WHERE purchase_id=%d LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            $purchaseId
        );
        $result = $wpdb->query($prepared);
        if ($result === false || (string) $wpdb->last_error !== '') {
            throw new \RuntimeException('post_intro_entitlement_lookup_failed');
        }
        if (is_object($result)) {
            $row = $wpdb->get_row($prepared);
            if ($row === null && (string) $wpdb->last_error !== '') {
                throw new \RuntimeException('post_intro_entitlement_lookup_failed');
            }
            return $row ?: null;
        }
        if (!is_int($result) || $result < 0) {
            throw new \RuntimeException('post_intro_entitlement_lookup_failed');
        }
        if (!property_exists($wpdb, 'last_result') || !is_array($wpdb->last_result)) {
            throw new \RuntimeException('post_intro_entitlement_lookup_failed');
        }
        $rows = $wpdb->last_result;
        if ($rows === array()) {
            if ($result > 0) throw new \RuntimeException('post_intro_entitlement_lookup_failed');
            return null;
        }
        $first = reset($rows);
        return is_object($first) ? $first : (object) $first;
    }

    /** @return list<object> */
    public function obligationsForOffer(int $offerId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}commercial_offer_obligations WHERE offer_id=%d ORDER BY obligation_sequence,id", $offerId)) ?: array();
    }

    /**
     * The recorded second-instalment deadline and the exact policy version that produced it.
     *
     * @return array{due_at:?string,policy_version:?int}
     */
    public function instalmentDeadlineForOffer(int $offerId): array {
        global $wpdb;
        $due = $wpdb->get_var($wpdb->prepare(
            "SELECT due_at FROM {$this->p}commercial_offer_obligations WHERE offer_id=%d AND obligation_sequence=2 LIMIT 1",
            $offerId
        ));
        if ($due === null || (string) $due === '') {
            return array('due_at' => null, 'policy_version' => null);
        }
        $version = $wpdb->get_var($wpdb->prepare(
            "SELECT policy_version FROM {$this->p}commercial_offer_policies WHERE offer_id=%d AND policy_key=%s LIMIT 1",
            $offerId,
            'INSTALMENT_DUE_DATE_POLICY'
        ));
        return array(
            'due_at' => (string) $due,
            'policy_version' => $version === null ? null : (int) $version,
        );
    }

    public function arrangement(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}accepted_service_arrangements WHERE id=%d", $id));
    }

    public function arrangementForFamily(int $familyId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}accepted_service_arrangements WHERE proposal_family_id=%d ORDER BY id DESC LIMIT 1", $familyId));
    }

    public function enrolmentForArrangement(int $arrangementId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}enrolments WHERE accepted_service_arrangement_id=%d AND archived_at IS NULL ORDER BY id DESC LIMIT 1",
            $arrangementId
        ));
    }

    public function continuationCaseForIntro(int $introLessonId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}canonical_continuation_cases WHERE intro_lesson_id=%d LIMIT 1", $introLessonId));
    }

    public function continuationCase(int $caseId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}canonical_continuation_cases WHERE id=%d" . ($lock ? ' FOR UPDATE' : ''), $caseId));
    }

    public function reservationForCase(int $caseId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}canonical_continuation_reservations WHERE continuation_case_id=%d LIMIT 1", $caseId));
    }

    public function provisionalForVersion(int $versionId, string $subjectRef): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}proposal_acceptance_events WHERE proposal_version_id=%d AND prospective_subject_ref=%s AND event_kind='accepted_pending_conditions' ORDER BY id DESC LIMIT 1",
            $versionId, $subjectRef
        ));
    }

    public function proposalVersion(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}proposal_versions WHERE id=%d", $id));
    }

    public function proposalVersionByCandidate(int $candidateId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT v.* FROM {$this->p}proposal_versions v INNER JOIN {$this->p}proposal_options o ON o.id=v.proposal_option_id WHERE v.candidate_id=%d ORDER BY v.id DESC LIMIT 1",
            $candidateId
        ));
    }

    public function proposalAcceptanceByCommand(string $keyDigest): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}proposal_acceptance_events WHERE command_key_digest=%s", $keyDigest));
    }

    public function course(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}courses WHERE id=%d", $id));
    }

    /** @return list<object> */
    public function standardCoursesForInstrument(int $instrumentId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}courses WHERE instrument_id=%d AND course_type='standard' AND status='active' AND archived_at IS NULL ORDER BY id",
            $instrumentId
        )) ?: array();
    }

    /** @return list<object> */
    public function productsForCourse(int $courseId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_products WHERE course_id=%d AND status='active' AND archived_at IS NULL ORDER BY id",
            $courseId
        )) ?: array();
    }

    /** @return list<object> */
    public function activePricesForProduct(int $productId): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_prices WHERE product_id=%d AND active_slot=1 AND status='active' AND archived_at IS NULL ORDER BY region_code,id DESC",
            $productId
        )) ?: array();
    }

    public function priceForProductRegion(int $productId, string $region): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_prices WHERE product_id=%d AND region_code=%s AND active_slot=1 AND status='active' AND archived_at IS NULL LIMIT 1",
            $productId, $region
        ));
    }

    public function teacherEligibleForCourse(int $teacherId, int $courseId): bool {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->p}teacher_course_eligibilities WHERE teacher_id=%d AND course_id=%d AND status='active' AND (effective_from IS NULL OR effective_from<=%s) AND (effective_until IS NULL OR effective_until>%s) LIMIT 1",
            $teacherId, $courseId, $now, $now
        ));
    }

    public function student(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}students WHERE id=%d", $id));
    }

    public function teacher(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}teachers WHERE id=%d", $id));
    }

    public function activeStudentPrincipal(int $studentId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}student_principal_links WHERE student_id=%d AND status='active' AND revoked_at IS NULL AND active_slot=1 ORDER BY id DESC LIMIT 1",
            $studentId
        ));
    }

    public function lessonForBooking(int $bookingRequestId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}lessons WHERE booking_request_id=%d", $bookingRequestId));
    }

    /**
     * A lesson that carries a commercial relation. The introduction's own lesson does not qualify:
     * every scheduled introduction owns one, and a withdrawn introduction keeps its row.
     */
    public function commercialLessonForBooking(int $bookingRequestId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}lessons WHERE booking_request_id=%d AND (COALESCE(enrolment_id,0)>0 OR COALESCE(term_id,0)>0) LIMIT 1",
            $bookingRequestId
        ));
    }

    /**
     * The introductory lesson a correction withdrew: archived, cancelled, and bound to no
     * commercial record. Only that lesson may be restored by the reversal of the same correction.
     */
    public function withdrawnIntroLessonForBooking(int $bookingRequestId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}lessons WHERE booking_request_id=%d AND archived_at IS NOT NULL AND status='cancelled' AND COALESCE(enrolment_id,0)=0 AND COALESCE(term_id,0)=0 ORDER BY id DESC LIMIT 1",
            $bookingRequestId
        ));
    }

    /**
     * Restore one withdrawn introduction to the delivered state it held before the correction.
     * Guarded so a commercial, re-archived or re-bound lesson is never restored by the reversal.
     */
    public function restoreWithdrawnIntroLesson(int $lessonId, int $actor, string $now): bool {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}lessons SET status=CASE WHEN lifecycle_state='cancelled' THEN 'completed' WHEN lifecycle_state IN ('draft','scheduled') THEN lifecycle_state ELSE 'completed' END,lifecycle_state=CASE WHEN lifecycle_state='cancelled' THEN 'completed' ELSE lifecycle_state END,completed_at=CASE WHEN lifecycle_state='cancelled' THEN COALESCE(completed_at,%s) ELSE completed_at END,cancelled_at=NULL,archived_at=NULL,archived_by=NULL,updated_at=%s,updated_by=%d WHERE id=%d AND archived_at IS NOT NULL AND status='cancelled' AND COALESCE(enrolment_id,0)=0 AND COALESCE(term_id,0)=0",
            $now,
            $now,
            $actor,
            $lessonId
        ));
        return 1 === $changed;
    }

    public function currentScheduleVersion(int $lessonId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT v.* FROM {$this->p}lesson_schedule_versions v INNER JOIN {$this->p}lessons l ON l.current_schedule_version_id=v.id WHERE l.id=%d AND v.superseded_at IS NULL LIMIT 1",
            $lessonId
        ));
    }

    public function slotAuthorityForIntro(int $introLessonId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}canonical_continuation_slot_authorities WHERE intro_lesson_id=%d", $introLessonId));
    }

    public function currentAssentForCandidate(int $candidateId): ?object {
        global $wpdb;
        $now = gmdate('Y-m-d H:i:s');
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}teacher_availability_assents WHERE candidate_id=%d AND state='recorded' AND (valid_until IS NULL OR valid_until>%s) AND (review_by IS NULL OR review_by>%s) ORDER BY id DESC LIMIT 1",
            $candidateId, $now, $now
        ));
    }

    public function currentAssentSnapshot(int $snapshotId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}teacher_availability_assent_snapshots WHERE id=%d", $snapshotId));
    }

    public function proposalUids(int $versionId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT f.uid family_uid,o.uid option_uid,v.uid version_uid,v.version_number
             FROM {$this->p}proposal_versions v
             INNER JOIN {$this->p}proposal_options o ON o.id=v.proposal_option_id
             INNER JOIN {$this->p}proposal_families f ON f.id=o.proposal_family_id
             WHERE v.id=%d LIMIT 1",
            $versionId
        ));
    }

    public function provisionalEvent(int $id): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}proposal_acceptance_events WHERE id=%d", $id));
    }

    public function studentCapacity(int $studentId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT c.* FROM {$this->p}student_acceptance_capacity_classifications c
             INNER JOIN {$this->p}students s ON s.current_acceptance_capacity_classification_id=c.id
             WHERE s.id=%d LIMIT 1",
            $studentId
        ));
    }

    public function updateStudentCapacity(int $studentId, int $classificationId): void {
        global $wpdb;
        $wpdb->update($this->p . 'students', array('current_acceptance_capacity_classification_id' => $classificationId, 'updated_at' => gmdate('Y-m-d H:i:s')), array('id' => $studentId));
    }

    public function snapshotAdultAttestation(int $bookingRequestId, bool $attested): void {
        global $wpdb;
        // Never re-populate an attestation after the owning request has been privacy-erased.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}booking_request_contact_snapshots s
             INNER JOIN {$this->p}booking_requests r ON r.id=s.booking_request_id
             SET s.adult_self_attested=%d
             WHERE s.booking_request_id=%d AND s.snapshot_sequence=1 AND r.privacy_erased_at IS NULL",
            $attested ? 1 : 0, $bookingRequestId
        ));
    }

    public function activePatternFor(int $studentId, int $courseId, int $teacherId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_recurring_patterns WHERE student_id=%d AND course_id=%d AND teacher_id=%d AND state='active' ORDER BY id DESC LIMIT 1",
            $studentId, $courseId, $teacherId
        ));
    }

    /** The exact recurring pattern materialised from this continuation's slot authority. */
    public function patternForSlotAuthority(int $slotAuthorityId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_recurring_patterns WHERE source_slot_authority_id=%d AND state='active' LIMIT 1",
            $slotAuthorityId
        ));
    }

    public function pattern(int $patternId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}commercial_recurring_patterns WHERE id=%d", $patternId));
    }

    public function activePatternForAnyTeacher(int $studentId, int $courseId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->p}commercial_recurring_patterns WHERE student_id=%d AND course_id=%d AND state='active' ORDER BY id DESC LIMIT 1",
            $studentId, $courseId
        ));
    }

    public function term(int $termId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}terms WHERE id=%d", $termId));
    }

    public function enrolment(int $enrolmentId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}enrolments WHERE id=%d", $enrolmentId));
    }

    /** Locking canonical Enrolment read for partial-activation reconciliation. */
    public function enrolmentForUpdate(int $enrolmentId): ?object {
        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}enrolments WHERE id=%d FOR UPDATE", $enrolmentId));
        if ((string) $wpdb->last_error !== '') {
            throw new \RuntimeException('partial_activation_state_unreadable');
        }
        return $row ?: null;
    }

    /**
     * Lock and count every academic artifact that would make partial activation ambiguous.
     * Any read failure throws so the caller rolls back instead of closing silently.
     *
     * @return array{terms:int,lessons:int,assignments:int}
     */
    public function partialActivationArtifacts(int $enrolmentId): array {
        global $wpdb;
        $counts = array();
        $queries = array(
            'terms' => "SELECT id FROM {$this->p}terms WHERE enrolment_id=%d FOR UPDATE",
            'lessons' => "SELECT id FROM {$this->p}lessons WHERE enrolment_id=%d FOR UPDATE",
            'assignments' => "SELECT id FROM {$this->p}teacher_assignments WHERE enrolment_id=%d FOR UPDATE",
        );
        foreach ($queries as $key => $sql) {
            $wpdb->last_error = '';
            $rows = $wpdb->get_col($wpdb->prepare($sql, $enrolmentId));
            if (!is_array($rows) || (string) $wpdb->last_error !== '') {
                throw new \RuntimeException('partial_activation_state_unreadable');
            }
            $counts[$key] = count($rows);
        }
        return $counts;
    }

    public function assignmentForEnrolment(int $enrolmentId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}teacher_assignments WHERE enrolment_id=%d ORDER BY id DESC LIMIT 1", $enrolmentId));
    }

    public function preparationByOffer(int $offerId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE offer_id=%d" . ($lock ? ' FOR UPDATE' : ''), $offerId));
    }

    public function preparationByContinuationCase(int $caseId, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}post_intro_preparations WHERE continuation_case_id=%d" . ($lock ? ' FOR UPDATE' : ''), $caseId));
    }

    /** @return list<object> */
    public function pendingOutcomeConfirmationsForTeacher(int $teacherId, int $limit = 20): array {
        global $wpdb;
        $limit = max(1, min(50, $limit));
        $now = gmdate('Y-m-d H:i:s');
        $oldest = gmdate('Y-m-d H:i:s', time() - \Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::DAYS * 86400);
        return $wpdb->get_results($wpdb->prepare(
            "SELECT c.uid confirmation_uid,c.starts_at_utc,c.ends_at_utc,c.schedule_timezone,c.local_wall_date,c.local_wall_time,
                    r.reference_code,s.full_name student_name,COALESCE(NULLIF(course.name_fa,''),course.name_en) course_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name) teacher_name
             FROM {$this->p}booking_request_confirmations c
             INNER JOIN {$this->p}booking_request_teacher_deliveries d ON d.id=c.delivery_id
             INNER JOIN {$this->p}booking_requests r ON r.id=c.booking_request_id
             INNER JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
             LEFT JOIN {$this->p}courses course ON course.id=COALESCE(r.selected_intro_course_id,0)
             LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id
             WHERE c.id=(SELECT MAX(cf.id) FROM {$this->p}booking_request_confirmations cf WHERE cf.booking_request_id=r.id)
               AND c.teacher_id=%d AND c.state='confirmed'
               AND c.ends_at_utc<=%s AND c.ends_at_utc>=%s AND c.ends_at_utc>=%s
               AND r.privacy_erased_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM {$this->p}booking_request_intro_outcomes o WHERE o.booking_request_id=r.id)
             ORDER BY c.ends_at_utc DESC LIMIT {$limit}",
            $teacherId, $now, $oldest, self::ELIGIBLE_FROM
        )) ?: array();
    }

    /**
     * Confirmation ids among the given set that already own an intro outcome for this Teacher.
     *
     * The Teacher programme is a live projection: once the post-intro outcome is recorded the
     * confirmed booking is closed and must not stay in the intro/upcoming lists.
     *
     * @param list<int> $confirmationIds
     * @return array<int,true>
     */
    public function outcomeConfirmationIds(int $teacherId, array $confirmationIds): array {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $confirmationIds), static fn(int $id): bool => $id > 0)));
        if ($teacherId < 1 || !$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT confirmation_id FROM {$this->p}booking_request_intro_outcomes WHERE teacher_id=%d AND confirmation_id IN ({$placeholders})",
            $teacherId,
            ...$ids
        ));
        $found = array();
        foreach ((array) $rows as $id) { $found[(int) $id] = true; }
        return $found;
    }

    /**
     * Recently recorded introductory outcomes for the Teacher's read-only status view.
     *
     * @return list<object>
     */
    public function recentRecordedOutcomesForTeacher(int $teacherId, int $limit = 10): array {
        global $wpdb;
        $limit = max(1, min(30, $limit));
        $oldest = gmdate('Y-m-d H:i:s', time() - \Delnavazan\Platform\Core\Application\ManualAttendanceWindowRule::DAYS * 86400);
        return $wpdb->get_results($wpdb->prepare(
            "SELECT o.outcome,o.source,o.recorded_at,c.starts_at_utc,c.ends_at_utc,c.schedule_timezone,
                    r.reference_code,s.full_name student_name,
                    COALESCE(NULLIF(course.name_fa,''),course.name_en) course_name
             FROM {$this->p}booking_request_intro_outcomes o
             INNER JOIN {$this->p}booking_request_confirmations c ON c.id=o.confirmation_id
             INNER JOIN {$this->p}booking_requests r ON r.id=o.booking_request_id
             LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
             LEFT JOIN {$this->p}courses course ON course.id=COALESCE(r.selected_intro_course_id,0)
             WHERE o.teacher_id=%d AND o.recorded_at>=%s AND r.privacy_erased_at IS NULL
             ORDER BY o.recorded_at DESC,o.id DESC LIMIT {$limit}",
            $teacherId, $oldest
        )) ?: array();
    }

    /** @return list<object> */
    public function pendingOutcomeConfirmations(int $limit = 100): array {
        global $wpdb;
        $limit = max(1, min(250, $limit));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT c.booking_request_id,c.uid confirmation_uid,c.starts_at_utc,c.ends_at_utc,c.schedule_timezone,c.teacher_id,
                    r.reference_code,s.full_name student_name,COALESCE(NULLIF(course.name_fa,''),course.name_en) course_name,
                    COALESCE(NULLIF(t.display_name,''),NULLIF(t.english_name,''),t.persian_name) teacher_name
             " . $this->pendingOutcomeSource() . "
              WHERE " . $this->pendingOutcomeWhere() . "
              ORDER BY c.ends_at_utc DESC LIMIT {$limit}",
            self::ELIGIBLE_FROM
        )) ?: array();
    }

    /** Count of current ended introductions that still have no recorded outcome. */
    public function pendingOutcomeConfirmationCount(): int {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT c.booking_request_id) " . $this->pendingOutcomeSource() . " WHERE " . $this->pendingOutcomeWhere(),
            self::ELIGIBLE_FROM
        ));
    }

    /**
     * Recently recorded outcomes, so an Administrator can see a wrong record and correct it.
     *
     * @return list<object>
     */
    public function recentRecordedOutcomes(int $limit = 20): array {
        global $wpdb;
        $limit = max(1, min(50, $limit));
        return $wpdb->get_results(
            "SELECT o.id outcome_id,o.booking_request_id,o.outcome,o.source,o.recorded_at,o.note,
                    r.reference_code,s.full_name student_name,c.uid confirmation_uid,
                    p.id preparation_id,p.state preparation_state,p.intro_lesson_id,
                    COALESCE(NULLIF(course.name_fa,''),course.name_en) course_name
             FROM {$this->p}booking_request_intro_outcomes o
             INNER JOIN {$this->p}booking_requests r ON r.id=o.booking_request_id
             INNER JOIN {$this->p}booking_request_confirmations c ON c.id=o.confirmation_id
             LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
             LEFT JOIN {$this->p}courses course ON course.id=COALESCE(r.selected_intro_course_id,0)
             LEFT JOIN {$this->p}post_intro_preparations p ON p.booking_request_id=o.booking_request_id
             WHERE r.privacy_erased_at IS NULL
             ORDER BY o.recorded_at DESC,o.id DESC LIMIT {$limit}"
        ) ?: array();
    }

    /**
     * The latest confirmation is the only one that can still be the current introductory
     * booking. A superseded confirmation must never hold the outcome queue open, and one
     * recorded outcome closes the request regardless of which confirmation it names.
     */
    private function pendingOutcomeSource(): string {
        return "FROM {$this->p}booking_request_confirmations c
                INNER JOIN {$this->p}booking_request_teacher_deliveries d ON d.id=c.delivery_id
                INNER JOIN {$this->p}booking_requests r ON r.id=c.booking_request_id
                LEFT JOIN {$this->p}booking_request_contact_snapshots s ON s.booking_request_id=r.id AND s.snapshot_sequence=1
                LEFT JOIN {$this->p}courses course ON course.id=COALESCE(r.selected_intro_course_id,0)
                LEFT JOIN {$this->p}teachers t ON t.id=c.teacher_id";
    }

    private function pendingOutcomeWhere(): string {
        return "c.id=(SELECT MAX(cf.id) FROM {$this->p}booking_request_confirmations cf WHERE cf.booking_request_id=r.id)
                AND c.state='confirmed'
                AND c.ends_at_utc<=UTC_TIMESTAMP()
                AND c.ends_at_utc>=%s
                AND r.privacy_erased_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM {$this->p}booking_request_intro_outcomes o WHERE o.booking_request_id=r.id)";
    }

    public function notificationForBookingKind(int $bookingRequestId, string $kind, bool $lock = false): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT n.* FROM {$this->p}booking_request_student_notifications n
             INNER JOIN {$this->p}booking_request_teacher_deliveries d ON d.id=n.delivery_id
             WHERE d.booking_request_id=%d AND n.notification_kind=%s LIMIT 1" . ($lock ? ' FOR UPDATE' : ''),
            $bookingRequestId, $kind
        ));
    }

    public function requeueNotification(int $notificationId, string $now): void {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}booking_request_student_notifications
             SET state='queued',next_attempt_at=%s,lease_token_digest=NULL,lease_expires_at=NULL,last_error_code=NULL,updated_at=%s
             WHERE id=%d AND state IN ('failed','retryable','handed_off')",
            $now, $now, $notificationId
        ));
        if ($changed === false) throw new \RuntimeException('Post-intro notification requeue failed');
        if ($changed !== 1) throw new \InvalidArgumentException('Notification is not retryable');
    }

    /**
     * Stop one queued/retryable post-intro invitation from being delivered after booking closure.
     * The row remains as history; only an unsent attempt is closed.
     */
    public function cancelQueuedInvitation(int $bookingRequestId, string $reason, string $now): int {
        global $wpdb;
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$this->p}booking_request_student_notifications n
             INNER JOIN {$this->p}booking_request_confirmations c ON c.delivery_id=n.delivery_id
             SET n.state='failed',n.last_error_code=%s,n.next_attempt_at=NULL,n.updated_at=%s
             WHERE c.booking_request_id=%d AND n.notification_kind='post_intro_invitation' AND n.state IN ('queued','retryable')",
            $reason, $now, $bookingRequestId
        ));
        if ($changed === false) throw new \RuntimeException('post_intro_preparation_persistence_failed');
        return (int) $changed;
    }

    public function insertNotificationIfMissing(int $deliveryId, int $confirmationId, string $kind, string $now): void {
        global $wpdb;
        $table = $this->p . 'booking_request_student_notifications';
        $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE delivery_id=%d AND notification_kind=%s", $deliveryId, $kind));
        if ($existing) return;
        $previous = $wpdb->suppress_errors(true);
        $inserted = $wpdb->insert($table, array(
            'uid' => \Delnavazan\Platform\Core\Support\Identifier::uid(),
            'delivery_id' => $deliveryId,
            'confirmation_id' => $confirmationId,
            'notification_kind' => $kind,
            'state' => 'queued',
            'attempt_count' => 0,
            'next_attempt_at' => $now,
            'lease_token_digest' => null,
            'lease_expires_at' => null,
            'last_error_code' => null,
            'handed_off_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ));
        $wpdb->suppress_errors($previous);
        if ($inserted === false) {
            // The unique (delivery_id, notification_kind) key is the concurrent-worker guard.
            // A concurrent winner is the one logical notification; never create a duplicate.
            $winner = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE delivery_id=%d AND notification_kind=%s", $deliveryId, $kind));
            if ($winner === null || $winner === false) throw new \RuntimeException('post_intro_notification_persistence_failed');
        }
    }

    public function studentPortalUrl(): string {
        return home_url('/student-portal/');
    }

    /** Append-only recovery attempt history; attempts are never updated or deleted. */
    public function insertRecoveryAttempt(array $data): void {
        global $wpdb;
        if ($wpdb->insert($this->p . 'post_intro_recovery_attempts', $data) === false) throw new \RuntimeException('post_intro_recovery_attempt_persistence_failed');
    }

    /** @return list<object> */
    public function recoveryAttemptsForRequest(int $requestId, int $limit = 20): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}post_intro_recovery_attempts WHERE booking_request_id=%d ORDER BY id DESC LIMIT %d", $requestId, $limit));
        return is_array($rows) ? $rows : array();
    }

    /** @return list<object> */
    public function recoveryAttemptsForPreparation(int $preparationId, int $limit = 20): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}post_intro_recovery_attempts WHERE preparation_id=%d ORDER BY id DESC LIMIT %d", $preparationId, $limit));
        return is_array($rows) ? $rows : array();
    }

    /** @return list<object> */
    public function recoveryAttemptsByCorrelation(string $correlationId, int $limit = 50): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->p}post_intro_recovery_attempts WHERE correlation_id=%s ORDER BY id ASC LIMIT %d", $correlationId, $limit));
        return is_array($rows) ? $rows : array();
    }

    /** The administrator-attested historical occurrence for this booking request, when one exists. */
    public function occurrenceAttestationForRequest(int $requestId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}booking_request_intro_occurrence_attestations WHERE booking_request_id=%d LIMIT 1", $requestId));
    }

    /** Append-only occurrence attestation; the unique booking_request_id key makes re-attestation a no-op. */
    public function insertOccurrenceAttestation(array $data): void {
        global $wpdb;
        $inserted = $wpdb->insert($this->p . 'booking_request_intro_occurrence_attestations', $data);
        if ($inserted === false) {
            $existing = $this->occurrenceAttestationForRequest((int) $data['booking_request_id']);
            if ($existing !== null) return;
            throw new \RuntimeException('intro_occurrence_attestation_persistence_failed');
        }
    }

    /** The first recorded intro reschedule for this request, for historical-occurrence reconstruction. */
    public function firstRescheduleAuditForRequest(int $requestId): ?object {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->p}platform_audit_events WHERE aggregate_type='booking_request' AND aggregate_id=%d AND event_type='booking_request.intro_rescheduled' ORDER BY id ASC LIMIT 1", $requestId));
    }
}
