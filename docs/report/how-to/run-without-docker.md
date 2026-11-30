# Run Campus TAB on a Windows PC without Docker (demos only)

## Quick start

In PowerShell, from the repository folder:

```powershell
Set-ExecutionPolicy -Scope Process Bypass        # lets this window run the scripts
.\scripts\windows\setup-native.ps1               # once: installs what is missing
```

`setup-native.ps1` installs PHP 8.4 (winget), the PHP mongodb extension 2.5.9 (from GitHub, SHA-256 checked, renamed to `php_mongodb.dll`), `php.ini` with the extensions Campus TAB needs, Composer 2 (`composer.phar` from getcomposer.org, SHA-256 checked), Node.js 22.22 or newer (through NVM for Windows if it manages Node on the PC, otherwise winget) and Mailpit (winget). It skips what is already installed, checks each one and lists anything that failed. Run it again after fixing a failure; it is safe to repeat.

Then:

1. **The database.** Either MongoDB Atlas: `copy backend\.env.native.example backend\.env` and put the cluster's connection string in `MONGODB_URI` ([use-atlas-locally.md](use-atlas-locally.md)); or MongoDB 8 on the PC as a replica set ([step 3](#3-mongodb-8-community-as-a-replica-set)).
2. **Open a new PowerShell window** (so it sees the new PATH), go to the repository folder, and run:

   ```powershell
   Set-ExecutionPolicy -Scope Process Bypass
   .\scripts\windows\start-native.ps1
   ```

