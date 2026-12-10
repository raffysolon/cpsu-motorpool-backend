<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gps_sync_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('device_registry_id')->constrained('device_registry')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 24)->default('pending');
            $table->boolean('used_lte')->default(false);
            $table->boolean('used_lora')->default(false);
            $table->unsignedInteger('total');
            $table->unsignedInteger('acknowledged')->default(0);
            $table->unsignedInteger('duplicates')->default(0);
            $table->unsignedInteger('failures')->default(0);
            $table->unsignedInteger('conflicts')->default(0);
            $table->unsignedInteger('reported_pending')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('gps_sync_members', function (Blueprint $table) {
            $table->foreignUuid('session_id')->constrained('gps_sync_sessions')->cascadeOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->foreignId('gps_location_id')->nullable()->constrained()->nullOnDelete();
            $table->primary(['session_id', 'sequence']);
        });

        Schema::create('gps_sync_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('session_id')->constrained('gps_sync_sessions')->cascadeOnDelete();
            $table->uuid('event_uuid')->nullable();
            $table->string('type', 32);
            $table->string('method', 4);
            $table->boolean('server_verified');
            $table->timestamp('occurred_at');
            $table->timestamp('received_at')->index();
            $table->json('details');
            $table->unique(['session_id', 'event_uuid']);
            $table->index(['session_id', 'id']);
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Schema::getConnection()->statement('ALTER TABLE gps_sync_sessions ENABLE ROW LEVEL SECURITY');
            Schema::getConnection()->statement('ALTER TABLE gps_sync_members ENABLE ROW LEVEL SECURITY');
            Schema::getConnection()->statement('ALTER TABLE gps_sync_events ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_sync_events');
        Schema::dropIfExists('gps_sync_members');
        Schema::dropIfExists('gps_sync_sessions');
    }
};
