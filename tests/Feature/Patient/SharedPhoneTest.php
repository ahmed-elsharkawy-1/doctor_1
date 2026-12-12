<?php

namespace Tests\Feature\Patient;

use App\Enums\ApiErrorCode;
use App\Enums\DayOfWeek;
use App\Enums\WhatsAppOptOutSource;
use App\Exceptions\ApiException;
use App\Models\Booking;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\Specialty;
use App\Services\V1\Patients\PatientService;
use App\Services\V1\Patients\WhatsAppConsentService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * Several patients on one phone (phase 3b): a mother booking for her
 * children, each with their own file, history and class.
 */
class SharedPhoneTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private const E164 = '+201012225521';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClinic();
        $this->clinic->update(['shared_phones_enabled' => true]);
    }

    private function service(): PatientService
    {
        return app(PatientService::class);
    }

    private function phone(): PhoneNumber
    {
        return PhoneNumber::parse(self::E164, $this->clinic->country_code);
    }

    private function onPhone(string $name, array $attributes = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'clinic_id' => $this->clinic->id,
            'phone' => self::E164,
            'name' => $name,
        ], $attributes));
    }

    public function test_a_second_name_on_a_number_gets_its_own_file(): void
    {
        $mother = $this->onPhone('منى أحمد علي');

        $child = $this->service()->findOrCreate($this->clinic, 'يوسف محمد حسن', $this->phone(), newPatient: true);

        $this->assertNotSame($mother->id, $child->id);
        $this->assertSame(self::E164, $child->phone);
        $this->assertNotSame($mother->person_key, $child->person_key);
        $this->assertCount(2, $this->service()->atPhone($this->clinic, $this->phone()));
    }

    /** One person keeps one key at every clinic, whoever of the family came first. */
    public function test_keys_stay_the_same_across_clinics_whoever_came_first(): void
    {
        $there = Clinic::factory()->create();
        $mother = $this->service()->findOrCreate($there, 'منى أحمد علي', PhoneNumber::parse(self::E164, $there->country_code));

        // Here the child came first, then the mother.
        $child = $this->service()->findOrCreate($this->clinic, 'يوسف محمد حسن', $this->phone());
        $motherHere = $this->service()->findOrCreate($this->clinic, 'منى أحمد علي', $this->phone(), newPatient: true);

        $this->assertSame($mother->person_key, $motherHere->person_key);
        $this->assertNotSame($mother->person_key, $child->person_key);
    }

    public function test_without_the_new_flag_a_known_number_keeps_booking_its_patient(): void
    {
        $mother = $this->onPhone('منى أحمد علي');

        $patient = $this->service()->findOrCreate($this->clinic, 'يوسف محمد حسن', $this->phone());

        $this->assertSame($mother->id, $patient->id);
    }

    public function test_the_name_picks_among_the_patients_on_a_number(): void
    {
        $this->onPhone('منى أحمد علي');
        $child = $this->onPhone('يوسف محمد حسن');

        // Spelled with a hamza the file does not have.
        $found = $this->service()->findByPhone($this->clinic, $this->phone(), 'يوسف محمد  حسن');

        $this->assertSame($child->id, $found->id);
    }

    public function test_a_name_already_on_the_number_is_not_made_twice(): void
    {
        $child = $this->onPhone('عزه محمد حسن');

        $again = $this->service()->createAtPhone($this->clinic, 'عزة محمد حسن', $this->phone());

        $this->assertSame($child->id, $again->id);
        $this->assertSame(1, Patient::count());
    }

    public function test_a_number_holds_only_so_many_patients(): void
    {
        config(['clinic.self_booking.reliability.patients_per_phone' => ['default' => 2]]);
        $this->onPhone('منى أحمد علي');
        $this->onPhone('يوسف محمد حسن');

        try {
            $this->service()->createAtPhone($this->clinic, 'سلمى محمد حسن', $this->phone());
            $this->fail('A third name was let onto a full number.');
        } catch (ApiException $e) {
            $this->assertSame(ApiErrorCode::PHONE_FULL, $e->errorCode);
        }

        $this->assertSame(2, Patient::count());
    }

    public function test_a_childrens_clinic_allows_more_names_per_number(): void
    {
        config(['clinic.self_booking.reliability.patients_per_phone' => ['default' => 3, 'pediatrics' => 6]]);

        $this->assertSame(3, $this->service()->perPhoneCap($this->clinic->fresh()));

        $specialty = Specialty::query()->firstOrCreate(['slug' => 'pediatrics'], ['name_ar' => 'أطفال', 'name_en' => 'Pediatrics']);
        $this->clinic->update(['specialty_id' => $specialty->id]);

        $this->assertSame(6, $this->service()->perPhoneCap($this->clinic->fresh()));
    }

    public function test_a_stop_from_the_number_covers_everyone_on_it(): void
    {
        $mother = $this->onPhone('منى أحمد علي', ['whatsapp_opt_in_at' => now()]);
        $child = $this->onPhone('يوسف محمد حسن', ['whatsapp_opt_in_at' => now()]);

        app(WhatsAppConsentService::class)->stop($mother, WhatsAppOptOutSource::CLINIC);

        $this->assertNotNull($child->fresh()->whatsapp_opted_out_at);

        app(WhatsAppConsentService::class)->resume($child->fresh());

        $this->assertNull($mother->fresh()->whatsapp_opted_out_at);
    }

    public function test_a_new_name_on_a_stopped_number_starts_stopped(): void
    {
        $this->onPhone('منى أحمد علي', ['whatsapp_opted_out_at' => now(), 'whatsapp_opt_out_source' => WhatsAppOptOutSource::PATIENT]);

        $child = $this->service()->createAtPhone($this->clinic, 'يوسف محمد حسن', $this->phone());

        $this->assertNotNull($child->whatsapp_opted_out_at);
        $this->assertNull($child->whatsapp_opt_in_at);
    }

    public function test_the_lookup_lists_everyone_on_the_number(): void
    {
        Sanctum::actingAs($this->secretary);
        $mother = $this->onPhone('منى أحمد علي');
        $child = $this->onPhone('يوسف محمد حسن');

        $this->postJson(route('api.v1.patients.lookup'), ['phone' => '01012225521', 'name' => 'يوسف محمد حسن'])
            ->assertOk()
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.patient.id', $child->id)
            ->assertJsonPath('data.patients.0.id', $mother->id)
            ->assertJsonPath('data.patients.1.id', $child->id)
            ->assertJsonPath('data.phone_full', false);
    }

    public function test_the_api_books_a_new_patient_on_a_known_number_when_asked(): void
    {
        Sanctum::actingAs($this->owner);
        $mother = $this->onPhone('منى أحمد علي');

        $response = $this->postJson(route('api.v1.bookings.store'), $this->bookingPayload([
            'patient_name' => 'يوسف محمد حسن',
            'new_patient' => true,
        ]))->assertCreated();

        $this->assertNotSame($mother->id, $response->json('data.patient.id'));
        $this->assertSame('يوسف محمد حسن', $response->json('data.patient.name'));
    }

    public function test_the_api_refuses_a_new_patient_on_a_full_number(): void
    {
        Sanctum::actingAs($this->owner);
        config(['clinic.self_booking.reliability.patients_per_phone' => ['default' => 1]]);
        $this->onPhone('منى أحمد علي');

        $this->postJson(route('api.v1.bookings.store'), $this->bookingPayload([
            'patient_name' => 'يوسف محمد حسن',
            'new_patient' => true,
        ]))
            ->assertStatus(422)
            ->assertJsonPath('error.code', ApiErrorCode::PHONE_FULL->value);
    }

    /*
     * Several patients on the number and none of them named: the API asks
     * rather than booking (and maybe renaming) the newest. An older app build
     * never sends `new_patient`, so this used to land on the wrong file.
     */
    public function test_the_api_refuses_a_name_that_is_none_of_several_on_the_number(): void
    {
        Sanctum::actingAs($this->owner);
        $mother = $this->onPhone('منى أحمد علي');
        $child = $this->onPhone('يوسف محمد حسن');

        $this->postJson(route('api.v1.bookings.store'), $this->bookingPayload([
            'patient_name' => 'سارة محمد حسن',
            'update_patient_name' => true,
        ]))
            ->assertStatus(409)
            ->assertJsonPath('error.code', ApiErrorCode::PATIENT_NOT_CHOSEN->value)
            ->assertJsonPath('error.details.patients.0.id', $mother->id)
            ->assertJsonPath('error.details.patients.1.id', $child->id);

        $this->assertSame(0, $this->clinic->bookings()->count());
        $this->assertSame('يوسف محمد حسن', $child->fresh()->name);
    }

    public function test_the_api_books_the_named_one_of_several_on_the_number(): void
    {
        Sanctum::actingAs($this->owner);
        $this->onPhone('منى أحمد علي');
        $child = $this->onPhone('يوسف محمد حسن');

        $this->postJson(route('api.v1.bookings.store'), $this->bookingPayload(['patient_name' => 'يوسف محمد حسن']))
            ->assertCreated()
            ->assertJsonPath('data.patient.id', $child->id);
    }

    /** A mother sharing her number with her child can still have her name corrected. */
    public function test_a_patient_on_a_shared_number_can_be_renamed_in_place(): void
    {
        $mother = $this->onPhone('منى احمد علي');
        $this->onPhone('يوسف محمد حسن');

        $this->service()->updateDetails($this->clinic, $mother, 'منى أحمد علي', '01012225521');

        $this->assertSame('منى أحمد علي', $mother->fresh()->name);
        $this->assertSame(self::E164, $mother->fresh()->phone);
    }

    /*
     * A booking that adds a patient to a number keeps the number's lock until
     * it commits, so a second booking cannot look before the first patient is
     * visible and make them twice.
     */
    public function test_a_booking_holds_the_phone_lock_until_its_booking_is_written(): void
    {
        Sanctum::actingAs($this->owner);
        $heldWhileWriting = null;

        Booking::creating(function () use (&$heldWhileWriting): void {
            $lock = Cache::lock('patients:phone:'.$this->clinic->id.':'.self::E164, 10);
            $heldWhileWriting = ! $lock->get();

            if (! $heldWhileWriting) {
                $lock->release();
            }
        });

        $this->postJson(route('api.v1.bookings.store'), $this->bookingPayload(['patient_name' => 'يوسف محمد حسن']))
            ->assertCreated();

        $this->assertTrue($heldWhileWriting);
    }

    /** The lock outlives a booking's wait for its day lock and its run under it. */
    public function test_the_phone_lock_lasts_as_long_as_a_booking_may_hold_it(): void
    {
        $key = 'patients:phone:'.$this->clinic->id.':'.self::E164;
        $held = config('clinic.locking.day_lock_wait_seconds') + config('clinic.locking.day_lock_ttl_seconds');

        $stillHeld = $this->service()->withPhoneLock($this->clinic, $this->phone(), function () use ($key, $held): bool {
            $this->travel($held)->seconds();

            return Cache::lock($key, 10)->get() === false;
        });

        $this->assertTrue($stillHeld);
    }

    public function test_a_profile_edit_still_refuses_a_number_someone_else_has(): void
    {
        $this->onPhone('منى أحمد علي');
        $other = Patient::factory()->create(['clinic_id' => $this->clinic->id, 'phone' => '+201099999999', 'name' => 'سارة أحمد علي']);

        $this->expectException(ApiException::class);

        $this->service()->updateDetails($this->clinic, $other, $other->name, '01012225521');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function bookingPayload(array $overrides): array
    {
        // Tomorrow, whatever day it is: "next Saturday" run on a Saturday is
        // a week away, past the booking window.
        $day = now($this->clinic->timezone)->addDay();
        $schedule = $this->clinic->scheduleFor(DayOfWeek::fromDate($day));
        $schedule->update(['is_open' => true]);
        if ($schedule->periods()->count() === 0) {
            $schedule->periods()->create(['start_time' => '09:00', 'end_time' => '12:00']);
        }

        return array_merge([
            'phone' => '01012225521',
            'visit_type_id' => $this->clinic->visitTypes()->value('id'),
            'date' => $day->toDateString(),
            'start_time' => '09:00',
        ], $overrides);
    }
}
