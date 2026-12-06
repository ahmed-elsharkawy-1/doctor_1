<?php

namespace Tests\Feature\Filament;

use App\DTOs\V1\Branches\BranchData;
use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ReviewRating;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Doctor\Pages\Auth\Login;
use App\Filament\Doctor\Widgets\BookingsOverview;
use App\Filament\Doctor\Widgets\OperationsOverview;
use App\Filament\Doctor\Widgets\PatientsOverview;
use App\Filament\Doctor\Widgets\RevenueOverview;
use App\Filament\Doctor\Widgets\SideBySide;
use App\Filament\Doctor\Widgets\VisitsChart;
use App\Models\Booking;
use App\Models\BookingReview;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\V1\Branches\BranchService;
use App\Services\V1\Dashboard\DoctorDashboardService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The doctor's dashboard: a Filament panel only the clinic's owner opens,
 * showing their own clinic across its branches.
 */
class DoctorDashboardTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Branch $gedeila;

    private Branch $tura;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Africa/Cairo'));
        config(['clinic.branches.multi_enabled' => true]);

        $this->setUpClinic();
        $this->gedeila = $this->clinic->firstBranch();
        $this->tura = app(BranchService::class)->create($this->clinic, new BranchData('عيادة الترعة', 'الترعة', 31.1, 31.4, null), $this->owner);

        Filament::setCurrentPanel('doctor');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function visit(Branch $branch, string $at, BookingStatus $status = BookingStatus::DONE, float $price = 200): Booking
    {
        return Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse($at, 'Africa/Cairo'))
            ->create([
                'branch_id' => $branch->id,
                'patient_id' => Patient::factory()->create(['clinic_id' => $this->clinic->id])->id,
                'status' => $status,
                'price' => $price,
                'cancel_reason' => $status === BookingStatus::CANCELLED ? CancelReason::EMERGENCY : null,
            ]);
    }

    public function test_only_the_owner_opens_the_dashboard(): void
    {
        $this->get('/doctor')->assertRedirect('/doctor/login');

        $this->actingAs($this->owner, 'doctor')->get('/doctor')->assertOk()->assertSee($this->clinic->name);

        $this->actingAs($this->secretary, 'doctor')->get('/doctor')->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create(), 'doctor')->get('/doctor')->assertForbidden();
    }

    public function test_an_inactive_clinic_or_account_is_kept_out(): void
    {
        $this->clinic->update(['is_active' => false]);
        $this->actingAs($this->owner->fresh(), 'doctor')->get('/doctor')->assertForbidden();

        $this->clinic->update(['is_active' => true]);
        $this->owner->update(['is_active' => false]);
        $this->actingAs($this->owner->fresh(), 'doctor')->get('/doctor')->assertForbidden();
    }

    public function test_the_numbers_are_the_clinics_across_its_branches_or_one(): void
    {
        $this->visit($this->gedeila, '2026-12-02 13:00', price: 300);
        $this->visit($this->gedeila, '2026-12-03 13:00', BookingStatus::NO_SHOW);
        $this->visit($this->tura, '2026-12-04 17:00', price: 500);
        $this->visit($this->tura, '2026-12-05 17:00', BookingStatus::CANCELLED);
        // Another doctor's visit never counts.
        Booking::factory()->forClinic($this->otherClinic())->done()->at(Carbon::parse('2026-12-02 13:00'))->create();

        $service = app(DoctorDashboardService::class);
        $period = $service->period($this->clinic, 'this_month');

        $all = $service->bookings($this->clinic, $service->scope($this->clinic, null), $period);
        $this->assertSame([4, 2, 1, 1, 33.3], [$all['total'], $all['done'], $all['no_show'], $all['cancelled'], $all['no_show_rate']]);
        $this->assertSame(800.0, $service->revenue($this->clinic, null, $period)['total']);

        $tura = $service->scope($this->clinic, (string) $this->tura->id);
        $this->assertSame([$this->tura->id], $tura);
        $this->assertSame(500.0, $service->revenue($this->clinic, $tura, $period)['total']);
        $this->assertSame(1, $service->operations($this->clinic, $tura, $period)['emergency_cancelled']);
    }

    public function test_a_branch_from_another_clinic_falls_back_to_all(): void
    {
        $foreign = $this->otherClinic()->firstBranch();

        $this->assertNull(app(DoctorDashboardService::class)->scope($this->clinic, $foreign->id));
    }

    public function test_satisfaction_counts_the_periods_reviews(): void
    {
        foreach ([ReviewRating::VERY_GOOD, ReviewRating::GOOD, ReviewRating::BAD, ReviewRating::VERY_GOOD] as $i => $rating) {
            $booking = $this->visit($i % 2 ? $this->tura : $this->gedeila, '2026-12-0'.($i + 2).' 13:00');
            BookingReview::create([
                'booking_id' => $booking->id,
                'clinic_id' => $this->clinic->id,
                'doctor_id' => $booking->doctor_id,
                'patient_id' => $booking->patient_id,
                'rating' => $rating,
                'submitted_at' => Carbon::parse('2026-12-10 10:00'),
            ]);
        }

        $service = app(DoctorDashboardService::class);
        $period = $service->period($this->clinic, 'this_month');

        $this->assertSame(75, $service->operations($this->clinic, null, $period)['satisfied_percent']);
        // Gedeila: very good and bad; Al-Tur'a: good and very good.
        $this->assertSame(50, $service->operations($this->clinic, [$this->gedeila->id], $period)['satisfied_percent']);
        $this->assertSame(100, $service->operations($this->clinic, [$this->tura->id], $period)['satisfied_percent']);
    }

    public function test_the_widgets_follow_the_filters(): void
    {
        $this->visit($this->gedeila, '2026-12-02 13:00');
        $this->visit($this->tura, '2026-12-04 17:00');
        $this->visit($this->tura, '2026-12-05 17:00');
        $this->actingAs($this->owner, 'doctor');

        $bookings = fn (array $filters) => (fn () => $this->getStats()[0]->getValue())->call(
            Livewire::test(BookingsOverview::class, ['pageFilters' => $filters])
                ->assertSee(__('doctor_panel.bookings.heading'))
                ->instance(),
        );

        $this->assertSame('2', $bookings(['period' => 'this_month', 'branch' => (string) $this->tura->id]));
        $this->assertSame('3', $bookings(['period' => 'this_month']));

        Livewire::test(SideBySide::class, ['pageFilters' => ['period' => 'this_month']])
            ->assertSee('عيادة الترعة')
            ->assertSee($this->gedeila->name);
    }

    public function test_one_branch_shows_no_branch_choice_or_comparison(): void
    {
        $this->tura->delete();
        $this->actingAs($this->owner, 'doctor');

        $this->assertFalse(SideBySide::canView());
        $this->get('/doctor')->assertOk()->assertDontSee(__('doctor_panel.filter.all_branches'));
    }

    public function test_doctor_is_not_a_clinic_address(): void
    {
        $this->assertContains(config('clinic.doctor_panel.path'), config('clinic.landing.reserved'));
    }

    public function test_every_widget_renders_with_data(): void
    {
        $this->visit($this->gedeila, '2026-12-02 13:00');
        $this->visit($this->tura, '2026-12-04 17:00', BookingStatus::NO_SHOW);
        $this->actingAs($this->owner, 'doctor');

        foreach ([
            BookingsOverview::class => 'doctor_panel.bookings.heading',
            VisitsChart::class => 'doctor_panel.chart.heading',
            RevenueOverview::class => 'doctor_panel.revenue.heading',
            PatientsOverview::class => 'doctor_panel.patients.heading',
            OperationsOverview::class => 'doctor_panel.operations.heading',
            SideBySide::class => 'doctor_panel.compare.branch_heading',
        ] as $widget => $heading) {
            foreach (['today', 'this_week', 'this_month', 'last_30_days', 'last_90_days'] as $period) {
                Livewire::test($widget, ['pageFilters' => ['period' => $period]])->assertOk()->assertSee(__($heading));
            }
        }
    }

    /*
    | A doctor with several clinics
    */

    private function secondClinic(): Clinic
    {
        $second = Clinic::factory()->create(['name' => 'عيادة المنصورة', 'is_active' => true]);
        $this->owner->clinics()->attach($second->id);

        return $second;
    }

    public function test_all_clinics_add_up_and_one_clinic_reads_alone(): void
    {
        $second = $this->secondClinic();
        $this->visit($this->gedeila, '2026-12-02 13:00', price: 300);
        $this->visit($this->tura, '2026-12-03 17:00', BookingStatus::NO_SHOW);
        Booking::factory()->forClinic($second)->done()->at(Carbon::parse('2026-12-04 13:00', 'Africa/Cairo'))->create(['price' => 450]);
        Booking::factory()->forClinic($second)->at(Carbon::parse('2026-12-05 13:00', 'Africa/Cairo'))->create(['status' => BookingStatus::NO_SHOW]);

        $service = app(DoctorDashboardService::class);
        $all = $service->selection($this->owner, null, null);
        $this->assertCount(2, $all);

        $bookings = $service->bookingsFor($all, 'this_month');
        // Worked out from the summed counts: 2 missed of 4 decided.
        $this->assertSame([4, 2, 2, 50.0], [$bookings['total'], $bookings['done'], $bookings['no_show'], $bookings['no_show_rate']]);
        $this->assertSame(750.0, $service->revenueFor($all, 'this_month')['total']);

        $onlySecond = $service->selection($this->owner, $second->id, null);
        $this->assertCount(1, $onlySecond);
        $this->assertSame(450.0, $service->revenueFor($onlySecond, 'this_month')['total']);

        // A branch is chosen within one clinic only.
        $tura = $service->selection($this->owner, $this->clinic->id, $this->tura->id);
        $this->assertSame([$this->tura->id], $tura[0]['branches']);
        $this->assertSame(0.0, $service->revenueFor($tura, 'this_month')['total']);
    }

    public function test_a_clinic_not_the_doctors_means_all_of_theirs(): void
    {
        $this->secondClinic();
        $foreign = $this->otherClinic();

        $this->assertCount(2, app(DoctorDashboardService::class)->selection($this->owner, $foreign->id, null));
    }

    public function test_several_clinics_compare_clinic_by_clinic(): void
    {
        $second = $this->secondClinic();
        $this->visit($this->gedeila, '2026-12-02 13:00', price: 300);
        Booking::factory()->forClinic($second)->done()->at(Carbon::parse('2026-12-04 13:00', 'Africa/Cairo'))->create(['price' => 450]);

        $comparison = app(DoctorDashboardService::class)->comparisonFor(app(DoctorDashboardService::class)->selection($this->owner, null, null), 'this_month');

        $this->assertSame('clinic', $comparison['by']);
        $this->assertSame([$this->clinic->name => 300.0, 'عيادة المنصورة' => 450.0], collect($comparison['rows'])->pluck('revenue', 'name')->all());

        $this->actingAs($this->owner, 'doctor');
        Livewire::test(SideBySide::class, ['pageFilters' => ['period' => 'this_month']])
            ->assertSee(__('doctor_panel.compare.clinic_heading'))
            ->assertSee('عيادة المنصورة');
    }

    public function test_the_dashboard_offers_the_clinics_and_opens_with_one_switched_off(): void
    {
        $second = $this->secondClinic();
        $this->actingAs($this->owner, 'doctor');

        $this->get('/doctor')->assertOk()
            ->assertSee(__('doctor_panel.all_clinics'))
            ->assertSee('عيادة المنصورة');

        // The first clinic switched off: the other still opens the dashboard.
        $this->clinic->update(['is_active' => false]);
        $this->app->forgetScopedInstances();
        $this->get('/doctor')->assertOk();
        $this->assertSame([$second->id], collect(app(DoctorDashboardService::class)->selection($this->owner->fresh(), null, null))->pluck('clinic.id')->all());
    }

    /*
    | Review fixes
    */

    public function test_no_widget_refreshes_itself(): void
    {
        $this->actingAs($this->owner, 'doctor')->get('/doctor')->assertOk()->assertDontSee('wire:poll', false);
    }

    public function test_a_clinic_the_login_works_at_but_does_not_own_is_left_out(): void
    {
        $staffAt = Clinic::factory()->create(['name' => 'عيادة زميل']);
        $this->owner->clinics()->attach($staffAt->id, ['is_owner' => false]);
        Booking::factory()->forClinic($staffAt)->done()->at(Carbon::parse('2026-12-04 13:00', 'Africa/Cairo'))->create(['price' => 999]);

        $service = app(DoctorDashboardService::class);

        $this->assertSame([$this->clinic->id], collect($service->selection($this->owner, null, null))->pluck('clinic.id')->all());
        $this->assertSame([$this->clinic->id], collect($service->selection($this->owner, $staffAt->id, null))->pluck('clinic.id')->all());
    }

    public function test_an_assistant_is_told_the_dashboard_is_the_owners(): void
    {
        $this->secretary->update(['password' => 'secret-password']);

        Livewire::test(Login::class)
            ->fillForm(['email' => $this->secretary->email, 'password' => 'secret-password'])
            ->call('authenticate')
            ->assertHasFormErrors(['email' => __('doctor_panel.login.owners_only')]);

        Livewire::test(Login::class)
            ->fillForm(['email' => $this->secretary->email, 'password' => 'wrong-password'])
            ->call('authenticate')
            ->assertHasFormErrors(['email' => __('filament-panels::auth/pages/login.messages.failed')]);
    }

    public function test_coming_up_counts_the_days_ahead(): void
    {
        $this->visit($this->gedeila, '2026-12-20 13:00', BookingStatus::BOOKED);
        $this->visit($this->gedeila, '2027-01-05 13:00', BookingStatus::BOOKED);
        $this->visit($this->gedeila, '2026-12-02 13:00', BookingStatus::BOOKED);

        $bookings = app(DoctorDashboardService::class)->bookingsFor(app(DoctorDashboardService::class)->selection($this->owner, null, null), 'this_month');

        $this->assertSame(2, $bookings['upcoming']);
    }

    public function test_a_clinic_with_nothing_before_is_left_out_of_the_change(): void
    {
        $second = $this->secondClinic();
        // The first clinic: 300 last month, 200 this month — down a third.
        $this->visit($this->gedeila, '2026-11-14 13:00', price: 300);
        $this->visit($this->gedeila, '2026-12-02 13:00', price: 200);
        // The second earned nothing last month.
        Booking::factory()->forClinic($second)->done()->at(Carbon::parse('2026-12-04 13:00', 'Africa/Cairo'))->create(['price' => 900]);

        $service = app(DoctorDashboardService::class);
        $revenue = $service->revenueFor($service->selection($this->owner, null, null), 'this_month');

        $this->assertSame(1100.0, $revenue['total']);
        $this->assertSame(-33.3, $revenue['change_percent']);
        $this->assertSame('down', $revenue['direction']);
        $this->assertSame([1, 2], [$revenue['compared'], $revenue['clinics']]);
    }

    public function test_the_return_rate_waits_until_someone_can_be_judged(): void
    {
        // A first visit this month: too recent to call either way.
        $this->visit($this->gedeila, '2026-12-14 13:00');

        $patients = app(DoctorDashboardService::class)->patientsFor(app(DoctorDashboardService::class)->selection($this->owner, null, null), 'this_month');

        $this->assertSame(1, $patients['cohort_size']);
        $this->assertNull($patients['return_rate']);
    }

    public function test_clinics_in_other_timezones_line_up_by_date(): void
    {
        $second = $this->secondClinic();
        $second->update(['timezone' => 'America/New_York']);
        $this->visit($this->gedeila, '2026-12-02 13:00');
        Booking::factory()->forClinic($second->fresh())->done()->at(Carbon::parse('2026-12-02 10:00', 'America/New_York'))->create();
        $this->app->forgetScopedInstances();

        $service = app(DoctorDashboardService::class);
        $daily = $service->dailyFor($service->selection($this->owner->fresh(), null, null), 'this_month');

        $this->assertSameSize($daily['labels'], $daily['done']);
        $this->assertSame(2, max($daily['done']));
    }

    public function test_one_page_load_stays_within_a_query_budget(): void
    {
        foreach ([$this->secondClinic(), $this->secondClinic()] as $clinic) {
            Booking::factory()->forClinic($clinic)->done()->at(Carbon::parse('2026-12-04 13:00', 'Africa/Cairo'))->create();
        }
        $this->visit($this->gedeila, '2026-12-02 13:00');
        $this->actingAs($this->owner, 'doctor');

        DB::enableQueryLog();
        $this->get('/doctor')->assertOk();
        $queries = count(DB::getQueryLog());

        // Three clinics, every widget: was about 180 before the lookups were shared.
        $this->assertLessThan(110, $queries);
    }

    public function test_the_admin_form_sets_which_clinics_a_login_owns(): void
    {
        $second = $this->secondClinic();
        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->superAdmin()->create(), 'doctor');

        Livewire::test(EditUser::class, ['record' => $this->owner->getRouteKey()])
            ->assertFormSet(['owned_clinics' => [$this->clinic->id, $second->id]])
            ->fillForm(['owned_clinics' => [$second->id]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$second->id], $this->owner->fresh()->ownedClinics()->pluck('clinics.id')->all());
        // Still linked to both: the app keeps working at the first.
        $this->assertCount(2, $this->owner->fresh()->clinics);
    }

    /*
    | Second review
    */

    public function test_the_app_opens_the_first_linked_clinic_unless_it_is_off(): void
    {
        $later = Clinic::factory()->create();
        $earlier = Clinic::factory()->create();
        $user = User::factory()->owner(Doctor::factory()->create(['clinic_id' => $later->id]))->create();
        // Linked to the newer id first: link order wins, not the id.
        $user->clinics()->attach($later->id);
        $user->clinics()->attach($earlier->id);

        $this->assertSame($later->id, $user->fresh()->activeClinic()->id);
        $this->assertSame($later->id, $user->fresh()->load('clinics')->activeClinic()->id);

        $later->update(['is_active' => false]);
        $this->assertSame($earlier->id, $user->fresh()->activeClinic()->id);
    }

    public function test_only_an_assistant_is_told_the_dashboard_is_the_owners(): void
    {
        $failed = __('filament-panels::auth/pages/login.messages.failed');
        $inactive = User::factory()->owner($this->clinic->doctor)->inClinic($this->clinic)->create(['password' => 'secret-password', 'is_active' => false]);
        $admin = User::factory()->superAdmin()->create(['password' => 'secret-password']);

        foreach ([$inactive, $admin] as $account) {
            Livewire::test(Login::class)
                ->fillForm(['email' => $account->email, 'password' => 'secret-password'])
                ->call('authenticate')
                ->assertHasFormErrors(['email' => $failed]);
        }
    }

    public function test_making_an_account_an_owner_makes_it_one_at_its_clinics(): void
    {
        $this->assertFalse($this->secretary->ownedClinics()->exists());

        $this->secretary->update(['is_owner' => true]);
        $this->assertSame([$this->clinic->id], $this->secretary->ownedClinics()->pluck('clinics.id')->all());

        $this->secretary->update(['is_owner' => false]);
        $this->assertFalse($this->secretary->ownedClinics()->exists());
    }

    public function test_a_link_made_from_the_clinic_takes_the_accounts_owner_flag(): void
    {
        $other = Clinic::factory()->create();
        $other->staff()->attach($this->owner->id);

        $this->assertContains($other->id, $this->owner->ownedClinics()->pluck('clinics.id')->all());
    }

    public function test_no_new_patients_says_so(): void
    {
        $this->actingAs($this->owner, 'doctor');

        Livewire::test(PatientsOverview::class, ['pageFilters' => ['period' => 'today']])
            ->assertSee(__('doctor_panel.patients.none_new'));
    }
}
