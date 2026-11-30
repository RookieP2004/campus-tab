# Parent-teacher meetings

Licensable module `ptm` (v1.5). It works only when the licence includes it and the Chief switches it on; otherwise `403 module_disabled` and the menu item is hidden.

## 1. What it does (plain words, no code)

- **The Principal or the Clerk creates a meeting:** title, date, the hours (for example 09:00–12:00) and the classes it is for. The teachers of those classes are told.
- **Teachers publish their own slots** inside the meeting's hours: a start, an end and a slot length (5–60 minutes). Overlapping their own slots is refused; a slot nobody booked can be removed. The parents of the children they teach there are told once that booking is open.
- **Parents book** one slot per teacher per meeting for each child, with any teacher who teaches that child (Class Mentor or subject teacher). They see which slots are free and which are taken, never by whom.
- **Two bookings can never take the same slot.** The booking runs in a database transaction, and two unique indexes over the live bookings (one slot, one child per teacher per meeting) refuse a second one even when two parents press at the same instant. The loser gets "Someone has just booked this slot".
- **Change or cancel until the cut-off** (`policies.ptm.change_cutoff_hours`, default 24 hours before the slot). After that the booking is fixed and the parent is asked to call the school. A cancelled or moved booking stays on record, inactive, and its slot is free again.
- **Reminders:** an hourly job reminds each parent once, `remind_before_hours` before their slot, and each teacher once per meeting.
- **Attendance:** on the day, the teacher marks each booking as came or did not come.
- **Summary for the Principal:** per teacher (slots, booked, came, did not come) and per section (children, families booked, families who came). A Vice Principal sees their wing's sections.
- Notifications name nobody: "A parent-teacher meeting needs your time slots", "…slots are open for booking", "A … booking has changed", "Reminder: …".
- A meeting nobody has booked can be deleted (to the recycle bin).

## 2. Who uses it and from which screens

| Who | Screen | File |
| --- | --- | --- |
| Everyone concerned | `/ptm`: meetings | [`features/ptm/PtmPages.tsx`](../../../frontend/src/features/ptm/PtmPages.tsx) `PtmListPage` |
| Principal, Clerk | `/ptm`: New meeting | `CreateDialog` |
| Teachers | `/ptm/:id`: my slots, bookings, came or not | `PtmMeetingPage` → `TeacherSlots` |
| Parents | `/ptm/:id`: each child's teachers, free times, change, cancel | `PtmMeetingPage` → `ParentBooking` |
| Principal (Vice Principal for the wing) | `/ptm/:id/summary` | `PtmSummaryPage` |

## 3. Requests it handles

All under `/api/v1`, behind `school` and `module:ptm`.

| Method and path | Input | Output | Permission | Errors |
| --- | --- | --- | --- | --- |
| `GET /ptm/meetings` | — | meetings that concern you, with your role | any PTM ability | — |
| `GET /ptm/classes` | — | this year's classes | `ptm.manage` | — |
| `POST /ptm/meetings` | `title, date, starts, ends, class_ids[]` | the meeting | `ptm.manage` (policy) | 422 `ptm_date_past`, `ptm_hours_invalid`, `ptm_classes_invalid` |
| `GET /ptm/meetings/{id}` | — | `mine` (teacher), `children` (parent), `can`, `cutoff_hours` | any PTM ability; 404 if it does not concern you | 404 |
| `DELETE /ptm/meetings/{id}` | — | `deleted` | `ptm.manage` | 409 `ptm_has_bookings` |
| `POST /ptm/meetings/{id}/slots` | `starts, ends, minutes` | the new slots | `ptm.slots` (own, and you teach in it) | 403 `ptm_not_your_meeting`; 422 `ptm_slots_outside`, `ptm_slots_overlap`, `ptm_slot_length`, `ptm_date_past` |
| `DELETE /ptm/slots/{id}` | — | `deleted` | own slot | 409 `ptm_slot_booked` |
| `POST /ptm/bookings` | `slot_id, student_id` | the booking | `ptm.book` (own child) | 404; 409 `ptm_slot_taken`, `ptm_already_booked`; 422 `ptm_child_not_invited`, `ptm_not_childs_teacher`, `ptm_slot_past` |
| `POST /ptm/bookings/{id}/move` | `slot_id` | the new booking | own child | 422 `ptm_past_cutoff`, `ptm_move_same_teacher`; 409 as above |
| `POST /ptm/bookings/{id}/cancel` | — | the booking, inactive | own child | 422 `ptm_past_cutoff` |
| `POST /ptm/bookings/{id}/attendance` | `attended` | the booking | the slot's teacher | 404; 422 `ptm_not_yet` |
| `GET /ptm/meetings/{id}/summary` | — | per teacher, per section | `ptm.summary` (policy) | 403 |

## 4. Code map

| File | What it does |
| --- | --- |
| [`Ptm/routes.php`](../../../backend/app/Modules/Ptm/routes.php) | Routes |
| [`PtmServiceProvider.php`](../../../backend/app/Modules/Ptm/PtmServiceProvider.php) | Registers the policy |
| [`Models/PtmMeeting.php`](../../../backend/app/Modules/Ptm/Models/PtmMeeting.php), [`PtmSlot.php`](../../../backend/app/Modules/Ptm/Models/PtmSlot.php), [`PtmBooking.php`](../../../backend/app/Modules/Ptm/Models/PtmBooking.php) | The records |
| [`Domain/PtmPeople.php`](../../../backend/app/Modules/Ptm/Domain/PtmPeople.php) | A meeting's sections, teachers, children and parents |
| [`Domain/Ptm.php`](../../../backend/app/Modules/Ptm/Domain/Ptm.php) | Meetings, slots, bookings (transaction + unique indexes), cut-off, reminders, attendance, summary |
| [`Policies/PtmPolicy.php`](../../../backend/app/Modules/Ptm/Policies/PtmPolicy.php) | Manage and summary |
| [`Http/Controllers/PtmController.php`](../../../backend/app/Modules/Ptm/Http/Controllers/PtmController.php) | Requests and the role-shaped views |
| [`Console/SendPtmRemindersCommand.php`](../../../backend/app/Modules/Ptm/Console/SendPtmRemindersCommand.php) | `php artisan ptm:remind`, hourly in `routes/console.php` |
| [`frontend/src/features/ptm/`](../../../frontend/src/features/ptm/) | `api.ts`, `PtmPages.tsx`, `ptm.test.tsx` |

