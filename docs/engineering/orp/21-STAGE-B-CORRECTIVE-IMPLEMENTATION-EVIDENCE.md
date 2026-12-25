# DZN-ORP-001 — Stage B corrective implementation evidence (2026-12-24)

**Status:** implementation evidence for Administrator decision A-13 ("Authorize scoped Stage B fixes", 2026-12-24). This record does **not** close, waive or defer any ORP finding and is **not** a Phase 1 gate pass, reviewer approval for fallback merges, or authorisation to start Phase 2. All 38 ORP findings remain **OPEN**; Phase 1 remains **IN PROGRESS**; feature-development freeze remains ACTIVE with scoped Meta and Stage B corrections. This record's original baseline was production `main-3ab36b69fe53` with no production deploy/write/dispatch performed by the #1320–#1328 corrections; subsequent Stage B releases #1334–#1355 are recorded in §5 and `PROGRAMME-STATUS.md`, and production now serves `main-21660cea110f`.

## 1. Merged scoped corrective PRs

| PR | Target / scope | Exact reviewed head | Merge commit | Review disposition (exact head) |
|---|---|---|---|---|
| #1320 | Diagnostic permission-scoped summary cache (`D5-10-04`/`D5-9-03`) and diagnostics read-failure isolation (`ORP-OPS-004`) | `575a29540f53a5e76b77587acb30b08b0f33374f` | `57611b392753bf840dc0a683c7e7ceaf4ada2b0d` | Native reviewer cycle 6 **APPROVED** on `575a2954`; normal merge. |
| #1321 | Scheduled-regression response-shape fail-closed (`D5-9-02`) | `dbc1957b160c444baf7144623142055013f95fb9` | `3537f31f71e4fc235189fb9ac511f6a3356db0ff` | Native reviewer cycle 2 **APPROVED** on `dbc1957b`; normal merge. |
| #1322 | Consent lifecycle expired-lease reclaim/fencing (`ORP-REC-003`) | `b944ca29ce1fab469c8127473c71c4d061cc5eee` | `4cd1fe1f709caabc9150a1b746c58d861edd9a86` | Native reviewer cycle 3 **APPROVED** on `b944ca29`; normal merge. |
| #1323 | Recording control plane event persistence/transaction boundaries/worker fencing/playback exposure (`ORP-REC-002`, `ORP-REC-004`) | `b2240a2db7c8f7dedd0e39691ab7a4f844700066` | `d6a65ec73bb306ef6c0b8ce92af95deecaf57c8f` | Cycles 1–8 returned `CHANGES_REQUIRED` and were corrected; cycle 9 `ORP-REV-20261224-REC002-09` and single retry both ended in provider usage-limit execution error. §1.6 fallback exhausted: **no usable verdict; not approval**. PR body records child IDs/evidence. |
| #1324 | Deploy/rollback host lock cleanup ownership (`ORP-INFRA-006`) | `c7a3fb0fd642eaf0f51b563907853cf20429e770` | `7d56fa21b8a7b2926ace7d2435ddb92b8a04f8bd` | Reviewer attempt `ORP-REV-20261224-INFRA006-01` and retry both provider usage-limit execution errors. §1.6 fallback exhausted: **no usable verdict; not approval**. |
| #1325 | Backup retention documentation/contract alignment (`ORP-INFRA-005`) | `c77bccb15969494a78aca054075796cb93ac6e85` | `f761e1b51915bef5772b73981ebbaf0cece32780` | Reviewer attempt `ORP-REV-20261224-INFRA005-01` and retry both provider usage-limit execution errors. §1.6 fallback exhausted: **no usable verdict; not approval**. |
| #1326 | Diagnostic output redaction and log/artifact retention (`ORP-SEC-006`) | `a76d841da59c79d313c185dceaa16341447b5e74` | `7c53be317569fd704779c5bac0341576680fa5f0` | Reviewer attempt `ORP-REV-20261224-SEC006-01` and retry both provider usage-limit execution errors. §1.6 fallback exhausted: **no usable verdict; not approval**. PR body records that the completion-record publication failed its script assertion and was corrected immediately after merge; merge-time CI/thread resolution was green/clean. |
| #1327 | WorkerHealth signal/enablement/early-return/heartbeat/internal-failure evidence (`ORP-OPS-003`) | `ae4ea6f7635be9d977a6d9a210dfa0e4e6af6e80` | `a3574dfca5e0c786f44f027a64d40f5a0c3a8c02` | Reviewer attempt `ORP-REV-20261224-OPS003-01` and retry both provider usage-limit execution errors. §1.6 fallback exhausted: **no usable verdict; not approval**. |
| #1328 | Production mutation guard: deployed-build binding, protected attestation, verified pre-mutation DB export, control matrix (`ORP-DEP-001`) | `56af073e4eec359bb236775c90d054444a7bd7cf` | `3b8a9a0a601f17344f823891a723fa54f5af72ad` | Reviewer attempt `ORP-REV-20261224-DEP001-01` and retry both provider usage-limit execution errors. §1.6 fallback exhausted: **no usable verdict; not approval**. |

