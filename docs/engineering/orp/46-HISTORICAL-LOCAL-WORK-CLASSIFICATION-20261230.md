# DZN-ORP-001 — Historical Local Work Classification (2026-12-30)

**Trigger:** ORP coordinator referral `ORP-COORDINATOR-REFERRAL-20261230.md` from storage-maintenance session `ses_d39e67078ffdwfytvcj54dONux`, dated 2026-12-30, with preservation manifest `/Users/hamed/delnavazan-preservation-20261230/MANIFEST.md`.
**Coordinator session:** `ses_474DAC02-15F3-487C-B1F2-FDCAE2CA9112` (OpenCode sole execution agent).
**Scope:** classification only of preserved local work; no branch was merged, closed, retired or modified by this investigation, and no historical code was blindly reapplied. Outside-repository preservation material remains untouched.

## 1. Summary

| Referral item | Classification | Disposition |
|---|---|---|
| Open PR #1100 — renewal reminder boundary consistency | **Not superseded; still applicable corrective** | Keep open; schedule a scoped corrective under a recorded freeze exception or post-freeze review (do not merge directly; P0-1 freeze exception none granted). No existing ORP finding ID covers it; relevant to draft WF-REN-01 / renewal rules. |
| Preserved primary-checkout notification/enrolment SMS work | **Superseded / obsolete** | Do not reapply. Teacher activation SMS event was explicitly retired; migration 093 and role tests already on main; SMS worker changes superseded by later notification work (remaining unknown-handoff safety gap registered as ORP-NOT-005 / ORP-REM-048; draft remediation unmerged). |
| Preserved primary-checkout Persian tuning documentation | **Unique future documentation/reference** | Preserve archive; needs content-owner/attribution/permission review and Administrator approval before repository addition. Not an ORP finding or operational remediation. |
| `feat/booking-reoffer-lift-20261119` (`b7be3ecb`) | **Superseded / partially cumulative** | Core priority/re-offer/offer-window/sole-teacher-hold work and tests are in current main through later changes; not patch-equivalent. Archive/reference only; no future action beyond ordinary preservation. |
| `feat/intro-offer-window-20261119` (`ea4a51de`) | **Superseded** | Time-budgeted offer windows/sole-teacher hold are in main with later corrections; archive only. |
| `fix/notification-mobile-fallback-20261117` (`3a9b8be7`) | **Superseded** | Stored-mobile fallback/normalisation is present on main through later notification work; later notification architecture (rule engine, channel policy) supersedes branch shape; archive only. |
| `feat/academy-sort-links-rebook-20261210` (`65ffae8e`) | **Superseded** | PR #1048 closed unmerged; current main has Academy rebook, links, sortable headers and Lapsed-column behavior with Phase 4–6 tests; archive only. |
| `test/teacher-response-future-date-20261121` (`fec33ed5`) | **Superseded** | Current main derives `$overrideDate` from the clock (`platform/tests/booking-teacher-response-unit.php` lines ~284–292); closed PR #739 test-only branch not needed. |

No new ORP finding was opened by historical classification. The only new finding this cycle is ORP-NOT-005 (P2 confirmed) from inherited seed NOT-02, separately tracked under ORP-REM-048; its draft remediation PRs #1434 (platform) and #1435 (governance/protected SMS 114 recovery tooling) remain open and unmerged with unresolved primary GPT-6.2 review findings.

## 2. PR #1100 — renewal reminder boundary consistency

