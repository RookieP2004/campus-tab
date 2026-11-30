<?php

namespace App\Support\Uploads;

/**
 * No virus scanning on this computer (VIRUS_SCAN_DRIVER=off): for demos on
 * a PC without Docker and without ClamAV. Uploads are accepted, and each one
 * is recorded in the audit log as `upload.not_scanned` (ScanUploadedFiles).
 * Allowed only when APP_ENV=local (AppServiceProvider), like the log mailer.
 */
class OffVirusScanner implements VirusScanner
{
    public function scan(string $path): ?string
    {
        return null;
    }
}