All nine PRs merged through the normal GitHub merge path with exact-head required checks green/CLEAN, strict up-to-date base and zero unresolved review threads; exact run IDs and fallback evidence are in each PR body. No administrator bypass was used. Six fallback merges are explicitly **not approval** and do not satisfy independent verification of the corrections.

## 2. Implementation and verification notes

- #1320 includes dedicated diagnostics read-failure tests and permission-scoped cache coverage; #1321 includes mocked malformed/zero-history scheduled-regression tests; #1322 includes consent lease/fencing runtime/unit checks; #1323 includes recording control-plane, archive/recorder service/resilience, archive runtime and playback guard coverage; #1324 includes rollback contract/ordering checks; #1325 aligns README/runbook/script contract with keep=1 pruning; #1326 redacts diagnostic payloads and writes artifact-only outputs with explicit retention; #1327 adds worker-health outcome/heartbeat/internal-failure tests and hook instrumentation; #1328 adds the shared mutation guard, workflow bindings and offline workflow-safety contract.
- Local checks were run on native PHP 8.3.35 (host); Docker/MariaDB/WordPress runtime suites are CI-only and CI exact-head checks were green. No container parity or live production/host/provider verification is claimed from local runs.
- `ORP-DEP-001` residual rationale is recorded in [`20-PRODUCTION-WORKFLOW-SAFETY-CONTROLS.md`](20-PRODUCTION-WORKFLOW-SAFETY-CONTROLS.md): single-purpose provisioning/recovery workflows now enforce build/attestation/verified DB export but retain a documented residual that uniform report-default/fingerprint was not added; `deactivate-production-maintenance.yml` is an intentional emergency exception (availability-only flag write, no DB/content/user/option/code mutation). Live host backup tooling, real attestation digest match, live GitHub environment/ruleset/secret protection and restore rehearsal remain unverified.
- #1323, #1327 and #1328 retain explicit runtime/live residuals in their PR bodies and docs: live PostgreSQL lock-wait/recorder↔WordPress↔Pi interoperability, live worker/cron/health/provider state and live production SSH/DB export/secret protection are not verified by source/CI tests.

## 3. Remaining gate blockers and escalation items

The merged corrections are implemented and exact-head CI verified, but the following remain unresolved and **gate-blocking**; none is waived or closed by this record:

1. **Independent verification of the Stage B corrections**: six fallback merges have no usable reviewer verdict; independent reviewer/gate verification of the merged correction state is still required. PR #1320–#1322 approvals cover only their exact heads, not the subsequent integrated state.
2. **`ORP-ENR-001`**: operator-approved per-job read-only payment-vs-activation reconciliation and failed post-intro activation job evidence have not been supplied by the Academy Administrator/operator. Host/session access boundaries prohibit autonomous production mutation; approved read-only diagnostic dispatch/operator evidence is required.
3. **Meet capture/withdrawal product-policy decision**: the Academy Administrator/product owner must decide whether teacher/student consent and stop/withdrawal apply to registered Meet capture and its scope; no policy decision was supplied by A-13.
4. **Remaining observations/findings and live verification**: remaining WP-C3 §7.2/WP-D5 observations and all other open findings in [`08-AUDIT-FINDINGS.md`](08-AUDIT-FINDINGS.md) remain OPEN pending explicit Administrator resolution/decision paths and the Phase 3/4/7/8/9 runtime/host/provider/restore verification required by the registers. All 38 findings remain OPEN (10 confirmed / 28 potential).

## 4. Gate statement

Phase 0 remains PASSED; Phase 1 remains **IN PROGRESS**; 1/12 gates and 0/26 certification criteria; freeze ACTIVE with scoped Meta and Stage B exceptions; Phase 2 is **not started**. At the time of the #1320–#1328 Stage B implementation work, production served `main-3ab36b69fe53`; no production deploy, write, secret read, database export or correction dispatch was performed by that work. Production was subsequently updated by the separately authorised releases in §5. A final independent Phase 1 gate review remains required after the above escalations and verification are resolved.

## 5. Subsequent corrective releases (2026-12-24/25)

### 5.1 Recording containment, diagnostics and reviewer governance (#1334–#1340)

