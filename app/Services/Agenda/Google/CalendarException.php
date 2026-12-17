<?php

namespace App\Services\Agenda\Google;

/** A calendar call that didn't work. $ambiguous: the write may have happened anyway (look it up before retrying). */
class CalendarException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $ambiguous = false)
    {
        parent::__construct("calendar: {$reason}");
    }
}
