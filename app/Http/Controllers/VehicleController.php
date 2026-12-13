<?php

namespace App\Http\Controllers;

use App\Helpers\InputSanitizer;
use App\Models\Device;
use App\Models\GpsLocation;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VehicleController extends Controller
{
    public function index(Request $request)
    {
        $query = Vehicle::query();

        // Search functionality
        if ($request->has('search') && $request->input('search') !== '') {
            $search = $request->input('search');
            
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('plate_no', 'like', "%{$search}%");
            });
        }

        // Filter by status
        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }

        // Pagination
        $perPage = $request->input('per_page', 20);
        $vehicles = $query->paginate($perPage);

        return response()->json($vehicles);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string',
            'plate_no' => 'required|string|unique:vehicles,plate_no',
            'status' => 'nullable|string',
        ]);

        $vehicle = Vehicle::create([
            'name' => InputSanitizer::clean($validated['name']),
            'plate_no' => InputSanitizer::clean($validated['plate_no']),
            'status' => $validated['status'] ?? 'active',
        ]);

        return response()->json([
            'message' => 'Vehicle added',
            'vehicle' => $vehicle,
        ], 201);
    }

    public function update(Request $request, Vehicle $vehicle)
    {
        $validated = $request->validate([
            'name' => 'required|string',
            'plate_no' => 'required|string|unique:vehicles,plate_no,' . $vehicle->id,
            'status' => 'nullable|string',
        ]);

        $vehicle->update([
            'name' => InputSanitizer::clean($validated['name']),
            'plate_no' => InputSanitizer::clean($validated['plate_no']),
            'status' => $validated['status'] ?? $vehicle->status,
        ]);

        return response()->json(['message' => 'Vehicle updated', 'vehicle' => $vehicle]);
    }

    public function destroy(Vehicle $vehicle)
    {
        return DB::transaction(function () use ($vehicle) {
            $vehicle = Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();

            abort_if(
                Device::where('vehicle_id', $vehicle->id)->exists()
                    || GpsLocation::where('vehicle_id', $vehicle->id)->exists()
                    || DB::table('gps_sync_sessions')->where('vehicle_id', $vehicle->id)->exists(),
                409,
                'This vehicle has a tracker or GPS history and cannot be deleted.'
            );

            $vehicle->delete();

            return response()->json(['message' => 'Vehicle deleted']);
        });
    }
}
