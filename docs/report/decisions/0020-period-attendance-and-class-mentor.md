# 0020 — Attendance by period, and the Class Teacher becomes the Class Mentor

Date: 2026-11-29 · v1.7 · Status: accepted (owner's session 7 rules)

**Context.** Until now attendance was daily by default: the class teacher marked one register a day (period 0). Period mode existed, but only the register used it: the daily summary, the monthly register, the student's and parent's view, the below-threshold list and the report card all read period 0, so in period mode they showed nothing. A child who came in the morning and skipped a later class was invisible. The owner also asked that the class teacher be called the Class Mentor: they look after the section but no longer take routine attendance.

**Decision.**

1. **Period mode is the default for new schools** (`DefaultConfig`: `student_mode: period`, `half_day_periods: 4`). Existing schools keep their setting; the Principal (or the Chief) changes it in **School settings → Student attendance** (`config.edit_policies`). Daily mode stays exactly as it was.
2. **Who marks a period** (`AttendanceRegister::mayMark`):
   - the timetabled subject teacher, or the arranged substitute (`Timetable\Domain\PeriodOwners`);
   - the section's Class Mentor, only when the period is **uncovered**: the timetable in force has no teacher in that slot, or that teacher is on approved leave with no substitute (`PeriodOwners::uncovered`). A teacher on leave does not mark their own period;
   - the office — Clerk, the wing's Vice Principal, Principal, Chief (`attendance.edit_after_window`) — always;
   - with no timetable in force (or the timetable module off): subject teachers mark any period of a section they teach; the mentor and the office, any period.
   A mentor opening a covered period gets `period_has_teacher`.
3. **Codes per period: P, A, L.** Late counts as present. LV still comes from approved leave and H from holidays. HD is for daily mode only (`AttendanceDay::markable`).
4. **Half days.** The calendar has a `half_day` type that goes through the same Clerk-then-Principal approval as holidays. Its `periods` (or the school's `half_day_periods`) are the only periods held: later periods give `period_not_held` and need no cover.
5. **The figures** (`Attendance\Domain\AttendanceTally`):
   - a student's day = periods attended / periods held that day, as a %;
   - the year = all periods attended / all periods held;
   - a period is *held* for a student when its register is marked, unless the student was on approved leave (LV) or it was a holiday (H);
   - the monthly register cell is P (every period held attended), A (none), LV or H, or the day's % otherwise;
   - the daily summary lists each section's unmarked periods and today's %;
   - the report card shows the % and the working days (days with at least one period held);
   - a day with only a daily register (marked before the school switched) counts as that day's periods, so switching mid-year loses nothing.
6. **Parents are told once per run of missed periods.** Absent from the first period on: one "absent today" notice. Attending, then missing a later class: a notice naming the period and subject ("missed period 4 (Hindi)"). A period that continues a run already told is only recorded. No period is told twice (`notified_absent` on each period's register). Push and email keep the generic text. *(Review, 2026-11-30.)* The run is worked out from the periods that apply to the student in order (an elective they do not take is skipped), not from the last register saved, so marking out of order never tells twice; a run waits until the period before it is marked (or its edit window closes); a child on approved leave, or already told by the day's daily register, is never told.
7. **The edit window is per period:** the period's own bell (wing bells, else the default bells) + `edit_window_hours`. Late entry from the paper register, the reason, the photo, the office after the limit and the Excel upload all work per period, for that period's own marker.
8. **"Class Teacher" is called "Class Mentor" everywhere people read it** — screens, emails, notifications, report cards, docs, English and Hindi ("क्लास मेंटर"). The mentor keeps every right the class teacher had (class list, roll numbers, report-card remark, student setup codes, viewing every period's attendance for the section) except routine period marking (2).

**Why the internal key stays `class_teacher`.** The role key is stored in every school's users (`roles`), in each school's editable role table (`school_roles`), in configs (`marks.class_teacher_can_enter`), in notice and event audiences saved by schools, in report-card templates (`signatures.class_teacher`, `class_teacher_remark`), in `sections.class_teacher_id` and in the API and generated client. Renaming it would need a data migration across every collection and school, a coordinated API change for the apps already installed on phones, and would rewrite audit history that must stay append-only (decision 0008). The gain is nothing a person sees. So the key, `Role::ClassTeacher` and `class_teacher_id` stay, and only the words change.

**Consequences.**

- A school switching to period mode should publish a timetable; without one, every subject teacher of a section can mark any of its periods (the old rule).
- The mentor's dashboard card in period mode shows periods marked of those held, not "take attendance".
- Old CHANGELOG entries and decision records keep the words "class teacher" as history.
- Tests: `tests/Feature/Attendance/PeriodAttendanceTest.php`; `AttendanceRegisterTest.php` (daily mode, now set explicitly); `frontend/src/features/attendance/attendance.test.tsx` ("attendance by period").
