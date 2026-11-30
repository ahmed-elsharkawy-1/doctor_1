<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who ended each booking (App\Enums\ClosedBy). Only adds the columns: old
 * bookings are filled in by bookings:backfill-closed-by, run once by hand,
 * so a deploy never rewrites existing rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            if (! Schema::hasColumn('bookings', 'closed_by')) {
                $table->string('closed_by', 20)->nullable()->after('cancelled_at');
            }

            if (! Schema::hasColumn('bookings', 'closed_by_inferred')) {
                $table->boolean('closed_by_inferred')->default(false)->after('closed_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table): void {
            foreach (['closed_by', 'closed_by_inferred'] as $column) {
                if (Schema::hasColumn('bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
