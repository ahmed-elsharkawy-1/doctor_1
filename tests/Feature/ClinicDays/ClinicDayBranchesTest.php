<?php

namespace Tests\Feature\ClinicDays;

use App\Enums\ClinicDayAction;
use App\Enums\DayOfWeek;
use App\Filament\Admin\Resources\Clinics\Pages\ManageClinicDays;
use App\Livewire\App\Queue;
use App\Models\Branch;
use App\Models\ClinicDayChange;
use App\Models\ClinicHoliday;
use App\Models\User;
use App\Services\V1\Booking\OnlineClosedDayService;
use App\Services\V1\Booking\PatientBookingService;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Branches\ActiveBranch;
use App\Services\V1\Clinic\ClinicDayService;
use App\Services\V1\Settings\HolidayService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * A clinic's days with two branches: the super admin opens and closes one
 * branch on a date, the other keeps its own day, and the log names the branch.
 */
class ClinicDayBranchesTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    /** A Saturday: neither branch works. */
    private const OFF_DAY = '2026-09-05';

    /** A Sunday: both branches work 09:00–13:00. */
    private const WORK_DAY = '2026-09-06';

    private Branch $tura;

    private Branch $gedeila;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::OFF_DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['booking_window_days' => 7]);

        $this->tura = $this->clinic->firstBranch();
        $this->gedeila = Branch::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'عيادة جديلة']);

        foreach ([$this->tura, $this->gedeila] as $branch) {
            // A factory branch has no week yet: Sunday is made here.
            $sunday = $branch->schedules()->updateOrCreate(
                ['day_of_week' => DayOfWeek::SUNDAY->value],
                ['clinic_id' => $this->clinic->id, 'is_open' => true],
            );
            $sunday->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);
        }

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

    private function isOpen(Branch $branch, string $date): bool
    {
        return app(SlotAvailabilityService::class)
            ->for($this->clinic, Carbon::parse($date, 'Africa/Cairo'), $this->clinic->visitTypes()->firstOrFail(), branch: $branch)
            ->isOpen;
    }

    public function test_an_extra_day_opens_one_branch_only(): void
    {
        $this->days()->open($this->clinic, self::OFF_DAY, $this->admin, [['start_time' => '17:00', 'end_time' => '20:00']], $this->gedeila);

        $this->assertTrue($this->isOpen($this->gedeila, self::OFF_DAY));
        $this->assertFalse($this->isOpen($this->tura, self::OFF_DAY));
        $this->assertSame($this->gedeila->id, ClinicDayChange::sole()->branch_id);
    }

    public function test_closing_one_branch_leaves_the_other_open(): void
    {
        $this->days()->close($this->clinic, self::WORK_DAY, $this->admin, branch: $this->gedeila);

        $this->assertFalse($this->isOpen($this->gedeila, self::WORK_DAY));
        $this->assertTrue($this->isOpen($this->tura, self::WORK_DAY));
        $this->assertSame($this->gedeila->id, ClinicHoliday::query()->sole()->branch_id);

        $change = ClinicDayChange::sole();
        $this->assertSame(ClinicDayAction::HOLIDAY_ADDED, $change->action);
        $this->assertSame($this->gedeila->id, $change->branch_id);
        $this->assertSame($this->admin->id, $change->changed_by);
    }

    public function test_opening_one_branch_on_a_holiday_for_every_branch_keeps_the_others_closed(): void
    {
        app(HolidayService::class)->create($this->clinic, self::WORK_DAY, 'عيد', actor: $this->owner);
        $this->assertTrue($this->days()->state($this->clinic, self::WORK_DAY, $this->tura)['holiday_for_all']);

        $this->days()->open($this->clinic, self::WORK_DAY, $this->admin, branch: $this->tura);

        $this->assertTrue($this->isOpen($this->tura, self::WORK_DAY));
        $this->assertFalse($this->isOpen($this->gedeila, self::WORK_DAY));
        $this->assertSame($this->gedeila->id, ClinicHoliday::query()->sole()->branch_id);
        $this->assertSame('عيد', ClinicHoliday::query()->sole()->note);

        $removed = ClinicDayChange::query()->latest('id')->first();
        $this->assertSame(ClinicDayAction::HOLIDAY_REMOVED, $removed->action);
        $this->assertSame($this->tura->id, $removed->branch_id);
    }

    public function test_a_holiday_range_from_the_clinic_logs_each_date_and_branch(): void
    {
        $first = app(HolidayService::class)->create(
            $this->clinic, '2026-09-06', null, endDate: '2026-09-07', branchIds: [$this->gedeila->id], actor: $this->owner,
        );

        $this->assertSame(
            [['2026-09-06', $this->gedeila->id], ['2026-09-07', $this->gedeila->id]],
            ClinicDayChange::query()->orderBy('id')->get()->map(fn ($c) => [$c->date->toDateString(), $c->branch_id])->all(),
        );

        app(HolidayService::class)->delete($this->clinic, $first->id, $this->owner);

        $this->assertSame(2, ClinicDayChange::query()->where('action', ClinicDayAction::HOLIDAY_REMOVED)->count());
    }

    public function test_the_page_picks_a_branch_and_the_log_names_it(): void
    {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin, 'admin');

        Livewire::test(ManageClinicDays::class, ['record' => $this->clinic->getRouteKey()])
            ->assertSeeHtml('data-branch-picker')
            ->set('branchId', $this->gedeila->id)
            ->set('date', self::WORK_DAY)
            ->callAction('closeDay')
            ->assertSee(__('clinic_days.state.holiday'))
            ->set('branchId', $this->tura->id)
            ->assertSee(__('clinic_days.state.works'))
            ->assertSee('عيادة جديلة');

        $this->assertSame($this->gedeila->id, ClinicHoliday::query()->sole()->branch_id);
    }

    public function test_website_booking_closes_at_one_branch_only(): void
    {
        $this->clinic->update(['self_booking_enabled' => true, 'patient_booking_window_days' => 7]);
        $visitType = $this->clinic->visitTypes()->firstOrFail();
        $patientPage = app(PatientBookingService::class);

        $this->days()->closeOnline($this->clinic, self::WORK_DAY, $this->admin, $this->gedeila);

        $this->assertTrue($this->days()->state($this->clinic, self::WORK_DAY, $this->gedeila)['online_closed']);
        $this->assertFalse($this->days()->state($this->clinic, self::WORK_DAY, $this->tura)['online_closed']);
        $this->assertNull($patientPage->availability($this->clinic, $visitType, self::WORK_DAY, branch: $this->gedeila));
        $this->assertNotNull($patientPage->availability($this->clinic, $visitType, self::WORK_DAY, branch: $this->tura));

        $change = ClinicDayChange::sole();
        $this->assertSame(ClinicDayAction::ONLINE_CLOSED, $change->action);
        $this->assertSame($this->gedeila->id, $change->branch_id);

        $this->days()->openOnline($this->clinic, self::WORK_DAY, $this->admin, $this->gedeila);
        $this->assertFalse($this->days()->state($this->clinic, self::WORK_DAY, $this->gedeila)['online_closed']);
    }

    public function test_the_api_closes_website_booking_at_the_branch_of_the_call(): void
    {
        Sanctum::actingAs($this->owner);

        $this->withHeader('X-Branch-Id', (string) $this->gedeila->id)
            ->putJson(route('api.v1.online-closed-days.update', ['date' => self::WORK_DAY]), ['closed' => true])
            ->assertOk()
            ->assertJsonPath('data.branch_id', $this->gedeila->id);

        $calendar = fn (Branch $branch) => collect($this->withHeader('X-Branch-Id', (string) $branch->id)
            ->getJson(route('api.v1.bookings.calendar', ['from' => self::WORK_DAY, 'to' => self::WORK_DAY]))
            ->assertOk()
            ->json('data.days'))->first()['online_booking_closed'];

        $this->assertTrue($calendar($this->gedeila));
        $this->assertFalse($calendar($this->tura));
    }

    public function test_the_queue_switch_follows_the_branch_on_screen(): void
    {
        $this->clinic->update(['self_booking_enabled' => true, 'patient_booking_window_days' => 7]);

        // Only the second branch works on Saturdays, and only the first one
        // is on holiday on Sunday.
        $saturday = $this->gedeila->schedules()->updateOrCreate(
            ['day_of_week' => DayOfWeek::SATURDAY->value],
            ['clinic_id' => $this->clinic->id, 'is_open' => true],
        );
        $saturday->periods()->create(['start_time' => '17:00', 'end_time' => '21:00']);
        app(HolidayService::class)->create($this->clinic, self::WORK_DAY, null, branchIds: [$this->tura->id], actor: $this->owner);

        $this->actingAs($this->owner);
        $queue = fn (Branch $branch, string $date) => Livewire::withQueryParams(['date' => $date])
            ->test(Queue::class)
            ->set('date', $date);

        session([ActiveBranch::SESSION_KEY => $this->gedeila->id]);
        $queue($this->gedeila, self::OFF_DAY)->assertSeeHtml('data-online-switch')
            ->call('closeOnline');
        $queue($this->gedeila, self::WORK_DAY)->assertSeeHtml('data-online-switch');

        session([ActiveBranch::SESSION_KEY => $this->tura->id]);
        $queue($this->tura, self::OFF_DAY)->assertDontSeeHtml('data-online-switch');
        $queue($this->tura, self::WORK_DAY)->assertDontSeeHtml('data-online-switch');

        // The switch closed the branch on screen only.
        $this->assertTrue(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::OFF_DAY, $this->gedeila));
        $this->assertFalse(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::OFF_DAY, $this->tura));
    }

    public function test_closing_with_no_branch_closes_every_branch(): void
    {
        app(OnlineClosedDayService::class)->close($this->clinic, self::WORK_DAY, $this->owner);

        $this->assertTrue(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::WORK_DAY, $this->tura));
        $this->assertTrue(app(OnlineClosedDayService::class)->isClosed($this->clinic, self::WORK_DAY, $this->gedeila));
        $this->assertSame(2, ClinicDayChange::query()->where('action', ClinicDayAction::ONLINE_CLOSED)->count());
    }

    public function test_another_clinics_branch_is_never_used(): void
    {
        $foreign = Branch::factory()->create(['clinic_id' => $this->otherClinic()->id]);

        $this->days()->close($this->clinic, self::WORK_DAY, $this->admin, branch: $foreign);

        // Fell back to this clinic's first branch.
        $this->assertSame($this->tura->id, ClinicHoliday::query()->sole()->branch_id);
    }
}
