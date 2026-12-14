<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\ClaimSubmissionDraft;
use App\Services\Claims\AirlineSubmissionDraftService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class ClaimSubmissionDraftController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private AirlineSubmissionDraftService $draftService) {}

    /**
     * Prepare a draft for a human to review and approve. This never
     * contacts the airline — sending stays a manual human action
     * through the airline's own channel.
     */
    public function store(Claim $claim)
    {
        $this->authorize('update', $claim);

        $profile = $this->draftService->profileForClaim($claim);
        if ($profile === null) {
            return redirect()->route('claims.show', $claim)
                ->with('error', 'No airline submission profile matches this claim yet. That airline is not linked in the submission profiles — add/review its profile first.');
        }

        $draft = $this->draftService->createDraft($claim, auth()->user());
        AuditLog::record('create_submission_draft', 'Claim', $claim->id, [
            'draft_id' => $draft->id,
            'profile_id' => $profile->id,
        ]);

        return redirect()->route('claims.show', $claim)
            ->with('success', 'Submission draft prepared. It has NOT been sent to the airline — review it and approve before a person sends it manually.');
    }

    /** Human approval only; approving still does not send anything. */
    public function approve(Claim $claim, ClaimSubmissionDraft $draft)
    {
        $this->authorize('update', $claim);
        abort_unless($draft->claim_id === $claim->id, 404);

        if (! $draft->isApproved()) {
            $draft->update([
                'status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);
            AuditLog::record('approve_submission_draft', 'Claim', $claim->id, ['draft_id' => $draft->id]);
        }

        return redirect()->route('claims.show', $claim)
            ->with('success', 'Draft approved for human sending. The tool has not contacted the airline — a person must still send it via the recorded channel.');
    }
}
