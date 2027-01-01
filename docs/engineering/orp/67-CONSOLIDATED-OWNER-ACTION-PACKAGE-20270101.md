# 67 — Consolidated Owner Action Package (ORP-SEC-014, ORP-FIN-008/013/016, monthly automation, 2027-01-01)

**Purpose:** one actionable owner/operator package consolidating the Nima least-privilege assignment, all 15 open Finance snapshot exceptions with exact recovery actions, Teacher 17 historical-agreement facts, and the monthly statement automation decision. Read-only evidence only — **no production user, role, capability, exception, snapshot, statement, payment or schedule option was changed by AI.** Findings remain OPEN until operational acceptance.

## 0. Baseline and diagnostic evidence

- **Accepted deployment handoff:** PR #1481 merged `b15ab0ff88aa51cb648f4ff1450229d3e82a4939` (deploy `53136605386` SUCCESS, build `main-b15ab0ff88aa`); PR #1482 merged `a18f8ec88f57743fea81912c675cc2b30da62bc0` (deploy `53145245217` SUCCESS, build **`main-a18f8ec88f57`**). Production baseline: SHA `a18f8ec88f57743fea81912c675cc2b30da62bc0`, schema **66**, canonical smoke `RESULT: PASS`, maintenance inactive, `db_compatibility=unchanged`, backup `20270101T133159Z-649942-a18f8ec88f57743fea81912c675cc2b30da62bc0`.
- **Post-deployment diagnostic attempts (both failed pre-connect; ORP-INFRA-007 unresolved):**
  - run `53146901856` on exact `main` `a18f8ec8` **FAILED** after the workflow's single retry (attempt 1/2 and 2/2 SSH `Connection timed out`, exit 255; runner IPv4 `3.42.157.175`, DNS ok 10 ms, TCP/22 probe 5005 ms `connect_timeout`/`confirmed_pre_connect`).
  - fresh run `53147078497` on exact `main` `a18f8ec8` **FAILED** after the workflow's single retry (attempt 1/2 and 2/2 SSH `Connection timed out`, exit 255; runner IPv4 `20.64.67.80`, DNS ok 47 ms, TCP/22 probe 5005 ms `connect_timeout`/`confirmed_pre_connect`).
  - **Required protected post-deployment diagnostic evidence was not obtained for build `main-a18f8ec88f57`.** The canonical deployment run `53145245217` success record and smoke PASS are verified deployment evidence, but **full post-deployment operational verification is not claimed**; a fresh read-only diagnostic must succeed before any operational acceptance/closure claim. No further connectivity-only sampling was dispatched after these two fresh attempts.
- **Incorporated protected diagnostic evidence:** run `53130740014` SUCCESS (artifact `18397967658`) on exact `main` `25c1d00aa8cfa524ef3accac4f9a3b30f41363c9`, production build `main-2073f5105d11`, schema 66, maintenance inactive; plus the post-deployment records in `.opencode/pr1479-review-packet-*` and deployment record `production-deployment-a18f8ec88f57743fea81912c675cc2b30da62bc0`.
- **Sanitized evidence limitation:** the protected diagnostic intentionally emits no names, logins, emails or free-text notes. Student names are **not reliably established from the diagnostic artifact** and are not invented here; open the linked Lesson / Teacher payments / Finance reconciliation screens (authenticated administrator) to read the recorded name. Student references, Lesson dates, legacy status, rate evidence and missing Finance evidence below are from the diagnostic.
- **Direct administrative base URLs:** `https://delnavazan.com/wp-admin/admin.php?page=dzn-finance-reconciliation` (Finance reconciliation), `https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=<teacher_id>` (Teacher payments for one Teacher), `https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=<lesson_id>` (Lesson record), `https://delnavazan.com/wp-admin/admin.php?page=dzn-delegated-access` (Settings → Roles), `https://delnavazan.com/wp-admin/users.php` (Users), `https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=<teacher_id>` (Teacher profile).

## 1. Nima — account identification and least-privilege assignment (ORP-SEC-014)

### 1.1 Account identification (owner input required)

The sanitized diagnostic shows **8 finance-capable accounts, all WordPress `administrator`** with numeric user IDs **1, 7, 8, 11, 12, 13, 14, 25**; there is **no non-administrator account holding any finance capability**. The diagnostic cannot map a numeric ID to the name "Nima" and emits no PII.

