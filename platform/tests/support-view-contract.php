<?php
/**
 * Support View source contract.
 *
 * A Support View is a real, short-lived WordPress session for one Student or
 * Teacher, entered only by the claimed owner account. Because the session is
 * real, the read-only guarantee is a server-side request guard: every
 * state-changing request, wp-admin page and non-portal path is refused, Exit
 * restores the operator, and the person's own session is never touched. This
 * contract proves that shape from the source that ships.
 */
$root = dirname( __DIR__ );
$read = static fn( string $path ): string => (string) file_get_contents( $root . '/' . $path );

$session = $read( 'src/Portals/SupportViewSessionService.php' );
$resolver = $read( 'src/Portals/SupportViewPrincipalResolver.php' );
$guard = $read( 'src/Portals/PortalPrincipalResolver.php' );
$readService = $read( 'src/Portals/PortalAuthenticatedReadService.php' );
$controller = $read( 'src/Admin/Controller/SupportViewController.php' );
$permissions = $read( 'src/Core/Application/PermissionRegistry.php' );
$studentScreen = $read( 'src/Admin/Controller/StudentWorkspaceController.php' );
$teacherScreen = $read( 'src/Admin/View/TeacherWorkspaceView.php' );
$directory = $read( 'src/Admin/View/PeopleDirectoryView.php' );
$refusals = $read( 'src/Admin/OperatorRefusalCopy.php' );
$themeSession = $read( '../theme/inc/support-view.php' );
$bridge = $read( '../theme/inc/platform-bridge.php' );
$portalModel = $read( '../theme/inc/portal.php' );
$routes = $read( '../theme/inc/routes.php' );
$studentShell = $read( '../theme/template-parts/portal/shell.php' );
$teacherShell = $read( '../theme/template-parts/teacher-portal/shell.php' );
$teacherDoc = $read( 'docs/TEACHERS-ADMINISTRATION-WORKSPACE.md' );
$principalDoc = $read( 'docs/PHASE-2A-2W-PORTAL-FACING-SERVICES-PRINCIPAL-AUTHORIZATION-CONTRACT.md' );
$registryDoc = $read( 'docs/PORTAL-AUTHORIZATION-REGISTRY.md' );

$fail = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) throw new RuntimeException( $message );
};

