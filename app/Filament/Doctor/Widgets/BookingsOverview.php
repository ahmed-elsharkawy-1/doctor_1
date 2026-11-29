<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class BookingsOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 1;

    // A handful of small queries: shown at once, not as each scrolls into view.
    protected static bool $isLazy = false;

    // The figures change slowly; the doctor reloads to see them again.
    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, int> five figures: two a row on a phone, one row wide */
    protected function getColumns(): array
    {
        return ['default' => 2, 'md' => 3, 'xl' => 5];
    }

    protected function getHeading(): ?string
    {
        return __('doctor_panel.bookings.heading');
    }

    protected function getStats(): array
    {
        $b = $this->dashboard()->bookingsFor($this->selection(), $this->periodKey());

        return [
            Stat::make(__('doctor_panel.bookings.total'), number_format($b['total']))
                ->description(trans_choice('doctor_panel.bookings.upcoming', $b['upcoming'], ['count' => $b['upcoming']])),
            Stat::make(__('doctor_panel.bookings.done'), number_format($b['done']))
                ->color('success'),
            Stat::make(__('doctor_panel.bookings.no_show_rate'), $this->percent($b['no_show_rate']))
                ->description(trans_choice('doctor_panel.bookings.no_show', $b['no_show'], ['count' => $b['no_show']]))
                ->color($b['no_show_rate'] !== null && $b['no_show_rate'] >= 15 ? 'danger' : 'gray'),
            Stat::make(__('doctor_panel.bookings.cancelled'), number_format($b['cancelled'])),
            Stat::make(__('doctor_panel.bookings.today'), number_format($b['today']))
                ->description(__('doctor_panel.bookings.today_hint')),
        ];
    }
}
