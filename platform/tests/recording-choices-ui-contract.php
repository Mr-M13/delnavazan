<?php
/** Static contract for the disabled recording/research self-service UI. */
$root=dirname(__DIR__);
$read=static fn(string $path):string=>(string)file_get_contents($root.'/'.$path);
$controller=$read('src/Portals/RecordingDecisionController.php');
$readService=$read('src/Portals/RecordingDecisionUiReadService.php');
$plugin=$read('delnavazan-platform.php');
$migrator=$read('src/Core/Infrastructure/Migration/Migrator.php');
$authority=$read('src/Core/Application/RecordingDecisionAuthorityService.php');
$bridge=$read('../theme/inc/platform-bridge.php');
$student=$read('../theme/template-parts/portal/recording-choices.php');
$teacher=$read('../theme/template-parts/teacher-portal/recording-terms.php');
$info=$read('../theme/page-templates/recording-research-information.php');
$infoBody=$read('../theme/template-parts/recording/research-information.php');
$routes=$read('../theme/inc/routes.php');
$booking=$read('../theme/inc/booking.php');
$shell=$read('../theme/template-parts/portal/shell.php');
$postIntro=$read('../theme/template-parts/portal/post-intro.php');
$onboarding=$read('../theme/template-parts/teacher-portal/onboarding.php');
$account=$read('../theme/template-parts/teacher-portal/account.php');
$fail=array();
$need=static function(bool $ok,string $message)use(&$fail):void{if(!$ok)$fail[]=$message;};

$need(str_contains($plugin,'RecordingDecisionController::register()'),'the controller must be registered by the plugin');
$need(str_contains($controller,"STUDENT_ACTION='dzn_recording_student_choice'"),'the student action must be fixed');
$need(str_contains($controller,"TEACHER_ACTION='dzn_recording_teacher_terms'"),'the teacher action must be fixed');
$need(str_contains($controller,'check_admin_referer(self::STUDENT_ACTION)'),'student submissions must verify their nonce');
$need(str_contains($controller,'check_admin_referer(self::TEACHER_ACTION)'),'teacher submissions must verify their nonce');
$need(str_contains($controller,"current_user_can('dzn_accept_own_recording_terms')"),'teacher acceptance must require its own capability');
$need(str_contains($controller,'recordOwnStudentChoice('),'student choices must use the authority service');
$need(str_contains($controller,'acceptTeacherTerms('),'teacher terms must use the authority service');
$need(str_contains($controller,'requirePost()'),'both write endpoints must reject non-POST requests');
$need(str_contains($controller,'set_transient(')&&str_contains($readService,'get_transient('),'confirmation feedback must use a server-side status, not a spoofable query parameter');
$need(!str_contains($controller,"'recording_status'"),'the write endpoints must not accept or emit a client-supplied confirmation status');
foreach(array("_POST['student_id']","_POST['teacher_id']","_POST['guardian","_POST['subject","_POST['wordpress_user_id']")as$forbidden)$need(!str_contains($controller,$forbidden),'the controller must not accept browser-supplied identity '.$forbidden);
foreach(array('purpose','choice','notice_uid','language','idempotency_key','return_to')as$field)$need(str_contains($controller,$field),'the controller must read only the action field '.$field);

$need(str_contains($readService,'studentDecisionState()'),'the UI must read the Student authority state');
$need(str_contains($readService,'teacherConsentState()'),'the UI must read the Teacher authority state');
$need(str_contains($readService,'publishedNotice('),'the UI must cite a published notice version');
$need(str_contains($readService,"'default_recording_choice'=>null"),'enrolment must not preselect a recording choice');
$need(str_contains($readService,"'default_research_choice'=>null"),'research must not preselect a choice');
$need(str_contains($readService,"'information_url'"),'the UI must link the public information page');
$need(str_contains($readService,'wp_generate_uuid4()'),'each rendered action must carry a fresh idempotency key');

