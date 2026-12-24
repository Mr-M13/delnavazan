# ORP-ENR-001 — Read-only payment-versus-activation reconciliation (2026-12-24)

**Authority:** Academy Administrator authorisation, 2026-12-24, for required read-only production diagnostics and per-job payment-versus-activation reconciliation for the three failed post-intro activation jobs. Dispatched only through the protected workflow-dispatch-only `diagnose-post-intro-enrolment.yml`; no production database write, financial adjustment, enrolment modification, provider call or corrective command was performed. Evidence payload is SELECT-only and redacts free-text/contact/city/timezone fields; no personal names or contact values are recorded here.

## 1. Evidence runs

- Diagnostic source revision: `4c375375d17a7ae15e22cd2d2e375aa515bde1eb` (PR #1332 read-only `job_id`/failed-inventory extension; temporary DeepSeek independent-session review `ORP-REV-20261224-TEMPREV-ENRDIAG-01` session `ses_d585ca80affetsj7HEotDY8I62` **APPROVED** exact head `ede92faa`; temporary substitution, not GPT-6.2 approval).
- Deployed production build verified by wrapper: `main-3ab36b69fe53` (`3ab36b69fe53d5345e25e42772d3408f7c9e225b`).
- Read-only workflow runs (all `success`, artifact-only 30-day retention, no log tee):
  - `51568548588` — `job_id=6`; also returned bounded failed-activation-job inventory (jobs 4, 6, 7).
  - `51568777070` — `job_id=7`.
  - `51568790193` — `job_id=4` (serialized behind the prior run by the deploy concurrency group).
- Each report included `read_only=true`; the diagnostic's initial query confirmed failed jobs grouped under `meet_calendar_conference_mismatch` and `activation_jobs` totals completed 5 / failed 3. No production row was modified.

## 2. Per-job reconciliation

| Field | Job 4 | Job 6 | Job 7 |
|---|---|---|---|
| Associated booking request | `REQ-01M7SMBBD8XNHD8066X12DY6AS` (id 35) | `REQ-01M9FB7ZFGJQ2G03DTFAD9V0TT` (id 63) | `REQ-01M8TPYNGQG7EK8XCNJRTK6TQF` (id 60) |
| Enrolment reference | `ENR000006` (id 6) | `ENR000014` (id 14) | `ENR000016` (id 16) |
| Student reference | `DZN-STU-000015` (id 15) | `DZN-STU-000017` (id 17) | `DZN-STU-000039` (id 39) |
| Preparation / offer / purchase | Prep 8 / offer 7 / purchase 4 | Prep 21 / offer 24 / purchase 6 | Prep 23 / offer 25 / purchase 7 |
| Authoritative payment status | Zero-value promotion: offer accepted, amount due 0 AUD (base 25000, discount 25000), platform promotion evidence id 4 `accepted`, purchase 4 `accepted`, settlement 4 `settled` covering 12 sessions | Paid: offer accepted, amount due/paid 7500 EUR (base 15000, discount 7500), Stripe `success` evidence id 6 `accepted`, purchase 6 `accepted`, settlement 6 `settled` 7500 covering 12 sessions | Paid: offer accepted, amount due/paid 25000 AUD, Stripe `success` evidence id 7 `accepted`, purchase 7 `accepted`, settlement 7 `settled` 25000 covering 12 sessions |
| Expected enrolment / activation outcome | Canonical enrolment activated, one applicable canonical Term funded for 12 sessions, assignment/schedule/12 lessons materialised, activation job completed | Same | Same |
| Actual activation status | Enrolment `current`; prep 8 `activated`; Term 4 canonical (`lesson_allocation=12`); funding plan bound to entitlement 4; entitlement 4 `term_bound` with 12 sessions; capacity claim 4 `active` with 12 intervals; recurring pattern 5 active; 12 canonical lessons exist (6 `completed`, 6 `authorised`); `post_intro_activated` notification 83 `handed_off` | Enrolment `current`; prep 21 `activated`; Term 7 canonical (`lesson_allocation=12`); funding plan bound to entitlement 6; entitlement 6 `term_bound` with 12 sessions; capacity claim 6 `active` with 12 intervals; recurring pattern 13 active; 12 canonical lessons exist (4 `completed`, 8 `authorised`); `post_intro_activated` notification 174 `handed_off` | Enrolment `current`; prep 23 `activated`; Term 8 canonical (`lesson_allocation=12`); funding plan bound to entitlement 7; entitlement 7 `term_bound` with 12 sessions; capacity claim 7 `active` with 12 intervals; recurring pattern 14 active; 12 canonical lessons exist (1 `completed`, 11 `authorised`); `post_intro_activated` notification 170 `handed_off` |
| Activation job record | Job 4 `failed`, attempt 1, `checkpoint=paid`, `last_error_code=meet_calendar_conference_mismatch`, `entitlement_id=null`, created 2026-11-21 01:09:00 UTC, updated 01:10:50 | Job 6 `failed`, attempt 1, `checkpoint=paid`, same error, `entitlement_id=null`, created 2026-12-11 05:13:48 UTC, updated 16:15:56 | Job 7 `failed`, attempt 1, `checkpoint=paid`, same error, `entitlement_id=null`, created 2026-12-11 07:13:49 UTC, updated 07:17:00 |
| Failure reason / available evidence | Non-retryable provider calendar/Meet conference mismatch raised after durable academic activation (Term/entitlement/claim/lesson creation and preparation `activated`); job row remained `failed` because provider projection threw before job completion release. Free-text `last_error_detail` is redacted; no provider credential/URL recorded. | Same pattern; payment evidence and settlement accepted before activation; 12 lessons materialised; provider mismatch after durable activation. | Same pattern; payment evidence and settlement accepted before activation; 12 lessons materialised; provider mismatch after durable activation. |
| Outstanding student entitlement | **None outstanding for materialised academic entitlement**: 12 sessions exist in Term 4; 6 completed, 6 remaining authorised. | **None outstanding for materialised academic entitlement**: 12 sessions exist in Term 7; 4 completed, 8 remaining authorised. | **None outstanding for materialised academic entitlement**: 12 sessions exist in Term 8; 1 completed, 11 remaining authorised. |
| Corrective intervention necessary? | **No payment/enrolment/entitlement corrective mutation required.** Provider calendar/Meet projection failure and stale failed-job marker remain operational follow-up only; any retry/reconciliation must use an approved operator/corrective path after separate review, not a session mutation. | Same: no payment/enrolment/entitlement mutation required; provider projection/stale failed-job marker requires separate operational follow-up. | Same: no payment/enrolment/entitlement mutation required; provider projection/stale failed-job marker requires separate operational follow-up. |

## 3. Reconciliation conclusion

**No actionable payment-versus-activation discrepancy was found for the three failed jobs.** In every case the authoritative payment/promotion was accepted and settled, the entitlement was issued and `term_bound`, the applicable canonical Term and all 12 lessons were materialised, active capacity claims and recurring patterns exist, and the `post_intro_activated` notification was handed off. The failed job state reflects a provider-side `meet_calendar_conference_mismatch` projection failure raised after durable academic activation, not unpaid/entitlement-less activation.

- `ORP-ENR-001` remains **OPEN** pending independent gate verification of this evidence; it is no longer an unreconciled paid-activation blocker once the formal gate reviewer verifies the diagnostic evidence.
- No production database writes, financial adjustments, enrolment changes, provider calls or corrective commands were performed. Any corrective cleanup of provider calendar/Meet projections or failed-job markers is a separate operational matter and would require its own approved procedure.
- Provider calendar/Meet linkage remains unverified for these lessons and is carried to deferred Phase 3/4/8 verification with owner/actions in `26-FINDINGS-AND-DEFERRED-VERIFICATION-CLASSIFICATION-20261224.md`.

## 4. Administrator acceptance (2026-12-24)

The Academy Administrator accepted the supplied read-only reconciliation evidence as demonstrating that the three investigated failed activation jobs did not result in missing paid academic entitlements. **No financial or enrolment corrective mutation is authorised or required** on this evidence. The provider calendar/Meet projection mismatch is preserved as an **operational defect requiring investigation and remediation**, not treated as closed by this acceptance.

- **ORP-ENR-001 verification status advanced:** read-only reconciliation evidence accepted by the Administrator (2026-12-24); no payment-versus-activation discrepancy and no outstanding entitlement gap; formal independent gate verification/acceptance remains pending before any finding closure. The finding remains **OPEN** for that independent verification and the unresolved provider projection defect; no underlying defect is prematurely closed.
- No production mutation, provider call, deploy or secret read occurred.
