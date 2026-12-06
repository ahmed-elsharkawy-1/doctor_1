<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in account's own language, for a page outside the clinic app
 * (the doctor's dashboard): Arabic unless the account chose otherwise.
 */
class SetUserLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->user()?->locale;

        app()->setLocale(
            in_array($locale, config('clinic.api.locales'), true)
                ? $locale
                : config('clinic.api.default_locale'),
        );

        return $next($request);
    }
}
