<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Progressive number of a record inside its inventory (1, 2, 3...), shown as "#N" instead of
 * the table id, which keeps counting across inventories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->unsignedInteger('number')->nullable()->after('inventory_id');
        });

        // The first inventory keeps its current numbers (= id), so numbers already noted stay valid
        $firstInventoryId = DB::table('inventories')->min('id');
        DB::table('inventory_records')->where('inventory_id', $firstInventoryId)->update(['number' => DB::raw('id')]);

        // Later inventories: numbered from 1, in order of creation
        $later = DB::table('inventory_records')->where('inventory_id', '!=', $firstInventoryId)->distinct()->pluck('inventory_id');
        foreach ($later as $inventoryId) {
            $next = 1;
            DB::table('inventory_records')->where('inventory_id', $inventoryId)->orderBy('id')
                ->select('id')->chunkById(500, function ($rows) use (&$next) {
                    DB::transaction(function () use ($rows, &$next) {
                        foreach ($rows as $row) {
                            DB::table('inventory_records')->where('id', $row->id)->update(['number' => $next++]);
                        }
                    });
                });
        }

        Schema::table('inventory_records', function (Blueprint $table) {
            $table->unique(['inventory_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropUnique(['inventory_id', 'number']);
            $table->dropColumn('number');
        });
    }
};
