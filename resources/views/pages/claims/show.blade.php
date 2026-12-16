@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <div>
            <h2 class="text-2xl font-bold">Claim #{{ $claim->internal_id }}</h2>
            <p class="text-gray-500 text-sm mt-1">
                {{ $claim->jurisdiction }} · {{ ucfirst($claim->claim_type) }} ·
                Status: <span class="font-medium">{{ ucfirst(str_replace('_',' ',$claim->status)) }}</span>
            </p>
        </div>
        <div class="flex gap-3">
            <a href="{{ route('claims.report', $claim) }}" class="bg-indigo-600 text-white py-2 px-4 rounded-md hover:bg-indigo-700 text-sm font-medium">
                📄 Download Report
            </a>
            <form method="POST" action="{{ route('claims.assess', $claim) }}">
                @csrf
                <button type="submit" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 text-sm font-medium">
                    Run EoC Assessment
                </button>
            </form>
            <a href="{{ route('claims.live-search', $claim) }}" class="bg-emerald-600 text-white py-2 px-4 rounded-md hover:bg-emerald-700 text-sm font-medium">
                Live Search Both Airports
            </a>
            <a href="{{ route('claims.edit', $claim) }}" class="bg-gray-600 text-white py-2 px-4 rounded-md hover:bg-gray-700 text-sm font-medium">
                Edit
            </a>
        </div>
    </div>

    @if(session('assessment_result'))
        @php $r = session('assessment_result'); @endphp
        <div class="bg-blue-50 border border-blue-200 rounded-md p-4 mb-6">
            <p class="font-medium text-blue-800">Assessment complete: {{ $r['booking_status'] }} — {{ $r['recommendation'] }}</p>
            <p class="text-sm text-blue-600 mt-1">Affected legs: {{ implode(', ', $r['affected_legs']) ?: 'None' }}</p>
        </div>
    @endif

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800">{{ session('success') }}</p>
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-800">{{ session('error') }}</p>
        </div>
    @endif

    <!-- Booking info -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">Booking Details</h3>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
            <div>
                <span class="text-gray-500">Booking Ref</span>
                <p class="font-medium">{{ $claim->booking_ref ?? '—' }}</p>
            </div>
            @if($claim->passenger_name)
                <div>
                    <span class="text-gray-500">Passenger</span>
                    <p class="font-medium">{{ $claim->passenger_name }}</p>
                </div>
            @endif
            @if($claim->e_ticket_number)
                <div>
                    <span class="text-gray-500">E-Ticket Number</span>
                    <p class="font-medium">{{ $claim->e_ticket_number }}</p>
                </div>
            @endif
            <div>
                <span class="text-gray-500">Refusal Reason</span>
                <p class="font-medium">{{ $claim->refusal_reason ?? '—' }}</p>
            </div>
            <div>
                <span class="text-gray-500">Assigned To</span>
                <p class="font-medium">{{ $claim->assignedAgent?->name ?? 'Unassigned' }}</p>
            </div>
            <div>
                <span class="text-gray-500">Assessed At</span>
                <p class="font-medium">{{ $claim->assessed_at?->format('d/m/Y H:i') ?? 'Not yet' }}</p>
            </div>
        </div>
        @if($claim->assessor_notes)
            <div class="mt-4">
                <span class="text-gray-500 text-sm">Notes</span>
                <p class="text-sm mt-1 whitespace-pre-line">{{ $claim->assessor_notes }}</p>
            </div>
        @endif
    </div>

    <!-- Legs -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">Flight Legs ({{ $claim->legs->count() }})</h3>
        @foreach($claim->legs as $leg)
            <div class="border rounded-lg p-4 mb-4 {{ $leg->eoc_status === 'eoc_confirmed' ? 'border-red-300 bg-red-50' : 'border-gray-200' }}">
                <div class="flex items-center justify-between mb-2">
                    <span class="flex items-center gap-2.5">
                        @php $prefix = preg_match('/^\s*([A-Za-z]{2,3})\d/', (string) $leg->flight_number, $m) ? strtoupper($m[1]) : '—'; @endphp
                        <span class="inline-flex items-center justify-center w-9 h-9 rounded-full bg-gradient-to-br from-blue-600 to-sky-500 text-white text-[11px] font-bold shadow-sm shrink-0" title="{{ $leg->airline_name ?? 'Operating airline' }}">{{ $prefix }}</span>
                        <span class="font-medium">Leg {{ $leg->leg_order }}: {{ $leg->flight_number }}</span>
                    </span>
                    <span class="text-sm text-gray-500">{{ $leg->airline_name ?? '—' }}</span>
                </div>
                <div class="grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                    <div>
                        <span class="text-gray-500">Route</span>
                        <p class="font-medium">{{ $leg->dep_airport }} → {{ $leg->arr_airport }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Date</span>
                        <p class="font-medium">{{ $leg->dep_date->format('d/m/Y') }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Dep Time</span>
                        <p class="font-medium">{{ $leg->dep_time ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Arr Time</span>
                        <p class="font-medium">{{ $leg->arr_time ?? '—' }}</p>
                    </div>
                    <div>
                        <span class="text-gray-500">Delay</span>
                        <p class="font-medium">{{ $leg->delay_minutes !== null ? $leg->delay_minutes . ' min' : '—' }}</p>
                    </div>
                </div>

                <!-- Flight Verification Status -->
                @php $flightVerification = $flightVerifications[$leg->id] ?? null; @endphp
                @if($flightVerification)
                    <div class="mt-3 pt-3 border-t border-gray-200">
                        <div class="flex items-center gap-2">
                            <span class="text-xs font-medium px-2 py-0.5 rounded {{ $flightVerification['is_disrupted'] ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800' }}">
                                @if($flightVerification['is_disrupted'])
                                    🔍 Disruption Found: {{ $flightVerification['status'] }}
                                @else
                                    ✅ No Disruption Detected
                                @endif
                            </span>
                            @if($flightVerification['is_disrupted'] && $flightVerification['delay_minutes'] > 0)
                                <span class="text-xs text-gray-600">{{ $flightVerification['delay_minutes'] }}min delay</span>
                            @endif
                            @if($flightVerification['source'] ?? null)
                                <span class="text-xs text-gray-400">via {{ $flightVerification['source'] }}</span>
                            @endif
                        </div>
                        @if($flightVerification['is_disrupted'] && request('show_flight_details') == $leg->id)
                            <div class="mt-2 text-xs text-gray-600">
                                <p>Sched. {{ \Carbon\Carbon::parse($flightVerification['scheduled_departure'])->format('H:i') ?? '—' }} → {{ \Carbon\Carbon::parse($flightVerification['scheduled_arrival'])->format('H:i') ?? '—' }}</p>
                                <p>Act.  {{ \Carbon\Carbon::parse($flightVerification['actual_departure'])->format('H:i') ?? '—' }} → {{ \Carbon\Carbon::parse($flightVerification['actual_arrival'])->format('H:i') ?? '—' }}</p>
                            </div>
                        @endif
                        <a href="{{ route('claims.verify-flight', $claim, ['leg_id' => $leg->id]) }}" class="text-xs text-blue-600 underline cursor-pointer hover:text-blue-800 mt-2 inline-block">🔍 Verify flight status</a>
                    </div>
                @endif
                @if($leg->eoc_status)
                    <div class="mt-3 pt-3 border-t border-gray-200">
                        <span class="text-sm font-medium {{ $leg->eoc_status === 'eoc_confirmed' ? 'text-red-600' : 'text-green-600' }}">
                            {{ $leg->eoc_status === 'eoc_confirmed' ? '🔴 EoC Confirmed' : '🟢 No EoC' }}
                        </span>
                        <p class="text-sm text-gray-600 mt-1">{{ $leg->eoc_message }}</p>
                        @if($leg->eocEvent)
                            <p class="text-xs text-gray-400 mt-1">
                                {{ $leg->dep_airport }} source: <a href="{{ $leg->eocEvent->source_url }}" target="_blank" class="text-blue-500 hover:underline">{{ $leg->eocEvent->source_name ?? 'Link' }}</a>
                                ({{ ucfirst(str_replace('_',' ',$leg->eocEvent->grade)) }})
                            </p>
                        @endif
                        @if($leg->arrEocEvent)
                            <p class="text-xs text-gray-400 mt-1">
                                {{ $leg->arr_airport }} source: <a href="{{ $leg->arrEocEvent->source_url }}" target="_blank" class="text-blue-500 hover:underline">{{ $leg->arrEocEvent->source_name ?? 'Link' }}</a>
                                ({{ ucfirst(str_replace('_',' ',$leg->arrEocEvent->grade)) }})
                            </p>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach
    </div>

    <!-- Evidence attachments -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-2">Evidence Attachments ({{ $claim->attachments->count() }})</h3>
        <p class="text-sm text-gray-500 mb-4">Upload PDFs and screenshots (flight-status screens, airline emails, boarding passes&hellip;). The assessor can download them when reviewing this claim. Max 10MB per file.</p>

        @if($errors->any())
            <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-4">
                <ul class="text-red-700 text-sm">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('claims.attachments.store', $claim) }}" enctype="multipart/form-data" class="flex flex-wrap gap-3 items-end mb-4">
            @csrf
            <div>
                <label class="block text-sm text-gray-500 mb-1">Files (PDF / PNG / JPG / WEBP)</label>
                <input type="file" name="attachments[]" multiple required accept=".pdf,.png,.jpg,.jpeg,.webp" class="px-3 py-2 border border-gray-300 rounded-md text-sm">
            </div>
            <div>
                <label class="block text-sm text-gray-500 mb-1">Title (optional)</label>
                <input type="text" name="title" class="px-3 py-2 border border-gray-300 rounded-md text-sm" placeholder="e.g. Airline email screenshot">
            </div>
            <div>
                <label class="block text-sm text-gray-500 mb-1">Category</label>
                <select name="category" class="px-3 py-2 border border-gray-300 rounded-md text-sm">
                    <option value="evidence">Evidence</option>
                    <option value="screenshot">Screenshot</option>
                    <option value="document">Document</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <button type="submit" class="bg-blue-600 text-white py-2 px-4 rounded-md hover:bg-blue-700 text-sm font-medium">Upload Evidence</button>
        </form>

        <ul>
            @forelse($claim->attachments as $attachment)
                <li class="flex items-start justify-between gap-3 border border-gray-200 rounded-lg p-3 mb-2">
                    <div>
                        <a href="{{ route('claims.attachments.download', [$claim, $attachment]) }}" class="text-blue-600 hover:underline font-medium">{{ $attachment->file_name }}</a>
                        <span class="ml-2 px-2 py-0.5 rounded text-xs bg-gray-100 text-gray-600">{{ $attachment->category }}</span>
                        @if($attachment->title)
                            <p class="text-sm text-gray-700 mt-1">{{ $attachment->title }}</p>
                        @endif
                        <p class="text-xs text-gray-500 mt-1">
                            {{ number_format($attachment->file_size / 1024, 1) }} KB · uploaded {{ $attachment->created_at->format('d/m/Y H:i') }} by {{ $attachment->uploader?->name ?? '—' }}
                            @if($attachment->sha256) · SHA-256 {{ substr($attachment->sha256, 0, 12) }}&hellip; @endif
                        </p>
                        @if($attachment->boarding_status)
                            <p class="text-xs text-gray-600 mt-2">
                                Boarding pass extraction: <strong>{{ $attachment->boarding_status }}</strong>
                                @if($attachment->boarding_processed_at)· {{ $attachment->boarding_processed_at->format('d/m/Y H:i') }}@endif
                            </p>
                            @if($attachment->boarding_status === 'error' && $attachment->boarding_error)
                                <p class="text-xs text-red-600 mt-1">{{ $attachment->boarding_error }}</p>
                            @endif
                        @endif
                        <p class="text-xs text-gray-600 mt-2">
                            OCR:
                            @if(!$attachment->ocr_processed_at) Not processed
                            @elseif($attachment->ocr_text && str_starts_with((string) $attachment->ocr_model, 'local-')) Completed locally
                            @elseif($attachment->ocr_text) Completed
                            @elseif($attachment->ocr_error && str_contains($attachment->ocr_error, 'unavailable')) Processing unavailable
                            @elseif($attachment->ocr_error && str_contains($attachment->ocr_error, 'disabled')) Disabled
                            @else Failed @endif
                            @if($attachment->ocr_processed_at)· {{ $attachment->ocr_processed_at->format('d/m/Y H:i') }}@endif
                        </p>
                        @if($attachment->ocr_error)
                            <p class="text-xs text-red-600 mt-1">{{ $attachment->ocr_error }}</p>
                        @endif
                        @if($attachment->ocr_text_redacted)
                            <p class="text-xs text-gray-700 mt-1"><span class="text-gray-400">Redacted OCR text:</span> {{ \Illuminate\Support\Str::limit($attachment->ocr_text_redacted, 300) }}</p>
                        @elseif($attachment->ocr_text)
                            <p class="text-xs text-amber-600 mt-1">OCR text withheld — PII redaction has not completed.</p>
                        @endif
                        @foreach($attachment->boarding_extracted_data['legs'] ?? [] as $idx => $xleg)
                            <p class="text-xs text-gray-700 mt-1">
                                <strong>Extracted leg {{ $idx + 1 }}:</strong>
                                {{ $xleg['passenger_name'] ?? '—' }} · {{ $xleg['flight_number'] ?? '—' }} ·
                                {{ $xleg['dep_airport'] ?? '—' }} → {{ $xleg['arr_airport'] ?? '—' }} ·
                                {{ $xleg['dep_date'] ?? '—' }}@if(!empty($xleg['dep_time'])) {{ $xleg['dep_time'] }}@endif
                                <br>Booking ref: {{ $xleg['booking_ref'] ?? '—' }} · E-ticket: {{ $xleg['e_ticket_number'] ?? '—' }} · Seat: {{ $xleg['seat'] ?? '—' }}
                                @if(!empty($xleg['sources']))
                                    <br><span class="text-gray-400">Sources: @foreach($xleg['sources'] as $sField => $sSource){{ $sField }}={{ $sSource }} @endforeach</span>
                                @endif
                                @if(!empty($xleg['needs_review']))
                                    <br><span class="text-amber-600">Needs review (OCR-derived fields)</span>
                                @endif
                            </p>
                        @endforeach
                        @can('update', $claim)
                            <div class="flex flex-wrap items-center gap-3 mt-2">
                                <form method="POST" action="{{ route('claims.attachments.process-ocr', [$claim, $attachment]) }}">
                                    @csrf
                                    <button type="submit" class="text-xs bg-blue-600 text-white px-2 py-1 rounded hover:bg-blue-700">{{ $attachment->ocr_processed_at ? 'Re-process OCR (local)' : 'Process OCR (local)' }}</button>
                                </form>
                                <form method="POST" action="{{ route('claims.attachments.extract-boarding-pass', [$claim, $attachment]) }}">
                                    @csrf
                                    <button type="submit" class="text-xs bg-purple-600 text-white px-2 py-1 rounded hover:bg-purple-700">{{ $attachment->boarding_status ? 'Re-extract Boarding Pass' : 'Extract Boarding Pass' }}</button>
                                </form>
                                @if(!empty($attachment->boarding_extracted_data['legs']))
                                    <form method="POST" action="{{ route('claims.attachments.apply-boarding-pass', [$claim, $attachment]) }}" class="flex flex-wrap items-center gap-2">
                                        @csrf
                                        <label class="text-xs text-gray-600"><input type="checkbox" name="apply_booking_details" value="1" checked> Booking details</label>
                                        <label class="text-xs text-gray-600"><input type="checkbox" name="apply_legs" value="1" checked> Flight legs</label>
                                        <button type="submit" class="text-xs bg-emerald-600 text-white px-2 py-1 rounded hover:bg-emerald-700">Apply Extracted to Claim</button>
                                    </form>
                                @endif
                            </div>
                        @endcan
                    </div>
                    @can('update', $claim)
                        <form method="POST" action="{{ route('claims.attachments.destroy', [$claim, $attachment]) }}" onsubmit="return confirm('Delete this attachment?')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-sm text-red-600 hover:text-red-800">Delete</button>
                        </form>
                    @endcan
                </li>
            @empty
                <li class="text-sm text-gray-500">No attachments yet.</li>
            @endforelse
        </ul>
    </div>

    <!-- Airline submission draft: prepared by the tool, sent manually by a human -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-2">Airline Submission Draft</h3>
        <p class="text-sm text-gray-500 mb-4">The tool prepares a draft using the airline's recorded channel. <span class="font-medium text-red-600">Nothing is ever sent by the tool</span> — a person reviews, approves, then sends it manually via email/webform.</p>

        @if($submissionProfile ?? null)
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm mb-4">
                <div>
                    <span class="text-gray-500">Airline</span>
                    <p class="font-medium">{{ $submissionProfile->airline?->name ?? $submissionProfile->airline_name_bare ?? $submissionProfile->airline_name_raw }}{{ $submissionProfile->iata_code ? ' ('.$submissionProfile->iata_code.')' : '' }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Channel (human sends)</span>
                    <p class="font-medium">{{ $submissionProfile->methodLabel() }}</p>
                </div>
                <div>
                    <span class="text-gray-500">PNR / Ticket</span>
                    <p class="font-medium">{{ $submissionProfile->requires_pnr ? 'PNR mandatory' : 'PNR not flagged' }} · {{ $submissionProfile->requires_ticket ? 'Ticket mandatory' : 'Ticket not flagged' }}</p>
                </div>
                <div>
                    <span class="text-gray-500">Destination</span>
                    <p class="font-medium break-all">
                        @if($submissionProfile->submission_method === 'email' && $submissionProfile->main_email)
                            <a href="mailto:{{ $submissionProfile->main_email }}" class="text-blue-600 hover:underline">{{ $submissionProfile->main_email }}</a>
                        @elseif($submissionProfile->webform_url)
                            <a href="{{ $submissionProfile->webform_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ \Illuminate\Support\Str::limit($submissionProfile->webform_url, 48) }}</a>
                        @elseif($submissionProfile->submission_link)
                            {{ \Illuminate\Support\Str::limit($submissionProfile->submission_link, 80) }}
                        @else
                            —
                        @endif
                    </p>
                </div>
            </div>
            @if($submissionProfile->requirements)
                <p class="text-sm text-gray-600 mb-4"><span class="text-gray-500">Airline requirements:</span> {{ $submissionProfile->requirements }}</p>
            @endif
            @if($submissionProfile->other_links)
                <p class="text-sm text-gray-600 mb-4"><span class="text-gray-500">Other links / fallback:</span> {{ \Illuminate\Support\Str::limit($submissionProfile->other_links, 300) }}</p>
            @endif

            @can('update', $claim)
                <form method="POST" action="{{ route('claims.submission-draft.store', $claim) }}" class="mb-4">
                    @csrf
                    <button type="submit" class="bg-indigo-600 text-white py-2 px-4 rounded-md hover:bg-indigo-700 text-sm font-medium">Prepare Submission Draft</button>
                </form>
            @endcan
        @else
            <p class="text-sm text-amber-700 bg-amber-50 border border-amber-200 rounded-md p-3">No submission profile matches this claim's airline yet (matched by airline name or flight-number prefix). Profiles awaiting review are seeded from the Airline DB.</p>
        @endif

        @php $latestDraft = $claim->submissionDrafts->first(); @endphp
        @if($latestDraft)
            <div class="border rounded-lg p-4 text-gray-800 {{ $latestDraft->isApproved() ? 'border-green-300 bg-green-50' : 'border-yellow-300 bg-yellow-50' }}">
                <div class="flex items-center justify-between mb-2">
                    <span class="font-medium" style="color:#1f2937">
                        {{ $latestDraft->isApproved() ? '✅ Approved for human sending' : '✏️ Draft — awaiting approval' }}
                        <span class="text-xs font-normal text-gray-500">(not sent)</span>
                    </span>
                    <span class="text-xs text-gray-500">via {{ $latestDraft->channel_snapshot }}</span>
                </div>
                <p class="text-xs text-gray-500 mb-3">
                    Prepared by {{ $latestDraft->preparedBy?->name ?? '—' }} · {{ $latestDraft->created_at->format('d/m/Y H:i') }}
                    @if($latestDraft->isApproved()) · Approved by {{ $latestDraft->approvedBy?->name ?? '—' }} · {{ $latestDraft->approved_at?->format('d/m/Y H:i') }} @endif
                </p>
                <p class="text-sm"><span class="text-gray-500">Subject:</span> <span class="font-medium">{{ $latestDraft->subject }}</span></p>
                <pre class="text-sm whitespace-pre-wrap bg-white border border-gray-200 rounded-md p-3 mt-2">{{ $latestDraft->body }}</pre>
                @if(!$latestDraft->isApproved())
                    @can('update', $claim)
                        <form method="POST" action="{{ route('claims.submission-draft.approve', [$claim, $latestDraft]) }}" class="mt-3">
                            @csrf
                            <button type="submit" class="bg-green-600 text-white py-2 px-4 rounded-md hover:bg-green-700 text-sm font-medium" onclick="return confirm('Approve this draft? It will still NOT be sent automatically — a person sends it manually afterwards.')">Approve Draft (still not sent)</button>
                        </form>
                    @endcan
                @else
                    <p class="text-sm text-green-800 mt-3">Approved. A person now sends this manually via: <span class="font-medium">{{ $latestDraft->channel_snapshot }}</span></p>
                @endif
            </div>
        @endif
    </div>

    <!-- AI Assistants -->
    <div class="bg-white rounded-lg shadow p-6 mb-6">
        <h3 class="font-semibold text-lg mb-4">AI Assistants</h3>
        @if(!empty($aiReport) && ($aiReport['triage'] || $aiReport['checker']))
            <div class="border border-indigo-200 bg-indigo-50 rounded-lg p-4 mb-4 text-sm space-y-2">
                <p class="font-semibold text-indigo-900">Findings Report</p>
                @foreach($aiReport['airports'] as $airport)
                    <p>
                        <span class="text-gray-500">Leg {{ $airport['leg_order'] }} {{ $airport['dep_code'] }} (departure):</span>
                        @if($airport['dep_event'])
                            <span class="text-red-700">{{ $airport['dep_event']['description'] }}</span>
                            <span class="text-gray-500">({{ $airport['dep_event']['start_date'] }}@if($airport['dep_event']['end_date'] && $airport['dep_event']['end_date'] !== $airport['dep_event']['start_date']) – {{ $airport['dep_event']['end_date'] }}@endif{{ $airport['dep_event']['source_name'] ? ' · '.$airport['dep_event']['source_name'] : '' }})</span>
                        @else
                            <span class="text-green-700">No EoC event found</span>
                        @endif
                    </p>
                    <p>
                        <span class="text-gray-500">Leg {{ $airport['leg_order'] }} {{ $airport['arr_code'] }} (arrival):</span>
                        @if($airport['arr_event'])
                            <span class="text-red-700">{{ $airport['arr_event']['description'] }}</span>
                            <span class="text-gray-500">({{ $airport['arr_event']['start_date'] }}@if($airport['arr_event']['end_date'] && $airport['arr_event']['end_date'] !== $airport['arr_event']['start_date']) – {{ $airport['arr_event']['end_date'] }}@endif{{ $airport['arr_event']['source_name'] ? ' · '.$airport['arr_event']['source_name'] : '' }})</span>
                        @else
                            <span class="text-green-700">No EoC event found</span>
                        @endif
                    </p>
                @endforeach
                @if($aiReport['triage'])
                    <p>
                        <span class="text-gray-500">Perplexity:</span>
                        {{ ucfirst($aiReport['triage']['category'] ?? '—') }}
                        · attribution {{ $aiReport['triage']['attribution'] !== null ? number_format($aiReport['triage']['attribution'] * 100, 1).'%' : '—' }}
                        · evidence {{ $aiReport['triage']['evidence'] !== null ? rtrim(rtrim(number_format($aiReport['triage']['evidence'], 1), '0'), '.') : '—' }}
                    </p>
                @endif
                @if($aiReport['checker'])
                    <p>
                        <span class="text-gray-500">EoC checker:</span>
                        {{ $aiReport['checker']['status'] === 'eoc_confirmed' ? 'EoC Confirmed' : 'No EoC' }}
                        · {{ $aiReport['checker']['recommendation'] ?? '—' }}
                        @if($aiReport['checker']['assessed_at'])<span class="text-gray-500">({{ $aiReport['checker']['assessed_at'] }})</span>@endif
                    </p>
                @endif
            </div>
        @endif
        @if($claim->ai_triage)
            <div class="text-sm space-y-2 mb-4">
                <p><span class="text-gray-500">Category:</span> <span class="font-medium">{{ ucfirst($claim->ai_triage['category'] ?? '—') }}</span></p>
                <p><span class="text-gray-500">Suggestion:</span> {{ $claim->ai_triage['suggestion'] ?? '—' }}</p>
                <p><span class="text-gray-500">Confidence:</span> {{ number_format(($claim->ai_triage['answers']['airline_attributable']['noul'] ?? 0) * 100, 1) }}%</p>
                @if(!empty($claim->ai_triage['safety_warning']) || ($claim->ai_triage['safety']['user_safety'] ?? null) === 'unsafe' || ($claim->ai_triage['safety']['response_safety'] ?? null) === 'unsafe')
                    <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded px-2 py-1">
                        {{ $claim->ai_triage['safety_warning'] ?? '⚠️ Safety Guard flagged this triage result. It is kept for internal review — please verify it before relying on or sharing it.' }}
                    </p>
                @endif
            </div>
        @endif
        @if($claim->ai_research)
            <div class="text-sm space-y-2">
                <p class="font-medium">Research Results</p>
                @if(!empty($claim->ai_research['safety_warning']) || ($claim->ai_research['safety']['user_safety'] ?? null) === 'unsafe' || ($claim->ai_research['safety']['response_safety'] ?? null) === 'unsafe')
                    <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded px-2 py-1">
                        {{ $claim->ai_research['safety_warning'] ?? '⚠️ Safety Guard flagged these research results. They are kept for internal review — please verify them before relying on or sharing them.' }}
                    </p>
                @endif
                @foreach($claim->ai_research['results'] ?? [] as $r)
                    <p class="text-gray-700">{{ $r['content'] ?? $r['snippet'] ?? '' }}</p>
                @endforeach
            </div>
        @endif
        @can('update', $claim)
            <div class="flex gap-3 mt-4">
                <form method="POST" action="{{ route('claims.ai-triage', $claim) }}">
                    @csrf
                    <button type="submit" class="bg-purple-600 text-white py-2 px-4 rounded-md hover:bg-purple-700 text-sm font-medium">Run AI Triage</button>
                </form>
                <form method="POST" action="{{ route('claims.ai-research', $claim) }}">
                    @csrf
                    <button type="submit" class="bg-purple-600 text-white py-2 px-4 rounded-md hover:bg-purple-700 text-sm font-medium">Run AI Research</button>
                </form>
            </div>
        @endcan
    </div>

    <!-- EoC Summary -->
    @if($claim->eoc_status)
        <div class="bg-white rounded-lg shadow p-6 mb-6">
            <h3 class="font-semibold text-lg mb-4">EoC Assessment Summary</h3>
            <div class="grid grid-cols-2 gap-4 text-sm">
                <div>
                    <span class="text-gray-500">Booking Status</span>
                    <p class="font-medium {{ $claim->eoc_status === 'eoc_confirmed' ? 'text-red-600' : 'text-green-600' }}">
                        {{ $claim->eoc_status === 'eoc_confirmed' ? 'EoC Confirmed' : 'No EoC' }}
                    </p>
                </div>
                <div>
                    <span class="text-gray-500">Recommendation</span>
                    <p class="font-medium">{{ $claim->eoc_recommendation ?? '—' }}</p>
                </div>
            </div>

            <!-- Override form (Admin only) -->
            @if(auth()->user()->isAdmin())
                <div class="mt-4 pt-4 border-t border-gray-200">
                    <form method="POST" action="{{ route('claims.override', $claim) }}" class="flex gap-3 items-end">
                        @csrf
                        <div>
                            <label class="block text-sm text-gray-500 mb-1">Override Recommendation</label>
                            <select name="new_recommendation" class="px-3 py-2 border border-gray-300 rounded-md text-sm">
                                <option value="Pursue">Pursue</option>
                                <option value="Hold for Review">Hold for Review</option>
                                <option value="Recommend Closure">Recommend Closure</option>
                                <option value="Insufficient Evidence">Insufficient Evidence</option>
                            </select>
                        </div>
                        <div class="flex-1">
                            <label class="block text-sm text-gray-500 mb-1">Reason (min 10 chars)</label>
                            <input type="text" name="reason" required minlength="10" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">
                        </div>
                        <button type="submit" class="bg-yellow-600 text-white py-2 px-4 rounded-md hover:bg-yellow-700 text-sm font-medium">
                            Override
                        </button>
                    </form>
                </div>
            @endif
        </div>
    @endif
</div>
@endsection
