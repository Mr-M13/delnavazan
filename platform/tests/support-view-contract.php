<?php
/**
 * Support View source contract.
 *
 * A Support View is an administrator's inert, read-only copy of one Student's or
 * Teacher's real portal. It must never become a login: the operator keeps their
 * own WordPress session, the target keeps theirs, no write path may resolve the
 * target, and the operator's controls are visibly present but inert. This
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
$fail( ! str_contains( $session, 'wp_set_current_user' ) && ! str_contains( $session, 'wp_set_auth_cookie' ), 'A Support View must never swap the WordPress identity' );
foreach ( array( '$wpdb->update', '$wpdb->delete', '$wpdb->replace' ) as $write ) {
	$fail( ! str_contains( $session, $write ), 'The Support View session must never mutate canonical rows: ' . $write );
}
$fail( str_contains( $session, 'support_view.expired' ) && str_contains( $session, 'support_view.revoked' ), 'An expired or revoked session must be audited' );
$fail( str_contains( $session, 'support_view.screen' ), 'Each portal screen opened must be audited' );
$fail( str_contains( $session, '(int) ($context[\'actor_id\'] ?? 0) !== $actorId' ), 'A transient planted for another user must be rejected' );

/* The ordinary resolver is the write chokepoint and must refuse while a view is open. */
$fail( str_contains( $guard, 'SupportViewSessionService::isActiveForCurrentUser()' ), 'The ordinary principal resolver must consult the support session' );
$fail( str_contains( $guard, 'portal_support_view_active' ), 'An ordinary resolve during a Support View must be refused with a machine code' );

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
$fail( str_contains( $controller, 'SupportViewSessionService::CAPABILITY' ), 'The controller must gate on the administrator capability' );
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
$fail( str_contains( $refusals, 'portal_support_view_active' ) && str_contains( $refusals, 'support_view_target_not_linked' ), 'Every support refusal must have an operator sentence' );

/* The real portals render the real target, with a banner and inert controls. */
$fail( str_contains( $bridge, 'dzn_theme_support_view_resolver' ), 'The theme must read through the support resolver' );
$fail( str_contains( $bridge, '$inbox->forUser(' ), 'The notification inbox must read the target user, not the operator' );
$fail( str_contains( $routes, 'dzn_theme_support_view_active' ) && str_contains( $routes, 'dzn_theme_support_view_record_screen' ), 'The portal route must honour the support session' );
$fail( str_contains( $studentShell, 'dzn_theme_support_view_banner' ) && str_contains( $teacherShell, 'dzn_theme_support_view_banner' ), 'Both portal shells must render the support banner' );
$fail( str_contains( $themeSession, 'نمای پشتیبانی' ) && str_contains( $themeSession, 'فقط خواندنی' ), 'The banner must name the Support View and mark it read-only' );
$fail( str_contains( $themeSession, 'data-dzn-support-view' ), 'The portal must be marked as a support view' );
$fail( str_contains( $themeSession, 'preventDefault' ) && str_contains( $themeSession, 'pointer-events:none' ), 'The operator copy must make its action controls inert' );
$fail( str_contains( $themeSession, 'location.reload' ), 'The operator copy must refresh so it shows the result of the person\'s action' );
$fail( str_contains( $themeSession, 'SupportViewController::exitForm' ), 'The banner must offer an Exit command' );
$fail( str_contains( $themeSession, 'data-dzn-support-allow' ) && str_contains( $themeSession, "closest('nav')" ), 'Navigation must stay usable while actions are inert' );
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
$fail( str_contains( $principalDoc, 'Support View' ) && str_contains( $principalDoc, 'operator keeps their own WordPress session' ), 'The principal contract must scope the Support View' );
$fail( str_contains( $registryDoc, 'Support View is not impersonation' ), 'The authorization registry must distinguish the Support View from impersonation' );

echo "Support view contract passed\n";
