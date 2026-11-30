# Platform console

> Status: **built in Phase 1 part C.** Its own app on its own address since 29 November 2026 ([decision 0019](../decisions/0019-separate-platform-console.md)).

## 1. What it does (plain words, no code)

The console is where the Campus TAB team runs the service. It creates schools, issues licence keys, changes a school's plan, seats and modules, and revokes a licence. In one narrow case it also restores a school's only Chief Admin.

- **Accounts.** Platform admins are made only on the server with `php artisan platform:create-admin`. Nobody can sign up. The new admin gets a one-time link to choose their own password.
- **Sign-in.** It needs the password and an authenticator code every time; the first sign-in sets up the authenticator.
- **Session rules.** These are the same as for school users: browser session cookie only, 15 minutes idle (background requests don't count), 8 hours in total, and remote sign-out.
- **Audit.** Every action goes in the **platform audit log**. Every action on a school also goes in that school's own audit log, so the school sees what we did.
- **No school data.** The console never shows a school's records, only counts. Reading school data still needs the Chief's time-boxed support grant (see [identity-and-access.md](identity-and-access.md)).

### Client records, numbers and alerts (part C additions)

- **Client record per school:**
  - contact person, phone, email, address
  - package name, price (rupees), billing period (monthly, quarterly, half-yearly, yearly), paid-until date, notes
  - a **payment history** entered by hand, append-only: a mistake is put right with a negative correction that must carry a note
  - every change goes in the platform audit log (`client.updated` with before and after, `payment.recorded`)
- **Schools list and school page:**
  - plan, licence state and end date, modules
  - students used / student seats, staff used / staff seats
  - active users in the last 7 and 30 days, last activity, storage used
  - our client fields
  - licence history (issued, renewed, changed, revoked, from the platform audit log)
  - support grants: our agent, scope, times and status, never the Chief's reason
- **Security overview per school, as counts only, with no names or content:**
  - failed sign-ins, lockouts, password resets (links sent and resets done), MFA resets (including sole-Chief recovery), Chief added or removed
  - counted for the last hour, 24 hours, 7 days and 30 days
  - the details stay in the school's own audit log
- **Alerts:**
  - when a metric's count in the last hour reaches its minimum and is at least 5 times its usual hourly rate over the week before, an alert is raised (once per school and metric every 6 hours)
  - every active platform admin gets an email with the counts only
  - alerts are listed and acknowledged in the console
- **Where the numbers come from:**
  - the scheduled job `CollectSchoolStats` (every 15 minutes, the `scheduler` container) works them out **inside each school with `TenantContext::run`** and stores only the numbers in `school_stats`
  - the console reads only those numbers and platform records; it never reads a school's students, marks, fees, users or audit log
  - that still needs an active support grant from the Chief (a test checks that a console session opens none of them)
  - "Refresh numbers" or `php artisan platform:collect-stats [CODE]` runs the job now
- **Renewing** (a later last valid day), or changing seats, plan or modules, takes effect at once, because every request reads the current licence. It is recorded in both the platform audit log and the school's own (`platform.licence.renewed` / `platform.licence.changed`).
- **Modules:** removing one stops it at once. An added module is available at once, and the Chief switches it on in the school settings; the console never writes the school's settings.

| Method and path | What it does |
| --- | --- |
| `POST /platform/schools/{code}/licence/renew` { valid_to } | Renew (must be later) |
| `PUT /platform/schools/{code}/client` | Client record |
| `POST /platform/schools/{code}/payments` { amount, paid_on, method, reference?, period_from?, period_to?, note? } | Record a payment or a correction |
| `POST /platform/schools/{code}/stats/refresh` | Work out the numbers now |
| `GET /platform/alerts` ?all · `POST /platform/alerts/{id}/acknowledge` | Alerts |

New collections (platform level, no `tenant_id`):

| Collection | Fields | Index |
| --- | --- | --- |
| `school_clients` | school_id, contact_person, phone, email, address, package_name, price, billing_period, paid_until, notes | school_id (unique) |
| `school_payments` | school_id, amount, paid_on, method, reference, period_from, period_to, note, recorded_by, at | school_id + paid_on |
| `school_stats` | school_id, computed_at, usage{students, staff, active_7d, active_30d, last_activity_at, storage_bytes}, security{window: {metric: count}}, grants[] | school_id (unique) |
| `platform_alerts` | school_id, school_code, metric, count, baseline, message, raised_at, acknowledged_at, acknowledged_by | school_id + metric + raised_at; acknowledged_at + raised_at |

Code:

- [`Domain/SchoolStatsCollector.php`](../../../backend/app/Modules/Platform/Domain/SchoolStatsCollector.php)
- [`Domain/SecurityAlerts.php`](../../../backend/app/Modules/Platform/Domain/SecurityAlerts.php)
- [`Jobs/CollectSchoolStats.php`](../../../backend/app/Modules/Platform/Jobs/CollectSchoolStats.php)
- [`Console/CollectStatsCommand.php`](../../../backend/app/Modules/Platform/Console/CollectStatsCommand.php)
- [`Models/{SchoolClient,SchoolPayment,SchoolStats,PlatformAlert}.php`](../../../backend/app/Modules/Platform/Models/)
- [`Http/Controllers/ConsoleAlertController.php`](../../../backend/app/Modules/Platform/Http/Controllers/ConsoleAlertController.php)
- [`routes/console.php`](../../../backend/routes/console.php) (the schedule)

Tests: [`tests/Feature/Platform/ConsoleClientsAndStatsTest.php`](../../../backend/tests/Feature/Platform/ConsoleClientsAndStatsTest.php).

## 2. Who uses it and from which screens

Our platform team only, in **its own web app on its own address**: `CONSOLE_URL` (locally http://127.0.0.1:5174, the `console` container). The school app (5173) has no console routes: `/console` there is an ordinary "page not found". The Android, iOS, Windows and macOS apps are built from the school app and never contain the console.

| Path (on the console's address) | Screen |
| --- | --- |
| `/sign-in`, `/enrol`, `/set-password?token=…` | Sign-in, authenticator set-up, password from the link |
| `/`, `/schools/{code}` | Schools list, school page |
| `/alerts`, `/audit`, `/sessions` | Alerts, platform audit log, my browsers |
| `/integrations` | Outside services (SMS, email, file storage, push, payments): status, live checks, Send test |

The app: page [`frontend/console/index.html`](../../../frontend/console/index.html), start file [`src/console/main.tsx`](../../../frontend/src/console/main.tsx), routes [`src/console/routes.tsx`](../../../frontend/src/console/routes.tsx), its own strings in `src/locales/<code>/console.json` (added by [`src/console/locales.ts`](../../../frontend/src/console/locales.ts)), build [`vite.console.config.ts`](../../../frontend/vite.console.config.ts) → `frontend/dist-console/`. Code both apps use lives in [`src/shared/`](../../../frontend/src/shared/).

| Screen | File |
| --- | --- |
| Sign-in (password, then code or recovery code) | [`ConsoleAuthPages.tsx`](../../../frontend/src/features/console/ConsoleAuthPages.tsx) `ConsoleSignInPage` |
| Authenticator set-up (QR code, typed key, recovery codes once) | same file, `ConsoleEnrolPage` (uses [`shared/MfaEnrolPanel.tsx`](../../../frontend/src/shared/MfaEnrolPanel.tsx)) |
| Set password from the link | same file, `ConsoleSetPasswordPage` |
| Frame, idle warning, sign-in over the page | [`ConsoleLayout.tsx`](../../../frontend/src/features/console/ConsoleLayout.tsx) |
| Schools list, new school, school page (licence, revoke, recovery), audit log, my devices | [`ConsoleSchoolsPages.tsx`](../../../frontend/src/features/console/ConsoleSchoolsPages.tsx) |
| Integrations (read-only status, Run live checks, Send test for SMS and email) | [`ConsoleIntegrationsPage.tsx`](../../../frontend/src/features/console/ConsoleIntegrationsPage.tsx), calls in [`integrations.ts`](../../../frontend/src/features/console/integrations.ts) |

## 3. Requests it handles

All of them are under `/api/v1/platform`. Sign-in works only from the console in a browser (session cookie). Any other client gets `403 console_browser_only`.

- **Origin:** a browser may call these only from the console's origin (`CONSOLE_URL`), with credentials. Every other origin, the school app and the phone and desktop apps included, gets no CORS headers. The school API does not answer the console's origin. Both in [`AppOriginCors`](../../../backend/app/Support/Http/AppOriginCors.php).
- **Address:** with `PLATFORM_ALLOWED_IPS` set, any other IP address gets exactly the 404 of a route that does not exist (same body, same headers), before any route or sign-in runs, and the attempt is written to the platform audit log as `console.ip_refused` (at most once a minute per address) ([`PlatformIpAllowList`](../../../backend/app/Modules/Platform/Http/Middleware/PlatformIpAllowList.php)).

| Method and path | Input | Output | Guard |
| --- | --- | --- | --- |
| `POST /platform/auth/login` | email, password | `{mfa_required, challenge}`, or an enrol-only session | open, `throttle:console` |
| `POST /platform/auth/mfa/verify` | challenge, code (TOTP or recovery) | signed in | open, throttled |
| `POST /platform/auth/password/set` | token, password, password_confirmation | message | open, throttled |
| `POST /platform/auth/logout` · `GET /platform/me` · `POST /platform/me/mfa/enrol` · `POST /platform/me/mfa/enrol/confirm` | — / code | — | `console` (enrol-only allowed) |
| `POST /platform/auth/step-up` | code | `stepped_up_until` | `console` |
| `GET /platform/me/sessions` · `DELETE /platform/me/sessions/{id}` | — | browsers | `console` |
| `GET /platform/options` | — | plans, modules | `console` |
| `GET /platform/schools` · `POST /platform/schools` · `GET /platform/schools/{code}` | code? (only the one the console made for this name and city), name, city?, email, phone | school with licence summary and counts | `console` |
| `GET /platform/schools/code-suggestion` | name, city? | `{code}`: a new free code made from the name and city, e.g. `SPS-BPL-7K3` (null when the name has no letters or digits); each call draws new random characters | `console` |
| `POST /platform/schools/{code}/licences` | plan, modules[], students, staff, valid_from?, valid_to? | **key, shown once**, licence | `console` |
| `PATCH /platform/schools/{code}/licence` | plan?, modules?, students?, staff?, valid_to? | licence (newly signed) | `console` |
| `POST /platform/schools/{code}/licence/revoke` | confirm_code (the school code typed again), reason | licence | `console`, `console.step-up:licence_revoke` |
| `POST /platform/schools/{code}/chief-recovery` | — | chief name, masked destinations | `console`, `console.step-up:chief_recovery` |
| `POST /platform/schools/{code}/chief-recovery/complete` | code, reason (20+ characters) | `mfa_reset: true` | `console`, `console.step-up:chief_recovery` |
| `GET /platform/audit-logs` | school?, before? | the newest 100 entries | `console` |
| `GET /platform/integrations` | — | per service and driver: state, `.env` key names set or not (never values), missing packages; the admin's own email and number, masked | `console` |
| `POST /platform/integrations/live-check` | — | the same, with each live check (sends nothing to anybody); audited `integrations.live_checked`; 6 per admin per 10 minutes | `console` |
| `POST /platform/integrations/{sms\|mail}/test` | none (a recipient in the body is ignored) | `{channel, driver, to}` masked; the test goes only to the signed-in admin's own number or email; audited `integrations.test_sent`; 3 per admin per 10 minutes | `console` |

Errors:

- `console_sign_in_failed` (one answer for every failure)
- `mfa_enrolment_required`, `session_expired`, `session_revoked`, `step_up_required`
- `confirmation_mismatch`, `licence_exists`, `licence_not_found`
- `not_sole_chief`, `no_registered_contact`, `reason_required`
- `otp_invalid`, `otp_expired`, `otp_locked`
- `integration_test_no_recipient` (the account has no number), `integration_misconfigured`, `integration_test_failed` (502, never the provider's text), `integration_rate_limited` (429)

## 4. Code map

| File | What it does |
| --- | --- |
| [`Platform/routes.php`](../../../backend/app/Modules/Platform/routes.php) | The console routes |
| [`Platform/Domain/ConsoleSignIn.php`](../../../backend/app/Modules/Platform/Domain/ConsoleSignIn.php) | Password + TOTP every time, lockout, IP limit, step-up |
| [`Platform/Domain/ConsoleSessions.php`](../../../backend/app/Modules/Platform/Domain/ConsoleSessions.php) | Starts and ends console sessions (guard `console`); signs the browser out of any school account |
| [`Platform/Domain/PlatformAdmins.php`](../../../backend/app/Modules/Platform/Domain/PlatformAdmins.php) | Creates admins (invited, no password) and their one-time set-password link |
| [`Platform/Domain/SchoolConsole.php`](../../../backend/app/Modules/Platform/Domain/SchoolConsole.php) | Create school, issue, change and revoke licence, each written to both audit logs |
| [`Platform/Domain/SchoolCodeGenerator.php`](../../../backend/app/Modules/Platform/Domain/SchoolCodeGenerator.php) | The one rule for a new school code (form and command): initials + three-letter city part + three random licence-key characters, drawn again while taken; checks a code sent back by the form |
| [`Platform/Domain/ChiefRecovery.php`](../../../backend/app/Modules/Platform/Domain/ChiefRecovery.php) | Sole-Chief recovery |
| [`Platform/Http/Middleware/ConsoleAuthenticate.php`](../../../backend/app/Modules/Platform/Http/Middleware/ConsoleAuthenticate.php) | `console`: session, idle and max age, enrol-only, background header |
| [`Platform/Http/Middleware/ConsoleStepUp.php`](../../../backend/app/Modules/Platform/Http/Middleware/ConsoleStepUp.php) | `console.step-up:<action>` |
| [`Platform/Http/Controllers/*`](../../../backend/app/Modules/Platform/Http/Controllers/) | Sign-in, sessions, schools, audit |
| [`Platform/Models/PlatformSession.php`](../../../backend/app/Modules/Platform/Models/PlatformSession.php) | One signed-in console browser (only a hash of the session id) |
| [`Platform/Console/CreateAdminCommand.php`](../../../backend/app/Modules/Platform/Console/CreateAdminCommand.php) | `platform:create-admin` |
| [`Platform/Console/RevokeLicenceCommand.php`](../../../backend/app/Modules/Platform/Console/RevokeLicenceCommand.php) | `platform:revoke-licence` |
| [`Platform/Console/SetAdminPhoneCommand.php`](../../../backend/app/Modules/Platform/Console/SetAdminPhoneCommand.php) | `platform:admin-phone`: an admin's own mobile number (server only, audited masked); the console's SMS test goes there |
| [`Integrations/`](../../../backend/app/Modules/Integrations/) | `integrations:check` ([`Console/IntegrationsCheckCommand.php`](../../../backend/app/Modules/Integrations/Console/IntegrationsCheckCommand.php)), the console's Integrations routes and controller, [`Domain/ConsoleIntegrations.php`](../../../backend/app/Modules/Integrations/Domain/ConsoleIntegrations.php) (status, live checks, test sends: recipient from the account, limited, audited) |
| [`Support/Integrations/Integrations.php`](../../../backend/app/Support/Integrations/Integrations.php) | The registry of outside services from `config/integrations.php`: picks and builds each driver (SMS and push bindings use it), and the status rows. Drivers implement [`Provider`](../../../backend/app/Support/Integrations/Provider.php) |
| [`Audit/Domain/PlatformAuditRecorder.php`](../../../backend/app/Modules/Audit/Domain/PlatformAuditRecorder.php), [`Audit/Models/PlatformAuditLog.php`](../../../backend/app/Modules/Audit/Models/PlatformAuditLog.php) | The platform audit log (append-only) and its copy into a school's log |
| [`Platform/Http/Middleware/PlatformIpAllowList.php`](../../../backend/app/Modules/Platform/Http/Middleware/PlatformIpAllowList.php) | Global, last before routing: `/api/v1/platform/*` only from `PLATFORM_ALLOWED_IPS`, else a plain 404, audited |
| [`Support/Http/AppOriginCors.php`](../../../backend/app/Support/Http/AppOriginCors.php) | CORS: platform API from the console's origin only; school API from the school app's (and the apps' local origins without credentials) |
| [`frontend/src/features/console/`](../../../frontend/src/features/console/) | The console screens |
| [`frontend/src/console/`](../../../frontend/src/console/), [`frontend/console/index.html`](../../../frontend/console/index.html), [`vite.console.config.ts`](../../../frontend/vite.console.config.ts) | The console app: start file, routes, strings, build |
| [`frontend/scripts/check-bundles.mjs`](../../../frontend/scripts/check-bundles.mjs) | Fails when console code is in the school build, or school code in the console build |

`platform:create-school` (Tenancy) and `platform:issue-licence` (Licensing) now go through `SchoolConsole`, so they are audited the same way.

**School code, made by the console.** Nobody types a school code. The create-school form asks for the name and the town or city and shows the code the server made from them, read-only, with a **Regenerate** button (asking `GET /platform/schools/code-suggestion` 0.4 s after typing stops), for example "Sunrise Public School", "Bhopal" → `SPS-BPL-7K3`. The rule (`SchoolCodeGenerator`), `INITIALS-CITY-RRR`:

- **Initials:** the first letter or digit of each word of the name, leaving out "The", "A", "An", "Of", "And", "For", "At" and "In" (all words if only those), at most four. A name with one such word takes its first three characters ("Kendriya" → `KEN`). "St. Xavier's High School" → `SXHS`, "Shri Ram Vidya Mandir" → `SRVM`, "School of Arts and Science" → `SAS`.
- **City part (three letters):** the first letter, then the next consonants, skipping vowels, H, Y and a repeat of the letter just taken: Bhopal `BPL`, Indore `IND`, Jaipur `JPR`. A city with fewer than three such letters takes its first three letters (Delhi `DEL`, Pune `PUN`, Mumbai `MUM`); a city under three letters is padded with X. No city: no city part (`SPS-7K3`).
- **Random part:** three characters from the licence-key alphabet (`LicenceKey::ALPHABET`, no 0, O, 1 or I), drawn again while the code is taken (50 tries, then `409 code_unavailable`). Codes are at most 12 characters and always pass the code rule (3 to 30 characters, A–Z, 0–9, single dashes).
- **Nobody can choose it through the API:** `POST /platform/schools` takes no code (the server makes one) or the code the form was shown. The console remembers every code it shows for 24 hours (`SchoolCodeGenerator::wasIssued`) and accepts a sent code only if it was shown and is used once; a code of the right shape that was never shown (`SPS-BPL-ZZZ`) is refused. Two creates racing for one code: the loser gets `422` ("This school code is already taken."), and a code the server makes itself is redrawn up to 3 times. A sent code must be exactly this name and city's prefix plus three alphabet characters, and free; anything else (`SUNRISE-BHO`, another school's initials, another city) is refused with `422` on `code`. The only freedom left is the three random characters, which is what Regenerate gives anyway, so no signed token is needed. A code taken between showing and saving is refused ("already taken") and the admin presses Regenerate.
- **Fixed once active:** no endpoint or command changes a school's code; `Tenant` also refuses a code change on save once the school is no longer pending (a `LogicException`).
- **Existing schools keep their codes** (the demo school stays `SUNRISE-BPL`). The city is stored on the school record (`tenants.city`). Admission numbers start with the part before the first dash, so a new school's are `SPS/2026/0001`.
- **Command:** `platform:create-school "Sunrise Public School" --city=Bhopal --email=…` takes no code, makes one by the same rule and prints it (`School code: SPS-BPL-7K3`).

## 5. How the code works, step by step

```mermaid
sequenceDiagram
  participant Op as Server operator
  participant A as Platform admin (browser)
  participant API
  participant S as School contact
  Op->>API: php artisan platform:create-admin "Name" email
  API-->>A: one-time link (email, also printed)
  A->>API: POST /platform/auth/password/set
  A->>API: POST /platform/auth/login (enrol-only session)
  A->>API: POST /platform/me/mfa/enrol, /confirm (recovery codes once)
  A->>API: POST /platform/schools, then /licences (key shown once)
  A-->>S: key
  S->>API: POST /licences/activate/otp, /licences/activate (Chief made)
```

- **Sole-Chief recovery.** The admin steps up. The code goes to the school's registered email and phone (set when the school was created, where the activation code went). The school reads the code to the admin, who types it with a written reason. The Chief's MFA is reset (kept "required") and every Chief session ends. The password is never touched. Entry `platform.chief_recovery.mfa_reset` (category security) appears in the school's audit log.
- **Revoke.** The admin steps up and types the school code again. The licence becomes `revoked`, and every school request then gets `403 licence_inactive`. Data stays, and a new licence can be issued. For a school that is already active, the new licence is active at once.

## 6. Data it reads and writes

| Collection | Fields | Index |
| --- | --- | --- |
| `platform_admins` | name, email, password (hash), mfa, mfa_secret (encrypted), mfa_recovery_codes (HMAC), failed_sign_ins, locked_until, password_link_hash (HMAC), password_link_expires_at, status | email (unique) |
| `platform_sessions` | admin_id, session_hash, user_agent, ip, method, limited, last_seen_at, step_up_at, revoked_at, revoked_reason | session_hash (unique); admin_id + revoked_at |
| `platform_audit_logs` | actor, actor_id, action, school_id, school_code, entity, entity_id, before, after, redacted, meta, ip, device, at | at; school_id + at; actor_id + at |

All three are platform collections (no `tenant_id`), listed in `config/tenancy.php`. It also writes `tenants`, `licences` and the school's own `audit_logs`, and changes a school's `users` (sole-Chief recovery).

## 7. Links to other modules

- **Calls:**
  - Tenancy (`TenantProvisioner`), Licensing (`LicenceIssuer`)
  - Identity (`Mfa`, `SessionIssuer` to end the Chief's sessions)
  - Audit (`PlatformAuditRecorder` → `AuditRecorder`)
  - `OtpService` and `SmsSender`
- **Called by:** nothing in the schools' side.
- **Events:** none yet.

## 8. Settings that change its behaviour

`config/identity.php`:

- `console_url` (`CONSOLE_URL`, local default http://127.0.0.1:5174): every console link (set-password, security alert email) and the only origin the platform API answers
- `platform.allowed_ips` (`PLATFORM_ALLOWED_IPS`, comma-separated IPs or CIDR ranges; empty allows all). Behind a load balancer the address comes from `TrustProxies`

`config/identity.php` → `platform`:

- `idle_minutes` 15, `max_hours` 8, `set_link_hours` 48
- `step_up.actions` (`licence_revoke`, `chief_recovery`), `step_up.valid_minutes` 10
- `chief_recovery.code_ttl_minutes` 30, `max_attempts` 5, `sends_per_10_minutes` 3, `reason_min_length` 20

`config/integrations.php`: the outside services and their drivers; `console.test_sends_per_10_minutes` 3 and `console.live_checks_per_10_minutes` 6, per admin. Keys: [how-to/third-party-keys.md](../how-to/third-party-keys.md).

Lockout and IP limits reuse `identity.sign_in`. Rate limiter `console`: 20 a minute per IP. The background header name is `identity.background_header`. See [configuration.md](../configuration.md).

## 9. Permissions and the rules behind them

- Platform admins hold no school permissions. The console routes are a separate guard (`console`) and are never in the `school` group, and a route test enforces both.
- A console session never opens a school route, and signing in to a school in the same browser ends the console session (one identity per browser).
- Revoke and sole-Chief recovery need step-up; revoke also needs the school code typed again.
- School and platform credentials never open each other's routes: a school token or school browser session gets nothing from `/platform/*`, and a platform token opens a school route only as a support session for an active grant from that school's Chief (a plain platform token, even with every ability, gets `403 school_account_required`).
- Recovery runs only with exactly one active Chief. With two, the other Chief resets MFA inside the school (`POST /users/{id}/mfa-reset`).

## 10. How to change it

- **Add a console action:**
  1. Add a method on `SchoolConsole` that records with `PlatformAuditRecorder` (pass the school and a `schoolCategory` when it touches a school).
  2. Add a route behind `console`; if it is sensitive, add its step-up action to `identity.platform.step_up.actions`.
  3. Add a test in `tests/Feature/Platform/ConsoleTest.php`.
- **Regenerate the client** after changing a route: see [operations.md](../operations.md).

## 11. Tests that cover it

- **[`tests/Feature/Platform/ConsoleTest.php`](../../../backend/tests/Feature/Platform/ConsoleTest.php):**
  - accounts come only from the command, the link works once, and a passwordless account never signs in
  - password plus MFA every time, lockout, enrol-first
  - browser only; console and school accounts stay apart
  - idle at 15 minutes, background requests don't count, remote sign-out
  - create, issue, change and revoke, each in both audit logs
  - revoke from the command line
  - sole-Chief recovery: step-up, two Chiefs refused, code and reason, only MFA reset, a security entry visible to the school, and the Chief must enrol again
- **[`tests/Feature/Platform/ConsoleSeparationTest.php`](../../../backend/tests/Feature/Platform/ConsoleSeparationTest.php):** links point at `CONSOLE_URL`; CORS per origin; the allowed-IP 404 matches a missing route and is audited once a minute; ranges; school and platform credentials stay apart both ways.
- **[`tests/Feature/Platform/SchoolCodeTest.php`](../../../backend/tests/Feature/Platform/SchoolCodeTest.php):** the initials and city rule with examples, the random part uses the licence-key alphabet, every code passes the code rule, a taken code draws again (and gives up with `code_unavailable`), the endpoint needs a console sign-in, the shown code is accepted and audited, no code means the server makes one, typed codes (own code, other initials, other city, characters outside the alphabet, too long) are refused, a code taken meanwhile is refused, the command makes and prints the code and has no code argument, and an active school's code survives every console update path and a direct model save.
- **[`RoutePermissionTest.php`](../../../backend/tests/Feature/Identity/RoutePermissionTest.php):** console routes are behind `console` and need step-up where required.
- **[`tests/Feature/Integrations/IntegrationsTest.php`](../../../backend/tests/Feature/Integrations/IntegrationsTest.php):** the registry names missing keys and never holds a value; missing packages are reported; dev drivers refused outside local; MSG91 sends with the sender id, the type's DLT template id and the key in a header only (`Http::fake`), refuses a type without a template; `integrations:check` without and with `--live` (MSG91 balance, Razorpay reachability, FCM sign-in, APNs to a token that cannot exist), local drivers never called, no secret printed, the run audited; the console page needs sign-in, the SMS and email tests go only to the admin's own number and email whatever the body says, are audited, limited, and a failure never shows the provider's text; `platform:admin-phone`.
- **Front end:** [`features/console/integrations.test.tsx`](../../../frontend/src/features/console/integrations.test.tsx): the page is in the menu, shows driver, state, missing keys and packages, Send test only for SMS and email and sends no recipient, live checks on request, no number means no SMS test.
- **Front end:** [`auth.test.tsx`](../../../frontend/src/features/auth/auth.test.tsx) covers the shared sign-in and idle code; [`console/console.test.tsx`](../../../frontend/src/console/console.test.tsx): the school page, the school router has no `/console` routes, `/console` in the school app is "page not found", the console has no school screens, a signed-out visitor goes to the console sign-in; [`features/console/createSchool.test.tsx`](../../../frontend/src/features/console/createSchool.test.tsx): the code the console made is shown read-only and sent back, the create button waits for it, Regenerate gives another, a new city gives a new code. CI also runs `check:bundles`.

## 12. Decisions and limits

[decisions/0010-platform-console.md](../decisions/0010-platform-console.md), [decisions/0019-separate-platform-console.md](../decisions/0019-separate-platform-console.md).

**Limits:**

- The console shows at most 200 schools and the newest 100 audit entries (with a `before` cursor).
- There is no forgot-password for platform admins: an operator sends a new link with `--resend`.

## 13. Change history

| Date | Phase | What changed | Why |
| --- | --- | --- | --- |
| 2026-11-27 | Phase 1 part C | Module built | Phase 1 items 10 and 11 with the owner's rules for part C |
| 2026-11-27 | 1C | Client records and payments; usage and security numbers from a scheduled job inside each school; alerts; renew; the school page shows licence history and support grants | The owner's additions to part C |
| 2026-11-29 | Console split | Its own app on its own address (5174, `CONSOLE_URL`): own page, router and build; links use `CONSOLE_URL`; platform API only from the console origin and `PLATFORM_ALLOWED_IPS`; bundle check | Owner: keep the console out of the school app and the phone and desktop apps (decision 0019) |
| 2026-11-29 | Session 7 | The create-school form and `platform:create-school` fill the code in from the name and city (`SchoolCodeSuggester`, `GET /platform/schools/code-suggestion`, free on the server); the code argument of the command is optional; schools keep a `city` | Owner: less typing and no clashing codes when creating a school |
| 2026-11-29 | Session 7 | Replaces the suggestion: the console makes the code itself, initials + city part + three random licence-key characters (`SPS-BPL-7K3`, `SchoolCodeGenerator`), unique on the server; the form shows it read-only with Regenerate; `POST /platform/schools` takes only the code made for that name and city (or none); `platform:create-school` has no code argument and prints the code; a school's code cannot change once active | Owner: nobody types or picks a school code |
