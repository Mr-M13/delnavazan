# WP-M1 — Host Baseline and Approved Read-Only Host/Provider Evidence (C-01, X-01..X-09)

- **Package ID / scope:** **WP-M1** — Phase 1 source investigation and approved read-only evidence closure for C-01 WordPress core/host baseline and X-01..X-09 provider/account baseline requirements; consumes WP-D4/WP-D5/C-01 support source maps without re-auditing them. Docs-only under freeze ACTIVE; no application/test/migration/config/workflow, shared-doc or existing-annex edits, no production writes, no production workflow dispatch and no direct host/SSH execution.
- **Responsible session / branch / worktree:** Coordinator session `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112`; branch `audit/orp-wp-m1-host-baseline-20261223`; dedicated worktree `/Users/hamed/.local/share/opencode/worktree/904d9d/audit-orp-wp-m1-host-baseline-20261223`.
- **Source baseline commit:** `e23394ac0ba8d1a55c7aad982841610342775a4d` (current `origin/main` at preparation; clean branch/worktree verified before reading, 2026-12-23).
- **Evidence review date:** 2026-12-23 UTC.
- **Status:** Phase 1 **source investigation complete for C-01** with live host/provider fields explicitly deferred under Administrator-approved A-11 and WP-M1 operator/Phase 3/4/9 actions recorded. **No live production host verification was performed in this session**; no production workflow was dispatched; no SSH connection was opened; no secret, OAuth, DB credential or PII value was read or recorded.
- **Release-evidence cutoff and current-production pointer:** release facts recorded in this package are a historical 2026-12-17 Phase 0 baseline plus read-only GitHub metadata cutoff 2026-12-23 before the Meta corrective release; they are **not** current production state. Current release evidence is maintained in `PROGRAMME-STATUS.md` §3/§6: Meta corrective PR #1317 deployed run `51317356463` (build `main-e346373ed42c`), followed by urgent presentation-only cookie-consent hotfix PR #1319 deployed run `51323721010` (build `main-3ab36b69fe53`; schema 66 unchanged, smoke passed, maintenance not required); current production serves `main-3ab36b69fe53`.
- **Existing findings:** unchanged; no finding opened, closed, downgraded or reclassified. Existing risk/finding cross-references and Phase 3/4/9 requirements are restated in §4 without duplicating their detail.
- **Independent review status:** pending/recorded in PR metadata (attempt ID, child session ID, exact reviewed head SHA and verdict live in the PR body/coordinator register; this document does not claim a verdict for its own commit).
- **Dependencies and blockers:** no source blocker. Approved read-only operator evidence and/or permitted read-only diagnostic dispatch (after ORP-OPS-001 tooling fix where needed) remain owner/operator actions and are not claimed as collected here. Local Docker is unavailable; only native PHP checks were run (§6). Independent exact-head review, required exact-head CI, strict base and normal merge are coordinator/PR-gated; no merge or deploy by this package.
- **Exact next action:** commit/push this single owned document; open PR with template sections and frozen evidence; request independent native review on the exact pushed head; coordinator/WP-M2 reconciles shared programme docs; then obtain WP-M1 approval for the §3 read-only operator evidence request and record sanitized evidence in a follow-up WP-M1 record. Do not merge or deploy from this package.

## 1. Scope, ownership, method and source-vs-runtime boundary

### 1.1 Scope and ownership

WP-M1 owns only `docs/engineering/orp/work-packages/WP-M1-HOST-BASELINE.md`. Inputs were read-only: `PROGRAMME-STATUS.md`, `17-PHASE1-COVERAGE-REGISTER.md`, `02-PLATFORM-INVENTORY.md`, `03-ARCHITECTURE-MAP.md`, `03k-DEPENDENCY-EVIDENCE-BACKUP-RECOVERY.md`, `03n-DEPENDENCY-EVIDENCE-CORRECTIVE-WORKFLOWS.md`, `work-packages/WP-D4-SERVICES-INFRASTRUCTURE.md`, `work-packages/WP-D5-WORKERS-DEPLOYMENT.md`, `work-packages/WP-C3-RECORDING-CONSENT.md`, `work-packages/WP-D1-CORE-IDENTITY-SECURITY.md`, the risk/finding/DR/incident registers, Phase 0 diagnostic scripts/workflows and their recorded 2026-12-17 artifacts, deployment/README/backup runbook, `.tool-versions`, `AGENTS.md`, and the C-01-relevant repository source (bootstrap, framework/flag/option/role constants, service units/scripts, current theme/plugin headers).

Ownership boundaries: WP-D4 owns playback-gateway/recorder-archiver/infra/Pi source; WP-D5 owns all 30 workflows, deployment/diagnostic tooling and worker/WorkerHealth source; WP-C3 owns recording/consent business source; WP-D1 owns bootstrap/schema/identity/roles/options; WP-C1/B1/C2/A1 own provider/domain logic. WP-M1 does not re-audit those packages, does not edit shared programme docs (`PROGRAMME-STATUS.md`, `17-PHASE1-COVERAGE-REGISTER.md`, `08-AUDIT-FINDINGS.md`, `07-RISK-REGISTER.md`, `02-PLATFORM-INVENTORY.md`, `03-ARCHITECTURE-MAP.md`, existing annexes) and does not change code/tests/config/workflows.

### 1.2 Evidence classes and what `SOURCE_COMPLETE` means here

| Label | Meaning in this package |
|---|---|
| **SOURCE_VERIFIED** | Confirmed in repository source at baseline `e23394ac` (or the cross-referenced annex baseline), with file/line or package reference. This is not runtime/host proof. |
| **RECORDED_PHASE0_DIAGNOSTIC** | Recorded result of the 2026-12-17 read-only production diagnostics dispatched from main `b5bd4484` (runs 49982477241, 49982486461, 49982481802; `PROGRAMME-STATUS.md` §3/§3b). On 2026-12-23 this session inspected the recorded GitHub artifact for runs 49982477241 and 49982486461 read-only; run 49982481802 has no artifact listed because it failed (ORP-OPS-001). Artifact inspection is recorded-evidence review, **not** a new live host check. |
| **RECORDED_GITHUB_METADATA** | GitHub run metadata inspected read-only on 2026-12-23 (`gh run view` / `gh run list --workflow deploy-production.yml`); recorded workflow state, not live host state. |
| **UNVERIFIED_HOST / UNVERIFIED_PROVIDER** | A host/provider fact not established by source or recorded evidence. It remains unverified until sanitized approved evidence is recorded; labels are never promoted by inference. |
| **DEFERRED_OWNER_ACTION** | Explicit A-11/A-10 deferral with owner/action/target phase and no-secret boundary in §2/§3. |

**Phase 1 completion boundary (register §4.1.1):** C-01 source scope is **SOURCE_COMPLETE** when no unread in-scope repository source remains and the only open items are (a) runtime/provider/host verification explicitly deferred to Phase 3/4/9 under A-10/A-11 or recorded access limits with owner/actions, and/or (b) evidenced out-of-scope/third-party boundaries. Live host fields are **approved deferrals**, not verified facts. This package closes the C-01 source investigation and supplies the exact read-only evidence request; it does **not** claim live host verification, runtime parity or a Phase 1 gate pass.

## 2. C-01 field map and provider/account baseline

Every C-01 field from the register/inventory §1/§5 is mapped below. Target phases use WP-M1 for approved read-only operator evidence, Phase 3/4 for runtime/functional/failure verification, Phase 7/8 for monitoring/reconciliation, and Phase 9 for DR/restore.

### 2.1 WordPress core, PHP, database, plugin/theme, roles/cron/options