**Exact information required from owner:** Nima's **numeric WordPress user ID** from `https://delnavazan.com/wp-admin/users.php` (and confirm whether Nima is currently one of administrator IDs 1, 7, 8, 11, 12, 13, 14, 25); any **non-finance access** Nima genuinely needs preserved; if Nima is an administrator, explicit confirmation that the Administrator role should be replaced with a non-administrator baseline. Once the numeric ID is confirmed, a read-only diagnostic with `operator_user_id=<id>` can record the before/after target audit without emitting PII.

### 1.2 Current vs proposed effective permissions

| Dimension | Current audit result | Proposed target for Nima |
|---|---|---|
| WordPress role | If Nima is one of IDs above: `administrator` (`manage_options=true` and all finance capabilities). If not: no finance capability (non-administrator). | Non-administrator baseline (normally `subscriber`, preserving only approved non-finance access); `administrator` removed. |
| Delegated role template | None (administrators are implicit all-capability; no saved delegated assignment). | **Only** `statement_disbursement_officer` (Settings → Roles), **not** `finance_officer`. |
| Required finance capabilities | Administrators currently hold both; non-admin none. | `dzn_manage_finance_statements` + `dzn_manage_teacher_statement_disbursements` |
| Finance read permissions | Administrators hold all. | Narrow template reporting read: `finance.payments.view`, `finance.pricing.view`, `finance.statements.view`, `finance.ledger.view` |
| Prohibited unrelated capabilities (must be false) | All true for administrator accounts. | `manage_options`, `dzn_manage_payment_execution`, `dzn_manage_refund_reviews`, `dzn_manage_commercial_policies`, `dzn_manage_commercial_promotions`, `dzn_manage_teacher_rates`, `dzn_manage_finance_policies`, `dzn_manage_lesson_payability`, `dzn_manage_cash_ledger`, `dzn_manage_payment_providers`, `dzn_manage_provider_integrations`, `dzn_ingest_commercial_payment_evidence`, `dzn_ingest_payment_provider_events`, `dzn_manage_collection_intents`, `dzn_manage_renewal_cycles`, `dzn_manage_teachers`, `dzn_manage_students` |

**Do not assign broad `finance_officer` to Nima** — it includes broad finance/rate/policy/cash-ledger scope beyond statement disbursement.

### 1.3 Exact least-privilege assignment procedure

1. Sign in as owner/administrator; open `https://delnavazan.com/wp-admin/users.php`, locate Nima, record the numeric user ID and current role(s). Do not edit any other account.
2. If Nima is an administrator: open Users → Edit User for that numeric ID and change the WordPress role to the approved non-administrator baseline (commonly `subscriber`; do not use `dzn_teacher`/`dzn_student` as a finance identity). Preserve only explicitly approved non-finance access via existing delegated roles/overrides; keep `manage_options` off.
3. Open Settings → Roles: `https://delnavazan.com/wp-admin/admin.php?page=dzn-delegated-access`. Choose Nima's numeric WordPress account → **Review account**. Under **Roles** check **only** `Statement disbursement officer` (`statement_disbursement_officer`); uncheck `Finance officer`, `Full administrator` and any other role. Leave direct grants/explicit denials empty unless owner approved a specific non-finance exception. Verify the **Effective permissions preview** shows only the narrow read statements/disburse scope, then **Save delegated access**.
4. After assignment, reply with Nima's numeric ID, timestamp/result and any preserved non-finance access so OpenCode can dispatch a read-only `diagnose-production-release.yml` with `operator_user_id=<id>` (no PII emitted). Expected: roles exclude `administrator`; `statement_disbursement_ready=true`; `broad_payment_execution=false`; `has_manage_options=false`; every prohibited capability false; approved non-finance access preserved.
5. Operational acceptance (no fake production money):
   - Sign in as Nima; confirm no WP-admin menu/access, Finance reporting/statement read surfaces accessible, statement payment/reversal controls appear only on eligible issued/paid statements; no rates/policies/promotions/cash-ledger edit controls, refund actions, provider secrets, broad payment execution, teacher/student write actions or WP-admin settings.
   - Negative tests: confirm prohibited admin pages/routes return 403; do not run destructive/payment-initiation probes.
   - Positive statement payment acceptance is **blocked until a valid issued statement exists** (production currently has 0 statements; all 15 snapshot exceptions open). After §2 recovery creates an eligible issued statement, record one real externally paid statement (and controlled reversal if needed) as Nima, verifying state/audit/cash-ledger bridge and that no broad execution/transfer was possible.
