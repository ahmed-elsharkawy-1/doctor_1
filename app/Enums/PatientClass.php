<?php

namespace App\Enums;

/**
 * How reliable a patient has been, from her last counted bookings. Worked out
 * on read by App\Services\V1\Reliability\PatientClassifier, never stored.
 *
 * A ban is a separate flag beside it: "Very committed · banned" is a case to
 * lift quickly, "Not committed · banned" is the rule working.
 */
enum PatientClass: string
{
    /** 3+ attended and 90% or more. No confirmation call needed. */
    case VERY_COMMITTED = 'very_committed';

    /** 70% or more (or 90%+ with fewer than 3 visits). Standard rules. */
    case COMMITTED = 'committed';

    /** Under 70%. The secretary calls to confirm. */
    case NOT_COMMITTED = 'not_committed';

    /** Nothing on record yet. */
    case NEW = 'new';

    public function label(): string
    {
        return __('reliability.class.'.$this->value);
    }

    /** The pill's tint in the clinic app. */
    public function pill(): string
    {
        return match ($this) {
            self::NOT_COMMITTED => 'pill-off',
            self::NEW => 'pill-warn',
            default => '',
        };
    }
}