/* One short-lived, server-side session owned by the administrator and nothing else. */
$fail( str_contains( $session, 'TTL_SECONDS = 1800' ), 'A Support View must expire after 30 minutes' );
$fail( str_contains( $session, 'CAPABILITY = \'manage_options\'' ), 'A Support View must be reserved to WordPress administrators' );
$fail( str_contains( $session, 'set_transient(' ) && str_contains( $session, 'delete_transient(' ), 'The session must live in a server-side transient and be deletable' );
$fail( ! str_contains( $session, 'CREATE TABLE' ) && ! str_contains( $session, 'dbDelta' ), 'A Support View must not add a table' );
$fail( str_contains( $session, 'dzn_platform_audit_events' ), 'The session must record durable audit evidence' );
$fail( str_contains( $session, 'wp_set_auth_cookie' ) && str_contains( $session, 'wp_destroy_current_session' ), 'A Support View must sign in as the person and Exit must destroy only that session' );
$fail( str_contains( $session, "OWNER_OPTION = 'dzn_support_view_owner_user_id'" ) && str_contains( $session, 'public static function canStart()' ), 'Only the claimed owner account may open the view' );
$fail( str_contains( $session, 'support_view_not_owner' ), 'A non-owner administrator must be refused' );
foreach ( array( '$wpdb->update', '$wpdb->delete', '$wpdb->replace' ) as $write ) {
	$fail( ! str_contains( $session, $write ), 'The Support View session must never mutate canonical rows: ' . $write );
}
$fail( str_contains( $session, 'support_view.expired' ) && str_contains( $session, 'support_view.blocked' ), 'An expired view and every refused write must be audited' );
$fail( str_contains( $session, "MODE_FULL = 'full'" ) && str_contains( $session, "'mode' => self::MODE_READ_ONLY" ), 'A Support View must start read-only' );
$fail( str_contains( $session, 'support_view.full_access' ) && str_contains( $session, 'support_view.write' ), 'Lifting read-only and every write it allows must be audited' );
$fail( str_contains( $session, 'support_view.screen' ), 'Each portal screen opened must be audited' );
$fail( str_contains( $session, "hash_equals((string) (\$context['token'] ?? ''), \$cookie['token'])" ), 'A cookie that does not match the server-side token must be rejected' );
$fail( str_contains( $session, "hash_hmac('sha256', 'support-view|'" ), 'The switch cookie must be signed' );
$fail( str_contains( $session, 'WP_Session_Tokens' ) && str_contains( $session, 'wp_get_session_token' ), 'The switch must bind to server-side WordPress session tokens' );
$fail( str_contains( $session, 'actor_session_token' ) && str_contains( $session, 'sessionTokenValid' ) && str_contains( $session, 'canRestoreActor' ), 'Operator restoration must require verified server-side session evidence, capability and owner gate' );
$fail( str_contains( $session, 'target_session_hash' ) && str_contains( $session, 'TARGET_PREFIX' ) && str_contains( $session, 'hasTargetSessionMarker' ), 'The target session token must be tracked and bound to the server-side view record' );
$fail( str_contains( $session, "'expired' => \$expires <= time()" ) && str_contains( $session, "!empty(\$cookie['expired'])" ), 'The signed switch cookie expiry must be enforced against server time' );
$fail( str_contains( $session, 'wp_clear_auth_cookie' ) && str_contains( $session, 'destroySupportSession' ), 'Expired or missing context must destroy the target session and clear auth cookies' );
$fail( str_contains( $session, 'private static function targetSessionBound(' ) && substr_count( $session, 'self::targetSessionBound(' ) >= 3, 'Every operator restoration path must require the bound target session token' );
$fail( str_contains( $session, "'target_session_token' => \$targetToken" ) && str_contains( $session, 'private static function publicContext(' ) && str_contains( $session, "unset(\$context['actor_session_token'])" ), 'Raw session tokens must stay server-side and never be exposed in public context' );
$fail( ! str_contains( $session, 'else wp_set_auth_cookie(' ) && ! str_contains( $session, '$current !== $actorId' ), 'The switch must never mint an unaligned token or treat an arbitrary non-actor session as the target' );
$fail( str_contains( $session, 'auditCookieOnlyExpiry(' ) && str_contains( $session, "cookie_only" ), 'Cookie-only expiry cleanup must still be audited' );
$fail( str_contains( $session, 'DURABLE_TARGET_PREFIX' ) && str_contains( $session, 'storeDurableTargetMarker' ) && str_contains( $session, 'durableTargetMarker' ) && str_contains( $session, 'forgetDurableTargetMarker' ), 'The target session binding must be persisted durably and cleaned with the view' );
$fail( str_contains( $session, '$durableStored = self::storeDurableTargetMarker' ) && str_contains( $session, 'if (!$contextStored || !$markerStored || !$durableStored)' ), 'Start must verify context, target marker and durable binding persistence and fail closed' );
$fail( str_contains( $session, 'public static function recordWrite(string $attempt): bool' ) && str_contains( $session, '$audited = self::audit(' ) && str_contains( $session, "if (\$mode === self::MODE_FULL && !\$audited)" ), 'Full-access writes and elevation must fail closed when audit persistence fails, while safe demotion remains possible' );
$fail( str_contains( $session, 'Pre-deploy legacy view' ) && str_contains( $session, '$legacyTargetId' ) && str_contains( $session, '$currentUserId === $legacyTargetId' ), 'A pre-deploy markerless legacy context must clean up only its exact target user session' );
$fail( str_contains( $teacherDoc, 'Deployment note:' ) && str_contains( $teacherDoc, 'close any active Support View before deploying' ), 'The deployment containment requirement for pre-deploy Support View tokens must be documented' );

