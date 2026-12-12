<?php

return [
    // The admin panel's «Clinic days» page, and the clinic-day change log.
    'title' => 'Clinic days',
    'short' => 'Days',
    'branch' => 'Branch',
    'date' => 'Day',

    'state' => [
        'heading' => 'This day',
        'clinic' => 'Clinic',
        'works' => 'Working',
        'holiday' => 'Holiday',
        'holiday_all' => 'Holiday at every branch',
        'off' => 'Not a working day',
        'extra' => 'Extra working day',
        'hours' => 'Hours',
        'online' => 'Website booking',
        'online_open' => 'Open',
        'online_closed' => 'Closed',
        'bookings' => 'Bookings on this day',
        'past' => 'This day is over and cannot be changed.',
    ],

    'actions' => [
        'close' => 'Close the clinic on this day',
        'close_confirm' => 'The clinic will be closed on :date, and nobody can book it.',
        'close_bookings' => 'This day has :count booking(s). They stay as they are; use bulk cancellation to cancel them.',
        'open' => 'Open the clinic on this day',
        'open_confirm' => 'The clinic will work on :date with its usual hours.',
        'open_one_branch' => 'This holiday is for every branch. It will be lifted for «:branch» only; the other branches stay closed.',
        'open_hours' => 'This is not a usual working day. Set its hours:',
        'periods' => 'Hours',
        'add_period' => 'Add a period',
        'start_time' => 'From',
        'end_time' => 'To',
        'note' => 'Note (optional)',
        'close_online' => 'Close website booking',
        'close_online_confirm' => 'Patients will not be able to book :date on the website. The clinic can still book it, and existing bookings stay.',
        'open_online' => 'Open website booking',
        'done' => 'Saved',
    ],

    'log' => [
        'heading' => 'Change log',
        'empty' => 'No changes yet',
        'date' => 'Day',
        'action' => 'Change',
        'details' => 'Details',
        'by' => 'By',
        'branch' => 'Branch',
        'all_branches' => 'Every branch',
        'source' => 'From',
        'at' => 'Changed at',
        'bookings_count' => ':count booking(s)',
    ],

    'action' => [
        'holiday_added' => 'Clinic closed (holiday)',
        'holiday_removed' => 'Holiday removed',
        'extra_day_added' => 'Extra working day',
        'extra_day_removed' => 'Extra day removed',
        'online_closed' => 'Website booking closed',
        'online_opened' => 'Website booking opened',
    ],

    'source' => [
        'admin' => 'Admin panel',
        'clinic_web' => 'Clinic (website)',
        'clinic_app' => 'Clinic (app)',
        'system' => 'System',
    ],

    'errors' => [
        'past_day' => 'This day is over',
        'no_branch' => 'The clinic has no branch',
        'already_closed' => 'The clinic is already closed on this day',
        'already_open' => 'The clinic already works on this day',
        'online_already_closed' => 'Website booking is already closed on this day',
        'online_already_open' => 'Website booking is already open on this day',
        'hours_required' => 'Add at least one period',
        'period_invalid' => 'The end must be after the start, without running past midnight',
        'overnight_clash' => 'The night before runs until :time, so no period can start before it',
    ],
];
