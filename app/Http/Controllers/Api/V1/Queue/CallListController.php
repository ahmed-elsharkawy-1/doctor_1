<?php

namespace App\Http\Controllers\Api\V1\Queue;

use App\Enums\ApiErrorCode;
use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\V1Controller;
use App\Services\Results\V1\Reliability\CallListResult;
use App\Services\V1\Reliability\CallList;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET calls: the confirmation calls for today, tomorrow (the default) or the
 * day after, at the branch the app is working at. The same list as the web
 * calls screen (booking reliability).
 */
class CallListController extends V1Controller
{
    public function __construct(private readonly CallList $calls) {}

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'in' => ['nullable', 'integer', 'between:0,2'],
        ]);

        $clinic = $this->clinic($request);

        if (! $clinic->reliability_classes_enabled) {
            throw ApiException::make(ApiErrorCode::FEATURE_DISABLED, __('reliability.calls.disabled'), http: 403);
        }

        $date = $clinic->currentDay()->addDays((int) ($validated['in'] ?? 1));
        $sections = $this->calls->for($clinic, $this->branch($request), $date);

        return ApiResponse::success(
            (new CallListResult($date, $sections, $this->calls->riskyWindows($sections)))->toArray(),
            __('reliability.calls.loaded'),
        );
    }
}
