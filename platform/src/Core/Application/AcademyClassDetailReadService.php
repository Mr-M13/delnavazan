<?php
namespace Delnavazan\Platform\Core\Application;

use Delnavazan\Platform\Core\Application\Recording\RecordingPlaybackGrantService;

/**
 * Read-only class evidence for the Academy enrolment expansion.
 *
 * It composes the canonical attendance and delivery reads with the stored schedule, Meet,
 * calendar, notification and recording evidence. Nothing here writes, issues a playback grant,
 * records an access audit or infers attendance from a clock:
 *
 *  - a class that is merely scheduled is labelled scheduled, never delivered;
 *  - current attendance, Meet, recording and calendar evidence is bound to the exact lesson and
 *    schedule version shown for the class; evidence from another version is labelled historical;
 *  - attendance evidence and absence requests are only read with the attendance-review
 *    permission, and their absence is a permission statement, not an empty answer;
 *  - recording status and duration are only read with a recording-operations permission,
 *    and only for a recording whose disposition/legal-hold state permits it;
 *  - a failed source becomes an explicit "unavailable" entry so one corrupt aggregate never
 *    becomes a false empty detail.
 *
 * The canonical reads are called only for the lessons that actually have a case, an outcome
 * or a completed/cancelled lifecycle, so the page does not pay the integrity validators for
 * every future class.
 */
final class AcademyClassDetailReadService {
    public const ATTENDANCE_CAP = 'dzn_view_canonical_attendance_review';
    public const DELIVERY_CAP = 'dzn_manage_canonical_lesson_delivery';

    /** The same administrator capabilities MeetRecordingAccessService resolves as playback staff. */
    public const RECORDING_CAPS = array(
        'dzn_view_recording_operations',
        'dzn_manage_recording_operations',
        'dzn_manage_recording_legal_hold',
    );

    /** @var array<string,bool> Source queries that failed during the current details() read. */
    private array $sourceFailures = array();