/* The read-only boundary is a real session plus a request guard, not a resolver hack. */
$fail( ! str_contains( $guard, 'portal_support_view_active' ) && ! str_contains( $guard, 'SupportViewSessionService' ), 'The ordinary resolver must no longer carry a support-view refusal: the session is real' );
$requestGuard = $read( 'src/Portals/SupportViewRequestGuard.php' );
$fail( str_contains( $requestGuard, 'class SupportViewRequestGuard' ), 'The read-only boundary must be its own request guard' );
$fail( str_contains( $requestGuard, "add_action('init', array(__CLASS__, 'enforce'), 0)" ), 'The guard must run before routing' );
$fail( str_contains( $requestGuard, "\$safeMethods = array('GET', 'HEAD', 'OPTIONS')" ) && str_contains( $requestGuard, '!in_array($actualMethod, $safeMethods, true)' ) && str_contains( $requestGuard, '!in_array($method, $safeMethods, true)' ) && str_contains( $requestGuard, 'SupportViewSessionService::recordBlocked(' ), 'Every state-changing request must be refused and audited; actual and effective methods both gate it' );
$fail( str_contains( $requestGuard, "str_starts_with(\$path, '/wp-admin')" ) && str_contains( $requestGuard, 'SupportViewSessionService::recover()' ), 'The guard must keep the operator out of wp-admin and restore them when the view is gone' );
$fail( str_contains( $requestGuard, 'SupportViewSessionService::hasTargetSessionMarker()' ) && str_contains( $requestGuard, 'self::toLogin()' ), 'The guard must contain a stale target session without a switch cookie and require reauthentication' );
$fail( str_contains( $requestGuard, 'SupportViewController::START' ) && str_contains( $requestGuard, 'SupportViewController::END' ), 'The view\'s own start and end commands must always reach their handlers, so a replayed start cannot dead-end' );
$fail( str_contains( $requestGuard, "\$_POST['action']" ) && ! str_contains( $requestGuard, "\$_REQUEST['action']" ) && str_contains( $requestGuard, "\$actualMethod === 'POST' && self::isAdminPostPath(\$path)" ), 'Support View command exemption must be scoped to POST admin-post.php handler requests only' );
$fail( str_contains( $requestGuard, 'SupportViewController::exitForm(' ), 'A refusal page must offer a way back to the portal and an Exit command' );
$fail( str_contains( $requestGuard, 'SupportViewController::MODE' ) && str_contains( $requestGuard, 'SupportViewSessionService::recordWrite(' ), 'Full access must be an explicit, audited mode and its own command must reach its handler' );
$fail( str_contains( $requestGuard, 'isAdminPostPath(' ), 'Full access must keep the portal\'s admin-post forms reachable' );
$fail( str_contains( $requestGuard, "if (!SupportViewSessionService::recordWrite(" ), 'Full-access writes must be refused when the required pre-write audit cannot be persisted' );

/* The support resolver reads the target, never the operator. */
$fail( str_contains( $resolver, 'extends PortalPrincipalResolver' ), 'The support resolver must reuse the principal contract' );
$fail( str_contains( $resolver, 'return $this->wordpressUserId;' ), 'The support resolver must report the target user id' );
$fail( str_contains( $resolver, "'kind' => \$this->kind" ) && str_contains( $resolver, "'id' => \$this->principalId" ), 'The support resolver must return the target principal' );
$fail( ! str_contains( $resolver, 'current_user_can' ), 'The support resolver must not re-check the operator capability' );

/* The authenticated read service must accept the resolver instead of hard-wiring the operator. */
$fail( str_contains( $readService, '__construct(?PortalPrincipalResolver $principals = null)' ), 'The read service must accept an injected principal resolver' );
$fail( substr_count( $readService, '$this->principals->resolve(' ) === 2, 'Both portal reads must use the injected resolver' );
$fail( str_contains( $readService, '$this->principals->wordpressUserId()' ), 'The read service must derive the user id from the resolver' );

/* The owner ports re-prove ownership against the acting WP user, so a support
   read must present the target's WP user id — otherwise the administrator\'s
   unlinked user id fails the very ownership proof the student passes. */
$policy = $read( 'src/Portals/PortalOwnerPorts.php' );
$fail( str_contains( $policy, '?PortalPrincipalResolver $principals=null' ), 'PortalAccessPolicy::assertObject must accept the read resolver' );
$fail( str_contains( $policy, '$subjectUserId=$principals!==null?$principals->wordpressUserId():' ), 'The access-policy subject must use the resolver user id' );
$fail( str_contains( $policy, "user_can(\$subjectUserId,'dzn_view_own_portal_schedule')" ), 'The Teacher schedule check must use the subject user id' );
$fail( preg_match_all( '/assertObject\\([^;]*?\\$this->principals/s', $readService ) === 3, 'Every access-policy proof in the read service must carry the support resolver' );

