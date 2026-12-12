@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-6">Search Airport Disruptions</h2>
    <form method="GET" action="{{ route('search.airport') }}" class="bg-white p-6 rounded shadow mb-6">
        <div class="flex gap-4">
            <input type="text" name="code" value="{{ $code ?? '' }}" placeholder="Airport IATA Code (e.g. BCN)" class="flex-1 px-3 py-2 border rounded">
            <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search</button>
        </div>
    </form>

    @if($code)
        <div class="bg-white p-6 rounded shadow">
            <h3 class="font-bold text-lg mb-4">Results for {{ $code }}</h3>
            @if(empty($results))
                <p class="text-gray-500">No events found for this airport.</p>
            @else
                <ul class="divide-y">
                    @foreach($results as $r)
                        <li class="py-2">
                            <span class="font-semibold">{{ $r['airport'] }}</span> ({{ $r['country'] }}) — Grade: {{ $r['grade'] }}
                            <br><a href="{{ $r['source_url'] }}" target="_blank" class="text-blue-600 text-sm hover:underline">{{ $r['source_url'] }}</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</div>
@endsection
