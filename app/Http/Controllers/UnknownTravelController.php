<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Services\RecordedGpsRoute;
use App\Services\UnknownTravels;
use Illuminate\Http\Request;

class UnknownTravelController extends Controller
{
    public function index(Request $request, Vehicle $vehicle, RecordedGpsRoute $routes, UnknownTravels $travels)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);
        return response()->json([
            'data' => $travels->forDay($vehicle, $data['date'], $routes),
            'date' => $data['date'], 'timezone' => 'Asia/Manila',
        ]);
    }
}
