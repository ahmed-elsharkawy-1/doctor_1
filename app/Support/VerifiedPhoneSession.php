<?php

namespace App\Support;

use App\Models\Clinic;
use Illuminate\Support\Carbon;

/**
 * "This browser proved it owns that number, recently."
 *
 * The claim is deliberately short-lived and checked on **read** against the
 * clock, rather than leaning on the session's own lifetime — that is a global
 * a deploy could lengthen without anyone connecting it to verification.
 *
 * Scoped per clinic: verifying at one clinic is not a licence to book at
 * another, and a shared device should not carry one patient's proof into
 * somebody else's booking.
 */
final class VerifiedPhoneSession
{
    private const PREFIX = 'self_booking.verified';

    /**
     * `$proved` is false when the number was taken on trust because OTP was
     * switched off — kept so it stops counting the moment OTP is back on.
     */
    public function remember(Clinic $clinic, string $phone, bool $proved = true): void
    {
        session()->put($this->key($clinic), [
            'phone' => $phone,
            'at' => Carbon::now()->toIso8601String(),
            'proved' => $proved,
        ]);
    }

    /**
     * Who on the proved number is booking: a patient id, or 'new' for
     * somebody not on file yet. Stored beside the proof and dropped with it,
     * so a choice never outlives the number it was made on. The caller
     * checks the id is on that number before storing it.
     */
    public function choose(Clinic $clinic, int|string $patient): void
    {
        $stored = session()->get($this->key($clinic));

        if (is_array($stored)) {
            session()->put($this->key($clinic), ['patient' => $patient] + $stored);
        }
    }

    /** The choice made on the current proof, or null when none was. */
    /** Takes back who was chosen, keeping the proof of the phone. */
    public function unchoose(Clinic $clinic): void
    {
        $stored = session()->get($this->key($clinic));

        if (is_array($stored)) {
            unset($stored['patient']);
            session()->put($this->key($clinic), $stored);
        }
    }

    public function chosen(Clinic $clinic): int|string|null
    {
        if ($this->phoneFor($clinic) === null) {
            return null;
        }

        return session()->get($this->key($clinic))['patient'] ?? null;
    }

    /**
     * The verified number, or null when there is none or it has gone stale.
     *
     * With `$proofRequired`, a number taken on trust does not count: OTP was
     * off when it was entered and is on now, so it has to be proved like any
     * other. It is left in place, in case OTP goes off again.
     */
    public function phoneFor(Clinic $clinic, bool $proofRequired = false): ?string
    {
        $stored = session()->get($this->key($clinic));

        if (! is_array($stored) || ! isset($stored['phone'], $stored['at'])) {
            return null;
        }

        if ($this->hasLapsed((string) $stored['at'])) {
            $this->forget($clinic);

            return null;
        }

        // Entries written before this flag existed were proved: the trust path
        // only ran while OTP was off, and those have lapsed within minutes.
        if ($proofRequired && ($stored['proved'] ?? true) === false) {
            return null;
        }

        return (string) $stored['phone'];
    }

    public function isVerified(Clinic $clinic): bool
    {
        return $this->phoneFor($clinic) !== null;
    }

    /**
     * Whether this exact number is the one that was proved.
     *
     * Typing a different number is a different claim — it has to be verified
     * on its own, or the husband who verified his wife's phone could switch it
     * for a stranger's on the last screen.
     */
    public function matches(Clinic $clinic, string $phone): bool
    {
        return $this->phoneFor($clinic) === $phone;
    }

    public function forget(Clinic $clinic): void
    {
        session()->forget($this->key($clinic));
    }

    private function hasLapsed(string $verifiedAt): bool
    {
        $minutes = (int) config('clinic.self_booking.verified_session_minutes');

        return Carbon::parse($verifiedAt)->addMinutes($minutes)->lessThanOrEqualTo(Carbon::now());
    }

    private function key(Clinic $clinic): string
    {
        return self::PREFIX.'.'.$clinic->id;
    }
}
