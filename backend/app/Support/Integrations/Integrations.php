<?php

namespace App\Support\Integrations;

use Illuminate\Contracts\Container\Container;
use RuntimeException;
use Throwable;

/**
 * The registry of outside services (config/integrations.php): which driver
 * each one uses, building that driver, and the status shown by
 * `php artisan integrations:check` and the console's Integrations page.
 *
 * Rules for a service with a driver setting (SMS_DRIVER, PUSH_DRIVER, ...):
 *  - not set: the service's `default.local` in local and testing, its
 *    `default.other` elsewhere; a null default means it must be set there;
 *  - a `dev_only` driver (log, array) is refused outside local and testing.
 * A service without one (payments: keys per school) lists every driver
 * this server may use.
 *
 * Status never holds a value from .env: only each key's name and whether
 * it is set.
 */
class Integrations
{
    public function __construct(private readonly Container $app) {}

    /** @return list<string> */
    public function services(): array
    {
        return array_keys((array) config('integrations.services', []));
    }

    /**
     * The driver the service uses. Throws when the setting is missing or
     * names a development driver outside local and testing.
     */
    public function driverName(string $service): string
    {
        $s = $this->service($service);
        $env = (string) ($s['driver_env'] ?? strtoupper($service).'_DRIVER');
        $local = $this->isLocalEnvironment();
        $driver = config((string) $s['driver_config']);

        if (! is_string($driver) || $driver === '') {
            $driver = $s['default'][$local ? 'local' : 'other'] ?? null;

            if (! is_string($driver) || $driver === '') {
                throw new RuntimeException("{$env} is not set. Configure a real {$s['label']} provider; nothing is silently dropped or logged in ".app()->environment().'.');
            }
        }

        if (in_array($driver, (array) ($s['dev_only'] ?? []), true) && ! $local) {
            throw new RuntimeException("{$env} [{$driver}] is allowed only in local and testing. Configure a real {$s['label']} provider for ".app()->environment().'.');
        }

        return $driver;
    }

    /**
     * The drivers in use: the chosen one, or for a service without a driver
     * setting every driver this server may use.
     *
     * @return list<string>
     */
    public function drivers(string $service): array
    {
        $s = $this->service($service);

        if (($s['driver_config'] ?? null) !== null) {
            return [$this->driverName($service)];
        }

        $devOnly = (array) ($s['dev_only'] ?? []);

        return array_values(array_filter(
            array_keys((array) $s['drivers']),
            fn (string $name) => $this->isLocalEnvironment() || ! in_array($name, $devOnly, true),
        ));
    }

    /** @return class-string<Provider> */
    public function driverClass(string $service, string $driver): string
    {
        $s = $this->service($service);
        $class = $s['drivers'][$driver] ?? null;

        if (! is_string($class) || ! is_subclass_of($class, Provider::class)) {
            throw new RuntimeException('Unknown '.($s['driver_env'] ?? $service).' ['.$driver.'].');
        }

        return $class;
    }

    /**
     * Builds the service's driver: `fromConfig()` when the class has one,
     * otherwise through the container.
     */
    public function make(string $service, ?string $driver = null): object
    {
        $class = $this->driverClass($service, $driver ?? $this->driverName($service));

        return method_exists($class, 'fromConfig') ? $class::fromConfig() : $this->app->make($class);
    }

    /**
     * One row per service and driver in use.
     *
     * @return list<array<string, mixed>>
     */
    public function status(bool $live = false): array
    {
        $rows = [];

        foreach ($this->services() as $service) {
            $s = $this->service($service);
            $driverEnv = ($s['driver_config'] ?? null) === null ? null : (string) ($s['driver_env'] ?? '');
            $base = [
                'service' => $service,
                'label' => (string) $s['label'],
                'note' => isset($s['note']) ? (string) $s['note'] : null,
                'test_send' => (bool) ($s['test_send'] ?? false),
            ];

            try {
                $drivers = $this->drivers($service);
            } catch (RuntimeException $e) {
                // Our own message from driverName(): names a setting, never a value.
                $rows[] = $base + [
                    'driver' => null, 'state' => 'error', 'local' => false, 'message' => $e->getMessage(),
                    'env' => $driverEnv === null ? [] : [['name' => $driverEnv, 'set' => $this->isSet((string) $s['driver_config'])]],
                    'missing' => [], 'packages' => [], 'live' => null,
                ];

                continue;
            }

            foreach ($drivers as $driver) {
                $rows[] = $base + $this->driverStatus($service, $driver, $driverEnv, $live);
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function driverStatus(string $service, string $driver, ?string $driverEnv, bool $live): array
    {
        $s = $this->service($service);
        $env = $driverEnv === null ? [] : [['name' => $driverEnv, 'set' => $this->isSet((string) $s['driver_config'])]];
        $class = $s['drivers'][$driver] ?? null;

        if (! is_string($class) || ! is_subclass_of($class, Provider::class)) {
            return ['driver' => $driver, 'state' => 'unknown', 'local' => false, 'message' => 'This driver is not in config/integrations.php, so it cannot be checked.', 'env' => $env, 'missing' => [], 'packages' => [], 'live' => null];
        }

        $missing = $class::missing();
        foreach ($class::env() as $name => $key) {
            $env[] = ['name' => $name, 'set' => ! in_array($name, $missing, true)];
        }
        $packages = $class::missingPackages();
        $state = match (true) {
            $class::local() => 'local',
            $packages !== [] => 'package_missing',
            $missing !== [] => 'missing',
            default => 'ready',
        };

        return [
            'driver' => $driver,
            'state' => $state,
            'local' => $class::local(),
            'message' => null,
            'env' => $env,
            'missing' => $missing,
            'packages' => $packages,
            'live' => $live ? $this->probe($class, $state)->toArray() : null,
        ];
    }

    /** @param  class-string<Provider>  $class */
    private function probe(string $class, string $state): Probe
    {
        if ($state === 'local') {
            return Probe::skipped('Local driver: nothing leaves the server.');
        }
        if ($state !== 'ready') {
            return Probe::skipped('Fill in the missing keys or packages first.');
        }

        try {
            return $class::probe();
        } catch (Throwable) {
            // Never the exception's text: it can hold a URL with a key in it.
            return Probe::fail('The live check failed unexpectedly.');
        }
    }

    /** @return array<string, mixed> */
    private function service(string $service): array
    {
        $s = config('integrations.services.'.$service);

        if (! is_array($s)) {
            throw new RuntimeException("Unknown integration service [{$service}].");
        }

        return $s;
    }

    private function isSet(string $key): bool
    {
        $value = config($key);

        return $value !== null && $value !== '';
    }

    private function isLocalEnvironment(): bool
    {
        return app()->environment('local', 'testing');
    }
}
