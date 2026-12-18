# DZN-ORP-001 — Admin-Post Action Evidence: Support View, Portal Capability, Delegated Access and Legal Pages Slice (Phase 1 working annex)

**Status:** Phase 1 IN PROGRESS — source-verified working evidence for four admin-post controllers / nine hook registrations from source baseline `4dc5ff7f` (2026-12-19), added on branch `audit/orp-phase1-adminpost-authority-20261219`. This is not a complete admin-post inventory, gate submission or live request/DB/audit result.

**Purpose.** Record registration, capability/authentication/nonce gates, inputs/validation, outputs/redirect/error handling, delegated side effects/audit/idempotency/ownership, tests executed vs referenced and open runtime verification for this admin-post authority slice. The broader admin-post register remains `02a-ENTRY-POINT-REGISTER.md` §2 (192 resolved action names across 61 source files); the earlier finance slice is `02k-ADMINPOST-EVIDENCE-FINANCE.md`.

## 1. Registration and common controls

Registered in `platform/delnavazan-platform.php` and documented in `02a-ENTRY-POINT-REGISTER.md` §2:
- `DelegatedAccessController::register` (`platform/delnavazan-platform.php:103`) — four `admin_post_` hooks (`dzn_delegated_access_save_role`, `dzn_delegated_access_duplicate_role`, `dzn_delegated_access_role_status`, `dzn_delegated_access_assign`).
- `LegalPagesController::register` (`:109`) — one hook `dzn_provision_legal_pages`.
- `PortalCapabilityController::register` (`:129`) — one hook `dzn_portal_capability_command`.
- `SupportViewController::register` (`:66`) — three hooks (`dzn_support_view_start`, `dzn_support_view_end`, `dzn_support_view_mode`).

All nine handlers are POST `admin-post.php` targets with `check_admin_referer()` nonce checks where they mutate state. The controller layers enforce their own capability/method guards; delegation service/scoped-identity authorization and persistence behavior are listed under each section. No live WordPress request, nonce, capability, cookie/session, DB, provider or audit runtime was executed locally.

## 2. Per-controller mapping

### 2.1 `DelegatedAccessController` — roles, duplication, status and assignment

**Source:** `platform/src/Admin/Controller/DelegatedAccessController.php:1–383`.

**Register/menu:** adds the four POST hooks above and a submenu under `Menu::ROOT_SLUG` requiring `manage_options` (`screen()` also checks `manage_options`, else 403).

**Shared write guard:** `guard($action)` requires `POST` request method (else 405 `Method not allowed`), `current_user_can('manage_options')` (else 403), and `check_admin_referer($action)`. Every write handler catches `Throwable`, redirects via `wp_safe_redirect` to the screen with `dzn_access_notice` and `dzn_access_error=0/1`, and exits.

**Handlers:** `saveRole` sanitises role id/name/description/active, creates a `role_<10 hex>` id for a new role, calls `AccessRoleService->saveRole(roleId, name, description, permissions array, active, currentUser)`, and reports the role id. `duplicateRole` calls `duplicateRole(role, name, currentUser)`. `roleStatus` calls `setRoleActive(role, active === '1', currentUser)`. `assign` reads `user_id`, selected roles, and allow/deny arrays and calls `saveAssignment(userId, roles, allow, deny, currentUser)`.

**Screen/renderer:** `screen()` reads `role`/`user_id`/`compare[]` from GET, renders default-deny/canonical-capability copy, flash notice, role summary, `rolesTable()`, `roleEditor()` (permission matrix from `PermissionRegistry::modules()`, disabled full-administrator role, sensitive-change confirmation), role `comparison()`, non-admin account `assignmentPanel()` (self-change excluded, protected primary administrator accounts excluded, legacy notices, effective preview), `audit()` via `AccessRoleService->auditHistory(20)`, and inline JS for permission search, dirty state/beforeunload, select-area, sensitive confirmation and expand/collapse. Outputs are escaped.

**Error/refusal mapping:** `message()` maps domain codes (`delegated_access_forbidden`, `protected_role`, `role_not_found`, `role_name_required`, `role_id_required`, `primary_administrator_protected`, `administrator_permission_reserved`, `staff_access_self_grant_forbidden`, `administrator_is_read_only`, `account_required`, `account_not_found`) to operator copy, with a generic fallback. Authorization, protected-role/primary-administrator checks, self-grant refusal, audit writes and persistence are delegated to `AccessRoleService`/`PermissionRegistry` and were not runtime-executed locally.

