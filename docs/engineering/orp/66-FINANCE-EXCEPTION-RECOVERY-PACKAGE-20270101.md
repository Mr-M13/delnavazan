# 66 — Consolidated Teacher-by-Teacher Finance Exception Recovery Package (ORP-FIN-008/013, 2027-01-01)

**Purpose:** consolidated operator package for the **15 open `snapshot_missing_for_lesson` Finance exceptions**, built from protected read-only diagnostic run `53130740014` SUCCESS (artifact `18397967658`) on exact `main` `25c1d00aa8cfa524ef3accac4f9a3b30f41363c9`, production build `main-2073f5105d11` (SHA `2073f5105d11282c9281457fabe8f74adaf925e8`), schema 66, maintenance inactive. Sanitized references only (no names/contacts); operators see names in the deployed Finance UI. **No production write/retry/resolve was performed by AI. Never use Resolve without repair to conceal missing financial evidence.**

## 1. Verified state

- `open_counts`: total **15** = `with_lesson` **8** + `without_lesson` **7**; all have `statement_id=null`; no statements exist; no snapshots/payability evaluations exist for these Lessons.
- Every affected Lesson is a `legacy_phase1`, `introductory`, `completed` Lesson (no canonical Term/Enrolment lifecycle) completed before the 2026-12-28 automatic legacy-intro capture fix. All 8 lesson-scoped exception contexts read `ok`; no recent capture commands/refusals are recorded (manual capture has not been attempted).
- **Remuneration evidence from diagnostic:** every affected Lesson has an active, integrity-valid **teacher-scope rate of `1,000,000 TOM` per session** effective on or before the Lesson occurrence (rate ids 7–16 listed per teacher below). No missing-rate blocker is currently reported for the 8 exposed lesson-scoped exceptions. This does not pre-empt a future per-Lesson capture blocker; report the exact blocker code if Retry returns one and do not invent rates.
- **Only teacher 17 requires historical business information before finalising remuneration:** the legacy Student–Teacher agreement (`DZN-STU-000017` / `DZN-TCH-000017`) base amount/currency/effective period and golden-hour bonus treatment/evidence are owner-supplied facts not present in the schema. Do not apply a teacher-wide exclusion or fabricate an agreement. The other seven teachers' exposed lessons are recoverable through authorised Retry snapshot capture and normal preview/batch iteration, subject to exact blocker reporting.
- Originating completed batch runs: run **12** (`manual_drafts`, 1405-09) and run **11** (`draft_only`, 1405-09) both failed all 8 teachers with `snapshot_missing_for_lesson`; runs **8/9/10** (1405-08) failed teacher 15. Persian period 1405-09 is `2026-11-21 20:30:00`–`2026-12-21 20:30:00` UTC; 1405-08 is `2026-10-22 20:30:00`–`2026-11-21 20:30:00` UTC. Lesson 155 (`2026-12-27 14:45 UTC`) falls outside 1405-09 (next period) and will surface in the next period's preview/batch.
- Batch `missing_count` sometimes exceeds the diagnostic's candidate Lesson list (e.g., teacher 19 missing 3 vs 2 candidates; teacher 21 missing 5 vs 4 candidates; teacher 16 missing 2 vs 1 candidate). The diagnostic candidate list is a bounded aid; **live preview/batch is authoritative** and may surface additional lesson-scoped exceptions as captures progress. Iterate until preview shows zero missing facts.

## 2. Teacher-by-teacher package

### Teacher 15 — `DZN-TCH-000015`
- **Open exceptions:** `FINEX000027` (lesson 66, open, detected 2026-12-28 00:43:06), `FINEX000012` (lesson-less, detected 2026-12-16 02:44:08, occurrence count 2, originating batch run 10 for 1405-08; runs 8/9 also failed same month).
- **Missing-snapshot Lessons (6):**
  - Lesson 40 `DZN-LSN-000040` · student `DZN-STU-000015` · course `DZN-CRS-000029` · occurrence `2026-11-20 05:00 UTC` · completed `2026-11-20 23:13:36` · period 1405-08.
  - Lesson 66 `DZN-LSN-000066` · student `DZN-STU-000025` · course `DZN-CRS-000029` · `2026-11-29 10:15` · completed `2026-11-29 11:46:18` · 1405-09 (matches `FINEX000027`).
  - Lesson 85 `DZN-LSN-000085` · `DZN-STU-000034` · `DZN-CRS-000027` · `2026-12-05 09:30` · completed `10:11:27` · 1405-09.
  - Lesson 91 `DZN-LSN-000091` · `DZN-STU-000039` · `DZN-CRS-000029` · `2026-12-11 06:15` · completed `06:56:27` · 1405-09.
  - Lesson 124 `DZN-LSN-000124` · `DZN-STU-000038` · `DZN-CRS-000027` · `2026-12-11 18:00` · completed `18:41:27` · 1405-09.
  - Lesson 140 `DZN-LSN-000140` · `DZN-STU-000021` · `DZN-CRS-000027` · `2026-12-15 11:00` · completed `11:41:25` · 1405-09.
