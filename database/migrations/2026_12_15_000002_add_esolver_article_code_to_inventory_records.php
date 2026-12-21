<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            // Esolver article code matching an OMNI (Access) lot, from T_linkfattlotti.[CodArtEsolver]
            $table->string('esolver_article_code', 255)->nullable()->after('article_code');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropColumn('esolver_article_code');
        });
    }
};