**Tests / limits:** `permission-registry-unit.php`, `delegated-access-unit.php`, `admin-navigation-teacher-finance-contract.php`, `settings-redesign-contract.php`, `phase-2a2w-contract.php` and `phase-2a2w-persistence-failure-unit.php` executed locally (see §3). No live DB role/user/audit write, capability inheritance evaluation, nonce rejection, concurrent mutation or redirect flow was executed.

### 2.2 `SupportViewController` — scoped support-view start/end/mode

**Source:** `platform/src/Admin/Controller/SupportViewController.php:1–165`.

**Register/helpers:** adds three POST hooks and `admin_notices` `notice()`. `button(kind,id,returnUrl)` renders a POST start form only when `SupportViewSessionService::canStart()` is true and the target kind/id is valid; `exitForm()` renders the end form; `modeForm()` renders a toggle between `MODE_READ_ONLY` and `MODE_FULL` based on `SupportViewSessionService::isFull()`. All forms include the corresponding nonce. `safeReturnUrl()` accepts only non-empty strings validated by `wp_validate_redirect()` that start with `admin_url()`, else `''`.

**Handlers:** `handleStart()` checks the current context; an active context redirects to the active portal, and a stale switch cookie is recovered/restored and redirected to the admin screen. Otherwise it requires `canStart()` (403) and `check_admin_referer(START)`, reads/sanitises `kind`, `id` and `return`, calls `SupportViewSessionService::start()`, and redirects to the target portal or back with safe `dzn_support_view_error` code (`InvalidArgumentException` message or `support_view_unavailable`). `handleEnd()` verifies the END nonce, ends the current context (or `null`), and redirects to a safe return URL or the admin screen. `handleMode()` verifies MODE nonce, requires an active context whose recorded `actor_id` still has `SupportViewSessionService::CAPABILITY` (403 otherwise), calls `setMode(mode, context)` and redirects to the target portal. `notice()` maps sanitized error codes to escaped notice copy.

**Ownership/open runtime:** support-view switch/cookie/session restoration, operator-capability proof, audit events and read-only/full-access enforcement live in `SupportViewSessionService`; the controller enforces nonce + capability checks and safe return URLs. Live auth cookie switching, nonce failure, expiry, read-only request guard and audit persistence are not executed locally.

**Tests / limits:** `support-view-contract.php`, `support-view-unit.php`, `support-bundle-unit.php`, `settings-redesign-contract.php` and `phase-2a2w-contract.php` executed locally (see §3). Two additional non-CI contract scripts (`phase-2a2w-remediation-contract.php`, `phase-2a2w-theme-isolation-contract.php`) fail on unmodified branch code because they assert absence of `wp_set_current_user` in `platform/src/Portals/SupportViewSessionService.php`; they are not in `.github/workflows/pr-runtime-gate.yml` and are recorded here without claiming a new defect (no code was changed).

### 2.3 `PortalCapabilityController` — capability mint/rotate/revoke and screen

**Source:** `platform/src/Admin/Controller/PortalCapabilityController.php:1–56`.

**Register/menu:** adds submenu `dzn-portal-capabilities` under `Menu::ROOT_SLUG` (capability `Menu::PORTAL_CAPABILITIES_CAP`), renders screen requiring `dzn_view_portal_capabilities` (403 otherwise), and adds `admin_post_dzn_portal_capability_command` → `command()`.

**Handler:** requires `current_user_can('dzn_manage_portal_capabilities')` (403 `Unauthorized`), verifies nonce `dzn_portal_capability_command`, sanitises `operation`, `command_key`, lesson/schedule ids, purpose, expiry (`strtotime` or 0), target URL, optional student id and reason. It builds a payload for `mint`/`rotate`/`revoke` or an operation marker, requires a non-empty command key (`InvalidArgumentException portal_confirmation_required`), and calls `PortalCapabilityService` `mint(..., true, key)`, `rotate(..., key)` or `revoke(capability_id, reason, key)` with replay/idempotency keys. Results report whether a mint/rotate command was replayed (plaintext link not recoverable), rotated, revoked or refused.

**Refusal/error handling:** catches `Throwable`; only recognised `PortalRule::refusalReason()` values are recorded as durable refusals through `PortalCapabilityService::recordRefusal(operation, key, payload, reason, lesson, purpose)` (with lesson/purpose resolved from the capability row for revoke when possible); unrecognised infrastructure/persistence errors are rethrown so they are not recorded as business refusals. `command_replay_conflict` and `portal_upstream_aggregate_invalid` are mapped; result output escapes messages/URLs and exits.

