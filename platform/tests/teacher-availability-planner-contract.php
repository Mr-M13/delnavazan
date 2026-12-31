<?php
$root = dirname(__DIR__);
$read = static function (string $path) use ($root): string {
	$source = file_get_contents($root . '/' . $path);
	if (false === $source) throw new RuntimeException('Unable to read ' . $path);
	return $source;
};
$assert = static function (bool $condition, string $message): void {
	if (!$condition) throw new RuntimeException($message);
};

$account = $read('../theme/template-parts/teacher-portal/account.php');
$planner = $read('../theme/template-parts/teacher-portal/availability-planner.php');
$script = $read('../theme/assets/js/availability-planner.js');
$style = $read('../theme/assets/css/availability-planner.css');
$service = $read('src/Core/Application/TeacherAvailabilityService.php');
$controller = $read('src/Portals/TeacherAvailabilitySelfServiceController.php');
$admin = $read('src/Admin/RecordAction/RecordActionRegistry.php');
$bridge = $read('../theme/inc/platform-bridge.php');

$assert(str_contains($account, "'availability-planner'"), 'The account screen must render the interactive availability planner.');
$assert(!str_contains($account, 'زمان‌های در دسترس برای تدریس'), 'The obsolete availability section heading must be removed.');
$assert(!str_contains($account, 'ظرفیت هفتگی'), 'The obsolete weekly-capacity section must be removed.');
$assert(!str_contains($account, 'روزهای تعطیل و تاریخ‌های استثنایی'), 'The day-off section must be removed from the account screen for now.');
$assert(!str_contains($account, 'دایره فقط یک نمای ساده'), 'The display-only circle copy must not return.');

$assert(!str_contains($planner, 'data-dzn-ap-dial'), 'The graphical clock diagram must be removed from the planner template.');
$assert(!str_contains($planner, 'onsubmit='), 'Copy/other destructive confirmations must be handled by the editor JS submit listener, not an inline handler that cannot protect unsaved state.');
$assert(str_contains($script, 'data-dzn-ap-copy-form') && str_contains($script, 'window.confirm'), 'The copy confirmation must be handled in the JS submit listener before clearing dirty state.');
$assert(str_contains($planner, 'data-dzn-ap-ranges'), 'The planner must render the independent range rows.');
$assert(str_contains($planner, 'data-dzn-ap-add'), 'The planner must expose the add availability period control.');
$assert(str_contains($planner, 'data-dzn-ap-save'), 'The planner must expose the save changes control.');
$assert(str_contains($planner, 'dzn_teacher_availability_schedule'), 'The planner must post to the bulk schedule route.');
$assert(str_contains($planner, 'dzn_teacher_availability_copy_all'), 'The planner must offer the copy-schedule-to-all-instruments action.');
$assert(str_contains($planner, 'dzn_teacher_availability_instrument_empty'), 'The planner must retain the explicit empty action.');
$assert(str_contains($planner, 'data-dzn-planner-data'), 'The planner must ship its instrument, golden and gap payload.');
$assert(str_contains($planner, 'novalidate'), 'The schedule form must use save-time validation messages instead of per-field browser popups.');
$assert(str_contains($planner, 'name="planner_ready"') && str_contains($controller, 'schedulePayload') && str_contains($controller, "(string)(\$post['planner_ready']??'')!=='1'"), 'A missing/uninitialised planner payload must never wipe the saved schedule.');

$assert(!str_contains($script, 'createElementNS') && !str_contains($script, 'pointerdown') && !str_contains($script, 'drawBlocks'), 'The planner script must not render a graphical clock dial or SVG interaction.');
$assert(!str_contains($script, "type = 'time'"), 'The planner must not use the browser clock/time picker control.');
$assert(str_contains($script, "input.type = 'text'"), 'Time fields must be directly editable text inputs.');
$assert(str_contains($script, "setAttribute('placeholder', 'HH:MM')"), 'Time fields must show the 24-hour HH:MM format.');
$assert(str_contains($script, "row('', '')"), 'A new availability period must start with empty time fields.');
$assert(str_contains($script, 'activeSchedule().push(entry)'), 'Adding a period must append an independent row without modifying existing rows.');
$assert(str_contains($script, 'buildRanges(true)'), 'Range validation must run when saving the form.');
$assert(str_contains($script, 'aria-invalid'), 'Invalid fields must be marked without clearing entered values.');
$assert(str_contains($script, 'data-row-id'), 'Rows must carry stable identifiers for independent add/edit/remove operations.');
$assert(str_contains($script, 'copyInstrumentField'), 'The copy-to-all action must follow the selected instrument tab.');
$assert(str_contains($script, 'rangesField.value = JSON.stringify(result.ranges)'), 'The planner must serialize multiple independent ranges per instrument on save.');

$assert(str_contains($style, '.dzn-ap__range') && str_contains($style, '.dzn-ap__time'), 'The compact stylesheet must style independent range rows and HH:MM inputs.');
$assert(str_contains($style, '.dzn-ap__unsaved[hidden]') && str_contains($style, 'display: none;'), 'The unsaved indicator must respect the hidden attribute and not override it with display:inline-flex.');
$assert(str_contains($style, '@media (max-width: 40rem)'), 'The compact editor must provide a mobile layout.');
$assert(!str_contains($style, '.dzn-ap__dial') && !str_contains($style, 'dzn-ap__svg') && !str_contains($style, '.dzn-ap__band'), 'The stylesheet must not retain graphical clock dial styles.');