| PR | Merge commit | Scope | Independent review disposition (temporary; not GPT-6.2 approval) | Production deploy |
|---|---|---|---|---|
| #1334 | `81108f14` | Consent-first recording containment, Meet forced-off convergence, guardian playback hardening | Temporary DeepSeek v4-pro APPROVED exact `48ff25fa` | Run `51584437392` SUCCESS 2026-12-24T12:27:34Z, build `main-81108f142988`, schema 66, smoke passed |
| #1335 | `2c54cb5a` | Meet readiness/limit convergence remediation | Temporary DeepSeek v4-pro APPROVED exact `8af2aa6e` | Run `51591349208` SUCCESS 2026-12-24T13:09:57Z, build `main-2c54cb5af04b`, schema 66, smoke passed |
| #1336 | `284f3bd3` | Read-only release diagnostic recording observability | Temporary DeepSeek v4-pro APPROVED exact `aacd29ac` | n/a (diagnostic source only; later deploy includes) |
| #1337 | `3a28cf49` | Read-only release diagnostic reference probe | Temporary DeepSeek v4-pro APPROVED exact `52706059` | n/a (diagnostic source only; later deploy includes) |
| #1338 | `c0289620` | Read-only release diagnostic worker probe | Reviewer unavailable; §1.6 fallback **no usable verdict; not approval** | n/a (diagnostic source only; later deploy includes) |
| #1339 | `b39bcf2d` | Meet active-only selection and space-only-reference convergence | Temporary DeepSeek V4.1 Flash 1214 max (`deepseek/deepseek-flash#max`) APPROVED exact `9aa5f4f1` | Run `51608141765` SUCCESS 2026-12-24T14:51:04Z, build `main-b39bcf2dacb4`, schema 66, smoke passed; diagnostic `51609878090` converged upcoming 0 configured / 61 disabled |
| #1340 | `7ff083cc` | Governance configuration: temporary reviewer model set to `deepseek/deepseek-flash#max` | Temporary DeepSeek flash max APPROVED exact `a63329d3` | Docs/governance only; not deployed (later release includes) |

### 5.2 Scoped Stage B corrective releases (#1342–#1355, all under A-13)

| PR | Finding / target | Exact reviewed head | Merge commit | Temporary DeepSeek flash max review | Canonical deploy run (build, schema 66, smoke passed) |
|---|---|---|---|---|---|
| #1342 | `ORP-CLS-002` classroom briefing unresolved-attendance constant | `706c6e41` | `1bd7bbaa` | APPROVED exact head | `51617591156` (`main-1bd7bbaaaf2c`) |
| #1343 | `ORP-GOV-001`/`002` Configuration Centre REST handlers | `bb972c16` | `3f8aa4c5` | APPROVED exact head after corrected P3 cycle | `51619285593` (`main-3f8aa4c56ae3`) |
| #1345 | Recording notice publication central draft validator | `c8672903` | `ea323cf3` | APPROVED exact head after corrected P3 cycle | `51623741334` (`main-ea323cf391c6`) |
| #1346 | `ORP-GOV-003` pricing preview submitted-region scope | `656fbaac` | `42b8f152` | APPROVED exact head | `51626977662` (`main-42b8f152aa3d`) |
| #1347 | `ORP-GOV-005` legal version parity | `7a8188fb` | `4c2c65f5` | APPROVED exact head | `51631139133` (`main-4c2c65f503ee`) |
| #1349 | `ORP-INFRA-006` deploy lock ownership token | `72674c32` | `576f075b` | APPROVED exact head after corrected P3 cycle | `51635479709` (`main-576f075b6451`) |
| #1350 | `ORP-SEC-001` Support View guard exemption scope | `c5caaf19` | `4dcd9810` | APPROVED exact head | `51638851882` (`main-4dcd9810ce8e`) |
| #1351 | `ORP-SEC-002` Support View containment/session evidence | `e9ffd18a` | `0b09016f` | APPROVED exact head after two corrected cycles | `51646009139` (`main-0b09016f0eca`) |
| #1352 | `ORP-NOT-002` booking-confirmed bridge facts/recipient | `78add3e5` | `91be9863` | APPROVED exact head (`ses_d569aec3affeFYTTzTQ1Fl4hwf`), advisories in `29` | `51649902944` (`main-91be9863f5ef`) |
| #1353 | `ORP-NOT-001` dotted cutover keys and coverage preconditions | `fbae4fa9` | `119cb63d` | APPROVED exact head (`ses_d5684f6f5ffeXh2zefEe28yqlt`), advisories in `29` | `51653872784` (`main-119cb63d7196`; initial `51653362390` pre-commit SSH timeout) |
| #1355 | `ORP-NOT-003` atomic idempotent post-intro resend/reminder | `1ce69a49` | `21660cea` | APPROVED exact head after two corrected cycles (`ses_d566ba12bffeOzxYg9KxVTRuaa`), advisories in `29` | `51660893841` (`main-21660cea110f`; initial `51660385730` pre-commit SSH timeout) |

All #1342–#1355 PRs used exact-head required CI green, strict base and normal merge; temporary DeepSeek verdicts are independent source reviews only and not GPT-6.2 approval. `ORP-NOT-001/002/003` consolidated verification (implementation, review, deployment, operational layers, isolated/CI tests and read-only production diagnostic run `51704160261`) is in [`29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md`](29-ORP-NOTIFICATION-CORRECTIVE-VERIFICATION-20261225.md). All 38 findings remain **OPEN/unwaived**; production serves `main-21660cea110f`; A-14/A-15 remain pending; Phase 1 IN PROGRESS and Phase 2 not started.
