<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sides of a position (e.g. a row of shelves with a left, centre and right side):
 * when a position has sides, the operator also chooses the side ("Lato") and it is stored on the record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->string('sides', 30)->nullable()->after('code');
        });
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->string('side', 10)->nullable()->after('position_id');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropColumn('side');
        });
        Schema::table('positions', function (Blueprint $table) {
            $table->dropColumn('sides');
        });
    }
};