    /**
     * @param list<array<string,mixed>> $classes Composed class rows from AcademyTabReadService.
     * @return array<int,array<string,mixed>> lesson id => detail
     */
    public function details(array $classes): array {
        $this->sourceFailures = array();
        $byLesson = array();
        foreach ($classes as $class) {
            $lessonId = (int) ($class['lesson_id'] ?? 0);
            if ($lessonId < 1) continue;
            $byLesson[$lessonId] = $class;
        }
        if (!$byLesson) return array();

        $lessonIds = array_keys($byLesson);
        $cases = $this->attendanceCases($byLesson);
        $recordings = $this->recordings($byLesson);
        $meet = $this->meetClassrooms($byLesson);
        $calendar = $this->calendarMappings($byLesson);
        $notified = $this->notificationLessonIds($lessonIds);

        $deliveryPermitted = current_user_can(self::DELIVERY_CAP);
        $attendancePermitted = current_user_can(self::ATTENDANCE_CAP);
        $recordingPermitted = self::canReadRecordingOperations();

        $details = array();
        foreach ($byLesson as $lessonId => $class) {
            $evidenceVersionId = (int) ($class['evidence_schedule_version_id'] ?? $class['schedule_version_id'] ?? 0);
            $classHistorical = !empty($class['schedule_historical']);
            $state = (string) ($class['state'] ?? '');
            $canonical = !empty($class['canonical']);
            $detail = array(
                'schedule' => array(
                    'starts_at_utc' => (string) ($class['starts_at_utc'] ?? ''),
                    'ends_at_utc' => (string) ($class['ends_at_utc'] ?? ''),
                    'local_date' => (string) ($class['local_date'] ?? ''),
                    'local_time' => (string) ($class['local_time'] ?? ''),
                    'timezone' => (string) ($class['timezone'] ?? ''),
                    'duration_minutes' => (int) ($class['duration_minutes'] ?? 0),
                    'version_count' => (int) ($class['version_count'] ?? 0),
                    'rescheduled' => (int) ($class['version_count'] ?? 0) > 1,
                    'historical' => $classHistorical,
                    'schedule_version_id' => $evidenceVersionId,
                ),
                'meet' => $this->meetDetail($meet[$lessonId] ?? null, $classHistorical, $evidenceVersionId),
                'calendar' => $this->calendarDetail($calendar[$lessonId] ?? null, $classHistorical, $evidenceVersionId),
                'notifications' => array('available' => true, 'summary' => array(), 'rows' => array()),
                'attendance' => array(
                    'permitted' => $attendancePermitted,
                    'available' => false,
                    'status' => '',
                    'source' => '',
                    'verified' => false,
                    'qualifying_seconds' => 0,
                    'intervals' => array(),
                    'claims' => array(),
                    'historical' => false,
                    'schedule_version_id' => 0,
                    'historical_case_state' => '',
                    'reason' => $attendancePermitted ? 'no_case' : 'permission',
                ),
                'delivery' => array(
                    'permitted' => $deliveryPermitted,
                    'available' => false,
                    'outcome' => (string) ($class['outcome_code'] ?? ''),
                    'state' => (string) ($class['attendance_state'] ?? ''),
                    'delivery_truth' => '',
                    'verified' => false,
                    'completion_basis' => '',
                    'historical' => $classHistorical,
                    'reason' => $deliveryPermitted ? 'not_recorded' : 'permission',
                ),
                'recording' => array(
                    'permitted' => $recordingPermitted,
                    'present' => isset($recordings[$lessonId]),
                    'uid' => '',
                    'state' => '',
                    'label' => '',
                    'duration_ms' => 0,
                    'playback_available' => false,
                    'historical' => false,
                    'schedule_version_id' => 0,
                    'reason' => $recordingPermitted ? (isset($recordings[$lessonId]) ? '' : 'none') : 'permission',
                ),
                'unavailable' => array(),
            );

            if ($deliveryPermitted && $canonical && ($state === 'completed' || $state === 'cancelled' || (string) ($class['outcome_code'] ?? '') !== '')) {
                try {
                    $delivery = (new CanonicalLessonDeliveryReadService())->forLesson($lessonId);
                    $effective = $delivery['effective'];
                    $detail['delivery'] = array(
                        'permitted' => true,
                        'available' => true,
                        'outcome' => $effective ? (string) $effective->outcome_code : '',
                        'state' => $effective ? (string) $effective->attendance_state : '',
                        'delivery_truth' => (string) $delivery['delivery_truth'],
                        'verified' => (bool) $delivery['attendance_verified'],
                        'completion_basis' => (string) ($delivery['completion_basis'] ?? ''),
                        'historical' => $classHistorical,
                        'reason' => '',
                    );
                } catch (\Throwable) {
                    $detail['delivery']['reason'] = 'unavailable';
                    if (!in_array('delivery', $detail['unavailable'], true)) $detail['unavailable'][] = 'delivery';
                }
            }
            if (!empty($this->sourceFailures['attendance']) && $attendancePermitted) {
                $detail['attendance']['available'] = false;
                $detail['attendance']['reason'] = 'unavailable';
                if (!in_array('attendance', $detail['unavailable'], true)) $detail['unavailable'][] = 'attendance';
            }
            if (!empty($this->sourceFailures['meet'])) {
                $detail['meet']['available'] = false;
                $detail['meet']['label'] = 'Meet evidence unavailable';
                if (!in_array('meet', $detail['unavailable'], true)) $detail['unavailable'][] = 'meet';
            }
            if (!empty($this->sourceFailures['calendar'])) {
                $detail['calendar']['available'] = false;
                $detail['calendar']['label'] = 'Calendar evidence unavailable';
                if (!in_array('calendar', $detail['unavailable'], true)) $detail['unavailable'][] = 'calendar';
            }
            if (!empty($this->sourceFailures['recording']) && $recordingPermitted) {
                $detail['recording']['reason'] = 'unavailable';
                if (!in_array('recording', $detail['unavailable'], true)) $detail['unavailable'][] = 'recording';
            }
            if (!empty($this->sourceFailures['notifications'])) {
                $detail['notifications']['available'] = false;
                if (!in_array('notifications', $detail['unavailable'], true)) $detail['unavailable'][] = 'notifications';
            }

            if ($attendancePermitted) {
                $caseEntry = $cases[$lessonId] ?? array('exact' => null, 'historical' => null);
                $exactCase = $caseEntry['exact'] ?? null;
                $historicalCase = $caseEntry['historical'] ?? null;
                if ($exactCase !== null && $evidenceVersionId > 0) {
                    try {
                        $read = (new CanonicalAttendanceReadService())->forOccurrence($lessonId, $evidenceVersionId);
                        $claims = array();
                        foreach ((array) ($read['claims'] ?? array()) as $claim) {
                            $kind = (string) ($claim['evidence_kind'] ?? '');
                            $reason = (string) ($claim['reason_code'] ?? '');
                            $attribution = (string) ($claim['attribution'] ?? '');
                            $label = self::claimLabel($kind, $reason, $attribution);
                            $claims[] = array(
                                'kind' => $kind,
                                'source' => (string) ($claim['source_kind'] ?? ''),
                                'attribution' => $attribution,
                                'reason' => $reason,
                                'observed_at' => (string) ($claim['observed_at'] ?? ''),
                                'label' => $label,
                                'is_absence' => $label === 'Absence request',
                                'is_confirmation' => $label === 'Attendance confirmation',
                            );
                        }
                        $intervals = array();
                        foreach ((array) ($read['evidence']['intervals'] ?? array()) as $interval) {
                            $intervals[] = array(
                                'role' => (string) ($interval['role'] ?? ''),
                                'join_at_utc' => (string) ($interval['join_at_utc'] ?? ''),
                                'leave_at_utc' => (string) ($interval['leave_at_utc'] ?? ''),
                            );
                        }
                        $truth = (array) ($read['canonical_truth'] ?? array());
                        $effectiveOutcome = (string) ($truth['effective_outcome'] ?? '');
                        $detail['attendance'] = array(
                            'permitted' => true,
                            'available' => true,
                            'status' => (string) ($read['case']['state'] ?? ''),
                            'source' => $this->attendanceSource($intervals, $claims),
                            'verified' => $effectiveOutcome === 'delivered',
                            'qualifying_seconds' => (int) ($read['assessment']['qualifying_overlap_seconds'] ?? 0),
                            'intervals' => $intervals,
                            'claims' => $claims,
                            'historical' => $classHistorical,
                            'schedule_version_id' => $evidenceVersionId,
                            'historical_case_state' => '',
                            'reason' => $classHistorical ? 'historical_occurrence' : '',
                        );
                    } catch (\Throwable) {
                        $detail['attendance']['available'] = false;
                        $detail['attendance']['reason'] = 'unavailable';
                        if (!in_array('attendance', $detail['unavailable'], true)) $detail['unavailable'][] = 'attendance';
                    }
                } elseif ($historicalCase !== null) {
                    $detail['attendance'] = array(
                        'permitted' => true,
                        'available' => true,
                        'status' => (string) ($historicalCase->state ?? ''),
                        'source' => 'Historical evidence',
                        'verified' => false,
                        'qualifying_seconds' => 0,
                        'intervals' => array(),
                        'claims' => array(),
                        'historical' => true,
                        'schedule_version_id' => (int) ($historicalCase->schedule_version_id ?? 0),
                        'historical_case_state' => (string) ($historicalCase->state ?? ''),
                        'reason' => 'historical_occurrence',
                    );
                }
            }

            if ($recordingPermitted && isset($recordings[$lessonId])) {
                $entry = $recordings[$lessonId];
                $row = $entry['row'];
                $disposition = (string) ($row->disposition_state ?? 'none');
                $legalHold = (string) ($row->legal_hold_state ?? 'none');
                $playback = false;
                $recordingUid = (string) ($row->uid ?? '');
                if ($recordingUid !== '') {
                    try {
                        // The badge follows the exact recording row displayed for this class, not
                        // whichever recording for the lesson happens to be newest.
                        $descriptor = (new RecordingPlaybackGrantService())->descriptorForRecording($recordingUid);
                        $playback = !empty($descriptor['available']);
                    } catch (\Throwable) {
                        if (!in_array('recording', $detail['unavailable'], true)) $detail['unavailable'][] = 'recording';
                    }
                }
                $detail['recording'] = array(
                    'permitted' => true,
                    'present' => true,
                    'uid' => $recordingUid,
                    'state' => (string) ($row->lifecycle_state ?? ''),
                    'label' => self::recordingLabel((string) ($row->lifecycle_state ?? '')),
                    'duration_ms' => (int) ($row->duration_ms ?? 0),
                    'playback_available' => $playback,
                    'historical' => !empty($entry['historical']) || $classHistorical,
                    'schedule_version_id' => (int) ($row->schedule_version_id ?? 0),
                    'reason' => $disposition !== 'none' ? 'disposition' : ($legalHold !== 'none' ? 'legal_hold' : ''),
                );
            }

            if (in_array($lessonId, $notified, true)) {
                try {
                    $notifications = (new NotificationDeliveryStatusReadService())->forLesson($lessonId);
                    $detail['notifications'] = array(
                        'available' => true,
                        'summary' => (array) ($notifications['summary'] ?? array()),
                        'rows' => (array) ($notifications['rows'] ?? array()),
                    );
                } catch (\Throwable) {
                    $detail['notifications']['available'] = false;
                    if (!in_array('notifications', $detail['unavailable'], true)) $detail['unavailable'][] = 'notifications';
                }
            }

            $details[$lessonId] = $detail;
        }
        return $details;
    }

