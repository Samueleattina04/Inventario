<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            // Esolver lot matching an OMNI (Access) lot, from T_linkfattlotti.[Codice lotto fornitore]
            $table->string('esolver_lot', 255)->nullable()->after('lot');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropColumn('esolver_lot');
        });
    }
};
