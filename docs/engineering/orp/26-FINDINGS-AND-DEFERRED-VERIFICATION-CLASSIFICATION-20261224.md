# DZN-ORP-001 — Phase 1 finding/observation classification and deferred verification assignments (2026-12-24)

**Purpose:** satisfies the Academy Administrator's 2026-12-24 direction to classify every outstanding finding and observation for the Phase 1 gate, distinguish later-phase verification from Phase 1 blockers, preserve all findings/residual risks, and assign deferred runtime/infrastructure/provider/recovery verification with evidence, dependencies and acceptance criteria.

**Legend:** `Gate blocker` = unresolved material source/control/legal/policy item requiring Stage B remediation or explicit Administrator disposition under register 18 §4.1 before Phase 1 PASSED; `No` = tracked for subsequent phase/verification and not a Phase 1 blocker on its own (still OPEN/unwaived); `Containment` = immediate operator/Administrator containment action; `Stage B` = remediation under A-13/Phase 6; `Ext` = external/production verification (WP-M1/Phase 3/4/7/8/9); `Admin` = Academy Administrator decision/approval required. Phase 1 source completeness/independent gate verification remains required for all findings and corrections; no finding is closed or waived by this table.

## 1. All 38 open findings

| Finding | Sev/type | Gate blocker? | Containment | Route / owner / exact next action |
|---|---|---|---|---|
| `ORP-OPS-001` | P3 confirmed | No | No | Candidate source repair merged #1326 (balanced awk); WP-M1/Phase4 live read-only static diagnostic re-run after confirmed deployment; owner Execution Lead/WP-M1. |
| `ORP-INFRA-001` | P2 potential | No | No | Ext Phase3/9/WP-M1: measure web PHP/FPM and host runtime; plan PHP 8.3 host upgrade with Administrator/operator; owner WP-M1/Admin. |
| `ORP-ENR-001` | P1 potential | No — evidence supplied | No | Read-only reconciliation complete (`24-ORP-ENR-001-RECONCILIATION-20261224.md`): no payment/entitlement discrepancy; formal independent gate verification required before any status change; provider projection follow-up routed to Phase3/4/8; owner coordinator/WP-M1. |
| `ORP-ENR-002` | P2 potential | No | No | Phase3/4/8 runtime same-Term reproduction and competing-progress projection audit; if reproduced, Stage B remediation decision; owner Execution Lead. |
| `ORP-ENR-003` | P2 potential | No | No | Phase3/4/8 caller/entry-point verification for five R2 command classes; Administrator/owner decision if R2 entry point is required; owner Execution Lead. |
| `ORP-GOV-001` | P2 confirmed | **Yes** | No | Stage B remediation: fix Configuration Centre REST `GET /configuration/values` `currentWithVersion()` call and `POST /configuration/validate` argument; add regression test; owner Execution Lead. |
| `ORP-GOV-002` | P2 confirmed | **Yes** | No | Stage B remediation: fix Configuration Centre REST publish dry-run `previewDraft` array/string TypeError and related preview/restore argument calls; owner Execution Lead. |
| `ORP-GOV-003` | P3 potential | No | No | Stage B low-priority/Phase3/4/8: honor `onlyRegions` in pricing preview or document intentional behavior; owner Execution Lead. |
| `ORP-NOT-001` | P1 potential | **Yes** | Conditional | Keep rule-engine cutover flag off/default until fixed; Stage B remediation: dotted-key ownership toggles sanitization/API contract; if Administrator explicitly defers, record risk decision; owner Execution Lead/Admin. |
| `ORP-NOT-002` | P1 confirmed | **Yes** | Yes — keep cutover off | Stage B remediation of `dzn_booking_confirmed` listener facts (delivery_id vs student_id) and copy variables; keep rule-engine cutover disabled; owner Execution Lead. |
| `ORP-CLS-001` | P1 potential | **Yes** | No | Stage B remediation/Phase4 runtime verification of Meet attendance ingestion actor capabilities and same-actor replay versus authorized recovery; owner Execution Lead. |
| `ORP-DATA-001` | P1 potential | **Yes** | No | Stage B remediation/Phase4 migration fault-injection and fast-path/verifier list alignment; owner Execution Lead. |
| `ORP-SEC-001` | P1 potential | **Yes** | Conditional | Maintain Support View operational precaution; Stage B remediation of request-guard early-return exemption scope; Phase4 HTTP tests; owner Execution Lead/Admin. |
| `ORP-SEC-002` | P1 potential | **Yes** | Conditional | Maintain Support View operational precaution; Stage B remediation of Exit/expiry session restoration/containment and server-side expiry evidence; owner Execution Lead. |
| `ORP-CLS-002` | P1 confirmed | **Yes** | No | Stage B remediation of undeclared `self::UNRESOLVED_ATTENDANCE` constant (use declared state set/guard); add synthetic execution/fallback test; owner Execution Lead. |
| `ORP-NOT-003` | P2 potential | **Yes** | No | Stage B remediation/Phase4/8 atomic idempotent admin resend/reminder command authority; owner Execution Lead. |
| `ORP-INFRA-002` | P1 potential | **Yes** | Verify host/Pi only | Stage B remediation/External Phase9/WP-M1: align Pi forced command/helper protocol/default root; verify host/Pi read-only configuration; owner Execution Lead/WP-M1. |
| `ORP-INFRA-003` | P2 potential | No | No | External Phase9/WP-M1 host/systemd inventory; Stage B/ops fix service/timer for recorder router; owner Execution Lead/WP-M1. |
| `ORP-INFRA-004` | P3 potential | No | No | Phase3/6: consume or remove misleading recorder env settings; config-to-behavior tests; owner Execution Lead. |
| `ORP-REC-001` | P2 potential | No | No | Phase3/4/8 Stage B hardening/runtime process-kill and concurrency tests for playback gateway session counter cleanup; owner Execution Lead. |
| `ORP-SEC-003` | P2 potential | **Yes** | Conditional operator check | WP-M1 read-only verify recorder HTTP bind/network/reverse-proxy exposure; Stage B remediation bearer/bind restriction or Administrator risk decision; owner Execution Lead/WP-M1/Admin. |
| `ORP-GOV-004` | P2 potential | **Yes** | Admin/legal | Administrator/legal decision on bilingual recording/research retention copy and policy drafts; publish corrected policy through approved process; owner Admin/legal/Execution Lead. |
| `ORP-GOV-005` | P3 potential | No | No | Phase6/Stage B metadata parity: align theme legal registry and `LegalPageProvisioner` versions from one authority; add parity contract; owner Execution Lead. |
| `ORP-SEC-004` | P2 potential | **Yes** | No | Administrator/privacy decision and Stage B remediation of third-party `ipwho.is` fallback or documented approved alternative; browser/privacy verification; owner Admin/Execution Lead. |
| `ORP-REC-002` | P2 confirmed | No | No | Source correction merged #1323; formal gate verification + Phase3/4/8 strict/non-strict MariaDB/archive/runtime verification; finding OPEN; owner coordinator/Execution Lead. |
| `ORP-REC-003` | P2 confirmed | No | No | Source correction merged #1322; formal gate verification + Phase3/4/8 crash/lease/fencing runtime verification; finding OPEN; owner coordinator/Execution Lead. |
| `ORP-REC-004` | P2 confirmed | **Yes** | No | Source correction #1323 implements guardian resolution/binding/non-owner suppression, but actual implementation/policy discrepancies are recorded in `25-MEET-CAPTURE-AND-GUARDIAN-PLAYBACK-ASSESSMENT-20261224.md` §4: Administrator confirmation of general guardian grant scope, Stage B hardening for withdrawal propagation fail-soft/live consent/in-flight grant window (or explicit acceptance), plus Phase4 guardian/dual-role/non-owner tests; owner Admin/Execution Lead. |
| `ORP-INFRA-005` | P2 potential | No | No | Docs/contract corrected #1325; WP-M1/Phase9 read-only host installed-copy/cron/retention evidence and restore rehearsal; owner WP-M1/Execution Lead. |
| `ORP-SEC-006` | P2 potential | No | No | Source redaction/artifact-only #1326 merged; Phase3/4/8/WP-M1 verify live artifact/log access/effective retention and no sensitive fields; owner coordinator/WP-M1. |
| `ORP-DEP-001` | P2 potential | No | No | Source controls merged #1328 with documented report/fingerprint and emergency-maintenance exceptions; formal gate review of exceptions + WP-M1/Phase3/4/9 live environment/secret/host protection verification; owner coordinator/WP-M1. |
| `ORP-OPS-003` | P2 potential | No | No | Source worker-health correction #1327 merged; Phase3/7/8/WP-M1 live cron/hook/heartbeat/outcome verification; owner Execution Lead/WP-M1. |
| `ORP-OPS-004` | P2 potential | No | No | Source diagnostics failure-isolation #1320 merged; Phase3/4/7 live query-error UI/runtime verification; owner Execution Lead. |
| `ORP-INFRA-006` | P3 potential | No | No | Partial source correction #1324 merged (rollback order/trap disarm; deploy pre-exit removal removed); deploy EXIT-trap residual and Phase3/4/9 host overlap verification remain; Administrator risk acceptance if residual not further hardened; owner Execution Lead/WP-M1. |
| `ORP-SEC-005` | P1 confirmed | No — correction deployed | No | Meta Pixel consent-first fix #1317/#1319 deployed/live browser verified; remaining owner/legal policy publication is tracked under ORP-GOV-006; independent/legal/operator verification and formal gate review remain; owner coordinator/WP-M1. |
| `ORP-GOV-006` | P2 confirmed | **Yes** | Yes — Admin/legal | Published legal drafts v1.2 remain unpublished pending owner/legal review/publication; Administrator/legal must review/approve publication and verify published pages; owner Admin/legal/Execution Lead. |
| `ORP-DATA-002` | P2 potential | No | No | External/production verification: operator Meta Events Manager/plugin/tag-manager/edge evidence for external CAPI connection; owner Admin/operator/WP-M1; no server CAPI implementation authorised. |
| `ORP-GOV-007` | P2 potential | No | No | Meta tests wired #1317; formal gate/independent verification of exact evidence; owner coordinator. |
| `ORP-OPS-002` | P3 potential | No | No | Phase3/7 External provider verification/observability: Meta validation local-only; operator/provider evidence; owner Execution Lead/ops. |

