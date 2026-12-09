@php
    /**
     * Attendance and cancellations — App\Services\V1\Statistics\AttendanceStatistics.
     *
     * @var array<string, mixed> $a
     * @var \Closure $pct
     */
    $t = $a['totals'];
    $num = fn (?float $v) => $v === null ? '—' : rtrim(rtrim(number_format($v, 1), '0'), '.');
    $show = fn (?float $v) => $pct($v) ?? __('statistics.insufficient');
    $monthLabel = fn (array $m) => match (true) {
        ! $m['partial'] => $m['name'],
        $m['starts_late'] && $m['last_day'] === \Illuminate\Support\Carbon::parse($m['month'].'-01')->daysInMonth => __('statistics.attendance.month_from', ['month' => $m['name'], 'day' => $m['first_day']]),
        default => __('statistics.attendance.month_range', ['month' => $m['name'], 'first' => $m['first_day'], 'last' => $m['last_day']]),
    };
    $trend = fn (string $key) => collect($a['months'])
        ->filter(fn ($m) => $m[$key] !== null)
        ->map(fn ($m) => __('statistics.attendance.trend_step', ['value' => $pct($m[$key]), 'month' => $m['name']]))
        ->implode(__('statistics.attendance.trend_join'));

    // The chart: one stacked bar per day, on one axis that starts at zero.
    $days = $a['days'];
    $peak = max(1, (int) collect($days)->max('total'));
    $step = $peak <= 20 ? 5 : ($peak <= 60 ? 10 : 20);
    $top = (int) (ceil($peak / $step) * $step);
    $every = max(1, (int) ceil(count($days) / 16));
    $from = \Illuminate\Support\Carbon::parse($result->from)->locale(app()->getLocale())->isoFormat('D MMMM');
    $to = \Illuminate\Support\Carbon::parse($result->to)->locale(app()->getLocale())->isoFormat('D MMMM YYYY');
@endphp

<style>
    /* Series colours: the validated categorical slots 1–3, stepped for each mode. */
    .att { --att-1: #257de0; --att-2: #f47230; --att-3: #00b894; --att-grid: rgba(127,127,127,.22);
           --att-full: rgba(0,138,23,.16); --att-high: rgba(0,138,23,.07); --att-mid: rgba(242,166,0,.16); --att-low: rgba(236,70,71,.14); }
    .dark .att { --att-1: #338ced; --att-2: #e76624; --att-3: #00a888; --att-grid: rgba(255,255,255,.12); }
    .att-muted { font-size: .8rem; opacity: .7; margin: 0; }
    .att-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 140px), 1fr)); gap: .75rem; }
    .att-tile { border: 1px solid rgba(127,127,127,.2); border-radius: .6rem; padding: .75rem .9rem; }
    .att-tile b { display: block; font-size: 1.7rem; line-height: 1.2; }
    .att-key { display: inline-flex; align-items: center; gap: .35rem; font-size: .8rem; }
    .att-key i { width: .7rem; height: .7rem; border-radius: 2px; display: inline-block; }
    .att-table { width: 100%; border-collapse: collapse; font-size: .8rem; }
    .att-table th, .att-table td { padding: .4rem .45rem; text-align: start; border-bottom: 1px solid rgba(127,127,127,.18); white-space: nowrap; }
    /* Headers wrap so all thirteen month columns fit without scrolling. */
    .att-table th { font-weight: 600; opacity: .75; white-space: normal; vertical-align: bottom; min-width: 3.5rem; }
    .att-table tfoot td { font-weight: 700; }
    .att-scroll { overflow-x: auto; }
    .att-band-full { background: var(--att-full); } .att-band-high { background: var(--att-high); }
    .att-band-mid { background: var(--att-mid); } .att-band-low { background: var(--att-low); }
    .att-chart { position: relative; height: 220px; margin-bottom: .6rem; display: flex; align-items: flex-end; gap: 2px; padding-inline-start: 2rem; }
    .att-grid { position: absolute; inset-inline: 2rem 0; border-top: 1px solid var(--att-grid); }
    .att-grid span { position: absolute; inset-inline-start: -2rem; transform: translateY(-50%); font-size: .7rem; opacity: .6; }
    .att-col { flex: 1 1 0; min-width: 6px; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; gap: 2px; position: relative; }
    .att-col:hover { outline: 1px solid rgba(127,127,127,.45); outline-offset: 1px; border-radius: 4px; }
    .att-col > i { display: block; width: 100%; }
    .att-col > i:first-child { border-radius: 4px 4px 0 0; }
    .att-x { display: flex; gap: 2px; padding-inline-start: 2rem; margin-top: .3rem; }
    .att-x span { flex: 1 1 0; min-width: 6px; font-size: .65rem; opacity: .65; text-align: center; overflow: visible; white-space: nowrap; }
