<?php

namespace App\Filament\Admin\Resources\Reservations\Tables;

use App\Enums\BookingSource;
use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Enums\PatientResponse;
use App\Enums\ReviewRating;
use App\Filament\Admin\Resources\OutboundMessages\OutboundMessageResource;
use App\Models\Booking;
use App\Services\V1\Reservations\ReservationExport;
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
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('id')
                    ->label(__('filament.reservation.id'))
                    ->searchable(query: fn (Builder $query, string $search): Builder => ctype_digit($search)
                        ? $query->where('bookings.id', (int) $search)
                        : $query)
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

                TextColumn::make('cancel_reason')
                    ->label(__('filament.reservation.cancel_reason'))
                    ->formatStateUsing(fn (?CancelReason $state): string => $state?->label() ?? '—')
                    ->placeholder('—')
                    ->toggleable(),

                // A cancellation can come days before the visit, so the date
                // is shown, and how far ahead it came.
                TextColumn::make('cancel_time')
                    ->label(__('filament.reservation.cancelled_at'))
                    ->state(fn (Booking $record): ?string => self::cancelTime($record))
                    ->placeholder('—')
                    ->toggleable(),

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

                // Negative: early.
                TextColumn::make('minutes_late')
                    ->label(__('filament.reservation.minutes_late'))
                    ->state(fn (Booking $record): ?int => ReservationExport::minutes($record->start_at, $record->arrived_at))
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('minutes_waiting')
                    ->label(__('filament.reservation.minutes_waiting'))
                    ->state(fn (Booking $record): ?int => ReservationExport::minutes($record->arrived_at, $record->called_in_at))
                    ->placeholder('—')
                    ->toggleable(),

                // Hidden until switched on from the columns button.
                TextColumn::make('visitType.name')
                    ->label(__('filament.reservation.visit_type'))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label(__('filament.reservation.booked_at'))
                    ->dateTime('Y-m-d H:i')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('morning_reminder_status')
                    ->label(__('filament.reservation.morning_reminder'))
                    ->formatStateUsing(fn (?string $state): string => OutboundMessageResource::statusLabel($state))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('patient_response')
                    ->label(__('filament.reservation.patient_reply'))
                    ->formatStateUsing(fn (?PatientResponse $state, Booking $record): string => $state === null
                        ? '—'
                        : $state->label().($record->patient_response_source ? ' · '.$record->patient_response_source->label() : ''))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('review_rating')
                    ->label(__('filament.reservation.review_rating'))
                    ->formatStateUsing(fn (?string $state): string => ReviewRating::tryFrom((string) $state)?->label() ?? '—')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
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

    /** "09-10 17:30 · قبل 1س 30د" — only for a cancellation. */
    public static function cancelTime(Booking $booking): ?string
    {
        if ($booking->status !== BookingStatus::CANCELLED || $booking->cancelled_at === null) {
            return null;
        }

        $at = $booking->cancelled_at->format('m-d H:i');
        $minutes = ReservationExport::minutes($booking->cancelled_at, $booking->start_at);

        if ($minutes === null) {
            return $at;
        }

        $key = $minutes >= 0 ? 'filament.reservation.before' : 'filament.reservation.after';

        return $at.' · '.__($key, ['time' => self::duration(abs($minutes))]);
    }

    private static function duration(int $minutes): string
    {
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);

        return match (true) {
            $days > 0 => __('filament.reservation.duration_dh', ['d' => $days, 'h' => $hours]),
            $hours > 0 => __('filament.reservation.duration_hm', ['h' => $hours, 'm' => $minutes % 60]),
            default => __('filament.reservation.duration_m', ['m' => $minutes]),
        };
    }
}
