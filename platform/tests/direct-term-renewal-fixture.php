<?php
/**
 * Build one synthetic Student/Teacher/standard Course plus a commercial product and regional
 * price for the direct (no-intro) Term renewal runtime.
 *
 * Synthetic local data only. It never contacts Stripe or Google.
 */
if (getenv('DZN_DIRECT_TERM_RUNTIME_TEST') !== 'fixture' || !defined('WP_CLI') || !WP_CLI || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
    fwrite(STDERR, "Direct-term fixture refused.\n"); exit(1);
}
use Delnavazan\Platform\Core\Application\{BookingRequestSubmissionService,CatalogueService,CommercialCatalogueService,StudentAcceptanceAuthorityService,StudentIdentityResolutionService,TeacherAcceptingStateService,TeacherAvailabilityService,TeacherService,TeachingEligibilityService};
global $wpdb; $p = $wpdb->prefix . 'dzn_'; $actor = get_current_user_id(); $at = gmdate('Y-m-d H:i:s'); $suffix = substr(hash('sha256', wp_generate_uuid4()), 0, 10);
function dzn_dt_fixture_assert(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function dzn_dt_fixture_key(string $label): string { return 'dzn-direct-term-fixture-' . $label . '-' . substr(hash('sha256', $label . wp_generate_uuid4()), 0, 36); }

$catalogue = new CatalogueService();
$instrument = $catalogue->instrument(array('slug' => 'direct-term-' . $suffix, 'name_fa' => 'آزمون', 'name_en' => 'Synthetic Direct Term', 'status' => 'active'));
$introCourse = $catalogue->course(array('instrument_id' => $instrument, 'name_fa' => 'آزمون', 'name_en' => 'Synthetic Direct Intro', 'course_type' => 'introductory', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));
$standardCourse = $catalogue->course(array('instrument_id' => $instrument, 'name_fa' => 'آزمون', 'name_en' => 'Synthetic Direct Standard', 'course_type' => 'standard', 'status' => 'active', 'default_duration_minutes' => 30, 'default_buffer_minutes' => 15));

$teacherId = (new TeacherService())->create(array('display_name' => 'Synthetic Direct Teacher', 'email' => 'direct-teacher-' . $suffix . '@direct-term.invalid'));
$wpdb->insert($p . 'teacher_onboarding_states', array('teacher_id' => $teacherId, 'state' => 'active', 'readiness_state' => 'ready', 'version' => 1, 'created_at' => $at, 'updated_at' => $at, 'created_by' => $actor, 'updated_by' => $actor));
(new TeachingEligibilityService())->setEligibility(array('teacher_id' => $teacherId, 'course_id' => $standardCourse, 'status' => 'active', 'reason_code' => 'synthetic_fixture'));
(new TeacherAcceptingStateService())->set(array('teacher_id' => $teacherId, 'state' => 'accepting', 'reason_code' => 'synthetic_fixture'));
(new TeacherAvailabilityService())->setProfile(array('teacher_id' => $teacherId, 'timezone' => 'UTC', 'status' => 'active', 'reason_code' => 'synthetic_fixture'));
// A recurring weekly rule (08:00-18:00 UTC every day) is required before the scheduler will place
// the first lesson; a bare profile has no dated coverage and would throw teacher_unavailable.
$weeklyRanges = array();
for ($w = 1; $w <= 7; $w++) {
    $weeklyRanges[] = array('weekday' => $w, 'start' => '08:00', 'end' => '18:00');
}
(new TeacherAvailabilityService())->replaceWeeklySchedule($teacherId, $instrument, $weeklyRanges);

// A Student is the only identity the direct flow needs. Create one through the public intake
// vehicle so it carries a real country (AU -> region AU), then attach a portal principal.
$submission = (new BookingRequestSubmissionService())->submitPublic(array(
    'requested_instrument_id' => $instrument,
    'selected_intro_course_id' => $introCourse,
    'full_name' => 'Synthetic Direct Student',
    'email' => 'direct-student-' . $suffix . '@direct-term.invalid',
    'mobile' => '+61400000000',
    'country' => 'AU',
    'city' => 'Brisbane',
    'timezone' => 'UTC',
    'communication_language' => 'en',
    'whatsapp_same_as_mobile' => true,
    'whatsapp_number' => '',
    'privacy_notice_accepted' => true,
    'privacy_notice_version' => '2026-09-05',
    'requested_times' => array(array('local_date' => gmdate('Y-m-d', time() + 14 * 86400), 'local_start_time' => '09:00', 'timezone' => 'UTC')),
), dzn_dt_fixture_key('request'));
$requestId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}booking_requests WHERE reference_code=%s", (string) $submission['request_reference']));
dzn_dt_fixture_assert($requestId > 0, 'booking request persistence');
(new StudentIdentityResolutionService())->createAndResolve($requestId, array('display_name' => 'Synthetic Direct Student'), 'synthetic_fixture', 'synthetic_fixture', $at, $actor);
$studentId = (int) $wpdb->get_var($wpdb->prepare("SELECT student_id FROM {$p}booking_requests WHERE id=%d", $requestId));
dzn_dt_fixture_assert($studentId > 0, 'identity resolution must bind the Student');
// createAndResolve() writes only display_name/status, so the contact country, synthetic email and
// locale are absent from the students row. Backfill them: the direct flow resolves region from
// studentCountry (AU price below) and needs a usable synthetic contact for the approved email leg.
$wpdb->query($wpdb->prepare("UPDATE {$p}students SET country_code='AU', email=%s, locale='en' WHERE id=%d", 'direct-student-' . $suffix . '@direct-term.invalid', $studentId));
$studentPrincipal = wp_insert_user(array(
    'user_login' => 'direct-student-' . $suffix,
    'user_pass' => wp_generate_password(32, true, true),
    'user_email' => 'direct-student-' . $suffix . '@principal.direct-term.invalid',
    'role' => 'dzn_student',
));
if (is_wp_error($studentPrincipal)) throw new RuntimeException('Synthetic Student principal creation failed');
$authority = new StudentAcceptanceAuthorityService();
$authority->classify($studentId, 'adult', 'self_attestation', 'authenticated_platform', $at, $actor);
$authority->establishPrincipal($studentId, (int) $studentPrincipal, 'synthetic_fixture', 'synthetic_fixture', $at, $actor);

