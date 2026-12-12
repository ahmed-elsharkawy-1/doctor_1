<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A day closed to website bookings is closed at one branch, not the whole
 * clinic: `clinic_online_closed_days.branch_id`, one row per branch and date.
 *
 * A day already closed was closed for the clinic, so it becomes closed at
 * every branch the clinic has. A row at a clinic with no branch closes
 * nothing and goes. The column is filled before it is required, and its key
 * is added last, so no step changes a column a key already holds. A re-run
 * after a failure picks up where it stopped.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Each step checks first: on MySQL a failed run keeps what it did,
        // and a re-run carries on from there.
        if (! Schema::hasColumn('clinic_online_closed_days', 'branch_id')) {
            Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
                $table->unsignedBigInteger('branch_id')->nullable()->after('clinic_id');
            });
        }

        // Takes over from the unique key as the clinic key's index, which
        // MySQL needs before that key can go; and the key goes before a day
        // gets one row per branch.
        if (! Schema::hasIndex('clinic_online_closed_days', 'clinic_online_closed_days_clinic_id_date_index')) {
            Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
                $table->index(['clinic_id', 'date']);
            });
        }

        if (Schema::hasIndex('clinic_online_closed_days', 'clinic_online_closed_days_clinic_id_date_unique')) {
            Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
                $table->dropUnique(['clinic_id', 'date']);
            });
        }

        $branches = DB::table('branches')->orderBy('id')->get(['id', 'clinic_id'])->groupBy('clinic_id');

        foreach (DB::table('clinic_online_closed_days')->whereNull('branch_id')->get() as $row) {
            $ids = $branches->get($row->clinic_id)?->pluck('id')->all() ?? [];

            if ($ids === []) {
                DB::table('clinic_online_closed_days')->where('id', $row->id)->delete();

                continue;
            }

            DB::table('clinic_online_closed_days')->where('id', $row->id)->update(['branch_id' => array_shift($ids)]);

            foreach ($ids as $id) {
                DB::table('clinic_online_closed_days')->insert([
                    'clinic_id' => $row->clinic_id,
                    'branch_id' => $id,
                    'date' => $row->date,
                    'closed_by' => $row->closed_by,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            }
        }

        Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
        });

        Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->unique(['branch_id', 'date']);
        });
    }

    public function down(): void
    {
        // Back to one row per clinic and date: the first branch's stays.
        $keep = DB::table('clinic_online_closed_days')
            ->select(DB::raw('MIN(id) as id'))
            ->groupBy('clinic_id', 'date')
            ->pluck('id');

        DB::table('clinic_online_closed_days')->whereNotIn('id', $keep)->delete();

        Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
            $table->dropForeign(['branch_id']);
            $table->dropUnique(['branch_id', 'date']);
            $table->unique(['clinic_id', 'date']);
        });

        Schema::table('clinic_online_closed_days', function (Blueprint $table): void {
            $table->dropIndex(['clinic_id', 'date']);
            $table->dropColumn('branch_id');
        });
    }
};
