<?php

return [
    'inactive' => 'inactive',
    'all_clinics' => 'All clinics',

    'login' => [
        'heading' => "Doctor's dashboard",
        'subheading' => 'Sign in with the same email and password as the app',
        'owners_only' => "This dashboard is for the clinic's owner. Use the clinic app instead.",
    ],

    'filter' => [
        'period' => 'Period',
        'clinic' => 'Clinic',
        'branch' => 'Branch',
        'all_branches' => 'All branches',
    ],

    'period' => [
        'today' => 'Today',
        'this_week' => 'This week',
        'this_month' => 'This month',
        'last_30_days' => 'Last 30 days',
        'last_90_days' => 'Last 90 days',
    ],

    'bookings' => [
        'heading' => 'Bookings and visits',
        'total' => 'Bookings',
        'upcoming' => '{0} None coming up|{1} One coming up|[2,*] :count coming up',
        'done' => 'Visits done',
        'no_show_rate' => 'No-show rate',
        'no_show' => '{0} Nobody missed a visit|{1} One did not come|[2,*] :count did not come',
        'cancelled' => 'Cancelled',
        'today' => "Today's bookings",
        'today_hint' => 'Without cancelled',
    ],

    'chart' => [
        'heading' => 'Visits day by day',
        'done' => 'Done',
        'no_show' => 'No-show',
        'cancelled' => 'Cancelled',
    ],

    'revenue' => [
        'heading' => 'Revenue',
        'total' => 'Expected revenue',
        'change' => [
            'up' => 'Up :percent on the period before (:before)',
            'down' => 'Down :percent on the period before (:before)',
            'flat' => 'Same as the period before (:before)',
        ],
        'new_left_out' => 'clinics with no earlier revenue left out',
        'no_comparison' => 'No revenue in the period before to compare with',
        'per_visit' => 'Average per visit',
        'visits' => '{0} No visits done|{1} From one visit|[2,*] From :count visits',
    ],

    'patients' => [
        'heading' => 'Patients',
        'new' => 'New patients',
        'total' => 'All your patients: :count',
        'return_rate' => 'Return rate',
        'returned' => ':count came back; :maturing too recent to tell',
        'none_new' => 'No new patients in this period',
        'too_soon' => 'Too soon to tell: :count new patients seen too recently',
    ],

    'operations' => [
        'heading' => 'Day to day',
        'waiting' => 'On the waiting list',
        'waiting_hint' => 'Today and the days ahead',
        'emergency_cancelled' => 'Emergency cancellations',
        'delay_notices' => 'Delay messages sent',
        'whatsapp_sent' => 'WhatsApp messages sent',
        'whatsapp_failed' => '{1} One failed|[2,*] :count failed',
        'whatsapp_none_failed' => 'None failed',
        'satisfied' => 'Patient satisfaction',
        'reviews' => '{1} From one review|[2,*] From :count reviews',
        'no_reviews' => 'No reviews in this period',
    ],

    'compare' => [
        'branch_heading' => 'Branches side by side',
        'clinic_heading' => 'Clinics side by side',
        'branch' => 'Branch',
        'clinic' => 'Clinic',
    ],
];
