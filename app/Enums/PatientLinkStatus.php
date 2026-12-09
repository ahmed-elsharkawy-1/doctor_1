<?php

namespace App\Enums;

/** What the clinic decided about two files with the same name. */
enum PatientLinkStatus: string
{
    /** One person: the reliability rules read both files. */
    case LINKED = 'linked';

    /** Two people: never raised again. */
    case DISMISSED = 'dismissed';
}
