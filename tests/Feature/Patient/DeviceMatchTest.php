<?php

namespace Tests\Feature\Patient;

use App\Livewire\App\PatientProfile;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Reliability\PatientLinks;
use App\Support\BookingDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The browser as a second signal (booking reliability, Phase 4): the same
 * browser booking under another number, where one of the two files is banned
 * or not committed, is raised as "maybe the same patient".
 */
class DeviceMatchTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const DEVICE = 'devkeyaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['device_detection_enabled' => true]);
        $this->clinic->update(['slug' => 'dr-sara', 'self_booking_enabled' => true]);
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

    private function bookedFrom(Patient $patient, ?string $device = self::DEVICE, string $date = '2026-12-12'): Booking
    {
        return Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse($date.' 18:00', 'Africa/Cairo'))
            ->create(['patient_id' => $patient->id, 'device_key' => $device]);
    }

    private function links(): PatientLinks
    {
        return app(PatientLinks::class);
    }

    public function test_the_booking_page_gives_a_browser_its_cookie(): void
    {
        $this->get('/dr-sara/'.config('clinic.self_booking.path'))
            ->assertOk()
            ->assertCookie(BookingDevice::COOKIE);
    }

    public function test_a_browser_with_the_cookie_keeps_it(): void
    {
        $this->withCookie(BookingDevice::COOKIE, str_repeat('a', 40))
            ->get('/dr-sara/'.config('clinic.self_booking.path'))
            ->assertOk()
            ->assertCookieMissing(BookingDevice::COOKIE);
    }

    public function test_the_key_is_a_hash_not_the_cookie(): void
    {
        $this->app['request']->cookies->set(BookingDevice::COOKIE, str_repeat('a', 40));

        $key = app(BookingDevice::class)->key();

        $this->assertNotNull($key);
        $this->assertSame(40, strlen($key));
        $this->assertStringNotContainsString(str_repeat('a', 40), $key);
    }

    public function test_a_forged_cookie_gives_no_key(): void
    {
        $this->app['request']->cookies->set(BookingDevice::COOKIE, 'short');

        $this->assertNull(app(BookingDevice::class)->key());
    }

    public function test_the_same_browser_on_a_banned_file_is_raised_both_ways(): void
    {
        $banned = $this->patient('عزه السيد حسن', '+201011111111');
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        app(OnlineBookingService::class)->block($banned);

        $this->bookedFrom($banned, date: '2026-11-01');
        $this->bookedFrom($newcomer);

        $this->assertSame([$banned->id], $this->links()->possibleMatches($newcomer)->pluck('id')->all());
        $this->assertSame([$newcomer->id], $this->links()->possibleMatches($banned->fresh())->pluck('id')->all());
    }

    public function test_the_same_browser_between_two_ordinary_files_is_not_raised(): void
    {
        // A husband booking for his wife from his own phone.
        $husband = $this->patient('احمد علي محمود', '+201011111111');
        $wife = $this->patient('مريم حسن محمد', '+201022222222');

        $this->bookedFrom($husband);
        $this->bookedFrom($wife, date: '2026-12-13');

        $this->assertTrue($this->links()->possibleMatches($wife)->isEmpty());
    }

    public function test_a_not_committed_file_counts_as_risky(): void
    {
        $missed = $this->patient('عزه السيد حسن', '+201011111111');
        foreach (['2026-11-01', '2026-11-08'] as $date) {
            $start = Carbon::parse($date.' 18:00', 'Africa/Cairo');
            Booking::factory()->forClinic($this->clinic)->at($start)->noShow()->create([
                'patient_id' => $missed->id,
                'device_key' => self::DEVICE,
                'cancelled_at' => $start->copy()->setTime(23, 0),
                'created_at' => $start->copy()->subDays(3),
            ]);
        }
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        $this->bookedFrom($newcomer);

        $this->assertSame([$missed->id], $this->links()->possibleMatches($newcomer)->pluck('id')->all());
    }

    public function test_the_same_number_is_not_a_device_match(): void
    {
        // A mother and her child on one phone (Phase 3b).
        $mother = $this->patient('عزه السيد حسن', '+201011111111');
        $child = $this->patient('يوسف محمد حسن', '+201011111111');
        app(OnlineBookingService::class)->block($mother);

        $this->bookedFrom($mother, date: '2026-11-01');
        $this->bookedFrom($child);

        $this->assertTrue($this->links()->possibleMatches($child)->isEmpty());
    }

    public function test_a_decided_pair_is_not_raised_again(): void
    {
        $banned = $this->patient('عزه السيد حسن', '+201011111111');
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        app(OnlineBookingService::class)->block($banned);
        $this->bookedFrom($banned, date: '2026-11-01');
        $this->bookedFrom($newcomer);

        $this->links()->separate($newcomer, $banned, $this->owner);

        $this->assertTrue($this->links()->possibleMatches($newcomer)->isEmpty());
    }

    public function test_bookings_without_a_browser_never_match(): void
    {
        $banned = $this->patient('عزه السيد حسن', '+201011111111');
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        app(OnlineBookingService::class)->block($banned);
        $this->bookedFrom($banned, device: null, date: '2026-11-01');
        $this->bookedFrom($newcomer, device: null);

        $this->assertTrue($this->links()->possibleMatches($newcomer)->isEmpty());
    }

    public function test_the_patient_page_and_api_say_it_was_the_browser(): void
    {
        $banned = $this->patient('عزه السيد حسن', '+201011111111');
        $newcomer = $this->patient('مريم علي محمود', '+201022222222');
        app(OnlineBookingService::class)->block($banned);
        $this->bookedFrom($banned, date: '2026-11-01');
        $this->bookedFrom($newcomer);

        Livewire::actingAs($this->owner)
            ->test(PatientProfile::class, ['patient' => $newcomer->id])
            ->assertSeeHtml('data-possible-match')
            ->assertSee(__('reliability.match.hint_device'));

        Sanctum::actingAs($this->owner);

        $this->getJson(route('api.v1.patients.show', $newcomer))
            ->assertOk()
            ->assertJsonPath('data.online_booking.reliability.possible_matches.0.id', $banned->id)
            ->assertJsonPath('data.online_booking.reliability.possible_matches.0.reasons', ['device']);
    }

    public function test_the_device_key_is_never_serialised(): void
    {
        $booking = $this->bookedFrom($this->patient('مريم علي محمود', '+201022222222'));

        $this->assertArrayNotHasKey('device_key', $booking->toArray());
    }
}
