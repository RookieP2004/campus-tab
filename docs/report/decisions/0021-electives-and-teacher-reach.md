# 0021 — Electives, and teachers see only their own students

Date: 2026-11-29 · v1.7 · Status: accepted (owner's session 7 additions)

**Context.** A subject teacher's scope was "teaches any subject in the section", so the teacher of an elective (Computer Science, Sanskrit, a third language) reached every student in the section: lists, search, profiles, registers, markbooks, report cards and PTM. The owner asked that each teacher see only the students they are concerned with.

**Decision.**

1. **Electives.** A subject's elective status is the existing school-wide `Subject.elective`; it is offered in a section when it has a teaching assignment there. Each student's choices live on the year's enrolment (`electives`: subject ids), so they reset each year and are audited.
2. **Who sets them:** the existing `students.edit` ability at school, wing or class scope — the Clerk, the Principal and Chief, the wing's Vice Principal and the section's Class Mentor — on the student profile or for a whole section (`/sections/{id}/electives`). Subject teachers never do.
3. **Reach.** A subject teacher reaches a student through a compulsory subject in the student's section, or an elective the student takes (`SubjectScope` with the user's `elective_sections` and the student's `elective_keys`). Section-level records (a timetable, whether a register exists) keep the section rule.
4. **Lists filter, records refuse.** Student lists, search and the command palette, attendance registers and reports, markbooks and corrections, results, report cards and PTM filter through `People\Domain\Electives`. A guessed student id outside the teacher's reach gets 403 or 404.
5. **Registers and cards.** An elective's paper, its period register (from the timetabled lesson's subject, when the period is covered) and report-card entries hold only its takers, for everyone, so the attendance % counts only their periods. Uncovered or untimetabled periods and daily registers show the mentor and the office the whole section. A report card shows only the student's own electives.
6. **Nobody chosen means nobody.** An elective with no recorded choices has no students; it never falls back to the whole section.

**Consequences.**

- The mentor or office records choices before an elective's teacher sees anyone.
- Old marks for non-takers stay stored but never reach markbooks, results or cards.
- Not yet elective-aware: notices sent to a section, "results are out" and date-sheet notices, carrying choices forward at promotion, and an electives column in the student import.
- Tests: `tests/Feature/People/ElectivesTest.php`, `frontend/src/features/people/electives.test.tsx`, and the elective step of `tests/Feature/System/SchoolYearJourneyTest.php`.
