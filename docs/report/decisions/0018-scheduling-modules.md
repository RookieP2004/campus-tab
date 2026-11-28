# 0018 — Scheduling: four licensable modules, kept versions, clashes by the clock

Date: 2026-11-28 · v1.5 scheduling · Status: accepted (owner's session 6 rules)

**Context.** Session 6 adds timetable and substitution, the school calendar and events, parent-teacher meetings, and the exam date sheet with invigilation. The owner's rules: each is its own licensable module, works only when the licence includes it and the Chief switches it on, and follows the app's patterns (tenant scope, scoped permissions, Policies, audit, recycle bin, English and Hindi, light and dark, generic notifications, online only, no change to sign-in).

**Decision.**

1. **Four modules:** `timetable`, `events`, `ptm`, `exam_schedule`, in `config/licensing.php`. `Licensing\Domain\Modules` is the one place that answers "may this school use it now" (licensed and switched on). The `module:` middleware, `/me` (`modules`, `licensed_modules`) and other modules use it; a module reaches into another only through it (the leave cover list uses the timetable only when it is on; invigilation counts as busy only when exam scheduling is on). Menus hide an item whose module is off; hiding is never the protection.
2. **Timetables keep every published version.** A version is published with an "effective from" date (today or later) and never changed or deleted; the one in force on a day is the latest that had started. Only drafts are edited or deleted (to the recycle bin). The Clerk drafts; the Principal, or a Vice Principal for their wing, publishes.
3. **Clashes are checked by the clock,** not by period number, because wings may ring different bells. A slot's teacher must hold the teaching assignment for that subject in that section, so the subject scope that marks and period attendance use matches the timetable.
4. **Period-mode attendance follows the timetable in force:** a subject teacher marks only the periods it gives them, or the one they were arranged to cover. With no timetable in force, or the module off, the Phase 4 rule stands.
5. **Substitutes and invigilators are teachers** (a teaching assignment or a class this year), never office staff. **Nobody on approved leave** can be given a period or a duty: the server refuses it, whatever the screen shows.
6. **Records that count are kept, not deleted:** arrangement periods, PTM bookings and invigilation duties are switched off (`active: false`) with who and why, so reports stay true. Unique indexes over the live records (`partialFilterExpression: {active: true}`, starting with `tenant_id`) hold "one substitute per period", "one booking per slot", "one booking per child per teacher per meeting" and "one duty per paper per teacher" even when two requests arrive together.
7. **An event that closes the school** must be for the whole school and waits for the Principal; approving it writes an approved holiday, so registers close through the existing holiday rule.
8. **Notifications say only that something changed** (an arrangement period, a booking, a date sheet, a duty, an event), in the app as well as by push and email: no names, classes, times or titles.
9. **`.ics` is a download,** not a calendar subscription link, because a subscription needs a long-lived secret URL and sign-in rules allow no standing tokens.
10. **Side effects after the commit, decisions on fresh data.** Notifications that depend on a transaction (freed substitutes) are sent after it commits; workflow decisions (closing events) and slot publishing re-read or lock their record inside the transaction, so concurrent requests are serialised by MongoDB's write conflicts.
11. **Timetables are per academic year;** a version never carries into the next year.
12. **Locks for rules that span records:** a small `schedule_locks` document per school and key is written inside the transaction ("timetable", "teacher:<id>"), and PTM slot changes write their meeting, so check-then-write rules are serialised by MongoDB write conflicts.
13. **Config edits may not orphan timetable lessons:** modules check a config save through `tenancy.config_validators`; bells keep their period numbers.

**Consequences.**

- A school made before these modules needs its licence amended, the modules switched on, and `php artisan identity:sync-roles --with-new-permissions`.
- The demo school's half-yearly exam is in September, so its date sheet is in the past; the invigilation-on-leave demo uses a sick leave on a paper day.
- Tests: `tests/Feature/{Timetable,Events,Ptm,ExamSchedule}/`.
