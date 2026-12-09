<?php

use App\Support\NameKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two files the clinic says are one person (booking reliability, Phase 3).
 *
 * The files are never merged: each keeps its own number, code and visits.
 * A `linked` pair makes the reliability rules (class, points, pauses, ban)
 * read both. A `dismissed` pair is the secretary saying "not the same
 * person", so their matching names are never raised again.
 *
 * Stored once per pair, smaller id first.
 *
 * `patients.name_key` is the normalised name the match is made on
 * (App\Support\NameKey), filled here for every patient already on file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('other_patient_id')->constrained('patients')->cascadeOnDelete();
            $table->string('status', 16);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['patient_id', 'other_patient_id']);
            $table->index(['clinic_id', 'status']);
            $table->index('other_patient_id');
        });

        Schema::table('patients', function (Blueprint $table): void {
            if (! Schema::hasColumn('patients', 'name_key')) {
                $table->string('name_key', 191)->nullable()->after('name');
                $table->index(['clinic_id', 'name_key']);
            }
        });

        DB::table('patients')->select(['id', 'name'])->orderBy('id')->chunkById(500, function ($patients): void {
            foreach ($patients as $patient) {
                DB::table('patients')->where('id', $patient->id)->update(['name_key' => NameKey::for($patient->name)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table): void {
            if (Schema::hasColumn('patients', 'name_key')) {
                $table->dropIndex(['clinic_id', 'name_key']);
                $table->dropColumn('name_key');
            }
        });

        Schema::dropIfExists('patient_links');
    }
};
