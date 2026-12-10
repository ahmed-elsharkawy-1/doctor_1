<?php

namespace App\Support;

/**
 * A stable, anonymous key for a person, for data that leaves the clinic.
 *
 * Built from the phone number alone: a name is typed differently from one
 * booking to the next, a number is not, and the same number at two clinics is
 * the same person. Keyed with a secret derived from APP_KEY, because a plain
 * hash of an Egyptian mobile number can be reversed by trying them all.
 * Rotating APP_KEY therefore changes every key.
 */
final class PersonKey
{
    public static function for(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        // The leading letter keeps Excel from reading a key of digits — or
        // digits around one "e" — as a number and losing it.
        return 'P'.substr(hash_hmac('sha256', $digits, 'person-key|'.config('app.key')), 0, 16);
    }

    /**
     * The key for a second person on a phone that already has one: a mother
     * and her child share a number, not a key. From the number and the
     * normalised name, so the same name on the same number at two clinics is
     * still one person.
     */
    public static function forShared(?string $phone, string $nameKey): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        return 'P'.substr(hash_hmac('sha256', $digits.'|'.$nameKey, 'person-key|'.config('app.key')), 0, 16);
    }
}
