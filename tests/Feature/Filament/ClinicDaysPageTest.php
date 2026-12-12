<?php

namespace Tests\Feature\Filament;

use App\Enums\ClinicDayAction;
use App\Enums\DayOfWeek;
use App\Filament\Admin\Resources\Clinics\ClinicResource;
use App\Filament\Admin\Resources\Clinics\Pages\ManageClinicDays;
use App\Models\ClinicDayChange;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The «أيام العيادة» page in the admin panel — super admin only.
 */
class ClinicDaysPageTest extends TestCase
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

        $sunday = $this->clinic->scheduleFor(DayOfWeek::SUNDAY);
        $sunday->update(['is_open' => true]);
        $sunday->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);

        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin One']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function page(): Testable
    {
        $this->actingAs($this->admin, 'admin');

        return Livewire::test(ManageClinicDays::class, ['record' => $this->clinic->getRouteKey()]);
    }

    public function test_the_super_admin_opens_it_on_the_clinics_today(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(ClinicResource::getUrl('days', ['record' => $this->clinic]))
            ->assertOk()
            ->assertSee('data-clinic-day', escape: false)
            ->assertSee(__('clinic_days.state.off'))
            ->assertSee(__('clinic_days.actions.open'));
    }

    public function test_clinic_staff_cannot_open_it(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get(ClinicResource::getUrl('days', ['record' => $this->clinic]))
            ->assertForbidden();
    }

    public function test_opening_today_with_hours_and_the_log_shows_it(): void
    {
        $this->page()
            ->assertActionVisible('openDay')
            ->assertActionHidden('closeDay')
            ->callAction('openDay', data: ['periods' => [['start_time' => '17:00', 'end_time' => '21:00']]])
            ->assertHasNoActionErrors()
            ->assertNotified(__('clinic_days.actions.done'))
            ->assertSee(__('clinic_days.state.extra'))
            ->assertActionVisible('closeDay')
            ->assertCanSeeTableRecords(ClinicDayChange::all());

        $this->assertSame(ClinicDayAction::EXTRA_DAY_ADDED, ClinicDayChange::sole()->action);
        $this->assertSame($this->admin->id, ClinicDayChange::sole()->changed_by);
    }

    public function test_closing_a_working_day_and_its_online_booking(): void
    {
        $this->page()
            ->set('date', self::WORK_DAY)
            ->assertSee(__('clinic_days.state.works'))
            ->callAction('closeOnline')
            ->assertActionVisible('openOnline')
            ->callAction('closeDay', data: ['note' => 'سفر'])
            ->assertSee(__('clinic_days.state.holiday'));

        $this->assertSame(
            [ClinicDayAction::ONLINE_CLOSED, ClinicDayAction::HOLIDAY_ADDED],
            ClinicDayChange::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_only_the_switches_that_change_something_are_drawn(): void
    {
        $this->page()
            ->assertSeeHtml("mountAction('openDay'")
            ->assertDontSeeHtml("mountAction('closeDay'")
            ->assertDontSeeHtml("mountAction('closeOnline'")
            ->assertDontSeeHtml("mountAction('openOnline'")
            ->set('date', self::WORK_DAY)
            ->assertSeeHtml("mountAction('closeDay'")
            ->assertSeeHtml("mountAction('closeOnline'")
            ->assertDontSeeHtml("mountAction('openDay'")
            ->assertDontSeeHtml("mountAction('openOnline'");
    }

    public function test_a_past_day_offers_no_switches(): void
    {
        $this->page()
            ->set('date', '2026-08-30')
            ->assertSee(__('clinic_days.state.past'))
            ->assertActionHidden('closeDay')
            ->assertActionHidden('openDay');
    }

    public function test_bad_hours_are_reported_and_nothing_changes(): void
    {
        $this->page()
            ->callAction('openDay', data: ['periods' => [['start_time' => '21:00', 'end_time' => '02:00']]])
            ->assertNotified(__('clinic_days.errors.period_invalid'));

        $this->assertSame(0, ClinicDayChange::count());
    }
}
