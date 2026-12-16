@extends('layouts.app')

@php
use App\Models\CourtDecision;
use App\Models\CourtSource;
@endphp

@section('content')
<div class="max-w-4xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
        <h2 class="text-2xl font-bold">Court Decisions</h2>
        <a href="{{ route('court_decisions.database') }}" class="inline-flex items-center gap-2 bg-slate-800 hover:bg-slate-700 text-white px-4 py-2 rounded text-sm">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3c4.97 0 9 1.34 9 3s-4.03 3-9 3-9-1.34-9-3 4.03-3 9-3Zm9 3v12c0 1.66-4.03 3-9 3s-9-1.34-9-3V6m0 6c0 1.66-4.03 3-9 3s-9-1.34-9-3"/></svg>
            Manage Court Database ({{ CourtDecision::count() }})
        </a>
    </div>

    <p class="text-sm text-gray-600 mb-4">
        Search the EC261/UK261 database and discover court decisions from registered court sources.
        Enable "AI Search" to find unverified decisions via live search (results come from external court websites).
    </p>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-700 text-sm">{{ session('success') }}</p>
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm">{{ session('error') }}</p>
        </div>
    @endif

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm font-medium mb-1">Please fix the following:</p>
            <ul class="list-disc list-inside text-red-700 text-sm">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Quick Add Court Source Section --}}
    <div class="bg-white p-6 rounded shadow mb-6">
        <h3 class="font-semibold text-gray-800 mb-3">Quick Add Court Source</h3>
        <p class="text-sm text-gray-500 mb-3">
            Enter a court website URL (e.g., <code>judiciary.uk</code> or <code>https://www.judiciary.uk/judgments</code>) to quickly search for aviation cases on that site.
        </p>
        <form method="POST" action="{{ route('court_source.quick_add') }}" class="flex flex-wrap gap-3 items-end">
            @csrf
            <input type="text" name="url" placeholder="Enter court domain or full URL..." class="flex-1 px-3 py-2 border rounded focus:ring-2 focus:ring-blue-500" required>
            <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white px-4 py-2 rounded">
                Add & Search
            </button>
        </form>
    </div>

    <form method="GET" action="{{ route('search.cases') }}" class="bg-white p-6 rounded shadow mb-6 flex flex-wrap gap-4 items-end">
        <input type="text" name="q" value="{{ $queryText ?? '' }}" placeholder="Search case name, citation, principle, or court..." class="flex-1 px-3 py-2 border rounded">
        <select name="jurisdiction" class="px-3 py-2 border rounded">
            <option value="">All jurisdictions</option>
            @foreach(['EC261', 'UK261', 'Both'] as $j)
                <option value="{{ $j }}" {{ ($jurisdiction ?? '') === $j ? 'selected' : '' }}>{{ $j === 'Both' ? 'EC261 + UK261' : $j }}</option>
            @endforeach
        </select>
        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="live_search" value="1" {{ (request('live_search') ?? '') === '1' ? 'checked' : '' }}>
            <span>AI Search</span>
        </label>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search</button>
    </form>

    @if($queryText)
        @if($liveResults)
            <div class="bg-gray-50 border border-gray-200 rounded-lg p-4 mb-6">
                <h3 class="font-semibold text-gray-800 mb-3">Live Search Results</h3>

                @if(!empty($liveResults['error']))
                    <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded px-3 py-2 mb-3">{{ $liveResults['error'] }}</p>
                @endif

                @if(!empty($liveResults['decisions']))
                    <p class="text-sm text-gray-600 mb-3">
                        Found {{ count($liveResults['decisions']) }} court decision{{ count($liveResults['decisions']) > 1 ? 's' : '' }} from {{ $liveResults['query'] }}.
                        Results are unverified and sourced from external court websites.
                    </p>

                    <div class="space-y-3">
                        @foreach($liveResults['decisions'] as $decision)
                            @php
                                $candidate = $decision['candidate'];
                                $isCourtDecision = $decision['is_court_decision_prob'] > 0.8;
                                // The save form must satisfy store() validation:
                                // jurisdiction must be EC261/UK261/Both (the
                                // decider can return 'other' or null), and a
                                // decision_date + principle are required.
                                $saveJurisdiction = in_array($decision['jurisdiction'] ?? null, ['EC261', 'UK261', 'Both'], true)
                                    ? $decision['jurisdiction']
                                    : (in_array($jurisdiction ?? null, ['EC261', 'UK261', 'Both'], true) ? $jurisdiction : 'EC261');
                                $saveDate = ($candidate['date'] ?? null) ?: date('Y-m-d');
                                $savePrinciple = $candidate['snippet'] ?? ($candidate['title'] ?? '');
                            @endphp
                            <div class="bg-white border border-gray-200 rounded p-4">
                                <div class="flex items-start justify-between gap-4">
                                    <div class="flex-1">
                                        <h4 class="font-medium text-gray-900">
                                            @if(!empty($candidate['url']))
                                                <a href="{{ $candidate['url'] }}" target="_blank" rel="noopener" class="hover:underline">{{ $candidate['title'] ?? 'Untitled' }}</a>
                                            @else
                                                {{ $candidate['title'] ?? 'Untitled' }}
                                            @endif
                                        </h4>
                                        <p class="text-sm text-gray-600 mt-1">
                                            @if(!empty($candidate['url']))
                                                <a href="{{ $candidate['url'] }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ $candidate['source'] ?? 'Unknown source' }}</a>
                                            @else
                                                {{ $candidate['source'] ?? 'Unknown source' }}
                                            @endif
                                            @if($candidate['date'] ?? null)
                                                · {{ $candidate['date'] }}
                                            @endif
                                            @if(!empty($candidate['court_source']))
                                                · Court: {{ $candidate['court_source'] }}
                                            @endif
                                        </p>
                                        @if(isset($candidate['snippet']))
                                            <p class="mt-2 text-sm text-gray-700">{{ Str::limit($candidate['snippet'], 150) }}</p>
                                        @endif
                                    </div>
                                    <form method="POST" action="{{ route('court_decision.store') }}" class="flex-shrink-0">
                                        @csrf
                                        <input type="hidden" name="case_name" value="{{ $candidate['title'] ?? '' }}">
                                        <input type="hidden" name="court" value="{{ $candidate['court_source'] ?? 'Unknown Court' }}">
                                        <input type="hidden" name="source_url" value="{{ $candidate['url'] ?? '' }}">
                                        <input type="hidden" name="source_name" value="{{ $candidate['source'] ?? '' }}">
                                        <input type="hidden" name="jurisdiction" value="{{ $saveJurisdiction }}">
                                        <input type="hidden" name="decision_date" value="{{ $saveDate }}">
                                        <input type="hidden" name="principle" value="{{ $savePrinciple }}">
                                        <input type="hidden" name="summary" value="{{ $candidate['snippet'] ?? '' }}">
                                        <input type="hidden" name="is_verified" value="0">
                                        <input type="hidden" name="return_q" value="{{ $queryText }}">
                                        <input type="hidden" name="return_jurisdiction" value="{{ $jurisdiction }}">
                                        <button type="submit" class="bg-green-600 hover:bg-green-700 text-white px-3 py-1.5 rounded text-sm">
                                            Add to Database
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-gray-500 py-4">No court decision results found. Try searching without "AI Search" mode or add more court sources below.</p>
                @endif
            </div>
        @endif

        @if(!empty($courtSources))
            <div class="bg-gray-50 border border-gray-200 rounded-lg p-4 mb-6">
                <h3 class="font-semibold text-gray-800 mb-3">Registered Court Sources</h3>
                <p class="text-sm text-gray-600 mb-3">
                    Found {{ count($courtSources) }} active court source{{ count($courtSources) > 1 ? 's' : '' }} for your jurisdiction.
                </p>

                <div class="flex flex-wrap gap-2 text-sm">
                    @foreach($courtSources as $source)
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded bg-blue-100 text-blue-800">
                            {{ $source->court_name }}
                            @if($source->jurisdiction)
                                <span class="text-xs opacity-60">({{ $source->jurisdiction }})</span>
                            @endif
                        </span>
                    @endforeach
                </div>
            </div>
        @endif

        @if(!empty($courtSources))
            <form method="POST" action="{{ route('court_source.store') }}" class="bg-white p-6 rounded shadow mb-6">
                @csrf
                <h3 class="font-semibold text-gray-800 mb-3">Add New Court Source</h3>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Court Name</label>
                        <input type="text" name="court_name" placeholder="e.g. UK Civil Aviation Tribunal" class="w-full px-3 py-2 border rounded">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Jurisdiction</label>
                        <select name="jurisdiction">
                            <option value="">Default</option>
                            <option value="EC261">EC261</option>
                            <option value="UK261">UK261</option>
                            <option value="Both">Both</option>
                        </select>
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs font-medium text-gray-500 mb-1">Website Domain</label>
                        <input type="text" name="domain" placeholder="e.g. cat.cornwall.gov.uk" class="w-full px-3 py-2 border rounded">
                    </div>
                    <div class="hidden md:block md:self-end">
                        <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white px-4 py-2 rounded w-full">
                            Add Court Source
                        </button>
                    </div>
                </div>
            </form>
        @endif
    @endif

    @if($queryText && !$liveResults)
        @if($decisions->count() > 0)
            <h3 class="text-lg font-semibold mb-3">Database Results</h3>
        @endif

        <div class="space-y-4">
            @forelse($decisions as $decision)
                <article class="bg-white p-6 rounded shadow">
                    <div class="flex items-start justify-between gap-4">
                        <h3 class="font-bold text-lg">@if($decision->source_url)<a href="{{ $decision->source_url }}" target="_blank" rel="noopener" class="hover:underline">{{ $decision->case_name }}</a>@else{{ $decision->case_name }}@endif</h3>
                        <span class="shrink-0 px-2 py-1 rounded text-xs font-medium bg-indigo-100 text-indigo-700">{{ $decision->jurisdiction === 'Both' ? 'EC261 + UK261' : $decision->jurisdiction }}</span>
                    </div>
                    <p class="text-sm text-gray-500 mt-1">
                        {{ $decision->court }}
                        @if($decision->citation) — {{ $decision->citation }} @endif
                        · {{ $decision->decision_date->format('d M Y') }}
                    </p>
                    <p class="mt-3 text-gray-800"><span class="font-semibold">Principle:</span> {{ $decision->principle }}</p>
                    @if($decision->summary)
                        <p class="mt-2 text-sm text-gray-600">{{ $decision->summary }}</p>
                    @endif
                    @if($decision->source_url)
                        <p class="mt-3">
                            <a href="{{ $decision->source_url }}" target="_blank" rel="noopener" class="text-blue-600 text-sm hover:underline">
                                Source: {{ $decision->source_name ?? $decision->source_url }}
                            </a>
                            @if($decision->document_url)
                                · <a href="{{ $decision->document_url }}" target="_blank" rel="noopener" class="text-blue-600 text-sm hover:underline">Judgment document (PDF)</a>
                            @endif
                        </p>
                    @endif
                    <div class="mt-3 flex items-center gap-4 text-sm">
                        <a href="{{ route('court_decisions.edit', $decision) }}" class="text-blue-600 hover:underline">Edit</a>
                        <form method="POST" action="{{ route('court_decisions.destroy', $decision) }}" onsubmit="return confirm('Delete this court decision permanently?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">Delete</button>
                        </form>
                    </div>
                    @if(!$decision->is_verified)
                        @if(session('just_saved_court_decision'))
                            <div class="mt-3 p-2 bg-green-50 border border-green-200 rounded text-sm text-green-700">
                                This decision was recently saved.
                            </div>
                        @endif
                    @endif
                </article>
            @empty
                <div class="bg-white p-6 rounded shadow">
                    <p class="text-gray-500">No court decisions found. Try a different search query or enable AI Search.</p>
                </div>
            @endforelse
        </div>

        <div class="mt-4">
            {{ $decisions->links() }}
        </div>
    @endif

    @if(!$queryText)
        <div class="bg-white p-6 rounded shadow">
            <h3 class="font-semibold mb-3">Recent Court Decisions</h3>
            <div class="space-y-3">
                @forelse($recentDecisions as $decision)
                    <div class="border-l-4 border-blue-200 pl-4">
                        <div class="flex items-start justify-between gap-2">
                            <h4 class="font-medium">@if($decision->source_url)<a href="{{ $decision->source_url }}" target="_blank" rel="noopener" class="hover:underline">{{ $decision->case_name }}</a>@else{{ $decision->case_name }}@endif</h4>
                            <a href="{{ route('court_decisions.edit', $decision) }}" class="shrink-0 text-xs text-blue-600 hover:underline">Edit</a>
                        </div>
                        <p class="text-sm text-gray-600">
                            {{ $decision->court }} · {{ $decision->decision_date->format('d M Y') }}
                            @if($decision->is_verified)
                                <span class="text-green-600 text-xs">(Verified)</span>
                            @else
                                <span class="text-orange-600 text-xs">(Unverified)</span>
                            @endif
                        </p>
                        @if($decision->summary)
                            <p class="text-sm text-gray-500 mt-1">{{ Str::limit($decision->summary, 100) }}</p>
                        @endif
                    </div>
                @empty
                    <p class="text-gray-500">No decisions recorded yet.</p>
                @endforelse
            </div>
        </div>
    @endif
</div>
@endsection