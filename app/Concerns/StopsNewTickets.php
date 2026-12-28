<?php

namespace App\Concerns;

use App\Support\BusinessCalendar;

/**
 * For clients and systems that can stop taking new tickets from a given day, for
 * example when a maintenance contract ends. Existing tickets are not affected.
 */
trait StopsNewTickets
{
    /**
     * Whether the stop date has been reached. A later date is only scheduled.
     */
    public function hasStoppedNewTickets(): bool
    {
        $today = now()->setTimezone(app(BusinessCalendar::class)->timezone())->format('Y-m-d');

        return $this->tickets_stopped_from !== null && $this->tickets_stopped_from->format('Y-m-d') <= $today;
    }
}
