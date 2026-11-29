<?php

namespace App\Filament\Doctor\Widgets;

use App\Filament\Doctor\Widgets\Concerns\ReadsDashboardFilters;
use App\Services\V1\Dashboard\DoctorDashboardService;
use Filament\Widgets\Widget;

/**
 * Side by side over the period: the doctor's clinics when all are read, the
 * one clinic's branches when one is. Shown only for a doctor with something
 * to compare.
 */
class SideBySide extends Widget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 6;

    // A handful of small queries: shown at once, not as each scrolls into view.
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.doctor.widgets.side-by-side';

    public static function canView(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        $service = app(DoctorDashboardService::class);
        $clinics = $service->clinics($user);

        return $clinics->count() > 1
            || ($clinics->count() === 1 && $service->branchChoices($clinics->first())->isNotEmpty());
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $comparison = $this->dashboard()->comparisonFor($this->selection(), $this->periodKey());

        return [
            'by' => $comparison['by'],
            'rows' => $comparison['rows'],
            'money' => fn (float $amount) => $this->money($amount),
            'percent' => fn (?float $value) => $this->percent($value),
        ];
    }
}
