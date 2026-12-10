<?php

namespace Tests\Feature\Patient;

use App\Livewire\App\Calls;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use App\Services\Results\V1\Patients\OnlineBookingStatusResult;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\Reliability\PatientLinks;
use App\Support\BookingDevice;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The platform admin's per-clinic switches for booking reliability. Each is
 * off until somebody turns it on, and off means the clinic works as before.
 */
class ReliabilitySwitchesTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const SWITCHES = [
        'reliability_classes_enabled',
        'duplicate_alerts_enabled',
        'shared_phones_enabled',
        'device_detection_enabled',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function patient(string $name, string $phone): Patient
    {
        return Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => $name, 'phone' => $phone]);
    }

    public function test_every_switch_is_off_for_a_new_clinic(): void
    {
        $clinic = Clinic::factory()->create()->fresh();

        foreach (self::SWITCHES as $switch) {
            $this->assertFalse($clinic->{$switch}, $switch);
        }
    }

    // Classes and the calls screen.

    public function test_without_classes_the_calls_api_is_refused(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->getJson(route('api.v1.calls'))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FEATURE_DISABLED');
    }

    public function test_without_classes_there_is_no_calls_screen_or_entry(): void
    {
        Livewire::actingAs($this->secretary)->test(Calls::class)->assertNotFound();

        $this->actingAs($this->secretary)
            ->get(route('app.queue'))
            ->assertOk()
            ->assertDontSee(route('app.calls'));
    }

    public function test_without_classes_the_patient_status_has_no_class(): void
    {
        $patient = $this->patient('عزه السيد حسن', '+201011111111');

        $status = (new OnlineBookingStatusResult($patient, app(OnlineBookingService::class)))->toArray();

        $this->assertFalse($status['classes_enabled']);
        $this->assertNull($status['reliability']['class']);
        $this->assertNotEmpty($status['reliability']['summary']);

        $this->clinic->update(['reliability_classes_enabled' => true]);
        $status = (new OnlineBookingStatusResult($patient->fresh(), app(OnlineBookingService::class)))->toArray();

        $this->assertTrue($status['classes_enabled']);
        $this->assertSame('new', $status['reliability']['class']['value']);
    }

    // Duplicate file alerts.

    public function test_without_duplicate_alerts_the_same_name_is_not_raised_and_links_stay(): void
    {
        $first = $this->patient('عزة السيد حسن', '+201042135574');
        $second = $this->patient('عزه السيد  حسن', '+201068195723');
        $third = $this->patient('عزة السيد حسن', '+201001112223');
        app(PatientLinks::class)->link($first, $third);

        $this->assertSame([], app(PatientLinks::class)->possibleMatches($first)->all());
        $this->assertSame([$third->id], app(PatientLinks::class)->linked($first)->pluck('id')->all());

        $this->clinic->update(['duplicate_alerts_enabled' => true]);

        $this->assertSame([$second->id], app(PatientLinks::class)->possibleMatches($first->fresh())->pluck('id')->all());
    }

    // Several patients on one number.

    public function test_without_shared_numbers_a_known_number_books_its_patient(): void
    {
        $mother = $this->patient('منى أحمد علي', '+201012225521');
        $phone = PhoneNumber::parse('+201012225521', $this->clinic->country_code);

        $booked = app(PatientService::class)->findOrCreate($this->clinic, 'يوسف محمد حسن', $phone, newPatient: true);

        $this->assertSame($mother->id, $booked->id);
        $this->assertSame(1, app(PatientService::class)->perPhoneCap($this->clinic));
        $this->assertSame(1, Patient::query()->where('phone', '+201012225521')->count());
    }

    // Same-browser detection.

    public function test_without_detection_the_booking_page_sets_no_cookie(): void
    {
        $this->clinic->update(['slug' => 'dr-sara', 'self_booking_enabled' => true]);

        $this->get('/dr-sara/'.config('clinic.self_booking.path'))
            ->assertOk()
            ->assertCookieMissing(BookingDevice::COOKIE);
    }

    public function test_without_detection_the_same_browser_is_not_raised(): void
    {
        $banned = $this->patient('عزه السيد حسن', '+201011111111');
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        app(OnlineBookingService::class)->block($banned);

        foreach ([$banned, $newcomer] as $patient) {
            Booking::factory()->forClinic($this->clinic)
                ->at(Carbon::parse('2026-12-12 18:00', 'Africa/Cairo'))
                ->create(['patient_id' => $patient->id, 'device_key' => str_repeat('d', 40)]);
        }

        $this->assertSame([], app(PatientLinks::class)->deviceMatchesFor($this->clinic, collect([$newcomer])));

        $this->clinic->update(['device_detection_enabled' => true]);

        $this->assertSame([$banned->id], collect(app(PatientLinks::class)->deviceMatchesFor($this->clinic->fresh(), collect([$newcomer]))[$newcomer->id] ?? [])->pluck('id')->all());
    }
}
