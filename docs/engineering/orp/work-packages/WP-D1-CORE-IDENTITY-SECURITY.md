# WP-D1 — Core Platform Foundation and Identity/Security Boundaries

- Package ID / scope: **WP-D1** — shared core platform foundation and identity/access/security boundaries (C-02 plugin composition, C-03 Core foundation/registration/migration/schema/shared helpers, and the identity/access/Support View portion of C-03). Phase 1 source investigation only; no application, test, migration, workflow or production change.
- Responsible session / branch / worktree: Worker D, session `ses_d5f9c2480ffdjnKF9AipuG6Kkt`; branch `audit/orp-wp-d1-core-identity-20261223`; worktree `/Users/hamed/.local/share/opencode/worktree/904d9d/audit/orp-wp-d1-core-identity-20261223`.
- Source baseline commit: `abd3f1eafc9d29c87611e2299e6ce643ceafbfa0` (clean worktree at start; docs-only freeze ACTIVE).
- Completed investigations: bootstrap composition and registration map (`platform/delnavazan-platform.php:1–233`); migration/schema/capability contract structure (`Core/Infrastructure/Migration/Migrator.php`, 5,647 lines inspected by migration/runner/verifier/capability sections and representative migration bodies); base repository and persistence seam; shared `Core/Support/**` helpers; `ConfigurationRuntime` and configuration consumer boundary (with `03d` reused for the remaining configuration classes); Core read-model seams including corrected Student contact-projection facts (general opt-in/guardian literal-`true`, SMS explicit-boolean override or fallback to general opt-in) vs claim-subject active-status contract; `CoreDatasetReadinessService`, `Creator`, `Normalizer`; identity/access/Support View map (`03g` reused and key source points directly re-verified, with new guard/session observations); complete owner assignment of all 625 `platform/src/Core/**` PHP files (appendix); independent correction rounds reconciled delivery/payment/diagnostics/legal ownership, exact migration option/verifier paths, distinct Start/Mode/Exit authorization and renderer/resolver validation, constructor-injection wording, contact/downstream eligibility boundaries, corrected SMS-specific consent enforcement boundary (not evaluated by traced canonical dispatch/routing) and Start return-URL normalization; local checks and 13 targeted contracts on native PHP 8.3.35.
- Remaining investigations: **none in the WP-D1 in-scope Phase 1 source scope.** Runtime/provider/host verification is deferred to Phase 3/4/9 per register §4.1.1 (A-10/A-11); domain classes are assigned to their owning work packages and were not read/audited as WP-D1 scope. Independent review, exact-head CI and merge are coordinator/PR-gated.
- Evidence references: [../03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md](../03g-DEPENDENCY-EVIDENCE-IDENTITY-SUPPORT.md) (baseline `68e39c8182370cdd97a78b2ffdccb9cc7bc00c72`), [../03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md](../03d-DEPENDENCY-EVIDENCE-CONFIG-CENTRE.md), [../03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md](../03a-OWNERSHIP-AND-LEGACY-EVIDENCE.md), [../03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md](../03h-DEPENDENCY-EVIDENCE-SCHEDULING-PROGRESS.md), [../03-ARCHITECTURE-MAP.md](../03-ARCHITECTURE-MAP.md), [../17-PHASE1-COVERAGE-REGISTER.md](../17-PHASE1-COVERAGE-REGISTER.md); source references below at baseline `abd3f1eafc9d29c87611e2299e6ce643ceafbfa0`. No existing annex/shared document was edited.
- Confirmed / potential findings: no existing finding closed or modified. Three new source-evidenced potential findings are proposed for coordinator triage and ID assignment (`PROP-D1-01` migration partial-upgrade skip, `PROP-D1-02` Support View guard early return by action name, `PROP-D1-03` Support View expired-context exit leaving target session authenticated); additional non-blocking source observations are recorded in §6/§7. None is entered in `08-AUDIT-FINDINGS.md` by this worker.
- Independent review status: pending/recorded in PR metadata (attempt ID / exact SHA / verdict lives in PR body/coordinator register; package commits do not claim a verdict for their own SHA).
- Dependencies and blockers: no source blocker. Requires coordinator validation of PR scope/preflight/check evidence, exact-head native reviewer verdict, exact-head required CI and normal guarded merge. Proposed shared-document deltas are listed in §11. Local Docker is unavailable (native PHP 8.3.35 parity only, no container parity claimed); runtime cookie/session/MariaDB/concurrency/upgrade behavior remains Phase 3/4 evidence, not closed here.
- Current checkpoint (UTC): `2026-12-23T03:07:46Z`.
- Exact next action: run final local checks, commit and push this cycle-12 correction on PR #1302, refreeze the exact new head, update PR body self-review/review metadata and request fresh exact-head independent native review; coordinator validates verdict/CI/threads/strict base before guarded merge. Do not merge or deploy.
- Validation / PR / CI state: PR #1302 open (Worker D); branch synced to current `origin/main` `2f11fcc9` (WP-C1 merge); cycles 8–11 corrections included and cycle-12 delegated-access sequence corrections applied on top (`saveAssignment` silently filters unknown/inactive role IDs, explicit `full_administrator` refusal, direct allow/deny-only admin key rejection, `effective()` permission-key resolution vs `PermissionRegistry::capabilitiesFor()` union vs `StaffAccessService` WordPress projection, inherited key may remain visible while `manage_options` excluded). Local `tools/ci/check.sh doctor` OK on native PHP 8.3.35 (extensions curl, mbstring, pdo_sqlite, sqlite3, json, openssl; Docker unavailable; 1,952 tracked PHP files); targeted contracts passed (`schema-contract`, `fresh-install-capability-bootstrap`, `support-view-contract`, `support-view-unit`, `teacher-principal-role-backfill-contract`, `teacher-principal-role-backfill-unit` — 6 tests; earlier 13-test run passed); `tools/ci/check.sh lint` passed (1,952 files; whitespace clean), `git diff --check` passed, appendix comparison verified 625 unique actual paths/no omissions/extras and matching owner totals, and frozen `08-AUDIT-FINDINGS.md` diff check was quiet. Remote PR/CI evidence and fresh exact-head review live in PR metadata; corrected-head required checks are pending at commit time.

## 1. Scope, method and completion boundary

This package closes the WP-D1 Phase 1 source boundary described in register §4.4.4: shared core foundation and identity/access/security boundaries. Existing annex evidence (`03g`, `03d`, `03a`, `03h`, entry-point/worker annexes) was reused by cross-reference rather than re-annexed. Source was read directly for the foundation gaps: plugin bootstrap, migration/schema contract, base repository/persistence seam, shared helpers, configuration runtime, Core read models, readiness/creator/normalizer seams, and key identity/access/Support View enforcement points.

Excluded and left to their owning packages as consumer boundaries only: finance/commercial/payment (`WP-B1`), booking/enrolment/scheduling/post-intro/direct-term/teacher/student lifecycle (`WP-A1`), notification/classroom/attendance (`WP-C2`), recording/consent (`WP-C3`), provider integration (`WP-C1`), admin/portal UI and God Mode (`WP-D2`), public/theme/PWA/tuner (`WP-D3`), services/infra (`WP-D4`), workflows/deployment/diagnostics/workers (`WP-D5`). All 625 `platform/src/Core/**` files are assigned in §9 and the appendix; that assignment does not assert that the other owner's source has been read here.

Phase 1 is read-only and freeze ACTIVE. This document is the only repository path created or edited. No production access, deployment, migration, code/test change or merge was performed.

## 2. Bootstrap, hook and option registration map (C-02)

`platform/delnavazan-platform.php` (233 lines) is a single-file bootstrap with a custom autoloader and modules registering themselves statically; there is **no central DI container/container directory** under `Core`. This does not mean constructor injection is absent: the bootstrap explicitly injects portal-owner implementations (`platform/delnavazan-platform.php:205–207`), and Core services can accept constructor-injected dependencies (for example `Core/Application/CanonicalLessonDeliveryService.php:37–45`).