6. Rollback: uncheck `statement_disbursement_officer`/save in Settings → Roles removes projected capabilities immediately; restore prior WordPress role only if owner decides to revert the account transition.

## 2. All 15 open Finance exceptions — exact recovery plan (ORP-FIN-008/013)

### 2.1 Verified state and rules

- **15 open exceptions:** `with_lesson=8`, `without_lesson=7`, all `statement_id=null`, all `snapshot_missing_for_lesson`, severity `blocking`, state `open`. No statements exist; no snapshots/payability evaluations exist for the exposed Lessons.
- All exposed Lessons are `/legacy_phase1`, `introductory`, `completed`, `cancelled_at=null`, `lifecycle_state=null` (legacy completed introductory Lessons; no canonical delivery outcome/attendance case recorded — legacy attendance/delivery state is **completed**, not a canonical settled outcome). They completed before the 2026-12-28 automatic legacy-intro capture fix.
- **Missing financial evidence for every lesson-scoped row:** no `finance_lesson_snapshots` row, no `finance_payability_evaluations` row, no `finance_statements` line; canonical payment evidence not captured. Every exposed Lesson has an active, integrity-valid teacher-scope rate of **1,000,000 TOM per session** covering the occurrence (rate ids below). No missing-rate blocker is currently reported; if Retry reports a different blocker (policy/rate/finalisation), stop and provide only that missing fact — never invent rates.
- **Persian periods (UTC):** `1405-08` = `2026-10-22 20:30:00` → `2026-11-21 20:30:00`; `1405-09` = `2026-11-21 20:30:00` → `2026-12-21 20:30:00`; `1405-10` = `2026-12-21 20:30:00` → `2027-01-20 20:30:00`.
- **Never use Resolve without repair.** Lesson-scoped rows require successful **Retry snapshot capture** first. Lesson-less rows resolve only after the affected Teacher/period preview is clean **and** the authoritative completed originating batch run is selected (server revalidates provenance/live preview). Keep exception open if revalidation refuses.

### 2.2 Teacher 15 — `DZN-TCH-000015` (links: [Teacher payments 1405-09](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=15) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=15))

**Period 1405-08**
- **`FINEX000012`** — lesson-less, detected `2026-12-16 02:44:08`, occurrence count 2; originating completed batch run **10** (`draft_only`, 1405-08; runs 8/9 also failed this month). Action: after the 1405-08 preview is clean, open [Finance reconciliation](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance-reconciliation), select run **10**, enter factual note, **Resolve**. Keep open until both 1405-08 and 1405-09 previews are clean.
- Missing-snapshot Lesson surfaced for 1405-08: **Lesson 40** `DZN-LSN-000040`, student ref `DZN-STU-000015` (name via [Lesson link](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=40)), course `DZN-CRS-000029`, occurrence `2026-11-20 05:00:00 UTC`, completed `2026-11-20 23:13:36 UTC`, attendance state legacy completed (no canonical outcome), rate id 7 `1,000,000 TOM` active from `2026-11-17 08:03:50`. To surface a Retry row, run 1405-08 preview/batch; Retry the resulting Lesson 40 exception; repeat until preview clean.

**Period 1405-09**
- **`FINEX000027`** — Lesson **66** `DZN-LSN-000066`, student ref `DZN-STU-000025` ([Lesson 66](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=66)), course `DZN-CRS-000029`, occurrence `2026-11-29 10:15:00 UTC`, completed `2026-11-29 11:46:18 UTC`, legacy completed/no canonical attendance outcome, no snapshot/payability/statement; rate id 7 covers occurrence. **Action: Retry snapshot capture on FINEX000027.**
- Additional known missing-snapshot Lessons (no open exception yet; run preview/batch after capture to surface each Lesson-scoped refusal, then Retry; iterate):
  - Lesson **85** `DZN-LSN-000085`, `DZN-STU-000034`, `DZN-CRS-000027`, occurrence `2026-12-05 09:30:00`, completed `10:11:27`, rate id 7.
  - Lesson **91** `DZN-LSN-000091`, `DZN-STU-000039`, `DZN-CRS-000029`, occurrence `2026-12-11 06:15:00`, completed `06:56:27`, rate id 7.
  - Lesson **124** `DZN-LSN-000124`, `DZN-STU-000038`, `DZN-CRS-000027`, occurrence `2026-12-11 18:00:00`, completed `18:41:27`, rate id 7.
  - Lesson **140** `DZN-LSN-000140`, `DZN-STU-000021`, `DZN-CRS-000027`, occurrence `2026-12-15 11:00:00`, completed `11:41:25`, rate id 7.
