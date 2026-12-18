@extends('layouts.app')

@section('content')
<div class="max-w-6xl mx-auto mt-8 px-6">
    <div class="flex items-center justify-between mb-6">
        <div>
            <h2 class="text-2xl font-bold">Live Search — Both Airports</h2>
            <p class="text-gray-500 text-sm mt-1">
                Claim #{{ $claim->internal_id }} · departures and arrivals searched for each leg date.
                Confirm-add a result, then re-run <strong>Run EoC Assessment</strong> on the claim.
            </p>
        </div>
        <a href="{{ route('claims.show', $claim) }}" class="bg-gray-600 text-white py-2 px-4 rounded-md hover:bg-gray-700 text-sm font-medium">
            Back to Claim
        </a>
    </div>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800">{{ session('success') }}</p>
        </div>
    @endif

    @foreach($sections as $section)
        @php
            $result = $section['result'];
            $reviewDateLabel = !empty($result['date']) ? ' on '.\Carbon\Carbon::parse($result['date'])->format('j F Y') : '';
            $reviewQuestion = !empty($result['airportCode'])
                ? 'Did '.$result['airportCode'].' airport have a disruption'.$reviewDateLabel.'?'
                : 'Were there nationwide disruptions in '.($result['countryName'] ?? 'this country').$reviewDateLabel.'?';
            $reviewUrl = route('search.live', ['q' => $reviewQuestion]).'#approve-eoc';
        @endphp
        <section class="bg-white rounded-lg shadow p-6 mb-6">
            <div class="flex items-start justify-between gap-4 mb-3">
                <h3 class="font-semibold text-lg">
                    {{ $section['label'] }} — {{ $section['date'] ? \Carbon\Carbon::parse($section['date'])->format('d/m/Y') : 'no date' }}
                </h3>
                <a href="{{ route('search.live', ['airport' => $section['code'], 'date' => $section['date'] ? \Carbon\Carbon::parse($section['date'])->format('d/m/Y') : null]) }}" target="_blank" rel="noopener" class="text-blue-600 text-sm hover:underline shrink-0">
                    Open in Live Search
                </a>
            </div>

            @if(!empty($result['analysis']['recommendation']))
                <p class="text-sm text-gray-600 mb-4">{{ $result['analysis']['recommendation'] }}</p>
            @endif

            @if(!empty($result['localEvents']))
                <div class="mb-4">
                    <p class="font-medium text-sm mb-1">Already in EoC database for this airport/date:</p>
                    @foreach($result['localEvents'] as $event)
                        <p class="text-sm text-gray-700">{{ $event['start_label'] }}@if($event['end_label'] && $event['end_label'] !== $event['start_label']) – {{ $event['end_label'] }}@endif · {{ $event['event_type'] }} — {{ $event['description'] }} ({{ ($event['grade'] ?? '') === 'official_record' ? 'Official Record' : (($event['grade'] ?? '') === 'reputable_reporting' ? 'Reputable Reporting' : 'Unverified Lead') }})</p>
                    @endforeach
                </div>
            @endif

            <p class="font-medium mb-2">Live results</p>
            @forelse(collect($result['results'] ?? [])->where('tierLabel', '!=', 'Unverified') as $item)
                <article class="bg-gray-50 p-4 rounded shadow-sm mb-2">
                    <p class="font-semibold">
                        <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline">{{ $item['title'] }}</a>
                        @if($item['displayOnly'] ?? false)
                            <span class="text-xs text-amber-700 font-medium ml-2">{{ __(\App\Services\Search\DisplayOnlySources::BraveLimitation) }}</span>
                        @endif
                    </p>
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $item['engine'] }} · {{ $item['source'] }}@if(!empty($item['tierLabel'])) · {{ $item['tierLabel'] }}@endif @if(!empty($item['date'])) · {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }}@else · <span class="text-amber-700 font-medium">Date not stated</span>@endif
                    </p>
                    @if($item['snippet'])
                        <p class="text-sm text-gray-700 mt-1">{{ $item['snippet'] }}</p>
                    @endif
                    @if($item['displayOnly'] ?? false)
                        <p class="mt-2 text-xs bg-amber-100 border border-amber-300 rounded p-2 text-amber-800">
                            {{ __(\App\Services\Search\DisplayOnlySources::BraveNotice) }}
                        </p>
                    @elseif(!empty($item['date']))
                        <form method="POST" action="{{ route('search.live.save') }}" class="mt-2">
                            @csrf
                            <input type="hidden" name="airport_code" value="{{ $result['airportCode'] }}">
                            <input type="hidden" name="country_code" value="{{ $result['countryCode'] ?? '' }}">
                            <input type="hidden" name="title" value="{{ $item['title'] }}">
                            <input type="hidden" name="url" value="{{ $item['url'] }}">
                            <input type="hidden" name="domain" value="{{ $item['domain'] ?? '' }}">
                            <input type="hidden" name="source" value="{{ $item['source'] }}">
                            <input type="hidden" name="tier_label" value="{{ $item['tierLabel'] ?? '' }}">
                            <input type="hidden" name="date" value="{{ $item['date'] }}">
                            <input type="hidden" name="search_date" value="{{ $section['date'] ?? '' }}">
                            <input type="hidden" name="snippet" value="{{ $item['snippet'] }}">
                            <input type="hidden" name="engine" value="{{ $item['engine'] ?? '' }}">
                            <button type="submit" class="text-xs bg-emerald-600 text-white px-2 py-1 rounded hover:bg-emerald-700">Confirm &amp; Add to EoC Database</button>
                        </form>
                    @else
                        <p class="mt-2 text-xs bg-amber-50 border border-amber-200 rounded p-2 text-amber-900">
                            Publication date not stated — quick-save is disabled without a publication date.
                            <a href="{{ $reviewUrl }}" class="font-medium underline">Review in Live Search</a>
                            to confirm the event dates in the report approval form.
                        </p>
                    @endif
                </article>
            @empty
                <p class="text-gray-500 text-sm">No live results returned for this airport.</p>
            @endforelse

            @if(collect($result['results'] ?? [])->where('tierLabel', 'Unverified')->isNotEmpty())
                <p class="font-medium mt-4 mb-2">Potential unverified sources</p>
                @foreach(collect($result['results'])->where('tierLabel', 'Unverified') as $item)
                    <article class="bg-amber-50 p-4 rounded shadow-sm mb-2">
                        <p class="font-semibold">
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline">{{ $item['title'] }}</a>
                            @if($item['displayOnly'] ?? false)
                                <span class="text-xs text-amber-700 font-medium ml-2">{{ __(\App\Services\Search\DisplayOnlySources::BraveLimitation) }}</span>
                            @endif
                        </p>
                        <p class="text-xs text-gray-500 mt-1">{{ $item['engine'] }} · {{ $item['source'] }} · Unverified @if(!empty($item['date'])) · {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }}@else · <span class="text-amber-700 font-medium">Date not stated</span>@endif</p>
                        @if($item['displayOnly'] ?? false)
                            <p class="mt-2 text-xs bg-amber-100 border border-amber-300 rounded p-2 text-amber-800">
                                {{ __(\App\Services\Search\DisplayOnlySources::BraveNotice) }}
                            </p>
                        @elseif(!empty($item['date']))
                            <form method="POST" action="{{ route('search.live.save') }}" class="mt-2">
                                @csrf
                                <input type="hidden" name="airport_code" value="{{ $result['airportCode'] }}">
                                <input type="hidden" name="country_code" value="{{ $result['countryCode'] ?? '' }}">
                                <input type="hidden" name="title" value="{{ $item['title'] }}">
                                <input type="hidden" name="url" value="{{ $item['url'] }}">
                                <input type="hidden" name="domain" value="{{ $item['domain'] ?? '' }}">
                                <input type="hidden" name="source" value="{{ $item['source'] }}">
                                <input type="hidden" name="tier_label" value="Unverified">
                                <input type="hidden" name="date" value="{{ $item['date'] }}">
                                <input type="hidden" name="search_date" value="{{ $section['date'] ?? '' }}">
                                <input type="hidden" name="snippet" value="{{ $item['snippet'] }}">
                                <input type="hidden" name="engine" value="{{ $item['engine'] ?? '' }}">
                                <button type="submit" class="text-xs bg-amber-600 text-white px-2 py-1 rounded hover:bg-amber-700">Add as Unverified Lead</button>
                            </form>
                        @else
                            <p class="mt-2 text-xs bg-amber-50 border border-amber-200 rounded p-2 text-amber-900">
                                Publication date not stated — quick-save is disabled without a publication date.
                                <a href="{{ $reviewUrl }}" class="font-medium underline">Review in Live Search</a>
                                to confirm the event dates in the report approval form.
                            </p>
                        @endif
                    </article>
                @endforeach
            @endif

            @if(!empty($result['engineErrors']))
                <details class="text-sm text-gray-600 mt-3">
                    <summary>Sources that could not be searched ({{ count($result['engineErrors']) }})</summary>
                    @foreach($result['engineErrors'] as $engine => $message)
                        <p>{{ $engine }}: {{ $message }}</p>
                    @endforeach
                </details>
            @endif
        </section>
    @endforeach
</div>
@endsection
