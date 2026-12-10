<?php

namespace Tests\Feature\Web;

use App\Enums\BookingKind;
use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\DayOfWeek;
use App\Enums\PatientLocation;
use App\Livewire\App\NewBooking;
use App\Models\Booking;
use App\Models\Patient;
use App\Models\SlotHold;
use App\Models\VisitType;
use App\Services\V1\Booking\SlotAvailabilityService;
use App\Services\V1\Booking\SlotHoldService;
use App\Support\HeldSlotSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

class ClinicAppNewBookingTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private VisitType $visitType;

    protected function setUp(): void
    {
        parent::setUp();

        // A Thursday the demo clinic is open, early enough that the day still
        // has slots left.
        Carbon::setTestNow(Carbon::parse('2026-09-03 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();

        // A provisioned clinic starts with every day closed, so open the one
        // the tests book into.
        $schedule = $this->clinic->scheduleFor(DayOfWeek::THURSDAY);
        $schedule->update(['is_open' => true]);
        $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '13:00']);

        $this->visitType = $this->clinic->visitTypes()->active()->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_typed_number_shows_who_is_already_on_it(): void
    {
        $this->clinic->update(['shared_phones_enabled' => true]);

        $mother = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);

        $this->page()
            ->set('phone', '01012225521')
            ->assertSeeHtml('data-on-phone')
            ->assertSee($mother->name)
            ->call('selectPatient', $mother->id)
            ->assertSet('patientId', $mother->id)
            ->assertDontSeeHtml('data-on-phone');
    }

    public function test_another_name_on_a_known_number_must_be_chosen_or_marked_new(): void
    {
        $this->clinic->update(['shared_phones_enabled' => true]);

        Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);

        $this->page()
            ->set('patientName', 'يوسف محمد حسن')
            ->set('phone', '01012225521')
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', true)
            ->assertSet('notice', __('app.booking.on_phone_choose'));

        $this->assertSame(0, Booking::count());
    }

    public function test_someone_new_on_a_known_number_gets_their_own_file(): void
    {
        $this->clinic->update(['shared_phones_enabled' => true]);

        $mother = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);

        $this->page()
            ->set('patientName', 'يوسف محمد حسن')
            ->set('phone', '01012225521')
            ->set('newPatient', true)
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', false);

        $patient = Booking::firstOrFail()->patient;

        $this->assertNotSame($mother->id, $patient->id);
        $this->assertSame('يوسف محمد حسن', $patient->name);
        $this->assertSame('+201012225521', $patient->phone);
    }

    /** Shared numbers off (the default): a known number books its patient, as before. */
    public function test_without_shared_numbers_a_known_number_books_its_patient(): void
    {
        $mother = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);

        $this->page()
            ->set('patientName', 'منى أحمد حسن')
            ->set('phone', '01012225521')
            ->assertDontSee(__('app.booking.on_phone_new'))
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', false);

        $this->assertSame($mother->id, Booking::firstOrFail()->patient_id);
        $this->assertSame(1, Patient::count());
    }

    public function test_without_shared_numbers_several_already_on_a_number_are_picked_from(): void
    {
        Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);
        Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'يوسف محمد حسن']);

        $this->page()
            ->set('patientName', 'فاطمة عبد الرحمن')
            ->set('phone', '01012225521')
            ->assertSee('يوسف محمد حسن')
            ->assertDontSee(__('app.booking.on_phone_new'))
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', true)
            ->assertSet('notice', __('app.booking.on_phone_pick_one'));

        $this->assertSame(0, Booking::count());
    }

    public function test_the_same_name_typed_again_books_the_file_on_record(): void
    {
        $mother = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521', 'name' => 'منى أحمد علي']);

        $this->page()
            ->set('patientName', 'منى احمد علي')
            ->set('phone', '01012225521')
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', false);

        $this->assertSame($mother->id, Booking::firstOrFail()->patient_id);
    }

    private function page(): Testable
    {
        return Livewire::actingAs($this->owner)->test(NewBooking::class);
    }

    /** The first bookable start time the service offers today. */
    private function firstFreeSlot(): string
    {
        $availability = app(SlotAvailabilityService::class)->for(
            $this->clinic,
            Carbon::now($this->clinic->timezone),
            $this->visitType,
        );

        foreach ($availability->slots as $slot) {
            if ($slot->isAvailable) {
                return $slot->startAt->format('H:i');
            }
        }

        $this->fail('The demo clinic has no free slot today.');
    }

    /*
    |--------------------------------------------------------------------------
    | Getting there
    |--------------------------------------------------------------------------
    */

    public function test_the_screen_needs_a_signed_in_account(): void
    {
        $this->get(route('app.bookings.new'))->assertRedirect(route('app.login'));
    }

    public function test_it_opens_on_today_with_a_visit_type_chosen(): void
    {
        $this->page()
            ->assertOk()
            ->assertSet('date', '2026-09-03')
            ->assertSet('visitTypeId', $this->visitType->id)
            ->assertSet('kind', BookingKind::NORMAL->value);
    }

    /*
    |--------------------------------------------------------------------------
    | Booking a new patient
    |--------------------------------------------------------------------------
    */

    public function test_it_books_a_new_patient_into_a_free_slot(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()
            ->set('patientName', 'سلمى محمود علي')
            ->set('phone', '01001234501')
            ->set('age', '31')
            ->call('selectSlot', $slot)
            ->call('save')
            ->assertSet('failed', false)
            ->assertSet('notice', __('booking.created'));

        $booking = Booking::latest('id')->first();

        $this->assertNotNull($booking);
        $this->assertSame($this->clinic->id, $booking->clinic_id);
        $this->assertSame(BookingStatus::BOOKED, $booking->status);
        $this->assertSame($slot, $booking->start_at->format('H:i'));
        $this->assertSame('سلمى محمود علي', $booking->patient->name);
        $this->assertSame(31, $booking->patient->age);
    }

    public function test_a_saved_booking_hands_back_its_tracking_link(): void
    {
        $page = $this->page()
            ->set('patientName', 'هدى عادل علي')
            ->set('phone', '01001234502')
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save');

        $booking = Booking::latest('id')->first();

        $page->assertSet('trackingUrl', $booking->trackingUrl());
    }

    public function test_the_form_is_cleared_for_the_next_patient_but_keeps_the_day(): void
    {
        $this->page()
            ->set('patientName', 'منى سيد علي')
            ->set('phone', '01001234503')
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('patientName', '')
            ->assertSet('phone', '')
            ->assertSet('startTime', null)
            ->assertSet('date', '2026-09-03');
    }

    public function test_the_price_and_duration_are_snapshotted_from_the_visit_type(): void
    {
        $this->page()
            ->set('patientName', 'عبير علي علي')
            ->set('phone', '01001234504')
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save');

        $booking = Booking::latest('id')->first();

        $this->assertSame($this->visitType->duration_minutes, $booking->duration_minutes);
        $this->assertSame(
            number_format((float) $this->visitType->price, 2, '.', ''),
            $booking->price,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Booking an existing patient
    |--------------------------------------------------------------------------
    */

    public function test_an_existing_patient_can_be_found_and_chosen(): void
    {
        $patient = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'نادية فؤاد علي',
        ]);

        $this->page()
            ->set('patientSearch', 'نادية')
            ->assertSee('نادية فؤاد علي')
            ->call('selectPatient', $patient->id)
            ->assertSet('patientId', $patient->id)
            ->assertSet('patientName', 'نادية فؤاد علي');
    }

    public function test_choosing_an_existing_patient_does_not_create_a_second_one(): void
    {
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id]);
        $before = Patient::count();

        $this->page()
            ->call('selectPatient', $patient->id)
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertSet('failed', false);

        $this->assertSame($before, Patient::count());
        $this->assertSame($patient->id, Booking::latest('id')->first()->patient_id);
    }

    public function test_another_clinics_patient_is_never_searchable(): void
    {
        $other = $this->otherClinic();
        $theirs = Patient::factory()->create([
            'clinic_id' => $other->id,
            'name' => 'مريضة عيادة تانية',
        ]);

        $this->page()
            ->set('patientSearch', 'مريضة')
            ->assertDontSee($theirs->name);
    }

    /*
    |--------------------------------------------------------------------------
    | Emergencies
    |--------------------------------------------------------------------------
    */

    public function test_an_emergency_takes_no_slot(): void
    {
        $this->page()
            ->call('selectKind', BookingKind::EMERGENCY->value)
            ->assertSet('startTime', null)
            ->set('patientName', 'حالة طارئة علي')
            ->set('phone', '01001234505')
            ->call('save')
            ->assertSet('failed', false);

        $booking = Booking::latest('id')->first();

        $this->assertSame(BookingKind::EMERGENCY, $booking->booking_kind);
        $this->assertNull($booking->start_at);
    }

    public function test_an_emergency_already_in_the_clinic_joins_the_queue_immediately(): void
    {
        $this->page()
            ->call('selectKind', BookingKind::EMERGENCY->value)
            ->set('patientLocation', PatientLocation::INSIDE_CLINIC->value)
            ->set('patientName', 'حالة داخل العيادة')
            ->set('phone', '01001234506')
            ->call('save')
            ->assertSet('failed', false);

        $booking = Booking::latest('id')->first();

        $this->assertSame(BookingStatus::ARRIVED, $booking->status);
        $this->assertNotNull($booking->queue_entered_at);
    }

    public function test_switching_back_to_normal_clears_the_patient_location(): void
    {
        $this->page()
            ->call('selectKind', BookingKind::EMERGENCY->value)
            ->assertSet('patientLocation', PatientLocation::INSIDE_CLINIC->value)
            ->call('selectKind', BookingKind::NORMAL->value)
            ->assertSet('patientLocation', null);
    }

    /*
    |--------------------------------------------------------------------------
    | What the form refuses, and what the service refuses
    |--------------------------------------------------------------------------
    */

    public function test_a_normal_booking_needs_a_slot(): void
    {
        $this->page()
            ->set('patientName', 'بدون ميعاد علي')
            ->set('phone', '01001234507')
            ->call('save')
            ->assertHasErrors(['startTime' => 'required']);

        $this->assertSame(0, Booking::count());
    }

    public function test_a_booking_needs_a_patient(): void
    {
        $this->page()
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertHasErrors(['patientName', 'phone']);

        $this->assertSame(0, Booking::count());
    }

    public function test_a_taken_slot_is_refused_by_the_service_not_the_form(): void
    {
        $slot = $this->firstFreeSlot();

        Booking::factory()
            ->forClinic($this->clinic)
            ->at(Carbon::parse('2026-09-03 '.$slot, $this->clinic->timezone), $this->visitType->duration_minutes)
            ->create(['visit_type_id' => $this->visitType->id]);

        $this->page()
            ->set('patientName', 'متأخرة علي علي')
            ->set('phone', '01001234508')
            ->call('selectSlot', $slot)
            ->call('save')
            ->assertSet('failed', true)
            ->assertSet('notice', __('booking.slot_unavailable'));

        // The clash was caught by BookingService, so nothing extra was written.
        $this->assertSame(1, Booking::count());
    }

    /*
    |--------------------------------------------------------------------------
    | Holding the slot while the form is filled in
    |--------------------------------------------------------------------------
    */

    public function test_picking_a_slot_claims_it(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()->call('selectSlot', $slot);

        // In the session rather than on the component, so it survives a
        // reload of the form.
        $token = app(HeldSlotSession::class)->tokenFor($this->clinic, HeldSlotSession::STAFF);

        $this->assertNotNull($token);
        $this->assertDatabaseHas('slot_holds', [
            'clinic_id' => $this->clinic->id,
            'token' => $token,
        ]);
    }

    /**
     * Browsing the grid must not lock up the whole day — the claim moves with
     * the choice rather than piling up behind it.
     */
    public function test_changing_the_slot_moves_the_claim_instead_of_adding_one(): void
    {
        $slots = $this->twoFreeSlots();

        $this->page()
            ->call('selectSlot', $slots[0])
            ->call('selectSlot', $slots[1]);

        $this->assertSame(1, SlotHold::count());
        $this->assertSame(
            $slots[1],
            SlotHold::firstOrFail()->start_at->format('H:i'),
        );
        $this->assertNotNull(
            app(HeldSlotSession::class)->tokenFor($this->clinic, HeldSlotSession::STAFF),
        );
    }

    /**
     * The same rule as on the public page: a hold blocks everybody except its
     * holder, and reloading the form does not make the secretary somebody
     * else. The token lived on the component, so a reload arrived without it
     * and her own claim struck out the slot she had just picked.
     */
    public function test_a_reload_does_not_hide_the_slot_the_secretary_is_holding(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()->call('selectSlot', $slot);

        $availability = $this->page()->viewData('availability');

        foreach ($availability->slots as $offered) {
            if ($offered->startAt->format('H:i') === $slot) {
                $this->assertTrue($offered->isAvailable, 'her own held slot must stay pickable');

                return;
            }
        }

        $this->fail("no slot at {$slot} after the reload");
    }

    public function test_changing_the_day_lets_the_slot_go(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()
            ->call('selectSlot', $slot)
            ->call('selectDay', '2026-09-10');

        $this->assertSame(0, SlotHold::count());
    }

    public function test_switching_to_an_emergency_lets_the_slot_go(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()
            ->call('selectSlot', $slot)
            ->call('selectKind', BookingKind::EMERGENCY->value);

        $this->assertSame(0, SlotHold::count());
    }

    /**
     * The screen must keep offering the time it is holding, or the secretary
     * could not book the slot she just picked.
     */
    public function test_the_screen_can_still_book_the_slot_it_is_holding(): void
    {
        $slot = $this->firstFreeSlot();

        $this->page()
            ->set('patientName', 'سارة أحمد علي')
            ->set('phone', '01001234599')
            ->call('selectSlot', $slot)
            ->call('save')
            ->assertSet('failed', false)
            ->assertSet('notice', __('booking.created'));

        // Booking it consumes the claim; nothing is left sitting on the slot.
        $this->assertSame(0, SlotHold::count());
        $this->assertSame(1, Booking::count());
    }

    /**
     * Somebody else got there first. The screen says so at the tap, which
     * costs a re-pick — rather than at save time, after the whole form.
     */
    public function test_a_slot_held_elsewhere_is_refused_at_the_tap(): void
    {
        $slot = $this->firstFreeSlot();

        app(SlotHoldService::class)->hold(
            $this->clinic,
            $this->visitType->id,
            '2026-09-03',
            $slot,
        );

        $this->page()
            ->call('selectSlot', $slot)
            ->assertSet('failed', true)
            ->assertSet('startTime', null)
            ->assertSet('holdToken', null)
            ->assertSet('notice', __('booking.slot_unavailable'));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function twoFreeSlots(): array
    {
        $availability = app(SlotAvailabilityService::class)->for(
            $this->clinic,
            Carbon::now($this->clinic->timezone),
            $this->visitType,
        );

        $free = [];

        foreach ($availability->slots as $slot) {
            if ($slot->isAvailable) {
                $free[] = $slot->startAt->format('H:i');
            }

            if (count($free) === 2) {
                return [$free[0], $free[1]];
            }
        }

        $this->fail('The demo clinic has fewer than two free slots today.');
    }

    /*
    |--------------------------------------------------------------------------
    | A visit still to come
    |--------------------------------------------------------------------------
    */

    private function patientBookedOnline(): Patient
    {
        $patient = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'منى',
            'phone' => '+201012225521',
        ]);

        Booking::factory()->forClinic($this->clinic)->selfBooked()
            ->at(Carbon::parse('2026-09-03 11:00', 'Africa/Cairo'))
            ->create(['patient_id' => $patient->id]);

        return $patient;
    }

    public function test_choosing_a_patient_with_a_visit_to_come_warns(): void
    {
        $patient = $this->patientBookedOnline();
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->assertDontSeeHtml('data-upcoming-booking')
            ->call('selectPatient', $patient->id)
            ->assertSeeHtml('data-upcoming-booking')
            ->assertSee(BookingSource::PATIENT_WEB->label());
    }

    public function test_typing_the_number_of_a_patient_with_a_visit_to_come_warns(): void
    {
        $this->patientBookedOnline();
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->set('patientName', 'منى')
            ->set('phone', '01012225521')
            ->assertSeeHtml('data-upcoming-booking');
    }

    public function test_the_warning_does_not_stop_the_booking(): void
    {
        $patient = $this->patientBookedOnline();
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->call('selectPatient', $patient->id)
            ->set('visitTypeId', $this->visitType->id)
            ->call('selectSlot', '09:00')
            ->call('save')
            ->assertSet('failed', false);

        $this->assertSame(2, $patient->bookings()->count());
    }

    public function test_a_visit_after_midnight_says_so(): void
    {
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201012225521']);
        Booking::factory()->forClinic($this->clinic)
            ->create([
                'patient_id' => $patient->id,
                'visit_date' => '2026-09-03',
                'start_at' => '2026-09-04 01:00:00',
                'end_at' => '2026-09-04 01:20:00',
            ]);
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->call('selectPatient', $patient->id)
            ->assertSeeHtml('data-upcoming-booking')
            ->assertSee(__('schedule.after_midnight'));
    }

    public function test_a_visit_without_a_time_is_named_without_one(): void
    {
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id]);
        Booking::factory()->forClinic($this->clinic)->create([
            'patient_id' => $patient->id,
            'visit_date' => '2026-09-05',
            'start_at' => null,
            'end_at' => null,
        ]);
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->call('selectPatient', $patient->id)
            ->assertSeeHtml('data-upcoming-booking')
            ->assertDontSee(__('app.queue.no_time'));
    }

    public function test_changing_patient_clears_the_warning(): void
    {
        $patient = $this->patientBookedOnline();
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->call('selectPatient', $patient->id)
            ->assertSeeHtml('data-upcoming-booking')
            ->call('clearPatient')
            ->assertDontSeeHtml('data-upcoming-booking');
    }

    public function test_no_warning_for_a_patient_with_nothing_to_come(): void
    {
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id]);
        $this->actingAs($this->secretary);

        Livewire::test(NewBooking::class)
            ->call('selectPatient', $patient->id)
            ->assertDontSeeHtml('data-upcoming-booking');
    }

    public function test_a_new_patient_needs_a_name_in_three_parts(): void
    {
        $this->page()
            ->set('patientName', 'سلمى محمود')
            ->set('phone', '01001234501')
            ->call('selectSlot', $this->firstFreeSlot())
            ->call('save')
            ->assertHasErrors(['patientName']);

        $this->assertSame(0, Booking::count());
    }
}
