<?php
/**
 * Student-facing reschedule decision outcomes.
 *
 * Kept in a small WordPress-light include so the Student shell and isolated presentation tests
 * use the same controlled vocabulary without loading the full portal adapter.
 *
 * @package DelnavazanTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exact Student-facing outcomes for a reschedule decision redirect.
 *
 * The controller carries a controlled snake_case outcome key, never free text. Keeping the mapping
 * here means an old or hand-edited link can never inject copy into the portal and every refusal
 * states what happened and what the Student should do next.
 *
 * @return array<string, array{0: string, 1: string}> Code => [tone, message].
 */
function dzn_theme_student_reschedule_status_messages() {
	return array(
		'reschedule_accepted' => array( 'success', 'زمان جدید کلاس پذیرفته شد و زمان آن قطعی شد.' ),
		'replacement_accepted' => array( 'success', 'جلسهٔ جبرانی پذیرفته شد و زمان آن قطعی شد.' ),
		'reschedule_rejected' => array( 'success', 'پیشنهاد تغییر زمان رد شد.' ),
		'replacement_rejected' => array( 'success', 'پیشنهاد جلسهٔ جبرانی رد شد.' ),
		'reschedule_proposal_not_found' => array( 'error', 'پیشنهاد تغییر زمان در دسترس نیست؛ صفحه را تازه کنید.' ),
		'portal_object_not_owned' => array( 'error', 'پیشنهاد تغییر زمان در دسترس نیست؛ صفحه را تازه کنید.' ),
		'reschedule_proposal_already_decided' => array( 'error', 'این پیشنهاد دیگر قابل پاسخ نیست؛ ممکن است مدرس زمان تازه‌ای پیشنهاد داده باشد. صفحه را تازه کنید.' ),
		'reschedule_proposal_in_progress' => array( 'error', 'این پیشنهاد دیگر قابل پاسخ نیست؛ صفحه را تازه کنید.' ),
		'reschedule_proposal_expired' => array( 'error', 'مهلت پاسخ به این پیشنهاد به پایان رسیده است؛ از مدرس زمان تازه بخواهید.' ),
		'student_slot_conflict' => array( 'error', 'زمان پیشنهادی با کلاس دیگری از شما تداخل دارد؛ از مدرس زمان تازه بخواهید.' ),
		'teacher_slot_conflict' => array( 'error', 'زمان پیشنهادی با کلاس دیگری از مدرس تداخل دارد؛ از مدرس زمان تازه بخواهید.' ),
		'stale_schedule_version' => array( 'error', 'زمان کلاس هم‌زمان تغییر کرده است؛ صفحه را تازه کنید و از مدرس زمان تازه بخواهید.' ),
		'teacher_unavailable' => array( 'error', 'این زمان خارج از زمان‌های در دسترس مدرس است؛ از مدرس زمان تازه بخواهید.' ),
		'lesson_not_schedulable' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'delivery_outcome_exists' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'enrolment_not_schedulable' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'term_not_current' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'schedule_start_not_future' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'reschedule_start_not_future' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'replacement_attendance_unresolved' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_entitlement_exhausted' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_already_issued' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_already_confirmed' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_not_owed_delivered' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_academy_owed' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'attendance_outcome_disputed' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'attendance_outcome_final' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_origin_not_eligible' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_origin_already_claimed' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_allocation_exhausted' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'replacement_commit_result_invalid' => array( 'error', 'این پیشنهاد جلسهٔ جبرانی دیگر معتبر نیست؛ از مدرس یا پشتیبانی بخواهید وضعیت جلسه را بررسی کند.' ),
		'protected_interval_mismatch' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'protected_interval_missing' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'protected_interval_teacher_mismatch' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'commercial_capacity_integrity_conflict' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'canonical_lesson_integrity_conflict' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'canonical_schedule_integrity_conflict' => array( 'error', 'پاسخ شما ثبت نشد؛ این زمان در حال حاضر قابل ثبت نیست. از مدرس یا پشتیبانی بخواهید وضعیت کلاس را بررسی کند.' ),
		'direct_term_checkout_open' => array( 'error', 'پاسخ شما ثبت نشد؛ وضعیت پرداخت این ترم در حال نهایی‌شدن است. کمی بعد دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.' ),
		'schedule_unchanged' => array( 'error', 'این زمان با زمان فعلی کلاس یکسان است؛ زمان دیگری را انتخاب کنید.' ),
		'stale_teacher_assignment' => array( 'error', 'دسترسی مدرس این کلاس تغییر کرده است؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'canonical_lesson_required' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'canonical_enrolment_required' => array( 'error', 'این جلسه دیگر قابل تغییر زمان نیست؛ از مدرس یا پشتیبانی زمان تازه بخواهید.' ),
		'teacher_not_available' => array( 'error', 'دسترسی مدرس این کلاس در حال حاضر فعال نیست؛ از پشتیبانی زمان تازه بخواهید.' ),
		'reschedule_system_actor_unconfigured' => array( 'error', 'پاسخ شما ثبت نشد. لطفاً دوباره تلاش کنید؛ اگر تکرار شد با پشتیبانی تماس بگیرید.' ),
		'reschedule_system_actor_invalid' => array( 'error', 'پاسخ شما ثبت نشد. لطفاً دوباره تلاش کنید؛ اگر تکرار شد با پشتیبانی تماس بگیرید.' ),
		'replacement_system_actor_unconfigured' => array( 'error', 'پاسخ شما ثبت نشد. لطفاً دوباره تلاش کنید؛ اگر تکرار شد با پشتیبانی تماس بگیرید.' ),
		'replacement_system_actor_invalid' => array( 'error', 'پاسخ شما ثبت نشد. لطفاً دوباره تلاش کنید؛ اگر تکرار شد با پشتیبانی تماس بگیرید.' ),
	);
}

/**
 * Resolve the visible outcome of the last Student reschedule decision.
 *
 * @return array{tone: string, message: string}|null Null when the URL carries no reschedule result.
 */
function dzn_theme_student_reschedule_status() {
	$status = isset( $_GET['reschedule_status'] ) && is_string( $_GET['reschedule_status'] )
		? sanitize_key( wp_unslash( $_GET['reschedule_status'] ) )
		: '';
	if ( ! in_array( $status, array( 'ok', 'failed' ), true ) ) {
		return null;
	}
	$code = isset( $_GET['reschedule_code'] ) && is_string( $_GET['reschedule_code'] )
		? sanitize_key( wp_unslash( $_GET['reschedule_code'] ) )
		: '';
	$messages = dzn_theme_student_reschedule_status_messages();
	$expected_tone = 'ok' === $status ? 'success' : 'error';
	if ( isset( $messages[ $code ] ) && (string) $messages[ $code ][0] === $expected_tone ) {
		return array( 'tone' => (string) $messages[ $code ][0], 'message' => (string) $messages[ $code ][1] );
	}
	if ( 'ok' === $status ) {
		return array( 'tone' => 'success', 'message' => 'پاسخ شما به پیشنهاد تغییر زمان ثبت شد.' );
	}
	return array( 'tone' => 'error', 'message' => 'پاسخ شما ثبت نشد یا این پیشنهاد دیگر معتبر نیست. صفحه را تازه کنید.' );
}