**Count:** 16 findings are classified as current Phase 1 gate blockers requiring Stage B remediation or explicit Administrator disposition; 22 are not Phase 1 blockers on their own (they remain OPEN and are routed to formal gate verification and/or later phases/external verification). This classification does not close, waive or downgrade any finding.

**2026-12-24 Administrator dispositions update (preserve table as the prior gate-classification record):** `ORP-ENR-001` reconciliation evidence accepted by the Academy Administrator with no financial/enrolment mutation authorised and the provider projection mismatch preserved as an operational defect; verification status advanced, finding OPEN pending formal independent verification. Meet capture/withdrawal policy direction approved and urgent containment authorised; guardian playback approved with proportionate hardening required (not accepting live-consent/withdrawal/revocation gaps); implementation recorded in `25-...-ASSESSMENT-20261224.md` and PR #1334 (pending exact-head CI/review/deploy at record time). Legal/privacy decision brief added in `28-LEGAL-PRIVACY-DECISION-BRIEF-20261224.md`; independent Phase 1 gate-requirement reconciliation and additional-observation triage in `27-PHASE1-GATE-RECONCILIATION-AND-OBSERVATIONS-20261224.md` (records the original charter/Plan Stage A vs Stage B conflict and proposed minimum governance correction for Administrator approval; current recorded gate requirements remain in force until approval). All 38 findings remain OPEN/unwaived; Phase 1 IN PROGRESS; Phase 2 not started.