| ID / Field | Recorded or source evidence | What remains unverified | Owner action / field to capture | Target phase / boundary |
|---|---|---|---|---|
| **C01-01 WordPress core/version** | RECORDED_PHASE0_DIAGNOSTIC (2026-12-17 run 49982477241 artifact): `wordpress_version=7.2`. SOURCE_VERIFIED: plugin header Requires WP 6.4 (`platform/delnavazan-platform.php`), theme header Requires WP 6.6 / Tested up to 7.1 (`theme/style.css`). | Current core version at 2026-12-23, core checksums/integrity, pending updates/auto-update policy, single-site vs multisite, core file drift, drop-ins. Theme "Tested up to 7.1" vs live WP 7.2 is a header-lag observation only (no failure claimed). | Operator read-only: `wp core version`, `wp core verify-checksums`, dashboard Updates read-only observation; report version, checksum pass/fail, auto-update policy, multisite yes/no. | WP-M1 approved operator evidence; persistence Phase 3. No file edits/updates executed; no DB/secret values. |
| **C01-02 Active plugins/theme/mu-plugins** | RECORDED_PHASE0_DIAGNOSTIC: platform plugin active, `platform_version=0.1.0`, `stylesheet=delnavazan-theme`, maintenance inactive, expected core controller classes loaded; partial 2026-12-17 static run metadata recorded theme paths real/non-symlink and theme CSS/JS files present with SHA-256. SOURCE_VERIFIED: plugin/theme headers (`platform/delnavazan-platform.php`, `theme/style.css` Version 0.7.0); bootstrap (`platform/delnavazan-platform.php:1–233`). | Full active/inactive plugin list and versions, third-party/must-use/drop-in plugins (`advanced-cache.php`, `object-cache.php`, `db.php`, `maintenance.php`, `sunrise.php`), active child/other theme, host theme version/hash parity, plugin/theme auto-updates, wp-admin-edited files. | Operator read-only: plugin/theme/mu-plugin/drop-in lists (C01-02 commands in §3.2, subject to Gate 0); compare active theme/plugin versions to the **current** deployed build recorded in current release evidence (`PROGRAMME-STATUS.md` §3/§6; current build `main-3ab36b69fe53`, historical Phase 0 build `main-d06aa46dff2a`) and repository headers. | WP-M1 approved operator evidence; host drift checks Phase 3. Report names/status/versions only; no license keys/options. |
| **C01-03 Roles/capabilities/cron/options** | RECORDED_PHASE0_DIAGNOSTIC: WP-Cron enabled (`DISABLE_WP_CRON=false`); 5 scheduled hooks confirmed with next-run times (Meet classroom, post-intro activation, lesson reschedule, lesson completion automation, calendar projection); replacement/reschedule actors configured/active with expected caps; calendar actor configured/active with provider-integration cap; projection worker ready. SOURCE_VERIFIED: role/capability vocabulary and worker roles (`PermissionRegistry.php`, `AccessRoleService.php`, `StaffAccessService.php`, `Migrator.php:2093–2281`, system-actor classes), 37 worker hooks/32 WorkerHealth definitions (`02d`–`02j`, WP-D5 §4), option families enumerated in C01-07/§3.2 (`NotificationRuleCutoverService.php`, `RecordingFeatureFlags.php`, `GoogleWorkspaceFeatureFlags.php`, `TunerFeatureFlags.php`, `StripeProviderMode.php`, `IntegrationSettingsService.php`, `WorkerHealthService.php`, etc.). | Live full role/capability matrices and unexpected custom roles/caps; administrator count; full WP-Cron event list (only 5 hooks recorded), duplicate/overdue events, WP-Cron loopback/AJAX behavior; full live non-secret option/feature-flag values; actor options beyond the 3 recorded actors; complete migration marker set vs repository required list; host cron is separate in C01-08. | Operator read-only: role list with capability counts, administrator count (no names/emails), actor option configured/absent booleans, full cron event list, schema/migration marker list, non-secret flag values from §3.2. Never dump all options or user meta. | WP-M1 approved operator evidence; live role/capability/cron/worker behavior Phase 3/7. No usernames/emails/password hashes; no sealed integration option. |
| **C01-04 Web/PHP/FPM version/extensions/limits** | RECORDED_PHASE0_DIAGNOSTIC: production-host WP-CLI PHP `8.1.34` (PHP_VERSION of CLI process only); public HTTP headers recorded Cloudflare front/LiteSpeed origin (does not prove web PHP SAPI/version). SOURCE_VERIFIED: repository/CI pins PHP 8.3 (`.tool-versions`, `.devcontainer/Dockerfile:4`, runtime images `wordpress:php8.3-apache`/`wordpress:cli-php8.3`); plugin/theme headers require PHP 8.1; local native PHP 8.3.35 (not host proof). Finding `ORP-INFRA-001` (P2 potential, OPEN) notes CLI 8.1.34 vs 8.3 pin and unverified web PHP. | Web-serving PHP SAPI/version (FPM or LiteSpeed PHP or other; not measured), loaded extensions, `memory_limit`/`max_execution_time`/`upload_max_filesize`/`post_max_size`, OPcache settings, PHP-FPM/LiteSpeed worker count/pool limits, PHP error log path/rotation, PHP 8.1 security-support/EOL exposure. | Operator/WP-admin read-only: Tools → Site Health → Info → Server summary (PHP version, SAPI, limits, extensions, no raw phpinfo/env dump); hosting panel PHP config summary (version/handler/limits/OPcache/workers); CLI `php -v` annotated as shell PHP only. Capture sanitized fields only. | WP-M1 approved operator evidence; compatibility/security assessment Phase 3/9 (`ORP-INFRA-001`). No env variables/cookies/wp-config/salts. |
| **C01-05 MariaDB version/schema/health** | RECORDED_PHASE0_DIAGNOSTIC: option `dzn_platform_schema_version=66`, `completed_052=true`; plugin version `0.1.0`; schema/plugin migration facts in `PROGRAMME-STATUS.md` §3. SOURCE_VERIFIED: schema constant `66` and migration head `103_notification_rule_engine` (`platform/delnavazan-platform.php`, `Migrator.php`; inventory C-02/C-03); CI disposable stacks use `mariadb:11.4` (`platform/runtime/bin/common.sh:145`) — not production proof. Findings `ORP-DATA-001` (P1 potential) and WP-D1 `PROP-D1-01` remain open; Phase 0 schema value/completed_052 does not prove migration integrity. | MariaDB server version, charset/collation, `sql_mode`, table count/engines/size, schema/index/unique/FK integrity, full completed-migration marker set vs required list, DB uptime/connections/slow queries/locks, backup/schema pairing, server capacity/health, grants (presence only). | Operator read-only SELECTs in §3.2 (server version/`@@sql_mode`/charset/table count+MB/status) plus migration marker list; approved read-only migration/schema-state diagnostic for `ORP-DATA-001`; never dump table rows or credentials. | WP-M1 approved read-only evidence; depth/fault-injection/lock/concurrency Phase 3/4. No `SELECT *` on user/payment tables; no wp-config/DB credentials. |

### 2.2 Serving, feature flags, services, disk/logs, DNS/SSL

| ID / Field | Recorded or source evidence | What remains unverified | Owner action / field to capture | Target phase / boundary |
|---|---|---|---|---|
| **C01-06 Static serving/vhost/.htaccess (including ORP-OPS-001)** | RECORDED_PHASE0_DIAGNOSTIC (run 49982481802 failure; no artifact): partial path/theme metadata only — WP root/home/theme paths real and non-symlink, theme CSS/JS present with SHA-256, `.htaccess` exists mode 644 (`PROGRAMME-STATUS.md` §3; inventory §5). SOURCE_VERIFIED: diagnostic output/awk regex defect at `deployment/qa/production-static-serving-diagnostic.sh:75` (`(` unmatched aborts rule extraction) = confirmed defect `ORP-OPS-001` P3 OPEN; workflow `diagnose-production-static-serving.yml`; `ORP-SEC-006` P2 potential risk notes full selected `.htaccess` directive lines/DocumentRoot are teed to logs/artifacts without explicit retention for static text output. | `.htaccess` rewrite/front-controller rules and any access-control/Options/cache directives, wp-content/theme `.htaccess`, vhost DocumentRoot/handler mapping, LiteSpeed/Cloudflare cache rules, public asset HTTP status/content-type for the 5 theme assets (not reached), permalink/REST routing, PHP handler. | Either (a) after separate approved freeze exception/fix PR, repair ORP-OPS-001 + minimize output per ORP-SEC-006 and dispatch `diagnose-production-static-serving.yml` read-only from main exact SHA; or (b) operator sanitized report: `.htaccess` presence/mode, rewrite-engine and WP front-controller present booleans, directive-name summary (no raw access-control values), vhost DocumentRoot matches WP root boolean, public asset HTTP status/content-type checks in §3.2. | WP-M1 after approved tool fix or operator report; security/serving audit Phase 3. No raw config/vhost/php-fpm env dumps; no artifact/log exposure beyond approved retention/access. |
| **C01-07 Feature flags / runtime settings** | RECORDED_PHASE0_DIAGNOSTIC (artifact): Meet flags — `classroom_enabled=true` (default), `auto_reconcile=true` (application option, `dzn_meet_auto_reconcile`), `calendar_attendees=false` (default). SOURCE_VERIFIED: `GoogleWorkspaceFeatureFlags.php` (constant/env/option resolver), `TunerFeatureFlags.php` (`DZN_TUNER_PILOT_ENABLED`/`dzn_tuner_pilot_enabled`, default off), `RecordingFeatureFlags.php` + `RecordingDecisionAuthorityService.php` (`CAPTURE_ENABLED=false`, `RESEARCH_EXPORT_ENABLED=false`; production approval constant `DZN_RECORDING_CAPTURE_APPROVED`, staging flag, cohort option, global capture option, emergency stop, service health, legal-hold prefixes), `NotificationRuleCutoverService.php` (option `dzn_notification_rule_cutover` event map), template/event/WhatsApp authority options (`NotificationTemplateLibrary.php`, `MetaWhatsAppTemplateAuthority.php`), integration settings option `dzn_integration_settings_v1` (sealed; readiness via `IntegrationSettingsService`), Stripe mode/activation options (`StripeProviderMode.php`), `SmsProviderRoutingPolicy.php` (default `sms_ir` for Iran/international), portal public-action option (`PortalRule.php:31`, `dzn_platform_portal_actions`), `dzn_booking_availability_policy`, `dzn_pwa_settings`, `dzn_email_appearance_v1`, actor user options, WorkerHealth options, migration/capability options. | Live effective values of tuner/recording/notification cutover/portal/SMS/email/Stripe activation flags beyond recorded Meet/Stripe subset; notification engine cutover map (`dzn_notification_rule_cutover`) not queried in Phase 0 — **containment check for ORP-NOT-002**; template approval state not refreshed/verified; recording/emergency-stop state unverified; other published configuration values. | Operator read-only non-secret flags in §3.2 and admin Configuration/Notifications/Integrations status screens. For `dzn_integration_settings_v1` and any sealed option: report readiness/secret-presence booleans only (never `option get` the sealed option). Verify cutover map contains no enabled event (especially `booking.confirmed.student`); if enabled, escalate per register §1.6 without changing it. | WP-M1 approved read-only containment/status check; full runtime/provider/config audit Phase 3; continuous monitoring Phase 7/8. No sealed secrets/API keys/OAuth tokens/webhook secrets/contact numbers/emails/test destinations. |
| **C01-08 Worker/cron/Pi/gateway/service units** | RECORDED_PHASE0_DIAGNOSTIC: only 5 WP-Cron hooks confirmed (C01-03); no host/Pi/service state. SOURCE_VERIFIED (cross-reference, not re-audited): 37 worker hooks/32 WorkerHealth definitions (`02d`–`02j`, WP-D5 §4); units `services/infra/delnavazan-playback.service`, `delnavazan-recorder.service`, `tools/pi/meet-recorder/dzn-meet-recorder.service`; no recorder router unit in repository; LiveKit hook retired/unregistered. Existing findings: `ORP-INFRA-002` (P1 potential Pi forced-command/root mismatch), `ORP-INFRA-003` (P2 recorder router not launched), `ORP-INFRA-004` (P3 unused env settings), `ORP-SEC-003` (P2 recorder router auth/bind), `ORP-REC-001` (P2 playback counter leak), `ORP-OPS-003` (P2 WorkerHealth gaps). `platform/docs/RECORDING-PI-ARCHIVAL.md` is historical narrative, not current host evidence. | Actual host/Pi systemd unit existence/enabled/active/restart state and timers/cron; host cron entries (backup/prune/worker); Tailscale ACL/reverse SSH/SSHFS mount/archive marker state; archive `authorized_keys` forced-command/root/helper/config (ORP-INFRA-002); PostgreSQL 16 service/version/schema health; LiveKit Egress/FFmpeg real media; playback gateway bind/TLS/ACL/admin token presence; Pi Chromium/CDP organizer session; emergency-stop file; service logs/queues; worker overlap/backlog/stop behavior. | Operator read-only host/Pi checklist cross-referencing WP-D4 §8 (systemctl show/status, list-timers, filtered crontab marker lines, env file mode/ownership without values, forced-command summary without key material, `findmnt`/`tailscale status`/listening sockets summary, PostgreSQL version/health, WorkerHealth admin Diagnostics states). No restarts/edits. | WP-M1 approved host/Pi evidence; service/runtime/security/deletion/playback tests Phase 3/4; resilience Phase 9. No private keys/authorized_keys content/env values/Chromium credentials/tokens. |
| **C01-09 Disk/logs/retention** | SOURCE_VERIFIED (cross-reference): playback gateway access log dir `/var/log/delnavazan/playback-access.jsonl` with rotation/summary bounds and `AccessLog.php` (WP-D4 §2); recorder/playback service log/queue boundaries (WP-D4); backup retention/prune boundaries (03k/WP-D5, `ORP-INFRA-005`); diagnostic output/log/artifact exposure risk `ORP-SEC-006`. No host disk/quota/log/retention field recorded in Phase 0. | Host disk quota/usage/inodes; sizes of `wp-content/uploads`, cache, database, backup/cutover/rollback roots, recording archive/service storage; PHP/web server error+access log paths/sizes/rotation/retention; playback/recorder log rotation/permissions/retention; diagnostic Actions log/artifact retention/access; headroom for backup/recording/update. | Operator read-only summary: `df -h`/`df -i` for home/site, `du -sh` known directories, hosting panel quota, log path/mode/size/rotation/retention and latest error timestamp/count only; check logs not web-served; review ORP-SEC-006 retention/redaction. No cleanup/rotation changes. | WP-M1 approved operator evidence; monitoring/retention audit Phase 3/7/9. Sizes/counts/timestamps/paths only; no log lines with emails/phones/IPs/tokens; no archive extraction. |
| **C01-10 DNS/SSL renewal** | RECORDED_PHASE0_DIAGNOSTIC (2026-12-17T05:18Z public checks recorded in `PROGRAMME-STATUS.md` §3): `https://delnavazan.com/` HTTP/2 200 (Cloudflare front, LiteSpeed origin); Let's Encrypt CN=delnavazan.com valid 2026-11-26→2027-02-24; A records `172.67.162.68`, `104.21.73.116`. SOURCE_VERIFIED: release workflow does not edit DNS/SSL (`deployment/README.md`); apex serves production, `www` redirects to apex. | Full DNS zone records (AAAA/NS/MX/TXT/SPF/DKIM/DMARC/CAA), Cloudflare zone config (proxy/TLS mode/rules/cache/WAF), certificate renewal automation (DirectAdmin/Let's Encrypt auto-renew hook/schedule/log), coverage for any service hostname beyond apex, expiry alerting/monitoring, registrar ownership. | Public read-only `dig`/`openssl` commands + 5 public asset curl checks (§3.2); operator dashboard read-only summary of Cloudflare zone/SSL auto-renew and DirectAdmin Let's Encrypt renewal status/next-renewal (booleans/dates, no API tokens/keys). | WP-M1 approved evidence; monitoring Phase 7; DR/domain ownership Phase 9. Public DNS/TLS metadata/dates only; no DNS/Cloudflare tokens, cert private keys or credentials. |

