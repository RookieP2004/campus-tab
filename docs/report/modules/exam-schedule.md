# Exam date sheet and invigilation

Licensable module `exam_schedule` (v1.5). It schedules the exams of the assessment module (Phase 6). It works only when the licence includes it and the Chief switches it on; otherwise `403 module_disabled` and the menu item is hidden.

## 1. What it does (plain words, no code)

- **Date sheet per class.** For each exam (an assessment of kind "exam") and each class, the Clerk (or the Principal, or the Chief) sets, for every subject, the date and the start and end time, and for every section the room. Papers must fall within the exam's dates.
- **Clashes are refused:**
  - a section with two papers at the same time (across every exam),
  - a room booked twice at the same time (rooms compared without case).
- **Publishing** a class's date sheet shows it to that class's students and parents (and its teachers) and tells the families, without details. Before that only the office sees it.
- **Invigilation duties.** On the date sheet the Clerk adds teachers to each paper's room. The server refuses:
  - a teacher on approved leave that day,
  - a teacher already teaching then (timetable in force), covering an arrangement period, or invigilating another room at that time,
  - more duties in one day than the school allows (`policies.exam_schedule.max_duties_per_day`, default 2).
  Suggestions list only free teachers, with the fewest duties in this exam first, and the screen shows each teacher's count, so duties are spread fairly.
- A paper with invigilators cannot be moved until they are removed. A removed duty stays on record, inactive.
- **Teachers see their duties** (`/exams/duties`); the teacher is told when their duties change (generic text).

## 2. Who uses it and from which screens

| Who | Screen | File |
| --- | --- | --- |
| Office, teachers, students, parents | `/exams`: exams and classes | [`features/exams/ExamPages.tsx`](../../../frontend/src/features/exams/ExamPages.tsx) `ExamListPage` |
| Everyone who may see it | `/exams/:id?class=`: the date sheet | `DateSheetPage` |
| Clerk, Principal, Chief | same: Edit dates and rooms, Publish, Invigilator | same, `AssignDialog`, `DutyCounts` |
| Teachers | `/exams/duties`: my duties | `MyDutiesPage` |

## 3. Requests it handles

All under `/api/v1`, behind `school` and `module:exam_schedule`.

| Method and path | Input | Output | Permission | Errors |
| --- | --- | --- | --- | --- |
| `GET /exams/datesheets` | — | exams and the classes you may see | `datesheet.view`, `datesheet.manage`, `invigilation.assign` | — |
| `GET /exams/{id}/datesheet` | `class_id` | rows (subject, date, time, papers with rooms and invigilators), `published`, `can` | same; policy `viewDateSheet`, drafts office only | 404 |
| `PUT /exams/{id}/datesheet` | `class_id`, `rows[{subject_id, date, starts, ends, rooms{section_id: room}}]` | the sheet | `datesheet.manage` | 422 `date_sheet_clash` (`kind`: section or room), `date_sheet_outside_exam`, `date_sheet_times_invalid`, `date_sheet_subject_unknown`; 409 `date_sheet_has_duties` |
| `POST /exams/{id}/datesheet/publish` | `class_id` | the sheet | `datesheet.manage` | 422 `date_sheet_incomplete` |
| `GET /exams/{id}/duties` | — | duties per teacher, `max_per_day` | `invigilation.assign` | — |
| `GET /exams/slots/{slot}/suggestions` | — | free teachers, fewest duties first | `invigilation.assign` | 404 |
| `POST /exams/duties` | `exam_slot_id, teacher_id` | the duty | `invigilation.assign` | 422 `invigilation_on_leave`, `invigilation_busy` (`reason`: teaching, arrangement, invigilating), `invigilation_too_many`, `invigilator_not_found`; 409 `invigilation_already` |
| `POST /exams/duties/{id}/remove` | — | the duty, inactive | `invigilation.assign` | — |
| `GET /exams/duties/me` | — | my live duties | `invigilation.view` | 404 `staff_record_required` |

## 4. Code map

| File | What it does |
| --- | --- |
| [`ExamSchedule/routes.php`](../../../backend/app/Modules/ExamSchedule/routes.php) | Routes |
| [`ExamScheduleServiceProvider.php`](../../../backend/app/Modules/ExamSchedule/ExamScheduleServiceProvider.php) | Registers the policy |
| [`Models/ExamSlot.php`](../../../backend/app/Modules/ExamSchedule/Models/ExamSlot.php) | A paper's date, time and room; published per class |
| [`Models/InvigilationDuty.php`](../../../backend/app/Modules/ExamSchedule/Models/InvigilationDuty.php) | A teacher watching a paper's room |
| [`Domain/DateSheets.php`](../../../backend/app/Modules/ExamSchedule/Domain/DateSheets.php) | The sheet, saving with clash checks, publishing |
| [`Domain/Invigilation.php`](../../../backend/app/Modules/ExamSchedule/Domain/Invigilation.php) | Suggestions, assign and remove with the leave, busy and daily-limit rules |
| [`Policies/ExamSchedulePolicy.php`](../../../backend/app/Modules/ExamSchedule/Policies/ExamSchedulePolicy.php) | Manage, assign, view a class's sheet |
| [`Http/Controllers/ExamScheduleController.php`](../../../backend/app/Modules/ExamSchedule/Http/Controllers/ExamScheduleController.php) | Requests |
| [`frontend/src/features/exams/`](../../../frontend/src/features/exams/) | `api.ts`, `ExamPages.tsx`, `exams.test.tsx` |

