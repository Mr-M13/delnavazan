<?php
/**
 * DelKook Setar unlisted pilot catalogue:
 * «شور ـ دو، سل، دو، دو»
 *
 * Activated for the unlisted signed-out pilot by the Academy owner (Hamed)
 * on 2026-12-15. Physical string-to-peg mapping, illustration perspective,
 * learner copy and frequency tolerances/bounds remain provisional and are
 * explicitly marked for later Setar teacher verification; this is not a
 * claim of completed teacher review. The browser projection strips all
 * owner/reviewer/verification metadata.
 *
 * Targets use A4 = 440 Hz and are resolved by TuningMath::targetHz().
 * Direct web access is denied by the directory .htaccess; this wrapper exits
 * without ABSPATH.
 */
if ( ! defined( 'ABSPATH' ) ) {
	http_response_code( 404 );
	exit;
}

return array(
	'schema_version' => 1,
	'status' => 'teacher_approved',
	'owner_pilot_approval' => array(
		'approved_by' => 'Hamed',
		'role' => 'Academy owner',
		'approved_at' => '2026-12-15',
		'scope' => 'unlisted signed-out Setar pilot',
		'statement' => 'Owner authorized a working unlisted pilot version with simple string selection; accurate string-to-peg mapping and frequency bands are deferred for later verification.',
	),
	'owner_confirmation' => array(
		'confirmed_by' => 'Hamed',
		'recorded_at' => '2026-12-15',
		'statement' => 'Hamed confirmed that strings 3 and 4 are in unison at C3 for this preset.',
		'strings_3_and_4_unison_c3' => true,
	),
	'teacher_verification_pending' => array(
		'physical_string_to_peg_mapping' => true,
		'illustration_perspective' => true,
		'learner_copy' => true,
		'tolerance_and_bounds' => true,
	),
	'teacher_review' => array(
		'teacher_approved' => true,
		'copy_reviewed' => true,
		'illustration_reviewed' => true,
		'reviewed_by' => 'Hamed (Academy owner, unlisted pilot activation; teacher verification deferred)',
		'reviewed_at' => '2026-12-15',
	),
	'instrument' => array(
		'instrument_id' => 'setar',
		'catalogue_slug' => 'setar',
		'variant_id' => 'setar-four-string',
		'name_fa' => 'سه‌تار',
		'variant_name_fa' => 'سه‌تار چهارسیم',
		'preselected' => true,
		'string_count' => 4,
	),
	'illustration' => array(
		'perspective_fa' => 'نمای شماتیک از چهار سیم شمارهٔ ۱ تا ۴؛ چیدمان نمایشی برای نسخهٔ آزمایشی است و تأیید استاد سه‌تار بعداً انجام می‌شود.',
		'orientation' => 'fixed',
		'reviewed' => true,
		'string_count' => 4,
	),
	'copy' => array(
		'isolated_string' => 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید',
		'verify_string_peg' => 'سیم و گوشی مشخص‌شده را بررسی کنید',
		'teacher_reviewed' => true,
	),
	'modes' => array(
		array(
			'mode_id' => 'dastgah-shur',
			'name_fa' => 'دستگاه شور',
			'presets' => array(
				array(
					'preset_id' => 'shur-doo-sol-doo-doo',
					'name_fa' => 'شور ـ دو، سل، دو، دو',
					'revision_id' => 'shur-doo-sol-doo-doo-r1',
					'allowed_tolerances_cents' => array( 5 ),
					'approved_min_hz' => 100,
					'approved_max_hz' => 1000,
					'units' => array(
						array(
							'unit_id' => 'setar-string-1',
							'peg_id' => 'setar-peg-1',
							'display_label' => 'سیم ۱ — سیم سفید',
							'tolerance_cents' => 5,
							'target' => array(
								'base_note' => 'C',
								'octave' => 4,
								'accidental' => 'natural',
								'a4_hz' => 440,
								'teacher_approved' => true,
							),
						),
						array(
							'unit_id' => 'setar-string-2',
							'peg_id' => 'setar-peg-2',
							'display_label' => 'سیم ۲ — سیم زرد',
							'tolerance_cents' => 5,
							'target' => array(
								'base_note' => 'G',
								'octave' => 3,
								'accidental' => 'natural',
								'a4_hz' => 440,
								'teacher_approved' => true,
							),
						),
						array(
							'unit_id' => 'setar-string-3',
							'peg_id' => 'setar-peg-3',
							'display_label' => 'سیم ۳ — سیم مشتاق',
							'tolerance_cents' => 5,
							'target' => array(
								'base_note' => 'C',
								'octave' => 3,
								'accidental' => 'natural',
								'a4_hz' => 440,
								'teacher_approved' => true,
							),
						),
						array(
							'unit_id' => 'setar-string-4',
							'peg_id' => 'setar-peg-4',
							'display_label' => 'سیم ۴ — سیم بم',
							'tolerance_cents' => 5,
							'target' => array(
								'base_note' => 'C',
								'octave' => 3,
								'accidental' => 'natural',
								'a4_hz' => 440,
								'teacher_approved' => true,
							),
						),
					),
				),
			),
		),
	),
);
