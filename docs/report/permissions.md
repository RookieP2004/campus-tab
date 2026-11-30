# Permissions

> Built in **Phase 1 part B**. Source of truth: [`backend/config/permissions.php`](../../backend/config/permissions.php) (catalogue, default roles, duty allow-lists). The intended matrix is "Permission matrix" in [`docs/BLUEPRINT.md`](../BLUEPRINT.md); this page is the matrix **as coded**.

## How a check works

1. **The form.** A permission is `module.action:scope`, for example `marks.enter:subject`. Scopes, widest first: `school` > `wing` > `class` > `subject` > `own`. `child` (a parent's children) is covered only by itself or by `school`.
2. **The route** names the ability: `permission:users.view`. The user must hold it at some scope, or the answer is `403 permission_denied`.
3. **The Policy** checks the record (`AccessControl::allows($user, $ability, $record)`) through the scope resolvers, and the level rule where people are involved.
4. **Sensitive routes** also name `step-up:<action>`.
5. **The front end** reads `GET /me` → `permissions` to hide what the user can't do. Hiding is never the protection; [`RoutePermissionTest`](../../backend/tests/Feature/Identity/RoutePermissionTest.php) fails if any route lacks a server-side check.

## Rules fixed in code (not settings)

- **No escalation.** You act only on people and roles below your level, and grant only permissions you hold, at the same or a narrower scope. A Chief may act on other Chiefs. The Chief role's permissions can't be edited.
- **The last Chief** can't be deactivated or lose the role. Adding or removing a Chief is a security event in the audit log; Phase 3 notifications will also alert the other Chiefs.
- **Only known strings.** Any permission string not in the catalogue is refused, so no setting can create a new power. There is no ability to change a locked mark: that happens only through a correction the Principal approves from their own account (Phase 6).
- **Duties** (no level; the Principal gives them) hold only their allow-list:
  - **Fee Collector:** `fees.*`.
  - **Attendance Officer:** `staff_attendance.enter`, `staff_attendance.view`. The Principal gives it, usually to the Clerk (as with Fee Collector). **Phase 4 rule, coded:** nobody can enter their own attendance by hand, through this duty or any role, and a manual entry is only for someone below the person's level (`Authority::outranks`, the same check as user management).
  - **Staff Affairs:** `academic.view`, `academic.allocate`, `staff.view`. The Principal gives it to a Clerk or other non-teaching staff. **Rules, coded:** it can't sit beside a teacher role (Class Mentor or Subject Teacher), checked on the whole role set when an account is made, a draft is sent or roles change (`duty_not_eligible`, `UserAdmin::assertDutyEligible`); the holder never changes their own classes and subjects, as the teacher who gets them or the one who loses them (`allocation_self`, `AllocationRights`). See "Staff Affairs" below.
- **"Delete staff" means deactivate:** the account goes to the recycle bin, and only the Chief can purge, after 30 days.
- **Support agents** hold only their grant's permissions. They can never touch support grants, purge, edit roles or a user's roles, export, unlock marks, approve corrections, or do any step-up action.
- **Fee records are append-only**; reversals instead of edits (Phase 8).
- **A teacher reaches only their own students (decision 0021).** The `subject` scope over a student is a compulsory subject taught in the student's section, or an elective the student takes (`SubjectScope` compares the teacher's `elective_sections` with the student's `elective_keys`). Section-level records (a timetable, a register's existence) still go by "teaches any subject there". Lists and registers use `People\Domain\Electives::reach`/`only`, so an elective's teacher sees only its takers in the student list, search, attendance registers and reports, the markbook, results, report cards and PTM. Electives are set with `students.edit` (Clerk, Principal and Chief at school scope, the wing's VP, the section's Class Mentor); no new ability.

## Phase 2 abilities (as coded)

