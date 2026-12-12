<?php

namespace App\Enums;

/** A change to whether a clinic works on a date, or takes website bookings on it. */
enum ClinicDayAction: string
{
    /** The date became a holiday: the clinic is closed. */
    case HOLIDAY_ADDED = 'holiday_added';

    /** A holiday was removed: the date is back to its weekly hours. */
    case HOLIDAY_REMOVED = 'holiday_removed';

    /** A normally-off date was opened with its own hours. */
    case EXTRA_DAY_ADDED = 'extra_day_added';

    /** An extra day was removed: the date is off again. */
    case EXTRA_DAY_REMOVED = 'extra_day_removed';

    /** Patients can no longer book the date on the website. */
    case ONLINE_CLOSED = 'online_closed';

    /** Patients can book the date on the website again. */
    case ONLINE_OPENED = 'online_opened';

    public function label(): string
    {
        return __('clinic_days.action.'.$this->value);
    }

    /** Filament badge colour: red for closing, green for opening. */
    public function color(): string
    {
        return match ($this) {
            self::HOLIDAY_ADDED, self::EXTRA_DAY_REMOVED, self::ONLINE_CLOSED => 'danger',
            self::HOLIDAY_REMOVED, self::EXTRA_DAY_ADDED, self::ONLINE_OPENED => 'success',
        };
    }
}
