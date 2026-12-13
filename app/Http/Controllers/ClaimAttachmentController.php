<?php

namespace App\Http\Controllers;

use App\Models\Claim;
use App\Models\ClaimAttachment;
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

        \App\Models\AuditLog::record('upload_attachment', 'Claim', $claim->id, ['count' => $count]);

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
}
