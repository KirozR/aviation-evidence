<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\ClaimLeg;
use App\Models\User;
use App\Services\Claims\CsvImportService;
use App\Services\Claims\AirlineSubmissionDraftService;
use App\Services\Claims\ClaimAiAssistant;
use App\Services\Claims\ClaimAssessmentService;
use App\Services\Claims\RetroMatchingService;
use App\Services\Claims\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Gate;

class ClaimController extends Controller
{
    use AuthorizesRequests;

    private ClaimAssessmentService $assessmentService;

    private AirlineSubmissionDraftService $submissionDraftService;

    private ClaimAiAssistant $aiAssistant;

    public function __construct(ClaimAssessmentService $assessmentService, AirlineSubmissionDraftService $submissionDraftService, ClaimAiAssistant $aiAssistant)
    {
        $this->assessmentService = $assessmentService;
        $this->submissionDraftService = $submissionDraftService;
        $this->aiAssistant = $aiAssistant;
    }

    public function index(Request $request)
    {
        $query = Claim::with(['legs', 'assignedAgent']);

        // Scoped access: agents see only assigned/unassigned
        if (Auth::user()->isAgent()) {
            $query->forAgent(Auth::id());
        }

        // Filters
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $query->where('internal_id', 'like', '%' . $request->search . '%');
        }

        $claims = $query->orderBy('created_at', 'desc')->paginate(25);

