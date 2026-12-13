<?php

namespace App\Services;

use App\Enums\TrackerCallerType;
use App\Models\Device;
use App\Models\Notification;
use App\Models\User;
use App\Models\Trip;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GpsRecovery
{
    public const STATUSES = ['pending', 'synchronizing', 'partially_synchronized', 'completed', 'failed', 'needs_review'];

    public function method(Request $request): string
    {
        return $request->attributes->get('authenticated_caller_type') === TrackerCallerType::TrustedGateway
            ? 'lora' : 'lte';
    }

    public function lock(string $id, Device $device): object
    {
        $session = DB::table('gps_sync_sessions')->where('id', $id)->lockForUpdate()->first();
        abort_unless($session && (int) $session->device_registry_id === (int) $device->id, 404);
        return $session;
    }

    public function member(object $session, int $sequence): object
    {
        $member = DB::table('gps_sync_members')->where('session_id', $session->id)
            ->where('sequence', $sequence)->first();
        abort_unless($member, 422, 'GPS sequence is outside the recovery scope.');
        return $member;
    }

    public function log(object $session, string $type, string $method, array $details, ?string $uuid = null, ?string $at = null): void
    {
        DB::table('gps_sync_events')->insert([
            'session_id' => $session->id, 'event_uuid' => $uuid,
            'type' => $type, 'method' => $method, 'server_verified' => $uuid === null,
            'occurred_at' => $at ?? now('UTC'), 'received_at' => now('UTC'),
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
        ]);
    }

    public function record(object $session, object $member, string $method, ?int $gpsId, string $recordId, bool $duplicate, bool $conflict, array $packet = [], ?string $conflictReason = null): void
    {
        $this->log($session, $conflict ? 'conflict' : ($duplicate ? 'duplicate' : 'acknowledged'),
            $method, [
                'record_id' => $recordId, 'sequence' => $member->sequence,
                'http_status' => $conflict ? 409 : ($duplicate ? 200 : 201),
                ...($conflictReason === null ? [] : ['conflict_reason' => $conflictReason]),
                'packet_representation' => $packet ? 'canonical_from_validated_gps' : null,
                'gps_packet' => $packet ?: null,
            ]);
        $count = (int) $session->acknowledged;
        if (!$conflict && $member->gps_location_id === null) {
            DB::table('gps_sync_members')->where('session_id', $session->id)
                ->where('sequence', $member->sequence)->update(['gps_location_id' => $gpsId]);
            $count++;
        }

        if (!$conflict && $member->gps_location_id === null && $session->status !== 'completed') {
            $this->notify($session, 'synchronizing', 'started');
            if (DB::table('gps_sync_events')->where('session_id', $session->id)->where('type', 'interrupted')->exists()) {
                $this->notify($session, 'partially_synchronized', 'was interrupted');
            }
            if ((int) $session->conflicts > 0) {
                $this->notify($session, 'needs_review', 'needs review');
            }
        }

        $status = match (true) {
            $session->status === 'completed' => 'completed',
            $conflict => 'needs_review',
            $count === (int) $session->total => 'completed',
            $session->status === 'needs_review' => 'needs_review',
            default => 'synchronizing',
        };
        $this->update($session, $status, [
            'used_'.$method => true,
            'acknowledged' => $count,
            'duplicates' => (int) $session->duplicates + (int) $duplicate,
            'conflicts' => (int) $session->conflicts + (int) $conflict,
            'started_at' => $session->started_at ?? now('UTC'),
            'completed_at' => $session->completed_at ?? ($status === 'completed' ? now('UTC') : null),
        ]);
    }

    public function update(object $session, string $status, array $changes): void
    {
        DB::table('gps_sync_sessions')->where('id', $session->id)->update([
            ...$changes, 'status' => $status, 'updated_at' => now('UTC'),
        ]);

        $messages = [
            'synchronizing' => 'started',
            'partially_synchronized' => 'was interrupted',
            'completed' => 'completed',
            'needs_review' => 'needs review',
        ];
        if ($status !== $session->status && isset($messages[$status])) {
            $this->notify($session, $status, $messages[$status]);
        }
    }

    public function notify(object $session, string $event, string $message): void
    {
        $recipients = User::where('role', 'admin')->pluck('id')->mapWithKeys(fn ($id) => [$id => null])->all();
        $positions = DB::table('gps_sync_members as m')
            ->join('gps_locations as g', 'g.id', '=', 'm.gps_location_id')
            ->where('m.session_id', $session->id)->get(['g.vehicle_id', 'g.recorded_at']);
        $trips = $positions->isEmpty() ? collect() : Trip::with('movements')
            ->whereIn('vehicle_id', $positions->pluck('vehicle_id')->filter()->unique())
            ->whereIn('status', ['active', 'completed'])
            ->whereHas('movements', fn ($q) => $q->where('actual_departure_at', '<=',
                Carbon::parse($positions->max('recorded_at'), 'UTC')->timezone(config('app.timezone')))
                ->where(fn ($q) => $q->whereNull('actual_arrival_at')->orWhere('actual_arrival_at', '>=',
                    Carbon::parse($positions->min('recorded_at'), 'UTC')->timezone(config('app.timezone')))))
            ->get();
        foreach ($trips as $trip) {
            if (!$trip->driver_id || array_key_exists($trip->driver_id, $recipients)) {
                continue;
            }
            $matched = $trip->movements->contains(fn ($leg) => $leg->actual_departure_at
                && ($leg->actual_arrival_at || ($trip->status === 'active' && $leg->status === 'active'))
                && $positions->contains(fn ($point) => (int) $point->vehicle_id === (int) $trip->vehicle_id
                    && Carbon::parse($point->recorded_at, 'UTC')->betweenIncluded(
                        $leg->actual_departure_at, $leg->actual_arrival_at ?? now()
                    )));
            if ($matched) {
                $recipients[$trip->driver_id] = $trip->id;
            }
        }
        foreach ($recipients as $userId => $tripId) {
            Notification::firstOrCreate(
                ['event_key' => "gps-sync:{$session->id}:{$event}:{$userId}"],
                ['user_id' => $userId, 'trip_id' => $tripId, 'message' => "GPS synchronization {$message}.",
                    'priority' => 'normal', 'is_read' => false],
            );
        }
    }
}
