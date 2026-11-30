<?php

namespace App\Console\Commands;

use App\Models\Patient;
use App\Support\PersonKey;
use Illuminate\Console\Command;

/**
 * Gives every patient created before the column existed their person key.
 * Run once by hand after the deploy; safe to run again, since it only fills
 * patients that still have none.
 */
class BackfillPersonKeysCommand extends Command
{
    protected $signature = 'patients:backfill-person-keys
                            {--dry-run : Count the patients without writing}';

    protected $description = 'Store the anonymous person key on patients that have none';

    public function handle(): int
    {
        $count = 0;

        Patient::query()->whereNull('person_key')->chunkById(500, function ($patients) use (&$count): void {
            foreach ($patients as $patient) {
                $count++;

                if (! $this->option('dry-run')) {
                    // Quietly: a stored copy of what it always was, not an edit.
                    Patient::query()->whereKey($patient->id)->whereNull('person_key')->toBase()
                        ->update(['person_key' => PersonKey::for($patient->phone)]);
                }
            }
        });

        $this->info(($this->option('dry-run') ? 'Dry run: nothing written. ' : '').$count.' patient(s) without a key.');

        return self::SUCCESS;
    }
}
