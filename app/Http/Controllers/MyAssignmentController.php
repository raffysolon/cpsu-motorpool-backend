<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CoordinatorAssignment;

class MyAssignmentController extends Controller
{
    public function show(Request $request)
    {
        $assignments = CoordinatorAssignment::with('vehicle')
            ->where('driver_id', $request->user()->id)
            ->orderBy('id')->get();
        $assignment = $assignments->first();

        if (!$assignment) {
            return response()->json(['message' => 'No assignment found'], 404);
        }

        return response()->json([
            ...$assignment->toArray(),
            'authorized_vehicles' => $assignments->pluck('vehicle')->filter()->unique('id')->values(),
        ]);
    }
}