$assert(str_contains($service, 'replaceOwnWeeklySchedule'), 'The canonical service must expose the atomic weekly-schedule replacement.');
$assert(str_contains($service, 'copyOwnScheduleToAllInstruments'), 'The canonical service must expose the copy-to-all-instruments operation.');
$assert(str_contains($service, 'retireOwnInstrumentRules'), 'The schedule replacement must retire only the selected instrument.');
$assert(str_contains($service, 'saveInstrumentState'), 'The schedule replacement must persist the explicit/empty instrument state.');
$assert(str_contains($service, 'activeRulesForUpdate') && str_contains($service, '$keepRuleIds'), 'The schedule replacement must keep exact unchanged active rule rows untouched to preserve state such as requestable.');
$assert(str_contains($script, "state: entry.state === 'requestable' ? 'requestable' : 'preferred'"), 'The editor must round-trip an untouched requestable period state on save.');

// Administrator parity. The workspace used to add one window per submit, so a
// whole week cost one page reload per window per instrument. The batch editor is
// only trustworthy while the administrative write stays atomic and scoped.
$adminBatch = $read('src/Admin/Controller/TeacherAvailabilityBatchController.php');
$workspaceView = $read('src/Admin/View/TeacherWorkspaceView.php');
$assert(str_contains($service, 'public function replaceWeeklySchedule('), 'Administrators must replace one instrument week in one atomic write.');
$assert(str_contains($service, 'public function copyScheduleToAllInstruments('), 'Administrators must copy one instrument schedule to every eligible instrument.');
$assert(str_contains($service, 'teacher_admin_schedule_replaced'), 'The administrator replacement must record its own retirement reason.');
$assert(str_contains($service, "in_array(\$ruleState, array('preferred', 'requestable'), true)"), 'A weekly window may only be preferred or requestable; blocked time is a dated exception.');
$assert(str_contains($adminBatch, 'dzn_teacher_availability_batch'), 'The administrator editor must post to one guarded route.');
$assert(str_contains($adminBatch, "current_user_can('dzn_manage_teacher_availability')"), 'The batch route must require the teacher-availability capability.');
$assert(str_contains($adminBatch, 'check_admin_referer'), 'The batch route must verify its nonce.');
$assert(str_contains($adminBatch, '#teacher-availability'), 'A batch save must return to the availability section instead of the top of the page.');
$assert(str_contains($workspaceView, 'data-dzn-availability-form'), 'The workspace must render the whole-week availability form.');
$assert(str_contains($workspaceView, 'windows['), 'The whole-week form must post every window in one request.');
$assert(str_contains($workspaceView, 'data-dzn-availability-fill'), 'The form must offer repeating one day across every day.');
$assert(str_contains($workspaceView, 'name="all_instruments"'), 'The form must offer applying the same hours to every instrument the Teacher teaches.');
$assert(str_contains($workspaceView, "data-dzn-availability-row"), 'The editor must render window rows it can add to and remove from before the single submit.');
$assert(!str_contains($workspaceView, 'RecordActionRenderer::renderSelected($record->id'), 'The workspace must not fall back to per-field submits.');
$assert(str_contains($controller, 'dzn_teacher_availability_schedule'), 'The self-service controller must register the bulk schedule route.');
$assert(str_contains($controller, 'dzn_teacher_availability_copy_all'), 'The self-service controller must register the copy-to-all route.');
$assert(str_contains($bridge, 'dzn_theme_platform_teacher_availability_planner'), 'The portal model must build the planner payload.');
$assert(str_contains($bridge, 'editorRanges'), 'The portal model must load independent saved periods without merging adjacent rows.');
$assert(str_contains($bridge, 'dzn_theme_platform_teacher_coverage_clock'), 'The planner must reuse the canonical teacher coverage clock data.');
$assert(str_contains($bridge, 'dzn_theme_platform_teacher_booked_bands') && str_contains($bridge, "'booked_bands'"), 'The planner must expose the Teacher-local existing-class bands.');
$assert(str_contains($bridge, 'dzn_theme_platform_teacher_golden_windows'), 'Golden Hour bands must come from the configured effective-dated policy.');

$assert(str_contains($service, 'TeacherAvailabilityPlanner::localTime'), 'Availability input must accept HH:MM and HHMM as well as HH:MM:SS.');
$assert(str_contains($service, '$this->endTime('), 'Rule and exception end times must accept 24:00 and 2400 as end of day.');
$assert(!str_contains($script, 'span === 720'), 'The removed dial must not keep midnight click-selection logic.');
$assert(str_contains($admin, "self::selectField('instrument_id'"), 'The admin rule form must scope the window to an instrument.');
$assert(str_contains($admin, 'Use 24:00 for the end of the day.'), 'The admin rule form must document the end-of-day input.');
$assert(str_contains($controller, 'availabilityError'), 'Self-service failures must surface an actionable sentence.');
$assert(str_contains($service, 'teacher_self_service_profile'), 'A missing availability profile must be bootstrapped from the Teacher timezone.');
$assert(str_contains($service, 'activeRulesForUpdate($teacher, null)') && str_contains($service, 'inheritedByKey') && str_contains($service, '$state = (string) $inheritedRule->state'), 'Materialising an unconfigured instrument must resolve inherited requestable state under the transaction lock.');
$assert(!str_contains($bridge, '$configured = false; $rules = array();'), 'An availability read failure must not be projected as an empty editable schedule.');
$assert(str_contains($bridge, 'برنامهٔ هفتگی در این لحظه خوانده نشد') && str_contains($bridge, "'available' => false"), 'An availability read failure must return the unavailable planner state.');
$availablePos = strpos($planner, "if ( empty( \$planner['available'] ) )");
$instrumentsPos = strpos($planner, "if ( empty( \$instruments ) )");
$assert($availablePos !== false && $instrumentsPos !== false && $availablePos < $instrumentsPos, 'The unavailable planner state must be rendered before the no-instruments empty state, so a failed read never renders an editor.');

echo "teacher-availability-planner-contract: OK\n";
