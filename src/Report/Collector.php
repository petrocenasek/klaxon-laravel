<?php

namespace Klaxon\Laravel\Report;

/**
 * One part of the status report (spec ZADANI-STAV 3.4). Every collector fails on its own: an exception means its
 * field is missing (or its check is "unknown") and the rest of the report still goes out. Returning null = the value
 * could not be determined on this platform, the field is left out.
 */
interface Collector
{
    public function collect(Backends $backends): mixed;
}
