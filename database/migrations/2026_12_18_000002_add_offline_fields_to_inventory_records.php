<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records saved on the phone while offline and sent later:
 * client_uuid makes a resend harmless, saved_offline marks where they came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->string('client_uuid', 36)->nullable()->unique()->after('id');
            $table->boolean('saved_offline')->default(false)->after('rettified');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_records', function (Blueprint $table) {
            $table->dropUnique(['client_uuid']);
            $table->dropColumn(['client_uuid', 'saved_offline']);
        });
    }
};
