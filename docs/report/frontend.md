# Front end

The web app in [`frontend/`](../../frontend/) is one React 19 + TypeScript codebase. The same build will later run inside the Android, iOS, Windows and Mac apps (Phase 9).

## Structure

| Path | What it holds |
| --- | --- |
| [`frontend/index.html`](../../frontend/index.html) | The school app's page skeleton (light colour scheme; no inline script) |
| [`frontend/console/index.html`](../../frontend/console/index.html), [`src/console/`](../../frontend/src/console/) | The platform console: a separate app with its own page, start file, routes and build ([`vite.console.config.ts`](../../frontend/vite.console.config.ts), port 5174, output `dist-console/`; decision 0019) |
| [`frontend/src/shared/`](../../frontend/src/shared/) | Pieces both apps use: error text, the language picker, the frame before sign-in, MFA step and set-up, new password, idle warning, signed-in devices |
| [`vite.shared.ts`](../../frontend/vite.shared.ts), [`scripts/check-bundles.mjs`](../../frontend/scripts/check-bundles.mjs) | Settings both builds share, the build report (`build-reports/<app>.json`, never deployed) and the check that neither build contains the other's code (`npm run check:bundles`, in CI) |
| [`frontend/src/main.tsx`](../../frontend/src/main.tsx) | Loads fonts and CSS, waits for i18next, mounts the router |
| [`frontend/src/app/routes.tsx`](../../frontend/src/app/routes.tsx) | Route table; every screen is a child of the shell |
| [`frontend/src/app/Providers.tsx`](../../frontend/src/app/Providers.tsx) | TanStack Query, i18next, and the effect that applies the language |
| [`frontend/src/app/queryClient.ts`](../../frontend/src/app/queryClient.ts) | Default query settings |
| `frontend/src/features/<feature>/` | One folder per feature: its screens, components and tests. Phase 0: `shell/`, `home/` |
| `frontend/src/components/ui/` | shadcn/ui components, recoloured with our tokens (Phase 0: `button.tsx`) |
| `frontend/src/components/brand/` | [`BrandLockup.tsx`](../../frontend/src/components/brand/BrandLockup.tsx): logo + "Campus **TAB**" wordmark |
| [`frontend/src/i18n/`](../../frontend/src/i18n/) | i18next setup, the language registry, language effect |
| [`frontend/src/locales/<code>/common.json`](../../frontend/src/locales/), `console.json` | Translations (en, hi); `console.json` is loaded only by the console |
| [`frontend/src/stores/preferences.ts`](../../frontend/src/stores/preferences.ts) | Zustand store: language (version 1 drops the old stored theme) |
| [`frontend/src/lib/`](../../frontend/src/lib/) | `api.ts` (fetch + error shape), `env.ts` (VITE_* settings), `utils.ts` (`cn`) |
| `frontend/src/test/` | Test setup (`matchMedia`/`fetch` stubs) and `renderApp()` |

## Libraries

| Need | Library |
| --- | --- |
| Routing | React Router (`createBrowserRouter`) |
| Server data | TanStack Query |
| UI state | Zustand (with `persist`) |
| Forms | React Hook Form + Zod (installed; first forms in Phase 1) |
| Styling | Tailwind CSS v4 + shadcn/ui (Radix primitives via `radix-ui`), Lucide icons |
| Languages | i18next + react-i18next, lazy-loaded per language |
| Fonts | Inter and Noto Sans Devanagari, bundled (`@fontsource-variable/*`), no font CDN |
| Tests | Vitest + Testing Library + jsdom |

## Design tokens and the fixed look