3. The first time on an empty database: licence keys, the demo school and a console admin ([step 5](#5-first-run)).

Stop with `.\scripts\windows\stop-native.ps1`. The rest of this page explains each part, and how to install by hand (steps 1, 2 and 4 are what `setup-native.ps1` does).

The normal way to run Campus TAB is Docker (`infra/docker-compose.yml`, [demo-school.md](demo-school.md)). This page is for a demo on a Windows 10 or 11 PC where Docker cannot run. Nothing here changes the Docker setup.

In this mode everything runs directly on the PC at `127.0.0.1`:

| Part | Docker | This mode |
| --- | --- | --- |
| API, queue, scheduler, Reverb | containers | PHP 8.4 on the PC, each in its own window |
| School app, console | `web`, `console` containers | Node 22 (Vite) on the PC |
| Database | `mongo` container | MongoDB 8 Community as a Windows service (or MongoDB Atlas) |
| Cache, sessions | Redis | files in `backend/storage` |
| Queue | Redis + Horizon | MongoDB (`jobs` collection), no Horizon |
| Email | Mailpit container | Mailpit on the PC |
| PDFs | Gotenberg | **none** (`REPORTS_PDF_DRIVER=off`) |
| Virus scanning | ClamAV container | **none** (`VIRUS_SCAN_DRIVER=off`), or ClamAV for Windows |

The settings are in [`backend/.env.native.example`](../../../backend/.env.native.example). [`scripts/windows/setup-native.ps1`](../../../scripts/windows/setup-native.ps1) installs the programs; [`scripts/windows/start-native.ps1`](../../../scripts/windows/start-native.ps1) checks everything, prepares what is needed and starts it; [`scripts/windows/stop-native.ps1`](../../../scripts/windows/stop-native.ps1) stops it.

> **Demos only.** The "off" PDF and virus-scan drivers are refused unless `APP_ENV=local`. Never put real school data on a demo PC.

## 1. PHP 8.4 (x64, Thread Safe)

**Quickest: winget.** In PowerShell: `winget install --id PHP.PHP.8.4 --source winget`. It installs PHP 8.4 x64 Thread Safe (and the Visual C++ runtime if missing) into `%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe` and adds that folder to PATH. Use that folder wherever this page says `C:\php`. **Open a new PowerShell** afterwards: windows that were already open don't see the new PATH.

**Or by hand:**

1. Install the Microsoft Visual C++ Redistributable for Visual Studio 2015–2022 (x64): <https://aka.ms/vs/17/release/vc_redist.x64.exe>.
2. From <https://windows.php.net/download/>, download **PHP 8.4, VS17 x64 Thread Safe** (the `.zip`), and unzip it to `C:\php`.
3. Add `C:\php` to PATH: **Start → "Edit the system environment variables" → Environment Variables → Path → Edit → New → `C:\php`**. Open a new PowerShell and check: `php -v` shows `PHP 8.4.x … (ZTS Visual C++ 2022 x64)`.

Then, either way:

4. Copy `php.ini-development` to `php.ini` in the PHP folder and set:

   ```ini
   extension_dir = "ext"
   extension=curl
   extension=fileinfo
   extension=gd
   extension=intl
   extension=mbstring
   extension=openssl
   extension=sodium
   extension=sockets
   extension=zip
   extension=mongodb
   memory_limit = 512M
   upload_max_filesize = 12M
   post_max_size = 16M
   ```

   (Remove the `;` in front of the lines that are already there; add `extension=mongodb`.)
5. **The mongodb extension.** From <https://github.com/mongodb/mongo-php-driver/releases>, take the release Docker uses (**2.5.9**, see `infra/docker/api/Dockerfile`; any 2.5.x works) and download the Windows file for **PHP 8.4, Thread Safe, x64**: `php_mongodb-2.5.9-8.4-ts-vs17-x86_64.zip`. The DLL inside is named `php_mongodb-2.5.9-8.4-ts-vs17-x86_64.dll`: copy it into the PHP folder's `ext` and **rename it `php_mongodb.dll`** (otherwise `extension=mongodb` doesn't find it). The three parts must match: 8.4, `ts` (not `nts`) and `x86_64`; otherwise PHP says "Unable to load dynamic library".
6. Check: `php -m` lists `mongodb`, `intl`, `mbstring`, `openssl`, `fileinfo`, `curl` and `zip`; `php -r "echo phpversion('mongodb');"` prints `2.5.9`.

PHP on Windows has no `pcntl` or `posix`. Only Horizon (Docker) asks for them, so the start script runs `composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix`.

## 2. Composer and Node 22

- **Composer 2** (winget has no Composer package): run the installer from <https://getcomposer.org/Composer-Setup.exe>; it finds `php.exe` on PATH. Or put `composer.phar` from <https://getcomposer.org/download/latest-stable/composer.phar> (check it against the `.sha256sum` next to it) in the PHP folder with a `composer.bat` holding `@php "%~dp0composer.phar" %*`. Check: `composer --version`.
- **Node.js 22 LTS** (x64 `.msi`): <https://nodejs.org/en/download>. Check: `node -v` shows `v22.…`. Use **22.22 or newer**: some locked packages (react-router, jsdom) ask for it, and npm warns on older 22.x (the dev servers still run; the start script warns too).

## 3. MongoDB 8 Community, as a replica set

Campus TAB uses transactions, which need a replica set (one member is enough).

1. Download **MongoDB Community Server 8.0** (Windows x64, `.msi`) from <https://www.mongodb.com/try/download/community> and install it as a **Windows service** (the default). Also install **mongosh** from <https://www.mongodb.com/try/download/shell>.
2. Open `C:\Program Files\MongoDB\Server\8.0\bin\mongod.cfg` in Notepad **as administrator** and add, at the end:

   ```yaml
   replication:
     replSetName: rs0
   ```

   Keep `net: bindIp: 127.0.0.1` as it is.
3. Restart the service, in PowerShell **as administrator**: `Restart-Service MongoDB` (or **services.msc → MongoDB Server → Restart**).
4. Start the replica set, once:

   ```powershell
   mongosh --eval 'rs.initiate({ _id: "rs0", members: [{ _id: 0, host: "127.0.0.1:27017" }] })'
   ```

   Check: `mongosh --eval 'rs.status().ok'` prints `1`.

**Or MongoDB Atlas** instead of installing MongoDB (switching both ways, and what must never run against it: [use-atlas-locally.md](use-atlas-locally.md)): create a free cluster at <https://www.mongodb.com/cloud/atlas/register>, add a database user, allow your IP address (**Network Access**), and put its connection string in `backend\.env`:

```ini
MONGODB_URI="mongodb+srv://<user>:<password>@<cluster>.mongodb.net/?retryWrites=true&w=majority"
```

Atlas clusters are replica sets already. Demo data goes to the internet, so use it only for demo data. Every write is a round trip over the internet: the migrations take about 30 seconds and the demo seeder about 6 minutes on a free (M0) cluster, and screens are slower than with a local MongoDB.

## 4. Mailpit, and ClamAV (optional)

- **Mailpit** catches every email (set-password links, notices): `winget install --id axllent.mailpit --source winget` (puts `mailpit` on PATH), or download `mailpit-windows-amd64.zip` from <https://github.com/axllent/mailpit/releases>, unzip `mailpit.exe` to a folder on PATH (or anywhere, and set `MAILPIT_EXE` to its full path). The start script runs it on SMTP `127.0.0.1:1025`, web <http://127.0.0.1:8025>.
- **ClamAV for Windows** (optional): with it, uploads are scanned as in Docker. Install from <https://www.clamav.net/downloads> (Windows x64 `.msi`), copy `conf_examples\freshclam.conf.sample` and `clamd.conf.sample` to `freshclam.conf` and `clamd.conf` in the ClamAV folder, delete the `Example` line in each, and in `clamd.conf` set `TCPSocket 3310` and `TCPAddr 127.0.0.1`. Run `freshclam.exe` once (downloads the virus definitions), then `clamd.exe` (leave it running). In `backend\.env`: `VIRUS_SCAN_DRIVER=clamav`, `CLAMAV_HOST=127.0.0.1`, `CLAMAV_PORT=3310`.

  Without ClamAV, `VIRUS_SCAN_DRIVER=off`: uploads are accepted and each one is recorded in the audit log as **upload.not_scanned** (field, size and SHA-256, never the content).

## 5. First run

Stop Docker's Campus TAB first if it runs on this PC (`docker compose -f infra\docker-compose.yml stop`): both use ports 8000, 8080, 5173, 5174, 1025 and 8025.

In PowerShell, from the repository folder:

```powershell
Set-ExecutionPolicy -Scope Process Bypass        # lets this window run the scripts
.\scripts\windows\start-native.ps1
```

Run it in Windows PowerShell 5.1 or PowerShell 7. Open a new window after installing anything, so PATH is current.

The script checks PHP 8.4 with its extensions, Composer, Node 22, MongoDB as a replica set and Mailpit, and **says exactly what is missing** (then stops). When everything is there, it copies `backend\.env` from `backend\.env.native.example` (first run), sets `APP_KEY`, runs `composer install`, `npm install` and `php artisan migrate` when needed, and opens seven windows: API (8000), queue worker, scheduler, Reverb (8080), school app (5173), console (5174) and Mailpit (8025).

Then, once, in a new PowerShell in `backend\`:

```powershell
php artisan licence:keygen --write                          # licence signing keys into .env
php artisan migrate                                        # already done by the script; safe to repeat
php artisan db:seed --class=DemoSchoolSeeder               # Sunrise Public School (SUNRISE-BPL)
php artisan platform:create-admin "Demo Admin" admin@campustab.test
```

After `licence:keygen --write`, close the API window and run the start script again (stop first), so the API reads the new keys.

- **School app:** <http://127.0.0.1:5173>, school code `SUNRISE-BPL`, the demo logins and password in [demo-school.md](demo-school.md).
- **Console:** open the set-password email in Mailpit (<http://127.0.0.1:8025>), choose a password, sign in at <http://127.0.0.1:5174> and set up an authenticator.
- **Parent and OTP codes:** SMS is `log` here: codes are in `backend\storage\logs\laravel.log`.

Use **`127.0.0.1`**, not `localhost`, in the browser: sign-in cookies are set for `127.0.0.1`.

**Stop:** `.\scripts\windows\stop-native.ps1` closes the seven windows and what runs in them. MongoDB keeps running as a Windows service.

## 6. What does not work in this mode

- **PDFs.** No Gotenberg: report cards are generated, published and shown on screen as usual, but without a PDF. **Download PDF** says "PDFs aren't available on this computer" (`pdf_unavailable`), and so does the fee report's PDF export (its Excel export works). The QR verification page works.
- **Virus scanning**, unless ClamAV for Windows is installed (step 4).
- **The Horizon dashboard** (`/horizon`) needs Redis: it shows a short page instead. Jobs run in the **queue worker** window; failed ones: `php artisan queue:failed`.
- **Speed.** `php artisan serve` handles one request at a time, so screens that load many things at once are slower than in Docker. Fine for a demo, not for many users.
- **Real SMS, email and push:** text messages go to the log, email to Mailpit, push to the log, as in Docker's local setup.
- **The load test** (`infra/loadtest`) and anything else that needs the Docker network.
- **Running the tests.** Never on this PC when `backend\.env` points at Atlas: they run on GitHub Actions for every pull request ([use-atlas-locally.md](use-atlas-locally.md)).
- Keep the **scheduler** and **queue worker** windows open: without them, reminders, demand raising and background report-card runs do not happen.

## Change history

| Date | What changed |
| --- | --- |
| 2026-11-30 | Page created: running without Docker for demos (`.env.native.example`, start and stop scripts, "off" PDF and virus-scan drivers, the queue on MongoDB). |
| 2026-11-30 | After the first real run on a PC: winget for PHP and Mailpit, Composer without winget, renaming the mongodb DLL, `extension=gd`, Node 22.22 or newer, Atlas timings, a link to [use-atlas-locally.md](use-atlas-locally.md). The scripts were fixed for Windows PowerShell 5.1 (see the CHANGELOG). |
| 2026-11-30 | Quick start at the top: `setup-native.ps1` installs PHP 8.4 with the mongodb extension and `php.ini`, Composer, Node 22.22 or newer and Mailpit; then `start-native.ps1`. |
