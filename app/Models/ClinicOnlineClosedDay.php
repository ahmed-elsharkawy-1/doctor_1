<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A day the clinic closed to bookings from the public page. The clinic still
 * works that day; the secretary books it as usual.
 */
class ClinicOnlineClosedDay extends Model
{
    protected $fillable = [
        'clinic_id',
        'date',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }
}
