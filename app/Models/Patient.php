<?php

namespace App\Models;

use App\Enums\BookingStatus;
use App\Enums\OnlineBookingBlockReason;
use App\Enums\WhatsAppOptOutSource;
use App\Support\NameKey;
use App\Support\PersonKey;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected $fillable = [
        'clinic_id',
        'code',
        'name',
        'phone',
        'age',
        'whatsapp_opt_in_at',
        'whatsapp_opted_out_at',
        'whatsapp_opt_out_source',
        'online_booking_blocked_at',
        'online_booking_block_reason',
        'online_booking_allowed_at',
    ];

    protected function casts(): array
    {
        return [
            'age' => 'integer',
            'whatsapp_opt_in_at' => 'datetime',
            'whatsapp_opted_out_at' => 'datetime',
            'whatsapp_opt_out_source' => WhatsAppOptOutSource::class,
            'online_booking_blocked_at' => 'datetime',
            'online_booking_block_reason' => OnlineBookingBlockReason::class,
            'online_booking_allowed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The product team's anonymous key, set once from the phone and never
        // changed after: a key in an old reservations file must still find
        // the patient after a new number or a new APP_KEY.
        static::saving(function (Patient $patient): void {
            if ($patient->exists && filled($patient->getOriginal('person_key'))) {
                $patient->person_key = $patient->getOriginal('person_key');

                return;
            }

            $patient->person_key ??= PersonKey::for($patient->phone);
        });

        // The normalised name two files are matched on (booking reliability).
        static::saving(function (Patient $patient): void {
            if ($patient->isDirty('name') || ! $patient->exists) {
                $patient->name_key = NameKey::for($patient->name);
            }
        });

        static::created(function (Patient $patient): void {
            if (filled($patient->code)) {
                return;
            }

            $patient->forceFill(['code' => self::codeForId($patient->id)])->saveQuietly();
        });

        static::updating(function (Patient $patient): void {
            if ($patient->isDirty('code') && filled($patient->getOriginal('code'))) {
                $patient->code = $patient->getOriginal('code');
            }
        });
    }

    public static function codeForId(int $id): string
    {
        $config = config('clinic.patient_code');

        return str_pad(
            (string) ((int) $config['start_at'] + ($id * (int) $config['step'])),
            (int) $config['min_length'],
            '0',
            STR_PAD_LEFT,
        );
    }

    /** @return BelongsTo<Clinic, $this> */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * Every change to the name or phone, newest first.
     *
     * @return HasMany<PatientDetailChange, $this>
     */
    public function detailChanges(): HasMany
    {
        return $this->hasMany(PatientDetailChange::class)->latest('id');
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /** @return HasMany<Booking, $this> */
    public function completedVisits(): HasMany
    {
        return $this->bookings()->where('status', BookingStatus::DONE);
    }

    /**
     * The visit type of the most recent completed visit — drives the
     * visit-type mismatch warning (SPEC §6.3 of the PRD, §4.3 here).
     */
    public function lastCompletedVisit(): ?Booking
    {
        return $this->completedVisits()->latest('start_at')->first();
    }

    public function isReturning(): bool
    {
        return $this->completedVisits()->exists();
    }

    /** @param Builder<self> $query */
    public function scopeForClinic(Builder $query, int $clinicId): void
    {
        $query->where('clinic_id', $clinicId);
    }

    /**
     * Search by name or ID code — the two things the secretary types.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $query->where(function (Builder $builder) use ($term): void {
            $builder->where('name', 'like', '%'.$term.'%')
                ->orWhere('code', 'like', $term.'%');
        });
    }
}
