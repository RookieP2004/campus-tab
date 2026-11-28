# School calendar and events

Licensable module `events` (v1.5). It works only when the licence includes it and the Chief switches it on; otherwise `403 module_disabled` and the menu item is hidden.

## 1. What it does (plain words, no code)

- **One school calendar** (`/events`) shows, for a month:
  - the approved holidays from the holiday calendar (Phase 4), to everyone;
  - the exam dates (Phase 6), to the people whose sections sit that exam, and to the office;
  - school events meant for this person.
- **Events have an audience:** the whole school, one or more wings, classes, sections, or roles (for example class and subject teachers, or parents). A person "belongs" to their children's sections (parent), their own section (student), the sections they teach or are class teacher of (staff), those sections' classes and wings, and a Vice Principal's wings. So an event for Class 7 reaches Class 7 parents and students and the teachers of Class 7, and nobody else. The office (`events.view` at school scope) sees every event.
- **The Clerk adds events** (also the Principal and the Chief). An event that does not close the school is published at once and its audience is told.
- **An event that closes the school waits for the Principal.** Only a whole-school event can close the school. Approving writes an approved holiday for its dates into the holiday calendar, so the registers close that day like any holiday; turning it down needs a note. Changing an event that closes the school sends it back to the Principal. It shows in the approvals inbox.
- **.ics download:** "Add to my calendar" on each event, and "Download this month" for the whole list. The file opens in a phone or desktop calendar.
- **Notifications** say only "There is a new event on the school calendar" (or that one waits for approval): no title, date or audience.
- Deleting an event puts it in the recycle bin and removes the holiday it wrote.

## 2. Who uses it and from which screens

| Who | Screen | File |
| --- | --- | --- |
| Everyone with `events.view` | `/events`: the month, downloads | [`features/events/EventsPage.tsx`](../../../frontend/src/features/events/EventsPage.tsx) |
| Clerk, Principal, Chief | `/events`: Add event, Edit, Delete | same, `EventDialog` |
| Principal, Chief | `/events` Approve or Turn down; `/approvals` → Events | same; [`EventApprovalPanel.tsx`](../../../frontend/src/features/events/EventApprovalPanel.tsx) |

## 3. Requests it handles

All under `/api/v1`, behind `school` and `module:events`.

| Method and path | Input | Output | Permission | Errors |
| --- | --- | --- | --- | --- |
| `GET /events` | `from`, `to` | holidays, exams and events for you; `can` | `events.view`, `events.manage`, `events.approve` | 422 `range_invalid` |
| `GET /events/calendar.ics` | `from`, `to` (up to a year) | `text/calendar` file | same | 422 |
| `GET /events/options` | — | wings, classes, sections, roles | `events.manage` | — |
| `GET /events/{id}` | — | one event with `can` | same as list; policy: office, or published and meant for you | 404 |
| `GET /events/{id}/ics` | — | one event as `text/calendar` | same | 404 |
| `POST /events` | `title, date, end_date?, starts?, ends?, place?, description?, audience{type, values[]}, closes_school?` | the event (published, or pending if it closes the school) | `events.manage` | 422 `audience_invalid`, `closing_needs_whole_school`, `event_dates_invalid`, `event_times_invalid` |
| `PATCH /events/{id}` | same fields | the event | `events.manage` | as above |
| `DELETE /events/{id}` | — | `deleted` | `events.manage` | — |
| `POST /events/{id}/approve` · `/reject` | `note` (needed to reject) | the event | `events.approve` | 409 `event_not_pending`, 422 `note_required` |

## 4. Code map

| File | What it does |
| --- | --- |
| [`Events/routes.php`](../../../backend/app/Modules/Events/routes.php) | Routes |
| [`EventsServiceProvider.php`](../../../backend/app/Modules/Events/EventsServiceProvider.php) | Registers the policy |
| [`Models/SchoolEvent.php`](../../../backend/app/Modules/Events/Models/SchoolEvent.php) | An event with its audience; recyclable |
| [`Domain/EventAudience.php`](../../../backend/app/Modules/Events/Domain/EventAudience.php) | Who an event reaches, and the people to tell |
| [`Domain/Events.php`](../../../backend/app/Modules/Events/Domain/Events.php) | Create, change, decide, delete; the holiday a closing event writes |
| [`Domain/SchoolCalendar.php`](../../../backend/app/Modules/Events/Domain/SchoolCalendar.php) | Holidays, exams and events in one list |
| [`Domain/Ics.php`](../../../backend/app/Modules/Events/Domain/Ics.php) | The iCalendar file (CRLF, folding, UTC times, all-day dates) |
| [`Domain/EventApprovals.php`](../../../backend/app/Modules/Events/Domain/EventApprovals.php) | Waiting events in the approvals inbox |
| [`Policies/EventPolicy.php`](../../../backend/app/Modules/Events/Policies/EventPolicy.php) | View, manage, approve |
| [`Http/Controllers/EventController.php`](../../../backend/app/Modules/Events/Http/Controllers/EventController.php) | Requests |
| [`frontend/src/features/events/`](../../../frontend/src/features/events/) | `api.ts`, `audience.ts`, the page, the approval panel, `events.test.tsx` |

