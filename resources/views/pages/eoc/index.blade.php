@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto">
    <h2 class="text-2xl font-bold mb-2">EOC Events Database</h2>
    <p class="text-sm text-gray-600 mb-6">All recorded extraordinary-circumstance events ({{ $totalEvents }} total). Search by keyword, airport, airline, country, type or date range. Dates accept DD/MM/YYYY or DD-MM-YYYY.</p>

    <form method="GET" action="{{ route('eoc.index') }}" class="bg-white p-6 rounded shadow mb-6 flex flex-wrap gap-3 items-end">
        <div class="flex-1 min-w-[220px]">
            <label class="block text-xs font-medium text-gray-500 mb-1">Keyword</label>
            <input type="text" name="q" value="{{ $filters['q'] }}" placeholder="Description, type or source..." class="w-full px-3 py-2 border rounded">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Airport</label>
            <input type="text" name="airport" value="{{ $filters['airport'] }}" maxlength="3" placeholder="LHR" class="w-24 px-3 py-2 border rounded uppercase" style="text-transform:uppercase">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Airline</label>
            <input type="text" name="airline" value="{{ $filters['airline'] }}" maxlength="3" placeholder="FR" class="w-24 px-3 py-2 border rounded uppercase" style="text-transform:uppercase">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Country</label>
            <select name="country" class="px-3 py-2 border rounded">
                <option value="">All countries</option>
                @foreach($countries as $country)
                    <option value="{{ $country->code }}" {{ $filters['country'] === $country->code ? 'selected' : '' }}>{{ $country->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="w-56">
            <label class="block text-xs font-medium text-gray-500 mb-1">Type</label>
            <select name="type" class="w-full px-3 py-2 border rounded">
                <option value="">All types</option>
                @foreach($types as $t)
                    <option value="{{ $t }}" {{ $filters['type'] === $t ? 'selected' : '' }}>{{ $t }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Grade</label>
            <select name="grade" class="px-3 py-2 border rounded">
                <option value="">All grades</option>
                @foreach(['official_record', 'reputable_reporting', 'unverified_lead'] as $g)
                    <option value="{{ $g }}" {{ $filters['grade'] === $g ? 'selected' : '' }}>{{ ucfirst(str_replace('_', ' ', $g)) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">From (DD/MM/YYYY)</label>
            <input type="text" inputmode="numeric" autocomplete="off" name="date_from" value="{{ $filters['dateFromDisplay'] }}" placeholder="DD/MM/YYYY" class="w-36 px-3 py-2 border rounded">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">To (DD/MM/YYYY)</label>
            <input type="text" inputmode="numeric" autocomplete="off" name="date_to" value="{{ $filters['dateToDisplay'] }}" placeholder="DD/MM/YYYY" class="w-36 px-3 py-2 border rounded">
        </div>
        <label class="flex items-center gap-2 text-sm text-gray-600 pb-2">
            <input type="checkbox" name="verified" value="1" {{ $filters['verified'] ? 'checked' : '' }}> Verified only
        </label>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search Events</button>
        <button type="submit" formaction="{{ route('eoc.export') }}" class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded inline-flex items-center gap-2">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4"/><path stroke-linecap="round" stroke-linejoin="round" d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/></svg>
            Export CSV
        </button>
        <a href="{{ route('eoc.index') }}" class="text-sm text-gray-500 hover:underline pb-2">Clear</a>
        <p class="w-full text-xs text-gray-500">Export downloads the filtered events as CSV — set From/To to choose a period, or export with no filters for the whole database. The file mirrors the EoC DB sheet (DATEAirport key, EVENT, DECISION) and re-imports cleanly.</p>
    </form>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-700 text-sm">{{ session('success') }}</p>
        </div>
    @endif

    @if(!empty($dateError) || session('error'))
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm">{{ $dateError ?: session('error') }}</p>
        </div>
    @endif

    <div class="space-y-3 mb-6">
        @forelse($events as $event)
            <article class="bg-white p-5 rounded shadow">
                <div class="flex items-start justify-between gap-4">
                    <p class="font-semibold">{{ $event->start_date->format('d/m/Y') }}@if($event->end_date && $event->end_date->ne($event->start_date)) – {{ $event->end_date->format('d/m/Y') }} @endif</p>
                    <span class="shrink-0 px-2 py-1 rounded text-xs font-medium bg-gray-100 text-gray-700">{{ $event->event_type }}</span>
                </div>
                <p class="text-sm text-gray-800 mt-2">{{ $event->description }}</p>
                <p class="text-xs text-gray-500 mt-2">
                    {{ $event->airport ? $event->airport->iata_code.' ('.$event->airport->name.')' : ($event->airline ? $event->airline->iata_code.' · '.$event->airline->name : ($event->country?->name ?? '—')) }}
                    · Scope: {{ $event->scope }}
                    · Grade: {{ ucfirst(str_replace('_', ' ', $event->grade)) }}
                    · {{ $event->is_verified ? 'Verified' : 'Unverified' }}
                    @if($event->source_url)
                        · <a href="{{ $event->source_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ $event->source_name ?? 'Source' }}</a>
                    @endif
                </p>
                <div class="mt-3 flex items-center gap-4 text-sm">
                    <a href="{{ route('eoc.edit', $event) }}" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1.5 rounded">Edit</a>
                    <form method="POST" action="{{ route('eoc.destroy', $event) }}" onsubmit="return confirm('Delete this EoC event permanently? This cannot be undone.');">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="bg-red-600 hover:bg-red-700 text-white px-3 py-1.5 rounded">Delete</button>
                    </form>
                </div>
            </article>
        @empty
            <p class="text-gray-500 text-sm bg-white p-6 rounded shadow">No EoC events match these filters. Try widening the dates or clearing filters.</p>
        @endforelse
    </div>

    {{ $events->appends(request()->query())->links() }}
</div>
@endsection
