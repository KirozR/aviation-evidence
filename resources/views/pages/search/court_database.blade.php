@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
        <h2 class="text-2xl font-bold">Court Decisions Database</h2>
        <a href="{{ route('search.cases') }}" class="text-sm text-blue-600 hover:underline">&larr; Back to Court Search</a>
    </div>
    <p class="text-sm text-gray-600 mb-6">
        Every saved court decision ({{ $totalDecisions }} total, {{ $verifiedDecisions }} verified) and
        registered court source ({{ $activeSources }} of {{ $totalSources }} active). Edit or delete any
        record below. New decisions are added from Court Search live results; new sources via Quick Add there.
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

    <form method="GET" action="{{ route('court_decisions.database') }}" class="bg-white p-6 rounded shadow mb-6 flex flex-wrap gap-3 items-end">
        <input type="text" name="q" value="{{ $queryText }}" placeholder="Search case name, citation, court, principle..." class="flex-1 min-w-[220px] px-3 py-2 border rounded">
        <select name="jurisdiction" class="px-3 py-2 border rounded">
            <option value="">All jurisdictions</option>
            @foreach(['EC261', 'UK261', 'Both'] as $j)
                <option value="{{ $j }}" {{ $jurisdiction === $j ? 'selected' : '' }}>{{ $j === 'Both' ? 'EC261 + UK261' : $j }}</option>
            @endforeach
        </select>
        <select name="verified" class="px-3 py-2 border rounded">
            <option value="">Verified + unverified</option>
            <option value="1" {{ $verified === '1' ? 'selected' : '' }}>Verified only</option>
            <option value="0" {{ $verified === '0' ? 'selected' : '' }}>Unverified only</option>
        </select>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Filter</button>
        <a href="{{ route('court_decisions.database') }}" class="text-sm text-gray-500 hover:underline pb-2">Clear</a>
    </form>

    <div class="space-y-4 mb-6">
        @forelse($decisions as $decision)
            <article class="bg-white p-6 rounded shadow">
                <div class="flex items-start justify-between gap-4">
                    <h3 class="font-bold text-lg">@if($decision->source_url)<a href="{{ $decision->source_url }}" target="_blank" rel="noopener" class="hover:underline">{{ $decision->case_name }}</a>@else{{ $decision->case_name }}@endif</h3>
                    <div class="flex shrink-0 items-center gap-2">
                        <span class="px-2 py-1 rounded text-xs font-medium bg-indigo-100 text-indigo-700">{{ $decision->jurisdiction === 'Both' ? 'EC261 + UK261' : $decision->jurisdiction }}</span>
                        @if($decision->is_verified)
                            <span class="px-2 py-1 rounded text-xs font-medium bg-green-100 text-green-700">Verified</span>
                        @else
                            <span class="px-2 py-1 rounded text-xs font-medium bg-orange-100 text-orange-700">Unverified</span>
                        @endif
                    </div>
                </div>
                <p class="text-sm text-gray-500 mt-1">
                    {{ $decision->court }}
                    @if($decision->citation) — {{ $decision->citation }} @endif
                    · {{ $decision->decision_date->format('d M Y') }}
                    @if($decision->country) · {{ $decision->country->name }} @endif
                </p>
                <p class="mt-3 text-gray-800"><span class="font-semibold">Principle:</span> {{ $decision->principle }}</p>
                @if($decision->summary)
                    <p class="mt-2 text-sm text-gray-600">{{ $decision->summary }}</p>
                @endif
                @if($decision->source_url)
                    <p class="mt-3 text-sm">
                        <a href="{{ $decision->source_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">
                            Source: {{ $decision->source_name ?? $decision->source_url }}
                        </a>
                        @if($decision->document_url)
                            · <a href="{{ $decision->document_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">Judgment document (PDF)</a>
                        @endif
                    </p>
                @endif
                <div class="mt-4 flex items-center gap-4 text-sm">
                    <a href="{{ route('court_decisions.edit', $decision) }}@if($queryText || $jurisdiction)?{{ http_build_query(array_filter(['q' => $queryText, 'jurisdiction' => $jurisdiction])) }}@endif" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1.5 rounded">Edit</a>
                    <form method="POST" action="{{ route('court_decisions.destroy', $decision) }}" onsubmit="return confirm('Delete this court decision permanently? This cannot be undone.');">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="q" value="{{ $queryText }}">
                        <input type="hidden" name="jurisdiction" value="{{ $jurisdiction }}">
                        <input type="hidden" name="verified" value="{{ $verified }}">
                        <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-3 py-1.5 rounded">Delete</button>
                    </form>
                </div>
            </article>
        @empty
            <div class="bg-white p-6 rounded shadow">
                <p class="text-gray-500">No court decisions match these filters. Try clearing the filters or add decisions from Court Search.</p>
            </div>
        @endforelse
    </div>

    {{ $decisions->appends(request()->query())->links() }}

    <section id="court-sources" class="mt-10">
        <h3 class="text-xl font-bold mb-2">Court Sources ({{ $totalSources }})</h3>
        <p class="text-sm text-gray-600 mb-4">
            Registered court websites used for <code>site:</code> live searches. Inactive sources are kept
            for reference but never queried.
        </p>

        <div class="space-y-4">
            @forelse($courtSources as $source)
                <article class="bg-white p-5 rounded shadow">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="font-semibold">{{ $source->court_name }}
                                @if($source->jurisdiction)
                                    <span class="text-xs font-medium text-indigo-700 bg-indigo-100 rounded px-2 py-0.5 ml-1">{{ $source->jurisdiction === 'Both' ? 'EC261 + UK261' : $source->jurisdiction }}</span>
                                @endif
                            </p>
                            <p class="text-sm text-gray-600 mt-1 font-mono">{{ $source->domain }}</p>
                            @if($source->notes)
                                <p class="text-sm text-gray-500 mt-1">{{ $source->notes }}</p>
                            @endif
                            @if($source->search_url_template)
                                <p class="text-xs text-gray-400 mt-1 break-all">Search URL: {{ $source->search_url_template }}</p>
                            @endif
                        </div>
                        <span class="shrink-0 px-2 py-1 rounded text-xs font-medium {{ $source->is_active ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-600' }}">
                            {{ $source->is_active ? 'Active' : 'Inactive' }}
                        </span>
                    </div>

                    <div class="mt-3 flex items-center gap-4">
                        <details class="flex-1">
                            <summary class="text-sm text-blue-600 hover:underline cursor-pointer list-none">Edit source</summary>
                            <form method="POST" action="{{ route('court_sources.update', $source) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                                @csrf
                                @method('PUT')
                                <label class="block">
                                    <span class="block text-xs font-medium text-gray-500 mb-1">Court name *</span>
                                    <input type="text" name="court_name" value="{{ old('court_name', $source->court_name) }}" required class="w-full px-3 py-2 border rounded">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-gray-500 mb-1">Domain *</span>
                                    <input type="text" name="domain" value="{{ old('domain', $source->domain) }}" required class="w-full px-3 py-2 border rounded">
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-gray-500 mb-1">Jurisdiction</span>
                                    <select name="jurisdiction" class="w-full px-3 py-2 border rounded">
                                        <option value="" {{ !$source->jurisdiction ? 'selected' : '' }}>— none —</option>
                                        @foreach(['EC261', 'UK261', 'Both'] as $j)
                                            <option value="{{ $j }}" {{ old('jurisdiction', $source->jurisdiction) === $j ? 'selected' : '' }}>{{ $j === 'Both' ? 'EC261 + UK261' : $j }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <label class="block">
                                    <span class="block text-xs font-medium text-gray-500 mb-1">Search URL template</span>
                                    <input type="text" name="search_url_template" value="{{ old('search_url_template', $source->search_url_template) }}" class="w-full px-3 py-2 border rounded">
                                </label>
                                <label class="block sm:col-span-2">
                                    <span class="block text-xs font-medium text-gray-500 mb-1">Notes</span>
                                    <textarea name="notes" rows="2" class="w-full px-3 py-2 border rounded">{{ old('notes', $source->notes) }}</textarea>
                                </label>
                                <label class="flex items-center gap-2 text-sm sm:col-span-2">
                                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $source->is_active))>
                                    Active (queried by live search)
                                </label>
                                <div class="sm:col-span-2">
                                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded text-sm">Save source</button>
                                </div>
                            </form>
                        </details>
                        <form method="POST" action="{{ route('court_sources.destroy', $source) }}" onsubmit="return confirm('Delete this court source permanently? It will no longer be searched.');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-sm bg-red-600 hover:bg-red-700 text-white px-3 py-1.5 rounded">Delete</button>
                        </form>
                    </div>
                </article>
            @empty
                <div class="bg-white p-6 rounded shadow">
                    <p class="text-gray-500">No court sources registered yet. Add one from the Court Search page (Quick Add or the add-source form).</p>
                </div>
            @endforelse
        </div>
    </section>
</div>
@endsection