    /** Human-readable schedule duration; recording duration is a distinct measure. */
    public static function formatDuration(int $seconds): string {
        if ($seconds < 1) return '—';
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;
        if ($minutes < 1) return $rest . 's';
        return $rest === 0 ? $minutes . ' min' : $minutes . ' min ' . $rest . 's';
    }

    public static function canReadRecordingOperations(): bool {
        foreach (self::RECORDING_CAPS as $capability) if (current_user_can($capability)) return true;
        return false;
    }

    /** One label for a human attendance claim; absence requests are never confirmations. */
    public static function claimLabel(string $kind, string $reason, string $attribution): string {
        if ($kind === 'advance_absence_claim') return 'Absence request';
        if ($kind === 'attendance_claim') {
            if ($reason === 'administrator_attendance_confirmation' || $attribution === 'administrator_on_behalf') {
                return 'Attendance confirmation';
            }
            return 'Attendance claim';
        }
        if ($kind === 'delivery_claim') return 'Teacher delivery claim';
        if ($kind === 'review_request') return 'Review request';
        if ($kind === 'admin_note') return 'Administrator note';
        return 'Attendance evidence';
    }

    private static function recordingLabel(string $state): string {
        $labels = array(
            'authorised' => 'Recording authorised',
            'recording_requested' => 'Waiting for recording to start',
            'recording_active' => 'Recording in progress',
            'recording_finalising' => 'Recording finalising',
            'recording_verified' => 'Recording verified',
            'awaiting_archive' => 'Waiting for archive',
            'transferring' => 'Transferring to archive',
            'transfer_retry_pending' => 'Archive transfer retry pending',
            'archive_verification' => 'Verifying archive',
            'archived' => 'Archived',
            'vps_deletion_pending' => 'Archived · temporary copy pending deletion',
            'archived_vps_deleted' => 'Archived',
            'failed' => 'Recording failed',
            'quarantined' => 'Recording quarantined',
            'deletion_required' => 'Recording awaiting deletion',
        );
        return $labels[$state] ?? 'Recording state unavailable';
    }