- **PR/branch/head:** https://github.com/Mr-M13/delnavazan/pull/1100, `renewal/reminder-boundary-consistency-20261213`, head `af4531065d72a88e9f0b763e8016c2b8066e734c`; state OPEN; base `main`.
- **Change:** `platform/src/Integrations/RenewalReminderWorker.php` fallback term-end subquery changes from `MAX(version.ends_at_utc)` (instructional end) to `MAX(version.occupied_ends_at_utc)` (instructional end + buffer), matching `RenewalCycleService::boundaryAndPrice()` (`platform/src/Core/Application/RenewalCycleService.php:317`, `MAX(occupied_ends_at_utc)`), plus source assertion in `platform/tests/renewal-reminder-timing-unit.php`.
- **Current-main verification (2026-12-30, `afb455f5`):** `RenewalReminderWorker.php:71-74` still derives fallback term end from `MAX(version.ends_at_utc)`; `RenewalCycleService.php:317` uses `MAX(occupied_ends_at_utc)`. The test in `platform/tests/renewal-reminder-timing-unit.php` does not pin the column. `05-WORKFLOW-CATALOGUE.md` WF-REN-01 already notes "Renewal reminder boundary from occupied lesson end (open PR #1100 at baseline)".
- **Assessment:** not superseded. It is a real cross-subsystem boundary inconsistency for Terms without explicit `terms.ends_at` when the last lesson's buffer crosses the local calendar day: the reminder day count/displayed end date can differ from the renewal boundary. Likely P2/P3 reminder-timing defect, not a booking/financial corruption; `terms.ends_at` set explicitly is unaffected.
- **Disposition:** keep PR #1100 open; do not merge during active freeze without the recorded scoped exception required by P0-1 (none granted). Future scoped corrective: rebase on current main, retain the occupied-end assertion, add a focused boundary/DST test (fallback Term where buffer crosses local midnight), review/CI, then merge only when authorised. Not required for immediate ATF-031/O-2/O-6 operations and not a release blocker.

## 3. Preserved primary-checkout changes (`preservation/primary-checkout-20261230`, `48d0104c`)

Parent `08891e9a`; 23 files (18 modified + 5 untracked) preserved as branch/bundle/patch per manifest. Current main has since advanced substantially; direct patch reapplication is unsafe and unnecessary.

### 3.1 Notification/enrolment SMS work — superseded/obsolete

