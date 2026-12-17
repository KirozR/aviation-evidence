@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-2">Live Event Search</h2>
    <p class="text-sm text-gray-600 mb-6">
        Search live news (Google News, plus your self-hosted SearXNG if configured — only
        official, reputable and local-news sources, including domains learned from verified
        links, about this airport or country are kept) plus our local EoC database and court
        decisions. Search by airport code, or choose a country for country-wide disruption
        news — the date is optional. Live searches can take a few seconds and are cached for
        30 minutes.
    </p>

    <form method="GET" action="{{ route('search.live') }}" class="bg-white p-6 rounded shadow mb-6 flex flex-wrap gap-4 items-end">
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Airport (IATA)</label>
            <input type="text" name="airport" value="{{ $airportInput }}" maxlength="3" placeholder="e.g. LHR"
                   class="w-28 px-3 py-2 border rounded uppercase" style="text-transform:uppercase">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Country (optional)</label>
            <select name="country" class="px-3 py-2 border rounded w-52">
                <option value="">Any country / airport only</option>
                @foreach($countries ?? [] as $country)
                    <option value="{{ $country->code }}" {{ ($countryInput ?? '') === $country->code ? 'selected' : '' }}>{{ $country->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">Date (optional, DD/MM/YYYY or DD-MM-YYYY)</label>
            <input type="text" inputmode="numeric" autocomplete="off" name="date" value="{{ $dateDisplay ?? $dateInput }}" placeholder="DD/MM/YYYY" class="px-3 py-2 border rounded w-36">
        </div>
        <label class="flex items-center gap-2 text-sm text-gray-600 pb-2">
            <input type="checkbox" name="refresh" value="1"> Refresh (bypass cache)
        </label>
        <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Search Live</button>
    </form>

    @if(session('success'))
        <div class="bg-green-50 border border-green-200 rounded-md p-4 mb-6">
            <p class="text-green-800 text-sm">{{ session('success') }}</p>
        </div>
    @endif

    @if(!empty($formError))
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm">{{ $formError }}</p>
        </div>
    @endif

    @if($result)
        @php $a = $result['analysis']; @endphp

        <section class="bg-white p-6 rounded shadow mb-6">
            <h3 class="font-bold text-lg mb-3">@if($result['countryMode'] ?? false)Analytical Report — country-wide search: {{ $result['countryName'] }}@else Analytical Report — {{ $result['airportCode'] }}@if($result['airportName'] !== $result['airportCode']) ({{ $result['airportName'] }}) @endif @if($result['countryName']) · {{ $result['countryName'] }} @endif @endif</h3>

            <ul class="space-y-2 text-sm text-gray-800">
                <li>
                    <span class="font-semibold">What was found:</span>
                    {{ $result['totalFound'] }} live result(s) via {{ collect($result['perEngine'])->filter()->count() }} engine(s)
                    @foreach($result['perEngine'] as $engine => $count)
                        · {{ $engine }}: {{ $count }}
                    @endforeach
                    · {{ count($result['localEvents']) }} matching record(s) in our EoC database.
                </li>
                @if($result['filteredOutCount'] ?? 0)
                    <li>
                        <span class="font-semibold">Filtered out:</span>
                        {{ $result['filteredOutCount'] }} unrelated, non-English or unverified-source result(s) were removed — only official/reliable sources about this search (airport or country) are shown.
                    </li>
                @endif
                <li>
                    <span class="font-semibold">Event / news dates:</span>
                    @if($a['earliestDate'])
                        {{ \Carbon\Carbon::parse($a['earliestDate'])->format('d/m/Y') }} to {{ \Carbon\Carbon::parse($a['latestDate'])->format('d/m/Y') }}
                        @if($result['date']) (you searched {{ \Carbon\Carbon::parse($result['date'])->format('d/m/Y') }}) @endif
                    @elseif($result['date'])
                        You searched {{ \Carbon\Carbon::parse($result['date'])->format('d/m/Y') }}; the sources found carry no usable publication date.
                    @else
                        No dated items in the sources found — check the result dates below.
                    @endif
                </li>
                <li>
                    <span class="font-semibold">Other airports mentioned:</span>
                    @forelse($a['otherAirports'] as $iata => $name)
                        {{ $iata }} ({{ $name }})@if(!$loop->last), @endif
                    @empty
                        @if($result['countryMode'] ?? false)
                            No other airports are mentioned beyond those in {{ $result['countryName'] }} in the sources found.
                        @else
                            Only {{ $result['airportCode'] }} is mentioned in the sources found.
                        @endif
                    @endforelse
                </li>
                <li>
                    <span class="font-semibold">Same-country airports checked:</span>
                    @if(!empty($a['sameCountryAirports'] ?? []))
                        {{ implode(', ', array_map(fn ($name, $iata) => "$iata ($name)", array_values($a['sameCountryAirports']), array_keys($a['sameCountryAirports']))) }}
                    @else
                        none
                    @endif
                </li>
                <li>
                    <span class="font-semibold">Country mentions:</span>
                    {{ $a['countryMentions'] ? implode(', ', $a['countryMentions']) : 'none beyond the airport itself' }}.
                    @if($a['scopeSignals'])
                        Scope wording in sources: “{{ implode('”, “', $a['scopeSignals']) }}” — this points beyond a single airport; verify in the sources.
                    @else
                        No country-wide wording found in the sources — the event appears airport-specific in what was found.
                    @endif
                </li>
                @if($a['courtMatches'])
                    <li>
                        <span class="font-semibold">Relevant court decisions:</span>
                        @foreach($a['courtMatches'] as $decision)
                            <a href="{{ route('search.cases', ['q' => $decision['citation'] ?? $decision['case_name']]) }}" class="text-blue-600 hover:underline">{{ $decision['case_name'] }}</a>@if($decision['citation']) ({{ $decision['citation'] }}) @endif @if(!$loop->last)· @endif
                        @endforeach
                    </li>
                @endif
                <li>
                    <span class="font-semibold">Suggested next step:</span> {{ $a['recommendation'] }}
                </li>
            </ul>
            <p class="text-xs text-gray-500 mt-3">Searched at {{ \Carbon\Carbon::parse($result['searchedAt'])->format('d/m/Y H:i') }} UTC. This analysis is a deterministic summary of the linked sources — a human assessor decides; it is not legal advice.</p>
        </section>

        <section class="mb-6">
            <h3 class="font-bold text-lg mb-3">In our EoC database</h3>
            @forelse($result['localEvents'] as $event)
                <article class="bg-white p-4 rounded shadow mb-2">
                    <p class="font-semibold">{{ $event['start_label'] }}@if($event['end_label'] && $event['end_label'] !== $event['start_label']) – {{ $event['end_label'] }} @endif · {{ $event['event_type'] }} · {{ $event['scope'] }} · {{ ($event['grade'] ?? '') === 'official_record' ? 'Official Record' : (($event['grade'] ?? '') === 'reputable_reporting' ? 'Reputable Reporting' : 'Unverified Lead') }}</p>
                    <p class="text-sm text-gray-700 mt-1">{{ $event['description'] }}</p>
                    @if($event['source_url'])
                        <p class="text-xs mt-1"><a href="{{ $event['source_url'] }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">Source: {{ $event['source_name'] ?? $event['source_url'] }}</a></p>
                    @endif
                </article>
            @empty
                <p class="text-gray-500 text-sm">No EoC event recorded locally for this {{ ($result['countryMode'] ?? false) ? 'country' : 'airport' }}{{ $result['date'] ? ' on that date' : '' }} — coverage gap unless a live result below is verified and recorded.</p>
            @endforelse
        </section>

        <section class="mb-6">
            <h3 class="font-bold text-lg mb-3">Live results</h3>
            @forelse(collect($result['results'] ?? [])->where('tierLabel', '!=', 'Unverified') as $item)
                <article class="bg-white p-4 rounded shadow mb-2">
                    <p class="font-semibold">
                        <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline">{{ $item['title'] }}</a>
                    </p>
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $item['engine'] }} · {{ $item['source'] }}@if(!empty($item['tierLabel'])) · <span class="font-semibold">{{ $item['tierLabel'] }}</span> @endif @if($item['date']) · {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }} @endif
                    </p>
                    @if($item['snippet'])
                        <p class="text-sm text-gray-700 mt-1">{{ $item['snippet'] }}</p>
                    @endif
                    <form method="POST" action="{{ route('search.live.save') }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="airport_code" value="{{ $result['airportCode'] }}">
                        <input type="hidden" name="country_code" value="{{ $result['countryCode'] ?? '' }}">
                        <input type="hidden" name="title" value="{{ $item['title'] }}">
                        <input type="hidden" name="url" value="{{ $item['url'] }}">
                        <input type="hidden" name="domain" value="{{ $item['domain'] ?? '' }}">
                        <input type="hidden" name="source" value="{{ $item['source'] }}">
                        <input type="hidden" name="tier_label" value="{{ $item['tierLabel'] ?? '' }}">
                        <input type="hidden" name="date" value="{{ $item['date'] ?? $result['date'] }}">
                        <input type="hidden" name="search_date" value="{{ $result['date'] ?? '' }}">
                        <input type="hidden" name="snippet" value="{{ $item['snippet'] }}">
                        <button type="submit" class="text-xs bg-emerald-600 text-white px-2 py-1 rounded hover:bg-emerald-700">Confirm &amp; Add to EoC Database</button>
                    </form>
                </article>
            @empty
                <p class="text-gray-500 text-sm">No live results returned by the free engines for this search.</p>
            @endforelse
        </section>

        @if(collect($result['results'] ?? [])->where('tierLabel', 'Unverified')->isNotEmpty())
        <section class="mb-6">
            <h3 class="font-bold text-lg mb-3">Potential unverified sources</h3>
            @foreach($result['results'] as $item)
                @if(($item['tierLabel'] ?? '') === 'Unverified')
                    <article class="bg-white p-4 rounded shadow mb-2">
                        <p class="font-semibold">
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline">{{ $item['title'] }}</a>
                        </p>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ $item['engine'] }} · {{ $item['source'] }} · <span class="font-semibold">Unverified</span>
                        </p>
                        <form method="POST" action="{{ route('search.live.save') }}" class="mt-2">
                            @csrf
                            <input type="hidden" name="airport_code" value="{{ $result['airportCode'] }}">
                            <input type="hidden" name="country_code" value="{{ $result['countryCode'] ?? '' }}">
                            <input type="hidden" name="title" value="{{ $item['title'] }}">
                            <input type="hidden" name="url" value="{{ $item['url'] }}">
                        <input type="hidden" name="domain" value="{{ $item['domain'] ?? '' }}">
                            <input type="hidden" name="source" value="{{ $item['source'] }}">
                            <input type="hidden" name="tier_label" value="Unverified">
                            <input type="hidden" name="date" value="{{ $item['date'] ?? $result['date'] }}">
                            <input type="hidden" name="search_date" value="{{ $result['date'] ?? '' }}">
                            <input type="hidden" name="snippet" value="{{ $item['snippet'] }}">
                            <button type="submit" class="text-xs bg-amber-600 text-white px-2 py-1 rounded hover:bg-amber-700">Add as Unverified Lead</button>
                        </form>
                    </article>
                @endif
            @endforeach
        </section>
        @endif

        @if($result['engineErrors'])
            <details class="text-sm text-gray-600">
                <summary class="cursor-pointer">Sources that could not be searched ({{ count($result['engineErrors']) }})</summary>
                <ul class="list-disc ml-5 mt-2">
                    @foreach($result['engineErrors'] as $engine => $message)
                        <li>{{ $engine }}: {{ $message }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endif
</div>
@endsection
