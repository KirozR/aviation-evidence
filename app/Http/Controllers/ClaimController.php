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
use App\Services\Search\LiveSearchService;
use App\Services\Search\FlightStatusService;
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

    private FlightStatusService $flightStatusService;

    public function __construct(
        ClaimAssessmentService $assessmentService,
        AirlineSubmissionDraftService $submissionDraftService,
        ClaimAiAssistant $aiAssistant,
        FlightStatusService $flightStatusService
    ) {
        $this->assessmentService = $assessmentService;
        $this->submissionDraftService = $submissionDraftService;
        $this->aiAssistant = $aiAssistant;
        $this->flightStatusService = $flightStatusService;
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
        $claim->load(['legs.eocEvent', 'legs.arrEocEvent', 'assignedAgent', 'assessor', 'attachments.uploader', 'submissionDrafts.preparedBy', 'submissionDrafts.approvedBy']);
        $submissionProfile = $this->submissionDraftService->profileForClaim($claim);
        $aiReport = $this->aiAssistant->findingsReport($claim);

        // Flight verification data for each leg
        $flightVerifications = [];
        foreach ($claim->legs as $leg) {
            $flightData = $this->flightStatusService->checkFlight(
                $leg->flight_number,
                $leg->dep_date?->format('Y-m-d'),
                $leg->dep_airport,
                $leg->arr_airport
            );
            $flightVerifications[$leg->id] = $flightData;
        }

        return view('pages.claims.show', compact('claim', 'submissionProfile', 'aiReport', 'flightVerifications'));
    }

    public function create()
    {
        $agents = User::where('role', 'Agent')->where('is_active', true)->get();
        return view('pages.claims.create', compact('agents'));
    }

    /**
     * Drop empty optional legs (2-3), and accept European DD/MM/YYYY
     * departure dates (besides ISO YYYY-MM-DD).
     */
    private function normalizeLegsInput(Request $request): void
    {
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
    }

    public function store(Request $request)
    {
        $this->normalizeLegsInput($request);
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
        $claim->load(['legs' => fn ($q) => $q->orderBy('leg_order')]);

        return view('pages.claims.edit', compact('claim', 'agents'));
    }

    public function update(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $this->normalizeLegsInput($request);

        $validated = $request->validate([
            'internal_id'    => 'required|string|unique:claims,internal_id,'.$claim->id,
            'booking_ref'    => 'nullable|string',
            'passenger_name' => 'nullable|string|max:255',
            'e_ticket_number' => 'nullable|string|max:32',
            'jurisdiction'   => 'required|in:EC261,UK261',
            'claim_type'     => 'required|in:delay,cancellation,denied_boarding,missed_connection',
            'status'         => 'required|in:open,in_progress,escalated_to_lawyer,closed,on_hold,pending',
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

        $existingLegs = $claim->legs()->orderBy('leg_order')->get();
        $legsChanged = $this->legsDiffer($existingLegs, $validated['legs']);

        $claimFields = [
            'internal_id'    => $validated['internal_id'],
            'booking_ref'    => $validated['booking_ref'] ?? null,
            'passenger_name' => $validated['passenger_name'] ?? null,
            'e_ticket_number' => $validated['e_ticket_number'] ?? null,
            'jurisdiction'   => $validated['jurisdiction'],
            'claim_type'     => $validated['claim_type'],
            'status'         => $validated['status'],
            'refusal_reason' => $validated['refusal_reason'] ?? null,
            'assigned_to'    => $validated['assigned_to'] ?? null,
            'assessor_notes' => $validated['assessor_notes'] ?? null,
        ];
        $claim->update($claimFields);

        foreach ($validated['legs'] as $i => $legData) {
            $data = [
                'leg_order'     => $i + 1,
                'flight_number' => $legData['flight_number'],
                'airline_name'  => $legData['airline_name'] ?? null,
                'dep_airport'   => strtoupper($legData['dep_airport']),
                'arr_airport'   => strtoupper($legData['arr_airport']),
                'dep_date'      => $legData['dep_date'],
                'dep_time'      => $legData['dep_time'] ?? null,
                'arr_time'      => $legData['arr_time'] ?? null,
                'delay_minutes' => $legData['delay_minutes'] ?? null,
            ];

            if (isset($existingLegs[$i])) {
                $existingLegs[$i]->update($data);
            } else {
                ClaimLeg::create(['claim_id' => $claim->id] + $data);
            }
        }

        foreach ($existingLegs->slice(count($validated['legs'])) as $removedLeg) {
            $removedLeg->delete();
        }

        if ($legsChanged) {
            // Route/date/flight changes invalidate previous EoC + AI results.
            foreach ($claim->legs()->get() as $leg) {
                $leg->update([
                    'eoc_status' => null,
                    'eoc_message' => null,
                    'eoc_event_id' => null,
                    'arr_eoc_event_id' => null,
                ]);
            }
            $claim->update([
                'eoc_status' => null,
                'eoc_recommendation' => null,
                'assessed_at' => null,
                'assessed_by' => null,
                'ai_triage' => null,
                'ai_research' => null,
                'ai_triaged_at' => null,
                'ai_researched_at' => null,
            ]);
        }

        \App\Models\AuditLog::record('update_claim', 'Claim', $claim->id, $claimFields + ['legs_changed' => $legsChanged]);

        $message = 'Claim updated.';
        if ($legsChanged) {
            $message .= ' Flight legs changed — previous EoC/AI results were cleared; please re-run the EoC Assessment.';
        }

        return redirect()->route('claims.show', $claim)->with('success', $message);
    }

    private function legsDiffer($existingLegs, array $newLegs): bool
    {
        if ($existingLegs->count() !== count($newLegs)) {
            return true;
        }

        $norm = function ($value) {
            $value = $value === null ? '' : trim((string) $value);

            return $value === '' ? null : $value;
        };
        $timeNorm = function ($value) use ($norm) {
            $value = $norm($value);

            return $value === null ? null : substr($value, 0, 5);
        };

        foreach ($newLegs as $i => $data) {
            $leg = $existingLegs[$i];
            if ((string) $leg->flight_number !== (string) $data['flight_number']
                || $norm($leg->airline_name) !== $norm($data['airline_name'] ?? null)
                || strtoupper((string) $leg->dep_airport) !== strtoupper((string) $data['dep_airport'])
                || strtoupper((string) $leg->arr_airport) !== strtoupper((string) $data['arr_airport'])
                || $leg->dep_date->format('Y-m-d') !== \Carbon\Carbon::parse($data['dep_date'])->format('Y-m-d')
                || $timeNorm($leg->dep_time) !== $timeNorm($data['dep_time'] ?? null)
                || $timeNorm($leg->arr_time) !== $timeNorm($data['arr_time'] ?? null)
                || ($leg->delay_minutes === null ? null : (int) $leg->delay_minutes) !== ($data['delay_minutes'] === null ? null : (int) $data['delay_minutes'])) {
                return true;
            }
        }

        return false;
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
     * Optionally accepts leg_id and delay_minutes to update flight delay from verification.
     */
    public function override(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $validated = $request->validate([
            'new_recommendation' => 'required|in:Pursue,Hold for Review,Recommend Closure,Insufficient Evidence',
            'reason'             => 'required|string|min:10',
            'leg_id'             => 'nullable|exists:claim_legs,id',
            'delay_minutes'      => 'nullable|integer|min:0',
        ]);

        $this->assessmentService->override($claim, $validated['new_recommendation'], $validated['reason']);

        // Update delay from flight verification if provided
        if ($validated['leg_id']) {
            $leg = $claim->legs()->find($validated['leg_id']);
            if ($leg && $validated['delay_minutes'] !== null) {
                $leg->update(['delay_minutes' => $validated['delay_minutes']]);
            }
        }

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

    /**
     * Live-search every airport on the claim (departure and arrival of
     * each leg) for the leg date, so evidence can be found and confirmed
     * into the EoC database for BOTH ends of the flight.
     */
    public function liveSearchBothAirports(Request $request, Claim $claim, LiveSearchService $liveSearch)
    {
        $this->authorize('view', $claim);
        $claim->load('legs');

        // Two airport searches (engines + AI analysis) routinely exceed
        // PHP's default 30s execution limit.
        set_time_limit(300);

        $sections = [];
        $seen = [];
        foreach ($claim->legs as $leg) {
            $date = $leg->dep_date?->format('Y-m-d');
            foreach ([['code' => $leg->dep_airport, 'role' => 'departure'], ['code' => $leg->arr_airport, 'role' => 'arrival']] as $side) {
                $code = strtoupper(trim((string) $side['code']));
                if ($code === '') {
                    continue;
                }
                $key = $code.'|'.($date ?? 'all');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $sections[] = [
                    'label' => "Leg {$leg->leg_order} {$side['role']}: {$code}",
                    'code' => $code,
                    'date' => $date,
                    'result' => $liveSearch->search($code, $date, $request->boolean('refresh')),
                ];
            }
        }

        return view('pages.claims.live_search', compact('claim', 'sections'));
    }

    /**
     * Verify flight status from external APIs for a specific claim leg.
     * Displays disruption information from flight data sources.
     */
    public function verifyFlightStatus(Request $request, Claim $claim)
    {
        $this->authorize('view', $claim);
        $claim->load('legs');

        $legId = (int) $request->query('leg_id');
        $leg = $claim->legs->find($legId);

        if (!$leg) {
            return redirect()->route('claims.show', $claim)->with('error', 'Leg not found.');
        }

        $flightVerification = $this->flightStatusService->checkFlight(
            $leg->flight_number,
            $leg->dep_date?->format('Y-m-d'),
            $leg->dep_airport,
            $leg->arr_airport
        );

        return view('pages.claims.verify_flight', compact('claim', 'leg', 'flightVerification'));
    }
}
