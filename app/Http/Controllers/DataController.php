<?php

namespace App\Http\Controllers;

use App\Models\Airport;
use App\Models\Country;
use App\Models\EocEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DataController extends Controller
{
    /**
     * Show coverage gaps and reference data stats.
     */
    public function coverage()
    {
        // Airports with NO EOC events ever recorded
        $uncoveredAirports = Airport::whereNotExists(function ($query) {
            $query->select(DB::raw(1))
                  ->from('eoc_events')
                  ->whereColumn('eoc_events.airport_id', 'airports.id');
        })->with('country')->orderBy('iata_code')->paginate(50, ['*'], 'airports_page');

        // Countries with NO EOC events ever recorded
        $uncoveredCountries = Country::whereNotExists(function ($query) {
            $query->select(DB::raw(1))
                  ->from('eoc_events')
                  ->whereColumn('eoc_events.country_id', 'countries.id');
        })->orderBy('name')->get();

        // Stats
        $stats = [
            'total_events' => EocEvent::count(),
            'total_airports' => Airport::count(),
            'covered_airports' => Airport::has('eocEvents')->count(),
            'total_countries' => Country::count(),
            'covered_countries' => Country::has('eocEvents')->count(),
        ];

        return view('pages.data.coverage', compact('uncoveredAirports', 'uncoveredCountries', 'stats'));
    }
}
