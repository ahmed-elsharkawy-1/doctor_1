<?php

namespace App\Models;

use App\Enums\PatientLinkStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The clinic's decision about two files with the same name: one person, or
 * two. Stored once per pair, smaller patient id first. See
 * App\Services\V1\Reliability\PatientLinks.
 */
class PatientLink extends Model
{
    protected $fillable = [
        'clinic_id',
        'patient_id',
        'other_patient_id',
        'status',
        'decided_by',
    ];

    protected function casts(): array
    {
        return ['status' => PatientLinkStatus::class];
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
