# Attendance

> Status: **built in Phase 4**, back end and screens. Every request below works and is tested; the screens are listed in [frontend.md](../frontend.md#phase-4-attendance-screens).

## 1. What it does (plain words, no code)

**The student register.**

- **Everyone is present by default.** The teacher marks only the exceptions and saves the whole class in one go.
- **Codes:** P present, A absent, L late (counts as present), and in daily mode HD half-day. LV (on leave) and H (holiday) are not typed: H comes from the approved holiday calendar, and LV from approved student leave ([leave.md](leave.md)): a child on approved leave starts as LV, and approving leave changes a register already saved from P to LV (a teacher's own A, L or HD stays).
- **By period (the default for new schools) or daily**, as the school chooses in **School settings → Student attendance** (decision 0020). Daily mode: the Class Mentor marks one register a day (or anyone with wing or school scope over the section).
- **Who marks a period:** the timetabled subject teacher, or the arranged substitute; the section's **Class Mentor only for an uncovered period** (no teacher in the timetable, or that teacher on approved leave with no substitute); the **office** (Clerk, the wing's Vice Principal, Principal) always. With no timetable in force, subject teachers mark any period of a section they teach, and the mentor and the office any period.
- **Half days:** the calendar can mark a date as a half day (same Clerk-then-Principal approval as a holiday), with the number of periods held (the school's `half_day_periods`, 4 by default, unless the entry says). Later periods are not expected and can't be marked.
- **The figures in period mode:** a student's day is periods attended / periods held, as a %; the year is all periods attended / all periods held. Periods on approved leave and holidays are not held. The monthly register shows P (all periods), A (none) or the day's %. Daily mode keeps present = P + L + half of HD over marked days.

- **Online only.** There is no offline marking; a missed day is entered later from the paper register (below).

**Changing a day.**

- The teacher may change today's register freely **until the edit window closes**: the school's start time plus the edit window hours (08:00 + 4 hours by default). In period mode each period has its own window: that period's bell plus the same hours, for that period's own marker (late entry and upload work per period too).
- After that, only the **Clerk or the Principal** (anyone with `attendance.edit_after_window`) may change it, and they must give a reason.

**The paper-register late entry.** When the internet was down, the teacher keeps the paper register and enters the day later.

- It only fills a day that was **never marked**; it never overwrites a marked day.
- It needs a **reason** (at least 5 characters) and may carry a **photo** of the paper page. The photo is stored privately and shown only through a short-lived signed link.
- It is shown as a **late entry** on the register, in the daily summary and in the monthly register, and it is **audited** with the reason.
- The teacher may do this within **`late_entry_days`** of the date (7 by default). After that only the Clerk or the Principal may, with a reason.
- A day that was entered late cannot be changed again by the teacher; a later change goes to the office with a reason.

**Upload instead of ticking.** The teacher can download an Excel template of the class (roll number, admission number, name, status P), fill it from paper, and upload it as Excel or CSV. A dry run shows every row as ok or error; the commit saves the register through the same rules as the screen.

**Telling parents.** In daily mode, a student marked absent means one notification a day to their parents who have a login, never for a child on approved leave that day (even when marked A). In period mode, a missed period without approved leave tells the parents once per run of consecutive missed periods: absent from the first period on is one "absent today" notice; attending and then missing a later class is a notice naming that period and subject ("Aarav Patel missed period 4 (Hindi) today"). No period is told twice, marking periods out of order never sends a second notice for one run, an elective the student does not take does not break a run, and nobody is told about a child on approved leave or about a day the daily register already told. A late entry names the date ("Aarav Patel was absent on 3 December"); today's says "is marked absent today". Push and email carry only the generic text.

**Staff attendance.**

- **Nobody takes the Principal's attendance.** The Principal has no "My attendance" and cannot check in (`not_tracked`, even if a school kept the old ability on the role), is left out of the office's staff day and its counts, and nobody records them by hand or by a biometric import (`StaffAttendanceService::tracked`).
- **What a teacher teaches shows beside their role** on the staff day (and the staff list): "Subject Teacher (Mathematics, Science)", from this year's teaching assignments (`Structure::subjectNamesByTeacher`).
- **Check-in by the app button.** If the school turns on the geofence, the phone's location is compared with the school's area and then dropped: only `inside_area` (true or false) is kept, never the location. Screens are told only that the geofence is on, never the school's coordinates.
- **Check-in by the office QR code.** The office screen shows a code that changes every few minutes (5 by default); the code just before is still accepted, because the screen may be a minute behind.
- **Biometric devices:** a CSV import (employee_code, date, in, out), with a dry run first.
- **Late:** a check-in after the school's `late_after` time (08:15 by default) is marked L.
- **Manual entry** for someone who could not check in, with the time and a reason. It is made by someone at a **higher level** than the person, and **never by the person themself**, using the same level check as user management. In practice: the Attendance Officer (usually the Clerk) records teachers and staff, the Vice Principal or Principal records the Clerk, the Principal records the Vice Principal, and the Chief records the Principal.

**The holiday calendar.** The Clerk keeps it (holidays and events); the Principal approves or rejects. Only an **approved holiday** closes the register for its dates.

**Reports.** The daily summary (per section: marked or not, counts, % present; staff present, late and not in), the printable monthly register (students by days, with each student's %), each student's % for the year, and the students below the school's threshold (75% by default). Parents and students get one child's or their own days only.

## 2. Who uses it and from which screens

The screens are listed in [frontend.md](../frontend.md#phase-4-attendance-screens). Who uses them:

- **Class Mentors** (and subject teachers in period mode): today's register at `/attendance/:sectionId`, late entries, upload.
- **Clerk and Principal:** late edits and old late entries, the calendar, the staff day, the office QR screen, the biometric import, reports.
- **Vice Principal:** their wing's registers and reports; manual staff entries for the Clerk.
- **Every staff member:** their own check-in and month.
- **Parents and students:** one child's or their own days.

The dashboard already shows attendance cards (see [dashboard.md](dashboard.md)).

## 3. Requests it handles

All are in the `school` group.

**Student register:**

| Method and path | Input | Output | Permission |
| --- | --- | --- | --- |
| `GET /attendance/settings` | — | the school's attendance settings with `today` and `timezone`; the geofence only as `{enabled}` | `attendance.view`, `attendance.mark`, `staff_attendance.mark` or `staff_attendance.manage` |
| `GET /attendance/sections/{id}/days/{date}` | period? | the roll with each status, holiday, marked by and when, late_entry, source, day_id, and `rules` (what you may do now) | `attendance.view` or `attendance.mark` + section scope |
| `PUT /attendance/sections/{id}/days/{date}` | period?, statuses{student_id: P, A, L, HD}, reason? | the register again | as above, then `AttendanceRegister::rules` |
| `GET /attendance/sections/{id}/template` | date? | .xlsx to fill from paper | as above |
| `POST /attendance/sections/{id}/days/{date}/import` | file (.xlsx or .csv, up to 2 MB), reason?, period?, commit? | rows, ok, errors, absent, rules, committed | as above |
| `POST /attendance/days/{id}/photo` | photo (PNG, JPEG, WebP, up to 5 MB) | has_photo (201) | a late entry only; the person who entered it, or the office |
| `POST /attendance/days/{id}/photo/link` | — | a relative signed `url`, valid 5 minutes | may view the day |
| `GET /files/attendance/{tenant}/{day}` | — | the photo, `no-store` | the signed link only |

**Reports:**

| Method and path | Input | Output | Permission |
| --- | --- | --- | --- |
| `GET /attendance/summary` | date? | per section: marked, late_entry, counts, percent; totals; staff (for those who may see staff attendance) | holds `attendance.view` |
| `GET /attendance/register` | section_id, month (YYYY-MM) | dates, students with marks and percent, late-entry dates | section scope |
| `GET /attendance/students/{id}` | month? | the student's days in the month, % this year, threshold | `attendance.view` on that student (parents: their child) |
| `GET /attendance/below-threshold` | section_id? | threshold, students under it with % and days | holds `attendance.view` |

**Staff attendance:**

| Method and path | Input | Output | Permission |
| --- | --- | --- | --- |
| `POST /attendance/staff/check-in` | method (app, qr), lat?, lng?, qr? | the day's record (201) | `staff_attendance.mark` |
| `POST /attendance/staff/check-out` | as above | the record | `staff_attendance.mark` |
| `GET /attendance/staff/me` | month? | is_staff, today, late_after, geofence (on or off), days | any staff-attendance ability |
| `GET /attendance/staff` | date? | every active staff member with roles, the day's record and `can_enter` (whether this person may enter that row by hand: never their own, only people below them) | `staff_attendance.view`, `.manage` or `.enter` |
| `POST /attendance/staff/{staffId}/manual` | date, status (P, A, L, HD, LV), in?, out?, reason (5–300) | the record (201) | `staff_attendance.enter`, then the level check |
| `GET /attendance/staff/qr` | — | token, expires_at | `staff_attendance.manage` |
| `POST /attendance/staff/import` | file (CSV or .xlsx, up to 2 MB), commit? | rows, ok, errors, written | `staff_attendance.manage` |

**Calendar:**

| Method and path | Input | Output | Permission |
| --- | --- | --- | --- |
| `GET /calendar` | from?, to? | entries (pending ones only for those who keep or approve it), `can{manage, approve}` | `calendar.view` |
| `POST /calendar` | date, end_date?, type (holiday, event), title | the entry, pending (201) | `calendar.manage` |
| `PATCH /calendar/{id}` · `DELETE /calendar/{id}` | as above | a pending entry only | `calendar.manage` |
| `POST /calendar/{id}/approve` · `/reject` | note? | the entry | `calendar.approve` |

**Errors:**

- **Register:** `future_date`, `holiday` (422); `attendance_forbidden`, `attendance_window_closed`, `late_entry_past_limit` (403); `period_has_teacher` (403, a Class Mentor on a period someone covers); `reason_required`, `student_not_in_section`, `attendance_status_invalid`, `period_invalid`, `period_not_held` (a period after a half day's), `date_invalid` (422); `not_found` for a section or student the person may not see; `not_late_entry` for a photo on an ordinary day.
- **Staff:** `already_checked_in`, `not_checked_in` (409); `qr_invalid`, `location_required`, `staff_has_no_account` (422); `own_attendance`, `level_too_low`, `not_staff`, `permission_denied` (403).
- **Calendar:** `calendar_not_pending` (409).

## 4. Code map

| File | What it does |
| --- | --- |
| [`Attendance/routes.php`](../../../backend/app/Modules/Attendance/routes.php) | Routes |
| [`AttendanceServiceProvider.php`](../../../backend/app/Modules/Attendance/AttendanceServiceProvider.php) | Registers the policy for the three models |
| [`Http/Controllers/AttendanceController.php`](../../../backend/app/Modules/Attendance/Http/Controllers/AttendanceController.php) | Register, template, upload, photo, reports, settings |
| [`Http/Controllers/StaffAttendanceController.php`](../../../backend/app/Modules/Attendance/Http/Controllers/StaffAttendanceController.php) | Check-in and out, my days, the staff day, manual entry, QR, biometric import |
| [`Http/Controllers/CalendarController.php`](../../../backend/app/Modules/Attendance/Http/Controllers/CalendarController.php) | The calendar and its approval |
| [`Domain/AttendanceSettings.php`](../../../backend/app/Modules/Attendance/Domain/AttendanceSettings.php) | The school's settings with defaults, the school clock, when the edit window closes |
| [`Domain/AttendanceRegister.php`](../../../backend/app/Modules/Attendance/Domain/AttendanceRegister.php) | Who may mark which day and when (`rules`), saving, absence notifications |
| [`Domain/StaffAttendanceService.php`](../../../backend/app/Modules/Attendance/Domain/StaffAttendanceService.php) | Check-in, geofence, QR, manual entry with the level check, biometric import |
| [`Domain/AttendanceReports.php`](../../../backend/app/Modules/Attendance/Domain/AttendanceReports.php) | Visible sections, daily summary, monthly register, per student, below threshold, the % rule |
| [`Domain/AttendanceTally.php`](../../../backend/app/Modules/Attendance/Domain/AttendanceTally.php) | Period mode: each student's days as periods attended and held, the cell (P, A, LV, H or the day's %), the year's total (reports, dashboard, report card) |
| [`Policies/AttendancePolicy.php`](../../../backend/app/Modules/Attendance/Policies/AttendancePolicy.php) | Record checks for registers, photos, reports, staff and calendar |
| [`Models/*`](../../../backend/app/Modules/Attendance/Models/) | AttendanceDay, StaffAttendance, CalendarEvent |
| [`config/attendance.php`](../../../backend/config/attendance.php) | `qr_minutes` |

## 5. How the code works, step by step

**What may this person do with this register? (`AttendanceRegister::rules`)**

```mermaid
flowchart TD
  A[date, section, person] --> B{date after today?}
  B -- yes --> X1[refuse: future_date]
  B -- no --> C{approved holiday?}
  C -- yes --> X2[refuse: holiday]
  C -- no --> D{may mark, or office?}
  D -- no --> X3[refuse: attendance_forbidden]
  D -- yes --> E{already marked?}
  E -- yes --> F{before window closes and not a late entry?}
  F -- yes --> OK1[save freely]
  F -- no --> G{office?}
  G -- yes --> OK2[save with a reason: late edit]
  G -- no --> X4[refuse: attendance_window_closed]
  E -- no --> H{date is today?}
  H -- yes --> OK1
  H -- no --> I{within late_entry_days and a marker?}
  I -- yes --> OK3[late entry with a reason]
  I -- no --> J{office?}
  J -- yes --> OK4[late entry with a reason, by the office]
  J -- no --> X5[refuse: late_entry_past_limit]
```

- **Marker:** holds `attendance.mark` on the section. In daily mode the scope must be school, the wing that covers the section, or class (the Class Mentor); subject scope is not enough. In period mode (`mayMark`): school or wing scope always; with a timetable in force, the staff member `PeriodOwners::staffIds` names (the slot's teacher or the substitute), unless the period is uncovered; the Class Mentor only when `PeriodOwners::uncovered` (no teacher, or the teacher on leave with no substitute); with no timetable in force, any `attendance.mark` scope that covers the section.
- **Office:** holds `attendance.edit_after_window` on the section (Clerk and Principal at school scope, Vice Principal in their wing).
- **The window:** `school_starts_at` on the date, in the school's time zone, plus `edit_window_hours`. In period mode, the period's bell (the wing's bells, else the default ones) plus `edit_window_hours` (`AttendanceSettings::windowClosesAt`).

**Saving (`AttendanceRegister::save`):**

1. Checks `rules`, then the reason when needed.
2. Checks every student is on the section's roll this year and every code is P, A, L or HD (P, A or L in period mode; a period after a half day's is `period_not_held`). Students not sent stay P.
3. Writes the day inside `AuditRecorder::withMeta()`, so the audit entry carries the reason, `late_entry` or `after_window`, and the source (screen or excel).
4. A new late entry stores `late_entry{reason, entered_by, entered_at, photo_path, by_office}`.
5. **Absences (daily mode):** students newly absent (not already in `notified_absent` on any of that section's registers for the date, and not on approved leave that day) get their parents told through `Notifier::notify()` with type `attendance.absent`. 
6. **Missed periods (period mode, `notifyMissedPeriods`)**, worked out again for the whole day on every save:
   - a student's periods are the day's expected periods (`expectedPeriods`: with a timetable in force, the periods with a lesson; otherwise all held) plus any other marked period, up to the periods held; a marked period without the student's entry (an elective they do not take) is skipped;
   - a run is consecutive periods of theirs marked A. A run with any period already in `notified_absent` counts as told, and its new periods are only recorded;
   - an untold run is told once its start is known: at their first period ("absent today"), or when the period before is marked ("missed period N (Subject)"). Otherwise it waits, and the save that marks the period before tells it. An unmarked period before the run whose edit window has closed counts as a break, so a run is never left untold;
   - never told: students on approved leave that day, and students the day's daily register already told about (a school switching mode that day).
   The period's `notified_absent` keeps every id, so the same period is never told twice.
7. **Saving keeps other markers' entries.** A save changes only the students in the saver's roll; entries of students outside it (marked earlier by the mentor or the office for the whole section) stay.

**Staff check-in:**

1. The person must have an active staff record (`not_staff` otherwise).
2. By QR: the token must equal the HMAC (app key, school id and window number) of the current window or the one before. By app: with the geofence on, a location is required, and the distance to the school's point is compared with `radius_m` (200 by default). The result is the only thing kept.
3. A second check-in the same day is refused. A check-in after `late_after` gets status L.

**Manual staff entry:**

1. `staff_attendance.enter` is needed.
2. The staff member must have an account, so their level is known.
3. It is refused for your own record (`own_attendance`), even for the Chief and the Attendance Officer.
4. `Authority::outranks($actor, $target)` must be true: a higher level, the same check as managing users (a Chief may record another Chief, never themself).
5. The entry is audited with the reason and `manual: true`.

**Percentages:** present = P + L + half of HD, over the marked days that were not holidays. A day with no register does not count.

## 6. Data it reads and writes

| Collection | Fields | Index |
| --- | --- | --- |
| `attendance_days` | section_id, year_id, date, period (0 = daily), wing, entries[{student_id, status}], marked_by, marked_at, source (screen, excel), late_entry{reason, entered_by, entered_at, photo_path, by_office}, notified_absent[] | tenant_id + section_id + date + period (unique); tenant_id + date; tenant_id + year_id + section_id |
| `staff_attendance` | staff_id, date, status, in, out (HH:MM, school time), source (app, qr, biometric, manual), inside_area (true, false or null), late, entered_by, reason | tenant_id + date + staff_id (unique); tenant_id + staff_id + date |
| `calendar_events` | date, end_date, type (holiday, event), title, status (pending, approved, rejected), created_by, decided_by, decision_note | tenant_id + date; tenant_id + status |

Migration: [`2026_11_29_000002_create_attendance_collections.php`](../../../backend/database/migrations/2026_11_29_000002_create_attendance_collections.php). Photos: `storage/app/private/tenants/<tenant_id>/attendance/<day_id>/`. All three models soft-delete and are audited.

## 7. Links to other modules

- **Calls:**
  - Academic Structure: sections, the current year
  - People: enrolments, students, guardians, staff; `Spreadsheet` for templates and uploads; `StudentRecords::withEnrolment()`
  - Identity: `AccessControl`, the class and wing scopes, `Authority::outranks`
  - Communication: `Notifier::notify()` (type `attendance.absent`)
  - Audit: `AuditRecorder::withMeta()` and `muted()`
  - Tenancy: `SchoolConfigService` for `policies.attendance` and `locale.timezone`
  - Support: `Aadhaar::findIn()` on every uploaded row
- **Called by:** Dashboard (`AttendanceCards`).
- **Planned:** Leave (Phase 5) fills LV.

## 8. Settings that change its behaviour

School config `policies.attendance`:

| Key | Default | Effect |
| --- | --- | --- |
| `student_mode` | period (new schools; a school made before v1.7 keeps daily) | daily, or period (periods 1 to `periods_per_day`) |
| `edit_window_hours` | 4 | Hours after `school_starts_at` the teacher may still change the day |
| `school_starts_at` | 08:00 | Start of the window |
| `late_entry_days` | 7 | Days the teacher may enter a missed day from paper |
| `periods_per_day` | 8 | Periods in period mode |
| `half_day_periods` | 4 | Periods held on an approved half day whose calendar entry gives no number |
| `min_percent_alert` | 75 | The below-threshold line |
| `staff.late_after` | 08:15 | A staff check-in after this is late |
| `staff.geofence` | `{enabled: false}` | With `enabled`, `lat`, `lng` and `radius_m` (50–5,000), app check-ins must be inside |

Plus `locale.timezone` (the school clock) and `ATTENDANCE_QR_MINUTES` (5). See [configuration.md](../configuration.md).

## 9. Permissions and the rules behind them

**New abilities (Phase 4):** `calendar.view`, `calendar.manage`, `calendar.approve` (all school scope). The roles also gained `staff_attendance.enter` (Chief, Principal, Vice Principal), `staff_attendance.view` (Chief, Principal, Clerk) and `staff_attendance.mark:own` (Chief, Principal, Vice Principal, Clerk). The Attendance Officer duty holds `staff_attendance.enter` and `staff_attendance.view`. See [permissions.md](../permissions.md); existing schools get them with `php artisan identity:sync-roles --with-new-permissions`.

**Electives (decision 0021):** a period-mode register's roll comes from `AttendanceRegister::rollFor`: in a timetabled, covered period it is the students who take the lesson's subject (an elective: only its takers, for everyone, so the % figures count only their periods); an uncovered period, no timetable or daily mode is the whole section. Anyone but the period's own teacher or substitute then sees only the students they reach (the office and the Class Mentor the whole section, a teacher of electives only their takers): the register, the paper template and import, the monthly register, the daily summary counts and below-threshold. A late-entry photo of the paper page is shown to an elective-only teacher only when they entered that day.

**Fixed rules in code (not settings):**

- nobody enters their own staff attendance by hand
- a manual staff entry only for someone below your level
- a late entry never overwrites a marked day, and always has a reason
- after the window, only the office changes a day, with a reason
- only approved holidays close the register
- in period mode the Class Mentor marks only an uncovered period; a teacher on leave never marks their period
- a period after a half day's periods is never marked
- the geofence keeps only inside or outside, never the location

## 10. How to change it

- **A new status code:** add it to `AttendanceDay::STATUSES` (and `MARKABLE` if teachers type it), to `AttendanceReports::percentOf()` and to the daily counts.
- **A new setting:** add it to the schema and `DefaultConfig` in Tenancy, then read it in `AttendanceSettings::all()` with a default.
- **A new check-in method:** add it to the controller's `method` rule and `StaffAttendanceService::checkIn()`, and to `StaffAttendance::SOURCES`.

## 11. Tests that cover it

- [`AttendanceRegisterTest.php`](../../../backend/tests/Feature/Attendance/AttendanceRegisterTest.php):
  - everyone present to start; a class of 45 marked in one save
  - free changes until the window closes, then only the office, with a reason
  - a missed day from the paper register, with a reason, as a late entry
  - the absence notice for a day only once
  - past the late-entry limit only the Clerk or Principal, with a reason
  - a future date, a section the teacher does not have, and a subject teacher in daily mode refused
  - an approved holiday closes the register; the Clerk keeps the calendar, the Principal approves
  - the Excel or CSV upload: template, dry run, commit
  - daily summary, monthly register and below threshold for the sections you may see
  - a parent reads their own child's days, never the class register or another child
- [`PeriodAttendanceTest.php`](../../../backend/tests/Feature/Attendance/PeriodAttendanceTest.php) (decision 0020):
  - a new school takes attendance by period with P, A, L only
  - the subject teacher or substitute marks a period, the mentor only an uncovered one (no teacher, or the teacher on leave with no cover), the office any
  - with no timetable, subject teachers of the section and the mentor mark any period
  - each period's own edit window; late entry and upload per period for its own marker
  - a half day holds only its periods; the summary lists the unmarked ones
  - the day and the year as periods attended over held (leave not held): summary, monthly register cells, the parent's view, below threshold, the report card
  - one notice per run of missed periods, naming the period and subject, never twice
  - daily mode keeps HD
- [`StaffAttendanceTest.php`](../../../backend/tests/Feature/Attendance/StaffAttendanceTest.php):
  - **one test per level pair:** seven allowed pairs (Attendance Officer for Class Mentor, subject teacher and staff; Vice Principal and Principal for the Clerk; Principal for the Vice Principal; Chief for the Principal) and seven refused pairs (Attendance Officer for the Vice Principal, the Principal and another Clerk; Vice Principal for the Principal; Principal for the Chief; a Clerk without the duty; a Class Mentor)
  - nobody records their own attendance, not even the Attendance Officer or the Chief
  - a manual entry needs a reason
  - the app button: late after the school's time, once a day
  - a geofenced check-in keeps only inside or outside
  - the office QR code expires; the token for a window and the one before

## 12. Decisions and limits

**Limits:**

- Leave (LV) is not filled until Phase 5.
- A teacher on half a day's leave is away for periods 1 to `half_day_periods` (first half) or the periods after (second half), so only those periods are uncovered for the mentor (`TeacherSchedule::onLeaveInPeriod`). The needs-cover list (the leave's `cover_needed` and `GET /timetable/cover`) asks for cover only in that half; a whole-day leave still needs every period, and the half only counts when the approval kept the dates asked for.
- A holiday or half day approved after periods were marked applies to every figure: the day's registers count as H, and periods after a half day's last period are not held.
- With a timetable in force, only periods with a lesson are "not marked yet" in the daily summary and needed for the mentor card's `marked`; a period with no lesson can still be marked. The card's `data.periods` has an `expected` count.
- The daily summary counts a daily register from before a switch to period mode as that day's periods, as the tally does. The tally reads the settings once and the calendar in two queries for a range (`AttendanceSettings::periodsOnDates`).
- A teacher whose period is uncovered (on leave) sees only their own students in it, not the whole section.
- The attendance list screen gets its sections from `GET attendance/summary`, so someone with `attendance.mark` but no `attendance.view` would see an empty list. No role has that combination today.
- `attendance.request_edit` (a teacher asking the office for a change) is in the catalogue but not built.
- The biometric import reads one format (employee_code, date, in, out).

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-27 | 0 | Page created from the template | Phase 0 starts the Application Report |
| 2026-11-27 | 4 | Back end built: register with edit window and paper late entries, upload, absence notices, staff check-in (app, geofence, QR, biometric, manual by a higher level), holiday calendar, reports, dashboard cards. Screens not built yet | Phase 4 of `docs/BUILD-PROMPTS.md`, owner's version |
| 2026-11-27 | 4 | Screens built (taking attendance, late entry and upload, summary, monthly register, check-in, office staff view and QR, calendar, student Attendance tab); parents told once a day in period mode too | Phase 4, owner's version |
| 2026-11-27 | 5 | LV from approved student leave (`StudentLeaveDays`); staff attendance takes source `leave` with `leave_request_id` and `replaced`, written by approved leave as a system entry | Phase 5 leave, owner's rule 5 |
| 2026-11-27 | 6 | `AttendanceRegister::roll` also gives the markbook its roll | Phase 6 |
| 2026-11-28 | 9 | The paper-register template carries the export watermark and is audited (`export.made`); a register photo deleted under retention answers `410 removed_under_retention` | Phase 9 exports and DPDP retention |
| 2026-11-29 | v1.7 | Attendance by period is the default for new schools: who marks a period (subject teacher or substitute, Class Mentor only when uncovered, office always), P/A/L, half days in the calendar, per-period edit window, figures from period registers everywhere (`AttendanceTally`), parents told once per run of missed periods; "Class Teacher" is now "Class Mentor" | Owner's session 7 (decision 0020) |
| 2026-11-30 | v1.7 | Review fixes: saves keep other markers' entries; a teacher on leave sees only their own students; half-day staff leave covers half the periods; parent notices per run rewritten (out of order, gaps, electives, approved leave, daily register already told); holidays and half days approved after marking apply; only periods with a lesson are expected; the summary counts a pre-switch daily register; bounded queries for the tally | Session 7 review |
