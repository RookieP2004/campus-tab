# Third-party keys: SMS, email, file storage, push, payments

Every outside service Campus TAB talks to sits behind one interface with a **local driver** (for development and tests: nothing leaves the server) and a **real driver**. The driver is chosen in the server's `backend/.env`; the keys go there too and nowhere else. [`backend/.env.example`](../../../backend/.env.example) lists every key, blank. Never commit a real value, and never paste one into a ticket, chat or this report.

The one exception is online fee payments: each school enters **its own** Razorpay keys in the app (Fees › Online payments). They are stored encrypted per school (`gateway_accounts`, Laravel's encrypter with `APP_KEY`) and never shown again or written to the audit log.

## Check what is set

```bash
cd infra
docker compose exec -T api php artisan integrations:check            # driver, keys set or missing, packages
docker compose exec -T api php artisan integrations:check --live     # plus a live check per service
docker compose exec -T api php artisan integrations:check --service=sms --live --json
```

For each service it prints the driver, whether it is configured, the names of the missing `.env` keys and any missing Composer package. With `--live` it runs a check that **sends nothing to a real person** (a sign-in, a balance or quota read, a HEAD request); local drivers are never called. It never prints a key's value: only its name and "set" or "not set". The exit code is 1 when anything is missing or a live check fails, so a deploy script can stop on it. A `--live` run is written to the platform audit log.

The platform console shows the same report on its **Integrations** page (read-only), with **Send test** for SMS and email. The server sends the test only to the signed-in admin's own number or email (the client cannot name a recipient), audits each test and allows 3 tests per admin per 10 minutes. A console admin's number is set on the server only:

```bash
docker compose exec -T api php artisan platform:admin-phone admin@campustab.test +919800000000
```

## SMS: MSG91 (India)

| `.env` key | What it is | Where to get it |
| --- | --- | --- |
| `SMS_DRIVER` | `msg91` in production; `log` (writes to `storage/logs`) and `array` (tests) work only when `APP_ENV` is `local` or `testing` | — |
| `MSG91_AUTH_KEY` | API auth key (secret) | MSG91 dashboard › API › Auth key. Whitelist the server's IP there |
| `MSG91_SENDER_ID` | The DLT-approved sender id (header), 6 letters | Your DLT portal, after the header is approved; add the same header in MSG91 |
| `MSG91_TEMPLATE_<TYPE>` | The DLT template id (19 digits) for each message type below | Your DLT portal, after each content template is approved |
| `MSG91_BASE_URL`, `MSG91_ROUTE`, `MSG91_COUNTRY` | Optional: `https://api.msg91.com`, `4` (transactional), `91` | — |

Sending uses `POST /api/v2/sendsms` with the auth key in the `authkey` header (the live balance check too: the key is never in a URL), the sender id and `DLT_TE_ID` (the template id of the message type). The live check reads the SMS balance (`GET /api/balance.json`); MSG91 takes the key as a query parameter there, so the check never logs or prints its URL. A refused send logs only the HTTP status and the message type, never the text (it can hold an OTP).

### The message types and their templates

Every text message the app sends today, with its template key. Register each text as a DLT **content template** (category: service implicit / transactional), with `{#var#}` where the app fills a value in. The text the app sends must match the approved template exactly, or the operator drops it.

| Type (`SmsSender::…`) | `.env` key | Sent by | Text to register |
| --- | --- | --- | --- |
| `parent_otp` | `MSG91_TEMPLATE_PARENT_OTP` | Parent sign-in with OTP | `Your Campus TAB sign-in code for {#var#} is {#var#}. It works for {#var#} minutes. Do not share it.` |
| `activation_otp` | `MSG91_TEMPLATE_ACTIVATION_OTP` | Licence activation | `Campus TAB activation code for {#var#}: {#var#}. Valid for {#var#} minutes.` |
| `password_set_link` | `MSG91_TEMPLATE_PASSWORD_SET_LINK` | New account without email | `Set your Campus TAB password for {#var#}: {#var#} (works once, for {#var#}).` |
| `password_reset_link` | `MSG91_TEMPLATE_PASSWORD_RESET_LINK` | Forgot password without email | `Reset your Campus TAB password for {#var#}: {#var#} (works once, for {#var#}).` |
| `password_changed` | `MSG91_TEMPLATE_PASSWORD_CHANGED` | Password changed, account without email | `Your Campus TAB password for {#var#} was just changed. If this was not you, tell your school office at once.` |
| `chief_recovery_otp` | `MSG91_TEMPLATE_CHIEF_RECOVERY_OTP` | Sole-Chief recovery from the console | `Campus TAB: code to restore the Chief Admin sign-in for {#var#}: {#var#}. Read it only to Campus TAB support. Valid {#var#} minutes.` |
| `integration_test` | `MSG91_TEMPLATE_INTEGRATION_TEST` | Console › Integrations › Send test | `Campus TAB test message from the platform console. If you got this, SMS works.` |

A long link in a `{#var#}` may need the DLT portal's URL whitelisting (register the app's domain) or MSG91's short-URL option; check with MSG91 before the first send.