/* Start and exit are administrator-only, nonce-protected POST commands. */
$fail( str_contains( $controller, "START = 'dzn_support_view_start'" ) && str_contains( $controller, "END = 'dzn_support_view_end'" ), 'Both support commands must be named' );
$fail( str_contains( $controller, 'admin_post_' ), 'Both commands must be registered as admin-post actions' );
$fail( str_contains( $controller, 'check_admin_referer(' ), 'Both commands must verify a nonce' );
$fail( str_contains( $controller, 'wp_nonce_field(' ) || str_contains( $controller, 'wp_nonce_url(' ), 'The entry button must carry a nonce' );
$fail( str_contains( $controller, 'SupportViewSessionService::canStart()' ), 'The controller must gate on the owner and administrator check' );
$fail( str_contains( $controller, '$active = SupportViewSessionService::context();' ), 'A start that arrives while a view is open must return to that portal instead of being refused' );
$fail( str_contains( $controller, 'SupportViewSessionService::recover()' ) && str_contains( $controller, 'SupportViewSessionService::hasTargetSessionMarker()' ), 'Ending or starting without a live context must recover with server-side evidence or destroy the target session' );
$fail( str_contains( $controller, "MODE = 'dzn_support_view_mode'" ) && str_contains( $controller, 'public static function handleMode()' ), 'The owner must be able to lift and restore read-only from inside the view' );
$fail( str_contains( $controller, 'public static function modeForm(' ) && str_contains( $controller, 'SupportViewSessionService::setMode(' ), 'The banner must render the mode command and apply it' );
$fail( str_contains( $controller, 'user_can($actor, SupportViewSessionService::CAPABILITY)' ), 'The mode command must prove the capability on the operator, not on the person the browser is signed in as' );
$fail( str_contains( $controller, 'wp_validate_redirect(' ), 'The exit destination must be validated' );
$fail( ! str_contains( $controller, 'wp_set_current_user' ), 'The controller must never swap the WordPress identity' );

/* The permission catalogue declares it as a sensitive administrator-only read. */
$fail( str_contains( $permissions, "'support' => self::area('Portal support view'" ), 'The support permission area must exist' );
$fail( str_contains( $permissions, "'View a portal as a person'" ), 'The support read action must be named' );
$fail( str_contains( $permissions, "array('manage_options'), true" ), 'The support action must be administrator-only and sensitive' );

/* The button exists at the top of the Student and Teacher records and in the CRM row. */
$fail( str_contains( $studentScreen, "SupportViewController::button('student'" ), 'The Student record must offer a Support view button' );
$fail( str_contains( $studentScreen, "SupportViewController::button('student', (int) \$student->id" ), 'The Student list row must offer a Support view button beside Manage' );
$fail( str_contains( $controller, 'formtarget="_blank"' ), 'The Support view must open in a new window' );
$fail( str_contains( $teacherScreen, 'SupportViewController::button(' ) && str_contains( $teacherScreen, "'teacher'" ), 'The Teacher record must offer a Support view button' );
$fail( str_contains( $directory, 'SupportViewController::button(' ), 'The CRM row must offer a Support view button' );
$fail( str_contains( $refusals, 'support_view_not_owner' ) && str_contains( $refusals, 'support_view_target_not_linked' ), 'Every support refusal must have an operator sentence' );

