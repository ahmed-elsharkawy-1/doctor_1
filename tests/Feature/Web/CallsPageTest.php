<?php

namespace Tests\Feature\Web;

use App\Livewire\App\Calls;
use App\Models\Booking;
use App\Models\Patient;
use App\Services\V1\Reliability\CallList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The confirmation calls screen (docs/PLAN-booking-reliability.md, Step
 * 2.3): tomorrow's bookings, worst first, each with what to do.
 */
class CallsPageTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Carbon $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-07 23:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->tomorrow = Carbon::parse('2026-12-08', 'Africa/Cairo');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function patient(string $name): Patient
    {
        return Patient::factory()->create(['clinic_id' => $this->clinic->id, 'name' => $name]);
    }

    private function tomorrowAt(Patient $patient, string $time, array $attributes = []): Booking
    {
        return Booking::factory()->forClinic($this->clinic)
            ->at($this->tomorrow->copy()->setTimeFromTimeString($time))
            ->create($attributes + ['patient_id' => $patient->id]);
    }

    private function history(Patient $patient, string $state, string $date): void
    {
        $start = Carbon::parse($date.' 20:00', 'Africa/Cairo');

        Booking::factory()->forClinic($this->clinic)->at($start)->{$state}()->create([
            'patient_id' => $patient->id,
            'cancelled_at' => $state === 'noShow' ? $start->copy()->setTime(23, 0) : null,
            'created_at' => $start->copy()->subDays(3),
        ]);
    }

    public function test_bookings_are_sorted_into_sections_with_what_to_do(): void
    {
        $missed = $this->patient('عزه السيد حسن');
        $this->history($missed, 'noShow', '2026-11-20');
        $this->tomorrowAt($missed, '20:40');

        $newcomer = $this->patient('يارا طارق عبدالغفار');
        $this->tomorrowAt($newcomer, '18:10');

        $regular = $this->patient('امل خالد محمد');
        foreach (['2026-11-01', '2026-11-08', '2026-11-15'] as $date) {
            $this->history($regular, 'done', $date);
        }
        $this->tomorrowAt($regular, '17:10');

        $sections = app(CallList::class)->for($this->clinic, $this->clinic->firstBranch(), $this->tomorrow);

        $this->assertSame([$missed->id], $sections['high']->pluck('booking.patient_id')->all());
        $this->assertSame('call_warn_no_show', $sections['high'][0]->action);
        $this->assertSame([$newcomer->id], $sections['new']->pluck('booking.patient_id')->all());
        $this->assertSame('confirm_call', $sections['new'][0]->action);
        $this->assertSame([$regular->id], $sections['committed']->pluck('booking.patient_id')->all());
        $this->assertNull($sections['committed'][0]->action);
        $this->assertTrue($sections['watch']->isEmpty());
    }

    public function test_a_new_name_on_a_banned_number_is_called(): void
    {
        $banned = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'عزه السيد حسن',
            'phone' => '+201012225521',
            'online_booking_blocked_at' => now(),
        ]);
        $child = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'يوسف محمد حسن',
            'phone' => '+201012225521',
        ]);
        $this->tomorrowAt($child, '18:10');

        $calm = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'سلمى محمد حسن',
            'phone' => '+201012225599',
        ]);
        $this->tomorrowAt($calm, '18:30');

        $sections = app(CallList::class)->for($this->clinic, $this->clinic->firstBranch(), $this->tomorrow);

        $this->assertSame([$child->id], $sections['high']->pluck('booking.patient_id')->all());
        $this->assertContains('shared_phone_risky', $sections['high'][0]->notes);
        $this->assertSame([$calm->id], $sections['new']->pluck('booking.patient_id')->all());
        $this->assertNotContains('shared_phone_risky', $sections['new'][0]->notes);
        $this->assertNotSame($banned->id, $child->id);
    }

    public function test_the_page_shows_tomorrow_by_default(): void
    {
        $missed = $this->patient('عزه السيد حسن');
        $this->history($missed, 'noShow', '2026-11-20');
        $this->tomorrowAt($missed, '20:40');

        Livewire::actingAs($this->secretary)
            ->test(Calls::class)
            ->assertOk()
            ->assertSee('عزه السيد حسن')
            ->assertSee(__('reliability.calls.section.high'))
            ->assertSee(__('reliability.action.call_warn_no_show'))
            ->assertSee('tel:', escape: false);
    }

    public function test_cancelled_bookings_are_not_on_the_list(): void
    {
        $this->tomorrowAt($this->patient('سماء رضا نسيم'), '22:20', ['status' => 'cancelled']);

        Livewire::actingAs($this->secretary)
            ->test(Calls::class)
            ->assertSee(__('reliability.calls.empty'));
    }

    public function test_today_can_be_picked(): void
    {
        Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse('2026-12-07 23:30', 'Africa/Cairo'))
            ->create(['patient_id' => $this->patient('ايه السيد سلامه')->id]);

        Livewire::actingAs($this->secretary)
            ->test(Calls::class)
            ->assertDontSee('ايه السيد سلامه')
            ->call('show', 0)
            ->assertSee('ايه السيد سلامه');
    }

    public function test_the_screen_is_in_the_navigation(): void
    {
        $this->actingAs($this->secretary)
            ->get(route('app.queue'))
            ->assertSee(route('app.calls'));
    }
}
