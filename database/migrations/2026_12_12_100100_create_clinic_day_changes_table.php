<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every change to whether a clinic works on a date, or takes website
 * bookings on it: a holiday added or removed, an extra day opened or
 * removed, online booking closed or opened. Who made it, and from where.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_day_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            // The branch it was about; null for every branch, and for the
            // online switch, which is the clinic's.
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            // The day the change is about, not the day it was made.
            $table->date('date');
            // App\Enums\ClinicDayAction
            $table->string('action', 30);
            // App\Enums\ClinicDayChangeSource
            $table->string('source', 20);
            // Hours opened, a note, how many bookings the day had.
            $table->json('details')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Matches Clinic::dayChanges(): one clinic's rows, newest id first.
            $table->index(['clinic_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_day_changes');
    }
};
