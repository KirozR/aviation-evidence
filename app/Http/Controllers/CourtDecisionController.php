<?php

namespace App\Http\Controllers;

use App\Models\CourtDecision;
use App\Models\CourtSource;
use App\Services\Search\CourtDecisionSearchService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CourtDecisionController extends Controller
{
    public function __construct(
        private CourtDecisionSearchService $searchService
    ) {}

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

        // Get recent decisions (for the "Recent Court Decisions" section)
        // If jurisdiction filter is applied, only show recent decisions from that jurisdiction
        $recentDecisions = CourtDecision::with('country')
            ->when($jurisdiction, fn ($query) => $query->where('jurisdiction', $jurisdiction))
            ->latest('decision_date')
            ->limit(10)
            ->get();

        $liveResults = null;
        // Enable live search with 'live_search=1' parameter
        if ($request->query('live_search') === '1' && $queryText) {
            try {
                $liveResults = $this->searchService->search(
                    $queryText,
                    $jurisdiction,
                    $countryCode,
                    true,
                    $request->query('source_domain') ?: null
                );
            } catch (\Throwable $e) {
                // Live search must never take the whole page down (it makes
                // external HTTP calls that can fail or time out).
                Log::warning('Court decision live search failed', ['error' => $e->getMessage()]);
                $liveResults = [
                    'query' => $queryText,
                    'jurisdiction' => $jurisdiction,
                    'countryCode' => $countryCode,
                    'candidates' => [],
                    'decisions' => [],
                    'total' => 0,
                    'timedOut' => true,
                    'error' => 'Live search timed out or failed. Showing database results only — please try again.',
                ];
            }
        }

        // Get active court sources for the add-source form
        $courtSources = $jurisdiction
            ? CourtSource::activeForJurisdiction($jurisdiction)
            : CourtSource::activeForJurisdiction(null);

        return view('pages.search.cases', compact('decisions', 'queryText', 'jurisdiction', 'liveResults', 'courtSources', 'countryCode', 'recentDecisions'));
    }

    /**
     * Save a court decision from live search results.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'case_name' => 'required|string|max:500',
            'citation' => 'nullable|string|max:200',
            'court' => 'required|string|max:200',
            'jurisdiction' => 'required|in:EC261,UK261,Both',
            'decision_date' => 'required|date',
            'principle' => 'required|string',
            'source_url' => 'nullable|url|max:1000',
            'source_name' => 'nullable|string|max:255',
            'document_url' => 'nullable|url|max:1000',
            'summary' => 'nullable|string',
            'is_verified' => 'boolean',
        ]);

        // Check for duplicates by source_url
        if ($validated['source_url'] && CourtDecision::where('source_url', $validated['source_url'])->exists()) {
            return redirect()->route('search.cases', array_filter([
                'q' => $request->input('return_q', $request->input('q')),
                'jurisdiction' => $request->input('return_jurisdiction', $request->input('jurisdiction')),
            ]))
                ->with('error', 'A decision with this source URL is already in the database.');
        }

        $decision = CourtDecision::create($validated);

        \App\Models\AuditLog::record('create_court_decision_from_search', 'CourtDecision', $decision->id, [
            'source_url' => $validated['source_url'],
            'is_verified' => $validated['is_verified'] ?? false,
        ]);

        return redirect()->route('search.cases', array_filter([
            'q' => $request->input('return_q', $request->input('q')),
            'jurisdiction' => $request->input('return_jurisdiction', $request->input('jurisdiction')),
        ]))
            ->with('success', 'Court decision saved to the database.');
    }

    /**
     * Store a new court source (admin only, but we validate here).
     */
    public function storeSource(Request $request)
    {
        $validated = $request->validate([
            'court_name' => 'required|string|max:200',
            'jurisdiction' => 'nullable|string|max:50',
            'domain' => 'required|string|max:255',
            'search_url_template' => 'nullable|string|max:500',
            'notes' => 'nullable|string',
        ]);

        // Normalize domain
        $validated['domain'] = $this->normalizeDomain($validated['domain']);

        CourtSource::create($validated);

        return redirect()->route('search.cases', array_filter([
            'q' => $request->input('q'),
            'jurisdiction' => $request->input('jurisdiction'),
        ]))
            ->with('success', 'Court source added successfully.');
    }

    /**
     * Database management page: every court decision (filterable) plus every
     * court source, with edit/delete actions for both lists.
     */
    public function database(Request $request)
    {
        $queryText = trim((string) $request->query('q', ''));
        $jurisdiction = $request->query('jurisdiction');
        $verified = $request->query('verified'); // '', '1' (verified only) or '0' (unverified only)

        $decisions = CourtDecision::with('country')
            ->when($jurisdiction, fn ($query) => $query->where('jurisdiction', $jurisdiction))
            ->when($verified === '1', fn ($query) => $query->where('is_verified', true))
            ->when($verified === '0', fn ($query) => $query->where('is_verified', false))
            ->when($queryText !== '', function ($query) use ($queryText) {
                $query->where(function ($q) use ($queryText) {
                    $q->where('case_name', 'like', "%{$queryText}%")
                        ->orWhere('citation', 'like', "%{$queryText}%")
                        ->orWhere('court', 'like', "%{$queryText}%")
                        ->orWhere('principle', 'like', "%{$queryText}%")
                        ->orWhere('summary', 'like', "%{$queryText}%")
                        ->orWhere('source_name', 'like', "%{$queryText}%");
                });
            })
            ->orderByDesc('decision_date')
            ->orderByDesc('id')
            ->paginate(25);

        $courtSources = CourtSource::orderByDesc('is_active')
            ->orderBy('court_name')
            ->get();

        return view('pages.search.court_database', [
            'decisions' => $decisions,
            'courtSources' => $courtSources,
            'queryText' => $queryText,
            'jurisdiction' => $jurisdiction,
            'verified' => $verified,
            'totalDecisions' => CourtDecision::count(),
            'verifiedDecisions' => CourtDecision::where('is_verified', true)->count(),
            'totalSources' => $courtSources->count(),
            'activeSources' => $courtSources->where('is_active', true)->count(),
        ]);
    }

    /**
     * Edit form for a single court decision.
     */
    public function editDecision(Request $request, CourtDecision $courtDecision)
    {
        return view('pages.search.court_decision_edit', [
            'decision' => $courtDecision,
            'countries' => \App\Models\Country::orderBy('name')->get(['id', 'code', 'name']),
            'returnQ' => $request->query('q'),
            'returnJurisdiction' => $request->query('jurisdiction'),
        ]);
    }

    /**
     * Update a court decision.
     */
    public function updateDecision(Request $request, CourtDecision $courtDecision)
    {
        $validated = $request->validate([
            'case_name' => 'required|string|max:500',
            'citation' => 'nullable|string|max:200',
            'court' => 'required|string|max:200',
            'jurisdiction' => 'required|in:EC261,UK261,Both',
            'decision_date' => 'required|date',
            'country_id' => 'nullable|exists:countries,id',
            'principle' => 'required|string',
            'source_url' => 'nullable|url|max:1000',
            'source_name' => 'nullable|string|max:255',
            'document_url' => 'nullable|url|max:1000',
            'summary' => 'nullable|string',
        ]);

        if (($validated['source_url'] ?? '') && CourtDecision::where('source_url', $validated['source_url'])
            ->where('id', '!=', $courtDecision->id)->exists()) {
            return redirect()->back()->withInput()
                ->with('error', 'Another decision with this source URL is already in the database.');
        }

        $validated['is_verified'] = $request->boolean('is_verified');
        $courtDecision->update($validated);

        \App\Models\AuditLog::record('update_court_decision', 'CourtDecision', $courtDecision->id, [
            'case_name' => $courtDecision->case_name,
            'is_verified' => $courtDecision->is_verified,
        ]);

        return redirect()->route('court_decisions.database', array_filter([
            'q' => $request->input('return_q'),
            'jurisdiction' => $request->input('return_jurisdiction'),
        ]))->with('success', 'Court decision updated.');
    }

    /**
     * Delete a court decision.
     */
    public function destroyDecision(Request $request, CourtDecision $courtDecision)
    {
        $caseName = $courtDecision->case_name;
        $id = $courtDecision->id;
        $courtDecision->delete();

        \App\Models\AuditLog::record('delete_court_decision', 'CourtDecision', $id, [
            'case_name' => $caseName,
        ]);

        // The database page's delete form sends its current filters as
        // q/jurisdiction/verified; the edit page's delete form sends
        // return_q/return_jurisdiction (its own jurisdiction field would
        // otherwise collide). Accept both.
        return redirect()->route('court_decisions.database', array_filter([
            'q' => $request->input('return_q', $request->input('q')),
            'jurisdiction' => $request->input('return_jurisdiction', $request->input('jurisdiction')),
            'verified' => $request->input('verified'),
        ]))->with('success', 'Court decision deleted.');
    }

    /**
     * Update a court source (domain normalized, duplicates rejected).
     */
    public function updateSource(Request $request, CourtSource $courtSource)
    {
        $validated = $request->validate([
            'court_name' => 'required|string|max:200',
            'jurisdiction' => 'nullable|in:EC261,UK261,Both',
            'domain' => 'required|string|max:255',
            'search_url_template' => 'nullable|string|max:500',
            'notes' => 'nullable|string',
        ]);

        $validated['domain'] = $this->normalizeDomain($validated['domain']);

        if ($validated['domain'] === '') {
            return redirect()->back()->withInput()
                ->with('error', 'Enter a valid domain.');
        }

        if (CourtSource::where('domain', $validated['domain'])
            ->where('id', '!=', $courtSource->id)->exists()) {
            return redirect()->back()->withInput()
                ->with('error', 'Another court source with this domain already exists.');
        }

        $validated['is_active'] = $request->boolean('is_active');
        $courtSource->update($validated);

        \App\Models\AuditLog::record('update_court_source', 'CourtSource', $courtSource->id, [
            'domain' => $courtSource->domain,
            'is_active' => $courtSource->is_active,
        ]);

        return redirect()->to(route('court_decisions.database').'#court-sources')
            ->with('success', 'Court source updated.');
    }

    /**
     * Delete a court source.
     */
    public function destroySource(CourtSource $courtSource)
    {
        $domain = $courtSource->domain;
        $id = $courtSource->id;
        $courtSource->delete();

        \App\Models\AuditLog::record('delete_court_source', 'CourtSource', $id, [
            'domain' => $domain,
        ]);

        return redirect()->to(route('court_decisions.database').'#court-sources')
            ->with('success', 'Court source deleted.');
    }

    /**
     * Quick add a court source from a URL and search for aviation cases.
     * This allows users to quickly add a court website and search for cases.
     */
    public function quickAddSource(Request $request)
    {
        $validated = $request->validate([
            'url' => 'required|string|max:500',
        ]);

        $url = $validated['url'];
        $domain = $this->quickExtractDomain($url);

        if ($domain === null) {
            return redirect()->route('search.cases')
                ->with('error', 'Could not extract a valid domain from the URL.');
        }

        // Check if source already exists
        if (CourtSource::where('domain', $domain)->exists()) {
            return redirect()->route('search.cases', ['q' => 'aviation ec261 uk261', 'live_search' => '1', 'source_domain' => $domain])
                ->with('success', 'Court source already exists in the database. Searching now...');
        }

        // Auto-detect jurisdiction based on domain patterns
        $jurisdiction = $this->autoDetectJurisdiction($domain);
        $courtName = $this->autoDetectCourtName($domain);

        CourtSource::create([
            'court_name' => $courtName,
            'jurisdiction' => $jurisdiction,
            'domain' => $domain,
            'is_active' => true,
            'notes' => 'Quick-added via UI search',
        ]);

        // Search for aviation cases on this newly added source
        $queryText = 'aviation ec261 uk261 airline cancellation delay compensation';

        return redirect()->route('search.cases', array_filter([
            'q' => $queryText,
            'jurisdiction' => $jurisdiction,
            'live_search' => '1',
            'source_domain' => $domain,
        ]))
            ->with('success', "Court source '$courtName' added successfully. Searching for aviation cases...");
    }

    /**
     * Extract domain from URL or return the domain as-is.
     */
    private function quickExtractDomain(string $url): ?string
    {
        $url = trim($url);

        // If it starts with http, extract the host
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $host = parse_url($url, PHP_URL_HOST);
            if ($host) {
                return $this->normalizeDomain($host);
            }
            return null;
        }

        // Otherwise, treat as domain (remove protocol/path if accidentally included)
        if (str_contains($url, '://')) {
            $url = preg_replace('/^.*:\/\//', '', $url);
        }

        $url = trim($url, '/');

        // Validate it looks like a domain
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/i', $url)) {
            return null;
        }

        return $this->normalizeDomain($url);
    }

    /**
     * Auto-detect jurisdiction based on domain patterns.
     */
    private function autoDetectJurisdiction(string $domain): string
    {
        $domain = strtolower($domain);

        // UK judicial sources
        if (str_contains($domain, 'judiciary.uk') || str_contains($domain, 'court.uk') || str_contains($domain, 'gov.uk')) {
            return 'UK261';
        }

        // Spanish sources (EC261 jurisdiction for EU cases)
        if (str_contains($domain, '.es') || str_contains($domain, 'poderjudicial.es') || str_contains($domain, 'tsj.es')) {
            return 'EC261';
        }

        // French sources
        if (str_contains($domain, '.fr') || str_contains($domain, 'judice.fr') || str_contains($domain, 'juricaf.gouv.fr')) {
            return 'EC261';
        }

        // EU sources (including .eu TLD)
        if (str_contains($domain, 'europa.eu') || str_contains($domain, 'europarl.europa.eu') || str_contains($domain, 'easa.europa.eu') || str_contains($domain, 'eur-lex') || str_contains($domain, '.eu')) {
            return 'EC261';
        }

        // German sources
        if (str_contains($domain, 'bundesgerichtshof.de') || str_contains($domain, 'bverfgg.de')) {
            return 'EC261';
        }

        // US sources
        if (str_contains($domain, 'uscourts.gov') || str_contains($domain, 'law.justia.com') || str_contains($domain, 'scotus.org') || str_contains($domain, 'supremecourt.gov')) {
            return 'EC261';
        }

        // Other EU/EEA member-state court sources (EC261 applies EU/EEA-wide,
        // incl. Norway via the EEA agreement)
        if (preg_match('/\.(de|nl|it|be|pl|pt|at|se|dk|no|fi|cz|hu|ro|hr|gr|ie|ee|lv|lt|si|sk|lu|mt|bg|cy)$/', $domain)) {
            return 'EC261';
        }

        // Default to Both for unknown sources
        return 'Both';
    }

    /**
     * Auto-detect court name from domain.
     */
    private function autoDetectCourtName(string $domain): string
    {
        $domain = strtolower($domain);

        if (str_contains($domain, 'judiciary.uk')) {
            return 'UK Judiciary';
        }
        if (str_contains($domain, 'supremecourt.uk')) {
            return 'UK Supreme Court';
        }
        if (str_contains($domain, 'caa.co.uk') || str_contains($domain, 'civilaviationauthority.co.uk')) {
            return 'UK CAA';
        }
        if (str_contains($domain, 'eurocontrol.int') || str_contains($domain, 'easa.europa.eu')) {
            return 'EASA/Eurocontrol';
        }
        if (str_contains($domain, 'eur-lex.europa.eu')) {
            return 'EU Court of Justice';
        }
        if (str_contains($domain, 'curia.europa.eu')) {
            return 'Court of Justice of the EU (Curia)';
        }
        if (str_contains($domain, 'poderjudicial.es')) {
            return 'Poder Judicial (Spain)';
        }
        if (str_contains($domain, 'rechtspraak.nl')) {
            return 'Rechtspraak (Netherlands)';
        }
        if (str_contains($domain, 'bundesgerichtshof.de')) {
            return 'Bundesgerichtshof (Germany)';
        }
        if (str_contains($domain, 'courdecassation.fr')) {
            return 'Cour de cassation (France)';
        }
        if (str_contains($domain, 'bailii.org')) {
            return 'BAILII (UK & Ireland)';
        }
        if (str_contains($domain, 'courts.ie')) {
            return 'Courts Service of Ireland';
        }
        if (str_contains($domain, 'ris.bka.gv.at')) {
            return 'RIS Case Law (Austria)';
        }
        if (str_contains($domain, 'dgsi.pt')) {
            return 'DGSI Jurisprudência (Portugal)';
        }

        // Generic name from domain
        return ucfirst(str_replace('.', ' ', $domain));
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = trim($domain);
        // Remove protocol if present
        $domain = preg_replace('/^https?:\/\//', '', $domain);
        // Remove www. prefix
        $domain = preg_replace('/^www\./', '', $domain);
        // Remove trailing slash/path
        $domain = preg_replace('/\/.*$/', '', $domain);
        return strtolower($domain);
    }
}