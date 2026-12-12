@php
    /** @var array<string, mixed> $state */
@endphp
<x-filament-panels::page>
    <x-filament::section :heading="__('clinic_days.state.heading')" data-clinic-day>
        <div style="display: flex; flex-direction: column; gap: 1rem;">
            <div style="display: flex; gap: 1rem; flex-wrap: wrap;">
                <label style="display: flex; flex-direction: column; gap: 0.35rem; width: 16rem;">
                    <span style="font-size: 0.85rem; font-weight: 600;">{{ __('clinic_days.date') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input type="date" wire:model.live="date" data-day-picker />
                    </x-filament::input.wrapper>
                </label>

                {{-- Only a clinic with more than one branch has one to pick. --}}
                @if ($branches->isNotEmpty())
                    <label style="display: flex; flex-direction: column; gap: 0.35rem; width: 16rem;">
                        <span style="font-size: 0.85rem; font-weight: 600;">{{ __('clinic_days.branch') }}</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select wire:model.live="branchId" data-branch-picker>
                                @foreach ($branches as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                @endif
            </div>

            <div style="font-size: 1.1rem; font-weight: 700;">{{ $readableDate }}</div>

            <dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: 1rem; margin: 0;">
                <div>
                    <dt style="font-size: 0.8rem; opacity: 0.7;">{{ __('clinic_days.state.clinic') }}</dt>
                    <dd style="margin: 0;" data-day-status>
                        @if ($state['holiday'])
                            <x-filament::badge color="danger">
                                {{ $state['holiday_for_all'] ? __('clinic_days.state.holiday_all') : __('clinic_days.state.holiday') }}
                            </x-filament::badge>
                        @elseif ($state['extra_day'])
                            <x-filament::badge color="success">{{ __('clinic_days.state.extra') }}</x-filament::badge>
                        @elseif ($state['works'])
                            <x-filament::badge color="success">{{ __('clinic_days.state.works') }}</x-filament::badge>
                        @else
                            <x-filament::badge color="gray">{{ __('clinic_days.state.off') }}</x-filament::badge>
                        @endif
                    </dd>
                </div>
                @if ($state['works'] && $state['hours'])
                    <div>
                        <dt style="font-size: 0.8rem; opacity: 0.7;">{{ __('clinic_days.state.hours') }}</dt>
                        <dd style="margin: 0;" data-day-hours>{{ $state['hours'] }}</dd>
                    </div>
                @endif
                @if ($state['works'] || $state['online_closed'])
                    <div>
                        <dt style="font-size: 0.8rem; opacity: 0.7;">{{ __('clinic_days.state.online') }}</dt>
                        <dd style="margin: 0;" data-day-online>
                            @if ($state['online_closed'])
                                <x-filament::badge color="danger">{{ __('clinic_days.state.online_closed') }}</x-filament::badge>
                            @else
                                <x-filament::badge color="success">{{ __('clinic_days.state.online_open') }}</x-filament::badge>
                            @endif
                        </dd>
                    </div>
                @endif
                <div>
                    <dt style="font-size: 0.8rem; opacity: 0.7;">{{ __('clinic_days.state.bookings') }}</dt>
                    <dd style="margin: 0; font-size: 1.4rem; font-weight: 700;" data-day-bookings>{{ $state['bookings_count'] }}</dd>
                </div>
            </dl>

            @if ($state['is_past'])
                <p style="margin: 0; opacity: 0.7;">{{ __('clinic_days.state.past') }}</p>
            @else
                <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                    {{-- Only the switches that change something on this day. --}}
                    @foreach ([$this->closeDayAction, $this->openDayAction, $this->closeOnlineAction, $this->openOnlineAction] as $action)
                        @if ($action->isVisible())
                            {{ $action }}
                        @endif
                    @endforeach
                </div>
            @endif
        </div>
    </x-filament::section>

    {{ $this->table }}

    <x-filament-actions::modals />
</x-filament-panels::page>
