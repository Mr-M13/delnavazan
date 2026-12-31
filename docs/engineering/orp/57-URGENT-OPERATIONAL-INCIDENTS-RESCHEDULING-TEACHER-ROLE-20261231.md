# 57 — Urgent Operational Incident Registrations: Failed Class Rescheduling and Recurring Teacher Role Downgrade

**Date:** 2026-12-31
**Status:** Registered operational incident and finding record. Both reports are **proposed P1 POTENTIAL_RISK, OPEN/unwaived** findings under DZN-ORP-001. Causation, scope and production impact are **not yet independently reproduced**; investigation is required before confirmation or closure. No production data, database, shell, role, availability or notification state was changed by this registration; O-1 technical safety hold, feature-development freeze, recording containment, notification cutover OFF and O-6/ORP-DEP-003 OPEN remain unchanged.

## 1. Failed class rescheduling — ORP-ENR-010 / ORP-REM-053

- **Administrator report (2026-12-31):** a Teacher and Student agreed to reschedule a class. The Teacher submitted the rescheduling request, but the Student did not receive a notification. When the Student subsequently attempted to accept the request through their account, the action produced no visible result. The Teacher attempted another rescheduling request, which also failed. Administrator intervention did not resolve the issue, and the Teacher conducted the class using a manually shared Google Meet link.
- **Registered finding:** **ORP-ENR-010** (P1 **POTENTIAL_RISK**, OPEN/unwaived) — failed teacher-initiated class rescheduling lifecycle causing missed notification, silent/no-result Student acceptance and failed retries, with manual Meet-link workaround. Proposed remediation **ORP-REM-053** IN_PROGRESS.
- **Required investigation (complete transaction lifecycle):**
  1. proposal creation, persistence, idempotency, duplicate/retry behaviour and supersession/expiry state transitions;
  2. notification creation, recipient resolution, rule-engine/legacy producer coexistence, channel hand-off and actual delivery state (portal/email/SMS/WhatsApp);
  3. Student acceptance/decline flow: route, capabilities, CSRF/nonce, backend validation, state freshness, transaction rollback and silent frontend error handling;
  4. proposal expiry, supersession, re-offer and teacher/student concurrent actions;
  5. calendar synchronisation and external provider update/rollback;
  6. attendance and Lesson replacement/completion implications of the manually held class;
  7. sanitized production evidence (identifiers/fingerprints/timestamps only in approved protected/read-only channels; no secrets or PII committed) and exact reproduction in a disposable runtime.
- **Mapping/dedup (not duplicate registrations):**
  - `ORP-NOT-ADV-001` is a separate non-finding advisory about the separate reschedule SMS queue mapping unknown outcomes to retryable transport failure; this incident covers the full rescheduling lifecycle and is not closed by that advisory.
  - `ORP-NOT-005` covers notification unknown/ambiguous hand-off and protected SMS recovery generally; it does not establish or close this rescheduling failure.
  - `ATF-WP08` / Q-9 remains a rescheduling-semantics blocker; this finding is the reported production failure requiring investigation, not a duplicate of Q-9.
  - No existing ORP finding records this end-to-end failed rescheduling incident.
- **Disposition:** OPEN/unwaived; no remediation implementation or production action authorised by this registration. Acceptance/closure requires reproduced root cause(s), exact-head corrective fix with independent review and regression/runtime coverage, calendar/attendance verification where affected, and formal verification.

## 2. Recurring Teacher role downgrade — ORP-SEC-012 / ORP-REM-054

- **Administrator report (2026-12-31):** another Teacher's WordPress role unexpectedly changed from Delnavazan Teacher (`dzn_teacher`) to `subscriber`, preventing access to scheduled classes. This is a recurrence of the previously reported incident recorded as advisory `ORP-SEC-ADV-001` (2026-12-27: password recovery followed by inaccessible Teacher data; role observed as `subscriber`; manual restore restored access; cause unconfirmed). Manual restoration resolves access only and does not address the underlying cause.
- **Registered finding:** **ORP-SEC-012** (P1 **POTENTIAL_RISK**, OPEN/unwaived) — recurring Teacher identity/access role drift (`dzn_teacher` → `subscriber`), root cause not established. Proposed remediation **ORP-REM-054** IN_PROGRESS. **Dedup/promotion:** `ORP-SEC-ADV-001` is promoted from non-finding advisory into formal finding `ORP-SEC-012` because of the recurrence; `ORP-SEC-ADV-001` is retained as historical investigation evidence and is no longer counted as a non-finding advisory. No duplicate finding is created.
- **Required investigation:** inspect every role-writing/removal path (including `TeacherOnboardingLifecycleService`, `PrincipalInvitationService`, `TeacherLifecycleService`, migration/backfill, claim/link flows and any platform hooks), WordPress password-reset/account/profile/authentication/plugins/CLI/external paths, post-commit role-grant ordering/audit gaps, failed or interrupted transactions, and role restore/offboard behaviour; audit all existing Teacher accounts for role drift and active-principal consistency; establish durable prevention, detection (including native WP role-change audit availability or compensating evidence) and regression coverage; preserve valid multi-role configurations and do not assume password reset caused the downgrade.
- **Safety constraint:** this session performed no role or production change. Any production remediation/audit action must follow the authorised protected read-only/operator path; no direct production shell/database write is authorised.
- **Disposition:** OPEN/unwaived; manual restoration is containment only. Closure requires identified root cause(s) or documented evidence-bounded residual cause, exact-head corrective/preventive controls with independent review and regression coverage, Teacher-account integrity verification and operator formal verification.

## 3. Proposed successor programme

`DZN-OAP-001 — Operational Autonomy and Simplification Programme` is recorded separately in record [`58`](58-DZN-OAP-001-OPERATIONAL-AUTONOMY-AND-SIMPLIFICATION-PROGRAMME-20261231.md) as a **proposed successor programme**. It is **not commenced** during the current ORP feature freeze; no OAP branch, PR, migration, configuration change or production action was created by this registration.