### 2.3 Backups, deployed contract, staging/DR, operational boundaries

| ID / Field | Recorded or source evidence | What remains unverified | Owner action / field to capture | Target phase / boundary |
|---|---|---|---|---|
| **C01-11 Backups/offsite/restore rehearsal** | SOURCE_VERIFIED (03k, WP-D5 §3, runbook): `deployment/qa/backup-point.sh` verified gzip/SHA-256 DB export + `public_html` archive + manifest (build/schema); retention `KEEP=2`; optional rclone offsite via `DZN_BACKUP_REMOTE` (`OFFSITE=skipped` when unset; local point retained on offsite failure); `restore-point.sh` operator-only `--confirm RESTORE`, verification/dry-run/schema pairing/maintenance/pre-restore export/swap caveats; `install-production-host-tooling.yml` installs `~/bin/dzn-*.sh`, 03:07 UTC cron and takes first point with offsite skipped; `03k` archive-layout mismatch vs auto-rollback; `ORP-INFRA-005` prune/README mismatch; `ORP-INFRA-006` lock-cleanup risk; runbook §7 monthly dry-run/quarterly disposable-stack drill but no execution evidence found in inspected repo/work packet. X-09 rclone remote unverified; inventory records latest tooling install `OFFSITE=skipped` historically. | Latest host point existence/timestamp/freshness, build/schema pairing, sizes/checksums; nightly cron line present and recent successful run; installed backup/restore script copies and modes; actual local point count; prune cron/installed copy/retention; offsite configured/encrypted/last push success (boolean only); restore dry-run/quarterly drill execution and measured RPO/RTO; restore maintenance-marker continuity; host headroom; current RPO target ≤1h vs nightly 03:07 UTC schedule gap. | Operator read-only checklist in §3.2: point directory names/timestamps, sanitized manifest fields (`point,created_utc,build_id,schema_version`), file modes/sizes, filtered cron markers, filtered backup log summary lines, offsite configured boolean/last `OFFSITE=` result, restore log/drill evidence presence. Never run restore/prune from this package; restore rehearsal requires separate Administrator-approved isolated environment and isolation gate (13-DR §4). | WP-M1 host facts; restore rehearsal/DR gate Phase 9 (`ORP-RISK-004`). No archive/wp-config/DB dump/rclone.conf/token/credential content; no restore/prune/write. |
| **C01-12 Plugin build/schema and deployed contract** | RECORDED_PHASE0_DIAGNOSTIC (run 49982477241): host build `main-d06aa46dff2a`, plugin version `0.1.0`, schema `66`, `completed_052=true`, plugin active, maintenance inactive. SOURCE_VERIFIED: repo constants version `0.1.0`, schema `66`, build constant `stripe-live-mode-20261106.1` (`platform/delnavazan-platform.php:1–13`); deploy script stamps build `main-<first12>` from exact packaged SHA (`WP-D5` §3). **HISTORICAL_CUTOFF (2026-12-23 read-only GitHub metadata before later releases):** at that inspection, latest recorded `deploy-production.yml` run was run 49939062082 success (head `d06aa46d`, created 2026-12-17T00:12Z; recorded success 00:15:08Z) with no later deploy run listed. Repository diff `d06aa46d..e23394ac` then changed only docs/\*.md and `opencode.jsonc`. **Current release evidence supersedes that cutoff:** `PROGRAMME-STATUS.md` §3/§6 records PR #1317 deploy run `51317356463` (build `main-e346373ed42c`) and presentation-only PR #1319 deploy run `51323721010` (build `main-3ab36b69fe53`; schema 66 unchanged, smoke passed); intervening production changes PR #1317/#1319 are reconciled in WP-M2 §5.1. This is recorded GitHub/release evidence, not live host verification. | Current live host build/schema at 2026-12-23 (not re-checked), deployed plugin/theme file hashes vs current repo, release manifest/deploy history on host, current maintenance state, rollback cutover archive compatibility (03k), schema/migration marker integrity (`ORP-DATA-001`), wp-admin file edits/drift, current `origin/main` vs deployed build after any future merges. | Approved read-only release diagnostic dispatch (not performed or authorised in this session; must be dispatched by owner/coordinator only after approval) or operator read-only build/schema/plugin/theme fields; compare build to current release evidence (`PROGRAMME-STATUS.md` §3/§6; current build `main-3ab36b69fe53`) and repository schema/diff; historical cutoff build `main-d06aa46dff2a` is not current. Note read-only diagnostics load plugin bootstrap (`WP-D5` observation (k): possible schema-mismatch upgrade/WorkerHealth init) — check schema option first, do not trigger migration. | WP-M1/Phase 3 deployment parity; no production write/migration/deploy; no secret/PII. |
| **C01-13 Provider/account cutover-map facts (Stripe/Google/Meta/SMS/email/Cloudflare/LiveKit/GitHub/rclone)** | See §2.4 provider table: recorded 2026-12-17 presence/state booleans for Stripe and Google OAuth/Meet organizer; one-time operator delivery observation for email/WhatsApp/SMS.ir; Cloudflare/LiteSpeed HTTPS and cert/A records; GitHub run metadata. SOURCE_VERIFIED provider configuration authorities and flags (IntegrationSettingsService, StripeProviderMode, PaymentExecutionRule, GoogleWorkspaceFeatureFlags, MetaWhatsAppTemplateAuthority, SmsProviderRoutingPolicy, NotificationRuleCutoverService). | Live provider account approval/connection/webhook/template/cutover states beyond recorded fields; notification rule cutover map for ORP-NOT-002; Meta/SMS/email live config readiness/approval/monitoring; Cloudflare/DNS/SSL automation; LiveKit/recording/Pi; GitHub environment/ruleset/secret presence (no values); rclone offsite; ChatGPT Ads/Meta Pixel. | Operator/admin read-only status observations and approved read-only diagnostics (provider presence/readiness/approval booleans only); explicit `dzn_notification_rule_cutover` map check; never read secret values. See §2.4/§3.2. | WP-M1 approved read-only status/cutover verification; provider functional integration Phase 3/4; ongoing delivery monitoring Phase 7/8; remediation Stage B under freeze exception. No tokens/keys/webhook secrets/OAuth codes/client IDs/WABA IDs/phone/email/contact PII. |
| **C01-14 Staging/DR requirements** | SOURCE/RECORDED governance: A-10 gate-policy change accepts read-only production + CI disposable stacks for Phase 0/4 in place of persistent anonymised replica; no production data copy; Phase 4 representative-data tests require separate approval/anonymisation evidence (`PROGRAMME-STATUS.md` §2). `07-RISK-REGISTER.md`: ORP-RISK-002 (no anonymised representative staging, OPEN), ORP-RISK-004 (backup/offsite/restore unverified, OPEN), ORP-RISK-009 (production-like failure/soak tests conflict, OPEN), ORP-RISK-010 (provider limitations, OPEN). `13-DISASTER-RECOVERY-PLAN.md`: RPO target ≤1h (nightly 03:07 UTC alone does not meet), RTO ≤2h unmeasured, restore rehearsal plan §4 requires isolated environment/isolation gate, outbound disabled/doubles, synthetic identities, measured RTO/RPO, destroy copies; `11-RESILIENCE-ARCHITECTURE.md` same status. `deployment/qa/PRELAUNCH-RETIREMENT-AUDIT.md` (2026-10-07) records historical `staging.delnavazan.com` WordPress/DNS/hosting installation and GitHub `staging` environment still existed with separation unknown — not approved representative staging and not verified this session. | Approved production-representative anonymised staging environment (none approved); isolation provenance of historical staging resources; DR restore rehearsal execution/RPO/RTO measurement; offsite/recording/Pi recovery; provider-double configuration; Administrator approval/resourcing for Phase 4/9. | Record requirements and owner/action; do **not** provision/delete staging, copy production data or run restore. Administrator decision required for any staging provisioning, representative data/anonymisation, historical staging cleanup/separation proof, restore drill scheduling and RPO/RTO acceptance. | Phase 4/9 (WP-M2 gate confirms requirements recorded; separate approvals before execution). No production data copy, no secrets/PII in evidence, no live provider outbound. |

