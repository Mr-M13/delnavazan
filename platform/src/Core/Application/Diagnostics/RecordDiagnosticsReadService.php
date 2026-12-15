<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

use Delnavazan\Platform\Core\Application\CanonicalAttendanceReadService;
use Delnavazan\Platform\Core\Application\CanonicalLessonDeliveryReadService;
use Delnavazan\Platform\Core\Application\CommercialReadService;
use Delnavazan\Platform\Core\Application\NotificationDeliveryStatusReadService;
use Delnavazan\Platform\Core\Application\TermApplicabilityAssessment;

/**
 * Shared, strictly read-only diagnostics for one exact Class (canonical Lesson) or Term record.
 *
 * The interface is opened with the exact record identity, never a search: the caller already has
 * the record it wants to inspect, and this service reads that primary key. Every source is
 * isolated. A source that fails is labelled `unavailable`, a source the actor cannot read is
 * labelled `permission`, and an empty result is labelled `available` with zero records. None of
 * those states is ever promoted to healthy.
 *
 * Permissions are enforced on the entry point, on each section, on each related navigation target
 * and on the Markdown report. A direct URL or a hand-constructed id therefore cannot widen what
 * the actor may read. No method writes, reconciles, dispatches, refreshes a provider, retries a
 * notification, records attendance, or changes availability.
 */
final class RecordDiagnosticsReadService {
    public const BASE_CAP = 'dzn_view_diagnostics';
    public const ATTENDANCE_CAP = 'dzn_view_canonical_attendance_review';
    public const DELIVERY_CAP = 'dzn_manage_canonical_lesson_delivery';
    public const NOTIFICATION_CAP = 'dzn_view_notification_authority';
    public const FINANCE_CAP = 'dzn_view_finance_authority';

    public const TYPES = array('lesson', 'term');

    /**
     * Evidence-bearing timestamps counted by source `data_as_of`, without scheduled/future times
     * such as starts_at_utc, expires_at or next_attempt_at.
     */
    public const EVIDENCE_TIMESTAMPS = array(
        'updated_at', 'created_at', 'occurred_at', 'recorded_at', 'last_attempt_at',
        'evidence_at', 'assigned_at', 'activated_at', 'completed_at', 'cancelled_at',
        'terminated_at', 'superseded_at', 'released_at', 'satisfied_at', 'established_at',
        'decided_at', 'bound_at', 'accepted_at', 'ingested_at', 'provider_occurred_at',
        'handed_off_at', 'sent_at', 'received_at',
    );

    private const RECORD_CAPS = array(
        'lesson' => array(
            'dzn_manage_lessons',
            'dzn_manage_canonical_lessons',
            'dzn_manage_canonical_lesson_schedules',
            'dzn_manage_canonical_lesson_delivery',
            'dzn_view_canonical_attendance_review',
            'dzn_access_enrolment_workspace',
            'dzn_use_enrolment_desk',
        ),
        'term' => array(
            'dzn_manage_terms',
            'dzn_manage_canonical_terms',
            'dzn_manage_enrolments',
            'dzn_access_enrolment_workspace',
            'dzn_use_enrolment_desk',
        ),
    );

    private const SECTIONS = array(
        'lesson' => array('findings', 'state', 'timeline', 'expected', 'related', 'sources', 'attendance', 'delivery', 'notifications'),
        'term' => array('findings', 'state', 'timeline', 'expected', 'related', 'sources', 'funding', 'capacity'),
    );

    private const SECTION_LABELS = array(
        'findings' => 'All findings',
        'state' => 'Current state and dependencies',
        'timeline' => 'Timeline and attempts',
        'expected' => 'Expected vs actual',
        'related' => 'Related records',
        'sources' => 'Source freshness and availability',
        'attendance' => 'Attendance evidence',
        'delivery' => 'Delivery evidence',
        'notifications' => 'Notification evidence',
        'funding' => 'Funding evidence',
        'capacity' => 'Protected capacity evidence',
    );

    /** @var array<string,array<string,mixed>> */
    private array $sources = array();
    private string $readAt = '';
    private string $type = '';
    private int $recordId = 0;
    private string $returnKey = '';

    public function canOpen(string $type): bool {
        $type = RecordDiagnosticsContext::normaliseType($type);
        if ($type === '' || !current_user_can(self::BASE_CAP)) return false;
        foreach (self::RECORD_CAPS[$type] as $capability) if (current_user_can($capability)) return true;
        return false;
    }

    public function assertCanOpen(string $type): void {
        if (!in_array($type, self::TYPES, true)) throw new \InvalidArgumentException('record_type_not_supported');
        if (!current_user_can(self::BASE_CAP)) throw new \RuntimeException('Unauthorized');
        if (!$this->canOpen($type)) throw new \RuntimeException('Unauthorized');
    }

    /** @return array<string,mixed> */
    public function summary(string $type, int $id, string $returnKey = ''): array {
        $report = $this->build($type, $id, $returnKey, array(), 1, RecordAuditTimelineReadService::MAX_PER_PAGE);
        unset($report['extras']);
        return $report;
    }

    /** @return array<string,mixed> */
    public function section(string $type, int $id, string $section, int $page = 1, int $perPage = 25, string $returnKey = ''): array {
        if (!in_array($section, self::SECTIONS[$type] ?? array(), true)) throw new \InvalidArgumentException('section_not_supported');
        $extras = match ($section) {
            'attendance' => array('attendance'),
            'delivery' => array('delivery'),
            'notifications' => array('notifications'),
            'findings', 'expected', 'sources' => $this->allExtras($type),
            default => array(),
        };
        $perPage = max(1, min(RecordAuditTimelineReadService::MAX_PER_PAGE, $perPage));
        $report = $this->build($type, $id, $returnKey, $extras, 1, RecordAuditTimelineReadService::MAX_PER_PAGE);
        $pagination = array('page' => 1, 'per_page' => 0, 'total' => 0, 'pages' => 1);
        if ($section === 'timeline') {
            $all = is_array($report['timeline'] ?? null) ? $report['timeline'] : array();
            $total = count($all);
            $pages = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $pages);
            $report['timeline'] = array_slice($all, ($page - 1) * $perPage, $perPage);
            $pagination = array('page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => $pages);
        }
        return array(
            'key' => $section,
            'title' => self::SECTION_LABELS[$section] ?? ucfirst($section),
            'report' => $report,
            'pagination' => $pagination,
        );
    }

