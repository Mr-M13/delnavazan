# 68 — Deployment Blocker, Release Boundary and Prioritised Owner Checklist (2027-01-02)

**Authority:** DZN-ORP-001 owner directive 2027-01-02; AGENTS.md v3.2. Record `67` remains the authoritative detailed owner procedure; this record adds the deployment-boundary update and concise prioritised checklist. No production mutation was performed.

## 1. Accepted handoff and preserved baselines

- **PR #1483** (`docs/orp-consolidated-owner-package-20270101`) merged `f3f13edd845b54eedf8476d43d68feb029e69057`; docs-only, no deploy required.
- **PR #1484** (`fix/orp-attendance-correction-20270101`) merged `100e24eab71fa9ff3b574cda4fc284d748f55493` at 2027-01-01T15:07:20Z; exact reviewed head `f0f4a7fee68270a4894a358afe26e4e624a4cd82`; exact-head CI `53154674163` SUCCESS 28/28; RCA guard `53154669436` SUCCESS RCA-3; main gate `53156328421` SUCCESS; temporary DeepSeek independent-session review APPROVED exact head (not GPT-6.2 Sol approval). It includes Schema 67 / migration 104 (`cause_code`), cancelled outcome/cause vocabulary, preview, obligation/payability propagation and statement supersede/reversal recovery.
- **Production (unchanged, proven baseline):** SHA `a18f8ec88f57743fea81912c675cc2b30da62bc0`, build `main-a18f8ec88f57`, schema **66**, maintenance inactive, last successful deploy `53145245217`; no post-deployment diagnostic evidence beyond prior records due ORP-INFRA-007.
- **Pending release (merged, NOT deployed):** main SHA `100e24eab71fa9ff3b574cda4fc284d748f55493`, pending migration 104 / schema **67**; not described as available in production. Main is frozen against further application/schema merges until this release is deployed and verified except a separately justified urgent corrective exception.

## 2. Deployment blocker evidence (ORP-INFRA-007)

- Three consecutive canonical guarded deploy attempts for `100e24ea` failed **pre-connect**; `source-gate` passed; no remote command, backup, deployment record or production mutation:
  - `53157932039` (created 15:20:52Z): runner IPv4 `3.41.210.122`; connectivity capture 15:21:25.856Z–15:21:30.923Z; TCP/22 probe 5005 ms `connect_timeout`/`confirmed_pre_connect`; SSH timeout 15:21:52.978Z, exit 255.
  - `53158125079` (created 15:22:29Z): runner IPv4 `3.42.157.25`; capture 15:23:02.096Z–15:23:07.241Z; probe 5004 ms `connect_timeout`/`confirmed_pre_connect`; SSH timeout 15:23:29.501Z, exit 255.
  - `53158322580` (created 15:24:09Z): runner IPv4 `3.42.157.138`; capture 15:24:38.757Z–15:24:43.912Z; probe 5005 ms `connect_timeout`/`confirmed_pre_connect`; SSH timeout 15:25:06.257Z, exit 255.
- DNS consistently resolved `cp119.hosting-cloud.net` → `103.119.110.199` (13–21 ms), IPv6 unavailable, proxy env absent; exact error `ssh: connect to host cp119.hosting-cloud.net port 22: Connection timed out` / `scp: Connection closed`.
- **Source-address pattern:** observed failures now include `3.41.210.122`, `3.42.157.25`, `3.42.157.138`, plus earlier `3.41.210.70`, `3.42.157.175`, `20.64.67.80`; observed successes `4.155.199.81`, `52.157.32.193`. Several failures cluster in `3.41.210.0/24` and `3.42.157.0/24`, but the sample is small and runners are ephemeral/shared; this is **not** an established CIDR/provider-filter root cause. Provider logs must correlate edge/host firewall, IDS/IPS, anti-abuse/rate-limit and sshd state.
- **Provider escalation updated:** docs/engineering/orp/64 §4, `.opencode/DREAMIT-HOST-FORWARD-MESSAGE-20270101.md`, `.opencode/ORP-INFRA-007-provider-followup-evidence-20270101.md`, `.opencode/ORP-INFRA-007-hosting-escalation-20270101.md` carry the three samples and ask.
- **Retry suspension:** no fourth deploy attempt until meaningful new connectivity evidence or provider confirmation; no connectivity-only sampling; collect samples passively during necessary authorised workflows.

