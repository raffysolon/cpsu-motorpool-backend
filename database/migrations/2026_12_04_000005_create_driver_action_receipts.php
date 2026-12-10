<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driver_action_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('driver_id');
            $table->uuid('action_id');
            $table->unsignedBigInteger('trip_id');
            $table->unsignedBigInteger('vehicle_id');
            $table->unsignedTinyInteger('sequence');
            $table->timestamp('occurred_at', 6);
            $table->timestamp('received_at', 6);
            $table->string('fingerprint', 64);
            $table->unique(['driver_id', 'action_id']);
            $table->unique(['trip_id', 'sequence']);
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            Schema::getConnection()->statement('ALTER TABLE driver_action_receipts ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_action_receipts');
    }
};
