<?php

namespace Tests\Feature\Api\V1\Patients;

use App\Enums\PatientDetailChangeSource;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\PatientDetailChange;
use App\Services\V1\Patients\PatientService;
use App\Support\PhoneNumber;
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
        $response = $this->update(['name' => '  منى أحمد حسن ', 'phone' => '01098765432'])->assertOk();

        $this->assertSame('منى أحمد حسن', $response->json('data.patient.name'));

        $fresh = $this->patient->fresh();
        $this->assertSame('منى أحمد حسن', $fresh->name);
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
        $this->update(['name' => 'منى علي حسن', 'phone' => '+201012225521'])->assertOk();

        $this->assertSame('منى علي حسن', $this->patient->fresh()->name);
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
            ->assertJsonPath('message', __('patient.edit.phone_taken_unknown'));

        // The other patient is not named here: the test can only add them
        // inside this save's transaction, so the rollback takes them too. A
        // real competing save is committed and stays.
        $this->assertSame('+201012225521', $this->patient->fresh()->phone);
        $this->assertSame(0, PatientDetailChange::count());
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

    /*
    |--------------------------------------------------------------------------
    | The history of changes
    |--------------------------------------------------------------------------
    */

    public function test_a_change_is_recorded_with_both_sides_and_who_made_it(): void
    {
        $this->update(['name' => 'منى أحمد حسن', 'phone' => '01098765432'])->assertOk();

        $change = PatientDetailChange::sole();

        $this->assertSame($this->patient->id, $change->patient_id);
        $this->assertSame($this->clinic->id, $change->clinic_id);
        $this->assertSame('منى', $change->old_name);
        $this->assertSame('منى أحمد حسن', $change->new_name);
        $this->assertSame('+201012225521', $change->old_phone);
        $this->assertSame('+201098765432', $change->new_phone);
        $this->assertSame(PatientDetailChangeSource::PATIENT_PAGE, $change->source);
        $this->assertSame($this->secretary->id, $change->changed_by);
    }

    public function test_only_the_side_that_changed_is_filled(): void
    {
        $this->update(['name' => 'منى', 'phone' => '01098765432'])->assertOk();

        $change = PatientDetailChange::sole();

        $this->assertNull($change->old_name);
        $this->assertNull($change->new_name);
        $this->assertSame('+201098765432', $change->new_phone);
    }

    public function test_saving_without_a_change_records_nothing(): void
    {
        $this->update(['name' => 'منى', 'phone' => '+201012225521'])->assertOk();

        $this->assertSame(0, PatientDetailChange::count());
    }

    public function test_every_change_is_kept_newest_first(): void
    {
        $this->update(['name' => 'منى أحمد حسن', 'phone' => '01012225521'])->assertOk();
        $this->update(['name' => 'منى أحمد علي', 'phone' => '01012225521'])->assertOk();

        $this->assertSame(
            ['منى أحمد علي', 'منى أحمد حسن'],
            $this->patient->detailChanges()->pluck('new_name')->all(),
        );
    }

    public function test_a_refused_change_records_nothing(): void
    {
        Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201098765432']);

        $this->update(['name' => 'منى أحمد حسن', 'phone' => '01098765432'])->assertStatus(422);

        $this->assertSame(0, PatientDetailChange::count());
    }

    public function test_a_name_corrected_while_booking_is_recorded_too(): void
    {
        app(PatientService::class)->findOrCreate(
            $this->clinic,
            'منى محمود حسن',
            PhoneNumber::parse('01012225521', $this->clinic->country_code),
            updateName: true,
        );

        $change = PatientDetailChange::sole();

        $this->assertSame('منى', $change->old_name);
        $this->assertSame('منى محمود حسن', $change->new_name);
        $this->assertNull($change->new_phone);
        $this->assertSame(PatientDetailChangeSource::BOOKING, $change->source);
        $this->assertSame($this->secretary->id, $change->changed_by);
    }

    public function test_the_patient_file_carries_the_changes(): void
    {
        $this->update(['name' => 'منى أحمد حسن', 'phone' => '01098765432'])
            ->assertOk()
            ->assertJsonPath('data.detail_changes.0.old_name', 'منى')
            ->assertJsonPath('data.detail_changes.0.new_name', 'منى أحمد حسن')
            ->assertJsonPath('data.detail_changes.0.old_phone.value', '+201012225521')
            ->assertJsonPath('data.detail_changes.0.new_phone.value', '+201098765432')
            ->assertJsonPath('data.detail_changes.0.source.value', 'patient_page')
            ->assertJsonPath('data.detail_changes.0.changed_by.id', $this->secretary->id);

        $this->getJson(route('api.v1.patients.show', $this->patient))
            ->assertOk()
            ->assertJsonCount(1, 'data.detail_changes');
    }

    /** A new name must be in three parts; the short one on file may stay. */
    public function test_a_changed_name_must_be_in_three_parts(): void
    {
        $this->update(['name' => 'منى أحمد', 'phone' => '01098765432'])
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['name']]]);

        $this->assertSame('منى', $this->patient->fresh()->name);
    }
}
