<?php

namespace App\Models;

use App\Enums\OtpChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A stretch of time when verification codes were sent and nobody typed
 * them. See OtpAlarmMonitor.
 */
class OtpAlarm extends Model
{
    protected $fillable = [
        'channel',
        'started_at',
        'ended_at',
        'closed_by',
        'codes',
        'phones',
        'refused',
        'details',
        'emailed_at',
        'whatsapped_at',
        'recovery_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'channel' => OtpChannel::class,
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'codes' => 'integer',
            'phones' => 'integer',
            'refused' => 'integer',
            'details' => 'array',
            'emailed_at' => 'datetime',
            'whatsapped_at' => 'datetime',
            'recovery_sent_at' => 'datetime',
        ];
    }

    /** The admin who closed it by hand; null when a typed code did. */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @param Builder<self> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /** The alarm still going, if there is one. */
    public static function current(): ?self
    {
        return static::query()->open()->latest('id')->first();
    }

    /** The alarm still going on this channel, if there is one. */
    public static function currentFor(OtpChannel $channel): ?self
    {
        return static::query()->open()->where('channel', $channel)->latest('id')->first();
    }
}
