<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every change to a patient's name or phone: what it was, what it became,
 * who changed it and from where. The patient row only keeps the latest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_detail_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            // Null on a side that did not change.
            $table->string('old_name')->nullable();
            $table->string('new_name')->nullable();
            $table->string('old_phone', 32)->nullable();
            $table->string('new_phone', 32)->nullable();
            // App\Enums\PatientDetailChangeSource
            $table->string('source', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Matches Patient::detailChanges(): one patient's rows, newest id first.
            $table->index(['patient_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_detail_changes');
    }
};