### DLT steps (India, TRAI rules)

1. **Register the entity** (the business that sends) on one operator's DLT portal: Jio TrueConnect, Airtel DLT, Vodafone Idea Vilpower, BSNL, or Smartping. You need the company's PAN, GST or incorporation certificate and a letter of authorisation. One registration works across operators. Note the **Entity ID** (PE ID).
2. **Register the header** (sender id): 6 letters for transactional and service messages, e.g. a short form of the brand. Approval usually takes a day or two. This becomes `MSG91_SENDER_ID`.
3. **Register a content template** for each row of the table above, linked to that header, type "Service Implicit" (OTPs and account messages). Use `{#var#}` for each value. Approval gives each one a **template id**.
4. **Add the Entity ID, header and templates in MSG91** (DLT settings), so MSG91 sends under them.
5. **Put the ids in `.env`**: the header in `MSG91_SENDER_ID`, each template id in its `MSG91_TEMPLATE_<TYPE>`; set `SMS_DRIVER=msg91` and `MSG91_AUTH_KEY`.
6. **Check**: `php artisan integrations:check --live` (balance read), then Console › Integrations › Send test, which texts only your own number.

A new kind of text message later needs a new constant in `App\Support\Sms\SmsSender` (and in `TYPES`), a new DLT template, and its id under `services.sms.msg91.templates` in `config/services.php` from a new `MSG91_TEMPLATE_<TYPE>` key.

## Email: SMTP or Amazon SES

| `.env` key | What it is | Where to get it |
| --- | --- | --- |
| `MAIL_MAILER` | `smtp` (any SMTP server, Mailpit in development), `ses` (Amazon SES API), `log`, `array` | — |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME` | The SMTP server, e.g. `email-smtp.ap-south-1.amazonaws.com`, `587` | The provider's SMTP settings |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | SMTP sign-in (secret) | The provider; for SES: SES console › SMTP settings › Create SMTP credentials |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Sender; the domain must be verified with the provider (SPF, DKIM) | Your DNS |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION` | For `MAIL_MAILER=ses`: an IAM user allowed `ses:SendRawEmail` and `ses:GetSendQuota` | AWS IAM |

**SES:** `MAIL_MAILER=ses` uses Laravel's SES API transport (the `aws/aws-sdk-php` package is installed). SES's SMTP interface also works with `MAIL_MAILER=smtp` and the SES SMTP host and credentials.

Live check: SMTP connects, says EHLO and signs in, then quits; SES reads the sending quota. Neither sends an email.

## File storage: local or S3-compatible