### 2.4 Provider/account baseline (X-01..X-09) and cutover-map facts

| ID / Provider | Recorded evidence (2026-12-17 unless noted) | What remains unverified | Owner action / sanitized field to capture | Target / boundary |
|---|---|---|---|---|
| **X-01 Stripe** | Run 49982477241 artifact: account rows live active/enabled (1), test active/disabled (1); `secret_present=true`, `webhook_present=true`, `publishable_test_key=true`, `execution_enabled=false` (test saved state), `test_environment_allowed=false`, `test_activation_allowed=false`; `PROGRAMME-STATUS.md` §3. SOURCE_VERIFIED: `StripeProviderMode.php` live activation gate (`dzn_stripe_live_activation`), webhook verification/connection options, `PaymentExecutionRule::LIVE_EXECUTION_PROVIDERS=array()` empty and `PROVISIONABLE_PROVIDERS=array()` empty in this build; live activation status was **not** printed by the Phase 0 diagnostic. | Live activation option state/booleans, webhook endpoint verification state, live account identity/mode consistency, current webhook delivery health, whether source live-execution gate vs recorded account `execution_state=enabled` is an intended separation or drift (Phase 3 reconciliation note, not a new finding claim). | Approved read-only diagnostic/admin Integration Control Plane status: live activation status boolean, webhook verification boolean, account mode/state booleans; no secret keys/webhook secrets/account IDs. | WP-M1 read-only status; functional/webhook/reconciliation Phase 3/4. No keys/tokens/card/payment data. |
| **X-02 Google Workspace (OAuth, Calendar, Meet, Classroom)** | Run 49982477241 artifact: organizer OAuth configured, connection connected, identity verified, credential active/valid, last_checked 2026-12-17 04:53:50, no failure code; Meet flags classroom enabled default, auto-reconcile true (option), calendar attendees false (default); projection worker ready. Run 49982486461 artifact: `settings_ready=true`, `transport_configured=true`, `provider_reachability=oauth_configuration_and_google_reachable`, `integration_connections=[]`, `integration_oauth_authorizations=[]`, latest null (distinct tables from Meet workspace connection). | Live Calendar/Meet/Classroom end-to-end write/read behavior and recording/Drive retention, OAuth scopes/consent verification, organizer account ownership/approval, teacher connections/callback health, quota/API error state, live token refresh; `integration_connections` count empty in OAuth diagnostic vs Meet workspace connection confirmed — explain/verify boundaries in Phase 3. | Operator/admin read-only Integrations status booleans/connection state; approved read-only diagnostic if broader state needed; never read OAuth tokens/secret/client ID/credentials. | WP-M1 read-only status; live provider paths Phase 3/4/9. No OAuth codes/tokens/client IDs/credentials. |
| **X-03 Meta WhatsApp** | One-time operator observation 2026-12-17: default academy WhatsApp recipient received message (recipient values not recorded); `PROGRAMME-STATUS.md` §2/§3. SOURCE_VERIFIED: template registry/authority (`MetaWhatsAppTemplateAuthority.php`) requires refreshed Meta status APPROVED + category/parameter contract; local configuration never implies approval; webhook secret/token fields sealed in `IntegrationSettingsService`. No live Meta state captured in release diagnostic. | Live integration readiness/secret presence booleans, WABA/template approval state and refreshed timestamp (`dzn_meta_whatsapp_template_status` names/languages/status/categories/parameter counts/verified_at), webhook subscription/verify state, groups enabled settings, delivery/read monitoring. | Admin Notifications/Integrations read-only status or approved read-only diagnostic; if refreshing templates, use an approved workflow/material only (do not dispatch in this package); report approval/state booleans/counts only, no tokens/WABA IDs/phone numbers/template bodies with contact data. | WP-M1 read-only status; provider delivery Phase 3/4/7. No tokens/app secrets/WABA IDs/phone numbers/PII. |
| **X-04 SMS.ir** | One-time operator observation 2026-12-17: default academy number received SMS (values not recorded); source `IntegrationSettingsService.php` readiness requires `api_key`+`sender_id`, verified optionally by `dzn_integration_test_sms_ir`; `SmsProviderRoutingPolicy.php` default both regions `sms_ir`; template mapping IDs are non-secret integration settings. No live SMS config captured in release diagnostic. | Live readiness/verified booleans, sender/template mapping presence (counts only), routing option values (`iran`/`international`), delivery monitoring/failure codes, provider connectivity test timestamp. | Admin Integrations status booleans or approved read-only diagnostic; do not print API key, sender ID, phone numbers or full option row; `dzn_sms_provider_routing` values are non-secret and may be recorded. | WP-M1 read-only status; delivery monitoring Phase 7/8. No API key/recipient phone numbers/PII. |
| **X-05 Email** | One-time operator observation 2026-12-17: email observed in Inbox (not Spam) to default academy address (value not recorded); `PROGRAMME-STATUS.md` §2/§3. SOURCE_VERIFIED: `IntegrationSettingsService.php` email mode `host_mail`/`smtp`, readiness fields (from address/mode/transport), default from `no-reply@delnavazan.com`; `docs/engineering/NOTIFICATION-DELIVERY-VERIFICATION-20261216.md` requires operator SPF/DKIM/DMARC verification and mailbox placement; diagnostic test destination options/history may contain contact PII — never dump them. | Live email transport mode/readiness booleans, SMTP host/port/TLS presence (no credentials), SPF/DKIM/DMARC DNS records presence/alignment, bounce/error monitoring, ongoing inbox placement. | Operator/admin read-only Integrations status booleans + DNS TXT summary (SPF/DMARC present, DKIM selectors present boolean only, no private keys) + one-time/ongoing mailbox check summary. Never read/record `dzn_notification_test_destinations_v1`/history contact values, SMTP password, admin email/phone. | WP-M1 read-only status; deliverability monitoring Phase 7; DR email Phase 9. No credentials/contact PII. |
| **X-06 LiveKit/recording infrastructure** | SOURCE_VERIFIED (WP-D4/WP-C3): recording production capture defaults off (`RecordingDecisionAuthorityService::CAPTURE_ENABLED=false`, `RESEARCH_EXPORT_ENABLED=false`; explicit production approval constant + cohort required); service health option/emergency stop/legal hold; recorder/playback units and compose declared; `platform/docs/RECORDING-PI-ARCHIVAL.md` historical deployment narrative (not current proof). No live state recorded in Phase 0 diagnostics. | Actual service host(s), systemd states, PostgreSQL, LiveKit Egress/FFmpeg, Tailscale/SSHFS/reverse tunnel, archive forced command/root, playback gateway bind/TLS/admin token presence, Pi companion, recording flags/emergency stop/health snapshot. | Operator read-only checklist per WP-D4 §8 and §3.2 F; admin/status booleans only. | WP-M1 host/Pi evidence; Phase 3/4 runtime & security; Phase 9 DR. No keys/secrets/authorized_keys/credentials. |
| **X-07 Hosting (cp119.hosting-cloud.net / DirectAdmin / LiteSpeed / Cloudflare)** | RECORDED_PHASE0_DIAGNOSTIC/Public: host fixed in deployment scripts; public HTTP/HTTPS 200 Cloudflare front/LiteSpeed origin; theme paths partial; WP root `$HOME/domains/delnavazan.com/public_html` per scripts/runbook; release diagnostic runs via restricted SSH. | Hosting plan/quota/PHP handler/FPM/workers/extensions/limits, disk/inodes, DB server version/health, logs/retention, cron, hosting account config/DNS/SSL renewal, actual service placement, current deployed build (C01-12). | Operator read-only hosting panel/SSH summary in §3.2 (no config/secrets). Public DNS/TLS checks. | WP-M1 approved operator evidence; Phase 3/9. No SSH direct session; no credentials/env/configs. |
| **X-08 GitHub Actions / protected environment** | RECORDED_GITHUB_METADATA **HISTORICAL_CUTOFF (2026-12-23 read-only before later releases; not current):** latest recorded production deploy run at that inspection was 49939062082 (SHA d06aa46d, success 2026-12-17; no later deploy run listed). Current release evidence is in `PROGRAMME-STATUS.md` §3/§6 (run 51317356463 build main-e346373ed42c; run 51323721010 build main-3ab36b69fe53; current production build main-3ab36b69fe53). PROGRAMME-STATUS §3 records `Protect main` ruleset with 6 required checks, `production` environment restricted to main/no admin bypass, admin bypass retained emergency only; 30 workflows source-mapped in WP-D5. | Current live GitHub ruleset/environment/required-check/protection/workflow-run state, secret **presence** (not values), environment reviewers/branch policy, whether docs-only merges triggered any deploy (run list says no later deploy run as of inspection), branch protection drift. | Read-only `gh api`/GitHub settings observation of ruleset, required checks, environment branch policy, secret names/presence only; no secret values, no dispatch, no workflow edits. | WP-M1 read-only GitHub metadata verification; workflow runtime Phase 3/4. No secret values/tokens. |
| **X-09 Optional encrypted rclone offsite** | SOURCE_VERIFIED: `backup-point.sh` optional `DZN_BACKUP_REMOTE`; runbook §4 owner-only setup/credential rules; workflow first point offsite skipped; inventory X-09 unverified; latest install recorded `OFFSITE=skipped` historically (`02-PLATFORM-INVENTORY.md` §2). | Whether remote is configured on host cron, rclone presence/config mode 0600, last offsite result `ok`/`skipped`/`failed`, encrypted remote/retention state, offsite restore rehearsal. | Operator boolean/status only: filtered cron line presence, backup log `OFFSITE=` result, rclone binary presence; never read rclone.conf/tokens/remote secrets or run rclone copy/restore. | WP-M1 host facts; Phase 9 DR (`ORP-RISK-004`). No rclone config/token/provider credentials. |
| **Notification rule-engine cutover map (ORP-NOT-002 containment)** | SOURCE_VERIFIED: `NotificationRuleCutoverService.php` option `dzn_notification_rule_cutover` map; UI rejects dotted keys but out-of-band map could enable `booking.confirmed.student`; source-confirmed bridge mismatch ORP-NOT-002 remains OPEN; register §1.6 requires read-only production cutover-map verification in WP-M1, keep cutover off, escalate if observed enabled. Phase 0 release diagnostic did **not** output the map. | Live map contents, `dzn_notification_rule_seeded`, enabled event/template states and approval state. | Operator read-only `wp option get dzn_notification_rule_cutover --format=json` (§3.2); report map only (event keys/booleans, no PII). If any event unexpectedly enabled (especially `booking.confirmed.student`), escalate per register §1.6; do not edit. | WP-M1 approved read-only containment check; remediation Stage B only with freeze exception. No notification bodies/recipient PII. |

