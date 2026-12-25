# DZN-ORP-001 — Remediation Register

**Phase:** 6 — Defect remediation and architectural hardening (general Stage B not started; A-13
scoped Stage B corrections active since 2026-12-24)
**Baseline:** `origin/main` `fa3dc3aa8cc7caf71ca8824aacdde943ca217416` (PR #1369 ORP-FIN-001
merge), 2026-12-25 (historical baselines `980666fe` PR #1368, `6f459146` PR #1367, `a5f36308`, 2026-12-17)
**Current production:** `main-fa3dc3aa8cc7` (SHA `fa3dc3aa8cc7caf71ca8824aacdde943ca217416`, PR #1369 ORP-FIN-001 payment-after-closure containment),
canonical deploy run `51798558668` SUCCESS (dispatched 2026-12-25T14:18:48Z, completed 2026-12-25T14:21:28Z; before `main-432a9e469027`, schema 66 unchanged,
migrations identical, smoke PASS, maintenance not required; read-only diagnostic run `51798976726` confirmed build/schema/inactive maintenance/recording containment;
exact-head PR runtime gate `51796765351` SUCCESS 22/22, post-merge main gate `51797746211` SUCCESS 22/22, RCA guard `51796762220` SUCCESS;
temporary DeepSeek independent-session review cycle 5 APPROVED exact `1b3b83df` (not GPT-6.2 approval); previous production `main-432a9e469027` run `51766390451`;
operator provisioning of both Meet attendance actors still required; `ORP-FIN-001` is an additional OPEN finding beside the 38 inherited OPEN findings;
`32-PRODUCTION-DEPLOY-INCIDENT-AND-RECOVERY-20261225.md`)

This register is the authoritative record of approved remediation work. General Stage B
remediation is not authorised until consolidated Stage A findings are approved by the Academy
Administrator (except emergency containment through the existing authorised incident process,
recorded in §5). Administrator decision A-13 (2026-12-24) authorised scoped freeze exceptions for
named gate-blocking defects on separate branches/PRs; those scoped corrections are recorded in §4
and in [`21-STAGE-B-CORRECTIVE-IMPLEMENTATION-EVIDENCE.md`](21-STAGE-B-CORRECTIVE-IMPLEMENTATION-EVIDENCE.md)
§5. Merge/deploy does not close a finding; all 38 inherited ORP findings plus Phase 2 findings `ORP-FIN-001/002/003` (41 total) remain **OPEN/unwaived**.

## 1. Rules

- Every remediation item traces to exactly one or more approved findings in `08-AUDIT-FINDINGS.md`,
  a verified resilience requirement, or a documented operational necessity.
- One concern per PR; minimal, reviewable diff; no unrelated features, speculative refactors,
  formatting churn or wholesale rewrite.
- Prefer systemic root-cause correction over symptom patching; identify the single authoritative
  owner for the corrected behaviour.
- Critical operations require transaction integrity/atomicity, idempotency, concurrency protection,
  durable workflow state, structured error handling with correlation, bounded retries and
  post-recovery verification as applicable.
- Every remediation includes a regression test that fails before the fix (where feasible) and
  passes after; the independent reviewer verifies the fix and regression protection for
  comprehensive/high-risk changes per `AGENTS.md` §1.6.
- Required checks and production safety are never bypassed. Database or data corrections are
  separate, backed up, reviewed, tested and authorised.
- Deferred non-critical improvements stay in the backlog with a finding/risk reference; they are
  not silently dropped.

## 2. Remediation lifecycle

**Assurance status** (separate from merge state):
`PROPOSED` → `APPROVED_FOR_STAGE_B` → `IN_PROGRESS` → `IMPLEMENTED_CHECKS_GREEN` →
`REVIEWER_VERIFIED` → `CLOSED`; alternatives: `DEFERRED_BACKLOG`, `RISK_ACCEPTED_BY_ADMIN`,
`DUPLICATE`, `ROLLED_BACK`.

**Merge status** (tracked separately): `NOT_OPENED`, `DRAFT_PR`, `OPEN_PR`, `MERGED`, `DEPLOYED`
(plus production SHA/verification where applicable). A merged PR only updates merge status; it
does **not** advance assurance to `REVIEWER_VERIFIED` or `CLOSED`, close the finding, or pass a
Phase 6 gate. An `AGENTS.md` §1.6 PR merge completion path is never remediation closure or
independent verification. A merged fix without independent verification stays
`IMPLEMENTED_CHECKS_GREEN` (finding `FIXED_PENDING_VERIFICATION`) until the independent reviewer
verifies that exact fix and regression protection.

A remediation is `CLOSED` only with: merged PR URL and head SHA (merge status `MERGED`/`DEPLOYED`),
required checks green at that exact SHA, **independent reviewer `APPROVED`/verified evidence for
the exact fix revision**, regression test location/result, deployment state (production SHA if
deployed or docs-only no deploy), post-deploy verification where applicable, and finding
resolution evidence. If the reviewer is unavailable, the remediation stays open pending
independent verification; it is not closed by merge exception.

## 3. Remediation item template

| Field | Content |
|---|---|
| Remediation ID | `ORP-REM-NNN` |
| Finding(s) | `ORP-*-NNN` IDs |
| Approved scope | Exact change boundary and what is excluded |
| Root-cause fix | Systemic correction and authoritative owner |
| Risk / rollback | Production/security/data impact, rollback plan, migration compatibility |
| Regression test | Test file/case(s) and expected failure-before/pass-after evidence |
| Reviewer | Verdict, reviewed revision, findings disposition |
| Checks | Commands and environment; CI run URL and exact SHA |
| Deployment | Production SHA / not deployed reason / post-deploy smoke |
| Assurance status | Lifecycle state (`PROPOSED` … `CLOSED`) |
| Merge status | `NOT_OPENED` / `DRAFT_PR` / `OPEN_PR` / `MERGED` / `DEPLOYED` (separate from assurance) |
| Evidence links | PR, commits, runs, artifacts, audit events |

## 4. Active remediation items

General Stage B remediation has not started. The following A-13 scoped corrections are implemented,
merged and deployed; their assurance status is `IMPLEMENTED_CHECKS_GREEN` (not `CLOSED` and not
`REVIEWER_VERIFIED` for formal gate closure) and the linked findings remain **OPEN**. Temporary
DeepSeek V4.1 Flash 1214 max independent-session reviews are source reviews only, not GPT-6.2
approval; exact verdict/advisory records are in the PR bodies, `21` §5.2 and (for ORP-NOT)
[`29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md`](29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md).

| ID | Finding(s) | Title | Priority | Status | Owner | PR / SHA | Notes |
|---|---|---|---|---|---|---|---|
| ORP-REM-001 | `ORP-CLS-002` | Classroom briefing unresolved-attendance constant | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1342 merge `1bd7bbaa`, head `706c6e41` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51617591156` (`main-1bd7bbaaaf2c`), schema 66/smoke passed; finding OPEN pending formal verification |
| ORP-REM-002 | `ORP-GOV-001`, `ORP-GOV-002` | Configuration Centre REST handlers/dry-run freshness | P2 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1343 merge `3f8aa4c5`, head `bb972c16` | Temporary DeepSeek flash max review APPROVED exact head after P3 correction; deploy run `51619285593` (`main-3f8aa4c56ae3`); findings OPEN |
| ORP-REM-003 | WP-C3 §7.2 observation — admin notice publication bypasses draft validator | Central notice draft validation on publication | P2 control gap | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1345 merge `ea323cf3`, head `c8672903` | Temporary DeepSeek flash max review APPROVED exact head after P3 correction; deploy run `51623741334`; observation remains tracked/not waived |
| ORP-REM-004 | `ORP-GOV-003` | Pricing preview submitted-region scope | P3 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1346 merge `42b8f152`, head `656fbaac` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51626977662`; finding OPEN |
| ORP-REM-005 | `ORP-GOV-005` | Legal version metadata parity | P3 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1347 merge `4c2c65f5`, head `7a8188fb` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51631139133`; finding OPEN |
| ORP-REM-006 | `ORP-INFRA-006` | Deploy lock ownership token | P3 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1349 merge `576f075b`, head `72674c32` | Temporary DeepSeek flash max review APPROVED exact head after P3 correction; deploy run `51635479709`; finding OPEN |
| ORP-REM-007 | `ORP-SEC-001` | Support View guard exemption scope | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1350 merge `4dcd9810`, head `c5caaf19` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51638851882`; finding OPEN |
| ORP-REM-008 | `ORP-SEC-002` | Support View containment/session evidence | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1351 merge `0b09016f`, head `e9ffd18a` | Temporary DeepSeek flash max review APPROVED exact head after two cycles; deploy run `51646009139`; finding OPEN |
| ORP-REM-009 | `ORP-NOT-002` | Booking-confirmed rule bridge authoritative ids/facts | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1352 merge `91be9863`, head `78add3e5` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51649902944`; isolated/CI verified; live queue/provider verification pending; finding OPEN (`29`) |
| ORP-REM-010 | `ORP-NOT-001` | Rule-engine cutover dotted keys/coverage/preconditions | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1353 merge `119cb63d`, head `fbae4fa9` | Temporary DeepSeek flash max review APPROVED exact head; deploy run `51653872784`; cutover remains off/default; live verification pending; finding OPEN (`29`) |
| ORP-REM-011 | `ORP-NOT-003` | Atomic idempotent post-intro resend/reminder | P2 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | #1355 merge `21660cea`, head `1ce69a49` | Temporary DeepSeek flash max review APPROVED exact head after two corrected cycles; deploy run `51660893841`; S1–S8 MariaDB races passed in CI; live runtime concurrency pending; finding OPEN (`29`) |
| ORP-REM-012 | `ORP-GOV-006` | Privacy and cookie draft alignment/verification; conditional publication and temporary-disable consideration (A-15.1) | P2 | IN_PROGRESS | Execution Lead + Administrator/legal | — | Administrator approved preparation/alignment and verification; consent-first Meta Pixel implementation deployed/contract-tested; correction drafts remain unpublished pending owner/legal review; published disclosure accuracy verification, legal publication and operator temporary-disable consideration tracked; no unreviewed legal claim published; finding OPEN |
| ORP-REM-013 | `ORP-GOV-004` | Tiered retention requirements and aligned recording/privacy policy (A-15.2) | P2 | IN_PROGRESS | Execution Lead + Administrator/legal | — | Requirements for seven retention categories prepared in `30-TIERED-RETENTION-POLICY-REQUIREMENTS-20261225.md`; final periods/publication subject to legal/privacy review; existing 10/25-year wording not assumed appropriate; Meet capture/transcription containment remains active; finding OPEN |
| ORP-REM-014 | `ORP-SEC-004` | Remove unnecessary browser `ipwho.is`/external region lookup (A-15.3) | P2 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1359 merge `cdf44f70`, reviewed head `e2578211` | Temporary DeepSeek independent-session review APPROVED exact head (not GPT-6.2 approval); required CI 27/27 green; removed authority/theme `detectUrl`/`ipwho.is` and browser fetch, retained stored/manual/default region selection, added privacy contract + Node zero-network unit wired into required CI, AGENTS §2 synced; canonical deploy run `51731193524` committed the files then failed smoke with runner HTTP 403 and auto-rollback failed on an archive extraction defect; approved recovery run `51731649304` restored availability; live smoke PASS and Chromium browser verification PASS (zero `ipwho.is`, default/manual/stored/placeholder) on `main-cdf44f70dfa2`; rollback fix PR #1361 merged `09a63ae1`, clean canonical deploy run `51734061388` succeeded for `main-09a63ae12184`, and subsequent PR #1362 cleanup deploy run `51737302768` succeeded for `main-b521526869a6` (smoke PASS, schema 66 unchanged, maintenance not required, issue #1360 closed; `32`); finding OPEN pending formal/independent closure |
| ORP-REM-015 | `ORP-NOT-001`, `ORP-NOT-002`, `ORP-NOT-003` | Production read-only notification diagnostics and controlled-recipient operational verification (A-15) | P1/P2 | IN_PROGRESS | Execution Lead/coordinator | — | Package `29` accepted as implementation/temporary review/deployment/isolated evidence only, not full production operational verification; rule-engine cutover is kept off/default as containment (pre-run statement “production cutover map/outbox not yet read; read-only diagnostic pending” is superseded by run `51739878157` below); read-only queue/outbox/worker-health/delivery-state diagnostic implemented in PR #1363 (temporary DeepSeek independent-session review APPROVED exact `4a6b07bf`, not GPT-6.2 approval; CI 27/27; merged `2d6b4945`) and executed read-only as run `51739878157` (artifact `production-release-diagnostic-2d6b4945265324675790d6e336b7dfaca8d66174`; record `33`): production app `main-b521526869a6`, schema 66, cutover option absent/off/default, no active/draft rules, rule events processed=6/pending 0, empty canonical queue/outbox/attempts/deliveries/suppressions, both notification workers scheduled/healthy with recent successes and attention false, provider readiness booleans ready, historic provider aggregates/webhook replays only; no notification sent; controlled test-recipient provider verification and formal finding closure remain pending; no unintended messages to students/teachers |
| ORP-REM-016 | Notification diagnostics contract observation | Replace stale `notification-diagnostics-contract.php` and dispose of orphaned aggregate notification projection | P3 observation | COMPLETED | Execution Lead | PR #1362 merge `b5215268`, reviewed head `02221b03` | Replaced stale retired-UI contract with live-path contract covering `NotificationDiagnosticsReadService` capability/vocabulary/aggregate-only privacy, `DiagnosticRegistry`/`DiagnosticsController` wiring, notification-management redirect, behavior execution of `diagnostics-read-service-unit.php`, and removal of duplicate notification projection/import from `IntegrationControlPlaneReadService`/`NotificationManagementController`; wired into required `pr-runtime-gate.yml` PHP source contracts and AGENTS §2; local contract/integration/admin-overview/notification tests pass; temporary DeepSeek independent-session review APPROVED exact `02221b03` (not GPT-6.2 approval), exact-head CI 27/27; merged `b5215268` and deployed clean run `51737302768` (`main-b521526869a6`); no weakening/deletion without replacement; no new numbered finding |
| ORP-REM-017 | `ORP-INFRA-001` | Production web/CLI/worker runtime compatibility investigation and planned PHP upgrade | P2 | IN_PROGRESS | Execution Lead/WP-M1/Admin | PR #1364 merge `d2d30d2e`, reviewed head `0edafa73` | `31` §2 confirms production WP-CLI PHP 8.1.34 (past upstream security support), WP 7.2, schema 66, cron enabled; runtime probe read-only run `51743045442` (artifact `production-release-diagnostic-d2d30d2ef5798d4f838abd60164797a014e319fd`, prod app `main-b521526869a6`) observed `web_handler_process_names=["lsphp"]`, `.htaccess` readable with zero PHP handler tokens, crontab list succeeded with 3 non-comment lines and 0 WP-CLI/0 wp-cron lines; web/FPM and worker PHP versions/execution path still unverified, requiring authorised sanitized operator/host evidence; no unplanned production upgrade; tested PHP 8.3 upgrade/rollback plan required; finding OPEN |
| ORP-REM-018 | Deployment incident `32` / guarded auto-rollback | Repair automatic rollback archive staging extraction (wp-content-rooted archive extracted into `$stage` instead of `$stage/wp-content`) | P2 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1361 merge `09a63ae1`, reviewed head `7e7557eb` | 2026-12-25 deploy run `51731193524` failed smoke (runner HTTP 403 on dynamic routes) and auto-rollback refused with `backup archive is missing previous application files`; root cause is staging path mismatch (not missing archive); fixed extraction to `$stage/wp-content`, added source assertions + offline extraction regression in `production-rollback-contract.sh`; temporary DeepSeek independent-session review APPROVED exact `7e7557eb` (not GPT-6.2 approval); required CI 27/27; merged `09a63ae1`; clean canonical deploy run `51734061388` succeeded for `main-09a63ae12184` (smoke PASS, schema 66 unchanged, maintenance not required, issue #1360 closed; `32`); no new numbered ORP finding opened, all 38 findings remain OPEN |
| ORP-REM-019 | `ORP-CLS-001` | Meet standard-lesson attendance settlement authority handoff, pending recovery and actor provisioning/health | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1365 merge `cb4c5e64`, reviewed head `5a88e979` | Provider actor kept ingest-only; explicit capability-checked `settlePending`/`reconcilePendingSettlements`; Meet service hands off to dedicated-role `CanonicalAttendanceSettlementSystemActor` with strict marker/role/direct-grant/allcap validation and `provision()` repair; combined CLI provisioning + `settle_pending`, workspace worker recovery, settings/status readiness/pending count; temporary DeepSeek independent-session review cycle 2 **APPROVED** exact `5a88e979` (not GPT-6.2 approval); CI run `51752365170` green; merged `cb4c5e64`; canonical deploy run `51754397725` SUCCESS (`main-cb4c5e64178a`, schema 66 unchanged, smoke PASS, maintenance not required; read-only diagnostic run `51754820514`); production operator provisioning of both attendance actors not yet performed; finding remains OPEN pending operator provisioning/formal closure |
| ORP-REM-020 | `ORP-DATA-001` | Migration readiness: advance schema option only after all migrations/verifiers, align required/verifier lists, atomic fail-closed lock handling and recovery | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1366 merge `432a9e46`, reviewed head `41a392b7` | Removed pre-043–103 schema-option advance; added 093 required ledger entry and missing dedicated verifiers; atomic conditional-insert lock with ownership confirmation, value-matched compare-and-delete, progress lease refresh, bounded 5s fail-closed wait and stale (>=900s) reclaim; two-process race/unremovable-stale-lock fixture and contract wired into required checks; temporary DeepSeek independent-session review cycle 2 **APPROVED** exact `41a392b7` (not GPT-6.2 approval; cycle 1 CHANGES_REQUIRED lock findings resolved); exact-head CI `51764339548`/main gate `51765538091` green; merged `432a9e46`; canonical deploy run `51766390451` SUCCESS build `main-432a9e469027` schema 66 unchanged smoke PASS maintenance not required; read-only diagnostic `51766856955`; finding remains OPEN pending formal/cross-model verification and production 093 drift query |
| ORP-REM-021 | `ORP-INFRA-002` | Align Pi archive provisioning/forced-command helper, root/marker defaults, authorized_keys validation and redacted operation logging | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1367 merge `6f459146`, reviewed head `04967117` | `mbox-provision.sh` installs root-owned `pi-archive-shell.py` (0755) and writes/validates managed forced-command `authorized_keys` line (root/marker/rsync/log bindings) removing retired rrsync; root-run directory/log/pubkey/authorized_keys/marker operations use no-follow descriptor-relative `pi-archive-provision.py` (symlink/dangling/non-regular fail closed before read or metadata mutation); helper defaults align to `/mnt/mbox/DelnavazanRecordings`/`.delnavazan-mount`; raw `/tmp` command log removed and replaced by mode-0600 operation-label-only log (`DZN_ARCHIVE_LOG`); helper mkdir/rsync verify mount identity; new `services/tests/pi-archive-provisioning.php` exercises forced command, symlink/dangling/wrong-mode/duplicate/missing rejection, all `dzn-archive-op` operations, rooted rsync delegation and redacted log; temporary DeepSeek independent-session review cycle 1 CHANGES_REQUIRED at `aa5a1e0b`, cycle 2 **APPROVED** exact `04967117` (not GPT-6.2 approval); exact-head CI `51769410994`/RCA `51769407282` green; merged `6f459146`; post-merge main gate `51770793323` SUCCESS all 22 jobs; no production redeploy (production remains `main-432a9e469027`); finding remains OPEN pending approved Pi/host WP-M1 evidence, formal/cross-model verification and closure |
| ORP-REM-022 | `ORP-INFRA-003` | Add separate loopback-bound recorder HTTP/template router service and service/unit inventory contract | P2 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1368 merge `980666fe`, reviewed head `f9345912` | Adds `services/infra/delnavazan-recorder-router.service` running `bin/router.php` on fixed loopback `127.0.0.1:8091` that env cannot widen with worker/unit separation, hardening, mount ordering and restart; README/recording operations enable and inventory checklist; new `platform/tests/recorder-router-service-contract.php` wired into required PHP source contracts/pure tests; temporary DeepSeek independent-session review `ORP-REV-20261225-INFRA-003-01` (child `ses_d52c3705cffeb57ZKE3Pr2mYwn`; not GPT-6.2 approval) APPROVED exact `f9345912`; exact-head CI `51784808324` success 22/22 and RCA `51784808242` success; post-merge main gate `51787582215` SUCCESS all 22 jobs; no production/host change/redeploy (production remains `main-432a9e469027`); host service inventory WP-M1 and live endpoint evidence still required; finding OPEN pending host evidence/formal cross-model verification |
| ORP-REM-023 | `ORP-FIN-001` | Contain payment after introductory booking closure: cancel pending intro obligation/Checkout and expire unpaid continuation offers/Checkout atomically; reject delayed payments with finance exceptions and block activation before mutation | P1 | IMPLEMENTED_CHECKS_GREEN | Execution Lead | PR #1369 merge `fa3dc3aa`, reviewed head `1b3b83df` | Implements Path A and Path B containment without choosing Q-1 refund/credit/waiver policy: `IntroPaymentService::closeForBookingClosureWithinTransaction()` closes pending/failed obligations and local Checkout attempts inside `IntroLessonLifecycleService::close()` under the existing Student→Teacher roots, records `intro_payment_unreconciled` for a paid-closure race and updates/preserves no-show closure reasons; cancellation acquires the commercial account root before scheduling roots and `PostIntroCancellationService` expires issued offers, closes hosted Checkout attempts, includes `preparing` states, suppresses queued invitations and routes accepted purchases/preparations to `booking_closed_after_payment`; shared `PostIntroContinuationClosure` treats only a non-continue terminal decision as closure (never normal post-handoff `released`), and `PostIntroBookingLock` serializes cancellation/rebook/activation/continuation/preparation/outcome/administrative-completion/correction with re-read validation; downstream capacity/Term funding re-assert closure, activation refuses closed continuations before Enrolment/Term mutation and allows post-handoff retry only with an active successor claim; `CommercialPaymentService` rejects late success, unmatched repair and zero-value settlement with `payment_after_booking_closure`, resolves the original unmatched exception and replays deterministically; promotion closure maps to `post_intro_promotion_offer_closed`; `confirmationByBooking()` exposes `r.student_id` for guarded administrative completion; downstream settlement hook/capacity/Term funding use the shared closure predicate including legacy source_kind rows; no-show reclassification assertions preserve `student_no_show` coordination state and cancellation replay does not downgrade it; temporary DeepSeek independent-session review cycles 1–3 findings corrected; cycle 4 **APPROVED** exact `ecefe18a`, cycle 5 **APPROVED** exact `1b3b83df59ae339b426ee0dc081a8af3cb17c8e5` after fixing the test-only U settlement actor switch and advisory docs/JSON cleanup (child `ses_d52b01fd2ffekhwi9ZQEunTOQ4`; temporary substitution, not GPT-6.2 approval); exact-head CI `51796765351` 22/22, RCA guard `51796762220`, post-merge main gate `51797746211` 22/22, merged `fa3dc3aa`; canonical deploy run `51798558668` SUCCESS build `main-fa3dc3aa8cc7` schema 66 unchanged smoke PASS maintenance not required; read-only diagnostic `51798976726` verified build/schema/maintenance/recording containment; finding OPEN pending formal/cross-model verification |
| ORP-REM-024 | `ORP-FIN-002` | Contain out-of-order pre-mapping/pre-settlement verified refund and chargeback events: preserve reconcilable finance evidence/review and recovery/re-drive path without choosing Q-1/Q-2/Q-8 policy | P1 | PROPOSED | Execution Lead + Administrator policy | — (not opened; Q-8 policy confirmation pending) | Proposed from Phase 2 audit worker `ses_d52d597e4ffeUxqY3XQqszzP5G`: unmapped refund/dispute returns verified HTTP 200 terminal refusal with no re-drive; pre-settlement refund rejected `refund_exceeds_settlement` without re-evaluation; pre-settlement chargeback accepted but review consequence refused without purchase; requires visible exception/recovery contract and disposable signed-webhook runtime tests; finding remains OPEN/unwaived; no code change yet |
| ORP-REM-025 | `ORP-FIN-003` | Validate commercial refund currency against settled obligation and align refundable balance/assessment with accepted chargebacks per Q-7/Q-2 policy | P2 | PROPOSED | Execution Lead + Administrator policy | — (not opened; Q-7/Q-2 policy confirmation pending) | Proposed from Phase 2 audit worker `ses_d52d597e4ffeUxqY3XQqszzP5G`: `refundBalance` excludes accepted chargebacks; commercial refund intake bypasses currency validation; needs Admin chargeback set-off decision, controlled rejection preserving evidence, and runtime/currency-balance regression; finding remains OPEN/unwaived; no code change yet |

## 5. Emergency containment log

Active production P0 risks may be contained earlier through the existing authorised incident /
rollback / guarded corrective process with explicit approval as required. Record every action here
and create the corresponding finding/incident evidence.

| Date | Incident/finding | Containment action | Authorisation | Workflow run / audit event | Outcome |
|---|---|---|---|---|---|
| 2026-12-23 | `ORP-SEC-005`/`ORP-GOV-006` Meta Pixel pre-consent tracking and policy contradiction | Affirmative-consent default-deny Pixel loader/controls (#1317), compact consent presentation hotfix (#1319) | Academy Administrator A-12 | Deploy runs `51317356463`/`51323721010`; live browser verification recorded in `PROGRAMME-STATUS.md` §6/§9 | Consent-first Pixel deployed; published policy/legal review and operator disable/CAPI evidence remain open; findings OPEN |
| 2026-12-24 | Meet capture/withdrawal gap (WP-C3 §7.2) | Consent-first fail-closed Meet capture disablement and convergence (#1334/#1335/#1339) | Academy Administrator dispositions 2026-12-24 | Deploy runs `51584437392`/`51591349208`/`51608141765`; diagnostics `51609878090` and `51704160261` | Upcoming window 61 total / 0 configured / 61 disabled; `provider_control_verified=false`, automated capture remains disabled; provider capability/open observations preserved |

## 6. Deferred backlog

Non-critical improvements identified during audit that are not required for certification are
recorded here with rationale and risk acceptance/owner.

| ID | Finding/requirement | Reason deferred | Risk accepted by | Review trigger |
|---|---|---|---|---|
| — | — | — | — | — |

## 7. Stage B entry condition

- [ ] Stage A consolidated findings and executive report completed (`08-AUDIT-FINDINGS.md` §6).
- [ ] Independent reviewer challenged completeness and reproduced significant findings.
- [ ] Administrator approved the consolidated findings and remediation scope.
- [ ] Feature freeze remains active with exception process.
- [ ] Isolated test/changes environment and rollback/backup path ready for any data-affecting
      correction.
