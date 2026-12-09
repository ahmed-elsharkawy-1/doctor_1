<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One phone, several patients (booking reliability, Phase 3b): a husband
 * booking for his wife and his mother, a mother for two children. The phone
 * is a way to reach them; the patient is chosen by name. How many a phone
 * may hold is App\Services\V1\Patients\PatientService::perPhoneCap().
 *
 * The unique (clinic_id, phone) becomes a plain index: lookups by phone stay
 * fast. Added before the unique goes, so clinic_id's foreign key always has
 * an index to stand on (MySQL refuses otherwise).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            $table->index(['clinic_id', 'phone'], 'patients_clinic_id_phone_index');
        });

        Schema::table('patients', function (Blueprint $table): void {
            $table->dropUnique(['clinic_id', 'phone']);
        });
    }

    /** Fails while a phone holds two patients: say which first, by hand. */
    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            $table->unique(['clinic_id', 'phone']);
        });

        Schema::table('patients', function (Blueprint $table): void {
            $table->dropIndex('patients_clinic_id_phone_index');
        });
    }
};
