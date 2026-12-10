<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The channel whose codes stopped arriving. While an SMS alarm is open and
 * WhatsApp is on, codes go by WhatsApp instead. Every alarm so far was SMS.
 *
 * And who closed it, when an admin did ("SMS works again") rather than a
 * patient typing a code: the recovery messages say which.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_alarms', function (Blueprint $table): void {
            $table->string('channel', 16)->default('sms')->after('id');
            $table->foreignId('closed_by')->nullable()->after('ended_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('otp_alarms', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn('channel');
        });
    }
};
