<?php

namespace Tests\Feature\ClinicDays;

use App\Enums\ApiErrorCode;
use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use App\Enums\DayOfWeek;
use App\Exceptions\ApiException;
use App\Livewire\App\Queue;
use App\Models\Booking;
use App\Models\ClinicDayChange;
use App\Models\User;
use App\Services\V1\Booking\BookingDaysService;
use App\Services\V1\Booking\DayAvailability;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Clinic\ClinicDayService;
use App\Services\V1\Settings\HolidayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Opening and closing a clinic's single dates, and the log of every change
 * to them — from the admin panel and from the clinic's own screens.
 */
class ClinicDayServiceTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    /** A Saturday: the clinic is normally off. */
    private const OFF_DAY = '2026-09-05';

    /** A Sunday: the clinic works 09:00–13:00. */
    private const WORK_DAY = '2026-09-06';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::OFF_DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['booking_window_days' => 7, 'self_booking_enabled' => true, 'patient_booking_window_days' => 7]);

        $sunday = $this->clinic->scheduleFor(DayOfWeek::fromDate(Carbon::parse(self::WORK_DAY)));
        $sunday->update(['is_open' => true]);
        $sunday->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);

        $this->admin = User::factory()->superAdmin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function days(): ClinicDayService
    {
        return app(ClinicDayService::class);
    }

    private function availability(string $date): DayAvailability
    {
        $visitType = $this->clinic->visitTypes()->firstOrFail();

        return app(SlotAvailabilityService::class)->for($this->clinic, Carbon::parse($date, 'Africa/Cairo'), $visitType);
    }

    private function lastChange(): ClinicDayChange
    {
        return ClinicDayChange::query()->latest('id')->firstOrFail();
    }

    public function test_opening_a_normally_off_day_gives_it_its_own_hours(): void
    {
        $this->assertFalse($this->availability(self::OFF_DAY)->isOpen);

        $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, [
            ['start_time' => '17:00', 'end_time' => '20:00'],
        ]);

        $availability = $this->availability(self::OFF_DAY);
        $this->assertTrue($availability->isOpen);
        $this->assertSame('17:00', $availability->slots[0]->startAt->format('H:i'));

        $today = collect(app(BookingDaysService::class)->window($this->clinic))->first();
        $this->assertTrue($today['is_open']);

        // The weekly schedule is untouched: the next Saturday is still off.
        $this->assertFalse($this->clinic->scheduleFor(DayOfWeek::SATURDAY)->is_open);

        $change = $this->lastChange();
        $this->assertSame(ClinicDayAction::EXTRA_DAY_ADDED, $change->action);
        $this->assertSame(ClinicDayChangeSource::ADMIN, $change->source);
        $this->assertSame($this->admin->id, $change->changed_by);
        // Equal, not same: MySQL's JSON column hands the keys back in its own order.
        $this->assertEquals([['start_time' => '17:00', 'end_time' => '20:00']], $change->details['periods']);
    }

    public function test_the_calendar_shows_an_extra_day_open(): void
    {
        $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, [['start_time' => '17:00', 'end_time' => '20:00']]);

        Sanctum::actingAs($this->secretary);

        $day = collect($this->getJson(route('api.v1.bookings.calendar', ['from' => self::OFF_DAY, 'to' => self::OFF_DAY]))
            ->assertOk()
            ->json('data.days'))->first();

        $this->assertTrue($day['is_open']);
    }

    public function test_an_off_day_needs_hours_and_refuses_bad_ones(): void
    {
        foreach ([
            [],
            [['start_time' => '20:00', 'end_time' => '02:00']],
            [['start_time' => '10:00', 'end_time' => '13:00'], ['start_time' => '12:00', 'end_time' => '15:00']],
        ] as $periods) {
            try {
                $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, $periods);
                $this->fail('Bad hours were accepted.');
            } catch (ApiException $e) {
                $this->assertContains(($e->errorCode instanceof ApiErrorCode ? $e->errorCode->value : $e->errorCode), [ApiErrorCode::SCHEDULE_PERIOD_INVALID->value, ApiErrorCode::SCHEDULE_PERIOD_OVERLAP->value]);
            }
        }

        $this->assertSame(0, $this->clinic->extraDays()->count());
        $this->assertSame(0, ClinicDayChange::count());
    }

    public function test_closing_a_working_day_makes_it_a_holiday_and_keeps_its_bookings(): void
    {
        $booking = Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse(self::WORK_DAY.' 09:00', 'Africa/Cairo'))
            ->create();

        $this->days()->close($this->clinic, self::WORK_DAY, $this->admin, 'مؤتمر');

        $this->assertFalse($this->availability(self::WORK_DAY)->isOpen);
        $this->assertTrue($this->clinic->holidays()->whereDate('date', self::WORK_DAY)->exists());
        $this->assertNotNull($booking->fresh());
        $this->assertSame($booking->status, $booking->fresh()->status);

        $change = $this->lastChange();
        $this->assertSame(ClinicDayAction::HOLIDAY_ADDED, $change->action);
        $this->assertSame(ClinicDayChangeSource::ADMIN, $change->source);
        $this->assertSame(['note' => 'مؤتمر', 'bookings_count' => 1], $change->details);
    }

    public function test_closing_an_extra_day_removes_it(): void
    {
        $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, [['start_time' => '17:00', 'end_time' => '20:00']]);
        $this->days()->close($this->clinic, self::OFF_DAY, $this->admin);

        $this->assertFalse($this->availability(self::OFF_DAY)->isOpen);
        $this->assertSame(0, $this->clinic->extraDays()->count());
        // Not a holiday: the day is simply off again.
        $this->assertSame(0, $this->clinic->holidays()->count());
        $this->assertSame(ClinicDayAction::EXTRA_DAY_REMOVED, $this->lastChange()->action);
    }

    public function test_opening_a_holiday_on_a_working_day_removes_it(): void
    {
        $this->days()->close($this->clinic, self::WORK_DAY, $this->admin);
        $this->days()->open($this->clinic, self::WORK_DAY, $this->admin);

        $this->assertTrue($this->availability(self::WORK_DAY)->isOpen);
        $this->assertSame(ClinicDayAction::HOLIDAY_REMOVED, $this->lastChange()->action);
    }

    public function test_opening_a_holiday_on_an_off_day_removes_it_and_adds_the_hours(): void
    {
        app(HolidayService::class)->create($this->clinic, self::OFF_DAY, null);

        $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, [['start_time' => '10:00', 'end_time' => '12:00']]);

        $this->assertTrue($this->availability(self::OFF_DAY)->isOpen);
        $this->assertSame(
            [ClinicDayAction::HOLIDAY_ADDED, ClinicDayAction::HOLIDAY_REMOVED, ClinicDayAction::EXTRA_DAY_ADDED],
            ClinicDayChange::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_a_change_that_changes_nothing_is_refused_and_not_logged(): void
    {
        foreach ([
            fn () => $this->days()->close($this->clinic, self::OFF_DAY, $this->admin),
            fn () => $this->days()->open($this->clinic, self::WORK_DAY, $this->admin),
            fn () => $this->days()->openOnline($this->clinic, self::WORK_DAY, $this->admin),
        ] as $change) {
            try {
                $change();
                $this->fail('A change that changes nothing went through.');
            } catch (ApiException $e) {
                $this->assertSame(ApiErrorCode::CLINIC_DAY_NO_CHANGE->value, ($e->errorCode instanceof ApiErrorCode ? $e->errorCode->value : $e->errorCode));
            }
        }

        $this->assertSame(0, ClinicDayChange::count());
    }

    public function test_a_past_day_cannot_be_changed(): void
    {
        $this->expectException(ApiException::class);

        $this->days()->close($this->clinic, '2026-08-30', $this->admin);
    }

    public function test_online_booking_is_closed_and_opened_from_the_admin_panel(): void
    {
        $this->days()->closeOnline($this->clinic, self::WORK_DAY, $this->admin);
        $this->assertTrue($this->days()->state($this->clinic, self::WORK_DAY)['online_closed']);
        $this->assertSame(ClinicDayAction::ONLINE_CLOSED, $this->lastChange()->action);
        $this->assertSame(ClinicDayChangeSource::ADMIN, $this->lastChange()->source);

        $this->days()->openOnline($this->clinic, self::WORK_DAY, $this->admin);
        $this->assertFalse($this->days()->state($this->clinic, self::WORK_DAY)['online_closed']);
        $this->assertSame(ClinicDayAction::ONLINE_OPENED, $this->lastChange()->action);
    }

    public function test_the_clinics_own_changes_are_logged_with_who_and_where(): void
    {
        // The app: a holiday through the API.
        Sanctum::actingAs($this->owner);
        $this->postJson(route('api.v1.holidays.store'), ['date' => self::WORK_DAY])->assertCreated();

        $change = $this->lastChange();
        $this->assertSame(ClinicDayAction::HOLIDAY_ADDED, $change->action);
        $this->assertSame(ClinicDayChangeSource::CLINIC_APP, $change->source);
        $this->assertSame($this->owner->id, $change->changed_by);
    }

    public function test_the_queue_switch_is_logged_as_the_clinic_website(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(Queue::class, ['date' => self::WORK_DAY])
            ->set('date', self::WORK_DAY)
            ->call('closeOnline');

        $change = $this->lastChange();
        $this->assertSame(ClinicDayAction::ONLINE_CLOSED, $change->action);
        $this->assertSame(ClinicDayChangeSource::CLINIC_WEB, $change->source);
        $this->assertSame($this->secretary->id, $change->changed_by);
    }
}
