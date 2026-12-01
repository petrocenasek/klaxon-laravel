<?php

namespace Klaxon\Laravel\Capture;

use Klaxon\Laravel\Support\Normalizer;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Support\Text;

/**
 * Stopa před chybou (protokol 2.4) – odlehčená obdoba breadcrumbs ze Sentry. Kruhová paměť posledních
 * záznamů; maže se na začátku každého požadavku a jobu.
 */
final class Breadcrumbs
{
    /** @var list<array<string, mixed>> */
    private array $items = [];

    public function __construct(
        private readonly Scrubber $scrubber,
        private readonly int $max = 30,
    ) {}

    /** @param  array<mixed>  $data */
    public function add(string $category, string $level, string $message, array $data = []): void
    {
        if ($this->max <= 0) {
            return;
        }

        $this->items[] = [
            'timestamp' => Text::isoTime(),
            'category' => $category,
            'level' => $level,
            'message' => Text::limit($message, 1024),
            'data' => $this->scrubber->scrub((array) (new Normalizer(256, 2, 10))->normalize($data)),
        ];

        if (count($this->items) > $this->max) {
            array_shift($this->items);
        }
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->items;
    }

    public function clear(): void
    {
        $this->items = [];
    }
}
