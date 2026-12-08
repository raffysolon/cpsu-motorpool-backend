<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Notification;
use App\Models\Trip;
use App\Models\TripActivity;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\CoordinatorAssignment;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use App\Services\TripDepartureMonitor;

class TripController extends Controller
{
    private function conflictingResourceIds(string $resourceKey, ?string $scheduledDeparture = null)
    {
        $selectedDate = $scheduledDeparture ? Carbon::parse($scheduledDeparture) : null;

        $resourceIds = Trip::query()
            ->whereNotIn('status', ['denied', 'completed'])
            ->get()
            ->filter(function ($trip) use ($selectedDate) {
                if ($selectedDate === null) {
                    return in_array($trip->status, ['approved', 'active'], true);
                }

                $tripDate = Carbon::parse($trip->scheduled_departure);
                $sameSchedule = in_array($trip->status, ['approved', 'active'], true)
                    && $tripDate->format('Y-m-d H:i:s') === $selectedDate->format('Y-m-d H:i:s');
                $sameSlot = in_array($trip->status, ['approved', 'active'], true)
                    && $tripDate->isSameDay($selectedDate)
                    && $tripDate->hour === $selectedDate->hour
                    && $tripDate->minute === $selectedDate->minute;

                return $sameSchedule || $sameSlot;
            })
            ->pluck($resourceKey)
            ->filter(fn ($id) => !empty($id))
            ->unique();

        return $resourceIds;
    }

    private function hasResourceConflict(string $resourceKey, int $resourceId, ?string $scheduledDeparture = null, ?int $excludeTripId = null): bool
    {
        $selectedDate = $scheduledDeparture ? Carbon::parse($scheduledDeparture) : null;

        $conflictingTrips = Trip::query()
            ->where($resourceKey, $resourceId)
            ->whereNotIn('status', ['denied', 'completed'])
            ->when($excludeTripId, fn ($query) => $query->whereKeyNot($excludeTripId))
            ->get();

        foreach ($conflictingTrips as $trip) {
            if ($selectedDate === null) {
                if (in_array($trip->status, ['approved', 'active'], true)) {
                    return true;
                }
                continue;
            }

            $tripDate = Carbon::parse($trip->scheduled_departure);
            $sameSchedule = in_array($trip->status, ['approved', 'active'], true)
                && $tripDate->format('Y-m-d H:i:s') === $selectedDate->format('Y-m-d H:i:s');
            $sameSlot = in_array($trip->status, ['approved', 'active'], true)
                && $tripDate->isSameDay($selectedDate)
                && $tripDate->hour === $selectedDate->hour
                && $tripDate->minute === $selectedDate->minute;

            if ($sameSchedule || $sameSlot) {
                return true;
            }
        }

        return false;
    }

    private function bookingEnd(Carbon $start, ?string $returnDeparture, ?string $expectedEnd): Carbon
    {
        if ($expectedEnd) {
            return Carbon::parse($expectedEnd);
        }
        $defaultEnd = $start->copy()->addHours(4);
        return $returnDeparture ? $defaultEnd->max(Carbon::parse($returnDeparture)->addHour()) : $defaultEnd;
    }

    private function validateBookingEnd(string $departure, ?string $returnDeparture, ?string $expectedEnd): void
    {
        $start = Carbon::parse($departure);
        if ($returnDeparture && Carbon::parse($returnDeparture)->lt($start)) {
            abort(422, 'Return departure must be at or after scheduled departure.');
        }
        if ($expectedEnd && Carbon::parse($expectedEnd)->lte(Carbon::parse($returnDeparture ?? $departure))) {
            abort(422, 'Expected trip end must be after the final departure.');
        }
    }

