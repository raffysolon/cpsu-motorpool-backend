<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gps_locations', function (Blueprint $table) {
            $table->string('original_cellular_connectivity', 16)->nullable();
            $table->string('original_delivery', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gps_locations', function (Blueprint $table) {
            $table->dropColumn(['original_cellular_connectivity', 'original_delivery']);
        });
    }
};
