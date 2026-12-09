<?php

// Booking reliability: patient classes and the secretary's call list.
return [
    'class' => [
        'very_committed' => 'Very committed',
        'committed' => 'Committed',
        'not_committed' => 'Not committed',
        'new' => 'New',
    ],

    'summary' => [
        'nothing' => 'No history yet',
        'attended' => 'Attended :count of :of',
        'no_shows' => 'No-shows :count',
        'late_cancels' => 'Late cancels :count',
        'early_cancels' => 'Early cancels :count',
        'late_by' => 'Arrives :minutes min late on average',
    ],

    'calls' => [
        'nav' => 'Confirmation calls',
        'title' => 'Confirmation calls',
        'lead' => 'Bookings on :date, most likely not to come first. Each row says what to do.',
        'today' => 'Today',
        'tomorrow' => 'Tomorrow',
        'after' => 'Day after',
        'empty' => 'No bookings on this day.',
        'none_in_section' => 'Nobody.',
        'call' => 'Call',
        'section' => [
            'high' => 'Not committed — call in the morning',
            'watch' => 'Committed, missed before — follow up',
            'new' => 'New — confirmation call',
            'committed' => 'Committed',
        ],
        'tally' => [
            'total' => 'Bookings',
            'high' => 'Not committed',
            'watch' => 'Follow up',
            'new' => 'New',
            'committed' => 'Committed',
        ],
    ],

    'action' => [
        'call' => 'Confirmation call',
        'call_warn_no_show' => 'Call + warn that not coming without telling us can stop online booking',
        'call_warn_late_cancel' => 'Call + warn that cancelling shortly before can stop online booking',
        'confirm_call' => 'Confirmation call',
        'remind_on_time' => 'Remind to come on time',
    ],

    'note' => [
        'check_visit_type' => 'Booked a follow-up with no visit before — check it is not a first visit',
        'message_failed' => 'The reminder message failed',
        'blocked' => 'Blocked from online booking',
    ],
];