## 5. How the code works, step by step

```mermaid
flowchart LR
  A["Phase 6 exam<br/>papers per section"] --> B["Clerk: date, time,<br/>room per paper"]
  B --> C{"section or room<br/>at the same time?"}
  C -->|yes| D["422 date_sheet_clash"]
  C -->|no| E["exam_slots saved"]
  E --> F["Publish per class<br/>families told"]
  E --> G["Invigilator: suggestions<br/>(free, not on leave,<br/>fewest duties first)"]
  G --> H{"on leave? busy?<br/>over the day's limit?"}
  H -->|no| I["Duty, teacher told"]
```

`DateSheets::assertNoClash` compares each new paper with the others being saved and with every other exam slot on the same dates. `Invigilation::assign` uses `TeacherSchedule::onLeave` and `TeacherSchedule::busyAt` from the timetable module (lessons in force, arrangement periods, and, through `Invigilation::busyAt`, other duties), all in one transaction with a unique index over live duties per paper and teacher.

## 6. Data it reads and writes

| Collection | Fields | Indexes |
| --- | --- | --- |
| `exam_slots` | `assessment_id, assessment_name, paper_id, class_id, section_id, section_label, wing, subject_id, subject_name, date, starts, ends, room, published_at` | **unique** `tenant_id, paper_id`; `tenant_id, assessment_id, class_id`; `tenant_id, date, section_id`; `tenant_id, date, room` |
| `invigilation_duties` | `exam_slot_id, assessment_id, date, starts, ends, room, section_label, subject_name, teacher_id, teacher_name, active, assigned_by, removed_by` | **unique** live `tenant_id, exam_slot_id, teacher_id`; `tenant_id, teacher_id, date, active`; `tenant_id, assessment_id, active` |

Reads `assessments`, `papers`, `sections`, `classes`, `enrolments`, `students`, `guardians`, `staff`, `leave_requests`, `timetables`, `arrangements`.

## 7. Links to other modules

- **Assessment:** the exams and their papers.
- **Timetable:** "already teaching" uses the timetable in force; the timetable's substitute suggestions skip teachers invigilating then.
- **Leave:** approved leave blocks a duty.
- **Communication:** `exams.datesheet`, `exams.duty` (generic texts).

## 8. Settings that change its behaviour

`policies.exam_schedule.max_duties_per_day` (default 2, Principal-editable). `modules.exam_schedule`.

## 9. Permissions and the rules behind them

| Ability | Scopes | Default holders |
| --- | --- | --- |
| `datesheet.manage` | school | Chief, Principal, Clerk |
| `datesheet.view` | school, wing, class, subject, own, child | Chief, Principal, Clerk (school); Vice Principal (wing); class teacher (class); subject teacher (subject); student (own); parent (child) |
| `invigilation.assign` | school | Chief, Principal, Clerk |
| `invigilation.view` | school, own | office (school); teachers and Vice Principal (own) |

## 10. How to change it

- **Allow two papers in one hall (a shared exam hall):** the room rule is in `DateSheets::assertNoClash`; add a room capacity instead of refusing.
- **A different fairness rule:** the sort in `Invigilation::suggestions`.
- Tests: `docker compose exec api php vendor/bin/pest tests/Feature/ExamSchedule`; `docker compose exec web npx -w @campus-tab/frontend vitest run src/features/exams`.

## 11. Tests that cover it

- [`tests/Feature/ExamSchedule/ExamScheduleTest.php`](../../../backend/tests/Feature/ExamSchedule/ExamScheduleTest.php): build and publish Class 7's sheet (drafts hidden, families of other classes never see it, generic notice); section and room clashes; dates outside the exam; no duty on leave, busy or twice; fewest duties first; counts; the teacher's list; moving a paper with duties; teaching from the timetable; the daily limit; module switched off.
- [`frontend/src/features/exams/exams.test.tsx`](../../../frontend/src/features/exams/exams.test.tsx): assigning shows the server's refusal for a teacher on leave.

## 12. Decisions and limits

- [Decision 0018](../decisions/0018-scheduling-modules.md).
- One date and time per subject for the whole class (sections may sit in different rooms).
- Duties are per paper's room; a teacher can watch only one room at a time.
- Once a class's sheet is published it stays published: a paper added later is shown as not scheduled yet and is published when it is saved; families are told when a published sheet changes.

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-28 | v1.5 scheduling | Module built | Owner's session 6, part 4 |
| 2026-11-28 | v1.5 scheduling | Review fixes: a published sheet stays published, added papers are published with it, families told of changes | Code review |
| 2026-11-28 | v1.5 scheduling | Second review: duty assignment takes the teacher lock shared with cover | Code review |
