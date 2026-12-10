<?php

namespace Tests\Feature\Web;

use App\Enums\BookingSource;
use App\Enums\DayOfWeek;
use App\Enums\WaitingListStatus;
use App\Livewire\App\NewBooking;
use App\Livewire\App\WaitingList;
use App\Models\Booking;
use App\Models\OutboundMessage;
use App\Models\Patient;
use App\Models\VisitType;
use App\Models\WaitingListEntry;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use App\Services\V1\WaitingList\WaitingListService;
use Database\Seeders\MessageTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The secretary's waiting-list screen, and booking a patient from it.
 */
class ClinicAppWaitingListTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const DAY = '2026-09-03';

    private VisitType $visitType;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::DAY.' 08:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->seed(MessageTemplateSeeder::class);
        $this->clinic->update(['waiting_list_enabled' => true]);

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

    private function onTheList(): WaitingListEntry
    {
        $patient = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'منى السيد علي',
            'phone' => '+201012345678',
            'whatsapp_opt_in_at' => now(),
        ]);

        return app(WaitingListService::class)->join(
            $this->clinic, $patient, $this->visitType, self::DAY, BookingSource::PATIENT_WEB,
        );
    }

    public function test_the_secretary_sees_who_joined_and_removes_them(): void
    {
        $entry = $this->onTheList();

        $page = Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->assertSee('منى السيد علي')
            ->assertSee(route('app.bookings.new', ['waiting_list' => $entry->id]));

        $page->call('remove', $entry->id)->assertSee(__('waiting_list.app.empty'));

        $this->assertSame(WaitingListStatus::REMOVED, $entry->fresh()->status);
    }

    public function test_booking_from_the_list_prefills_and_takes_them_off(): void
    {
        $entry = $this->onTheList();

        $page = Livewire::actingAs($this->owner)
            ->withQueryParams(['waiting_list' => $entry->id])
            ->test(NewBooking::class)
            ->assertSet('patientId', $entry->patient_id)
            ->assertSet('date', self::DAY)
            ->assertSet('visitTypeId', $this->visitType->id)
            ->assertSee(__('waiting_list.app.booking_from_list', ['name' => 'منى السيد علي']));

        $page->call('selectSlot', '09:00')->call('save')->assertSet('failed', false);

        $entry->refresh();
        $this->assertSame(WaitingListStatus::BOOKED, $entry->status);
        $this->assertSame(
            [WhatsAppMessagingService::WAITING_LIST_SLOT_BOOKED_KEY],
            OutboundMessage::query()->where('booking_id', $entry->booking_id)->pluck('template_key')->all(),
        );
    }

    public function test_booking_from_the_list_keeps_the_day_they_wait_for(): void
    {
        $entry = $this->onTheList();
        $friday = Carbon::parse(self::DAY)->addDay()->toDateString();

        Livewire::actingAs($this->owner)
            ->withQueryParams(['waiting_list' => $entry->id])
            ->test(NewBooking::class)
            ->call('selectDay', $friday)
            ->assertSet('date', self::DAY)
            ->call('selectKind', 'emergency')
            ->assertSet('kind', 'emergency');
    }

    public function test_an_entry_for_a_day_gone_by_is_dropped(): void
    {
        $entry = $this->onTheList();
        Carbon::setTestNow(Carbon::parse(self::DAY)->addDay()->setTime(10, 0)->shiftTimezone('Africa/Cairo'));

        Livewire::actingAs($this->owner)
            ->withQueryParams(['waiting_list' => $entry->id])
            ->test(NewBooking::class)
            ->assertSet('waitingListEntry', null)
            ->assertSet('patientId', null)
            ->assertSet('notice', __('waiting_list.closed'));
    }

    public function test_an_entry_already_off_the_list_books_normally(): void
    {
        $entry = $this->onTheList();
        app(WaitingListService::class)->remove($entry);

        Livewire::actingAs($this->owner)
            ->withQueryParams(['waiting_list' => $entry->id])
            ->test(NewBooking::class)
            ->assertSet('waitingListEntry', null)
            ->assertSet('patientId', null)
            ->assertSet('notice', __('waiting_list.not_found'));
    }

    public function test_without_the_switch_the_screen_says_so_and_the_nav_hides_it(): void
    {
        $this->actingAs($this->secretary)
            ->get(route('app.queue'))
            ->assertSee(__('waiting_list.app.nav'));

        $this->clinic->update(['waiting_list_enabled' => false]);

        $this->actingAs($this->secretary)
            ->get(route('app.queue'))
            ->assertDontSee(route('app.waiting-list'));

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->assertSee(__('waiting_list.app.disabled'));
    }

    /*
    |--------------------------------------------------------------------------
    | Adding a patient who phoned in
    |--------------------------------------------------------------------------
    */

    /** One slot, already taken: the day is full for the visit type. */
    private function fillTheDay(): void
    {
        $schedule = $this->clinic->scheduleFor(DayOfWeek::THURSDAY);
        $schedule->periods()->delete();
        $schedule->periods()->create([
            'start_time' => '09:00',
            'end_time' => Carbon::parse('09:00')->addMinutes($this->visitType->duration_minutes)->format('H:i'),
        ]);

        Booking::factory()
            ->forClinic($this->clinic)
            ->at(Carbon::parse(self::DAY.' 09:00', 'Africa/Cairo'))
            ->create(['visit_type_id' => $this->visitType->id, 'duration_minutes' => $this->visitType->duration_minutes]);
    }

    public function test_the_secretary_adds_a_patient_who_phoned_in_for_a_full_day(): void
    {
        $this->fillTheDay();

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->assertSee(__('waiting_list.app.add'))
            ->call('startAdding')
            ->assertSeeHtml('wire:submit="add"')
            ->set('addName', 'مريض بالتليفون')
            ->set('addPhone', '01077778888')
            ->set('addVisitTypeId', $this->visitType->id)
            ->call('add')
            ->assertSet('failed', false)
            ->assertSetStrict('notice', __('waiting_list.added_ok'))
            ->assertSet('adding', false)
            ->assertSee('مريض بالتليفون')
            ->assertSee(__('waiting_list.source.clinic'));

        $entry = WaitingListEntry::query()->sole();

        $this->assertSame(BookingSource::CLINIC, $entry->source);
        $this->assertSame($this->secretary->id, $entry->created_by);
        $this->assertSame($this->visitType->id, $entry->visit_type_id);
        $this->assertSame(1, OutboundMessage::query()
            ->where('waiting_list_entry_id', $entry->id)
            ->where('template_key', WhatsAppMessagingService::WAITING_LIST_JOINED_KEY)
            ->count());
    }

    /** Another name on a known number: pick who it is, or say somebody new, never a guess. */
    public function test_another_name_on_a_known_number_must_be_picked_or_marked_new(): void
    {
        $this->clinic->update(['shared_phones_enabled' => true]);
        $this->fillTheDay();
        $mother = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201077778888', 'name' => 'منى أحمد علي']);

        $page = Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->call('startAdding')
            ->set('addName', 'يوسف محمد حسن')
            ->set('addPhone', '01077778888')
            ->set('addVisitTypeId', $this->visitType->id)
            ->assertSee('منى أحمد علي')
            ->assertSee(__('app.booking.on_phone_new'))
            ->call('add')
            ->assertSet('failed', true)
            ->assertSet('notice', __('app.booking.on_phone_choose'));

        $this->assertSame(0, WaitingListEntry::query()->count());

        $page->set('addNewPatient', true)
            ->call('add')
            ->assertSet('failed', false);

        $entry = WaitingListEntry::query()->sole();
        $this->assertNotSame($mother->id, $entry->patient_id);
        $this->assertSame('يوسف محمد حسن', $entry->patient->name);
    }

    public function test_a_patient_on_the_number_can_be_picked(): void
    {
        $this->clinic->update(['shared_phones_enabled' => true]);
        $this->fillTheDay();
        Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201077778888', 'name' => 'منى أحمد علي']);
        $child = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201077778888', 'name' => 'يوسف محمد حسن']);

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->call('startAdding')
            ->set('addName', 'فاطمة عبد الرحمن')
            ->set('addPhone', '01077778888')
            ->set('addVisitTypeId', $this->visitType->id)
            ->call('pickOnPhone', $child->id)
            ->assertSet('addName', 'يوسف محمد حسن')
            ->call('add')
            ->assertSet('failed', false);

        $this->assertSame($child->id, WaitingListEntry::query()->sole()->patient_id);
    }

    public function test_a_day_with_a_free_slot_is_refused_and_creates_nobody(): void
    {
        $patients = Patient::query()->count();

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->call('startAdding')
            ->set('addName', 'مريض بالتليفون')
            ->set('addPhone', '01077778888')
            ->set('addVisitTypeId', $this->visitType->id)
            ->call('add')
            ->assertSet('failed', true)
            ->assertSetStrict('notice', __('waiting_list.day_not_full_staff', ['type' => $this->visitType->name]))
            ->assertSet('adding', true);

        $this->assertSame(0, WaitingListEntry::query()->count());
        $this->assertSame($patients, Patient::query()->count());
    }

    public function test_the_form_needs_a_name_a_phone_and_a_visit_type(): void
    {
        $this->fillTheDay();

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->call('startAdding')
            ->call('add')
            ->assertHasErrors(['addName', 'addPhone', 'addVisitTypeId']);

        $this->assertSame(0, WaitingListEntry::query()->count());
    }

    public function test_no_add_button_once_the_list_is_at_its_cap(): void
    {
        $this->clinic->update(['waiting_list_max_per_day' => 1]);
        $this->onTheList();

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->assertDontSee(__('waiting_list.app.add'));
    }

    public function test_no_add_button_while_the_list_is_switched_off(): void
    {
        $this->clinic->update(['waiting_list_enabled' => false]);

        Livewire::actingAs($this->secretary)->test(WaitingList::class)
            ->assertDontSee(__('waiting_list.app.add'));
    }
}
