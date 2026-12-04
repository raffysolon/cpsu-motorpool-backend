<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Notification;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Str;

class TrackerHeartbeatTransitions
{
    // The caller holds the device row lock.
    public function observe(Device $device): void
    {
        $status = $device->availability_status;
        if ($status === 'unreachable' && $device->last_heartbeat_at && !$device->heartbeat_outage_id) {
            $device->heartbeat_outage_id = (string) Str::uuid();
            $device->save();
            $this->notify($device, 'unreachable');
        } elseif ($status === 'online' && $device->heartbeat_outage_id) {
            $this->notify($device, 'online');
            $device->heartbeat_outage_id = null;
            $device->save();
        }
    }

    private function notify(Device $device, string $status): void
    {
        $recipients = User::where('role', 'admin')->pluck('id')->mapWithKeys(fn ($id) => [$id => null])->all();
        $trips = Trip::where('vehicle_id', $device->vehicle_id)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere(fn ($scheduled) => $scheduled
                ->whereIn('status', ['scheduled', 'approved'])
                ->whereBetween('scheduled_departure', [now(), now()->addMinutes(config('tracking.departure_warning_before_minutes'))])))
            ->orderByDesc('scheduled_departure')->get(['id', 'driver_id']);
        foreach ($trips as $trip) {
            if ($trip->driver_id && !array_key_exists($trip->driver_id, $recipients)) {
                $recipients[$trip->driver_id] = $trip->id;
            }
        }

        foreach ($recipients as $userId => $tripId) {
            Notification::firstOrCreate([
                'event_key' => "heartbeat:{$device->heartbeat_outage_id}:{$status}:{$userId}",
            ], [
                'user_id' => $userId, 'trip_id' => $tripId, 'priority' => 'normal', 'is_read' => false,
                'message' => $status === 'online'
                    ? "Tracker {$device->device_id} is online again. A fresh heartbeat was accepted."
                    : "Tracker {$device->device_id} is unreachable. No recent heartbeat was received.",
            ]);
        }
    }
}