| Ability | Chief | Principal | Vice Principal | Clerk | Class Mentor | Subject T. |
| --- | --- | --- | --- | --- | --- | --- |
| `academic.view` (years, classes, sections, subjects, assignments) | School | School | School | School | School | School |
| `academic.manage` | School | School | — | — | — | — |
| `students.view` | School | School | Wing | School | Class | Subj |
| `students.edit` | School | School | Wing | School | Class (roll number and own columns only) | — |
| `students.admit` (create, import, delete) | School | School | — | School | — | — |
| `students.login_codes` (student setup codes) | School | School | Wing | — | Class | — |
| `guardians.manage` (guardians; turning a guardian's automatic parent login off) | School | School | — | School | — | — |
| `guardians.parent_login` (switching a turned-off parent login back on, with a reason; audited `parent_login.switched_on`) | School | School | Wing | School | — | — |
| `staff.view` | School | School | School | School | — | — |
| `staff.create` (with the account, at once) | School | School | — | — | — | — |
| `staff.draft` (draft for the Principal) | — | — | — | School | — | — |
| `staff.approve` · `staff.edit` · `staff.deactivate` | School | School | — | — | — | — |
| `imports.students` | School | School | — | School | — | — |
| `imports.staff` | School | School | — | — | — | — |
| `custom_fields.manage` | School | School | Wing | — (`custom_fields.clerical`) | Class | Subj |

- **Parents** hold `students.view:child`; **students** hold `students.view:own`.
- **Scope facts come from records** (decision 0011):
  - **child:** guardians linked to the account
  - **class:** sections where the person's staff record is the Class Mentor
  - **subject:** teaching assignments
  - **wing:** the staff record's wings
- **Existing schools** get these with `php artisan identity:sync-roles --with-new-permissions`.

## Phase 3 and 4 abilities (as coded)

Phase 3 (notices) uses `notices.send` and `notices.view`, already in the catalogue; the audience rules are in [modules/communication.md](modules/communication.md). The dashboard, search and notification routes are self-service and need no ability.

Phase 4 adds the calendar abilities and gives the staff-attendance abilities to more roles:

| Ability | Chief | Principal | Vice Principal | Clerk | Class Mentor | Subject T. | Staff | Parent | Student | Attendance Officer (duty) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `attendance.view` | School | School | Wing | School | Class | Subj | — | Child | Own | — |
| `attendance.mark` | School | School | Wing | — (marks any period as the office, through `attendance.edit_after_window`) | Class (daily mode; in period mode only an uncovered period) | Subj (period mode: their timetabled or covered periods) | — | — | — | — |
| `attendance.edit_after_window` (late edits, old late entries) | School | School | Wing | School | — | — | — | — | — | — |
| `staff_attendance.mark` (own check-in) | Own | — (nobody takes the Principal's attendance) | Own | Own | Own | Own | Own | — | — | — |
| `staff_attendance.view` | School | School | — | School | — | — | — | — | — | School |
| `staff_attendance.manage` (QR screen, biometric import) | School | School | — | School | — | — | — | — | — | — |
| `staff_attendance.enter` (manual entry for someone below you) | School | School | School | — | — | — | — | — | — | School |
| `calendar.view` | School | School | School | School | School | School | School | School | School | — |
| `calendar.manage` (keep the calendar) | School | — | — | School | — | — | — | — | — | — |
| `calendar.approve` | School | School | — | — | — | — | — | — | — | — |

- **Existing schools** get these with `php artisan identity:sync-roles --with-new-permissions`.
- **Fixed rules in code:** see [modules/attendance.md](modules/attendance.md), section 9.
- **Period mode (decision 0020):** a period is marked by its timetabled subject teacher or the arranged substitute; the Class Mentor only when nobody covers it; the office (Clerk, the wing's Vice Principal, Principal, Chief) always. The role key stays `class_teacher`; people read "Class Mentor".

## Phase 5 abilities (leave)

| Ability | Chief | Principal | Vice Principal | Clerk | Class Mentor | Subject T. | Staff | Parent |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `leave.apply` | Own | Own | Own | Own | Own | Own | Own | — |
| `leave.view` (who is away; never type or reason) | School | School | School | School | School | School | School | — |
| `leave.manage_types` (new) | — | School | — | — | — | — | — | — |
| `leave.delegate` (new) | — | School | — | — | — | — | — | — |
| `leave.verify` (stage 1) | — | — | — | School | — | — | — | — |
| `leave.fast_track` | — | School | Wing | — | — | — | — | — |
| `leave.decide` (final; also the Chief's own leave) | — | School | Wing (their stage) | — | — | — | — | — |
| `leave.decide_principal` (the Principal's own leave) | School | — | — | — | — | — | — | — |
| `student_leave.apply` | — | — | — | — | — | — | — | Child |
| `student_leave.approve` | School | School | Wing | — | Class | — | — | — |

- **Fixed rules in code:** nobody decides their own leave; own-leave routing (Clerk or Vice Principal → Principal, Principal → Chief, Chief → Principal); a delegate never decides for anyone at or above their level; `clerk_can_reject` is the Chief's switch. See [modules/leave.md](modules/leave.md).
- **Existing schools** get the new abilities with `php artisan identity:sync-roles --with-new-permissions`.

## Phase 6 abilities (tests and marks)

The abilities were in the catalogue from Phase 1; Phase 6 uses them, with two changes:

- **`marks.unlock` is retired** (no unlock; a locked mark changes only through a correction). `identity:sync-roles --with-new-permissions` removes it from stored roles.
- **The Principal gets `marks.correction_request:school`**, so they can raise a correction too; approving their own is a separate MFA step and is flagged to the Chief.
- `marks.enter:class` counts only when the school sets `policies.marks.class_teacher_can_enter`.

The full table is in [modules/assessment.md](modules/assessment.md), section 9.

## Step-up actions (`config/identity.php`)

| Action | Routes now | Valid for |
| --- | --- | --- |
| `role_edit` | `POST /roles`, `PUT /roles/{name}`, `PUT /users/{id}/roles` | 10 minutes on that device |
| `permanent_delete` | `DELETE /recycle-bin/{type}/{id}` | 10 minutes |
| `support_grant` | `POST /support-grants` | 10 minutes |
| `mfa_reset` | `POST /users/{id}/mfa-reset` | 10 minutes |
| `export` | (Phase 2 and later exports) | 10 minutes |
| `marks_correction_approve` | `POST /corrections/{id}/approve` (the Principal; a self-raised correction needs a code newer than the request) | 10 minutes |

| `fees_adjust_approve` | `POST /fees/adjustments/{id}/approve` (rebate, waiver, fine waiver, refund, scholarship, carry-forward; never the proposer) | 10 minutes |
| `receipt_cancel_approve` | `POST /fees/cancellations/{id}/approve` (never whoever requested or proposed it) | 10 minutes |
| `fees_carry_forward` | `POST /promotions/carry-forward` (the year-end wizard's one approval for every unpaid balance) | 10 minutes |

`export` now also guards `GET /fees/reports/{type}/export` (audited as `fees.report_exported`). `marks_unlock` was removed in Phase 6 (owner's decision: there is no unlock).

## Phase 7 and 8 abilities

- **Report cards:** `report_templates.manage` (Chief, Principal), `report_cards.reissue` (Principal; the code also requires the Principal role), `year.promote` (Chief, Principal).
- **Fees:** the blueprint's "Who can do what" table, as listed in [modules/fees.md](modules/fees.md) section 9, plus **`fees.closing_confirm`** (Chief, Principal, Clerk), new because the matrix names who confirms a day-end closing but had no right for it. Separation of duty is checked in code: no one approves their own adjustment or cancellation, no collector confirms their own closing, and a Clerk's closing is confirmed only by the Principal or the Chief.
- Existing schools: `php artisan identity:sync-roles --with-new-permissions`.

## Phase 9 abilities (privacy, DPDP)

| Ability | Scopes | Default holders | What it allows |
| --- | --- | --- | --- |
| `privacy.self` | own, child | everyone (parents: child) | Own Privacy page: notice, grievance contact, own requests; a parent's consents for their children |
| `privacy.notices` | school | Chief | Draft and publish privacy notice versions |
| `privacy.requests` | school | Chief, Principal | The data-requests inbox; the access copy (step-up `export`) |
| `privacy.erase` | school | Chief | Erase a child's details for an open erasure request (step-up `permanent_delete`, typed admission number) |
| `privacy.retention` | school | Chief | Retention dry runs; confirming one deletes (step-up `permanent_delete`) |
| `privacy.incidents` | school | Chief, Principal | The incident log |

Rule fixed in code: a consent counts only when the parent gives it from their own account (decision 0017). Existing schools: `php artisan identity:sync-roles --with-new-permissions`.

## Scheduling abilities (v1.5)

Each needs its module switched on (`module:timetable`, `events`, `ptm`, `exam_schedule`). See [decision 0018](decisions/0018-scheduling-modules.md).

| Ability | Chief | Principal | Vice Principal | Clerk | Class Mentor | Subject T. | Staff | Parent | Student |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `timetable.view` | School | School | Wing, Own | School | Class, Subj, Own | Subj, Own | — | Child | Own |
| `timetable.manage` (drafts) | School | School | Wing | School | — | — | — | — | — |
| `timetable.publish` | School | School | Wing | — | — | — | — | — | — |
| `timetable.arrange` (substitutes) | School | School | Wing | School | — | — | — | — | — |
| `timetable.reports` | School | School | Wing | School | Own | Own | — | — | — |
| `events.view` | School | School | School | School | Own | Own | Own | Own | Own |
| `events.manage` | School | School | — | School | — | — | — | — | — |
| `events.approve` (closes the school) | School | School | — | — | — | — | — | — | — |
| `ptm.manage` | School | School | — | School | — | — | — | — | — |
| `ptm.slots` | — | — | Own | — | Own | Own | — | — | — |
| `ptm.book` | — | — | — | — | — | — | — | Child | — |
| `ptm.summary` | School | School | Wing | — | — | — | — | — | — |
| `datesheet.manage` | School | School | — | School | — | — | — | — | — |
| `datesheet.view` | School | School | Wing | School | Class | Subj | — | Child | Own |
| `invigilation.assign` | School | School | — | School | — | — | — | — | — |
| `invigilation.view` | School | School | Own | School | Own | Own | — | — | — |

Rules in code: a slot's teacher must hold that teaching assignment; nobody on approved leave gets a substitute period or a duty; in period mode a subject teacher marks only their timetabled or covered periods; a parent books only for their own child with that child's teacher. Existing schools get these with `php artisan identity:sync-roles --with-new-permissions`.

## Staff Affairs (teachers' classes and subjects)

A duty for changing any teacher's Class Mentor section and subject-section pairs without the rest of School setup.

| Ability | Chief | Principal | Staff Affairs (duty) | Everyone else |
| --- | --- | --- | --- | --- |
| `academic.allocate` (Class Mentor sections, teaching assignments) | School | School | School | — |

The duty also holds `academic.view:school` and `staff.view:school`, so a non-teaching Staff holder can open the staff list, profiles and School setup.

| Route | Permission |
| --- | --- |
| `PUT /staff/{id}/allocation` | `academic.manage` or `academic.allocate` |
| `POST /teaching-assignments`, `DELETE /teaching-assignments/{id}` | `academic.manage` or `academic.allocate` |
| `PATCH /sections/{id}` | `academic.manage` or `academic.allocate`; with only `academic.allocate` the body may hold `class_teacher_id` alone (Policy `allocate` versus `manage`) |
| `POST /staff/allocation-preview` | `academic.view` (unchanged) |

Rules in code ([`AllocationRights`](../../backend/app/Modules/AcademicStructure/Domain/AllocationRights.php)):

- **Never their own.** Someone allocating with `academic.allocate` but not `academic.manage`, or anyone holding the duty, is refused (`allocation_self`, 403) when their own staff record would get or lose a Class Mentor section or a subject-section pair, on every path above: the profile, School setup (new sections included), `POST /staff` with an allocation and approving a draft.
- **No reach upwards.** Without `academic.manage`, nobody changes the classes and subjects of an account above teacher level (Clerk, Vice Principal, Principal, Chief, or a custom role above level 50) that they do not outrank (`allocation_outranked`, 403).
- **Never beside a teacher role.** Staff Affairs is refused beside Class Mentor, Subject Teacher or any role holding a class- or subject-scoped permission (`duty_not_eligible`, 422), and a role cannot be given such a permission while someone holds it with the duty.
- **Told and audited.** The Section and TeachingAssignment models audit every change. A change made under the rule notifies each teacher concerned (including one who was replaced) and every active Principal, in the app, type `academic.allocation`; push and email carry only the generic text. Changes by the Chief or Principal through `academic.manage` send nothing, as before.
- **New staff still need the Principal.** The duty does not include `staff.draft` or `staff.create`; a Clerk holder drafts as any Clerk does, with a proposed allocation that applies when the Principal approves.

Existing schools get the duty and the Chief's and Principal's new ability with `php artisan identity:sync-roles --with-new-permissions`.

## Default roles as coded

Levels: Chief 90, Principal 80, Vice Principal 70, Clerk 60, Class Mentor 50, Subject Teacher 40, Staff 30, Parent 20, Student 10. Duties have no level. MFA is required from level 60.

| Role | Permissions (Phase 1 ones in bold; the rest are used by later phases) |
| --- | --- |
| Chief | **config.view, config.edit, config.edit_policies, roles.view, roles.edit, users.view, users.create, users.edit_roles, users.deactivate, users.unlock, users.send_password_link, users.reset_mfa, records.restore, records.purge, audit.view, support.view, support.grant** (all `:school`); export.bulk; students.view/edit; attendance.view/mark/edit_after_window; staff_attendance.manage; leave.apply:own; leave.decide_principal; student_leave.approve; assessment.scheme; exams.schedule; tests.create; marks.enter/verify/lock/unlock/correction_request; results.publish/view; remarks.edit; custom_fields.manage; notices.send/view; fees.gateway_view/gateway_edit/setup/collect/adjust/receipt_cancel/dues_view/reports (all `:school` unless shown) |
| Principal | **config.view, config.edit_policies, roles.view, users.view, users.create, users.edit_roles, users.deactivate, users.unlock, users.send_password_link, users.reset_mfa, records.restore, audit.view_academic** (`:school`), **audit.view:own**; export.academic; students, attendance, staff attendance as the Chief; leave.apply:own, leave.fast_track, leave.decide, student_leave.approve; assessment.scheme; exams.schedule; tests.create; marks.enter/verify/lock/unlock; **marks.correction_approve**; results.publish/view; remarks.edit; custom_fields.manage; notices.send/view; fees.gateway_view/setup/collect/adjust_approve/receipt_cancel_approve/dues_view/reports |
| Vice Principal | **users.view:school, audit.view:own**; students.view/edit, attendance.view/mark/edit_after_window, leave.fast_track/decide, student_leave.approve, tests.create, marks.enter/verify/lock, results.publish, remarks.edit, custom_fields.manage, notices.send (all `:wing`); leave.apply:own; notices.view:school |
| Clerk | **users.view:school, users.draft:school, audit.view:own**; export.lists; students.view/edit; attendance.view/correct/edit_after_window; staff_attendance.manage; leave.apply:own; leave.verify; assessment.setup; exams.schedule; tests.create; marks.enter/lock/correction_request; custom_fields.clerical; notices.send/view; fees.setup/collect/adjust_propose/receipt_cancel_propose/dues_view/reports |
| Class Mentor | students.view/edit, attendance.view/mark/request_edit, student_leave.approve, tests.create, marks.enter/verify/correction_request, remarks.edit, custom_fields.manage, notices.send, export.class_list, fees.dues_view (all `:class`); staff_attendance.mark:own, leave.apply:own, notices.view:own |
| Subject Teacher | students.view, attendance.view/mark/request_edit, tests.create, marks.enter/correction_request, remarks.edit, custom_fields.manage, notices.send (all `:subject`); staff_attendance.mark:own, leave.apply:own, notices.view:own |
| Staff | staff_attendance.mark:own, leave.apply:own, notices.view:own |
| Parent | students.view, students.request_edit, attendance.view, student_leave.apply, results.view, export.own_data, fees.dues_view, fees.pay_online (all `:child`); notices.view:own |
| Student | students.view, attendance.view, results.view, notices.view, export.own_data (all `:own`) |
| Fee Collector (duty) | fees.collect:school, fees.receipt_cancel_request:school, fees.dues_view:school, fees.reports:own |
| Attendance Officer (duty) | staff_attendance.enter:school, staff_attendance.view:school |
| Staff Affairs (duty) | academic.view:school, academic.allocate:school, staff.view:school |

Phase 4 added `calendar.*`, `staff_attendance.enter`, `staff_attendance.view` and `staff_attendance.mark:own` to these roles as shown in "Phase 3 and 4 abilities" above; `calendar.view:school` reaches every level role.

The Chief can edit any role except Chief (within the rules above) and add custom roles below their own level. Existing schools get new system roles with `php artisan identity:sync-roles`.

## Where each Phase 1 rule lives

| Rule | Where |
| --- | --- |
| School config view and edit by section | [`SchoolConfigPolicy`](../../backend/app/Modules/Tenancy/Policies/SchoolConfigPolicy.php): `config.edit` any path; `config.edit_policies` only `policies.attendance|leave|marks|fees|timetable|ptm|exam_schedule` and `academic` |
| Staff accounts | [`UserPolicy`](../../backend/app/Modules/Identity/Policies/UserPolicy.php), [`UserAdmin`](../../backend/app/Modules/Identity/Domain/UserAdmin.php), [`Authority`](../../backend/app/Modules/Identity/Domain/Authority.php) |
| Roles and the matrix | [`RolePolicy`](../../backend/app/Modules/Identity/Policies/RolePolicy.php), [`RoleAdmin`](../../backend/app/Modules/Identity/Domain/RoleAdmin.php) |
| Support grants | [`SupportGrantPolicy`](../../backend/app/Modules/Identity/Policies/SupportGrantPolicy.php), [`SupportAccess`](../../backend/app/Modules/Identity/Domain/SupportAccess.php) |
| Audit log and recycle bin | gates in [`AuditServiceProvider`](../../backend/app/Modules/Audit/AuditServiceProvider.php), [`AuditLogController`](../../backend/app/Modules/Audit/Http/Controllers/AuditLogController.php), [`RecycleBin`](../../backend/app/Modules/Audit/Domain/RecycleBin.php) |
| MFA required, enrol-only sessions | middleware `mfa.enrolled` |
| School data only for its own users | middleware `tenant`, `BelongsToTenant` |
| Read-only licence | middleware `licence` (account safety routes exempt) |
| Module not licensed | middleware `module:<name>` |
| Notice audiences | [`NoticeAudience`](../../backend/app/Modules/Communication/Domain/NoticeAudience.php) |
| Registers, late entries, edit window | [`AttendancePolicy`](../../backend/app/Modules/Attendance/Policies/AttendancePolicy.php), [`AttendanceRegister::rules`](../../backend/app/Modules/Attendance/Domain/AttendanceRegister.php) |
| Manual staff attendance | [`StaffAttendanceService::manual`](../../backend/app/Modules/Attendance/Domain/StaffAttendanceService.php) with [`Authority::outranks`](../../backend/app/Modules/Identity/Domain/Authority.php) |
| Dashboard cards | each provider in [`Dashboard/Domain/Cards/`](../../backend/app/Modules/Dashboard/Domain/Cards/) |
| Staff Affairs: who may allocate, never their own, notices | [`AcademicStructurePolicy::allocate`](../../backend/app/Modules/AcademicStructure/Policies/AcademicStructurePolicy.php), [`AllocationRights`](../../backend/app/Modules/AcademicStructure/Domain/AllocationRights.php); not beside a teacher role: [`UserAdmin::assertDutyEligible`](../../backend/app/Modules/Identity/Domain/UserAdmin.php) |
