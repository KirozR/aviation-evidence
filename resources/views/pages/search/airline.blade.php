@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Search Airline Strikes</h2>
    <form method="GET" action="{{ route('search.airline') }}" class="bg-white p-6 rounded shadow mb-6 flex gap-4">
        <input type="text" name="code" value="{{ $code ?? '' }}" placeholder="Airline Code (e.g. VY)" class="flex-1 px-3 py-2 border rounded">
        <input type="number" name="month" value="{{ $month ?? '' }}" placeholder="Month (1-12)" class="w-24 px-3 py-2 border rounded">
        <input type="number" name="year" value="{{ $year ?? '' }}" placeholder="Year (2026)" class="w-32 px-3 py-2 border rounded">
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search</button>
    </form>

    @if($code && $month && $year)
        <div class="bg-white p-6 rounded shadow">
            <h3 class="font-bold text-lg mb-4">Results for {{ $code }} ({{ $month }}/{{ $year }})</h3>
            @if(collect($results)->isEmpty())
                <p class="text-gray-500">No strike events found for this airline and period.</p>
            @else
                <ul class="divide-y">
                    @foreach($results as $e)
                        <li class="py-2">
                            <span class="font-semibold">{{ $e->description }}</span> ({{ $e->start_date->format('Y-m-d') }} to {{ $e->end_date ? $e->end_date->format('Y-m-d') : 'Ongoing' }})
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</div>
@endsection
