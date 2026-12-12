<?php

namespace App\Enums;

/** Where a change to a clinic's day was made. */
enum ClinicDayChangeSource: string
{
    /** The super admin's «أيام العيادة» page. */
    case ADMIN = 'admin';

    /** The clinic's own screens on the website: settings, the Queue switch. */
    case CLINIC_WEB = 'clinic_web';

    /** The clinic's mobile app, through the API. */
    case CLINIC_APP = 'clinic_app';

    /** A command or job, with nobody behind it. */
    case SYSTEM = 'system';

    /** Read from the request when the caller does not say. */
    public static function current(): self
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return self::SYSTEM;
        }

        return request()->is('api/*') ? self::CLINIC_APP : self::CLINIC_WEB;
    }

    public function label(): string
    {
        return __('clinic_days.source.'.$this->value);
    }
}
