<?php

return [
    'not_chosen' => 'Choose who on this number is booking first.',
    'phone_full' => 'This number already has :count people on it, the most allowed. Please call the clinic.',
    'search_done' => 'Search complete',
    'history_loaded' => 'Patient file loaded',
    'lookup_done' => 'Patient lookup complete',
    'invalid_phone' => 'That phone number is not valid',
    'not_found' => 'That patient does not exist',

    // Phone verification on the public self-booking page.
    // At least three parts — App\Rules\FullName.
    'full_name' => 'Enter the full name in three parts, e.g. Ahmed Mohamed Ali.',

    'otp' => [
        'sent' => 'We sent a confirmation code to your number',
        'verified' => 'Phone number confirmed',
        'invalid' => 'That code is not right — try again',
        'expired' => 'That code has expired — ask for a new one',
        'too_many_attempts' => 'Too many tries — ask for a new code',
        'cooldown' => 'Wait :seconds seconds before asking for another code',
        'rate_limited' => 'Too many requests — try again in a little while',
        'still_valid' => 'The code we sent you still works — enter it below',
        'send_failed' => 'We could not send the code just now — try again in a minute',
        'not_verified' => 'Confirm the phone number first',
        'sent_on' => [
            'whatsapp' => 'Your activation code was sent on WhatsApp',
            'sms' => 'Your activation code was sent by SMS',
        ],
        'fell_back_to' => [
            'sms' => 'We could not send it on WhatsApp, so we sent the code by SMS',
            'whatsapp' => 'We could not send it by SMS, so we sent the code on WhatsApp',
        ],
        'switch_to' => [
            'sms' => 'Didn\'t get the code? Send it by SMS',
            'whatsapp' => 'Didn\'t get the code? Send it on WhatsApp',
        ],
    ],

    // Whether the patient may book on the public booking page.
    'online_booking' => [
        'title' => 'Online booking',
        'allowed' => 'Allowed',
        'blocked' => 'Blocked from online booking',
        'blocked_since' => 'Blocked since :date',
        'counted' => 'Points in the last :days days: :count of :threshold',
        'paused_until' => 'Online booking paused until :date',
        'rule_off' => 'Automatic blocking is off for this clinic',
        'allow' => 'Allow online booking',
        'block' => 'Block online booking',
        'block_confirm' => 'Block this patient from booking online? The clinic can still book for them by phone.',
        'allowed_ok' => 'The patient may book online again',
        'blocked_ok' => 'The patient is blocked from online booking',
        'last_no_show' => 'Last no-show',
        'online_bookings' => 'Online bookings',
        'clinic_bookings' => 'Clinic bookings',
        'reason' => [
            'no_shows' => 'Repeated no-shows',
            'points' => 'Repeated no-shows or late cancels',
            'manual' => "The clinic's decision",
        ],
    ],

    'whatsapp' => [
        'title' => 'WhatsApp messages',
        'on' => 'Receives messages',
        'off' => 'Messages stopped',
        'never' => 'Has not agreed to messages',
        'stopped_since' => 'Stopped since :date · :by',
        'stop' => 'Stop WhatsApp messages',
        'resume' => 'Turn WhatsApp messages on',
        'stop_confirm' => 'Stop all WhatsApp messages to this patient? No confirmations or reminders until you turn them back on.',
        'resume_confirm' => 'Turn WhatsApp messages on for this patient? Make sure they asked for it.',
        'stopped_ok' => 'WhatsApp messages stopped for the patient',
        'resumed_ok' => 'WhatsApp messages turned on for the patient',
        'source' => [
            'clinic' => 'by the clinic',
            'patient' => 'by the patient, on WhatsApp',
        ],
        'stopped_reply' => 'WhatsApp messages to your number are stopped ✅ You will not get confirmations or reminders any more. To turn them back on, contact the clinic.',
    ],

    // Correcting a patient's name and phone from their page.
    'edit' => [
        'open' => 'Edit name or phone',
        'name' => 'Name',
        'phone' => 'Mobile number',
        'save' => 'Save',
        'cancel' => 'Cancel',
        'saved' => 'Patient details saved',
        'phone_taken' => 'This number already belongs to :name (:code)',
        'phone_taken_unknown' => 'This number already belongs to another patient',
        'name_required' => 'Enter the patient\'s name',
        'phone_required' => 'Enter the mobile number',
    ],

    // The history of name and phone changes, on the patient's page.
    'changes' => [
        'title' => 'Name and phone changes',
        'name' => 'Name',
        'phone' => 'Phone',
        'by' => 'by :name',
        'source' => [
            'patient_page' => 'From the patient page',
            'booking' => 'While booking',
        ],
    ],
];
