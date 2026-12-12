<?php

namespace App\Http\Controllers;

use App\Models\CourtDecision;
use Illuminate\Http\Request;

class CourtDecisionController extends Controller
{
    public function index(Request $request)
    {
        $queryText = $request->query('q');
        $jurisdiction = $request->query('jurisdiction');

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

        return view('pages.search.cases', compact('decisions', 'queryText', 'jurisdiction'));
    }
}
