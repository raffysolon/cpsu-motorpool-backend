<?php

namespace App\Services;

use App\Models\GpsLocation;
use App\Models\Trip;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class UnknownTravels
{
    public function forDay(Vehicle $vehicle, string $day, RecordedGpsRoute $routes): array
    {
        $date = Carbon::createFromFormat('!Y-m-d', $day, 'Asia/Manila');
        $nextDate = $date->copy()->addDay();
        $trips = Trip::with('movements')->where('vehicle_id', $vehicle->id)
            ->whereIn('status', ['active', 'completed'])
            ->whereHas('movements', fn ($query) => $query
                ->where('actual_departure_at', '<', $nextDate)
                ->where(fn ($q) => $q->whereNull('actual_arrival_at')
                    ->orWhere('actual_arrival_at', '>=', $date)))
            ->get();
        $legs = $trips->flatMap(fn ($trip) => $trip->movements)->filter(
            fn ($leg) => $leg->actual_departure_at && ($leg->actual_arrival_at || $leg->status === 'active')
        );

        $approvals = DB::table('trip_activities as a')->join('trips as t', 't.id', '=', 'a.trip_id')
            ->leftJoin('trip_movements as m', fn ($join) => $join->on('m.trip_id', '=', 't.id')->where('m.movement_no', 1))
            ->where('t.vehicle_id', $vehicle->id)->where('t.status', '!=', 'denied')
            ->whereIn('a.action', ['approved', 'admin_created'])
            ->whereBetween('t.scheduled_departure', [$date->copy()->subDay(), $nextDate->copy()->addDay()])
            ->get(['t.id', 'a.occurred_at', 't.scheduled_departure', 'm.actual_departure_at']);

        $approvals->each(function ($approval) {
            $approval->scheduled = Carbon::parse($approval->scheduled_departure, config('app.timezone'));
            $approval->window_end = $approval->scheduled->copy()
                ->addMinutes(config('tracking.pretrip_grace_after_minutes'))->min($approval->scheduled->copy()->endOfDay());
            if ($approval->actual_departure_at) {
                $approval->window_end = $approval->window_end->min(
                    Carbon::parse($approval->actual_departure_at, config('app.timezone'))
                );
            }
        });
        $journeys = [];
        $run = [];
        $classification = null;
        $flush = function () use (&$run, &$journeys, &$classification, $vehicle, $routes) {
            if (count($run) >= 2) {
                $first = $run[0];
                $last = $run[count($run) - 1];
                $net = GpsDistance::meters($first->latitude, $first->longitude, $last->latitude, $last->longitude);
                if ($net >= config('tracking.movement.minimum_displacement_meters')
                    && $first->recorded_at->diffInSeconds($last->recorded_at) >= config('tracking.movement.sustained_seconds')) {
                    [$id, $aliases] = $this->identity($vehicle, $run);
                    $journeys[] = [
                        'id' => $id, 'vehicle_id' => $vehicle->id, 'driver_id' => null,
                        'driver_name' => 'Unassigned',
                        'classification' => $classification !== null ? 'approved_pre_trip' : 'unauthorized_travel',
                        'pre_trip_id' => $classification, 'aliases' => $aliases,
                        'route' => $routes->build($run, (int) $vehicle->id, 0, $id),
                    ];
                }
            }
            $run = [];
        };

        $previous = null;
        $rows = GpsLocation::where('vehicle_id', $vehicle->id)
            ->where('recorded_at', '>=', $date->copy()->utc())
            ->where('recorded_at', '<', $nextDate->copy()->utc())
            ->orderBy('recorded_at')->orderBy('id')->cursor();
        foreach ($rows as $point) {
            $inTrip = $legs->contains(fn ($leg) => $point->recorded_at->betweenIncluded(
                $leg->actual_departure_at, $leg->actual_arrival_at ?? now()
            ));
            if ($inTrip || $point->satellites < config('tracking.movement.minimum_satellites')) {
                $flush();
                $previous = null;
                continue;
            }
            $windows = $approvals->filter(fn ($approval) => $point->recorded_at->gte(
                $approval->scheduled->copy()->subMinutes(config('tracking.departure_warning_before_minutes'))
            ) && $point->recorded_at->lt($approval->window_end));
            $upcoming = $windows->filter(fn ($approval) => $point->recorded_at->lt($approval->scheduled));
            // Do not carry an earlier trip's grace period into a later departure window.
            $candidates = ($upcoming->isNotEmpty() ? $upcoming : $windows)->filter(
                fn ($approval) => $point->recorded_at->gte(Carbon::parse($approval->occurred_at, 'UTC'))
            )->pluck('id')->unique();
            $nextClassification = $candidates->count() === 1 ? (int) $candidates->first() : null;
            if ($previous && $nextClassification !== $classification) {
                $flush();
                $previous = null;
            }
            $classification = $nextClassification;
            $seconds = $previous ? $previous->recorded_at->diffInSeconds($point->recorded_at) : 0;
            if ($previous && $point->device_registry_id === $previous->device_registry_id
                && $seconds > 0 && $seconds <= config('tracking.movement.maximum_sample_gap_seconds')
                && GpsDistance::meters($previous->latitude, $previous->longitude, $point->latitude, $point->longitude)
                    * 3.6 / $seconds >= config('tracking.movement.minimum_speed_kph')) {
                if ($run === []) {
                    $run[] = $previous;
                }
                $run[] = $point;
            } else {
                $flush();
            }
            $previous = $point;
        }
        $flush();

        return $journeys;
    }

    private function identity(Vehicle $vehicle, array $run): array
    {
        return DB::transaction(function () use ($vehicle, $run) {
            Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $anchors = collect();
            foreach (array_chunk(array_map(fn ($point) => $point->id, $run), 500) as $ids) {
                $anchors = $anchors->merge(DB::table('unknown_travel_anchors')->where('vehicle_id', $vehicle->id)
                    ->whereIn('gps_location_id', $ids)->pluck('id'));
            }
            $anchors = $anchors->sort()->values();
            $id = $anchors->first() ?? DB::table('unknown_travel_anchors')->insertGetId([
                'vehicle_id' => $vehicle->id, 'gps_location_id' => $run[0]->id,
            ]);

            return ["unknown:{$vehicle->id}:{$id}", $anchors->skip(1)
                ->map(fn ($alias) => "unknown:{$vehicle->id}:{$alias}")->all()];
        });
    }
}
