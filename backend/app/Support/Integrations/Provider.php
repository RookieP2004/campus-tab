<?php

namespace App\Support\Integrations;

/**
 * One driver of an outside service (SMS, email, file storage, push,
 * payments), as listed in config/integrations.php. What `integrations:check`
 * and the console's Integrations page ask of it. Static, so a driver whose
 * keys are missing can still say which ones without being built.
 *
 * A new provider later (another SMS company, WhatsApp) is one class that
 * implements the service's own contract (for SMS, SmsSender) and this one,
 * plus one line under that service's `drivers` in config/integrations.php.
 * Use the ChecksEnv trait for the usual answers.
 */
interface Provider
{
    /** True when nothing leaves the server (log, array, local disk, push off). */
    public static function local(): bool;

    /**
     * Every .env key this driver needs, as ENV_NAME => config key.
     *
     * @return array<string, string>
     */
    public static function env(): array;

    /**
     * The .env keys from env() whose config value is empty.
     *
     * @return list<string>
     */
    public static function missing(): array;

    /**
     * Composer packages this driver needs that are not installed.
     *
     * @return list<string>
     */
    public static function missingPackages(): array;

    /**
     * A live check that sends nothing to a real person (sign-in, balance,
     * ping). Called only when the driver is not local and nothing is missing.
     */
    public static function probe(): Probe;
}
