# Load the demo school and sign in as each role

The demo school is **Sunrise Public School, Bhopal (CBSE)**, school code **`SUNRISE-BPL`**, year 2026-27. Every name, phone number and email below is made up (taken from the screen designs in `docs/design/`).

## Load it

```bash
cd infra
docker compose exec api php artisan migrate
docker compose exec api php artisan db:seed --class=DemoSchoolSeeder
```

It runs only when `APP_ENV` is `local` or `testing`, and refuses anywhere else. Running it again changes nothing.

## Sign in

Open http://127.0.0.1:5173, enter the school code `SUNRISE-BPL`, then sign in with a login below.

**Every demo account has the same development password: `sunrise-demo-2026`.** This is the one exception to the rule that nobody else knows a person's password, and it exists only in local and test databases.

Clerk and above (and anyone with a teacher role, if they choose) **set up an authenticator app at the first sign-in**, then sign in with a 6-digit code every time.

| Role | Person | Login | Staff number | MFA |
| --- | --- | --- | --- | --- |
| Chief Admin | Vikram Malviya | `chief@sunrise.test` | `SPS-001` | set up at first sign-in |
| Principal | Dr. Meera Iyer | `principal@sunrise.test` | `SPS-002` | set up at first sign-in |
| Vice Principal (Primary wing) | Kavita Joshi | `vp.primary@sunrise.test` | `SPS-003` | set up at first sign-in |
| Clerk | Ramesh Kumar | `clerk@sunrise.test` | `SPS-004` | set up at first sign-in |
| Class Mentor 7-B (also teaches Maths) | Anjali Verma | `anjali.verma@sunrise.test` | `SPS-005` | optional |
| Class Mentor 8-A (also teaches English) | Pooja Saxena | `pooja.saxena@sunrise.test` | `SPS-006` | optional |
| Class Mentor 3-A | Priya Nair | `priya.nair@sunrise.test` | `SPS-009` | optional |
| Subject teacher (Science 7-B, 8-A, 8-B) | Rakesh Sharma | `rakesh.sharma@sunrise.test` | `SPS-007` | optional |
| Subject teacher (Hindi) | Sunita Rao | `sunita.rao@sunrise.test` | `SPS-008` | optional |
| Subject teacher (PE) | Deepak Yadav | `deepak.yadav@sunrise.test` | `SPS-010` | optional |
| Staff (duties: Fee Collector, Staff Affairs) | Kamla Devi | `kamla.devi@sunrise.test` | `SPS-011` | optional |
| Parent of Aarav (7-B) and Riya (3-A) | Suresh Patel | `parent@sunrise.test` with the password, **or** "Parent? Sign in with a code" with phone `9800000001` (the SMS code is in `backend/storage/logs/laravel.log`) | none | none |
| Student | Aarav Patel (7-B) | login name `sps20260002` | none | none |

## The platform console

The console is our team's own app at **http://127.0.0.1:5174** (no school code). The demo has no console account: make one with

```bash
docker compose exec api php artisan platform:create-admin "Demo Admin" admin@campustab.test
```