    /** @param list<array<string,mixed>> $intervals @param list<array<string,mixed>> $claims */
    private function attendanceSource(array $intervals, array $claims): string {
        $provider = count($intervals) > 0;
        $absence = 0;
        $confirmation = 0;
        $attendance = 0;
        foreach ($claims as $claim) {
            if (!empty($claim['is_absence'])) $absence++;
            elseif (!empty($claim['is_confirmation'])) $confirmation++;
            else $attendance++;
        }
        $human = $absence + $confirmation + $attendance;
        if ($provider && $human > 0) {
            if ($absence > 0 && ($confirmation + $attendance) > 0) return 'Meet evidence, attendance and absence claims';
            if ($absence > 0) return 'Meet evidence and absence request';
            if ($confirmation > 0) return 'Meet evidence and attendance confirmation';
            return 'Meet evidence and attendance claims';
        }
        if ($provider) return 'Meet provider evidence';
        if ($absence > 0 && ($confirmation + $attendance) > 0) return 'Attendance and absence claims';
        if ($absence > 0) return 'Absence request';
        if ($confirmation > 0 && $attendance > 0) return 'Attendance confirmations and claims';
        if ($confirmation > 0) return 'Attendance confirmation';
        if ($attendance > 0) return 'Attendance claim';
        return 'No attendance evidence';
    }

