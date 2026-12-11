<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Checkout\StripeCheckoutReconciliationService;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialCapacityRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\CommercialPaymentRepository;
use Delnavazan\Platform\Core\Infrastructure\Repository\PostIntroRepository;
use Delnavazan\Platform\Integrations\{PostIntroActivationWorker,PostIntroSettlementHook};

/**
 * Narrow, idempotent recovery for a paid post-intro Enrolment.
 *
 * A recovery never invents a payment, Term, Teacher Assignment or Lesson. It first proves the
 * authoritative settlement (or recovers the exact Stripe Checkout settlement through the existing
 * authenticated reconciliation service), then reuses the existing activation worker.
 */
final class PostIntroRecoveryService {
    public function __construct(
        private ?PostIntroRepository $repository = null,
        private ?PostIntroFulfilmentReadService $fulfilment = null,
        private ?StripeCheckoutReconciliationService $reconciliation = null
    ) {
        $this->repository ??= new PostIntroRepository();
        $this->fulfilment ??= new PostIntroFulfilmentReadService();
        $this->reconciliation ??= new StripeCheckoutReconciliationService();
    }

    /** @return array<string,mixed> */
    public function inspect(int $enrolmentId): array {
        if (!current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        $status = $this->fulfilment->forEnrolment($enrolmentId);
        $status['recent_webhook_refusals'] = $this->fulfilment->webhookRefusals(5);
        $status['recovery_actions'] = $this->actions($status);
        $diagnostic = $this->scheduleDiagnostic($status);
        if ($diagnostic !== null) $status['schedule_diagnostic'] = $diagnostic;
        return $status;
    }

    /** @return array<string,mixed> */
    public function recover(int $enrolmentId): array {
        if (!current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        $status = $this->fulfilment->forEnrolment($enrolmentId);
        if ($status['fulfilment_state'] === 'completed') {
            return array('state' => 'already_completed', 'status' => $status);
        }
        if ((int) $status['preparation_id'] < 1) throw new \RuntimeException('post_intro_preparation_missing');

        if (!$status['payment_verified']) {
            if (!current_user_can('dzn_manage_payment_execution')) throw new \RuntimeException('Unauthorized');
            $attemptUid = trim((string) ($status['checkout_session_uid'] ?? ''));
            if ($attemptUid === '') throw new \RuntimeException('verified_payment_required');
            $reconciled = $this->reconciliation->reconcile(array('attempt_uid' => $attemptUid));
            if (($reconciled['state'] ?? '') !== 'settled') {
                $reason = preg_match('/^[a-z0-9_]{1,64}$/D', (string) ($reconciled['reason_code'] ?? '')) === 1
                    ? (string) $reconciled['reason_code']
                    : 'checkout_reconciliation_unavailable';
                throw new \RuntimeException('checkout_reconciliation_' . $reason);
            }
            $status = $this->fulfilment->forEnrolment($enrolmentId);
            if (!$status['payment_verified']) throw new \RuntimeException('verified_payment_required');
        }

        // An accepted evidence row from an earlier reconciliation may predate its settlement row.
        // Align only the platform ingestion timestamp so the canonical commitment timeline is valid;
        // provider amount/currency/occurrence/account facts are never changed.
        $settlementEvidenceId = (int) ($status['settlement_evidence_id'] ?? 0);
        if ($settlementEvidenceId > 0) {
            (new CommercialPaymentService())->alignAcceptedEvidenceIngestionTime(
                $settlementEvidenceId,
                'post-intro-align-evidence-' . $settlementEvidenceId
            );
        }

        if (!$status['schedule_ready']) throw new \RuntimeException('authoritative_schedule_missing');

        if ((int) $status['job_id'] < 1) {
            PostIntroSettlementHook::handle((int) $status['purchase_id']);
            $status = $this->fulfilment->forEnrolment($enrolmentId);
            if ((int) $status['job_id'] < 1) throw new \RuntimeException('post_intro_job_unavailable');
        }

        if ($status['job_state'] === 'completed') {
            if ($status['fulfilment_state'] === 'awaiting_next_instalment') {
                return array('state' => 'awaiting_next_instalment', 'status' => $status);
            }
            if ($status['fulfilment_state'] !== 'completed') throw new \RuntimeException('activation_state_inconsistent');
            return array('state' => 'already_completed', 'status' => $status);
        }

        if (in_array($status['job_state'], array('failed', 'retryable'), true)) {
            PostIntroActivationWorker::requeue((int) $status['job_id']);
            $status = $this->fulfilment->forEnrolment($enrolmentId);
        }
        if (!in_array($status['job_state'], array('queued', 'retryable'), true)) {
            throw new \RuntimeException($status['job_state'] === 'running' ? 'post_intro_job_in_progress' : 'post_intro_job_not_due');
        }

        $run = PostIntroActivationWorker::runJob((int) $status['job_id']);
        $status = $this->fulfilment->forEnrolment($enrolmentId);
        return array('state' => $status['fulfilment_state'], 'job' => $run, 'status' => $status);
    }

    /**
     * Queue the missing activation job for a paid preparation and run the existing worker.
     *
     * The settlement hook is the authority that normally creates the job. It is safe to replay:
     * it locks the purchase, raises the funding target from settled obligations and never charges.
     *
     * @return array{state:string,job_id:int}
     */
    public function queueActivation(int $preparationId): array {
        if (!current_user_can('dzn_manage_post_intro_automation')) throw new \RuntimeException('Unauthorized');
        $preparation = $this->repository->preparation($preparationId);
        if (!$preparation) throw new \InvalidArgumentException('post_intro_preparation_not_found');
        if ((string) $preparation->state !== 'payment_received') throw new \InvalidArgumentException('post_intro_preparation_not_paid');
        $offerId = (int) ($preparation->offer_id ?? 0);
        $purchase = $offerId > 0 ? $this->repository->purchaseForOffer($offerId) : null;
        if (!$purchase) throw new \RuntimeException('commercial_purchase_required');
        // Re-prove the settlement on the server. The preparation state is a checkpoint, not the
        // payment authority; a forged or stale request must never progress an unpaid purchase.
        $obligations = $this->repository->obligationsForOffer($offerId);
        $obligation = $obligations[0] ?? null;
        $settlement = $obligation ? (new CommercialPaymentRepository())->settlementForObligation((int) $obligation->id) : null;
        if ($settlement === null) throw new \RuntimeException('verified_payment_required');
        PostIntroSettlementHook::handle((int) $purchase->id);
        $job = $this->repository->activeJobForPurchase((int) $purchase->id);
        if (!$job) throw new \RuntimeException('post_intro_job_unavailable');
        PostIntroActivationWorker::run();
        $fresh = $this->repository->job((int) $job->id);
        return array('state' => (string) ($fresh->state ?? 'queued'), 'job_id' => (int) $job->id);
    }

    /**
     * Read-only diff of the committed protected capacity intervals against the schedule the
     * activation worker intended, for a paid post-intro Term whose activation failed on a
     * protected-interval refusal. It never mutates storage; it only reports, per committed
     * session, which of the seven compared fields differ and the committed-vs-intended values.
     *
     * @return array<string,mixed>|null
     */
    private function scheduleDiagnostic(array $status): ?array {
        $code = (string) ($status['job_last_error_code'] ?? '');
        if (!in_array($code, array('protected_interval_mismatch', 'protected_interval_missing', 'protected_interval_teacher_mismatch'), true)) {
            return null;
        }
        try {
            return $this->buildScheduleDiagnostic($status);
        } catch (\Throwable $error) {
            $message = trim($error->getMessage());
            return array('reason' => 'diagnostic_unavailable', 'detail' => preg_match('/^[a-z0-9_]{3,64}$/D', $message) === 1 ? $message : 'diagnostic_error');
        }
    }

    /** @return array<string,mixed> */
    private function buildScheduleDiagnostic(array $status): array {
        $capacity = new CommercialCapacityRepository();
        $termId = (int) ($status['term_id'] ?? 0);
        if ($termId < 1) return array('reason' => 'term_missing');

        $pattern = null;
        $patternId = (int) ($status['pattern_id'] ?? 0);
        if ($patternId > 0) $pattern = $capacity->pattern($patternId);
        if ($pattern === null) {
            $preparationId = (int) ($status['preparation_id'] ?? 0);
            if ($preparationId > 0) {
                $preparation = $this->repository->preparation($preparationId);
                if ($preparation && (int) ($preparation->slot_authority_id ?? 0) > 0) {
                    $pattern = $capacity->patternForSlotAuthority((int) $preparation->slot_authority_id);
                }
            }
        }
        if ($pattern === null) return array('reason' => 'pattern_missing', 'term_id' => $termId, 'pattern_id' => $patternId);

        $claims = $capacity->claimsForTerm($termId);
        if (!$claims) return array('reason' => 'claim_missing', 'term_id' => $termId);

        $effective = (int) ($status['effective_lesson_count'] ?? 0);
        $expected = (int) ($status['expected_lesson_count'] ?? 0);
        $count = $effective > 0 ? $effective : $expected;
        if ($count < 1) $count = (int) ($claims[0]->committed_sessions ?? 0);
        if ($count < 1) return array('reason' => 'session_count_unknown', 'term_id' => $termId);
        $count = min(52, $count);

        $evidenceAt = $this->diagnosticEvidenceAt($status);
        $intended = (new CommercialPatternService())->intervalsFor($pattern, $count, $evidenceAt);

        $fields = array('teacher_id', 'starts_at_utc', 'ends_at_utc', 'occupied_ends_at_utc', 'schedule_timezone', 'local_wall_date', 'local_wall_time');

        $result = array(
            'pattern_id' => (int) $pattern->id,
            'pattern_teacher_id' => (int) ($pattern->teacher_id ?? 0),
            'pattern_schedule_timezone' => (string) ($pattern->schedule_timezone ?? ''),
            'pattern_anchor_local_wall_date' => (string) ($pattern->anchor_local_wall_date ?? ''),
            'pattern_local_wall_time' => (string) ($pattern->local_wall_time ?? ''),
            'pattern_duration_minutes' => (int) ($pattern->duration_minutes ?? 0),
            'pattern_buffer_minutes' => (int) ($pattern->buffer_minutes ?? 0),
            'evidence_at' => $evidenceAt,
            'session_count' => $count,
            'claims' => array(),
        );

        foreach ($claims as $claim) {
            $claimId = (int) $claim->id;
            $committedBySession = array();
            foreach ($capacity->intervals($claimId) as $ci) {
                $committedBySession[(int) $ci->expected_session] = $ci;
            }
            $block = array(
                'claim_id' => $claimId,
                'state' => (string) ($claim->state ?? ''),
                'source_kind' => (string) ($claim->source_kind ?? ''),
                'committed_sessions' => (int) ($claim->committed_sessions ?? 0),
                'established_at' => (string) ($claim->established_at ?? ''),
                'evidence_at' => (string) ($claim->evidence_at ?? ''),
                'sessions' => array(),
            );
            foreach ($intended as $intendedInterval) {
                $sequence = (int) $intendedInterval['expected_session'];
                $committedRow = $committedBySession[$sequence] ?? null;
                $sess = array(
                    'sequence' => $sequence,
                    'intended' => array(
                        'teacher_id' => (string) ($pattern->teacher_id ?? ''),
                        'starts_at_utc' => (string) $intendedInterval['starts_at_utc'],
                        'ends_at_utc' => (string) $intendedInterval['ends_at_utc'],
                        'occupied_ends_at_utc' => (string) $intendedInterval['occupied_ends_at_utc'],
                        'schedule_timezone' => (string) $intendedInterval['schedule_timezone'],
                        'local_wall_date' => (string) $intendedInterval['local_wall_date'],
                        'local_wall_time' => (string) $intendedInterval['local_wall_time'],
                    ),
                );
                if ($committedRow === null) {
                    $sess['committed'] = null;
                    $sess['mismatches'] = array('committed_interval' => 'missing');
                } else {
                    $sess['committed'] = array(
                        'teacher_id' => (string) ($committedRow->teacher_id ?? ''),
                        'starts_at_utc' => (string) ($committedRow->starts_at_utc ?? ''),
                        'ends_at_utc' => (string) ($committedRow->ends_at_utc ?? ''),
                        'occupied_ends_at_utc' => (string) ($committedRow->occupied_ends_at_utc ?? ''),
                        'schedule_timezone' => (string) ($committedRow->schedule_timezone ?? ''),
                        'local_wall_date' => (string) ($committedRow->local_wall_date ?? ''),
                        'local_wall_time' => (string) ($committedRow->local_wall_time ?? ''),
                    );
                    $mismatches = array();
                    foreach ($fields as $field) {
                        $c = (string) $sess['committed'][$field];
                        $i = (string) $sess['intended'][$field];
                        if ($c !== $i) $mismatches[$field] = array('committed' => $c, 'intended' => $i);
                    }
                    $sess['mismatches'] = $mismatches;
                }
                $block['sessions'][] = $sess;
            }
            $result['claims'][] = $block;
        }
        return $result;
    }

    /**
     * The same durable instant the activation worker uses as its interval anchor: the earlier of
     * the purchase acceptance instant and the activation job's immutable creation time.
     */
    private function diagnosticEvidenceAt(array $status): ?string {
        $candidates = array();
        $purchaseId = (int) ($status['purchase_id'] ?? 0);
        $jobId = (int) ($status['job_id'] ?? 0);
        if ($purchaseId > 0) {
            $purchase = $this->repository->purchase($purchaseId);
            if ($purchase) $candidates[] = (string) ($purchase->accepted_at ?? '');
        }
        if ($jobId > 0) {
            $job = $this->repository->job($jobId);
            if ($job) $candidates[] = (string) ($job->created_at ?? '');
        }
        $valid = array();
        foreach ($candidates as $candidate) {
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $candidate) === 1) $valid[] = $candidate;
        }
        if (!$valid) return null;
        sort($valid, SORT_STRING);
        return $valid[0];
    }

    /** @return list<string> */
    private function actions(array $status): array {
        if ($status['fulfilment_state'] === 'completed') return array();
        $actions = array();
        if (!$status['payment_verified'] && trim((string) ($status['checkout_session_uid'] ?? '')) !== '') {
            $actions[] = 'reconcile_checkout';
        }
        if (!$status['schedule_ready']) $actions[] = 'resolve_authoritative_schedule';
        if ($status['payment_verified'] && in_array($status['job_state'], array('failed', 'retryable'), true)) {
            $actions[] = 'retry_activation';
        } elseif ($status['payment_verified'] && in_array($status['job_state'], array('queued', 'retryable'), true)) {
            $actions[] = 'run_activation';
        } elseif ($status['payment_verified'] && (int) $status['job_id'] < 1) {
            $actions[] = 'queue_activation';
        }
        return array_values(array_unique($actions));
    }
}