    private function ensureDriverScheduleAvailable(int $driverId, string $departure, ?string $returnDeparture, ?string $expectedEnd, ?int $exceptTrip = null): void
    {
        $start = Carbon::parse($departure);
        $end = $this->bookingEnd($start, $returnDeparture, $expectedEnd);
        $bookings = Trip::query()
            ->where('driver_id', $driverId)
            ->whereIn('status', ['approved', 'scheduled', 'active'])
            ->when($exceptTrip, fn ($query) => $query->whereKeyNot($exceptTrip))
            ->orderBy('scheduled_departure')->get();

        foreach ($bookings as $booking) {
            $reservedStart = Carbon::parse($booking->scheduled_departure);
            $reservedEnd = $this->bookingEnd($reservedStart, $booking->return_scheduled_departure, $booking->scheduled_end_at);
            if ($start->lt($reservedEnd) && $reservedStart->lt($end)) {
                abort(422, "Schedule overlaps trip #{$booking->id} to {$booking->destination}. Please choose a different time.");
            }
        }
    }

    private function createViceVersaMovements(Trip $trip, ?string $returnScheduledDeparture = null): void
    {
        if ($trip->movements()->exists()) {
            return;
        }

        $trip->movements()->createMany([
            [
                'movement_no' => 1,
                'origin' => $trip->origin,
                'destination' => $trip->destination,
                'scheduled_departure' => $trip->scheduled_departure,
                'status' => 'scheduled',
            ],
            [
                'movement_no' => 2,
                'origin' => $trip->destination,
                'destination' => $trip->origin,
                'scheduled_departure' => $returnScheduledDeparture,
                'status' => 'scheduled',
            ],
        ]);
    }

    private function ensureMovements(Trip $trip): void
    {
        $returnSchedule = $trip->return_scheduled_departure
            ? Carbon::parse($trip->return_scheduled_departure)->toDateTimeString()
            : null;

        $this->createViceVersaMovements($trip, $returnSchedule);
    }

    private function validateLocation(Request $request): array
    {
        return $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
    }

    private function authorizeDriverTrip(Request $request, Trip $trip): void
    {
        abort_unless(
            strtolower((string) $request->user()->role) === 'driver'
                && (int) $trip->driver_id === (int) $request->user()->id,
            403,
            'Only the assigned driver can record trip movement events.'
        );
    }
    public function index(Request $request)
    {
        $query = Trip::with(['driver', 'vehicle', 'passengers', 'movements']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $trips = $query->latest()->get();

        $trips->each(fn (Trip $trip) => $this->ensureMovements($trip));
        $trips->load('movements');

        return response()->json($trips);
    }

    public function myTrips(Request $request)
    {
        $status = strtolower((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));
        $today = now()->startOfDay();

        $query = Trip::with(['vehicle', 'passengers', 'movements'])
            ->where('driver_id', $request->user()->id);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('origin', 'like', "%{$search}%")
                    ->orWhere('destination', 'like', "%{$search}%")
                    ->orWhere('purpose', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhereRaw('LOWER(CAST(id AS CHAR)) LIKE ?', ['%' . strtolower($search) . '%']);
            });
        }

        if ($status !== '') {
            if ($status === 'pending') {
                $query->where('status', 'pending');
            } elseif ($status === 'approved') {
                $query->where(function ($q) {
                    $q->where('status', 'approved');
                });
            } elseif ($status === 'scheduled') {
                $query->where('status', 'approved');
            } elseif ($status === 'active') {
                $query->where('status', 'active');
            } elseif ($status === 'denied') {
                $query->where('status', 'denied');
            } elseif ($status === 'completed') {
                $query->where('status', 'completed');
            }
        }

        $trips = $query->latest()->get();

        $trips->each(fn (Trip $trip) => $this->ensureMovements($trip));
        $trips->load('movements');

