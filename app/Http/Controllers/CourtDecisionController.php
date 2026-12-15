<?php

namespace App\Http\Controllers;

use App\Models\CourtDecision;
use App\Services\Search\CourtDecisionSearchService;
use Illuminate\Http\Request;

class CourtDecisionController extends Controller
{
    public function __construct(private CourtDecisionSearchService $searchService) {}

    public function index(Request $request)
    {
        $queryText = $request->query('q');
        $jurisdiction = $request->query('jurisdiction');
        $countryCode = $request->query('country');

        $decisions = CourtDecision::with('country')
            ->when($jurisdiction, fn ($query) => $query->where('jurisdiction', $jurisdiction))
            ->when($queryText, function ($query) use ($queryText) {
                $query->where(function ($q) use ($queryText) {
                    $q->where('case_name', 'like', "%{$queryText}%")
                        ->orWhere('citation', 'like', "%{$queryText}%")
                        ->orWhere('court', 'like', "%{$queryText}%")
                        ->orWhere('principle', 'like', "%{$queryText}%")
                        ->orWhere('summary', 'like', "%{$queryText}%");
                });
            })
            ->orderByDesc('decision_date')
            ->paginate(25);

        $liveResults = null;
        if ($request->query('live') === '1' && $queryText) {
            $liveResults = $this->searchService->search($queryText, $jurisdiction, $countryCode);
        }

        return view('pages.search.cases', compact('decisions', 'queryText', 'jurisdiction', 'liveResults'));
    }
}
