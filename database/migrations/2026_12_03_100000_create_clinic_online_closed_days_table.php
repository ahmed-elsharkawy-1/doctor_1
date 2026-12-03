<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Days the clinic has closed to bookings from the public page. Unlike a
 * holiday the clinic still works and the secretary still books it; only the
 * website stops offering it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_online_closed_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['clinic_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_online_closed_days');
    }
};
