<?php

namespace App\Enums;

/**
 * Business-rule failures for the response envelope's `error.code` — SPEC §6.2.
 *
 * Mirrors {@see AuthErrorCode}'s UPPER_SNAKE convention. Codes are added per
 * failure as phases land; the Flutter app branches on these, never on
 * `message`. Never rename a case, only add.
 */
enum ApiErrorCode: string
{
    // Generic
    case RESOURCE_NOT_FOUND = 'RESOURCE_NOT_FOUND';

    // Slots & availability (Phase 2)
    case SLOT_UNAVAILABLE = 'SLOT_UNAVAILABLE';
    case SLOT_OUTSIDE_WINDOW = 'SLOT_OUTSIDE_WINDOW';
    case SLOT_OUTSIDE_WORKING_HOURS = 'SLOT_OUTSIDE_WORKING_HOURS';
    case CLINIC_CLOSED_THAT_DAY = 'CLINIC_CLOSED_THAT_DAY';

    // Visit types & settings (Phase 1)
    case VISIT_TYPE_NOT_FOUND = 'VISIT_TYPE_NOT_FOUND';
    case VISIT_TYPE_INACTIVE = 'VISIT_TYPE_INACTIVE';
    case VISIT_TYPE_LAST_ACTIVE = 'VISIT_TYPE_LAST_ACTIVE';
    case VISIT_TYPE_DUPLICATE_NAME = 'VISIT_TYPE_DUPLICATE_NAME';
    case SCHEDULE_PERIOD_INVALID = 'SCHEDULE_PERIOD_INVALID';
    case SCHEDULE_PERIOD_OVERLAP = 'SCHEDULE_PERIOD_OVERLAP';
    case SCHEDULE_DAY_NOT_FOUND = 'SCHEDULE_DAY_NOT_FOUND';
    case SCHEDULE_BRANCH_CONFLICT = 'SCHEDULE_BRANCH_CONFLICT';
    case HOLIDAY_ALREADY_EXISTS = 'HOLIDAY_ALREADY_EXISTS';
    case HOLIDAY_NOT_FOUND = 'HOLIDAY_NOT_FOUND';
    case HOLIDAY_HAS_BOOKINGS = 'HOLIDAY_HAS_BOOKINGS';
    // The admin's «أيام العيادة»: the date is already in the state asked for.
    case CLINIC_DAY_NO_CHANGE = 'CLINIC_DAY_NO_CHANGE';
    case HOLIDAY_RANGE_INVALID = 'HOLIDAY_RANGE_INVALID';
    case HOLIDAY_BRANCH_REQUIRED = 'HOLIDAY_BRANCH_REQUIRED';

    // Branches (multi-branch, ELA-16)
    case BRANCH_NOT_FOUND = 'BRANCH_NOT_FOUND';
    case BRANCH_DUPLICATE_NAME = 'BRANCH_DUPLICATE_NAME';
    case BRANCH_LAST_ACTIVE = 'BRANCH_LAST_ACTIVE';
    case BRANCH_ADDING_DISABLED = 'BRANCH_ADDING_DISABLED';
    case BRANCH_WAITING_LIST_HAS_PATIENTS = 'BRANCH_WAITING_LIST_HAS_PATIENTS';
    case BRANCH_WAITING_LIST_SINGLE = 'BRANCH_WAITING_LIST_SINGLE';

    // Queue displays (multi-branch, ELA-19)
    case DISPLAY_NOT_FOUND = 'DISPLAY_NOT_FOUND';
    case BULK_CANCEL_DAYS_INVALID = 'BULK_CANCEL_DAYS_INVALID';

    // Team (multi-branch, ELA-17)
    case TEAM_MEMBER_NOT_FOUND = 'TEAM_MEMBER_NOT_FOUND';
    case TEAM_MEMBER_IS_OWNER = 'TEAM_MEMBER_IS_OWNER';
    case TEAM_BRANCH_REQUIRED = 'TEAM_BRANCH_REQUIRED';

    // Bookings & queue (Phases 2-3)
    case BOOKING_NOT_FOUND = 'BOOKING_NOT_FOUND';
    case BOOKING_NOT_EDITABLE = 'BOOKING_NOT_EDITABLE';
    case INVALID_STATUS_TRANSITION = 'INVALID_STATUS_TRANSITION';
    case BOOKING_NOT_TODAY = 'BOOKING_NOT_TODAY';
    case BOOKING_TOO_OLD = 'BOOKING_TOO_OLD';
    case BOOKING_NOT_CANCELLABLE = 'BOOKING_NOT_CANCELLABLE';
    case NOTHING_TO_POSTPONE = 'NOTHING_TO_POSTPONE';
    case NOTHING_TO_CANCEL = 'NOTHING_TO_CANCEL';
    // Confirming attendance by hand on a booking that is no longer `booked`.
    case BOOKING_NOT_CONFIRMABLE = 'BOOKING_NOT_CONFIRMABLE';

