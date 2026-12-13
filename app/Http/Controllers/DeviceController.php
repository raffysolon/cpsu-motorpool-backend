<?php

namespace App\Http\Controllers;

use App\Models\CoordinatorAssignment;
use App\Models\Device;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class DeviceController extends Controller
{
    public function health()
    {
        return response()->json([
            'status' => 'ok',
            'service' => 'device-registry',
            'timestamp' => now(),
        ]);
    }

    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'sometimes|string|max:100',
            'online' => 'sometimes|boolean',
        ]);

        $query = Device::with('vehicle');

        if (isset($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($query) use ($search) {
                $query->where('device_id', 'like', "%{$search}%")
                    ->orWhere('vehicle_plate', 'like', "%{$search}%");
            });
        }

        if (array_key_exists('online', $validated)) {
            $query->where('is_online', $request->boolean('online'));
        }

        $devices = $query->orderByDesc('registered_at')->paginate(20);

        $assignments = CoordinatorAssignment::with('driver:id,name')
            ->whereIn('vehicle_id', $devices->getCollection()->pluck('vehicle_id')->filter()->unique())
            ->whereNotNull('driver_id')
            ->orderBy('id')
            ->get(['vehicle_id', 'driver_id'])
            ->groupBy('vehicle_id');

        $devices->getCollection()->transform(function ($device) use ($assignments) {
            $device->vehicle_name = $device->vehicle?->name;
            $names = $assignments->get($device->vehicle_id)?->pluck('driver.name')->filter()->unique()->implode(', ');
            $device->assigned_driver_name = $names ?: null;
            return $device;
        });

        return response()->json($devices);
    }

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'device_id' => 'required|string|max:100|unique:device_registry,device_id',
            'vehicle_id' => 'required|exists:vehicles,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $device = DB::transaction(function () use ($validated) {
            // Vehicle deletion uses the same lock before checking for trackers.
            $vehicle = Vehicle::whereKey($validated['vehicle_id'])->lockForUpdate()->firstOrFail();
            $device = Device::create([
                'device_id' => $validated['device_id'],
                'vehicle_id' => $vehicle->id,
                'vehicle_plate' => $vehicle->plate_no,
                'registered_at' => now(),
                'is_online' => false,
            ]);
            $device->vehicle_name = $vehicle->name;

            return $device;
        });

        return response()->json([
            'message' => 'Device registered successfully',
            'device' => $device,
        ], 201);
    }

    public function show(string $device_id)
    {
        $device = Device::with('vehicle')
            ->where('device_id', $device_id)
            ->firstOrFail();

        // Add vehicle_name
        $device->vehicle_name = $device->vehicle ? $device->vehicle->name : null;

        return response()->json($device);
    }

    public function update(Request $request, string $device_id)
    {
        $device = Device::where('device_id', $device_id)->firstOrFail();
        $validated = $request->validate([
            'vehicle_id' => 'sometimes|required|exists:vehicles,id',
        ]);

        if (array_key_exists('vehicle_id', $validated)) {
            abort_if(
                (int) $validated['vehicle_id'] !== (int) $device->vehicle_id,
                409,
                'Tracker reassignment requires vehicle assignment history.'
            );

            $vehicle = Vehicle::findOrFail($device->vehicle_id);
            $device->vehicle_plate = $vehicle->plate_no;
        }

        $device->save();

        // Reload with vehicle relationship and add vehicle_name
        $device->load('vehicle');
        $device->vehicle_name = $device->vehicle ? $device->vehicle->name : null;

        return response()->json([
            'message' => 'Device updated successfully',
            'device' => $device,
        ]);
    }

    public function destroy(string $device_id)
    {
        Device::where('device_id', $device_id)->firstOrFail();

        return response()->json([
            'message' => 'Tracker removal is disabled to preserve its identity and delayed GPS attribution.',
        ], 409);
    }

    public function byVehicle(int $vehicle_id)
    {
        $devices = Device::where('vehicle_id', $vehicle_id)->get();

        return response()->json($devices);
    }
}