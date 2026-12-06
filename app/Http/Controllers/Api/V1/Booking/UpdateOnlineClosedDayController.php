<?php

namespace App\Http\Controllers\Api\V1\Booking;

use App\Http\Controllers\Api\V1\V1Controller;
use App\Services\V1\Booking\OnlineClosedDayService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Closes one day to bookings from the public page (`closed: true`), or opens
 * it again (`closed: false`). The secretary still books a closed day, and
 * bookings already on it stay.
 */
class UpdateOnlineClosedDayController extends V1Controller
{
    public function __construct(private readonly OnlineClosedDayService $days) {}

    public function __invoke(Request $request, string $date): JsonResponse
    {
        $data = validator(
            ['date' => $date, 'closed' => $request->input('closed')],
            ['date' => ['required', 'date_format:Y-m-d'], 'closed' => ['required', 'boolean']],
        )->validate();

        $clinic = $this->clinic($request);
        $closed = filter_var($data['closed'], FILTER_VALIDATE_BOOLEAN);

        $closed
            ? $this->days->close($clinic, $date, $this->user($request))
            : $this->days->open($clinic, $date);

        return ApiResponse::success(
            ['date' => $date, 'online_booking_closed' => $closed],
            __($closed ? 'booking.online_closed.closed_ok' : 'booking.online_closed.opened_ok'),
        );
    }
}
