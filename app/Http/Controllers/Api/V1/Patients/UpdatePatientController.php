<?php

namespace App\Http\Controllers\Api\V1\Patients;

use App\Http\Controllers\Api\V1\V1Controller;
use App\Http\Requests\Api\V1\Patients\UpdatePatientRequest;
use App\Services\Results\V1\Patients\OnlineBookingStatusResult;
use App\Services\Results\V1\Patients\PatientHistoryResult;
use App\Services\Results\V1\Patients\WhatsAppConsentResult;
use App\Services\V1\Patients\OnlineBookingService;
use App\Services\V1\Patients\PatientSearchService;
use App\Services\V1\Patients\PatientService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Corrects a patient's name and phone. Answers with the whole patient file,
 * the same shape as GET patients/{patient}, so the page redraws from it.
 */
class UpdatePatientController extends V1Controller
{
    public function __construct(
        private readonly PatientSearchService $search,
        private readonly PatientService $patients,
        private readonly OnlineBookingService $onlineBooking,
    ) {}

    public function __invoke(UpdatePatientRequest $request, int $patient): JsonResponse
    {
        $clinic = $this->clinic($request);
        $found = $this->search->find($clinic, $patient);

        $this->patients->updateDetails(
            $clinic,
            $found,
            (string) $request->validated('name'),
            (string) $request->validated('phone'),
            $this->user($request),
        );

        $found->refresh();
        $history = $this->search->history($found);

        $result = new PatientHistoryResult(
            patient: $found,
            history: $history,
            summary: $this->search->summary($history),
            withPrice: $this->user($request)->hasAbility('prices.view'),
            onlineBooking: new OnlineBookingStatusResult($found, $this->onlineBooking),
            whatsApp: new WhatsAppConsentResult($found),
        );

        return ApiResponse::success($result->toArray(), __('patient.edit.saved'));
    }
}
