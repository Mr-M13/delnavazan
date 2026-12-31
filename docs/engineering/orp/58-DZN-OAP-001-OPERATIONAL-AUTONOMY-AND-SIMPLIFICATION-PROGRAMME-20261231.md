# 58 — DZN-OAP-001: Operational Autonomy and Simplification Programme (Proposed Successor Programme)

**Date:** 2026-12-31
**Status:** **PROPOSED — NOT COMMENCED.** Recorded as a proposed successor programme to DZN-ORP-001. The current ORP feature-development freeze remains ACTIVE; no OAP implementation, branch, PR, migration, configuration, deployment or production change is authorised or started by this record.

## Purpose

Eliminate routine administrator dependency by improving existing user journeys rather than introducing unnecessary new capabilities. OAP is intended to make Academy operations self-service, context-aware and recoverable for Administrators, Teachers and Students while preserving canonical authority, auditability, financial integrity, privacy and existing ORP safety controls.

## Initial scope

1. **Teacher-attested rescheduling where both parties have already agreed** — reduce administrator coordination only after the authoritative agreement, notification, expiry, acceptance and calendar/attendance lifecycle is demonstrably reliable (informed by ORP-ENR-010).
2. **Context-aware student and teacher dashboards** — surface the relevant state and decisions for the signed-in person instead of generic menus or duplicated counts.
3. **Prominent next-step actions based on the current booking or enrolment state** — one clear contextual action where the canonical state already determines the safe next step.
4. **Simplified post-intro enrolment and payment journeys** — reduce operator dependency while preserving canonical financial, entitlement and consent authorities.
5. **Direct and intuitive classroom access** — make the authorised class/Meet/portal path obvious without weakening access or recording-containment controls.
6. **Contextual teacher guidance** — inline guidance where Teachers need it, without bypassing onboarding/availability/assignment authority.
7. **Actionable error messages and safe recovery paths** — plain-language outcomes with deterministic retry/recovery and no silent failure or blind resubmission.
8. **Real-user observation and operational friction measurement** — privacy-preserving, consented measurement of where routine journeys require administrator intervention.

## Guardrails and relationship to ORP

- **No commencement during the ORP feature freeze.** Existing ORP P1/P2 remediation, urgent corrective work and O-6/ORP-DEP-003 obligations continue unchanged.
- OAP must **not duplicate findings or remediation work**; reported defects such as ORP-ENR-010, ORP-SEC-012, ORP-NOT-ADV-001, ORP-NOT-005 and ATF-WP08/Q-9 remain authoritative ORP records until formally dispositioned.
- Each OAP initiative requires its own scoped proposal, requirement analysis, threat/privacy review, canonical-authority mapping, independent review, tests and release path under `AGENTS.md`; no new capability is justified merely by convenience.
- Preserve existing canonical financial, enrolment, booking, availability, attendance, classroom, notification, consent, recording and audit authorities; never add parallel stores or unaudited write paths; no feature-flag or configuration rollout without governance.
- Any real-user observation/measurement must be privacy-preserving, consented where required, sanitized, and must not expose student/teacher PII or secrets; no production experiments without Administrator authorisation.

## Activation

The programme remains **proposed** until the Academy Administrator explicitly activates it after the ORP freeze/successor transition and sets priority, scope, owner and acceptance criteria. Until then this record is planning context only.
