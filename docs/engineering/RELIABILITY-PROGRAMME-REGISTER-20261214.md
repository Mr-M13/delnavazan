# Reliability, Security and Operational Integrity Programme — register v1.1

- Programme: Delnavazan Reliability, Security and Operational Integrity Programme v1.0
- Phase: 3 (worker health inventory and diagnostics extension)
- Register date: 2026-12-14; refreshed 2026-12-16
- Evidence baseline: opened at `origin/main` = `021c5f0940afec1e561c78bb41bb9164c157bad8`
  (`Merge pull request #1105`); refreshed 2026-12-14 at `3f1597d918c6125009321d1ff9876a41cf144f44`;
  refreshed 2026-12-16 at `origin/main` = `d4aa74fd510ee2a3bcb17a05effb5ce3b8e374b0` after #1119,
  #1124–#1152 and the Phase 3 worker health work started
- Execution authority: OpenCode (AGENTS.md v3.0). Advisory input: ChatGPT review and the
  independent source-code audit. Advisory findings are leads; every status below is backed by a
  source or repository-evidence citation, not by a PR description.
- Status vocabulary: `VERIFIED_COMPLETE`, `IMPLEMENTED_UNVERIFIED`, `PARTIAL`,
  `CONFIRMED_DEFECT`, `SUPERSEDED`, `NOT_APPLICABLE`, `BLOCKED`.

This register is the canonical Phase 1 output. It exists so later phases implement only confirmed
gaps instead of re-deriving the twelve original improvement areas. Update it in the same PR as any
status change.

## 1. Evidence snapshot

