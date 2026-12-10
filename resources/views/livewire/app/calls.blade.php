@php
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
        .days { display: flex; gap: 0.4rem; margin: 0 0 0.8rem; }

        .tallies { display: grid; grid-template-columns: repeat(5, 1fr); gap: 0.5rem; margin-bottom: 1rem; }
        .tallies .card { padding: 0.6rem 0.75rem; }
        .tallies .n { font-size: 1.35rem; font-weight: 700; }
        .tallies .k { color: var(--muted); font-size: 0.8rem; }
        .tallies .is-high .n { color: var(--danger); }
        .tallies .is-watch .n { color: var(--warn); }

        .section { margin: 1.1rem 0 0.5rem; font-size: 0.98rem; font-weight: 700; }

        .rows { display: grid; gap: 0.5rem; }

        .row { padding: 0.75rem 0.9rem; display: grid; gap: 0.35rem; }
        .row.is-high { border-inline-start: 4px solid var(--danger); }
        .row.is-watch { border-inline-start: 4px solid var(--warn); }

        .row header { display: flex; justify-content: space-between; align-items: baseline; gap: 0.75rem; }
        .row .name { font-weight: 700; color: inherit; text-decoration: none; }
        .row .name:hover { text-decoration: underline; }
        .row .meta { color: var(--muted); font-size: 0.85rem; }
        .row .todo { font-weight: 700; }
        .row .note { color: var(--warn); font-size: 0.85rem; }
        .row .acts { display: flex; gap: 0.4rem; flex-wrap: wrap; }

        @media (max-width: 40rem) {
            .tallies { grid-template-columns: repeat(3, 1fr); }
        }
    </style>

    <h1 style="font-size:1.05rem;font-weight:700;margin:0 0 10px">{{ __('reliability.calls.title') }}</h1>

    <div class="days" role="group">
        @foreach (['today' => 0, 'tomorrow' => 1, 'after' => 2] as $label => $offset)
            <button type="button" class="btn btn-sm {{ $in === $offset ? 'btn-primary' : '' }}"
                    wire:click="show({{ $offset }})"
                    @if ($in === $offset) aria-current="true" @endif>
                {{ __('reliability.calls.'.$label) }}
            </button>
        @endforeach
    </div>

    <p class="muted" style="margin:0 0 0.8rem">
        {{ __('reliability.calls.lead', ['date' => $date->toDateString()]) }}
    </p>

    @if ($total === 0)
        <div class="card empty">{{ __('reliability.calls.empty') }}</div>
    @else
        <div class="tallies">
            <div class="card"><div class="k">{{ __('reliability.calls.tally.total') }}</div><div class="n">{{ $total }}</div></div>
            @foreach ($sections as $section => $rows)
                <div class="card is-{{ $section }}">
                    <div class="k">{{ __('reliability.calls.tally.'.$section) }}</div>
                    <div class="n">{{ $rows->count() }}</div>
                </div>
            @endforeach
        </div>

        @foreach ($sections as $section => $rows)
            <h2 class="section">{{ __('reliability.calls.section.'.$section) }}</h2>

            @if ($rows->isEmpty())
                <p class="muted" style="margin:0">{{ __('reliability.calls.none_in_section') }}</p>
            @else
                <div class="rows">
                    @foreach ($rows as $row)
                        @php($booking = $row->booking)
                        <div class="card row is-{{ $section }}" wire:key="call-{{ $booking->id }}">
                            <header>
                                <div>
                                    <a class="name" href="{{ route('app.patients.show', $booking->patient) }}">{{ $booking->patient->name }}</a>
                                    <div class="meta">
                                        {{ $clock($booking->start_at) }}
                                        <x-after-midnight :show="$booking->startsAfterMidnight()" />
                                        &middot; {{ $booking->visitType?->name }}
                                        &middot; {{ $booking->patient->code }}
                                    </div>
                                </div>
                                <span class="pill {{ $row->reliability->class->pill() }}">{{ $row->reliability->class->label() }}</span>
                            </header>

                            <div class="meta">
                                {{ $row->reliability->summary() }}
                                @if ($row->reliability->comesLate())
                                    &middot; {{ __('reliability.summary.late_by', ['minutes' => $row->reliability->averageDelay]) }}
                                @endif
                                @if ($booking->patient_response !== null)
                                    &middot; {{ $booking->patientResponseLabel() }}
                                @endif
                            </div>

                            @foreach ($row->notes as $note)
                                @if ($note === 'possible_match')
                                    <a class="note" href="{{ route('app.patients.show', $booking->patient) }}">{{ __('reliability.note.'.$note) }}</a>
                                @else
                                    <div class="note">{{ __('reliability.note.'.$note) }}</div>
                                @endif
                            @endforeach

                            @if ($row->action !== null)
                                <div class="todo">{{ __('reliability.action.'.$row->action) }}</div>
                            @endif

                            @if ($booking->patient->phone)
                                <div class="acts">
                                    <a class="btn btn-sm" href="tel:{{ $booking->patient->phone }}">{{ __('reliability.calls.call') }}</a>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @endforeach

        @if ($windows !== [])
            <h2 class="section">{{ __('reliability.calls.windows_title') }}</h2>
            <p class="meta" style="margin:0 0 0.5rem">{{ __('reliability.calls.windows_lead') }}</p>
            <div class="rows" data-risky-windows>
                @foreach ($windows as $window)
                    <div class="card row is-high">
                        <header>
                            <span class="name">{{ $clock($window['from']) }} – {{ $clock($window['to']) }}</span>
                            <span class="meta">{{ trans_choice('reliability.calls.windows_count', count($window['rows'])) }}</span>
                        </header>
                        <div class="meta">{{ collect($window['rows'])->map(fn ($row) => $row->booking->patient?->name)->implode(' · ') }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    @endif
</div>
