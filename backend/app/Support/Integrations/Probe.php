<?php

namespace App\Support\Integrations;

/**
 * The result of a live check. The message is always our own fixed text
 * (plus an HTTP status at most): never a provider's error body, a URL or an
 * exception message, which can carry a key.
 */
final class Probe
{
    private function __construct(
        public readonly string $result,
        public readonly string $message,
    ) {}

    public static function ok(string $message): self
    {
        return new self('ok', $message);
    }

    public static function fail(string $message): self
    {
        return new self('fail', $message);
    }

    /** No live call: a local driver, or nothing safe to call. */
    public static function skipped(string $message): self
    {
        return new self('skipped', $message);
    }

    /** @return array{result: string, message: string} */
    public function toArray(): array
    {
        return ['result' => $this->result, 'message' => $this->message];
    }
}
