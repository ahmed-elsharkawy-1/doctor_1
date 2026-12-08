<?php

namespace Tests\Feature\Statistics;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\ClinicHoliday;
use App\Services\V1\Statistics\ClinicStatisticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Attendance and cancellations on the Clinic Statistics page: settled
 * bookings only, holidays left out, capacity from each day's actual hours.
 */
class AttendanceStatisticsTest extends TestCase
{
    use InteractsWithClinic;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();
        $this->clinic->update(['slot_step_minutes' => 10]);
        config(['clinic.statistics.min_sample' => 2]);
        Carbon::setTestNow(Carbon::parse('2026-11-30 14:00:00', 'Africa/Cairo'));
    }

    /** @return array<string, mixed> */
    private function attendance(string $from = '2026-11-01', string $to = '2026-11-30', ?Clinic $clinic = null): array
    {
        return app(ClinicStatisticsService::class)
            ->for($clinic ?? $this->clinic, Carbon::parse($from), Carbon::parse($to))
            ->attendance;
    }

    private function booking(string $start, BookingStatus $status, int $minutes = 10, ?Clinic $clinic = null): Booking
    {
        return Booking::factory()
            ->forClinic($clinic ?? $this->clinic)
            ->at(Carbon::parse($start), $minutes)
            ->create(['status' => $status]);
    }

    /** 17:00 – 18:00: two came, one cancelled, one did not show. */
    private function anEveningOnNovember3(): void
    {
        $this->booking('2026-11-03 17:00', BookingStatus::DONE);
        $this->booking('2026-11-03 17:10', BookingStatus::DONE);
        $this->booking('2026-11-03 17:20', BookingStatus::CANCELLED);
        $this->booking('2026-11-03 17:50', BookingStatus::NO_SHOW);
    }

    public function test_only_settled_bookings_are_counted(): void
    {
        $this->anEveningOnNovember3();
        $this->booking('2026-11-03 17:30', BookingStatus::BOOKED);
        $this->booking('2026-11-03 17:40', BookingStatus::ARRIVED);

        $a = $this->attendance();

        $this->assertSame('ok', $a['state']);
        $this->assertSame(2, $a['undecided']);
        $this->assertSame(4, $a['totals']['total']);
        $this->assertSame(2, $a['totals']['attended']);
        $this->assertSame(1, $a['totals']['cancelled']);
        $this->assertSame(1, $a['totals']['no_show']);
        $this->assertSame(50.0, $a['totals']['attended_pct']);
        $this->assertSame(25.0, $a['totals']['cancelled_pct']);
        $this->assertSame(25.0, $a['totals']['no_show_pct']);
        $this->assertSame(50.0, $a['totals']['lost_pct']);
    }

    /** From the first kept visit to the end of the last, in slots of the clinic's step. */
    public function test_capacity_comes_from_the_days_actual_hours(): void
    {
        $this->anEveningOnNovember3();

        $day = $this->attendance()['days'][0];

        $this->assertSame('2026-11-03', $day['date']);
        $this->assertSame(['17:00 – 18:00'], $day['hours']);
        $this->assertSame(6, $day['capacity']);
        $this->assertSame(33.3, $day['of_capacity']);
        $this->assertSame('low', $day['band']);
        $this->assertFalse($day['in_progress']);
    }

    public function test_without_a_slot_step_the_most_common_visit_length_is_used(): void
    {
        $this->clinic->update(['slot_step_minutes' => null]);
        $this->booking('2026-11-03 17:00', BookingStatus::DONE, 20);
        $this->booking('2026-11-03 17:20', BookingStatus::DONE, 20);
        $this->booking('2026-11-03 17:40', BookingStatus::DONE, 30);

        $a = $this->attendance();

        $this->assertSame(20, $a['slot_minutes']);
        // 17:00 – 18:10 is 70 minutes: three visits of twenty fit.
        $this->assertSame(3, $a['days'][0]['capacity']);
        $this->assertSame('full', $a['days'][0]['band']);
    }

    /** The doctor's travel: cancellations forced by her absence are not the patients'. */
    public function test_a_holiday_is_left_out(): void
    {
        $this->anEveningOnNovember3();
        ClinicHoliday::create(['clinic_id' => $this->clinic->id, 'date' => '2026-11-21']);
        $this->booking('2026-11-21 17:00', BookingStatus::CANCELLED);
        $this->booking('2026-11-21 17:10', BookingStatus::CANCELLED);

        $a = $this->attendance();

        $this->assertSame(['2026-11-21'], $a['closed_days']);
        $this->assertSame(1, $a['totals']['cancelled']);
        $this->assertCount(1, $a['days']);
    }

    public function test_months_say_which_days_they_cover(): void
    {
        $this->booking('2026-10-25 17:00', BookingStatus::DONE);
        $this->booking('2026-10-25 17:10', BookingStatus::CANCELLED);
        $this->anEveningOnNovember3();

        $months = $this->attendance('2026-10-24', '2026-11-15')['months'];

        $this->assertSame(['2026-10', '2026-11'], array_column($months, 'month'));
        $this->assertSame([24, 31], [$months[0]['first_day'], $months[0]['last_day']]);
        $this->assertTrue($months[0]['starts_late']);
        $this->assertSame([1, 15], [$months[1]['first_day'], $months[1]['last_day']]);
        $this->assertTrue($months[1]['partial']);
        $this->assertSame(50.0, $months[0]['cancelled_pct']);
        $this->assertSame(25.0, $months[1]['cancelled_pct']);
    }

    public function test_today_is_marked_as_not_over(): void
    {
        $this->booking('2026-11-30 10:00', BookingStatus::DONE);
        $this->booking('2026-11-30 10:10', BookingStatus::DONE);

        $this->assertTrue($this->attendance()['days'][0]['in_progress']);
    }

    public function test_too_few_bookings_show_no_percentages(): void
    {
        config(['clinic.statistics.min_sample' => 20]);
        $this->anEveningOnNovember3();

        $a = $this->attendance();

        $this->assertSame('insufficient', $a['state']);
        $this->assertNull($a['totals']['attended_pct']);
        $this->assertNull($a['totals']['of_capacity']);
        $this->assertSame(2, $a['totals']['attended']);
    }

    public function test_another_clinics_bookings_are_not_counted(): void
    {
        $this->anEveningOnNovember3();
        $other = Clinic::factory()->create();
        $this->booking('2026-11-03 17:00', BookingStatus::CANCELLED, 10, $other);

        $this->assertSame(1, $this->attendance()['totals']['cancelled']);
    }

    public function test_an_empty_range_has_no_data(): void
    {
        $this->assertSame('no_data', $this->attendance()['state']);
    }

    public function test_the_csv_carries_the_totals_and_each_month(): void
    {
        $this->anEveningOnNovember3();

        $rows = app(ClinicStatisticsService::class)
            ->for($this->clinic, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))
            ->csvRows();

        $attendance = array_values(array_filter($rows, fn (array $row) => $row[3] === __('statistics.attendance.title')));

        // 13 measures for the range, then 13 for its one month.
        $this->assertCount(26, $attendance);
        $rate = array_values(array_filter($attendance, fn (array $row) => $row[4] === __('statistics.attendance.measures.attended_pct')));
        $this->assertSame(['2026-11-01', '2026-11-30', '50', '4'], [$rate[0][1], $rate[0][2], $rate[0][5], $rate[0][6]]);
    }

    /** A morning and an evening are two stretches; the afternoon between is not room. */
    public function test_a_break_between_shifts_is_not_counted_as_room(): void
    {
        $this->booking('2026-11-03 10:00', BookingStatus::DONE);
        $this->booking('2026-11-03 10:10', BookingStatus::DONE);
        $this->booking('2026-11-03 17:00', BookingStatus::DONE);
        $this->booking('2026-11-03 17:10', BookingStatus::NO_SHOW);

        $day = $this->attendance()['days'][0];

        $this->assertSame(['10:00 – 10:20', '17:00 – 17:20'], $day['hours']);
        $this->assertSame(4, $day['capacity']);
    }
}
