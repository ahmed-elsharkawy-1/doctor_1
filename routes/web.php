<?php

use App\Http\Controllers\Docs\ApiReferenceController;
use App\Http\Controllers\Web\App\SwitchBranchController;
use App\Http\Controllers\Web\Auth\LoginController;
use App\Http\Controllers\Web\BookingReviewController;
use App\Http\Controllers\Web\BookingTrackingController;
use App\Http\Controllers\Web\DoctorLandingController;
use App\Http\Controllers\Web\QueueDisplayController;
use App\Http\Controllers\Web\Reports\AppLinkController;
use App\Http\Controllers\Web\Reports\LoginController as ReportsLoginController;
use App\Http\Controllers\Web\Reports\ReportController;
use App\Http\Controllers\Web\Site\SiteController;
use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use App\Http\Middleware\EnsureClinicSession;
use App\Http\Middleware\EnsureReportAccess;
use App\Http\Middleware\RedirectFormerClinicSlug;
use App\Livewire\App\BulkCancel;
use App\Livewire\App\Calls;
use App\Livewire\App\Delay;
use App\Livewire\App\Messages;
use App\Livewire\App\NewBooking;
use App\Livewire\App\PatientProfile;
use App\Livewire\App\Patients;
use App\Livewire\App\Postpone;
use App\Livewire\App\Queue;
use App\Livewire\App\Rebooking;
use App\Livewire\App\Reports;
use App\Livewire\App\Reviews;
use App\Livewire\App\Settings\Branches;
use App\Livewire\App\Settings\Displays;
use App\Livewire\App\Settings\General;
use App\Livewire\App\Settings\Holidays;
use App\Livewire\App\Settings\Hours;
use App\Livewire\App\Settings\Team;
use App\Livewire\App\Settings\VisitTypes;
use App\Livewire\App\WaitingList;
use App\Livewire\Patient\BookVisit;
use Illuminate\Support\Facades\Route;

/*
| The platform's landing page, for doctors deciding whether to join. Clinics
| live at `/{slug}`.
*/
Route::get('/', [SiteController::class, 'home'])->name('root');

/*
| The privacy policy, linked from the app stores and the site footer.
| `privacy` is in clinic.landing.reserved so no clinic can take the path.
*/
Route::get('privacy', [SiteController::class, 'privacy'])->name('privacy');

/*
| The patient's booking-tracking page. Unauthenticated by design: the clinic
| sends the link over WhatsApp and the token in it is the whole secret, so
| the path stays short enough to read in a message.
*/
Route::get(config('clinic.tracking.path').'/{booking:tracking_token}', BookingTrackingController::class)
    ->name('booking.track');

// Links already delivered to patients used the older, shorter path. Their
// WhatsApp history cannot be rewritten, so those keep resolving for ever.
foreach (config('clinic.tracking.legacy_paths', []) as $legacyPath) {
    Route::get($legacyPath.'/{booking:tracking_token}', BookingTrackingController::class);
}

/*
| A waiting-room TV (ELA-19): one branch's queue for today. Like a tracking
| link, the token is the whole of its access.
*/
Route::get('tv/{token}', QueueDisplayController::class)
    ->where('token', '[A-Za-z0-9]{40}')
    ->middleware('throttle:tv')
    ->name('tv.show');

/*
| The patient's review page, opened from the visit-completed message. Same
| token as the tracking page: it is already this patient's key to this visit.
*/
Route::get(config('clinic.review.path').'/{booking:tracking_token}', [BookingReviewController::class, 'show'])
    ->name('booking.review');

