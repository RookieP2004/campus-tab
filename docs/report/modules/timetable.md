# Timetable and substitution

Licensable module `timetable` (v1.5). It works only when the licence includes it and the Chief switches it on in **School settings → Modules**; otherwise every request answers `403 module_disabled` and the menu item is hidden.

## 1. What it does (plain words, no code)

- **Bell schedule.** The school config keeps the school days, the periods with their start and end times for each wing (a wing without its own bells uses the "default" ones), and two load limits: the most periods a teacher may have in a day and in a week. The Principal and the Chief edit them on **Timetable → Bell schedule**.
- **A timetable per section.** For every period of every school day: a subject, the teacher (from the section's teaching assignments) and, if wanted, a room.
  - The Clerk, the Principal, or a Vice Principal for their wing builds a **draft**.
  - The Principal, or the wing's Vice Principal, **publishes** it with an **effective from** date (today or later).
  - Published versions are never changed or deleted. The one in force on a day is the latest that had started by then, so old versions stay as the record of what was taught. A draft can be deleted (to the recycle bin).
- **Clashes are refused** on every save and again at publish:
  - a teacher in two places at once,
  - a room booked twice at once,
  - a teacher over the daily or weekly load limit.
  "At once" goes by the clock: two wings with different bells are compared by their times, not their period numbers.
- **Period-mode attendance uses the timetable.** When the school takes attendance by period and the section has a timetable in force, a subject teacher marks only the periods the timetable gives them, or the one they were arranged to cover. The Class Mentor, Vice Principal, Clerk and Principal keep their wider rights.
- **Substitution.** When a teacher's leave is approved, the needs-cover list (Phase 5) lists their actual periods. On **Timetable → Cover** the Clerk, the Principal or the wing's Vice Principal chooses a substitute for each period:
  - only teachers free in that period are offered (not teaching, not covering, not invigilating, not on leave that day);
  - same subject first, then the fewest arrangement periods this month, then by name.
  Nobody on leave can be assigned (the server refuses it, whatever the screen shows). The substitute gets a notification that names nobody, the period shows in their own timetable and in the section's week, and it counts in the **arrangement report**. Cancelling the leave frees the substitutes for the days not yet taken (and tells them).
- **Who sees what.** Teachers see their own week (lessons and arrangement periods); a Class Mentor also sees their section's week; students and parents see their section's week; the office sees every section in its reach.

## 2. Who uses it and from which screens

| Who | Screen | File |
| --- | --- | --- |
| Everyone with timetable rights | `/timetable`: sections, what is in force, drafts | [`TimetablePages.tsx`](../../../frontend/src/features/timetable/TimetablePages.tsx) `TimetableHomePage` |
| Students, parents, Class Mentor, office | `/timetable/sections/:id`: a section's week, versions for the office | `SectionWeekPage` |
| Teachers | `/timetable/me`: my week | `MyTimetablePage` |
| Clerk, Principal, Vice Principal | `/timetable/drafts/:id`: the draft editor | [`EditorPage.tsx`](../../../frontend/src/features/timetable/EditorPage.tsx) |
| Clerk, Principal, Vice Principal | `/timetable/cover`: needs cover and substitutes (also linked from an approved leave request) | [`CoverPages.tsx`](../../../frontend/src/features/timetable/CoverPages.tsx) `CoverPage` |
| Office, teachers (own line) | `/timetable/reports`: arrangement report | `ArrangementReportPage` |
| Principal, Chief | `/timetable/settings`: bell schedule and load limits | [`SettingsPage.tsx`](../../../frontend/src/features/timetable/SettingsPage.tsx) |

## 3. Requests it handles

All under `/api/v1`, behind `school` and `module:timetable`.

| Method and path | Input | Output | Permission | Errors |
| --- | --- | --- | --- | --- |
| `GET /timetable/settings` | — | days, bells by wing, limits | any timetable ability | — |
| `GET /timetable/sections` | — | sections in your reach, in force, upcoming, draft, `can` | any timetable ability | — |
| `GET /timetable/sections/{id}/week` | `date` | the week, per day: holiday, version, periods with substitute | `timetable.view` (policy: school, wing, class, subject, own student, child) | 404 outside your reach |
| `GET /timetable/me` | `date` | your lessons and arrangement periods, days on leave | `timetable.view` | 404 `staff_record_required` |
| `GET /timetables` | `section_id` | every version | `timetable.manage`, `timetable.publish` | 404 |
| `POST /timetables` | `section_id`, `effective_from?` | the new draft (copies what is in force) | `timetable.manage` | 409 `timetable_draft_exists` (with the draft's id) |
| `GET /timetables/{id}` | — | the version, bells, days, assignment options, `can`; `ETag: "r<revision>"` | manage or publish | 404 |
| `PUT /timetables/{id}` | `slots[]`, `effective_from?`; `If-Match` | the saved draft | `timetable.manage` | 428, 412, 409 `timetable_conflict`, 409 `timetable_not_draft`, 422 `timetable_clash` (with `clashes[]`), `teacher_overloaded`, `teacher_not_assigned`, `timetable_day_invalid`, `timetable_period_invalid`, `timetable_slot_twice`, `effective_from_past` |
| `POST /timetables/{id}/publish` | `effective_from?` | the published version | `timetable.publish` | as above, plus `effective_from_required`, `timetable_empty` |
| `DELETE /timetables/{id}` | — | `deleted` | `timetable.manage` | 409 `timetable_not_draft` |
| `GET /timetable/cover` | `from`, `to`, `leave_request_id?` | periods needing cover, with any arrangement | `timetable.arrange` | 422 `range_invalid` |
| `GET /timetable/cover/suggestions` | `leave_request_id`, `date`, `period`, `section_id` | ranked free teachers | `timetable.arrange` | 422 `leave_not_approved`, `cover_period_not_found` |
| `POST /arrangements` | the period, `substitute_id` | the arrangement | `timetable.arrange` | 422 `substitute_on_leave`, `substitute_busy`, `substitute_not_found`, `cover_date_past`; 409 `cover_already_arranged`; 403 outside your wing |
| `POST /arrangements/{id}/remove` | `reason` | the arrangement, inactive | `timetable.arrange` | 403 outside your wing |
| `GET /timetable/reports/arrangements` | `month`, `staff_id?` | rows per teacher, detail for one | `timetable.reports` | — |

Creates and workflow moves accept an `Idempotency-Key`.

## 4. Code map

| File | What it does |
| --- | --- |
| [`Timetable/routes.php`](../../../backend/app/Modules/Timetable/routes.php) | Routes, permissions, `module:timetable` |
| [`TimetableServiceProvider.php`](../../../backend/app/Modules/Timetable/TimetableServiceProvider.php) | Registers the policy |
| [`Models/Timetable.php`](../../../backend/app/Modules/Timetable/Models/Timetable.php) | A version of a section's timetable (draft or published), recyclable |
| [`Models/Arrangement.php`](../../../backend/app/Modules/Timetable/Models/Arrangement.php) | An arrangement period; removed ones stay inactive |
| [`Domain/TimetableSettings.php`](../../../backend/app/Modules/Timetable/Domain/TimetableSettings.php) | Reads `policies.timetable`; bells by wing; time overlap |
| [`Domain/Timetables.php`](../../../backend/app/Modules/Timetable/Domain/Timetables.php) | Drafts, publishing, version in force, clash and load checks |
| [`Domain/TeacherSchedule.php`](../../../backend/app/Modules/Timetable/Domain/TeacherSchedule.php) | A teacher's day; busy at a time; on leave on a date |
| [`Domain/Cover.php`](../../../backend/app/Modules/Timetable/Domain/Cover.php) | Needs-cover periods, ranked substitutes, assign, remove, release on cancelled leave |
| [`Domain/PeriodOwners.php`](../../../backend/app/Modules/Timetable/Domain/PeriodOwners.php) | Who teaches a period on a date (for period-mode attendance) |
| [`Domain/WeekView.php`](../../../backend/app/Modules/Timetable/Domain/WeekView.php) | A section's or a teacher's week |
| [`Domain/ArrangementReport.php`](../../../backend/app/Modules/Timetable/Domain/ArrangementReport.php) | The monthly report, scoped |
| [`Domain/SectionSubject.php`](../../../backend/app/Modules/Timetable/Domain/SectionSubject.php) | A section as an access subject (section, wing, students, their accounts) |
| [`Policies/TimetablePolicy.php`](../../../backend/app/Modules/Timetable/Policies/TimetablePolicy.php) | Manage, publish, view a draft, view a section |
| [`Http/Controllers/TimetableController.php`](../../../backend/app/Modules/Timetable/Http/Controllers/TimetableController.php) | Timetable requests |
| [`Http/Controllers/CoverController.php`](../../../backend/app/Modules/Timetable/Http/Controllers/CoverController.php) | Cover, arrangements, report |
| [`Licensing/Domain/Modules.php`](../../../backend/app/Modules/Licensing/Domain/Modules.php) | Licensed and switched on (used by the middleware, `/me`, and other modules) |
| [`frontend/src/features/timetable/`](../../../frontend/src/features/timetable/) | `api.ts`, `dates.ts`, `shared.tsx`, the pages above, `timetable.test.tsx` |

## 5. How the code works, step by step

```mermaid
flowchart LR
  A["Clerk: new draft<br/>(copies what is in force)"] --> B["Save draft<br/>If-Match, clash + load check"]
  B -->|clash| B
  B --> C["Principal / wing VP: publish<br/>effective from, check again"]
  C --> D["In force from that date<br/>old versions kept"]
  D --> E["Leave approved:<br/>cover = her periods"]
  E --> F["Cover screen: suggestions<br/>free, not on leave, same subject, fewest"]
  F --> G["Assign: arrangement<br/>substitute told"]
  G --> H["Substitute's timetable,<br/>section week, report,<br/>period attendance"]
```

1. **Clash check** (`Timetables::assertNoClash`): for each slot of the draft, the bell times of its period in its wing; every other section's published version in force on the effective date, and any that start later; a slot on the same day whose times overlap clashes if it has the same teacher or the same room (rooms compared without case). Then load: per teacher, the draft plus every other section in force on that date, per day and per week.
2. **Version in force** (`Timetables::inForce`): published, `effective_from <= date`, latest first, highest version for a tie.
3. **Cover** (`Cover::periodsFor`): the leave's approved working days, skipping holidays; each slot of a timetable in force on that day with this teacher on that weekday.
4. **Suggestions** (`Cover::suggestions`): teachers this year (a teaching assignment or a class) minus the absent one and anyone on approved leave that day, minus anyone `busyAt` that time (lessons, arrangements, invigilation when the exam module is on), sorted.
5. **Assign** (`Cover::assign`) runs in a transaction; a unique index over live arrangements (`tenant_id, section_id, date, period` where `active: true`) makes a second assignment fail even when two people click at once.
6. **Period attendance** (`AttendanceRegister::mayMark`): `PeriodOwners::staffIds` gives the substitute if one is arranged, else the timetabled teacher; null (Phase 4 rule) when the module is off or nothing is in force.

## 6. Data it reads and writes

| Collection | Fields | Indexes |
| --- | --- | --- |
| `timetables` | `year_id, section_id, section_label, wing, status, version, revision, effective_from, slots[], created_by, published_by, published_at, deleted_at` | `tenant_id, section_id, status, effective_from`; `tenant_id, year_id, status`; `tenant_id, slots.teacher_id, status` |
| `arrangements` | `date, month, day, period, starts, ends, section_id, section_label, wing, subject_id, subject_name, absent_teacher_id/_name, leave_request_id, substitute_id/_name, active, assigned_by, removed` | unique live `tenant_id, section_id, date, period`; `tenant_id, substitute_id, date`; `tenant_id, substitute_id, month`; `tenant_id, leave_request_id`; `tenant_id, date` |

Reads: `sections`, `subjects`, `teaching_assignments`, `staff`, `enrolments`, `students`, `leave_requests`, `calendar_events`, the school config. Migration: [`2026_12_04_000001_create_scheduling_collections.php`](../../../backend/database/migrations/2026_12_04_000001_create_scheduling_collections.php).

## 7. Links to other modules

- **Leave → Timetable:** `LeaveEffects::coverFor` lists periods (`kind: period`) when the module is on; `LeaveEffects::revertStaff` (cancelling approved leave) calls `Cover::releaseForLeave`.
- **Attendance → Timetable:** `AttendanceRegister` and `AttendancePolicy::viewRegister` ask `PeriodOwners`; the register answer carries `lesson` (subject, teacher, substitute, times).
- **Timetable → Exam schedule:** `TeacherSchedule::busyAt` counts invigilation duties when that module is on.
- **Communication:** notifications `timetable.published`, `timetable.arrangement`, `timetable.arrangement_removed` (generic texts only).
- **Audit and recycle bin:** every write is audited; drafts go to the recycle bin (type `timetable`).

## 8. Settings that change its behaviour

`policies.timetable` (Principal-editable): `days` (ISO weekdays), `bells` (`default` plus any wing: `period`, `starts`, `ends`), `max_periods_per_day` (default 6), `max_periods_per_week` (default 30). `policies.attendance.student_mode = period` makes attendance follow the timetable. `modules.timetable` switches the module on.

## 9. Permissions and the rules behind them

**Electives (decision 0021):** `PeriodOwners::lesson` also gives the lesson's `subject_id`, which decides a period register's roll (an elective period lists only its takers). Timetables themselves are section-level and hold no student names, so a teacher of an elective sees the section's week as before.

| Ability | Scopes | Default holders |
| --- | --- | --- |
| `timetable.view` | school, wing, class, subject, own, child | Chief, Principal, Clerk (school); VP (wing, own); Class Mentor (class, subject, own); subject teacher (subject, own); student (own); parent (child) |
| `timetable.manage` | school, wing | Chief, Principal, Clerk (school); VP (wing) |
| `timetable.publish` | school, wing | Chief, Principal (school); VP (wing) |
| `timetable.arrange` | school, wing | Chief, Principal, Clerk (school); VP (wing) |
| `timetable.reports` | school, wing, own | Chief, Principal, Clerk (school); VP (wing); teachers (own) |

The Clerk drafts but never publishes. Every check is on the server; a section outside your reach answers 404. A school made before this module needs `php artisan identity:sync-roles --with-new-permissions`.

## 10. How to change it

- **Another ranking rule for substitutes:** `Cover::suggestions` (the `usort`), then the two suggestion tests.
- **A new clash kind:** `Timetables::assertNoClash`; add a test beside "refuses a room booked twice".
- **Free periods with no subject:** `Timetables::cleanSlots` requires a subject; relax it there and in the editor's options.
- Tests: `docker compose exec api php vendor/bin/pest tests/Feature/Timetable tests/Feature/Attendance tests/Feature/Leave`; `docker compose exec web npx -w @campus-tab/frontend vitest run src/features/timetable`.

## 11. Tests that cover it

- [`tests/Feature/Timetable/TimetableTest.php`](../../../backend/tests/Feature/Timetable/TimetableTest.php): drafts and publishing with versions kept; teacher clash across wings by the clock; room clash; daily and weekly load; slot checks and If-Match; Vice Principal only in their wing; who sees a week; module switched off; cover periods and ranked suggestions; assigning (on leave, busy, wing, twice), the notification, the substitute's timetable, the report, release on cancelled leave; period-mode attendance for the timetabled teacher and the substitute.
- [`frontend/src/features/timetable/timetable.test.tsx`](../../../frontend/src/features/timetable/timetable.test.tsx): the menu item follows the module switch; the editor sends If-Match and lists refused clashes; the cover screen suggests and assigns.

## 12. Decisions and limits

- [Decision 0018](../decisions/0018-scheduling-modules.md): four licensable modules, versions kept, clashes by the clock, period attendance and substitutes.
- A slot's teacher must hold the teaching assignment for that subject in that section, so the subject scope (marks, period attendance) matches the timetable.
- The load check counts the versions in force on the draft's start date; a later version of another section is checked for clashes but not for load.
- Arrangements are never deleted; removing one keeps the record inactive with who and why.
- A version is in force only on dates of its own academic year (`Timetables::yearIdFor`); a new year starts with no timetable.
- The load is checked on the draft's start date and on every later date another section's version starts.
- Bells must end after they start, and a period number appears once per wing (`SchoolConfigService`).
- Freed substitutes are told only after the leave cancellation commits (`LeaveEffects::announceReleased`).
- With the module off, nothing from it counts as "teaching" for invigilation.
- Bells keep their period numbers; a config save that removes a period a timetable of this year uses is refused (`BellsInUse`, `422 bell_in_use`).
- Saving and publishing take the school's "timetable" lock, and giving a substitute takes the teacher's lock (`ScheduleLock`, collection `schedule_locks`), so concurrent requests see each other.
- A new draft copies the latest published version, also one starting later. One live draft per section is held by `draft_key` and its unique index.

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-28 | v1.5 scheduling | Module built: bell schedule, versioned timetables, clash and load checks, period-mode attendance, substitution and the arrangement report | Owner's session 6, part 1 |
| 2026-11-28 | v1.5 scheduling | Review fixes: versions are in force only in their own academic year; load checked on later start dates; cover falls back to assignments; freed substitutes told after the commit; nothing counts while the module is off; bells validated; substitutes can use the Excel upload | Code review |
| 2026-11-28 | v1.5 scheduling | Second review: bell numbers kept and in-use periods protected; any wing name; schedule locks; drafts start from the latest published version; teachers see sections they teach; clash check stops at the own next version; one live draft per section (draft_key) | Code review |
| 2026-11-29 | v1.7 | `PeriodOwners::uncovered` (no teacher in the slot, or the teacher on leave with no substitute) for the Class Mentor rule; the needs-cover list skips periods after a half day's | Decision 0020 |
| 2026-11-30 | v1.7 | A half-day staff leave needs cover only for the periods in the half the teacher is away (`TeacherSchedule::inHalf`, `halfOf`: first half periods 1 to `half_day_periods`) | Owner's decision after the review |
