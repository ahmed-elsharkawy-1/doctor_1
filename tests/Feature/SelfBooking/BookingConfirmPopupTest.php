<?php

namespace Tests\Feature\SelfBooking;

use App\Enums\BookingConfirmVersion;
use App\Enums\DayOfWeek;
use App\Livewire\Patient\BookVisit;
use App\Models\Booking;
use App\Models\SlotHold;
use App\Services\Messaging\OtpSender;
use App\Services\V1\Booking\SlotAvailabilityService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\Support\RecordingOtpSender;
use Tests\TestCase;

/**
 * The popup before a patient books themselves, and its two versions.
 *
 * Version A (reminder_ahead): the visit-day WhatsApp reminder is still to
 * come, and the patient confirms or cancels from it. Version B
 * (confirms_now): it will not come. The popup is wording only — either
 * version books the same ordinary booking, never attendance-confirmed.
 *
 * The clinic here opens 09:00–13:00, so its reminder goes out at 08:00
 * (Clinic::dailyReminderAt: six hours before opening, never before 08:00).
 */
class BookingConfirmPopupTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const TODAY = '2026-09-03';

    private const TOMORROW = '2026-09-04';

    private const PHONE = '01012225521';

    private RecordingOtpSender $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('07:00');

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);

        $this->clinic->update([
            'slug' => 'dr-sara',
            'phone' => '01001234500',
            'self_booking_enabled' => true,
            'booking_window_days' => 7,
            'patient_booking_window_days' => 3,
            'reminder_time' => '11:00',
            'daily_reminder_enabled' => true,
            // Only the clock decides in these tests; the minimum-hours and
            // cutoff rules are the reminder job's own, tested with it.
            'daily_reminder_min_hours' => 0,
            'whatsapp_cancel_cutoff_minutes' => 0,
        ]);

        foreach ([self::TODAY, self::TOMORROW] as $date) {
            $schedule = $this->clinic->scheduleFor(DayOfWeek::fromDate(Carbon::parse($date)));
            $schedule->update(['is_open' => true]);
            $schedule->periods()->delete();
            $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);
        }

        $this->sender = new RecordingOtpSender;
        $this->app->instance(OtpSender::class, $this->sender);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_reminder_goes_out_at_eight_on_these_days(): void
    {
        $this->assertSame(
            '08:00',
            $this->clinic->fresh()->dailyReminderAt(Carbon::parse(self::TODAY, 'Africa/Cairo'))->format('H:i'),
        );
    }

    // 1
    public function test_an_appointment_tomorrow_shows_version_a_and_is_not_confirmed(): void
    {
        // Today's reminder is long gone; tomorrow's is still to come.
        $this->at('10:00');

        $page = $this->pickSlot(self::TOMORROW)
            ->call('openConfirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::REMINDER_AHEAD->value)
            ->assertSee('غيابك هيقفل الحجز أونلاين')
            ->assertSee('هحضر، أكّد الحجز')
            ->assertSee('الموعد تقريبي، وممكن يتأخر حسب الحالات اللي قبلك.')
            ->assertSee('رجوع');

        $page->call('confirm')->assertSet('failed', false)->assertViewHas('stage', 'done');

        $this->assertNotConfirmed(Booking::sole());
    }

    // 2
    public function test_an_appointment_today_booked_before_the_reminder_shows_version_a(): void
    {
        $this->at('07:30');

        $this->pickSlot(self::TODAY)
            ->call('openConfirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::REMINDER_AHEAD->value)
            ->call('confirm')
            ->assertViewHas('stage', 'done');

        $this->assertNotConfirmed(Booking::sole());
    }

    // 3
    public function test_an_appointment_today_booked_after_the_reminder_shows_version_b(): void
    {
        $this->at('08:30');

        $this->pickSlot(self::TODAY)
            ->call('openConfirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::CONFIRMS_NOW->value)
            ->assertSee('الغياب يمنعك من الحجز')
            ->assertSee('لو ما حضرتش أو لغيت متأخر بعد تأكيد الحضور، هيبقى الحجز بعد كده بالحضور للعيادة بس.')
            ->assertSee('تأكيد الحجز')
            ->assertSee('الموعد تقريبي، وممكن يتأخر حسب الحالات اللي قبلك.')
            ->assertDontSee('غيابك هيقفل الحجز أونلاين')
            ->call('confirm')
            ->assertViewHas('stage', 'done');

        $this->assertNotConfirmed(Booking::sole());
    }

    // 4
    public function test_a_popup_opened_before_the_cutoff_and_confirmed_after_it_is_handled_as_version_b(): void
    {
        $this->at('07:59');

        $page = $this->pickSlot(self::TODAY)
            ->call('openConfirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::REMINDER_AHEAD->value);

        $this->at('08:01');

        // Nothing is booked on terms the patient was not shown: the popup
        // turns to Version B, the slot still held for them.
        $page->call('confirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::CONFIRMS_NOW->value)
            ->assertSee('الغياب يمنعك من الحجز')
            ->assertViewHas('stage', 'appointment');

        $this->assertSame(0, Booking::count());
        $this->assertSame(1, SlotHold::count());

        $page->call('confirm')->assertViewHas('stage', 'done');

        $this->assertNotConfirmed(Booking::sole());
    }

    /** No reminder will come at all, so there is nothing to confirm from. */
    public function test_a_clinic_without_the_morning_reminder_shows_version_b(): void
    {
        $this->clinic->update(['daily_reminder_enabled' => false]);

        $this->pickSlot(self::TOMORROW)
            ->call('openConfirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::CONFIRMS_NOW->value)
            ->call('confirm');

        $this->assertNotConfirmed(Booking::sole());
    }

    public function test_back_closes_the_popup_and_cancels_nothing(): void
    {
        $page = $this->pickSlot(self::TODAY)
            ->call('openConfirm')
            ->call('closeConfirm')
            ->assertSet('confirmVersion', null)
            ->assertDontSee('غيابك هيقفل الحجز أونلاين')
            ->assertViewHas('stage', 'appointment');

        $this->assertSame(0, Booking::count());
        // The slot is still theirs.
        $this->assertSame(1, SlotHold::count());
        $this->assertNotNull($page->get('startTime'));
    }

    /** A version edited in the browser can only re-show the popup. */
    public function test_a_tampered_version_books_nothing_and_shows_the_real_one(): void
    {
        $this->at('07:30');

        $this->pickSlot(self::TODAY)
            ->call('openConfirm')
            ->set('confirmVersion', BookingConfirmVersion::CONFIRMS_NOW->value)
            ->call('confirm')
            ->assertSet('confirmVersion', BookingConfirmVersion::REMINDER_AHEAD->value);

        $this->assertSame(0, Booking::count());
    }

    private function at(string $time, string $day = self::TODAY): void
    {
        Carbon::setTestNow(Carbon::parse("{$day} {$time}:00", 'Africa/Cairo'));
    }

    private function pickSlot(string $date): Testable
    {
        return Livewire::test(BookVisit::class, ['slug' => $this->clinic->slug])
            ->call('start')
            ->set('name', 'فاطمة عبد الرحمن')
            ->set('phone', self::PHONE)
            ->call('sendCode')
            ->set('code', $this->sender->lastCode())
            ->call('verifyCode')
            ->call('selectDay', $date)
            ->call('selectSlot', $this->firstFreeSlot($date))
            ->assertSet('failed', false);
    }

    private function firstFreeSlot(string $date): string
    {
        $visitType = $this->clinic->visitTypes()->selfBookable()->firstOrFail();

        $availability = app(SlotAvailabilityService::class)->for(
            $this->clinic->fresh(),
            Carbon::parse($date, $this->clinic->timezone),
            $visitType,
        );

        foreach ($availability->slots as $slot) {
            if ($slot->isAvailable) {
                return $slot->startAt->format('H:i');
            }
        }

        $this->fail("The clinic has no free slot on {$date}.");
    }

    private function assertNotConfirmed(Booking $booking): void
    {
        $this->assertNull($booking->patient_response);
        $this->assertNull($booking->patient_response_source);
    }
}