$need(str_contains($student,'ضبط کلاس، پژوهش و حریم خصوصی'),'the Account Settings section title is required');
$need(str_contains($student,'dzn_unified_student_consent'),'the unified student consent action is required');
$need(str_contains($student,'unified_agree'),'the unified checkbox name is required');
$need(str_contains($student,"\$policy_urls['privacy']")&&str_contains($student,"\$policy_urls['recording_ai']"),'student policy hyperlinks are required');
$need(!preg_match('/name="unified_agree"[^>]*checked/',$student),'recording consent must not be pre-checked');
$need(!preg_match('/name="research_opt_in"[^>]*checked/',$student),'separate research consent must not be pre-checked');
$need(str_contains($student,'ضبط کلاس اختیاری است'),'the consent-first recording notice must be stated');
$need(str_contains($student,'value="decline"'),'recording consent must expose an explicit decline/withdrawal control');
$need(str_contains($student,'research_opt_in'),'research consent must be a separate explicit opt-in');
$need(str_contains($student,'پس گرفتن رضایت'),'the withdraw-all control is required');
$need(str_contains($student,"'account' === \$context && \$consent_active"),'only Account Settings may show withdrawal');
$need(str_contains($student,"'guardian' === \$authority"),'the guardian authority path must be exposed only when the server resolves it');
$need(str_contains($student,'هیچ تصمیمی دربارهٔ ضبط ثبت نشده'),'unavailable accounts must show a neutral state');

$need(str_contains($teacher,'ثبت رضایت در دسترس نیست'),'teacher acceptance must show an explicit unavailable state');
$need(str_contains($teacher,'dzn_unified_teacher_consent'),'teacher unified consent must post to the protected endpoint');
$need(str_contains($teacher,'unified_agree'),'teacher unified checkbox is required');
$need(str_contains($teacher,'mandatory to work'),'teacher mandatory consent must be explained');
$need(str_contains($teacher,'Privacy Policy'),'teacher policy hyperlinks are required');
$need(str_contains($teacher,'decided_at'),'teacher acceptance must show the recorded date after acceptance');
$need(str_contains($onboarding,'recording-terms'),'teacher onboarding must render the terms step');
$need(str_contains($account,'recording-terms'),'teacher settings must show the accepted terms state');

$need(str_contains($shell,"'recording-choices'"),'Account Settings must render the student choices');
$need(!preg_match("/dzn_theme_portal_component\( 'post-intro'[^;]*recording/s",$shell),'the post-intro continuation must not repeat the consent already captured at booking');
$need(!str_contains($postIntro,"dzn_theme_portal_component( 'recording-choices'"),'the continuation card must leave withdrawal to Account Settings instead of re-rendering the notice');
$need(str_contains($bridge,'RecordingDecisionUiReadService'),'the theme must use the platform read projection');
$need(str_contains($bridge,"\$model['recording_choices'] = dzn_theme_platform_recording_choices( 'account' )"),'the Account Settings model must actually supply the choices');
$need(str_contains($bridge,"'recording_terms' => dzn_theme_platform_teacher_recording_terms( 'onboarding' )"),'the Teacher onboarding model must actually supply the terms');
$need(str_contains($bridge,"'recording_terms' => dzn_theme_platform_teacher_recording_terms( 'settings' )"),'Teacher Settings must supply the current terms state');
$need(str_contains($booking,'/recording-and-ai-policy/'),'online enrolment must link the Recording & AI policy');
$need(str_contains($booking,'data-booking-consent'),'online enrolment must show the unified one-line consent');
$need(str_contains($booking,'سیاست ضبط'),'online enrolment must hyperlink the recording policy in Persian');
$need(str_contains($booking,'هرگز منتشر نمی‌شوند'),'online enrolment must state that recordings are never published');
$need(!str_contains($booking,'Draft product copy'),'the public enrolment page must not expose internal draft copy');