    /** @return array<string,mixed> */
    public function full(string $type, int $id, string $returnKey = ''): array {
        return $this->build($type, $id, $returnKey, $this->allExtras($type), 1, RecordAuditTimelineReadService::MAX_PER_PAGE);
    }

    public function markdown(string $type, int $id, string $returnKey = '', string $issueDescription = ''): string {
        return RecordDiagnosticsReport::markdown($this->full($type, $id, $returnKey), $issueDescription);
    }

    /** @return list<string> */
    public function sectionKeys(string $type): array {
        return self::SECTIONS[$type] ?? array();
    }

    /** @return array<string,mixed> */
    private function build(string $type, int $id, string $returnKey, array $extras, int $page, int $perPage): array {
        $this->assertCanOpen($type);
        if ($id < 1) throw new \InvalidArgumentException('record_identity_required');
        $this->type = $type;
        $this->recordId = $id;
        $this->returnKey = RecordDiagnosticsContext::normaliseReturn($returnKey, $type);
        $this->sources = array();
        $this->readAt = gmdate('Y-m-d H:i:s');
        if ($type === 'lesson') return $this->classReport($id, $extras, $page, $perPage);
        if ($type === 'term') return $this->termReport($id, $extras, $page, $perPage);
        throw new \InvalidArgumentException('record_type_not_supported');
    }

    /** @param list<string> $extras @return array<string,mixed> */
    private function classReport(int $id, array $extras, int $page = 1, int $perPage = RecordAuditTimelineReadService::MAX_PER_PAGE): array {
        $lesson = $this->source('lessons', 'Class record', fn(): ?object => $this->row(
            "SELECT l.* FROM {$this->table('lessons')} l WHERE l.id=%d",
            $id
        ));
        if ($lesson === null) {
            if (($this->sources['lessons']['state'] ?? '') === 'unavailable') throw new \RuntimeException('record_source_unavailable');
            throw new \RuntimeException('record_not_found');
        }
        $lessonArray = (array) $lesson;
        $enrolment = $this->optionalRow('enrolments', 'Enrolment record', (int) ($lessonArray['enrolment_id'] ?? 0));
        $term = $this->optionalRow('terms', 'Term record', (int) ($lessonArray['term_id'] ?? 0));
        $assignment = $this->optionalRow('teacher_assignments', 'Teacher assignment', (int) ($lessonArray['teacher_assignment_id'] ?? 0));
        $student = $this->optionalRow('students', 'Student identity', (int) ($lessonArray['student_id'] ?? 0));
        $teacher = $this->optionalRow('teachers', 'Teacher identity', (int) ($lessonArray['teacher_id'] ?? 0));
        $course = $this->optionalRow('courses', 'Course identity', (int) ($lessonArray['course_id'] ?? 0));

        $versions = $this->source('canonical_lesson_schedule_versions', 'Canonical schedule versions', function () use ($id): array {
            return $this->rows("SELECT * FROM {$this->table('canonical_lesson_schedule_versions')} WHERE lesson_id=%d ORDER BY version_number,id", $id);
        }) ?? array();
        $events = $this->source('canonical_lesson_schedule_events', 'Canonical schedule events', function () use ($id): array {
            return $this->rows("SELECT * FROM {$this->table('canonical_lesson_schedule_events')} WHERE lesson_id=%d ORDER BY event_sequence,id", $id);
        }) ?? array();
        $legacyVersions = $this->source('lesson_schedule_versions', 'Legacy schedule versions', function () use ($id): array {
            return $this->rows("SELECT * FROM {$this->table('lesson_schedule_versions')} WHERE lesson_id=%d ORDER BY version_number,id", $id);
        }) ?? array();
        $meet = $this->source('meet_classrooms', 'Meet classrooms', function () use ($id): array {
            return $this->rows("SELECT id,uid,lesson_id,schedule_version_id,classroom_state,active_slot,recording_state,cohost_state,starts_at_utc,ends_at_utc FROM {$this->table('meet_classrooms')} WHERE lesson_id=%d ORDER BY id DESC", $id);
        }) ?? array();
        $calendar = $this->source('provider_calendar_event_mappings', 'Calendar projections', function () use ($id): array {
            return $this->rows("SELECT id,lesson_id,schedule_version_id,projection_state,mapping_version,active_slot,superseded_by_mapping_id,revoked_at,starts_at_utc,ends_at_utc FROM {$this->table('provider_calendar_event_mappings')} WHERE lesson_id=%d ORDER BY id DESC", $id);
        }) ?? array();
        $auditPage = $this->source('platform_audit_events', 'Audit timeline', function () use ($id, $page, $perPage): array {
            return (new RecordAuditTimelineReadService())->forAggregates(array('lesson' => array($id)), $page, $perPage);
        });
        $audit = is_array($auditPage) ? (array) ($auditPage['rows'] ?? array()) : array();
        if (is_array($auditPage)) {
            if (isset($this->sources['platform_audit_events'])) {
                $this->sources['platform_audit_events']['records'] = (int) ($auditPage['total'] ?? 0);
                $this->sources['platform_audit_events']['detail'] = (int) ($auditPage['total'] ?? 0) . ' audit event(s) recorded for this record and its lessons.';
            }
        }

        $scheduleIntegrity = $this->scheduleIntegrity($id, (string) ($lessonArray['record_model'] ?? ''));
        $canonical = (string) ($lessonArray['record_model'] ?? '') === 'canonical_term_lesson_v1';
        $delivery = in_array('delivery', $extras, true) ? ($canonical ? $this->deliveryEvidence($id, $versions) : $this->legacyEvidence('canonical_lesson_delivery_outcomes', 'Delivery evidence')) : null;
        $attendance = in_array('attendance', $extras, true) ? ($canonical ? $this->attendanceEvidence($id, $lessonArray, $versions) : $this->legacyEvidence('canonical_attendance_cases', 'Attendance evidence')) : null;
        $notifications = in_array('notifications', $extras, true) ? $this->notificationEvidence($id) : null;

        $assessor = (new ClassDiagnosticsAssessor())->assess(array(
            'lesson' => $lessonArray,
            'enrolment' => $enrolment === null ? array() : (array) $enrolment,
            'term' => $term === null ? array() : (array) $term,
            'assignment' => $assignment === null ? array() : (array) $assignment,
            'student' => $student === null ? array() : (array) $student,
            'teacher' => $teacher === null ? array() : (array) $teacher,
            'course' => $course === null ? array() : (array) $course,
            'schedule_versions' => array_map(static fn(object $row): array => (array) $row, $versions),
            'schedule_events' => array_map(static fn(object $row): array => (array) $row, $events),
            'legacy_versions' => array_map(static fn(object $row): array => (array) $row, $legacyVersions),
            'meet' => array_map(static fn(object $row): array => (array) $row, $meet),
            'calendar' => array_map(static fn(object $row): array => (array) $row, $calendar),
            'audit' => $audit,
            'schedule_versions_available' => $this->sourceAvailable('canonical_lesson_schedule_versions'),
            'schedule_events_available' => $this->sourceAvailable('canonical_lesson_schedule_events'),
            'legacy_versions_available' => $this->sourceAvailable('lesson_schedule_versions'),
            'meet_available' => $this->sourceAvailable('meet_classrooms'),
            'calendar_available' => $this->sourceAvailable('provider_calendar_event_mappings'),
            'audit_available' => $this->sourceAvailable('platform_audit_events'),
            'delivery' => $delivery,
            'delivery_permitted' => current_user_can(self::DELIVERY_CAP),
            'delivery_loaded' => in_array('delivery', $extras, true),
            'attendance' => $attendance,
            'attendance_permitted' => current_user_can(self::ATTENDANCE_CAP),
            'attendance_loaded' => in_array('attendance', $extras, true),
            'notifications' => $notifications,
            'notifications_permitted' => current_user_can(self::NOTIFICATION_CAP),
            'notifications_loaded' => in_array('notifications', $extras, true),
            'schedule_integrity' => $scheduleIntegrity,
            'now' => $this->readAt,
        ));
        $assessor['timeline'] = $this->classTimeline($events, $audit);
        $assessor['related'] = $this->classRelated($lessonArray, $enrolment, $term, $student, $teacher, $course);
        $assessor['sources'] = $this->sourceList();
        $assessor['read_at'] = $this->readAt;
        $assessor['return'] = RecordDiagnosticsContext::returnLink($this->returnKey, 'lesson', $id);
        $assessor['sections'] = $this->sectionList('lesson');
        $assessor['capabilities'] = $this->capabilityState();
        $assessor['extras'] = array(
            'attendance' => $attendance,
            'delivery' => $delivery,
            'notifications' => $notifications,
        );
        $assessor['omitted_sections'] = $this->omittedSections('lesson', $extras);
        return $assessor;
    }

