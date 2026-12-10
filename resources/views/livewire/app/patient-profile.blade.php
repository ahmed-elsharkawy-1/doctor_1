@php
    use App\Enums\BookingStatus;

    $clock = function ($time) {
        if ($time === null) {
            return __('app.queue.no_time');
        }

        $meridiem = $time->format('A') === 'AM'
            ? __('booking.tracking.am')
            : __('booking.tracking.pm');

        return $time->format('g:i').' '.$meridiem;
    };
@endphp

<div class="wrap">
    <style>
        .tiles { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.85rem; }
        .tile { flex: 1 1 6rem; padding: 0.7rem; text-align: center; }
        .tile .n { font-size: 1.4rem; font-weight: 700; }
        .tile .k { color: var(--muted); font-size: 0.8rem; }
        .tile.warn .n { color: #b42318; }

        .visit {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.8rem 0;
            border-top: 1px solid var(--line);
        }

        .visit:first-of-type { border-top: 0; padding-top: 0; }
        .visit .meta { color: var(--muted); font-size: 0.85rem; }
        .visit.is-terminal { opacity: 0.65; }
        .money { font-weight: 700; white-space: nowrap; }

        .online { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap; padding: 0.9rem 1rem; margin-bottom: 0.85rem; }
        .online .meta { color: var(--muted); font-size: 0.85rem; margin-top: 0.25rem; }
        .online.match { border-inline-start: 4px solid var(--warn); }
    </style>

    @if ($notice !== null)
        <div class="flash {{ $failed ? 'flash-err' : 'flash-ok' }}">{{ $notice }}</div>
    @endif

    <div class="topbar">
        <div>
            <h1>{{ $patient->name }}</h1>
            <div class="who">
                {{ $patient->code }}
                @if ($patient->phone) · <span dir="ltr">{{ $patient->phone }}</span> @endif
                @if ($patient->age) · {{ $patient->age }} @endif
            </div>
        </div>

        <span style="display:flex;gap:0.5rem">
            @if ($canEdit && ! $editing)
                <button type="button" class="btn btn-sm" wire:click="startEditing">{{ __('patient.edit.open') }}</button>
            @endif
            <a class="btn btn-sm" href="{{ route('app.patients') }}">{{ __('app.patients.back') }}</a>
        </span>
    </div>

    @if ($editing)
        <form class="card" style="padding:1rem;margin-bottom:0.85rem" wire:submit="saveDetails" data-patient-edit>
            <div class="field">
                <label for="patient-name">{{ __('patient.edit.name') }}</label>
                <input id="patient-name" type="text" wire:model="name" autocomplete="off">
                @error('name') <div class="err">{{ $message }}</div> @enderror
            </div>

            <div class="field">
                <label for="patient-phone">{{ __('patient.edit.phone') }}</label>
                <input id="patient-phone" type="text" inputmode="tel" wire:model="phone" dir="ltr" autocomplete="off">
                @error('phone') <div class="err">{{ $message }}</div> @enderror
            </div>

            <div style="display:flex;gap:0.5rem">
                <button type="submit" class="btn btn-sm btn-primary">{{ __('patient.edit.save') }}</button>
                <button type="button" class="btn btn-sm" wire:click="cancelEditing">{{ __('patient.edit.cancel') }}</button>
            </div>
        </form>
    @endif

    <div class="tiles">
        <div class="card tile">
            <div class="n">{{ $summary['visits_count'] }}</div>
            <div class="k">{{ __('app.patients.visits') }}</div>
        </div>
        <div class="card tile warn">
            <div class="n">{{ $summary['no_show_count'] }}</div>
            <div class="k">{{ __('booking.status.no_show') }}</div>
        </div>
        <div class="card tile warn">
            <div class="n">{{ $summary['cancelled_count'] }}</div>
            <div class="k">{{ __('booking.status.cancelled') }}</div>
        </div>
    </div>

    {{-- Files on other numbers with the same full name: the secretary says
         whether they are this patient. Linked files count as one record. --}}
    @foreach ($matches as $match)
        <div class="card online match" wire:key="match-{{ $match->id }}" data-possible-match>
            <div>
                <div style="font-weight:700">{{ __('reliability.match.title') }}</div>
                <div class="meta">
                    <a href="{{ route('app.patients.show', $match) }}">{{ $match->name }}</a>
                    · {{ $match->code }} · <span dir="ltr">{{ \App\Support\PhoneNumber::tryParse($match->phone)?->national() ?? $match->phone }}</span>
                    @isset ($matchRecords[$match->id])
                        @if ($classesOn) · {{ $matchRecords[$match->id]->class->label() }} @endif · {{ $matchRecords[$match->id]->summary() }}
                    @endisset
                </div>
                <div class="meta">
                    @if (in_array($match->id, $deviceMatchIds, true))
                        {{ $match->name_key !== null && $match->name_key === $patient->name_key ? __('reliability.match.hint_both') : __('reliability.match.hint_device') }}
                    @else
                        {{ __('reliability.match.hint') }}
                    @endif
                </div>
            </div>
            @if ($canLink)
                <div style="display:flex;gap:0.4rem">
                    <button type="button" class="btn btn-sm btn-primary" wire:click="linkFile({{ $match->id }})">
                        {{ __('reliability.match.same') }}
                    </button>
                    <button type="button" class="btn btn-sm" wire:click="separateFile({{ $match->id }})">
                        {{ __('reliability.match.not_same') }}
                    </button>
                </div>
            @endif
        </div>
    @endforeach

    @if ($linkedFiles->isNotEmpty())
        <div class="card online" data-linked-files>
            <div>
                <div style="font-size:0.85rem;color:var(--muted)">{{ __('reliability.match.linked_title') }}</div>
                @foreach ($linkedFiles as $file)
                    <div class="meta" wire:key="linked-{{ $file->id }}" style="display:flex;gap:0.5rem;align-items:center;margin-top:0.35rem">
                        <span>
                            <a href="{{ route('app.patients.show', $file) }}">{{ $file->name }}</a>
                            · {{ $file->code }} · <span dir="ltr">{{ \App\Support\PhoneNumber::tryParse($file->phone)?->national() ?? $file->phone }}</span>
                        </span>
                        @if ($canLink)
                            <button type="button" class="btn btn-sm" wire:click="separateFile({{ $file->id }})"
                                    wire:confirm="{{ __('reliability.match.unlink_confirm') }}">
                                {{ __('reliability.match.unlink') }}
                            </button>
                        @endif
                    </div>
                @endforeach
                <div class="meta">{{ __('reliability.match.linked_hint') }}</div>
            </div>
        </div>
    @endif

    {{-- Whether they may book on the public page, and how close the no-show
         rule is to stopping them. --}}
    <div class="card online">
        <div>
            <div style="font-size:0.85rem;color:var(--muted)">{{ __('patient.online_booking.title') }}</div>
            <div style="margin-top:0.3rem">
                @if ($onlineBooking['reliability']['class'] !== null)
                    <span class="pill {{ \App\Enums\PatientClass::from($onlineBooking['reliability']['class']['value'])->pill() }}">{{ $onlineBooking['reliability']['class']['display'] }}</span>
                    <span class="meta">· {{ $onlineBooking['reliability']['summary'] }}</span>
                @else
                    <span class="meta">{{ $onlineBooking['reliability']['summary'] }}</span>
                @endif
            </div>
            <div style="margin-top:0.3rem">
                @if ($onlineBooking['allowed'])
                    <span class="pill">{{ __('patient.online_booking.allowed') }}</span>
                @else
                    <span class="pill pill-off">{{ __('patient.online_booking.blocked') }}</span>
                    <span class="meta">· {{ $onlineBooking['reason']['display'] ?? '' }}</span>
                @endif
            </div>
            <div class="meta">
                @if (! $onlineBooking['allowed'] && $onlineBooking['blocked_at'] !== null)
                    {{ __('patient.online_booking.blocked_since', ['date' => $patient->online_booking_blocked_at->format('Y-m-d')]) }} ·
                @endif
                @if ($onlineBooking['rule_enabled'])
                    {{ __('patient.online_booking.counted', [
                        'days' => $onlineBooking['window_days'],
                        'count' => $onlineBooking['points'],
                        'threshold' => $onlineBooking['points_threshold'],
                    ]) }}
                    @if ($onlineBooking['allowed'] && $onlineBooking['paused_until'] !== null)
                        · {{ __('patient.online_booking.paused_until', ['date' => \Illuminate\Support\Carbon::parse($onlineBooking['paused_until']['value'])->format('Y-m-d H:i')]) }}
                    @endif
                @else
                    {{ __('patient.online_booking.rule_off') }}
                @endif
            </div>
            <div class="meta">
                {{ __('patient.online_booking.online_bookings') }}: {{ $summary['online_bookings_count'] }}
                · {{ __('patient.online_booking.clinic_bookings') }}: {{ $summary['clinic_bookings_count'] }}
                @if ($summary['last_no_show'] !== null)
                    · {{ __('patient.online_booking.last_no_show') }}: {{ $summary['last_no_show']->visit_date->format('Y-m-d') }}
                @endif
            </div>
        </div>

        @if ($canSwitchOnlineBooking)
            @if ($onlineBooking['allowed'])
                <button type="button" class="btn btn-sm" wire:click="blockOnlineBooking"
                        wire:confirm="{{ __('patient.online_booking.block_confirm') }}">
                    {{ __('patient.online_booking.block') }}
                </button>
            @else
                <button type="button" class="btn btn-sm btn-primary" wire:click="allowOnlineBooking">
                    {{ __('patient.online_booking.allow') }}
                </button>
            @endif
        @endif
    </div>

    {{-- Whether WhatsApp messages reach them. A stop holds through new
         bookings until the clinic turns messages back on here. --}}
    <div class="card online" data-whatsapp-consent>
        <div>
            <div style="font-size:0.85rem;color:var(--muted)">{{ __('patient.whatsapp.title') }}</div>
            <div style="margin-top:0.3rem">
                @if ($whatsApp['enabled'])
                    <span class="pill">{{ __('patient.whatsapp.on') }}</span>
                @elseif ($whatsApp['stopped'])
                    <span class="pill pill-off">{{ __('patient.whatsapp.off') }}</span>
                @else
                    <span class="pill pill-off">{{ __('patient.whatsapp.never') }}</span>
                @endif
            </div>
            @if ($whatsApp['stopped'])
                <div class="meta">
                    {{ __('patient.whatsapp.stopped_since', [
                        'date' => $patient->whatsapp_opted_out_at->format('Y-m-d'),
                        'by' => $whatsApp['stopped_by']['display'] ?? '',
                    ]) }}
                </div>
            @endif
        </div>

        @if ($canSwitchOnlineBooking)
            @if ($whatsApp['enabled'])
                <button type="button" class="btn btn-sm" wire:click="stopWhatsApp"
                        wire:confirm="{{ __('patient.whatsapp.stop_confirm') }}">
                    {{ __('patient.whatsapp.stop') }}
                </button>
            @else
                <button type="button" class="btn btn-sm btn-primary" wire:click="resumeWhatsApp"
                        wire:confirm="{{ __('patient.whatsapp.resume_confirm') }}">
                    {{ __('patient.whatsapp.resume') }}
                </button>
            @endif
        @endif
    </div>

    {{-- Every change to the name or phone, newest first. Shown only once
         there is one. --}}
    @if ($changes->isNotEmpty())
        <div class="card" style="padding:1rem;margin-bottom:0.85rem" data-detail-changes>
            <h2 style="font-size:0.85rem;color:var(--muted);margin:0 0 0.75rem">
                {{ __('patient.changes.title') }}
            </h2>

            @foreach ($changes as $change)
                <div class="visit" wire:key="change-{{ $change->id }}">
                    <span>
                        @if ($change->new_name !== null)
                            <div>
                                <span class="meta">{{ __('patient.changes.name') }}:</span>
                                <span style="text-decoration:line-through;color:var(--muted)">{{ $change->old_name }}</span>
                                ←
                                <strong>{{ $change->new_name }}</strong>
                            </div>
                        @endif
                        @if ($change->new_phone !== null)
                            <div>
                                <span class="meta">{{ __('patient.changes.phone') }}:</span>
                                <span dir="ltr" style="text-decoration:line-through;color:var(--muted)">{{ \App\Support\PhoneNumber::tryParse($change->old_phone)?->national() ?? $change->old_phone }}</span>
                                ←
                                <strong dir="ltr">{{ \App\Support\PhoneNumber::tryParse($change->new_phone)?->national() ?? $change->new_phone }}</strong>
                            </div>
                        @endif
                    </span>

                    <span class="meta" style="text-align:end">
                        {{ $change->created_at->timezone($patient->clinic->timezone)->format('Y-m-d') }}
                        · {{ $clock($change->created_at->timezone($patient->clinic->timezone)) }}
                        <br>
                        {{ $change->source->label() }}
                        @if ($change->changedBy !== null)
                            · {{ __('patient.changes.by', ['name' => $change->changedBy->name]) }}
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
    @endif

    <div class="card" style="padding:1rem">
        <h2 style="font-size:0.85rem;color:var(--muted);margin:0 0 0.75rem">
            {{ __('app.patients.history') }}
        </h2>

        @if ($history->isEmpty())
            <p class="muted" style="margin:0">{{ __('app.patients.no_visits') }}</p>
        @else
            @foreach ($history as $booking)
                <div class="visit @if ($booking->status->isTerminal() && $booking->status !== BookingStatus::DONE) is-terminal @endif">
                    <span>
                        <span style="font-weight:600">{{ $booking->visit_date->format('Y-m-d') }}</span>
                        <span class="meta">
                            · {{ $clock($booking->start_at) }}
                            <x-after-midnight :show="$booking->startsAfterMidnight()" />
                            · {{ $booking->visitType?->name }}
                            {{-- The snapshot taken when it was booked, never
                                 the visit type's price today. --}}
                            · {{ $booking->duration_minutes }} {{ __('app.patients.minutes') }}
                        </span>
                        {{-- Where it was, once there is more than one place (ELA-19). --}}
                        @if ($showBranches && $booking->branch)
                            <span class="pill" style="margin-inline-start:0.35rem">🏥 {{ $booking->branch->name }}</span>
                        @endif
                    </span>

                    <span style="display:flex;gap:0.5rem;align-items:center">
                        @if ($canSeePrices)
                            <span class="money">{{ rtrim(rtrim(number_format((float) $booking->price, 2, '.', ','), '0'), '.') }} {{ __('messages.currency') }}</span>
                        @endif

                        <span class="pill @if ($booking->status->isTerminal() && $booking->status !== BookingStatus::DONE) pill-off @endif">
                            {{ $booking->status->label() }}
                        </span>
                    </span>
                </div>
            @endforeach
        @endif
    </div>
</div>
