<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\GpsLocation;
use App\Models\Trip;
use App\Services\GpsDistance;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class GpsLocationController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'device_id' => 'required|string|max:100',
            'record_id' => 'nullable|required_with:device_sequence|required_if:upload_source,recovered_lte,recovered_lora|string|max:150|regex:/^[A-Za-z0-9_-]+$/',
            'device_sequence' => 'nullable|required_if:upload_source,recovered_lte,recovered_lora|integer|min:1|max:9223372036854775807',
            'captured_at' => 'nullable|required_with:upload_source|date',
            'upload_source' => 'nullable|in:live_lte,recovered_lte,recovered_lora',
            'session_id' => 'nullable|uuid',
            'original_cellular_connectivity' => 'nullable|in:connected,disconnected,unknown',
            'original_delivery' => 'nullable|in:live,deferred,unknown',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'satellites' => 'nullable|integer|min:0|max:255',
        ]);

        $expectedDelivery = match ($validated['upload_source'] ?? null) {
            'live_lte' => 'live',
            'recovered_lte', 'recovered_lora' => 'deferred',
            default => null,
        };
        $delivery = $validated['original_delivery'] ?? null;
        $incompatibleDelivery = $delivery !== null && $delivery !== 'unknown' && $delivery !== $expectedDelivery;

        // Match database coordinate precision before insertion.
        foreach (['latitude', 'longitude'] as $coordinate) {
            $validated[$coordinate] = round(
                (float) $validated[$coordinate],
                7
            );
        }

        foreach (['device_sequence', 'satellites'] as $integer) {
            if (isset($validated[$integer])) {
                $validated[$integer] = (int) $validated[$integer];
            }
        }

        $device = Device::where(
            'device_id',
            $validated['device_id']
        )->first();

        if (!$device) {
            return response()->json([
                'message' => 'Device is not registered.',
            ], 404);
        }

        $recordId = $validated['record_id'] ?? null;

        if (
            $recordId !== null &&
            !str_starts_with($recordId, $validated['device_id'] . '-')
        ) {
            return response()->json([
                'message' => 'Record ID must belong to the submitted device.',
            ], 422);
        }

        // Preserve the original GPS capture timestamp in UTC.
        $captured = isset($validated['captured_at'])
            ? Carbon::parse($validated['captured_at'])->utc()
            : null;

        // Allow historical records but reject invalid future timestamps.
        if (
            $captured &&
            $captured->greaterThan(now()->addMinutes(5))
        ) {
            return response()->json([
                'message' => 'GPS capture time is in the future.',
            ], 422);
        }

        $fresh = $captured === null || (
            $captured->gte(now('UTC')->subMinutes(5))
            && $captured->lte(now('UTC'))
        );

        if (isset($validated['session_id']) && (!isset($validated['device_sequence'], $validated['record_id'])
            || $expectedDelivery !== 'deferred')) {
            return response()->json(['message' => 'Session uploads require deferred GPS with a record ID and sequence.'], 422);
        }
        $recovery = app(\App\Services\GpsRecovery::class);
        $created = false;
        $conflict = false;
        $attributionConflict = false;

        $location = DB::transaction(function () use (
            $device,
            $validated,
            $recordId,
            $captured,
            $fresh,
            $recovery,
            $request,
            $incompatibleDelivery,
            &$created,
            &$conflict,
            &$attributionConflict
        ) {
            $session = isset($validated['session_id']) ? $recovery->lock($validated['session_id'], $device) : null;
            $member = $session ? $recovery->member($session, $validated['device_sequence']) : null;
            $packet = array_intersect_key($validated, array_flip([
                'device_id', 'record_id', 'device_sequence', 'captured_at', 'latitude', 'longitude', 'satellites',
                'upload_source', 'original_cellular_connectivity', 'original_delivery',
            ]));
            $utcNow = now('UTC')->format('Y-m-d H:i:s');
            $source = $validated['upload_source'] ?? null;

            if ($recordId !== null && in_array($source, ['recovered_lte', 'recovered_lora'], true)) {
                // A session opened after a move is not proof of capture-time assignment.
                $gpsVehicleConflict = GpsLocation::where('device_registry_id', $device->id)
                    ->where('vehicle_id', '!=', $device->vehicle_id)
                    ->exists();
                $sessionVehicleConflict = DB::table('gps_sync_sessions')
                    ->where('device_registry_id', $device->id)
                    ->where('vehicle_id', '!=', $device->vehicle_id)
                    ->exists();

                if (($gpsVehicleConflict || $sessionVehicleConflict)
                    && !GpsLocation::where('record_id', $recordId)->exists()) {
                    abort_if($incompatibleDelivery, 422, 'Original delivery does not match upload source.');
                    $attributionConflict = $conflict = true;
                    if ($session) {
                        $recovery->record($session, $member, $recovery->method($request), null,
                            $recordId, false, true, $packet, 'vehicle_attribution');
                    }

                    return null;
                }
            }

            if ($recordId !== null) {

                // Database uniqueness protects both record IDs
                // and device sequences against concurrent uploads.
                $inserted = GpsLocation::query()->insertOrIgnore([
                    'record_id' => $recordId,
                    'device_sequence' => $validated['device_sequence'] ?? null,
                    'device_registry_id' => $device->id,
                    'vehicle_id' => $session ? $session->vehicle_id : $device->vehicle_id,
                    'latitude' => $validated['latitude'],
                    'longitude' => $validated['longitude'],
                    'satellites' => $validated['satellites'] ?? null,
                    'recorded_at' => $captured
                        ? $captured->format('Y-m-d H:i:s')
                        : $utcNow,
                    'received_at' => $utcNow,
                    'upload_source' => $validated['upload_source'] ?? null,
                    'original_cellular_connectivity' => $validated['original_cellular_connectivity'] ?? null,
                    'original_delivery' => $validated['original_delivery'] ?? null,
                    'created_at' => $utcNow,
                    'updated_at' => $utcNow,
                ]);

                $location = GpsLocation::where(
                    'record_id',
                    $recordId
                )->first();

                // An ignored insert without a matching record ID
                // indicates a conflicting unique key.
                if ($location === null) {
                    $conflict = true;
                    if ($session) {
                        $recovery->record($session, $member, $recovery->method($request), null, $recordId, false, true, $packet);
                    }
                    return null;
                }

                $created = $inserted === 1;

                // Verify that a retransmission contains the same GPS data.
                $conflict =
                    (int) $location->device_registry_id !== (int) $device->id
                    || round((float) $location->latitude, 7) !== $validated['latitude']
                    || round((float) $location->longitude, 7) !== $validated['longitude']
                    || $location->device_sequence !== ($validated['device_sequence'] ?? null)
                    || $location->satellites !== ($validated['satellites'] ?? null)
                    || ($location->original_cellular_connectivity !== null
                        && isset($validated['original_cellular_connectivity'])
                        && $location->original_cellular_connectivity !== $validated['original_cellular_connectivity'])
                    || ($location->original_delivery !== null
                        && isset($validated['original_delivery'])
                        && $location->original_delivery !== $validated['original_delivery'])
                    || (
                        $captured &&
                        Carbon::parse(
                            $location->getRawOriginal('recorded_at'),
                            'UTC'
                        )->timestamp !== $captured->timestamp
                    );

            } else {

                // Preserve compatibility with existing GPS firmware.
                $location = GpsLocation::create([
                    'device_registry_id' => $device->id,
                    'vehicle_id' => $device->vehicle_id,
                    'latitude' => $validated['latitude'],
                    'longitude' => $validated['longitude'],
                    'satellites' => $validated['satellites'] ?? null,
                    'recorded_at' => $captured
                        ? $captured->format('Y-m-d H:i:s')
                        : $utcNow,
                    'received_at' => $utcNow,
                    'upload_source' => $validated['upload_source'] ?? null,
                    'original_cellular_connectivity' => $validated['original_cellular_connectivity'] ?? null,
                    'original_delivery' => $validated['original_delivery'] ?? null,
                    'created_at' => $utcNow,
                    'updated_at' => $utcNow,
                ]);

                $created = true;
            }

            abort_if($created && $incompatibleDelivery, 422, 'Original delivery does not match upload source.');

            // Recovered records and duplicate uploads must not
            // incorrectly indicate current tracker connectivity.
            if (
                !$conflict &&
                $created &&
                $fresh &&
                ($source === null || $source === 'live_lte')
            ) {
                $device->update([
                    'last_seen' => now(),
                    'is_online' => true,
                ]);
            }

            if ($session) {
                $recovery->record($session, $member, $recovery->method($request),
                    $location?->id, $recordId, !$conflict && !$created, $conflict, $packet);
            }
            return $location;
        });

        if ($conflict) {
            return response()->json([
                'message' => $attributionConflict
                    ? 'Recovered GPS requires review because the tracker has conflicting vehicle history.'
                    : 'Record ID or device sequence already exists with conflicting GPS data.',
            ], 409);
        }

        if (
            $created &&
            $fresh &&
            in_array($validated['upload_source'] ?? null, [null, 'live_lte'], true)
        ) {
            app(\App\Services\VehicleMovementMonitor::class)->observe($location);
        }

        return response()->json([
            'message' => 'GPS location saved successfully.',
            'acknowledged_record_id' => $recordId,
            'duplicate' => $recordId !== null && !$created,
            'location' => $location,
        ], $recordId !== null && !$created ? 200 : 201);
    }

    public function latest(int $vehicle_id)
    {
        $location = GpsLocation::where('vehicle_id', $vehicle_id)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->first();

        if (!$location) {
            return response()->json([
                'message' => 'No GPS location found.',
            ], 404);
        }

        $trip = Trip::with(['movements', 'driver:id,name'])
            ->where('vehicle_id', $vehicle_id)
            ->whereIn('status', ['approved', 'scheduled', 'active'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('scheduled_departure')
            ->first();

        $context = null;

        if ($trip) {
            $movement = $trip->movements->firstWhere('movement_no', 1);

            $scheduled = $movement?->scheduled_departure
                ?? Carbon::parse($trip->scheduled_departure);

            $activeMovement = $trip->movements->firstWhere('status', 'active');
            $context = [
                'id' => $trip->id,
                'driver_name' => $trip->driver?->name,
                'origin' => $activeMovement?->origin ?? $trip->origin,
                'destination' => $trip->destination,
                'movement_destination' => $activeMovement?->destination ?? $trip->destination,
                'active_movement_no' => $activeMovement?->movement_no,
                'status' => $trip->effective_status,
                'scheduled_departure' => $scheduled->toISOString(),
                'actual_departure_at' => $movement?->actual_departure_at?->toISOString(),
                'late_minutes' => $movement?->late_minutes,
                'departure_overdue' => in_array(
                    $trip->status,
                    ['approved', 'scheduled'],
                    true
                )
                    && !$movement?->actual_departure_at
                    && $scheduled->copy()->addMinutes(5)->lte(now()),
            ];
        }

        $monitor = app(\App\Services\CurrentVehicleMovement::class);
        $episode = $monitor->find($vehicle_id);
        $movementStatus = $trip?->status === 'active' ? 'active' : ($episode?->episode_classification
            ?? ($trip ? 'scheduled' : 'idle'));
        return response()->json(array_merge($location->toArray(), [
            'trip' => $context,
            'movement_status' => $movementStatus,
            'movement' => $episode && $movementStatus !== 'active' ? $monitor->payload($episode) : null,
        ]));
    }

    public function movementRoute(int $vehicle_id, int $episode)
    {
        return response()->json(app(\App\Services\CurrentVehicleMovement::class)->route($vehicle_id, $episode));
    }

    public function syncLogs(Request $request)
    {
        $filters = $request->validate([
            'summary' => 'sometimes|boolean',
            'upload_source' => 'sometimes|in:live_lte,recovered_lte,recovered_lora',
            'vehicle_id' => 'sometimes|integer|min:1',
            'device_registry_id' => 'sometimes|integer|min:1',
        ]);
        $query = GpsLocation::with('device:id,device_id');
        if (isset($filters['vehicle_id'])) {
            $vehicleId = $filters['vehicle_id'];
            $query->where(function ($scope) use ($vehicleId) {
                $scope->whereHas('device', fn ($device) => $device->where('vehicle_id', $vehicleId))
                    ->orWhere(fn ($legacy) => $legacy->whereNull('device_registry_id')->where('vehicle_id', $vehicleId));
            });
        }
        if (isset($filters['device_registry_id'])) {
            $query->where('device_registry_id', $filters['device_registry_id']);
        }
        if (isset($filters['upload_source'])) {
            $query->where('upload_source', $filters['upload_source']);
        }
        if ($request->boolean('summary')) {
            $ranked = DB::table('gps_locations')->select('id')->selectRaw(
                'ROW_NUMBER() OVER (PARTITION BY device_registry_id, CASE WHEN device_registry_id IS NULL THEN vehicle_id END ORDER BY COALESCE(received_at, created_at, recorded_at) DESC, id DESC) AS upload_rank'
            );
            if (isset($filters['upload_source'])) {
                $ranked->where('upload_source', $filters['upload_source']);
            }
            $query->whereIn('id', DB::query()->fromSub($ranked, 'uploads')->select('id')->where('upload_rank', 1));
        }
        $query->orderByRaw('COALESCE(received_at, created_at, recorded_at) DESC')->orderByDesc('id');
        if (!$request->boolean('summary')) {
            return response()->json($query->paginate(50));
        }

        if (isset($filters['upload_source'])) {
            return response()->json(['data' => $query->get(), 'transfers' => []]);
        }

        $transfers = DB::table('gateway_sync_statuses')->get()->map(function ($status) {
            $status->reported_at = Carbon::parse($status->reported_at, 'UTC')->toISOString();
            return $status;
        });

        return response()->json(['data' => $query->get(), 'transfers' => $transfers]);
    }

    public function tripEta(Trip $trip)
    {
        $movement = $trip->movements()->where('status', 'active')->first();
        if ($trip->status !== 'active' || !$movement) {
            return response()->json(['status' => 'not_driving']);
        }
        if ((int) $movement->movement_no !== 1) {
            return response()->json(['status' => 'return_leg']);
        }
        if ($trip->destination_latitude === null || $trip->destination_longitude === null) {
            return response()->json(['status' => 'pin_missing']);
        }
        $gps = $trip->vehicle_id === null ? null : GpsLocation::query()
            ->where('vehicle_id', $trip->vehicle_id)
            ->orderByDesc('recorded_at')->orderByDesc('id')->first();
        if (!$gps) {
            return response()->json(['status' => 'gps_missing']);
        }
        $recordedAt = $gps->recorded_at;
        $gpsBasis = [
            'gps_location_id' => (int) $gps->id,
            'gps_vehicle_id' => (int) $gps->vehicle_id,
            'gps_upload_source' => $gps->upload_source,
            'gps_recorded_at' => $recordedAt->toISOString(),
        ];
        $age = $recordedAt->diffInSeconds(now(), false);
        if ($age < -5 || $age > 60) {
            return response()->json(['status' => 'gps_stale', ...$gpsBasis]);
        }
        if ($gps->upload_source !== 'live_lte') {
            return response()->json(['status' => 'gps_not_live', ...$gpsBasis]);
        }

        $router = config('services.osrm.url');
        if (!$router) {
            return response()->json(['status' => 'routing_unconfigured']);
        }
        $coordinates = "{$gps->longitude},{$gps->latitude};{$trip->destination_longitude},{$trip->destination_latitude}";
        $key = 'trip-eta-route:' . hash('sha256', "$router|$coordinates");
        $route = Cache::remember($key, 60, function () use ($router, $coordinates) {
            try {
                $response = Http::acceptJson()
                    ->connectTimeout(3)->timeout(6)->withoutRedirecting()
                    ->get(rtrim($router, '/') . '/route/v1/driving/' . $coordinates, ['overview' => 'false']);
                $seconds = $response->json('routes.0.duration');
                if ($response->successful() && $response->json('code') === 'Ok'
                    && is_numeric($seconds) && is_finite((float) $seconds) && $seconds >= 0
                ) {
                    $meters = $response->json('routes.0.distance');
                    return [
                        'seconds' => (int) ceil($seconds),
                        'meters' => is_numeric($meters) && is_finite((float) $meters) && $meters >= 0 ? (float) $meters : null,
                    ];
                }
            } catch (ConnectionException) {
                return false;
            }

            return false;
        });
        if ($route === false) {
            return response()->json(['status' => 'routing_unavailable']);
        }

        $speed = $route['meters'] !== null ? $this->recentSpeedMetersPerSecond($gps) : null;
        $duration = $speed === null ? $route['seconds'] : (int) ceil($route['meters'] / $speed);

        if ($recordedAt->diffInSeconds(now(), false) > 60) {
            return response()->json(['status' => 'gps_stale', ...$gpsBasis]);
        }

        return response()->json([
            'status' => 'available',
            'speed_kph' => $speed === null ? null : round($speed * 3.6, 1),
            'arrival_at' => $recordedAt->copy()->addSeconds($duration)->toISOString(),
            ...$gpsBasis,
        ]);
    }


    private function recentSpeedMetersPerSecond(GpsLocation $latest): ?float
    {
        $recordedAt = $latest->recorded_at;
        $previous = GpsLocation::query()
            ->where('vehicle_id', $latest->vehicle_id)
            ->where('device_registry_id', $latest->device_registry_id)
            ->where('upload_source', 'live_lte')
            ->whereBetween('recorded_at', [$recordedAt->copy()->subMinute(), $recordedAt->copy()->subSeconds(15)])
            ->orderBy('recorded_at')->orderBy('id')->first();
        if (!$previous) {
            return null;
        }

        $meters = GpsDistance::meters($previous->latitude, $previous->longitude, $latest->latitude, $latest->longitude);
        $speed = $meters / $previous->recorded_at->diffInSeconds($recordedAt);
        // Stationary readings and implausible GPS jumps use the router estimate.
        return $speed >= 5 / 3.6 && $speed <= 120 / 3.6 ? $speed : null;
    }

    public function driverRecordedRoute(Request $request, Trip $trip)
    {
        $driver = $request->user();
        abort_unless(
            $driver?->role === 'driver'
                && (int) $trip->driver_id === (int) $driver->id
                && $trip->status === 'completed',
            404
        );

        return $this->recordedRoute($trip);
    }

    public function recordedRoute(Trip $trip)
    {
        abort_unless(in_array($trip->status, ['active', 'completed'], true), 404);

        if ($trip->vehicle_id === null) {
            return response()->json(['legs' => [], 'reason' => 'vehicle_missing']);
        }

        $legs = [];
        foreach ($trip->movements as $movement) {
            $departure = $movement->actual_departure_at;
            $arrival = $movement->actual_arrival_at
                ?? ($trip->status === 'active' && $movement->status === 'active' ? now() : null);
            if (!$departure || !$arrival || $arrival->lt($departure)) {
                continue;
            }

            $locations = GpsLocation::query()
                ->where('vehicle_id', $trip->vehicle_id)
                ->whereBetween('recorded_at', [$departure->copy()->utc(), $arrival->copy()->utc()])
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->get();

            $legs[] = app(\App\Services\RecordedGpsRoute::class)->build(
                $locations, (int) $trip->vehicle_id, (int) $movement->movement_no, "trip:{$trip->id}"
            );
        }

        return response()->json([
            'legs' => $legs,
            'reason' => $legs === [] ? 'actual_times_missing' : null,
        ]);
    }

    public function history(int $vehicle_id)
    {
        return response()->json(
            GpsLocation::where('vehicle_id', $vehicle_id)
                ->orderByDesc('recorded_at')
                ->orderByDesc('id')
                ->paginate(100)
        );
    }
}
