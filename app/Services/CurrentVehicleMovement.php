<?php

namespace App\Services;

use App\Models\GpsLocation;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CurrentVehicleMovement
{
    public function find(int $vehicleId): ?object
    {
        $episode = DB::table('tracker_movement_states as s')
            ->join('device_registry as d', 'd.id', '=', 's.device_registry_id')
            ->where('d.vehicle_id', $vehicleId)->where('s.episode_vehicle_id', $vehicleId)
            ->whereNotNull('s.episode_start_fix_id')
            ->orderByDesc('s.episode_detected_at')->orderByDesc('s.id')
            ->first(['s.*', 'd.device_id']);
        if (!$episode) {
            return null;
        }

        $detected = Carbon::parse($episode->episode_detected_at, 'UTC');
        $authorizedSince = Trip::where('vehicle_id', $vehicleId)
            ->whereIn('status', ['active', 'completed'])
            ->whereHas('movements', fn ($q) => $q->where('movement_no', 1)
                ->whereBetween('actual_departure_at', [$detected->copy()->timezone(config('app.timezone')), now()]))
            ->exists();
        return $authorizedSince ? null : $episode;
    }

    public function payload(object $episode): array
    {
        $last = Carbon::parse($episode->episode_last_at, 'UTC');
        return [
            'id' => (int) $episode->episode_start_fix_id,
            'classification' => $episode->episode_classification,
            'trip_id' => $episode->episode_trip_id === null ? null : (int) $episode->episode_trip_id,
            'device_id' => $episode->device_id,
            'started_at' => Carbon::parse($episode->episode_started_at, 'UTC')->toISOString(),
            'detected_at' => Carbon::parse($episode->episode_detected_at, 'UTC')->toISOString(),
            'last_evidence_at' => $last->toISOString(),
            'fresh' => $last->betweenIncluded(
                now('UTC')->subSeconds(config('tracking.movement.maximum_gps_age_seconds')),
                now('UTC')->addSeconds(5)
            ),
        ];
    }

    public function route(int $vehicleId, int $episodeId): array
    {
        $episode = $this->find($vehicleId);
        abort_unless($episode && (int) $episode->episode_start_fix_id === $episodeId, 404);
        $points = GpsLocation::where('vehicle_id', $vehicleId)
            ->where('device_registry_id', $episode->device_registry_id)
            ->whereBetween('recorded_at', [$episode->episode_started_at, $episode->episode_last_at])
            ->orderBy('recorded_at')->orderBy('id')->get();

        return [
            'movement' => $this->payload($episode),
            'legs' => [app(RecordedGpsRoute::class)->build($points, $vehicleId, 0, "movement:$episodeId")],
        ];
    }
}
