<?php

namespace Klaxon\Laravel\Transport;

/**
 * Výsledek jednoho HTTP volání na server. Status 0 = požadavek se nepodařilo dokončit (spojení, timeout).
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

    /** Krátký popis chyby pro state.json a klaxon:status. */
    public function describe(): string
    {
        if ($this->status === 0) {
            return 'spojení selhalo: '.($this->error ?? 'neznámá chyba');
        }

        $detail = is_string($this->json['error'] ?? null) ? $this->json['error'] : trim(substr($this->body, 0, 200));

        return 'HTTP '.$this->status.($detail !== '' ? ': '.$detail : '');
    }
}
