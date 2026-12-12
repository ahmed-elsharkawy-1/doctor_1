<?php

namespace App\Filament\Admin\Resources\Clinics\Pages;

use App\Enums\ClinicDayAction;
use App\Exceptions\ApiException;
use App\Filament\Admin\Resources\Clinics\ClinicResource;
use App\Models\Branch;
use App\Models\Clinic;
use App\Models\ClinicDayChange;
use App\Models\User;
use App\Services\V1\Clinic\ClinicDayService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

/**
 * One clinic's days, for the super admin: pick a date and a branch, see
 * whether the branch works and takes website bookings that day,
 * change either, and read every change made to the clinic's days — here or
 * by the clinic itself.
 *
 * The rules live in ClinicDayService; this page shows the state and hands
 * the clicks over.
 */
class ManageClinicDays extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = ClinicResource::class;

    protected string $view = 'filament.admin.clinics.days';

    public string $date = '';

    public ?int $branchId = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->date = $this->clinic()->currentDay()->toDateString();
        $this->branchId = $this->clinic()->firstBranchId();
    }

    public static function canAccess(array $parameters = []): bool
    {
        return ClinicResource::canViewAny();
    }

    public function getTitle(): string
    {
        return __('clinic_days.title');
    }

    public function getSubheading(): ?string
    {
        return $this->clinic()->name;
    }

    /** A cleared or broken date input falls back to the clinic's today. */
    public function updatedDate(): void
    {
        try {
            $this->date = Carbon::parse($this->date)->toDateString();
        } catch (\Throwable) {
            $this->date = $this->clinic()->currentDay()->toDateString();
        }
    }

    /** Another clinic's branch, or none, falls back to the first one. */
    public function updatedBranchId(): void
    {
        $this->branchId = $this->branch()?->id;
    }

    public function closeDayAction(): Action
    {
        return Action::make('closeDay')
            ->label(__('clinic_days.actions.close'))
            ->icon('heroicon-o-lock-closed')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('clinic_days.actions.close'))
            ->modalDescription(function (): string {
                $state = $this->state();
                $text = __('clinic_days.actions.close_confirm', ['date' => $this->readableDate()]);

                return $state['bookings_count'] > 0
                    ? $text.' '.__('clinic_days.actions.close_bookings', ['count' => $state['bookings_count']])
                    : $text;
            })
            ->schema([
                Textarea::make('note')->label(__('clinic_days.actions.note'))->rows(2)->maxLength(255),
            ])
            ->visible(fn (): bool => ! $this->state()['is_past'] && $this->state()['works'])
            ->action(fn (array $data) => $this->run(
                fn (ClinicDayService $days) => $days->close($this->clinic(), $this->date, $this->admin(), $data['note'] ?? null, $this->branch()),
            ));
    }

    public function openDayAction(): Action
    {
        return Action::make('openDay')
            ->label(__('clinic_days.actions.open'))
            ->icon('heroicon-o-lock-open')
            ->color('success')
            ->modalHeading(__('clinic_days.actions.open'))
            ->modalSubmitActionLabel(__('clinic_days.actions.open'))
            ->schema(fn (): array => $this->needsHours()
                ? [
                    Text::make(__('clinic_days.actions.open_hours')),
                    Repeater::make('periods')
                        ->label(__('clinic_days.actions.periods'))
                        ->schema([
                            TimePicker::make('start_time')->label(__('clinic_days.actions.start_time'))->seconds(false)->required(),
                            TimePicker::make('end_time')->label(__('clinic_days.actions.end_time'))->seconds(false)->required(),
                        ])
                        ->columns(2)
                        ->defaultItems(1)
                        ->minItems(1)
                        ->addActionLabel(__('clinic_days.actions.add_period')),
                ]
                : array_filter([
                    Text::make(__('clinic_days.actions.open_confirm', ['date' => $this->readableDate()])),
                    $this->state()['holiday_for_all']
                        ? Text::make(__('clinic_days.actions.open_one_branch', ['branch' => $this->state()['branch']->name]))
                        : null,
                ]))
            ->visible(fn (): bool => ! $this->state()['is_past'] && ! $this->state()['works'])
            ->action(fn (array $data) => $this->run(
                fn (ClinicDayService $days) => $days->open($this->clinic(), $this->date, $this->admin(), array_values($data['periods'] ?? []), $this->branch()),
            ));
    }

    public function closeOnlineAction(): Action
    {
        return Action::make('closeOnline')
            ->label(__('clinic_days.actions.close_online'))
            ->icon('heroicon-o-globe-alt')
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(fn (): string => __('clinic_days.actions.close_online_confirm', ['date' => $this->readableDate()]))
            ->visible(fn (): bool => ! $this->state()['is_past'] && $this->state()['works'] && ! $this->state()['online_closed'])
            ->action(fn () => $this->run(
                fn (ClinicDayService $days) => $days->closeOnline($this->clinic(), $this->date, $this->admin(), $this->branch()),
            ));
    }

    public function openOnlineAction(): Action
    {
        return Action::make('openOnline')
            ->label(__('clinic_days.actions.open_online'))
            ->icon('heroicon-o-globe-alt')
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (): bool => ! $this->state()['is_past'] && $this->state()['online_closed'])
            ->action(fn () => $this->run(
                fn (ClinicDayService $days) => $days->openOnline($this->clinic(), $this->date, $this->admin(), $this->branch()),
            ));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => ClinicDayChange::query()->where('clinic_id', $this->clinic()->id)->with(['changedBy', 'branch']))
            ->heading(__('clinic_days.log.heading'))
            ->emptyStateHeading(__('clinic_days.log.empty'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('date')
                    ->label(__('clinic_days.log.date'))
                    ->date('l j F Y'),
                TextColumn::make('action')
                    ->label(__('clinic_days.log.action'))
                    ->badge()
                    ->formatStateUsing(fn (ClinicDayAction $state): string => $state->label())
                    ->color(fn (ClinicDayAction $state): string => $state->color()),
                TextColumn::make('details')
                    ->label(__('clinic_days.log.details'))
                    ->state(fn (ClinicDayChange $record): string => $this->details($record))
                    ->wrap(),
                TextColumn::make('branch.name')
                    ->label(__('clinic_days.log.branch'))
                    ->placeholder(__('clinic_days.log.all_branches'))
                    ->visible(fn (): bool => $this->hasBranches()),
                TextColumn::make('changedBy.name')
                    ->label(__('clinic_days.log.by'))
                    ->placeholder('—'),
                TextColumn::make('source')
                    ->label(__('clinic_days.log.source'))
                    ->formatStateUsing(fn ($state): string => $state->label()),
                TextColumn::make('created_at')
                    ->label(__('clinic_days.log.at'))
                    ->dateTime('j M Y، g:i A', $this->clinic()->timezone),
            ])
            ->paginated([10, 25, 50]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'state' => $this->state(),
            'readableDate' => $this->readableDate(),
            'branches' => $this->hasBranches() ? $this->clinic()->branches()->pluck('name', 'id') : collect(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return app(ClinicDayService::class)->state($this->clinic(), $this->date, $this->branch());
    }

    private function needsHours(): bool
    {
        $state = $this->state();

        return ! $state['weekly_open'] && $state['extra_day'] === null;
    }

    private function details(ClinicDayChange $change): string
    {
        $details = $change->details ?? [];
        $parts = [];

        foreach ($details['periods'] ?? [] as $period) {
            $parts[] = $period['start_time'].' – '.$period['end_time'];
        }

        if (($details['bookings_count'] ?? 0) > 0) {
            $parts[] = __('clinic_days.log.bookings_count', ['count' => $details['bookings_count']]);
        }

        if (($details['note'] ?? '') !== '') {
            $parts[] = $details['note'];
        }

        return $parts === [] ? '—' : implode('، ', $parts);
    }

    private function run(callable $change): void
    {
        try {
            app()->call($change);
        } catch (ApiException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        Notification::make()->success()->title(__('clinic_days.actions.done'))->send();
        $this->resetTable();
    }

    private function readableDate(): string
    {
        return Carbon::parse($this->date)->locale(app()->getLocale())->translatedFormat('l j F Y');
    }

    private function branch(): ?Branch
    {
        $branch = $this->branchId === null ? null : $this->clinic()->branches()->whereKey($this->branchId)->first();

        return $branch ?? $this->clinic()->firstBranch();
    }

    private function hasBranches(): bool
    {
        return $this->clinic()->branches()->count() > 1;
    }

    private function admin(): ?User
    {
        // The panel's own guard (multi-auth): the default one is the clinic's.
        $user = Filament::auth()->user();

        return $user instanceof User ? $user : null;
    }

    private function clinic(): Clinic
    {
        /** @var Clinic $clinic */
        $clinic = $this->getRecord();

        return $clinic;
    }
}
