<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Positions (shelves, rows, pallets…) inside an area: warehouse → area → position.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('area_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['area_id', 'code']);
        });

        Schema::table('inventory_records', function (Blueprint $table) {
            $table->foreignId('position_id')->nullable()->after('area_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('position_id');
        });
        Schema::dropIfExists('positions');
    }
};