- **Remuneration evidence:** rate id 7, `teacher`, `per_session`, active, `1,000,000 TOM`, effective `2026-11-17 08:03:50` (covers all six occurrences).
- **Originating batch evidence:** runs 8/9/10 (1405-08) failed teacher 15 missing 1; run 11 (1405-09) failed missing 6; run 12 (manual_drafts 1405-09) failed missing 5 with 1 payable lesson / `1,000,000 TOM`.
- **Actions:** Retry `FINEX000027` → captures Lesson 66; run 1405-08 and 1405-09 preview and draft/batch again; Retry each newly surfaced lesson exception (Lesson 40 in 1405-08; Lessons 85/91/124/140 in 1405-09) until previews show zero missing snapshots/payability facts. Then resolve `FINEX000012` with completed originating batch run 10 evidence (the batch run selector must match live provenance; use the authoritative run shown by the UI/server revalidation) and a factual note. Keep `FINEX000012` open until both periods are clean.

### Teacher 28 — `DZN-TCH-000028`
- **Open exceptions:** `FINEX000026` (lesson 138). No lesson-less exception for this teacher.
- **Missing-snapshot Lesson:** Lesson 138 `DZN-LSN-000138` · student `DZN-STU-000043` · course `DZN-CRS-000049` · occurrence `2026-12-13 12:15 UTC` · completed `2026-12-13 12:56:29` · period 1405-09.
- **Remuneration evidence:** rate id 15, `teacher`, active, `1,000,000 TOM`, effective `2026-12-13 08:25:55`.
- **Originating batch evidence:** run 11 and run 12 failed teacher 28 missing 1 (1405-09).
- **Action:** Retry `FINEX000026`; rerun 1405-09 preview/batch; repeat for any newly surfaced Lesson until clean. No lesson-less resolution needed unless a new row appears.

### Teacher 21 — `DZN-TCH-000021`
- **Open exceptions:** `FINEX000025` (lesson 68), `FINEX000018` (lesson-less, detected 2026-12-22 02:44:07, originating batch run 11 for 1405-09).
- **Missing-snapshot Lessons known (4; batch reports 5):**
  - Lesson 68 `DZN-LSN-000068` · `DZN-STU-000022` · `DZN-CRS-000037` · occurrence `2026-11-30 19:15` · completed `2026-12-01 14:42:05`.
  - Lesson 69 `DZN-LSN-000069` · `DZN-STU-000026` · `DZN-CRS-000047` · occurrence `2026-12-01 14:45` · completed `2026-12-02 00:12:47`.
  - Lesson 84 `DZN-LSN-000084` · `DZN-STU-000024` · `DZN-CRS-000037` · `2026-12-05 09:30` · completed `10:11:27`.
  - Lesson 125 `DZN-LSN-000125` · `DZN-STU-000045` · `DZN-CRS-000037` · `2026-12-12 11:15` · completed `11:56:25`.
- **Remuneration evidence:** rate id 11, `teacher`, active, `1,000,000 TOM`, effective `2026-11-27 10:00:46`.
- **Originating batch evidence:** run 11 and run 12 failed teacher 21 missing 5, payable 0, 1405-09.
- **Actions:** Retry `FINEX000025`; rerun 1405-09 preview/batch; Retry each new lesson exception (expected known Lessons 69/84/125 plus any additional Lesson required to reconcile missing_count 5) until preview clean; then resolve `FINEX000018` with completed batch run 11 evidence and factual note.

