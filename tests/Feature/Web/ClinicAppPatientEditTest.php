<?php

namespace Tests\Feature\Web;

use App\Livewire\App\PatientProfile;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The secretary corrects a patient's name and phone on the patient's page.
 */
class ClinicAppPatientEditTest extends TestCase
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
    }

    public function test_the_page_offers_the_edit_button(): void
    {
        $this->actingAs($this->secretary)
            ->get(route('app.patients.show', $this->patient))
            ->assertOk()
            ->assertSee(__('patient.edit.open'));
    }

    public function test_the_form_opens_filled_and_saves(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(PatientProfile::class, ['patient' => $this->patient->id])
            ->call('startEditing')
            ->assertSet('name', 'منى')
            ->assertSet('phone', '+201012225521')
            ->set('name', 'منى أحمد حسن')
            ->set('phone', '01098765432')
            ->call('saveDetails')
            ->assertHasNoErrors()
            ->assertSet('editing', false)
            ->assertSet('notice', __('patient.edit.saved'))
            ->assertSee('منى أحمد حسن');

        $this->assertSame('+201098765432', $this->patient->fresh()->phone);
    }

    public function test_a_taken_phone_shows_under_the_field_and_saves_nothing(): void
    {
        Patient::factory()->create([
            'clinic_id' => $this->clinic->id,
            'name' => 'سارة',
            'phone' => '+201098765432',
        ]);

        $this->actingAs($this->secretary);

        Livewire::test(PatientProfile::class, ['patient' => $this->patient->id])
            ->call('startEditing')
            ->set('name', 'منى أحمد حسن')
            ->set('phone', '01098765432')
            ->call('saveDetails')
            ->assertHasErrors('phone')
            ->assertSet('editing', true)
            ->assertSee('سارة');

        $this->assertSame('منى', $this->patient->fresh()->name);
    }

    public function test_an_empty_name_is_refused(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(PatientProfile::class, ['patient' => $this->patient->id])
            ->call('startEditing')
            ->set('name', '  ')
            ->call('saveDetails')
            ->assertHasErrors(['name' => 'required']);
    }

    public function test_the_page_lists_each_change_with_who_made_it(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(PatientProfile::class, ['patient' => $this->patient->id])
            ->assertDontSeeHtml('data-detail-changes')
            ->call('startEditing')
            ->set('name', 'منى أحمد حسن')
            ->set('phone', '01098765432')
            ->call('saveDetails')
            ->assertSeeHtml('data-detail-changes')
            ->assertSee(__('patient.changes.title'))
            // The old number now shows only in the history, as it is dialled.
            ->assertSee('01012225521')
            ->assertSee('01098765432')
            ->assertSee(__('patient.changes.source.patient_page'))
            ->assertSee(__('patient.changes.by', ['name' => $this->secretary->name]));
    }

    public function test_a_changed_name_must_be_in_three_parts_but_the_one_on_file_may_stay(): void
    {
        $this->actingAs($this->secretary);

        Livewire::test(PatientProfile::class, ['patient' => $this->patient->id])
            ->call('startEditing')
            ->set('name', 'منى أحمد')
            ->call('saveDetails')
            ->assertHasErrors(['name'])
            ->set('name', 'منى')
            ->set('phone', '01098765432')
            ->call('saveDetails')
            ->assertHasNoErrors();

        $this->assertSame('منى', $this->patient->fresh()->name);
    }
}
