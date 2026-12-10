<?php

use App\Http\Controllers\Api\V1\Auth\CurrentUserController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Booking\BookingCalendarController;
use App\Http\Controllers\Api\V1\Booking\CreateBookingController;
use App\Http\Controllers\Api\V1\Booking\CreateSlotHoldController;
use App\Http\Controllers\Api\V1\Booking\PatientLookupController;
use App\Http\Controllers\Api\V1\Booking\ReleaseSlotHoldController;
use App\Http\Controllers\Api\V1\Booking\ShowBookingController;
use App\Http\Controllers\Api\V1\Booking\SlotsController;
use App\Http\Controllers\Api\V1\Booking\UpdateBookingController;
use App\Http\Controllers\Api\V1\Booking\UpdateOnlineClosedDayController;
use App\Http\Controllers\Api\V1\Branches\CreateBranchController;
use App\Http\Controllers\Api\V1\Branches\ListBranchesController;
use App\Http\Controllers\Api\V1\Branches\SetBranchActiveController;
use App\Http\Controllers\Api\V1\Branches\SetBranchWaitingListController;
use App\Http\Controllers\Api\V1\Branches\UpdateBranchController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\Messaging\CreateBroadcastController;
use App\Http\Controllers\Api\V1\Messaging\ListMessageTemplatesController;
use App\Http\Controllers\Api\V1\Messaging\SendBookingMessageController;
use App\Http\Controllers\Api\V1\Patients\SearchPatientsController;
use App\Http\Controllers\Api\V1\Patients\ShowPatientController;
use App\Http\Controllers\Api\V1\Patients\UpdateOnlineBookingController;
use App\Http\Controllers\Api\V1\Patients\UpdatePatientController;
use App\Http\Controllers\Api\V1\Patients\UpdateWhatsAppConsentController;
use App\Http\Controllers\Api\V1\Queue\BulkCancellationController;
use App\Http\Controllers\Api\V1\Queue\CallListController;
use App\Http\Controllers\Api\V1\Queue\CancelBookingController;
use App\Http\Controllers\Api\V1\Queue\ConfirmAttendanceController;
use App\Http\Controllers\Api\V1\Queue\DelayCandidatesController;
use App\Http\Controllers\Api\V1\Queue\DelayOptionsController;
use App\Http\Controllers\Api\V1\Queue\EmergencyBranchesController;
use App\Http\Controllers\Api\V1\Queue\EmergencyController;
use App\Http\Controllers\Api\V1\Queue\MarkContactedController;
use App\Http\Controllers\Api\V1\Queue\PostponeCandidatesController;
use App\Http\Controllers\Api\V1\Queue\PostponeController;
use App\Http\Controllers\Api\V1\Queue\RebookingListController;
use App\Http\Controllers\Api\V1\Queue\SearchQueueController;
use App\Http\Controllers\Api\V1\Queue\UpdateBookingStatusController;
use App\Http\Controllers\Api\V1\Reports\ReportWebLinkController;
use App\Http\Controllers\Api\V1\Reports\RetentionReportController;
use App\Http\Controllers\Api\V1\Reports\RevenueReportController;
use App\Http\Controllers\Api\V1\Reviews\ListReviewsController;
use App\Http\Controllers\Api\V1\Settings\BootstrapController;
use App\Http\Controllers\Api\V1\Settings\CreateHolidayController;
use App\Http\Controllers\Api\V1\Settings\CreateVisitTypeController;
use App\Http\Controllers\Api\V1\Settings\DeleteHolidayController;
use App\Http\Controllers\Api\V1\Settings\GetScheduleController;
use App\Http\Controllers\Api\V1\Settings\HideVisitTypeController;
use App\Http\Controllers\Api\V1\Settings\ListHolidaysController;
use App\Http\Controllers\Api\V1\Settings\ListVisitTypesController;
use App\Http\Controllers\Api\V1\Settings\UpdateGeneralSettingsController;
use App\Http\Controllers\Api\V1\Settings\UpdateScheduleDayController;
use App\Http\Controllers\Api\V1\Settings\UpdateVisitTypeController;
use App\Http\Controllers\Api\V1\Team\ListTeamController;
use App\Http\Controllers\Api\V1\Team\UpdateTeamMemberController;
use App\Http\Controllers\Api\V1\WaitingList\ListWaitingListController;
use App\Http\Controllers\Api\V1\WaitingList\RemoveWaitingListEntryController;
use App\Http\Controllers\Api\V1\WaitingList\StoreWaitingListEntryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
|
| Prefixed with /api/v1 (see bootstrap/app.php). Every route returns the
| standard response envelope — SPEC §6.
|
| The `clinic` middleware resolves the caller's clinic from their token and
| refuses the request if there isn't a usable one. No endpoint ever accepts
| clinic_id from the client.
|
*/

