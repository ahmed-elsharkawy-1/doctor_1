<?php

namespace App\Http\Controllers\Filament;

use App\Support\Auth\SignOut;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

/**
 * Filament's sign-out, for the current panel only.
 *
 * Filament's own controller invalidates the whole session, which would also
 * sign the browser out of the other panel and the clinic app.
 */
class LogoutController
{
    public function __invoke(Request $request): LogoutResponse
    {
        SignOut::guard($request, Filament::getAuthGuard());

        return app(LogoutResponse::class);
    }
}
