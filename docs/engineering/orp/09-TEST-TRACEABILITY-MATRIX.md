# DZN-ORP-001 — Requirements-to-Test Traceability Matrix

**Phases:** 2–4 (framework active; execution pending)
**Baseline:** `origin/main` `a5f36308`, 2026-12-17

The matrix is the authoritative traceability between programme requirements, business rules
(`BR-*`), workflows (`WF-*`), invariants (`INV-*`), test cases and evidence. A requirement is not
verified until a test maps to it, runs in the stated environment, and the evidence is linked.

**Status values:** `NOT_STARTED`, `PLANNED`, `IMPLEMENTED`, `PASSING`, `FAILING_FINDING`,
`BLOCKED`, `UNVERIFIED_LIMITATION`.

## 1. Traceability register (template)

| Requirement | Rule(s) | Workflow(s) | Invariant(s) | Test case / evidence | Environment | Status | Finding/notes |
|---|---|---|---|---|---|---|---|
| Phase 0 baseline | — | — | — | `PROGRAMME-STATUS.md` §3 | Repository/GitHub only | PARTIAL | Host/provider/runtime fields unverified |
| Phase 1 inventory | — | All | — | `02-PLATFORM-INVENTORY.md`, `03-ARCHITECTURE-MAP.md` | Repository + read-only host | NOT_STARTED | Initial scaffold only |
| Phase 2 rules/workflows/invariants | BR-* | WF-* | INV-* | `04`–`06` docs + application/tests; coverage register `37` | Repository | IN_PROGRESS | Catalogues still draft; 56 findings OPEN/unwaived (25 confirmed/31 potential; 17 P1/33 P2/6 P3); finance + direct-term + consolidated review slices deep-audited; formal Phase 2 gate not submitted |
| Phase 3 code audit | — | All | All | Findings/evidence index | Read-only repo + isolated env | NOT_STARTED | Phase 3 not formally started (`PROGRAMME-STATUS` §1); preparatory Phase 2 source slices/findings and Stage B corrections available for later Phase 3 use — does not constitute Phase 3 execution |
| Phase 3 database audit | — | — | — | Read-only queries/diagnostics | Read-only production or anonymised copy | NOT_STARTED | Phase 3 not formally started; preparatory read-only production diagnostic run `51915157135` (record `36` §2.2) observed schema option `66` valid, 103 markers incl. 093/099/101/103, lock absent, projection mismatch 0, 093 role backfill expected 10/missing 0 for later Phase 3 use; formal migration verifier/fault injection pending (`ORP-DATA-001` OPEN) |
| Phase 3 financial audit | BR-020..029 | WF-PAY/REF/REN/DIR | INV-003/006/007/026 | Finance reconciliation evidence | Read-only + isolated | NOT_STARTED | Phase 3 not formally started; preparatory read-only diagnostic run `51915157135` observed no commercial refund/chargeback evidence rows, unmatched/deferred/rejected/reversed 0, reconciliation-pending 0, legacy unmarked accepted chargeback 0, open commercial exceptions `[]`, reconciliation commands `[]`, cursor present/valid, 7 open `finance_exceptions` (`snapshot_missing_for_lesson`) for Finance review; provider-side Stripe statement reconciliation pending Phase 8/9; FIN/ENR findings OPEN — preparatory evidence only, not Phase 3 execution |
| Phase 3 security/privacy | BR-004/050..055 | WF-ACC/REC/ADM | INV-010/011/019/020/021 | OWASP/ASVS evidence | Read-only + isolated | NOT_STARTED | Legal questions may be UNVERIFIED_LIMITATION |
| Phase 3 performance | — | Critical | — | Baseline measurements | Production-like isolated | NOT_STARTED | — |
| Phase 3 infrastructure/deploy | BR-060..063 | WF-ADM-07/08 | INV-029 | Host/deploy evidence | Read-only + CI | NOT_STARTED | — |
| Phase 4 functional/integration/regression | All critical BR | All critical WF | All critical INV | Test suite results | Disposable/isolated | NOT_STARTED | Existing CI tests mapped in §3 |
| Phase 4 concurrency | BR-001/011/017 | WF-INT/LES/PAY | INV-001/014/015 | Concurrent tests | Disposable | NOT_STARTED | — |
| Phase 4 failure injection | All | All critical WF | INV-008/009/012/027/028 | FS-01..FS-15 | Disposable/isolated | NOT_STARTED | §2 below |
| Phase 4 security tests | SEC rules | Auth/payment/recording | INV-010/020/021 | Security test plan | Isolated | NOT_STARTED | — |
| Phase 4 browser/device/RTL/accessibility | BR-002 | Portals/public/admin | — | Browser matrix | Test browser/devices | NOT_STARTED | Desktop/mobile/installed PWA/Persian RTL/a11y |
| Phase 4 mutation testing | Critical calculations/transitions | Finance/booking/enrolment | Critical | Mutation score evidence | Isolated | NOT_STARTED | Where practical |
| Phase 4 soak | All | All critical | Invariants | Long-duration soak report | Isolated/staging | NOT_STARTED | Leaks, queues, stale reservations, time-dependent failures |
| Phase 5 reviewer challenge | — | — | — | Reviewer reproducible evidence | Repository | NOT_STARTED | — |
| Phase 6 remediation regression | Findings | Affected | Affected | Per-remediation tests | CI + isolated | NOT_STARTED | Same-PR regression protection |
| Phase 7 monitoring | All critical | All | INV-012/017/029/030 | Dashboard/monitoring verification + escalation test | Production-like | NOT_STARTED | — |
| Phase 8 reconciliation/recovery | All | Recovery workflows | All | Level 1–4 policy tests, dead-letter/register tests | Isolated + production read-only verification | NOT_STARTED | — |
| Phase 9 DR/rollback | BR-063 | Backup/restore/deploy | INV-029 | Restore rehearsal + rollback demo with timings | Isolated env | NOT_STARTED | — |
| Phase 10 production verification | — | Operate | — | Controlled verification + soak report | Production (read-only/non-destructive) | NOT_STARTED | Min 7 days, preferred 14 |
| Phase 11 handover | — | Ongoing checks | All | Handbook/report/check evidence | Production/monitoring | NOT_STARTED | — |

