<?php

namespace Tests\Concerns;

use RuntimeException;

/**
 * The tests drop and empty databases, so they run only against a MongoDB on
 * this machine, in Docker (host "mongo") or in CI (127.0.0.1): never against
 * a remote server such as a MongoDB Atlas cluster in backend/.env
 * (docs/report/how-to/use-atlas-locally.md). phpunit.xml forces the
 * database name but not the server, so this checks the server.
 */
final class LocalTestDatabase
{
    /** Hosts the tests may use. */
    public const HOSTS = ['127.0.0.1', 'localhost', '::1', 'mongo'];

    public static function assertLocal(string $dsn): void
    {
        $hosts = self::hosts($dsn);

        $remote = array_values(array_filter($hosts, fn (string $host): bool => ! in_array(strtolower($host), self::HOSTS, true)));
        if (str_starts_with(strtolower($dsn), 'mongodb+srv://') || $hosts === [] || $remote !== []) {
            throw new RuntimeException(
                'Refusing to run the tests against MongoDB at ['.implode(', ', $remote ?: $hosts ?: ['?']).']: tests drop databases and run only against '
                .implode(', ', self::HOSTS).'. Run them in Docker or on GitHub Actions (docs/report/how-to/use-atlas-locally.md).'
            );
        }
    }

    /**
     * The host names of a mongodb:// or mongodb+srv:// connection string,
     * without credentials or ports.
     *
     * @return list<string>
     */
    public static function hosts(string $dsn): array
    {
        if (preg_match('#^mongodb(?:\+srv)?://(?:[^@/]*@)?([^/?]*)#i', $dsn, $m) !== 1 || $m[1] === '') {
            return [];
        }

        $hosts = [];
        foreach (explode(',', $m[1]) as $hostPort) {
            $hosts[] = preg_match('/^\[([^\]]+)\]/', $hostPort, $v6) === 1 ? $v6[1] : explode(':', $hostPort)[0];
        }

        return $hosts;
    }
}
