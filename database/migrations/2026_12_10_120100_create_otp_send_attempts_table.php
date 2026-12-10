<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every try at sending a verification code, on either channel. Never the
 * code itself. Kept 8 days, enough for the admin page's 7-day numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otp_send_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('clinic_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('phone_verification_id')->nullable()->constrained()->nullOnDelete();
            $table->string('phone', 32);
            $table->string('channel', 16);
            // The wamid for WhatsApp; SMS gives none.
            $table->string('provider_message_id')->nullable()->index();
            // sent, failed, then delivered / read / failed from Meta's webhook.
            $table->string('status', 16);
            $table->string('error_code', 32)->nullable();
            $table->string('error', 500)->nullable();
            $table->boolean('fallback_used')->default(false);
            // From the admin's "send test code" button.
            $table->boolean('is_test')->default(false);
            $table->timestamps();

            $table->index(['created_at', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp_send_attempts');
    }
};