    /** @param list<string> $extras @return array<string,mixed> */
    private function termReport(int $id, array $extras, int $page = 1, int $perPage = RecordAuditTimelineReadService::MAX_PER_PAGE): array {
        $term = $this->source('terms', 'Term record', fn(): ?object => $this->row(
            "SELECT t.* FROM {$this->table('terms')} t WHERE t.id=%d",
            $id
        ));
        if ($term === null) {
            if (($this->sources['terms']['state'] ?? '') === 'unavailable') throw new \RuntimeException('record_source_unavailable');
            throw new \RuntimeException('record_not_found');
        }
        $termArray = (array) $term;
        $enrolment = $this->optionalRow('enrolments', 'Enrolment record', (int) ($termArray['enrolment_id'] ?? 0));
        $student = $enrolment === null ? null : $this->optionalRow('students', 'Student identity', (int) ((array) $enrolment)['student_id']);
        $course = $enrolment === null ? null : $this->optionalRow('courses', 'Course identity', (int) ((array) $enrolment)['course_id']);
        $assignment = $this->source('teacher_assignments', 'Teacher assignment', function () use ($enrolment): ?object {
            if ($enrolment === null) return null;
            return $this->row(
                "SELECT a.* FROM {$this->table('teacher_assignments')} a WHERE a.enrolment_id=%d AND a.state='assigned' ORDER BY a.applicable_slot DESC,a.id DESC LIMIT 1",
                (int) ((array) $enrolment)['id']
            );
        });
        $teacher = $assignment === null ? null : $this->optionalRow('teachers', 'Teacher identity', (int) ((array) $assignment)['teacher_id']);

        $lessons = $this->source('lessons', 'Term lessons', function () use ($id): array {
            return $this->rows("SELECT * FROM {$this->table('lessons')} WHERE term_id=%d ORDER BY canonical_sequence,sequence_number,id", $id);
        }) ?? array();
        $lessonIds = array_values(array_filter(array_map(static fn(object $row): int => (int) $row->id, $lessons)));
        $versions = $this->source('canonical_lesson_schedule_versions', 'Canonical schedule versions', function () use ($id): array {
            return $this->rows(
                "SELECT v.* FROM {$this->table('canonical_lesson_schedule_versions')} v
                   INNER JOIN {$this->table('lessons')} l ON l.id=v.lesson_id
                  WHERE l.term_id=%d ORDER BY v.lesson_id,v.version_number,v.id",
                $id
            );
        }) ?? array();
        $termEvents = $this->source('term_lifecycle_events', 'Term lifecycle events', function () use ($id): array {
            return $this->rows("SELECT * FROM {$this->table('term_lifecycle_events')} WHERE term_id=%d ORDER BY event_sequence,id", $id);
        }) ?? array();
        $capacityPermitted = current_user_can(self::FINANCE_CAP);
        $capacity = $this->source('commercial_capacity_claim_intervals', 'Protected capacity', function () use ($id): array {
            return (new CommercialReadService())->protectedCapacityForTerm($id);
        }, $capacityPermitted, self::FINANCE_CAP);
        $capacityClaim = array();
        $capacityIntervals = array();
        if (is_array($capacity)) {
            foreach ($capacity as $row) {
                if ($capacityClaim === array()) {
                    $capacityClaim = array('id' => (int) ($row['claim_id'] ?? 0), 'state' => (string) ($row['claim_state'] ?? ''));
                }
                $capacityIntervals[] = array(
                    'id' => (int) ($row['interval_id'] ?? 0),
                    'claim_id' => (int) ($row['claim_id'] ?? 0),
                    'expected_session' => (int) ($row['expected_session'] ?? 0),
                    'state' => (string) ($row['interval_state'] ?? ''),
                    'starts_at_utc' => (string) ($row['starts_at_utc'] ?? ''),
                    'ends_at_utc' => (string) ($row['ends_at_utc'] ?? ''),
                    'schedule_timezone' => (string) ($row['schedule_timezone'] ?? ''),
                );
            }
        }
        $fundingPermitted = current_user_can(self::FINANCE_CAP);
        $funding = $this->source('commercial_term_funding_plans', 'Term funding', function () use ($id): array {
            $read = (new CommercialReadService())->forTerm($id);
            return !empty($read['commercially_funded']) ? $read : array();
        }, $fundingPermitted, self::FINANCE_CAP);
        $auditPage = $this->source('platform_audit_events', 'Audit timeline', function () use ($id, $lessonIds, $page, $perPage): array {
            return (new RecordAuditTimelineReadService())->forAggregates(array('term' => array($id), 'lesson' => $lessonIds), $page, $perPage);
        });
        $audit = is_array($auditPage) ? (array) ($auditPage['rows'] ?? array()) : array();
        if (is_array($auditPage)) {
            if (isset($this->sources['platform_audit_events'])) {
                $this->sources['platform_audit_events']['records'] = (int) ($auditPage['total'] ?? 0);
                $this->sources['platform_audit_events']['detail'] = (int) ($auditPage['total'] ?? 0) . ' audit event(s) recorded for this Term and its lessons.';
            }
        }
        $assessment = $this->source('term_applicability_assessment', 'Term integrity classification', function () use ($enrolment): array {
            if ($enrolment === null) return array('classification' => TermApplicabilityAssessment::LEGACY_REVIEW_REQUIRED);
            return (new TermApplicabilityAssessment())->inspectForAuthority((int) ((array) $enrolment)['id']);
        });

        $assessor = (new TermDiagnosticsAssessor())->assess(array(
            'term' => $termArray,
            'enrolment' => $enrolment === null ? array() : array_merge((array) $enrolment, array(
                'student_name' => $student === null ? '' : $this->person((array) $student),
                'course_name' => $course === null ? '' : (string) (((array) $course)['name_en'] ?: ((array) $course)['name_fa']),
                'teacher_name' => $teacher === null ? '' : $this->person((array) $teacher),
            )),
            'lessons' => array_map(static fn(object $row): array => (array) $row, $lessons),
            'lessons_available' => $this->sourceAvailable('lessons'),
            'schedule_versions' => array_map(static fn(object $row): array => (array) $row, $versions),
            'schedule_versions_available' => $this->sourceAvailable('canonical_lesson_schedule_versions'),
            'term_events' => array_map(static fn(object $row): array => (array) $row, $termEvents),
            'term_events_available' => $this->sourceAvailable('term_lifecycle_events'),
            'audit_available' => $this->sourceAvailable('platform_audit_events'),
            'capacity_claim' => $capacityClaim,
            'capacity_intervals' => $capacityIntervals,
            'capacity_permitted' => $capacityPermitted,
            'funding' => is_array($funding) ? $funding : null,
            'funding_available' => is_array($funding),
            'funding_permitted' => $fundingPermitted,
            'audit' => $audit,
            'now' => $this->readAt,
        ));
        if (is_array($assessment)) {
            $classification = (string) ($assessment['classification'] ?? '');
            if ($classification === TermApplicabilityAssessment::DATA_INTEGRITY_CONFLICT) {
                $this->sourceConflict('term_applicability_assessment', 'Term integrity classification', 'data_integrity_conflict');
                $assessor['findings'][] = $this->finding('confirmed', 'critical', 'term_applicability_conflict', 'The Term applicability aggregate fails its integrity gate', 'TermApplicabilityAssessment reports data_integrity_conflict. No Term state is presented as healthy.', 'term_applicability_assessment');
            } elseif ($classification !== '') {
                $assessor['findings'][] = $this->finding('confirmed', 'info', 'term_applicability_classification', 'The Term applicability classification was read', 'Classification: ' . $classification . '.', 'term_applicability_assessment');
            }
        } else {
            $assessor['findings'][] = $this->finding('unknown', 'warning', 'term_applicability_unavailable', 'The Term applicability classification could not be read', 'The classification source failed. This is not a healthy Term classification.', 'term_applicability_assessment');
        }
        $assessor['findings_summary'] = TermDiagnosticsAssessor::summary($assessor['findings']);
        $assessor['timeline'] = $this->termTimeline($termEvents, $audit);
        $assessor['related'] = $this->termRelated($termArray, $enrolment, $student, $teacher, $course, (array) $assessor['lessons']);
        $assessor['sources'] = $this->sourceList();
        $assessor['read_at'] = $this->readAt;
        $assessor['return'] = RecordDiagnosticsContext::returnLink($this->returnKey, 'term', $id);
        $assessor['sections'] = $this->sectionList('term');
        $assessor['capabilities'] = $this->capabilityState();
        $assessor['extras'] = array('funding' => $funding);
        $assessor['omitted_sections'] = $this->omittedSections('term', $extras);
        return $assessor;
    }

