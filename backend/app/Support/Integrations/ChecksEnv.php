<?php

namespace App\Support\Integrations;

/**
 * The usual Provider answers: missing() from env(), no packages, not local.
 * A driver overrides what differs.
 */
trait ChecksEnv
{
    public static function local(): bool
    {
        return false;
    }

    /** @return array<string, string> */
    public static function env(): array
    {
        return [];
    }

    /** @return list<string> */
    public static function missing(): array
    {
        $missing = [];
        foreach (static::env() as $name => $key) {
            $value = config($key);
            if ($value === null || $value === '' || $value === []) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /** @return list<string> */
    public static function missingPackages(): array
    {
        return [];
    }

    public static function probe(): Probe
    {
        return static::local() ? Probe::skipped('Local driver: nothing leaves the server.') : Probe::skipped('No live check for this driver.');
    }
}
