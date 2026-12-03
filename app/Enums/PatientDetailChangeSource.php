<?php

namespace App\Enums;

/** Where a patient's name or phone was changed. */
enum PatientDetailChangeSource: string
{
    /** The edit form on the patient's page, or PUT /patients/{patient}. */
    case PATIENT_PAGE = 'patient_page';

    /** The secretary confirmed a corrected name while booking. */
    case BOOKING = 'booking';

    public function label(): string
    {
        return __('patient.changes.source.'.$this->value);
    }
}
