<?php

namespace App\Services\V1\Reliability;

use App\Models\Booking;

/** One booking on the call list. See CallList. */
final class CallListRow
{
    /**
     * @param  string|null  $action  key under reliability.action, null when nothing is needed
     * @param  list<string>  $notes  keys under reliability.note
     */
    public function __construct(
        public readonly Booking $booking,
        public readonly Reliability $reliability,
        public readonly string $section,
        public readonly ?string $action,
        public readonly array $notes,
    ) {}
}
