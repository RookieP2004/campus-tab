# 0019 — The platform console is its own app on its own address

Date: 2026-11-29 · Console split · Status: accepted (owner's request)

**Context.** Until now the platform console lived inside the school web app, at `/console` on the same address, in the same router and the same build. Every school user's browser downloaded a route table that named the console, the phone and desktop apps were built from that same bundle, and the console's API answered every browser origin the school app was allowed from and every IP address. The console is for our team only, so none of that was needed, and every part of it showed that a console exists.

**Decision.**

1. **Two front-end builds.** The school app is `frontend/index.html` → `src/main.tsx` → `src/app/routes.tsx`, built to `dist/`. The console is `frontend/console/index.html` → `src/console/main.tsx` → `src/console/routes.tsx` (paths at the root: `/sign-in`, `/schools/{code}` …), built to `dist-console/` with `vite.console.config.ts`. The school router has no `/console` routes, so `/console` there is the ordinary "page not found". The school dev server also refuses the console's page and source files.
2. **Shared code is explicit.** What both apps use lives in `src/shared/` (and the existing `components/`, `lib/`, `stores/`, `i18n/`, `theme/`, `styles/`, `app/Providers.tsx`, `packages/*`). Console strings moved to `locales/<code>/console.json`, which only the console loads.
3. **A build check, not a promise.** Each build writes `build-reports/<app>.json` (every source file in the output; not deployed). `npm run check:bundles` fails if console code or the console's strings are in the school build, or school screens are in the console build. CI runs it after both builds. The Android, iOS, Windows and macOS apps are built from `dist/` only.
4. **Its own address.** Locally the `console` container serves it on `CONSOLE_PORT` (5174). `CONSOLE_URL` is the one source for console links (the set-password link and the security-alert email) and the console's origin.
5. **The platform API answers only the console.** CORS for `/api/v1/platform/*` allows only the console's origin, with credentials. The school API never allows the console's origin, and the apps' local origins reach the school API only.
6. **Optional IP allow list.** `PLATFORM_ALLOWED_IPS` (IPs or CIDR ranges; empty allows all). Any other address gets exactly the 404 of a route that does not exist (same body and headers). The check runs last before routing, after `TrustProxies`, CORS and the security headers, and before any sign-in. Each attempt is written to the platform audit log (`console.ip_refused`), at most once a minute per address so a scan cannot flood the log. In production it is set to the office IP.
7. **Credentials stay apart, both ways (unchanged, now tested together).** School tokens and school sessions open no platform route. A console session opens no school route. A platform token opens a school route only as a support session for an active grant from that school's Chief; a plain platform token, even with every ability, is refused.

**Why not just hide the menu link, or protect `/console` with a route guard?** Hiding is not protection: the code, the route names and the API calls would still ship to every school user and into the phone apps. A separate build removes them, and a separate origin lets the server refuse browsers on the school's address.

**Consequences.**

- Production needs a second domain for the console (for example `console.`), serving `dist-console/`, with `CONSOLE_URL` set and the domain in `SANCTUM_STATEFUL_DOMAINS`; see `pilot/before-going-live.md`.
- An existing `backend/.env` needs `127.0.0.1:5174` in `SANCTUM_STATEFUL_DOMAINS` (`php artisan serve` prefers that file to Docker's settings).
- A set-password link sent before this change points at `…:5173/console/set-password`, which is now "page not found". Send a new one with `php artisan platform:create-admin --resend <email>`.
- Both apps still share one browser host locally (127.0.0.1), so they share cookies: signing in to one still signs the browser out of the other (decision 0010). Separate domains in production keep them fully apart.
- Tests: `tests/Feature/Platform/ConsoleSeparationTest.php`; `frontend/src/console/console.test.tsx`; `npm run check:bundles`.
