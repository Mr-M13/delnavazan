<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Pure Term diagnostic assessment.
 *
 * The assessor receives already-loaded canonical Term evidence and never queries, writes or
 * resolves a record. It separates four facts that are routinely conflated:
 *
 *  - a failed activation attempt (recorded attempt evidence);
 *  - a retry blocker (recorded blocker evidence);
 *  - a verified cleanup (its own evidence);
 *  - a verified recovery (its own evidence *and* current state that proves the recovery).
 *
 * A verified cleanup alone never sets recovery, and a recovery claim that current state does not
 * support is reported as unknown rather than promoted. The expected-vs-actual rows keep the
 * historical attempt values (the requested session, the selected sequence, the protected interval
 * at the time); they are never replaced with today's current values.
 */
final class TermDiagnosticsAssessor {
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_INFERRED = 'inferred';
    public const STATUS_UNKNOWN = 'unknown';

    private const SEVERITIES = array('info', 'warning', 'critical');

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function assess(array $input): array {
        $term = self::row($input['term'] ?? null);
        $enrolment = self::row($input['enrolment'] ?? null);
        $lessons = self::rows($input['lessons'] ?? array());
        $versions = self::rows($input['schedule_versions'] ?? array());
        $termEvents = self::rows($input['term_events'] ?? array());
        $audit = self::rows($input['audit'] ?? array());
        $intervals = self::rows($input['capacity_intervals'] ?? array());
        $claim = self::row($input['capacity_claim'] ?? null);
        $funding = self::row($input['funding'] ?? null);
        $now = (string) ($input['now'] ?? '');
        $fundingPermitted = (bool) ($input['funding_permitted'] ?? false);
        $fundingAvailable = (bool) ($input['funding_available'] ?? $fundingPermitted);
        $capacityPermitted = (bool) ($input['capacity_permitted'] ?? false);
        $lessonsAvailable = (bool) ($input['lessons_available'] ?? true);
        $versionsAvailable = (bool) ($input['schedule_versions_available'] ?? true);
        $termEventsAvailable = (bool) ($input['term_events_available'] ?? true);
        $auditAvailable = (bool) ($input['audit_available'] ?? true);

        $allocation = (int) ($term['lesson_allocation'] ?? 12);
        $standard = array_values(array_filter($lessons, static fn(array $lesson): bool => (string) ($lesson['lesson_type'] ?? 'standard') === 'standard'));
        $replacement = array_values(array_filter($lessons, static fn(array $lesson): bool => (string) ($lesson['lesson_type'] ?? '') === 'replacement'));
        $owedReplacement = array_values(array_filter($lessons, static fn(array $lesson): bool => (string) ($lesson['lesson_type'] ?? '') === 'owed_replacement'));
        $lessonIds = array_map(static fn(array $lesson): int => (int) ($lesson['id'] ?? 0), $standard);
        $lessonIds = array_values(array_filter($lessonIds, static fn(int $id): bool => $id > 0));
        $standardIdSet = array_fill_keys($lessonIds, true);
        $owedReplacementIds = array_map(static fn(array $lesson): int => (int) ($lesson['id'] ?? 0), $owedReplacement);
        $owedReplacementIdSet = array_fill_keys(array_values(array_filter($owedReplacementIds, static fn(int $id): bool => $id > 0)), true);

        $versionsByLesson = array();
        $applicableByLesson = array();
        $historical = 0;
        foreach ($versions as $version) {
            $lessonId = (int) ($version['lesson_id'] ?? 0);
            if ($lessonId < 1) continue;
            $versionsByLesson[$lessonId][] = $version;
            if ((int) ($version['applicable_slot'] ?? 0) === 1 && ($version['superseded_at'] ?? null) === null) {
                $applicableByLesson[$lessonId] = $version;
            } elseif (($version['superseded_at'] ?? null) !== null) {
                $historical++;
            }
        }
        $scheduledIds = array_keys($applicableByLesson);
        $scheduledStandardIds = array_values(array_filter($scheduledIds, static fn(int $id): bool => isset($standardIdSet[$id])));
        $scheduledCount = count($scheduledStandardIds);
        $owedScheduledCount = count(array_filter($scheduledIds, static fn(int $id): bool => isset($owedReplacementIdSet[$id])));
        $unscheduledIds = array_values(array_diff($lessonIds, $scheduledStandardIds));

        $byState = array();
        $pointerSet = 0;
        $pointerExpectedNull = 0;
        $pointerConflicts = array();
        $authorisedIds = array();
        $sequences = array();
        $duplicateSequences = array();
        foreach ($lessons as $lesson) {
            $state = (string) ($lesson['lifecycle_state'] ?? $lesson['status'] ?? '');
            $byState[$state] = (int) ($byState[$state] ?? 0) + 1;
            if ($state === 'authorised') $authorisedIds[] = (int) ($lesson['id'] ?? 0);
            $sequence = (int) ($lesson['canonical_sequence'] ?? $lesson['sequence_number'] ?? 0);
            if ($sequence > 0) {
                if (isset($sequences[$sequence])) $duplicateSequences[] = $sequence;
                $sequences[$sequence] = true;
            }
            $pointer = $lesson['current_schedule_version_id'] ?? null;
            $model = (string) ($lesson['record_model'] ?? '');
            if ($pointer !== null) {
                $pointerSet++;
                if ($model === 'canonical_term_lesson_v1') $pointerConflicts[] = (int) ($lesson['id'] ?? 0);
            } elseif ($model === 'canonical_term_lesson_v1') {
                $pointerExpectedNull++;
            }
        }
        $missingSequences = array();
        for ($sequence = 1; $sequence <= $allocation; $sequence++) if (!isset($sequences[$sequence])) $missingSequences[] = $sequence;

        $futureScheduled = 0;
        if ($now !== '') {
            foreach ($applicableByLesson as $version) {
                if ((string) ($version['starts_at_utc'] ?? '') > $now) $futureScheduled++;
            }
        }

        $intervalAssessment = $this->intervalAssessment($intervals, $claim);
        $attempts = $this->attempts($audit, $lessons, $applicableByLesson);
        $recurringClaim = $this->recurringClaim($audit);
        $standardApplicableByLesson = array_intersect_key($applicableByLesson, $standardIdSet);
        $stateProvesRecovery = $this->stateProvesRecovery($allocation, $standard, $standardApplicableByLesson, $intervalAssessment);
        $cleanupVerified = $attempts['cleanup_verified'];
        $recoveryVerified = $attempts['recovery_claimed'] && $stateProvesRecovery;
        $attempts['recovery_state_proves'] = $stateProvesRecovery;
        $attempts['recovery_verified'] = $recoveryVerified;

        $closureBlockers = array();
        if ($authorisedIds) {
            $closureBlockers[] = array(
                'code' => 'authorised_canonical_lesson_exists',
                'detail' => count($authorisedIds) . ' canonical lesson(s) remain authorised: #' . implode(', #', array_slice(array_filter($authorisedIds), 0, 8)),
            );
        }
        if ($futureScheduled > 0) {
            $closureBlockers[] = array(
                'code' => 'active_future_schedule_exists',
                'detail' => $futureScheduled . ' applicable future schedule version(s) remain.',
            );
        }
        if ($capacityPermitted && !empty($intervalAssessment['claim_active']) && (int) $intervalAssessment['protected'] > 0) {
            $closureBlockers[] = array(
                'code' => 'active_protected_capacity_exists',
                'detail' => (int) $intervalAssessment['protected'] . ' protected capacity interval(s) remain on an active claim.',
            );
        }
        if ($capacityPermitted && !$intervalAssessment['available']) {
            $closureBlockers[] = array('code' => 'capacity_not_assessed', 'detail' => 'Protected capacity could not be read, so closure blockers are incomplete.');
        }
        if (!$capacityPermitted) {
            $closureBlockers[] = array('code' => 'capacity_permission', 'detail' => 'Protected capacity requires the finance capability, so closure blockers are incomplete for this role.');
        }

        $findings = array();
        $findings[] = self::finding(
            self::STATUS_CONFIRMED,
            'info',
            'term_identity',
            'The exact Term record was opened',
            'Term #' . (int) ($term['id'] ?? 0) . ' is ' . self::termLabel($term) . ' in state ' . self::human((string) ($term['lifecycle_state'] ?? $term['status'] ?? 'unknown')) . '.',
            'terms'
        );
        if ((string) ($term['record_model'] ?? '') !== 'canonical_enrolment_term_v1') {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'term_legacy', 'This is a legacy Phase-1 Term', 'Canonical Term diagnostics do not apply. The legacy record remains readable and no canonical lesson, funding or capacity claim is inferred.', 'terms');
        }
        if (!$lessonsAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'lessons_unavailable', 'The lesson records could not be read', 'The lessons source failed. No lesson count, schedule state or allocation conclusion is drawn from it.', 'lessons');
        } elseif ($lessonIds) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                $scheduledCount < $allocation ? 'warning' : 'info',
                'term_lesson_allocation',
                'Lesson records do not match the allocation',
                count($standard) . ' standard lesson record(s) exist for an allocation of ' . $allocation . '; ' . $scheduledCount . ' have an applicable canonical schedule version and ' . count($unscheduledIds) . ' do not.',
                'lessons'
            );
            if ($pointerConflicts) {
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'critical',
                    'canonical_lesson_legacy_pointer_set',
                    'A canonical lesson carries a legacy schedule pointer',
                    'Lesson(s) #' . implode(', #', $pointerConflicts) . ' are canonical_term_lesson_v1 but set current_schedule_version_id. The canonical schedule validator fails closed for this shape.',
                    'lessons'
                );
            } elseif (!$versionsAvailable) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'schedule_versions_unavailable', 'The canonical schedule versions could not be read', 'The schedule-version source failed. The unset current-version pointer is not used to infer that sessions are missing or present.', 'canonical_lesson_schedule_versions');
            } elseif ($pointerExpectedNull > 0) {
                $versionNames = array();
                foreach ($applicableByLesson as $scheduledLessonId => $scheduledVersion) {
                    $versionNames[] = 'lesson #' . (int) $scheduledLessonId . ' version #' . (int) ($scheduledVersion['id'] ?? 0);
                }
                $versionText = $versionNames === array() ? '' : ' The applicable canonical version(s) are ' . implode(', ', array_slice($versionNames, 0, 4)) . '.';
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'info',
                    'canonical_pointer_expected_null',
                    'The unset current-version pointer is expected, not a missing schedule',
                    $pointerExpectedNull . ' canonical lesson(s) have current_schedule_version_id unset, which is the required canonical shape and is not a missing schedule. The schedule truth is the applicable row in canonical_lesson_schedule_versions, not that pointer.' . $versionText,
                    'lessons'
                );
            }
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'no_lessons', 'No lesson records were read', 'No canonical lesson row was found for this Term. That is an empty read, not proof that the Term is healthy.', 'lessons');
        }
        if ($duplicateSequences) {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'critical', 'duplicate_canonical_sequence', 'Two lessons share one canonical sequence', 'Canonical sequence(s) ' . implode(', ', array_unique($duplicateSequences)) . ' are duplicated in this Term.', 'lessons');
        }

        if ($capacityPermitted) {
            if ($intervalAssessment['available']) {
                if ($intervalAssessment['mismatch_count'] > 0) {
                    $mismatchText = array();
                    foreach (array_slice($intervalAssessment['mismatches'], 0, 4) as $mismatch) {
                        $mismatchText[] = 'interval ' . $mismatch['expected_session'] . ' starts ' . $mismatch['actual_starts_at_utc']
                            . ' but the weekly recurrence expects ' . $mismatch['expected_starts_at_utc']
                            . ($mismatch['occupies_session'] > 0 ? ' (the session-' . $mismatch['occupies_session'] . ' date)' : '');
                    }
                    $findings[] = self::finding(
                        $attempts['activation_session_mismatch'] ? self::STATUS_CONFIRMED : self::STATUS_INFERRED,
                        'critical',
                        'protected_interval_session_mismatch',
                        'A protected capacity interval is outside its recurring session',
                        implode('; ', $mismatchText) . '.',
                        'commercial_capacity_claim_intervals'
                    );
                } else {
                    $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'protected_intervals_ordered', 'Protected capacity intervals follow the recurring sessions', $intervalAssessment['interval_count'] . ' interval(s) are in weekly session order.', 'commercial_capacity_claim_intervals');
                }
                if ((int) $intervalAssessment['claim_count'] > 1) {
                    $findings[] = self::finding(self::STATUS_CONFIRMED, 'warning', 'multiple_capacity_claims', 'More than one protected capacity claim is bound to this Term', (int) $intervalAssessment['claim_count'] . ' claims supply the interval evidence. The report shows the combined intervals; review the claim aggregate.', 'commercial_capacity_claim_intervals');
                }
            } else {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'capacity_unavailable', 'Protected capacity could not be read', 'The capacity source failed or was not recorded; this is not a healthy zero.', 'commercial_capacity_claim_intervals');
            }
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'capacity_permission', 'Protected capacity was not assessed for your role', 'The finance capability is required to read the protected interval evidence. Nothing is inferred from its absence.', 'commercial_capacity_claim_intervals');
        }

        if ($recurringClaim !== null && !$versionsAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'recurring_dates_claim_unverifiable', 'The recurring-dates claim cannot be checked', 'The claim is recorded, but the schedule-version source failed. The claim is not accepted or rejected without applied schedule evidence.', 'platform_audit_events');
        } elseif ($recurringClaim !== null) {
            $contradicted = $recurringClaim['matched'] > $scheduledCount;
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                $contradicted ? 'critical' : 'info',
                $contradicted ? 'recurring_dates_claim_contradicted' : 'recurring_dates_claim_matches',
                $contradicted ? 'The all-dates-matched claim is contradicted' : 'The recurring-dates claim matches the scheduled evidence',
                'The recorded claim says ' . $recurringClaim['matched'] . ' of ' . $recurringClaim['expected'] . ' recurring dates matched; the current state has ' . $scheduledCount . ' applicable schedule version(s) across ' . count($standard) . ' lesson record(s).',
                'platform_audit_events'
            );
        }

        if (!$termEventsAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'term_events_unavailable', 'The Term lifecycle events could not be read', 'The lifecycle-event source failed. The timeline is incomplete and no lifecycle conclusion is drawn from it.', 'term_lifecycle_events');
        }
        if (!$auditAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'audit_unavailable', 'The record audit timeline could not be read', 'The audit source failed. The failed attempt, retry blocker, cleanup and recovery findings remain unknown rather than clean.', 'platform_audit_events');
        }
        if ($attempts['failed']) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                'critical',
                'activation_attempt_failed',
                'An activation attempt failed',
                'Attempt ' . ($attempts['attempt'] > 0 ? (string) $attempts['attempt'] : '?') . ' is recorded as failed'
                    . ($attempts['failure_reason'] !== '' ? ' with reason ' . $attempts['failure_reason'] : '') . '. A failed attempt is not rolled back merely because a later state exists.',
                'platform_audit_events'
            );
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'activation_attempt_not_recorded', 'No failed activation attempt is recorded', 'No durable failure receipt was read. The absence of a receipt is unknown evidence, not a clean attempt.', 'platform_audit_events');
        }
        if ($attempts['retry_blocked']) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                'warning',
                'activation_retry_blocked',
                'The retry is blocked',
                'The recorded retry blocker is ' . ($attempts['blocker_code'] !== '' ? $attempts['blocker_code'] : 'unspecified') . '. This is a separate fact from the original failure.',
                'platform_audit_events'
            );
        }
        if ($attempts['activation_session_mismatch']) {
            $findings[] = self::finding(
                self::STATUS_INFERRED,
                'critical',
                'activation_selected_wrong_sequence',
                'The attempt selected a lesson outside the requested session',
                'The activation request named session ' . $attempts['requested_session'] . ' but selected canonical sequence ' . $attempts['selected_sequence'] . '. The attempt metadata and the interval state agree on this mismatch; no transaction-body receipt proves the internal cause, so this remains inferred.',
                'platform_audit_events'
            );
        }
        if ($cleanupVerified) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                'info',
                'cleanup_verified',
                'Cleanup is verified',
                'Cleanup evidence exists and its verification flag is true. Cleanup is not recovery: it proves the correction step, not that the Term now has every scheduled session.',
                'platform_audit_events'
            );
        }
        if ($recoveryVerified) {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'recovery_verified', 'Recovery is verified', 'Recovery evidence exists and current state proves ' . $allocation . ' of ' . $allocation . ' canonical sessions are scheduled in recurring order.', 'platform_audit_events');
        } elseif ($attempts['recovery_claimed']) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'critical', 'recovery_claim_unproven', 'Recovery is claimed but not proven by current state', 'A recovery claim is recorded, but current state does not show ' . $allocation . ' scheduled sessions in recurring order. The claim is not accepted.', 'platform_audit_events');
        } elseif ($cleanupVerified) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'recovery_not_inferred', 'Recovery is not verified from cleanup', 'No recovery evidence is recorded. The verified cleanup does not prove recovery and is not treated as one.', 'platform_audit_events');
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'recovery_not_recorded', 'No recovery or cleanup receipt is recorded', 'Neither cleanup nor recovery evidence was read. This is unknown evidence, not a healthy Term.', 'platform_audit_events');
        }
        if (!$fundingPermitted) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'funding_permission', 'Term funding was not assessed for your role', 'The finance capability is required to read the funding plan. The funding row is not shown as zero or healthy.', 'commercial_term_funding_plans');
        } elseif (!$fundingAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'funding_unavailable', 'Term funding could not be read', 'The funding source failed. It is not shown as no plan and it is not shown as healthy.', 'commercial_term_funding_plans');
        } elseif ($funding === array()) {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'warning', 'funding_not_recorded', 'No funding plan is recorded for this Term', 'The Term is not commercially funded in the current evidence. This is a recorded state, not an unread source.', 'commercial_term_funding_plans');
        } else {
            $committed = (int) ($funding['committed_sessions'] ?? 0);
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                $committed === $allocation ? 'info' : 'warning',
                'funding_plan_recorded',
                'The funding plan was read',
                'The funding plan commits ' . $committed . ' session(s); the effective count is ' . (int) ($funding['effective_sessions'] ?? 0) . '.',
                'commercial_term_funding_plans'
            );
        }

        $expectedActual = $this->expectedActual($term, $standard, $scheduledCount, $attempts, $intervalAssessment, $recurringClaim, $funding, $fundingPermitted, $fundingAvailable, $capacityPermitted, $lessonsAvailable, $versionsAvailable);
        $lessonRows = array();
        foreach ($lessons as $lesson) {
            $lessonId = (int) ($lesson['id'] ?? 0);
            $version = $applicableByLesson[$lessonId] ?? null;
            $lessonRows[] = array(
                'lesson_id' => $lessonId,
                'reference' => (string) ($lesson['reference_code'] ?? ''),
                'sequence' => (int) ($lesson['canonical_sequence'] ?? $lesson['sequence_number'] ?? 0),
                'type' => (string) ($lesson['lesson_type'] ?? ''),
                'state' => (string) ($lesson['lifecycle_state'] ?? $lesson['status'] ?? ''),
                'record_model' => (string) ($lesson['record_model'] ?? ''),
                'current_schedule_version_id' => $lesson['current_schedule_version_id'] ?? null,
                'applicable_version_id' => $version === null ? null : (int) ($version['id'] ?? 0),
                'starts_at_utc' => $version === null ? '' : (string) ($version['starts_at_utc'] ?? ''),
                'scheduled' => $version !== null,
                'version_count' => count($versionsByLesson[$lessonId] ?? array()),
            );
        }

        return array(
            'type' => 'term',
            'identity' => array(
                'type_label' => 'Term',
                'title' => 'Term ' . (int) ($term['sequence_number'] ?? 0) . ' · ' . (string) ($term['reference_code'] ?? ('#' . (int) ($term['id'] ?? 0))),
                'reference' => (string) ($term['reference_code'] ?? ''),
                'record_id' => (int) ($term['id'] ?? 0),
                'record_model' => (string) ($term['record_model'] ?? ''),
                'state' => (string) ($term['lifecycle_state'] ?? $term['status'] ?? ''),
                'state_label' => self::human((string) ($term['lifecycle_state'] ?? $term['status'] ?? 'unknown')),
                'sequence' => (int) ($term['sequence_number'] ?? 0),
                'enrolment_id' => (int) ($term['enrolment_id'] ?? 0),
                'enrolment_reference' => (string) ($enrolment['reference_code'] ?? ''),
                'student_name' => (string) ($enrolment['student_name'] ?? ''),
                'course_name' => (string) ($enrolment['course_name'] ?? ''),
                'teacher_name' => (string) ($enrolment['teacher_name'] ?? ''),
                'allocation' => $allocation,
                'replacement_allowance' => (int) ($term['replacement_allowance'] ?? 0),
                'payment_state' => (string) ($term['payment_state'] ?? ''),
                'starts_at' => (string) ($term['starts_at'] ?? ''),
                'ends_at' => (string) ($term['ends_at'] ?? ''),
            ),
            'state' => array(
                'term' => array(
                    'state' => (string) ($term['lifecycle_state'] ?? $term['status'] ?? ''),
                    'applicable_slot' => $term['applicable_slot'] ?? null,
                    'allocation' => $allocation,
                    'replacement_allowance' => (int) ($term['replacement_allowance'] ?? 0),
                    'payment_state' => (string) ($term['payment_state'] ?? ''),
                ),
                'lessons' => array(
                    'source_available' => $lessonsAvailable,
                    'total' => count($lessons),
                    'standard' => count($standard),
                    'replacement' => count($replacement),
                    'owed_replacement' => count($owedReplacement),
                    'by_state' => $byState,
                    'scheduled' => $scheduledCount,
                    'unscheduled' => count($unscheduledIds),
                    'missing_sequences' => $missingSequences,
                    'duplicate_sequences' => array_values(array_unique($duplicateSequences)),
                    'authorised_ids' => array_values(array_filter($authorisedIds)),
                ),
                'schedule' => array(
                    'source_available' => $versionsAvailable,
                    'applicable_versions' => $scheduledCount,
                    'owed_replacement_applicable_versions' => $owedScheduledCount,
                    'historical_versions' => $historical,
                    'lessons_with_versions' => count($versionsByLesson),
                    'pointer_set' => $pointerSet,
                    'pointer_expected_null' => $pointerExpectedNull,
                    'pointer_conflicts' => $pointerConflicts,
                    'future_applicable' => $futureScheduled,
                ),
                'capacity' => array(
                    'permitted' => $capacityPermitted,
                    'available' => $intervalAssessment['available'],
                    'claim_id' => (int) ($claim['id'] ?? 0),
                    'claim_state' => (string) ($claim['state'] ?? ''),
                    'claim_count' => $intervalAssessment['claim_count'],
                    'interval_count' => $intervalAssessment['interval_count'],
                    'protected' => $intervalAssessment['protected'],
                    'ordered' => $intervalAssessment['ordered'],
                    'mismatch_count' => $intervalAssessment['mismatch_count'],
                    'mismatches' => $intervalAssessment['mismatches'],
                ),
                'funding' => array(
                    'permitted' => $fundingPermitted,
                    'available' => $fundingPermitted && $fundingAvailable,
                    'funded' => $fundingPermitted && $fundingAvailable ? $funding !== array() : null,
                    'committed_sessions' => $fundingPermitted && $fundingAvailable && $funding !== array() ? (int) ($funding['committed_sessions'] ?? 0) : null,
                    'effective_sessions' => $fundingPermitted && $fundingAvailable && $funding !== array() ? (int) ($funding['effective_sessions'] ?? 0) : null,
                ),
                'closure_blockers' => $closureBlockers,
            ),
            'findings' => $findings,
            'findings_summary' => self::summary($findings),
            'expected_actual' => $expectedActual,
            'attempts' => $attempts,
            'recurring_claim' => $recurringClaim,
            'lessons' => $lessonRows,
            'intervals' => $intervalAssessment['intervals'],
            'term_events' => $termEvents,
            'audit' => $audit,
        );
    }

    /** @param list<array<string,mixed>> $findings @return array{confirmed:int,inferred:int,unknown:int,total:int} */
    public static function summary(array $findings): array {
        $summary = array('confirmed' => 0, 'inferred' => 0, 'unknown' => 0, 'total' => count($findings));
        foreach ($findings as $finding) {
            $status = (string) ($finding['status'] ?? self::STATUS_UNKNOWN);
            if (isset($summary[$status])) $summary[$status]++;
        }
        return $summary;
    }

    /**
     * @param list<array<string,mixed>> $intervals
     * @return array<string,mixed>
     */
    private function intervalAssessment(array $intervals, array $claim): array {
        $normalised = array();
        foreach ($intervals as $interval) {
            $normalised[] = array(
                'interval_id' => (int) ($interval['id'] ?? 0),
                'claim_id' => (int) ($interval['claim_id'] ?? 0),
                'expected_session' => (int) ($interval['expected_session'] ?? 0),
                'state' => (string) ($interval['state'] ?? ''),
                'starts_at_utc' => (string) ($interval['starts_at_utc'] ?? ''),
                'ends_at_utc' => (string) ($interval['ends_at_utc'] ?? ''),
                'schedule_timezone' => (string) ($interval['schedule_timezone'] ?? ''),
            );
        }
        usort($normalised, static fn(array $a, array $b): int => $a['expected_session'] <=> $b['expected_session']);
        $protected = count(array_filter($normalised, static fn(array $interval): bool => $interval['state'] === 'protected'));
        $available = $claim !== array() && $normalised !== array();
        $claimActive = (string) ($claim['state'] ?? '') === 'active';
        $anchor = null;
        $expectedBySession = array();
        foreach ($normalised as $interval) {
            if ($interval['expected_session'] === 1) { $anchor = $interval['starts_at_utc']; break; }
        }
        if ($anchor === null && $normalised) $anchor = $normalised[0]['starts_at_utc'];
        if ($anchor !== null && $anchor !== '') {
            try {
                $base = new \DateTimeImmutable($anchor, new \DateTimeZone('UTC'));
                foreach ($normalised as $interval) {
                    if ($interval['expected_session'] < 1) continue;
                    $expectedBySession[$interval['expected_session']] = $base->modify('+' . (($interval['expected_session'] - 1) * 7) . ' days')->format('Y-m-d H:i:s');
                }
            } catch (\Throwable) {
                $expectedBySession = array();
            }
        }
        $expectedToSession = array();
        foreach ($expectedBySession as $session => $start) $expectedToSession[$start] = $session;
        $mismatches = array();
        foreach ($normalised as $interval) {
            $session = $interval['expected_session'];
            if ($session < 1) continue;
            $expected = $expectedBySession[$session] ?? null;
            if ($expected !== null && $interval['starts_at_utc'] !== '' && $interval['starts_at_utc'] !== $expected) {
                $mismatches[] = array(
                    'expected_session' => $session,
                    'expected_starts_at_utc' => $expected,
                    'actual_starts_at_utc' => $interval['starts_at_utc'],
                    'occupies_session' => (int) ($expectedToSession[$interval['starts_at_utc']] ?? 0),
                );
            }
        }
        $claimIds = array_values(array_unique(array_filter(array_map(static fn(array $interval): int => (int) ($interval['claim_id'] ?? 0), $normalised))));
        return array(
            'available' => $available,
            'claim_active' => $claimActive,
            'claim_count' => count($claimIds),
            'interval_count' => count($normalised),
            'protected' => $protected,
            'ordered' => $mismatches === array(),
            'mismatch_count' => count($mismatches),
            'mismatches' => $mismatches,
            'intervals' => $normalised,
        );
    }

    /**
     * @param list<array<string,mixed>> $audit
     * @return array<string,mixed>
     */
    private function attempts(array $audit, array $lessons, array $applicableByLesson): array {
        $result = array(
            'failed' => false,
            'retry_blocked' => false,
            'cleanup_verified' => false,
            'recovery_claimed' => false,
            'recovery_verified' => false,
            'recovery_state_proves' => false,
            'attempt' => 0,
            'requested_session' => 0,
            'selected_sequence' => 0,
            'selected_lesson_id' => 0,
            'activation_session_mismatch' => false,
            'failure_reason' => '',
            'blocker_code' => '',
        );
        $lessonSequences = array();
        foreach ($lessons as $lesson) {
            $lessonSequences[(int) ($lesson['id'] ?? 0)] = (int) ($lesson['canonical_sequence'] ?? $lesson['sequence_number'] ?? 0);
        }
        foreach ($audit as $event) {
            $type = strtolower((string) ($event['event'] ?? ''));
            $detail = is_array($event['detail'] ?? null) ? $event['detail'] : array();
            if (str_contains($type, 'activation_failed') || str_contains($type, 'attempt_failed')) {
                $result['failed'] = true;
                $result['attempt'] = (int) ($detail['attempt'] ?? $result['attempt']);
                $result['failure_reason'] = (string) ($detail['reason_code'] ?? $detail['detail'] ?? $result['failure_reason']);
                $result['requested_session'] = (int) ($detail['requested_session'] ?? $result['requested_session']);
                $result['selected_sequence'] = (int) ($detail['selected_canonical_sequence'] ?? $result['selected_sequence']);
                $result['selected_lesson_id'] = (int) ($detail['selected_lesson_id'] ?? $result['selected_lesson_id']);
            }
            if (str_contains($type, 'activation_requested') || str_contains($type, 'activation_attempted')) {
                $result['attempt'] = (int) ($detail['attempt'] ?? $result['attempt']);
                $result['requested_session'] = (int) ($detail['requested_session'] ?? $result['requested_session']);
                $result['selected_sequence'] = (int) ($detail['selected_canonical_sequence'] ?? $result['selected_sequence']);
                $result['selected_lesson_id'] = (int) ($detail['selected_lesson_id'] ?? $result['selected_lesson_id']);
            }
            if (str_contains($type, 'retry_blocked') || str_contains($type, 'retry_refused')) {
                $result['retry_blocked'] = true;
                $result['blocker_code'] = (string) ($detail['blocker_code'] ?? $detail['reason_code'] ?? $result['blocker_code']);
            }
            if (str_contains($type, 'cleanup_verified') && (int) ($detail['verified'] ?? 0) === 1) $result['cleanup_verified'] = true;
            if (str_contains($type, 'recovery_verified') && (int) ($detail['verified'] ?? 0) === 1) $result['recovery_claimed'] = true;
        }
        if ($result['selected_lesson_id'] > 0 && $result['selected_sequence'] < 1) {
            $result['selected_sequence'] = (int) ($lessonSequences[$result['selected_lesson_id']] ?? 0);
        }
        if (!$result['selected_sequence'] && $result['selected_lesson_id'] > 0) {
            $result['selected_sequence'] = (int) ($lessonSequences[$result['selected_lesson_id']] ?? 0);
        }
        $result['activation_session_mismatch'] = $result['requested_session'] > 0
            && $result['selected_sequence'] > 0
            && $result['requested_session'] !== $result['selected_sequence'];
        return $result;
    }

    /** @return array{matched:int,expected:int}|null */
    private function recurringClaim(array $audit): ?array {
        $claim = null;
        foreach ($audit as $event) {
            $type = strtolower((string) ($event['event'] ?? ''));
            $detail = is_array($event['detail'] ?? null) ? $event['detail'] : array();
            $isRecurring = str_contains($type, 'recurring') || str_contains((string) ($detail['claim'] ?? ''), 'recurring');
            if (!$isRecurring) continue;
            $matched = (int) ($detail['matched'] ?? $detail['recurring_dates_matched'] ?? 0);
            $expected = (int) ($detail['expected'] ?? $detail['recurring_dates_expected'] ?? 0);
            if ($matched > 0) {
                $claim = array('matched' => $matched, 'expected' => $expected > 0 ? $expected : 12);
            }
        }
        return $claim;
    }

    private function stateProvesRecovery(int $allocation, array $standard, array $applicableByLesson, array $intervalAssessment): bool {
        if ($allocation < 1) return false;
        if (count($standard) < $allocation || count($applicableByLesson) < $allocation) return false;
        $sequences = array();
        foreach ($standard as $lesson) {
            $sequence = (int) ($lesson['canonical_sequence'] ?? $lesson['sequence_number'] ?? 0);
            if ($sequence < 1) return false;
            $sequences[$sequence] = true;
        }
        for ($sequence = 1; $sequence <= $allocation; $sequence++) if (!isset($sequences[$sequence])) return false;
        if (!$intervalAssessment['available'] || !$intervalAssessment['ordered']) return false;
        if ((int) $intervalAssessment['interval_count'] < $allocation) return false;
        $sessions = array();
        foreach ($intervalAssessment['intervals'] as $interval) $sessions[(int) $interval['expected_session']] = true;
        for ($session = 1; $session <= $allocation; $session++) if (!isset($sessions[$session])) return false;
        return true;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function expectedActual(array $term, array $standard, int $scheduledCount, array $attempts, array $intervalAssessment, ?array $recurringClaim, array $funding, bool $fundingPermitted, bool $fundingAvailable, bool $capacityPermitted, bool $lessonsAvailable, bool $versionsAvailable): array {
        $allocation = (int) ($term['lesson_allocation'] ?? 12);
        $rows = array();
        $rows[] = array(
            'field' => 'Lesson allocation vs records',
            'expected' => (string) $allocation . ' standard sessions',
            'actual' => $lessonsAvailable ? (string) count($standard) . ' standard lesson record(s)' : 'Unavailable: the lesson source failed',
            'state' => !$lessonsAvailable ? 'unavailable' : (count($standard) === $allocation ? 'match' : 'mismatch'),
            'historical' => false,
            'evidence' => 'terms.lesson_allocation vs lessons',
        );
        $rows[] = array(
            'field' => 'Scheduled occurrences',
            'expected' => (string) $allocation . ' applicable schedule versions',
            'actual' => $versionsAvailable ? (string) $scheduledCount . ' applicable schedule version(s)' : 'Unavailable: the schedule-version source failed',
            'state' => !$versionsAvailable ? 'unavailable' : ($scheduledCount === $allocation ? 'match' : 'mismatch'),
            'historical' => false,
            'evidence' => 'canonical_lesson_schedule_versions',
        );
        $canonicalTerm = (string) ($term['record_model'] ?? '') === 'canonical_enrolment_term_v1';
        $rows[] = array(
            'field' => 'Canonical current-version pointer',
            'expected' => $canonicalTerm ? 'Unset for canonical_term_lesson_v1' : 'Legacy pointer when a legacy schedule exists',
            'actual' => !$versionsAvailable ? 'Unavailable: the schedule-version source failed' : $this->pointerActual($standard),
            'state' => !$versionsAvailable ? 'unavailable' : 'match',
            'historical' => false,
            'evidence' => 'lessons.current_schedule_version_id',
        );
        if ($attempts['activation_session_mismatch']) {
            $rows[] = array(
                'field' => 'Activation requested session vs selected lesson',
                'expected' => 'Session ' . (int) $attempts['requested_session'],
                'actual' => 'Canonical sequence ' . (int) $attempts['selected_sequence'] . ($attempts['selected_lesson_id'] > 0 ? ' (lesson #' . (int) $attempts['selected_lesson_id'] . ')' : ''),
                'state' => 'mismatch',
                'historical' => true,
                'evidence' => 'platform_audit_events activation attempt metadata',
            );
        }
        if ($capacityPermitted && $intervalAssessment['available'] && $intervalAssessment['mismatch_count'] > 0) {
            foreach (array_slice($intervalAssessment['mismatches'], 0, 3) as $mismatch) {
                $rows[] = array(
                    'field' => 'Protected interval for session ' . (int) $mismatch['expected_session'],
                    'expected' => $mismatch['expected_starts_at_utc'] . ' UTC (weekly recurrence)',
                    'actual' => $mismatch['actual_starts_at_utc'] . ' UTC' . ($mismatch['occupies_session'] > 0 ? ' (session ' . (int) $mismatch['occupies_session'] . ' date)' : ''),
                    'state' => 'mismatch',
                    'historical' => true,
                    'evidence' => 'commercial_capacity_claim_intervals',
                );
            }
        }
        if ($recurringClaim !== null) {
            $rows[] = array(
                'field' => 'All 12 recurring dates matched claim',
                'expected' => (string) $recurringClaim['matched'] . ' of ' . (string) $recurringClaim['expected'] . ' matched (recorded claim)',
                'actual' => $versionsAvailable ? (string) $scheduledCount . ' applied schedule version(s) in current state' : 'Unavailable: the schedule-version source failed',
                'state' => !$versionsAvailable ? 'unavailable' : ($recurringClaim['matched'] > $scheduledCount ? 'contradicted' : 'match'),
                'historical' => false,
                'evidence' => 'platform_audit_events recurring-date claim vs canonical_lesson_schedule_versions',
            );
        }
        if ($fundingPermitted && $fundingAvailable) {
            $committed = $funding === array() ? null : (int) ($funding['committed_sessions'] ?? 0);
            $rows[] = array(
                'field' => 'Term funding',
                'expected' => (string) $allocation . ' committed sessions',
                'actual' => $committed === null ? 'No funding plan recorded' : (string) $committed . ' committed session(s)',
                'state' => $committed === null ? 'not_recorded' : ($committed === $allocation ? 'match' : 'mismatch'),
                'historical' => false,
                'evidence' => 'commercial_term_funding_plans',
            );
        } elseif ($fundingPermitted) {
            $rows[] = array(
                'field' => 'Term funding',
                'expected' => (string) $allocation . ' committed sessions',
                'actual' => 'Unavailable: the funding source failed',
                'state' => 'unavailable',
                'historical' => false,
                'evidence' => 'commercial_term_funding_plans',
            );
        } else {
            $rows[] = array(
                'field' => 'Term funding',
                'expected' => (string) $allocation . ' committed sessions',
                'actual' => 'Not assessed: finance capability required',
                'state' => 'permission',
                'historical' => false,
                'evidence' => 'commercial_term_funding_plans',
            );
        }
        if (!$capacityPermitted) {
            $rows[] = array(
                'field' => 'Protected capacity',
                'expected' => (string) $allocation . ' protected intervals',
                'actual' => 'Not assessed: finance capability required',
                'state' => 'permission',
                'historical' => false,
                'evidence' => 'commercial_capacity_claim_intervals',
            );
        } elseif (!$intervalAssessment['available']) {
            $rows[] = array(
                'field' => 'Protected capacity',
                'expected' => (string) $allocation . ' protected intervals',
                'actual' => 'Unavailable: the capacity source failed or is not recorded',
                'state' => 'unavailable',
                'historical' => false,
                'evidence' => 'commercial_capacity_claim_intervals',
            );
        }
        return $rows;
    }

    private function pointerActual(array $lessons): string {
        $set = array();
        foreach ($lessons as $lesson) {
            if (($lesson['current_schedule_version_id'] ?? null) !== null) $set[] = '#' . (int) ($lesson['id'] ?? 0) . ' → version #' . (int) $lesson['current_schedule_version_id'];
        }
        return $set === array() ? 'Unset on every canonical lesson' : 'Set: ' . implode(', ', array_slice($set, 0, 4));
    }

    private static function termLabel(array $term): string {
        $reference = (string) ($term['reference_code'] ?? '');
        $sequence = (int) ($term['sequence_number'] ?? 0);
        return 'Term ' . $sequence . ($reference !== '' ? ' (' . $reference . ')' : '');
    }

    private static function finding(string $status, string $severity, string $code, string $title, string $detail, string $source): array {
        if (!in_array($status, array(self::STATUS_CONFIRMED, self::STATUS_INFERRED, self::STATUS_UNKNOWN), true)) $status = self::STATUS_UNKNOWN;
        if (!in_array($severity, self::SEVERITIES, true)) $severity = 'warning';
        return array(
            'code' => $code,
            'status' => $status,
            'status_label' => ucfirst($status),
            'severity' => $severity,
            'title' => $title,
            'detail' => $detail,
            'source' => $source,
        );
    }

    private static function human(string $value): string {
        if ($value === '') return 'Unknown';
        return ucfirst(str_replace('_', ' ', $value));
    }

    /** @return array<string,mixed> */
    private static function row(mixed $row): array {
        if (is_object($row)) return get_object_vars($row);
        return is_array($row) ? $row : array();
    }

    /** @param list<mixed> $rows @return list<array<string,mixed>> */
    private static function rows(array $rows): array {
        return array_values(array_map(static fn(mixed $row): array => self::row($row), $rows));
    }
}