    private function scheduleIntegrity(int $lessonId, string $model): string {
        if ($model !== 'canonical_term_lesson_v1') return 'not_applicable';
        $result = $this->source('canonical_schedule_validation', 'Canonical schedule integrity gate', function () use ($lessonId): array {
            $valid = \Delnavazan\Platform\Core\Application\CanonicalLessonScheduleValidator::validForLesson($lessonId);
            return array('state' => $valid ? 'valid' : 'conflict');
        });
        $state = is_array($result) ? (string) ($result['state'] ?? '') : '';
        if ($state === 'conflict') $this->sourceConflict('canonical_schedule_validation', 'Canonical schedule integrity gate', 'canonical_schedule_integrity_conflict');
        return $state === 'valid' ? 'valid' : ($state === 'conflict' ? 'conflict' : 'unavailable');
    }

    /** @return array<string,mixed> */
    private function legacyEvidence(string $key, string $label): array {
        $this->sourceEmpty($key, $label, 'Canonical diagnostics do not apply to a legacy Phase-1 record. The legacy record remains readable; no canonical claim is made.');
        return array('legacy' => true);
    }

    /** @param list<object> $versions */
    private function deliveryEvidence(int $lessonId, array $versions = array()): ?array {
        if (!current_user_can(self::DELIVERY_CAP)) {
            $this->sourcePermission('canonical_lesson_delivery_outcomes', 'Delivery evidence', self::DELIVERY_CAP);
            return null;
        }
        $applicable = 0;
        foreach ($versions as $version) {
            if ((int) ($version->applicable_slot ?? 0) === 1 && ($version->superseded_at ?? null) === null) $applicable++;
        }
        if ($applicable > 1) {
            $code = 'multiple_applicable_versions';
            $this->sourceConflict('canonical_lesson_delivery_outcomes', 'Delivery evidence', $code);
            return array('available' => false, 'integrity_conflict' => true, 'error_code' => $code);
        }
        $result = $this->source('canonical_lesson_delivery_outcomes', 'Delivery evidence', function () use ($lessonId): array {
            try {
                $read = (new CanonicalLessonDeliveryReadService())->forLesson($lessonId);
                $effective = $read['effective'] ?? null;
                return array(
                    'available' => true,
                    'outcome' => $effective === null ? '' : (string) $effective->outcome_code,
                    'state' => $effective === null ? '' : (string) $effective->attendance_state,
                    'delivery_truth' => (string) ($read['delivery_truth'] ?? ''),
                    'attendance_verified' => !empty($read['attendance_verified']),
                    'completion_basis' => (string) ($read['completion_basis'] ?? ''),
                    'integrity_conflict' => false,
                );
            } catch (\InvalidArgumentException $error) {
                return array('available' => false, 'integrity_conflict' => true, 'error_code' => $this->safeError($error));
            }
        });
        if (is_array($result) && !empty($result['integrity_conflict'])) {
            $this->sourceConflict('canonical_lesson_delivery_outcomes', 'Delivery evidence', (string) ($result['error_code'] ?? 'canonical_delivery_integrity_conflict'));
        } elseif (is_array($result) && (string) ($result['outcome'] ?? '') === '') {
            $this->sources['canonical_lesson_delivery_outcomes']['records'] = 0;
            $this->sources['canonical_lesson_delivery_outcomes']['detail'] = 'No effective delivery outcome is recorded.';
        }
        return $result;
    }

