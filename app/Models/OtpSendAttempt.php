<?php

namespace App\Models;

use App\Enums\OtpChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One try at sending a verification code, on one channel. Never holds the
 * code. See OtpDispatcher.
 */
class OtpSendAttempt extends Model
{
    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $fillable = [
        'clinic_id',
        'phone_verification_id',
        'phone',
        'channel',
        'provider_message_id',
        'status',
        'error_code',
        'error',
        'fallback_used',
        'is_test',
    ];

    protected function casts(): array
    {
        return [
            'channel' => OtpChannel::class,
            'fallback_used' => 'boolean',
            'is_test' => 'boolean',
        ];
    }

    /** @return BelongsTo<PhoneVerification, $this> */
    public function phoneVerification(): BelongsTo
    {
        return $this->belongsTo(PhoneVerification::class);
    }
}