- `PostIntroActivationService`/`BookingStudentNotificationWorker`/`NotificationCatalogue`/`SmsIrTemplateRegistry` added `post_intro.activated.teacher` and `activated_teacher` SMS notification on enrolment activation. **Current main explicitly retired this event:** `platform/tests/notification-task-taxonomy-unit.php:21` and `platform/tests/lesson-lifecycle-notification-unit.php:29` assert `post_intro.activated.teacher`/related events are removed; `BookingStudentNotificationWorker::dispatch()` cancels `post_intro_activated` rows as `event_retired`; `NotificationCatalogue` no longer defines the event. **Do not reapply.**
- `BookingAllocationNotificationWorker`/`BookingStudentNotificationWorker` SMS outcome persistence changes (`sms_handed_off`, `sms_send_refused_*`, `dzn_booking_allocation_sms_result`, stale SMS-only guard) predate the current notification corrections. Current main already has independent email/mobile outcome diagnostics, accepted-transport handoff semantics, `handoff_outcome_unknown`/`handoff_unknown` and later SMS.ir error-114-safe handling. The remaining stale-lease/ambiguous-SMS safety gap is tracked as **ORP-NOT-005 / ORP-REM-048** (draft PR #1434 unmerged); do not port the old branch wholesale.
- `Migrator` migration 093 / `teacher-principal-role-backfill` tests: migration 093 and its install/verify/fast-path/ledger checks are already present on current main (`Migrator.php` lines ~830/1053/1478); current `platform/tests/teacher-principal-role-backfill-unit.php` is byte-identical to preserved; current contract has advanced to schema 66 and four 093 registrations (preserved contract expects schema 61 and three registrations, now stale/superseded). **Already merged/superseded.**
- Workflow/docs/catalogue/test diffs (`pr-runtime-gate.yml`, inventory/audit docs, notification tests) reflect the old branch state and are superseded by later gate/notification/taxonomy changes; do not cherry-pick.

### 3.2 Persian tuning documentation — unique future reference

- Three files absent from current main: `docs/PERSIAN-TUNING-REFERENCE-NEIREEZ.fa.md` (262 lines), `docs/PERSIAN-TUNING-REFERENCE-NEIREEZ.md` (273 lines), `docs/PERSIAN-TUNING-STUDENT-CHART.md` (64 lines).
- Content is reference-only Persian music tuning/interval/frequency documentation citing the Neireez tuner paper by Yusof Bakhshande and Ali Alizadeh (1404/2025) with a developer-permission statement; states "reference only — no code change". No synthetic/real academy student data observed in headings/excerpts; full content still requires owner review.
- **Disposition:** unique future documentation candidate; preserve in archive. Before adding to repository: content-owner/Teacher review for accuracy, attribution/copyright/permission evidence, privacy/legal review, and Administrator approval; outside ORP technical remediation and not part of any ATF/ORP finding. Do not reapply blindly.

## 4. Five preserved uncertain branches

All five branch heads exist in local Git and are preserved in bundles/patches under `/Users/hamed/delnavazan-preservation-20261230/uncertain-branches/` with SHA-256 recorded in `MANIFEST.md`. None is an ancestor of current `origin/main` (`afb455f5`); all related PRs were merged at different heads (#713, #723, #685) or closed unmerged (#1048, #739).

| Branch/head | Related PR | Current-main check | Classification |
|---|---|---|---|
| `feat/booking-reoffer-lift-20261119` `b7be3ecb` | #713 merged different head; 9 cherry-unique local commits | Priority allocation (`TeacherBookingPriorityService`, `booking-priority-allocation-unit.php`), time-budgeted offer window (`booking-offer-window-unit.php`), sole-teacher hold (`booking-sole-teacher-hold-unit.php`) and re-offer lift (`booking-offer-reoffer-unit.php`) are present in current main with later corrections; branch patch touches old schema/docs/CI state and is not patch-equivalent | **Superseded / partially cumulative** — archive/reference only; no reapply |
| `feat/intro-offer-window-20261119` `ea4a51de` | #723 merged different head; 2 unique commits | Current main has `BookingLeadTimePolicy`, offer-window/sole-teacher-hold/priority surfaces plus later fixes; branch predates corrected PR #723 and later changes | **Superseded** — archive only |
| `fix/notification-mobile-fallback-20261117` `3a9b8be7` | #685 merged different head; 2 unique commits | Current `PhoneNumberNormalizer::pair`/`BookingNotificationMobileDispatcher::contact` and notification channel configuration include stored-number fallback logic; branch predates notification management/rule-engine/cutover work | **Superseded** — archive only |
| `feat/academy-sort-links-rebook-20261210` `65ffae8e` | #1048 closed unmerged; 2 unique commits | Current main has Academy rebook runtime and Phase 4–6 ledger/sort/links/Lapsed-column behavior (`academy-tab-contract.php`, `academy-dashboard-phase6-contract.php`, `academy-rebook-runtime.php`); branch is not patch-equivalent | **Superseded** — archive only |
| `test/teacher-response-future-date-20261121` `fec33ed5` | #739 closed unmerged; 1 unique commit | `booking-teacher-response-unit.php` already derives `$overrideDate` from clock relative to `$overrideZone` (lines ~284–292) | **Superseded** — archive only |

## 5. Preservation boundaries and follow-up

- `stash@{0}` (`attendance-work`, commit `b9c91bef`), divergent `theme/single-payment-card-20261211` branch (`fa55d6e1`) and primary-checkout ignored runtime paths were preserved separately per manifest; the referral did not request their classification and this record makes no change to them.
- No branch reference, bundle, worktree, patch or archive was deleted or modified; no PR was merged/closed by this investigation.
- Future references: PR #1100 is the only preserved item that remains a live corrective candidate; it needs a scoped freeze exception/review; the other code changes are superseded and the Persian documents are non-ORP future reference material.
- Evidence is local-only (preservation paths, Git object checks, source comparison at `afb455f5`); no production read/write or network provider action was performed for this classification.