    /** @return array<string,mixed>|null */
    private function attendanceEvidence(int $lessonId, array $lesson, array $versions): ?array {
        if (!current_user_can(self::ATTENDANCE_CAP)) {
            $this->sourcePermission('canonical_attendance_cases', 'Attendance evidence', self::ATTENDANCE_CAP);
            return null;
        }
        $versionId = 0;
        foreach ($versions as $version) {
            // First applicable version wins, matching ClassDiagnosticsAssessor. More than one is a
            // conflict reported by the assessor and refused by the canonical validators.
            if ((int) ($version->applicable_slot ?? 0) === 1 && ($version->superseded_at ?? null) === null) { $versionId = (int) $version->id; break; }
        }
        if ($versionId < 1) {
            $this->sourceEmpty('canonical_attendance_cases', 'Attendance evidence', 'No applicable occurrence, so no attendance case can exist.');
            return array('case_required' => true, 'reason' => 'no_applicable_occurrence');
        }
        $result = $this->source('canonical_attendance_cases', 'Attendance evidence', function () use ($lessonId, $versionId): array {
            try {
                $read = (new CanonicalAttendanceReadService())->forOccurrence($lessonId, $versionId);
                return array(
                    'case_required' => false,
                    'integrity_conflict' => false,
                    'case_state' => (string) ($read['case']['state'] ?? ''),
                    'evidence_count' => count((array) ($read['evidence']['intervals'] ?? array())),
                    'claim_count' => count((array) ($read['claims'] ?? array())),
                );
            } catch (\InvalidArgumentException $error) {
                $code = $this->safeError($error);
                if ($code === 'canonical_attendance_case_required') return array('case_required' => true, 'reason' => 'no_case_recorded');
                return array('case_required' => false, 'integrity_conflict' => true, 'error_code' => $code);
            }
        });
        if (is_array($result) && !empty($result['integrity_conflict'])) {
            $this->sourceConflict('canonical_attendance_cases', 'Attendance evidence', (string) ($result['error_code'] ?? 'canonical_attendance_integrity_conflict'));
        } elseif (is_array($result) && !empty($result['case_required'])) {
            $this->sourceEmpty('canonical_attendance_cases', 'Attendance evidence', 'No attendance case is recorded for this occurrence. That is unknown evidence, not a false healthy result.');
        }
        return $result;
    }