        return view('pages.claims.index', compact('claims'));
    }

    public function show(Claim $claim)
    {
        $this->authorize('view', $claim);
        $claim->load(['legs.eocEvent', 'assignedAgent', 'assessor', 'attachments.uploader', 'submissionDrafts.preparedBy', 'submissionDrafts.approvedBy']);
        $submissionProfile = $this->submissionDraftService->profileForClaim($claim);

        return view('pages.claims.show', compact('claim', 'submissionProfile'));
    }

    public function create()
    {
        $agents = User::where('role', 'Agent')->where('is_active', true)->get();
        return view('pages.claims.create', compact('agents'));
    }

    public function store(Request $request)
    {
        // Drop empty optional legs (2-3), and accept European DD/MM/YYYY
        // departure dates (besides ISO YYYY-MM-DD).
        $request->merge([
            'legs' => collect($request->input('legs', []))
                ->filter(fn ($l) => !empty($l['flight_number']) || !empty($l['dep_airport']) || !empty($l['arr_airport']) || !empty($l['dep_date']))
                ->map(function ($l) {
                    $depDate = trim((string) ($l['dep_date'] ?? ''));
                    if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $depDate, $m)
                        && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                        $l['dep_date'] = sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1]);
                    }

                    return $l;
                })
                ->values()
                ->all(),
        ]);
        $validated = $request->validate([
            'internal_id'    => 'required|string|unique:claims,internal_id',
            'booking_ref'    => 'nullable|string',
            'jurisdiction'   => 'required|in:EC261,UK261',
            'claim_type'     => 'required|in:delay,cancellation,denied_boarding,missed_connection',
            'refusal_reason' => 'nullable|string',
            'assigned_to'    => 'nullable|exists:users,id',
            'assessor_notes' => 'nullable|string',
            'legs'           => 'required|array|min:1|max:3',
            'legs.*.flight_number' => 'required|string',
            'legs.*.airline_name'  => 'nullable|string',
            'legs.*.dep_airport'   => 'required|string|size:3',
            'legs.*.arr_airport'   => 'required|string|size:3',
            'legs.*.dep_date'      => 'required|date',
            'legs.*.dep_time'      => 'nullable|date_format:H:i',
            'legs.*.arr_time'      => 'nullable|date_format:H:i',
            'legs.*.delay_minutes' => 'nullable|integer',
        ]);

        $claim = Claim::create([
            'internal_id'    => $validated['internal_id'],
            'booking_ref'    => $validated['booking_ref'] ?? null,
            'jurisdiction'   => $validated['jurisdiction'],
            'claim_type'     => $validated['claim_type'],
            'refusal_reason' => $validated['refusal_reason'] ?? null,
            'assigned_to'    => $validated['assigned_to'] ?? null,
            'assessor_notes' => $validated['assessor_notes'] ?? null,
            'status'         => 'open',
        ]);

        foreach ($validated['legs'] as $i => $legData) {
            ClaimLeg::create([
                'claim_id'      => $claim->id,
                'leg_order'     => $i + 1,
                'flight_number' => $legData['flight_number'],
                'airline_name'  => $legData['airline_name'] ?? null,
                'dep_airport'   => strtoupper($legData['dep_airport']),
                'arr_airport'   => strtoupper($legData['arr_airport']),
                'dep_date'      => $legData['dep_date'],
                'dep_time'      => $legData['dep_time'] ?? null,
                'arr_time'      => $legData['arr_time'] ?? null,
                'delay_minutes' => $legData['delay_minutes'] ?? null,
            ]);
        }

        \App\Models\AuditLog::record('create_claim', 'Claim', $claim->id);

        return redirect()->route('claims.show', $claim)->with('success', 'Claim created.');
    }

    public function edit(Claim $claim)
    {
        $this->authorize('update', $claim);
        $agents = User::where('role', 'Agent')->where('is_active', true)->get();
        $claim->load('legs');

        return view('pages.claims.edit', compact('claim', 'agents'));
    }

    public function update(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $validated = $request->validate([
            'status'         => 'required|in:open,in_progress,escalated_to_lawyer,closed,on_hold,pending',
            'refusal_reason' => 'nullable|string',
            'assessor_notes' => 'nullable|string',
            'assigned_to'    => 'nullable|exists:users,id',
        ]);

        $claim->update($validated);

        \App\Models\AuditLog::record('update_claim', 'Claim', $claim->id, $validated);

        return redirect()->route('claims.show', $claim)->with('success', 'Claim updated.');
    }

    public function destroy(Claim $claim)
    {
        $this->authorize('delete', $claim);
        $claim->delete();

        \App\Models\AuditLog::record('delete_claim', 'Claim', $claim->id);

        return redirect()->route('claims.index')->with('success', 'Claim archived.');
    }

    /**
     * Import claims from CSV.
     */
    public function importForm()
    {
        return view('pages.claims.import');
    }

    public function import(Request $request, CsvImportService $importService)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:10240',
        ]);

        $content = file_get_contents($request->file('csv_file')->getRealPath());
        $result = $importService->import($content);

        \App\Models\AuditLog::record('import_claims', 'Claim', null, $result);

        return redirect()->route('claims.index')->with('import_result', $result);
    }

    /**
     * Assess a claim (run EoC engine).
     */
    public function assess(Claim $claim)
    {
        $this->authorize('update', $claim);

        $result = $this->assessmentService->assess($claim);

        return redirect()->route('claims.show', $claim)->with('assessment_result', $result);
    }

    /**
     * Override EoC recommendation manually.
     */
    public function override(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $request->validate([
            'new_recommendation' => 'required|in:Pursue,Hold for Review,Recommend Closure,Insufficient Evidence',
            'reason'             => 'required|string|min:10',
        ]);

        $this->assessmentService->override($claim, $request->new_recommendation, $request->reason);

        return redirect()->route('claims.show', $claim)->with('success', 'Recommendation overridden.');
    }

    /**
     * Download evidence report PDF.
     */
    public function downloadReport(Claim $claim, \App\Services\Evidence\EvidenceReportService $reportService)
    {
        $this->authorize('view', $claim);
        
        return $reportService->download($claim);
    }

    /**
     * Agent queue view.
     */
    public function agentQueue()
    {
        $claims = Claim::forAgent(Auth::id())
            ->where('status', 'open')
            ->with(['legs', 'assignedAgent'])
            ->orderBy('created_at', 'desc')
            ->paginate(25);

        return view('pages.claims.queue', compact('claims'));
    }

    /**
     * AI Triage - classify claim event category and airline attribution.
     */
    public function aiTriage(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $result = $this->aiAssistant->triage($claim);

        $claim->update([
            'ai_triage' => $result,
            'ai_triaged_at' => now(),
        ]);

        \App\Models\AuditLog::record('ai_triage_claim', 'Claim', $claim->id);

        return redirect()->route('claims.show', $claim);
    }

    /**
     * AI Research - find relevant court decisions and evidence.
     */
    public function aiResearch(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $result = $this->aiAssistant->research($claim);

        $claim->update([
            'ai_research' => $result,
            'ai_researched_at' => now(),
        ]);

        \App\Models\AuditLog::record('ai_research_claim', 'Claim', $claim->id);

        return redirect()->route('claims.show', $claim);
    }
}
