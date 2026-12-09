<?php
namespace Delnavazan\Platform\Admin;

/**
 * Operator sentences for the machine refusal codes the admin commands can actually reach.
 *
 * A service refusal is a machine key. When the admin layer does not know it, the operator reads
 * "The action could not be completed; no change was saved." and cannot tell which control to fix
 * (audit finding OPS-11). This registry is the one place to add the missing sentences; the admin
 * mappers consult it as a fallback before their generic branch.
 *
 * Add a code only with a sentence that names the control and the next step. The refusal-coverage
 * ratchet (`platform/tests/operator-refusal-coverage-contract.php`) fails when a *new* code has no
 * sentence, and its baseline shrinks as entries are added here.
 */
final class OperatorRefusalCopy {
    /** @var array<string,string> code => one sentence naming the control and the next step */
    public const COPY = array(
        'portal_capability_binding_mismatch'          => 'This portal link is bound to a different person or class. Do not share it; issue a new link from Portal capabilities.',
        'portal_support_view_active'                  => 'A Support view is open, so this write was refused to protect the person. Exit the Support view from the banner and repeat the action.',
        'support_view_not_permitted'                  => 'Only a WordPress administrator can open a Support view. Ask an administrator to open it from the record.',
        'support_view_target_invalid'                 => 'That Student or Teacher record is archived or incomplete, so its portal cannot be shown. Restore the record or choose another person.',
        'support_view_target_not_linked'              => 'This person has no linked portal account, so there is no portal to show. Send the account invitation from their record first.',
        'support_view_target_ambiguous'               => 'This person has more than one active portal account, so the portal is ambiguous. Resolve the duplicate link before opening a Support view.',
        'support_view_self'                           => 'You are signed in as this person already, so a Support view would show the same portal. Open the portal directly.',
        'commercial_obligation_required'              => 'There is no payable obligation on this offer yet. Create or review the offer before recording money.',
        'commercial_pattern_conflict'                 => 'An active recurring pattern already exists for this Student and Course. Review the existing pattern before creating another.',
        'commercial_pattern_not_before_invalid'       => 'The requested schedule start is not a valid UTC instant, so no recurring pattern was scheduled. Reload and retry.',
        'commercial_pattern_not_before_unreachable'   => 'The requested schedule start is too far ahead of the authorised weekly slot, so no recurring pattern was scheduled. Review the slot authority and retry.',
        'canonical_attendance_integrity_conflict'     => 'The attendance record fails its integrity check. Review the case in Attendance review; nothing was changed.',
        'commercial_pattern_teacher_conflict'         => 'This Student already has an active pattern with a different Teacher. Resolve the existing pattern first.',
        'commercial_offer_required'                   => 'This action needs a live commercial offer. Issue the offer, then repeat the action.',
        'intro_booking_not_found'                     => 'No introductory booking exists for this request. Confirm the intro first.',
        'schedule_version_conflict'                   => 'The class schedule changed while you were editing. Reload and review the current version.',
        'canonical_attendance_case_required'          => 'This action needs an attendance case. Open the class and record the evidence first.',
        'attendance_rule_version_unknown'             => 'The attendance case froze a rule version this build cannot assess, so no evidence can settle it. Record a new attendance cutover from the Meet settings page, then reassess the case.',
        'intro_reply_sender_required'                 => 'An absence reply was accepted without a resolved Student, so no introduction could be matched to it. Resolve the sender number in the People directory, or cancel the introduction from the Booking Coordination page.',
        'absence_reply_system_actor_unconfigured'     => 'WhatsApp absence replies are not recorded because no absence-reply service user is configured. Set dzn_absence_reply_system_user_id to a user without staff capabilities, then repeat the message.',
        'absence_reply_system_actor_invalid'          => 'The configured absence-reply service user is missing, blocked or holds staff capabilities, so replies are not recorded. Point dzn_absence_reply_system_user_id at a user without staff capabilities.',
        'verified_reply_sender_required'              => 'The reply could not be tied to a Student. Check the Student phone and WhatsApp number, then record the absence from the Student portal.',
        'verified_reply_kind_invalid'                 => 'The message cannot be recorded as an absence claim. Record the absence from the Student portal instead.',
        'verified_reply_binding_mismatch'             => 'The sender phone belongs to a different Student than this class, so the reply was not recorded. Check the Student contact record before recording the absence.',
        'verified_reply_outcome_final'                => 'Attendance for this class is already settled, so the reply was not recorded. Review the case in Attendance review.',
        'verified_reply_window_closed'                => 'The attendance window for this class has closed, so the reply was not recorded. Review the case in Attendance review and record the evidence manually if it is still owed.',
        'verified_reply_late_evidence'                => 'The Term is closed, so the reply is late evidence and was not recorded. Review the case in Attendance review.',
        'canonical_lesson_integrity_conflict'         => 'The lesson record fails its integrity check. Review the class history; nothing was changed.',
        'commercial_offer_integrity_conflict'         => 'The commercial offer fails its integrity check. Review the offer before recording or refunding money.',
        'student_identity_unresolved'                 => 'The Student identity is not resolved. Resolve it before this action.',
        'intro_booking_unavailable'                   => 'The introductory booking is no longer available (cancelled, erased or superseded). Start a new request.',
        'continuation_slot_wall_clock_invalid'        => 'The continuation slot is not a valid local time in that timezone. Choose a different time.',
        'teacher_unavailable'                         => 'The Teacher is not available at that time. Choose a covered time, or record an availability override.',
        'teacher_not_available'                       => 'The Teacher is not available at that time. Choose another time.',
        'promotion_not_found'                         => 'That promotion code does not exist. Check the code and retry.',
        'promotion_offer_unavailable'                 => 'The promotion cannot apply to this offer. Review the offer and the promotion rules.',
        'promotion_already_applied'                   => 'This promotion is already applied to the offer. No second application was made.',
        'promotion_offer_superseded'                  => 'The offer this promotion belonged to was superseded. Apply the promotion to the current offer.',
        'manual_refund_evidence_required'             => 'Record the refund reference before saving the refund.',
        'manual_refund_obligation_sequence_invalid'   => 'Choose the obligation the refund belongs to.',
        'manual_refund_release_reason_invalid'        => 'Choose one of the listed release reasons. A release frees held refundable balance, so its reason must be a recorded code.',
        'manual_refund_evidence_already_accepted'     => 'A refund was already accepted for this reservation, so it was not released. The refund is now in review; resolve or dismiss it in refund review.',
        'manual_refund_evidence_review_failed'        => 'A refund was already accepted for this reservation and was not released, but its review case could not be opened. Retry the refund with the same reference to recover the review.',
        'post_intro_proposal_missing'                 => 'The continuation proposal is missing. Rebuild the continuation before this action.',
        'post_intro_provisional_acceptance_missing'   => 'The Student has not accepted provisionally yet. Wait for acceptance, or record the agreement.',
        'post_intro_preparation_missing'              => 'The continuation preparation is missing. Record the introductory stage first.',
        'continuation_course_conflict'                => 'The continuation names a different Course than the accepted proposal, arrangement or enrolment, so no offer or charge was made. Align the Course on the case, or start a new request for the correct Course.',
        'course_repair_audit_failed'                  => 'The Course repair could not be recorded in the audit trail, so no Course change was made. Retry, and escalate to platform support if it keeps failing.',
        'course_repair_forbidden'                     => 'Your role cannot repair a post-introduction Course. A platform administrator with the post-intro, arrangement and conversion capabilities must run this repair.',
        'course_repair_actor_required'                => 'The repair must be run by the signed-in administrator who is executing it. Sign in again and retry.',
        'course_repair_note_required'                 => 'Add a short note explaining why the Course is being repaired, then retry.',
        'course_repair_preparation_required'          => 'Choose the post-introduction preparation that needs its Course repaired.',
        'course_repair_idempotency_required'          => 'The repair request is missing its unique key. Reload the page and retry.',
        'course_repair_preparation_missing'           => 'That post-introduction preparation no longer exists. Reload the Academy ledger and choose the correct introduction.',
        'course_repair_state_conflict'                => 'The preparation is no longer waiting for payment, so its Course cannot be repaired. Check whether it was already converted or closed.',
        'course_repair_offer_exists'                  => 'A commercial offer already exists for this preparation, so its Course can no longer be repaired. Cancel or supersede the offer first.',
        'course_repair_standard_course_missing'       => 'The preparation does not name a standard continuation Course, so there is nothing to align it to.',
        'course_repair_family_missing'                => 'The preparation has no accepted proposal family, so there is no arrangement to repair. Start a new request instead.',
        'course_repair_arrangement_missing'           => 'The accepted arrangement for this preparation is missing. Start a new request for the correct Course.',
        'course_repair_enrolment_missing'             => 'No canonical enrolment is linked to the accepted arrangement, so there is nothing to repair. Convert the arrangement first.',
        'course_repair_lineage_conflict'              => 'The enrolment and the accepted arrangement name different Courses, so the lineage is inconsistent. Review the case before repairing it.',
        'course_repair_identity_conflict'             => 'The enrolment belongs to a different Student or Teacher than the preparation. Repair is refused; review the case manually.',
        'course_repair_term_exists'                   => 'This enrolment already has an active Term or lessons, so its Course cannot be changed. Archive or move the term first.',
        'course_repair_course_missing'                => 'The current or target Course record is missing. Refresh the catalogue and retry.',
        'course_repair_target_not_standard'           => 'The target Course is not an active standard Course, so the continuation cannot be aligned to it.',
        'course_repair_instrument_conflict'           => 'The current and target Courses are for different instruments, so this repair would change what the Student enrolled in. Start a new request instead.',
        'course_repair_concurrent_change'             => 'The arrangement or enrolment changed while the repair was running, so no change was made. Reload and retry.',
        'intro_no_show_reversal_request_missing'        => 'No booking request was selected. Open the Student request in the Enrolment workspace and retry.',
        'intro_no_show_reversal_request_unavailable'    => 'This request or its Student record is erased or unavailable, so its no-show cannot be reversed. Nothing was changed.',
        'intro_no_show_reversal_not_applicable'        => 'This request is not a closed no-show, so there is nothing to reverse. Reload the case and review its current state.',
        'intro_no_show_reversal_booking_missing'        => 'This request has no introductory booking to restore. Nothing was changed.',
        'intro_no_show_reversal_evidence_missing'       => 'The closure evidence for this no-show is missing, so the reversal cannot prove what to restore. Review the case history; nothing was changed.',
        'intro_no_show_reversal_not_a_no_show'          => 'The recorded closure is not a Student no-show, so it has its own corrective path. Review the case history; nothing was changed.',
        'intro_no_show_reversal_not_a_confirmed_closure' => 'This closure was reclassified from a different cancellation, so it is not a mistaken no-show. Record the outcome that actually happened, or start a new request.',
        'intro_no_show_reversal_previous_state_invalid' => 'The closure did not replace a confirmed booking, so there is no confirmed state to restore. Start a new introductory request for the Student.',
        'intro_no_show_reversal_outcome_missing'        => 'No introductory outcome is recorded for this request, so the no-show cannot be reversed. Record the outcome that actually happened.',
        'intro_no_show_reversal_outcome_mismatch'       => 'The recorded outcome belongs to a different booking, so it was not reversed. Review the case history; nothing was changed.',
        'intro_no_show_reversal_preparation_missing'    => 'The continuation preparation for this outcome is missing, so the reversal cannot resume it. Review the case history; nothing was changed.',
        'intro_no_show_reversal_outside_scope'          => 'The closure already produced a lesson, invitation or commercial relation, so it cannot be reversed automatically. Review the case with the owner.',
        'intro_no_show_reversal_note_required'          => 'Record why the no-show was a mistake (3 to 500 characters) before reversing it.',
        'intro_course_unresolved'                     => 'The introductory Course for this instrument is not configured. Fix the Catalogue and retry.',
        'duplicate_cutover_instant'                   => 'That cutover instant is already recorded. Choose a later instant.',
        'expected_case_version_required'              => 'Reload the case and retry; the version is required to record this decision.',
        'stale_case_version'                          => 'The case changed while you were deciding. Reload and review the current version.',
        'delivery_outcome_exists'                     => 'A delivery outcome is already recorded for this class. Use Correct or Dispute instead of recording again.',
        'schedule_required_for_delivery_outcome'      => 'Schedule the class before recording its delivery outcome.',
        'lesson_not_completed_for_reconciliation'     => 'Only a completed class can be reconciled. Record the outcome first.',
        'reconciliation_finding_open'                 => 'An unresolved reconciliation difference blocks this statement. Resolve it in Finance → Reconciliation, then issue again.',
        'completion_event_missing'                    => 'The completion event is missing, so this class cannot be reconciled. Review the class history.',
        'academy_obligation_cannot_be_removed'        => 'An academy obligation already exists for this class and cannot be removed here. Review it in Finance.',
        'canonical_delivery_integrity_conflict'       => 'The delivery record fails its integrity check. Review the class history; nothing was changed.',
        'teacher_timezone_invalid'                    => 'The Teacher timezone is not a valid IANA zone. Correct the Teacher profile first.',
        'instalment_due_date_policy_invalid'          => 'The instalment due-date policy value is not supported. Choose a supported policy.',
        'manual_payment_received_before_offer'        => 'That payment date is before the offer was issued. Check the receipt date.',
        'manual_payment_already_settled'              => 'That obligation is already settled. Review the payment instead of recording it again.',
        'manual_payment_amount_required'              => 'The obligation has no payable amount. Review the offer before recording a payment.',
        'intro_payment_refund_exceeds_amount'         => 'The recorded refunds for this introductory payment already cover the captured amount. Review the payment in Finance before recording another refund.',
        'statement_reversal_required'                 => 'This statement is paid. Reverse the payment before changing its recorded authority.',
        'statement_owner_mismatch'                    => 'The statement lines do not name the recorded Teacher, so its totals cannot be proved. Nothing was changed; review the statement record.',
    );

    /** The sentence for a refusal code, or null when this registry does not own it. */
    public static function sentence( string $code ): ?string {
        $code = trim( $code );
        return self::COPY[ $code ] ?? null;
    }
}