    /** @return array<string,mixed>|null */
    private function notificationEvidence(int $lessonId): ?array {
        if (!current_user_can(self::NOTIFICATION_CAP)) {
            $this->sourcePermission('lesson_reschedule_notifications', 'Notification evidence', self::NOTIFICATION_CAP);
            return null;
        }
        $result = $this->source('lesson_reschedule_notifications', 'Notification evidence', function () use ($lessonId): array {
            $read = (new NotificationDeliveryStatusReadService())->forLesson($lessonId);
            return array(
                'available' => !empty($read['available']),
                'summary' => (array) ($read['summary'] ?? array()),
                'rows' => (array) ($read['rows'] ?? array()),
            );
        });
        if (is_array($result) && empty($result['available'])) {
            $this->sourceFailure('lesson_reschedule_notifications', 'Notification evidence', (string) ($result['reason'] ?? 'source_unavailable'));
        } elseif (is_array($result)) {
            $rows = count((array) ($result['rows'] ?? array())) + array_sum(array_map('intval', (array) ($result['summary'] ?? array())));
            $this->sources['lesson_reschedule_notifications']['records'] = $rows;
            $this->sources['lesson_reschedule_notifications']['detail'] = $rows > 0 ? $rows . ' notification evidence row(s) are recorded.' : 'No notification evidence is recorded for this class.';
        }
        return $result;
    }

    /** @return list<array<string,mixed>> */
    private function classTimeline(array $events, array $audit): array {
        $rows = array();
        foreach ($events as $event) {
            $rows[] = array(
                'occurred_at' => (string) ($event->recorded_at ?? ''),
                'label' => 'Schedule ' . (string) ($event->event_type ?? 'event'),
                'event' => (string) ($event->event_type ?? ''),
                'state' => (string) ($event->event_type ?? '') === 'released' ? 'released' : 'recorded',
                'source' => 'canonical_lesson_schedule_events',
                'detail' => array('version' => (int) ($event->to_schedule_version_id ?? 0), 'reason' => (string) ($event->reason_code ?? '')),
            );
        }
        foreach ($audit as $event) {
            $rows[] = array(
                'occurred_at' => (string) ($event['occurred_at'] ?? ''),
                'label' => (string) ($event['event_label'] ?? $event['event'] ?? 'Audit event'),
                'event' => (string) ($event['event'] ?? ''),
                'state' => (string) ($event['attempt_state'] ?? 'recorded'),
                'source' => 'platform_audit_events',
                'detail' => (array) ($event['detail'] ?? array()),
            );
        }
        return $this->sortTimeline($rows);
    }

    /** @return list<array<string,mixed>> */
    private function termTimeline(array $termEvents, array $audit): array {
        $rows = array();
        foreach ($termEvents as $event) {
            $rows[] = array(
                'occurred_at' => (string) ($event->occurred_at ?? ''),
                'label' => 'Term ' . (string) ($event->to_state ?? 'lifecycle event'),
                'event' => 'term_' . (string) ($event->to_state ?? 'event'),
                'state' => 'recorded',
                'source' => 'term_lifecycle_events',
                'detail' => array('sequence' => (int) ($event->event_sequence ?? 0), 'reason' => (string) ($event->reason_code ?? '')),
            );
        }
        foreach ($audit as $event) {
            $rows[] = array(
                'occurred_at' => (string) ($event['occurred_at'] ?? ''),
                'label' => (string) ($event['event_label'] ?? $event['event'] ?? 'Audit event'),
                'event' => (string) ($event['event'] ?? ''),
                'state' => (string) ($event['attempt_state'] ?? 'recorded'),
                'source' => 'platform_audit_events',
                'detail' => (array) ($event['detail'] ?? array()),
            );
        }
        return $this->sortTimeline($rows);
    }

    /** @return list<array<string,mixed>> */
    private function sortTimeline(array $rows): array {
        usort($rows, static fn(array $a, array $b): int => ((string) $b['occurred_at'] <=> (string) $a['occurred_at']));
        return array_slice($rows, 0, RecordAuditTimelineReadService::MAX_PER_PAGE);
    }

    /** @return list<array<string,mixed>> */
    private function classRelated(array $lesson, ?object $enrolment, ?object $term, ?object $student, ?object $teacher, ?object $course): array {
        $rows = array();
        $rows[] = $this->relatedRow('term', 'Term', $term, 'dzn_manage_terms', (int) ($lesson['term_id'] ?? 0), 'admin.php?page=dzn-term&id=', (string) (($term->reference_code ?? '') ?: ''));
        $rows[] = $this->relatedRow('enrolment', 'Enrolment', $enrolment, 'dzn_manage_enrolments', (int) ($lesson['enrolment_id'] ?? 0), 'admin.php?page=dzn-enrolment&id=', (string) (($enrolment->reference_code ?? '') ?: ''));
        $rows[] = $this->relatedRow('student', 'Student', $student, 'dzn_manage_students', (int) ($lesson['student_id'] ?? 0), 'admin.php?page=dzn-student&id=', $student === null ? '' : $this->person((array) $student));
        $rows[] = $this->relatedRow('teacher', 'Teacher', $teacher, 'dzn_manage_teachers', (int) ($lesson['teacher_id'] ?? 0), 'admin.php?page=dzn-teachers-menu&id=', $teacher === null ? '' : $this->person((array) $teacher));
        $rows[] = $this->relatedRow('course', 'Course', $course, 'dzn_manage_courses', (int) ($lesson['course_id'] ?? 0), 'admin.php?page=dzn-course&id=', $course === null ? '' : (string) (($course->name_en ?? '') ?: ($course->name_fa ?? '')));
        if (current_user_can(self::ATTENDANCE_CAP)) {
            $rows[] = array('kind' => 'attendance', 'label' => 'Attendance review', 'value' => 'Open the review queue', 'url' => 'admin.php?page=dzn-attendance-review', 'permitted' => true, 'reason' => '');
        } else {
            $rows[] = array('kind' => 'attendance', 'label' => 'Attendance review', 'value' => 'Restricted', 'url' => '', 'permitted' => false, 'reason' => self::ATTENDANCE_CAP);
        }
        if (current_user_can(self::NOTIFICATION_CAP)) {
            $rows[] = array('kind' => 'notifications', 'label' => 'Notification register', 'value' => 'Filtered to this class', 'url' => 'admin.php?page=dzn-system-health&component=notifications&subject=lesson&subject_id=' . (int) ($lesson['id'] ?? 0) . '#notification-register', 'permitted' => true, 'reason' => '');
        } else {
            $rows[] = array('kind' => 'notifications', 'label' => 'Notification register', 'value' => 'Restricted', 'url' => '', 'permitted' => false, 'reason' => self::NOTIFICATION_CAP);
        }
        return array_values(array_filter($rows, static fn(array $row): bool => $row['value'] !== '' || $row['permitted']));
    }

