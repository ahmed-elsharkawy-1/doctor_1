{{--
    Plain CSS here: the doctor panel uses Filament's stock styles, with no
    Tailwind build of its own. On a phone each row becomes a small card, so
    no column is hidden off the side of the screen.
--}}
<x-filament-widgets::widget>
    {{-- One clinic with one branch: nothing to compare. --}}
    @if (count($rows) > 1)
        <style>
            .dd-compare { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
            .dd-compare th, .dd-compare td { padding: 0.6rem 0.75rem; border-bottom: 1px solid rgba(128, 128, 128, 0.18); white-space: nowrap; }
            .dd-compare th { font-weight: 500; opacity: 0.7; border-bottom-color: rgba(128, 128, 128, 0.3); text-align: end; }
            .dd-compare th:first-child, .dd-compare td:first-child { text-align: start; font-weight: 500; }
            .dd-compare td { text-align: end; font-variant-numeric: tabular-nums; }
            .dd-compare .dd-muted { opacity: 0.6; font-weight: 400; }
            @media (max-width: 640px) {
                .dd-compare thead { display: none; }
                .dd-compare, .dd-compare tbody, .dd-compare tr, .dd-compare td { display: block; width: 100%; }
                .dd-compare tr { padding: 0.5rem 0; border-bottom: 1px solid rgba(128, 128, 128, 0.25); }
                .dd-compare tr:last-child { border-bottom: 0; }
                .dd-compare td { display: flex; justify-content: space-between; gap: 1rem; padding: 0.25rem 0; border: 0; white-space: normal; }
                .dd-compare td:first-child { font-size: 1rem; padding-bottom: 0.4rem; }
                .dd-compare td[data-label]::before { content: attr(data-label); opacity: 0.7; font-weight: 400; }
            }
        </style>
        <x-filament::section :heading="__('doctor_panel.compare.'.$by.'_heading')">
            <table class="dd-compare">
                <thead>
                    <tr>
                        <th>{{ __('doctor_panel.compare.'.$by) }}</th>
                        <th>{{ __('doctor_panel.bookings.total') }}</th>
                        <th>{{ __('doctor_panel.bookings.done') }}</th>
                        <th>{{ __('doctor_panel.bookings.no_show_rate') }}</th>
                        <th>{{ __('doctor_panel.revenue.total') }}</th>
                        <th>{{ __('doctor_panel.operations.satisfied') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="{{ $by }}-{{ $row['id'] }}">
                            <td>
                                {{ $row['name'] }}
                                @unless ($row['active'])
                                    <span class="dd-muted">({{ __('doctor_panel.inactive') }})</span>
                                @endunless
                            </td>
                            <td data-label="{{ __('doctor_panel.bookings.total') }}">{{ number_format($row['total']) }}</td>
                            <td data-label="{{ __('doctor_panel.bookings.done') }}">{{ number_format($row['done']) }}</td>
                            <td data-label="{{ __('doctor_panel.bookings.no_show_rate') }}">{{ $percent($row['no_show_rate']) }}</td>
                            <td data-label="{{ __('doctor_panel.revenue.total') }}">{{ $money($row['revenue']) }}</td>
                            <td data-label="{{ __('doctor_panel.operations.satisfied') }}">{{ $row['satisfied_percent'] === null ? '—' : $row['satisfied_percent'].'%' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