| Bootstrap section | Source lines | Registration / behaviour | Authority, inputs/outputs, side effects and dependencies |
|---|---|---|---|
| Plugin metadata, constants, autoloader | `1–28` | Header `Version 0.1.0`, `Requires at least 6.4`, `Requires PHP 8.1`; constants `DZN_PLATFORM_VERSION='0.1.0'`, `DZN_PLATFORM_SCHEMA_VERSION='66'`, `DZN_PLATFORM_BUILD_ID='stripe-live-mode-20261106.1'`, phase-1F nonce-diagnostics flag, file/dir paths; `spl_autoload_register` maps `Delnavazan\Platform\` to `src/<path>.php` with fallback load of `src/Portals/PortalReadModels.php` for `Portals\Portal*`. | No request input at load; establishes class-resolution contract. `Core/Support` and all `Core` classes depend on namespace-to-path mapping. |
| Immediate load hooks | `30–33` | `CustomizerPreviewGuard::register()`; `Admin\Diagnostic\NonceLifecycleDiagnostic::register()`; activation hook `Migrator::on_activation`; deactivation hook `GoogleWorkspaceWorker::deactivate`. | Runs before `plugins_loaded`. Activation invokes `ensure_capabilities()` then `maybe_upgrade()`; deactivation invokes integration worker cleanup boundary (owned C1/C2). |
| `plugins_loaded`: payment registries and schema gate | `34–60` | Conditional `PaymentProviderRegistry` registration of `StripeEventTranslator`, `StripePaymentAdapter`, `StripeFeeReader`; if option `dzn_platform_schema_version` is not `'66'`, calls `Migrator::maybe_upgrade()`. | Bootstrap does **not** run full schema verification when the option already equals `'66'` (comment lines 55–57 calls verification expensive/activation-upgrade-bound). This gate combines with `Migrator.php:680` to produce `PROP-D1-01` (§4). Payment registry bodies are B1/C1-owned boundaries. |
| `plugins_loaded`: authority and named subsystem registrations | `61–91` | `GodModeAuthority::bootstrap()`; `PwaShell`, `ResearchNameSuggestionController`; `Admin\Controller\Menu`, `GodMode`, `SupportView`, `GodModeTeacher`, `CommunicationsTemplate`, `NotificationManagement`; `PortalNotificationController`; `FinanceCashAutomationListener`; `PortalNotificationRecorder`; recording invalidation/withdrawal/reconciliation; filters `dzn_notification_copy_definitions` (merges `NotificationTemplateLibrary::copyDefinitions()`, catches `Throwable`) and `dzn_notification_transport_bindings` → `NotificationProviderBindings::filter`. | Static/runtime wiring for admin shell, God Mode, Support View, notifications, finance automation and recording listeners. IDs/caps/nonces enforced inside controllers (D2/domain owners); bootstrap only attaches hooks. |
| `plugins_loaded`: application/service/worker `::register()` sequence | `92–202` | Approx. 110 mostly static `register()` calls covering admin shell/enrolment workspace/Academy tab/record actions, staff access/delegated access, configuration centre + `ConfigurationRuntime::register()` (`112–113`), consent/attendance workers, finance/commercial controllers/workers, portals, background workers/listeners, people directory controller (`202`). | Composition root for C-04/C-05/C-07–C-11/C-19. Hooks/exceptions/side effects are owned by the named subsystem and its annex/entry-point record; bootstrap has no container lifecycle or dependency validation beyond class autoloading. |
| WP-CLI, worker health, portal owner ports | `203–207` | Conditional WP-CLI command registration when `WP_CLI`; `WorkerHealthService`; `PortalOwnerPorts::configureCapability(new CanonicalLessonPortalCapabilityOwner())`; require `PortalOwnerReadPorts.php`; `configureReadPorts(...)` with teacher-assignment/schedule/delivery/attendance portal read-port implementations. | CLI command definitions are D5/entry-point scope; health/worker boundary D5; portal owner read-port configuration is explicit constructor injection at the composition root (portal consumer seam D2/domain). |
| REST API registration | `209–219`, `228–229` | Configuration REST, public booking request/options/availability preview/day availability, Stripe webhook, Meta WhatsApp webhook, Meta groups webhook, portal public action, recording service, student checkout, commercial promotion; comment records LiveKit endpoints intentionally not registered (`218`). | Controllers own permission/nonce/signature/rate-limit checks; REST entries are documented in `02a`/`02b` and domain annexes. This package records bootstrap attachment only. |
| Teacher activation and init | `221–233` | `dzn_teacher_activated` listener invokes `TeacherRateInheritanceService->applyForTeacher`, catches `Throwable` and fires `dzn_teacher_rate_inheritance_failed`; `init` priority 20 registers `RankMathRestMeta::register`. | Failure is observable by hook but activation returns normally; finance/teacher domain owns downstream semantics. |

**Options and persistent extension points observed in the shared foundation/bootstrap:** `dzn_platform_schema_version` (`Migrator::OPTION`), `dzn_platform_completed_migrations` (`Migrator::COMPLETED`, array of migration IDs), `dzn_platform_migration_lock` (`Migrator::LOCK`, `{token,at}` non-autoloaded; constants at `Migrator.php:612`), per-phase capability marker options in `ensure_capabilities()` (`CAPABILITY_OPTION*`, e.g. `dzn_platform_capability_version` and its phase suffixes), `dzn_support_view_owner_user_id`, `dzn_access_roles_v1`, `dzn_primary_administrator_id`, and user meta `dzn_access_role_assignment_v1` / `dzn_staff_access_grants_v1`. Capabilities are WordPress capabilities on roles (`administrator`, `dzn_teacher`, `dzn_student`, `dzn_provider_worker`, `dzn_payment_worker`); `PermissionRegistry` is the delegated-access vocabulary, not a second auth store.

**Composition observations (not new defects):** registration is static and order-dependent on `plugins_loaded`; several subsystem classes are singletons/static registries; the bootstrap catches notification copy/filter failures and teacher-activation inheritance failures while most other registrations are unguarded. These are architectural/testability and resilience boundaries for Phase 3, not runtime-proven failures.

## 3. Migration and schema contract (C-03)

`Core/Infrastructure/Migration/Migrator.php` is a 5,647-line final static class with no instance/container state. Migrations are private static install/verify methods run sequentially by a single idempotent runner, with migration `041` handled as a separate schema-40-only pre-pass before the numbered loop; the numbered sequence skips `053` (`052` is followed by `054`). `COMPLETED` is an array option storing migration IDs. Verification differs by path: entry-time conditional verifiers run for completed markers (`629–660`, including `041` at `649`); the fast-path predicate at `661` checks option `'66'`, a later completion subset (`043–103`, skipping `053`, including `093` and dual `099`) and `!booking_reoffer_lift_needs_repair()`; `verify_current_schema()` (`1682–1749`) then checks its own required list (`001–040,042–052,054–092,094–103`; omits `041`, `053`, `093`) plus schema verifiers and calls `verify_teacher_principal_projection()` unconditionally at `1749`. Apply-path verification has three distinct shapes: (1) inline installer verification before the marker — `041` pre-pass calls `install_teacher_principal_projection_repair()` (`671`), which calls `verify_teacher_principal_projection()` at `1302` before `COMPLETED` is written (`672–673`), so a verifier failure prevents the marker; `093` verifies inside `install_teacher_principal_role_backfill()` (`1319`) before its marker (`887`); (2) marker-before-final verification — `094`–`096` and `099_booking_waiting_list` record `COMPLETED` at `891,895,899,911` before their dedicated verifiers run only in the final apply verifier sequence at `938` (`verify_direct_term_renewal_authority_schema`, `verify_direct_enrolment_authority_schema`, `verify_direct_term_activation_schema`, `verify_booking_waiting_list_schema`); (3) later re-verification — `041` is re-verified at entry when marker exists (`649`) and unconditionally in fast-path `verify_current_schema()` (`1749`). The fast-path `verify_current_schema()` at `1749` calls `verify_booking_waiting_list_schema()` but does **not** call the `094`–`096` verifiers (their markers are only required). Thus inline-verified markers (`041`/`093`) establish that their installer verifier ran at write time, while marker-before-final cases (`094`–`096`/waiting-list `099`) do not consistently prove final verifier execution before marker, and the line-661 predicate plus markers alone do not establish schema integrity. If the line-661 predicate passes but an earlier marker in `verify_current_schema()` is missing, the fast path throws from verification rather than falling back to the apply path.

| Contract area | Source evidence | Behaviour / boundaries |
|---|---|---|
| Activation and upgrade entry | `on_activation()` line `627`; `maybe_upgrade()` `628–946` | Activation runs `ensure_capabilities()` then `maybe_upgrade()`. Upgrade first runs entry conditional verifiers when completed markers exist (`629–660`, including `041` at `649`, plus `055`/later specific checks). Fast-path predicate at `661`: option `'66'` AND the later completion subset (`043–103`, skipping `053`, including `093`/dual `099`) AND `!booking_reoffer_lift_needs_repair()`; if true it calls `verify_current_schema()` (checks separate required list `001–040,042–052,054–092,094–103`, calls `verify_teacher_principal_projection()` unconditionally and schema verifiers including `verify_booking_waiting_list_schema()` at 1749 but not `094`–`096` dedicated verifiers) + `ensure_capabilities()` + return. Otherwise ensures capabilities, takes lock, runs `041` pre-pass only when option is `'40'` and marker absent (`668–680`: `install_teacher_principal_projection_repair()` calls `verify_teacher_principal_projection()` at `1302` before marker write `672–673`, so verifier failure prevents marker), applies numbered `001–040,042` loop with per-migration verifiers (skips `041`, `053`) and writes version `'66'` at `680`, applies `043–103` (skips `053`): most steps call dedicated verifiers before marker, `093` verifies inside install (`1319`) before marker, while `094`–`096` and `099_booking_waiting_list` record markers before their verifiers run in final sequence at `938`; final verifier sequence at `938–939` also writes version option/releases lock. Missing early markers with line-661 predicate true fail in `verify_current_schema()`, not apply fallback. |
| Initial schema | `install()` begins at `1814`; `verify_schema()` begins at `1829` (initial schema described in annex/registration evidence) | Initial migration `001_initial_core_schema` creates 10 core tables `dzn_teachers`, `dzn_students`, `dzn_instruments`, `dzn_courses`, `dzn_enrolments`, `dzn_terms`, `dzn_lessons`, `dzn_lesson_schedule_versions`, `dzn_operational_exceptions`, `dzn_teacher_profile_links` with InnoDB, `uid char(26)` unique and nullable unique `reference_code varchar(32)` on identity tables; lessons/terms/enrolments carry nullable reference codes. `verify_schema()` enforces identity reference-code/index/uid contracts and operational-exception column types. |
| Migration coverage and version | `maybe_upgrade()` `649`, `661`, `668–680`, `724–731`, `885–938`; `verify_current_schema()` `1682–1749`; bootstrap constant `'66'` | Migration IDs run from `001` through `103_notification_rule_engine`, skipping `053`: `041` principal projection repair is a schema-40 pre-pass at `668–680` (not in numbered loop); its installer calls the verifier at `1302` before recording `COMPLETED` (`672–673`), and it is re-verified at entry when marker exists (`649`) and unconditionally inside `verify_current_schema()` (`1749`); `093` apply path (`885–888`) verifies inside install (`1319`) before marker, is required by line-661 predicate but not by `verify_current_schema()` list; `094`–`096` and `099_booking_waiting_list` record `COMPLETED` before dedicated verifiers at final apply sequence (`938`), and fast-path `verify_current_schema()` calls waiting-list verifier but not `094`–`096` verifiers; dual `099` IDs (`099_booking_waiting_list`, `099_post_intro_recovery_diagnostics`), `100_portal_notification_buttons`, `101_configuration_centre`, `102_meet_recording_retention`, `103_notification_rule_engine` are included. `verify_current_schema()` checks its own `COMPLETED` list plus schema verifiers on the fast path; the apply path mostly verifies before marker (inline installer verification for `041`/`093`, dedicated-before-marker for most loop steps) except marker-before-final cases above plus final verifier sequence at `938`. `103` adds six notification rule tables in LONGTEXT/JSON without FKs/CHECK constraints; `101` creates four configuration tables. Domain schema details belong to the owning annexes; WP-D1 records the runner/contract. |
| Lock and concurrency | `663–665`, `676–678`, `682–684`, finally release after migrations | Lock is one non-autoloaded option with random UUID token; stale lock age >=900s is deleted; `add_option` failure returns silently (another request presumed to run migrations). No wait/queue, lease renewal or heartbeat; final release deletes lock only if stored token matches. No DB transaction spans option writes/migrations/capability updates. |
| Failure handling and partial progress | `680` updates `OPTION` to `'66'` after the `001–040,042` numbered loop and after the separate `041` pre-pass; `681–685` catch deletes lock and rethrows; `686–938` apply `043–103` with per-migration `COMPLETED` updates and final verify/version write; lock finally releases only for matching token | Source-proven gap `PROP-D1-01`: `OPTION` is set to `'66'` before `043–103`; an exception/crash in the second block leaves option `'66'` while required migrations are absent and bootstrap (`platform/delnavazan-platform.php:58–60`) will not call `maybe_upgrade()` again on ordinary requests. Requests can therefore proceed on a partially migrated schema without reaching either the fast-path `verify_current_schema()` (`661`) or the apply-path final verifier sequence (`938`) until activation/manual upgrade. |
| Capability bootstrap | `ensure_capabilities()` `2093–2281`; worker policies `2165–2168`, `2183–2192` | Repairs roles/capabilities idempotently using per-phase marker options; removes reserved/admin capabilities from teacher/student roles; includes fail-closed `RuntimeException` checks for missing grants/version markers/role leakage; final marker shortcut returns when markers/grants match. **Worker-role guarantees differ:** `dzn_provider_worker` ensures `dzn_dispatch_provider_integrations` and removes a fixed prohibited list (`manage_options`, `dzn_manage_provider_integrations`, `dzn_revoke_provider_integrations`, `dzn_ingest_provider_events`, `dzn_connect_own_provider_calendar`) but does **not** reconcile the existing role against an exhaustive capability allowlist; `dzn_payment_worker` uses an explicit allowlist (`read`, `dzn_ingest_payment_provider_events`, `dzn_ingest_commercial_payment_evidence`, `dzn_manage_collection_intents`, `dzn_manage_renewal_cycles`), grants missing entries, removes capabilities outside that allowlist and verifies the required grants. No transaction around options/capability mutations. |

**Schema/capability test references:** `platform/tests/schema-contract.php`, `platform/tests/fresh-install-capability-bootstrap.php`, `platform/tests/configuration-centre-contract.php`/`-unit.php` (migration 101), notification-rule-engine contracts, provider/payment runtime migration suites and `platform/runtime/bin/run-*-runtime.sh` suites (CI Docker-only; not run locally). Local static contracts passed; real MariaDB migration/upgrade/concurrency behavior remains Phase 3/4 (also `ORP-INFRA-001` host baseline risk, not closed here).

## 4. Base persistence, shared helpers and consumer seams (C-03)

| Class / source | Responsibility and entry points | Authority, inputs/outputs, side effects | Dependencies / tests / boundaries |
|---|---|---|---|
| `Core/Infrastructure/Repository/BaseRepository.php:1–17` | Abstract repository base: `usable`, `find`, `recent`, `creationAuditValues`, `insert`, `assignReference`, `begin`/`commit`/`rollback`, `isUidCollision`, `archive`, `restore`, `hasColumn`. | Uses `$wpdb` directly; insert throws `PersistenceException`; reference assignment/update returns strict false check; archive/restore use conditional row count and throw when no row matches; column inspection cached per instance after `DESCRIBE`. | Domain repositories extend this; `Creator` and `PersistenceException` (`uidCollision` errno 1062 + `'uid'` in message) are shared. No transaction nesting/savepoint support; callers manage transaction boundaries. |
| `Core/Application/Creator.php:1–6` | `create(BaseRepository,array,string,bool)` creates UID, nullable reference, audit values, insert, reference assignment; retries UID collision up to 3 attempts. | Owns `begin`/`commit`/`rollback` when `$withinTransaction=false`; if caller owns transaction, exceptions propagate (no retry). Uses `Identifier::uid/reference` and current user ID. | Shared write helper; used by domain authorities. Collision retry/transaction observation only; domain callers own idempotency. |
| `Core/Application/Normalizer.php:1–16` | Static sanitizers: `text`, `email`, `phone`, `id`, `count`, `timezone`, `country`, `one`, `timezoneSource`, `locale`, `time`. | WordPress sanitizers (`sanitize_text_field`, `sanitize_email`) / `filter_var` / IANA timezone list; throws `InvalidArgumentException` for invalid required/range inputs; country allowlist static string; phone strips to allowed chars and truncates 32. | Shared validation helper; callers own policy/error mapping. No DB/side effects. |
| `Core/Application/CoreDatasetReadinessService.php:1–78` | `reconcile(scope,expectedCount,expectedDigest)`, `recordOperation(...)`, `recordCorrection(...)`; bounded scopes `enrolments`, `teacher_assignments`, `canonical_lessons`. | Requires current actor for all writes; projection reads fail closed on `$wpdb->last_error`; reconcile hashes ordered rows and writes run + mismatch findings in one transaction; operation evidence uses HMAC command key and payload digest with exact replay/conflict; correction appends sequence per entity. | Uses `Identifier`, WP auth/salt, raw schema tables (`dzn_core_dataset_reconciliation_runs`, findings, operator commands, corrections). No domain repair/creation. Observation: correction computes `MAX+1` without explicit local lock/transaction; actual concurrency is Phase 3/runtime. Tests: `fresh-install-capability-bootstrap` / schema contracts; no dedicated contract read here (coordinate with D5 diagnostics/tooling). |
| `Core/Support/Identifier.php:1–12` | `uid()` (26-char uppercase base32 from millisecond time + `random_int`) and `reference(prefix,id)` (zero-padded 6). | Deterministic reference prefix + id; random suffix; no DB. | Used across Core/domain and schema identity contract. Uniqueness enforced by schema; clock/random collision runtime boundary. |
| `Core/Support/PersianCalendar.php:1–213` | Jalali/Gregorian conversion, month labels/ranges, Tehran month/half-month/custom report ranges, validation. | Pure math with `DateTimeZone`/`DateTimeImmutable`; strict `YYYY-MM`, max 366-day custom range; errors: `persian_month_invalid`, `gregorian_date_invalid`, `persian_timezone_invalid`, `persian_instant_invalid`, `report_date_invalid`, `report_period_invalid`, `report_period_too_long`. | Dependency-free; timezone/DST/calendar boundaries in `persian-calendar-unit.php` (passed) and reporting consumers (A/B). |
| `Core/Support/CalendarPreference.php:1–17` | `resolve()` returns `'persian'` only for trimmed lowercase preference; otherwise `'gregorian'`. | Locale never changes calendar; no side effects. | Used by reporting/UI. |
| `Core/Support/SeasonalBranding.php:1–38` | `isActive(?timestamp)` active Dec 1–Jan 1 inclusive in WP timezone (fallback Australia/Sydney); Jan 2 off. | Time-based boolean; no persistence. | Theme/messaging consumer boundary (D3/C2). |
| `Core/Support/BrandIdentity.php:1–112` | Hardcoded public names/contact links/greeting/taglines/teacher contact/cancellation links; helper URL/WhatsApp builders. | Constants only; public-brand contact values are source-defined, provider-approved mail sender remains integration setting. | Brand/legal/notification consumers; `communications-brand-contract.php` passed. No secret values. |
| `Core/Support/CommunicationDesignTokens.php:1–108` | Hardcoded colors/rgb/fonts/type and shared printable receipt/statement CSS. | Pure fallback/design tokens; no user input/side effects. | `communications-brand-contract.php`; finance/document rendering consumers. |
| `Core/Support/CustomizerPreviewGuard.php:1–100` | `register()` on `plugins_loaded` priority 1; normalizes `customize_changeset_uuid`, removes preview args, resolves existing changeset, safe redirects 301 and exits. | Skips admin/ajax/cron and non-GET/HEAD; validates UUID, queries `customize_changeset` posts with `suppress_filters`; returns empty/unchanged target without redirect. | Public/preview request boundary; theme/customizer consumer (D3); no runtime browser parity local. |
| `Core/Configuration/ConfigurationRuntime.php:1–199` | Static `service()` lazily constructs `ConfigurationService` + `WordPressConfigurationRepository`; `reset()`; typed getters `value/text/flag/integer`; `register()` hooks styles/announcements/title/SEO; token CSS, logo/icon allowlist, translation fallback, reminder lead clamp, navigation audience, announcements, portal help/notice, policies, filter document title/SEO meta. | Reads configuration service; outputs escaped HTML/CSS via allowed tokens/`wp_kses_post`; hooks `wp_head`, `admin_head`, `wp_body_open`, `pre_get_document_title`; `administrator` nav audience uses role check; announcement time bounds UTC; reminder lead clamps 5–10080 minutes and catches `Throwable`. | Shared presentation/runtime consumer; nonce/capability/draft/publish authority lives in `ConfigurationService`/admin controller and `03d`; other 5 configuration classes assigned D1 and already evidenced by `03d` (not re-read). `configuration-centre-contract.php`/`-unit.php` passed. |
| `Core/Infrastructure/ReadModel/StudentNotificationRecipientReadModel.php:1–63` | Notification recipient projection for Student audience: accepts only `student`/`student` with positive id; queries `dzn_students` by id and screens out archived rows (`archived_at !== null`) **without requiring `status='active'`**; builds email/phone/WhatsApp contact eligibility from fields; resolves route through filter allowlist `email`/`mobile`; collects general opt-in, SMS opt-in and guardian-authority values from filters and returns them separately as `opted_in`, `sms_opted_in`, `guardian_authority_present`. General opt-in and guardian authority require literal `true` (otherwise false). SMS opt-in is an explicit boolean override (`dzn_notification_student_sms_opted_in`: boolean `true`/`false` wins); an absent or non-boolean SMS value **inherits general opt-in**, so the projection can report `sms_opted_in=true` without an explicit SMS-specific opt-in. Calculates `resolvable` from route + contact availability + encrypted envelope; returns HMAC digests, contact expiry now+900, timezone/locale; `recipientForBinding` maps claim invitation id to `student_id` then `recipient()`. | This is a read-only projection of recipient facts, not an active-status or delivery-eligibility authority: it does not reject inactive (non-archived) Student status and does not itself enforce consent/guardian gates on `resolvable`; the source docblock states external filters supply those authorities and downstream notification eligibility/handoff fails closed until configured. Uses filters `dzn_notification_student_route`, `dzn_notification_student_opted_in`, `dzn_notification_student_sms_opted_in`, `dzn_notification_student_guardian_authority`; HMAC digests via `NotificationSupport`. Projected facts remain distinct from the downstream handoff decision. `sms_opted_in` is projected as a separate fact, but the traced canonical dispatch/routing path does **not** evaluate an SMS-specific consent rule or `sms_opted_in`: `NotificationDispatchService.php:580–600` passes `subject_exists`, `bound_evidence`, `recipient_resolvable`, `recipient_opted_in`, `guardian_authority_present`, `suppressed`, `scheduled_for` and `subject_instant` to eligibility, `NotificationEligibility.php:146–152` evaluates those facts only, and `NotificationTransportRouter.php:23–33` checks the contact's `sms_eligible` flag and provider binding/routing rather than `sms_opted_in`. Channel-specific SMS consent enforcement remains an open WP-C2 boundary and is not claimed here. | Consumer interface between Core Student contact tables and notification engine (WP-C2); downstream notification eligibility/dispatch/handoff behavior is owned by WP-C2. Contrast `StudentAccountClaimNotificationSubjectReadModel`, which explicitly requires invitation/generation active, active slot, unexpired instant, and Student `status='active'` + unarchived. Runtime projection/filter behavior remains Phase 3. |
| `Core/Infrastructure/ReadModel/StudentAccountClaimNotificationSubjectReadModel.php:1–17` | Notification subject read port for aggregate `student_account_claim_invitation`; checks invitation/generation/active slot/student live state and builds reference digest. | Read-only join over `dzn_student_account_claim_invitations`, generations, students; null instant/timezone; HMAC digest via `NotificationSupport::salt()`. | Identity/claim storage is consumed by notification; claim lifecycle owned A1/D1 boundary per owner matrix. Tests: student-account-claim storage/notification contracts exist; not executed in this package's 13-test set. |

## 5. Identity, access and Support View boundary (03g plus direct verification)

The authoritative WordPress user/session remains the only authentication authority. `PermissionRegistry` is vocabulary, not a second authorization store; delegated access and staff access mutate WordPress role/user capabilities and audit to `dzn_platform_audit_events`.

| Component / source | Entry, auth and authority | Inputs/outputs and side effects | Dependencies, legacy/duplicate boundaries, tests and open runtime boundaries |
|---|---|---|---|
| `Core/Application/PermissionRegistry.php:1–318` | Registry maps module/area/action → capability and sensitive flag; `all/find/capabilitiesFor/permissionsForCapabilities/managedCapabilities/legacyAreaPermission`. | Actions map to existing WP capabilities; permissions without cap mapping are not grantable. Legacy aliases include `.edit` for teachers/students (`293–305`, not pure read-only); `administration.access.view`, `manage_roles`, `assign` and `administration.support.view` map `manage_options` (`215–226`); the `sensitive` flag is added from the action array (`245`) and marks `manage_roles`, `assign`, `support.view` but **not** `access.view`, so `sensitive` is confirmation metadata, not the admin-authority boundary. | No side effects. `capabilitiesFor()` is the capability-union helper (`258–265`), mapping permission keys to unique WP caps; `AccessRoleService::effective()` returns permission keys, not a capability union. Template/assignment validation and WP projection differ (see AccessRoleService/StaffAccessService): `saveRole` validates template keys and rejects administrative permissions, `saveAssignment` rejects only direct allow/deny keys while inherited template keys are resolved by `effective()`; `duplicateRole`/`setRoleActive` do not repeat template rejection; `StaffAccessService::syncCapabilities()` excludes `manage_options` from actual WordPress projection. Tests `permission-registry-unit.php` passed. `03g` exact baseline evidence retained. |
| `Core/Application/AccessRoleService.php:115–349` | Manages role templates and per-user assignment: option `dzn_access_roles_v1`, meta `dzn_access_role_assignment_v1`, primary admin option; requires `manage_options` for mutations; audits aggregate `delegated_access`. | Built-ins `full_administrator` (reserved) plus non-admin templates; `saveRole` validates name/permissions/protected role and rejects administrative permissions then stores/resyncs/audits; `duplicateRole` copies `validPermissions()` from source into an inactive template without calling `rejectAdministrativePermissions()` (`153–173`); `setRoleActive` toggles active and resyncs without `saveRole` validation (`175–185`); `saveAssignment` (`250–290`) silently filters unknown/inactive role IDs (`260–263`), explicitly rejects selecting `full_administrator` (`264–266`), validates direct `allow`/`deny` keys and rejects reserved/admin permissions in **direct allow/deny only** (`267–269`), writes assignment meta, then calls `effective()`. `effective()` (`207–247`) resolves active template permissions + direct allow − deny, intersect catalogue, returning **permission keys** (not a WP capability union), silently ignoring unknown/inactive role IDs; legacy unsaved assignments derive allow from held managed capabilities. `resyncRoleAssignments` and `storeRoles` project keys via `PermissionRegistry::capabilitiesFor()`. | `saveAssignment` computes `$desired = PermissionRegistry::capabilitiesFor($effective['permissions'])` and passes it with `$managed` (with `manage_options` removed, `278–279`) to `StaffAccessService::syncCapabilities()`, which removes `manage_options` from managed/desired before add/remove (`StaffAccessService:287–295`); this is the actual WP grant boundary. A template-inherited permission key can therefore remain in the effective permission list even when its `manage_options` capability is excluded from WordPress projection. `saveAssignment` rejects self/primary admin/administrator target; mutations require `manage_options`/`delegated_access_forbidden`; audit failure `delegated_access_audit_failed`. Observations: `duplicateRole` copies valid permissions without admin-permission rejection, and `setRoleActive` does not repeat template validation; inactive/unknown role IDs are silently filtered rather than explicitly refused (only `full_administrator` selection is explicitly refused); resync loop (up to 1000 users) has no batch transaction/lock and role stored before user loop; denial removes permission key but shared underlying WP capability retained by another permission is not recomputed; assignment catch restores prior meta without verifying persistence; audit failure occurs after caps/meta persistence with no rollback. |
| `Core/Application/StaffAccessService.php:209–444` | `apply()` and `syncCapabilities()` require `manage_options`; manages area/sensitive catalogue `AREAS`/`SENSITIVE` and meta `dzn_staff_access_grants_v1`; refuses self/administrator targets; audits `staff_access.updated`/`staff_access.role_assignment`. | Computes added/removed managed caps; `syncCapabilities()` removes `manage_options` from `$managed` and intersects desired with managed before capability projection (`287–295`), so delegated role assignment cannot project administrator capability; updates WP capabilities; verifies all managed capability states match desired (`staff_access_effective_grant_mismatch`); legacy `apply` restores managed caps + meta in catch, `syncCapabilities` restores managed caps only; none verify persisted restoration; audit uses HMAC `dzn_platform_audit_events` and throws `staff_access_audit_failed`/`unavailable` on failure. | WordPress capability storage is authoritative. Tests `staff-access-unit.php` passed. Runtime DB/audit/concurrency restoration boundaries open (Phase 3). |
| `Admin/Controller/Menu.php:43–131` (`03g`) | `map_meta_cap` filter maps navigation-only workspace caps to actor narrow caps or `do_not_allow`; menu registration uses `add_menu_page`/`add_submenu_page` capability-gated routes. | `get_userdata`; administrators map to `manage_options`; mapped narrow caps for Teacher/CoreWorkflow/Integration; else `do_not_allow`. | Defense-in-depth nav mapping, not authority replacement. Existing `02l` controller/auth evidence; D2 UI owner. Review `03g` lines for exact map. |
| `Admin/Controller/SupportViewController.php:1–165` (`03g`; renderers/handlers re-verified at direct lines `25–141`) | Registers admin_post handlers `dzn_support_view_start/end/mode` + `admin_notices`. **Form renderers:** `button()` Start form (`25–38`) returns empty unless `canStart()` and valid kind/id>=1; a missing/invalid return URL is normalized to empty (`safeReturnUrl`) and does **not** block form rendering; it emits POST nonce form. `exitForm()` (`40–49`) and `modeForm()` (`51–68`) emit their separate POST nonce forms directly (not gated by `canStart()`). **Start** (`handleStart` `71–102`): active context redirects to portal; if a switch cookie exists (signed format/HMAC, stale/expired or transient missing) calls `recover()` and redirects admin **before** any new-session gate; only the no-context/no-cookie path checks `canStart()` (403 on failure), `check_admin_referer(START)`, validates kind/id/return, calls `start()`. **End** (`handleEnd` `104–118`): checks `check_admin_referer(END)` only — does not recheck `manage_options`; active context uses safe return URL and `end($context)`; absent/expired context calls `end(null)` and redirects without actor restoration. **Mode** (`handleMode` `126–141`): checks nonce `MODE`, requires active context, checks stored operator `actor_id` with `user_can(actor, manage_options)` (403 otherwise), sanitizes mode and calls `setMode()`. | Starts real target WordPress session via service; forms carry nonces; no explicit HTTP-method guard in handlers; start returns sanitized error code on failure; notices escape fixed messages. | Auth boundaries are distinct: **new-session Start** requires `manage_options` via `canStart()` + nonce, but **Start recovery** (`handleStart:80–86`) runs first on any switch cookie and restores the operator session via `recover()` without `canStart()`/nonce; Mode requires active context + stored-operator `manage_options` + nonce; Exit requires nonce and valid/missing context handling, not an administrator capability recheck on the target session. Consumer views: `PeopleDirectoryView.php:153`, `TeacherWorkspaceView.php:106`, `AcademyTabView.php:1010`, `StudentWorkspaceController.php:93,139` (`03g`). Theme `theme/functions.php:25` loads `inc/support-view.php`; `theme/inc/routes.php:371–372,493,515,521` consumes context/resolver/records screens. |
| `Portals/SupportViewSessionService.php:1–401` (`03g` direct lines `125–200,267–345` here) | Constants TTL 1800s, cookie grace 300s, owner option `dzn_support_view_owner_user_id`, cookie `dzn_support_view_session`, transient prefix `dzn_support_switch_`; kinds Student/Teacher; modes `read_only`/`full`. `canStart/start/context/readCookie/writeCookie/end/recover/restoreActor/switchSession/setMode`; audit aggregate `support_view`. | `start`: first admin claims owner option (`canStart` allows any `manage_options` when owner absent — no lock/race protection), ends prior context, resolves active unarchived Teacher/Student with single active non-revoked principal link and nonempty uid/reference, creates random token/transient/signed cookie, calls `switchSession` (`267–272`) to set a separate WordPress target auth cookie, and sets the separate signed switch cookie via `writeCookie`/`storeCookie` (`291–298,331–344`) with its own browser `expires = context expires_at + grace`; cookie HMAC `wp_salt('auth')`, conditional secure/httponly/samesite Lax. `context` (`132–145`) reads `readCookie()`; **no switch cookie means `readCookie()` null → `context()` null**. `context` validates token/actor/transient/expiry/current WP user. `readCookie` validates signed format/HMAC (`302–315`) but **does not compare signed expiry to the server clock**. `end(context)` deletes transient, clears cookie, restores actor, audits; `end(null)` clears cookie only; `recover` (`182–193`) deletes stale transient if array, clears cookie, and restores actor from the signed cookie's actor; `restoreActor` (`279–286`) destroys the current target session when different and sets a WordPress auth cookie for the actor. | Real target session and separate switch cookie are client/browser-lifetime objects; session/cookie/DB/audit operations are not wrapped in a transaction/lock. **No-switch-cookie containment failure (distinct from Exit/recovery):** if the browser stops sending the switch cookie (its browser expiry/grace elapses or it is deleted) while the independently issued target WordPress auth cookie remains valid, `context()` returns null at `134–135` and the guard's no-context branch sees `hasSwitchCookie()==false` and returns (`SupportViewRequestGuard:37–45`) without restoring the operator, revoking the target session, or enforcing view restrictions; target continues as an ordinary authenticated target session. **Recovery trust boundary (separate from Exit failure):** `recover()` can re-establish an operator WordPress auth session from a signed switch cookie whose actor is embedded and whose signed expiry is not enforced by `readCookie`, even when the server-side transient/context is gone; it requires no surviving admin capability/nonce check on the recovery path. `handleEnd` on expired/missing context calls `end(null)` → target auth cookie remains (PROP-D1-03); that Exit failure does not run `recover()` and must be assessed separately from recovery/no-switch-cookie modes. `context` expiry/transient absence does not itself revoke target auth cookie; guard recovery only runs on subsequent non-exempt requests with a readable switch cookie. Audit best-effort catches `Throwable` in observed callers/session methods. |
| `Portals/SupportViewRequestGuard.php:21–82` (`03g` + direct) | `init` priority 0 enforcement; returns for WP_CLI/cron; early return on action in {START,END,MODE} (`32–35`) before context/method/path checks; otherwise if no context: if signed switch cookie → `recover()`/admin, else returns without restore/revocation/restriction (`37–45`); active view: read-only denies non-GET/HEAD/OPTIONS with audit+403; full mode records write before admission; admin paths redirect to portal except admin-ajax and full `admin-post.php`; permitted prefixes target portal + `/wp-content/`, `/wp-includes/`, `/wp-json/`, `/wp-admin/admin-ajax.php`, `/favicon.ico`, `/robots.txt`; other path denied. | Requests with `$_REQUEST['action']` equal to a support action bypass the guard on **all paths/methods**, not only admin-post. The separate admin-post handlers check their own nonces, with differing capability rules (Start `canStart()`/`manage_options`, Mode stored-actor `manage_options`, Exit nonce-only with no capability recheck); portal/state-changing endpoints receiving an exempt action parameter are not blocked by the read-only guard (PROP-D1-02). No context + no switch cookie is a separate containment gap: a still-valid target WordPress auth cookie is not revoked/restored and requests are no longer restricted (PROP-D1-03). Full mode records write before path admission; audit catches Throwable. | This guard is the read-only containment boundary described in source docblock; bypass is not per-capability recomputation and guard exemption is not a handler capability check. `03g` runtime closure pending; WordPress cookie/session-lifetime behavior must be tested in Phase 3; exact path/method checks source-verified. |
| `Portals/SupportViewPrincipalResolver.php:1–60` (`03g`; direct source re-verified) | Constructor requires valid kind, positive principal ID and positive WordPress user ID. `resolve(requiredKind)` rejects a mismatched required kind, then separately queries (a) the active, unarchived Teacher/Student row for nonempty `uid`/`reference_code` and (b) the matching active, non-revoked principal link for the stored `wordpress_user_id`/principal ID (Student `active_slot=1`, returning `linked_at`). It does not count all links; the single-active-link precondition belongs to `SupportViewSessionService::start()` (`76–95`). Errors `portal_principal_kind_not_permitted`/`portal_principal_unresolved`. | Read-only joins on `dzn_teachers`/`dzn_students` and principal link tables; no dynamic revalidation of context expiry/ownership beyond constructor-supplied IDs and stored link query. | Schema names/columns verified in base schema/principal migration; live DB runtime open. |
| Theme Support View helpers (`theme/inc/support-view.php`, `03g`) | Banner/mode/exit UI helpers consume context/resolver and record screens; theme context is presentation only. | No independent auth authority; relies on controller/session/guard. | D3 theme owner; reuse `03g` evidence, no duplicate theme re-read here. |

**Identity/access test references:** local `permission-registry-unit.php`, `delegated-access-unit.php`, `staff-access-unit.php`, `support-view-contract.php`, `support-view-unit.php`, `teacher-principal-role-backfill-contract.php`, `teacher-principal-role-backfill-unit.php` passed native PHP 8.3.35 (exact output in PR checks). Existing `03g` four-test run at prior baseline (`support-view-contract`, `support-view-unit`, `permission-registry-unit`, `delegated-access-unit`) passed. Open runtime items remain exactly those in `03g`: live cookie/session switching and restoration, cookie max-age vs signed expiry/transient, stale-cookie recovery/owner claim race, full-access write admission/audit ordering, role resync concurrency/partial failure, audit failure after mutation, denied shared-capability semantics, principal queries against schema. No runtime/WordPress cookie/DB/concurrency parity claimed.

## 6. New potential findings (proposed, not entered in findings register)

| Proposed ID | Candidate severity | Source evidence | Why it matters / required follow-up | Disposition |
|---|---|---|---|---|
| `PROP-D1-01` | P1/P2 (data/availability; coordinator to classify) | `platform/delnavazan-platform.php:55–60` calls `Migrator::maybe_upgrade()` only when option != `'66'`. `Migrator.php:680` executes `update_option(self::OPTION, DZN_PLATFORM_SCHEMA_VERSION, false)` after the `001–040,042` numbered loop and separate `041` pre-pass, before `043–103` (`686+`). `Migrator.php:661` fast-path predicate checks option `'66'` plus the later completion subset (`043–103`, skipping `053`, including `093`/dual `099`) and no reoffer repair; `verify_current_schema()` checks its own required list (omits `041`, `053`, `093`), so the predicate is not an all-markers check. Verification call order differs: `041` pre-pass (`671`) calls `install_teacher_principal_projection_repair()`, which verifies at `1302` before marker write (`672–673`), and `093` verifies inside install (`1319`) before marker; their markers establish inline verification (with later re-verification for `041` at `649`/`1749`). By contrast `094`–`096` and `099_booking_waiting_list` record `COMPLETED` (`891,895,899,911`) before their dedicated verifiers run only at final apply sequence `938`; fast-path `verify_current_schema()` calls waiting-list verifier but not `094`–`096` verifiers. Bootstrap won't invoke `maybe_upgrade()` when option is `'66'`. | A failure/crash in `043–103` leaves schema version `'66'` with missing migrations; subsequent normal requests skip upgrade/verification and can run against partial schema. Also concurrent request that fails `add_option(LOCK)` returns silently on line `665` while migrations are in progress and does not wait/fail closed. Marker/verifier inconsistency means marker-before-final cases (`094`–`096`/`099_booking_waiting_list`) do not prove dedicated verifier execution at marker time, and fast path never repeats `094`–`096` dedicated verifiers; inline `041`/`093` verify before marker but have differing later re-verification. Required follow-up: make version marker advance only after all required migrations verify (or gate bootstrap on completion marker/failed state), split/align fast-path predicate vs verifier required lists and ensure verifier-before-marker or explicit fast-path re-verification, and review lock contention/lease behavior; add runtime fault-injection test. | Proposed to coordinator; no code change in Phase 1; not in `08-AUDIT-FINDINGS.md`. |
| `PROP-D1-02` | P1/P2 (security boundary) | `Core`/Portal `SupportViewRequestGuard.php:25–35`: reads `$_REQUEST['action']`, sanitizes key, returns immediately when action equals `dzn_support_view_start`, `dzn_support_view_end` or `dzn_support_view_mode`, before context, read-only method denial, admin-path redirect or path allowlist (`37–64`). Handlers check their action-specific nonces (Start/Mode capability checks as mapped above; Exit nonce-only), but guard exemption is not scoped to `admin-post.php`, POST or controller callback. | During a read-only Support View (real target WordPress session), a state-changing request to any portal/plugin route carrying an exempt `action` parameter bypasses the read-only denial/path enforcement; if routed to a non-support handler accepting `action`, it may execute as target. Required follow-up: scope bypass to exact admin-post handler request/method/controller or exempt only inside handler after nonce/capability checks; add runtime HTTP guard tests for all paths/methods/action collisions. | Proposed to coordinator; severity/runtime exploitability Phase 3/4 verification; not in `08-AUDIT-FINDINGS.md`. |
| `PROP-D1-03` | P1/P2 (security/session containment) | `SupportViewSessionService::context()` lines `132–145` returns null when record expired/absent or current user mismatch; `end()` lines `166–171` with null context only clears switch cookie and does not call `restoreActor()`. `SupportViewController::handleEnd` (`platform/src/Admin/Controller/SupportViewController.php:104–118`, specifically `107–112`) checks the END nonce, sees null context, calls `end(null)` and redirects; `SupportViewRequestGuard` exempts end action (`33–35`), so its normal `recover()` path (`41–43`) does not run. Browser continues authenticated as target after Exit when view expired/transient gone; read-only guard also no longer applies once switch cookie cleared/context absent. **No-switch-cookie containment gap:** switch cookie has its own browser expiry `expires_at + grace` (`writeCookie:291–298`, `storeCookie:331–344`) while target auth cookie is issued independently (`switchSession:267–272`); if browser stops sending switch cookie while target auth cookie remains valid, `context()` is null and guard's no-context/no-switch-cookie branch (`37–45`) returns without restoring/revoking target or enforcing restrictions. **Separate existing recovery path:** `handleStart:80–86` and guard `38–43` call `recover()` from a signed switch cookie (with no `canStart()`/nonce gate) and can restore an operator auth session from the cookie actor even when server-side transient/context is gone; `readCookie` does not enforce signed expiry against server time. That recovery trust boundary is recorded separately from the Exit failure and no-switch-cookie gap. | Operator can believe Support View ended or expired while target session remains authenticated outside read-only containment, defeating read-only containment/audit expectations. Required follow-up for Exit: end/destroy the target session when the server-side context is expired/missing; before restoring administrative access require trusted server-side operator-session evidence or explicit reauthentication — a client-held signed switch cookie alone must not re-establish an administrator session. Separately carry the no-switch-cookie target-session containment case (browser cookie lifetime independent of target auth session; guard returns without revocation/restriction) and recovery cookie trust/expiry model into coordinator/Phase 3 follow-up. Test browser switch-cookie expiry/deletion, transient deletion, Exit and recovery flows against real WordPress auth cookies. | Proposed to coordinator; runtime cookie/session verification Phase 3/4; not in `08-AUDIT-FINDINGS.md`. |

**Additional source observations (not promoted to potential findings without coordinator/targeted runtime work):** (a) `AccessRoleService::saveRole`/`resyncRoleAssignments` stores role before looping users and lacks batch rollback/lock; `duplicateRole` and `setRoleActive` bypass parts of `saveRole` validation; per-user capability restoration attempts in `AccessRoleService`/`StaffAccessService` are not verified and post-mutation audit failures can leave persisted state without rollback; `saveAssignment` silently filters unknown/inactive role IDs while explicitly refusing only `full_administrator` selection. (b) `PermissionRegistry::capabilitiesFor($effective['permissions'])` unions capabilities after denied permission keys are removed; denying one permission does not revoke a shared WP capability still required by another granted permission, and a template-inherited permission key can remain in `effective()` while `StaffAccessService` excludes its `manage_options` capability from WordPress projection; confirm intended semantics. (c) Support View owner claim uses non-atomic read-then-update; audit failures in session paths are caught best-effort and may not surface; `readCookie` validates signature/format but not expiry itself. (d) `BaseRepository` transactions use raw `START TRANSACTION`/`COMMIT`/`ROLLBACK` without nesting/savepoints; `Creator` only retries UID collisions outside caller-owned transactions; `CoreDatasetReadinessService::recordCorrection` computes max sequence +1 without an explicit lock/transaction. (e) `Migrator::ensure_capabilities()` mutates role capabilities/options incrementally without a transaction; failures can leave partial marker/capability state (repairable on next activation/upgrade, but worth fault-injection coverage). (f) `Migrator` migration bodies for domain schemas are mapped structurally here; detailed domain integrity remains with owning packages and Phase 3 runtime suites.

## 7. Legacy / duplicate and boundary reconciliation

- **Authentication/session authority:** WordPress users/sessions remain authoritative. Support View is a bounded real target session with read-only/full guard, not a second authentication store; delegated roles/staff access are policy layers writing WordPress capabilities, not parallel ACLs. Any observed guard or closure defect above is tracked as a potential finding, not a closure claim.
- **Permission vocabulary:** legacy `teachers.edit` / `students.edit` aliases in `PermissionRegistry` (`293–305`) map to edit-class capabilities and must not be treated as read-only; `administration.access.view` maps `manage_options` but is not marked `sensitive`, while `administration.access.manage_roles`, `administration.access.assign` and `administration.support.view` are marked `sensitive` (`215–226,245`); `sensitive` is confirmation metadata, while `manage_options` capability is the authority boundary. Template validation, assignment validation, permission resolution and WordPress projection are distinct: `saveRole` rejects administrative template permissions; `saveAssignment` filters unknown/inactive role IDs silently, explicitly refuses `full_administrator`, and rejects reserved/admin permissions only in **direct allow/deny inputs**; `duplicateRole`/`setRoleActive` do not repeat template rejection; `effective()` resolves inherited plus direct **permission keys** (not a capability union); `PermissionRegistry::capabilitiesFor()` maps those keys to a capability union; and `StaffAccessService::syncCapabilities()` removes `manage_options` from managed/desired before WordPress projection so an inherited key can remain visible in `effective()` while its `manage_options` capability is excluded. `Menu::mapMetaCap` is navigation defense-in-depth; direct controller capability checks remain authoritative.
- **Configuration:** `ConfigurationRuntime` is a read/presentation consumer; draft/preview/publish authority and history/audit remain `ConfigurationService`/admin controller in `03d`. No second config store introduced by runtime.
- **Migration/schema:** single `Migrator` runner owns all migrations `001–103`; initial identity tables and later domain tables are one schema contract. Domain schema details are not duplicated here. `verify_current_schema()` is the fast-path verifier (`661`), while the apply path uses per-migration verifiers plus the final verifier sequence at `938`; the verifier set is not a universal fail-closed guarantee because the bootstrap version gate can bypass `maybe_upgrade()` when the option is already `'66'` (`PROP-D1-01`). No separate migration runner/container found.
- **Base/shared helpers vs domain logic:** `BaseRepository`, `Creator`, `Normalizer`, `Identifier`, `PersianCalendar` and `ConfigurationRuntime` are shared seams; domain authority classes (finance, booking, notification, etc.) remain owned by their packages. `Core/Support` hardcoded brand/design tokens are public constants, not configuration or secrets.
- **Bootstrap duplicates/legacy:** no alternate bootstrap or central DI container found under `platform/src/Core`; constructor injection is used at the composition root and inside services, so the boundary is “no central container/static registration is primary,” not “no constructor injection.” Domain legacy paths (e.g., legacy `LessonService`/`LessonScheduleService`, direct/legacy creation flows) are owned by A1/B1 per `03a`/`03h`; this package only confirms bootstrap/DI registration does not introduce a second authority.

## 8. Consumer interfaces recorded as boundaries only

- **Bootstrap → domain/admin/portal/worker:** `platform/delnavazan-platform.php:92–207` invokes registered controllers/services/workers; their hooks, nonce/capability checks, side effects and transaction boundaries are owned by D2/A1/B1/C1/C2/C3/D5 and their annexes.
- **REST/webhooks:** lines `209–219`, `228–229` attach controllers; Stripe/Meta signatures, Log in/rate limits, booking CSRF/nonces and checkout semantics are external/domain boundaries (`02a`/`02b` and domain annexes).
- **Core status/config consumers:** theme uses `ConfigurationRuntime::register()` (D3); `ConfigurationCatalogue/Service/Validator/Repository` are already evidenced in `03d`; admin controller/publish authority remains the configuration/admin boundary per register.
- **Legal-policy provisioning consumer:** WP-CLI `Admin/Cli/LegalPagesCommand.php:16–19,34–40` registers `wp dzn-legal` and calls `Core/Application/LegalPageProvisioner::provisionDrafts($options)` for draft-only provisioning; provisioning creates/updates unpublished policy drafts and never publishes. Legal/public source ownership is WP-D3; the CLI entry is recorded as the consumer boundary (WP-D5/D3), not WP-A1.
- **Portal/Support View consumers:** admin views emit `SupportViewController::button()` only under `canStart()`; theme helpers consume session context and record screens; principal resolver reads identity/link tables. Theme/portal implementation remains D2/D3.
- **Read-model ports:** `StudentNotificationRecipientReadModel` and `StudentAccountClaimNotificationSubjectReadModel` implement notification ports; notification delivery/rule behavior and student claim lifecycle remain C2/A1 boundaries.
- **Worker/health/diagnostics:** `WorkerHealthService` and Core diagnostics classes are assigned D5/D2; bootstrap attaches their registration only.
- **Production/host baseline:** schema 66 / PHP/WP/DB provider runtime state and host fields are A-11/Phase 3/4/9 boundaries per `PROGRAMME-STATUS.md` and `03g`; no live state verified here.

## 9. Core class ownership assignment (625 files at baseline)

All `platform/src/Core/**/*.php` files (625) were enumerated from the worktree and assigned to one owner subsystem. D1 read/reused evidence for its 24 shared files; the remaining 601 files are excluded from WP-D1 source audit and assigned to the owning work package. Counts and deterministic mapping are reproduced in the appendix so every class is accounted for without claiming another worker's source closure. Owner reconciliation corrects initial/independent-review draft routing: canonical lesson delivery family (`CanonicalLessonDelivery*`, including `CanonicalLessonDeliveryRepository`) and `BookingCoordinationNotificationRepository` are **WP-C2** class-delivery/notification scope; `CheckoutSessionRepository` and `IntroPaymentRepository` are **WP-B1** payment-internals scope; root `DiagnosticsService`/`DiagnosticsReadService`, `CoreStatusRepository`, `Application/Diagnostics/**` and `SupportBundleService` form the consistent **WP-D5** diagnostics/tooling cluster; `LegalPageProvisioner` is **WP-D3** public/legal source, with `Admin/Cli/LegalPagesCommand.php` recorded as its WP-CLI provisioning consumer boundary (draft-only provisioning, never publishes; publication remains explicit human action).

| Owner package | Files | Scope of assignment |
|---|---:|---|
| WP-D1 | 24 | `Core/Support/**` (7), `Core/Configuration/**` (6; `03d` + runtime read), `Core/Infrastructure/Migration/Migrator.php` (1), `Core/Infrastructure/ReadModel/**` (2), `BaseRepository` + `PersistenceException` (2), `PermissionRegistry`, `AccessRoleService`, `StaffAccessService`, `Creator`, `Normalizer`, `CoreDatasetReadinessService` (6). |
| WP-A1 | 269 | Booking/enrolment/scheduling/post-intro/direct-term/teacher/student lifecycle, induction, booking-request/auth-identity domain services, and non-finance/non-notification/non-provider/non-delivery/non-diagnostics/non-legal Core repositories; attendance, provider-evidence attendance actor, canonical class delivery and teacher delivery fallback are assigned to WP-C2, payments to WP-B1, diagnostics to WP-D5, public legal provisioning to WP-D3. |
| WP-B1 | 175 | `Application/Finance/**`, `Application/PaymentExecution/**`, `Application/Checkout/**`, commercial/payment/collection/refund/instalment/statement/teacher-rate/pricing/cashbook classes and repositories (including `CheckoutSessionRepository`, `IntroPaymentRepository`), provider-neutral payment adapters/readiness. |
| WP-C2 | 84 | Notification engine/templates/rules/transports/recipients/outbox/repositories (including `BookingCoordinationNotificationRepository`), classroom/attendance/class-delivery application classes (including `CanonicalLessonDelivery*`, `CanonicalLessonDeliveryRepository`, `ProviderEvidenceSystemActor` and `TeacherDeliveryConfirmationService`) and notification repositories. |
| WP-C3 | 25 | `Application/Recording/**`, recording/withdrawal/authorization/playback application classes, consent lifecycle/registry/policy/services and consent ports. |
| WP-C1 | 15 | `ProviderIntegration*`, `ProviderEvent*`, `ProviderReferenceVault`, `Integration*` application classes, provider ports (`ProviderCalendarPort`, `ProviderMeetingPort`, `ProviderOAuthPort`, `ProviderEventNormalizer`), provider integration repositories. |
| WP-D2 | 18 | `Application/GodMode/**` (15), People directory application classes (2), `PortalOwnerReadPorts` (1); admin/portal UI consumers. |
| WP-D3 | 1 | `LegalPageProvisioner` (public legal-policy draft provisioning; CLI entry `Admin/Cli/LegalPagesCommand.php` recorded as boundary); legal/public source belongs WP-D3. |
| WP-D5 | 14 | `Application/Diagnostics/**` (9; diagnostics/worker-health seams including `WorkerHealthService`), root `DiagnosticsReadService`, `DiagnosticsService`, `CoreStatusRepository`, `SupportBundleService`, `PlatformOutboxDispositionRepository`; deployment/worker/diagnostics boundaries. |
| **Total** | **625** | No unassigned file. |

Mapping is deterministic by exact path/special-file rules and ordered class-prefix families (see appendix); where a domain/non-D1 boundary is ambiguous, the owning work package is the coordinator-assigned subsystem above, not WP-D1. `StudentAccountClaim*`/principal identity lifecycle classes outside the two D1 read models are assigned to WP-A1; Support View and access-role files under `Portals/**`/`Admin/**` are D1 identity scope as recorded in §5.

## 10. Validation, environment and reviewer handoff

- Environment: host/native PHP `8.3.35` (no Docker available), macOS worktree; `tools/ci/check.sh doctor` matched expected PHP 8.3 + extensions; 1,952 tracked PHP files. No container parity, MariaDB/WordPress runtime, browser/cookie/session, provider or production parity claimed.
- Commands/results: `tools/ci/check.sh doctor` OK; `tools/ci/check.sh contracts` over the 13 tests listed in the checkpoint returned `OK 13 contract(s)`; final `tools/ci/check.sh lint` (`php -l` tracked PHP + `git diff --check` worktree/index/base...HEAD), `git diff --check`, and `git diff --quiet abd3f1eafc9d29c87611e2299e6ce643ceafbfa0 -- docs/engineering/orp/08-AUDIT-FINDINGS.md` are run before push and recorded in PR metadata.
- No application/test/migration/config/workflow or shared-doc file modified; only this owned document. No secrets/credentials/PII added; source references only. No existing findings closed.
- Reviewer handoff: exact-head preflight (canonical root, no-follow symlink/special-file scans excluding `.git`, full status, config hashes, whitespace, sanitized diff/commit metadata/checks) and independent read-only native review are supplied in PR metadata/body by the worker; this package commit does not claim an independent verdict for its own SHA. Reviewer attempt/child IDs, deadline, verdict and disposition live in the PR metadata/coordinator register.

## 11. Proposed coordinator shared-document deltas (not applied by worker)

1. `08-AUDIT-FINDINGS.md` / findings register: triage `PROP-D1-01` (schema partial-upgrade skip + fast-path predicate/verifier marker mismatch), `PROP-D1-02` (Support View guard action-name bypass), `PROP-D1-03` (Support View expired-context Exit leaves target session; separate no-switch-cookie live-target containment gap; recovery cookie trust/expiry model) and assign IDs/severity/owner/exit criteria after independent review. Carry no-switch-cookie and real WordPress session-lifetime verification into Phase 3/coordinator follow-up. Do not mark any existing finding closed.
2. `17-PHASE1-COVERAGE-REGISTER.md`: record WP-D1 package evidence path, Core 625/625 owner assignment, D1 24 shared files read/reused, bootstrap/migration/schema/base/shared-helper/identity map complete at source scope; runtime/Docker/MariaDB/cookie/provider/host verification remains §5/Phase 3/4/9; note three potential findings and proposed deltas.
3. `03-ARCHITECTURE-MAP.md`: add C-02/C-03 bootstrap composition root (static `::register()` wiring, no DI container), migration runner/lock contract and pointer to WP-D1; keep domain owner boundaries unchanged.
4. `PROGRAMME-STATUS.md`: update WP-D1 checkpoint/PR status only after coordinator validation/review/merge; leave phase/gate counts and existing findings counts unchanged by this source-only package.

## Appendix A — Complete `platform/src/Core/**` owner manifest (625 files)

Generated from the exact worktree file list at baseline `abd3f1eafc9d29c87611e2299e6ce643ceafbfa0`; grouped by owner package. This is the completeness assignment record required by register §4.4.4 WP-D1 exit criteria.

### WP-D1 (24 files)

- `platform/src/Core/Application/AccessRoleService.php`
- `platform/src/Core/Application/CoreDatasetReadinessService.php`
- `platform/src/Core/Application/Creator.php`
- `platform/src/Core/Application/Normalizer.php`
- `platform/src/Core/Application/PermissionRegistry.php`
- `platform/src/Core/Application/StaffAccessService.php`
- `platform/src/Core/Configuration/ConfigurationCatalogue.php`
- `platform/src/Core/Configuration/ConfigurationRepositoryInterface.php`
- `platform/src/Core/Configuration/ConfigurationRuntime.php`
- `platform/src/Core/Configuration/ConfigurationService.php`
- `platform/src/Core/Configuration/ConfigurationValidator.php`
- `platform/src/Core/Configuration/WordPressConfigurationRepository.php`
- `platform/src/Core/Infrastructure/Migration/Migrator.php`
- `platform/src/Core/Infrastructure/ReadModel/StudentAccountClaimNotificationSubjectReadModel.php`
- `platform/src/Core/Infrastructure/ReadModel/StudentNotificationRecipientReadModel.php`
- `platform/src/Core/Infrastructure/Repository/BaseRepository.php`
- `platform/src/Core/Infrastructure/Repository/PersistenceException.php`
- `platform/src/Core/Support/BrandIdentity.php`
- `platform/src/Core/Support/CalendarPreference.php`
- `platform/src/Core/Support/CommunicationDesignTokens.php`
- `platform/src/Core/Support/CustomizerPreviewGuard.php`
- `platform/src/Core/Support/Identifier.php`
- `platform/src/Core/Support/PersianCalendar.php`
- `platform/src/Core/Support/SeasonalBranding.php`

### WP-A1 (269 files)

- `platform/src/Core/Application/AcademyClassCommandService.php`
- `platform/src/Core/Application/AcademyClassDetailReadService.php`
- `platform/src/Core/Application/AcademyClock.php`
- `platform/src/Core/Application/AcademyCoverageAnalyzer.php`
- `platform/src/Core/Application/AcademyCoverageReadService.php`
- `platform/src/Core/Application/AcademyDashboardReadService.php`
- `platform/src/Core/Application/AcademyDemandWindowRule.php`
- `platform/src/Core/Application/AcademyIntroCommandService.php`
- `platform/src/Core/Application/AcademyJourneyReadService.php`
- `platform/src/Core/Application/AcademyQuickActionService.php`
- `platform/src/Core/Application/AcademySnapshotReadService.php`
- `platform/src/Core/Application/AcademyTabReadService.php`
- `platform/src/Core/Application/AcademyTableSort.php`
- `platform/src/Core/Application/AcademyTermProgress.php`
- `platform/src/Core/Application/AcceptanceIdempotency.php`
- `platform/src/Core/Application/AccountRemovalDiscoveryService.php`
- `platform/src/Core/Application/AdministratorAgreementService.php`
- `platform/src/Core/Application/AdministratorBookingMatchService.php`
- `platform/src/Core/Application/AdministratorCourseRepairService.php`
- `platform/src/Core/Application/AdministratorIntroBookingService.php`
- `platform/src/Core/Application/ArchiveService.php`
- `platform/src/Core/Application/AvailabilityLocalTime.php`
- `platform/src/Core/Application/Booking/TeacherBookingPriorityService.php`
- `platform/src/Core/Application/BookingAccountAuthenticationException.php`
- `platform/src/Core/Application/BookingAccountIdentityConflict.php`
- `platform/src/Core/Application/BookingAccountPasswordException.php`
- `platform/src/Core/Application/BookingAllocationService.php`
- `platform/src/Core/Application/BookingAvailabilityAssessmentService.php`
- `platform/src/Core/Application/BookingAvailabilityPolicy.php`
- `platform/src/Core/Application/BookingAvailabilityPreviewService.php`
- `platform/src/Core/Application/BookingContention.php`
- `platform/src/Core/Application/BookingContentionException.php`
- `platform/src/Core/Application/BookingDayAvailabilityService.php`
- `platform/src/Core/Application/BookingJourneyReadService.php`
- `platform/src/Core/Application/BookingLeadTimeException.php`
- `platform/src/Core/Application/BookingLeadTimePolicy.php`
- `platform/src/Core/Application/BookingOfferRetirementService.php`
- `platform/src/Core/Application/BookingProvisioningRecoveryRule.php`
- `platform/src/Core/Application/BookingRecoveryAuditService.php`
- `platform/src/Core/Application/BookingRequestIdempotency.php`
- `platform/src/Core/Application/BookingRequestInstrumentEnrolmentException.php`
- `platform/src/Core/Application/BookingRequestMatchAssessmentService.php`
- `platform/src/Core/Application/BookingRequestPrivacyService.php`
- `platform/src/Core/Application/BookingRequestRateLimitException.php`
- `platform/src/Core/Application/BookingRequestSlotConflictException.php`
- `platform/src/Core/Application/BookingRequestSubmissionService.php`
- `platform/src/Core/Application/BookingRequestValidationService.php`
- `platform/src/Core/Application/BookingStudentAccountService.php`
- `platform/src/Core/Application/BookingTeacherDeliveryService.php`
- `platform/src/Core/Application/BookingTeacherOccupancyReadService.php`
- `platform/src/Core/Application/BookingTeacherResponseService.php`
- `platform/src/Core/Application/BookingTeacherWorkloadService.php`
- `platform/src/Core/Application/CanonicalAcademyObligationService.php`
- `platform/src/Core/Application/CanonicalAcademyObligationValidator.php`
- `platform/src/Core/Application/CanonicalContinuationCapacityAuthority.php`
- `platform/src/Core/Application/CanonicalContinuationIdempotency.php`
- `platform/src/Core/Application/CanonicalContinuationReadService.php`
- `platform/src/Core/Application/CanonicalContinuationRule.php`
- `platform/src/Core/Application/CanonicalContinuationService.php`
- `platform/src/Core/Application/CanonicalContinuationValidator.php`
- `platform/src/Core/Application/CanonicalEnrolmentLifecycleIdempotency.php`
- `platform/src/Core/Application/CanonicalEnrolmentLifecycleService.php`
- `platform/src/Core/Application/CanonicalEnrolmentLifecycleValidator.php`
- `platform/src/Core/Application/CanonicalLessonAuthorityService.php`
- `platform/src/Core/Application/CanonicalLessonAuthorityValidator.php`
- `platform/src/Core/Application/CanonicalLessonCompletionPolicy.php`
- `platform/src/Core/Application/CanonicalLessonIdempotency.php`
- `platform/src/Core/Application/CanonicalLessonIssueReadService.php`
- `platform/src/Core/Application/CanonicalLessonPortalCapabilityOwner.php`
- `platform/src/Core/Application/CanonicalLessonScheduleGuard.php`
- `platform/src/Core/Application/CanonicalLessonScheduleIdempotency.php`
- `platform/src/Core/Application/CanonicalLessonScheduleReadService.php`
- `platform/src/Core/Application/CanonicalLessonScheduleService.php`
- `platform/src/Core/Application/CanonicalLessonScheduleValidator.php`
- `platform/src/Core/Application/CanonicalStandardClassCreationService.php`
- `platform/src/Core/Application/CanonicalStudentEnrolmentPortalReadPort.php`
- `platform/src/Core/Application/CanonicalTeacherOccupancyReadService.php`
- `platform/src/Core/Application/CanonicalTermAuthorityService.php`
- `platform/src/Core/Application/CanonicalTermIdempotency.php`
- `platform/src/Core/Application/CanonicalTermReadService.php`
- `platform/src/Core/Application/CatalogueReconciliationService.php`
- `platform/src/Core/Application/CatalogueService.php`
- `platform/src/Core/Application/ConfirmedIntroBookingReadPort.php`
- `platform/src/Core/Application/ConfirmedIntroBookingReadService.php`
- `platform/src/Core/Application/ContinuationCapacityConflictException.php`
- `platform/src/Core/Application/CoordinationBlockerAssessment.php`
- `platform/src/Core/Application/CoordinationCapabilities.php`
- `platform/src/Core/Application/CoordinationCaseService.php`
- `platform/src/Core/Application/CoordinationWorkspaceReadService.php`
- `platform/src/Core/Application/CoreReadService.php`
- `platform/src/Core/Application/DeclineBookingRequestService.php`
- `platform/src/Core/Application/DirectEnrolmentIdempotency.php`
- `platform/src/Core/Application/DirectEnrolmentService.php`
- `platform/src/Core/Application/DirectTermActivationService.php`
- `platform/src/Core/Application/DirectTermContinuationService.php`
- `platform/src/Core/Application/DirectTermProvisioningService.php`
- `platform/src/Core/Application/DirectTermSystemActor.php`
- `platform/src/Core/Application/EnrolmentApplicabilityService.php`
- `platform/src/Core/Application/EnrolmentConversionAssessment.php`
- `platform/src/Core/Application/EnrolmentConversionIdempotency.php`
- `platform/src/Core/Application/EnrolmentConversionReadinessService.php`
- `platform/src/Core/Application/EnrolmentConversionService.php`
- `platform/src/Core/Application/EnrolmentDeskReadService.php`
- `platform/src/Core/Application/EnrolmentService.php`
- `platform/src/Core/Application/EnrolmentServiceAreaService.php`
- `platform/src/Core/Application/EnrolmentWorkspaceReadService.php`
- `platform/src/Core/Application/ExceptionService.php`
- `platform/src/Core/Application/FinalAcceptanceIdempotency.php`
- `platform/src/Core/Application/FinalAcceptanceService.php`
- `platform/src/Core/Application/HistoricalEnrolmentImportService.php`
- `platform/src/Core/Application/HistoricalEnrolmentRetirementService.php`
- `platform/src/Core/Application/IdempotencyConflictException.php`
- `platform/src/Core/Application/Induction/TeacherInductionCurriculum.php`
- `platform/src/Core/Application/Induction/TeacherInductionService.php`
- `platform/src/Core/Application/InstrumentCoverageClockAnalyzer.php`
- `platform/src/Core/Application/InstrumentCoverageClockReadService.php`
- `platform/src/Core/Application/InstrumentCoverageGapList.php`
- `platform/src/Core/Application/InstrumentCoverageMetrics.php`
- `platform/src/Core/Application/InstrumentCoverageUnknownData.php`
- `platform/src/Core/Application/InstrumentCoverageWeek.php`
- `platform/src/Core/Application/InstrumentIntroCourseDefaultService.php`
- `platform/src/Core/Application/IntroCancellationRedirect.php`
- `platform/src/Core/Application/IntroLessonLifecycleService.php`
- `platform/src/Core/Application/IntroLessonOutcomeProjection.php`
- `platform/src/Core/Application/IntroNoShowReversalService.php`
- `platform/src/Core/Application/IntroRecurringSlotOverridePolicy.php`
- `platform/src/Core/Application/IntroStudentNoShowService.php`
- `platform/src/Core/Application/LessonOperationsReadService.php`
- `platform/src/Core/Application/LessonReplacementSystemActor.php`
- `platform/src/Core/Application/LessonRescheduleService.php`
- `platform/src/Core/Application/LessonRescheduleStore.php`
- `platform/src/Core/Application/LessonRescheduleSystemActor.php`
- `platform/src/Core/Application/LessonScheduleService.php`
- `platform/src/Core/Application/LessonService.php`
- `platform/src/Core/Application/MlDatasetEligibilityPolicy.php`
- `platform/src/Core/Application/MlDatasetEligibilityService.php`
- `platform/src/Core/Application/OwnerFollowupAuthority.php`
- `platform/src/Core/Application/OwnerFollowupReadService.php`
- `platform/src/Core/Application/PostIntroActivationService.php`
- `platform/src/Core/Application/PostIntroAttentionReadService.php`
- `platform/src/Core/Application/PostIntroContinuationService.php`
- `platform/src/Core/Application/PostIntroCourseContinuity.php`
- `platform/src/Core/Application/PostIntroEnrolmentResumeService.php`
- `platform/src/Core/Application/PostIntroFeedbackRule.php`
- `platform/src/Core/Application/PostIntroFeedbackService.php`
- `platform/src/Core/Application/PostIntroFulfilmentReadService.php`
- `platform/src/Core/Application/PostIntroPlanQuoteService.php`
- `platform/src/Core/Application/PostIntroPreparationService.php`
- `platform/src/Core/Application/PostIntroRecoveryService.php`
- `platform/src/Core/Application/PostIntroSystemActor.php`
- `platform/src/Core/Application/PrincipalInvitationReadService.php`
- `platform/src/Core/Application/PrincipalInvitationService.php`
- `platform/src/Core/Application/ProposalAcceptanceService.php`
- `platform/src/Core/Application/ProposalFamilyAlreadyAcceptedException.php`
- `platform/src/Core/Application/ProposalIdempotency.php`
- `platform/src/Core/Application/ProposalService.php`
- `platform/src/Core/Application/PublicBookingOptionsReadService.php`
- `platform/src/Core/Application/RecoveryReadService.php`
- `platform/src/Core/Application/RecoveryService.php`
- `platform/src/Core/Application/RecurringEnrolmentReadService.php`
- `platform/src/Core/Application/RecurringEnrolmentService.php`
- `platform/src/Core/Application/RecurringIdempotency.php`
- `platform/src/Core/Application/RecurringIntegrity.php`
- `platform/src/Core/Application/RecurringProtectionReadService.php`
- `platform/src/Core/Application/RecurringProtectionService.php`
- `platform/src/Core/Application/RecurringRule.php`
- `platform/src/Core/Application/RecurringSupport.php`
- `platform/src/Core/Application/RenewalCycleReadService.php`
- `platform/src/Core/Application/RenewalCycleService.php`
- `platform/src/Core/Application/RequestedTimeNormalizer.php`
- `platform/src/Core/Application/SkipIntroBookingService.php`
- `platform/src/Core/Application/StudentAcceptanceAuthorityReadService.php`
- `platform/src/Core/Application/StudentAcceptanceAuthorityService.php`
- `platform/src/Core/Application/StudentAccountClaimInvitationService.php`
- `platform/src/Core/Application/StudentAccountClaimNotificationGuard.php`
- `platform/src/Core/Application/StudentAccountClaimNotificationService.php`
- `platform/src/Core/Application/StudentAccountClaimValidationService.php`
- `platform/src/Core/Application/StudentAccountResetService.php`
- `platform/src/Core/Application/StudentAdministrationService.php`
- `platform/src/Core/Application/StudentAdultAttestationRecoveryService.php`
- `platform/src/Core/Application/StudentIdentityResolutionService.php`
- `platform/src/Core/Application/StudentOccupancyAuthority.php`
- `platform/src/Core/Application/StudentProfileSelfServiceService.php`
- `platform/src/Core/Application/StudentService.php`
- `platform/src/Core/Application/StudentWorkspaceFilters.php`
- `platform/src/Core/Application/StudentWorkspaceReadService.php`
- `platform/src/Core/Application/TeacherAbsenceAttentionReadService.php`
- `platform/src/Core/Application/TeacherAcceptingStateService.php`
- `platform/src/Core/Application/TeacherAssignmentAssessment.php`
- `platform/src/Core/Application/TeacherAssignmentIdempotency.php`
- `platform/src/Core/Application/TeacherAssignmentReadService.php`
- `platform/src/Core/Application/TeacherAssignmentReadinessService.php`
- `platform/src/Core/Application/TeacherAssignmentService.php`
- `platform/src/Core/Application/TeacherAvailabilityAssentService.php`
- `platform/src/Core/Application/TeacherAvailabilityPlanner.php`
- `platform/src/Core/Application/TeacherAvailabilityService.php`
- `platform/src/Core/Application/TeacherAvailabilitySummary.php`
- `platform/src/Core/Application/TeacherClassNoteService.php`
- `platform/src/Core/Application/TeacherInvitationAccountMismatch.php`
- `platform/src/Core/Application/TeacherInvitationDeliveryWorker.php`
- `platform/src/Core/Application/TeacherInvitationIssuanceFailure.php`
- `platform/src/Core/Application/TeacherLifecycleService.php`
- `platform/src/Core/Application/TeacherOnboardingLifecycleService.php`
- `platform/src/Core/Application/TeacherOnboardingService.php`
- `platform/src/Core/Application/TeacherOnboardingWorkspaceReadService.php`
- `platform/src/Core/Application/TeacherOpenBookingRequestReadService.php`
- `platform/src/Core/Application/TeacherRescheduleAttentionReadService.php`
- `platform/src/Core/Application/TeacherService.php`
- `platform/src/Core/Application/TeacherUnavailabilityService.php`
- `platform/src/Core/Application/TeacherWorkspaceReadService.php`
- `platform/src/Core/Application/TeachingEligibilityService.php`
- `platform/src/Core/Application/TermApplicabilityAssessment.php`
- `platform/src/Core/Application/TermReplacementAllocationRule.php`
- `platform/src/Core/Application/TermService.php`
- `platform/src/Core/Application/WaitingListService.php`
- `platform/src/Core/Infrastructure/Repository/AcceptedServiceArrangementRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingAllocationRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingRequestIntakeRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingRequestMatchAssessmentRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingRequestRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingStudentAccountRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingTeacherDeliveryRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingTeacherResponseRepository.php`
- `platform/src/Core/Infrastructure/Repository/BookingTeacherWorkloadRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalAcademyObligationRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalContinuationRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalEnrolmentLifecycleRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalLessonAuthorityRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalLessonScheduleRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalTermAuthorityRepository.php`
- `platform/src/Core/Infrastructure/Repository/ConfirmedIntroBookingCancellationRepository.php`
- `platform/src/Core/Infrastructure/Repository/CoordinationCaseRepository.php`
- `platform/src/Core/Infrastructure/Repository/CourseRepository.php`
- `platform/src/Core/Infrastructure/Repository/DirectEnrolmentRepository.php`
- `platform/src/Core/Infrastructure/Repository/DirectTermActivationRepository.php`
- `platform/src/Core/Infrastructure/Repository/EnrolmentConversionRepository.php`
- `platform/src/Core/Infrastructure/Repository/EnrolmentRepository.php`
- `platform/src/Core/Infrastructure/Repository/InstrumentRepository.php`
- `platform/src/Core/Infrastructure/Repository/LessonRepository.php`
- `platform/src/Core/Infrastructure/Repository/LessonRescheduleRepository.php`
- `platform/src/Core/Infrastructure/Repository/LessonScheduleVersionRepository.php`
- `platform/src/Core/Infrastructure/Repository/OperationalExceptionRepository.php`
- `platform/src/Core/Infrastructure/Repository/PostIntroFeedbackRepository.php`
- `platform/src/Core/Infrastructure/Repository/PostIntroRepository.php`
- `platform/src/Core/Infrastructure/Repository/PrincipalInvitationRepository.php`
- `platform/src/Core/Infrastructure/Repository/ProposalAcceptanceRepository.php`
- `platform/src/Core/Infrastructure/Repository/ProposalRepository.php`
- `platform/src/Core/Infrastructure/Repository/RecoveryRepository.php`
- `platform/src/Core/Infrastructure/Repository/RecurringEnrolmentRepository.php`
- `platform/src/Core/Infrastructure/Repository/RecurringOutboxRepository.php`
- `platform/src/Core/Infrastructure/Repository/RecurringProtectionRepository.php`
- `platform/src/Core/Infrastructure/Repository/RenewalCycleRepository.php`
- `platform/src/Core/Infrastructure/Repository/StudentAccountClaimInvitationRepository.php`
- `platform/src/Core/Infrastructure/Repository/StudentIdentityAuthorityRepository.php`
- `platform/src/Core/Infrastructure/Repository/StudentOccupancyQuery.php`
- `platform/src/Core/Infrastructure/Repository/StudentRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherAssignmentRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherAvailabilityAssentRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherAvailabilityRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherBookingOccupancyQuery.php`
- `platform/src/Core/Infrastructure/Repository/TeacherBookingPriorityRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherInductionRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherLessonNoteRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherOnboardingRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherOpenBookingRequestRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherProfileLinkRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeachingEligibilityRepository.php`
- `platform/src/Core/Infrastructure/Repository/TermRepository.php`

### WP-B1 (175 files)

- `platform/src/Core/Application/Checkout/CheckoutRequest.php`
- `platform/src/Core/Application/Checkout/CheckoutSessionDiagnosticsService.php`
- `platform/src/Core/Application/Checkout/CheckoutSessionPort.php`
- `platform/src/Core/Application/Checkout/CheckoutSessionReferenceService.php`
- `platform/src/Core/Application/Checkout/StripeCheckoutReconciliationService.php`
- `platform/src/Core/Application/Checkout/StudentCheckoutInitiationService.php`
- `platform/src/Core/Application/Checkout/StudentCheckoutReturnReadService.php`
- `platform/src/Core/Application/Checkout/StudentCommercialCheckoutReadService.php`
- `platform/src/Core/Application/Checkout/StudentPaymentHistoryReadService.php`
- `platform/src/Core/Application/CollectionIntentService.php`
- `platform/src/Core/Application/CollectionReadService.php`
- `platform/src/Core/Application/CommercialAdjustmentService.php`
- `platform/src/Core/Application/CommercialCapacityAuthority.php`
- `platform/src/Core/Application/CommercialCapacityService.php`
- `platform/src/Core/Application/CommercialCatalogueService.php`
- `platform/src/Core/Application/CommercialCommandShape.php`
- `platform/src/Core/Application/CommercialCommitmentValidator.php`
- `platform/src/Core/Application/CommercialExceptionService.php`
- `platform/src/Core/Application/CommercialIdempotency.php`
- `platform/src/Core/Application/CommercialLineageValidator.php`
- `platform/src/Core/Application/CommercialMoney.php`
- `platform/src/Core/Application/CommercialOfferQuoteDigest.php`
- `platform/src/Core/Application/CommercialOfferService.php`
- `platform/src/Core/Application/CommercialPatternService.php`
- `platform/src/Core/Application/CommercialPaymentService.php`
- `platform/src/Core/Application/CommercialPolicyService.php`
- `platform/src/Core/Application/CommercialPromotionService.php`
- `platform/src/Core/Application/CommercialReadService.php`
- `platform/src/Core/Application/CommercialRule.php`
- `platform/src/Core/Application/CommercialSupport.php`
- `platform/src/Core/Application/CommercialTermFundingService.php`
- `platform/src/Core/Application/CommercialValidator.php`
- `platform/src/Core/Application/Finance/FinanceCashAutomationListener.php`
- `platform/src/Core/Application/Finance/FinanceCashAutomationService.php`
- `platform/src/Core/Application/Finance/FinanceCashPostingRule.php`
- `platform/src/Core/Application/Finance/FinanceCorrectionService.php`
- `platform/src/Core/Application/Finance/FinanceExportService.php`
- `platform/src/Core/Application/Finance/FinanceFacts.php`
- `platform/src/Core/Application/Finance/FinanceIdempotency.php`
- `platform/src/Core/Application/Finance/FinanceNotificationService.php`
- `platform/src/Core/Application/Finance/FinancePolicyService.php`
- `platform/src/Core/Application/Finance/FinanceReconciliationService.php`
- `platform/src/Core/Application/Finance/FinanceRefusalException.php`
- `platform/src/Core/Application/Finance/FinanceRule.php`
- `platform/src/Core/Application/Finance/FinanceSettingsService.php`
- `platform/src/Core/Application/Finance/FinanceSupport.php`
- `platform/src/Core/Application/Finance/GoldenHourAreaResolver.php`
- `platform/src/Core/Application/Finance/GoldenHourCalculator.php`
- `platform/src/Core/Application/Finance/GoldenHourPayService.php`
- `platform/src/Core/Application/Finance/GoldenHourPolicyService.php`
- `platform/src/Core/Application/Finance/GoldenHourRule.php`
- `platform/src/Core/Application/Finance/GoldenHourTeacherWindowProjection.php`
- `platform/src/Core/Application/Finance/GoldenHourWindowDefinition.php`
- `platform/src/Core/Application/Finance/GoldenHourWindowResolver.php`
- `platform/src/Core/Application/Finance/Integrity/FinancePayabilityIntegrity.php`
- `platform/src/Core/Application/Finance/Integrity/FinanceRateIntegrity.php`
- `platform/src/Core/Application/Finance/Integrity/FinanceReconciliationGate.php`
- `platform/src/Core/Application/Finance/Integrity/FinanceReconciliationIntegrity.php`
- `platform/src/Core/Application/Finance/Integrity/FinanceSnapshotIntegrity.php`
- `platform/src/Core/Application/Finance/Integrity/FinanceStatementIntegrity.php`
- `platform/src/Core/Application/Finance/Intro/IntroCheckoutInitiationService.php`
- `platform/src/Core/Application/Finance/Intro/IntroCheckoutRebookPreflight.php`
- `platform/src/Core/Application/Finance/Intro/IntroCheckoutReconciliationService.php`
- `platform/src/Core/Application/Finance/Intro/IntroCheckoutReturnReadService.php`
- `platform/src/Core/Application/Finance/Intro/IntroPaymentService.php`
- `platform/src/Core/Application/Finance/LedgerCsvImportService.php`
- `platform/src/Core/Application/Finance/LessonFinanceCaptureContext.php`
- `platform/src/Core/Application/Finance/LessonFinanceCaptureRecoveryService.php`
- `platform/src/Core/Application/Finance/LessonFinanceOrchestrationService.php`
- `platform/src/Core/Application/Finance/LessonFinanceSnapshotService.php`
- `platform/src/Core/Application/Finance/LessonPayabilityService.php`
- `platform/src/Core/Application/Finance/ManualPaymentSettlementService.php`
- `platform/src/Core/Application/Finance/ManualRefundService.php`
- `platform/src/Core/Application/Finance/OperationalCashLedgerService.php`
- `platform/src/Core/Application/Finance/OperationalCashReadService.php`
- `platform/src/Core/Application/Finance/OperationalCashRule.php`
- `platform/src/Core/Application/Finance/Pricing/IntroPricingService.php`
- `platform/src/Core/Application/Finance/Pricing/PricingMoney.php`
- `platform/src/Core/Application/Finance/Pricing/RegionalPricingRule.php`
- `platform/src/Core/Application/Finance/Pricing/RegionalPricingService.php`
- `platform/src/Core/Application/Finance/Read/FinanceAdminReadService.php`
- `platform/src/Core/Application/Finance/Read/FinanceAdminRedesignReadService.php`
- `platform/src/Core/Application/Finance/Read/FinanceReconciliationReadService.php`
- `platform/src/Core/Application/Finance/Read/FinanceReportBasis.php`
- `platform/src/Core/Application/Finance/Read/FinanceTeacherOptionsReadService.php`
- `platform/src/Core/Application/Finance/Read/LessonFinanceReadService.php`
- `platform/src/Core/Application/Finance/Read/TeacherFinanceSummaryReadService.php`
- `platform/src/Core/Application/Finance/Read/TeacherRateReadService.php`
- `platform/src/Core/Application/Finance/Read/TeacherStatementReadService.php`
- `platform/src/Core/Application/Finance/Read/TermTuitionAllocationReadService.php`
- `platform/src/Core/Application/Finance/Receipts/StudentReceiptRenderer.php`
- `platform/src/Core/Application/Finance/RefundEvidencePolicy.php`
- `platform/src/Core/Application/Finance/Reporting/StripeRefundAssessmentService.php`
- `platform/src/Core/Application/Finance/Reporting/StudentReceiptsReportService.php`
- `platform/src/Core/Application/Finance/Statements/StatementPeriod.php`
- `platform/src/Core/Application/Finance/Statements/StatementTemplateRule.php`
- `platform/src/Core/Application/Finance/Statements/StatementTemplateService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementBatchService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementBatchWorkflowService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementDisbursementAuthority.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementEmailRenderer.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementEmailService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementPaymentService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementReversalService.php`
- `platform/src/Core/Application/Finance/Statements/TeacherStatementScheduleService.php`
- `platform/src/Core/Application/Finance/TeacherRateInheritanceService.php`
- `platform/src/Core/Application/Finance/TeacherRateIntervalRule.php`
- `platform/src/Core/Application/Finance/TeacherRateService.php`
- `platform/src/Core/Application/Finance/TeacherStatementService.php`
- `platform/src/Core/Application/Finance/TuitionAllocationEstimator.php`
- `platform/src/Core/Application/FinanceOutboxIntentDispositionService.php`
- `platform/src/Core/Application/GoldenHourClockProjection.php`
- `platform/src/Core/Application/InstalmentDeadlinePolicy.php`
- `platform/src/Core/Application/PaymentExecution/DecisionClaimWindowClosed.php`
- `platform/src/Core/Application/PaymentExecution/DispatchDescriptorPreflight.php`
- `platform/src/Core/Application/PaymentExecution/PaymentEventIntakeService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentEventRetentionService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionDispatchSeal.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionIdempotency.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionIntegrity.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionOutcome.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionPort.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionReadService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionRequest.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionRule.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionSupport.php`
- `platform/src/Core/Application/PaymentExecution/PaymentExecutionWorkerContext.php`
- `platform/src/Core/Application/PaymentExecution/PaymentFeeReader.php`
- `platform/src/Core/Application/PaymentExecution/PaymentProviderAccountService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentProviderObjectService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentProviderReadService.php`
- `platform/src/Core/Application/PaymentExecution/PaymentProviderRegistry.php`
- `platform/src/Core/Application/PaymentExecution/PaymentSecretVault.php`
- `platform/src/Core/Application/PaymentExecution/ProviderDispatchCapability.php`
- `platform/src/Core/Application/PaymentExecution/ProviderDispatchDescriptor.php`
- `platform/src/Core/Application/PaymentExecution/ProviderEventEnvelope.php`
- `platform/src/Core/Application/PaymentExecution/ProviderEventTranslator.php`
- `platform/src/Core/Application/PaymentExecution/ProviderReferenceClaims.php`
- `platform/src/Core/Application/PaymentExecution/ProviderVerificationContext.php`
- `platform/src/Core/Application/PaymentExecution/SignatureVerdict.php`
- `platform/src/Core/Application/PaymentExecution/StripeLiveConfigurationService.php`
- `platform/src/Core/Application/PaymentExecution/StripeLiveReadinessService.php`
- `platform/src/Core/Application/PaymentExecution/StripeProviderMode.php`
- `platform/src/Core/Application/PaymentExecution/StripeTestConfigurationService.php`
- `platform/src/Core/Application/PaymentExecution/StripeTestModeReadinessService.php`
- `platform/src/Core/Application/PaymentProvenance.php`
- `platform/src/Core/Application/RefundReviewReadService.php`
- `platform/src/Core/Application/RefundReviewService.php`
- `platform/src/Core/Infrastructure/Repository/CheckoutSessionRepository.php`
- `platform/src/Core/Infrastructure/Repository/CollectionIntentRepository.php`
- `platform/src/Core/Infrastructure/Repository/CommercialAuthorityRepository.php`
- `platform/src/Core/Infrastructure/Repository/CommercialCapacityRepository.php`
- `platform/src/Core/Infrastructure/Repository/CommercialPaymentRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceGoldenHourRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceNotificationOutboxRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinancePayabilityRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinancePolicyRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceReconciliationRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceSettingsRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceSnapshotRepository.php`
- `platform/src/Core/Infrastructure/Repository/FinanceStatementRepository.php`
- `platform/src/Core/Infrastructure/Repository/IntroPaymentRepository.php`
- `platform/src/Core/Infrastructure/Repository/ManualRefundReservationRepository.php`
- `platform/src/Core/Infrastructure/Repository/OperationalCashRepository.php`
- `platform/src/Core/Infrastructure/Repository/PaymentExecutionRepository.php`
- `platform/src/Core/Infrastructure/Repository/PaymentProviderRepository.php`
- `platform/src/Core/Infrastructure/Repository/PaymentSecretRepository.php`
- `platform/src/Core/Infrastructure/Repository/RefundReviewRepository.php`
- `platform/src/Core/Infrastructure/Repository/RegionalPricingRepository.php`
- `platform/src/Core/Infrastructure/Repository/StatementBatchRunRepository.php`
- `platform/src/Core/Infrastructure/Repository/StatementEmailOutboxRepository.php`
- `platform/src/Core/Infrastructure/Repository/StripeLiveActivationRepository.php`
- `platform/src/Core/Infrastructure/Repository/TeacherRateRepository.php`

### WP-C1 (15 files)

- `platform/src/Core/Application/IntegrationControlPlaneReadService.php`
- `platform/src/Core/Application/IntegrationSecretService.php`
- `platform/src/Core/Application/IntegrationSettingsService.php`
- `platform/src/Core/Application/Port/ProviderCalendarPort.php`
- `platform/src/Core/Application/Port/ProviderEventNormalizer.php`
- `platform/src/Core/Application/Port/ProviderMeetingPort.php`
- `platform/src/Core/Application/Port/ProviderOAuthPort.php`
- `platform/src/Core/Application/ProviderEventIngestService.php`
- `platform/src/Core/Application/ProviderIntegrationIdempotency.php`
- `platform/src/Core/Application/ProviderIntegrationReadService.php`
- `platform/src/Core/Application/ProviderIntegrationRule.php`
- `platform/src/Core/Application/ProviderIntegrationService.php`
- `platform/src/Core/Application/ProviderIntegrationValidator.php`
- `platform/src/Core/Application/ProviderReferenceVault.php`
- `platform/src/Core/Infrastructure/Repository/ProviderIntegrationRepository.php`

### WP-C2 (84 files)

- `platform/src/Core/Application/AdminAttendanceConfirmationService.php`
- `platform/src/Core/Application/AdminIntroWhatsAppNotifier.php`
- `platform/src/Core/Application/AttendanceAbsenceClaimRecorder.php`
- `platform/src/Core/Application/AttendanceEscalationWorker.php`
- `platform/src/Core/Application/AttendanceReplySystemActor.php`
- `platform/src/Core/Application/BookingCoordinationNotificationService.php`
- `platform/src/Core/Application/BookingNotificationRecipient.php`
- `platform/src/Core/Application/BookingNotificationRecoveryService.php`
- `platform/src/Core/Application/BookingNotificationRelevance.php`
- `platform/src/Core/Application/BookingNotificationRetentionService.php`
- `platform/src/Core/Application/CanonicalAttendanceIdempotency.php`
- `platform/src/Core/Application/CanonicalAttendanceIdentityService.php`
- `platform/src/Core/Application/CanonicalAttendanceIntakeService.php`
- `platform/src/Core/Application/CanonicalAttendanceNotificationService.php`
- `platform/src/Core/Application/CanonicalAttendanceReadService.php`
- `platform/src/Core/Application/CanonicalAttendanceRule.php`
- `platform/src/Core/Application/CanonicalAttendanceSettlementService.php`
- `platform/src/Core/Application/CanonicalAttendanceSettlementSystemActor.php`
- `platform/src/Core/Application/CanonicalAttendanceValidator.php`
- `platform/src/Core/Application/CanonicalLessonDeliveryGuard.php`
- `platform/src/Core/Application/CanonicalLessonDeliveryIdempotency.php`
- `platform/src/Core/Application/CanonicalLessonDeliveryReadService.php`
- `platform/src/Core/Application/CanonicalLessonDeliveryService.php`
- `platform/src/Core/Application/CanonicalLessonDeliveryValidator.php`
- `platform/src/Core/Application/LessonLifecycleNotificationService.php`
- `platform/src/Core/Application/ManualAttendanceWindowRule.php`
- `platform/src/Core/Application/NotificationActionLinkPolicy.php`
- `platform/src/Core/Application/NotificationAttemptReadService.php`
- `platform/src/Core/Application/NotificationBoundRecipientReadPort.php`
- `platform/src/Core/Application/NotificationCopyPort.php`
- `platform/src/Core/Application/NotificationDeliveryEvidenceService.php`
- `platform/src/Core/Application/NotificationDeliveryIntakePort.php`
- `platform/src/Core/Application/NotificationDeliveryReadService.php`
- `platform/src/Core/Application/NotificationDeliveryStateService.php`
- `platform/src/Core/Application/NotificationDeliveryStatusReadService.php`
- `platform/src/Core/Application/NotificationDiagnosticsReadService.php`
- `platform/src/Core/Application/NotificationDispatchService.php`
- `platform/src/Core/Application/NotificationDispatchWorker.php`
- `platform/src/Core/Application/NotificationEligibility.php`
- `platform/src/Core/Application/NotificationEventReadService.php`
- `platform/src/Core/Application/NotificationHandOffReconciliation.php`
- `platform/src/Core/Application/NotificationIntegrity.php`
- `platform/src/Core/Application/NotificationManualDeliveryService.php`
- `platform/src/Core/Application/NotificationPrivacyService.php`
- `platform/src/Core/Application/NotificationReadService.php`
- `platform/src/Core/Application/NotificationRecipientReadPort.php`
- `platform/src/Core/Application/NotificationRetry.php`
- `platform/src/Core/Application/NotificationRule.php`
- `platform/src/Core/Application/NotificationSchedule.php`
- `platform/src/Core/Application/NotificationService.php`
- `platform/src/Core/Application/NotificationSubjectReadPort.php`
- `platform/src/Core/Application/NotificationSupport.php`
- `platform/src/Core/Application/NotificationSuppressionGuard.php`
- `platform/src/Core/Application/NotificationSuppressionReadService.php`
- `platform/src/Core/Application/NotificationSuppressionService.php`
- `platform/src/Core/Application/NotificationSystemActor.php`
- `platform/src/Core/Application/NotificationTemplateReadService.php`
- `platform/src/Core/Application/NotificationTemplateService.php`
- `platform/src/Core/Application/NotificationTransportPort.php`
- `platform/src/Core/Application/NotificationTransportRouter.php`
- `platform/src/Core/Application/NotificationWorkflowReadService.php`
- `platform/src/Core/Application/NotificationWorkflowService.php`
- `platform/src/Core/Application/OperationalNotificationReceipt.php`
- `platform/src/Core/Application/PortalNotificationRecorder.php`
- `platform/src/Core/Application/PostIntroNotificationAdministrationService.php`
- `platform/src/Core/Application/ProviderEvidenceSystemActor.php`
- `platform/src/Core/Application/QuietHoursAdvisoryService.php`
- `platform/src/Core/Application/RenewalAutomationNotificationService.php`
- `platform/src/Core/Application/SmsProviderRoutingPolicy.php`
- `platform/src/Core/Application/TeacherAttendanceFallbackRule.php`
- `platform/src/Core/Application/TeacherClassroomBriefingReadService.php`
- `platform/src/Core/Application/TeacherDeliveryConfirmationService.php`
- `platform/src/Core/Infrastructure/Repository/BookingCoordinationNotificationRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalAttendanceRepository.php`
- `platform/src/Core/Infrastructure/Repository/CanonicalLessonDeliveryRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationAttemptRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationDeliveryRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationOutboxRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationPrivacyRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationProviderRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationSuppressionRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationTemplateRepository.php`
- `platform/src/Core/Infrastructure/Repository/NotificationWorkflowRepository.php`

### WP-C3 (25 files)

- `platform/src/Core/Application/ConsentLifecycleWorker.php`
- `platform/src/Core/Application/ConsentNoticeDraftValidator.php`
- `platform/src/Core/Application/ConsentOperationsReadService.php`
- `platform/src/Core/Application/ConsentPurposeRegistry.php`
- `platform/src/Core/Application/ConsentWithdrawalService.php`
- `platform/src/Core/Application/Port/ConsentDatasetPort.php`
- `platform/src/Core/Application/Port/ConsentOperationsPort.php`
- `platform/src/Core/Application/Recording/RecordingControlPlane.php`
- `platform/src/Core/Application/Recording/RecordingFeatureFlags.php`
- `platform/src/Core/Application/Recording/RecordingInvalidationListener.php`
- `platform/src/Core/Application/Recording/RecordingLifecycle.php`
- `platform/src/Core/Application/Recording/RecordingMediaEvidencePolicy.php`
- `platform/src/Core/Application/Recording/RecordingOperationsReadService.php`
- `platform/src/Core/Application/Recording/RecordingPlaybackGrantService.php`
- `platform/src/Core/Application/Recording/RecordingPlaybackPolicy.php`
- `platform/src/Core/Application/Recording/RecordingReconciliationWorker.php`
- `platform/src/Core/Application/Recording/RecordingServiceRestController.php`
- `platform/src/Core/Application/Recording/RecordingSignature.php`
- `platform/src/Core/Application/Recording/RecordingWithdrawalListener.php`
- `platform/src/Core/Application/RecordingAuthorisationGate.php`
- `platform/src/Core/Application/RecordingConsentPolicy.php`
- `platform/src/Core/Application/RecordingDecisionAuthorityService.php`
- `platform/src/Core/Application/RecordingNoticePublicationService.php`
- `platform/src/Core/Application/UnifiedConsentPartialFailure.php`
- `platform/src/Core/Application/UnifiedConsentService.php`

### WP-D2 (18 files)

- `platform/src/Core/Application/GodMode/GodModeAttendanceVerifier.php`
- `platform/src/Core/Application/GodMode/GodModeAudit.php`
- `platform/src/Core/Application/GodMode/GodModeAuthority.php`
- `platform/src/Core/Application/GodMode/GodModeBookingService.php`
- `platform/src/Core/Application/GodMode/GodModeInventoryService.php`
- `platform/src/Core/Application/GodMode/GodModeNotificationService.php`
- `platform/src/Core/Application/GodMode/GodModeReadService.php`
- `platform/src/Core/Application/GodMode/GodModeRecordingVerifier.php`
- `platform/src/Core/Application/GodMode/GodModeRepository.php`
- `platform/src/Core/Application/GodMode/GodModeRule.php`
- `platform/src/Core/Application/GodMode/GodModeScenarioLibrary.php`
- `platform/src/Core/Application/GodMode/GodModeScenarioRunner.php`
- `platform/src/Core/Application/GodMode/GodModeSessionService.php`
- `platform/src/Core/Application/GodMode/GodModeSettings.php`
- `platform/src/Core/Application/GodMode/GodModeTeacherReadService.php`
- `platform/src/Core/Application/PeopleDirectoryImportService.php`
- `platform/src/Core/Application/PeopleDirectoryReadService.php`
- `platform/src/Core/Application/PortalOwnerReadPorts.php`

### WP-D3 (1 files)

- `platform/src/Core/Application/LegalPageProvisioner.php`

### WP-D5 (14 files)

- `platform/src/Core/Application/Diagnostics/ClassDiagnosticsAssessor.php`
- `platform/src/Core/Application/Diagnostics/DiagnosticRegistry.php`
- `platform/src/Core/Application/Diagnostics/RecordAuditTimelineReadService.php`
- `platform/src/Core/Application/Diagnostics/RecordDiagnosticsContext.php`
- `platform/src/Core/Application/Diagnostics/RecordDiagnosticsReadService.php`
- `platform/src/Core/Application/Diagnostics/RecordDiagnosticsRedaction.php`
- `platform/src/Core/Application/Diagnostics/RecordDiagnosticsReport.php`
- `platform/src/Core/Application/Diagnostics/TermDiagnosticsAssessor.php`
- `platform/src/Core/Application/Diagnostics/WorkerHealthService.php`
- `platform/src/Core/Application/DiagnosticsReadService.php`
- `platform/src/Core/Application/DiagnosticsService.php`
- `platform/src/Core/Application/SupportBundleService.php`
- `platform/src/Core/Infrastructure/Repository/CoreStatusRepository.php`
- `platform/src/Core/Infrastructure/Repository/PlatformOutboxDispositionRepository.php`
