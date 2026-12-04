<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracker_movement_states', function (Blueprint $table) {
            $table->unsignedBigInteger('episode_start_fix_id')->nullable();
            $table->unsignedBigInteger('episode_vehicle_id')->nullable();
            $table->unsignedBigInteger('episode_trip_id')->nullable();
            $table->string('episode_classification', 24)->nullable();
            $table->timestamp('episode_started_at')->nullable();
            $table->timestamp('episode_detected_at')->nullable();
            $table->timestamp('episode_last_at')->nullable();
            $table->timestamp('episode_still_since')->nullable();
            $table->decimal('episode_still_latitude', 10, 7)->nullable();
            $table->decimal('episode_still_longitude', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tracker_movement_states', function (Blueprint $table) {
            $table->dropColumn([
                'episode_start_fix_id', 'episode_vehicle_id', 'episode_trip_id', 'episode_classification',
                'episode_started_at', 'episode_detected_at', 'episode_last_at', 'episode_still_since',
                'episode_still_latitude', 'episode_still_longitude',
            ]);
        });
    }
};
