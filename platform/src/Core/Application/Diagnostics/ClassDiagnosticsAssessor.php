<?php
namespace Delnavazan\Platform\Core\Application\Diagnostics;

/**
 * Pure Class (canonical Lesson) diagnostic assessment.
 *
 * It answers one question: what does the stored evidence prove about this exact class? It never
 * infers attendance from a schedule, never calls a command, and never replaces a historical
 * schedule version with the current one. A canonical Lesson's unset legacy current-version pointer
 * is explicitly labelled as the required shape, not as a missing schedule.
 */
final class ClassDiagnosticsAssessor {
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_INFERRED = 'inferred';
    public const STATUS_UNKNOWN = 'unknown';

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function assess(array $input): array {
        $lesson = self::row($input['lesson'] ?? null);
        $enrolment = self::row($input['enrolment'] ?? null);
        $term = self::row($input['term'] ?? null);
        $assignment = self::row($input['assignment'] ?? null);
        $student = self::row($input['student'] ?? null);
        $teacher = self::row($input['teacher'] ?? null);
        $course = self::row($input['course'] ?? null);
        $versions = self::rows($input['schedule_versions'] ?? array());
        $events = self::rows($input['schedule_events'] ?? array());
        $legacyVersions = self::rows($input['legacy_versions'] ?? array());
        $meet = self::rows($input['meet'] ?? array());
        $calendar = self::rows($input['calendar'] ?? array());
        $audit = self::rows($input['audit'] ?? array());
        $delivery = is_array($input['delivery'] ?? null) ? $input['delivery'] : null;
        $attendance = is_array($input['attendance'] ?? null) ? $input['attendance'] : null;
        $notifications = is_array($input['notifications'] ?? null) ? $input['notifications'] : null;
        $deliveryPermitted = (bool) ($input['delivery_permitted'] ?? false);
        $attendancePermitted = (bool) ($input['attendance_permitted'] ?? false);
        $notificationsPermitted = (bool) ($input['notifications_permitted'] ?? false);
        $deliveryLoaded = (bool) ($input['delivery_loaded'] ?? false);
        $attendanceLoaded = (bool) ($input['attendance_loaded'] ?? false);
        $notificationsLoaded = (bool) ($input['notifications_loaded'] ?? false);
        $scheduleIntegrity = (string) ($input['schedule_integrity'] ?? 'unknown');
        $scheduleVersionsAvailable = (bool) ($input['schedule_versions_available'] ?? true);
        $scheduleEventsAvailable = (bool) ($input['schedule_events_available'] ?? true);
        $legacyVersionsAvailable = (bool) ($input['legacy_versions_available'] ?? true);
        $meetAvailable = (bool) ($input['meet_available'] ?? true);
        $calendarAvailable = (bool) ($input['calendar_available'] ?? true);
        $auditAvailable = (bool) ($input['audit_available'] ?? true);

        $lessonId = (int) ($lesson['id'] ?? 0);
        $model = (string) ($lesson['record_model'] ?? '');
        $canonical = $model === 'canonical_term_lesson_v1';
        $scheduleTruthAvailable = $canonical ? ($scheduleVersionsAvailable && $scheduleEventsAvailable) : $legacyVersionsAvailable;
        $state = (string) ($lesson['lifecycle_state'] ?? $lesson['status'] ?? '');
        $sequence = (int) ($lesson['canonical_sequence'] ?? $lesson['sequence_number'] ?? 0);
        $pointer = $lesson['current_schedule_version_id'] ?? null;
        $applicable = null;
        $applicableCount = 0;
        $historicalVersions = array();
        foreach ($versions as $version) {
            if ((int) ($version['applicable_slot'] ?? 0) === 1 && ($version['superseded_at'] ?? null) === null) {
                $applicableCount++;
                // First-wins matches attendanceEvidence; more than one applicable version is a
                // conflict and is reported rather than silently choosing the last row.
                if ($applicable === null) $applicable = $version;
            } else {
                $historicalVersions[] = $version;
            }
        }
        $legacyApplicable = null;
        foreach ($legacyVersions as $version) {
            if (($version['superseded_at'] ?? null) === null) { $legacyApplicable = $version; break; }
        }
        $scheduled = $applicable !== null || ($legacyApplicable !== null && $model === 'legacy_phase1');
        $durationMinutes = $applicable === null ? (int) ($legacyApplicable['duration_minutes'] ?? 0) : (int) ($applicable['duration_minutes'] ?? 0);
        $courseDuration = (int) ($course['default_duration_minutes'] ?? 0);

        $findings = array();
        $findings[] = self::finding(
            self::STATUS_CONFIRMED,
            'info',
            'class_identity',
            'The exact class record was opened',
            'Class #' . $lessonId . ($sequence > 0 ? ' (sequence ' . $sequence . ')' : '') . ' is a ' . self::human($model) . ' record in state ' . self::human($state) . '.',
            'lessons'
        );
        if ($canonical && !$scheduleTruthAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'schedule_truth_unavailable', 'The canonical schedule truth could not be read', 'The schedule version or event source failed. The unset current-version pointer is not used to infer that the class is unscheduled.', 'canonical_lesson_schedule_versions');
        } elseif ($canonical) {
            if ($pointer === null) {
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'info',
                    'canonical_pointer_expected_null',
                    'The unset current-version pointer is the required canonical shape',
                    $scheduled
                        ? ($applicableCount > 1
                            ? $applicableCount . ' canonical schedule versions are applicable while current_schedule_version_id is unset. The first (#' . (int) ($applicable['id'] ?? 0) . ') is displayed to match attendanceEvidence, but multiple applicable versions are a conflict.'
                            : 'An applicable canonical schedule version #' . (int) ($applicable['id'] ?? 0) . ' exists while current_schedule_version_id is unset. For canonical_term_lesson_v1 the unset pointer is the required canonical shape; the applicable version row is the schedule truth.')
                        : 'No applicable canonical schedule version exists and current_schedule_version_id is unset. The unset pointer is the required canonical shape, not a missing schedule; the canonical source confirms the class is unscheduled.',
                    'lessons'
                );
            } else {
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'critical',
                    'canonical_lesson_legacy_pointer_set',
                    'A canonical lesson carries a legacy schedule pointer',
                    'current_schedule_version_id is set to ' . (int) $pointer . '. The canonical schedule validator fails closed for this shape.',
                    'lessons'
                );
            }
        } elseif ($legacyVersions) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                $pointer === null ? 'warning' : 'info',
                'legacy_pointer_state',
                $pointer === null ? 'A legacy class has schedule rows but no current-version pointer' : 'The legacy class uses the current-version pointer',
                $pointer === null
                    ? count($legacyVersions) . ' legacy lesson_schedule_versions row(s) exist while current_schedule_version_id is unset. That is an explicit legacy inconsistency.'
                    : 'The legacy schedule truth is lesson_schedule_versions version #' . (int) ($legacyApplicable['id'] ?? 0) . '.',
                'lesson_schedule_versions'
            );
        } elseif (!$legacyVersionsAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'legacy_schedule_unavailable', 'The legacy schedule source could not be read', 'No legacy schedule row was read. That is unavailable evidence, not proof that the class is unscheduled.', 'lesson_schedule_versions');
        }
        if ($scheduleIntegrity === 'conflict') {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'critical', 'schedule_integrity_conflict', 'The canonical schedule aggregate fails its integrity gate', 'CanonicalLessonScheduleReadService refused the aggregate. No schedule state is presented as healthy.', 'canonical_lesson_schedule_versions');
        } elseif ($scheduleIntegrity === 'unavailable') {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'schedule_unavailable', 'Canonical schedule validation could not run', 'The schedule integrity gate could not be read; this is not a clean schedule.', 'canonical_lesson_schedule_versions');
        } elseif ($canonical && $scheduleTruthAvailable && $applicableCount <= 1) {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'schedule_integrity_valid', 'The canonical schedule aggregate passes its integrity gate', $scheduled ? 'One applicable version is authoritative.' : 'The aggregate has no applicable version.', 'canonical_lesson_schedule_versions');
        }
        if ($canonical && $scheduleTruthAvailable && $applicableCount > 1) {
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                'critical',
                'multiple_applicable_versions',
                'More than one applicable schedule version exists',
                $applicableCount . ' canonical schedule versions have applicable_slot=1 and superseded_at unset. The first version #' . (int) ($applicable['id'] ?? 0) . ' is displayed to match attendanceEvidence; this is a conflict, not a healthy schedule.',
                'canonical_lesson_schedule_versions'
            );
        }
        if ($scheduleTruthAvailable) {
            $hasConflict = $canonical && $applicableCount > 1;
            $findings[] = self::finding(
                self::STATUS_CONFIRMED,
                $hasConflict ? 'critical' : ($scheduled ? 'info' : 'warning'),
                'class_schedule_state',
                $hasConflict ? 'The class has conflicting applicable occurrences' : ($scheduled ? 'The class has one applicable occurrence' : 'The class has no applicable occurrence'),
                $hasConflict
                    ? $applicableCount . ' schedule versions are applicable at the same time; the schedule aggregate is conflicting. The first version #' . (int) ($applicable['id'] ?? 0) . ' is displayed to match attendanceEvidence. A class is not proof of attendance.'
                    : ($scheduled
                        ? 'The class is scheduled for ' . (string) ($applicable['starts_at_utc'] ?? $legacyApplicable['starts_at_utc'] ?? '') . ' UTC across ' . (count($versions) + count($legacyVersions)) . ' stored version(s). A scheduled class is not proof of attendance.'
                        : 'No applicable schedule version was read. The class is unscheduled, not silently scheduled.'),
                $canonical ? 'canonical_lesson_schedule_versions' : 'lesson_schedule_versions'
            );
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'class_schedule_state_unavailable', 'The class schedule state could not be established', 'The schedule source failed. The class is not labelled scheduled or unscheduled.', $canonical ? 'canonical_lesson_schedule_versions' : 'lesson_schedule_versions');
        }
        if ($scheduleTruthAvailable && count($historicalVersions) > 0) {
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'historical_schedule_versions', 'Historical schedule versions are retained', count($historicalVersions) . ' superseded version(s) remain in evidence. They are shown with their own recorded times and are never replaced by the current occurrence.', 'canonical_lesson_schedule_versions');
        }
        if (!$meetAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'meet_unavailable', 'Meet classroom evidence could not be read', 'The Meet source failed. It is not reported as no classroom.', 'meet_classrooms');
        } elseif ($meet !== array()) {
            $latest = $meet[0];
            $findings[] = self::finding(self::STATUS_CONFIRMED, (string) ($latest['classroom_state'] ?? '') === 'ready' ? 'info' : 'warning', 'meet_state', 'Meet classroom evidence was read', 'The latest classroom state is ' . self::human((string) ($latest['classroom_state'] ?? 'unknown')) . '. A ready room is projection evidence, not attendance.', 'meet_classrooms');
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'meet_not_recorded', 'No Meet classroom evidence is recorded', 'No classroom row exists for this class. This is not a delivery claim.', 'meet_classrooms');
        }
        if (!$calendarAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'calendar_unavailable', 'Calendar projection evidence could not be read', 'The calendar source failed. It is not reported as no projection.', 'provider_calendar_event_mappings');
        } elseif ($calendar !== array()) {
            $latest = $calendar[0];
            $findings[] = self::finding(self::STATUS_CONFIRMED, 'info', 'calendar_state', 'Calendar projection evidence was read', 'The latest projection state is ' . self::human((string) ($latest['projection_state'] ?? 'unknown')) . '. The projection does not prove the class occurred.', 'provider_calendar_event_mappings');
        } else {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'calendar_not_recorded', 'No calendar projection evidence is recorded', 'No provider calendar mapping exists for this class.', 'provider_calendar_event_mappings');
        }

        if (!$auditAvailable) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'audit_unavailable', 'The class audit timeline could not be read', 'The audit source failed. The class timeline is incomplete; it is not reported as no events.', 'platform_audit_events');
        }
        if ($deliveryLoaded && $deliveryPermitted) {
            if (!empty($delivery['legacy'])) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'delivery_legacy', 'Canonical delivery evidence does not apply to this legacy class', 'The class is a legacy Phase-1 row. Its legacy schedule remains readable, but no canonical delivery outcome is claimed.', 'canonical_lesson_delivery_outcomes');
            } elseif ($delivery === null) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'delivery_unavailable', 'Delivery evidence could not be read', 'The delivery source failed. It is not shown as no outcome.', 'canonical_lesson_delivery_outcomes');
            } elseif (!empty($delivery['integrity_conflict'])) {
                $findings[] = self::finding(self::STATUS_CONFIRMED, 'critical', 'delivery_integrity_conflict', 'The delivery aggregate fails its integrity gate', 'CanonicalLessonDeliveryReadService refused the aggregate: ' . (string) ($delivery['error_code'] ?? 'integrity_conflict') . '.', 'canonical_lesson_delivery_outcomes');
            } elseif (!empty($delivery['available'])) {
                $outcome = (string) ($delivery['outcome'] ?? '');
                $verified = !empty($delivery['attendance_verified']);
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    $outcome === '' ? 'warning' : 'info',
                    'delivery_outcome',
                    $outcome === '' ? 'No delivery outcome is recorded' : 'A delivery outcome is recorded',
                    $outcome === ''
                        ? 'No effective canonical delivery outcome exists. A scheduled or completed lifecycle state is not a delivered outcome.'
                        : 'Outcome ' . $outcome . '; attendance ' . ($verified ? 'verified' : 'not verified') . '; completion basis ' . ((string) ($delivery['completion_basis'] ?? '') !== '' ? (string) $delivery['completion_basis'] : 'not recorded') . '.',
                    'canonical_lesson_delivery_outcomes'
                );
            }
        } elseif ($deliveryLoaded) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'delivery_permission', 'Delivery evidence was not assessed for your role', 'The delivery capability is required. Its absence is not reported as no outcome.', 'canonical_lesson_delivery_outcomes');
        }

        if ($attendanceLoaded && $attendancePermitted) {
            if (!empty($attendance['legacy'])) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'attendance_legacy', 'Canonical attendance evidence does not apply to this legacy class', 'The class is a legacy Phase-1 row. Its legacy schedule remains readable, but no canonical attendance case is claimed.', 'canonical_attendance_cases');
            } elseif ($attendance === null) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'attendance_unavailable', 'Attendance evidence could not be read', 'The attendance source failed or has no applicable occurrence. It is not shown as no evidence.', 'canonical_attendance_cases');
            } elseif (!empty($attendance['case_required'])) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'attendance_case_not_recorded', 'No attendance case is recorded for this occurrence', 'No canonical attendance case exists yet. That is unknown evidence, not a false healthy result.', 'canonical_attendance_cases');
            } elseif (!empty($attendance['integrity_conflict'])) {
                $findings[] = self::finding(self::STATUS_CONFIRMED, 'critical', 'attendance_integrity_conflict', 'The attendance aggregate fails its integrity gate', 'CanonicalAttendanceReadService refused the case: ' . (string) ($attendance['error_code'] ?? 'integrity_conflict') . '.', 'canonical_attendance_cases');
            } else {
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'info',
                    'attendance_case_state',
                    'Attendance case evidence was read',
                    'Case state ' . self::human((string) ($attendance['case_state'] ?? 'unknown')) . ' with ' . (int) ($attendance['evidence_count'] ?? 0) . ' evidence row(s) and ' . (int) ($attendance['claim_count'] ?? 0) . ' claim(s).',
                    'canonical_attendance_cases'
                );
            }
        } elseif ($attendanceLoaded) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'attendance_permission', 'Attendance evidence was not assessed for your role', 'The attendance-review capability is required. Its absence is not reported as empty attendance.', 'canonical_attendance_cases');
        }

        if ($notificationsLoaded && $notificationsPermitted) {
            if ($notifications === null || empty($notifications['available'])) {
                $findings[] = self::finding(self::STATUS_UNKNOWN, 'warning', 'notification_unavailable', 'Notification evidence could not be read', 'The notification source is unavailable. It is not shown as no notifications.', 'lesson_reschedule_notifications');
            } else {
                $summary = is_array($notifications['summary'] ?? null) ? $notifications['summary'] : array();
                $count = array_sum(array_map('intval', $summary));
                $findings[] = self::finding(
                    self::STATUS_CONFIRMED,
                    'info',
                    'notification_state',
                    $count > 0 ? 'Notification evidence was read' : 'No notification evidence is recorded',
                    $count > 0 ? $count . ' notification row(s) are recorded across ' . count($summary) . ' state(s). Provider acceptance and delivery remain separate states.' : 'No transport or portal notification row exists for this class.',
                    'lesson_reschedule_notifications'
                );
            }
        } elseif ($notificationsLoaded) {
            $findings[] = self::finding(self::STATUS_UNKNOWN, 'info', 'notification_permission', 'Notification evidence was not assessed for your role', 'The notification authority capability is required. Its absence is not reported as no notifications.', 'lesson_reschedule_notifications');
        }

        $expectedActual = array();
        $expectedActual[] = array(
            'field' => 'Canonical current-version pointer',
            'expected' => $canonical ? 'Unset for canonical_term_lesson_v1' : 'Legacy pointer when a legacy schedule exists',
            'actual' => $pointer === null ? 'Unset' : 'Set to version #' . (int) $pointer,
            'state' => !$scheduleTruthAvailable ? 'unavailable' : ($canonical ? ($pointer === null ? 'match' : 'mismatch') : ($pointer === null && $legacyVersions ? 'mismatch' : 'match')),
            'historical' => false,
            'evidence' => 'lessons.current_schedule_version_id',
        );
        if ($scheduleTruthAvailable) {
            $effectiveApplicable = $canonical ? $applicableCount : ($legacyApplicable !== null ? 1 : 0);
            $expectedActual[] = array(
                'field' => 'Applicable schedule versions',
                'expected' => 'Exactly one applicable version',
                'actual' => $effectiveApplicable . ' applicable version(s)',
                'state' => $effectiveApplicable === 1 ? 'match' : ($effectiveApplicable === 0 ? 'not_recorded' : 'mismatch'),
                'historical' => false,
                'evidence' => $canonical ? 'canonical_lesson_schedule_versions' : 'lesson_schedule_versions',
            );
            $applicableSeen = 0;
            foreach ($versions as $index => $version) {
                $isCurrent = (int) ($version['applicable_slot'] ?? 0) === 1 && ($version['superseded_at'] ?? null) === null;
                if ($isCurrent) $applicableSeen++;
                $versionLabel = $isCurrent
                    ? ($applicableCount > 1 ? ' (applicable ' . $applicableSeen . ' of ' . $applicableCount . ')' : ' (applicable)')
                    : ' (historical)';
                $expectedActual[] = array(
                    'field' => 'Schedule version ' . (int) ($version['version_number'] ?? ($index + 1)) . $versionLabel,
                    'expected' => 'Recorded version start ' . (string) ($version['starts_at_utc'] ?? '') . ' UTC',
                    'actual' => (string) ($version['starts_at_utc'] ?? '') . ' UTC → ' . (string) ($version['ends_at_utc'] ?? '') . ' UTC',
                    'state' => 'match',
                    'historical' => !$isCurrent,
                    'evidence' => 'canonical_lesson_schedule_versions#' . (int) ($version['id'] ?? 0),
                );
            }
            foreach ($legacyVersions as $index => $version) {
                $expectedActual[] = array(
                    'field' => 'Legacy schedule version ' . (int) ($version['version_number'] ?? ($index + 1)),
                    'expected' => 'Recorded version start ' . (string) ($version['starts_at_utc'] ?? '') . ' UTC',
                    'actual' => (string) ($version['starts_at_utc'] ?? '') . ' UTC → ' . (string) ($version['ends_at_utc'] ?? '') . ' UTC',
                    'state' => 'match',
                    'historical' => true,
                    'evidence' => 'lesson_schedule_versions#' . (int) ($version['id'] ?? 0),
                );
            }
        } else {
            $expectedActual[] = array(
                'field' => 'Schedule versions',
                'expected' => 'The stored canonical and legacy occurrence rows',
                'actual' => 'Unavailable: the schedule source failed',
                'state' => 'unavailable',
                'historical' => false,
                'evidence' => 'canonical_lesson_schedule_versions',
            );
        }
        if ($courseDuration > 0 && $durationMinutes > 0) {
            $expectedActual[] = array(
                'field' => 'Class duration',
                'expected' => $courseDuration . ' minute(s) from the Course default',
                'actual' => $durationMinutes . ' minute(s) in the schedule version',
                'state' => $courseDuration === $durationMinutes ? 'match' : 'mismatch',
                'historical' => false,
                'evidence' => 'courses.default_duration_minutes vs canonical_lesson_schedule_versions',
            );
        }
        if ($deliveryLoaded && $deliveryPermitted) {
            $actualOutcome = !empty($delivery['legacy']) ? 'Not applicable to a legacy class' : ($delivery === null ? 'Unavailable' : (string) ($delivery['outcome'] ?? 'No outcome recorded'));
            $expectedActual[] = array(
                'field' => 'Delivery outcome',
                'expected' => 'An explicit delivery outcome for a scheduled occurrence',
                'actual' => $actualOutcome,
                'state' => !empty($delivery['legacy']) ? 'not_recorded' : ($delivery === null ? 'unavailable' : ($actualOutcome === '' ? 'not_recorded' : 'match')),
                'historical' => false,
                'evidence' => 'canonical_lesson_delivery_outcomes',
            );
        }
        if ($attendanceLoaded && $attendancePermitted) {
            $actualAttendance = !empty($attendance['legacy']) ? 'Not applicable to a legacy class' : ($attendance === null ? 'Unavailable' : (!empty($attendance['case_required']) ? 'No case recorded' : 'Case ' . (string) ($attendance['case_state'] ?? 'unknown')));
            $expectedActual[] = array(
                'field' => 'Attendance case',
                'expected' => 'A canonical attendance case for the applicable occurrence',
                'actual' => $actualAttendance,
                'state' => !empty($attendance['legacy']) ? 'not_recorded' : ($attendance === null ? 'unavailable' : (!empty($attendance['case_required']) ? 'not_recorded' : 'match')),
                'historical' => false,
                'evidence' => 'canonical_attendance_cases',
            );
        }

        $dependencies = array();
        if ((int) ($enrolment['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'enrolment', 'label' => 'Enrolment', 'value' => (string) ($enrolment['reference_code'] ?? ('#' . (int) $enrolment['id'])), 'state' => (string) ($enrolment['lifecycle_state'] ?? $enrolment['status'] ?? ''));
        if ((int) ($term['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'term', 'label' => 'Term', 'value' => (string) ($term['reference_code'] ?? ('#' . (int) $term['id'])), 'state' => (string) ($term['lifecycle_state'] ?? $term['status'] ?? ''));
        if ((int) ($assignment['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'assignment', 'label' => 'Teacher assignment', 'value' => '#' . (int) $assignment['id'], 'state' => (string) ($assignment['state'] ?? ''));
        if ((int) ($student['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'student', 'label' => 'Student', 'value' => self::person($student), 'state' => '');
        if ((int) ($teacher['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'teacher', 'label' => 'Teacher', 'value' => self::person($teacher), 'state' => '');
        if ((int) ($course['id'] ?? 0) > 0) $dependencies[] = array('kind' => 'course', 'label' => 'Course', 'value' => (string) (($course['name_en'] ?? '') ?: ($course['name_fa'] ?? '')), 'state' => '');

        $stateArray = array(
                'schedule' => array(
                    'truth' => $canonical ? 'canonical' : ($legacyVersions ? 'legacy' : 'none'),
                    'scheduled' => $scheduleTruthAvailable ? $scheduled : null,
                    'source_available' => $scheduleTruthAvailable,
                    'applicable_count' => $canonical ? $applicableCount : ($legacyApplicable !== null ? 1 : 0),
                    'conflict' => $canonical && $applicableCount > 1,
                    'applicable_version_id' => $applicable !== null ? (int) ($applicable['id'] ?? 0) : ($legacyApplicable !== null ? (int) ($legacyApplicable['id'] ?? 0) : null),
                    'starts_at_utc' => $applicable !== null ? (string) ($applicable['starts_at_utc'] ?? '') : ($legacyApplicable !== null ? (string) ($legacyApplicable['starts_at_utc'] ?? '') : ''),
                    'ends_at_utc' => $applicable !== null ? (string) ($applicable['ends_at_utc'] ?? '') : ($legacyApplicable !== null ? (string) ($legacyApplicable['ends_at_utc'] ?? '') : ''),
                    'duration_minutes' => $durationMinutes,
                    'version_count' => count($versions) + count($legacyVersions),
                    'historical_versions' => count($historicalVersions),
                    'current_schedule_version_id' => $pointer === null ? null : (int) $pointer,
                    'integrity' => $scheduleIntegrity,
                ),
                'meet' => $meetAvailable ? ($meet === array() ? null : array('classroom_state' => (string) ($meet[0]['classroom_state'] ?? ''), 'cohost_state' => (string) ($meet[0]['cohost_state'] ?? ''), 'recording_state' => (string) ($meet[0]['recording_state'] ?? ''))) : array('source_available' => false),
                'calendar' => $calendarAvailable ? ($calendar === array() ? null : array('projection_state' => (string) ($calendar[0]['projection_state'] ?? ''))) : array('source_available' => false),
                'delivery' => $delivery,
                'attendance' => $attendance,
                'notifications' => $notifications === null ? null : array('available' => !empty($notifications['available']), 'summary' => (array) ($notifications['summary'] ?? array())),
                'dependencies' => $dependencies,
        );
        if (!$deliveryLoaded) unset($stateArray['delivery']);
        if (!$attendanceLoaded) unset($stateArray['attendance']);
        if (!$notificationsLoaded) unset($stateArray['notifications']);

        return array(
            'type' => 'lesson',
            'identity' => array(
                'type_label' => 'Class',
                'title' => 'Class ' . ($sequence > 0 ? $sequence : '#' . $lessonId) . ' · ' . (string) ($lesson['reference_code'] ?? ('#' . $lessonId)),
                'reference' => (string) ($lesson['reference_code'] ?? ''),
                'record_id' => $lessonId,
                'record_model' => $model,
                'state' => $state,
                'state_label' => self::human($state),
                'sequence' => $sequence,
                'lesson_type' => (string) ($lesson['lesson_type'] ?? ''),
                'term_id' => (int) ($term['id'] ?? 0),
                'enrolment_id' => (int) ($enrolment['id'] ?? 0),
                'student_name' => self::person($student),
                'teacher_name' => self::person($teacher),
                'course_name' => (string) (($course['name_en'] ?? '') ?: ($course['name_fa'] ?? '')),
                'term_label' => (string) ($term['reference_code'] ?? ''),
                'scheduled' => $scheduleTruthAvailable ? $scheduled : null,
            ),
            'state' => $stateArray,
            'findings' => $findings,
            'findings_summary' => TermDiagnosticsAssessor::summary($findings),
            'expected_actual' => $expectedActual,
            'audit' => $audit,
            'versions' => array_map(static fn(array $version): array => array(
                'source' => 'canonical',
                'id' => (int) ($version['id'] ?? 0),
                'version_number' => (int) ($version['version_number'] ?? 0),
                'applicable' => (int) ($version['applicable_slot'] ?? 0) === 1 && ($version['superseded_at'] ?? null) === null,
                'starts_at_utc' => (string) ($version['starts_at_utc'] ?? ''),
                'ends_at_utc' => (string) ($version['ends_at_utc'] ?? ''),
                'superseded_at' => $version['superseded_at'] ?? null,
            ), $versions),
            'schedule_events' => $events,
        );
    }

    private static function finding(string $status, string $severity, string $code, string $title, string $detail, string $source): array {
        if (!in_array($status, array(self::STATUS_CONFIRMED, self::STATUS_INFERRED, self::STATUS_UNKNOWN), true)) $status = self::STATUS_UNKNOWN;
        return array(
            'code' => $code,
            'status' => $status,
            'status_label' => ucfirst($status),
            'severity' => in_array($severity, array('info', 'warning', 'critical'), true) ? $severity : 'warning',
            'title' => $title,
            'detail' => $detail,
            'source' => $source,
        );
    }

    private static function person(array $row): string {
        $display = trim((string) ($row['display_name'] ?? ''));
        if ($display !== '') return $display;
        $first = trim((string) ($row['first_name'] ?? ''));
        $last = trim((string) ($row['last_name'] ?? ''));
        $name = trim($first . ' ' . $last);
        if ($name !== '') return $name;
        return trim((string) ($row['english_name'] ?? $row['persian_name'] ?? ''));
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