- Batch evidence: runs 8/9/10 (1405-08) failed teacher 15 missing 1; run 11 (1405-09) failed missing 6; run 12 (manual_drafts 1405-09) failed missing 5 with 1 payable lesson / `1,000,000 TOM`.

### 2.3 Teacher 28 — `DZN-TCH-000028` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=28) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=28))

**Period 1405-09**
- **`FINEX000026`** — Lesson **138** `DZN-LSN-000138`, student ref `DZN-STU-000043` ([Lesson 138](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=138)), course `DZN-CRS-000049`, occurrence `2026-12-13 12:15:00 UTC`, completed `2026-12-13 12:56:29 UTC`, legacy completed/no canonical attendance outcome, no snapshot/payability, rate id 15 `1,000,000 TOM` active from `2026-12-13 08:25:55`. **Action: Retry FINEX000026; rerun 1405-09 preview/batch; repeat for any newly surfaced Lesson; clean preview ends the teacher period.** No lesson-less exception.

### 2.4 Teacher 21 — `DZN-TCH-000021` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=21) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=21))

**Period 1405-09**
- **`FINEX000025`** — Lesson **68** `DZN-LSN-000068`, student ref `DZN-STU-000022` ([Lesson 68](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=68)), course `DZN-CRS-000037`, occurrence `2026-11-30 19:15:00 UTC`, completed `2026-12-01 14:42:05 UTC`, legacy completed/no canonical outcome, no snapshot/payability; rate id 11 `1,000,000 TOM` effective `2026-11-27 10:00:46`. **Retry FINEX000025.**
- Additional missing Lessons known: Lesson **69** `DZN-LSN-000069` `DZN-STU-000026` `DZN-CRS-000047`, occurrence `2026-12-01 14:45:00`, completed `2026-12-02 00:12:47`; Lesson **84** `DZN-LSN-000084` `DZN-STU-000024` `DZN-CRS-000037`, occurrence `2026-12-05 09:30:00`, completed `10:11:27`; Lesson **125** `DZN-LSN-000125` `DZN-STU-000045` `DZN-CRS-000037`, occurrence `2026-12-12 11:15:00`, completed `11:56:25`. Batch run 11 reports missing 5 vs four known candidates — preview/batch will surface the additional Lesson; iterate Retry until preview clean.
- **`FINEX000018`** — lesson-less, detected `2026-12-22 02:44:07`; originating completed run **11** (`1405-09`; run 12 also failed this teacher). Action after preview clean: [Finance reconciliation](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance-reconciliation), select run **11**, factual note, **Resolve**.

### 2.5 Teacher 23 — `DZN-TCH-000023` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=23) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=23))

**Period 1405-09**
- **`FINEX000024`** — Lesson **83** `DZN-LSN-000083`, student ref `DZN-STU-000030` ([Lesson 83](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=83)), course `DZN-CRS-000031`, occurrence `2026-12-05 00:30:00 UTC`, completed `2026-12-05 01:11:26 UTC`, legacy completed/no canonical outcome, no snapshot/payability; rate id 12 `1,000,000 TOM` effective `2026-11-29 08:19:12`. **Retry FINEX000024.**
- Additional missing Lesson: Lesson **86** `DZN-LSN-000086` `DZN-STU-000033` `DZN-CRS-000031`, occurrence `2026-12-06 14:00:00`, completed `14:41:29`; surface via preview/batch after capture and Retry.
- **`FINEX000017`** — lesson-less, detected `2026-12-22 02:44:07`; originating run **11** (`1405-09`). Resolve with run 11 evidence only after 1405-09 preview clean.

**Period 1405-10 (not an open exception yet)**
- Missing-snapshot Lesson **155** `DZN-LSN-000155`, `DZN-STU-000050` ([Lesson 155](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=155)), `DZN-CRS-000031`, occurrence `2026-12-27 14:45:00 UTC`, completed `2026-12-27 15:26:25 UTC`; this falls **outside 1405-09** and will surface in the next Persian period preview/batch. Do not resolve it through 1405-09.

### 2.6 Teacher 19 — `DZN-TCH-000019` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=19) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=19))