    // Emergency delay. `details.reason` says why a booking cannot start one:
    // `not_today` or `not_waiting`.
    case BOOKING_NOT_DELAYABLE = 'BOOKING_NOT_DELAYABLE';
    case DELAY_PAST_END_OF_DAY = 'DELAY_PAST_END_OF_DAY';

    // Reports (Phase 6)
    case UNKNOWN_REPORT_PERIOD = 'UNKNOWN_REPORT_PERIOD';
    // This account may not open the reports page (no report access, or the
    // clinic has reports switched off).
    case REPORTS_NOT_AVAILABLE = 'REPORTS_NOT_AVAILABLE';

    // Patients (Phases 2-4)
    case PATIENT_NOT_FOUND = 'PATIENT_NOT_FOUND';
    case INVALID_PHONE_NUMBER = 'INVALID_PHONE_NUMBER';
    case DUPLICATE_PHONE = 'DUPLICATE_PHONE';
    /** The phone already holds as many patients as the clinic allows. */
    case PHONE_FULL = 'PHONE_FULL';
    /** The phone holds several patients and the booking did not say which. */
    case PATIENT_NOT_CHOSEN = 'PATIENT_NOT_CHOSEN';

    // A booking reliability feature the platform has not switched on for
    // this clinic, e.g. the calls list without the patient classes.
    case FEATURE_DISABLED = 'FEATURE_DISABLED';

    // Phone verification, for patient self-booking
    case OTP_RATE_LIMITED = 'OTP_RATE_LIMITED';
    case OTP_INVALID = 'OTP_INVALID';
    case OTP_EXPIRED = 'OTP_EXPIRED';
    case OTP_TOO_MANY_ATTEMPTS = 'OTP_TOO_MANY_ATTEMPTS';
    case OTP_SEND_FAILED = 'OTP_SEND_FAILED';

    // WhatsApp switched off for the clinic by a super admin.
    case WHATSAPP_DISABLED = 'WHATSAPP_DISABLED';

    // Patient self-booking. Reaching either of these from the page itself is
    // not possible — they are what a tampered request gets.
    case PHONE_NOT_VERIFIED = 'PHONE_NOT_VERIFIED';
    case SELF_BOOKING_DISABLED = 'SELF_BOOKING_DISABLED';
    // This patient may not book on the public page (too many no-shows, or
    // blocked by the clinic). The page shows its own screen before this.
    case ONLINE_BOOKING_BLOCKED = 'ONLINE_BOOKING_BLOCKED';

    // The waiting list for a full day. `WAITING_LIST_CLOSED` covers a day
    // that is closed, over, or outside the window; `WAITING_LIST_DAY_NOT_FULL`
    // is the public page refusing a list for a day with a free slot.
    // `WAITING_LIST_WRONG_DAY` is a booking from an entry that is not on the
    // day the patient is waiting for.
    case WAITING_LIST_DISABLED = 'WAITING_LIST_DISABLED';
    case WAITING_LIST_FULL = 'WAITING_LIST_FULL';
    case WAITING_LIST_CLOSED = 'WAITING_LIST_CLOSED';
    case WAITING_LIST_DAY_NOT_FULL = 'WAITING_LIST_DAY_NOT_FULL';
    case WAITING_LIST_ALREADY_BOOKED = 'WAITING_LIST_ALREADY_BOOKED';
    case WAITING_LIST_ENTRY_NOT_FOUND = 'WAITING_LIST_ENTRY_NOT_FOUND';
    case WAITING_LIST_WRONG_DAY = 'WAITING_LIST_WRONG_DAY';
    case WAITING_LIST_WRONG_BRANCH = 'WAITING_LIST_WRONG_BRANCH';
    // Left that day's list too many times to join it again.
    case WAITING_LIST_LEFT_TOO_OFTEN = 'WAITING_LIST_LEFT_TOO_OFTEN';
    // The secretary adding past the week ahead (clinic.waiting_list.clinic_add_days).
    case WAITING_LIST_OUTSIDE_ADD_WINDOW = 'WAITING_LIST_OUTSIDE_ADD_WINDOW';

    // A review whose rating needs an explanation, sent without one.
    case REVIEW_COMMENT_REQUIRED = 'REVIEW_COMMENT_REQUIRED';
}
