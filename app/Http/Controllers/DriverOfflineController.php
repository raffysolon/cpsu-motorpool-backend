<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class DriverOfflineController extends Controller
{
    private const ACTIONS = [1 => 'start', 2 => 'end', 3 => 'startReturn', 4 => 'endReturn'];

    public function snapshot(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->role === 'driver', 403);
        $issued = now('UTC');
        $expires = $issued->copy()->addHours(24);
        $trips = Trip::with(['movements', 'vehicle:id,name,plate_no'])->where('driver_id', $user->id)
            ->whereNotNull('vehicle_id')->whereIn('status', ['approved', 'scheduled', 'active'])->get();

        return response()->json([
            'driver_id' => $user->id,
            'driver_name' => $user->name,
            'issued_at' => $issued->toISOString(),
            'expires_at' => $expires->toISOString(),
            'trips' => $trips->map(fn (Trip $trip) => [
                ...$trip->toArray(),
                'offline_grant' => Crypt::encryptString(json_encode([
                    'driver' => (int) $user->id,
                    'trip' => (int) $trip->id,
                    'vehicle' => (int) $trip->vehicle_id,
                    'schedule' => $this->schedule($trip),
                    'issued' => $issued->timestamp,
                    'expires' => $expires->timestamp,
                ], JSON_THROW_ON_ERROR)),
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    public function submit(Request $request, Trip $trip, TripController $lifecycle): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->role === 'driver', 403);
        $data = $request->validate([
            'action_id' => 'required|uuid',
            'sequence' => 'required|integer|between:1,4',
            'occurred_at' => ['required', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D'],
            'grant' => 'required|string|max:4096',
            'vehicle_id' => 'required|integer|min:1',
            'latitude' => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
        ]);
        $at = Carbon::parse($data['occurred_at'])->utc();
        $id = strtolower($data['action_id']);
        $sequence = (int) $data['sequence'];
        $vehicle = (int) $data['vehicle_id'];
        $hash = hash('sha256', json_encode([
            $trip->id, $vehicle, $sequence, $at->toISOString(),
            isset($data['latitude']) ? (float) $data['latitude'] : null,
            isset($data['longitude']) ? (float) $data['longitude'] : null,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $trip, $lifecycle, $user, $data, $at, $id, $sequence, $vehicle, $hash) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedUser->role === 'driver', 403);
            $receipt = DB::table('driver_action_receipts')->where('driver_id', $user->id)->where('action_id', $id)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->fingerprint, $hash), 409, 'Action ID was used with different data.');
                return response()->json([
                    'acknowledged_action_id' => $id,
                    'duplicate' => true,
                    'received_at' => Carbon::parse($receipt->received_at, 'UTC')->toISOString(),
                    'trip' => (int) $trip->driver_id === (int) $user->id ? $trip->load('movements') : null,
                ]);
            }
            $trip = Trip::lockForUpdate()->findOrFail($trip->id);
            abort_unless((int) $trip->driver_id === (int) $user->id && (int) $trip->vehicle_id === $vehicle, 409, 'Trip assignment changed.');
            Vehicle::whereKey($vehicle)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($trip->status, ['approved', 'scheduled', 'active'], true), 409, 'Trip is no longer eligible.');
            try {
                $grant = json_decode(Crypt::decryptString($data['grant']), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                abort(422, 'Invalid offline authorization.');
            }
            abort_unless(is_array($grant) && ($grant['driver'] ?? null) === (int) $user->id
                && ($grant['trip'] ?? null) === (int) $trip->id && ($grant['vehicle'] ?? null) === $vehicle
                && ($grant['schedule'] ?? null) === $this->schedule($trip)
                && $at->timestamp >= $grant['issued'] && $at->timestamp < $grant['expires']
                && $at->lte(now('UTC')->addSeconds(30))
                && $at->gte(now('UTC')->subDays(7)), 409, 'Offline authorization or action time requires review.');

            $legs = $trip->movements()->get()->keyBy('movement_no');
            $priorTimes = [
                2 => $legs->get(1)?->actual_departure_at,
                3 => $legs->get(1)?->actual_arrival_at,
                4 => $legs->get(2)?->actual_departure_at,
            ];
            abort_if($sequence > 1 && (!$priorTimes[$sequence] || $at->lt($priorTimes[$sequence])), 409, 'Action is out of order.');
            abort_if(DB::table('driver_action_receipts')->where('trip_id', $trip->id)->where('sequence', $sequence)->exists(),
                409, 'This trip action was already recorded.');
            $local = $at->copy()->timezone(config('app.timezone'));
            $boundary = $sequence === 1 ? $local : $priorTimes[$sequence]->copy();
            $conflicting = Trip::whereKeyNot($trip->id)
                ->where(fn ($q) => $q->where('driver_id', $user->id)->orWhere('vehicle_id', $vehicle))
                ->where(fn ($q) => $q->where('status', 'active')
                    ->orWhereHas('movements', fn ($legs) => $legs->whereNotNull('actual_departure_at')
                        ->where('actual_departure_at', '<=', $local)
                        ->where('actual_arrival_at', '>=', $boundary)))
                ->exists();
            abort_if($conflicting, 409, 'Another trip conflicts with this action.');

            $request->attributes->set('validated_offline_action_time', $local);
            $method = self::ACTIONS[$sequence];
            $result = $lifecycle->$method($request, $trip);
            $received = now('UTC');
            DB::table('driver_action_receipts')->insert([
                'driver_id' => $user->id, 'action_id' => $id, 'trip_id' => $trip->id,
                'vehicle_id' => $vehicle, 'sequence' => $sequence, 'fingerprint' => $hash,
                'occurred_at' => $at->format('Y-m-d H:i:s.u'), 'received_at' => $received->format('Y-m-d H:i:s.u'),
            ]);

            return response()->json([
                ...$result->getData(true), 'acknowledged_action_id' => $id, 'duplicate' => false, 'received_at' => $received->toISOString(),
            ], 201);
        });
    }

    private function schedule(Trip $trip): string
    {
        return hash('sha256', json_encode([$trip->scheduled_departure, $trip->return_scheduled_departure], JSON_THROW_ON_ERROR));
    }
}
