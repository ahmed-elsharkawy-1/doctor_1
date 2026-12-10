<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The channel whose codes stopped arriving. While an SMS alarm is open and
 * WhatsApp is on, codes go by WhatsApp instead. Every alarm so far was SMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_alarms', function (Blueprint $table): void {
            $table->string('channel', 16)->default('sms')->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('otp_alarms', function (Blueprint $table): void {
            $table->dropColumn('channel');
        });
    }
};