        return response()->json($trips->map(function ($trip) {
            $trip->effective_status = $trip->effective_status;
            return $trip;
        }));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'vehicle_id' => 'nullable|integer|min:1',
            'origin' => 'required|string',
            'destination' => 'required|string',
            'purpose' => 'required|string',
            'scheduled_departure' => 'required|date',
            'scheduled_end_at' => 'nullable|date',
            'return_scheduled_departure' => 'nullable|date',
            'passengers' => 'nullable|array',
            'passengers.*.name' => 'required|string',
            'passengers.*.designation' => 'nullable|string',
        ]);

        $driver = $request->user();
        abort_unless($driver->role === 'driver', 403);
        $this->validateBookingEnd($validated['scheduled_departure'], $validated['return_scheduled_departure'] ?? null, $validated['scheduled_end_at'] ?? null);

        return DB::transaction(function () use ($driver, $validated) {
            User::whereKey($driver->id)->lockForUpdate()->firstOrFail();
            $assignments = CoordinatorAssignment::where('driver_id', $driver->id)->get(['vehicle_id']);
            abort_if($assignments->isEmpty(), 403, 'Only campus-assigned drivers can request a Trip Ticket.');
            $authorized = $assignments->pluck('vehicle_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();
            abort_if(isset($validated['vehicle_id']) && !$authorized->containsStrict((int) $validated['vehicle_id']),
                403, 'This vehicle is not authorized for your campus assignment.');
            $vehicleId = isset($validated['vehicle_id']) ? (int) $validated['vehicle_id']
                : ($authorized->count() === 1 ? $authorized->first() : null);
            abort_unless($vehicleId, 422, 'Select a vehicle authorized by your campus assignment.');
            $pending = Trip::where('driver_id', $driver->id)->where('status', 'pending')->orderBy('id')->first();
            if ($pending) {
                abort(422, "Trip #{$pending->id} to {$pending->destination} is still pending. Wait for the admin decision before sending another request.");
            }
            $this->ensureDriverScheduleAvailable($driver->id, $validated['scheduled_departure'], $validated['return_scheduled_departure'] ?? null, $validated['scheduled_end_at'] ?? null);

            $destination = trim($validated['destination']);
            $pin = DB::table('saved_destinations')->where('name', $destination)->first();
            if (!$pin) {
                $matches = DB::table('saved_destinations')
                    ->whereRaw('LOWER(name) = LOWER(?)', [$destination])->limit(2)->get();
                $pin = $matches->count() === 1 ? $matches->first() : null;
            }

            $trip = Trip::create([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicleId,
                'origin' => $validated['origin'],
                'destination' => $pin->name ?? $destination,
                'destination_latitude' => $pin->latitude ?? null,
                'destination_longitude' => $pin->longitude ?? null,
                'purpose' => $validated['purpose'],
                'scheduled_departure' => Carbon::parse($validated['scheduled_departure'])->setTimezone(config('app.timezone'))->toDateTimeString(),
                'scheduled_end_at' => isset($validated['scheduled_end_at']) ? Carbon::parse($validated['scheduled_end_at'])->setTimezone(config('app.timezone'))->toDateTimeString() : null,
                'return_scheduled_departure' => isset($validated['return_scheduled_departure']) ? Carbon::parse($validated['return_scheduled_departure'])->setTimezone(config('app.timezone'))->toDateTimeString() : null,
                'status' => 'pending',
                'source' => 'driver',
            ]);

            TripActivity::record($trip, $driver, 'submitted', $trip->created_at);
            $this->ensureMovements($trip);

            if (!empty($validated['passengers'])) {
                foreach ($validated['passengers'] as $passenger) {
                    $trip->passengers()->create([
                        'name' => $passenger['name'],
                        'designation' => $passenger['designation'] ?? null,
                    ]);
                }
            }

            $admins = User::where('role', 'admin')->get();
            $driverName = $driver->name ?: 'Driver';

            foreach ($admins as $admin) {
                Notification::create([
                    'user_id' => $admin->id,
                    'trip_id' => $trip->id,
                    'message' => "New trip request from {$driverName} to {$trip->destination}",
                    'is_read' => false,
                ]);
            }

            return response()->json([
                'message' => 'Trip request submitted',
                'trip' => $trip->load(['vehicle', 'passengers', 'movements']),
            ], 201);
        });
    }

    public function adminStore(Request $request)
    {
        $validated = $request->validate([
            'origin' => 'nullable|string',
            'destination' => 'nullable|string',
            'purpose' => 'nullable|string',
            'scheduled_departure' => ['nullable', 'date'],
            'return_scheduled_departure' => ['nullable', 'date'],
            'driver_id' => ['required', 'integer', 'exists:users,id'],
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'passengers' => 'nullable|array',
            'passengers.*.name' => 'required|string',
            'passengers.*.designation' => 'nullable|string',
        ]);

        $origin = trim((string) ($validated['origin'] ?? '')) ?: 'TBD';
        $destination = trim((string) ($validated['destination'] ?? '')) ?: 'TBD';
        $purpose = trim((string) ($validated['purpose'] ?? '')) ?: 'Not specified';
        $scheduledDeparture = $validated['scheduled_departure'] ?? null;
        $scheduledDepartureForStorage = $scheduledDeparture ?: now()->toDateTimeString();

        return DB::transaction(function () use ($request, $validated, $origin, $destination, $purpose, $scheduledDeparture, $scheduledDepartureForStorage) {
            $driver = User::whereKey($validated['driver_id'])->lockForUpdate()->firstOrFail();
            $vehicle = Vehicle::whereKey($validated['vehicle_id'])->lockForUpdate()->firstOrFail();
            abort_unless($driver->role === 'driver'
                && !CoordinatorAssignment::where('driver_id', $driver->id)->exists(),
                422, 'Select an eligible regular Motorpool driver.');
            abort_unless($vehicle->status === 'active', 422, 'Select an active Motorpool vehicle.');
            abort_if(CoordinatorAssignment::where('vehicle_id', $vehicle->id)->exists(),
                422, 'Campus-assigned vehicles cannot be used for a direct Trip Ticket.');
            if ($scheduledDeparture) {
                $driverConflict = $this->hasResourceConflict('driver_id', (int) $validated['driver_id'], $scheduledDeparture);
                $vehicleConflict = $this->hasResourceConflict('vehicle_id', (int) $validated['vehicle_id'], $scheduledDeparture);

                if ($driverConflict || $vehicleConflict) {
                    return response()->json([
                        'message' => 'This driver or vehicle is already assigned to a conflicting trip during the selected schedule.',
                    ], 422);
                }
            }

            $this->ensureDriverScheduleAvailable((int) $validated['driver_id'], $scheduledDepartureForStorage, $validated['return_scheduled_departure'] ?? null, null);

            $trip = Trip::create([
                'driver_id' => $validated['driver_id'],
                'vehicle_id' => $validated['vehicle_id'],
                'origin' => $origin,
                'destination' => $destination,
                'purpose' => $purpose,
                'scheduled_departure' => $scheduledDepartureForStorage,
                'return_scheduled_departure' => $validated['return_scheduled_departure'] ?? null,
                'status' => 'approved',
                'source' => 'admin',
            ]);

            TripActivity::record($trip, $request->user(), 'admin_created', $trip->created_at);
            $this->createViceVersaMovements($trip, $validated['return_scheduled_departure'] ?? null);

            if (!empty($validated['passengers'])) {
                foreach ($validated['passengers'] as $passenger) {
                    $trip->passengers()->create([
                        'name' => $passenger['name'],
                        'designation' => $passenger['designation'] ?? null,
                    ]);
                }
            }

            $driver = User::find($validated['driver_id']);

            if ($driver) {
                Notification::create([
                    'user_id' => $driver->id,
                    'trip_id' => $trip->id,
                    'message' => "A new trip to {$trip->destination} has been created and assigned to you",
                    'is_read' => false,
                ]);
            }

            return response()->json([
                'message' => 'Trip request submitted',
                'trip' => $trip->load(['driver', 'vehicle', 'passengers', 'movements']),
            ], 201);
        });
    }

    public function availableDrivers(Request $request)
    {
        $scheduledDeparture = $request->query('scheduled_departure');
        $occupiedDriverIds = $scheduledDeparture
            ? $this->conflictingResourceIds('driver_id', $scheduledDeparture)
            : collect();

        $assignedDriverIds = CoordinatorAssignment::pluck('driver_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $drivers = User::where('role', 'driver')
            ->whereNotNull('id')
            ->when($assignedDriverIds !== [], function ($query) use ($assignedDriverIds) {
                $query->whereNotIn('id', $assignedDriverIds);
            })
            ->when($occupiedDriverIds->isNotEmpty(), function ($query) use ($occupiedDriverIds) {
                $query->whereNotIn('id', $occupiedDriverIds);
            })
            ->get()
            ->map(function ($driver) {
                $driver->coordinator_assignment = CoordinatorAssignment::where('driver_id', $driver->id)->first();
                return $driver;
            });

        return response()->json($drivers);
    }

    public function availableVehicles(Request $request)
    {
        $scheduledDeparture = $request->query('scheduled_departure');
        $occupiedVehicleIds = $scheduledDeparture
            ? $this->conflictingResourceIds('vehicle_id', $scheduledDeparture)
            : collect();

        $assignedVehicleIds = CoordinatorAssignment::pluck('vehicle_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $vehicles = Vehicle::query()
            ->where('status', 'active')
            ->when($assignedVehicleIds !== [], function ($query) use ($assignedVehicleIds) {
                $query->whereNotIn('id', $assignedVehicleIds);
            })
            ->when($occupiedVehicleIds->isNotEmpty(), function ($query) use ($occupiedVehicleIds) {
                $query->whereNotIn('id', $occupiedVehicleIds);
            })
            ->get()
            ->map(function ($vehicle) {
                $vehicle->coordinator_assignment = CoordinatorAssignment::where('vehicle_id', $vehicle->id)->first();
                return $vehicle;
            });

        return response()->json($vehicles);
    }

    public function show(Trip $trip)
    {
        $this->ensureMovements($trip);

        return response()->json($trip->load(['driver', 'vehicle', 'passengers', 'movements']));
    }

    public function update(Request $request, Trip $trip)
    {
        $user = $request->user();

        if ($user && strtolower((string) $user->role) === 'driver' && (int) $trip->driver_id !== (int) $user->id) {
            abort(403, 'You are not authorized to update this trip ticket.');
        }

        $validated = $request->validate([
            'departure_date' => ['sometimes', 'date'],
            'departure_time' => ['sometimes', 'date_format:H:i'],
            'departure_place' => ['sometimes', 'string'],
            'origin' => ['sometimes', 'string'],
            'scheduled_departure' => ['sometimes', 'date'],
            'return_scheduled_departure' => ['sometimes', 'nullable', 'date'],
            'scheduled_end_at' => ['sometimes', 'nullable', 'date'],
        ]);

        return DB::transaction(function () use ($trip, $validated) {
            User::whereKey($trip->driver_id)->lockForUpdate()->firstOrFail();
            $trip->refresh();

            if (array_key_exists('departure_place', $validated)) {
                $validated['origin'] = $validated['departure_place'];
                unset($validated['departure_place']);
            }

            if (array_key_exists('departure_date', $validated) || array_key_exists('departure_time', $validated)) {
                $departure = Carbon::parse($trip->scheduled_departure);
                $date = $validated['departure_date'] ?? $departure->format('Y-m-d');
                $time = $validated['departure_time'] ?? $departure->format('H:i');
                $validated['scheduled_departure'] = Carbon::parse("{$date} {$time}");
                unset($validated['departure_date'], $validated['departure_time']);
            }

            $scheduleFields = array_intersect_key($validated, array_flip(['scheduled_departure', 'return_scheduled_departure', 'scheduled_end_at']));
            if ($scheduleFields !== [] && !in_array($trip->status, ['denied', 'completed'], true)) {
                $departure = (string) ($validated['scheduled_departure'] ?? $trip->scheduled_departure);
                $returnDeparture = array_key_exists('return_scheduled_departure', $validated) ? $validated['return_scheduled_departure'] : $trip->return_scheduled_departure;
                $expectedEnd = array_key_exists('scheduled_end_at', $validated) ? $validated['scheduled_end_at'] : $trip->scheduled_end_at;
                $this->validateBookingEnd($departure, $returnDeparture, $expectedEnd);
                $this->ensureDriverScheduleAvailable($trip->driver_id, $departure, $returnDeparture, $expectedEnd, $trip->id);
            }
            $trip->update($validated);
            foreach ([1 => 'scheduled_departure', 2 => 'return_scheduled_departure'] as $leg => $field) {
                if (array_key_exists($field, $scheduleFields)) {
                    $trip->movements()->where('movement_no', $leg)->where('status', 'scheduled')
                        ->update(['scheduled_departure' => $validated[$field]]);
                }
            }

            return response()->json([
                'message' => 'Trip ticket updated',
                'trip' => $trip->fresh()->load(['driver', 'vehicle', 'passengers', 'movements']),
            ]);
        });
    }

    private function notifyTripAction(Trip $trip, string $action, string $adminMessage, string $driverMessage): void
    {
        $adminIds = User::where('role', 'admin')->pluck('id');
        foreach ($adminIds->push($trip->driver_id)->unique() as $userId) {
            Notification::create([
                'user_id' => $userId,
                'trip_id' => $trip->id,
                'message' => (int) $userId === (int) $trip->driver_id ? $driverMessage : $adminMessage,
                'event_key' => "trip-action:{$trip->id}:{$action}:{$userId}",
                'is_read' => false,
            ]);
        }
    }

    public function start(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            $this->authorizeDriverTrip($request, $trip);
            User::whereKey($trip->driver_id)->lockForUpdate()->firstOrFail();
            $trip = Trip::lockForUpdate()->findOrFail($trip->id);
            $location = $this->validateLocation($request);
            $this->ensureMovements($trip);
            $movement = $trip->movements()->where('movement_no', 1)->firstOrFail();
            $now = $request->attributes->get('validated_offline_action_time', now());

            $active = Trip::where('driver_id', $trip->driver_id)->where('status', 'active')->whereKeyNot($trip->id)->first();
            if ($active) {
                abort(422, "Complete active trip #{$active->id} before starting another trip.");
            }

            abort_unless(
                in_array($trip->status, ['approved', 'scheduled'], true)
                    && $movement->status === 'scheduled'
                    && $movement->scheduled_departure
                    && $movement->scheduled_departure->isSameDay($now)
                    && $movement->scheduled_departure->copy()->subMinutes(10)->lte($now),
                422,
                'This trip can start up to 10 minutes before its scheduled departure time.'
            );

            $movement->update([
                'actual_departure_at' => $now,
                'departure_latitude' => $location['latitude'] ?? null,
                'departure_longitude' => $location['longitude'] ?? null,
                'status' => 'active',
            ]);
            $trip->update(['status' => 'active']);

            $startedEarly = $now->lt($movement->scheduled_departure);
            $startedLate = $now->gt($movement->scheduled_departure);
            $startTiming = 'on_time';
            $message = 'Trip started on time.';

            if ($startedEarly) {
                $startTiming = 'early';
                $message = 'Trip started 10 minutes before the scheduled departure time.';
            } elseif ($startedLate) {
                $startTiming = 'late';
                $minutes = $movement->late_minutes;
                $duration = $minutes > 0 ? "{$minutes} minute(s)" : 'less than 1 minute';
                $message = "Trip started {$duration} late.";
            }

            $lateMinutes = $movement->late_minutes;
            TripActivity::record($trip, $request->user(), 'outbound_started', $now, $lateMinutes);
            $lateDuration = $lateMinutes > 0 ? "{$lateMinutes} minute(s)" : 'less than 1 minute';
            $deviceLabel = app(TripDepartureMonitor::class)->deviceLabel($trip);
            $driverName = $request->user()->name ?: 'Driver';
            $adminMessage = match ($startTiming) {
                'early' => "{$driverName} started the trip early, 10 minutes before the scheduled departure.",
                'late' => "{$deviceLabel}: {$driverName} started trip #{$trip->id} {$lateDuration} late.",
                default => "{$driverName} started the trip on time.",
            };

            $this->notifyTripAction($trip, 'outbound-started', $adminMessage,
                "Trip #{$trip->id} to {$trip->destination} started.");

            return response()->json([
                'message' => $message,
                'start_timing' => $startTiming,
                'late_minutes' => $lateMinutes,
                'trip' => $trip->fresh()->load('movements'),
            ]);
        });
    }

    public function end(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            $trip = Trip::lockForUpdate()->findOrFail($trip->id);
            $this->authorizeDriverTrip($request, $trip);
            $location = $this->validateLocation($request);
            $this->ensureMovements($trip);
            $movement = $trip->movements()->where('movement_no', 1)->firstOrFail();

            abort_unless($movement->status === 'active', 422, 'The outbound trip is not active.');

            $movement->update([
                'actual_arrival_at' => $request->attributes->get('validated_offline_action_time', now()),
                'arrival_latitude' => $location['latitude'] ?? null,
                'arrival_longitude' => $location['longitude'] ?? null,
                'status' => 'completed',
            ]);

            TripActivity::record($trip, $request->user(), 'outbound_arrived', $movement->actual_arrival_at);
            $driverName = $request->user()->name ?: 'Driver';
            $this->notifyTripAction($trip, 'outbound-arrived',
                "{$driverName} arrived at {$trip->destination} for trip #{$trip->id}.",
                "Arrival at {$trip->destination} was recorded for trip #{$trip->id}.");

            return response()->json(['message' => 'Outbound trip ended', 'trip' => $trip->fresh()->load('movements')]);
        });
    }

    public function startReturn(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            $trip = Trip::lockForUpdate()->findOrFail($trip->id);
            $this->authorizeDriverTrip($request, $trip);
            $location = $this->validateLocation($request);
            $this->ensureMovements($trip);
            $outbound = $trip->movements()->where('movement_no', 1)->firstOrFail();
            $return = $trip->movements()->where('movement_no', 2)->firstOrFail();

            abort_unless($outbound->status === 'completed' && $return->status === 'scheduled', 422, 'The return trip is not ready to start.');

            $return->update([
                'actual_departure_at' => $request->attributes->get('validated_offline_action_time', now()),
                'departure_latitude' => $location['latitude'] ?? null,
                'departure_longitude' => $location['longitude'] ?? null,
                'status' => 'active',
            ]);

            TripActivity::record($trip, $request->user(), 'return_started', $return->actual_departure_at, $return->late_minutes);
            $driverName = $request->user()->name ?: 'Driver';
            $this->notifyTripAction($trip, 'return-started',
                "{$driverName} started the return leg for trip #{$trip->id}.",
                "Your return trip started for trip #{$trip->id}.");

            return response()->json(['message' => 'Return trip started', 'trip' => $trip->fresh()->load('movements')]);
        });
    }

    public function endReturn(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            $trip = Trip::lockForUpdate()->findOrFail($trip->id);
            $this->authorizeDriverTrip($request, $trip);
            $location = $this->validateLocation($request);
            $this->ensureMovements($trip);
            $return = $trip->movements()->where('movement_no', 2)->firstOrFail();

            abort_unless($return->status === 'active', 422, 'The return trip is not active.');

            $return->update([
                'actual_arrival_at' => $request->attributes->get('validated_offline_action_time', now()),
                'arrival_latitude' => $location['latitude'] ?? null,
                'arrival_longitude' => $location['longitude'] ?? null,
                'status' => 'completed',
            ]);
            $trip->update(['status' => 'completed']);

            TripActivity::record($trip, $request->user(), 'completed', $return->actual_arrival_at);
            $driverName = $request->user()->name ?: 'Driver';
            $this->notifyTripAction($trip, 'completed',
                "{$driverName} completed the return leg for trip #{$trip->id}.",
                "Your trip was completed for trip #{$trip->id}.");

            return response()->json(['message' => 'Return trip ended', 'trip' => $trip->fresh()->load('movements')]);
        });
    }

    public function updateDestinationPin(Request $request, Trip $trip)
    {
        $pin = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $trip->destination_latitude = $pin['latitude'];
        $trip->destination_longitude = $pin['longitude'];
        $trip->save();

        return response()->json([
            'destination_latitude' => $trip->destination_latitude,
            'destination_longitude' => $trip->destination_longitude,
        ]);
    }

    public function approve(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            User::whereKey($trip->driver_id)->lockForUpdate()->firstOrFail();
            $trip->refresh();
            abort_unless($trip->status === 'pending', 422, 'Only pending trips can be approved.');
            $this->ensureDriverScheduleAvailable($trip->driver_id, $trip->scheduled_departure, $trip->return_scheduled_departure, $trip->scheduled_end_at, $trip->id);
            $this->ensureMovements($trip);
            $trip->update(['status' => 'approved']);
            $trip->refresh();
            $trip->effective_status = $trip->effective_status;

            TripActivity::record($trip, $request->user(), 'approved');

            Notification::create([
                'user_id' => $trip->driver_id,
                'trip_id' => $trip->id,
                'message' => "Your trip request to {$trip->destination} has been approved",
                'is_read' => false,
            ]);

            return response()->json(['message' => 'Trip approved', 'trip' => $trip]);
        });
    }

    public function deny(Request $request, Trip $trip)
    {
        return DB::transaction(function () use ($request, $trip) {
            User::whereKey($trip->driver_id)->lockForUpdate()->firstOrFail();
            $trip->refresh();
            abort_unless($trip->status === 'pending', 422, 'Only pending trips can be denied.');
            $trip->update(['status' => 'denied']);

            TripActivity::record($trip, $request->user(), 'denied');

            Notification::create([
                'user_id' => $trip->driver_id,
                'trip_id' => $trip->id,
                'message' => "Your trip request to {$trip->destination} has been denied",
                'is_read' => false,
            ]);

            return response()->json(['message' => 'Trip denied', 'trip' => $trip]);
        });
    }

    public function print(Request $request, Trip $trip)
    {
        $user = $request->user();
        $role = $user ? strtolower((string) $user->role) : '';

        if ($user && $role === 'driver') {
            if ((int) $trip->driver_id !== (int) $user->id) {
                abort(403, 'You are not authorized to print this trip ticket.');
            }

            if (!in_array($trip->status, ['approved', 'scheduled', 'active', 'completed'], true)) {
                abort(403, 'Only approved, scheduled, active, or completed trips can be printed by the driver.');
            }
        }

        if ($user && in_array($role, ['admin', 'coordinator'], true)) {
            // Admin/coordinator can preview any trip ticket for review and approval flow.
        }

        $this->ensureMovements($trip);
        $trip->load(['driver', 'vehicle', 'passengers', 'movements']);
        ini_set('memory_limit', '256M');
        set_time_limit(180);
        $pdf = Pdf::loadView('trip_ticket', ['trip' => $trip])
            ->setPaper([0, 0, 612, 936]) // Long bond: 8.5 x 13 inches.
            ->setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => false]);
        $filename = 'trip_ticket_' . $trip->id . '.pdf';
        $path = storage_path('app/public/pdfs/' . $filename);
        File::ensureDirectoryExists(dirname($path));
        $pdf->save($path);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'PDF generated successfully',
                'filename' => $filename,
                'path' => $path,
                'url' => asset('storage/pdfs/' . $filename),
            ]);
        }

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf->output();
        }, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function previewPdf(Request $request)
    {
        $trip = new Trip([
            'id' => 1,
            'driver_id' => 1,
            'vehicle_id' => 1,
            'destination' => 'Manila',
            'purpose' => 'Official Business',
            'scheduled_departure' => now(),
        ]);

        $trip->setRelation('driver', new \App\Models\User([
            'id' => 1,
            'name' => 'Sample Driver',
        ]));

        $trip->setRelation('vehicle', new \App\Models\Vehicle([
            'id' => 1,
            'name' => 'Sample Vehicle',
            'plate_no' => 'ABC-1234',
        ]));

        $trip->setRelation('passengers', collect([
            new \App\Models\TripPassenger(['name' => 'John Doe']),
            new \App\Models\TripPassenger(['name' => 'Jane Smith']),
        ]));

        ini_set('memory_limit', '256M');
        set_time_limit(180);
        $pdf = Pdf::loadView('trip_ticket', ['trip' => $trip])
            ->setPaper([0, 0, 612, 936]) // Match the downloaded ticket exactly.
            ->setOptions(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => false]);
        $filename = 'trip_ticket_preview.pdf';
        $path = storage_path('app/public/pdfs/' . $filename);
        File::ensureDirectoryExists(dirname($path));
        $pdf->save($path);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Preview PDF generated successfully',
                'filename' => $filename,
                'full_path' => $path,
                'access_url' => asset('storage/pdfs/' . $filename),
            ]);
        }

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf->output();
        }, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
