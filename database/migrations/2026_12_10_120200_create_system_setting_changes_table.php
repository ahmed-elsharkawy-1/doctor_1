<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed which system setting, when, from what to what.
 * `system_settings.updated_by` only ever knew the last person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_setting_changes', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 100)->index();
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_setting_changes');
    }
};
