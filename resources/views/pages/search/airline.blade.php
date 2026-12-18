@extends('layouts.app')

@php
use Illuminate\Support\Str;
@endphp

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Search Airline Strikes</h2>

    <form method="GET" action="{{ route('search.airline') }}" class="bg-white p-6 rounded shadow mb-6 flex gap-4">
        <input type="text" name="code" value="{{ $code ?? '' }}" placeholder="Airline Code (e.g. VY)" class="flex-1 px-3 py-2 border rounded">
        <input type="number" name="month" value="{{ $month ?? '' }}" placeholder="Month (1-12)" class="w-24 px-3 py-2 border rounded">
        <input type="number" name="year" value="{{ $year ?? '' }}" placeholder="Year (2026)" class="w-32 px-3 py-2 border rounded">
        <label class="flex items-center gap-2">
            <input type="checkbox" name="live_search" value="1" {{ $liveSearch ? 'checked' : '' }}>
            <span class="text-sm">AI Search</span>
        </label>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search</button>
    </form>

    @if($code && $month && $year)
        <div class="bg-white p-6 rounded shadow mb-6">
            <h3 class="font-bold text-lg mb-4">Local Database Results for {{ $code ?? '' }} ({{ $month }}/{{ $year }})</h3>

            @if(collect($localResults)->isEmpty())
                <p class="text-gray-500">No local strike events found for this airline and period.</p>
            @else
                <ul class="divide-y">
                    @foreach($localResults as $e)
                        <li class="py-2 flex justify-between items-start">
                            <div>
                                <span class="font-semibold">{{ $e->event_type }}</span>
                                <p class="text-sm text-gray-600">{{ $e->description }}</p>
                                <small class="text-xs text-gray-500">
                                    {{ $e->start_date->format('d/m/Y') }}
                                    @if($e->end_date)
                                        to {{ $e->end_date->format('d/m/Y') }}
                                    @else
                                        (ongoing)
                                    @endif
                                </small>
                            </div>
                            @if($e->source_url)
                                <a href="{{ $e->source_url }}" target="_blank" class="text-blue-600 hover:underline text-sm">Source</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 text-green-800 p-3 rounded mb-4">
            {{ session('success') }}
        </div>
    @endif

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-800 p-3 rounded mb-4">
            {{ session('error') }}
        </div>
    @endif

    @if($liveSearch && $code && $month && $year)
        <div class="bg-white p-6 rounded shadow mb-6">
            <h3 class="font-bold text-lg mb-4">Live AI Search Results</h3>

            @if(empty($liveResults))
                <p class="text-gray-500">No recent airline strikes found via live search.</p>
            @else
                <div class="space-y-3">
                    @foreach($liveResults as $result)
                        <div class="border-l-4 border-blue-200 pl-4">
                            <h4 class="font-medium">{{ $result['title'] ?? 'Untitled' }}</h4>
                            <p class="text-sm text-gray-600">{{ $result['snippet'] ?? '' }}</p>
                            <div class="flex gap-2 mt-2">
                                <a href="{{ $result['url'] }}" target="_blank" class="text-blue-600 hover:underline text-sm">Read more</a>
                                <span class="text-xs text-gray-500">{{ $result['source'] ?? 'Google News' }}</span>
                            </div>

                            <!-- Save to database modal trigger -->
                            <button type="button" onclick="openStrikeModal({{ json_encode($result) | tojson }})" class="text-xs text-blue-600 hover:underline">Save to database</button>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if(!empty($courtReferences))
        <div class="bg-white p-6 rounded shadow mb-6 border-t-4 border-purple-200">
            <h3 class="font-bold text-lg mb-4">Related Court Decisions (Reference Only)</h3>
            <p class="text-sm text-gray-600 mb-3">These court rulings may affect claim eligibility. Not legal advice.</p>

            <ul class="divide-y">
                @foreach($courtReferences as $decision)
                    <li class="py-3">
                        <a href="{{ $decision->document_url ?? $decision->source_url }}" target="_blank" class="block">
                            <div class="font-medium text-blue-600 hover:underline">{{ $decision->case_name }}</div>
                            <div class="text-sm text-gray-600">
                                {{ $decision->court }} - {{ $decision->jurisdiction }}
                                @if($decision->decision_date)
                                    <span class="text-gray-400">• {{ $decision->decision_date->format('d/m/Y') }}</span>
                                @endif
                            </div>
                            @if($decision->summary)
                                <p class="text-xs text-gray-500 mt-1">{{ Str::limit($decision->summary, 100) }}</p>
                            @endif
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>

@endsection

@push('scripts')
<script>
function openStrikeModal(result) {
    const modal = document.getElementById('strikeModal');
    const form = document.getElementById('strikeForm');

    document.getElementById('modalTitle').textContent = 'Save Strike Event for ' + (result.airline || 'Unknown');
    document.getElementById('modalDescription').value = result.title + ': ' + (result.snippet || '');
    document.getElementById('modalSourceUrl').value = result.url;
    document.getElementById('modalSourceName').value = result.source || 'Google News';
    document.getElementById('modalUrl').href = result.url;
    document.getElementById('modalUrl').target = '_blank';

    // Set date to today
    const today = new Date().toISOString().split('T')[0];
    document.getElementById('modalStartDate').value = today;

    // Open modal
    if (modal) {
        modal.classList.remove('hidden');
    }
}

function closeStrikeModal() {
    const modal = document.getElementById('strikeModal');
    if (modal) {
        modal.classList.add('hidden');
    }
}
</script>

<!-- Save Strike Modal -->
<div id="strikeModal" class="hidden fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
    <div class="bg-white rounded-lg p-6 w-full max-w-md">
        <h3 id="modalTitle" class="text-lg font-bold mb-4">Save Strike Event</h3>

        <form id="strikeForm" method="POST" action="{{ route('airline_strike.store') }}">
            @csrf
            <input type="hidden" name="airline_code" value="{{ $code ?? '' }}">
            <input type="hidden" name="month" value="{{ $month ?? '' }}">
            <input type="hidden" name="year" value="{{ $year ?? '' }}">

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">Event Type</label>
                <select name="event_type" required class="w-full border rounded p-2">
                    <option value="airline_strike">Airline Strike (Labor/Employee)</option>
                    <option value="aoc_weather">AOC - Weather</option>
                    <option value="aoc_atc_strike">AOC - ATC Strike</option>
                    <option value="aoc_security">AOC - Security</option>
                    <option value="aoc_technical">AOC - Technical</option>
                    <option value="aoc_political">AOC - Political</option>
                </select>
                <p class="text-xs text-gray-500 mt-1">Airline strike = employees on strike; AOC = external disruption not caused by airline</p>
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">Description</label>
                <textarea name="description" id="modalDescription" class="w-full border rounded p-2" rows="3" required></textarea>
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">Source URL</label>
                <input type="url" name="source_url" id="modalSourceUrl" class="w-full border rounded p-2" value="">
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">Source Name</label>
                <input type="text" name="source_name" id="modalSourceName" class="w-full border rounded p-2" value="">
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">Start Date</label>
                <input type="date" name="start_date" id="modalStartDate" required class="w-full border rounded p-2">
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium mb-1">End Date (optional)</label>
                <input type="date" name="end_date" id="modalEndDate" class="w-full border rounded p-2">
            </div>

            <div class="flex justify-end gap-2">
                <button type="button" onclick="closeStrikeModal()" class="px-4 py-2 border rounded">Cancel</button>
                <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded">Save</button>
            </div>
        </form>
    </div>
</div>

@endsection