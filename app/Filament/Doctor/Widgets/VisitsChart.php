<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Widgets\ChartWidget;

class VisitsChart extends ChartWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 2;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    public function getHeading(): ?string
    {
        return __('doctor_panel.chart.heading');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $daily = $this->dashboard()->dailyFor($this->selection(), $this->periodKey());

        // A narrow bar for a day or a week rather than one filling the card.
        $bar = ['stack' => 'visits', 'maxBarThickness' => 48];

        return [
            'labels' => $daily['labels'],
            'datasets' => [
                ['label' => __('doctor_panel.chart.done'), 'data' => $daily['done'], 'backgroundColor' => '#16a34a'] + $bar,
                ['label' => __('doctor_panel.chart.no_show'), 'data' => $daily['no_show'], 'backgroundColor' => '#dc2626'] + $bar,
                ['label' => __('doctor_panel.chart.cancelled'), 'data' => $daily['cancelled'], 'backgroundColor' => '#9ca3af'] + $bar,
            ],
        ];
    }

    protected function getOptions(): array
    {
        $rtl = app()->getLocale() === 'ar';

        return [
            // The card's height rather than its width decides the plot's, so a
            // phone still gets a chart that can be read.
            'maintainAspectRatio' => false,
            'scales' => [
                // Arabic reads right to left: the first day on the right.
                'x' => ['stacked' => true, 'reverse' => $rtl, 'ticks' => ['maxRotation' => 0, 'autoSkip' => true, 'maxTicksLimit' => 10]],
                'y' => ['stacked' => true, 'beginAtZero' => true, 'position' => $rtl ? 'right' : 'left', 'ticks' => ['precision' => 0]],
            ],
            'plugins' => ['legend' => ['rtl' => $rtl], 'tooltip' => ['rtl' => $rtl]],
        ];
    }
}
