# Legacy surface inventory — 2026-11-30

Read-only inventory of the screens and controls that still expose the pre-canonical
("legacy phase 1") model next to the canonical enrolment surfaces. The complaint this
answers: legacy pages and controls "pop up every now and again" and cause confusion
about which screen owns a class.

Nothing in this document was removed. It records what exists, what proves it, and the
order in which it can be retired safely.

## 1. Legacy CRUD screens still registered

`platform/src/Admin/Controller/Menu.php` (`menu()`) registers these eight pages, and
`theme/inc/operations.php` lists all eight in the Persian admin navigation, so they are
one click away from every operator:

| Screen | Slug | Domain the newer surface owns |
| --- | --- | --- |
| Students | `dzn-student` | People directory (`dzn-people`), Students workspace |
| Enrolments | `dzn-enrolment` | Enrolment desk (`dzn-enrolment-desk`), Enrolment workspace |
| Teachers | `dzn-teachers-menu` | Teachers workspace |
| Courses | `dzn-course` | Catalogue workspace (`dzn-catalogue-workspace`) |
| Instruments | `dzn-instrument` | Catalogue workspace |
| Terms | `dzn-term` | Enrolment workspace (canonical terms) |
| Classes | `dzn-lesson` | Enrolment workspace (canonical lesson + schedule authority) |
| Exceptions | `dzn-exception` | Admin Overview attention list |

Evidence: `theme/inc/operations.php` lines 42, 43, 50, 51, 57, 58, 59, 60; the same
slugs are mapped to shells in `platform/src/Admin/Controller/AdminShellController.php`
lines 95-103.

## 2. `dzn-lesson` is not a pure legacy screen

`platform/src/Admin/Controller/ScreenController.php` handles both models on that one
page: legacy `create_lesson` (via `LessonService`) and the canonical operations
`create_canonical_lesson`, `schedule_canonical_lesson`, `revise`/`release`,
`complete_canonical_lesson`, and `record`/`correct`/`reconcile`/`dispute` canonical
delivery. Its URL is also the documented fallback for historical classes
(`EnrolmentWorkspaceView::classActions()`), so it cannot be retired as a unit. It has to
be split first: canonical operations move out, the legacy read-only record stays, then
the page is folded into the Enrolment workspace.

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
3. **Remove the eight nav entries** from `theme/inc/operations.php`, keeping every slug
   registered and redirecting it to the owning workspace, so saved links and bookmarks
   never 404.
4. **Delete the dead controllers and views** only after step 3 has been live for a
   release with no route hit in the audit log.

## 6. Acceptance evidence required before each step

- A contract or unit test that fails if the removed control returns.
- A grep-proven zero for the removed symbol across `platform/`, `theme/`, `deployment/`
  and `platform/tests/`.
- No PR gate contract or workflow command that names the removed file.