**Period 1405-09**
- **`FINEX000023`** — Lesson **70** `DZN-LSN-000070`, student `DZN-STU-000032` ([Lesson 70](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=70)), course `DZN-CRS-000041`, occurrence `2026-12-02 10:30:00 UTC`, completed `11:07:04`, legacy completed/no canonical outcome, no snapshot/payability; rate id 8 `1,000,000 TOM` effective `2026-11-17 22:55:06`. **Retry FINEX000023.**
- Additional missing Lesson: Lesson **89** `DZN-LSN-000089` `DZN-STU-000041` `DZN-CRS-000041`, occurrence `2026-12-10 07:00:00`, completed `07:41:25`; batch reports missing 3 vs two known candidates — preview/batch will surface the additional Lesson; iterate Retry.
- **`FINEX000016`** — lesson-less, detected `2026-12-22 02:44:07`; originating run **11** (`1405-09`). Resolve with run 11 evidence after preview clean.

### 2.7 Teacher 16 — `DZN-TCH-000016` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=16) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=16))

**Period 1405-09**
- **`FINEX000022`** — Lesson **87** `DZN-LSN-000087`, student `DZN-STU-000029` ([Lesson 87](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=87)), course `DZN-CRS-000033`, occurrence `2026-12-08 09:45:00 UTC`, completed `10:26:25`, legacy completed/no canonical outcome, no snapshot/payability; rate id 10 `1,000,000 TOM` effective `2026-11-26 06:07:29`. **Retry FINEX000022.**
- Batch reports missing 2 vs one known candidate — preview/batch may surface one additional Lesson; iterate Retry.
- **`FINEX000015`** — lesson-less, detected `2026-12-22 02:44:07`; originating run **11**. Resolve with run 11 evidence after preview clean.

### 2.8 Teacher 29 — `DZN-TCH-000029` ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=29) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=29))

**Period 1405-09**
- **`FINEX000021`** — Lesson **153** `DZN-LSN-000153`, student `DZN-STU-000046` ([Lesson 153](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=153)), course `DZN-CRS-000049`, occurrence `2026-12-17 09:40:00 UTC`, completed `10:21:26`, legacy completed/no canonical outcome, no snapshot/payability; rate id 16 `1,000,000 TOM` effective `2026-12-15 00:21:40`. **Retry FINEX000021; rerun preview/batch; clean preview ends period.**
- **`FINEX000014`** — lesson-less, detected `2026-12-22 02:44:07`; originating run **11**. Resolve with run 11 evidence after preview clean.

### 2.9 Teacher 17 — `DZN-TCH-000017` — historical business facts required (ORP-FIN-016) ([Teacher payments](https://delnavazan.com/wp-admin/admin.php?page=dzn-finance&tab=statements&teacher_id=17) · [Teacher profile](https://delnavazan.com/wp-admin/admin.php?page=dzn-teachers-menu&id=17))

