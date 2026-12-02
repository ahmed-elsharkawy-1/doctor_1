<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A login's link to a clinic, and whether that clinic is theirs.
 *
 * A link made without saying takes the account's own owner flag, so every
 * place that links a login to a clinic keeps working as it did; the admin
 * user form is where an owner is told apart per clinic.
 */
class ClinicUser extends Pivot
{
    protected $table = 'clinic_user';

    protected function casts(): array
    {
        return ['is_owner' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $link): void {
            if (! array_key_exists('is_owner', $link->getAttributes())) {
                $link->is_owner = (bool) User::query()->whereKey($link->user_id)->value('is_owner');
            }
        });
    }
}
