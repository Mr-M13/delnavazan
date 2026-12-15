<?php
/**
 * DelKook Setar pilot preset candidate:
 * «شور ـ دو، سل، دو، دو»
 *
 * PENDING TEACHER REVIEW — this file is intentionally NOT the active
 * setar-approved.php source. TunerCatalogue fails closed until the Setar
 * teacher verifies the physical string-to-peg mapping, illustration
 * perspective and learner copy, and an approved file is promoted to
 * platform/content/tuner/setar-approved.php.
 *
 * Targets use A4 = 440 Hz and are resolved by TuningMath::targetHz().
 */
if ( ! defined( 'ABSPATH' ) ) {
	http_response_code( 404 );
	exit;
}

return array(
	'schema_version' => 1,
	'status' => 'pending_teacher_review',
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
		'teacher_approved' => false,
		'copy_reviewed' => false,
		'illustration_reviewed' => false,
		'reviewed_by' => '',
		'reviewed_at' => '',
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
		'perspective_fa' => 'نمای روبه‌روی شماتیک از چهار سیم و چهار گوشی؛ زاویهٔ دید و ترتیب گوشی‌ها در انتظار تأیید استاد سه‌تار است.',
		'orientation' => 'fixed',
		'reviewed' => false,
		'string_count' => 4,
	),
	'copy' => array(
		'isolated_string' => 'سیم انتخاب‌شده را به‌تنهایی به صدا درآورید',
		'verify_string_peg' => 'سیم و گوشی مشخص‌شده را بررسی کنید',
		'teacher_reviewed' => false,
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
							'display_label' => 'سیم سفید',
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
							'display_label' => 'سیم زرد',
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
							'display_label' => 'سیم مشتاق',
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
							'display_label' => 'سیم بم',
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