## 3. Concise prioritised owner checklist

### Safe now on production schema 66 (build `main-a18f8ec88f57`)

1. **Forward the updated provider escalation** to DreamIT Host/`cp119.hosting-cloud.net` (or ask them to correlate the three 15:20–15:25Z runs and earlier samples in record 64 §4). Request a narrowly scoped firewall/rate-limit finding; do not ask them to disable protections or broadly allowlist GitHub CIDRs.
2. **Nima account least privilege (ORP-SEC-014):** record Nima's numeric WordPress user ID and current role from Users; confirm any non-finance access to preserve; if Nima is an administrator, replace the Administrator role with the approved non-administrator baseline; assign **only** `statement_disbursement_officer` (not `finance_officer`) in Settings → Roles and verify effective permissions per record 67 §1. These settings are deployed in current production. Post-assignment read-only diagnostic may fail until ORP-INFRA-007 is resolved; do not treat failure as assignment failure.
3. **Finance exception recovery (ORP-FIN-008/013):** for the 8 lesson-scoped `FINEX000020`–`FINEX000027` rows, use deployed **Retry snapshot capture** in Finance → Finance reconciliation (never Resolve without repair) and re-run preview/batch; for the 7 lesson-less rows, resolve only after the affected period preview is clean and select the audited originating batch run (Teacher 15/1405-08: run **10**; all other 1405-09 rows: run **11**). **Teacher 17 Lessons 65/88 and `FINEX000013`:** collect facts only; do not finalise/capture or approve an agreement override until individual agreement authority exists and is deployed. Detailed links/actions are in record 67 §2.
4. **Teacher 17 historical facts (ORP-FIN-016):** provide affected Student/lessons/period, historical base rate/currency/effective dates, golden-hour treatment, and source agreement evidence. No individual Student–Teacher agreement or golden-hour exclusion control is currently available in production; do not attempt a teacher-wide exclusion.
5. **Monthly statement automation:** keep the schedule **default-off**; decide the per-Teacher/partial-run question and enablement only after exception debt clears, actor is provisioned/verified and gate passes; use deployed manual preview/draft controls for clean Teachers if desired. No automatic issue/email to Teachers.
6. **Do not use/verify PR #1484 controls yet:** cancelled attendance status/cause selector, consequence preview, and new statement-correction propagation/supersession recovery are merged but **not deployed**. Do not instruct operators or test them on production schema 66.

### Requires pending schema 67 release (main `100e24ea`) to be deployed and verified first

7. After provider connectivity returns, the canonical deployment is revalidated/dispatched from `main` at exact SHA `100e24eab71fa9ff3b574cda4fc284d748f55493`; verify backup, migration 104, schema 67, build `main-100e24eab71f`, smoke, maintenance inactive, then obtain protected post-deployment diagnostic evidence. Only after that may the owner/operator use and operationally accept the cancelled-attendance correction workflow (cancelled outcome with cause, preview, obligation restoration, statement supersede/reversal recovery). Do not manually apply migration 104 or bypass canonical deployment controls.
8. Resume ORP-SEC-014 live statement-payment acceptance only after an eligible issued statement exists post-recovery; Nima assignment itself is schema-66 safe.

## 4. Independent development while awaiting provider resolution

Approved work continues on isolated branches (not merged to `main` while deployment backlog is protected): academy-owed replacement obligation scheduling/issuance and duplicate prevention; pre-occurrence Teacher-cancelled consistency; effective-dated individual Student–Teacher agreements and golden-hour eligibility; controlled statement amendments, partial payments and reversals; monthly automation readiness; consolidated financial-management reporting. Shared schema/financial-authority changes are serialized and prepared with complete operational workflow tests. Findings remain OPEN; ORP-INFRA-007, ORP-SEC-013, ORP-CLS-008 and all others remain open; all holds (freeze, O-1, recording containment, notification cutover OFF, report-only backup pruning, O-6, consolidated GPT-6.2 review) remain in force.
