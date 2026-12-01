<?php

namespace Klaxon\Laravel\Support;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Převede libovolnou hodnotu z kontextu logu na data, která jdou bezpečně a v omezené velikosti
 * zakódovat do JSON: hloubka max 5, max 50 položek v poli, řetězce max 1 KB (zadání 7.2).
 */
final class Normalizer
{
    public function __construct(
        private readonly int $maxString = 1024,
        private readonly int $maxDepth = 5,
        private readonly int $maxItems = 50,
    ) {}

    public function normalize(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) ? $value : (string) $value;
        }

        if (is_string($value)) {
            return Text::limit($value, $this->maxString);
        }

        if ($depth >= $this->maxDepth) {
            return is_object($value) ? '['.$this->className($value).']' : '[…]';
        }

        if (is_array($value)) {
            $result = [];
            $count = 0;
            foreach ($value as $key => $item) {
                if (++$count > $this->maxItems) {
                    $result['…'] = (count($value) - $this->maxItems).' dalších';
                    break;
                }

                $result[is_string($key) ? Text::limit($key, 128) : $key] = $this->normalize($item, $depth + 1);
            }

            return $result;
        }

        if (is_object($value)) {
            return $this->normalizeObject($value, $depth);
        }

        if (is_resource($value)) {
            return '[resource '.get_resource_type($value).']';
        }

        return '['.get_debug_type($value).']';
    }

    private function normalizeObject(object $value, int $depth): mixed
    {
        try {
            if ($value instanceof DateTimeInterface) {
                return $value->format(DateTimeInterface::ATOM);
            }

            if ($value instanceof BackedEnum) {
                return $value->value;
            }

            if ($value instanceof UnitEnum) {
                return $value->name;
            }

            if ($value instanceof Throwable) {
                return '['.get_class($value).': '.Text::limit($value->getMessage(), $this->maxString).']';
            }

            if ($value instanceof Arrayable) {
                return $this->normalize($value->toArray(), $depth + 1);
            }

            if ($value instanceof JsonSerializable) {
                return $this->normalize($value->jsonSerialize(), $depth + 1);
            }

            if ($value instanceof Stringable) {
                return Text::limit((string) $value, $this->maxString);
            }
        } catch (Throwable) {
            // Objekt, který se nedá převést, se zapíše jen názvem třídy.
        }

        return '['.$this->className($value).']';
    }

    private function className(object $value): string
    {
        return preg_replace('/@anonymous\x00.*$/s', '@anonymous', get_class($value)) ?? get_class($value);
    }
}