### Teacher 23 — `DZN-TCH-000023`
- **Open exceptions:** `FINEX000024` (lesson 83), `FINEX000017` (lesson-less, detected 2026-12-22 02:44:07, originating run 11 for 1405-09).
- **Missing-snapshot Lessons:**
  - Lesson 83 `DZN-LSN-000083` · `DZN-STU-000030` · `DZN-CRS-000031` · occurrence `2026-12-05 00:30` · completed `01:11:26` · 1405-09.
  - Lesson 86 `DZN-LSN-000086` · `DZN-STU-000033` · `DZN-CRS-000031` · `2026-12-06 14:00` · completed `14:41:29` · 1405-09.
  - Lesson 155 `DZN-LSN-000155` · `DZN-STU-000050` · `DZN-CRS-000031` · `2026-12-27 14:45` · completed `15:26:25` · **outside 1405-09 (next period)** — capture via next period preview/batch, not by resolving 1405-09.
- **Remuneration evidence:** rate id 12, `teacher`, active, `1,000,000 TOM`, effective `2026-11-29 08:19:12`.
- **Originating batch evidence:** run 11 and run 12 failed teacher 23 missing 2 with 2 payable lessons / `2,000,000 TOM` (1405-09).
- **Actions:** Retry `FINEX000024`; rerun 1405-09 preview/batch; Retry new lesson exception for Lesson 86; once 1405-09 is clean resolve `FINEX000017` with run 11 evidence. Separately capture Lesson 155 in the next period's preview/batch.

### Teacher 19 — `DZN-TCH-000019`
- **Open exceptions:** `FINEX000023` (lesson 70), `FINEX000016` (lesson-less, detected 2026-12-22 02:44:07, originating run 11 for 1405-09).
- **Missing-snapshot Lessons known (2; batch reports 3):**
  - Lesson 70 `DZN-LSN-000070` · `DZN-STU-000032` · `DZN-CRS-000041` · `2026-12-02 10:30` · completed `11:07:04`.
  - Lesson 89 `DZN-LSN-000089` · `DZN-STU-000041` · `DZN-CRS-000041` · `2026-12-10 07:00` · completed `07:41:25`.
- **Remuneration evidence:** rate id 8, `teacher`, active, `1,000,000 TOM`, effective `2026-11-17 22:55:06`.
- **Originating batch evidence:** run 11/run 12 failed teacher 19 missing 3, 1 payable / `1,000,000 TOM`.
- **Actions:** Retry `FINEX000023`; rerun 1405-09 preview/batch; iterate new lesson exceptions (including any additional Lesson required for missing_count 3) until preview clean; then resolve `FINEX000016` with run 11 evidence.

### Teacher 16 — `DZN-TCH-000016`
- **Open exceptions:** `FINEX000022` (lesson 87), `FINEX000015` (lesson-less, detected 2026-12-22 02:44:07, originating run 11).
- **Missing-snapshot Lesson known (1; batch reports 2):** Lesson 87 `DZN-LSN-000087` · `DZN-STU-000029` · `DZN-CRS-000033` · `2026-12-08 09:45` · completed `10:26:25`.
- **Remuneration evidence:** rate id 10, `teacher`, active, `1,000,000 TOM`, effective `2026-11-26 06:07:29`.
- **Originating batch evidence:** run 11/run 12 failed teacher 16 missing 2, payable 0.
- **Actions:** Retry `FINEX000022`; rerun 1405-09 preview/batch; iterate new lesson exceptions (including any additional Lesson for missing_count 2) until preview clean; then resolve `FINEX000015` with run 11 evidence.

### Teacher 29 — `DZN-TCH-000029`
- **Open exceptions:** `FINEX000021` (lesson 153), `FINEX000014` (lesson-less, detected 2026-12-22 02:44:07, originating run 11).
- **Missing-snapshot Lesson:** Lesson 153 `DZN-LSN-000153` · `DZN-STU-000046` · `DZN-CRS-000049` · `2026-12-17 09:40` · completed `10:21:26`.
- **Remuneration evidence:** rate id 16, `teacher`, active, `1,000,000 TOM`, effective `2026-12-15 00:21:40`.
- **Originating batch evidence:** run 11/run 12 failed teacher 29 missing 1, payable 0.
- **Actions:** Retry `FINEX000021`; rerun 1405-09 preview/batch until clean; then resolve `FINEX000014` with run 11 evidence.

### Teacher 17 — `DZN-TCH-000017` (requires historical business information)
- **Open exceptions:** `FINEX000020` (lesson 65), `FINEX000013` (lesson-less, detected 2026-12-22 02:44:07, originating run 11).
- **Missing-snapshot Lessons:**
  - Lesson 65 `DZN-LSN-000065` · student `DZN-STU-000017` · course `DZN-CRS-000035` · occurrence `2026-11-24 17:45` · completed `2026-11-25 06:45:49`.
  - Lesson 88 `DZN-LSN-000088` · student `DZN-STU-000017` · course `DZN-CRS-000035` · `2026-12-10 06:50` · completed `07:31:28`.