Non-finding observations for Phase 3 reconciliation: (a) Stripe live account row shows `execution_state=enabled` while `PaymentExecutionRule::LIVE_EXECUTION_PROVIDERS` is empty and diagnostic top-level `execution_enabled=false` — source-vs-recorded-state boundary requires Phase 3 interpretation, no defect/incident asserted; (b) theme header `Tested up to: 7.1` vs live WP `7.2` — header-lag observation only; (c) release diagnostic PHP version is WP-CLI process only, already tracked as ORP-INFRA-001.

## 3. Approved read-only operator evidence request/checklist

**This is an evidence request only.** Nothing in this section was executed against production by this session. Every command/observation below is for a later approved WP-M1/operator collection, must be read-only and sanitized, and must avoid secrets, credentials, tokens, private keys, cookies/sessions and personal data. Results should be recorded in a follow-up WP-M1 evidence record/PR or operator report referenced by the coordinator, with dated sanitized fields only.

### 3.1 Fields already captured in Phase 0 diagnostics (2026-12-17) vs still open

| Already recorded (historical 2026-12-17 Phase 0 runs 49982477241 / 49982486461 / 49982481802 or public checks; see §2 and current-release pointer) | Still open (owner/action in §2/§3.2) |
|---|---|
| WP version 7.2; plugin version 0.1.0; host build `main-d06aa46dff2a`; plugin active; schema `66`; `completed_052=true`; stylesheet `delnavazan-theme`; maintenance inactive; WP-CLI PHP 8.1.34; WP-Cron `DISABLE_WP_CRON=false`; 5 scheduled hook names/next-run times; Meet flags (classroom enabled/default, auto-reconcile true/option, calendar attendees false/default); Meet organizer OAuth configured/connected/verified/credential active+valid; Google OAuth settings/transport ready/reachable; replacement/reschedule/calendar actors configured/active with expected capability booleans; projection worker ready; Stripe account modes/states + secret/webhook/publishable presence + test flags; public HTTPS 200 Cloudflare/LiteSpeed; Let's Encrypt cert CN/dates (2026-11-26→2027-02-24); A records; partial theme path/file hash metadata; `.htaccess` exists mode 644; one-time operator observations email Inbox/WhatsApp received/SMS.ir received (2026-12-17; contact values not recorded). | Full active/inactive plugin/theme/drop-in/mu-plugin list; live roles/caps full matrix; complete cron list/host cron; actor options beyond 3 recorded; migration marker full set/integrity; web PHP/FPM/LiteSpeed SAPI version/extensions/limits/OPcache/workers; MariaDB version/charset/collation/sql_mode/table count/size/health; static serving rewrite/vhost/public assets after ORP-OPS-001; `.htaccess`/vhost sanitized summary; non-secret feature flags + notification cutover map + Meta template approval state + recording flags/emergency stop; host/Pi/gateway/recorder systemd units, mounts/Tailscale/archive forced command/PostgreSQL; disk/inode/log/retention sizes; DNS full records/Cloudflare config/SSL renewal automation; latest backup point/cron/freshness/offsite presence/restore rehearsal evidence; current deployed build/schema re-check; provider status beyond recorded subset; GitHub current protection/settings read-only check; staging/DR approvals and rehearsal. |

### 3.2 Read-only operator checklist (no secrets/PII)

**Pre-conditions and fail-closed rules (mandatory before any command):**

- Use the restricted operator account only; read-only observations only; do not run updates, migrations, restores, prune, cache flush, service restarts, provider sends, corrective workflows or any write. Never paste secrets/tokens/API keys/DB credentials/wp-config/salts/private keys/authorized_keys contents/cookies/session data/PII/contact numbers/emails/test-destination history/payment data or raw log/cron/vhost lines. Report only allowlisted summary fields from this checklist. Never run `wp option list`, `wp db dump` or `wp db export`.
- **Gate 0 — mandatory fail-closed precheck before any WP-CLI/plugin-loading command:** confirm through the hosting panel's read-only database client or an approved read-only diagnostic that does not load plugins that `dzn_platform_schema_version` is exactly `66` and no migration/upgrade is required. Confirm the active must-use plugin/drop-in state is known and safe for read-only. `wp --skip-plugins --skip-themes` skips ordinary plugins/themes only and is **not** a guarantee against must-use plugins, drop-ins or WordPress bootstrap. If schema is not `66`, cannot be confirmed without loading plugins, or must-use/drop-in state is unknown/unexpected, **stop and report**; do not run any command in sections A–G and request an approved read-only diagnostic dispatch. All commands below are conditional on Gate 0 passing; stop/fail closed on any error, unexpected output, secret/PII or unrecognized plugin/drop-in.
- Any approved diagnostic that necessarily loads plugins must be treated as a read-only diagnostic with the WP-D5 bootstrap caveat and never used to trigger migration/provider writes.
- **Fail-closed typed results:** run snippets with `set -euo pipefail` where supported and report only typed states (`present`, `absent`, `unavailable`, `invalid_*`, `not_applicable_*`). A failed or unreadable read must print `unavailable`/`invalid_*` and stop the collection; it must never be converted into `0`, `absent`, or an assumption that a control is off. Any unexpected error/malformed output stops the collection.

**A. WordPress core, plugins/theme, roles, cron, schema and non-secret flags (WP-CLI, `--skip-plugins --skip-themes`; ONLY after Gate 0 passes):**

