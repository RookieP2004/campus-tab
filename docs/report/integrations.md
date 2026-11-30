# Integrations

Outside services Campus TAB talks to: what we send, what comes back and where the keys are kept. **Names of settings only — never key values.**

| Service | Phase | Used for | What we send | What comes back | Keys (names only) |
| --- | --- | --- | --- | --- | --- |
| Email (SMTP) | 0 (wired), used from 1 | OTP, notices, receipts | Recipient, subject, body | Delivery status | `MAIL_*` (outside local and testing, `MAIL_MAILER` of `log`, `array` or empty is an error: every send is refused, so no set-password link reaches a log file, and `integrations:check` exits 1) |
| Mailpit | 0 | Catches all email in development at http://127.0.0.1:8025 | — | — | none |
| SMS: MSG91 (DLT-registered) | 1 (log driver), v1.5 (MSG91) | Parent OTP, activation OTP, password links, password-changed notice, sole-Chief recovery code | Phone number, DLT sender id and template id, the message text | Accepted or refused (HTTP status only is logged) | `SMS_DRIVER=msg91`, `MSG91_AUTH_KEY`, `MSG91_SENDER_ID`, `MSG91_TEMPLATE_*` ([third-party keys](how-to/third-party-keys.md)) |
| Push: FCM (Android), APNs (iOS) | 3 (sender ready), 9 (delivery) | Notifications | Device token, the title "Campus TAB" and the generic text only (no names, content or data payload) | Sent, or "token gone" (the device is then forgotten) | `PUSH_DRIVER=native`, `FCM_CREDENTIALS`, `APNS_KEY`, `APNS_KEY_ID`, `APNS_TEAM_ID`, `APNS_BUNDLE_ID`, `APNS_SANDBOX`. Build side: `GOOGLE_SERVICES_JSON` GitHub secret. Firebase Analytics stays off |
| ClamAV | 9 | Virus scan of every upload | The uploaded file's bytes (inside our own network) | OK or what was found | `CLAMAV_HOST`, `CLAMAV_PORT` (no keys) |
| GitHub Actions | 9 | Building the apps | Source code | APK, installer, unsigned iOS/macOS builds | `ANDROID_KEYSTORE_*`, `GOOGLE_SERVICES_JSON`, `TAURI_*` secrets |
| Object storage (S3-compatible: AWS S3, Cloudflare R2, DigitalOcean Spaces) | v1.7 (every school file uses `FILES_DISK`) | Photos, documents, report PDFs | Files under `tenants/{tenant_id}/…` | Files served by the API's short-lived signed links (private bucket) | `FILES_DISK`, `S3_*` (`league/flysystem-aws-s3-v3` installed) |
| Gotenberg | 7 | Report-card PDFs | HTML | PDF | Phase 7 |
| Razorpay (per school) | 8 | Online fee payment | Order amount, receipt id | Signed webhook | Per school, encrypted in `gateway_accounts` |

In Phase 0 only SMTP to Mailpit is configured, and nothing sends mail yet.
