<?php

namespace App\Filament\Admin\Resources\Reservations\Pages;

use App\Filament\Admin\Resources\Reservations\ReservationResource;
use App\Services\V1\Reservations\ReservationExport;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListReservations extends ListRecords
{
    protected static string $resource = ReservationResource::class;

    public function getSubheading(): ?string
    {
        return __('filament.reservation.subheading');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label(__('filament.reservation.export'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->action(fn (): StreamedResponse => $this->export()),
        ];
    }

    /** The reservations the table's filters and search select, all of them. */
    public function export(): StreamedResponse
    {
        $query = $this->getFilteredSortedTableQuery();
        $export = app(ReservationExport::class);

        return response()->streamDownload(function () use ($export, $query): void {
            $out = fopen('php://output', 'w');
            // Excel reads a BOM-less UTF-8 file as the local code page, which
            // turns Arabic into question marks.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ReservationExport::COLUMNS);

            foreach ($export->rows($query) as $row) {
                fputcsv($out, array_map(ReservationExport::safeCell(...), array_values($row)));
            }

            fclose($out);
        }, 'reservations-'.now()->format('Y-m-d-Hi').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