    /** @param list<array<string,mixed>> $lessons @return list<array<string,mixed>> */
    private function termRelated(array $term, ?object $enrolment, ?object $student, ?object $teacher, ?object $course, array $lessons): array {
        $rows = array();
        $rows[] = $this->relatedRow('enrolment', 'Enrolment', $enrolment, 'dzn_manage_enrolments', (int) ($term['enrolment_id'] ?? 0), 'admin.php?page=dzn-enrolment&id=', (string) (($enrolment->reference_code ?? '') ?: ''));
        $rows[] = $this->relatedRow('student', 'Student', $student, 'dzn_manage_students', $enrolment === null ? 0 : (int) $enrolment->student_id, 'admin.php?page=dzn-student&id=', $student === null ? '' : $this->person((array) $student));
        $rows[] = $this->relatedRow('teacher', 'Teacher', $teacher, 'dzn_manage_teachers', $teacher === null ? 0 : (int) $teacher->id, 'admin.php?page=dzn-teachers-menu&id=', $teacher === null ? '' : $this->person((array) $teacher));
        $rows[] = $this->relatedRow('course', 'Course', $course, 'dzn_manage_courses', $course === null ? 0 : (int) $course->id, 'admin.php?page=dzn-course&id=', $course === null ? '' : (string) (($course->name_en ?? '') ?: ($course->name_fa ?? '')));
        if (current_user_can('dzn_manage_lessons') || current_user_can('dzn_manage_canonical_lessons')) {
            foreach (array_slice($lessons, 0, 12) as $lesson) {
                $lessonId = (int) ($lesson['lesson_id'] ?? 0);
                if ($lessonId < 1) continue;
                $rows[] = array('kind' => 'lesson', 'label' => 'Class ' . (int) ($lesson['sequence'] ?? 0), 'value' => (string) ($lesson['reference'] ?? ('#' . $lessonId)), 'url' => 'admin.php?page=dzn-lesson&id=' . $lessonId, 'permitted' => true, 'reason' => '');
            }
        } else {
            $rows[] = array('kind' => 'lesson', 'label' => 'Class records', 'value' => 'Restricted', 'url' => '', 'permitted' => false, 'reason' => 'dzn_manage_canonical_lessons');
        }
        return array_values(array_filter($rows, static fn(array $row): bool => $row['value'] !== '' || $row['permitted']));
    }

    /** @return array<string,mixed> */
    private function relatedRow(string $kind, string $label, ?object $row, string $capability, int $id, string $urlPrefix, string $value): array {
        if ($id < 1) return array('kind' => $kind, 'label' => $label, 'value' => '', 'url' => '', 'permitted' => false, 'reason' => 'not_recorded');
        $permitted = current_user_can($capability);
        return array(
            'kind' => $kind,
            'label' => $label,
            'value' => $value !== '' ? $value : '#' . $id,
            'url' => $permitted ? $urlPrefix . $id : '',
            'permitted' => $permitted,
            'reason' => $permitted ? '' : $capability,
        );
    }

    /** @return list<array{key:string,label:string,hint:string}> */
    private function sectionList(string $type): array {
        $rows = array();
        foreach (self::SECTIONS[$type] as $key) {
            $rows[] = array('key' => $key, 'label' => self::SECTION_LABELS[$key] ?? ucfirst($key), 'hint' => '');
        }
        return $rows;
    }

    /** @return array<string,bool> */
    private function capabilityState(): array {
        return array(
            'finance' => current_user_can(self::FINANCE_CAP),
            'attendance' => current_user_can(self::ATTENDANCE_CAP),
            'delivery' => current_user_can(self::DELIVERY_CAP),
            'notifications' => current_user_can(self::NOTIFICATION_CAP),
        );
    }

    /** @param list<string> $extras @return list<string> */
    private function omittedSections(string $type, array $extras): array {
        $omitted = array();
        if ($type === 'lesson') {
            $labels = array(
                'attendance' => array(self::SECTION_LABELS['attendance'], self::ATTENDANCE_CAP),
                'delivery' => array(self::SECTION_LABELS['delivery'], self::DELIVERY_CAP),
                'notifications' => array(self::SECTION_LABELS['notifications'], self::NOTIFICATION_CAP),
            );
            foreach ($labels as $key => [$label, $capability]) {
                if (!in_array($key, $extras, true) || !current_user_can($capability)) $omitted[] = $label;
            }
            return array_values(array_unique($omitted));
        }
        if ($type === 'term' && !current_user_can(self::FINANCE_CAP)) {
            return array(self::SECTION_LABELS['funding'], self::SECTION_LABELS['capacity']);
        }
        return array();
    }

