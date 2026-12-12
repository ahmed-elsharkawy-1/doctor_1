<?php

namespace App\Models;

use App\Enums\ClinicDayAction;
use App\Enums\ClinicDayChangeSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a clinic's day — see ClinicDayAction. Written by
 * ClinicDayLog only, and never edited.
 */
class ClinicDayChange extends Model
{
    protected $fillable = [
        'clinic_id',
        'branch_id',
        'date',
        'action',
        'source',
        'details',
        'changed_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'action' => ClinicDayAction::class,
            'source' => ClinicDayChangeSource::class,
            'details' => 'array',
        ];
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