- **Remuneration evidence currently recorded:** rate id 9, `teacher`, active, `1,000,000 TOM`, effective `2026-11-21 09:36:57`. There is **no Student-specific agreement/rate record** in the schema; the global golden-hour policy would apply if captured now.
- **Originating batch evidence:** run 11 (1405-09) failed teacher 17 missing 3, payable 3 / `3,600,000 TOM`; run 12 failed missing 2, payable 4 / `4,600,000 TOM`.
- **Owner business facts required (do not invent):** confirm that `DZN-STU-000017` is the affected legacy Student, the historical agreed base rate/currency/effective period, bonus treatment (golden-hour excluded or other), and source evidence. Do not apply a teacher-wide exclusion. Decide whether to defer capture for Lessons 65/88 until the effective-dated Student+Teacher agreement authority is implemented, or capture at the recorded teacher rate/global policy and later correct through controlled statement amendment/reversal after the agreement is approved.
- **Actions:** Defer final remuneration capture/finalization for teacher 17 Lessons 65/88 until owner supplies facts and the agreement path is approved/implemented; keep `FINEX000020` and `FINEX000013` open; do not Resolve without repair. Once the applicable remuneration authority is in place, capture both Lessons, clean the 1405-09 preview, then resolve `FINEX000013` with run 11 provenance.

## 3. Exact operator sequence (no WP-CLI required)

1. Use an authorised finance administrator account (with `dzn_manage_finance_statements`); open **Finance → Finance reconciliation**. Confirm 15 open exceptions.
2. For every open lesson-scoped `snapshot_missing_for_lesson` row not attached to a Statement, click **Retry snapshot capture** (starting with the eight `FINEX000027/26/25/24/23/22/21/20` rows; teacher 17 rows per owner decision). Never click Resolve without repair for a missing snapshot. Record the success/blocker message; if blocked by a rate/policy/other code, stop and report the exact code.
3. After each successful capture, open **Finance → Teacher payments** → run period preview and the draft/batch for the affected teacher/period (1405-09, plus 1405-08 for teacher 15). Preview is read-only; re-running the draft/batch is what surfaces the next missing-snapshot refusal/exception row. Repeat Retry on each newly surfaced lesson-scoped exception until preview reports zero missing snapshots/payability facts and no `pending_lessons`.
4. For each lesson-less exception, only after its affected period preview is clean: open **Finance reconciliation** → row → select the originating completed batch run (teacher 15: run 10 for 1405-08; all other teachers: run 11 for 1405-09; never choose a different/ambiguous run) → enter a factual resolution note → submit **Resolve**; the server revalidates provenance and live preview. If revalidation refuses, keep open and report the refusal; do not force closure. Do not resolve teacher 17's `FINEX000013` until its Lessons/agreement are properly handled.
5. After previews are clean for all teachers, generate/issue statements through normal Finance authority. **Do not enable the default-off monthly statement draft schedule** until all snapshots/statements are validated and the owner explicitly approves enablement (owner decision remains pending).
6. Verify after operator actions: open exceptions cleared only through audited capture/resolve; snapshots/payability exist for all affected Lessons; preview totals match recorded rates; no statement generated for teacher 17 contrary to the approved agreement; export/record evidence for ORP-FIN-008/013 closure review. Deployment or partial retry is not closure.

## 4. Recovery classification summary

- **Recoverable through authorised Retry/Resolve UI now (subject to live preview/blocker reporting):** teachers 15 (except any agreement-dependent rate), 28, 21, 23 (1405-09 lessons 83/86; lesson 155 next period), 19, 16, 29 — 7 teachers; 7 lesson-scoped exceptions + 6 lesson-less exceptions (`FINEX000012`, `014`, `015`, `016`, `017`, `018`).
- **Requires historical business information before finalisation:** teacher 17 (`DZN-TCH-000017`, student `DZN-STU-000017`, Lessons 65/88, exceptions `FINEX000020`/`FINEX000013`).
- **No Resolve without repair:** any missing snapshot must be captured first; lesson-less exceptions resolve only with authoritative completed batch-run evidence and clean live preview.
