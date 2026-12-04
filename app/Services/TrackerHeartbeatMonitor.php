<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;

class TrackerHeartbeatMonitor
{
    public function check(): int
    {
        Device::whereNotNull('last_heartbeat_at')->whereNull('heartbeat_outage_id')
            ->where(function ($query) {
                $cutoff = now('UTC')->subSeconds(config('tracking.unreachable_threshold_seconds'));
                $query->where('last_heartbeat_at', '<=', $cutoff)->orWhere('last_heartbeat_received_at', '<=', $cutoff)
                    ->orWhere('last_heartbeat_at', '>', now('UTC'))
                    ->orWhere('last_heartbeat_received_at', '>', now('UTC'));
            })
            ->select('id')->chunkById(100, function ($devices) {
                foreach ($devices as $candidate) {
                    DB::transaction(function () use ($candidate) {
                        $device = Device::whereKey($candidate->id)->lockForUpdate()->first();
                        if ($device && $device->availability_status === 'unreachable') {
                            app(TrackerHeartbeatTransitions::class)->observe($device);
                        }
                    });
                }
            });

        // Conditional update cannot overwrite a heartbeat committed before it.
        return Device::where('is_online', true)
            ->where(function ($query) {
                $query->whereNull('last_seen')->orWhere(
                    'last_seen', '<=', now()->subSeconds(config('tracking.offline_after_seconds'))
                );
            })->update(['is_online' => false]);
    }
}