```bash
set -euo pipefail
WP="$HOME/domains/delnavazan.com/public_html"
W=(wp --path="$WP" --skip-plugins --skip-themes)

# Gate 0 must already be satisfied through a non-plugin-loading read-only path.
"${W[@]}" option get dzn_platform_schema_version   # must still report 66
"${W[@]}" core version
"${W[@]}" core verify-checksums
"${W[@]}" plugin list --fields=name,status,version
"${W[@]}" theme list --fields=name,status,version
# mu-plugin/drop-in presence from the filesystem/files only (no WP eval):
if [ ! -d "$WP/wp-content" ] || [ ! -r "$WP/wp-content" ] || [ ! -x "$WP/wp-content" ]; then
  echo 'wp_content=unavailable'; exit 1
fi
if [ -d "$WP/wp-content/mu-plugins" ]; then
  if [ -r "$WP/wp-content/mu-plugins" ] && [ -x "$WP/wp-content/mu-plugins" ]; then
    ls -1 "$WP/wp-content/mu-plugins" | sort
  else echo 'mu_plugins=unavailable'; exit 1; fi
else echo 'mu_plugins=absent'; fi
for f in advanced-cache.php db.php object-cache.php maintenance.php sunrise.php; do
  if [ -e "$WP/wp-content/$f" ]; then echo "$f=present"; else echo "$f=absent"; fi
done
"${W[@]}" eval 'foreach (wp_roles()->roles as $slug => $row) { $r = get_role($slug); echo $slug," caps=",$r ? count(array_filter($r->capabilities)) : 0,"\n"; }'
"${W[@]}" user list --role=administrator --format=count
# Report only allowlisted platform dzn_* hooks: names/next-run/recurrence only, no args/third-party hook names.
"${W[@]}" cron event list --format=json --fields=hook,next_run_relative,recurrence | jq -r '.[] | select(.hook | test("^dzn_")) | [.hook,.next_run_relative,.recurrence] | @tsv'
"${W[@]}" eval '$d=(array)get_option("dzn_platform_completed_migrations",[]); echo "completed_count=",count($d),"\n",implode("\n",$d),"\n";'
"${W[@]}" eval 'echo "db_server_info=",($GLOBALS["wpdb"]->db_server_info() ?: ""),"\n";'
"${W[@]}" db query --skip-column-names "SELECT VERSION(), @@sql_mode, @@character_set_server, @@collation_server, @@max_connections;"
"${W[@]}" db query --skip-column-names "SELECT COUNT(*) AS tables, ROUND(SUM(data_length+index_length)/1024/1024,1) AS mb FROM information_schema.tables WHERE table_schema=DATABASE();"
"${W[@]}" db query --skip-column-names "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE();"
"${W[@]}" db query --skip-column-names "SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime','Threads_connected','Threads_running','Aborted_clients','Slow_queries');"
# Actor option existence/configured status from typed reads (no raw user IDs).
OPT_ERR="$(mktemp)"
for k in dzn_platform_provider_projection_worker_principal dzn_replacement_system_user_id dzn_reschedule_system_user_id dzn_reschedule_calendar_system_user_id dzn_notification_dispatch_user_id dzn_post_intro_automation_user_id dzn_direct_term_automation_user_id dzn_provider_evidence_system_user_id dzn_attendance_settlement_system_user_id dzn_absence_reply_system_user_id dzn_monthly_statement_draft_actor; do
  if out="$("${W[@]}" option get "$k" --format=json 2>"$OPT_ERR")"; then
    if printf '%s' "$out" | jq -e 'type=="number" and . > 0' >/dev/null 2>&1; then
      printf 'actor_option=%s state=present configured=true\n' "$k"
    elif printf '%s' "$out" | jq -e 'type=="number" and . == 0' >/dev/null 2>&1; then
      printf 'actor_option=%s state=present configured=false\n' "$k"
    else
      printf 'actor_option=%s state=invalid_value\n' "$k"
      echo "actor_option_invalid=$k; stop/report" >&2
      rm -f "$OPT_ERR"; exit 1
    fi
  else
    rc=$?
    if [ "$rc" -eq 1 ] && grep -qi 'does not exist' "$OPT_ERR"; then
      printf 'actor_option=%s state=absent\n' "$k"
    else
      printf 'actor_option=%s state=unavailable\n' "$k"
      echo "actor_option_read_failed=$k; stop/report; do not treat as absent" >&2
      rm -f "$OPT_ERR"; exit 1
    fi
  fi
done
# Typed option collection: present / absent / unavailable / invalid_*.
# Read failure or malformed cutover data stops collection; never report it as absent/off.
for k in dzn_worker_health_installed_at dzn_meet_auto_reconcile dzn_meet_calendar_attendees dzn_tuner_pilot_enabled dzn_notification_rule_seeded dzn_recording_global_capture dzn_recording_staging_cohort dzn_recording_emergency_stop dzn_notification_rule_cutover dzn_sms_provider_routing; do
  if out="$("${W[@]}" option get "$k" --format=json 2>"$OPT_ERR")"; then
    if [ "$k" = "dzn_notification_rule_cutover" ]; then
      if ! cutover="$(printf '%s' "$out" | jq -ce 'if (type=="object") and all(to_entries[]; (.value | type) == "boolean") then . else error("invalid_cutover_map") end' 2>/dev/null)"; then
        printf 'option=%s state=invalid_cutover_map\n' "$k"
        echo "option_parse_failed=$k; stop/report; do not treat as off or present" >&2
        rm -f "$OPT_ERR"; exit 1
      fi
      printf 'option=%s state=present value=%s\n' "$k" "$cutover"
    else
      if ! printf '%s' "$out" | jq -e . >/dev/null 2>&1; then
        printf 'option=%s state=invalid_json\n' "$k"
        rm -f "$OPT_ERR"; exit 1
      fi
      printf 'option=%s state=present value=%s\n' "$k" "$out"
    fi
  else
    rc=$?
    if [ "$rc" -eq 1 ] && grep -qi 'does not exist' "$OPT_ERR"; then
      printf 'option=%s state=absent\n' "$k"
    else
      printf 'option=%s state=unavailable\n' "$k"
      echo "option_read_failed=$k; stop/report; do not treat as absent" >&2
      rm -f "$OPT_ERR"; exit 1
    fi
  fi
done
rm -f "$OPT_ERR"
```

Notes: Gate 0 and the stop conditions above apply even to `--skip-plugins --skip-themes` commands because must-use plugins/drop-ins/WP bootstrap are not excluded by those flags. If custom recurrence labels are not shown under `--skip-plugins`, report the stored recurrence slug rather than loading plugins when schema is not `66`. `wp core verify-checksums` is a read-only checksum check (network read to WordPress checksum API). Do not dump user names/emails/meta, cron args, third-party/unrecognized hook names, transients, integration settings, raw log/cron lines or any sealed option.

**B. Web PHP / hosting panel observation (no raw phpinfo/env dump):**

- WP Admin → Tools → Site Health → Info → Server: record PHP version, SAPI (e.g., LiteSpeed/FPM/CGI if shown), `memory_limit`, `max_execution_time`, `upload_max_filesize`, `post_max_size`, OPcache enabled/settings, loaded extensions relevant to the platform (curl, mbstring, openssl, pdo_mysql/mysqli, sodium, intl, zip, gd/imagick) — names/versions/limits only.
- Hosting panel (DirectAdmin): PHP version/handler and limits, worker/FPM/LiteSpeed pool configuration summary, disk quota/usage, cron jobs summary (filtered markers), SSL/Let's Encrypt auto-renewal status and next renewal date, error log path/rotation/retention metadata. Do not paste panel credentials, config files, env values or raw `phpinfo()`.

**C. Static serving / public assets (after permitted tooling fix or sanitized operator summary):**

```bash
# Public read-only checks (no cookies/forms/redirects to other hosts)
for p in style.css assets/css/theme.css assets/css/booking.css assets/js/navigation.js assets/js/booking.js; do
  curl -sS --max-time 20 --proto '=https' --max-redirs 0 -o /dev/null \
    -w "$p %{http_code} %{content_type}\n" "https://delnavazan.com/wp-content/themes/delnavazan-theme/$p"
done
```

Operator sanitized `.htaccess`/vhost summary: report presence/mode of root, `wp-content`, `wp-content/themes` and theme `.htaccess`; whether `RewriteEngine On` and WordPress front-controller block are present; directive-name counts only for `Require`/`Deny`/`Allow`/`Options` and cache directives (no raw values); whether vhost DocumentRoot equals the WordPress root (boolean); PHP handler/SAPI from panel. Do not paste raw config lines; if using `production-static-serving-diagnostic.sh`, first complete the separate approved ORP-OPS-001/ORP-SEC-006 tool fix and dispatch read-only from `main` with exact SHA (not performed here).

**D. Disk/logs/retention and host cron/service units (read-only summary only):**

```bash
set -euo pipefail
df -h "$HOME"; df -i "$HOME"
for d in "$HOME/domains/delnavazan.com/public_html/wp-content/uploads" \
         "$HOME/domains/delnavazan.com/public_html/wp-content/cache" \
         "$HOME/backups/delnavazan-rollback-points" \
         "$HOME/backups/delnavazan-production-cutover"; do
  if [ -e "$d" ]; then
    if ! du -sh "$d"; then echo "size_unavailable=$d"; exit 1; fi
  else echo "size_absent=$d"; fi
done
CRON_ERR="$(mktemp)"
if cron="$(crontab -l 2>"$CRON_ERR")"; then
  crontab_state=present
elif grep -qi 'no crontab for' "$CRON_ERR"; then
  crontab_state=absent; cron=""
else
  echo 'crontab=unavailable'
  echo 'crontab_read_failed; stop/report; do not treat as absent' >&2
  rm -f "$CRON_ERR"; exit 1
fi
rm -f "$CRON_ERR"
printf 'crontab=%s\n' "$crontab_state"
if [ "$crontab_state" = present ]; then
  if ! backup_count="$(awk 'index($0,"dzn-backup-point.sh"){n++} END{print n+0}' <<<"$cron")"; then echo 'crontab_parse=unavailable'; exit 1; fi
  if ! prune_count="$(awk 'index($0,"prune-production"){n++} END{print n+0}' <<<"$cron")"; then echo 'crontab_parse=unavailable'; exit 1; fi
  if ! offsite_state="$(awk 'index($0,"DZN_BACKUP_REMOTE="){v=substr($0,index($0,"DZN_BACKUP_REMOTE=")+length("DZN_BACKUP_REMOTE=")); sub(/[[:space:];&].*/,"",v); print (v==""?"empty":"present"); found=1} END{if(!found) print "absent"}' <<<"$cron")"; then echo 'crontab_parse=unavailable'; exit 1; fi
  printf 'backup_cron_matches=%s prune_cron_matches=%s offsite_marker=%s\n' "$backup_count" "$prune_count" "$offsite_state"
else
  printf 'backup_cron_matches=not_applicable_crontab_absent prune_cron_matches=not_applicable_crontab_absent offsite_marker=not_applicable_crontab_absent\n'
fi
```

- Report hosting disk/inode quota and usage; top-level sizes; PHP/web log path(s), size, rotation, retention and latest error timestamp/count only (never paste raw access/error log lines containing IPs/emails/URLs/tokens); confirm logs are outside public web serving; report playback/recorder log locations/rotation only as present/unverified without contents. Report the cron outputs above as presence/count fields only — never print raw crontab lines.
- Host/Pi service units (where relevant; cross-reference WP-D4 §8): `systemctl show -p LoadState,UnitFileState,ActiveState,SubState,Restart delnavazan-recorder.service delnavazan-playback.service dzn-meet-recorder.service` and `systemctl list-units --all 'delnavazan*' 'dzn-*'`; `systemctl list-timers --all` summary; `stat -c '%a %U:%G %n'` on `/etc/delnavazan/recorder.env`, `/etc/delnavazan/playback.env` (no contents); archive mount/marker summary (`findmnt`/marker presence, no key material); archive forced-command/root summary boolean (whether `pi-archive-shell.py`/`dzn-archive-op` and `DZN_ARCHIVE_ROOT` match recorder config; never paste `authorized_keys` or private keys); PostgreSQL/FFmpeg/LiveKit/Pi runtime summary per WP-D4 §8; no restarts.

