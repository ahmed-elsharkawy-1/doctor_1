<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Enums\PatientResponse;
use App\Enums\PatientResponseSource;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Reservations\Pages\ListReservations;
use App\Filament\Admin\Resources\Reservations\ReservationResource;
use App\Models\Booking;
use App\Models\BookingLinkOpen;
use App\Models\BookingReview;
use App\Models\OutboundMessage;
use App\Models\Patient;
use App\Models\User;
use App\Services\V1\Messaging\WhatsAppMessagingService;
use App\Services\V1\Reservations\ReservationExport;
use App\Support\PersonKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\InteractsWithClinic;
use Tests\TestCase;

/**
 * The product team's reservations page: one row per reservation, every
 * column in the CSV, and patients never named — a person key and a patient
 * code only.
 */
class ReservationsPageTest extends TestCase
{
    use InteractsWithClinic, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-12 12:00:00', 'Africa/Cairo'));

        $this->setUpClinic();
        $this->admin = User::factory()->create(['role' => UserRole::SUPER_ADMIN]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function booking(array $attributes = [], ?string $phone = null, $clinic = null): Booking
    {
        $clinic ??= $this->clinic;

        // The patient is made with their phone: the person key is set once,
        // when the patient is created.
        if ($phone !== null) {
            $attributes['patient_id'] ??= Patient::create(['clinic_id' => $clinic->id, 'name' => 'اسم سري', 'phone' => $phone])->id;
        }

        return Booking::factory()
            ->forClinic($clinic)
            ->at(Carbon::parse('2026-09-10 19:00', 'Africa/Cairo'), 20)
            ->create($attributes);
    }

    /**
     * @return list<array<string, string>>
     */
    private function csv(?callable $configure = null): array
    {
        $page = Livewire::actingAs($this->admin)->test(ListReservations::class);

        if ($configure !== null) {
            $configure($page);
        }

        $response = $page->instance()->export();

        ob_start();
        $response->sendContent();
        $raw = ob_get_clean();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $raw);

        $lines = array_map('str_getcsv', array_filter(explode("\n", substr($raw, 3)), 'strlen'));
        $header = array_shift($lines);
        $this->assertSame(ReservationExport::COLUMNS, $header);

        return array_map(fn (array $line): array => array_combine($header, $line), $lines);
    }

    /** @param list<array<string, string>> $rows */
    private function rowFor(array $rows, Booking $booking): array
    {
        $row = collect($rows)->firstWhere('reservation_id', (string) $booking->id);
        $this->assertNotNull($row, 'no row for booking '.$booking->id);

        return $row;
    }

    public function test_only_super_admins_reach_it(): void
    {
        $this->actingAs($this->owner, 'admin')
            ->get('/'.config('clinic.panel.path').'/reservations')
            ->assertForbidden();

        $this->assertFalse(ReservationResource::canViewAny());

        $this->actingAs($this->admin, 'admin');
        $this->assertTrue(ReservationResource::canViewAny());
        $this->assertFalse(ReservationResource::canCreate());
        $this->assertFalse(ReservationResource::canEdit(new Booking));
        $this->assertFalse(ReservationResource::canDelete(new Booking));
    }

