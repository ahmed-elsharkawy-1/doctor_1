{{-- Under the OTP section: the last 7 days per channel, and who changed
     the channel settings last. Test sends are not counted. --}}
<div style="display: grid; gap: 1rem">
    <div>
        <div style="font-weight: 600; font-size: .875rem; margin-bottom: .5rem">{{ __('filament.system_settings.otp_stats.title') }}</div>
        <table style="width: 100%; font-size: .875rem; border-collapse: collapse">
            <thead>
                <tr style="text-align: start; opacity: .7">
                    <th style="text-align: start; padding: .25rem .5rem">{{ __('filament.system_settings.otp_stats.channel') }}</th>
                    <th style="text-align: start; padding: .25rem .5rem">{{ __('filament.system_settings.otp_stats.sent') }}</th>
                    <th style="text-align: start; padding: .25rem .5rem">{{ __('filament.system_settings.otp_stats.failed') }}</th>
                    <th style="text-align: start; padding: .25rem .5rem">{{ __('filament.system_settings.otp_stats.fallbacks') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($stats as $channel => $row)
                    <tr data-otp-stats="{{ $channel }}">
                        <td style="padding: .25rem .5rem">{{ $row['label'] }}</td>
                        <td style="padding: .25rem .5rem">{{ $row['sent'] }}</td>
                        <td style="padding: .25rem .5rem">{{ $row['failed'] }}</td>
                        <td style="padding: .25rem .5rem">{{ $row['fallbacks'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($changes->isNotEmpty())
        <div>
            <div style="font-weight: 600; font-size: .875rem; margin-bottom: .5rem">{{ __('filament.system_settings.otp_stats.changes') }}</div>
            <ul style="font-size: .8125rem; display: grid; gap: .25rem">
                @php
                    // Labels, not stored values: "sms → whatsapp" and "✗ → ✓"
                    // meant nothing to the people reading this list.
                    $shown = fn (mixed $value): string => match (true) {
                        is_bool($value) => __('filament.system_settings.otp_stats.'.($value ? 'on' : 'off')),
                        is_string($value) && \App\Enums\OtpChannel::tryFrom($value) !== null => \App\Enums\OtpChannel::from($value)->label(),
                        $value === null => '—',
                        default => (string) $value,
                    };
                @endphp
                @foreach ($changes as $change)
                    <li>
                        <span dir="ltr">{{ $change->created_at?->format('Y-m-d H:i') }}</span>
                        · {{ $change->user?->name ?? '—' }}
                        · {{ __('filament.system_settings.fields.'.$change->key) }}:
                        <b>{{ $shown($change->old_value) }}</b>
                        →
                        <b>{{ $shown($change->new_value) }}</b>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
