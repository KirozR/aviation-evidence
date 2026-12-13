<?php

namespace App\Http\Controllers;

use App\Services\Search\LiveSearchService;
use Illuminate\Http\Request;

class LiveSearchController extends Controller
{
    public function index(Request $request, LiveSearchService $liveSearch)
    {
        $validated = $request->validate([
            'airport' => 'nullable|string|size:3|alpha',
            'date' => 'nullable|date',
            'refresh' => 'nullable|boolean',
        ]);

        $result = null;
        if (! empty($validated['airport'] ?? null)) {
            $result = $liveSearch->search(
                $validated['airport'],
                $validated['date'] ?? null,
                (bool) ($validated['refresh'] ?? false)
            );
        }

        return view('pages.search.live', [
            'result' => $result,
            'airportInput' => $validated['airport'] ?? '',
            'dateInput' => $validated['date'] ?? '',
        ]);
    }
}