## 2. Mandatory failure scenarios (Phase 4)

Each scenario must have reproducible evidence in an isolated/representative environment; failures
found enter `08-AUDIT-FINDINGS.md`.

| ID | Failure scenario | Expected safe behaviour / invariant | Linked invariants | Planned test approach / environment | Status |
|---|---|---|---|---|---|
| FS-01 | Payment succeeds but webhook is lost | Reconciliation detects payment vs internal discrepancy; safe recovery per level (no duplicate charge/activation). | INV-003, INV-004, INV-030 | Simulate provider success + dropped webhook; run reconciliation/read paths; verify detection and authorised recovery. Disposable stack + provider double. | NOT_STARTED |
| FS-02 | Repeated/duplicate webhook (and out-of-order) | Exactly one payment/activation/outcome; duplicates no-op/idempotent replay; verified refund/chargeback retained and reconciled when mapping/settlement available. | INV-004, INV-009 | Deliver same webhook multiple times, retries and reordered events; assert single authoritative records/lessons/notifications. **`ORP-FIN-002` remediation (PR #1372, reviewed head `4c065f2a`, merge `6e25a02c`; temporary DeepSeek review APPROVED exact — not GPT-6.2 approval) adds signed-webhook runtime scenarios (refund/chargeback before settlement/mapping, duplicate/reordered, interruption/retry, permanent mapping failure, reversal ordering/restoration) and two-process settlement/refund concurrency races; exact-head CI `51895005737` 22/22 passed; formal GPT-6.2 consolidated review returned ORP-FIN-004/005/006/007 OPEN; FIN-004 PR #1389 `75f1945d`, FIN-005 PR #1390 `bb7e0aaa`, FIN-007 PR #1391 `dc55c4bd` merged and deployed in `main-52bedf21005e` (formal/cross-model verification pending); FIN-006 remains PROPOSED `ORP-REM-039` (`38`, assessment `39`).** | PARTIAL (merged/deployed including current `main-8f9d044a2447`; consolidated GPT-6.2 findings OPEN) |
| FS-03 | Crash during enrolment activation | Transaction rollback or safe resumable state; no partial active enrolment or duplicate lessons; retry completes. | INV-002, INV-004, INV-005, INV-012 | Kill worker/process at critical points; restart; inspect state and resume recovery; prove no partial/dup records. | NOT_STARTED |
| FS-04 | Two students/teachers same slot concurrently | No conflicting confirmed booking; one winner, clean refusal for loser; external side effects consistent. | INV-001, INV-014 | Two-connection concurrency harness; booking stress style; inspect occupancy and Meet/Calendar. | NOT_STARTED |
| FS-05 | Failure halfway through reschedule | Two distinct boundaries: (a) **pre-commit/DB/transaction failure** atomically rolls back so the original occurrence remains applicable and no partial records/versions exist; (b) **post-commit external Calendar/Meet projection failure** keeps the valid locally committed arrangement and creates recoverable pending/version-ordered projection state—projection recovery is idempotent and must not blindly revert the committed local reschedule or assume the old occurrence still applies. | INV-001, INV-015, INV-027 | Separate fault injections: DB/guard failure before commit (assert rollback + original applicable); provider failure after local commit (assert committed arrangement, pending projection, version-ordered idempotent recovery). | NOT_STARTED |
| FS-06 | Notification provider unavailable (confirmed pre-acceptance failure) | Delivery retained/retried with bounded policy when provider failure is transient and non-delivery before acceptance is confirmed; failure state accurate. (If hand-off is unknown, apply the single ordered decision rule in `11` §5: containment/current eligibility first, then only an unknown outcome meeting every exact-request provider-idempotency condition may replay; otherwise FS-07's guard/Level 3 rule applies. Valid dedupe proof never overrides containment or an obsolete/cancelled action.) | INV-012, INV-017, INV-027 | Provider doubles returning timeout/5xx/rate limit with confirmed no acceptance; verify outbox pending/retry/backoff and no loss; also test unknown-without-proof vs unknown-with-valid-exact-request-dedupe vs valid-proof-but-contained/obsolete action (must not replay); cover accepted/unknown guard in FS-07. | NOT_STARTED |
| FS-07 | Provider accepts but delivery fails, or hand-off outcome is unknown | System records accurate failed/uncertain state and never claims delivered; accepted-then-bounce/failure reflected/escalated per policy; unknown hand-off not meeting every §5 exact-request condition (or now contained/obsolete) gets a durable block/next-dispatch guard installed before worker restart and **must not be blindly retried**, Level 3 review/escalation. Even with valid exact-request proof, a contained or obsolete/cancelled action is suppressed/escalated, never replayed. | INV-017, INV-012 | Separate doubles: accept then report failure/bounce (assert state/escalation, no false delivered); accept then timeout/unknown without proof (assert durable guard blocks dispatch before restart, zero duplicate send, Level 3); unknown with partial/expired proof (still blocked); valid exact-request proof on still-eligible action (bounded Level 1 replay allowed); valid proof on contained/obsolete action (no replay); inspect admin visibility. | NOT_STARTED |
| FS-08 | Scheduled worker stops | Monitoring detects missed heartbeat/pending backlog within target window; alert/escalation tested. | INV-012, INV-030 | Stop worker in test/staging; verify independent detection and alert/visible health status. | NOT_STARTED |
| FS-09 | Google Meet creation fails/unavailable | Booking/class visible failure state; recoverable without losing confirmed arrangement; no silent confirmation claim. | INV-027, INV-012 | Fault-inject Google API error/timeout; inspect booking/calendar/Meet state and recovery. | NOT_STARTED |
| FS-10 | Recording upload interrupted | Original retained until verified archive; failure visible; safe retry; no data loss. | INV-010, INV-028 | Interrupt upload/network; inspect temp/original, archive state, cleanup policy and retry. | NOT_STARTED |
| FS-11 | Migration fails during deploy | Deploy stops; maintenance/recovery activates; app-only rollback or operator restore path; no DB corruption. | INV-029, BR-063 | CI/disposable deploy simulation with failing migration; verify decision script, maintenance, app rollback vs DB restore boundaries. | NOT_STARTED |
| FS-12 | Slow external API | Controlled timeout; consistent records; no indefinite lock/worker starvation; bounded retries. | INV-027 | Latency/timeout provider double; verify timeout handling, transaction scope, locks, retries. | NOT_STARTED |
| FS-13 | Admin action double-submit (concurrent server requests) | One outcome; server-side replay/conflict/idempotency handling proves one state change and single audit even when two requests arrive; UI disable/double-click prevention is supplementary, never the sole assurance. | INV-009, INV-011 | Send two concurrent server-side requests for admin/provisioning/payment-link actions (bypassing/deferring UI guards); verify server conflict/idempotency/replay and one state change/audit. | NOT_STARTED |
| FS-14 | Student timezone change | Correct local display per applicable timezone; absolute class time unchanged. | BR-002 | Change student timezone; verify stored instant, AcademyClock display, notifications and calendar unaffected time. | NOT_STARTED |
| FS-15 | Payment after booking closure | Financial exception detected; no silent reactivation; no duplicate entitlement; accurate record, visible exception; staff-initiated full refund to original payment method is the default disposition for verified closure payments with authorised decision/reason/audit and 5 business-day SLA (1 business day duplicate/incorrect charge); no automatic reactivation/alternative enrolment/credit/waiver (Q-1 Option A, A-16.1, record `38`). | INV-026, BR-020 | Complete payment after request/offer expiry/closure; verify exception, absence of booking reopen, authorised disposition path and refund audit evidence. `ORP-FIN-001` containment PR #1369 tests deployed on `main-fa3dc3aa8cc7` and included in current `main-8f9d044a2447`; Q-1 policy APPROVED Option A (A-16.1, record `38`); Q-8 corrective evidence workflow PR #1388 merged `7e2be330` (reviewed head `5411ac76`, temporary DeepSeek review APPROVED exact, not GPT-6.2 approval); FIN-004 PR #1389 `75f1945d`, FIN-005 PR #1390 `bb7e0aaa`, FIN-007 PR #1391 `dc55c4bd` merged and deployed in `main-52bedf21005e`; formal/cross-model verification pending; FIN-006 remains PROPOSED `ORP-REM-039`; findings OPEN. | PARTIAL (containment deployed; policy approved A-16.1; findings OPEN) |

## 3. Existing test and CI surfaces (inventory starting point, not independent ORP coverage)

Source: `AGENTS.md` §2, `.github/workflows/pr-runtime-gate.yml`, workflow list at baseline. Phase 4
must inspect the actual tests to judge whether they test required behaviour or implementation
details.

| Area | Existing surfaces at baseline | Environment | ORP verification status |
|---|---|---|---|
| Lint/whitespace | `tools/ci/check.sh lint` (`php -l` tracked PHP + `git diff --check`) | Native PHP 8.3 / CI | VERIFIED_TOOLING (doctor OK locally; no diff yet at baseline) |
| PHP contracts/units | `PHP source contracts` job: many `platform/tests/*-contract.php` / `*-unit.php`, method-call check, JS units, tuner tests, production tooling contracts | Native PHP 8.3 / CI Ubuntu | Existing CI; independent mapping pending |
| Booking | Slot conflict runtime, booking stress (scenarios A–G, 2–100 workers, crash recovery, idempotent replay, partial overlap), booking release/notification/provisioning/concurrency/offer/priority/reoffer/sole-teacher hold units | Disposable MariaDB/WP in CI; host units | Mapping pending (`BK-04`/`BK-06` seeds) |
| Post-intro / enrolment | Post-intro runtime/recovery, academy enrolment/rebook/snapshot/dashboard phase6 runtime, direct-term runtime, record diagnostics runtime, intro cancellation/consent lifecycle | Disposable MariaDB/WP in CI | PARTIAL — existing direct-term successor runtime covers `plan_kind=full` only; `ORP-ENR-004/005/006` reproduction/runtime tests delivered in PR #1377 merged `18d6dadc` (reviewed head `5a52f8ee`, temporary DeepSeek review APPROVED exact) pending canonical deploy/formal verification; `STATE-01`/`BK-02` seeds mapped/pending |
| Finance | Finance runtime/schedule/manual payment/refund concurrency/intro context/statement email/promotion runtime, Stripe runtime E2E (PR #1374 deterministic scenario B timestamps), booking payment expiry/slot security, hardened extended read-only production diagnostic | Disposable + Stripe test/synthetic doubles in CI; read-only production diagnostic run `51915157135` | PARTIAL — FIN-001/002/003 corrective suites + signed E2E + two-process concurrency + read-only production aggregate diagnostic passed; FIN-004 PR #1389 (`75f1945d`), FIN-005 PR #1390 (`bb7e0aaa`) and FIN-007 PR #1391 (`dc55c4bd`) merged and deployed in `main-52bedf21005e` with temporary DeepSeek review APPROVED exact heads, formal/cross-model verification pending; FIN-006 remains PROPOSED `ORP-REM-039`; FIN findings OPEN/unwaived pending formal/cross-model verification; provider-side reconciliation and 7 open `snapshot_missing_for_lesson` finance exceptions remain (operator O-2 in `39`) |
| Notifications | Notification management/rule engine/template readiness/WhatsApp groups/booking coordination tests; provider bindings; ORP-NOT-001/002/003 corrective unit/contract/race tests | Native PHP contracts/units; disposable MariaDB/WordPress CI runtime | **PASSING (isolated/CI)** — full eight-dimension map, commands, CI/deploy and limits in [`29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md`](29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md); live production cutover/outbox/queue/provider delivery verification pending; ORP-NOT-001/002/003 remain OPEN |
| Recording/services | Recording decision migration runtime/behavior/UI/archive; recorder/archive and playback service tests; services test suite | CI (Docker/services PHP) | Mapping pending (`OPS-05` seed) |
| Security/access | Permission registry, delegated access, support view, legal pages, PWA, SEO contracts/units | Native CI | Mapping pending (`SEC-03/04/07` seeds) |
| Tuner | Node tests + benchmark + PHP contracts/units; synthetic only | CI Node 24/PHP | Real device/recording evidence explicitly blocked outside synthetic scope |
| Deployment tooling | RCA classifier/guard units, rollback decision/contract, scheduled regression contract, production tooling contracts, PR #1375 extended release diagnostic unit/contract + disposable release-diagnostic runtime step in `Post-intro runtime lifecycle` | Native CI + disposable MariaDB/WordPress CI | PARTIAL — hardened extended read-only release diagnostic reviewed/approved exact `659a1c6d`, merged/deployed `main-8f9d044a2447`, production run `51915157135` (`36`); conservative `cron_read_status=malformed` due unknown stored entries with structural classification/third-party distinction refinement in PR #1385 merged `c8108082` (reviewed head `68dc669d`, temporary DeepSeek review APPROVED exact); rollback lock/revalidation race PR #1382 merged `5765c75b` (`ae3268da`) and migrator session fencing PR #1383 merged `6ac29c04` (`f97b4c61`) with temporary DeepSeek review APPROVED exact heads, all pending canonical deploy/formal verification; consolidated GPT-6.2 review produced `ORP-DEP-002`/`ORP-DATA-003` and finance findings; independent mapping/formal verification pending |

## 4. Test matrix categories (Phase 4 planning)

- **Functional:** critical workflows and rules end-to-end with synthetic identities.
- **Integration:** plugin ↔ database ↔ providers (doubles or test mode) ↔ services/recording.
- **Regression:** existing suites + new regression tests for every fixed finding.
- **Concurrency:** slot claim, confirmation, payment idempotency, activation, refunds, schedule
  version, notification claim, playback markers.
- **Failure injection:** FS-01..FS-15 plus provider timeouts, DB failure, maintenance/rollback.
- **Security:** auth/authz/nonce/capability, webhook signatures/replay, secrets handling, recording
  access/privacy, log redaction, dependency/supply chain.
- **Performance:** baseline response/latency, queue throughput, DB query/lock hotspots, booking
  stress, resource trends.
- **Recovery:** reconciliation levels, dead-letter handling, backup/restore, deploy rollback.
- **Mutation:** critical calculation/guard functions (finance rounding/instalments/refunds, booking
  conflict/guards, activation idempotency, notification conditions) with surviving-mutant review.
- **Soak:** long-duration with synthetic traffic/data for leaks, queue buildup, stale reservations,
  resource exhaustion and time-dependent failures.
- **Browser/device/accessibility:** desktop, mobile, installed PWA, Persian RTL, keyboard/focus/ARIA
  and accessibility checks.

## 5. Evidence standards

Every test record must include: test/command, environment (native PHP 8.3 vs container vs CI vs
isolated stack vs production read-only), exact revision SHA, result, logs/artifact link (sanitised),
and limitations. Green unit tests do not prove live provider delivery, production data consistency,
or restore capability. Limitations are recorded as `UNVERIFIED_LIMITATION`.
