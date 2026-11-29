<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * New patients in the period and how many came back — RetentionService's
 * cohort rule, by the branch of each patient's first visit.
 */
class PatientsOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 4;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getHeading(): ?string
    {
        return __('doctor_panel.patients.heading');
    }

    protected function getColumns(): int
    {
        return 2;
    }

    protected function getStats(): array
    {
        $p = $this->dashboard()->patientsFor($this->selection(), $this->periodKey());

        return [
            Stat::make(__('doctor_panel.patients.new'), number_format($p['cohort_size']))
                ->description(__('doctor_panel.patients.total', ['count' => number_format($p['total_patients'])])),
            Stat::make(__('doctor_panel.patients.return_rate'), $this->percent($p['return_rate']))
                ->description(match (true) {
                    $p['cohort_size'] === 0 => __('doctor_panel.patients.none_new'),
                    $p['return_rate'] === null => __('doctor_panel.patients.too_soon', ['count' => $p['maturing_count']]),
                    default => __('doctor_panel.patients.returned', ['count' => $p['returned_count'], 'maturing' => $p['maturing_count']]),
                }),
        ];
    }
}