**Period 1405-09**
- **`FINEX000020`** — Lesson **65** `DZN-LSN-000065`, student `DZN-STU-000017` ([Lesson 65](https://delnavazan.com/wp-admin/admin.php?page=dzn-lesson&id=65)), course `DZN-CRS-000035`, occurrence `2026-11-24 17:45:00 UTC`, completed `2026-11-25 06:45:49`, legacy completed/no canonical outcome, no snapshot/payability. Current recorded rate id 9 `1,000,000 TOM` effective `2026-11-21 09:36:57`; **no Student-specific agreement record exists in the schema**. Batch evidence run 11 missing 3 / payable 3 / `3,600,000 TOM`; run 12 missing 2 / payable 4 / `4,600,000 TOM`.
- Additional missing Lesson: Lesson **88** `DZN-LSN-000088`, student `DZN-STU-000017`, `DZN-CRS-000035`, occurrence `2026-12-10 06:50:00`, completed `07:31:28`.
- **`FINEX000013`** — lesson-less, detected `2026-12-22 02:44:07`; originating run **11**; keep open until Lessons 65/88 and agreement handling are resolved.
- **Owner historical facts required (do not invent):** confirm affected Student `DZN-STU-000017`; historical agreed base rate/currency and effective period; whether golden-hour bonus is excluded or otherwise treated; source/evidence reference; and remediation decision. **Do not apply a teacher-wide golden-hour exclusion** to solve a student-specific agreement. Until the individual agreement authority exists and owner approves the facts, defer final capture/finalisation for Lessons 65/88. After agreement implementation/approval, capture both Lessons, clean preview, then resolve `FINEX000013` with run 11 provenance.

## 3. Consolidated operator sequence and completion checklist

1. Confirm baseline/evidence: fresh post-deployment diagnostic SUCCESS records build `main-a18f8ec88f57`, schema 66, maintenance inactive, same 15 open exceptions. If diagnostic failed pre-connect, record ORP-INFRA-007 and do not claim full operational verification.
2. Keep **Resolve without repair OFF-limits**. For each open lesson-scoped row (`FINEX000027/26/25/24/23/22/21/20`; Teacher 17 only after facts/agreement decision): open Finance reconciliation and click **Retry snapshot capture**; record exact success/blocker code. If blocker is missing rate/policy/fact, stop and obtain only that fact.
3. Open Teacher payments for the affected Teacher; run read-only **Preview eligible teachers** and then **Generate drafts/batch** for the affected period (`1405-09`; `1405-08` for Teacher 15; `1405-10` later for Lesson 155/Teacher 23). Preview surfaces missing/pending facts; batch surfaces the next Lesson-scoped refusal/exception. Repeat Retry + preview/batch until preview shows zero missing snapshots/payability facts and zero pending Lessons.
4. For each lesson-less exception after its affected period preview is clean: Finance reconciliation → select authoritative completed originating run (Teacher 15/1405-08: **run 10**; all other 1405-09 rows: **run 11**) → factual note → **Resolve**; server revalidates provenance/live preview. Do not pick an unrelated/ambiguous run; if refused, keep open and report.
5. Verify outcomes: all 15 open rows cleared only via audited capture/resolve or remain open with exact blocker; snapshots/payability exist for captured Lessons; preview totals match `1,000,000 TOM` rate evidence; statement lifecycle uses normal Finance authority; Teacher 17 not finalised contrary to approved agreement; export/record evidence for ORP-FIN-008/013 review.
6. Owner executes §1 Nima assignment separately; after Numeric ID/assignment, request post-assignment diagnostic with `operator_user_id` and live statement-payment acceptance once an issued statement exists.

**Consolidated owner reply template:** Nima numeric user ID; whether administrator role replaceable; approved non-finance access to preserve; Teacher 17 base rate/currency/effective period/golden-hour treatment/source evidence; any Retry blocker codes reported; decision on monthly automation enablement; and (optional) whether teacher-scoped exceptions should block only that Teacher while clean Teachers progress. Do not paste passwords, secrets or full payment data.

## 4. Monthly statement automation decision (PR #1481 follow-up)

- PR #1481 deploys a **readiness safeguard only**; production scheduling remains **default-off**. Gate requires active actor with statement-management + finance-view authority, zero open blocking Finance exceptions globally, and clean previous Persian-month preview (no missing snapshots/pending payability/Teacher failure). `runDue` rechecks and skips with `readiness_blocked`; schedule run marks checked-read failure failed, not completed.
- **Open question reviewed:** a single Teacher-scoped blocking exception currently blocks the whole automatic batch because readiness counts all open blocking exceptions globally. Draft generation isolates per-Teacher failures, but automatic month runs are idempotent per month (`run_key`), so allowing a partial run without a per-Teacher retryable run key could suppress later drafting for the blocked Teacher. **Recommendation until an approved per-Teacher automation design exists:** keep global safety block for automatic enablement (minimum safe behavior), while operators can draft unaffected Teachers manually after per-Teacher preview; do not auto-enable production. If owner approves teacher-scoped automation, implement per-Teacher readiness/run identity + explicit partial-run recovery tests before activation.
- Owner decisions still required before any enablement: clear all current exception/snapshot debt, provision/verify least-privilege automation actor, validate previous-month clean preview, confirm notification to Finance operator (no auto-issue/email to Teachers), and explicitly authorize production enablement.

## 5. Status boundaries

ORP-INFRA-007, ORP-SEC-013, ORP-SEC-014, ORP-FIN-008/013/014/015/016/017, ORP-CLS-008 and all other findings remain **OPEN** until verified operational acceptance. No production exception was resolved, no snapshot captured, no statement issued/paid, no user/role changed, no schedule enabled and no payment moved by this package. Feature freeze exceptions, O-1 hold, recording containment, notification cutover OFF, report-only backup pruning, O-6 restoration obligation and consolidated GPT-6.2 review requirements remain in force.
