# People

> Status: **built in Phase 2.**

## 1. What it does (plain words, no code)

Students, guardians, enrolments, staff and consents, plus Excel import.

- **Admission** checks the licence's student seats (and staff accounts check the staff seats; parents never count) and refuses past them with a clear message. It also blocks a likely duplicate (same name, date of birth and guardian phone) unless the person confirms it is a different child.
- **Siblings share a guardian.** A guardian with the same phone is reused.
- **Parent logins are made automatically.** When a student is admitted (on screen or by import), each guardian with a mobile number gets a **parent login** at once: one Parent account for all their children. Parents sign in with an SMS code, as before. Nothing is sent to them; they ask for a code when they first sign in. If that phone already has an account (a teacher who is also a parent), the Parent role is added to it, so there is never a second account for one phone. Parents never use a seat. There is no switch-on step for the Clerk any more. The office can still turn one guardian's login off, and it stays off until that guardian's phone changes or the office switches it back on from the guardian's record with a reason (Clerk, Principal, Chief, or the Vice Principal of a child's wing; audited). The Chief can stop automatic parent logins in **School settings → Sign-in**; turning them back on gives the guardians admitted meanwhile their logins.
- **PEN and APAAR** are optional and kept only after a parent consents **from their own Campus TAB account** (Phase 9, decision 0017). The office cannot record a consent, an admission or an Excel import never brings them in, and a parent saying no removes the number. See [privacy.md](privacy.md).
- **Full Aadhaar numbers are never stored.** Any request whose body holds one, in any field, is refused; only the last four digits may be kept.
- **Clerk drafts.** A Clerk can draft a new staff member for the Principal. The account is made only when the Principal approves.
- **Classes and subjects when adding a teacher.** Add staff (and the staff profile, later) has a "Classes and subjects" part: Class Mentor of one section, and any number of subject-section pairs. They are the same records School setup → Staff and teaching edits (the section's `class_teacher_id` and `teaching_assignments`), so nothing is stored twice. One teacher per subject in a section: before saving, the screen shows "This replaces <name>" from the server. A Clerk's draft only *proposes* them; they apply when the Principal approves, who can change them first, and they are checked again then (a section or subject may have gone).
- **Admission numbers are always automatic,** in one pattern for every school: `<short code>/<year>/<4 digits>` (e.g. SPS/2026/0413). The short code is the school code up to its first dash (SPS-BPL-7K3 → SPS); the year is the start year of the academic year the student joins; the number restarts at 0001 each academic year. Nobody types it on the admission screen and it never changes afterwards. Two clerks never get the same number. The one exception is the Excel import of existing students: a row may keep the student's old number (checked for uniqueness, the recycle bin included); a blank one gets an automatic number.
- **Electives (decision 0021).** A subject marked elective (Academic structure) is offered in a section when it has a teacher there. Each student's choices are kept on their enrolment for the year. The Clerk, the Principal, the wing's Vice Principal and the section's Class Mentor tick them on the student profile or for the whole section at once (Students → choose the section → "Electives for this section"). An elective's teacher then sees only its takers, everywhere: the student list and search, the profile, attendance, the markbook, results, report cards and PTM. Nobody chosen yet means nobody, never "everyone".
- **Teachers see only their own students.** A subject teacher reaches the students of the sections where they teach a compulsory subject, and of an elective only its takers; guessing another student's id gets 403 or 404. A teacher sees how many siblings a student has, never their ids.
- **Student sign-in** is a school setting, off by default. When it is on, the Class Mentor prints one-time setup codes (48 hours) and each student signs in with a login name.
- **Excel import** runs on the queue:
  1. download the template
  2. a dry run with a progress bar and a row-by-row report, with the seat check first
  3. download the report
  4. commit, audited under one import batch id

## 2. Who uses it and from which screens

- **Office (Clerk), Principal and Chief:**
  - student list (`/students`), profile with tabs (`/students/:id`), admit (`/students/new`)
  - staff list and profile (`/staff`, `/staff/:id`)
  - imports (`/imports/students`, `/imports/staff`)
- **Class Mentors:** their class's list, the roll number and their own columns, and setup codes (`/sections/:id/setup-codes`).
- **Subject teachers:** students of the sections they teach.
- **Parents:** their children.

The front-end files are in `frontend/src/features/{students,staff,imports}/`; see [frontend.md](../frontend.md).

## 3. Requests it handles

| Method and path | Input | Output | Permission |
| --- | --- | --- | --- |
| `GET /students` | section_id?, q?, page?, per_page? | rows the person may see + `columns` (their custom columns) + `meta` | `students.view` (scope-filtered) |
| `GET /students/seats` | — | limit, used, available, warning (90%) | `students.view` |
| `POST /students` | name, dob, gender, section_id, roll_no?, guardians[], ids{pen, apaar, aadhaar_last4}, consents{pen, apaar}, custom{}, confirm_not_duplicate? | profile (with the automatic `admission_no`) + `admission_no_assigned: true`; a typed `admission_no` is refused | `students.admit` |
| `GET /students/{id}` | — | profile: enrolment, guardians, consents, IDs (only for those who may edit), custom values (sensitive ones masked), `sensitive_values` (decrypted, only the sensitive fields the person may fill), `can` | `students.view` + record scope |
| `PATCH /students/{id}` | name, dob, gender, status, roll_no, ids, consents, custom (admission_no only unchanged) | profile | `students.edit` + record scope (class scope: roll_no and custom only) |
| `DELETE /students/{id}` | — | to the recycle bin | `students.admit` |
| `POST /students/{id}/guardians` · `PATCH /guardians/{id}` | name, relation, phone, email | guardian (`parent_login`, `parent_login_off`); a guardian with a phone gets its parent login at once, and a changed phone moves it | `guardians.manage` |
| `POST /guardians/{id}/parent-login` | reason (5 to 500 characters) | guardian with `parent_login: true` (201); `parent_login_on` (409) when it is on already, `parent_login_unavailable` (409) when the phone belongs to an inactive staff account | `guardians.parent_login` at school, or over a child's wing |
| `DELETE /guardians/{id}/parent-login` | — | guardian with `parent_login: false`, `parent_login_off: true` (it stays off until the phone changes or is switched back on) | `guardians.manage` |
| `POST /sections/{id}/student-setup-codes` | — | login names and codes, **shown once** | `students.login_codes` + section scope |
| `GET /sections/{id}/electives` · `PUT /sections/{id}/electives` | PUT: choices `{student_id: [subject_id]}` (each student's full list) | section, subjects (electives taught there), students with `electives`; PUT adds `meta.changed` | `students.edit` + section scope (school, wing, class) |
| `PUT /students/{id}/electives` | subject_ids[] | `{offered, chosen, can_set}` (the profile's `electives` too) | `students.edit` + the student's section scope |
| `GET /staff` · `POST /staff` · `GET /staff/{id}` · `PATCH /staff/{id}` | employee_code?, name, designation, type, email, phone, joined_on, roles[], wings[], allocation? `{class_mentor_section_id?, teaching: [{section_id, subject_id}]}` | staff (+ password_setup once), each row with `subjects` (what they teach this year, A to Z, shown as "Subject Teacher (Mathematics, Science)"); rows carry `proposed_allocation` (drafts); the profile adds `allocation` (this year) and `proposed_allocation_preview` (a draft's proposal checked now) | `staff.view` / `staff.create` or `staff.draft` / `staff.edit`; an allocation on a direct create also needs `academic.manage` or `academic.allocate` |
| `POST /staff/{id}/approve` · `POST /staff/{id}/reject` · `POST /staff/{id}/deactivate` | allocation? (approve: the Principal's changed proposal; without it the draft's own), reason (reject) | staff | `staff.approve` (+ `academic.manage` or `academic.allocate` when there is an allocation) / `staff.deactivate` |
| `PUT /staff/{id}/allocation` | allocation (the teacher's classes and subjects this year become exactly these) | staff profile | `academic.manage` or `academic.allocate` (Staff Affairs: never their own; the teachers concerned and the Principal are told) |
| `POST /staff/allocation-preview` | allocation, staff_id?, exact? | class_mentor, teaching (each with `replaces {id, name}`), removes (with exact), problems; nothing is written | `academic.view` |
| `GET /imports/{entity}/template` | entity: students or staff | .xlsx | `imports.<entity>` |
| `POST /imports/{entity}` | file (.xlsx or .csv, up to 10 MB, 5,000 rows) | batch (202; dry run queued) | `imports.<entity>` |
| `GET /imports/{id}` · `GET /imports/{id}/report` · `POST /imports/{id}/commit` | — | status, progress, summary, rows / .xlsx / 202 | `imports.<entity>` |

Errors:

- **Admission:**
  - `seat_limit_reached` (details: limit, used, available, adding), `possible_duplicate` (409, details: student_id, admission_no)
  - `consent_required`, `aadhaar_not_allowed` (details: fields), `aadhaar_last4_only`
  - `admission_no_automatic` (422: a typed admission number), `admission_no_taken` (an import's old number in use), `section_not_found`
- **Editing:** `admission_no_fixed` (422: the admission number never changes), `field_not_editable`, `custom_field_forbidden`, `custom_value_invalid`
- **Student sign-in:** `student_login_off`
- **Staff:** `staff_not_draft`, `employee_code_taken` (staff numbers are unique per school in any letter case, on create and import), `allocation_outranked` (403: without `academic.manage`, the account is above teacher level and not outranked), `allocation_invalid` (422, details: problems[{code: section_not_found | subject_not_found, field, message}], preview), `staff_not_active` (409, profile allocation of a draft or inactive record), `allocation_self` (403: a Staff Affairs holder's own classes and subjects), `duty_not_eligible` (422: Staff Affairs requested beside a teacher role, refused on the draft too)
- **Import:** `import_not_ready`, `import_not_checked`

## 4. Code map

| File | What it does |
| --- | --- |
| [`People/routes.php`](../../../backend/app/Modules/People/routes.php) | Routes |
| [`Http/Controllers/StudentController.php`](../../../backend/app/Modules/People/Http/Controllers/StudentController.php) | Students, guardians, parent login, setup codes |
| [`Http/Controllers/StaffController.php`](../../../backend/app/Modules/People/Http/Controllers/StaffController.php) | Staff, drafts, approval |
| [`Http/Controllers/ImportController.php`](../../../backend/app/Modules/People/Http/Controllers/ImportController.php) | Template, upload, status, report, commit |
| [`Domain/StudentRecords.php`](../../../backend/app/Modules/People/Domain/StudentRecords.php) | Admission, duplicates, consents, IDs, edits, custom values, the scope-filtered list |
| [`Domain/Seats.php`](../../../backend/app/Modules/People/Domain/Seats.php) | Licence seats, the 90% warning, the refusal message |
| [`Domain/ParentLogins.php`](../../../backend/app/Modules/People/Domain/ParentLogins.php) | Automatic parent logins: made at admission, moved with a phone change, turned off by the office, back-filled |
| [`Console/ParentLoginsCommand.php`](../../../backend/app/Modules/People/Console/ParentLoginsCommand.php) | `php artisan people:parent-logins {code?}`: gives existing schools' guardians their logins |
| [`Domain/StaffRecords.php`](../../../backend/app/Modules/People/Domain/StaffRecords.php) | Create, draft, approve, reject, deactivate |
| [`Domain/StudentLogins.php`](../../../backend/app/Modules/People/Domain/StudentLogins.php) | The school setting, login names, setup codes |
| [`Domain/RecordAccessScopes.php`](../../../backend/app/Modules/People/Domain/RecordAccessScopes.php) | The real child, class, subject and wing scope facts (and which subject-sections are electives) |
| [`Domain/Electives.php`](../../../backend/app/Modules/People/Domain/Electives.php), [`Http/Controllers/ElectivesController.php`](../../../backend/app/Modules/People/Http/Controllers/ElectivesController.php) | Electives offered in a section, who takes them, setting them, and the students a person reaches (`reach`, `only`) |
| [`Domain/Import/Importer.php`](../../../backend/app/Modules/People/Domain/Import/Importer.php), [`Spreadsheet.php`](../../../backend/app/Modules/People/Domain/Import/Spreadsheet.php) | Template, row checks, summary, commit; OpenSpout reading and writing |
| [`Jobs/RunImport.php`](../../../backend/app/Modules/People/Jobs/RunImport.php) | The queued dry run or commit, inside the school, as the importer |
| [`Policies/PeoplePolicy.php`](../../../backend/app/Modules/People/Policies/PeoplePolicy.php) | Every check, with record scope |
| [`PeopleServiceProvider.php`](../../../backend/app/Modules/People/PeopleServiceProvider.php) | Policies, the scope source binding, cache flush |
| [`Models/*`](../../../backend/app/Modules/People/Models/) | Student, Guardian, Enrolment, Staff, Consent, ImportBatch |
| [`Support/Privacy/Aadhaar.php`](../../../backend/app/Support/Privacy/Aadhaar.php), [`RefuseFullAadhaar.php`](../../../backend/app/Support/Privacy/RefuseFullAadhaar.php) | The Verhoeff check; middleware `no-aadhaar` in the `school` group |
| [`database/seeders/DemoSchoolSeeder.php`](../../../backend/database/seeders/DemoSchoolSeeder.php) | The demo school |

## 5. How the code works, step by step

```mermaid
sequenceDiagram
  participant O as Office (browser)
  participant API
  participant Q as Queue (Horizon)
  O->>API: POST /imports/students (file)
  API->>Q: RunImport (dry run)
  Q->>API: rows checked, progress written every 25 rows
  O->>API: GET /imports/{id} (polled, background requests)
  API-->>O: summary: seat check first, ok, errors, duplicates
  O->>API: POST /imports/{id}/commit
  API->>Q: RunImport (commit): checks again, creates ok rows
  Note over Q: every record audited with meta.import_batch_id, then import.committed
```

- **Scope-filtered list.** `StudentRecords::list()` works out the sections the person may see:
  - **school** scope: all sections
  - **wing** scope: the sections of their wings
  - **class** scope: their class sections
  - **subject** scope: the sections they teach
  - **child** and **own** scope: their children, or their own record

  It then lists the current-year enrolments of those sections. A profile request checks the same scope against the record, so a teacher gets 403 for another class.
- **Parent login** (`Domain\ParentLogins`). `StudentRecords::linkGuardian`, used by admission, the import and adding a guardian, calls `provision()`. It does nothing when the school has `sign_in.automatic_parent_logins: false` (it is on when missing), when the guardian has no phone, or when the office turned that guardian off (`guardians.parent_login_off`). Otherwise an existing account with the same phone (the phone is unique per school, recycle bin included) gets the Parent role added, or a Parent-only account is made, active, with no password. Nothing is sent and no seat is used. An inactive account holding a staff role (a former teacher) is never reactivated as a parent login, and an account in the recycle bin is never reused: the guardian stays without a login and `parent_login.skipped` is audited. A phone change on `PATCH /guardians/{id}` takes the login off the old phone (a Parent-only account is deactivated) and gives the new phone one. A school turning the setting back on runs `backfill()` after the settings commit (the `school-config.saved` event); existing schools run `php artisan people:parent-logins` once. The child scope is the union of the `student_ids` of every guardian record linked to the account.
- **Classes and subjects** (`AcademicStructure\Domain\TeacherAllocations`). `preview()` loads the sections (current year only) and subjects, says whom each choice replaces, and lists problems. A direct create checks first, makes the staff record and account, then applies in a transaction through `Structure::assign` (one teacher per subject-section: an existing pair moves to the new teacher). A Clerk's draft stores the checked allocation in `staff.proposed_allocation`; approval checks it again, then sets the draft active, clears the proposal and writes the allocation in one transaction (the audit entry `staff.draft_approved` carries `allocation` and `allocation_changed`). The profile's `PUT …/allocation` is exact: the teacher's other current-year mentor sections are cleared and other assignments deleted.
- **Admission numbers** (`Domain\AdmissionNumbers`). One fixed pattern, not a setting: `<short code>/<year>/<number>`. The short code is `tenants.code` up to the first dash (letters and digits, upper case); the year is the start year of the academic year the student is admitted into; the number has four digits (more after 9999). The academic year is used rather than the calendar year because the student joins that year's section and schools number admissions by session: the count restarts when the new session starts, not in January in the middle of one. The running number is one `admission_counters` document per school and year (`admission:<year>`), incremented with one atomic `findOneAndUpdate` (`$inc`, upsert) inside the admission's transaction (retried up to 3 times on a write conflict), so a failed admission gives its number back. A number that already exists in any letter case (an imported old number kept as `sps/2026/0002`, also in the recycle bin) is skipped.
  - `POST /students` refuses a typed number (`admission_no_automatic`) rather than ignoring it, so no caller believes its number was kept; `StudentRecords::admit` also keeps a given number only for an import row (`import_batch_id` set). `PATCH /students/{id}` refuses a changed number (`admission_no_fixed`), because the login name, receipts and registers follow it.
  - An import may keep old numbers (up to 30 characters with a letter or digit; unique against the school, the recycle bin and the file, in any letter case). Blank rows are marked `admission_no_assigned` in the dry run (no number taken) and numbered at commit in row order, after the rows that keep an old number, so an automatic number never takes one that a later row keeps.
  - The retired setting `policies.people.admission_no_format` is still accepted by the config schema, so settings saved with it stay valid, and it is ignored.
- **Setup codes.** The student account has role Student, a login name made from the admission number, lower case with only letters and digits (`SPS/2026/0412` → `sps20260412`; an imported number not starting with a letter gets an `s` in front, `2015/000123` → `s2015000123`, so sign-in never reads it as a phone number; if two numbers give the same name, the later account gets `_2`, `_3`), no email and no phone. The code is a 12-character setup code from `PasswordLinks`, valid 48 hours, used at `POST /auth/password/set`. With the school setting off, both the codes and student sign-in are refused (the same `sign_in_failed` answer as a wrong password).

## 6. Data it reads and writes

| Collection | Fields | Index |
| --- | --- | --- |
| `students` | admission_no (unique), name, dob, gender, guardian_ids, ids{pen, apaar, aadhaar_last4}, custom{}, user_id, login_name, status, import_batch_id | tenant_id + admission_no (unique); tenant_id + name + dob; tenant_id + status; tenant_id + user_id |
| `enrolments` | student_id, year_id, section_id, roll_no, result, custom{}, electives[] (subject ids, decision 0021) | tenant_id + section_id + roll_no; tenant_id + student_id + year_id |
| `guardians` | name, relation, phone, email, student_ids, user_id | tenant_id + phone; tenant_id + user_id; tenant_id + student_ids |
| `staff` | employee_code (unique), name, designation, type, email, phone, joined_on, user_id, wings, status (draft, active, inactive), requested_roles, drafted_by, proposed_allocation (drafts only; cleared on approval), custom{} | tenant_id + employee_code (unique); tenant_id + user_id; tenant_id + status |
| `admission_counters` | key (`admission:<year>`), value | tenant_id + key (unique) |
| `consents` | student_id, guardian_id, purpose (pen, apaar, photo_public, third_party_sharing), notice_version, given, at, recorded_by | tenant_id + student_id + purpose |
| `import_batches` | entity, status, file_path, file_name, progress, summary, rows, created_by, result, error | tenant_id + created_at |
| `users` (new index) | username | tenant_id + username (unique when set) |

Uploaded files are kept privately under `storage/app/private/tenants/<tenant_id>/imports/`.

## 7. Links to other modules

- **Calls:**
  - Identity: `UserAdmin` to create and deactivate accounts (no escalation), `PasswordLinks` for setup codes
  - Licensing: the seats
  - Customisation: `FieldRules`
  - Academic Structure
  - Audit: `AuditRecorder::withMeta`
- **Called by:** Identity, through the `AccessScopeSource` binding (`User::accessScope()`).

## 8. Settings that change its behaviour

- **School config `sign_in.methods`** containing `student_login` turns on student sign-in (off by default).
- **The licence's `seats.students`** sets the seat limit.
- **`identity.passwords.set_link_hours`** (48) sets how long a setup code is valid.
- **Admission numbers are not a setting:** one pattern for every school (`policies.people.admission_no_format` is retired and ignored).

See [configuration.md](../configuration.md).

## 9. Permissions and the rules behind them

**New abilities:**

- `academic.view`, `academic.manage`
- `students.admit`, `students.login_codes`, `guardians.manage`
- `staff.view`, `staff.create`, `staff.draft`, `staff.approve`, `staff.edit`, `staff.deactivate`
- `imports.students`, `imports.staff`

The full matrix is in [permissions.md](../permissions.md). For schools created earlier, run `php artisan identity:sync-roles --with-new-permissions`.

**Fixed rules in code:**

- the seat limit
- no full Aadhaar number in any field
- PEN and APAAR only with consent
- a draft never has an account before approval
- a draft's classes and subjects are only a proposal until the Principal approves; setting them for real needs `academic.manage` (the same ability School setup uses) or `academic.allocate` (the Staff Affairs duty)
- a Staff Affairs holder never changes their own classes and subjects (`allocation_self`), and the duty never sits beside a teacher role (`duty_not_eligible`, checked on a draft's requested roles too); see [permissions.md](../permissions.md) "Staff Affairs"
- approval is checked against the approver's own level
- electives are set with `students.edit` (no new ability): school scope (Clerk, Principal, Chief), wing (the wing's Vice Principal), class (the section's Class Mentor); a subject teacher, who has no `students.edit`, never can
- the subject scope over a student: a compulsory subject in their section, or an elective they take (`SubjectScope` with the student's `elective_keys`)

## 10. How to change it

- **Add a student field:** add it to `Student::$fillable`, the validation in `StudentController`, `StudentRecords::admit()`/`row()`, and the import columns in `Importer`. Then regenerate the client.
- **Add a consent purpose:** add it to `Consent::PURPOSES`.

## 11. Tests that cover it

- [`StudentsTest.php`](../../../backend/tests/Feature/People/StudentsTest.php):
  - admission, siblings sharing a guardian, duplicates
  - seats with the exact message, consent, Aadhaar last 4
  - the Verhoeff check and the refusal in any field (students, staff, nested guardian and custom values)
  - a phone number with +91 is accepted
  - Aadhaar and bank custom fields refused
  - a Class Mentor's limited edit; the office edits and deletes
- [`AccountsTest.php`](../../../backend/tests/Feature/People/AccountsTest.php):
  - a Clerk's draft has no account until the Principal approves; reject; escalation checked
  - student sign-in off by default, then codes valid 48 hours and sign-in with a login name, and refused again when switched off
  - academic structure
- [`ParentLoginsTest.php`](../../../backend/tests/Feature/People/ParentLoginsTest.php):
  - a login for each guardian with a phone at admission, shared by siblings, nothing sent, then sign-in by SMS code seeing exactly those children
  - a teacher who is also a parent keeps one account and gains the Parent role; no staff seat used
  - the office's off stays off until the phone changes; a phone change moves the login
  - switching back on: a reason is required and audited; the Clerk, Principal, Chief and the child's wing's Vice Principal may, another wing's Vice Principal and the mentor may not; it works while automatic logins are off
  - a former staff member's inactive account is never woken; imported students too
  - the school setting off and back on; `people:parent-logins` for existing schools
- [`ImportTest.php`](../../../backend/tests/Feature/People/ImportTest.php):
  - the template
  - **500 students** through the queued dry run, report and commit, each audited under the batch id
  - errors and duplicates; the seat check first and the commit refused; Aadhaar in a cell
  - a staff import with role checks; who may import
- [`StaffAllocationTest.php`](../../../backend/tests/Feature/People/StaffAllocationTest.php): create with classes and subjects (audited); "replaces" in the preview, then the pair moves; a gone section refused with nothing made; a Clerk's draft applied only on approval, as the Principal changed it, or as proposed; checked again at approval; permission refusals; the exact profile edit.
- [`StaffAffairsTest.php`](../../../backend/tests/Feature/People/StaffAffairsTest.php): the seeded duty and its allow-list; the Principal gives it to a Clerk or Staff, never beside a teacher role (also on a new account or draft), a Clerk cannot give it; `identity:sync-roles --with-new-permissions` brings it to an existing school; the holder allocates from the profile and School setup (audited, the teacher, a replaced teacher and the Principal notified); only the Class Mentor of a section, nothing else in setup; refused for their own record as receiver or loser on every path; a Clerk without the duty refused; the Principal's `academic.manage` unchanged and silent.
- [`AdmissionNumbersTest.php`](../../../backend/tests/Feature/People/AdmissionNumbersTest.php): the short code and pattern; every admission numbered, a retired format setting ignored and still valid; restart at 0001 each academic year; two clerks get different numbers; the atomic counter and a rolled-back number; taken numbers skipped (recycle bin too); a typed number refused on admission and a change refused on edit; an import keeping old numbers (uniqueness against the file, the school and the recycle bin, any letter case) with blank rows numbered; login names from automatic and imported numbers (an `s` in front of a leading digit, `_2` on a clash) and sign-in with them.
- [`ScopeResolverTest.php`](../../../backend/tests/Feature/People/ScopeResolverTest.php): one test per resolver, from records.
- [`ElectivesTest.php`](../../../backend/tests/Feature/People/ElectivesTest.php): the mentor, Clerk, Principal and wing VP set electives (section screen and profile), a subject teacher and another section's mentor cannot; only offered electives and the section's own students; an elective teacher's list, search and command palette hold only takers, and guessed ids (profile, attendance, results) are refused; the period register of an elective lists only takers for everyone and its % counts only their periods; the elective markbook and its marks; report cards carry only the student's own electives and the elective teacher sees only takers' cards; PTM booking and slot notices only for the child's own teachers. Vitest: [`electives.test.tsx`](../../../frontend/src/features/people/electives.test.tsx).
- [`DemoSchoolSeederTest.php`](../../../backend/tests/Feature/People/DemoSchoolSeederTest.php): loads; every role signs in; refuses outside local and testing.

## 12. Decisions and limits

[decisions/0011-people-privacy-and-imports.md](../decisions/0011-people-privacy-and-imports.md).

**Limits:**

- One sheet per file, 5,000 rows.
- Staff without email or phone get a setup code that the importer does not see; send one again from the user list.
- The Principal's merge tool for duplicates is a later phase.

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-27 | 0 | Page created from the template | Phase 0 starts the Application Report |
| 2026-11-27 | 2 | Module built | Phase 2 items 2, 3 and 7 with the owner's rules 1–8 |
| 2026-11-27 | 2 | Seats moved to `Licensing\Domain\Seats` with a staff limit; the staff import report shows the staff seat check first | The owner's seat rule |
| 2026-11-27 | Session 2 | Sensitive custom values are sealed on write and masked in `row()`; `GET /students/{id}` adds `sensitive_values` (`StudentRecords::revealed()`) for those who may fill the field. Demo school: the Clerk is also the Attendance Officer, with one approved and one pending holiday | Encryption of sensitive fields ([customisation.md](customisation.md)); Phase 4 demo data |
| 2026-11-28 | 7–8 | `Families::users()` (guardian and student accounts of students) for card and fee notifications. The full-Aadhaar guard skips record ids (24-hex ids, ULIDs) | A random id sometimes held a 12-digit run passing the checksum, refusing requests at random |
| 2026-11-28 | 9 | Consent counts only when the parent gives it from their own account (`method: parent_account`); the office cannot record one (`consent_parent_only`); PEN/APAAR only after it (also not by import); old office ticks show `needs_parent`; import and dry-run reports carry the export watermark | Owner's DPDP rule (decision 0017) |
| 2026-11-29 | Session 7 | Classes and subjects on Add staff and the staff profile (`TeacherAllocations`; Clerk drafts carry a proposal applied on approval); admission numbers always automatic in one fixed pattern, `<short code>/<year>/<4 digits>` (`AdmissionNumbers`, `admission_counters`), never typed on the admit screen or changed; an import may keep old numbers, blank ones automatic; login names valid for any number | Owner's requests A and F |
| 2026-11-29 | Session 7 | Staff Affairs duty: `PUT /staff/{id}/allocation` (and allocations on create/approve) also take `academic.allocate`; never the holder's own record; the teachers concerned and the Principal notified; the duty can't be requested beside a teacher role, even on a draft; Add staff offers the duty, the profile shows classes and subjects to holders | Owner's request: a Staff Affairs duty for teacher allocation |
