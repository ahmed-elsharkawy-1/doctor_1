<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A date one branch opens outside its weekly schedule — a Saturday it is
 * normally off — with that date's own hours. The weekly schedule is not
 * touched; a holiday closing the branch that date still wins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_extra_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            // [{"start_time": "17:00", "end_time": "22:00"}, ...], none past midnight.
            $table->json('periods');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['branch_id', 'date']);
            $table->index(['clinic_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_extra_days');
    }
};
