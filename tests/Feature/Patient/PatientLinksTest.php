<?php

namespace Tests\Feature\Patient;

use App\Enums\OnlineBookingBlockReason;
use App\Enums\PatientClass;
use App\Livewire\App\PatientProfile;
use App\Livewire\App\Queue;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Reliability\CallList;
use App\Services\V1\Reliability\PatientClassifier;
use App\Services\V1\Reliability\PatientLinks;
use App\Support\NameKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * One patient on two numbers (docs/PLAN-booking-reliability.md, Phase 3a):
 * the same full name raises a question to the secretary; once she says it
 * is one person, the reliability rules read both files. Files are never
 * merged.
 */
class PatientLinksTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Patient $first;

    private Patient $second;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->clinic->update(['duplicate_alerts_enabled' => true, 'device_detection_enabled' => true]);
        $this->clinic->update(['no_show_block_enabled' => true]);

        $this->first = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'عزة السيد حسن', 'phone' => '+201042135574']);
        $this->second = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'عزه السيد  حسن', 'phone' => '+201068195723']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function links(): PatientLinks
    {
        return app(PatientLinks::class);
    }

    private function noShow(Patient $patient, string $date): void
    {
        $start = Carbon::parse($date.' 20:00', 'Africa/Cairo');

        Booking::factory()->forClinic($this->clinic)->at($start)->noShow()->create([
            'patient_id' => $patient->id,
            'cancelled_at' => $start->copy()->setTime(23, 0),
            'created_at' => $start->copy()->subDays(3),
        ]);
    }

    public function test_names_typed_two_ways_give_one_key(): void
    {
        $this->assertSame(NameKey::for('إسراء محمد عبد الله'), NameKey::for('اسراء مُحمد عبدالله'));
        $this->assertSame(NameKey::for('عزة السيد حسن'), NameKey::for('عزه السيد حسن'));
        $this->assertNotSame(NameKey::for('عزة السيد حسن'), NameKey::for('عزة السيد علي'));
    }

    /** A name may be 255 characters; the key fits its 191-character column. */
    public function test_a_long_name_still_saves_and_keys(): void
    {
        $name = trim(str_repeat('محمد ', 51));
        $patient = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => $name, 'phone' => '+201001119988']);

        $this->assertSame(NameKey::MAX_LENGTH, mb_strlen($patient->fresh()->name_key));
        $this->assertSame($patient->fresh()->name_key, NameKey::for($name));
    }

    public function test_a_name_of_two_parts_is_never_matched(): void
    {
        $this->assertNull(NameKey::for('منى أحمد'));
    }

    public function test_the_same_full_name_on_another_number_is_raised(): void
    {
        $this->assertSame([$this->second->id], $this->links()->possibleMatches($this->first)->pluck('id')->all());
    }

    public function test_nothing_is_decided_until_the_secretary_says(): void
    {
        $this->noShow($this->second, '2026-11-20');

        $this->assertSame(PatientClass::NEW, app(PatientClassifier::class)->for($this->first)->class);
    }

    public function test_linked_files_are_read_as_one_record(): void
    {
        $this->noShow($this->second, '2026-11-20');

        $this->links()->link($this->first, $this->second, $this->secretary);

        $record = app(PatientClassifier::class)->for($this->first->fresh());
        $this->assertSame(PatientClass::NOT_COMMITTED, $record->class);
        $this->assertSame(1, $record->noShows);
        $this->assertSame([], $this->links()->possibleMatches($this->first)->all());
    }

    public function test_points_add_up_across_linked_files(): void
    {
        $this->noShow($this->first, '2026-11-10');
        $this->noShow($this->second, '2026-11-20');

        $this->links()->link($this->first, $this->second, $this->secretary);
        app(OnlineBookingService::class)->review($this->first->fresh());

        $this->assertSame(4, app(OnlineBookingService::class)->points($this->first->fresh()));
        $this->assertSame(OnlineBookingBlockReason::POINTS, $this->first->fresh()->online_booking_block_reason);
    }

    /** The loophole the links close: a ban on one number is a ban on her other. */
    public function test_a_ban_on_one_file_holds_on_the_other(): void
    {
        app(OnlineBookingService::class)->block($this->second);
        $this->assertFalse(app(OnlineBookingService::class)->isBlocked($this->first));

        $this->links()->link($this->first, $this->second, $this->secretary);

        $this->assertTrue(app(OnlineBookingService::class)->isBlocked($this->first->fresh()));
        $this->assertSame(OnlineBookingBlockReason::MANUAL, app(OnlineBookingService::class)->blockReason($this->first->fresh()));
    }

    public function test_lifting_lifts_every_linked_file(): void
    {
        app(OnlineBookingService::class)->block($this->second);
        $this->links()->link($this->first, $this->second, $this->secretary);

        app(OnlineBookingService::class)->allow($this->first->fresh());

        $this->assertNull($this->second->fresh()->online_booking_blocked_at);
    }

    public function test_not_the_same_is_never_raised_again_and_counts_apart(): void
    {
        $this->noShow($this->second, '2026-11-20');

        $this->links()->separate($this->first, $this->second, $this->secretary);

        $this->assertSame([], $this->links()->possibleMatches($this->first)->all());
        $this->assertSame([], $this->links()->possibleMatches($this->second)->all());
        $this->assertSame(PatientClass::NEW, app(PatientClassifier::class)->for($this->first)->class);
    }

    public function test_links_chain(): void
    {
        $third = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'عزة السيد حسن', 'phone' => '+201001112223']);

        $this->links()->link($this->first, $this->second);
        $this->links()->link($this->second, $third);

        $this->assertSame([$this->first->id, $this->second->id, $third->id], $this->links()->groupIds($this->first));
    }

    /** A file linked through another one is the same person: nothing left to ask. */
    public function test_a_file_linked_through_the_chain_is_not_raised(): void
    {
        $third = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => 'عزة السيد حسن', 'phone' => '+201001112223']);

        $this->links()->link($this->first, $this->second);
        $this->links()->link($this->second, $third);

        $this->assertSame([], $this->links()->possibleMatches($this->first)->pluck('id')->all());
        $this->assertSame([], $this->links()->possibleMatches($third)->pluck('id')->all());
    }

    public function test_a_clinic_cannot_link_another_clinics_file(): void
    {
        $elsewhere = Patient::factory()->create(['name' => 'عزة السيد حسن']);

        $this->expectException(HttpException::class);

        $this->links()->link($this->first, $elsewhere);
    }

    /*
    |--------------------------------------------------------------------------
    | Screens
    |--------------------------------------------------------------------------
    */

    public function test_the_patient_page_asks_and_links(): void
    {
        Livewire::actingAs($this->secretary)
            ->test(PatientProfile::class, ['patient' => $this->first->id])
            ->assertSee(__('reliability.match.title'))
            ->assertSee($this->second->code)
            ->call('linkFile', $this->second->id)
            ->assertSee(__('reliability.match.linked_ok'))
            ->assertSee(__('reliability.match.linked_title'))
            ->assertDontSee(__('reliability.match.title'));

        $this->assertSame([$this->first->id, $this->second->id], $this->links()->groupIds($this->first));
    }

    public function test_the_patient_page_can_say_not_the_same(): void
    {
        Livewire::actingAs($this->secretary)
            ->test(PatientProfile::class, ['patient' => $this->first->id])
            ->call('separateFile', $this->second->id)
            ->assertDontSee(__('reliability.match.title'));
    }

    public function test_the_calls_screen_and_queue_flag_a_possible_match(): void
    {
        $booking = Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse('2026-12-08 20:40', 'Africa/Cairo'))
            ->create(['patient_id' => $this->first->id]);

        $sections = app(CallList::class)->for($this->clinic, $this->clinic->firstBranch(), Carbon::parse('2026-12-08', 'Africa/Cairo'));
        $this->assertContains('possible_match', $sections['new'][0]->notes);

        Livewire::actingAs($this->secretary)
            ->test(Queue::class, ['date' => $booking->visit_date->toDateString()])
            ->set('date', '2026-12-08')
            ->assertSee(__('reliability.match.pill'));
    }
}