## 5. How the code works, step by step

```mermaid
flowchart LR
  A["Clerk adds event"] --> B{"Closes the school?"}
  B -->|no| C["Published<br/>audience told"]
  B -->|yes, whole school| D["Pending<br/>Principal told"]
  D -->|approve| E["Holiday written<br/>registers close<br/>published, audience told"]
  D -->|turn down, note| F["Not approved"]
  C --> G["GET /events: EventAudience.reaches"]
  E --> G
  G --> H[".ics download"]
```

`EventAudience::reaches` compares the event's audience values with the person's facts (roles, sections, classes, wings). `EventAudience::users` works the other way, for notifications: students and guardians of the matching sections, their class and subject teachers, and the Vice Principals of their wings. `Ics::build` writes timed events in UTC from India time and all-day events as DATE values with the end the day after.

## 6. Data it reads and writes

| Collection | Fields | Indexes |
| --- | --- | --- |
| `school_events` | `title, description, date, end_date, starts, ends, place, audience{type, values}, closes_school, status, holiday_id, created_by, decided_by, decision_note, deleted_at` | `tenant_id, status, date, end_date`; `tenant_id, closes_school, status, date` |

Writes `calendar_events` (the holiday of an approved closing event). Reads `assessments`, `papers`, `sections`, `classes`, `enrolments`, `students`, `guardians`, `staff`, `teaching_assignments`, `users`.

## 7. Links to other modules

- **Attendance:** an approved closing event is an approved holiday in `calendar_events`, so `CalendarEvent::holidayOn` closes the register and the cover list skips the day.
- **Assessment:** exam dates come from `assessments` (kind exam) and their papers' sections, while the assessment module is on.
- **Approvals:** `EventApprovals` (kind `events`, flag `closes_school`).
- **Communication:** `events.new`, `events.waiting` (generic texts).

## 8. Settings that change its behaviour

`modules.events`. No other settings.

## 9. Permissions and the rules behind them

| Ability | Scopes | Default holders |
| --- | --- | --- |
| `events.view` | school, own | Chief, Principal, Vice Principal, Clerk (school); teachers, staff, parents, students (own: the events meant for them) |
| `events.manage` | school | Chief, Principal, Clerk |
| `events.approve` | school | Chief, Principal |

An event not meant for you answers 404, for its details and its `.ics` alike.

## 10. How to change it

- **A new kind of audience** (for example a house): add it to `SchoolEvent::AUDIENCES`, `EventAudience::reaches` and `users`, `Events::clean`, the options endpoint and the dialog.
- **Show other Phase 4 entries:** `SchoolCalendar::items`.
- Tests: `docker compose exec api php vendor/bin/pest tests/Feature/Events`; `docker compose exec web npx -w @campus-tab/frontend vitest run src/features/events`.

## 11. Tests that cover it

- [`tests/Feature/Events/EventsTest.php`](../../../backend/tests/Feature/Events/EventsTest.php): Class 7 only to Class 7 families and staff, with generic notifications and a 404 for others' `.ics`; section, wing and role audiences; a closing event through the Principal, the inbox, the holiday it writes and removes; holidays and exams on one calendar; the `.ics` file (CRLF, folding, UTC times, all-day ends); module switched off.
- [`frontend/src/features/events/events.test.tsx`](../../../frontend/src/features/events/events.test.tsx): a family's month and the download; the Clerk's dialog sends the audience.

## 12. Decisions and limits

- [Decision 0018](../decisions/0018-scheduling-modules.md).
- Only whole-school events can close the school, because the register's holiday check is school-wide.
- An approval re-reads the event inside the transaction, so two approvals at once write one holiday.
- A closing event restored from the recycle bin goes back to pending (its holiday was removed on delete).
- The `.ics` is a download, not a live subscription link: a subscription would need a long-lived secret URL, which the sign-in rules do not allow.

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-28 | v1.5 scheduling | Module built: one calendar, audiences, approval of closing events, `.ics` | Owner's session 6, part 2 |
| 2026-11-28 | v1.5 scheduling | Review fixes: a closing event is decided on a fresh copy inside the transaction (one holiday) | Code review |
| 2026-11-28 | v1.5 scheduling | Second review: a restored closing event goes back to the Principal; anyone with events.approve is told | Code review |
