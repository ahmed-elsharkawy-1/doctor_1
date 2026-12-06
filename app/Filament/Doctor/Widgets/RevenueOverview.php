<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Expected revenue: completed visits at the price recorded when each was
 * booked (no payments are tracked), against the same span before.
 */
class RevenueOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 3;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getHeading(): ?string
    {
        return __('doctor_panel.revenue.heading');
    }

    protected function getColumns(): int
    {
        return 2;
    }

    protected function getStats(): array
    {
        $r = $this->dashboard()->revenueFor($this->selection(), $this->periodKey());
        $change = $r['change_percent'];

        $total = Stat::make(__('doctor_panel.revenue.total'), $this->money($r['total']));

        if ($change === null) {
            // Nothing earned before to compare with: no arrow, no colour.
            $total->description(__('doctor_panel.revenue.no_comparison'))->color('gray');
        } else {
            $total
                ->description(__('doctor_panel.revenue.change.'.$r['direction'], [
                    'percent' => $this->percent(abs($change)),
                    'before' => $this->money($r['previous_total']),
                ]).($r['compared'] < $r['clinics'] ? ' · '.__('doctor_panel.revenue.new_left_out') : ''))
                ->descriptionIcon(match ($r['direction']) {
                    'up' => 'heroicon-m-arrow-trending-up',
                    'down' => 'heroicon-m-arrow-trending-down',
                    default => null,
                })
                ->color(match ($r['direction']) {
                    'up' => 'success',
                    'down' => 'danger',
                    default => 'gray',
                });
        }

        return [
            $total,
            Stat::make(__('doctor_panel.revenue.per_visit'), $r['count'] === 0 ? '—' : $this->money($r['total'] / $r['count']))
                ->description(trans_choice('doctor_panel.revenue.visits', $r['count'], ['count' => $r['count']])),
        ];
    }
}