    /** @return list<string> */
    private function allExtras(string $type): array {
        return $type === 'lesson' ? array('attendance', 'delivery', 'notifications') : array('funding');
    }

    private function finding(string $status, string $severity, string $code, string $title, string $detail, string $source): array {
        return array('code' => $code, 'status' => $status, 'status_label' => ucfirst($status), 'severity' => $severity, 'title' => $title, 'detail' => $detail, 'source' => $source);
    }

    /**
     * Run one isolated source. A failed read is recorded and returned as null; it never becomes an
     * empty array that a caller could mistake for a clean result.
     *
     * @return mixed
     */
    private function source(string $key, string $label, callable $read, bool $permitted = true, string $capability = '') {
        if (!$permitted) {
            $this->sourcePermission($key, $label, $capability);
            return null;
        }
        try {
            $value = $read();
            $records = $this->recordCount($value);
            $this->sources[$key] = array(
                'key' => $key,
                'label' => $label,
                'state' => 'available',
                'records' => $records,
                'read_at' => $this->readAt,
                'data_as_of' => $this->dataAsOf($value),
                'detail' => $records > 0 ? $records . ' row(s) read.' : 'No row is recorded for this source.',
            );
            return $value;
        } catch (\Throwable $error) {
            $this->sourceFailure($key, $label, $this->safeError($error));
            return null;
        }
    }

    private function sourcePermission(string $key, string $label, string $capability): void {
        $this->sources[$key] = array(
            'key' => $key,
            'label' => $label,
            'state' => 'permission',
            'records' => 0,
            'read_at' => $this->readAt,
            'data_as_of' => '',
            'detail' => 'This source requires ' . ($capability !== '' ? $capability : 'a capability your role does not hold') . '. It is not an empty result.',
        );
    }

    private function sourceFailure(string $key, string $label, string $code): void {
        $this->sources[$key] = array(
            'key' => $key,
            'label' => $label,
            'state' => 'unavailable',
            'records' => 0,
            'read_at' => $this->readAt,
            'data_as_of' => '',
            'detail' => 'The read failed (' . ($code !== '' ? $code : 'source_error') . '). This is not a healthy empty result.',
        );
    }

    private function sourceConflict(string $key, string $label, string $code): void {
        $this->sources[$key] = self::conflictSource($key, $label, $code, $this->readAt);
    }

    /** The explicit freshness state for an integrity-gate refusal; never available with rows. */
    public static function conflictSource(string $key, string $label, string $code, string $readAt = ''): array {
        return array(
            'key' => $key,
            'label' => $label,
            'state' => 'conflict',
            'records' => 0,
            'read_at' => $readAt,
            'data_as_of' => '',
            'detail' => 'The integrity gate refused this source (' . ($code !== '' ? $code : 'integrity_conflict') . '). This is not an empty or healthy result.',
        );
    }

    private function sourceEmpty(string $key, string $label, string $detail): void {
        $this->sources[$key] = array(
            'key' => $key,
            'label' => $label,
            'state' => 'available',
            'records' => 0,
            'read_at' => $this->readAt,
            'data_as_of' => '',
            'detail' => $detail,
        );
    }

    /** @return list<array<string,mixed>> */
    private function sourceList(): array {
        return array_values($this->sources);
    }

    private function sourceAvailable(string $key): bool {
        return (string) ($this->sources[$key]['state'] ?? '') === 'available';
    }

    /** @return mixed */
    private function optionalRow(string $table, string $label, int $id) {
        if ($id < 1) {
            $this->sourceEmpty($table, $label, 'No reference id is recorded.');
            return null;
        }
        return $this->source($table, $label, fn(): ?object => $this->row("SELECT * FROM {$this->table($table)} WHERE id=%d", $id));
    }

    private function row(string $sql, int ...$args): ?object {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare($sql, ...$args));
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('query_failed');
        return $row ?: null;
    }

    /** @return list<object> */
    private function rows(string $sql, int ...$args): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args));
        if ((string) $wpdb->last_error !== '') throw new \RuntimeException('query_failed');
        return $rows ?: array();
    }

    private function table(string $table): string {
        global $wpdb;
        return $wpdb->prefix . 'dzn_' . $table;
    }

    private function recordCount(mixed $value): int {
        if (is_array($value)) {
            if ($value === array()) return 0;
            return array_is_list($value) ? count($value) : 1;
        }
        return $value === null ? 0 : 1;
    }

    private function dataAsOf(mixed $value): string {
        return self::latestEvidenceTimestamp($value);
    }

    /** Latest evidence-bearing timestamp inside a source result; scheduled/future times are ignored. */
    public static function latestEvidenceTimestamp(mixed $value): string {
        $dates = array();
        self::collectEvidenceDates($value, $dates, 0);
        return $dates === array() ? '' : max($dates);
    }

    private static function collectEvidenceDates(mixed $value, array &$dates, int $depth): void {
        if ($depth > 4) return;
        $row = is_object($value) ? get_object_vars($value) : $value;
        if (!is_array($row)) return;
        foreach ($row as $key => $item) {
            if (is_string($key) && in_array($key, self::EVIDENCE_TIMESTAMPS, true) && is_string($item) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $item)) {
                $dates[] = $item;
                continue;
            }
            if (is_array($item) || is_object($item)) self::collectEvidenceDates($item, $dates, $depth + 1);
        }
    }

    private function person(array $row): string {
        $display = trim((string) ($row['display_name'] ?? ''));
        if ($display !== '') return $display;
        $name = trim(trim((string) ($row['first_name'] ?? '')) . ' ' . trim((string) ($row['last_name'] ?? '')));
        if ($name !== '') return $name;
        return trim((string) ($row['english_name'] ?? $row['persian_name'] ?? ''));
    }

    private function safeError(\Throwable $error): string {
        $message = trim($error->getMessage());
        if ($message !== '' && strlen($message) <= 80 && preg_match('/^[a-z0-9_]+$/D', $message)) return $message;
        return 'source_error';
    }
}