**Render:** lists latest `dzn_portal_public_capabilities` rows (id, lesson, purpose, generation, state, expiry, redemption count, last outcome, reason) and escaped diagnostics JSON from `PortalDiagnosticsService->summary()`, and shows mint/rotate/revoke forms only when the user has `dzn_manage_portal_capabilities`. Forms include nonce, operation, required fields (lesson/schedule/purpose/expiry or capability/revoke reason), optional fields and default UUID command key.

**Tests / limits:** `phase-2a2w-contract.php`, `phase-2a2w-persistence-failure-unit.php`, `phase-2a2w-public-rate-limit-unit.php` executed locally (see §3); no live capability mint/rotate/revoke, plaintext link handling, durable refusal, replay conflict, rate limit or DB scan was executed.

### 2.4 `LegalPagesController` — provision legal drafts

**Source:** `platform/src/Admin/Controller/LegalPagesController.php:1–45`.

**Register/handler:** adds `admin_post_dzn_provision_legal_pages`. `handle()` requires `current_user_can('manage_options')` (403 otherwise), verifies nonce `dzn_provision_legal_pages`, calls `LegalPageProvisioner::provisionDrafts(['dry_run' => false, 'adopt_legacy' => true])`, derives `provisioned` when created/updated counts are positive else `unchanged`, and redirects 303 to the Policies screen with `dzn_legal_result`, created/updated/skipped counts. It does not publish pages; only drafts are provisioned/refreshed and publishing remains an ordinary WordPress review action.

**Tests / limits:** `legal-pages-contract.php` and `legal-provider-disclosure-unit.php` executed locally (see §3). No live draft create/update/adopt, capability/nonce failure, redirect or page-content audit was executed.

## 3. Local tests executed vs open verification

Executed locally on native PHP 8.3.35 (all exit 0): `support-view-contract.php`, `support-view-unit.php`, `support-bundle-unit.php`, `legal-pages-contract.php`, `legal-provider-disclosure-unit.php`, `permission-registry-unit.php`, `delegated-access-unit.php`, `canonical-lesson-admin-permission-unit.php`, `phase-2a2w-contract.php`, `phase-2a2w-persistence-failure-unit.php` (`phase-2a2w-persistence-failure-unit: OK (§15.6 refusal evidence is all-or-nothing and only a declared business refusal writes it)`), `phase-2a2w-public-rate-limit-unit.php`, `settings-redesign-contract.php`, and `admin-navigation-teacher-finance-contract.php`. `tools/ci/check.sh lint` passed (`php -l 1951 tracked files; whitespace clean`); `git diff --check` clean. Pre-existing failure record on unmodified branch code: `phase-2a2w-remediation-contract.php` and `phase-2a2w-theme-isolation-contract.php` exit 255 on assertions about `wp_set_current_user` in `SupportViewSessionService.php`; neither is referenced by `.github/workflows/pr-runtime-gate.yml`; no source/test edit was made in this docs-only change and no new defect is claimed.

Open verification: actual WordPress permission/nonce enforcement and redirect flows, capability registry inheritance/denial evaluation, role/assignment/audit DB writes and concurrency, support-view cookie switching/restoration/expiry/read-only guard, portal capability mint/rotate/revoke/refusal/replay/rate-limit/provider interactions, legal-page provisioner writes/adoption/idempotency, and effective production plugin bootstrap/route registration. No live runtime was executed locally; source observations are not runtime-confirmed defects.

## 4. Ownership and coverage limits

- Delegated access ownership: `DelegatedAccessController` → `AccessRoleService`, `PermissionRegistry`, WordPress role/user/audit persistence; protected-role and self-grant rules enforced in the service domain.
- Support view ownership: `SupportViewController` → `SupportViewSessionService`, portal request guards and server-side audit/session state.
- Portal capability ownership: `PortalCapabilityController` → `PortalCapabilityService`, `PortalRule`, `PortalDiagnosticsService`, public capability tables/events/rate-limit/refusal persistence.
- Legal pages ownership: `LegalPagesController` → `LegalPageProvisioner` draft provisioning; publication remains WordPress-admin review.
- Coverage: four controllers / nine admin-post hook registrations of the 192-name admin-post register in `02a-ENTRY-POINT-REGISTER.md` §2; remaining admin-post handlers, full call-graph/ownership, production scheduled/worker parity and Phase 1 gate submission remain outstanding.
