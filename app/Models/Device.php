<?php

namespace App\Models;

use App\Services\TrackerAvailability;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Device extends Model
{
    use HasFactory;

    protected $table = 'device_registry';

    protected $fillable = [
        'device_id',
        'vehicle_id',
        'vehicle_plate',
        'last_seen',
        'is_online',
        'registered_at',
    ];

    protected $hidden = [
        'tracker_key_hash',
        'heartbeat_outage_id',
    ];

    protected $appends = [
        'availability_status',
    ];

    protected $casts = [
        'last_seen' => 'datetime',
        'registered_at' => 'datetime',
        'is_online' => 'boolean',
    ];

    public function getLastHeartbeatAtAttribute(?string $value): ?string
    {
        return app(TrackerAvailability::class)->parseUtc($value)?->toISOString();
    }

    public function getLastHeartbeatReceivedAtAttribute(?string $value): ?string
    {
        return app(TrackerAvailability::class)->parseUtc($value)?->toISOString();
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function getAvailabilityStatusAttribute(): string
    {
        $attributes = $this->getAttributes();
        $senderTimestamp = $attributes['last_heartbeat_at'] ?? null;
        $receivedTimestamp = $attributes['last_heartbeat_received_at'] ?? null;

        return app(TrackerAvailability::class)->status(
            is_string($senderTimestamp) ? $senderTimestamp : null,
            is_string($receivedTimestamp) ? $receivedTimestamp : null
        );
    }
}