- **One fixed design, no theme switch:** a dark left menu (the sidebar, the tablet icon rail and the phone bottom bar; in the console the sidebar, or a strip along the top under 1024 px) beside a light main area. The top bar, every screen and the pages before sign-in are light. Nothing about the look is stored, in the browser or on the account.
- Tokens live in [`packages/ui/src/tokens.css`](../../packages/ui/src/tokens.css) as `--ct-*` CSS variables on `:root` (one set), from the blueprint's "Theme tokens" table plus the menu tokens below.
- [`packages/ui/src/theme.css`](../../packages/ui/src/theme.css) maps them to Tailwind classes: `bg-bg`, `bg-surface`, `text-fg`, `text-muted`, `border-border`, `bg-primary-solid`, `text-primary`, `text-danger`, `bg-status-pending-bg`, `rounded-card`, `rounded-input`, and the menu's `bg-nav`, `bg-nav-surface`, `text-nav-fg`, `text-nav-muted`, `bg-nav-active`, `text-nav-active-fg`, `text-nav-accent`, `border-nav-border`, `outline-nav-ring`, `bg-logo-tile`.
- **The menu:** give its container the `ct-nav` class. Inside it the shared tokens (`--ct-text`, `--ct-text-muted`, `--ct-bg`, `--ct-surface`, `--ct-surface-muted`, `--ct-border`, `--ct-primary-text`, `--ct-focus-ring`) point at the menu's colours, so shared pieces placed there (brand lockup, school card, year switcher, server status) need no variants of their own. Nav items use the `nav-*` classes for their normal, hover and current states.

  | Token | Value | Used for | Contrast |
  | --- | --- | --- | --- |
  | `--ct-nav-bg` | `#0f172a` | menu background | — |
  | `--ct-nav-surface` | `#1e293b` | hover, inputs and cards in the menu | — |
  | `--ct-nav-text` | `#e2e8f0` | menu text and icons | 14.5:1 on nav-bg, 11.9:1 on nav-surface |
  | `--ct-nav-text-muted` | `#94a3b8` | secondary text, the phone bar's other tabs | 7.0:1 on nav-bg, 5.7:1 on nav-surface |
  | `--ct-nav-active-bg` / `--ct-nav-active-text` | `#1e40af` / `#ffffff` | the current item, the console badge | 8.7:1 |
  | `--ct-nav-accent-text` | `#93c5fd` | "TAB" in the wordmark, the phone bar's current tab | 9.9:1 on nav-bg, 8.1:1 on nav-surface |
  | `--ct-nav-focus-ring` | `#93c5fd` | focus outline in the menu | 9.9:1 on nav-bg, 4.8:1 next to the current item |
  | `--ct-nav-border` | `#64748b` | dividers and input outlines in the menu | 3.7:1 on nav-bg |
  | `--ct-logo-tile` | `#ffffff` | the light tile behind the school's logo | — |