Route::prefix('auth')->group(function (): void {
    Route::post('login', LoginController::class)
        ->middleware('throttle:10,1')
        ->name('api.v1.auth.login');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('logout', LogoutController::class)->name('api.v1.auth.logout');
        Route::get('me', CurrentUserController::class)->name('api.v1.auth.me');
    });
});

Route::middleware(['auth:sanctum', 'clinic'])->group(function (): void {

    // One launch call: clinic config, visit types, the week, holidays.
    Route::get('bootstrap', BootstrapController::class)->name('api.v1.bootstrap');
    Route::get('home', HomeController::class)->name('api.v1.home');

    /*
    | Settings — editable by the secretary and the owner alike. The price
    | field is the one exception: it is filtered per-caller inside the
    | request and result classes, not by a separate route (SPEC §4.6).
    */
    Route::middleware('ability:settings.manage')->group(function (): void {

        Route::prefix('visit-types')->group(function (): void {
            Route::get('/', ListVisitTypesController::class)->name('api.v1.visit-types.index');
            Route::post('/', CreateVisitTypeController::class)->name('api.v1.visit-types.store');
            Route::put('{visitType}', UpdateVisitTypeController::class)
                ->whereNumber('visitType')
                ->name('api.v1.visit-types.update');
            // Hides rather than deletes — bookings reference this row forever.
            Route::delete('{visitType}', HideVisitTypeController::class)
                ->whereNumber('visitType')
                ->name('api.v1.visit-types.hide');
        });

        Route::put('settings/general', UpdateGeneralSettingsController::class)
            ->name('api.v1.settings.general');
    });

    /*
    | Branches (ELA-16). Every team member can see them; adding, editing and
    | deactivating needs "Manage branches", which the doctor holds.
    */
    Route::get('branches', ListBranchesController::class)->name('api.v1.branches.index');

    Route::middleware('ability:branches.manage')->prefix('branches')->group(function (): void {
        Route::post('/', CreateBranchController::class)->name('api.v1.branches.store');
        Route::put('{branch}', UpdateBranchController::class)
            ->whereNumber('branch')
            ->name('api.v1.branches.update');
        Route::post('{branch}/deactivate', SetBranchActiveController::class)
            ->whereNumber('branch')
            ->name('api.v1.branches.deactivate');
        Route::post('{branch}/activate', SetBranchActiveController::class)
            ->whereNumber('branch')
            ->name('api.v1.branches.activate');
        Route::put('{branch}/waiting-list', SetBranchWaitingListController::class)
            ->whereNumber('branch')
            ->name('api.v1.branches.waiting-list');
    });

    /*
    | Settings → Team (ELA-17): each member's branches and extra permissions.
    | The doctor's alone, whatever has been granted.
    */
    Route::middleware('ability:team.manage')->prefix('team')->group(function (): void {
        Route::get('/', ListTeamController::class)->name('api.v1.team.index');
        Route::put('{member}', UpdateTeamMemberController::class)
            ->whereNumber('member')
            ->name('api.v1.team.update');
    });

    /*
    | Working hours and holidays. Every team member can read them (the booking
    | screens show them); changing them needs "Manage schedule", which the
    | doctor holds and can grant (ELA-17, ELA-20).
    */
    Route::get('schedule', GetScheduleController::class)->name('api.v1.schedule.index');
    Route::get('holidays', ListHolidaysController::class)->name('api.v1.holidays.index');

    Route::middleware('ability:schedule.manage')->group(function (): void {
        Route::put('schedule/{day}', UpdateScheduleDayController::class)
            ->whereNumber('day')
            ->name('api.v1.schedule.update');
        Route::post('holidays', CreateHolidayController::class)->name('api.v1.holidays.store');
        Route::delete('holidays/{holiday}', DeleteHolidayController::class)
            ->whereNumber('holiday')
            ->name('api.v1.holidays.destroy');
    });

    /*
    | Booking — the New Booking screen and the day strip.
    */
    Route::middleware('ability:bookings.manage')->group(function (): void {

        Route::get('bookings/calendar', BookingCalendarController::class)->name('api.v1.bookings.calendar');
        Route::get('slots', SlotsController::class)->name('api.v1.slots');

        /*
        | Slot holds — claimed on tap, before the form is filled in, so two
        | people never spend a minute each on a slot only one can have. The
        | response carries a token; send it back when booking, and when
        | moving the claim to another time.
        |
        | Released by token rather than by id: the token is the only thing
        | that proves the caller owns the hold.
        */
        Route::post('slot-holds', CreateSlotHoldController::class)->name('api.v1.slot-holds.store');
        Route::delete('slot-holds/{token}', ReleaseSlotHoldController::class)
            ->name('api.v1.slot-holds.destroy');

        // Recognises a returning patient and flags a visit-type mismatch
        // while the secretary is still filling the form.
        Route::post('patients/lookup', PatientLookupController::class)->name('api.v1.patients.lookup');

        Route::prefix('bookings')->group(function (): void {
            Route::post('/', CreateBookingController::class)->name('api.v1.bookings.store');
            Route::get('{booking}', ShowBookingController::class)
                ->whereNumber('booking')
                ->name('api.v1.bookings.show');
            Route::put('{booking}', UpdateBookingController::class)
                ->whereNumber('booking')
                ->name('api.v1.bookings.update');
            Route::post('{booking}/message', SendBookingMessageController::class)
                ->whereNumber('booking')
                ->name('api.v1.bookings.message');
        });

        // Closes one day to the public booking page, or opens it again. The
        // clinic still books it; `online_booking_closed` on the calendar.
        Route::put('online-closed-days/{date}', UpdateOnlineClosedDayController::class)
            ->where('date', '\d{4}-\d{2}-\d{2}')
            ->name('api.v1.online-closed-days.update');

        Route::get('message-templates', ListMessageTemplatesController::class)
            ->name('api.v1.message-templates.index');
        Route::post('broadcasts', CreateBroadcastController::class)->name('api.v1.broadcasts.store');

        // ELA-22: cancelling days at one or more branches, with bookings
        // unticked; each gets the cancellation apology.
        Route::get('bulk-cancellations', [BulkCancellationController::class, 'index'])->name('api.v1.bulk-cancellations.index');
        Route::post('bulk-cancellations', [BulkCancellationController::class, 'store'])->name('api.v1.bulk-cancellations.store');

        // Patients asking for a full day. They join on the public page, or
        // the secretary adds one who phoned in; booking one of them is an
        // ordinary booking carrying `waiting_list_entry_id`.
        Route::prefix('waiting-list')->group(function (): void {
            Route::get('/', ListWaitingListController::class)->name('api.v1.waiting-list.index');
            Route::post('/', StoreWaitingListEntryController::class)->name('api.v1.waiting-list.store');
            Route::delete('{entry}', RemoveWaitingListEntryController::class)
                ->whereNumber('entry')
                ->name('api.v1.waiting-list.destroy');
        });
    });

    /*
    | Booking status and rebooking worklists — SPEC §4.2, §4.5.
    |
    | Calendar cards use the shared queue-priority order. Every transition is
    | sent explicitly because the app confirms each one with its own dialog.
    */
    Route::middleware('ability:queue.manage')->group(function (): void {

        Route::prefix('bookings/{booking}')->whereNumber('booking')->group(function (): void {
            Route::post('status', UpdateBookingStatusController::class)->name('api.v1.bookings.status');
            Route::post('cancel', CancelBookingController::class)->name('api.v1.bookings.cancel');
            // "تم الاتصال" on the call list.
            Route::post('contacted', MarkContactedController::class)->name('api.v1.bookings.contacted');
            // The patient confirmed by phone, not on WhatsApp.
            Route::post('confirm-attendance', ConfirmAttendanceController::class)
                ->name('api.v1.bookings.confirm-attendance');
        });

        // The confirmation calls for a day, riskiest first (booking reliability).
        Route::get('calls', CallListController::class)->name('api.v1.calls');

        // Postpone today: cancels the selected bookings, freeing their slots,
        // and hands back the call list. Broadcast messaging lives under the
        // template endpoints above.
        Route::get('postpone/candidates', PostponeCandidatesController::class)
            ->name('api.v1.postpone.candidates');
        Route::post('postpone', PostponeController::class)->name('api.v1.postpone');

        // Emergency delay: moves today's appointments later from the patient
        // picked, and messages everyone who moved.
        Route::get('emergency/delay/options', DelayOptionsController::class)
            ->name('api.v1.emergency.delay-options');
        Route::post('emergency', EmergencyController::class)->name('api.v1.emergency');
        // ELA-22: a delay over one or more branches, each by its own time.
        Route::get('emergency/branches', DelayCandidatesController::class)->name('api.v1.emergency.branches.candidates');
        Route::post('emergency/branches', EmergencyBranchesController::class)->name('api.v1.emergency.branches');

        Route::get('rebooking-list', RebookingListController::class)->name('api.v1.rebooking-list');

        // Finds a patient in today's queue as the secretary types, with the
        // same place and counts their tracking page shows.
        Route::get('queue/search', SearchQueueController::class)->name('api.v1.queue.search');
    });

    /*
    | Patient search and visit history (SPEC 4.4).
    |
    | Phones are masked in search results and shown in full on a patient's
    | own page, which is where the call action lives.
    */
    Route::middleware('ability:patients.view')->group(function (): void {
        Route::get('patients', SearchPatientsController::class)->name('api.v1.patients.index');
        Route::get('patients/{patient}', ShowPatientController::class)
            ->whereNumber('patient')
            ->name('api.v1.patients.show');

        // What patients said about their visits. Here because every row
        // carries the patient's full phone, for the call and WhatsApp buttons.
        Route::get('reviews', ListReviewsController::class)->name('api.v1.reviews.index');
    });

    /*
    | Changes to a patient's file, under the booking ability that both the
    | doctor and the secretary hold. Online booking: `allowed: true` lifts a
    | block, `false` blocks by hand.
    */
    Route::middleware('ability:bookings.manage')->group(function (): void {
        // Corrects the name and phone. A phone that is another patient's is
        // refused with DUPLICATE_PHONE, never merged.
        Route::put('patients/{patient}', UpdatePatientController::class)
            ->whereNumber('patient')
            ->name('api.v1.patients.update');

        Route::post('patients/{patient}/online-booking', UpdateOnlineBookingController::class)
            ->whereNumber('patient')
            ->name('api.v1.patients.online-booking');

        // Stops, or turns back on, every WhatsApp message to the patient.
        Route::post('patients/{patient}/whatsapp', UpdateWhatsAppConsentController::class)
            ->whereNumber('patient')
            ->name('api.v1.patients.whatsapp');
    });

    // The reports page for the app's WebView. Not under the owner-only
    // ability: the website's rule decides (the account's report flag and the
    // clinic's switch), checked in ReportWebLinkService.
    Route::post('reports/web-link', ReportWebLinkController::class)
        ->middleware('throttle:30,1')
        ->name('api.v1.reports.web-link');

    /*
    | Reports (SPEC 5.5, 5.6) - owner only.
    |
    | The doctor runs the clinic entirely from the app, panel included: there
    | is no web dashboard for a clinic, only for the platform operator.
    */
    Route::middleware('ability:reports.view')->prefix('reports')->group(function (): void {
        Route::get('revenue', RevenueReportController::class)->name('api.v1.reports.revenue');
        Route::get('retention', RetentionReportController::class)->name('api.v1.reports.retention');
    });
});
