<?php

namespace App\Filament\Admin\Resources\Reservations;

use App\Filament\Admin\Resources\Reservations\Pages\ListReservations;
use App\Filament\Admin\Resources\Reservations\Tables\ReservationsTable;
use App\Models\Booking;
use App\Models\User;
use App\Services\V1\Reservations\ReservationExport;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Every reservation, one row each, for the product team's analysis of
 * patient behaviour — and its CSV. Built by ReservationExport, which keeps
 * patients pseudonymous: a person key and a patient code, never a name or
 * a phone number.
 *
 * Read-only, and for super admins only.
 */
class ReservationResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static ?string $slug = 'reservations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'reports';

    protected static ?int $navigationSort = 30;

    public static function getNavigationGroup(): ?string
    {
        return __('filament.nav.reports');
    }

    public static function getModelLabel(): string
    {
        return __('filament.reservation.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('filament.reservation.plural_label');
    }

    public static function getEloquentQuery(): Builder
    {
        return app(ReservationExport::class)->query(parent::getEloquentQuery());
    }

    public static function table(Table $table): Table
    {
        return ReservationsTable::configure($table);
    }

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = Auth::user();

        return $user?->isSuperAdmin() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReservations::route('/'),
        ];
    }
}
