<?php

namespace App\Support\Files;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one disk every school file goes through (photos, notice attachments,
 * leave documents, import uploads, report cards, letterheads, the logo):
 * FILES_DISK (config filesystems.files_disk), `local` by default, `s3` for
 * any S3-compatible bucket. Paths stay tenants/{tenant_id}/...
 *
 * Files are never public: they reach a screen only through the API's own
 * responses (signed, short-lived links for private files), streamed from the
 * disk, so no code here asks the disk for a local path or a bucket URL.
 */
final class SchoolFiles
{
    /** Headers on every private file the API serves. */
    public const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public static function diskName(): string
    {
        $name = config('filesystems.files_disk');

        return is_string($name) && $name !== '' ? $name : 'local';
    }

    public static function disk(): FilesystemAdapter
    {
        $disk = Storage::disk(self::diskName());

        return $disk instanceof FilesystemAdapter ? $disk : throw new RuntimeException('The files disk is not a Flysystem disk.');
    }

    /**
     * Streams a stored file (inline, or as a download when $download is true).
     *
     * @param  array<string, string>  $headers  added to the private headers
     */
    public static function response(string $path, ?string $name = null, array $headers = [], bool $download = false): StreamedResponse
    {
        return self::disk()->response($path, $name, [...self::PRIVATE_HEADERS, ...$headers], $download ? 'attachment' : 'inline');
    }

    /**
     * Copies a stored file to a temporary local file for a tool that needs a
     * path (the spreadsheet reader), runs $use with it and deletes the copy.
     *
     * @template T
     *
     * @param  callable(string): T  $use
     * @return T
     */
    public static function withLocalCopy(string $path, callable $use): mixed
    {
        $source = self::disk()->readStream($path);
        if (! is_resource($source)) {
            throw new RuntimeException('The stored file could not be read.');
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $base = tempnam(sys_get_temp_dir(), 'ctab-file-');
        if ($base === false) {
            throw new RuntimeException('No temporary file could be made.');
        }
        $local = $extension !== '' ? $base.'.'.$extension : $base;

        try {
            $target = fopen($local, 'wb');
            if ($target === false) {
                throw new RuntimeException('No temporary file could be made.');
            }
            stream_copy_to_stream($source, $target);
            fclose($target);

            return $use($local);
        } finally {
            fclose($source);
            @unlink($local);
            if ($local !== $base) {
                @unlink($base);
            }
        }
    }
}
