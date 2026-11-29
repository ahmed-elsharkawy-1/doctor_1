<?php

namespace Tests\Feature\Clinic;

use App\DTOs\V1\Branches\BranchData;
use App\DTOs\V1\Settings\ScheduleDayData;
use App\Enums\BookingStatus;
use App\Enums\DayOfWeek;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\OutboundMessage;
use App\Models\User;
use App\Services\Reports\ReportPeriod;
use App\Services\V1\Branches\BranchService;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use App\Services\V1\Reports\ClinicPeriodReportService;
use App\Services\V1\Settings\ScheduleService;
use App\Services\V1\Statistics\ClinicStatisticsService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Found reviewing the merge into develop (#28): code from before branches
 * that still read the clinic as one place. Saturday 2026-12-05.
 */
class BranchReviewFixesTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const SATURDAY = '2026-12-05';

    private Branch $gedeila;

    private Branch $tura;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('07:00');
        config(['clinic.branches.multi_enabled' => true]);
        Queue::fake();

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);
        $this->clinic->update([
            'reminder_time' => '11:00',
            'daily_reminder_enabled' => true,
            'daily_reminder_min_hours' => 0,
        ]);

        $this->gedeila = $this->clinic->firstBranch();
        $this->tura = app(BranchService::class)->create($this->clinic, new BranchData('عيادة الترعة', 'الترعة', 31.1, 31.4, null), $this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $time, string $day = self::SATURDAY): void
    {
        Carbon::setTestNow(Carbon::parse("{$day} {$time}:00", 'Africa/Cairo'));
    }

    private function hours(Branch $branch, ?string $from, ?string $to): void
    {
        app(ScheduleService::class)->updateDay($branch, ScheduleDayData::fromArray(DayOfWeek::SATURDAY, [
            'is_open' => $from !== null,
            'periods' => $from === null ? [] : [['start_time' => $from, 'end_time' => $to]],
        ]));
    }

    private function bookingAt(Branch $branch, string $time): Booking
    {
        return Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse(self::SATURDAY.' '.$time, 'Africa/Cairo'))
            ->create(['branch_id' => $branch->id]);
    }

    private function remindedIds(): array
    {
        return OutboundMessage::where('template_key', WhatsAppMessagingService::DAILY_REMINDER_KEY)->pluck('booking_id')->all();
    }

    public function test_a_team_member_cannot_message_or_cancel_another_branchs_booking(): void
    {
        $this->hours($this->gedeila, '13:00', '16:00');
        $theirs = $this->bookingAt($this->gedeila, '14:00');
        $member = User::factory()->secretary()->inClinic($this->clinic)->atBranches($this->tura)->create();
        Sanctum::actingAs($member);

        $this->withHeader('X-Branch-Id', (string) $this->tura->id)
            ->postJson(route('api.v1.bookings.message', $theirs->id), ['template_key' => WhatsAppMessagingService::CANCELS_THE_DAY_KEY])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'BOOKING_NOT_FOUND');

        $this->assertSame(BookingStatus::BOOKED, $theirs->fresh()->status);
        $this->assertSame(0, OutboundMessage::query()->count());
    }

    public function test_a_holiday_at_one_branch_leaves_the_others_reminders(): void
    {
        $this->hours($this->gedeila, '13:00', '16:00');
        $this->hours($this->tura, '17:00', '20:00');
        $closed = $this->bookingAt($this->gedeila, '14:00');
        $open = $this->bookingAt($this->tura, '18:00');
        $this->clinic->holidays()->create(['date' => self::SATURDAY, 'branch_id' => $this->gedeila->id]);

        $this->at('11:00');
        $this->artisan('clinic:send-daily-reminders')->assertSuccessful();

        $this->assertSame([$open->id], $this->remindedIds());
        $this->assertNotContains($closed->id, $this->remindedIds());
    }

    public function test_a_holiday_for_every_branch_still_stops_them_all(): void
    {
        $this->hours($this->tura, '17:00', '20:00');
        $this->bookingAt($this->tura, '18:00');
        $this->clinic->holidays()->create(['date' => self::SATURDAY, 'branch_id' => null]);

        $this->at('11:00');
        $this->artisan('clinic:send-daily-reminders')->assertSuccessful();

        $this->assertSame([], $this->remindedIds());
    }

    public function test_the_reminder_time_follows_the_branch_that_opens_first(): void
    {
        // The first branch is closed on Saturday; Al-Tur'a opens at 09:00,
        // so 11:00 would be too late for its morning.
        $this->hours($this->gedeila, null, null);
        $this->hours($this->tura, '09:00', '13:00');
        $booking = $this->bookingAt($this->tura, '10:00');

        $this->at('08:00');
        $this->artisan('clinic:send-daily-reminders')->assertSuccessful();

        $this->assertSame([$booking->id], $this->remindedIds());
    }

    public function test_the_doctors_report_reads_a_day_across_branches(): void
    {
        $this->hours($this->gedeila, '13:00', '16:00');
        $report = fn () => app(ClinicPeriodReportService::class)->for($this->clinic, ReportPeriod::forDay(Carbon::parse(self::SATURDAY)))->dayStatus['kind'];

        // A new branch is closed every day: the clinic is still open.
        $this->assertSame('open', $report());

        // A holiday at that branch alone: still open.
        $this->clinic->holidays()->create(['date' => self::SATURDAY, 'branch_id' => $this->tura->id]);
        $this->assertSame('open', $report());

        // One at the branch that opens: the day is a holiday.
        $this->clinic->holidays()->create(['date' => self::SATURDAY, 'branch_id' => $this->gedeila->id]);
        $this->assertSame('holiday', $report());
    }

    public function test_a_booking_made_in_another_branchs_hours_is_not_outside_hours(): void
    {
        $this->hours($this->gedeila, '13:00', '16:00');
        $this->hours($this->tura, '17:00', '20:00');

        // Made at 14:00, in Gedeila's hours though Al-Tur'a is closed.
        $this->at('14:00');
        $this->bookingAt($this->tura, '17:00');
        // Made at 18:00, in Al-Tur'a's hours though Gedeila has closed.
        $this->at('18:00');
        $this->bookingAt($this->gedeila, '13:30');
        // Made at 22:00, with every branch closed.
        $this->at('22:00');
        $this->bookingAt($this->tura, '17:30');

        $card = app(ClinicStatisticsService::class)
            ->for($this->clinic, Carbon::parse(self::SATURDAY), Carbon::parse(self::SATURDAY))
            ->cards['outside_hours'];

        $this->assertSame(1, $card['outside_hours']);
        $this->assertSame(0, $card['on_holidays']);
    }
}