**E. Backups/offsite/restore rehearsal (read-only; never run restore/prune/backup writes):**

```bash
set -euo pipefail
POINTS="$HOME/backups/delnavazan-rollback-points/points"
if [ ! -e "$POINTS" ]; then echo 'points_dir=absent'; echo 'points_dir=absent; stop/report' >&2; exit 1; fi
if [ ! -d "$POINTS" ] || [ ! -r "$POINTS" ] || [ ! -x "$POINTS" ]; then echo 'points_dir=unavailable'; exit 1; fi
if ! entries="$(find "$POINTS" -mindepth 1 -maxdepth 1 -type d -print 2>/dev/null)"; then echo 'points_dir=unavailable'; exit 1; fi
printf 'points_dir=present\n'
if [ -z "$entries" ]; then
  printf 'point_count=0 latest_point=absent\n'
  echo 'latest_point=absent; stop/report' >&2
  exit 1
else
  printf 'point_count=%s\n' "$(awk 'NF{n++} END{print n+0}' <<<"$entries")"
  if ! latest="$(while IFS= read -r p; do [ -n "$p" ] && stat -c '%Y %n' "$p"; done <<<"$entries" | sort -nr | head -1 | cut -d' ' -f2-)"; then echo 'latest_point=unavailable'; exit 1; fi
  if [ -z "$latest" ]; then echo 'latest_point=unavailable'; exit 1; fi
  printf 'latest_point=present\n'
  if [ ! -e "$latest/manifest.json" ]; then echo 'manifest=absent'; exit 1; fi
  if [ ! -r "$latest/manifest.json" ]; then echo 'manifest=unavailable'; exit 1; fi
  if ! manifest="$(jq -ce 'if type=="object" and has("point") and has("created_utc") and has("build_id") and has("schema_version") then {point,created_utc,build_id,schema_version} else error("invalid_manifest") end' "$latest/manifest.json" 2>/dev/null)"; then echo 'manifest=invalid_or_unavailable'; exit 1; fi
  printf 'manifest=%s\n' "$manifest"
  for f in database.sql.gz public_html.tar.gz manifest.json; do
    if [ ! -e "$latest/$f" ]; then
      echo "$f=absent"
      echo "required_backup_file_absent=$f; stop/report" >&2
      exit 1
    fi
    if [ ! -r "$latest/$f" ]; then echo "$f=unavailable"; exit 1; fi
    if ! stat_out="$(stat -c 'mode=%a size_bytes=%s' "$latest/$f")"; then echo "$f=unavailable"; exit 1; fi
    printf '%s %s\n' "$f" "$stat_out"
  done
fi
for f in "$HOME/bin/dzn-backup-point.sh" "$HOME/bin/dzn-restore-point.sh"; do
  if [ ! -e "$f" ]; then
    echo "$(basename "$f")=absent"
    echo "required_backup_tool_absent=$(basename "$f"); stop/report" >&2
    exit 1
  fi
  if [ ! -r "$f" ]; then echo "$(basename "$f")=unavailable"; exit 1; fi
  if ! stat_out="$(stat -c 'mode=%a owner=%U:%G' "$f")"; then echo "$(basename "$f")=unavailable"; exit 1; fi
  printf '%s %s\n' "$(basename "$f")" "$stat_out"
done
LOG="$HOME/backups/delnavazan-rollback-points/cron.log"
if [ -e "$LOG" ]; then
  if [ -r "$LOG" ]; then
    if ! summary="$(tail -50 "$LOG" 2>/dev/null | awk '
      /ROLLBACK_POINT=/ {rp++}
      /OFFSITE=ok/ {ok++}
      /OFFSITE=skipped/ {sk++}
      /OFFSITE=failed/ {fail++}
      /BUILD=main-/ {build++}
      /SCHEMA=/ {schema++}
      END {printf "recent_log_lines=%d rollback_point_events=%d offsite_ok=%d offsite_skipped=%d offsite_failed=%d build_events=%d schema_events=%d\n", NR, rp+0, ok+0, sk+0, fail+0, build+0, schema+0}')"; then echo 'cron_log=unavailable'; exit 1; fi
    printf 'cron_log=present %s\n' "$summary"
  else echo 'cron_log=unavailable'; exit 1; fi
else echo 'cron_log=absent'; fi
BP="$HOME/backups/delnavazan-rollback-points/backup-point.log"
if [ -e "$BP" ]; then
  if [ -r "$BP" ]; then
    if ! stat_out="$(stat -c 'backup_point_log_mode=%a size_bytes=%s modified=%y' "$BP")"; then echo 'backup_point_log=unavailable'; exit 1; fi
    printf '%s\n' "$stat_out"
  else echo 'backup_point_log=unavailable'; exit 1; fi
else echo 'backup_point_log=absent'; fi
RL="$HOME/backups/delnavazan-rollback-points/restore.log"
if [ -e "$RL" ]; then
  if [ -r "$RL" ]; then
    if ! stat_out="$(stat -c 'restore_log_mode=%a size_bytes=%s modified=%y' "$RL")"; then echo 'restore_log=unavailable'; exit 1; fi
    printf '%s\n' "$stat_out"
  else echo 'restore_log=unavailable'; exit 1; fi
else echo 'restore_log=absent'; fi
if [ -z "${crontab_state:-}" ]; then echo 'offsite_cron_lines=unavailable'; echo 'run section D first; stop/report' >&2; exit 1; fi
if [ "$crontab_state" = present ]; then
  if ! offsite_count="$(awk 'index($0,"DZN_BACKUP_REMOTE="){n++} END{print n+0}' <<<"$cron")"; then echo 'offsite_cron_lines=unavailable'; exit 1; fi
  printf 'offsite_cron_lines=%s\n' "$offsite_count"
else
  printf 'offsite_cron_lines=not_applicable_crontab_absent\n'
fi
```

Report typed states/results only: points directory present/absent/unavailable, point count only when readable, latest point presence, allowlisted manifest fields (or invalid/unavailable), file modes/sizes (required backup archives/manifest missing or unreadable stop collection), installed tool presence/modes (required tools missing or unreadable stop collection), cron marker typed counts/presence (or not_applicable when crontab absent/unavailable stop), aggregated allowlisted log event counts only when readable (never raw cron/log lines), log presence/size/mtime or unavailable, and restore log presence/size/mtime or absent/unavailable. Any `unavailable`, `invalid_*`, missing directory/point/required archive/required tool, or unreadable required field stops collection and is escalated; never convert failure into zero/absent. Do not read/extract archives or `wp-config.php`, do not dump DB dumps, do not read rclone.conf/tokens, and do not run `restore-point.sh` (even dry-run is an operator-only production-host action requiring approval; monthly/quarterly drill evidence must be provided separately under Phase 9 isolation gate).

**F. DNS/SSL public read-only checks and panel summary:**

```bash
for t in A AAAA NS MX TXT CAA; do echo "== $t"; dig +short "$t" delnavazan.com; done
dig +short TXT _dmarc.delnavazan.com
openssl s_client -servername delnavazan.com -connect delnavazan.com:443 </dev/null 2>/dev/null \
  | openssl x509 -noout -issuer -subject -dates -ext subjectAltName
```

Report DNS record values only for public operational records (no DKIM private keys/tokens), certificate issuer/subject/validity/SAN, Cloudflare proxy/SSL/TLS mode summary, and DirectAdmin/Let's Encrypt auto-renewal enabled + next-renewal evidence (booleans/dates only).

**G. Provider/admin status and cutover-map observations (secrets/PII prohibited):**

- Integrations/Notifications read-only admin screens: report configured/ready/verified/presence **booleans** for email, WhatsApp/Meta, SMS.ir, Google, Stripe, ChatGPT Ads, Meta Pixel; provider account mode/state booleans; Meta template approval state names/languages/status/category/parameter count/verified_at only (no token/WABA/phone/email/contact/test destination). For `dzn_integration_settings_v1` never run `option get`; use admin redacted presence or an approved read-only diagnostic that returns only readiness/secret-presence booleans.
- Notification rule cutover: use the typed §3.2 result for `dzn_notification_rule_cutover`; validate the **entire** map as an object whose every value is boolean before emitting any result (PHP `engineOwns()` uses truthiness, so non-boolean/malformed values may still enable cutover and are `invalid_cutover_map`). Report event keys/booleans only; `invalid_cutover_map`/`unavailable` stops collection and must never be treated as present/off — escalate per register §1.6. `absent` is accepted only when the read positively reports the option does not exist. Escalate if any event is enabled, especially `booking.confirmed.student`; keep cutover off. Do not dump notification bodies/recipients/history.
- Live provider diagnostics beyond Phase 0 (Stripe live activation/webhook verification, Google Workspace/Classroom/Meet writes, Meta template discovery/approval refresh, SMS/email monitoring) require an explicitly approved read-only dispatch/material, never direct session execution; record run IDs/artifacts sanitized.
- GitHub read-only metadata (WP-M1/Phase 3): current ruleset required checks/environment branch policy/secret **names only** via read-only API/UI; never secret values, never dispatch workflows.

### 3.3 Explicitly prohibited in WP-M1 evidence

No secret values, API keys, OAuth client secrets/tokens/codes, DB passwords/usernames/DSNs, `wp-config.php` contents/salts, private keys, `authorized_keys` contents, cookies/session records, provider account credentials/WABA IDs/phone numbers, student/teacher/guardian/admin PII, email/phone/contact values, notification test destination/history contacts, payment/card data, raw backups/Dumps/public_html, raw `phpinfo()`/env/cron args/user meta, raw `.htaccess`/vhost/access-control lines or log lines with personal data. No production writes, updates, migrations, restores, prune, cache flush, service restarts, provider sends, deploys or corrective workflow dispatches by this package.

