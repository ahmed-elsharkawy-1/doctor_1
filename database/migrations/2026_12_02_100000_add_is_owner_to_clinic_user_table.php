<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whose clinic it is, per clinic: one login can be linked to several clinics,
 * and the doctor's dashboard shows the money of those it owns only.
 *
 * Every link an owner already has is theirs, as `users.is_owner` has said
 * until now; a super admin can then untick a clinic in the user form.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinic_user', function (Blueprint $table): void {
            $table->boolean('is_owner')->default(false)->after('user_id');
        });

        DB::table('clinic_user')
            ->whereIn('user_id', DB::table('users')->select('id')->where('is_owner', true))
            ->update(['is_owner' => true]);
    }

    public function down(): void
    {
        Schema::table('clinic_user', function (Blueprint $table): void {
            $table->dropColumn('is_owner');
        });
    }
};
