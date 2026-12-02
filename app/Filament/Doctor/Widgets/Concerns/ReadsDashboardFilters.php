<?php

namespace App\Filament\Doctor\Widgets\Concerns;

use App\Models\Clinic;
use App\Services\V1\Dashboard\DoctorDashboardService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

/**
 * What every widget on the doctor's dashboard reads: the clinics and
 * branches chosen above them, and the period.
 */
trait ReadsDashboardFilters
{
    use InteractsWithPageFilters;

    protected function dashboard(): DoctorDashboardService
    {
        return app(DoctorDashboardService::class);
    }

    /** @return list<array{clinic: Clinic, branches: list<int>|null}> */
    protected function selection(): array
    {
        return $this->dashboard()->selection(auth()->user(), $this->pageFilters['clinic'] ?? null, $this->pageFilters['branch'] ?? null);
    }

    protected function periodKey(): ?string
    {
        return $this->pageFilters['period'] ?? null;
    }

    protected function money(float $amount): string
    {
        return number_format($amount, 0).' '.__('messages.currency');
    }

    protected function percent(?float $value): string
    {
        return $value === null ? '—' : rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
    }
}
