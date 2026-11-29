<?php

namespace App\Actions\Clinic;

use App\Enums\DayOfWeek;
use App\Enums\UserRole;
use App\Models\Clinic;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * Gives a freshly created clinic everything it needs to be usable:
 * its specialty's default visit types, and a full seven-day week.
 *
 * Idempotent — running it again on a provisioned clinic changes nothing.
 */
class ProvisionClinicAction
{
    public function execute(Clinic $clinic, ?string $ownerPassword = null): Clinic
    {
        return DB::transaction(function () use ($clinic, $ownerPassword) {
            $this->seedVisitTypes($clinic);
            $this->seedWeek($clinic);
            $this->ensureSharedOwner($clinic, $ownerPassword);

            return $clinic->refresh();
        });
    }

    /**
     * Copies the specialty's default visit types. Prices start at zero — the
     * owner sets them before booking, since price is snapshotted per booking.
     */
    private function seedVisitTypes(Clinic $clinic): void
    {
        if ($clinic->visitTypes()->exists()) {
            return;
        }

        $defaults = $clinic->specialty?->defaultVisitTypes ?? collect();

        foreach ($defaults as $index => $default) {
            $clinic->visitTypes()->create([
                'name' => $default->name_ar,
                'duration_minutes' => $default->duration_minutes,
                'price' => 0,
                'is_active' => true,
                // Every specialty lists its new-concern visit type first; the
                // owner can move the flag afterwards.
                'is_new_patient_type' => $index === 0,
                // Offered on the public page by default. A returning patient
                // usually wants a follow-up, so starting with only the
                // new-patient type would be wrong for most of them. The clinic
                // takes individual types back off the list if it wants to.
                'is_self_bookable' => true,
                'sort_order' => $default->sort_order,
            ]);
        }
    }

    /**
     * Creates all seven days, closed. The owner opens the ones they work and
     * adds periods — there is no implicit "open by default" day.
     */
    private function seedWeek(Clinic $clinic): void
    {
        // The first branch's week, which the rows below are created in.
        $existing = $clinic->schedules()->where('branch_id', $clinic->firstBranchId())->pluck('day_of_week')->all();

        foreach (DayOfWeek::week() as $day) {
            if (in_array($day, $existing, true) || in_array($day->value, $existing, true)) {
                continue;
            }

            $clinic->schedules()->create([
                'day_of_week' => $day,
                'is_open' => false,
            ]);
        }
    }

    /**
     * V1 uses one shared clinic login. It is still stored as a User so
     * Sanctum tokens, abilities and audit columns keep using the normal path.
     *
     * The login is created here once, and from then on belongs to the Users
     * resource. This runs on every save of the clinic in the dashboard, so it
     * must not copy clinic fields onto the account: doing so silently undid
     * edits made on the Users page — and once rewrote a live clinic's login
     * email, locking it out of the app. The only thing a clinic save may
     * change is the password, and only when one was typed on purpose.
     *
     * An inactive clinic is refused at the session and API middleware on its
     * own, so the account's active flag does not need to follow the clinic.
     */
    private function ensureSharedOwner(Clinic $clinic, ?string $password): void
    {
        /** @var User|null $owner */
        $owner = $clinic->staff()->role(UserRole::CLINIC)->first();

        if ($owner !== null) {
            if (filled($password)) {
                $owner->update(['password' => $password]);
            }

            return;
        }

        if (blank($password)) {
            return;
        }

        $phone = $clinic->phone === null
            ? null
            : PhoneNumber::tryParse($clinic->phone, $clinic->country_code)?->e164;

        if ($phone === null) {
            return;
        }

        $owner = new User([
            'name' => $clinic->name,
            'email' => 'clinic-'.$clinic->id.'@doctor1.local',
            'password' => $password,
            'role' => UserRole::CLINIC,
            // The one shared login is the doctor's as much as anyone's.
            'is_owner' => true,
            'phone' => $phone,
            'locale' => config('clinic.api.default_locale'),
            'is_active' => $clinic->is_active,
        ]);
        $owner->email_verified_at = now();
        $owner->save();

        $owner->clinics()->syncWithoutDetaching([$clinic->id]);
    }
}
