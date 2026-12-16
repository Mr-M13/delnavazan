<?php
namespace Delnavazan\Platform\Admin\RecordAction;

/**
 * Single guarded endpoint for contextual record actions.
 *
 * Order is deliberate: authentication and capability, CSRF nonce, signed context
 * and expiry, server-side record re-resolution, state/confirmation checks, then
 * the canonical application service. Exceptions never become user-facing detail.
 */
final class RecordActionController {
    public static function register(): void {
        add_action('admin_post_dzn_record_action', array(__CLASS__, 'handle'));
        add_action('admin_head', array(RecordActionAssets::class, 'styles'));
    }

    public static function handle(): void {
        if ((string) ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        $key = self::postKey('action_key');
        $definition = RecordActionRegistry::definition($key);
        if (!$definition) self::abort(400, 'Unknown record action.');
        try {
            $request = RecordActionRequest::fromPost(
                $key,
                $definition,
                $_POST,
                (int) get_current_user_id(),
                static fn(string $capability): bool => current_user_can($capability),
                static fn(string $actionKey): bool => wp_verify_nonce(
                    isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? wp_unslash($_POST['_wpnonce']) : '',
                    'dzn_record_action_' . $actionKey
                ) !== false
            );
        } catch (RecordActionException $exception) {
            self::requestFailure($exception);
        }

        try {
            $record = (new RecordActionResolver())->resolve($request['record_type'], $request['record_id']);
            $visible = $definition['visible'] ?? null;
            if (is_callable($visible) && !$visible($record)) throw new RecordActionException('record_action_unavailable');
            if (!empty($definition['require_confirmation']) && (string) ($_POST['confirm'] ?? '') !== '1') {
                throw new RecordActionException('record_action_confirmation_required');
            }
            $input = array();
            foreach (RecordActionRegistry::fieldsFor($key, $record) as $field) {
                $name = sanitize_key((string) ($field['name'] ?? ''));
                if ($name === '') continue;
                $input[$name] = self::fieldValue($field);
            }
            $context = new RecordActionContext(
                $key,
                $request['record_type'],
                $request['record_id'],
                $request['page'],
                $request['idempotency_key'],
                $record
            );
            $result = RecordActionRegistry::handle($key, $context, $input);
            $target = self::redirectTarget($key, $request);
            self::redirect($target['page'], $target['record_id'], (string) ($result['message'] ?? 'Record action completed.'), false, $target['extra'], $target['fragment']);
        } catch (\Throwable $exception) {
            error_log('[Delnavazan record action] ' . $key . ' ' . get_class($exception));
            $target = self::redirectTarget($key, $request);
            self::redirect($target['page'], $target['record_id'], self::safeMessage($exception), true, $target['extra'], $target['fragment']);
        }
    }

    private static function requestFailure(RecordActionException $exception): never {
        if (in_array($exception->getMessage(), array('capability_denied', 'authenticated_actor_required'), true)) {
            self::abort(403, 'Access denied.');
        }
        if ($exception->getMessage() === 'nonce_failed') {
            self::abort(403, 'The action could not be verified. Reload the record and try again.');
        }
        self::redirect('dzn-platform', 0, 'This action expired or was altered. Reload the record and try again.', true);
    }

    private static function fieldValue(array $field): string {
        $name = sanitize_key((string) ($field['name'] ?? ''));
        $raw = wp_unslash($_POST[$name] ?? '');
        return match ((string) ($field['type'] ?? 'text')) {
            'textarea' => sanitize_textarea_field((string) $raw),
            'select', 'checkbox' => sanitize_key((string) $raw),
            default => sanitize_text_field((string) $raw),
        };
    }

    private static function safeMessage(\Throwable $exception): string {
        $message = $exception->getMessage();
        if (str_starts_with($message, 'Archive conflict')) return 'This record cannot be archived while dependent records or schedules exist.';
        return match ($message) {
            'record_not_found' => 'The record no longer exists.',
            'record_read_forbidden' => 'You no longer have permission to open this record.',
            'record_action_unavailable' => 'This action is no longer available for the record’s current state.',
            'record_action_confirmation_required' => 'Confirm the consequence before continuing.',
            'student_not_found' => 'The student record no longer exists.',
            'student_is_archived' => 'Restore this archived student before changing their operational status.',
            'reference_count_failed' => 'A related lesson count could not be read, so nothing was saved. Reload the student profile and try again.',
            'request_already_erased' => 'This booking request was privacy-erased and cannot be part of a reset.',
            'request_not_closed' => 'Close the student\u2019s open booking request before resetting the account.',
            'request_student_mismatch' => 'A booking request belongs to another student, so nothing was reset.',
            'term_payment_recorded' => 'A Term under this student recorded a payment, so nothing was reset.',
            'lesson_already_started' => 'A lesson for this student already started or has no schedule, so nothing was reset.',
            'lesson_linked_to_external_request' => 'A lesson is linked to a request outside this student, so nothing was reset.',
            'lesson_reference_exists' => 'A lesson is still referenced by another record, so nothing was reset.',
            'preparation_request_outside_scope' => 'A post-intro preparation points at another student\u2019s request, so nothing was reset.',
            'preparation_not_terminal' => 'A post-intro preparation is still in progress, so nothing was reset.',
            'preparation_referenced' => 'A post-intro preparation is still referenced, so nothing was reset.',
            'arrangement_not_found' => 'An accepted service arrangement under this student is missing, so nothing was reset.',
            'arrangement_shared' => 'An accepted service arrangement is shared with another enrolment, so nothing was reset.',
            'arrangement_referenced' => 'An accepted service arrangement is still referenced, so nothing was reset.',
            'downstream_reference_exists' => 'Money, provider, class or notification records still reference this student, so nothing was reset.',
            'student_reset_note_invalid' => 'Enter a reset note between 3 and 500 characters.',
            'capability_denied' => 'You do not have permission to reset student accounts.',
            'prestate_changed' => 'The student record changed while the reset was running. Reload the profile and try again.',
            'verification_failed' => 'The reset could not be verified, so nothing was saved.',
            'transaction_start_failed' => 'The reset could not start, so nothing was saved. Try again.',
            'audit_insert_failed' => 'The audit event could not be recorded, so nothing was saved. Try again.',
            'invalid_identifier' => 'The reset stopped because a table identifier was invalid. Nothing was saved.',
            'student_principal_link_not_available' => 'The linked account is no longer current. Reload the profile and review the account state.',
            'guardian_grant_not_available' => 'The guardian authority is no longer current. Reload the profile and review the guardian state.',
            'no_linked_account' => 'No active Student account is linked. Use the verified account-linking workflow first.',
            'account_already_linked' => 'A Student account is already linked. Use the verified replacement workflow if it needs to change.',
            'wordpress_account_required' => 'Choose an existing verified WordPress account.',
            'administrator_account_not_permitted' => 'Administrator accounts cannot be linked as a Student or guardian. Choose the person’s own non-administrator account.',
            'password_reset_rate_limited' => 'A reset request was sent recently. Wait before requesting another.',
            'password_reset_request_failed' => 'The reset request could not be accepted. No account details were disclosed.',
            'task_not_available' => 'This task is no longer open or no longer belongs to this student.',
            'enrolment_operation_required' => 'Choose an enrolment action.',
            'enrolment_not_available' => 'The enrolment is no longer current or does not belong to this student.',
            'term_operation_required' => 'Choose a Term action.',
            'term_not_available' => 'The Term is no longer current or does not belong to this student.',
            'transition_not_allowed' => 'That lifecycle change is not allowed from the current state.',
            'stale_enrolment_state' => 'The enrolment changed while this form was open. Reload the profile and try again.',
            'stale_term_state' => 'The Term changed while this form was open. Reload the profile and try again.',
            'applicable_term_exists' => 'The enrolment cannot close while an applicable Term exists.',
            'applicable_teacher_assignment_exists' => 'The enrolment cannot close while a current Teacher assignment exists.',
            'authorised_canonical_lesson_exists' => 'Close or cancel the authorised Lessons first.',
            'lesson_duration_invalid' => 'Choose a supported lesson duration.',
            'lesson_time_invalid' => 'Enter a valid local date and 24-hour start time.',
            'lesson_not_reschedulable' => 'This Lesson is no longer authorised or does not belong to this student.',
            'lesson_schedule_required' => 'The Lesson has no current schedule to revise.',
            'attendance_case_not_available' => 'The attendance case is no longer open or does not belong to this student.',
            'attendance_operation_required' => 'Choose a reviewed attendance outcome.',
            'reschedule_proposal_not_available' => 'The reschedule proposal is no longer pending or does not belong to this student.',
            'reschedule_decision_required' => 'Choose whether to confirm or cancel the proposal.',
            'identity_outcome_required' => 'Choose a reviewed identity outcome.',
            'assignment_not_available' => 'The enrolment or Teacher assignment is no longer current. Reload the profile.',
            'teacher_agreement_channel_required' => 'Choose how the new teacher’s agreement was confirmed.',
            'invalid_effective_date' => 'Enter a valid authority end date.',
            'assignment_changed' => 'The Teacher assignment changed while this form was open. Reload the profile and try again.',
            'active_future_schedule_exists' => 'This change is blocked by an active future schedule. Reschedule or release those classes first.',
            'Teacher onboarding is incomplete' => 'Onboarding cannot be approved: profile, availability or Google connection evidence is incomplete.',
            'Record is not archived' => 'This record is not archived.',
            'Record is not archivable' => 'This record can no longer be archived.',
            'active_future_schedule_exists' => 'This Teacher has an active future schedule. Reschedule or release it before archiving.',
            'Invalid local time' => 'Enter local times as 24-hour HH:MM (for example 09:00). Only an end time may be 24:00.',
            'Local time required' => 'Enter both a start time and an end time as 24-hour HH:MM.',
            'Availability end must follow start' => 'The end time must be after the start time. Enter an overnight window as two windows on the same day: 12:00–24:00 and 00:00–01:00.',
            'IANA timezone required' => 'Enter the availability timezone as an IANA name such as Asia/Tehran.',
            'Invalid IANA timezone' => 'Enter the availability timezone as an IANA name such as Asia/Tehran.',
            'Active Teacher availability profile with matching timezone required' => 'Set this Teacher’s availability timezone first, then enter a time that matches it.',
            'Recurring availability overlaps an existing interval on this weekday' => 'This window overlaps an existing availability window on that weekday.',
            'Timezone cannot change while availability facts exist' => 'The availability timezone cannot change while availability windows exist. Remove those windows first.',
            'Instrument is not eligible for this Teacher' => 'This Teacher is not eligible for that instrument. Add the course eligibility first.',
            default => 'The action could not be completed; no change was saved.',
        };
    }

    /** @return array{page:string,record_id:int,extra:array<string,string>,fragment:string} */
    private static function redirectTarget(string $key, array $request): array {
        if (in_array($key, array('teacher-approve-onboarding', 'teacher-return-onboarding', 'teacher-reject-onboarding'), true)) {
            return array('page' => 'dzn-teachers-menu', 'record_id' => 0, 'extra' => array('view' => 'onboarding'), 'fragment' => '');
        }
        // Availability actions belong to one section of a very long record. Sending
        // the operator back to the top of the page after a save lost their place.
        $fragment = in_array($key, array('teacher-availability-profile', 'teacher-availability-rule'), true) ? 'teacher-availability' : '';
        return array('page' => (string) $request['page'], 'record_id' => (int) $request['record_id'], 'extra' => array(), 'fragment' => $fragment);
    }

    private static function redirect(string $page, int $recordId, string $message, bool $error, array $extra = array(), string $fragment = ''): never {
        $args = array_merge(array(
            'page' => $page,
            'dzn_record_action_notice' => $message,
            'dzn_record_action_error' => $error ? '1' : '0',
        ), $extra);
        if ($recordId > 0) $args['id'] = $recordId;
        $url = add_query_arg($args, admin_url('admin.php'));
        if ($fragment !== '') $url .= '#' . $fragment;
        nocache_headers();
        if (wp_safe_redirect($url)) exit;
        wp_die(esc_html($message), 'Delnavazan', array('response' => $error ? 400 : 200, 'back_link' => true));
    }

    private static function postKey(string $name): string {
        return isset($_POST[$name]) && is_string($_POST[$name]) ? sanitize_key(wp_unslash($_POST[$name])) : '';
    }

    private static function abort(int $status, string $message): never {
        wp_die(esc_html($message), 'Delnavazan', array('response' => $status));
    }
}
