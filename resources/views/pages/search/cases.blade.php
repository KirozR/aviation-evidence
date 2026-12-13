@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Court Decisions</h2>

    <form method="GET" action="{{ route('search.cases') }}" class="bg-white p-6 rounded shadow mb-6 flex gap-4">
        <input type="text" name="q" value="{{ $queryText ?? '' }}" placeholder="Search case name, citation or principle..." class="flex-1 px-3 py-2 border rounded">
        <select name="jurisdiction" class="px-3 py-2 border rounded">
            <option value="">All jurisdictions</option>
            @foreach(['EC261', 'UK261', 'Both'] as $j)
                <option value="{{ $j }}" {{ ($jurisdiction ?? '') === $j ? 'selected' : '' }}>{{ $j === 'Both' ? 'EC261 + UK261' : $j }}</option>
            @endforeach
        </select>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search</button>
    </form>

    <div class="space-y-4">
        @forelse($decisions as $decision)
            <article class="bg-white p-6 rounded shadow">
                <div class="flex items-start justify-between gap-4">
                    <h3 class="font-bold text-lg">{{ $decision->case_name }}</h3>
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
            </article>
        @empty
            <div class="bg-white p-6 rounded shadow">
                <p class="text-gray-500">No court decisions found.</p>
            </div>
        @endforelse
    </div>

    <div class="mt-4">
        {{ $decisions->links() }}
    </div>
</div>
@endsection
