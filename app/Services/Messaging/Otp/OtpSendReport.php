<?php

namespace App\Services\Messaging\Otp;

use App\Enums\OtpChannel;
use App\Models\OtpSendAttempt;
use App\Models\SystemSettingChange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The numbers and history shown under the admin's OTP section. */
class OtpSendReport
{
    /**
     * Per channel, over the last `$days` days, test sends left out: codes
     * sent, sends that failed (at once or later by webhook), and codes that
     * went out on this channel as the fallback (sent ones only).
     *
     * @return array<string, array{label: string, sent: int, failed: int, fallbacks: int}>
     */
    public function lastDays(int $days): array
    {
        $rows = OtpSendAttempt::query()
            ->where('is_test', false)
            ->where('created_at', '>=', Carbon::now()->subDays($days))
            ->selectRaw('channel, status, fallback_used, count(*) as total')
            ->groupBy('channel', 'status', 'fallback_used')
            ->get();

        $report = [];

        foreach (OtpChannel::cases() as $channel) {
            $mine = $rows->filter(fn (OtpSendAttempt $row): bool => $row->channel === $channel);

            $report[$channel->value] = [
                'label' => $channel->label(),
                'sent' => (int) $mine->where('status', '!==', OtpSendAttempt::FAILED)->sum('total'),
                'failed' => (int) $mine->where('status', OtpSendAttempt::FAILED)->sum('total'),
                // Only fallbacks that went out; a failed one is under failed.
                'fallbacks' => (int) $mine->where('fallback_used', true)
                    ->where('status', '!==', OtpSendAttempt::FAILED)->sum('total'),
            ];
        }

        return $report;
    }

    /** @return Collection<int, SystemSettingChange> */
    public function recentChanges(int $limit = 5): Collection
    {
        return SystemSettingChange::query()
            ->with('user:id,name')
            ->where('key', 'like', 'self_booking.otp.channels.%')
            ->latest('id')
            ->limit($limit)
            ->get();
    }
}
