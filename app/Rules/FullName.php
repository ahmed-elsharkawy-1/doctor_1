<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A patient's name in at least three parts — «أحمد محمد علي».
 *
 * Patients are told apart by phone and name, and a first name alone (or a
 * first name and father's name) matches too many people in one clinic's
 * records. Each part needs two letters or more, so «أحمد م ع» does not pass.
 */
class FullName implements ValidationRule
{
    public const MIN_PARTS = 3;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $parts = preg_split('/\s+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $valid = count($parts) >= self::MIN_PARTS
            && collect($parts)->every(static fn (string $part): bool => mb_strlen($part) >= 2);

        if (! $valid) {
            $fail(__('patient.full_name'));
        }
    }
}