- **Contrast:** every text/background pair meets WCAG AA (4.5:1 normal text, 3:1 large text, focus rings and control outlines). [`src/styles/tokens.contrast.test.ts`](../../frontend/src/styles/tokens.contrast.test.ts) reads `tokens.css` and checks the key pairs (main area, status chips, and the menu's normal, muted, hover, current and focus states), so a token change that breaks AA fails the tests.
- **Rule:** never write a colour in a component; use a token class.
- The Campus TAB mark keeps its blue tile; the school's logo sits on a white tile so it stays clear on the dark menu. QR codes always sit on white.
- `docs/design/screens/dark/` is historical: the app no longer has a dark theme.

## Languages

- English is the default for everyone. Each person picks their language; it changes only their screens.
- [`i18n/languages.ts`](../../frontend/src/i18n/languages.ts) lists every Indian language the app is structured for (code, native name, script, `ltr`/`rtl`), with `shipped: true` for those ready: English and Hindi now.
- English is bundled; every other language is loaded on first use as its own file, so adding languages does not slow the first load.
- Changing language sets `<html lang>` and `<html dir>`. Urdu is registered as `rtl`; write layouts with logical classes (`ms-*`, `me-*`, `ps-*`, `pe-*`, `start-*`, `end-*`, `border-e`) so they mirror.
- A test fails if a shipped language is missing a key that English has. Recipe: [how-to/add-a-language.md](how-to/add-a-language.md).

## How a screen is built, and how to add one

1. Create `frontend/src/features/<feature>/<Name>Page.tsx`; get text with `const { t } = useTranslation()`; add the keys to **every** shipped `locales/*/common.json`.
2. Fetch data with `useQuery` / `useMutation` (Phase 1 on: through the generated client in `packages/api/`).
3. Style with token classes only (the menu uses the `nav-*` classes inside `.ct-nav`); keep text at AA contrast.
4. Add a route as a child of the shell in [`app/routes.tsx`](../../frontend/src/app/routes.tsx).
5. Add `<Name>Page.test.tsx` next to it (render with `renderApp('/path')` from `src/test/renderApp.tsx`).
6. Add a row to the "Where is…?" index in [README.md](README.md) and an entry in [CHANGELOG.md](CHANGELOG.md).

## The Phase 0 shell

[`AppShell.tsx`](../../frontend/src/features/shell/AppShell.tsx) follows `docs/design/screens/light/Sidebar.dc.html` (with the dark menu described above):

- **Desktop (1024 px and up):** a sidebar with the brand stack (Campus TAB logo at 40 px and wordmark, then the school card placeholder, then the academic-year switcher placeholder), one navigation item and the server status. The top bar holds the language picker.
- **Below 1024 px:** the sidebar hides and the top bar shows the compact brand lockup (28 px mark).
- Phase 3 completes it: icon rail at 768-1023 px, bottom tabs under 768 px, search, notifications and the profile menu.

## Talking to the API (Phase 1 part C)

- **The client.** Every request goes through the typed client in [`packages/api`](../../packages/api/src/index.ts). It is generated from the OpenAPI spec (`packages/api/openapi.json`), which is exported from the Laravel code. [`lib/api.ts`](../../frontend/src/lib/api.ts) makes the one client and adds `apiGet()` for TanStack queries.
- **Cookie only.** The web app signs in with the session cookie only. No token, challenge or password is ever written to localStorage or sessionStorage; a test checks this. localStorage holds only display preferences and the public school code.
- **CSRF.** Changes send `X-XSRF-TOKEN` from Laravel's cookie (fetched from `/sanctum/csrf-cookie` when missing; one retry on 419).
- **Background requests.** A refetch of data already on screen, or anything polled, sends `X-Background-Request: 1` and never extends the idle time. [`stores/activity.ts`](../../frontend/src/stores/activity.ts) remembers the last real request, and the idle warning counts from it.
- **Session ended.** A 401 `session_expired` / `session_revoked` sets [`stores/session.ts`](../../frontend/src/stores/session.ts). [`RequireSession`](../../frontend/src/features/auth/RequireSession.tsx) then shows sign-in over the page without unmounting it, so forms keep their input.

## Screens before sign-in and the console

| Path | Screen |
| --- | --- |
| `/school` | School code, with the school's branding from the public config |
| `/sign-in`, `/sign-in/parent` | Password then MFA or recovery code; parent SMS code |
| `/password/forgot`, `/password/set`, `/password/reset` | Forgot password; links from email |
| `/activate` | Licence key → code → Chief Admin |
| `/mfa/enrol` | QR code, key, recovery codes (download, print) |
| `/account/sessions` | Signed-in devices |

Brand stack top-left on every screen: Campus TAB, then the school's logo and name, with the school's accent as a thin strip. Every string is in `locales/en` and `locales/hi`.

## Phase 2 screens (signed-in shell)

| Path | Screen | File |
| --- | --- | --- |
| `/setup` | Setup wizard: profile and logo, year, classes and sections, subjects, staff and teaching, import | [`features/setup/SetupWizardPage.tsx`](../../frontend/src/features/setup/SetupWizardPage.tsx) |
| `/students` | Student list: TanStack Table, the person's custom columns, a column chooser remembered per user, section filter, search | [`features/people/StudentListPage.tsx`](../../frontend/src/features/people/StudentListPage.tsx) |
| `/students/new` | Admit: duplicate check, seat message, PEN/APAAR consent, Aadhaar last 4 only | [`features/people/AdmitStudentPage.tsx`](../../frontend/src/features/people/AdmitStudentPage.tsx) |
| `/students/:id` | Profile with tabs: details, guardians and their automatic parent logins (the office can only turn one off), custom fields, consents and IDs | [`features/people/StudentProfilePage.tsx`](../../frontend/src/features/people/StudentProfilePage.tsx) |
| `/staff`, `/staff/:id` | Staff list and profile; "Draft for the Principal"; approve or reject drafts; a setup code shown once | [`features/people/StaffPages.tsx`](../../frontend/src/features/people/StaffPages.tsx) |
| `/imports/:entity` | Import: template, upload, progress (polled as background requests), seat check first, row report, download, commit | [`features/people/ImportPage.tsx`](../../frontend/src/features/people/ImportPage.tsx) |
| `/sections/:id/setup-codes` | Student setup codes for the class, printable | [`features/people/SetupCodesPage.tsx`](../../frontend/src/features/people/SetupCodesPage.tsx) |
| `/settings/custom-fields` | Custom-field manager, filtered by the person's level; the scope picker offers only their own scopes | [`features/customisation/CustomFieldsPage.tsx`](../../frontend/src/features/customisation/CustomFieldsPage.tsx) |

- **API calls:** `features/{academic,people,customisation}/api.ts`.
- **Permissions in the UI:** [`features/auth/permissions.ts`](../../frontend/src/features/auth/permissions.ts).
- **Downloads:** templates and reports, through [`lib/requests.ts`](../../frontend/src/lib/requests.ts), with the session cookie.
- **Errors:** `unwrap()` and `apiErrorFrom()` in `packages/api` build the error from the body openapi-fetch already read, so the server's code and message reach the screen.

**Console additions** ([`features/console/ConsoleSchoolExtras.tsx`](../../frontend/src/features/console/ConsoleSchoolExtras.tsx)):

- **School page cards:** usage and seats, the security overview (counts), the client record, payments, licence history, support grants.
- **Renew:** a dialog.
- **Alerts:** a page at `/alerts` on the console's own address.
- **School list:** plan, end date, seats used, active users, modules and open alerts.

## Phase 3: shell, dashboards, notices and notifications

**Shell** ([`features/shell/`](../../frontend/src/features/shell/)): exactly one layout renders, chosen by `useViewport()`:

- **1024 px and wider:** a sidebar.
- **768–1023 px:** an icon rail with tooltips.
- **Under 768 px:** bottom tabs: Home, the role's main job, Inbox (unread badge), Notices, More.

The top bar holds:

- **Search:** Ctrl/Cmd K opens a palette of screens plus `GET /me/search`.
- **Quick create:** only the actions the user's permissions allow.
- **The bell:** the notification panel.
- **The profile menu:** role switcher (`?as=`), language, devices, notification settings, sign out.

The school's accent colour drives the header strip and the selected-nav marker.

**Live notifications:** after sign-in, `laravel-echo` + `pusher-js` load in their own chunks and join `school.<tenant_id>.user.<id>`. The 60-second poll runs only while the socket is not connected. Every poll, refetch and the socket's channel-auth call send `X-Background-Request: 1`.

**Shared components** (`packages/ui/src/components/`): StatusChip (text plus shape, never colour alone), KpiCard, TodoList, EmptyState, TypedConfirmDialog, ApprovalTimeline.

| Path | Screen | File |
| --- | --- | --- |
| `/` | My dashboard: the server's cards in its order (the first one large), a renderer per `kind`, the parent's child switcher; refetched on focus as a background request | [`features/dashboard/`](../../frontend/src/features/dashboard/) |
| `/notices`, `/notices/new`, `/notices/:id` | Notices: list with unread marker; composer offering only the audiences the sender's scope allows (the server checks again); attachment limits; a fresh signed link per attachment click; receipts for the sender | [`features/notices/`](../../frontend/src/features/notices/) |
| `/notifications` | Inbox | [`features/notifications/`](../../frontend/src/features/notifications/) |
| `/account/notifications` | Notification preferences (push, email, muted types) | [`features/notifications/`](../../frontend/src/features/notifications/) |
| `/settings/school` | School settings: If-Match versioned saves, conflict reload, licence errors; switching a module off needs its name typed | [`features/settings/`](../../frontend/src/features/settings/) |
| `/more` | The More tab on phones | [`features/shell/`](../../frontend/src/features/shell/) |

**Languages:** Hindi is complete. Other languages fall back to English key by key. `npm run i18n:report -w frontend` writes the table of missing keys per language into [languages.md](languages.md), and `i18n:check` fails CI when that table is out of date.

## Bundle split (Session 2 fix)

Every route is a lazy chunk (the `page(load, name)` helper in [`app/routes.tsx`](../../frontend/src/app/routes.tsx)). The sign-in forms are lazy too, because they pull in zod and react-hook-form.

| When | Main bundle `index-*.js` | gzip |
| --- | --- | --- |
| Before the split | 851.22 kB | 250.64 kB |
| After the split | 511.64 kB | 163.56 kB |
| After the Phase 3 shell | 551.35 kB | 174.34 kB |
| After Phase 4 | 564.83 kB | 178.15 kB |

The rest of the main bundle is React, the router, TanStack Query, i18next and the English strings. The command palette, the socket libraries and every page load separately; the largest attendance chunk, the taker screen, is 18.2 kB.

## Phase 4: attendance screens

All attendance screens are in [`features/attendance/`](../../frontend/src/features/attendance/).

| Path | Screen |
| --- | --- |
| `/attendance` | The sections I may mark or see on a date, with links to the other attendance screens |
| `/attendance/:sectionId?date=&period=` | Taking attendance, phone-first, following `docs/design/screens/light/TeacherAttendance.dc.html`. Everyone starts present; a tap toggles Present and Absent; hold, right-click or "…" gives Late or Half-day. Leave and holiday rows are read-only. Rows are at least 52 px tall; the counts and the save bar stay pinned. One PUT saves the whole register, with no confirmation |
| `/attendance/summary?date=` | Daily summary: sections marked or not, %, staff line, students below the threshold |
| `/attendance/register?section_id=&month=` | Monthly register, with print styles; the shell is hidden when printing |
| `/attendance/me` | My check-in and check-out (app button or office code) and my month |
| `/attendance/staff?date=` | Office view: the day's staff list, manual entry and biometric CSV import |
| `/attendance/staff/qr` | Office QR display (`qrcode.react`); it refreshes 15 s before expiry, always as a background request |
| `/calendar?month=` | Holiday calendar: the Clerk adds, edits and deletes pending entries; the Principal approves or rejects |
| `/students/:id?tab=attendance` | The student's Attendance tab, which is also the parent's view of a child |

**How the screens follow the server's rules:**

- **Driven by `rules`:** the window time ("You can change this until …"); the late-entry banner and the required reason (checked before sending); the optional photo after saving; the refusal message and "Ask the Clerk or the Principal" when the day can't be changed.
- **Period mode (v1.7, decision 0020):** the code menu shows only the codes the server sends in `codes` (Present, Absent, Late; Half-day only in daily mode). The period picker lists the periods held that day (`periods_held`, four on a half day) with a tick on those marked (`periods_marked`). A line under the header names the lesson, its teacher or substitute, and says when nobody covers the period (the Class Mentor's case). The monthly register shows a part-attended day as its % and the student's tab shows each day's % with its periods. **School settings → Student attendance** (`AttendancePolicies.tsx`) lets the Principal switch mode and set the periods in a day and on a half day; the calendar's entry form has a **Half day** type with its periods.
- **Online only:** offline, or after a network failure on save, the screen tells the teacher to keep the paper register and enter the day later, within `late_entry_days`. Nothing is queued on the device.
- **Location:** asked for once, and only when the geofence is on. It is sent with the check-in, never stored, and never shown; the screen says only inside or outside the area.
- **No client-side filtering:** every staff row the server sends is listed, and the `own_attendance` and `level_too_low` refusals show in plain words. The calendar buttons come from the server's `can`.
- **Dashboard:** the `action` card is a big "Take attendance" or "Check in" button. The Class Mentor's main phone tab is Attendance; for the staff role it is My attendance.

**Tests:** [`features/attendance/attendance.test.tsx`](../../frontend/src/features/attendance/attendance.test.tsx) covers:

- **Taking attendance:** starts all present; tap and menu; exactly one PUT; a late entry needs a reason; refusal after the window; offline message with nothing sent; holiday read-only; axe in light and dark.
- **Staff and check-in:** the own-attendance error; every row kept; location sent only with the geofence on.
- **Calendar:** buttons from `can`.
- **Dashboard and reports:** the dashboard action cards and phone tabs; the reports' links and Print.

## Phase 5: leave screens

Leave screens are in [`features/leave/`](../../frontend/src/features/leave/); the inbox is [`features/approvals/ApprovalsPage.tsx`](../../frontend/src/features/approvals/ApprovalsPage.tsx).

| Path | Screen |
| --- | --- |
| `/leave` | My balance per type, my requests (a parent: their children's), requests I checked or decided, links to the calendar, approvals and settings |
| `/leave/apply?type=` | Apply: type, dates, half day, reason, document. The server's preview shows the days, the days off and whether they count (sandwich rule), the balance after, the chain, and whether a document is required. Dates stack on phones |
| `/leave/child?student=` | A parent applies for a child |
| `/leave/requests/:id` | One request: facts, reason, documents (opened through a fresh signed link), the live timeline, cover list and the moves this person may make (from the server's `can`) |
| `/leave/calendar?from=` | Who is away, 14 days at a time, names only; the Clerk and the Principal also see the cover list |
| `/leave/settings` | Leave types (quota, sandwich rule, half days, document rule, offered or not) and delegation to a Vice Principal |
| `/approvals?tab=&item=` | The shared approvals inbox following `Approvals.dc.html`: filter tabs, the list, the open item beside it (separate views on phones), "Away this week" |

- **Live steps:** a `leave.*` notification on the socket refetches the open request, the lists, the inbox and the dashboard.
- **Every move** sends a fresh `Idempotency-Key`; reject and return need a remark before the button enables; approve offers other dates.
- **Navigation:** Leave and Approvals in the sidebar; the main phone tab for the Principal, Vice Principal and Chief is Approvals when they decide leave.
- **Checked in Chrome:** 360 px and 1280 px, light and dark; axe-core (the engine behind Lighthouse's accessibility score) reports no violations on the dashboard, `/approvals`, `/leave`, `/leave/apply`, `/leave/calendar`, `/leave/settings` and a request page.
- **Tests:** [`features/leave/leave.test.tsx`](../../frontend/src/features/leave/leave.test.tsx).

## Phase 6: tests and marks screens

Screens are in [`features/assessment/`](../../frontend/src/features/assessment/).

| Path | Screen |
| --- | --- |
| `/tests` | This year's exams and class tests with papers I may see, counts by state; links to corrections and schemes |
| `/tests/new` | Schedule an exam (office) or set a class test (a teacher: only their own classes and subjects are offered) |
| `/tests/:id` | The assessment: my papers, open, lock and publish all, and the **completion grid** (sections × subjects) |
| `/tests/papers/:id` | **The markbook** (`Markbook.dc.html`): spreadsheet with Tab, Enter and arrows, paste a column from Excel, AB and ML, above-max refused, autosave with `If-Match` and a conflict banner that keeps my cells; one card per student on phones; online only (disabled offline); submit, verify, send back, lock, publish; "Ask to correct" on a locked paper |
| `/tests/corrections?self_approved=1` | Corrections I may see; the Chief's filter for self-approved ones |
| `/tests/schemes` | Schemes: start from a preset (with the board-circular warning), then change terms, components and weights (total shown), grade scale, pass, grace and rounding |
| `/results?student=` | Published results for a parent's children (by name) or a student's own |
| `/students/:id?tab=results` | The Results tab on a student's profile (published marks only) |
| `/approvals?item=marks:<id>` | The correction panel: locked and asked-for mark, reason, the Principal's typed reason, then a fresh authenticator code; a self-raised one explains why a new code is needed |

- **Checked in Chrome:** 360 px and 1280 px, light and dark. axe-core finds no violations on `/tests`, `/tests/new`, an assessment page, the markbook, `/tests/corrections`, `/tests/schemes`, `/results` and the inbox with a correction open.
- **Tests:** [`features/assessment/assessment.test.tsx`](../../frontend/src/features/assessment/assessment.test.tsx).

## Local development notes

- Open the app at **http://127.0.0.1:5173**, never `localhost`: sign-in cookies (Phase 1) are tied to one host name.
- The dev server runs in the `web` container, binds to `0.0.0.0` and watches files by polling, because Docker on Windows does not pass file-change events from the D: drive.
- `node_modules` folders live in Docker volumes; run npm through `docker compose run --rm web …` (see [operations.md](operations.md)).
- **No PostCSS config.** Tailwind runs through its Vite plugin (`@tailwindcss/vite`). [`vite.shared.ts`](../../frontend/vite.shared.ts) sets `css.postcss` to an empty inline config, so Vite never searches the folders above the project for `postcss.config.*`. A stray `D:\postcss.config.mjs` once broke the CSS of the no-Docker setup ("Cannot find module '@tailwindcss/postcss'"). Don't add a PostCSS config to the project.

## Languages load on demand (2026-11-28)

Every language, English included, is its own chunk (`src/i18n/index.ts`, `i18next-resources-to-backend`). `main.tsx` waits for `i18nReady` before the first render, so no text flashes. The main bundle went from **585.61 kB (184.48 kB gzip)** to **526.82 kB (164.76 kB gzip)**; English is a 59.5 kB chunk and no longer grows the main bundle with each phase. Tests wait for `i18nReady` once in `src/test/setup.ts`.

## Phase 7 and 8 screens

Report cards (`features/reports/`), the public verification page `/verify/:school/:code` (outside the session guard), and fees (`features/fees/`): see [modules/reports.md](modules/reports.md) and [modules/fees.md](modules/fees.md). Money is shown from whole paise with `rupees()`, built from integers only.

## Navigation rule

A menu entry (`features/shell/navItems.ts`) shows when the person holds one of its abilities in any scope, or an exact `ability:scope`. A longer ability that only starts the same (`fees.receipt_cancel_request` against `fees.receipt_cancel`) does not count. Hiding is for tidiness only; the server checks every request. Tested in `navItems.test.ts`.

## Phase 9: apps, privacy, exports

- **App builds** (`VITE_APP_SHELL=mobile|desktop`): the API client sends a bearer token kept in memory only ([`stores/appToken.ts`](../../frontend/src/stores/appToken.ts), `getToken` in [`packages/api`](../../packages/api/src/index.ts)), never cookies or the CSRF call; [`lib/native.ts`](../../frontend/src/lib/native.ts) handles deep links (`deepLinkPath` allow-list), push registration and the desktop window closing. It is loaded only in app builds, so the browser bundle never fetches the native plugins. See [apps.md](apps.md).
- **Privacy screens** ([`features/privacy/`](../../frontend/src/features/privacy/)): `/privacy` for everyone (account menu: notice, grievance contact, a parent's consents, own requests) and `/privacy/office` (Privacy office: requests, notice editor, retention, incidents; tabs by permission). See [modules/privacy.md](modules/privacy.md).
- **School settings** gain the grievance contact fields.
- **Year-end wizard** gains the unpaid-dues step ([`features/reports/DuesStep.tsx`](../../frontend/src/features/reports/DuesStep.tsx)); **Apply** stays off until every balance is decided.
- **Fee reports** export to Excel or PDF (both watermarked).
- **Strict CSP:** no inline `<style>`; printing setup codes uses a constructed stylesheet ([`SetupCodesPage.tsx`](../../frontend/src/features/people/SetupCodesPage.tsx)).
- **Tests:** `features/privacy/privacy.test.tsx`, `features/reports/reports.test.tsx` (dues step), `lib/native.test.ts` (deep links, bearer client).
