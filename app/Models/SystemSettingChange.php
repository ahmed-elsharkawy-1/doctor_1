<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved change to a system setting: who, when, from what, to what.
 * Written by SystemSettings::set().
 */
class SystemSettingChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'key',
        'old_value',
        'new_value',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'old_value' => 'json',
            'new_value' => 'json',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
