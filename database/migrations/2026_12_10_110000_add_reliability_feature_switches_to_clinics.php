<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One switch per booking reliability feature, set by the platform admin per
 * clinic. Off until somebody decides a clinic gets the feature:
 *
 *  - reliability_classes_enabled: the patient classes and the calls screen;
 *  - duplicate_alerts_enabled: "same full name on another number" alerts;
 *  - shared_phones_enabled: several patients on one number (else one);
 *  - device_detection_enabled: the same browser booking under two numbers.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'reliability_classes_enabled',
        'duplicate_alerts_enabled',
        'shared_phones_enabled',
        'device_detection_enabled',
    ];

    public function up(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $after = 'overbooking_daily_cap';

            foreach (self::COLUMNS as $column) {
                if (! Schema::hasColumn('clinics', $column)) {
                    $table->boolean($column)->default(false)->after($after);
                }
                $after = $column;
            }
        });
    }

    public function down(): void
    {
        Schema::table('clinics', function (Blueprint $table): void {
            $table->dropColumn(array_values(array_filter(
                self::COLUMNS,
                fn (string $column): bool => Schema::hasColumn('clinics', $column),
            )));
        });
    }
};