## 2. WP-C3 §7.2 and WP-D5 observations

### WP-C3 §7.2

| Observation | Classification / gate effect | Owner / exact action |
|---|---|---|
| Meet capture uses default-on lesson eligibility; withdrawal does not disable Meet auto-recording/transcription | **Gate blocker — Stage B remediation**; policy approved 2026-12-24 but implementation not compliant; provider limitations unverified; **immediate containment recommendation** operator verify/disable Meet automated recording until compliant | Execution Lead + Admin/operator; implement affirmative consent gate/fail-closed and withdrawal hook; verify Google provider capability; record in `25-...` |
| Unified Student consent bundles recording/research/privacy in one submission | Product-policy observation; not Phase 1 blocker on its own; Admin/product clarification under Phase2/3; research/transcription/AI ledgers remain distinct | Admin/product owner + Execution Lead |
| Admin notice publication bypasses draft validator | **Gate blocker — Stage B remediation** (control/privacy notice integrity); add shared validator on admin publication path + regression test | Execution Lead |
| Default-on policy vs non-CI `consent-lifecycle-behavior-runtime` fixture | Phase3/4/6 test/CI remediation; not Phase1 blocker | Execution Lead |
| Recording disposition job returns `no_capture_assets` without checking assets | Phase3/4/8 runtime/legal-retention verification and possible Stage B truthfulness fix; not Phase1 blocker | Execution Lead/WP-M1 |
| Non-transactional withdrawal/legal-hold/propagation | Source corrected #1323; formal gate + Phase3/4/8 runtime verification; not Phase1 blocker | coordinator/Execution Lead |
| Stale-state ID-only retry/reconciliation overwrite | Source corrected #1323; formal gate + Phase3/4/8 concurrent verification; not Phase1 blocker | coordinator/Execution Lead |
| Playback rate limiter non-atomic/fail-open; health no service_id/no-store; signature key-id/nonce replay; staff descriptor link dependency; descriptor not authority | Phase3/4/8 security hardening/verification; material security observations require Stage B remediation or Admin risk decision before final assurance; not waived; **gate status:** residual material control observations pending Admin triage/Stage B (not treated as closed) | Execution Lead/Admin |
| Consent evidence cites ignored student/guardian decisions; `studentConsentActive` research coupling; awaiting metric; PoliciesController capture-disabled copy | Phase2/3 product/UI consistency remediation; copy contradiction tied to Meet policy gap; Admin/product decision + Stage B copy/authority cleanup | Admin/Execution Lead |
| Test coverage/runtime fixture gaps | Phase3/4/6 test remediation; not Phase1 blocker | Execution Lead |

