<?php

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\CancelReason;
use App\Enums\ClosedBy;
use App\Enums\PatientResponse;
use App\Enums\PatientResponseSource;
use App\Models\Booking;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Fills in `closed_by` on bookings that ended before it was recorded. Run
 * once by hand after the deploy; safe to run again, since it only touches
 * closed bookings that still have no value.
 *
 * Exact where the old columns say it outright: a WhatsApp cancel left the
 * patient's answer behind, an emergency is always the clinic, "incomplete"
 * is only ever written by the end-of-day job.
 *
 * Inferred, and marked `closed_by_inferred`, where only timing tells: the
 * job runs on the hour (routes/console.php), so what it closed carries a time
 * in the first seconds of an hour — a no-show's cancelled_at, or a finished
 * visit's updated_at when its finish is call-in plus the visit's length.
 */
class BackfillClosedByCommand extends Command
{
    protected $signature = 'bookings:backfill-closed-by
                            {--dry-run : Count what would be written without writing it}';

    protected $description = 'Record who closed bookings that ended before closed_by existed';

    /** The job's run, from the start of its hour. */
    private const JOB_SECONDS = 30;

    public function handle(): int
    {
        $counts = [];

        Booking::query()
            ->whereNull('closed_by')
            ->whereIn('status', [BookingStatus::DONE, BookingStatus::CANCELLED, BookingStatus::NO_SHOW])
            ->chunkById(500, function ($bookings) use (&$counts): void {
                foreach ($bookings as $booking) {
                    [$by, $inferred] = $this->decide($booking);
                    $key = $booking->status->value.' → '.$by->value.($inferred ? ' (inferred)' : '');
                    $counts[$key] = ($counts[$key] ?? 0) + 1;

                    if (! $this->option('dry-run')) {
                        // Quietly: this records history, it is not a change
                        // anyone made, so updated_at stays as it was.
                        Booking::query()->whereKey($booking->id)->whereNull('closed_by')->toBase()->update([
                            'closed_by' => $by->value,
                            'closed_by_inferred' => $inferred,
                        ]);
                    }
                }
            });

        ksort($counts);
        $this->table(['status → closed by', 'bookings'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->info(($this->option('dry-run') ? 'Dry run: nothing written. ' : '').array_sum($counts).' booking(s).');

        return self::SUCCESS;
    }

    /**
     * @return array{0: ClosedBy, 1: bool}
     */
    private function decide(Booking $booking): array
    {
        return match ($booking->status) {
            BookingStatus::CANCELLED => match ($booking->cancel_reason) {
                CancelReason::INCOMPLETE => [ClosedBy::DAILY_JOB, false],
                CancelReason::EMERGENCY => [ClosedBy::CLINIC, false],
                CancelReason::PATIENT_CANCELLED => $booking->patient_response === PatientResponse::CANCELLED
                    && $booking->patient_response_source === PatientResponseSource::WHATSAPP
                        ? [ClosedBy::WHATSAPP, false]
                        : [ClosedBy::CLINIC, false],
                default => [ClosedBy::CLINIC, true],
            },

            BookingStatus::NO_SHOW => [$this->onTheHour($booking->cancelled_at) ? ClosedBy::DAILY_JOB : ClosedBy::CLINIC, true],

            default => $this->finishedByFormula($booking)
                ? [$this->onTheHour($booking->updated_at) ? ClosedBy::DAILY_JOB : ClosedBy::CLINIC, true]
                : [ClosedBy::CLINIC, false],
        };
    }

    /** The job's finish time: call-in plus the visit's length, or no call-in at all. */
    private function finishedByFormula(Booking $booking): bool
    {
        if ($booking->called_in_at === null) {
            return true;
        }

        return $booking->completed_at !== null
            && $booking->completed_at->equalTo($booking->called_in_at->copy()->addMinutes((int) $booking->duration_minutes));
    }

    private function onTheHour(?Carbon $at): bool
    {
        return $at !== null && $at->minute === 0 && $at->second < self::JOB_SECONDS;
    }
}
