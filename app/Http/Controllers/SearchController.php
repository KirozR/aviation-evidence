<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\EocEvent;
use App\Models\Airport;
use App\Models\Airline;
use App\Services\Search\ImpactSummaryService;

class SearchController extends Controller
{
    public function airport(Request $request)
    {
        $code = $request->query('code');
        $results = [];
        $summary = null;
        
        if ($code) {
            $airport = Airport::where('iata_code', $code)->first();
            if ($airport) {
                $events = EocEvent::where('airport_id', $airport->id)->get();
                foreach ($events as $e) {
                    $results[] = [
                        'airport' => $airport->iata_code,
                        'country' => $airport->country->name,
                        'source_url' => $e->source_url,
                        'grade' => $e->grade
                    ];
                }
                $summary = (new ImpactSummaryService())->build($results, $airport->name, $airport->country->name);
            }
        }
        
        return view('pages.search.airport', compact('results', 'summary', 'code'));
    }

    public function airline(Request $request)
    {
        $code = $request->query('code');
        $month = $request->query('month');
        $year = $request->query('year');
        $results = [];
        
        if ($code && $month && $year) {
            $airline = Airline::where('iata_code', $code)->first();
            if ($airline) {
                $results = EocEvent::where('airline_id', $airline->id)
                    ->whereMonth('start_date', $month)
                    ->whereYear('start_date', $year)
                    ->get();
            }
        }
        
        return view('pages.search.airline', compact('results', 'code', 'month', 'year'));
    }
}