## 4. Dependencies, ownership boundaries and Phase 3/4/9 requirements

- **WP-D4 (C-16/C-17/C-18, C-12 service side):** owns playback-gateway/recorder-archiver/infra/Pi source map; WP-M1 consumes its §8 host/Pi runtime evidence requirements (service units, archive forced command/root, PostgreSQL/FFmpeg/Egress, Tailscale/SSHFS, playback/security, Pi companion). Not re-audited here.
- **WP-D5 (C-19/C-20):** owns all 30 workflows, deployment/diagnostic tooling, worker/WorkerHealth and C-01 support map; WP-M1 consumes its runtime requirements (workflow/GitHub controls, backup/prune/restore, WorkerHealth, diagnostics privacy/bootstrap caveats). Not re-audited here.
- **WP-C3/C1/B1/C2/A1/D1/D2/D3:** own recording/consent business, provider integration, finance/payment, notification/classroom/attendance, booking/enrolment, bootstrap/schema/identity, admin/portals, theme/tuner source. WP-M1 only records their C-01 host/provider baseline surfaces and does not repeat their findings or source evidence.
- **Findings/risks to carry without duplicating detail (all remain OPEN/unchanged):**
  - `ORP-RISK-003` (host/db/worker/provider/backup state not fully verifiable from repo) → WP-M1 approved read-only evidence/§3 + Phase 3/9.
  - `ORP-RISK-004` (backup freshness/offsite/restore unverified) → WP-M1 read-only backup fields + Phase 9 restore rehearsal/isolation gate.
  - `ORP-RISK-002` (no anonymised production-representative staging) and `ORP-RISK-009` (full production-like failure/soak tests conflict) → WP-M1 records staging/DR requirements; separate Administrator approval/isolation required before Phase 4/9 execution; no production data copy.
  - `ORP-RISK-010` (provider limitations) → provider doubles/test limitations recorded; no live provider writes claimed.
  - `ORP-OPS-001` (static-serving diagnostic regex defect, P3 confirmed) → blocks static diagnostic until separate approved tool fix or sanitized operator report; no code change in this docs-only package.
  - `ORP-INFRA-001` (CLI PHP 8.1.34 vs 8.3 pin; web PHP unverified; P2 potential) → WP-M1 web PHP/SAPI/extensions/limits evidence; Phase 3/9 compatibility/upgrade assessment.
  - `ORP-INFRA-002` (Pi forced-command/root mismatch, P1 potential) → WP-M1 read-only host/Pi forced-command/root/helper evidence before deployment-impact conclusion; remediation Stage B only with exception.
  - `ORP-INFRA-003`/`004`, `ORP-SEC-003` (recorder router unit/config/auth) → WP-M1 host/service/network evidence; Phase 3/4 runtime/security.
  - `ORP-INFRA-005` (backup prune docs/impl mismatch), `ORP-INFRA-006` (lock-cleanup ownership) → WP-M1 host prune/cron/lock evidence; Phase 3/4/9.
  - `ORP-SEC-006` (diagnostic output/log/artifact exposure) → WP-M1 requests minimized sanitized reports; review access/retention Phase 3/4/8.
  - `ORP-OPS-003`/`004` (WorkerHealth/diagnostics failure-signal/failure-isolation) → WP-M1 live WorkerHealth/Diagnostics state; Phase 3/7/8.
  - `ORP-NOT-002` (confirmed P1 rule-bridge mismatch) → WP-M1 read-only cutover-map containment check; keep cutover off; remediation Stage B with exception.
  - `ORP-DATA-001` (P1 potential migration marker/verifier risk) → WP-M1 approved read-only schema/migration-state check; Phase 3/4 fault injection.
  - `ORP-SEC-001`/`002` (Support View cookie/session potential) → no host field in WP-M1; Phase 3/4 real cookie/session tests (Administrator precaution already noted in register §1.6).
  - `ORP-DEP-001` (workflow safety-control differences) → WP-D5/Phase 3 owner decision; WP-M1 only records read-only GitHub protection/secret-presence checks.
- **Phase 3/4/9 runtime requirements:** live WordPress/MariaDB/PHP/plugin/theme/static-serving/provider/backup/restore/provider-integration/browser/worker verification; approved anonymised staging/representative data; restore/RPO/RTO and DR rehearsal; provider failure/soak tests in isolated environments; no production writes from sessions. Source verification here never substitutes for those.

## 5. Component/package status recommendation and proposed shared-doc deltas

- **C-01 recommendation:** **C-01 source investigation complete for Phase 1 source scope** (`SOURCE_COMPLETE` for source scope only, subject to coordinator acceptance): all in-scope repository source relevant to C-01 host baseline, host tooling/contracts and provider-account boundaries has been read/mapped (no unread in-scope source remaining in WP-M1 scope); live host/provider fields remain explicitly unverified approved A-11 deferrals with owner/actions for WP-M1 operator evidence and Phase 3/4/9. C-01 is **not** runtime-verified; its Phase 1 runtime/host requirements remain open in register §1.5/§5.
- **WP-M1 package status:** source investigation and approved read-only evidence request **complete for this docs-only deliverable**; operator evidence **not yet collected** (no live production access/dispatch in this session). Next actions for coordinator/WP-M2: (1) seek Administrator approval of the §3 read-only operator checklist and/or permitted read-only diagnostic dispatch (including separate approved ORP-OPS-001/ORP-SEC-006 tooling fix if needed); (2) operator/coordinator collects sanitized evidence and records it in a follow-up WP-M1 evidence record with dated fields; (3) WP-M2 reconciles shared docs and uses C-01 source completion + explicit owner/action deferrals for gate readiness; (4) independent reviewer verifies Phase 1 completeness. **No Phase 1 gate pass is claimed or declared here.**
- **Proposed coordinator-only shared-doc deltas (not edited by WP-M1):**
  1. `17-PHASE1-COVERAGE-REGISTER.md`: record WP-M1 evidence path and C-01 source-scope completion with approved live host/provider fields explicitly deferred (A-11) and owner/actions; if accepted update source-complete count to 20/20 with runtime still open; no Phase 1 gate pass.
  2. `PROGRAMME-STATUS.md`: record WP-M1 source package/PR checkpoint; keep phase/gate/criteria/finding counts unchanged; note no live production access and the historical 2026-12-17 recorded deploy d06aa46d as recorded baseline only, with current release pointer to `PROGRAMME-STATUS.md` §3/§6 (PR #1317 run 51317356463 build main-e346373ed42c; PR #1319 run 51323721010 build main-3ab36b69fe53).
  3. `02-PLATFORM-INVENTORY.md` §5 and `03-ARCHITECTURE-MAP.md`: cross-reference WP-M1 C-01 field map/operator checklist; keep host/provider labels UNVERIFIED until evidence; no new architecture/host claims.
  4. `08-AUDIT-FINDINGS.md`/`07-RISK-REGISTER.md`: no new finding/risk IDs opened; existing findings/risks cross-referenced unchanged (non-finding Phase 3 notes in §2.3 remain observations only).

## 6. Local checks, environment and read-only verification record

- **Local environment:** host native PHP `8.3.35` on macOS; Docker unavailable (no container parity claimed); no production/host runtime executed. Local commands run on the final working tree: `tools/ci/check.sh doctor`, `tools/ci/check.sh lint`, `git diff --check`; results recorded in the PR body and checkpoint below.
- **Read-only external inspection this session:** `gh run view` on Phase 0 runs 49982477241/49982486461/49982481802, read-only download/inspection of the recorded release/OAuth diagnostic artifacts (to the session temp directory, not committed), and `gh run list --workflow deploy-production.yml --limit 10`. This is recorded GitHub metadata/artifact review, not new live host verification; no production workflow was dispatched and no production secret was read.
- **Scope check:** only this new file is tracked on branch `audit/orp-wp-m1-host-baseline-20261223`; shared docs, annexes, code, tests, config and workflows are untouched.
- **Review preflight:** exact-head sanitized diff, canonical root/no-symlink/special-file scans, working-tree/staged/untracked/index status, whitespace, config hashes and commit metadata are recorded in the PR body for the frozen candidate head; snapshot remains stable during review.

## 7. PR scope, self-review metadata and rollback

- **PR scope:** one new docs-only file `docs/engineering/orp/work-packages/WP-M1-HOST-BASELINE.md`; no code/test/config/workflow/shared-doc/annex changes.
- **Self-review record (exact head SHA and verdict metadata live in the PR body):** verified the full diff is the single owned file; content covers every C-01 field from register §1/§5 and provider/account X-01..X-09 baseline; recorded evidence is separated from live/unverified fields; operator checklist is read-only and avoids secrets/PII; no shared docs/findings/risks were modified; no production access/dispatch/secrets; local checks and single-file scope verified. Deliberately not verified and why: live host/provider state (no approval/access; deferred), static-serving rules (ORP-OPS-001 tool defect), backup/offsite/restore rehearsal (operator-only/Phase 9), staging/DR (no approved environment/approval), container parity (Docker unavailable), runtime/provider/browser/DB tests (Phase 3/4/9).
- **Rollback:** docs-only revert/removal of this new file in a follow-up PR; no production impact, no deploy or migration. Docs-only merge does not dispatch production. At WP-M1's historical evidence cutoff the last recorded deploy was run 49939062082/SHA `d06aa46d`; current release evidence is in `PROGRAMME-STATUS.md` §3/§6 (PR #1317 run 51317356463 build main-e346373ed42c; PR #1319 run 51323721010 build main-3ab36b69fe53; current production build main-3ab36b69fe53). This is recorded evidence, not a new live host claim.

## 8. Checkpoints

- **Checkpoint 1 — source investigation/document drafted (2026-12-23):** C-01 field map, provider/account baseline, approved read-only operator checklist, dependency/finding cross-references and status recommendation complete; local doctor/lint/diff-check and exact-head reviewer preflight/review pending commit/PR.
