<?php

return [
    'arrived' => 'Patient checked in',
    'called_in' => 'Patient called in',
    'completed' => 'Visit completed',
    'slot_held' => 'Slot held',
    'slot_released' => 'Slot released',
    'cancelled_ok' => 'Booking cancelled',
    'status_updated' => 'Booking status updated',
    'not_cancellable' => 'A booking with status ":status" cannot be cancelled',
    'not_today' => 'This booking is for :date. Its status can only change on that day; move it to today first.',
    'too_old' => 'This booking was on :date, more than :days days ago. Its status can no longer change.',
    'invalid_transition' => 'A booking cannot move from ":from" straight to ":to"',
    'postpone_candidates_loaded' => 'Affected patients loaded',
    'postponed' => ':count bookings postponed',
    'nothing_to_postpone' => 'There are no bookings to postpone on that day',
    'rebooking_list_loaded' => 'Rebooking list loaded',
    'marked_contacted' => 'Marked as contacted',
    'attendance_confirmed' => 'Attendance confirmed',
    'not_confirmable' => 'A booking with status ":status" cannot be confirmed',
    'not_awaiting_rebooking' => 'That booking is not on the rebooking list',
    'days_loaded' => 'Available days loaded',
    'calendar_loaded' => 'Booking calendar loaded',
    'home_loaded' => 'Home loaded',
    'queue_search_done' => 'Queue searched',
    'slots_loaded' => 'Time slots loaded',
    'created' => 'Booking saved',
    'updated' => 'Booking updated',
    'loaded' => 'Booking loaded',

    'not_found' => 'That booking does not exist',
    'not_editable' => 'A booking with status ":status" cannot be edited',
    'slot_unavailable' => 'That time is already booked',
    'slot_outside_hours' => 'That time is outside the clinic hours for this visit type',
    'clinic_closed' => 'The clinic is closed that day',
    'visit_type_inactive' => 'That visit type is hidden, please pick another',
    'no_doctor' => 'This clinic does not have a doctor yet',

    'closed_reason' => [
        'weekly_closed' => 'The clinic is closed that day',
        'holiday' => 'That day is a holiday',
        'outside_window' => 'That day is outside the booking window',
        'branch_weekly_closed' => 'This branch is closed that day',
        'branch_inactive' => 'This branch is not taking new bookings',
    ],
    'status' => [
        'booked' => 'Booked',
        'arrived' => 'Waiting',
        'with_doctor' => 'With doctor',
        'done' => 'Done',
        'cancelled' => 'Cancelled',
        'no_show' => 'No show',
    ],

    // Who ended the booking (App\Enums\ClosedBy).
    'closed_by' => [
        'clinic' => 'Clinic',
        'whatsapp' => 'Patient (WhatsApp)',
        'daily_job' => 'Automatic close',
    ],

    'cancel_reason' => [
        'patient_cancelled' => 'Cancelled by patient',
        'emergency' => 'Emergency',
        'incomplete' => 'Incomplete',
        'clinic' => 'Cancelled by the clinic',
    ],

    // The patient's answer to a WhatsApp reminder. Does not itself change status.
    'patient_response' => [
        'confirmed' => 'Confirmed by patient',
        'cancelled' => 'Cancelled by patient',
        'confirmed_by_clinic' => 'Confirmed by phone',
    ],

    // Where the answer came from.
    'patient_response_source' => [
        'whatsapp' => 'WhatsApp',
        'clinic' => 'Clinic',
    ],

    'kind' => [
        'normal' => 'Normal',
        'emergency' => 'Emergency',
    ],

    // Which door the booking came through.
    'source' => [
        'clinic' => 'Booked by clinic',
        'patient_web' => 'Self-booked',
    ],

    // What brought the patient to the booking page, where we can tell.
    'referral' => [
        'qr' => 'From the QR code',
    ],

    'patient_location' => [
        'inside_clinic' => 'Patient inside clinic',
        'on_way' => 'Patient on the way',
    ],

    /*
    | The patient-facing tracking page.
    */
    'tracking' => [
        'patient_name' => 'Client',
        'time' => 'Time',
        'date' => 'Date',
        'booking_type' => 'Booking type',
        'title' => 'Your booking at :clinic',
        'queue_title' => 'Your place in the queue',
        'waiting_count' => 'Ahead of you',
        'total' => 'Ahead of you',
        'normal' => 'Normal cases',
        'emergency' => 'Emergency',
        'emergency_notice' => 'Emergency cases always take priority, so the number ahead of you may rise while you wait',
        'your_status' => 'Your status',
        'expected_at' => 'Be at the clinic by',
        'booked_at' => 'Your appointment',
        'arrive_title' => 'Arrive by',
        'arrive_now_title' => 'Come now, your appointment is at',
        'arrive_by_note' => 'That is :lead before your appointment (:time), so you do not miss your turn.',
        'arrive_late_title' => 'Your appointment was at',
        'arrive_late_note' => 'Please come right away so you do not miss your turn.',
        'delay_title' => 'The clinic is running behind schedule',
        'delay_previous' => 'Your original appointment',
        'delay_expected' => 'Expected to go in',
        'delay_note' => 'Please be at the clinic before your expected time so you do not miss your turn.',
        'location' => 'Location',
        'whatsapp' => 'WhatsApp',
        'whatsapp_greeting' => 'Hello, about my booking at :clinic — client code #:code',
        'call_clinic' => 'Call the clinic',
        'book_again' => 'Book a new appointment',
        'patient_code' => 'Client code',
        'appointment' => 'Appointment',
        'your_turn' => "It's your turn",
        'up_next' => "You're next",
        'up_next_note' => 'The doctor is with a patient now; you go in right after.',
        'first_in_line' => "You're first",
        'first_in_line_note' => 'Your appointment is at :time. Please arrive :lead beforehand.',
        'first_in_line_note_no_time' => 'Nobody is ahead of you in the queue right now.',
        'your_turn_note' => 'Please go through to the consulting room',
        'done' => 'Visit complete',
        'done_note' => 'Thank you for your visit',
        'cancelled' => 'Booking cancelled',
        'cancelled_note' => 'Please contact the clinic to book a new appointment',
        'no_show' => 'Marked as not attended',
        'no_show_note' => 'Please contact the clinic to book a new appointment',
        'candidates_loaded' => 'Patients loaded',
        'nobody_to_move' => 'Nobody to move at the branches and day chosen',
        'minutes_invalid' => 'That delay is not one of the allowed ones',
        'not_today' => 'Your appointment is coming up',
        'not_today_note' => 'The waiting count appears on the day of your booking',
        'am' => 'AM',
        'pm' => 'PM',
    ],

    /*
    | The public self-booking page, where the patient books for themselves.
    */
    'self_booking' => [
        // Shown before the booking is written. The server picks the version:
        // reminder_ahead while the WhatsApp reminder is still to come,
        // confirms_now when it will not. Wording only: the booking is the same.
        'confirm_popup' => [
            'reminder_ahead' => [
                'title' => 'Missing your visit closes online booking',
                'body' => "You'll get a WhatsApp on the day of your appointment to confirm or cancel. If you can't come, cancel from there. If you confirm and then cancel or don't come, booking from the app stops for good and you'll need to visit the clinic to book.",
                'confirm' => "I'll be there, confirm",
            ],
            'confirms_now' => [
                'title' => 'Missing your visit stops online booking',
                'body' => "If you don't come, or cancel late after confirming, future bookings will be at the clinic only.",
                'confirm' => 'Confirm booking',
            ],
            'note' => 'The time is approximate and may run late depending on the patients before you.',
            'back' => 'Back',
        ],

        // How the code arrives — follows the bound driver, not fixed copy.
        'channel_sms' => 'SMS',
        'channel_whatsapp' => 'WhatsApp',
        'title' => 'Book with :doctor',
        'disabled' => 'Online booking is not available for this clinic right now.',
        'already_booked' => 'You already have an appointment with this clinic.',
        'outside_window' => 'Appointments can only be booked within :days days.',
        'back' => 'Back',

        'step_of' => 'Step :step of :total',
        'previous' => 'Back',
        'today' => 'Today',
        'holiday' => 'Closed',
        // Display-only grouping of a day's slots.
        'group_label' => 'Period :ordinal',
        'group_ordinal' => [
            1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four',
            5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight',
        ],
        'group_level' => [
            'many' => 'Available',
            'some' => 'Filling up',
            'few' => 'Almost full',
            'none' => 'Full',
        ],
        'group_free' => ':count free',
        'available' => 'Available',
        'full' => 'Fully booked',
        'contact_clinic' => 'Message on WhatsApp',
        'call_clinic' => 'Call the clinic',

        'steps' => [
            'details' => 'Details',
            'appointment' => 'Appointment',
            'confirmation' => 'Confirmation',
        ],

        'soonest' => 'Soonest available:',
        'peek_lead' => 'This page is a preview only. Choose "Book an appointment" to enter your details, confirm your number, and pick a time.',
        'peek_lead_plain' => 'This page is a preview only. Choose "Book an appointment" to enter your details and pick a time.',
        'available_title' => 'Earliest appointments',
        'days_count' => ':count days',
        'earliest' => 'from :time',
        'no_slots' => 'No appointments available',
        'closed_short' => 'Closed',
        'closed' => 'Clinic closed',
        // A day the clinic closed to website bookings; it still books it by phone.
        'online_closed_short' => 'Unavailable',
        // A working day past the website's booking window: shown, saying when it opens.
        'opens_on' => 'Booking opens :date',
        'opens_tomorrow' => 'Booking opens tomorrow',
        'opens_short' => 'Soon',
        'online_closed_overview' => 'Book with the clinic',
        'online_closed' => 'Booking on the website is not available on this day. Contact the clinic to book.',
        'online_closed_day' => 'Booking on the website is not available on this day — pick another day',
        'verify_notice' => 'We will send a confirmation code by :channel before you choose a time, to check the number is right.',
        'start' => 'Book an appointment',
        'nothing_bookable' => 'No visit types are open for online booking right now.',

        'details_title' => 'Client details',
        'details_lead' => 'Booking for someone else? Enter their name and number — the details go straight to them.',
        'name_label' => 'Client name',
        'name_placeholder' => 'e.g. Sara Ahmed Mohamed',
        'phone_label' => 'Phone number',
        'phone_placeholder' => '01xxxxxxxxx',
        'phone_hint' => 'Your confirmation code arrives on this number by :channel, and your tracking link on WhatsApp.',
        'family_title' => 'Booking for a family member?',
        'family_lead' => 'Enter their number, so their visit history stays in their name.',
        'no_verify_notice' => 'Enter your details, then pick the time that suits you.',
        'phone_hint_plain' => 'Your queue tracking link is sent to this number.',
        'otp_via_label' => 'Send the code by',
        'phone_hint_no_whatsapp' => 'Your confirmation code arrives on this number by :channel.',
        'phone_hint_plain_no_whatsapp' => 'The number the booking will be saved under.',
        'continue' => 'Continue',
        'send_code' => 'Send confirmation code',

        'code_title' => 'Confirm the phone number',
        'code_lead' => 'We sent a :length-digit code to your number by :channel.',
        'code_label' => 'Confirmation code',
        'no_code' => "Didn't get the code?",
        'resend' => 'Send a new code',
        'resend_after' => 'A new code can be requested :seconds seconds after the last one.',
        'code_security' => 'The code makes sure nobody books with a number that is not theirs. It is valid for :minutes minutes.',
        'verify' => 'Confirm number',

        'appointment_title' => 'Booking details',
        'appointment_lead' => 'Pick the visit type, the day and a time that suits you.',
        'visit_type' => 'Visit type',
        'day' => 'Day',
        'slot' => 'Time',
        'taken_note' => 'Struck through means taken',
        'slot_next_day' => 'After midnight',
        'no_slots_day' => 'No appointments available on this day.',
        'hold_note' => 'Best to confirm within :minutes so this time stays yours.',
        'confirm' => 'Confirm booking',
        'expected_duration' => 'Expected duration',
        'price' => 'Fee',
        'minutes' => ':count min',
        'minutes_count' => '{1} one minute|[2,*] :count minutes',
        // Several patients on one number: who this booking is for.
        'who_title' => 'Who is the visit for?',
        'who_lead' => 'The name you typed is not on this number. Pick who the visit is for, or book for someone new.',
        'who_on_file' => 'Has a file at the clinic',
        'who_new' => 'Someone else: :name',
        'who_new_hint' => 'A new file on the same number',
        'who_full' => 'This number has reached its limit of names. If the visit is for someone else, call the clinic.',
        'who_change_number' => 'Another number',

        'upcoming_title' => 'You already have an appointment',
        // A patient blocked from booking here — too many no-shows, or the
        // clinic's own decision.
        'blocked_title' => 'Online booking is not available for this number',
        'blocked_lead' => 'Sorry, online booking has been stopped for this number because of repeated missed appointments. Please contact the clinic directly to book.',
        'blocked_lead_points' => 'Sorry, online booking has been stopped for this number because of repeated missed appointments or cancelling shortly before them. Please contact the clinic directly to book.',
        'blocked_lead_manual' => 'Sorry, online booking is not available for this number right now. Please contact the clinic directly to book.',
        'upcoming_lead' => ':patient already has an appointment with :doctor. You can follow the queue here.',
        'upcoming_change' => 'To change it, contact the clinic.',
        'track' => 'Follow the queue',

        'done_title' => 'Your booking is confirmed',
        'done_lead' => "You are on the clinic's list for that day. Updates on your place in the queue arrive on WhatsApp.",
        'done_lead_no_whatsapp' => "You are on the clinic's list for that day. Follow your place in the queue from the tracking link.",
        'done_sent' => 'We sent the details on WhatsApp to :patient.',
        'done_patient' => 'Client',
        'done_code' => 'Client code',
        'branch_pick' => 'Choose the branch',
        'branch_map' => ':branch on the map',
        'done_branch' => 'Branch',
        'done_location' => 'Location',
        'done_track_title' => 'Follow your place in the queue',
        'done_track_lead' => 'The tracking page shows how many people are ahead of you and when to arrive — no waiting at the clinic.',
        'done_change' => 'To change or cancel, contact the clinic on WhatsApp.',
        'done_back' => "Back to the doctor's page",
    ],

    // Delaying the rest of today's patients.
    'bulk_cancel' => [
        'days_invalid' => 'Choose one or more days from today on, :days at most',
        'days_past' => 'A day that has passed cannot be cancelled: start from today',
        'cancelled' => '{1} One booking cancelled|[2,*] :count bookings cancelled',
        'loaded' => 'Bookings loaded',
        'nothing_to_cancel' => 'None of the bookings chosen can still be cancelled',
        'unlisted' => '{1} One booking made since you looked was left as it is|[2,*] :count bookings made since you looked were left as they are',
    ],

    'delay' => [
        'hours' => '{1} an hour|[2,*] :count hours',
        'minutes' => '{1} a minute|[2,*] :count minutes',
        'half_hour' => 'half an hour',
        'hours_and_half' => ':hours and a half',
        'hours_and_minutes' => ':hours and :minutes',
        'delayed' => '{1} One appointment delayed|[2,*] :count appointments delayed',
        'options_loaded' => 'Delay options loaded',
        'not_delayable' => 'This booking cannot start a delay — the patient has been seen or is no longer waiting. Pick the first patient still waiting.',
        'not_today' => "Only today's bookings can be delayed.",
        'past_end_of_day' => 'This delay would put some appointments after :time, the end of the clinic day. Choose a shorter delay.',
    ],

    // Closing a day to website bookings, from the bookings page.
    'online_closed' => [
        'title' => 'Website booking for this day',
        'open' => 'Open',
        'closed' => 'Closed — clinic bookings only',
        'close' => 'Close website booking',
        'reopen' => 'Open website booking',
        'close_confirm' => 'Close this day to website bookings? Existing bookings stay, and you can still book it here.',
        'closed_ok' => 'Website booking closed for this day',
        'opened_ok' => 'Website booking open again for this day',
        'past_day' => 'This day is over',
    ],
];
