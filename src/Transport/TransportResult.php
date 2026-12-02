<?php

namespace Klaxon\Laravel\Transport;

/**
 * Result of one HTTP call to the server. Status 0 = the request could not be completed (connection, timeout).
 */
final class TransportResult
{
    /** @param  array<string, mixed>|null  $json */
    public function __construct(
        public readonly int $status,
        public readonly ?array $json = null,
        public readonly ?int $retryAfter = null,
        public readonly ?string $error = null,
        public readonly string $body = '',
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** Short error description for state.json and klaxon:status. */
    public function describe(): string
    {
        if ($this->status === 0) {
            return 'connection failed: '.($this->error ?? 'unknown error');
        }

        $detail = is_string($this->json['error'] ?? null) ? $this->json['error'] : trim(substr($this->body, 0, 200));

        return 'HTTP '.$this->status.($detail !== '' ? ': '.$detail : '');
    }
}