/* The real portals render the real target, with a banner and inert controls. */
$fail( str_contains( $bridge, 'dzn_theme_support_view_resolver' ), 'The theme must read through the support resolver' );
$fail( str_contains( $bridge, '$inbox->forUser(' ), 'The notification inbox must read the target user, not the operator' );
$fail( str_contains( $routes, 'dzn_theme_support_view_active' ) && str_contains( $routes, 'dzn_theme_support_view_record_screen' ), 'The portal route must honour the support session' );
$fail( str_contains( $studentShell, 'dzn_theme_support_view_banner' ) && str_contains( $teacherShell, 'dzn_theme_support_view_banner' ), 'Both portal shells must render the support banner' );
$fail( str_contains( $themeSession, 'نمای پشتیبانی' ) && str_contains( $themeSession, 'فقط خواندنی' ), 'The banner must name the Support View and mark it read-only' );
$fail( str_contains( $themeSession, 'data-dzn-support-view' ), 'The portal must be marked as a support view' );
$fail( str_contains( $themeSession, 'preventDefault' ) && str_contains( $themeSession, 'pointer-events:none' ), 'The operator copy must make its action controls inert' );
$fail( str_contains( $themeSession, 'location.reload' ), 'The operator copy must refresh so it shows the result of the person\'s action' );
$fail( str_contains( $themeSession, '$class::context()' ) && ! str_contains( $themeSession, 'wp_set_auth_cookie' ), 'The theme must read the live service context and never swap sessions itself' );
$fail( str_contains( $themeSession, 'SupportViewController::exitForm' ), 'The banner must offer an Exit command' );
$fail( str_contains( $themeSession, 'SupportViewController::modeForm(' ), 'The banner must offer the mode command' );
$inertCss   = strpos( $themeSession, 'opacity:.55' );
$autoReload = strpos( $themeSession, 'location.reload' );
$bannerCssEnd = strpos( $themeSession, '</style>' );
$fullGuard  = false !== $bannerCssEnd ? strpos( $themeSession, 'if ( $full ) {', $bannerCssEnd ) : false;
$fail( str_contains( $themeSession, 'dzn_theme_support_view_assets( $full )' ) && false !== $fullGuard && false !== $inertCss && false !== $autoReload && $fullGuard < $inertCss && $fullGuard < $autoReload, 'Full access must print no inert CSS and no automatic reload: the full-mode guard after the banner styles must precede both, or the controls stay greyed out' );
$fail( str_contains( $themeSession, 'data-dzn-support-allow' ) && str_contains( $themeSession, "closest('nav')" ), 'Navigation must stay usable while actions are inert' );
/* The banner is sticky and, on a phone, its warning lines cover a third of the
   screen. It must fold to one small arrow — never disappear — so the operator
   can reopen the mode switch and Exit without losing the bar entirely. */
$fail( str_contains( $themeSession, 'data-dzn-support-toggle' ) && str_contains( $themeSession, 'aria-expanded' ), 'The banner must offer a fold control that carries its expanded state' );
$fail( str_contains( $themeSession, 'dzn-support-view-banner__open' ) && str_contains( $themeSession, 'data-dzn-support-toggle' ), 'A folded banner must leave one small arrow that reopens it' );
$fail( str_contains( $themeSession, 'dznSupportViewCollapsed' ) && str_contains( $themeSession, 'sessionStorage' ), 'A folded banner must stay folded across the portal screens in this tab' );
$fail( preg_match( '/\.dzn-support-view-banner\.is-collapsed[^{}]*\{[^}]*display:none[^}]*\}/', $themeSession, $collapsedRule ) === 1 && ! str_contains( $collapsedRule[0], '__exit' ), 'A folded banner must hide the bar body and keep Exit reachable' );
$fail( str_contains( $themeSession, 'window.dznSupportViewExpand' ), 'A refused action must reopen the folded banner so its warning is seen' );
$fail( str_contains( $themeSession, '@media (max-width:640px)' ), 'The banner must shrink its padding and type on a phone' );
$fail( preg_match_all( "/'reason'\\s*=>\\s*dzn_theme_platform_portal_read_reason\\(\\)/", $bridge ) >= 2, 'Both portal state models must carry the read refusal code' );
$fail( str_contains( $bridge, 'dzn_theme_platform_portal_read_reason( $reason )' ) && str_contains( $bridge, 'dzn_theme_platform_portal_read_reason( \'\' )' ), 'Every portal read must publish its refusal code, and clear it on success' );
$fail( str_contains( $portalModel, 'dzn_theme_platform_portal_read_reason()' ), 'The Student safe-state rebuild must keep the refusal code for the support copy' );
$fail( str_contains( $studentShell, 'dzn-support-view-reason' ) && str_contains( $teacherShell, 'dzn-support-view-reason' ), 'A refused Support View read must show its code only in the support copy' );
$fail( str_contains( $studentShell, "\$support_active && ! empty( \$model['reason'] )" ), 'The Student diagnostic must be gated by the support session' );
$fail( substr_count( $bridge, "basename( (string) \$e->getFile() )" ) >= 2, 'A refused Support View read must name its throw site for the administrator' );
$fail( str_contains( $bridge, "null !== dzn_theme_support_view_context() ) {\n\t\t\t\$reason .= ' @ '" ), 'The throw-site detail must exist only inside the support session' );
$assignmentPort = $read( 'src/Core/Application/CanonicalStudentEnrolmentPortalReadPort.php' );
$assignmentRules = $read( 'src/Core/Application/TeacherAssignmentAssessment.php' );
$fail( str_contains( $assignmentPort, '$assignmentFailure' ) && str_contains( $assignmentPort, "'@' . \$assignmentFailure" ), 'A broken Teacher-assignment history must name its failing rule for the administrator' );
$fail( str_contains( $assignmentRules, '?string &$failure = null' ), 'The assignment history assessment must expose its failing rule without changing its verdict' );

