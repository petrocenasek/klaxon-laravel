<?php

namespace Klaxon\Laravel\Report;

use RuntimeException;

/**
 * A database or Redis connection a check needs was not used: it is unreachable (the probe failed) or there was no
 * time left to find out. Carries no driver message - those may contain hosts or credentials.
 */
final class BackendUnavailable extends RuntimeException
{
    public function __construct(
        /** true = the probe could not connect; false = not determined (no time, no configuration). */
        public readonly bool $unreachable,
    ) {
        parent::__construct($unreachable ? 'The backend is unreachable.' : 'The backend was not checked.');
    }
}