    /**
     * The latest case for each lesson, split into the exact schedule version shown and a
     * historical case from another version. The exact case is read canonically; a historical
     * case is labelled rather than presented as current attendance.
     *
     * @param array<int,array<string,mixed>> $classes
     * @return array<int,array{exact:?object,historical:?object}>
     */
    private function attendanceCases(array $classes): array {
        global $wpdb;
        $byLesson = $this->versionsByLesson($classes);
        if (!$byLesson) return array();
        $ids = array_keys($byLesson);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,lesson_id,schedule_version_id,state,case_version
               FROM {$wpdb->prefix}dzn_canonical_attendance_cases
              WHERE lesson_id IN ({$placeholders})
              ORDER BY id DESC",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->sourceFailures['attendance'] = true;
            return array();
        }
        $cases = array();
        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $versionId = (int) $row->schedule_version_id;
            $cases[$lessonId] ??= array('exact' => null, 'historical' => null);
            if ($versionId === (int) ($byLesson[$lessonId] ?? 0)) {
                if ($cases[$lessonId]['exact'] === null) $cases[$lessonId]['exact'] = $row;
            } elseif ($cases[$lessonId]['historical'] === null) {
                $cases[$lessonId]['historical'] = $row;
            }
        }
        return $cases;
    }

    /**
     * The recording for the exact schedule version, or the latest historical recording when the
     * class version has none. Records from another version are never presented as current.
     *
     * @param array<int,array<string,mixed>> $classes
     * @return array<int,array{row:object,historical:bool}>
     */
    private function recordings(array $classes): array {
        if (!self::canReadRecordingOperations()) return array();
        global $wpdb;
        $byLesson = $this->versionsByLesson($classes);
        if (!$byLesson) return array();
        $ids = array_keys($byLesson);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT lesson_id,uid,schedule_version_id,lifecycle_state,disposition_state,legal_hold_state,duration_ms,content_version,media_format
               FROM {$wpdb->prefix}dzn_recordings
              WHERE lesson_id IN ({$placeholders})
              ORDER BY id DESC",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->sourceFailures['recording'] = true;
            return array();
        }
        $byLessonRows = array();
        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $versionId = (int) $row->schedule_version_id;
            if ($versionId === (int) ($byLesson[$lessonId] ?? 0)) {
                if (!isset($byLessonRows[$lessonId]) || !empty($byLessonRows[$lessonId]['historical'])) {
                    $byLessonRows[$lessonId] = array('row' => $row, 'historical' => false);
                }
            } elseif (!isset($byLessonRows[$lessonId])) {
                $byLessonRows[$lessonId] = array('row' => $row, 'historical' => true);
            }
        }
        return $byLessonRows;
    }

    /**
     * The Meet classroom for the exact schedule version, or the latest historical one.
     *
     * @param array<int,array<string,mixed>> $classes
     * @return array<int,array{row:object,historical:bool}>
     */
    private function meetClassrooms(array $classes): array {
        global $wpdb;
        $byLesson = $this->versionsByLesson($classes);
        if (!$byLesson) return array();
        $ids = array_keys($byLesson);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT lesson_id,schedule_version_id,classroom_state,active_slot,recording_state,cohost_state,meet_uri_digest,starts_at_utc,ends_at_utc
               FROM {$wpdb->prefix}dzn_meet_classrooms
              WHERE lesson_id IN ({$placeholders})
              ORDER BY id DESC",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->sourceFailures['meet'] = true;
            return array();
        }
        $rowsByLesson = array();
        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $rowsByLesson[$lessonId][] = $row;
        }
        $byLessonRows = array();
        foreach ($rowsByLesson as $lessonId => $lessonRows) {
            $exact = array();
            $historical = array();
            foreach ($lessonRows as $row) {
                if ((int) $row->schedule_version_id === (int) ($byLesson[$lessonId] ?? 0)) $exact[] = $row;
                else $historical[] = $row;
            }
            $row = $this->preferActive($exact) ?? ($historical[0] ?? null);
            if ($row === null) continue;
            $byLessonRows[$lessonId] = array(
                'row' => $row,
                'historical' => (int) $row->schedule_version_id !== (int) ($byLesson[$lessonId] ?? 0),
            );
        }
        return $byLessonRows;
    }

    /**
     * The calendar projection for the exact schedule version, or the latest historical one.
     *
     * @param array<int,array<string,mixed>> $classes
     * @return array<int,array{row:object,historical:bool}>
     */
    private function calendarMappings(array $classes): array {
        global $wpdb;
        $byLesson = $this->versionsByLesson($classes);
        if (!$byLesson) return array();
        $ids = array_keys($byLesson);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT lesson_id,schedule_version_id,projection_state,mapping_version,active_slot,superseded_by_mapping_id,revoked_at,starts_at_utc,ends_at_utc
               FROM {$wpdb->prefix}dzn_provider_calendar_event_mappings
              WHERE lesson_id IN ({$placeholders})
              ORDER BY id DESC",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($rows)) {
            $this->sourceFailures['calendar'] = true;
            return array();
        }
        $byLessonRows = array();
        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            $versionId = (int) $row->schedule_version_id;
            if ($versionId === (int) ($byLesson[$lessonId] ?? 0)) {
                if (!isset($byLessonRows[$lessonId]) || !empty($byLessonRows[$lessonId]['historical'])) {
                    $byLessonRows[$lessonId] = array('row' => $row, 'historical' => false);
                }
            } elseif (!isset($byLessonRows[$lessonId])) {
                $byLessonRows[$lessonId] = array('row' => $row, 'historical' => true);
            }
        }
        return $byLessonRows;
    }

    /** @return list<int> */
    private function notificationLessonIds(array $lessonIds): array {
        global $wpdb;
        $ids = array_values(array_filter(array_unique($lessonIds), static fn(int $id): bool => $id > 0));
        if (!$ids) return array();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $p = $wpdb->prefix . 'dzn_';
        $reschedule = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.lesson_id
               FROM {$p}lesson_reschedule_notifications n
               INNER JOIN {$p}lesson_reschedule_proposals p ON p.id=n.proposal_id
              WHERE p.lesson_id IN ({$placeholders})",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($reschedule)) {
            $this->sourceFailures['notifications'] = true;
            return array();
        }
        $portalAttendance = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT source_id
               FROM {$p}portal_notifications
              WHERE source_kind='attendance_notification' AND source_id IN ({$placeholders})",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($portalAttendance)) {
            $this->sourceFailures['notifications'] = true;
            return array();
        }
        // Portal-only reschedule notices store the proposal id, not the lesson id. Resolve the
        // proposal back to its lesson so those notices are included in the class evidence.
        $portalReschedule = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT r.lesson_id
               FROM {$p}portal_notifications n
               INNER JOIN {$p}lesson_reschedule_proposals r ON r.id=n.source_id
              WHERE n.source_kind='lesson_reschedule' AND r.lesson_id IN ({$placeholders})",
            ...$ids
        ));
        if ((string) ($wpdb->last_error ?? '') !== '' || !is_array($portalReschedule)) {
            $this->sourceFailures['notifications'] = true;
            return array();
        }
        return array_values(array_unique(array_merge(
            array_map('intval', $reschedule),
            array_map('intval', $portalAttendance),
            array_map('intval', $portalReschedule)
        )));
    }

    /**
     * The schedule version that the read model shows for each lesson.
     *
     * @param array<int,array<string,mixed>> $classes
     * @return array<int,int>
     */
    private function versionsByLesson(array $classes): array {
        $versions = array();
        foreach ($classes as $lessonId => $class) {
            $versionId = (int) ($class['evidence_schedule_version_id'] ?? $class['schedule_version_id'] ?? 0);
            if ((int) $lessonId > 0 && $versionId > 0) $versions[(int) $lessonId] = $versionId;
        }
        return $versions;
    }

    /** Prefer the active row, then the newest row in the supplied list. */
    private function preferActive(array $rows): ?object {
        foreach ($rows as $row) if (!empty($row->active_slot)) return $row;
        return $rows[0] ?? null;
    }

    /** @return array<string,mixed> */
    private function meetDetail(?array $entry, bool $classHistorical, int $evidenceVersionId): array {
        $row = $entry['row'] ?? null;
        $historical = $classHistorical || !empty($entry['historical']);
        $state = $row ? (string) $row->classroom_state : '';
        $labels = array(
            'ready' => 'Meet room ready',
            'pending' => 'Meet room pending',
            'blocked' => 'Meet room blocked',
            'failed' => 'Meet room failed',
            'cancelled' => 'Meet room cancelled',
            'retired' => 'Meet room retired',
        );
        $label = $row === null ? 'No Meet room recorded' : ($labels[$state] ?? ('Meet room ' . $state));
        if ($historical && $row !== null) $label .= ' · historical occurrence version ' . (int) $row->schedule_version_id;
        return array(
            'available' => $row !== null,
            'state' => $state,
            'label' => $label,
            'link_recorded' => $row !== null && trim((string) ($row->meet_uri_digest ?? '')) !== '',
            'projection_state' => '',
            'recording_state' => $row ? (string) $row->recording_state : '',
            'cohost_state' => $row ? (string) $row->cohost_state : '',
            'historical' => $historical,
            'schedule_version_id' => $row ? (int) $row->schedule_version_id : 0,
        );
    }

    /** @return array<string,mixed> */
    private function calendarDetail(?array $entry, bool $classHistorical, int $evidenceVersionId): array {
        $row = $entry['row'] ?? null;
        $historical = $classHistorical || !empty($entry['historical']);
        $state = $row ? (string) $row->projection_state : '';
        $label = $row === null ? 'No calendar projection recorded' : 'Calendar projection ' . $state;
        if ($historical && $row !== null) $label .= ' · historical occurrence version ' . (int) $row->schedule_version_id;
        return array(
            'available' => $row !== null,
            'projection_state' => $state,
            'label' => $label,
            'mapping_version' => $row ? (int) $row->mapping_version : 0,
            'active' => $row !== null && !empty($row->active_slot) && $row->superseded_by_mapping_id === null && $row->revoked_at === null,
            'historical' => $historical,
            'schedule_version_id' => $row ? (int) $row->schedule_version_id : 0,
        );
    }
}