## 5. How the code works, step by step

```mermaid
flowchart LR
  A["Principal / Clerk<br/>creates meeting"] -->|teachers told| B["Teacher publishes slots"]
  B -->|parents told once| C["Parent books slot"]
  C --> D{"transaction:<br/>slot free? child free<br/>with this teacher?"}
  D -->|no| E["409"]
  D -->|yes| F["Booking (active)<br/>unique indexes"]
  F -->|before cut-off| G["Move / cancel"]
  F --> H["ptm:remind<br/>parent + teacher"]
  F --> I["Teacher: came / not"]
  I --> J["Summary"]
```

`Ptm::book` checks in a transaction that the slot has no live booking and the child has none with that teacher; a concurrent request that passes the same checks then fails on the unique index, and `guarded()` turns the duplicate-key error into `409 ptm_slot_taken`. `move` deactivates the old booking and creates the new one in the same transaction.

## 6. Data it reads and writes

| Collection | Fields | Indexes |
| --- | --- | --- |
| `ptm_meetings` | `title, date, starts, ends, class_ids, class_names, created_by, told_parent_ids, reminded_teacher_ids, deleted_at` | `tenant_id, date` |
| `ptm_slots` | `meeting_id, teacher_id, teacher_name, teacher_user_id, date, starts, ends, starts_at` | `tenant_id, meeting_id, teacher_id, starts`; `tenant_id, teacher_id, date` |
| `ptm_bookings` | `meeting_id, slot_id, teacher_id, student_id, student_name, section_label, booked_by_id, booked_by_name, starts_at, active, ended, attendance, reminded` | **unique** live `tenant_id, slot_id`; **unique** live `tenant_id, meeting_id, teacher_id, student_id`; `tenant_id, meeting_id, active`; `tenant_id, booked_by_id, active`; `tenant_id, active, reminded, starts_at` |

"Live" = `partialFilterExpression: { active: true }`.

## 7. Links to other modules

Reads academic structure and people (sections, classes, assignments, enrolments, guardians). Notifications `ptm.open`, `ptm.booking`, `ptm.reminder` through Communication. Audit and recycle bin (`ptm_meeting`).

## 8. Settings that change its behaviour

`policies.ptm.change_cutoff_hours` (default 24) and `policies.ptm.remind_before_hours` (default 24), Principal-editable. `modules.ptm`.

## 9. Permissions and the rules behind them

**Electives (decision 0021):** a child's teachers are the Class Mentor, the teachers of compulsory subjects and of only the electives the child takes (`PtmPeople::childTeachers`): the parent's screen lists only them and a booking with anyone else is refused (`ptm_not_childs_teacher`). When an elective's teacher publishes slots, only the parents of its takers are told (`PtmPeople::studentsOf`).

| Ability | Scopes | Default holders |
| --- | --- | --- |
| `ptm.manage` | school | Chief, Principal, Clerk |
| `ptm.slots` | own | Class and subject teachers, Vice Principal |
| `ptm.book` | child | Parents |
| `ptm.summary` | school, wing | Chief, Principal (school); Vice Principal (wing) |

A parent books only for their own children and only with a teacher of that child; a teacher touches only their own slots and bookings; anyone else gets 404.

## 10. How to change it

- **Allow two bookings per teacher (siblings in one slot):** drop the second unique index and `assertFree`'s child check.
- **Book on behalf of a parent at the office:** add an office path in `Ptm::book` that skips the own-child check, with its own ability.
- Tests: `docker compose exec api php vendor/bin/pest tests/Feature/Ptm`; `docker compose exec web npx -w @campus-tab/frontend vitest run src/features/ptm`.

## 11. Tests that cover it

- [`tests/Feature/Ptm/PtmTest.php`](../../../backend/tests/Feature/Ptm/PtmTest.php): slots and the notices to teachers then parents; two parents and one slot (also straight at the database); the parent's and teacher's views; one booking per teacher per child; move, cancel and the cut-off; reminders once; attendance on the day; the summary; deleting with bookings; module switched off.
- [`frontend/src/features/ptm/ptm.test.tsx`](../../../frontend/src/features/ptm/ptm.test.tsx): a parent books a free slot (taken ones are not offered); a teacher sees who booked.

## 12. Decisions and limits

- [Decision 0018](../decisions/0018-scheduling-modules.md).
- A teacher of several sections in the meeting has one set of slots for all of them.
- Reminders go at most hourly (the scheduler's rhythm).
- Each publish of slots writes the meeting first, so two at once are serialised and the overlap check sees the other's slots; "slots are open" is sent to a parent only if a conditional update adds them to `told_parent_ids`. Removing a slot and booking it lock the same meeting document, and booking re-reads the slot (`409 ptm_slot_gone`).

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-28 | v1.5 scheduling | Module built | Owner's session 6, part 3 |
| 2026-11-28 | v1.5 scheduling | Review fixes: slot publishing serialised per meeting; parents told once by a conditional update | Code review |
| 2026-11-28 | v1.5 scheduling | Second review: slot removal and booking serialised on the meeting; booking re-reads the slot | Code review |