$projectCopy=$read('../theme/template-parts/recording/project-copy.php');
foreach(array('Why this project?','An example: learning riz on setar','How will we proceed?','How could this research help?','Participation and care of information','explicit, verifiable Student or guardian consent')as$text)$need(str_contains($projectCopy,$text),'the Project must explain '.$text);
$need(str_contains($infoBody,"'fa'")&&str_contains($infoBody,"'en'"),'the information page must support both languages');
$nameForm=$read('../theme/template-parts/recording/name-suggestion.php');
$need(str_contains($nameForm,'name="action" value="dzn_research_name"'),'the name form must use only the independent suggestion action');
$need(!str_contains($infoBody.$nameForm,'dzn_unified_student_consent')&&!str_contains($infoBody.$nameForm,'dzn_unified_teacher_consent'),'the information page must not collect recording decisions');
$need(!str_contains($infoBody,'link pending approval'),'the Project must replace the old placeholder');
$need(str_contains($projectCopy,'specifies 25-year retention')&&str_contains($projectCopy,'does not extend retention or remove existing rights'),'the Project must distinguish current policy from proposed changes');
$need(str_contains($projectCopy,'does not itself opt you into research'),'enrolment must not imply research participation');
$need(str_contains($infoBody,'publishedNotice'),'the page must preserve the current notice readout');
$need(str_contains($info,"get_template_part( 'template-parts/recording/research-information' )"),'the Page Template must use the shared information body');
$need(str_contains($routes,"'recording-and-research'"),'the canonical information URL must resolve without manual page creation');
$need(str_contains($routes,'dzn_theme_render_recording_information_route'),'the virtual information route must render the shared body');

$need(str_contains($migrator,"'dzn_accept_own_recording_terms'"),'the Teacher self-service capability must be installed');
$need(str_contains($authority,'CAPTURE_ENABLED=false')&&str_contains($authority,'RESEARCH_EXPORT_ENABLED=false'),'capture and research export must remain disabled');
$need(!str_contains($controller,'ContractRecordingProvider')&&!str_contains($controller,'recording_provider'),'no recording provider may be added');
$unifiedService=$read('src/Core/Application/UnifiedConsentService.php');
$need(str_contains($authority, "'privacy'=>\$this->decisionState(\$privacy,ConsentPurposeRegistry::PRIVACY_TERMS)"),'Teacher and Student decision states must expose privacy acceptance');
$need(str_contains($readService, "!empty(\$state['privacy']['positive'])"),'Unified consent must require all purposes, including privacy');
$need(str_contains($readService, "\$privacy!==null"),'Teacher unified form needs a published privacy notice');
$need(str_contains($teacher, "if ( \$unified_accepted )"),'Teacher must not report unified completion based on terms alone');
$need(str_contains($unifiedService, "!empty(\$state['privacy']['positive'])"),'Student unified state must include privacy acceptance');
$need(str_contains($unifiedService,'function recordBundle(') && str_contains($unifiedService,'UnifiedConsentPartialFailure'), 'Bundled writes must report purpose-specific failures and preserve retry keys');
$need(str_contains($authority,"approval_state='approved'"),'Only approved published notices may support consent');
$need(str_contains($unifiedService,'bool $researchOptIn=false') && str_contains($teacher,'name="research_opt_in"'), 'Teacher research must require a separate unchecked opt-in');

$partial=$read('src/Core/Application/UnifiedConsentPartialFailure.php');
$need(str_contains($partial,'purposeOutcomes') && str_contains($partial,'failedPurpose'), 'Partial failure must expose per-purpose outcomes');
$recovery=$read('src/Core/Application/StudentAdultAttestationRecoveryService.php');
$need(str_contains($recovery,'activePrincipalForUserForUpdate') && str_contains($recovery,'current_acceptance_capacity_classification_id!==null') && str_contains($recovery,'recordAdultSelfAttestation'), 'Recovery must be authenticated, prospective and refuse overwriting classifications');
$need(str_contains($controller,'ADULT_RECOVERY_ACTION') && str_contains($controller,'studentGuardFor(self::ADULT_RECOVERY_ACTION)'), 'Recovery must require a separate nonce and authenticated Student');
$need(str_contains($student,'adult_attested') && str_contains($student,'capacity_recovery_available'), 'Existing Student must explicitly submit new adult attestation');


$need(!str_contains($readService,'wp_remote_')&&!str_contains($readService,'curl_'),'the UI read service must not transport media');
echo $fail?'Recording choices UI contract failed:\n- '.implode("\n- ",$fail)."\n":'Recording choices UI contract passed'."\n";
if($fail)exit(1);
