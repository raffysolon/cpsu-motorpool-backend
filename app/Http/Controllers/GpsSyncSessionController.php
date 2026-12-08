<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\GpsRecovery;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GpsSyncSessionController extends Controller
{
    public function open(Request $request, GpsRecovery $recovery)
    {
        $data = $request->validate([
            'device_id' => 'required|string|max:100',
            'session_id' => 'required|uuid',
            'sequences' => 'required|array|list|min:1|max:500',
            'sequences.*' => 'required|integer|min:1|max:9223372036854775807|distinct',
        ]);
        $data['session_id'] = strtolower($data['session_id']);
        $device = Device::where('device_id', $data['device_id'])->firstOrFail();
        $sequences = array_map('intval', $data['sequences']);
        sort($sequences, SORT_REGULAR);

        return DB::transaction(function () use ($data, $device, $sequences, $recovery) {
            $created = DB::table('gps_sync_sessions')->insertOrIgnore([
                'id' => $data['session_id'], 'device_registry_id' => $device->id,
                'vehicle_id' => $device->vehicle_id, 'total' => count($sequences),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $session = $recovery->lock($data['session_id'], $device);
            if ($created) {
                foreach (array_chunk($sequences, 100) as $chunk) {
                    DB::table('gps_sync_members')->insert(array_map(fn ($sequence) => [
                        'session_id' => $session->id, 'sequence' => $sequence,
                    ], $chunk));
                }
            } else {
                $existing = DB::table('gps_sync_members')->where('session_id', $session->id)
                    ->orderBy('sequence')->pluck('sequence')->map(fn ($n) => (int) $n)->all();
                abort_unless($existing === $sequences, 409, 'Recovery scope is immutable.');
            }

            return response()->json($this->present($session), $created ? 201 : 200);
        });
    }

    public function event(Request $request, string $id, GpsRecovery $recovery)
    {
        abort_if(strlen($request->getContent()) > 4096, 413, 'Transfer event exceeds 4096 bytes.');
        $data = $request->validate([
            'device_id' => 'required|string|max:100',
            'event_id' => 'required|uuid',
            'type' => ['required', Rule::in([
                'started', 'gateway_detected', 'packet_received', 'uploaded', 'acknowledged',
                'duplicate', 'conflict', 'retry', 'interrupted', 'resumed', 'lte_to_lora',
                'lora_to_lte', 'completed', 'error', 'failed', 'pending_report',
            ])],
            'occurred_at' => ['required', 'date', 'regex:/(Z|[+-]\d{2}:\d{2})$/'],
            'pending_count' => 'nullable|integer|min:0|max:2147483647',
            'sequence' => 'nullable|integer|min:1|max:9223372036854775807',
            'retry_attempt' => 'nullable|integer|min:1|max:65535',
            'rssi' => 'nullable|numeric|between:-200,0',
            'snr' => 'nullable|numeric|between:-30,30',
            'http_status' => 'nullable|integer|between:100,599',
            'error_code' => 'nullable|in:timeout,no_connection,http_error,radio_error,storage_error,conflict,other',
        ]);
        $data['event_id'] = strtolower($data['event_id']);
        $at = Carbon::parse($data['occurred_at'])->utc();
        abort_if($at->gt(now('UTC')->addSeconds(30)), 422, 'Event time is in the future.');
        $device = Device::where('device_id', $data['device_id'])->firstOrFail();

        return DB::transaction(function () use ($id, $data, $at, $device, $request, $recovery) {
            $session = $recovery->lock($id, $device);
            $events = DB::table('gps_sync_events')->where('session_id', $id);
            if ((clone $events)->where('event_uuid', $data['event_id'])->exists()) {
                return response()->json($this->present($session));
            }
            if (isset($data['sequence'])) {
                $recovery->member($session, $data['sequence']);
            }
            $latest = (clone $events)->where('server_verified', false)->max('occurred_at');
            $method = $recovery->method($request);
            $details = collect($data)->except(['device_id', 'event_id', 'type', 'occurred_at'])->all();
            $recovery->log($session, $data['type'], $method, $details, $data['event_id'], $at->toDateTimeString());
            $changes = [];
            $status = $session->status;
            if (array_key_exists('pending_count', $data) && (!$session->reported_at || $at->gt(Carbon::parse($session->reported_at, 'UTC')))) {
                $changes['reported_pending'] = $data['pending_count'];
                $changes['reported_at'] = $at;
            }
            if ((!$latest || $at->gt(Carbon::parse($latest, 'UTC'))) && !in_array($status, ['completed', 'needs_review'], true)) {
                $status = match ($data['type']) {
                    'started', 'resumed' => 'synchronizing',
                    'interrupted' => $session->acknowledged ? 'partially_synchronized' : 'pending',
                    'failed' => 'failed',
                    default => $status,
                };
                if ($status === 'synchronizing') {
                    $changes['started_at'] = $session->started_at ?? now('UTC');
                }
            }
            if (in_array($data['type'], ['error', 'failed'], true)) {
                $changes['failures'] = $session->failures + 1;
            }
            $recovery->update($session, $status, $changes);
            if ($data['type'] === 'interrupted' && (!$latest || $at->gt(Carbon::parse($latest, 'UTC')))
                && !in_array($session->status, ['completed', 'needs_review'], true)) {
                $recovery->notify($session, 'partially_synchronized', 'was interrupted');
            }
            return response()->json($this->present($recovery->lock($id, $device)), 201);
        });
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => 'sometimes|string|max:100',
            'method' => 'sometimes|in:lte,lora,hybrid',
            'status' => ['sometimes', Rule::in(GpsRecovery::STATUSES)],
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|between:1,100',
        ]);
        $query = $this->sessions();
        if (isset($data['status'])) {
            $query->where('s.status', $data['status']);
        }
        if (isset($data['method'])) {
            $query->where('s.used_lte', $data['method'] !== 'lora')
                ->where('s.used_lora', $data['method'] !== 'lte');
        }
        if (isset($data['search'])) {
            $pattern = '%'.mb_strtolower($data['search']).'%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(v.name) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(v.plate_no) LIKE ?', [$pattern])
                ->orWhereExists(fn ($association) => $this->historicalMatches($association, true)
                    ->join('users as u', 'u.id', '=', 't.driver_id')
                    ->whereRaw('LOWER(u.name) LIKE ?', [$pattern])));
        }

        $page = $query->orderByDesc('s.created_at')->orderByDesc('s.id')
            ->paginate($data['per_page'] ?? 25);
        $associations = $this->associations($page->getCollection()->pluck('id')->all());
        return response()->json($page->through(fn ($s) => $this->present($s, $associations->get($s->id, collect()))));
    }

    public function show(string $id)
    {
        $session = $this->sessions()->where('s.id', $id)->first();
        abort_unless($session, 404);
        $associations = $this->associations([$id])->get($id, collect());
        $memberIds = DB::table('gps_sync_members')->where('session_id', $id)
            ->whereNotNull('gps_location_id')->pluck('gps_location_id')->map(fn ($value) => (int) $value);
        $members = array_fill_keys($memberIds->all(), true);
        $interruptions = [];
        foreach (\App\Models\Trip::whereIn('id', $associations->pluck('trip_id')->unique())->get() as $trip) {
            $route = app(GpsLocationController::class)->recordedRoute($trip)->getData(true);
            foreach ($route['legs'] as $leg) {
                $references = [];
                foreach ($leg['points'] as $point) {
                    if (isset($members[$point['id']]) && $point['interruption_id'] !== null) {
                        $references[$point['interruption_id']] = true;
                    }
                }
                foreach ($leg['interruptions'] as $interruption) {
                    if (isset($references[$interruption['id']])) {
                        $interruptions[] = $interruption;
                    }
                }
            }
        }

        return response()->json([
            ...$this->present($session, $associations),
            'interruptions' => $interruptions,
        ]);
    }

    public function records(Request $request, string $id)
    {
        abort_unless(DB::table('gps_sync_sessions')->where('id', $id)->exists(), 404);
        $page = DB::table('gps_sync_members as m')
            ->join('gps_sync_sessions as s', 's.id', '=', 'm.session_id')
            ->join('device_registry as d', 'd.id', '=', 's.device_registry_id')
            ->leftJoin('gps_locations as g', 'g.id', '=', 'm.gps_location_id')
            ->where('m.session_id', $id)->orderBy('m.sequence')
            ->select('g.*', 'm.sequence as scope_sequence', 'm.gps_location_id', 'd.device_id')
            ->paginate($this->pageSize($request));
        $matches = $this->historicalMatches(DB::query())->where('m.session_id', $id)
            ->whereIn('m.sequence', $page->getCollection()->pluck('scope_sequence')->all())
            ->select('m.sequence', 't.id as trip_id', 'tm.movement_no', 't.driver_id')->get()->groupBy('sequence');

        $unknown = [];
        $unmatched = $page->getCollection()->filter(fn ($row) => $row->gps_location_id
            && $row->vehicle_id && !$matches->has($row->scope_sequence));
        $vehicles = \App\Models\Vehicle::whereIn('id', $unmatched->pluck('vehicle_id')->unique())->get()->keyBy('id');
        foreach ($unmatched->groupBy(fn ($row) => $row->vehicle_id.'|'.Carbon::parse($row->recorded_at, 'UTC')
            ->timezone('Asia/Manila')->toDateString()) as $key => $group) {
            [$vehicleId, $date] = explode('|', $key);
            if (!$vehicles->has($vehicleId)) {
                continue;
            }
            $wanted = array_fill_keys($group->pluck('gps_location_id')->all(), true);
            foreach (app(\App\Services\UnknownTravels::class)->forDay(
                $vehicles->get($vehicleId), $date, app(\App\Services\RecordedGpsRoute::class)
            ) as $travel) {
                foreach ($travel['route']['points'] as $point) {
                    if (isset($wanted[$point['id']])) {
                        $unknown[$point['id']] = [
                            'id' => $travel['id'], 'classification' => $travel['classification'],
                            'pre_trip_id' => $travel['pre_trip_id'], 'driver_name' => 'Unassigned',
                        ];
                    }
                }
            }
        }

        return response()->json($page->through(function ($row) use ($matches, $unknown) {
            $row->unknown_travel = $unknown[$row->gps_location_id] ?? null;
            $row->acknowledged = $row->gps_location_id !== null;
            $row->captured_at = $this->iso($row->recorded_at);
            $row->received_at = $this->iso($row->received_at);
            $row->recorded_at = $row->captured_at;
            $row->created_at = $this->iso($row->created_at);
            $row->updated_at = $this->iso($row->updated_at);
            $row->associations = $matches->get($row->scope_sequence, collect());
            return $row;
        }));
    }

    public function events(Request $request, string $id)
    {
        abort_unless(DB::table('gps_sync_sessions')->where('id', $id)->exists(), 404);
        $page = DB::table('gps_sync_events')->where('session_id', $id)
            ->orderByDesc('id')->paginate($this->pageSize($request));
        $reviews = DB::table('gps_sync_conflict_reviews')->whereIn('event_id', $page->getCollection()->pluck('id'))
            ->orderBy('id')->get()->groupBy('event_id');
        return response()->json($page->through(function ($event) use ($reviews) {
                $event->reviews = $reviews->get($event->id, collect())->map(function ($review) {
                    $review->reviewed_at = $this->iso($review->reviewed_at);
                    return $review;
                });
                $event->server_verified = in_array($event->server_verified, [true, 1, '1'], true);
                $event->details = json_decode($event->details, true);
                $event->occurred_at = $this->iso($event->occurred_at);
                $event->received_at = $this->iso($event->received_at);
                return $event;
            }));
    }

    public function reviewConflict(Request $request, string $id, int $event)
    {
        $data = $request->validate([
            'review_id' => 'required|uuid',
            'decision' => 'required|in:keep_pending,retry_original,escalate',
            'notes' => 'nullable|string|max:500',
        ]);
        $uuid = strtolower($data['review_id']);

        return DB::transaction(function () use ($request, $id, $event, $data, $uuid) {
            $conflict = DB::table('gps_sync_events')->where('session_id', $id)
                ->where('id', $event)->where('type', 'conflict')->where('server_verified', true)
                ->lockForUpdate()->first();
            abort_unless($conflict, 404);
            $key = ['event_id' => $event, 'review_id' => $uuid];
            $review = DB::table('gps_sync_conflict_reviews')->where($key)->first();
            if ($review) {
                abort_unless($review->decision === $data['decision'] && $review->notes === ($data['notes'] ?? null)
                    && (int) $review->reviewer_id === (int) $request->user()->id, 409, 'Review ID already used.');
                $review->reviewed_at = $this->iso($review->reviewed_at);
                return response()->json($review);
            }
            $reviewId = DB::table('gps_sync_conflict_reviews')->insertGetId([
                ...$key, 'reviewer_id' => $request->user()->id, 'decision' => $data['decision'],
                'notes' => $data['notes'] ?? null, 'reviewed_at' => now('UTC'),
            ]);

            $review = DB::table('gps_sync_conflict_reviews')->find($reviewId);
            $review->reviewed_at = $this->iso($review->reviewed_at);
            return response()->json($review, 201);
        });
    }

    public function driverTracking(Request $request, \App\Models\Trip $trip)
    {
        $user = $request->user();
        abort_unless($user->role === 'driver' && (int) $trip->driver_id === (int) $user->id, 403);
        abort_unless($trip->vehicle_id && in_array($trip->status, ['approved', 'scheduled', 'active', 'completed'], true), 404);

        $devices = Device::where('vehicle_id', $trip->vehicle_id)->get();
        $gps = \App\Models\GpsLocation::where('vehicle_id', $trip->vehicle_id)
            ->orderByDesc('recorded_at')->orderByDesc('id')->first();
        $gateway = DB::table('gateway_sync_statuses')->whereIn('device_registry_id', $devices->modelKeys())
            ->get()->keyBy('device_registry_id');
        $latest = DB::table('gps_sync_sessions')->select('id')->selectRaw(
            'ROW_NUMBER() OVER (PARTITION BY device_registry_id ORDER BY created_at DESC, id DESC) AS session_rank'
        )->where('vehicle_id', $trip->vehicle_id)->whereIn('device_registry_id', $devices->modelKeys());
        $sessions = DB::table('gps_sync_sessions')->whereIn('id', DB::query()->fromSub($latest, 'ranked')
            ->select('id')->where('session_rank', 1))->get()->keyBy('device_registry_id');

        return response()->json([
            'vehicle_id' => $trip->vehicle_id,
            'latest_gps_at' => $gps?->recorded_at?->toISOString(),
            'gps_recent' => $gps !== null && $gps->recorded_at->betweenIncluded(now()->subMinute(), now()->addSeconds(5)),
            'trackers' => $devices->map(function ($device) use ($sessions, $gateway) {
                $report = $gateway->get($device->id);
                $session = $sessions->get($device->id);
                return [
                    'device_id' => $device->device_id,
                    'availability_status' => $device->availability_status,
                    'last_heartbeat_at' => $device->last_heartbeat_at,
                    'last_heartbeat_received_at' => $device->last_heartbeat_received_at,
                    'gateway_report' => $report ? [
                        'state' => $report->state,
                        'pending_count' => $report->pending_count,
                        'reported_at' => $this->iso($report->reported_at),
                        'stale' => Carbon::parse($report->reported_at, 'UTC')->lt(now('UTC')->subMinutes(2)),
                    ] : null,
                    'sync' => $session ? collect($this->present($session))->only([
                        'status', 'method', 'total', 'acknowledged', 'pending', 'reported_pending',
                        'reported_pending_stale', 'reported_at', 'progress_percent', 'completed_at',
                    ]) : null,
                ];
            }),
        ]);
    }

    private function pageSize(Request $request): int
    {
        return $request->validate(['per_page' => 'sometimes|integer|between:1,100'])['per_page'] ?? 25;
    }

    private function sessions()
    {
        return DB::table('gps_sync_sessions as s')
            ->join('device_registry as d', 'd.id', '=', 's.device_registry_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 's.vehicle_id')
            ->select('s.*', 'd.device_id', 'v.name as vehicle_name', 'v.plate_no');
    }

    private function historicalMatches($query, bool $correlated = false)
    {
        return $query->from('gps_sync_members as m')
            ->join('gps_locations as g', 'g.id', '=', 'm.gps_location_id')
            ->join('trips as t', 't.vehicle_id', '=', 'g.vehicle_id')
            ->join('trip_movements as tm', 'tm.trip_id', '=', 't.id')
            ->whereIn('t.status', ['active', 'completed'])
            ->whereRaw("g.recorded_at >= ". $this->utcMovement('actual_departure_at'))
            ->where(fn ($q) => $q->whereRaw("g.recorded_at <= ". $this->utcMovement('actual_arrival_at'))
                ->orWhere(fn ($active) => $active->whereNull('tm.actual_arrival_at')->where('tm.status', 'active')
                    ->where('t.status', 'active')))
            ->when($correlated, fn ($q) => $q->whereColumn('m.session_id', 's.id'));
    }

    // Existing trip movement timestamps are stored in application time.
    private function utcMovement(string $column): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? "(tm.$column AT TIME ZONE 'Asia/Manila' AT TIME ZONE 'UTC')"
            : "datetime(tm.$column, '-8 hours')";
    }

    private function associations(array $ids)
    {
        return $this->historicalMatches(DB::query())->whereIn('m.session_id', $ids)
            ->leftJoin('users as u', 'u.id', '=', 't.driver_id')
            ->select('m.session_id', 't.id as trip_id', 'tm.movement_no', 't.driver_id', 'u.name as driver_name')
            ->distinct()->get()->groupBy('session_id');
    }

    private function present(object $s, iterable $associations = []): array
    {
        return [
            ...(array) $s,
            'method' => $s->used_lte ? ($s->used_lora ? 'hybrid' : 'lte') : ($s->used_lora ? 'lora' : null),
            'pending' => $s->total - $s->acknowledged,
            'progress_percent' => round(100 * $s->acknowledged / $s->total, 2),
            'reported_pending_stale' => $s->reported_at === null || Carbon::parse($s->reported_at, 'UTC')->lt(now('UTC')->subMinutes(2)),
            'associations' => $associations,
            'reported_at' => $this->iso($s->reported_at),
            'started_at' => $this->iso($s->started_at),
            'completed_at' => $this->iso($s->completed_at),
            'created_at' => $this->iso($s->created_at),
            'updated_at' => $this->iso($s->updated_at),
        ];
    }

    private function iso(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date, 'UTC')->toISOString();
    }
}
