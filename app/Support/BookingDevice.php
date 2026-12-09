<?php

namespace App\Support;

use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * The browser a patient books from: a random ID in a first-party cookie on
 * the public booking page. Not a fingerprint: clearing cookies or switching
 * browsers makes a new one, and that is fine. It only has to notice the same
 * browser booking under a second number.
 *
 * Stored on the booking as a keyed hash, so the database never holds the
 * cookie that would let someone pose as that browser.
 */
final class BookingDevice
{
    public const COOKIE = 'booking_device';

    /** Two years: a patient comes back months later, from the same phone. */
    private const MINUTES = 60 * 24 * 365 * 2;

    /** Gives this browser an ID if it has none yet. */
    public function ensure(): void
    {
        if ($this->id() === null) {
            Cookie::queue(Cookie::make(self::COOKIE, Str::random(40), self::MINUTES, httpOnly: true, sameSite: 'lax'));
        }
    }

    /** What is stored on the booking, or null for a browser without the cookie. */
    public function key(): ?string
    {
        $id = $this->id();

        return $id === null ? null : substr(hash_hmac('sha256', $id, 'booking-device|'.config('app.key')), 0, 40);
    }

    private function id(): ?string
    {
        $id = request()->cookie(self::COOKIE);

        return is_string($id) && preg_match('/^[A-Za-z0-9]{40}$/', $id) === 1 ? $id : null;
    }
}
