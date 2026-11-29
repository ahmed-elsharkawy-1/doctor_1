<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8, the contract: every booking, hold, waiting-list entry and week of
 * hours is at a branch. Each phase added its column nullable, filled it, and
 * had new rows default to the clinic's first branch; now it is required.
 *
 * Deleting a branch now cascades, as deleting a clinic does; that a branch
 * with bookings or a waiting list is deactivated rather than deleted is kept
 * by the Branch model. (RESTRICT here would block deleting a clinic on MySQL,
 * which cascades to branches before their waiting lists.) Holidays keep a
 * nullable branch: null there means every branch.
 *
 * Rows a since-deleted branch left without one move to the first branch.
 * Every table is filled and checked before any of them is altered, and a
 * re-run after a failure picks up where it stopped. The keys go back on with
 * the foreign-key checks off, so MySQL need not copy the tables: the ids were
 * already checked by the keys being replaced. Still, run it at a quiet hour.
 */
return new class extends Migration
{
    /** table => what deleting a branch does to its rows, now and before */
    private array $tables = [
        'bookings' => ['cascade', 'null'],
        'waiting_list_entries' => ['cascade', 'null'],
        'slot_holds' => ['cascade', 'null'],
        'clinic_schedules' => ['cascade', 'cascade'],
    ];

    public function up(): void
    {
        // Anything still without one is the first branch's, as each phase's
        // own backfill made it; and nothing is altered while any row would
        // stop the change half way.
        foreach (array_keys($this->tables) as $name) {
            $this->backfill($name);
        }

        foreach (array_keys($this->tables) as $name) {
            $left = DB::table($name)->whereNull('branch_id')->distinct()->pluck('clinic_id');

            if ($left->isNotEmpty()) {
                throw new RuntimeException("{$name} has rows without a branch at clinics without one: ".$left->join(', ').'. Give each clinic a branch, then run this again.');
            }
        }

        foreach ($this->tables as $name => [$onDelete]) {
            $this->replaceKey($name, nullable: false, onDelete: $onDelete);
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name => [, $onDelete]) {
            $this->replaceKey($name, nullable: true, onDelete: $onDelete);
        }
    }

    private function replaceKey(string $name, bool $nullable, string $onDelete): void
    {
        // Gone already when an earlier run stopped after dropping it.
        if ($this->hasBranchKey($name)) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropForeign(['branch_id']);
            });
        }

        Schema::withoutForeignKeyConstraints(function () use ($name, $nullable, $onDelete): void {
            Schema::table($name, function (Blueprint $table) use ($nullable, $onDelete): void {
                $table->unsignedBigInteger('branch_id')->nullable($nullable)->change();
                $this->foreign($table, $onDelete);
            });
        });
    }

    private function hasBranchKey(string $name): bool
    {
        return collect(Schema::getForeignKeys($name))
            ->contains(fn (array $key) => $key['columns'] === ['branch_id']);
    }

    private function foreign(Blueprint $table, string $onDelete): void
    {
        $key = $table->foreign('branch_id')->references('id')->on('branches');

        match ($onDelete) {
            'cascade' => $key->cascadeOnDelete(),
            'null' => $key->nullOnDelete(),
        };
    }

    private function backfill(string $table): void
    {
        $firstBranch = DB::table('branches')
            ->select('clinic_id', DB::raw('MIN(id) as branch_id'))
            ->groupBy('clinic_id');

        DB::table($table)
            ->whereNull("{$table}.branch_id")
            ->joinSub($firstBranch, 'first_branch', 'first_branch.clinic_id', '=', "{$table}.clinic_id")
            ->select(["{$table}.id", 'first_branch.branch_id'])
            ->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows->groupBy('branch_id') as $branchId => $group) {
                    DB::table($table)->whereIn('id', $group->pluck('id'))->update(['branch_id' => $branchId]);
                }
            }, "{$table}.id", 'id');
    }
};
