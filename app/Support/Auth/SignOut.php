<?php

namespace App\Support\Auth;

use App\Services\V1\Branches\ActiveBranch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs one guard out and leaves the others signed in.
 *
 * The admin panel, the doctor panel and the clinic app each have their own
 * guard but share one session, so wiping the session — Laravel's usual
 * sign-out — would sign the browser out of all of them at once. Instead the
 * guard forgets its user, the keys that belonged to it go, and the session id
 * is renewed. The CSRF token stays: forms open in another area keep working.
 */
class SignOut
{
    /** What the clinic app and the reports website keep for the signed-in account. */
    public const WEB_KEYS = [ActiveBranch::SESSION_KEY, 'reports.app'];

    /**
     * @param  list<string>  $forget  session keys that belong to this area
     */
    public static function guard(Request $request, string $guard, array $forget = []): void
    {
        Auth::guard($guard)->logout();

        $session = $request->session();

        // Written by AuthenticateSession for this guard alone.
        $session->forget(['password_hash_'.$guard, ...$forget]);
        $session->migrate(true);
    }
}
