<?php

namespace App\Filament\Doctor\Pages;

use App\Models\Branch;
use App\Services\V1\Dashboard\DoctorDashboardService;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * The doctor's dashboard: one period, and every clinic of theirs or one of
 * them — all its branches or one — for every widget below. A doctor with one
 * clinic sees no clinic filter; a clinic with one branch, no branch filter.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    /**
     * Each visit starts on this month and every clinic, rather than wherever
     * the last one was left; a link can still carry its own filters.
     */
    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function getTitle(): string
    {
        $selection = $this->service()->selection(auth()->user(), $this->filters['clinic'] ?? null, null);

        return count($selection) === 1
            ? $selection[0]['clinic']->name
            : __('doctor_panel.all_clinics');
    }

    public function filtersForm(Schema $schema): Schema
    {
        $clinics = $this->service()->clinics(auth()->user());

        return $schema
            ->columns(['default' => 1, 'sm' => 2, 'xl' => 3])
            ->components([
                Select::make('period')
                    ->label(__('doctor_panel.filter.period'))
                    ->options($this->service()->periods())
                    ->default(DoctorDashboardService::DEFAULT_PERIOD)
                    ->selectablePlaceholder(false),
                Select::make('clinic')
                    ->label(__('doctor_panel.filter.clinic'))
                    ->placeholder(__('doctor_panel.all_clinics'))
                    ->options($clinics->pluck('name', 'id')->all())
                    ->visible($clinics->count() > 1)
                    // A branch belongs to one clinic: choosing another starts over.
                    ->afterStateUpdated(fn (Set $set) => $set('branch', null)),
                Select::make('branch')
                    ->label(__('doctor_panel.filter.branch'))
                    ->placeholder(__('doctor_panel.filter.all_branches'))
                    ->options(fn (Get $get): array => $this->branchOptions($get('clinic')))
                    ->visible(fn (Get $get): bool => $this->branchOptions($get('clinic')) !== []),
            ]);
    }

    public function getColumns(): int|array
    {
        return 2;
    }

    /**
     * The branches of the one clinic read, once it has more than one.
     *
     * @return array<int, string>
     */
    private function branchOptions(mixed $clinicId): array
    {
        $selection = $this->service()->selection(auth()->user(), $clinicId, null);

        if (count($selection) !== 1) {
            return [];
        }

        return $this->service()->branchChoices($selection[0]['clinic'])
            ->mapWithKeys(fn (Branch $b) => [$b->id => $b->is_active ? $b->name : $b->name.' ('.__('doctor_panel.inactive').')'])
            ->all();
    }

    private function service(): DoctorDashboardService
    {
        return app(DoctorDashboardService::class);
    }
}