    public function test_the_page_lists_reservations_without_names_or_phones(): void
    {
        $booking = $this->booking(phone: '+201012345678');

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$booking])
            ->assertSee(PersonKey::for('+201012345678'))
            ->assertSee($booking->patient->code)
            ->assertDontSee('اسم سري')
            ->assertDontSee('1012345678');
    }

    public function test_the_csv_carries_the_whole_story_of_a_visit(): void
    {
        $visit = $this->booking([
            'status' => BookingStatus::DONE,
            'source' => BookingSource::PATIENT_WEB,
            'arrived_at' => '2026-09-10 19:07:00',
            'queue_entered_at' => '2026-09-10 19:07:00',
            'called_in_at' => '2026-09-10 19:31:00',
            'completed_at' => '2026-09-10 19:49:00',
            'patient_response' => PatientResponse::CONFIRMED,
            'patient_response_source' => PatientResponseSource::WHATSAPP,
            'patient_responded_at' => '2026-09-10 11:05:00',
            'closed_by' => ClosedBy::CLINIC,
        ], phone: '+201012345678');
        $visit->forceFill(['created_at' => '2026-09-08 19:00:00'])->saveQuietly();

        OutboundMessage::create([
            'clinic_id' => $this->clinic->id, 'patient_id' => $visit->patient_id, 'booking_id' => $visit->id,
            'template_key' => WhatsAppMessagingService::DAILY_REMINDER_KEY, 'type' => 'template',
            'rendered_body' => 'x', 'status' => 'read',
        ]);
        BookingLinkOpen::recordFirst($visit);
        BookingReview::create([
            'booking_id' => $visit->id, 'clinic_id' => $this->clinic->id, 'doctor_id' => $visit->doctor_id,
            'patient_id' => $visit->patient_id, 'rating' => 'very_good', 'comment' => 'تعليق خاص', 'submitted_at' => now(),
        ]);

        $row = $this->rowFor($this->csv(), $visit);

        $this->assertSame(PersonKey::for('+201012345678'), $row['person_key']);
        $this->assertSame((string) $visit->patient->code, $row['patient_code']);
        $this->assertSame('done', $row['status']);
        $this->assertSame('clinic', $row['closed_by']);
        $this->assertSame('no', $row['closed_by_inferred']);
        $this->assertSame('patient_web', $row['source']);
        $this->assertSame('2026-09-10 19:00:00', $row['appointment_at']);
        $this->assertSame('48', $row['hours_booked_ahead']);
        $this->assertSame('7', $row['minutes_late']);
        $this->assertSame('24', $row['minutes_waiting']);
        $this->assertSame('24', $row['minutes_waited_past_appointment']);
        $this->assertSame('18', $row['visit_minutes']);
        $this->assertSame('2026-09-10 19:49:00', $row['closed_at']);
        $this->assertSame('read', $row['morning_reminder']);
        $this->assertSame('confirmed', $row['patient_reply']);
        $this->assertSame('whatsapp', $row['patient_reply_source']);
        $this->assertSame('very_good', $row['review_rating']);
        $this->assertSame('2026-09-12 12:00:00', $row['tracking_link_first_opened_at']);
        $this->assertSame('1', $row['patient_booking_number']);
        $this->assertSame($visit->visitType->is_new_patient_type ? 'yes' : 'no', $row['new_patient_visit_type']);
    }

    /** Nothing that names the patient, and no free text, leaves in the file. */
    public function test_the_csv_never_carries_a_name_a_phone_or_free_text(): void
    {
        $booking = $this->booking(['notes' => 'ملاحظة السكرتيرة'], phone: '+201012345678');
        BookingReview::create([
            'booking_id' => $booking->id, 'clinic_id' => $this->clinic->id, 'doctor_id' => $booking->doctor_id,
            'patient_id' => $booking->patient_id, 'rating' => 'bad', 'comment' => 'تعليق خاص', 'submitted_at' => now(),
        ]);

        $flat = json_encode($this->csv(), JSON_UNESCAPED_UNICODE);

        // Age is never collected and goes stale where typed once: not exported.
        $this->assertNotContains('patient_age', ReservationExport::COLUMNS);

        foreach (['اسم سري', '1012345678', 'ملاحظة السكرتيرة', 'تعليق خاص'] as $secret) {
            $this->assertStringNotContainsString($secret, $flat);
        }
    }

    /** One person, one key — across their bookings and across clinics; another number, another key. */
    public function test_the_person_key_follows_the_phone_number(): void
    {
        $first = $this->booking(phone: '+201012345678');
        $elsewhere = $this->booking(phone: '+201012345678', clinic: $this->otherClinic());
        $someoneElse = $this->booking(phone: '+201099999999');

        $rows = $this->csv();

        $this->assertSame($this->rowFor($rows, $first)['person_key'], $this->rowFor($rows, $elsewhere)['person_key']);
        $this->assertNotSame($this->rowFor($rows, $first)['person_key'], $this->rowFor($rows, $someoneElse)['person_key']);
    }

    public function test_a_cancellation_says_how_close_to_the_visit_it_came(): void
    {
        $cancelled = $this->booking([
            'status' => BookingStatus::CANCELLED,
            'cancel_reason' => CancelReason::PATIENT_CANCELLED,
            'cancelled_at' => '2026-09-10 17:30:00',
            'closed_by' => ClosedBy::WHATSAPP,
        ]);

        $row = $this->rowFor($this->csv(), $cancelled);

        $this->assertSame('90', $row['minutes_cancelled_before_appointment']);
        $this->assertSame('2026-09-10 17:30:00', $row['cancelled_at']);
        $this->assertSame('whatsapp', $row['closed_by']);
        $this->assertSame('patient_cancelled', $row['cancel_reason']);

        // On the page: the date, the time and how far ahead, with the reason.
        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->assertSee('10/09 17:30')
            ->assertSee(__('filament.reservation.before', ['time' => __('filament.reservation.duration_hm', ['h' => 1, 'm' => 30])]))
            ->assertSee(CancelReason::PATIENT_CANCELLED->label());
    }

    /**
     * Came 10 minutes early and went in 30 minutes after the appointment:
     * 40 minutes since arrival, but only 30 the clinic kept them waiting.
     * The page says early or late in words, never a bare minus sign.
     */
    public function test_an_early_patient_waits_only_from_the_appointment(): void
    {
        $early = $this->booking([
            'status' => BookingStatus::DONE,
            'arrived_at' => '2026-09-10 18:50:00',
            'called_in_at' => '2026-09-10 19:30:00',
            'completed_at' => '2026-09-10 19:45:00',
        ]);

        $row = $this->rowFor($this->csv(), $early);

        $this->assertSame('-10', $row['minutes_late']);
        $this->assertSame('40', $row['minutes_waiting']);
        $this->assertSame('30', $row['minutes_waited_past_appointment']);

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->assertTableColumnStateSet('minutes_late', __('filament.reservation.early', ['m' => 10]), $early)
            ->assertTableColumnStateSet('minutes_waiting', 30, $early);
    }

    /** Called in before their time: no waiting at all, not a negative one. */
    public function test_going_in_before_the_appointment_is_no_wait(): void
    {
        $booking = $this->booking([
            'status' => BookingStatus::DONE,
            'arrived_at' => '2026-09-10 18:40:00',
            'called_in_at' => '2026-09-10 18:55:00',
            'completed_at' => '2026-09-10 19:10:00',
        ]);

        $this->assertSame('0', $this->rowFor($this->csv(), $booking)['minutes_waited_past_appointment']);
    }

    public function test_on_time_and_late_read_as_words_on_the_page(): void
    {
        $this->booking(['status' => BookingStatus::DONE, 'arrived_at' => '2026-09-10 19:00:00', 'called_in_at' => '2026-09-10 19:05:00', 'completed_at' => '2026-09-10 19:20:00']);
        $this->booking(['status' => BookingStatus::DONE, 'arrived_at' => '2026-09-10 19:12:00', 'called_in_at' => '2026-09-10 19:20:00', 'completed_at' => '2026-09-10 19:30:00']);

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->assertSee(__('filament.reservation.on_time'))
            ->assertSee(__('filament.reservation.late', ['m' => 12]));
    }

    /**
     * "Incomplete" is the night job closing a visit that never went in, hours
     * after it — not a cancellation, so no cancel time and no "minutes before".
     */
    public function test_an_incomplete_visit_has_no_cancel_time(): void
    {
        $incomplete = $this->booking([
            'status' => BookingStatus::CANCELLED,
            'cancel_reason' => CancelReason::INCOMPLETE,
            'arrived_at' => '2026-09-10 19:05:00',
            'cancelled_at' => '2026-09-11 06:00:03',
            'closed_by' => ClosedBy::DAILY_JOB,
        ]);

        $row = $this->rowFor($this->csv(), $incomplete);

        $this->assertSame('', $row['cancelled_at']);
        $this->assertSame('', $row['minutes_cancelled_before_appointment']);
        $this->assertSame('2026-09-11 06:00:03', $row['closed_at']);

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->assertDontSee('11/09 06:00');
    }

    /**
     * Excel turns a key of digits, or digits around one "e", into a number
     * and the key is lost. Starting with a letter keeps every key text.
     */
    public function test_a_person_key_always_starts_with_a_letter(): void
    {
        foreach (range(1, 300) as $i) {
            $this->assertMatchesRegularExpression('/^P[0-9a-f]{16}$/', PersonKey::for('+2010'.str_pad((string) $i, 8, '0', STR_PAD_LEFT)));
        }
    }

    /** cancelled_at is a cancellation's time only: a no-show's marking time stays in closed_at. */
    public function test_a_no_show_has_no_cancel_time(): void
    {
        $noShow = $this->booking([
            'status' => BookingStatus::NO_SHOW,
            'cancelled_at' => '2026-09-11 06:00:04',
            'closed_by' => ClosedBy::DAILY_JOB,
        ]);

        $row = $this->rowFor($this->csv(), $noShow);

        $this->assertSame('', $row['cancelled_at']);
        $this->assertSame('', $row['minutes_cancelled_before_appointment']);
        $this->assertSame('2026-09-11 06:00:04', $row['closed_at']);
    }

    /** The messages around a visit, and the staff accounts behind it — accounts, not names. */
    public function test_the_messages_and_staff_accounts_of_a_reservation(): void
    {
        $booking = $this->booking([
            'source' => BookingSource::CLINIC,
            'created_by' => $this->secretary->id,
            'patient_response' => PatientResponse::CONFIRMED,
            'patient_response_source' => PatientResponseSource::CLINIC,
            'patient_response_by' => $this->secretary->id,
        ]);
        $message = fn (string $key, string $status, ?string $sentAt = null) => OutboundMessage::create([
            'clinic_id' => $this->clinic->id, 'patient_id' => $booking->patient_id, 'booking_id' => $booking->id,
            'template_key' => $key, 'type' => 'template', 'rendered_body' => 'x', 'status' => $status, 'sent_at' => $sentAt,
        ]);
        $message(WhatsAppMessagingService::VISIT_GUIDELINES_KEY, 'read');
        $message(WhatsAppMessagingService::REMINDER_KEY, 'delivered', '2026-09-10 18:00:00');
        $message(WhatsAppMessagingService::DELAYED_KEY, 'read');

        $row = $this->rowFor($this->csv(), $booking);

        $this->assertSame('read', $row['visit_guidelines_message']);
        $this->assertSame('delivered', $row['turn_alert']);
        $this->assertSame('2026-09-10 18:00:00', $row['turn_alert_sent_at']);
        $this->assertSame('read', $row['delay_message']);
        $this->assertSame((string) $this->secretary->id, $row['booked_by_account_id']);
        $this->assertSame((string) $this->secretary->id, $row['reply_recorded_by_account_id']);
        $this->assertStringNotContainsString($this->secretary->name, json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_reservation_can_be_found_by_its_number(): void
    {
        // One patient (code 60001) with three bookings, numbered 1 to 3:
        // searching 2 can only match the reservation number.
        $first = $this->booking();
        $wanted = $this->booking(['patient_id' => $first->patient_id]);
        $other = $this->booking(['patient_id' => $first->patient_id]);
        $this->assertStringNotContainsString((string) $wanted->id, (string) $first->patient->code);

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->searchTable((string) $wanted->id)
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords([$first, $other]);
    }

    public function test_the_second_booking_of_a_patient_is_numbered_two(): void
    {
        $first = $this->booking();
        $second = Booking::factory()->forClinic($this->clinic)
            ->at(Carbon::parse('2026-09-11 19:00', 'Africa/Cairo'), 20)
            ->create(['patient_id' => $first->patient_id]);

        $this->assertSame('2', $this->rowFor($this->csv(), $second)['patient_booking_number']);
    }

    /** Demo bookings would skew every number, so test clinics are out unless asked for. */
    public function test_test_clinics_are_left_out_by_default(): void
    {
        $real = $this->booking();
        $test = $this->otherClinic();
        $test->update(['is_test' => true]);
        $demo = $this->booking(clinic: $test);

        $ids = array_column($this->csv(), 'reservation_id');
        $this->assertContains((string) $real->id, $ids);
        $this->assertNotContains((string) $demo->id, $ids);

        $ids = array_column($this->csv(fn ($page) => $page->filterTable('real_clinics', false)), 'reservation_id');
        $this->assertContains((string) $demo->id, $ids);
    }

    /**
     * A key the team flagged in a file finds every reservation of that
     * person — at any clinic — with the patient code the clinic looks up.
     */
    public function test_a_person_key_finds_all_their_reservations(): void
    {
        $first = $this->booking(phone: '+201012345678');
        $elsewhere = $this->booking(phone: '+201012345678', clinic: $this->otherClinic());
        $someoneElse = $this->booking(phone: '+201099999999');

        Livewire::actingAs($this->admin)
            ->test(ListReservations::class)
            ->filterTable('real_clinics', false)
            ->searchTable(PersonKey::for('+201012345678'))
            ->assertCanSeeTableRecords([$first, $elsewhere])
            ->assertCanNotSeeTableRecords([$someoneElse]);
    }

    /** The stored key, not one worked out again: a changed phone keeps the old key. */
    public function test_the_file_carries_the_stored_key(): void
    {
        $booking = $this->booking(phone: '+201012345678');
        $key = $booking->patient->fresh()->person_key;
        $booking->patient->update(['phone' => '+201055555555']);

        $this->assertSame($key, $this->rowFor($this->csv(), $booking)['person_key']);
    }

    /** The file is what the filters show, not the whole table. */
    public function test_the_csv_follows_the_filters(): void
    {
        $here = $this->booking();
        $elsewhere = $this->booking(clinic: $this->otherClinic());

        $ids = array_column($this->csv(fn ($page) => $page->filterTable('clinic_id', $this->clinic->id)), 'reservation_id');

        $this->assertSame([(string) $here->id], $ids);
        $this->assertNotContains((string) $elsewhere->id, $ids);
    }

    public function test_a_cell_that_would_run_as_a_formula_is_quoted(): void
    {
        $this->assertSame("'=1+1", ReservationExport::safeCell('=1+1'));
        $this->assertSame('-15', ReservationExport::safeCell(-15));
        $this->assertSame('', ReservationExport::safeCell(null));
    }
}
