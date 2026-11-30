<?php

namespace App\Filament\Admin\Resources\Reservations\Tables;

use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\ClosedBy;
use App\Models\Booking;
use App\Support\PersonKey;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The page shows the columns worth scanning; the CSV carries all of them
 * (ReservationExport::COLUMNS).
 */
class ReservationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('bookings.id', 'desc')
            ->columns([
                TextColumn::make('id')
                    ->label(__('filament.reservation.id'))
                    ->sortable(),

                TextColumn::make('clinic.name')
                    ->label(__('filament.reservation.clinic'))
                    ->toggleable(),

                TextColumn::make('person_key')
                    ->label(__('filament.reservation.person_key'))
                    ->state(fn (Booking $record): ?string => PersonKey::for($record->patient?->phone))
                    ->fontFamily('mono')
                    ->copyable(),

                TextColumn::make('patient.code')
                    ->label(__('filament.reservation.patient_code'))
                    ->searchable(),

                TextColumn::make('start_at')
                    ->label(__('filament.reservation.appointment_at'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),

                TextColumn::make('source')
                    ->label(__('filament.reservation.source'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?BookingSource $state): string => $state?->label() ?? '—'),

                TextColumn::make('status')
                    ->label(__('filament.reservation.status'))
                    ->badge()
                    ->formatStateUsing(fn (BookingStatus $state): string => $state->label())
                    ->color(fn (BookingStatus $state): string => match ($state) {
                        BookingStatus::DONE => 'success',
                        BookingStatus::CANCELLED => 'warning',
                        BookingStatus::NO_SHOW => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('closed_by')
                    ->label(__('filament.reservation.closed_by'))
                    ->formatStateUsing(fn (?ClosedBy $state, Booking $record): string => $state === null
                        ? '—'
                        : $state->label().($record->closed_by_inferred ? ' '.__('filament.reservation.inferred') : ''))
                    ->placeholder('—'),

                TextColumn::make('arrived_at')
                    ->label(__('filament.reservation.arrived_at'))
                    ->dateTime('H:i')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('called_in_at')
                    ->label(__('filament.reservation.called_in_at'))
                    ->dateTime('H:i')
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('completed_at')
                    ->label(__('filament.reservation.completed_at'))
                    ->dateTime('H:i')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('clinic_id')
                    ->label(__('filament.reservation.clinic'))
                    ->relationship('clinic', 'name')
                    ->searchable()
                    ->preload(),

                // Test clinics hold demo bookings that would skew any number;
                // left out unless asked for.
                Filter::make('real_clinics')
                    ->label(__('filament.reservation.real_clinics_only'))
                    ->toggle()
                    ->default()
                    ->query(fn (Builder $query): Builder => $query->whereHas('clinic', fn (Builder $clinic) => $clinic->where('is_test', false))),

                Filter::make('visit_date')
                    ->schema([
                        DatePicker::make('from')->label(__('filament.reservation.from')),
                        DatePicker::make('until')->label(__('filament.reservation.until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('bookings.visit_date', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date) => $query->whereDate('bookings.visit_date', '<=', $date))),

                SelectFilter::make('status')
                    ->label(__('filament.reservation.status'))
                    ->options(collect(BookingStatus::cases())->mapWithKeys(fn (BookingStatus $s): array => [$s->value => $s->label()])->all()),

                SelectFilter::make('closed_by')
                    ->label(__('filament.reservation.closed_by'))
                    ->options(collect(ClosedBy::cases())->mapWithKeys(fn (ClosedBy $c): array => [$c->value => $c->label()])->all()),

                SelectFilter::make('source')
                    ->label(__('filament.reservation.source'))
                    ->options(collect(BookingSource::cases())->mapWithKeys(fn (BookingSource $s): array => [$s->value => $s->label()])->all()),
            ]);
    }
}
