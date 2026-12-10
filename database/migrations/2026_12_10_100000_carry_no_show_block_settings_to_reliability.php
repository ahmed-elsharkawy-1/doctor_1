<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The no-show block's two settings became the reliability ban's
 * (booking reliability, Phase 1). A super admin who changed them keeps
 * what they chose: the window as it was, and N no-shows as N × 2 points
 * (a no-show is 2 points). Settings never changed take the new defaults.
 */
return new class extends Migration
{
    private const MOVES = [
        'self_booking.no_show_block.threshold' => ['self_booking.reliability.ban_points', 2],
        'self_booking.no_show_block.window_days' => ['self_booking.reliability.ban_window_days', 1],
    ];

    public function up(): void
    {
        $this->move(fn (string $old, array $to): array => [$old, $to[0], $to[1]]);
    }

    public function down(): void
    {
        $this->move(fn (string $old, array $to): array => [$to[0], $old, 1 / $to[1]]);
    }

    /** @param  callable(string, array{0: string, 1: int}): array{0: string, 1: string, 2: int|float}  $direction */
    private function move(callable $direction): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }

        foreach (self::MOVES as $old => $to) {
            [$from, $into, $factor] = $direction($old, $to);
            $row = DB::table('system_settings')->where('key', $from)->first();

            if ($row === null) {
                continue;
            }

            $value = json_decode((string) $row->value, true);

            if (is_numeric($value) && ! DB::table('system_settings')->where('key', $into)->exists()) {
                DB::table('system_settings')->insert([
                    'key' => $into,
                    'value' => json_encode(max(1, (int) round($value * $factor))),
                    'updated_by' => $row->updated_by,
                    'created_at' => $row->created_at,
                    'updated_at' => now(),
                ]);
            }

            DB::table('system_settings')->where('key', $from)->delete();
        }

        Cache::forget('system_settings');
    }
};