</style>

<x-filament::section :heading="__('statistics.attendance.title')" data-card="attendance" data-state="{{ $a['state'] }}" class="att">
    <div style="display: flex; flex-direction: column; gap: 1.25rem;">
        <p class="att-muted">
            {{ __('statistics.attendance.scope', ['from' => $from, 'to' => $to, 'count' => $a['undecided']]) }}
            @if ($a['closed_days'] !== [])
                <br>{{ __('statistics.attendance.closed_days', ['days' => collect($a['closed_days'])->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->locale(app()->getLocale())->isoFormat('D MMMM'))->implode('، ')]) }}
            @endif
        </p>

        @if ($a['state'] === 'no_data')
            <p style="margin: 0; font-weight: 600; opacity: .6;">{{ __('statistics.no_data') }}</p>
        @else
            @if ($trend('cancelled_pct') !== '')
                <p style="margin: 0; font-weight: 600;" data-attendance="trend">
                    {{ __('statistics.attendance.trend', ['cancel' => $trend('cancelled_pct'), 'no_show' => $trend('no_show_pct')]) }}
                </p>
            @endif

            {{-- Totals --}}
            <div class="att-tiles" data-attendance="totals">
                <div class="att-tile"><span class="att-key"><i style="background: var(--att-1)"></i>{{ __('statistics.attendance.attended') }}</span><b>{{ $show($t['attended_pct']) }}</b><p class="att-muted">{{ __('statistics.attendance.bookings', ['count' => number_format($t['attended'])]) }}</p></div>
                <div class="att-tile"><span class="att-key"><i style="background: var(--att-2)"></i>{{ __('statistics.attendance.cancelled') }}</span><b>{{ $show($t['cancelled_pct']) }}</b><p class="att-muted">{{ __('statistics.attendance.bookings', ['count' => number_format($t['cancelled'])]) }}</p></div>
                <div class="att-tile"><span class="att-key"><i style="background: var(--att-3)"></i>{{ __('statistics.attendance.no_show') }}</span><b>{{ $show($t['no_show_pct']) }}</b><p class="att-muted">{{ __('statistics.attendance.bookings', ['count' => number_format($t['no_show'])]) }}</p></div>
                <div class="att-tile"><span class="att-muted">{{ __('statistics.attendance.avg_capacity') }}</span><b>{{ $num($t['avg_capacity']) }}</b><p class="att-muted">{{ __('statistics.attendance.capacity_total', ['count' => number_format($t['capacity'])]) }}</p></div>
                <div class="att-tile"><span class="att-muted">{{ __('statistics.attendance.of_capacity') }}</span><b>{{ $show($t['of_capacity']) }}</b><p class="att-muted">{{ __('statistics.attendance.of_capacity_hint') }}</p></div>
                <div class="att-tile"><span class="att-muted">{{ __('statistics.attendance.avg_attended') }}</span><b>{{ $num($t['avg_attended']) }}</b><p class="att-muted">{{ __('statistics.attendance.working_days', ['count' => $t['working_days']]) }}</p></div>
            </div>
            <p class="att-muted">{{ __('statistics.attendance.capacity_hint', ['minutes' => $a['slot_minutes']]) }}</p>

            {{-- By month --}}
            <div>
                <h3 style="margin: 0 0 .5rem; font-weight: 700;">{{ __('statistics.attendance.monthly') }}</h3>
                <div class="att-scroll">
                    <table class="att-table" data-attendance="months">
                        <thead><tr>
                            @foreach (['month', 'working_days', 'capacity', 'avg_capacity', 'total', 'attended', 'avg_attended', 'of_capacity', 'attended_pct', 'cancelled', 'cancelled_pct', 'no_show', 'no_show_pct'] as $col)
                                <th>{{ __('statistics.attendance.columns.'.$col) }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($a['months'] as $m)
                                <tr>
                                    <td>{{ $monthLabel($m) }}</td><td>{{ $m['working_days'] }}</td><td>{{ number_format($m['capacity']) }}</td><td>{{ $num($m['avg_capacity']) }}</td>
                                    <td>{{ number_format($m['total']) }}</td><td>{{ number_format($m['attended']) }}</td><td>{{ $num($m['avg_attended']) }}</td><td>{{ $show($m['of_capacity']) }}</td>
                                    <td>{{ $show($m['attended_pct']) }}</td><td>{{ number_format($m['cancelled']) }}</td><td>{{ $show($m['cancelled_pct']) }}</td><td>{{ number_format($m['no_show']) }}</td><td>{{ $show($m['no_show_pct']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr>
                            <td>{{ __('statistics.attendance.total') }}</td><td>{{ $t['working_days'] }}</td><td>{{ number_format($t['capacity']) }}</td><td>{{ $num($t['avg_capacity']) }}</td>
                            <td>{{ number_format($t['total']) }}</td><td>{{ number_format($t['attended']) }}</td><td>{{ $num($t['avg_attended']) }}</td><td>{{ $show($t['of_capacity']) }}</td>
                            <td>{{ $show($t['attended_pct']) }}</td><td>{{ number_format($t['cancelled']) }}</td><td>{{ $show($t['cancelled_pct']) }}</td><td>{{ number_format($t['no_show']) }}</td><td>{{ $show($t['no_show_pct']) }}</td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>

            {{-- Day by day: stacked bars; the table below is its text view --}}
            <div>
                <div style="display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .5rem; margin-bottom: .6rem;">
                    <h3 style="margin: 0; font-weight: 700;">{{ __('statistics.attendance.chart') }}</h3>
                    <div style="display: flex; gap: .9rem;">
                        <span class="att-key"><i style="background: var(--att-1)"></i>{{ __('statistics.attendance.attended') }}</span>
                        <span class="att-key"><i style="background: var(--att-2)"></i>{{ __('statistics.attendance.cancelled') }}</span>
                        <span class="att-key"><i style="background: var(--att-3)"></i>{{ __('statistics.attendance.no_show') }}</span>
                    </div>
                </div>
                <div class="att-chart" data-attendance="chart" dir="ltr">
                    @for ($v = 0; $v <= $top; $v += $step)
                        <div class="att-grid" style="bottom: {{ $v / $top * 100 }}%"><span>{{ $v }}</span></div>
                    @endfor
                    @foreach ($days as $d)
                        <div class="att-col" tabindex="0"
                             title="{{ __('statistics.attendance.chart_bar', ['date' => $d['label'], 'attended' => $d['attended'], 'cancelled' => $d['cancelled'], 'no_show' => $d['no_show']]) }}"
                             aria-label="{{ __('statistics.attendance.chart_bar', ['date' => $d['label'], 'attended' => $d['attended'], 'cancelled' => $d['cancelled'], 'no_show' => $d['no_show']]) }}">
                            @foreach ([['no_show', 3], ['cancelled', 2], ['attended', 1]] as [$key, $slot])
                                @if ($d[$key] > 0)
                                    <i style="height: calc({{ $d[$key] / $top * 100 }}% - 2px); background: var(--att-{{ $slot }})"></i>
                                @endif
                            @endforeach
                        </div>
                    @endforeach
                </div>
                <div class="att-x" dir="ltr">
                    @foreach ($days as $i => $d)
                        <span>{{ $i % $every === 0 ? \Illuminate\Support\Carbon::parse($d['date'])->format('j/n') : '' }}</span>
                    @endforeach
                </div>
            </div>

            {{-- Day by day, in full --}}
            <div>
                <h3 style="margin: 0 0 .35rem; font-weight: 700;">{{ __('statistics.attendance.daily') }}</h3>
                <p class="att-muted" style="display: flex; flex-wrap: wrap; gap: .4rem .9rem; margin-bottom: .6rem;">
                    <span>{{ __('statistics.attendance.bands_hint') }}</span>
                    @foreach (['full', 'high', 'mid', 'low'] as $band)
                        <span class="att-key"><i class="att-band-{{ $band }}" style="border: 1px solid rgba(127,127,127,.3)"></i>{{ __('statistics.attendance.bands.'.$band) }}</span>
                    @endforeach
                </p>
                <div class="att-scroll">
                    <table class="att-table" data-attendance="days">
                        <thead><tr>
                            @foreach (['date', 'weekday', 'hours', 'capacity', 'total', 'attended', 'cancelled', 'no_show', 'of_capacity', 'note'] as $col)
                                <th>{{ __('statistics.attendance.columns.'.$col) }}</th>
                            @endforeach
                        </tr></thead>
                        <tbody>
                            @foreach ($days as $d)
                                <tr @class(['att-band-'.$d['band'] => $d['band'] !== null]) data-band="{{ $d['band'] }}">
                                    <td>{{ $d['label'] }}</td><td>{{ $d['weekday'] }}</td>
                                    <td><bdi dir="ltr">{{ implode(' · ', $d['hours']) ?: '—' }}</bdi></td>
                                    <td>{{ $d['capacity'] }}</td><td>{{ $d['total'] }}</td><td>{{ $d['attended'] }}</td><td>{{ $d['cancelled'] }}</td><td>{{ $d['no_show'] }}</td>
                                    <td>{{ $pct($d['of_capacity']) ?? '—' }}</td>
                                    <td>{{ $d['in_progress'] ? __('statistics.attendance.in_progress') : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

        @endif
    </div>
</x-filament::section>