// Commercial product + regional price for the standard course (AU, 12,000 minor).
$cc = new CommercialCatalogueService();
$productId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}commercial_products WHERE course_id=%d AND status='active' AND archived_at IS NULL ORDER BY id LIMIT 1", $standardCourse));
if ($productId < 1) {
    $product = $cc->createProduct(array('course_id' => $standardCourse, 'name_fa' => 'محصول آزمون', 'name_en' => 'Synthetic direct product', 'status' => 'active', 'evidence_channel' => 'staff_record', 'evidence_reference' => 'direct-term-product-' . $suffix, 'evidence_at' => $at), dzn_dt_fixture_key('product'));
    $productId = (int) $product['product_id'];
}
if (!$wpdb->get_row($wpdb->prepare("SELECT id FROM {$p}commercial_prices WHERE product_id=%d AND region_code='AU' AND active_slot=1 AND status='active' AND archived_at IS NULL LIMIT 1", $productId))) {
    $cc->setPrice(array('product_id' => $productId, 'region_code' => 'AU', 'amount_minor' => 12000, 'evidence_channel' => 'staff_record', 'evidence_reference' => 'direct-term-price-' . $suffix, 'evidence_at' => $at), dzn_dt_fixture_key('price'));
}

update_option('dzn_direct_term_fixture', array(
    'student_id' => $studentId,
    'student_principal' => (int) $studentPrincipal,
    'course_id' => $standardCourse,
    'intro_course_id' => $introCourse,
    'teacher_id' => $teacherId,
    'product_id' => $productId,
    'instrument_id' => $instrument,
    'actor' => $actor,
), false);
echo "Direct-term fixture prepared\n";
