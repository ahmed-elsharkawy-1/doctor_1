<?php

namespace Tests\Feature\Patient;

use App\Models\Patient;
use App\Support\PersonKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Each patient carries the anonymous person key the product team sees, so a
 * key found in any file — however old — still finds its patient.
 */
class PersonKeyTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();
    }

    public function test_a_new_patient_gets_the_key_of_their_phone(): void
    {
        $patient = Patient::create(['clinic_id' => $this->clinic->id, 'name' => 'مريض', 'phone' => '+201012345678']);

        $this->assertSame(PersonKey::for('+201012345678'), $patient->fresh()->person_key);
    }

    /** The same number at another clinic is the same person. */
    public function test_the_same_phone_at_two_clinics_shares_a_key(): void
    {
        $here = Patient::create(['clinic_id' => $this->clinic->id, 'name' => 'مريض', 'phone' => '+201012345678']);
        $there = Patient::create(['clinic_id' => $this->otherClinic()->id, 'name' => 'مريض', 'phone' => '+201012345678']);

        $this->assertNotNull($here->fresh()->person_key);
        $this->assertSame($here->fresh()->person_key, $there->fresh()->person_key);
    }

    /** Set once: a key in last month's file must still find them. */
    public function test_the_key_never_changes_after_it_is_set(): void
    {
        $patient = Patient::create(['clinic_id' => $this->clinic->id, 'name' => 'مريض', 'phone' => '+201012345678']);
        $key = $patient->fresh()->person_key;
        $this->assertNotNull($key);

        $patient->update(['phone' => '+201099999999']);
        $patient->forceFill(['person_key' => 'Pffffffffffffffff'])->save();

        $this->assertSame($key, $patient->fresh()->person_key);
    }

    public function test_the_backfill_fills_only_patients_without_a_key(): void
    {
        $missing = Patient::create(['clinic_id' => $this->clinic->id, 'name' => 'أ', 'phone' => '+201011111111']);
        Patient::query()->whereKey($missing->id)->update(['person_key' => null]);
        $kept = Patient::create(['clinic_id' => $this->clinic->id, 'name' => 'ب', 'phone' => '+201022222222']);
        Patient::query()->whereKey($kept->id)->update(['person_key' => 'Pkeptkeptkeptkept']);

        $this->artisan('patients:backfill-person-keys', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($missing->fresh()->person_key);

        $this->artisan('patients:backfill-person-keys')->assertSuccessful();

        $this->assertSame(PersonKey::for('+201011111111'), $missing->fresh()->person_key);
        $this->assertSame('Pkeptkeptkeptkept', $kept->fresh()->person_key);
    }
}
