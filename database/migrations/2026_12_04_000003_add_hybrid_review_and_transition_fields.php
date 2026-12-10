<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_registry', function (Blueprint $table) {
            $table->uuid('heartbeat_outage_id')->nullable();
        });

        Schema::create('unknown_travel_anchors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gps_location_id')->unique()->constrained()->cascadeOnDelete();
        });

        Schema::create('gps_sync_conflict_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('gps_sync_events')->restrictOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('review_id');
            $table->string('decision', 24);
            $table->string('notes', 500)->nullable();
            $table->timestamp('reviewed_at');
            $table->unique(['event_id', 'review_id']);
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Schema::getConnection()->statement('ALTER TABLE unknown_travel_anchors ENABLE ROW LEVEL SECURITY');
            Schema::getConnection()->statement('ALTER TABLE gps_sync_conflict_reviews ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_sync_conflict_reviews');
        Schema::dropIfExists('unknown_travel_anchors');
        Schema::table('device_registry', fn (Blueprint $table) => $table->dropColumn('heartbeat_outage_id'));
    }
};