/* The documentation that forbade impersonation now permits this scoped surface. */
$fail( str_contains( $teacherDoc, '## Support View' ), 'The Teacher workspace must document the Support View' );
$fail( str_contains( $principalDoc, 'Support View' ) && str_contains( $principalDoc, 'SupportViewRequestGuard' ), 'The principal contract must scope the Support View to a refused-write sign-in' );
$fail( str_contains( $registryDoc, 'bounded, owner-only, read-only sign-in' ), 'The authorization registry must distinguish the Support View from impersonation' );

$fail( str_contains( $session, 'presentedSessionTokens' ) && str_contains( $session, 'wp_parse_auth_cookie' ), 'Support View binding must consider authenticated auth/logged-in cookie credentials as well as wp_get_session_token' );
$fail( str_contains( $session, 'pruneExpiredDurableMarkers' ) && str_contains( $session, 'WHERE option_name LIKE %s LIMIT 25' ), 'Abandoned durable target markers must have bounded expiry cleanup' );
$fail( str_contains( $session, 'isCurrentUserBoundTarget' ) && str_contains( $session, 'clearCurrentAuthentication' ) && str_contains( $requestGuard, 'isCurrentUserBoundTarget()' ), 'A bound target session must be contained even when exact revocation cannot be proven' );
$fail( str_contains( $session, 'A noncurrent durable-only marker is intentionally preserved' ), 'Unproven revocation must preserve the durable deny barrier' );
$fail( str_contains( $requestGuard, 'effectiveMethod' ) && str_contains( $requestGuard, "|| self::isAdminPostPath(\$path)" ), 'The audit gate must cover effective REST method overrides and admin-post GET state changes' );
$fail( str_contains( $requestGuard, '$actualMethod = self::actualMethod()' ) && str_contains( $requestGuard, '$actualMethod === \'POST\'' ) && str_contains( $requestGuard, '!in_array($actualMethod' ), 'Method overrides must not downgrade a real POST to a safe method or fake a POST command request' );
$fail( str_contains( $session, "if (\$mode === self::MODE_FULL && !\$audited)" ) && str_contains( $session, "if (\$mode === self::MODE_READ_ONLY)" ) && str_contains( $session, 'support_view.mode_persist_failed' ), 'Elevation must require durable audit, safe demotion must remain possible and failed persistence must be disclosed in the trail' );
$fail( str_contains( $session, 'bin2hex(random_bytes(16))' ) && str_contains( $session, "'seq' => self::occurrenceId()" ) && str_contains( $session, "'mode_seq' => \$sequence" ), 'Mandatory audit occurrences must use strong unique identities' );
$fail( str_contains( $controller, 'support_view_mode_failed' ) && str_contains( $controller, "array('response' => 503)" ) && str_contains( $controller, "match (\$failure)" ) && str_contains( $controller, 'could not be persisted' ), 'Mode update failures must be visible to the operator with an accurate audit-versus-storage message' );

echo "Support view contract passed\n";
