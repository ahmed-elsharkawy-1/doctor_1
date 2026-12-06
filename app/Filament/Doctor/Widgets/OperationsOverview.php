<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class OperationsOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 5;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, int> */
    protected function getColumns(): array
    {
        return ['default' => 2, 'md' => 3, 'xl' => 5];
    }

    protected function getHeading(): ?string
    {
        return __('doctor_panel.operations.heading');
    }

    protected function getStats(): array
    {
        $o = $this->dashboard()->operationsFor($this->selection(), $this->periodKey());

        return [
            Stat::make(__('doctor_panel.operations.waiting'), number_format($o['waiting']))
                ->description(__('doctor_panel.operations.waiting_hint')),
            Stat::make(__('doctor_panel.operations.emergency_cancelled'), number_format($o['emergency_cancelled'])),
            Stat::make(__('doctor_panel.operations.delay_notices'), number_format($o['delay_notices'])),
            Stat::make(__('doctor_panel.operations.whatsapp_sent'), number_format($o['whatsapp_sent']))
                ->description($o['whatsapp_failed'] > 0
                    ? trans_choice('doctor_panel.operations.whatsapp_failed', $o['whatsapp_failed'], ['count' => $o['whatsapp_failed']])
                    : __('doctor_panel.operations.whatsapp_none_failed'))
                ->color($o['whatsapp_failed'] > 0 ? 'warning' : 'gray'),
            Stat::make(__('doctor_panel.operations.satisfied'), $o['satisfied_percent'] === null ? '—' : $o['satisfied_percent'].'%')
                ->description($o['reviews'] === 0
                    ? __('doctor_panel.operations.no_reviews')
                    : trans_choice('doctor_panel.operations.reviews', $o['reviews'], ['count' => $o['reviews']])),
        ];
    }
}
