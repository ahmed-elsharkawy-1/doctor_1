<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The anonymous person key (App\Support\PersonKey) on each patient, so the
 * product team can search by a key from any reservations file. Not unique:
 * the same phone at two clinics is one person, one key.
 *
 * Only adds the column: existing patients are filled by
 * patients:backfill-person-keys, run once by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            if (! Schema::hasColumn('patients', 'person_key')) {
                $table->string('person_key', 17)->nullable()->after('phone')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            if (Schema::hasColumn('patients', 'person_key')) {
                $table->dropIndex(['person_key']);
                $table->dropColumn('person_key');
            }
        });
    }
};
