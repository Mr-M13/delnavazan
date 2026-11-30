# Legacy surface inventory — 2026-11-30

Read-only inventory of the screens and controls that still expose the pre-canonical
("legacy phase 1") model next to the canonical enrolment surfaces. The complaint this
answers: legacy pages and controls "pop up every now and again" and cause confusion
about which screen owns a class.

This document records what existed, what proves each retirement, and the order the
surfaces were retired in. It is the audit trail for the removals, not a plan any more.

## 1. Legacy CRUD screens still registered

`platform/src/Admin/Controller/Menu.php` (`menu()`) registers these eight pages. Five of
them are hidden from the Persian admin navigation (`theme/inc/operations.php`) and only
reachable by their slug, where `RetiredScreen` prints the workspace that owns the domain;
the remaining three are still visible destinations:

| Screen | Slug | In nav | Domain the newer surface owns |
| --- | --- | --- | --- |
| Students | `dzn-student` | yes | People directory (`dzn-people`), Students workspace |
| Enrolments | `dzn-enrolment` | hidden | Enrolment desk (`dzn-enrolment-desk`), Enrolment workspace |
| Teachers | `dzn-teachers-menu` | yes | Teachers workspace |
| Courses | `dzn-course` | hidden | Catalogue workspace (`dzn-catalogue-workspace`) |
| Instruments | `dzn-instrument` | hidden | Catalogue workspace |
| Terms | `dzn-term` | hidden | Enrolment workspace (canonical terms) |
| Classes | `dzn-lesson` | yes | Enrolment workspace (canonical lesson + schedule authority) |
| Exceptions | `dzn-exception` | hidden | Admin Overview attention list |

Evidence: `theme/inc/operations.php` (`dzn_theme_operations_groups()`); the same
slugs are mapped to shells in `platform/src/Admin/Controller/AdminShellController.php`
lines 95-103. The hidden five are declared in
`platform/src/Admin/Controller/RetiredScreen.php` (`OWNERS`), which keeps every slug
registered and routed.

## 2. `dzn-lesson` is not a pure legacy screen

`platform/src/Admin/Controller/ScreenController.php` handles both models on that one
page: legacy `create_lesson` (via `LessonService`) and the canonical operations
`create_canonical_lesson`, `schedule_canonical_lesson`, `revise`/`release`,
`complete_canonical_lesson`, and `record`/`correct`/`reconcile`/`dispute` canonical
delivery. Its URL is also the documented fallback for historical classes
(`EnrolmentWorkspaceView::classActions()`), so it cannot be retired as a unit. It had to
be split first: canonical operations move out, the legacy read-only record stays, then
the page is folded into the Enrolment workspace.

The split is live in `683ecc92` (#903). The detail page now renders one **Class
operations** block — whether the class is governed by a canonical Term schedule or is a
historical record — plus a button that opens the class in the Enrolment workspace, which
already owns reschedule, teacher change, cancellation, completion, delivery and
attendance. Every POST handler and its capability check stays on the page, because the
handlers, not the markup, are the security boundary.

## 3. Duplicate class controls inside the case page

`platform/src/Admin/View/EnrolmentWorkspaceView.php::classActions()` branches on
`record_model`:

- canonical (`canonical_term_lesson_v1`): reschedule, teacher change, cancel, complete,
  delivery.
- otherwise: `legacyRescheduleForm()` plus a note pointing at
  `admin.php?page=dzn-lesson&id=N` for completion, cancellation and attendance.

Both branches post the same `class_reschedule` operation
(`platform/src/Admin/Controller/EnrolmentWorkspaceController.php`), so one button label
means two different authorities depending on the record: a canonical schedule revision
with an expected schedule version, or a legacy schedule write with no version. The
operator sees the same words and cannot tell which authority will refuse or accept.

## 4. The data model still needs its legacy rows

`legacy_phase1` is referenced 66 times under `platform/src`. Historical lessons, terms
and enrolments exist in that shape, so no code path may be deleted until the rows are
either migrated or frozen and the read-only history surface exists.

## 5. Retirement order (each step its own PR)

1. **Freeze legacy creation.** Remove the "add" affordances and the `create_lesson`
   handler so no new `legacy_phase1` rows can be created; keep read and edit of existing
   rows. Prerequisite: prove no import or workflow still calls `LessonService::create`.
2. **Split `dzn-lesson`.** Move the canonical lesson and schedule operations into the
   Enrolment workspace, leave the page as a read-only historical record.
3. **Remove the superseded nav entries** from `theme/inc/operations.php`, keeping every
   slug registered and pointing it at the owning workspace, so saved links and bookmarks
   never 404.
4. **Delete the dead controllers and views** only after step 3 has been live for a
   release with no route hit in the audit log.

## 6. Acceptance evidence required before each step

- A contract or unit test that fails if the removed control returns.
- A grep-proven zero for the removed symbol across `platform/`, `theme/`, `deployment/`
  and `platform/tests/`.
- No PR gate contract or workflow command that names the removed file.

## 7. Status

| Step | State | Evidence |
| --- | --- | --- |
| 3. Hide superseded nav entries | **Done** | #900 `ea007707`: `RetiredScreen` keeps every slug registered and routed, prints the owning workspace, and the theme portal lists `dzn-enrolment-desk`, `dzn-enrolment-workspace` and `dzn-catalogue-workspace` instead of the five superseded screens. `enrolment-workspace-contract.php` fails if a retirement or its owner workspace disappears. |
| 1. Freeze legacy class creation | **Done** | #901 `717db871`: the Classes screen renders only the canonical standard/replacement form, the `create_lesson` dispatch arm and `lessonFields()` are gone, and `phase-1e-contract.php` plus `lesson-term-workflow-repair-contract.php` both fail if the legacy writer returns. `LessonService::create` stays for post-intro, historical import and standard-class creation. |
| 2. Make `dzn-lesson` a read-only record | **Done** | #903 `683ecc92`: the detail page renders the Class operations block and the Enrolment workspace signpost instead of the completion, delivery and schedule forms; `lessonSchedules()` gained `$readOnly`. The permission proofs were re-homed, not dropped: `canonical-lesson-admin-permission-unit.php` renders the page under four capability sets and asserts the read seam, the signpost and the absence of every write control (`Class completion`, `Canonical Lesson schedule`, `Revise canonical schedule`, `Delivery & attendance`, `Record outcome`) with zero schedule reads, while its handler-authorization cases still prove an unauthorised operator fails before any write. `canonical-lesson-admin-class-resolution-unit.php` and `lesson-operator-workflow-contract.php` fail if the old competing forms or their dispatch chain return. |
| 4. Delete dead controllers | **Evidence window open** | Step 2 went live in `683ecc92`; this step still needs a release with no route hit in the audit log, a contract that fails if a removed control returns, and a grep-proven zero. The first candidates are the three now-unrendered methods `canonicalLessonCompletionForm()`, `canonicalLessonDeliverySection()` and `canonicalLessonSchedule()`; the dispatch arms stay, because the handlers are the security boundary. |

`dzn-student` is out of scope: it is the canonical Directory screen and the only visible
destination the student contracts accept. `dzn-lesson` is not retired either: it still
routes the canonical lesson, schedule and delivery handlers and is the historical fallback
URL for a class, so it stays as the read-only record with a signpost.