### WP-D5 observations (a)–(s)

| Observation | Classification / gate effect | Owner / action |
|---|---|---|
| (a) deploy cutover archive layout vs auto-rollback staged check | Phase3/4/9 deployment verification + Stage B/ops alignment if reproduced; not closed | Execution Lead/WP-M1 |
| (b) attestation reuse/cross SSH argv/env/log exposure | Ext Phase9/WP-M1 live audit; Phase3/4 security verification; not Phase1 blocker | WP-M1/Execution Lead |
| (c) WorkerHealth lock/write silent failure/heartbeat | Source corrected #1327; formal gate + Phase3/7/8 runtime verification; not Phase1 blocker | coordinator/Execution Lead |
| (d) Outbox disposition CAS omits null-link predicates | Phase3/4/6 concurrency/idempotency hardening; not Phase1 blocker | Execution Lead |
| (e) Publish-articles sequential non-transactional updates | Phase3/4/9 runtime/partial-failure verification + Stage B/ops decision; per-article preimages documented; not closed | Execution Lead/WP-M1 |
| (f) Diagnostic selects ciphertext/digests then unsets | Phase3/4 privacy/log verification; keep field review; not Phase1 blocker | Execution Lead |
| (g) Prune flock conditional/backups wrapper fallback | Phase9/WP-M1 host verification; not Phase1 blocker | WP-M1 |
| (h) Workflow token scope/runtime protection | Ext Phase9/WP-M1 live GitHub environment/ruleset/secret verification; not Phase1 blocker | WP-M1 |
| (i) DiagnosticRegistry writes cache in summary/invalidate | Documentation/audit clarification only; no defect action beyond current #1320 fix; not Phase1 blocker | coordinator |
| (j) sync-mirrors legacy excluded | No action; legacy out-of-release tool documented; not a defect | — |
| (k) Diagnostic payloads load plugin bootstrap (potential schema/health side effects) | Phase3/4/WP-M1 verification and possible Stage B diagnostic-bootstrap isolation; not Phase1 blocker | Execution Lead/WP-M1 |
| (l) Deploy/rollback lock boundaries/residuals | Partial fix #1324; residual deploy EXIT trap/pre-lock checks/auto-rollback recheck; Phase3/4/9/WP-M1 verification + Admin risk acceptance/Stage B hardening as needed; not Phase1 blocker | Execution Lead/WP-M1/Admin |
| (m) Auto-deploy `.head_sha` run metadata vs package input provenance | Phase3/4/9 deployment-control verification + Stage B hardening/assumption acceptance; not closed | Execution Lead/WP-M1 |
| (n) Release outcome vs rollback artifact/message state | Phase3/4/9 workflow/staging verification and wording/state reconciliation; not Phase1 blocker | Execution Lead/WP-M1 |
| (o) Post-commit deploy failure interval | Phase3/4/9 deployment fault-path verification + Stage B hardening/Admin risk decision; not closed | Execution Lead/WP-M1/Admin |
| (p) Scheduled-regression zero-history/missing-array | Source corrected #1321; formal gate + Phase3/4/9 mocked API verification; not Phase1 blocker | coordinator/Execution Lead |
| (q) Calendar workflow output predicates (`dispatched`/`handed_off`) | Phase3/4/9 runtime/stubbed verification and Stage B clarity/hardening if needed; not closed | Execution Lead/WP-M1 |
| (r) DiagnosticRegistry cache-hit permission filtering | Source corrected #1320; formal gate + Phase3/4/7 role/cache runtime verification; not Phase1 blocker | coordinator/Execution Lead |
| (s) Bounded history lookups | Observation/limitation documented; Phase9/WP-M1 verification; not a defect | WP-M1 |