Route::post(config('clinic.review.path').'/{booking:tracking_token}', [BookingReviewController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('booking.review.store');

/*
| Meta's delivery receipts for WhatsApp.
|
| Outside the `app` prefix and outside auth: Meta has no credentials of ours
| to present, so the signature on each callback is the whole of the security.
| CSRF is excluded for the same reason — there is no session here to forge.
*/
Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->name('webhooks.whatsapp.verify');

Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
    ->name('webhooks.whatsapp');

/*
|--------------------------------------------------------------------------
| The testing handoff
|--------------------------------------------------------------------------
|
| /handoff, short enough to type. Behind a shared access code checked on the
| server — the locked page carries none of what the unlocked one shows.
*/
Route::get('handoff', [ApiReferenceController::class, 'handoff'])->name('handoff');
Route::post('handoff', [ApiReferenceController::class, 'unlockHandoff'])
    ->middleware('throttle:5,1')
    ->name('handoff.unlock');

/*
|--------------------------------------------------------------------------
| The doctor's reports
|--------------------------------------------------------------------------
|
| Standalone from the /app screens. Signed in with the same account as the
| clinic app; only accounts flagged for reports, of a clinic with reports on,
| get past EnsureReportAccess. The morning WhatsApp message links here.
*/
Route::prefix('reports')->name('reports.')->group(function (): void {
    Route::get('login', [ReportsLoginController::class, 'show'])->name('login');
    Route::post('login', [ReportsLoginController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('login.store');
    Route::post('logout', [ReportsLoginController::class, 'destroy'])->name('logout');

    // The mobile app's way in: a single-use link signs the WebView in, and
    // the renew address is where a WebView that cannot be signed in is sent
    // — the app watches for it and asks for a new link.
    Route::get('app/open/{token}', [AppLinkController::class, 'open'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:20,1')
        ->name('app.open');
    Route::get('app/renew', [AppLinkController::class, 'renew'])->name('app.renew');

    // The operator's look at any clinic's report, from the admin panel.
    Route::get('preview/{clinic}/{type}/{value}', [ReportController::class, 'preview'])
        ->whereIn('type', ['day', 'week', 'month'])
        ->name('preview');

    Route::middleware(EnsureReportAccess::class)->group(function (): void {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('{type}/{value}', [ReportController::class, 'show'])
            ->whereIn('type', ['day', 'week', 'month'])
            ->name('show');
    });
});

/*
| The clinic web app — the screens the doctor and the assistant work from.
|
| Session auth on the existing `web` guard. The screens are Livewire
| components that call the same services as the mobile API; no booking or
| queue rule is restated here.
*/
Route::prefix('app')->name('app.')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('login', [LoginController::class, 'show'])->name('login');
        Route::post('login', [LoginController::class, 'store'])
            ->middleware('throttle:6,1')
            ->name('login.store');
    });

    // EnsureClinicSession does the guest redirect itself, so the framework's
    // `auth` middleware is not used here — it redirects to a route named
    // `login`, which this app deliberately does not have.
    Route::middleware(EnsureClinicSession::class)->group(function (): void {
        Route::get('/', Queue::class)->name('queue');
        Route::get('bookings/new', NewBooking::class)->name('bookings.new');
        Route::get('patients', Patients::class)->name('patients');
        Route::get('patients/{patient}', PatientProfile::class)->name('patients.show');

        // Postponing a day and the call list it produces (SPEC §4.5).
        Route::get('postpone', Postpone::class)->name('postpone');
        Route::get('rebooking', Rebooking::class)->name('rebooking');

        // Who to call before a day, and why (booking reliability).
        Route::get('calls', Calls::class)->name('calls');

        // Patients asking for a day that is already full.
        Route::get('waiting-list', WaitingList::class)->name('waiting-list');

        // The doctor is held up: the rest of today moves later.
        Route::get('delay', Delay::class)->name('delay');

        // Revenue and retention (SPEC §5.5, §5.6).
        Route::get('reports', Reports::class)->name('reports');

        // What patients said about their visits.
        Route::get('reviews', Reviews::class)->name('reviews');

        // WhatsApp template broadcasts. Last, because it reaches patients.
        Route::get('messages', Messages::class)->name('messages');

        // ELA-22: cancelling days at one or more branches.
        Route::get('cancellations', BulkCancel::class)->name('bulk-cancel');

        Route::prefix('settings')->name('settings')->group(function (): void {
            Route::get('/', General::class);
            Route::get('hours', Hours::class)->name('.hours');
            Route::get('visit-types', VisitTypes::class)->name('.visit-types');
            Route::get('holidays', Holidays::class)->name('.holidays');
            Route::get('branches', Branches::class)->name('.branches');
            Route::get('team', Team::class)->name('.team');
            Route::get('displays', Displays::class)->name('.displays');
        });
        // The header's branch switcher (ELA-17).
        Route::post('branch', SwitchBranchController::class)->name('branch.switch');
        Route::post('logout', [LoginController::class, 'destroy'])->name('logout');
    });
});

/*
| Browsable API reference, rendered from docs/api/v1/openapi.yaml.
|
| Disabled in production unless API_DOCS_ENABLED is set — the spec is not
| secret, but publishing a full map of the API should be deliberate.
*/
Route::prefix(config('clinic.docs.path'))->group(function (): void {
    Route::get('/', [ApiReferenceController::class, 'page'])->name('docs.api');
    // Moved to /handoff; links already shared keep working.
    Route::permanentRedirect('handoff', '/handoff');
    Route::get('design-map', [ApiReferenceController::class, 'designMap'])->name('docs.api.design-map');
    Route::get('openapi.json', [ApiReferenceController::class, 'document'])->name('docs.api.spec');
});

/*
| The patient's own booking page.
|
| Public and unauthenticated like the tracking page, but it writes — so the
| phone is proved by a one-time code before anything is booked, and the
| component treats every one of its own properties as untrusted (see
| App\Livewire\Patient\BookVisit).
|
| Two path segments, so it cannot shadow the landing page below and no
| reserved slug is needed: a clinic called "book" gets /book and /book/book,
| and both resolve.
|
| 404 unless the operator has switched self-booking on for this clinic.
*/
Route::get('/{slug}/'.config('clinic.self_booking.path'), BookVisit::class)
    ->where('slug', '[a-z0-9][a-z0-9-]*')
    ->middleware(RedirectFormerClinicSlug::class)
    ->name('patient.book');

/*
| The public doctor landing page.
|
| Registered last on purpose: it matches a single path segment, so every
| route above wins the match and a clinic can never take a path the app
| already owns. `clinic.landing.reserved` stops one being created anyway.
|
| An address a clinic has since given up redirects to its current one, so a
| printed poster never stops working.
*/
Route::get('/{slug}', DoctorLandingController::class)
    ->where('slug', '[a-z0-9][a-z0-9-]*')
    ->middleware(RedirectFormerClinicSlug::class)
    ->name('landing');
