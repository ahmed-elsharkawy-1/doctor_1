<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which browser made an online booking (booking reliability, Phase 4): a
 * keyed hash of a random first-party cookie, never a fingerprint. The same
 * browser booking under another number raises a "maybe the same patient"
 * alert when one of the two files is banned or not committed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->string('device_key', 40)->nullable()->after('referral');
            $table->index(['clinic_id', 'device_key']);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            $table->dropIndex(['clinic_id', 'device_key']);
            $table->dropColumn('device_key');
        });
    }
};
