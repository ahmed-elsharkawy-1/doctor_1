<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart overbooking (booking reliability, Phase 5): a slot held by a risky
 * patient takes a second booking, so a no-show no longer leaves a hole.
 *
 * Off per clinic until it is switched on. The second booking points at the
 * one it shares with; both keep their own times and visits.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->boolean('overbooking_enabled')->default(false)->after('no_show_block_enabled');
            $table->unsignedTinyInteger('overbooking_daily_cap')->nullable()->after('overbooking_enabled');
        });

        Schema::table('bookings', function (Blueprint $table): void {
            $table->foreignId('shares_slot_with')->nullable()->after('device_key')
                ->constrained('bookings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shares_slot_with');
        });

        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn(['overbooking_enabled', 'overbooking_daily_cap']);
        });
    }
};