| `.env` key | What it is |
| --- | --- |
| `FILES_DISK` | `local` (the server's disk, default) or `s3` |
| `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY` | Access key pair (secret) |
| `S3_REGION` | AWS region (e.g. `ap-south-1`); Cloudflare R2: `auto`; Spaces: the region, e.g. `blr1` |
| `S3_BUCKET` | A **private** bucket |
| `S3_ENDPOINT` | Empty for AWS S3; R2: `https://<account id>.r2.cloudflarestorage.com`; Spaces: `https://<region>.digitaloceanspaces.com` |
| `S3_USE_PATH_STYLE_ENDPOINT` | `true` for providers that need path-style addresses (MinIO, some R2 set-ups) |

Where to get them: AWS IAM (a user limited to the bucket); Cloudflare dashboard › R2 › Manage API tokens; DigitalOcean › API › Spaces keys. The `S3_*` keys fall back to the older `AWS_*` names when unset.

The bucket is never public. Photos, documents and report PDFs reach a screen only through the API's own short-lived signed links (5 minutes by default), as today on the local disk. The `s3` disk needs the **`league/flysystem-aws-s3-v3`** Composer package (it brings the AWS SDK), which is installed. Live check: one HEAD request for an object; nothing is written.

**What the switch covers:** every school file goes through the one disk `FILES_DISK` names (`App\Support\Files\SchoolFiles`): paper-register photos, notice attachments, leave documents (encrypted before they are written), student and staff import uploads, report-card PDFs, report letterheads and the school logo, plus the retention purge and the console's storage figure. Files are streamed from the disk with the same private headers (`Cache-Control: private, no-store`, `nosniff`); the import reader works on a temporary local copy that is deleted afterwards. Generated exports (Excel and PDF reports) are built in the server's temporary folder and sent straight away, so they never touch the disk. Switching an existing school from `local` to `s3` does not move its files: copy `storage/app/private/tenants/` into the bucket (same paths) first.

## Push: FCM and APNs

| `.env` key | What it is | Where to get it |
| --- | --- | --- |
| `PUSH_DRIVER` | `native` (FCM for Android, APNs for iPhone), `none` (off), `log`, `array` (local and testing only). Not set: `log` locally, `none` elsewhere | — |
| `FCM_CREDENTIALS` | The Firebase service account JSON, or that JSON in base64 (secret) | Firebase console › Project settings › Service accounts › Generate new private key |
| `APNS_KEY`, `APNS_KEY_ID`, `APNS_TEAM_ID` | The `.p8` key (or base64; secret), its key id, the team id | Apple Developer › Keys (Apple Push Notifications service) |
| `APNS_BUNDLE_ID`, `APNS_SANDBOX` | `in.campustab.app`; `true` for development builds | — |

Either side alone is enough (Android before the Apple account exists). Live check: FCM signs in to Google for an access token; APNs sends to a device token that cannot exist (all zeros), so Apple answers "bad device token" when it accepts the key. No device gets anything.

## Payments: Razorpay (test and live)

| `.env` key | What it is |
| --- | --- |
| `RAZORPAY_LIVE_ENABLED` | `false` (default): schools may save only test keys (`rzp_test_…`). `true`: live keys (`rzp_live_…`) are accepted too |
| `RAZORPAY_API_URL` | Optional, `https://api.razorpay.com/v1` |

The keys themselves are each school's: its Chief Admin enters the key id, key secret and webhook secret in Fees › Online payments (Razorpay dashboard › Account & Settings › API keys, and › Webhooks for `payment.captured` and `order.paid` to `/api/v1/webhooks/payments/razorpay`). The mode follows the key id and is shown on the gateway settings. The `fake` gateway is for local and testing only. Live check: an unauthenticated request to the API proves Razorpay is reachable from the server; school keys are not tried.

## Add a provider

A new provider is **one driver class and one config line**; nothing else changes. For example, another SMS company:

```php
// backend/app/Support/Sms/AcmeSmsSender.php
class AcmeSmsSender implements Provider, SmsSender
{
    use ChecksEnv;                     // missing() from env(), no packages, not local

    public static function env(): array
    {
        return ['ACME_API_KEY' => 'services.sms.acme.key', 'ACME_SENDER_ID' => 'services.sms.acme.sender'];
    }

    public function send(string $to, string $message, string $type = ''): void
    {
        // Laravel's HTTP client; the template id from config by $type; never log the text or the key.
    }

    public static function probe(): Probe
    {
        // A balance or account call that sends nothing; Probe::ok('...') or Probe::fail('...'), our own words only.
    }
}
```

```php
// backend/config/integrations.php, services.sms.drivers
'acme' => AcmeSmsSender::class,
```

Then put its keys in `config/services.php` from `env()` and list them (blank) in `backend/.env.example`. `SMS_DRIVER=acme` selects it; `integrations:check` and the console page pick it up on their own. A WhatsApp sender works the same way (it implements `SmsSender` with approved WhatsApp templates per message type). A new payment gateway implements `PaymentGateway` and `Provider` and goes under `services.payments.drivers`.
