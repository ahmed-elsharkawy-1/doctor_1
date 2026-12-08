<?php

namespace Tests\Feature\SelfBooking;

use App\DTOs\V1\Booking\BookingData;
use App\Enums\ApiErrorCode;
use App\Enums\BookingSource;
use App\Enums\DayOfWeek;
use App\Exceptions\ApiException;
use App\Livewire\App\Queue;
use App\Livewire\Patient\BookVisit;
use App\Models\Booking;
use App\Models\ClinicHoliday;
use App\Models\SlotHold;
use App\Services\Messaging\OtpSender;
use App\Services\V1\Booking\BookingService;
use App\Services\V1\Booking\OnlineClosedDayService;
use App\Services\V1\Booking\PatientBookingService;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Booking\SlotHoldService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\Support\RecordingOtpSender;
use Tests\TestCase;

/**
 * A day the secretary closed to bookings from the public page: the website
 * offers nothing on it, the clinic still books it, and opening it again puts
 * it straight back.
 */
class OnlineClosedDayTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const DAY = '2026-09-03';

    private const NEXT = '2026-09-05';

    private RecordingOtpSender $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);

        $this->clinic->update([
            'slug' => 'dr-sara',
            'self_booking_enabled' => true,
            'booking_window_days' => 7,
            'patient_booking_window_days' => 3,
        ]);

        foreach ([self::DAY, self::NEXT] as $date) {
            $schedule = $this->clinic->scheduleFor(DayOfWeek::fromDate(Carbon::parse($date)));
            $schedule->update(['is_open' => true]);

            if ($schedule->periods()->count() === 0) {
                $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);
            }
        }

        $this->sender = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $this->sender);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function closeDay(string $date = self::DAY): void
    {
        app(OnlineClosedDayService::class)->close($this->clinic, $date, $this->secretary);
    }

    private function verified(): Testable
    {
        return Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->set('name', 'فاطمة علي علي')
            ->set('phone', '01012225521')
            ->call('sendCode')
            ->set('code', $this->sender->lastCode())
            ->call('verifyCode');
    }

    private function firstFreeSlot(string $date = self::DAY): string
    {
        $availability = app(SlotAvailabilityService::class)->for(
            $this->clinic,
            Carbon::parse($date, $this->clinic->timezone),
            $this->clinic->visitTypes()->selfBookable()->firstOrFail(),
        );

        foreach ($availability->slots as $slot) {
            if ($slot->isAvailable) {
                return $slot->startAt->format('H:i');
            }
        }

        $this->fail('No free slot on the test day.');
    }

    /*
    |--------------------------------------------------------------------------
    | The public page
    |--------------------------------------------------------------------------
    */

    public function test_the_closed_day_reads_as_closed_on_the_public_page(): void
    {
        $this->closeDay();

        $days = collect(app(PatientBookingService::class)->days($this->clinic))
            ->keyBy(fn (array $day) => $day['date']->toDateString());

        $this->assertFalse($days[self::DAY]['is_open']);
        $this->assertTrue($days[self::DAY]['is_online_closed']);
        $this->assertTrue($days[self::NEXT]['is_open']);
        $this->assertFalse($days[self::NEXT]['is_online_closed']);
    }

    public function test_the_page_shows_the_closed_label_and_starts_on_the_next_open_day(): void
    {
        $this->closeDay();

        $this->get(route('patient.book', $this->clinic->slug))
            ->assertOk()
            ->assertSee(__('booking.self_booking.online_closed_overview'));

        $this->verified()->assertSet('date', self::NEXT);
    }

    public function test_no_slots_are_offered_on_the_closed_day(): void
    {
        $this->closeDay();

        $visitType = $this->clinic->visitTypes()->selfBookable()->firstOrFail();

        $this->assertNull(app(PatientBookingService::class)->availability($this->clinic, $visitType, self::DAY));
        $this->assertNull(app(PatientBookingService::class)->waitingListOffer($this->clinic, self::DAY));
    }

    public function test_a_tampered_request_cannot_book_the_closed_day(): void
    {
        $slot = $this->firstFreeSlot();
        $page = $this->verified();

        $this->closeDay();

        $page->set('date', self::DAY)
            ->set('startTime', $slot)
            ->call('confirm')
            ->assertSet('failed', true);

        $this->assertSame(0, Booking::count());
    }

    public function test_a_closed_day_cannot_be_held(): void
    {
        $this->closeDay();

        $this->verified()
            ->set('date', self::DAY)
            ->call('selectSlot', $this->firstFreeSlot())
            ->assertSet('failed', true);
    }

    public function test_opening_it_again_puts_it_back(): void
    {
        $this->closeDay();
        app(OnlineClosedDayService::class)->open($this->clinic, self::DAY);

        $this->verified()
            ->assertSet('date', self::DAY)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('confirm')
            ->assertSet('failed', false);

        $this->assertSame(1, Booking::count());
    }

    public function test_the_clinic_still_has_every_slot_on_the_closed_day(): void
    {
        $this->closeDay();

        $availability = app(SlotAvailabilityService::class)->for(
            $this->clinic,
            Carbon::parse(self::DAY, $this->clinic->timezone),
            $this->clinic->visitTypes()->firstOrFail(),
        );

        $this->assertTrue($availability->hasAvailableSlot());
    }

    /*
    |--------------------------------------------------------------------------
    | The secretary's switch
    |--------------------------------------------------------------------------
    */

    public function test_the_secretary_closes_and_opens_the_day_from_the_queue(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(Queue::class)
            ->assertSee(__('booking.online_closed.close'))
            ->call('closeOnline')
            ->assertSet('notice', __('booking.online_closed.closed_ok'))
            ->assertSee(__('booking.online_closed.reopen'));

        $this->assertTrue(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::DAY));

        Livewire::test(Queue::class)
            ->call('openOnline')
            ->assertSet('notice', __('booking.online_closed.opened_ok'));

        $this->assertFalse(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::DAY));
    }

    public function test_no_switch_on_a_day_the_website_would_not_offer(): void
    {
        $this->actingAs($this->secretary);

        // Past the patients' three-day window, and a weekday the clinic is closed.
        Livewire::test(Queue::class)
            ->set('date', '2026-09-08')
            ->assertDontSee(__('booking.online_closed.close'));

        Livewire::test(Queue::class)
            ->set('date', '2026-09-04')
            ->assertDontSee(__('booking.online_closed.close'));
    }

    public function test_a_garbled_date_does_not_break_the_queue(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(Queue::class)
            ->set('date', 'zzz')
            ->assertOk();
    }

    public function test_closing_a_day_releases_website_holds_on_it(): void
    {
        $slot = $this->firstFreeSlot();
        $this->verified()->set('date', self::DAY)->call('selectSlot', $slot);
        $this->assertSame(1, SlotHold::count());

        $this->closeDay();

        $this->assertSame(0, SlotHold::count());
    }

    public function test_no_switch_on_a_past_day_or_without_a_booking_page(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(Queue::class)
            ->set('date', '2026-09-02')
            ->assertDontSee(__('booking.online_closed.close'));

        $this->clinic->update(['self_booking_enabled' => false]);

        Livewire::test(Queue::class)->assertDontSee(__('booking.online_closed.close'));
    }

    /*
    |--------------------------------------------------------------------------
    | The API
    |--------------------------------------------------------------------------
    */

    public function test_the_api_closes_and_opens_a_day_and_the_calendar_says_so(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->putJson(route('api.v1.online-closed-days.update', self::NEXT), ['closed' => true])
            ->assertOk()
            ->assertJsonPath('data.online_booking_closed', true);

        $days = collect($this->getJson(route('api.v1.bookings.calendar', ['from' => self::DAY, 'to' => self::NEXT]))
            ->assertOk()
            ->json('data.days'))
            ->keyBy('date.value');

        $this->assertTrue($days[self::NEXT]['online_booking_closed']);
        $this->assertFalse($days[self::DAY]['online_booking_closed']);
        // Still open for the clinic.
        $this->assertTrue($days[self::NEXT]['is_open']);

        $this->putJson(route('api.v1.online-closed-days.update', self::NEXT), ['closed' => false])->assertOk();

        $this->assertFalse(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::NEXT));
    }

    public function test_closing_twice_is_harmless(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->putJson(route('api.v1.online-closed-days.update', self::NEXT), ['closed' => true])->assertOk();
        $this->putJson(route('api.v1.online-closed-days.update', self::NEXT), ['closed' => true])->assertOk();

        $this->assertSame(1, $this->clinic->onlineClosedDays()->count());
    }

    public function test_a_past_day_cannot_be_closed(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->putJson(route('api.v1.online-closed-days.update', '2026-09-02'), ['closed' => true])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'SLOT_OUTSIDE_WINDOW');
    }

    public function test_closed_is_required(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->putJson(route('api.v1.online-closed-days.update', self::NEXT), [])->assertStatus(422);
    }

    /*
    |--------------------------------------------------------------------------
    | Under the day lock
    |--------------------------------------------------------------------------
    */

    private function patientWebBooking(): BookingData
    {
        return new BookingData(
            patientId: null,
            patientName: 'فاطمة علي علي',
            phone: '+201012225521',
            age: null,
            whatsappOptIn: true,
            visitTypeId: $this->clinic->visitTypes()->selfBookable()->firstOrFail()->id,
            date: self::DAY,
            startTime: $this->firstFreeSlot(),
            source: BookingSource::PATIENT_WEB,
        );
    }

    public function test_a_website_booking_reaching_the_lock_after_the_close_is_refused(): void
    {
        // The public page's own check already passed; the close lands before
        // the booking gets the lock.
        $data = $this->patientWebBooking();
        $this->closeDay();

        try {
            app(BookingService::class)->create($this->clinic, $data);
            $this->fail('The booking went through on a closed day.');
        } catch (ApiException $e) {
            $this->assertSame(ApiErrorCode::CLINIC_CLOSED_THAT_DAY, $e->errorCode);
        }

        $this->assertSame(0, Booking::count());
    }

    public function test_the_clinic_still_books_a_closed_day_through_the_same_service(): void
    {
        $this->closeDay();

        $data = new BookingData(
            patientId: null,
            patientName: 'فاطمة علي علي',
            phone: '+201012225521',
            age: null,
            whatsappOptIn: true,
            visitTypeId: $this->clinic->visitTypes()->firstOrFail()->id,
            date: self::DAY,
            startTime: $this->firstFreeSlot(),
        );

        app(BookingService::class)->create($this->clinic, $data, $this->secretary);

        $this->assertSame(1, Booking::count());
    }

    public function test_a_website_hold_reaching_the_lock_after_the_close_is_refused(): void
    {
        $this->closeDay();

        $this->expectException(ApiException::class);

        app(SlotHoldService::class)->hold(
            $this->clinic,
            $this->clinic->visitTypes()->selfBookable()->firstOrFail()->id,
            self::DAY,
            $this->firstFreeSlot(),
            BookingSource::PATIENT_WEB,
        );
    }

    public function test_the_calendar_flag_shows_only_on_a_working_day(): void
    {
        Sanctum::actingAs($this->secretary);

        $this->closeDay(self::NEXT);
        ClinicHoliday::factory()->create(['clinic_id' => $this->clinic->id, 'date' => self::NEXT]);

        // A day past NEXT: on SQLite a stored date reads back with a time, and
        // the calendar's holiday query would miss one on the range's last day.
        $days = collect($this->getJson(route('api.v1.bookings.calendar', ['from' => self::DAY, 'to' => '2026-09-06']))
            ->assertOk()
            ->json('data.days'))
            ->keyBy('date.value');

        $this->assertFalse($days[self::NEXT]['online_booking_closed']);
    }

    public function test_an_impossible_date_settles_on_one_day_for_list_and_switch(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(Queue::class)
            ->set('date', '2026-02-30')
            ->assertSet('date', '2026-03-02');
    }
}