Material observations requiring further Administrator triage/Stage B (Meet capture/withdrawal, admin notice validator, playback security hardening, deploy fault/lock/provenance observations) remain visible residuals and are not silently waived by this classification.

## 3. Deferred verification assignments

| Domain | Assigned phase | Required evidence | Dependencies | Acceptance criteria / owner |
|---|---|---|---|---|
| MariaDB runtime behaviour | Phase 3/4/8 | Disposable exact-schema strict/non-strict MariaDB tests for migrations, constraints, transactions, rollback, leases, concurrency, recording/consent/archive/legal-hold paths, notification/finance/booking/attendance critical flows | CI runtime suites / disposable stack; exact deployed code/schema; seed fixtures | All mandatory scenarios pass, zero unexplained divergence; failures resolved or explicitly accepted by Admin; Execution Lead + CI |
| PostgreSQL and recorder interoperability | Phase3/4/8/9 | PostgreSQL migration/schema ordering, lock/lease concurrency, recorder↔WordPress↔Pi archive transfer/verification/deletion protocol, Pi helper version/forced-command/interoperability evidence | Isolated recorder/Postgres test environment or approved staging; host/Pi read-only inventory; no live production mutation | Migration/lock/protocol tests pass; negative/atomicity/restart scenarios pass; owner Execution Lead/WP-M1/WP-D4 |
| Worker, cron and health verification | Phase3/7/8 + WP-M1 | Live/staging WP-Cron schedules, hooks, health options/states, heartbeats/stalls, early-return/disabled outcomes, retries/failure signals, stop/backlog/outbox checks; host cron/Pi/gateway inventory | Deployed code with #1327; read-only WP-M1 host inventory; disposable worker tests | Every recurring hook observable; no false healthy/unknown silent state; operator evidence recorded; owner WP-M1/Execution Lead |
| Workflow and environment protection | Phase3/4/9 + WP-M1 | Read-only GitHub environment/ruleset/branch protection/secret-presence audit; workflow mocked API tests for baseline/provenance/zero-history/rollback/guards; non-mutating host/SSH validation | WP-M1 access; exact workflow files; allowed GitHub API/read-only evidence | Required checks/ruleset/environment verified; guarded mutations fail closed; residual exceptions documented; owner WP-M1/Execution Lead |
| Backup restoration rehearsal | Phase9 + WP-M1 | Backup freshness/offsite/rclone/retention read-only host evidence; isolated restore rehearsal within validated RPO/RTO; manifest/hash/probe evidence | Operator-approved staging/isolated restore host; backup point tooling; no production restore by session | Restore verified from a real backup with measured RPO/RTO; runbook updated; owner Admin/operator/WP-M1 |
| Browser and UI verification | Phase3/4 + WP-M1 | Admin/Student/Teacher/public/PWA/legal/SEO/tuner browser checks, role/capability/nonce/accessibility/consent/withdraw/Pixel/recording playback and responsive views | Deployed/staging build; synthetic test data; approved browser access | Critical journeys/roles pass without privacy/access defects; owner Execution Lead/WP-M1 |
| Production behavioural validation | Phase3/4/8/9/WP-M1 | Sanitized read-only production checks, smoke/rollback/restore evidence, provider connectivity/approval state, backup/cron/host inventory, operational outcome monitoring; no session direct mutation | Administrator/operator approved read-only diagnostics; production safeguards; current deployed build | Evidence reconciles recorded state and acceptance criteria; any discrepancy escalated separately; owner Admin/operator/Execution Lead |

No later-phase runtime/external check is counted as passed by this record. Phase 1 gate remains subject to independent verification of the exact candidate revision and resolution of the genuine Phase 1 blockers above.
