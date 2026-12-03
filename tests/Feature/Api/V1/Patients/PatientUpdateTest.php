<?php

namespace Tests\Feature\Api\V1\Patients;

use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Correcting a patient's name and phone from their page.
 */
class PatientUpdateTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();

        $this->patient = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'منى',
            'phone' => '+201012225521',
        ]);

        Sanctum::actingAs($this->secretary);
    }

    private function update(array $body, ?Patient $patient = null)
    {
        return $this->putJson(route('api.v1.patients.update', $patient ?? $this->patient), $body);
    }

    public function test_the_secretary_corrects_the_name_and_phone(): void
    {
        $response = $this->update(['name' => '  منى أحمد ', 'phone' => '01098765432'])->assertOk();

        $this->assertSame('منى أحمد', $response->json('data.patient.name'));

        $fresh = $this->patient->fresh();
        $this->assertSame('منى أحمد', $fresh->name);
        $this->assertSame('+201098765432', $fresh->phone);
    }

    public function test_the_code_the_person_key_and_the_history_stay(): void
    {
        $booking = Booking::factory()->forClinic($this->clinic)->create(['patient_id' => $this->patient->id]);
        $before = $this->patient->fresh();

        $this->update(['name' => 'منى', 'phone' => '01098765432'])->assertOk();

        $after = $this->patient->fresh();
        $this->assertSame($before->code, $after->code);
        $this->assertSame($before->person_key, $after->person_key);
        $this->assertSame($this->patient->id, $booking->fresh()->patient_id);
    }

    public function test_keeping_the_same_phone_is_fine(): void
    {
        $this->update(['name' => 'منى علي', 'phone' => '+201012225521'])->assertOk();

        $this->assertSame('منى علي', $this->patient->fresh()->name);
    }

    public function test_a_phone_that_is_another_patients_is_refused_and_names_them(): void
    {
        $other = Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'سارة',
            'phone' => '+201098765432',
        ]);

        $this->update(['name' => 'منى', 'phone' => '01098765432'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'DUPLICATE_PHONE')
            ->assertJsonPath('error.details.patient_id', $other->id);

        $this->assertSame('+201012225521', $this->patient->fresh()->phone);
    }

    public function test_a_number_taken_between_the_check_and_the_save_is_refused_cleanly(): void
    {
        // Somebody else saves the number after the check has passed.
        Patient::updating(function (Patient $patient): void {
            if ($patient->id === $this->patient->id) {
                Patient::withoutEvents(fn () => Patient::factory()->create([
                    'clinic_id' => $this->clinic->id,
                    'name' => 'سارة',
                    'phone' => '+201098765432',
                ]));
            }
        });

        $this->update(['name' => 'منى', 'phone' => '01098765432'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'DUPLICATE_PHONE')
            ->assertJsonPath('error.details.name', 'سارة');

        $this->assertSame('+201012225521', $this->patient->fresh()->phone);
    }

    public function test_the_same_phone_at_another_clinic_is_not_a_conflict(): void
    {
        $elsewhere = Clinic::factory()->create();
        Patient::factory()->create(['clinic_id' => $elsewhere->id, 'phone' => '+201098765432']);

        $this->update(['name' => 'منى', 'phone' => '01098765432'])->assertOk();
    }

    public function test_an_invalid_phone_is_refused(): void
    {
        $this->update(['name' => 'منى', 'phone' => '123'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_PHONE_NUMBER');
    }

    public function test_both_fields_are_required(): void
    {
        $this->update(['name' => '   ', 'phone' => ''])->assertStatus(422);

        $this->assertSame('منى', $this->patient->fresh()->name);
    }

    public function test_another_clinics_patient_is_not_found(): void
    {
        $theirs = Patient::factory()->create(['clinic_id' => Clinic::factory()->create()->id]);

        $this->update(['name' => 'x', 'phone' => '01098765432'], $theirs)->assertNotFound();
    }
}
