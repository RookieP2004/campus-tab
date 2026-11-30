# Use MongoDB Atlas as the database on a PC

In the no-Docker demo mode ([run-without-docker.md](run-without-docker.md)), the database can be a **MongoDB Atlas** cluster instead of MongoDB installed on the PC. This page covers switching between the two, and what must **never** run against Atlas.

Atlas holds demo data only (the demo school, made-up names). Never put real school data in it.

## What lives where

| | Local MongoDB | Atlas |
| --- | --- | --- |
| `MONGODB_URI` in `backend\.env` | `mongodb://127.0.0.1:27017/?replicaSet=rs0` | `mongodb+srv://<user>:<password>@<cluster>.mongodb.net/?retryWrites=true&w=majority` |
| Replica set (transactions) | `rs0`, set up once ([run-without-docker.md](run-without-docker.md), step 3) | built in |
| Speed | fast | every write crosses the internet: migrations about 30 seconds, the demo seeder about 6 minutes on a free (M0) cluster |
| Who can reach it | this PC only | IP addresses allowed in Atlas **Network Access** |

The Atlas connection string carries the database user's password. It lives only in `backend\.env`, which git never commits. Don't paste it into chat, issues, screenshots or logs. The start script masks the password when it has to show the address.

## Switch to Atlas

1. In Atlas: a cluster (the free M0 tier works), a **database user** (Database Access), and this PC's IP address under **Network Access**. A home IP address often changes; when the start script says MongoDB is not reachable, check this first.
2. Stop Campus TAB: `.\scripts\windows\stop-native.ps1`.
3. In `backend\.env`, comment out the local line and put in the Atlas one (Atlas → **Connect → Drivers** gives it):

   ```ini
   # MONGODB_URI="mongodb://127.0.0.1:27017/?replicaSet=rs0"
   MONGODB_URI="mongodb+srv://<user>:<password>@<cluster>.mongodb.net/?retryWrites=true&w=majority"
   MONGODB_DATABASE=campus_tab
   ```

   A password with `@`, `:`, `/`, `?`, `#` or `%` must be percent-encoded (`@` is `%40`).
4. Start: `.\scripts\windows\start-native.ps1`. It checks that the cluster answers as a replica set (it names Atlas's set, for example `atlas-…-shard-0`) and runs `php artisan migrate --force`, which only **adds** collections and indexes.
5. The first time on an empty cluster, in `backend\`:

   ```powershell
   php artisan db:seed --class=DemoSchoolSeeder        # about 6 minutes; does nothing if SUNRISE-BPL exists
   php artisan platform:create-admin "Name" admin@campustab.test
   ```

   The set-password link appears in the window and in Mailpit (<http://127.0.0.1:8025>).

## Switch back to the local MongoDB

1. `.\scripts\windows\stop-native.ps1`.
2. In `backend\.env`, comment out the Atlas line and bring back `MONGODB_URI="mongodb://127.0.0.1:27017/?replicaSet=rs0"`.
3. Make sure the MongoDB Windows service runs (services.msc), then `.\scripts\windows\start-native.ps1`. The two databases are separate: data made on one is not on the other. Seed the local one too if it is empty.

Keep the Atlas line commented out in `.env` rather than deleting it, so switching back is one edit. Back up `.env` before editing (for example `backend\.env.backup-before-native`; every `.env.*` file is git-ignored).

## Never against Atlas

These drop or empty data. Don't run them while `backend\.env` points at Atlas:

| Never | Why |
| --- | --- |
| The test suites: `vendor\bin\pest`, `composer test`, `php artisan test`, `npm run test` | The tests drop and empty databases. They run on **GitHub Actions** for every pull request (`.github/workflows/ci.yml`) and in Docker, each against its own throwaway MongoDB. The test reset (`Tests\Concerns\LocalTestDatabase`) also refuses any server other than `127.0.0.1`, `localhost`, `::1` or Docker's `mongo`. |
| `php artisan migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` | They drop collections. |
| `php artisan tinker` code that deletes, or `mongosh` `dropDatabase()` / `drop()` / `deleteMany()` | The same, by hand. |
| The load test (`infra/loadtest`) | It needs the Docker network, and it writes thousands of records. |

Safe against Atlas: `php artisan migrate --force` (it only adds), the demo seeders (they only add, and do nothing when their data is there), `platform:create-admin`, and using the app.

On this PC, run only the checks that touch no database:

```powershell
cd backend
vendor\bin\pint --test
vendor\bin\phpstan analyse --memory-limit=1G
cd ..
npm run lint --workspace @campus-tab/frontend
npm run typecheck --workspace @campus-tab/frontend
```

## What the free Atlas tier does and doesn't do

On the first run (M0, 2026-11-30) everything Campus TAB needs worked: transactions, all 21 migrations and their indexes, the MongoDB queue and the demo seeder. Limits to know: 512 MB of storage, shared CPU, and no backups you can restore yourself. Fine for the demo school, not for anything real.

## Change history

| Date | What changed |
| --- | --- |
| 2026-11-30 | Page created: Atlas as the database of the no-Docker demo mode, switching both ways, what never runs against Atlas, tests on GitHub Actions. |