Open the set-password email in Mailpit (http://127.0.0.1:8025): the link opens http://127.0.0.1:5174/set-password. Choose a password, sign in at http://127.0.0.1:5174/sign-in and set up an authenticator. A link that has expired or still points at 5173 is sent again with `php artisan platform:create-admin --resend admin@campustab.test`. http://127.0.0.1:5173/console is "page not found".

## What to look at

- **Anjali Verma** sees only 7-B, including her class-only column *Seat row*.
- **Rakesh Sharma** teaches Science in 7-B but does not see *Seat row*.
- **Dr. Meera Iyer** sees every class and both custom columns (*House* is school-wide).
- **Kavita Joshi** sees only the primary wing (3-A).
- **Suresh Patel** sees exactly his two children.
- **Ramesh Kumar** can admit students, import them, and draft staff for the Principal to approve. He is also the **Attendance Officer**, so he can enter a teacher's or staff member's check-in by hand (never his own), and he keeps the holiday calendar: Christmas (25 December 2026) is approved, Republic Day (26 January 2027) waits for Dr. Meera Iyer's approval.
- **Student sign-in** is switched on in the demo school, so Anjali can print setup codes for 7-B.

## Leave (Phase 5)

The seeder adds the starter leave types (casual, sick, earned, duty, leave without pay) and three requests, made through the real workflow with dates counted from the day you seed:

- **Anjali Verma**'s casual leave, verified by Ramesh Kumar and **waiting for Dr. Meera Iyer** in `/approvals`.
- **Sunita Rao**'s sick leave, **with the Clerk**. Ramesh sees it in his inbox; Dr. Meera Iyer sees it flagged "You can fast-track".
- **Kamla Devi**'s casual leave for **today**, approved: she shows as away on the dashboard and the leave calendar, and her staff attendance shows On leave.

A school made before Phase 5 needs `php artisan identity:sync-roles --with-new-permissions` and `php artisan leave:seed-types --school=SUNRISE-BPL`.

## Tests and marks (Phase 6)

`DemoMarksSeeder` (run by `DemoSchoolSeeder`, or on its own for a school made before Phase 6: `php artisan db:seed --class=DemoMarksSeeder`):

- **Unit Test 1:** 7-B Mathematics (Anjali Verma) and 7-B Science (Rakesh Sharma) are entered, verified, locked and published. Suresh Patel sees Aarav's marks under **Results**.
- **A correction is waiting:** Rakesh Sharma asked to change the first 7-B student's Science mark by 4. Dr. Meera Iyer approves it in `/approvals` with a fresh authenticator code and a typed reason.
- **Unit Test 2:** 8-A Science is open with 9 of 12 marks in (the markbook design), and 8-A English is open and empty. Rakesh Sharma enters the rest at `/tests`.

## Report cards (Phase 7)

`DemoReportsSeeder` (run by `DemoSchoolSeeder`, or `php artisan db:seed --class=DemoReportsSeeder`; start `docker compose up -d gotenberg` first for the PDF):

- An active CBSE-style scheme for Classes 6 to 8 and a **Half-yearly exam** (Term 1) for 7-B Mathematics and Science, locked.
- A template from the CBSE I–VIII preset, and 7-B's cards made. Anjali Verma wrote the class remark on the first two; the first card is **published** with its PDF and QR code.
- Dr. Meera Iyer reviews and publishes the rest at `/report-cards`, and can re-issue the published one with a reason. Suresh Patel sees Aarav's card under **Results → Report cards** if Aarav's is the published one.

## Fees (Phase 8)

`DemoFeesSeeder` (run by `DemoSchoolSeeder`, or `php artisan db:seed --class=DemoFeesSeeder`):

- Heads Tuition, Annual charges, Transport, Exam; one plan for every class with four quarters, a ₹50 late fine after 5 days and a 10% sibling discount on tuition (Aarav and Riya are siblings). Dues raised up to today.
- **Kamla Devi** has the Fee Collector duty and one cash payment today; **Ramesh Kumar** took two counter UPI payments for Aarav. Both can close their day at `/fees/closings`; Ramesh's own closing is confirmed by Dr. Meera Iyer.
- A **waiver** Ramesh proposed waits for Dr. Meera Iyer in `/approvals` (step-up).
- The **local test gateway** is on: Suresh Patel presses **Pay now** at `/fees`, chooses **Pay** in the test checkout, and the dues turn Paid when the signed webhook arrives (the `horizon` container sends it).

## Year-end dues and privacy (Phase 9)

`DemoPrivacySeeder` (run by `DemoSchoolSeeder`, or `php artisan db:seed --class=DemoPrivacySeeder` for a school seeded earlier):

- A **sample privacy notice**, version 1 (marked as sample text that needs a legal review), and the grievance contact *Anita Desai, privacy@sunrise.test* on the school profile.
- **Suresh Patel** has said yes to keeping Aarav's PEN and no to public photos, from his own account (Account menu → **Privacy**).
- An **access request** from Suresh Patel about Riya waits in **Privacy office → Requests** for Vikram Malviya (Chief) or Dr. Meera Iyer (Principal).

What to try:

- As **Dr. Meera Iyer**: **Report cards → Year-end promotion**, preview 2026-27 → 2027-28. Step 3 lists everyone who still owes fees; **Apply** stays off until you approve the list with a code. (Applying really closes the demo year: reload the demo school afterwards with `docker compose down -v`.)
- As **Suresh Patel**: **Privacy**: read the notice, change a consent, send a request.
- As **Ramesh Kumar** (Clerk): a student's **IDs** tab: PEN is open only for Aarav (his parent said yes); Riya's waits for the parent.
- As **Vikram Malviya** (Chief): **Privacy office → Retention**: make a dry run (nothing is deleted), and **Incidents**.

## Scheduling (v1.5)

`DemoSchedulingSeeder` (run by `DemoSchoolSeeder`). The four scheduling modules (`timetable`, `events`, `ptm`, `exam_schedule`) are in the demo licence and switched on.

**A demo school made before scheduling** needs, in this order:

1. The licence amended to include the modules: Platform console (http://127.0.0.1:5174) → the school → **Change plan, seats or modules**, tick the four modules.
2. As Vikram Malviya (Chief): **School settings → Modules**, switch them on, Save.
3. `docker compose exec api php artisan identity:sync-roles SUNRISE-BPL --with-new-permissions`
4. `docker compose exec api php artisan db:seed --class=DemoSchedulingSeeder`

### Timetable and substitution

- 7-B's and 8-A's weeks are drafted by **Ramesh Kumar** and published by **Dr. Meera Iyer** from the day you seed, with no clashes. Maths (Anjali Verma) is period 1 in 7-B and period 2 in 8-A; Science (Rakesh Sharma) is the other way round, in the Science Lab.
- **See 7-B's week:** any office account, **Timetable → 7-B → View week**; Anjali Verma also sees it (her class) and **My timetable**; Suresh Patel and Aarav see it under **Timetable**.
- **A clash is refused:** as Ramesh, **Timetable → 8-B → New draft**, put *Science · Rakesh Sharma* in Monday period 1, **Save draft**: "Rakesh Sharma already teaches 8-A (period 1)". Put *Science Lab* as the room of a period where 8-A is in the lab and it is refused too.
- **Substitution:** as Dr. Meera Iyer, **Approvals → Anjali Verma's casual leave → Approve**. The request lists her periods; **Arrange cover** opens the cover screen. **Choose substitute** lists the teachers free in that period (Rakesh is not offered for 7-B period 1 on days he teaches 8-A then; nobody on leave is offered). **Assign** one: they get a notification, the period shows in their **My timetable** and in 7-B's week as "Covered by …", and in **Timetable → Arrangement report**.
- **Bell schedule:** as Dr. Meera Iyer, **Timetable → Bell schedule** (days, times, load limits; a wing can get its own bells).

### School calendar and events

Ramesh Kumar added three events, counted from the day you seed:

- **Class 7 science exhibition** (in 10 days, 10:00–13:00, Main hall), for **Class 7** only. Suresh Patel and Aarav (7-B), Anjali Verma and the other Class 7 teachers see it under **School calendar**; Priya Nair (she teaches only 3-A) does not. **Add to my calendar** downloads an `.ics` file: open it on a phone (or email it to yourself) and it goes into the phone's calendar at the right time.
- **Staff meeting** (in 3 days), for class and subject teachers only.
- **Annual sports day** (in 20 days) closes the school, so it **waits for Dr. Meera Iyer** in **Approvals → Events**. Once she approves it, it is on everyone's calendar and the holiday calendar, and the registers are closed that day.
- Christmas (holiday) and the half-yearly exam dates (for 7-B) appear on the same calendar.

### Parent-teacher meetings

- **Term 2 parent-teacher meeting** for Class 7, a week after you seed (Monday if that falls on a Sunday), 09:00–12:00, created by Dr. Meera Iyer. **Rakesh Sharma** has published 10-minute slots from 09:00 to 10:00, and **Suresh Patel** booked 09:10 for Aarav.
- A second 7-B parent, **Rajesh Mehta** (Kabir Mehta's father), signs in as `parent2@sunrise.test` with the demo password.
- Every other guardian has a parent login too, made as admission makes them (v1.7): they sign in with "Parent? Sign in with a code" and their phone (`97000…`, on the student's Guardians tab).
- **Anjali publishes her slots:** as Anjali Verma, **Parent-teacher meetings → Term 2 … → My time slots**: from 09:00 to 10:30, 10 minutes, **Publish slots**.
- **Two parents can't take the same slot:** as Suresh Patel, book 09:00 with Anjali for Aarav. As Rajesh Mehta, 09:00 is no longer offered for Anjali; if both press at the same moment, the second gets "Someone has just booked this slot". Rakesh's 09:10 is also not offered to him.
- **A booking shows for both:** Suresh sees "Your time: 09:00–09:10" under Anjali; Anjali sees Aarav Patel · 7-B, booked by Suresh Patel. Suresh can **Change time** or **Cancel booking** until 24 hours before.
- Reminders go out 24 hours before (`php artisan ptm:remind`, run hourly by the scheduler). On the day, Anjali marks **Came** or **Did not come**; Dr. Meera Iyer opens **Summary**.

### Exam date sheet and invigilation

- The **Half-yearly exam** (21–30 September, Class 7) has its date sheet, published: Mathematics on 21 September and Science on 23 September, 09:00–12:00, 7-B in Room 7B. **Pooja Saxena** invigilates Mathematics. Suresh Patel and Aarav see it under **Date sheets**.
- **A clash is refused:** as Ramesh Kumar, **Date sheets → Half-yearly exam → Class 7 → Edit dates and rooms**, move Science to 21 September at 10:00, **Save date sheet**: "7-B would sit Science and Mathematics at the same time".
- **No duty for a teacher on leave:** Sunita Rao had approved sick leave on 23 September. On Science, **Invigilator** lists the free teachers, fewest duties first, and Sunita is not among them; the server refuses her even if asked directly ("Sunita Rao is on leave that day"). Nobody gets more than 2 duties in a day, or two rooms at the same time.
- Teachers see their own duties under **Date sheets → My invigilation duties**.

## Attendance by period (v1.7)

The demo school takes attendance **by period** (six periods a day, four on a half day). Load it into a demo school made earlier with `docker compose exec api php artisan db:seed --class=DemoAttendanceSeeder`.

- **Each period's teacher marks it.** As Rakesh Sharma, **Attendance → 7-B**, period 2 (Science) can be saved; period 1 (Mathematics, Anjali's) says "This period has its own teacher". Anjali Verma, 7-B's **Class Mentor**, marks a period only when nobody covers it (no teacher in the timetable, or the teacher on leave with no substitute). Ramesh Kumar and Dr. Meera Iyer can mark any period.
- **The last three school days** in 7-B are marked. The middle one is an approved **half day** (Science exhibition): only periods 1–4 were held, and period 5 can't be opened that day.
- **A bunked class:** Aarav Patel attended periods 1–3 on the first day and missed period 4 (Hindi). Suresh Patel's notifications say "Aarav Patel missed period 4 (Hindi) on …". On the last day Rohit Yadav was absent all day: one "absent" notice, not six.
- **The figures:** **Attendance → Monthly register** for 7-B shows `P` for a full day, `A` for none and the day's % otherwise (Aarav's first day: 83%). A student's % is all periods attended over all periods held; leave and holidays don't count as held. The same % goes on the report card.
- **Sign in with a staff number:** any staff member can type their staff number (for example `SPS-005` or `sps-005` for Anjali Verma) instead of their email.

## Staff Affairs, admission numbers and school codes (v1.7)

- **Kamla Devi holds Staff Affairs.** Signed in as Kamla, **Staff → Anjali Verma → Classes and subjects** lets her change Anjali's Class Mentor section and subject-section pairs; Anjali and Dr. Meera Iyer are notified, and the change is in the audit log. Kamla can never change her own classes (`allocation_self`).
- **Admission numbers are automatic.** As Ramesh Kumar, **Students → Admit a student** has no admission number field; the student gets `SUNRISE/2026/0001` and so on (the part of the school code before the first dash, the session's year, a 4-digit number restarting each year). The seeded students keep their earlier `SPS/2026/…` numbers. Only the Excel import of existing students may keep old numbers.
- **School codes are made by the console.** In the platform console, **Schools → New school** shows a code such as `SPS-BPL-7K3` with **Regenerate**; nobody types it, and it can't change once the school is active. The demo school keeps `SUNRISE-BPL`.
- **An elective:** Computer Science in 7-B (Rakesh Sharma) is taken by the first fifteen students on the roll. As Rakesh, the Computer Science markbook and an elective period's register list only those fifteen; for Science he still sees all of 7-B. Anjali (the Class Mentor), Ramesh and Dr. Meera Iyer set choices on a student's profile or for the whole section at **Students → Electives for this section**.
- **Outside services:** in the platform console, **Integrations** shows each service's driver and which `.env` keys are missing; **Send test** goes only to the signed-in admin. On the server: `docker compose exec api php artisan integrations:check`. Keys: [third-party-keys.md](third-party-keys.md).
