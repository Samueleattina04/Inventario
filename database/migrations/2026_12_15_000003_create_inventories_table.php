<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inventories (inventory sessions). Every record, Esolver import and activity log belongs to one.
 * Existing data goes into a first inventory, which stays the active one until a new one is started.
 */
return new class extends Migration
{
    private array $tables = ['inventory_records', 'esolver_reference', 'esolver_detail', 'activity_logs'];

    public function up(): void
    {
        Schema::create('inventories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('active')->default(false);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        $firstRecord = DB::table('inventory_records')->min('created_at');
        $startedAt   = $firstRecord ?: now();

        $inventoryId = DB::table('inventories')->insertGetId([
            'name'       => 'Inventario ' . date('Y', strtotime((string) $startedAt)),
            'active'     => true,
            'started_at' => $startedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('inventory_id')->nullable()->after('id')->constrained('inventories');
            });
            DB::table($name)->update(['inventory_id' => $inventoryId]);
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('inventory_id');
            });
        }
        Schema::dropIfExists('inventories');
    }
};
