<?php

namespace App\Models;

use App\Enums\PatientDetailChangeSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a patient's name or phone. A side that did not change is
 * null on both its old and new columns.
 */
class PatientDetailChange extends Model
{
    protected $fillable = [
        'clinic_id',
        'patient_id',
        'old_name',
        'new_name',
        'old_phone',
        'new_phone',
        'source',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'source' => PatientDetailChangeSource::class,
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
