<?php

namespace App\Support\Integrations\Storage;

use App\Support\Integrations\ChecksEnv;
use App\Support\Integrations\Probe;
use App\Support\Integrations\Provider;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * FILES_DISK=s3: any S3-compatible store: Amazon S3, Cloudflare R2,
 * DigitalOcean Spaces (S3_ENDPOINT, and S3_USE_PATH_STYLE_ENDPOINT where the
 * provider wants it). The bucket stays private; files reach a screen only
 * through the API's own short-lived signed links, never a bucket URL.
 *
 * Needs league/flysystem-aws-s3-v3 (which brings the AWS SDK).
 *
 * Live check: asks whether one object exists (a HEAD request). Nothing is written.
 */
class S3Disk implements Provider
{
    use ChecksEnv;

    private const ADAPTER = 'League\Flysystem\AwsS3V3\AwsS3V3Adapter';

    public static function env(): array
    {
        return [
            'S3_ACCESS_KEY_ID' => 'filesystems.disks.s3.key',
            'S3_SECRET_ACCESS_KEY' => 'filesystems.disks.s3.secret',
            'S3_REGION' => 'filesystems.disks.s3.region',
            'S3_BUCKET' => 'filesystems.disks.s3.bucket',
        ];
    }

    public static function missingPackages(): array
    {
        return class_exists(self::ADAPTER) ? [] : ['league/flysystem-aws-s3-v3'];
    }

    public static function probe(): Probe
    {
        try {
            Storage::build(array_merge((array) config('filesystems.disks.s3'), ['throw' => true, 'report' => false]))
                ->fileExists('integrations-check/probe.txt');
        } catch (Throwable) {
            return Probe::fail('The bucket refused the keys or could not be reached.');
        }

        return Probe::ok('Signed in to the bucket (nothing written).');
    }
}