| Item | Evidence | Status |
| --- | --- | --- |
| Source of truth | `origin/main` = `d4aa74fd51` (refreshed 2026-12-16); includes #1119 ATT-01 correction and #1126–#1153; register opened at `021c5f0940af` | verified |
| Production build | latest verified `Deploy production` run [49675750710](https://github.com/Mr-M13/delnavazan/actions/runs/49675750710) serves `7ed57fd9e6df673121ab3b672452e6d77a9a63fc` with schema 63 and passing smoke; current `main` `d4aa74fd51` is newer and not yet recorded as deployed | verified deployment record — production behind current `main` until dispatched |
| Required merge gates | Ruleset `Protect main` (id 25678884, active), strict up-to-date head, thread resolution required, five contexts: `PHP source contracts`, `Stripe runtime E2E`, `Post-intro runtime lifecycle`, `OAuth scope MariaDB regression`, `Booking stress runtime and fairness` | verified |
| Schema | `DZN_PLATFORM_SCHEMA_VERSION` = `63`; migrations merged through `099_booking_waiting_list` (with `098_post_intro_slot_conflict`, `097_meet_conference_occurrence_binding`, `094`–`096` direct-term renewal authority and `093` backfill) | verified |
| Open PRs | #1100 renewal reminder boundary, #1129 direct-term reconciliation CI, #1131 Settings → Courses tab, #1132 Overview snapshot consolidation, #1133 notification allowlist, plus this worker-health PR; #1102 and #1106–#1128 are merged | verified (2026-12-15) |
| Local toolchain | native PHP 8.3.35 with `pdo_sqlite`, `sqlite3`, `curl`, `mbstring`, `mysqli`; `tools/ci/check.sh doctor` matches CI PHP line | verified |
| Local runtime suites | no Docker CLI on this host | BLOCKED locally — runtime suites are CI-only per AGENTS.md §2.2 |
| Staging | no separate staging environment exists; disposable runtime stacks + production smoke are the only options | verified |
| Backup tooling | `install-production-host-tooling.yml` last succeeded 2026-11-22 (run 45014637727). Nightly cron runs host-side; no CI-visible proof of the newest point | PARTIAL — see BASE-04 |
| Restore | operator-only, `docs/BACKUP-ROLLBACK-RUNBOOK.md`; never exercised from CI | IMPLEMENTED_UNVERIFIED |
| Notification providers | Meta WhatsApp Cloud API and SMS.ir adapters shipped; no Telnyx adapter class remains; 7 files still name the retired provider (policy, legal guard, migration history) | PARTIAL — see NOT-05 |
| Academy Dashboard | #1095 architecture map merged; #1097 phase 2 shell merged; #1102 phase 3 tables + atomic rebook merged `b8a0973b`; later dashboard phases merged through #1125 | verified — coordinate, do not duplicate |

## 2. Active work reconciliation (P0)

### 2.1 Notification worktree (preserved, not lost)

A stale worktree at `/Users/hamed/Projects/delnavazan` was on
`notifications/delivery-and-enrolment-sms-20261211` at `08891e9a`, **59 commits behind `main`,
0 ahead**, with 18 uncommitted files (261 insertions / 51 deletions) and 2 untracked tests.

Preservation record — taken before any edit, outside the repository:

- `git stash create` object: `635528fdca74fd7385e3d1bac4c715cf92dbf713`
- diff: `/private/var/folders/nt/zvw9v95s5q7_113lsytfz6mm0000gn/T/opencode/dzn-programme-20261214/notification-worktree-08891e9a.diff`
- stat: `…/notification-worktree-08891e9a.stat`
- untracked tests copied: `teacher-principal-role-backfill-contract.php`, `-unit.php`

Reconciliation findings:

1. The worktree mixes **two unrelated concerns**. The `Migrator` (093), the `pr-runtime-gate`
   lines and both `teacher-principal-role-backfill` tests are **byte-identical to content already
   merged in `main`** (`dfdf30c8` is contained in `origin/main`). Those hunks are copies of merged
   work and must **not** be ported again.
2. The genuinely new work is the notification transport work: independent SMS outcome handling in
   `BookingAllocationNotificationWorker` and `BookingStudentNotificationWorker`, an
   `activated_teacher` notification, SMS-only dispatch, and the hand-off ambiguity guards. That work
   still needs a clean port onto current `main`, because 5 of the touched files also changed on
   `main` since `08891e9a`.
3. `booking-student-notification-unit.php` on `main` currently asserts the *defective* queue
   outcome (`state === 'cancelled'` when the booking-email switch is off). Those assertions remain
   valid only for the case where no other transport accepted; the port must add the accepted-SMS
   case rather than weaken the existing assertion.

### 2.2 Stale branches and worktrees

33 worktrees are registered. Only two branches have open PRs (#1102, #1100). The remainder are
either merged, superseded, or unreviewed session leftovers. They are read-only for this programme:
no worktree is edited, stashed, reset or force-pushed by this session. Notable duplicates:

- `portal/teacher-role-backfill-20261213` (`dfdf30c8`) is already in `main` — the worktree can be
  retired by its owner.
- `fix/post-intro-30-day-payment-window-20261208`, `payments/*-20261211`,
  `renewal/reminder-boundary-consistency-20261213` overlap approved policy already on `main`
  (#1001) or have an open PR (#1100).
- `academy/dashboard-phase4-20261214` is a later phase of the dashboard programme; this programme
  must not touch it.

## 3. Requirement register

Legend: ✅ verified complete · 🟡 implemented, unverified · 🟠 partial · ❌ confirmed defect ·
⛔ superseded · ➖ not applicable · 🚧 blocked.

### 3.1 Engineering baseline

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| BASE-01 | Reproducible local verification | 🟡 | native PHP 8.3.35 + required extensions; `tools/ci/check.sh` present | runtime suites need Docker/MariaDB, absent on host | document native-only path; rely on CI runtime gate |
| BASE-02 | Schema and migration ledger | ✅ | schema `62`; migrations through `097` merged; live deploy verified schema `61` → `62` on 2026-12-15 | upgrade path from older versions not exercised locally | covered by CI contract tests |
| BASE-03 | Release evidence | ✅ | deploy run [49510662271](https://github.com/Mr-M13/delnavazan/actions/runs/49510662271) serves `ffab8ac835d9` (2026-12-15T09:43Z, smoke PASS); prior run 49486548821 served `54c54da957eb` | smoke detail lives in the run record, not repeated here | record on each release |
| BASE-04 | Backup and restore readiness | 🟠 | install workflow success 2026-11-22; runbook exists | no CI-visible proof of the newest nightly point; restore never rehearsed | operator rehearsal in an isolated environment; report date |
| BASE-05 | Environment inventory | ✅ | no staging; disposable runtime stacks in CI; runtime suites documented in AGENTS.md §2 | — | none |

### 3.2 Notification delivery integrity

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| NOT-01 | Independent transport outcomes (email / WhatsApp / SMS / portal) | 🟡 | #1107 (`afee71d2`) keeps an accepted mobile hand-off durable: the student worker only becomes `cancelled` when the mobile transport is **not** accepted, the allocation worker stays `handed_off` when any transport accepted, and `last_error_code` only carries a genuine mobile failure | per-transport retry state is still aggregate; no provider sandbox runs on the host | **owner-listed open follow-up:** keep visible until per-transport outcome and retry evidence are verified |
| NOT-02 | Durable dispatch attempt before provider call | 🟠 | student worker leases the row (`state=sending`, `lease_token_digest`) and records `handoff_outcome_unknown`; allocation worker has a lease but no durable attempt id, and an ambiguous SMS outcome is stored on a retryable row without a next-dispatch guard | crash-after-acceptance for the SMS leg; allocation SMS can be resent after `sms_outcome_unknown` | **owner-listed open follow-up:** durable allocation-SMS attempt record and ambiguity guard; do not promise provider idempotency |
| NOT-03 | Duplicate worker execution / expired lease | 🟡 | lease digest + `attempt_count` + reclaim path | no runtime proof under concurrency | covered by booking-stress suite; add unit cases |
| NOT-04 | Provider readiness, template mapping, channel re-enable | 🟡 | `MetaWhatsAppTemplateAuthority/Discovery`, `SmsIrTemplateRegistry`, `IntegrationSettingsService`, `WhatsAppProviderReadinessReadService` | live provider approval state is external | read-only readiness check in Phase 3 |
| NOT-05 | Telnyx retirement | ⛔ | no Telnyx adapter class; remaining references are policy/history/legal guard | owner confirmation that no live Telnyx credentials are still used | targeted cleanup only in Phase 4 |
| NOT-06 | Primary vs fallback SMS policy | 🟡 | `SmsProviderRoutingPolicy`, channel policy | current fallback configuration not observed in production | verify read-only; no policy change |

### 3.3 Booking and scheduling

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| BK-01 | Atomic introduction rebooking | ✅ | #1102 (`b8a0973b`) merged the atomic rebook; `academy-intro-management-*` contracts and the disposable `Academy rebook runtime` job cover it | — | none; coordinate further schedule work with Academy dashboard owners |
| BK-02 | Atomic class cancellation | 🟡 | #1108 (`7069c3df`) implements one release/cancel transaction and stale-version refusal. The corrective PR includes `scheduleVersionId`, normalized reason, evidence-reference digest and actor in the cancellation key, reuses the stored committed `evidence_at` on identical retries, lets a fully validated replay return before fresh-write delivery guards (so `academy_unavailable` and `attested_non_delivery` retries replay after the scheduled start), and adds `academy-enrolment-runtime.php` regressions for the later-second identical retry across the start boundary, changed-reason/changed-note/changed-version refusal without extra events or commands, and a two-connection conflict retry where the second caller reads before the first commits | corrected code is not yet through required CI or independent review; the MariaDB runtime proof runs in the existing `Post-intro runtime lifecycle` check | merge after review and required CI; keep BK-02 open until that evidence is recorded |
| BK-03 | Schedule-version validation | ✅ | #1108: cancel now refuses a missing, zero or stale version with the same `stale_schedule_version` code `rescheduleClass` uses | — | none |
| BK-04 | Acceptance survives provisioning failure | 🟡 | #550 shipped; acceptance is durable in the confirmation row | end-to-end runtime proof | rely on `Post-intro runtime lifecycle` job |
| BK-05 | Calendar revision ordering on reschedule | 🟡 | contract documented in AGENTS.md; runtime suite covers two reschedules | — | none unless CI shows drift |
| BK-06 | Duplicate provider event prevention | 🟡 | `GoogleMeetClassroomAuthority` / provider revision fence | no direct read yet | inspect in Phase 2C |

### 3.4 Attendance and post-intro lifecycle

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| ATT-01 | Occurrence-bound attendance evidence | ✅ | #1119 (`54c54da957eb`, merged after #1115 `55b09176`): migration `097_meet_conference_occurrence_binding` (schema 62) adds durable `confirmation_version`; selection and publication share one confirmation snapshot; publication locks classroom/confirmation, checks transaction start, validates existing-row stamps and defers unreadable evidence as `occurrence_binding_unavailable`; stale-selection and interleaving regressions run in `Academy snapshot runtime`; deployed 2026-12-15 | no live Google Meet handshake exists | none; ambiguous cases still fall back to delivered-by-default completion |
| ATT-02 | Reconnect aggregation without double counting | 🟡 | `CanonicalAttendanceSettlementService`, `CanonicalAttendanceValidator` | no direct read yet | Phase 2D |
| ATT-03 | Delivered-by-default completion | ✅ | `intro-default-completion-contract.php` in the gate; 10-minute rule documented in AGENTS.md | — | none |
| ATT-04 | 30-day post-intro payment window | ⛔ → ✅ | #1001 merged; `payment-window-30d` worktree duplicates it | — | preserve, do not re-open |
| ATT-05 | Conflicting evidence → review state | 🟡 | `AdminAttendanceConfirmationService`, #1105 review-queue work | end-to-end path | Phase 2D |

### 3.5 Payment, entitlement and enrolment

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| PAY-01 | Webhook verification, mode separation, dedupe | 🟡 | `Stripe runtime E2E` gate; live/test readiness services | out-of-order replay not directly read | Phase 2E |
| PAY-02 | Idempotent activation | 🟡 | `PostIntroActivationService`, `insertNotificationIfMissing`, canonical lesson sequence | repeated activation under concurrency | Phase 2E |
| PAY-03 | Partial activation recovery | ✅ | #1084 diagnostics; `remove-stray-canonical-lessons` guarded command | — | none |
| PAY-04 | Canonical entitlement projection | ❌ (duplication) | architecture map §“Term progress has four incompatible calculations today” | which read each surface uses | STATE-01 |

### 3.6 Security and authorisation

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| SEC-01 | Permission registry and delegated access | ✅ | `permission-registry-unit.php`, `delegated-access-unit.php` in the gate | — | none |
| SEC-02 | Support View boundaries | ✅ | #1030; `support-view-*` contracts in the gate | — | none |
| SEC-03 | Recorder client provenance and token exposure | 🟠 | `livekit-client@2.23.0` is **vendored** at `theme/assets/js/vendor/livekit-client.umd.min.js`; the classroom page carries no lesson id or token in the URL (signed launch ticket in the URL fragment, exchanged by an authenticated `wp_rest`-nonce POST to `/livekit/session`); the token response is `no-store` + `Referrer-Policy: no-referrer` and the server revalidates ownership/window | the only CSP is `frame-ancestors 'self'`; a restrictive page CSP (`script-src`, `connect-src`, `media-src`) still needs browser/runtime verification | Phase 2F follow-up with a recorded page-level CSP test; do not add a CSP that could break LiveKit without that evidence |
| SEC-04 | Monitoring/diagnostics exposure | 🟡 | `DiagnosticsService`, `SupportBundleService`, playback `/metrics` | bind addresses and proxy rules not observed | verify read-only in Phase 2F |
| SEC-05 | Meta webhook challenge hardening | ✅ | #1113 (`948337bb`): shared `MetaWebhookChallenge` accepts only 1–256 bytes of valid UTF-8 with no control characters; both `MetaWhatsAppWebhookController` and `MetaGroupsWebhookController` validate it before echoing and emit `X-Content-Type-Options: nosniff`; behaviour and source contracts updated | no live Meta subscription handshake was performed | none; `MAX_BYTES` is the single adjustment point if Meta changes the challenge format |
| SEC-06 | CSV import resource limits | ✅ | #1109 (`2e546ca2`): `PeopleDirectoryImportService::MAX_BYTES` (1 MiB) and `MAX_ROWS` (1000); the controller checks `filesize()` before reading an upload and bounds a pasted body | very large well-formed imports above the row cap are refused by design | none |
| SEC-07 | Immutable GitHub Actions dependencies | 🟡 | workflows exist; pinning not yet audited | per-workflow SHA audit | governance PR (Phase 2F) |
| SEC-08 | Rate-limiter failure behaviour | 🟡 | reviewed the public limiters: booking request/day/preview admission and `PortalRateLimiter` deliberately fail open when transient/cache storage or the owner budget is unavailable; `StripeWebhookRateLimit` fails open only when WordPress option storage is absent and otherwise keeps a bounded option map; provider signature remains the trust decision | no runtime outage drill; fail-open here is a deliberate availability choice, not an authentication boundary | document the per-surface policy; operational visibility belongs to Phase 3 |

### 3.7 Operational observability and recovery

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| OPS-01 | Worker inventory with health evidence | 🟡 | current Phase 3 PR adds `WorkerHealthService`: all 31 recurring plugin hooks (including `dzn_portal_notification_retention`) have cadence, next schedule, last success/start/failure, callback-completion time, duration, error code and bounded pending count/sample-only oldest pending for main queues; per-hook non-autoloaded option evidence with database advisory lock; per-invocation tokens/active runs preserve overlapping completions and interruptions; abandoned/stale tokens move into bounded `timed_out_runs` with durable `worker_abandoned` failure evidence while a late completion can still reconcile its own success; active records cap 32 and timed-out records cap 64; outcome ordering is consistent by a stable per-hook invocation order assigned under the lock (same-second starts receive distinct orders): the newest invocation determines current health; older completions, interruptions, timeout reconciliation and active-run eviction are preserved separately as late-completion/late-interruption/late-failure evidence and cannot clear newer success or overwrite failure streaks; locked read clears both the option and WordPress `notoptions` cache so first creation is authoritative; controlled failure, actionable skipped, verified no-op (`already_completed`), explicit success and outcome-unknown signals distinguish returned callbacks from worker outcome; no-op evidence no longer hides missing/overdue schedules (those remain attention); delivery batch `failed`/`retryable` results and monthly statement outcomes map to health; no-match WhatsApp waiting-query, failed request-lookup and marker-write database failures map to `dzn_booking_no_match_failed` and fail the worker (an argument-free registered callback and unset marker keep the notice retryable, while a genuinely absent request stays a clean skip); required missing schedules, disabled workers (even when a recurring event remains scheduled) and intentionally disabled optional workers are distinct; no migration; seeded MariaDB lifecycle/mixed-state/truncation pending and cron coverage added to existing `academy-enrolment-runtime.php`; unit/contract tests exist locally | required CI on the new head and independent review are pending; explicit unit/contract gating and AGENTS.md update are split into a separate governance PR per AGENTS.md §1.1/§6; no live host walkthrough yet | merge code after review; open dedicated governance PR to gate the new tests; validate on production diagnostics after release |
| OPS-02 | Consolidate health into existing diagnostics | 🟡 | current Phase 3 PR adds `jobs.workers` to `DiagnosticRegistry` using `WorkerHealthService::summary()`: healthy/degraded/failed/not_configured states, missing-schedule/worker-failure/skipped/unknown-outcome attention, truncated ages explicitly labeled sample-only, and unreadable-queue degradation; `jobs.post_intro` and consent queue checks align with repository lifecycles and bounded per-state reads; `diagnostic-registry-unit.php` and worker health unit/contract tests exist locally | required CI on the new head and independent review are pending; unit/contract gating is split into the dedicated governance PR; no UI/browser walkthrough yet | merge code after review; gate tests via governance PR; verify Settings → Diagnostics on release |
| OPS-03 | Unified recovery workspace | 🟠 | Needs Attention + `post-intro-attention-unit.php`, coordination command centre | no single cross-domain projection | Phase 3 |
| OPS-04 | Portal partial-failure visibility | ✅ | #1086, #1096, #1098; `PortalAuthenticatedReadService` per-row resilience | — | none |
| OPS-05 | Playback resource bounds | 🟡 | #1112 (`06b47057`) added `AccessLog` rotation/bounded summary and throttled maintenance. The corrective PR makes replay markers publish atomically (complete private temporary file then exclusive hard link; duplicates still refuse `playback_grant_replayed` and maintenance never sees/deletes a partial `.json` marker), keeps unreadable markers fail-closed until the maximum grant lifetime, validates marker metadata and applies conservative max-lifetime retention to malformed records, replaces `glob()`/`readdir()` cleanup with an indexed append-only cleanup log per category and an O(1) `fseek()` byte-offset resume cursor bounded by `sweep_limit` and `sweep_scan_limit` (`DZN_PLAYBACK_SWEEP_SCAN_LIMIT`), where new publications append to the inactive log (so continuous publishing cannot starve requeued entries), legacy migration is tracked separately from publishing state, shares the removal budget across migration and indexed cleanup, and rotates once in bounded batches, failed requeue writes roll back only their own bytes against the true append offset, do not advance the cursor, and old logs survive until the new state is atomically committed; legacy migration clears retired control artifacts and removes/relocates every encountered entry so it completes under a low scan limit, and checks the migration-marker write result so a failed marker write keeps an empty legacy sentinel instead of rotating live sessions again, validates consistent created/expiry marker metadata (including conservative retention for inconsistent pairs), and adds integration regressions for in-flight temporary-marker safety, malformed/inconsistent metadata, publishing before first sweep, shared removal limits, continuous-publishing starvation, failed writes/interrupted rotation, bounded mixed live/expired ticket/marker cleanup including late and invalid byte cursors with zero directory reads, legacy migration directory-read bounds, six-process same-jti publication, and concurrent maintenance during marker production | required CI and independent review pending; the playback gateway is deployed separately and WordPress deploy does not verify its deployment; no live gateway host run | merge after review and required CI; deploy/restart the separate gateway and verify its host run before closing OPS-05 |

### 3.8 State consistency and technical debt

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| STATE-01 | One authoritative term-progress read | ❌ | architecture map: four incompatible calculations | which callers must move | Phase 4.1, coordinated with Academy Dashboard |
| STATE-02 | Consistent response semantics | 🟡 | application conventions exist | audit across reads | Phase 4.1 |
| STATE-03 | Quiet hours, golden hour, DST | ✅ | #928, #929, #942; append-only policy history | — | preserve |
| DEBT-01 | Component inventory and provenance | 🟠 | no composer/npm; LiveKit client vendored with version header | licence/checksum record | Phase 4.6 |
| DEBT-02 | Obsolete code and duplicate adapters | 🟡 | retired Telnyx references; legacy LiveKit assets | usage analysis | Phase 4.6, evidence-gated |

### 3.9 Regression and release

| ID | Requirement | Status | Evidence | Missing verification | Action |
| --- | --- | --- | --- | --- | --- |
| REL-01 | Cross-domain lifecycle regression | 🟡 | five required gates + runtime suites | full lifecycle not run in one pass | Phase 5 |
| REL-02 | Failure injection | 🟠 | booking-stress scenarios A–G, crash recovery, idempotent replay | notification/attendance/payment fault matrix | Phase 5 |
| REL-03 | CI duration and redundancy review | 🟡 | gate workflow published | timing history not analysed | Phase 5.3, no coverage reduction |

## 4. Confirmed defects (source-verified at `021c5f09`; resolutions noted)

1. **NOT-01 — accepted mobile hand-off recorded as cancelled.**
   `BookingStudentNotificationWorker::dispatch()`: when `eventChannelEnabled($eventKey,'email')` is
   false, the row becomes `cancelled` with `email_disabled_by_administrator` **even if WhatsApp/SMS
   was accepted**. `BookingAllocationNotificationWorker::deliver()` has the same shape via
   `$suppressed`. An accepted SMS therefore loses its durable success evidence and can be retried
   or reported as not delivered.
   **Implementation merged as #1107 and deployed in `3f1597d9`; owner keeps the independent-transport follow-up open.**
2. **BK-01 — destructive-first rebooking.**
   `AcademyIntroCommandService::rebook()` cancels the current confirmation (and releases its
   continuation/reservation) before the replacement is created. A failed replacement destroys a
   confirmed introduction. **Resolved by #1102 (`b8a0973b`).**
3. **BK-02 — class cancellation without an occurrence release / idempotency defects.**
   `AcademyClassCommandService::cancelClass()` skips `CanonicalLessonScheduleService::release()`
   when `$scheduleVersionId <= 0` and still cancels the lesson, leaving the occurrence and the
   cancellation in different states.
   **Implementation merged as #1108 (one release/cancel/rollback transaction), but the idempotency
   key omits schedule version/reason/note and `evidence_at` is regenerated under the same key so
   identical retries can also conflict; changed-payload and identical-retry corrective work and
   runtime proof remain open.**
4. **SEC-06 — unbounded People CSV import.**
   `PeopleDirectoryController::csvText()` reads the uploaded file whole and accepts an unbounded
   pasted body; there is no byte limit before parsing (the finance ledger importer already caps at
   500 rows, which is the pattern to follow).
   **Resolved by #1109 (1 MiB / 1000-row caps); deployed in `3f1597d9`.**
5. **OPS-05 — unbounded playback access log.**
   `AccessLog` appends forever and `summary()` reads the entire file for every metrics scrape;
   there is no rotation or cap.
   **Implementation merged as #1112, but replay-marker concurrency and full-directory `glob()`
   cleanup bounds remain defective; the separate playback gateway is not deployed/verified by the
   WordPress deploy, so OPS-05 stays open for corrective work and gateway verification.**
6. **STATE-01 — four competing term-progress calculations** (documented in
   `docs/engineering/ACADEMY-DASHBOARD-PHASE1-ARCHITECTURE-MAP-20261212.md`, line 236). Presentation
   can disagree with entitlement.

## 5. Superseded and not applicable

| Original assumption | Status | Reason |
| --- | --- | --- |
| Codex/DeepSeek split of duties | ⛔ | AGENTS.md v3.0: OpenCode is the sole execution agent |
| Amelia as booking authority | ⛔ | no Amelia code remains; only historical documentation |
| Telnyx notification acceptance | ⛔ | Meta WhatsApp + SMS.ir shipped (#1031); no Telnyx adapter class |
| 21-day payment window | ⛔ | 30-day post-intro policy approved (#1001) |
| Recorder runtime CDN dependency | ⛔ | LiveKit client is vendored locally (2.23.0), CSP present |
| A separate staging environment | ➖ | none exists; use disposable runtime stacks + production smoke |
| New booking engine / financial authority / dashboards | ➖ | explicitly out of programme scope |

## 6. Phase plan

| Phase | Work | PRs |
| --- | --- | --- |
| 1 | This register; preservation of the dirty notification work; evidence baseline | `docs/programme-register-20261214` (this PR) |
| 2A | NOT-01 fix + transport regression matrix (port the preserved work; do not re-add merged backfill hunks) | **#1107** merged |
| 2B | BK-02/BK-03 atomic class cancellation (coordinate with #1102 for BK-01) | **#1108** merged; **#1102** merged BK-01 (`b8a0973b`); BK-02 corrective PR adds idempotency-key/evidence fixes and runtime regressions, pending CI and independent review |
| 2C–2E | Provisioning, attendance and payment verification; only confirmed gaps | **#1115** superseded/corrected by **#1119** (`54c54da`, deployed; migration 097/schema 62) for ATT-01; BK-04/BK-06, NOT-02 (and owner-open NOT-01 verification) and PAY-01/02 remain |
| 2F | SEC-03/05/06 focused hardening; Actions pinning as a separate governance PR | #1109 (SEC-06) and #1113 (SEC-05) merged; SEC-03 page CSP and SEC-07 pinning remain; SEC-08 reviewed as deliberate fail-open |
| 3 | Worker health inventory + diagnostics extension + recovery projection | OPS-01/OPS-02 in the current `reliability/worker-health-20261215` PR (revised head pending CI/review; governance workflow/AGENTS split out); OPS-03 not started |
| 4 | STATE-01 canonical progress; OPS-05 playback bounds; DEBT inventory | **#1112** merged but OPS-05 stays open for replay-marker concurrency, cleanup-bound and separate gateway verification; STATE-01 and DEBT remain |
| 5 | Cross-domain regression, failure injection, release report | release PR + deploy |

Ordering is by risk, not by the original list. #1102 owns BK-01; this programme must not open a
competing rebook branch.

## 7. Blockers and owner decisions

- **Docker/runtime locally:** absent. Runtime verification stays CI-only; no local runtime claim
  will be made.
- **Backup rehearsal (BASE-04):** restore is operator-only. The programme can document and verify
  the tooling, but a rehearsal needs an owner-approved isolated target and a date.
- **Restore window:** decide whether a rehearsal may use a disposable host with a synthetic export
  (preferred) or must wait for a maintenance window.
- **#1102:** merged as `b8a0973b` on 2026-12-13 (BK-01 atomic rebook); no longer waiting for review.
  Coordinate further schedule-authority changes with the Academy dashboard owners.
- **Owner-listed open items:** OPS-05, NOT-01, NOT-02 and BK-02 remain open even where partial
  implementation is merged; BK-02 has both changed-payload and identical-retry (`evidence_at`
  regenerated under the same command key) defects, while OPS-05 still carries replay-marker
  concurrency/cleanup-bound defects plus separate playback-gateway deployment verification. Record
  corrective work and missing verification rather than marking them complete.
- **Release gate ordering:** dispatch the canonical deploy only after the push-triggered PR runtime
  gate run for the exact merge SHA has succeeded. A dispatch before that run completes fails the
  validated-commit gate (observed on run 49128369386; the retry after gate 49128344104 succeeded as
  run 49129045267).
- **Telnyx credentials:** owner confirmation that the retired provider has no live credentials
  before any code deletion.

## 8. Register maintenance

- Every programme PR updates the affected rows (status, evidence path, test, deployed SHA).
- A status may only move to `VERIFIED_COMPLETE` with a cited test or runtime job.
- Do not delete superseded rows; they are the record of why the programme narrowed.

## 9. Phase 2 checkpoint (2026-12-13)

| Merged PR | Merge commit | Programme item | Native checks |
| --- | --- | --- | --- |
| #1106 | `dbda711b` | Phase 1 register | docs-only |
| #1107 | `afee71d2` | NOT-01 transport outcomes | doctor, lint, booking-student-notification unit, 6 notification contracts |
| #1108 | `7069c3df` | BK-02/BK-03 atomic class cancellation | doctor, lint, method-call check, 10 academy/canonical contracts |
| #1109 | `3f1597d9` | SEC-06 CSV resource limits | doctor, lint, 3 people-directory contracts |
| #1111 | `d140b6ea` | register refresh | docs-only |
| #1112 | `06b47057` | OPS-05 playback bounds | services suite (recorder/archiver/playback), recording-archive contract, lint |
| #1113 | `948337bb` | SEC-05 Meta challenge bounds | 4 notification/webhook contracts, lint |
| #1114 | `7db3872e` | Phase 2 checkpoint register | docs-only |
| #1115 | `55b09176` | ATT-01 occurrence-bound intro evidence | academy shell unit/contract, Google Meet contract, default completion, post-intro attention, method-call check, Academy snapshot runtime |

All nine merge heads satisfied the five required checks on a strict up-to-date head; the docs-only
merges (#1106, #1111, #1114) did not trigger a production dispatch. Deploy run
[49160146714](https://github.com/Mr-M13/delnavazan/actions/runs/49160146714) succeeded for
`55b0917604e3` at 2026-12-13T20:34Z, so production serves the checkpoint commit.

Remaining confirmed or partial work, in priority order:

1. **BK-01** — #1102 is still the only owner; it has not been rebased and must be resolved by its
   session, not duplicated here.
2. **NOT-02** — a durable allocation-SMS attempt row; no provider idempotency promise is possible.
3. **STATE-01** — one canonical term-progress projection; it overlaps #1102's read-service work, so
   it was deliberately not started here.
4. **SEC-03** — a page-level CSP for the classroom/recorder surface with browser verification.
5. **SEC-04 / BASE-04 / SEC-07** — host bind/proxy inspection, an operator restore rehearsal and
   GitHub Actions SHA pinning (the last is a governance PR).
6. **Phase 3** — worker health inventory, diagnostics extension and the unified recovery projection
   are not started; OPS-01/02/03 remain 🟠.

## 10. Phase 3 checkpoint (2026-12-15)

| Work item | Evidence | Status |
| --- | --- | --- |
| Baseline reconciliation | `origin/main` = `d4aa74fd51`; latest verified production deploy run [49675750710](https://github.com/Mr-M13/delnavazan/actions/runs/49675750710) serves `7ed57fd9e6df` (schema 63, smoke PASS); current main `d4aa74fd51` is not yet deployed; #1119 (`54c54da`) corrected ATT-01 and deployed via run 49486548821; #1102 (`b8a0973b`) merged BK-01 | verified (production record) |
| OPS-01 worker inventory + health evidence | revised PR adds `WorkerHealthService` (31 recurring plugin hooks incl. portal retention; per-hook locked options; per-invocation active runs and token-bound completion/interruption; hard-stop abandonment reconciled to durable `worker_abandoned` failure evidence and active-run cap 32; callback completion separate from failure/skipped/explicit-success/unknown outcomes; required missing schedule vs disabled-with-retained-event vs intentionally disabled; bounded per-state index-compatible pending scans with sample-only truncated ages (allocation queue ordered by `next_attempt_at, lease_expires_at, id` and verified by MariaDB EXPLAIN/handler-count fixture); monthly statement worker explicit completed/no-op/skipped/failure outcome signals; delivery workers map failed/retryable batch counts to health; no-match WhatsApp waiting-query, failed request-lookup and marker-write database failures map to `dzn_booking_no_match_failed` and fail the worker (an argument-free registered callback and unset marker keep the notice retryable, while a genuinely absent request stays a clean skip); no migration); existing runtime scripts gain seeded life-cycle/mixed-state/truncation, allocation-plan and actual callback regressions plus cron coverage; local native PHP 8.3.35 `worker-health-unit.php`/`worker-health-contract.php` pass | IMPLEMENTED_UNVERIFIED — required CI and independent review pending; explicit unit/contract gate + AGENTS.md change split into a dedicated governance PR |
| OPS-02 diagnostics consolidation | revised PR adds `jobs.workers` to `DiagnosticRegistry` with healthy/degraded/failed/not_configured mapping, missing-schedule/worker-failure/skipped/unknown-outcome attention, sample-only truncated age labels and unreadable-queue degradation; activation queue checks use repository lifecycle and bounded per-state probes | IMPLEMENTED_UNVERIFIED — required CI and independent review pending; governance gate split pending |
| OPS-03 unified recovery workspace | not started; remains open | PARTIAL / not started |

The `.github/workflows/pr-runtime-gate.yml` and `AGENTS.md` §2 contract/gate changes were split out
of the code PR per AGENTS.md §1.1/§6 into a dedicated governance PR; the code PR changes no workflow,
required-check name, ruleset context, permission or deployment control. The runtime pending/cron
checks ride an already-required runtime script. The owner-listed items OPS-05 (replay-marker
concurrency, cleanup bound, separate gateway deployment), NOT-01/02, BK-02 (idempotent-retry defect)
and OPS-03 remain open; this PR does not close them. Remaining next work after review/merge of
OPS-01/02: OPS-03 unified recovery projection, BK-02/OPS-05 corrective fixes, and the other Phase
2/4 gaps in priority order.

No claim is made that the platform is defect-free, fully secure, or verified beyond these runs. The
checkpoint covers the merged source, the required CI gates, and the recorded deploy; it does not
include a manual production walkthrough or a live provider handshake.
