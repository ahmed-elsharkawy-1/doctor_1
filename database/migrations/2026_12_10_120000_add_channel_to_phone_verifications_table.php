<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which channel a code actually went out on, and whether that was the
 * fallback. The code screen tells the patient where to look, and the outage
 * alarm counts each channel on its own.
 *
 * Every existing row went by SMS, so that is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table): void {
            $table->string('channel', 16)->default('sms')->after('code_hash');
            $table->boolean('fell_back')->default(false)->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table): void {
            $table->dropColumn(['channel', 'fell_back']);
        });
    }
};
