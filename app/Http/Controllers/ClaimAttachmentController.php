<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\ClaimAttachment;
use App\Models\ClaimLeg;
use App\Services\Attachments\AttachmentProcessingService;
use App\Services\Attachments\BoardingPassExtractor;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ClaimAttachmentController extends Controller
{
    use AuthorizesRequests;

    public function store(Request $request, Claim $claim)
    {
        $this->authorize('update', $claim);

        $request->validate([
            'attachments' => 'required|array|min:1',
            'attachments.*' => 'file|mimes:pdf,png,jpg,jpeg,webp|max:10240',
            'title' => 'nullable|string|max:255',
            'category' => 'nullable|in:evidence,screenshot,document,other',
        ]);

        $count = 0;
        foreach ($request->file('attachments', []) as $file) {
            $storedName = Str::uuid().'.'.$file->getClientOriginalExtension();
            $path = $file->storeAs("claims/{$claim->id}", $storedName, 'local');

            $claim->attachments()->create([
                'user_id' => $request->user()?->id,
                'title' => $request->input('title'),
                'file_name' => $file->getClientOriginalName(),
                'file_path' => $path,
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getRealPath()) ?: null,
                'category' => $request->input('category', 'evidence'),
            ]);
            $count++;
        }

        AuditLog::record('upload_attachment', 'Claim', $claim->id, ['count' => $count]);

        return redirect()->route('claims.show', $claim)->with('success', "{$count} attachment(s) uploaded.");
    }

    public function download(Claim $claim, ClaimAttachment $attachment)
    {
        $this->authorize('view', $claim);
        abort_unless($attachment->claim_id === $claim->id, 404);
        abort_unless(Storage::disk('local')->exists($attachment->file_path), 404);

        return Storage::disk('local')->download($attachment->file_path, $attachment->file_name);
    }

    public function destroy(Claim $claim, ClaimAttachment $attachment)
    {
        $this->authorize('update', $claim);
        abort_unless($attachment->claim_id === $claim->id, 404);

        Storage::disk('local')->delete($attachment->file_path);
        $attachment->delete();

        return redirect()->route('claims.show', $claim)->with('success', 'Attachment removed.');
    }

    /**
     * Run boarding-pass extraction (BCBP barcode + vision) on this file.
     */
    public function extractBoardingPass(Request $request, Claim $claim, ClaimAttachment $attachment, BoardingPassExtractor $extractor)
    {
        $this->authorize('update', $claim);
        abort_unless($attachment->claim_id === $claim->id, 404);

        set_time_limit(600);
        $result = $extractor->processAttachment($attachment);

        AuditLog::record('extract_boarding_pass', 'Claim', $claim->id, [
            'attachment_id' => $attachment->id,
            'status' => $result['status'],
            'legs' => count($result['legs']),
        ]);

        if ($result['legs'] !== []) {
            return redirect()->route('claims.show', $claim)
                ->with('success', 'Extracted '.count($result['legs']).' flight leg(s) from this boarding pass — review the extracted fields below before applying.');
        }

        return redirect()->route('claims.show', $claim)
            ->with('error', 'No boarding-pass fields could be extracted: '.($result['error'] ?? 'unknown error'));
    }

    /**
     * Run the local-first OCR + PII pipeline on this attachment. Bounded
     * and synchronous for now (queued jobs are a later step); external OCR
     * runs only when OCR_PROVIDER=nvidia is explicitly configured.
     */
    public function processOcr(Request $request, Claim $claim, ClaimAttachment $attachment, AttachmentProcessingService $processing)
    {
        $this->authorize('update', $claim);
        abort_unless($attachment->claim_id === $claim->id, 404);

        set_time_limit(300);
        $result = $processing->processAttachment($attachment);

        AuditLog::record('process_attachment_ocr', 'Claim', $claim->id, [
            'attachment_id' => $attachment->id,
            'status' => $result['status'],
        ]);

        if ($result['status'] === 'completed' || $result['status'] === 'partial') {
            $message = $result['status'] === 'completed'
                ? 'OCR completed locally; redacted text is stored separately from the original attachment.'
                : 'OCR completed partially: '.($result['error'] ?? 'see attachment status below.');

            return redirect()->route('claims.show', $claim)->with('success', $message);
        }

        return redirect()->route('claims.show', $claim)
            ->with('error', 'OCR '.$result['status'].': '.($result['error'] ?? 'processing unavailable.'));
    }

    /**
     * Apply human-reviewed extracted fields to the claim (booking details
     * and/or flight legs). Nothing is applied without this explicit action.
     */
    public function applyBoardingPass(Request $request, Claim $claim, ClaimAttachment $attachment)
    {
        $this->authorize('update', $claim);
        abort_unless($attachment->claim_id === $claim->id, 404);

        $validated = $request->validate([
            'apply_booking_details' => 'nullable|boolean',
            'apply_legs' => 'nullable|boolean',
        ]);

        $legs = $attachment->boarding_extracted_data['legs'] ?? [];
        if ($legs === []) {
            return redirect()->route('claims.show', $claim)->with('error', 'Nothing to apply — run extraction first.');
        }

        $applyBooking = $request->boolean('apply_booking_details');
        $applyLegs = $request->boolean('apply_legs');
        if (! $applyBooking && ! $applyLegs) {
            return redirect()->route('claims.show', $claim)->with('error', 'Select what to apply (booking details and/or flight legs).');
        }

        if ($applyBooking) {
            $claimFields = [];
            foreach (['booking_ref', 'passenger_name', 'e_ticket_number'] as $field) {
                foreach ($legs as $leg) {
                    if (! empty($leg[$field])) {
                        $claimFields[$field] = $leg[$field];
                        break;
                    }
                }
            }
            if ($claimFields !== []) {
                $claim->update($claimFields);
            }
        }

        $legsChanged = false;
        if ($applyLegs) {
            $existingLegs = $claim->legs()->orderBy('leg_order')->get();

            foreach (array_slice(array_values($legs), 0, 3) as $i => $extracted) {
                $data = [];
                if (! empty($extracted['flight_number'])) {
                    $data['flight_number'] = $extracted['flight_number'];
                }
                foreach (['dep_airport', 'arr_airport'] as $codeField) {
                    if (! empty($extracted[$codeField]) && preg_match('/^[A-Za-z]{3}$/', (string) $extracted[$codeField])) {
                        $data[$codeField] = strtoupper((string) $extracted[$codeField]);
                    }
                }
                if (! empty($extracted['dep_date']) && Carbon::createFromFormat('Y-m-d', (string) $extracted['dep_date']) !== false) {
                    $data['dep_date'] = $extracted['dep_date'];
                }
                if (! empty($extracted['dep_time']) && preg_match('/^\d{1,2}:\d{2}/', (string) $extracted['dep_time'])) {
                    $data['dep_time'] = substr((string) $extracted['dep_time'], 0, 5);
                }

                if ($data === []) {
                    continue;
                }

                if (isset($existingLegs[$i])) {
                    $leg = $existingLegs[$i];
                    foreach ($data as $key => $value) {
                        $current = $key === 'dep_date' ? $leg->dep_date->format('Y-m-d') : (string) $leg->$key;
                        if ($current !== (string) $value) {
                            $legsChanged = true;
                        }
                    }
                    $leg->update($data);
                } elseif (isset($data['flight_number'], $data['dep_airport'], $data['arr_airport'], $data['dep_date'])) {
                    $data['airline_name'] = $extracted['airline_name'] ?? null;
                    ClaimLeg::create(['claim_id' => $claim->id, 'leg_order' => $i + 1] + $data);
                    $legsChanged = true;
                }
            }
        }

        if ($legsChanged) {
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

        AuditLog::record('apply_boarding_pass', 'Claim', $claim->id, [
            'attachment_id' => $attachment->id,
            'apply_booking_details' => $applyBooking,
            'apply_legs' => $applyLegs,
            'legs_changed' => $legsChanged,
        ]);

        $message = 'Extracted boarding-pass details applied.';
        if ($legsChanged) {
            $message .= ' Flight legs changed — previous EoC/AI results were cleared; please re-run the EoC Assessment.';
        }

        return redirect()->route('claims.show', $claim)->with('success', $message);
    }
}
