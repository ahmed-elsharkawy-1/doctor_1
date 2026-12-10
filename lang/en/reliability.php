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
        'disabled' => 'Confirmation calls are not on for this clinic.',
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
        'loaded' => 'Call list loaded',
        'windows_title' => 'Times the doctor may be left waiting',
        'windows_lead' => 'Bookings in a row, all on the high-risk list: if they do not come, the doctor waits with nobody to see. These matter most for calls and the waiting list.',
        'windows_count' => '{1} one booking|{2} two bookings in a row|[3,*] :count bookings in a row',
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
        'shared_phone_risky' => 'A new name on a number whose other patient is banned or not committed — call and confirm who is coming',
        'shared_slot' => 'Shares the slot with another patient — if this one says no, the slot is the other’s alone',
        'possible_match' => 'May be the same patient as a file on another number — check the patient page',
    ],

    'match' => [
        'title' => 'Possibly the same patient',
        'hint' => 'The same full name on another number. If it is one person, reliability, points and bans count across both files.',
        'hint_device' => 'Booked from the same browser on another number, and one of the two files is banned or not committed. If it is the same person, class, points and ban count both files.',
        'hint_both' => 'The same full name and the same browser on another number. If it is the same person, class, points and ban count both files.',
        'same' => 'Same patient',
        'not_same' => 'Not the same',
        'linked_ok' => 'Files linked: reliability, points and bans now count across both',
        'separated_ok' => 'Done, these two files will not come up again',
        'linked_title' => 'Files linked to the same patient',
        'linked_hint' => 'Each file keeps its number, code and visits; reliability, points and bans count across all of them.',
        'unlink' => 'Unlink',
        'unlink_confirm' => 'Unlink? Each file will count on its own again.',
        'pill' => 'Duplicate file?',
    ],
];
