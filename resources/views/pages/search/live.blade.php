@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto">
    <h2 class="text-2xl font-bold mb-2">Live Event Search</h2>
    <p class="text-sm text-gray-600 mb-6">
        Search live news via Google News (primary), Tavily (if configured, saveable), and
        Brave Search (if configured, display-only). Sources are judged by their real publisher.
        Plus our local EoC database and court decisions. Search by airport code, or choose
        a country for country-wide disruption news — the date is optional. Live searches
        can take a few seconds and are cached for 30 minutes.
    </p>

    <form method="GET" action="{{ route('search.live') }}" class="bg-white p-6 rounded shadow mb-4">
        <label for="live-question" class="block text-sm font-semibold text-gray-700 mb-2">Ask a question in plain English</label>
        <div class="flex flex-wrap gap-3 items-end">
            <input id="live-question" type="text" name="q" value="{{ $question ?? '' }}"
                   placeholder="e.g. Did AMS have a strike on 5 June 2026, and did it affect any other airports?"
                   class="flex-1 min-w-[18rem] px-3 py-2 border rounded">
            <label class="flex items-center gap-2 text-sm text-gray-600 pb-2">
                <input type="checkbox" name="refresh" value="1"> Refresh (bypass cache)
            </label>
            <button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded">Ask Live Search</button>
        </div>
        <p class="text-xs text-gray-500 mt-2">
            The question is parsed deterministically (airport/country, date or date range, event type, scope).
            If the target or date is ambiguous, you are asked to choose instead of guessing. Results are
            judged by the real publisher (platform links such as Google News are not trusted as publishers).
        </p>
    </form>

    <details class="mb-6" {{ ($question ?? '') === '' && ($result ?? null) ? 'open' : '' }}>
        <summary class="cursor-pointer text-sm font-semibold text-gray-700 mb-2">Or search by airport / country fields (structured search)</summary>
        <form method="GET" action="{{ route('search.live') }}" class="bg-white p-6 rounded shadow flex flex-wrap gap-4 items-end">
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
    </details>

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

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 rounded-md p-4 mb-6">
            <p class="text-red-700 text-sm font-medium mb-1">The approval could not be saved — please fix the following:</p>
            <ul class="list-disc list-inside text-red-700 text-sm">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($question !== '' && $questionIntent)
        <section class="bg-blue-50 border border-blue-200 rounded-md p-4 mb-6">
            <h3 class="font-semibold text-blue-900 mb-2">What I understood</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 text-sm text-blue-900">
                <div>
                    <dt class="inline font-semibold">Question target:</dt>
                    <dd class="inline">
                        @if(!empty($questionIntent->airports))
                            @foreach($questionIntent->airports as $airport)
                                {{ $airport['iata'] }} ({{ $airport['name'] }}@if(!empty($airport['city'])) · {{ $airport['city'] }}@endif @if(!empty($airport['countryName']))· {{ $airport['countryName'] }}@endif)@if(!$loop->last), @endif
                            @endforeach
                        @elseif($questionIntent->countryCode)
                            Country-wide: {{ $questionIntent->countryName }} ({{ $questionIntent->countryCode }})
                        @else
                            Not resolved yet
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="inline font-semibold">Date:</dt>
                    <dd class="inline">
                        @if($questionIntent->dateFrom && $questionIntent->dateTo && $questionIntent->dateFrom !== $questionIntent->dateTo)
                            {{ \Carbon\Carbon::parse($questionIntent->dateFrom)->format('d/m/Y') }} to {{ \Carbon\Carbon::parse($questionIntent->dateTo)->format('d/m/Y') }}
                        @elseif($questionIntent->dateFrom)
                            {{ \Carbon\Carbon::parse($questionIntent->dateFrom)->format('d/m/Y') }}
                        @elseif($questionIntent->dateAmbiguous)
                            ambiguous — choose an option below
                        @else
                            none given (recent coverage)
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="inline font-semibold">Event type:</dt>
                    <dd class="inline">{{ $questionIntent->eventTypes ? implode(', ', $questionIntent->eventTypes) : 'any disruption' }}</dd>
                </div>
                <div>
                    <dt class="inline font-semibold">Scope question:</dt>
                    <dd class="inline">
                        @switch($questionIntent->scopeQuestion)
                            @case('other_airports') other airports affected @break
                            @case('nationwide') nationwide impact @break
                            @case('whole_country') whole country @break
                            @default none
                        @endswitch
                    </dd>
                </div>
            </dl>
            @if(!empty($questionIntent->assumptions))
                <p class="text-xs text-blue-800 mt-2">Assumptions: {{ implode(' ', $questionIntent->assumptions) }}</p>
            @endif
        </section>
    @endif

    @if($question !== '' && $questionIntent && ($questionIntent->needsClarification() || $questionIntent->dateAmbiguous))
        <section class="bg-amber-50 border border-amber-200 rounded-md p-4 mb-6">
            <h3 class="font-semibold text-amber-900 mb-2">Clarification needed — no search was run</h3>
            <ul class="list-disc ml-5 text-sm text-amber-900 space-y-1">
                @foreach($questionIntent->clarifications as $clarification)
                    <li>{{ $clarification }}</li>
                @endforeach
            </ul>

            @if(!empty($questionIntent->dateOptions))
                <div class="mt-3">
                    <p class="text-sm font-semibold text-amber-900 mb-1">Choose the date reading:</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach($questionIntent->dateOptions as $option)
                            <form method="GET" action="{{ route('search.live') }}">
                                <input type="hidden" name="q" value="{{ $question }}">
                                <input type="hidden" name="confirm_date_from" value="{{ $option['date_from'] }}">
                                <input type="hidden" name="confirm_date_to" value="{{ $option['date_to'] }}">
                                <button type="submit" class="text-sm bg-amber-600 text-white px-3 py-1 rounded hover:bg-amber-700">{{ $option['label'] }}</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            @endif

            @php $pendingAirports = $questionIntent->pending['airports']['options'] ?? []; @endphp
            @if(!empty($pendingAirports))
                <div class="mt-3">
                    <p class="text-sm font-semibold text-amber-900 mb-1">Choose the airport:</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach($pendingAirports as $option)
                            <form method="GET" action="{{ route('search.live') }}">
                                <input type="hidden" name="q" value="{{ $question }}">
                                <input type="hidden" name="confirm_airport" value="{{ $option['iata'] }}">
                                <button type="submit" class="text-sm bg-amber-600 text-white px-3 py-1 rounded hover:bg-amber-700">{{ $option['iata'] }} — {{ $option['name'] }}@if(!empty($option['city'])) ({{ $option['city'] }})@endif</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            @endif

            @php $pendingCountries = $questionIntent->pending['countries']['options'] ?? []; @endphp
            @if(!empty($pendingCountries))
                <div class="mt-3">
                    <p class="text-sm font-semibold text-amber-900 mb-1">Choose the country:</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach($pendingCountries as $option)
                            <form method="GET" action="{{ route('search.live') }}">
                                <input type="hidden" name="q" value="{{ $question }}">
                                <input type="hidden" name="confirm_country" value="{{ $option['code'] }}">
                                <button type="submit" class="text-sm bg-amber-600 text-white px-3 py-1 rounded hover:bg-amber-700">{{ $option['name'] }}</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            @endif
        </section>
    @endif

    @if($question !== '' && $result && !empty($result['report']))
        @php
            $r = $result['report'];
            $aiS = $r['ai_synthesis'] ?? null;
        @endphp
        @if(is_array($aiS))
            <section class="bg-white p-6 rounded shadow mb-6" id="ai-synthesis">
                <h3 class="font-bold text-lg mb-1">AI-assisted synthesis — advisory only</h3>
                @if(($aiS['status'] ?? '') === 'ok')
                    <p class="text-xs text-gray-500 mb-3">
                        Optional AI synthesis over the kept sources @if(!empty($aiS['model'])) ({{ $aiS['model'] }})@endif.
                        Advisory only — it never changes source tiers, verification, approval defaults or saves anything.
                    </p>
                    <p class="text-sm text-gray-800 mb-3">{{ $aiS['summary'] }}</p>
                    <dl class="grid grid-cols-1 gap-1 text-sm text-gray-700">
                        <div>
                            <dt class="inline font-semibold">AI suggested scope:</dt>
                            <dd class="inline">
                                @if(!empty($aiS['suggested_scope']))
                                    {{ $aiS['suggested_scope']['scope'] }}@if(!empty($aiS['suggested_scope']['airports'])) — {{ implode(', ', $aiS['suggested_scope']['airports']) }}@endif
                                    @if(!empty($aiS['suggested_scope']['date_from'])) · {{ $aiS['suggested_scope']['date_from'] }}@if(!empty($aiS['suggested_scope']['date_to']) && $aiS['suggested_scope']['date_to'] !== $aiS['suggested_scope']['date_from']) to {{ $aiS['suggested_scope']['date_to'] }}@endif @endif
                                    @if(!empty($aiS['suggested_scope']['rationale'])) — {{ $aiS['suggested_scope']['rationale'] }}@endif
                                @else
                                    not suggested
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="inline font-semibold">AI affected airports:</dt>
                            <dd class="inline">{{ !empty($aiS['affected_airports']) ? implode(', ', $aiS['affected_airports']) : 'none identified' }}</dd>
                        </div>
                        <div>
                            <dt class="inline font-semibold">AI dates:</dt>
                            <dd class="inline">{{ !empty($aiS['dates']) ? implode(', ', $aiS['dates']) : 'none identified' }}</dd>
                        </div>
                        <div>
                            <dt class="inline font-semibold">AI gaps / cautions:</dt>
                            <dd class="inline">
                                @forelse(($aiS['gaps'] ?? []) as $gap)
                                    {{ $gap }}@if(!$loop->last); @endif
                                @empty
                                    none listed
                                @endforelse
                            </dd>
                        </div>
                    </dl>
                    @if(!empty($aiS['citations']))
                        <div class="mt-3 text-xs text-gray-600">
                            <span class="font-semibold">Cited sources:</span>
                            @foreach($aiS['citations'] as $citation)
                                <span class="mr-2">[{{ $citation['id'] }}] <a href="{{ $citation['linkUrl'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline">{{ $citation['publisher'] !== '' ? $citation['publisher'] : 'Source' }}</a>@if($citation['date']) ({{ $citation['date'] }})@endif</span>
                            @endforeach
                        </div>
                    @endif
                    <p class="text-xs text-amber-700 mt-3">Advisory only — the deterministic report below and its approval defaults are authoritative; review the linked sources yourself.</p>
                @else
                    <p class="text-sm text-gray-700"><span class="font-semibold">{{ $aiS['label'] ?? 'AI analysis unavailable' }}</span> — {{ $aiS['message'] ?? 'No AI synthesis was produced.' }}</p>
                @endif
            </section>
        @endif
        <section class="bg-white p-6 rounded shadow mb-6">
            <h3 class="font-bold text-lg mb-1">Research Report — {{ $r['target_label'] }}@if($r['date_label']){{ $r['date_label'] }}@endif</h3>
            <p class="text-xs text-gray-500 mb-3">
                Deterministic, source-only report from {{ $result['totalFound'] }} kept source(s)@if(isset($r['counts']['total_groups'])) across {{ $r['counts']['total_groups'] }} story group(s)@endif.
                @if(($aiS['status'] ?? '') === 'ok') AI-assisted synthesis is shown separately above and is advisory only; this report is deterministic. @else No AI opinion is used; nothing is saved to EoC automatically. @endif
                @if(!empty($result['filteredOutReasons']))
                    <br>Filtered: {{ $result['filteredOutCount'] }} candidate(s) removed:
                    @php
                        $reasonLabels = [
                            'wrong_location' => 'wrong location or unrelated airport',
                            'date_out_of_range' => 'date out of range',
                            'no_event_category' => 'no aviation event category',
                            'no_location_match' => 'no location match',
                            'event_type_mismatch' => 'event type mismatch',
                            'low_relevance' => 'low relevance score',
                            'too_old' => 'too old for dated search',
                        ];
                        $reasonSummary = collect($result['filteredOutReasons'])->map(function($count, $reason) use ($reasonLabels) {
                            $label = $reasonLabels[$reason] ?? $reason;
                            return $count > 1 ? $label . " (×{$count})" : $label;
                        })->implode(', ');
                    @endphp
                    {{ $reasonSummary }}
                @endif
            </p>
            <p class="text-sm text-gray-800 mb-4">{{ $r['summary'] }}</p>

            <table class="w-full text-sm text-left mb-4">
                <tbody>
                    <tr class="border-t">
                        <th class="py-1 pr-3 w-44 align-top text-gray-500 font-medium">Event summary</th>
                        <td class="py-1">{{ $r['summary'] }}</td>
                    </tr>
                    <tr class="border-t">
                        <th class="py-1 pr-3 align-top text-gray-500 font-medium">Start / end dates</th>
                        <td class="py-1">
                            @if($r['date_range']['event_from'])
                                {{ \Carbon\Carbon::parse($r['date_range']['event_from'])->format('d/m/Y') }}@if($r['date_range']['event_to'] && $r['date_range']['event_to'] !== $r['date_range']['event_from']) to {{ \Carbon\Carbon::parse($r['date_range']['event_to'])->format('d/m/Y') }}@endif
                                @if($r['date_range']['dates_from_sources'])
                                    <span class="text-xs text-gray-500">(from source publication dates — confirm)</span>
                                @endif
                            @else
                                Not established from the sources found
                            @endif
                        </td>
                    </tr>
                    <tr class="border-t">
                        <th class="py-1 pr-3 align-top text-gray-500 font-medium">Affected airports</th>
                        <td class="py-1">
                            @forelse($r['affected_airports'] as $airport)
                                {{ $airport['iata'] }} ({{ $airport['name'] }}){{-- 
                                --}}@if($airport['is_probe_only']) — probe context only ({{ $airport['probe_source_count'] }} probe source)@else — primary sources: {{ $airport['source_count'] }}@if(isset($airport['source_row_count']) && $airport['source_row_count'] !== $airport['source_count']) ({{ $airport['source_row_count'] }} source row(s))@endif @if($airport['probe_source_count'] && $airport['source_count'] > 0), probe context: {{ $airport['probe_source_count'] }}@endif @endif{{-- 
                                --}} @if(!$airport['same_country'])<span class="text-xs text-gray-500">(outside target country)</span>@endif @if(!$loop->last), @endif
                            @empty
                                None identified in the sources found.
                            @endforelse
                        </td>
                    </tr>
                    <tr class="border-t">
                        <th class="py-1 pr-3 align-top text-gray-500 font-medium">Country / region</th>
                        <td class="py-1">
                            {{ $r['country_region']['country'] ?? 'n/a' }} — {{ $r['country_region']['supported'] ? 'supported by sources' : 'not explicitly supported by sources' }}
                            @if(!empty($r['country_region']['scope_wording']))
                                · scope wording: “{{ implode('”, “', $r['country_region']['scope_wording']) }}”
                            @endif
                        </td>
                    </tr>
                    <tr class="border-t">
                        <th class="py-1 pr-3 align-top text-gray-500 font-medium">Confidence</th>
                        <td class="py-1"><span class="font-semibold uppercase">{{ $r['confidence']['level'] }}</span> — {{ $r['confidence']['explanation'] }}</td>
                    </tr>
                    <tr class="border-t">
                        <th class="py-1 pr-3 align-top text-gray-500 font-medium">Gaps / cautions</th>
                        <td class="py-1">
                            @forelse($r['gaps'] as $gap)
                                <div>• {{ $gap }}</div>
                            @empty
                                No specific gaps were detected by the deterministic checks.
                            @endforelse
                        </td>
                    </tr>
                </tbody>
            </table>

            <div class="bg-gray-50 border border-gray-200 rounded-md p-4 mb-4">
                <h4 class="font-semibold text-sm mb-1">Suggested EoC scope — advisory only</h4>
                <p class="text-sm text-gray-800">
                    <span class="font-semibold">{{ $r['suggested_scope']['label'] }}</span>
                    @if(!empty($r['suggested_scope']['airports'])) · airports: {{ implode(', ', $r['suggested_scope']['airports']) }}@endif
                    @if($r['suggested_scope']['date_from']) · {{ \Carbon\Carbon::parse($r['suggested_scope']['date_from'])->format('d/m/Y') }}@if($r['suggested_scope']['date_to']) to {{ \Carbon\Carbon::parse($r['suggested_scope']['date_to'])->format('d/m/Y') }}@endif @endif
                </p>
                <p class="text-sm text-gray-600 mt-1">{{ $r['suggested_scope']['rationale'] }}</p>
                <p class="text-xs text-amber-700 mt-2">Advisory only — the suggestion saves nothing. A human must review the linked sources, choose the airport(s)/country scope and dates, and explicitly approve any EoC record in the form below.</p>
            </div>

            @if(!is_array($aiS))
                <div class="bg-gray-50 border border-gray-200 rounded-md p-4 mb-4">
                    <h4 class="font-semibold text-sm mb-1">{{ $r['ai']['label'] }}</h4>
                    <p class="text-sm text-gray-700">{{ $r['ai']['message'] }}</p>
                </div>
            @endif

            <h4 class="font-bold mb-2">Sources (judged by real publisher)</h4>
            @if(!empty($r['sources']))
                @php
                    $groupedSources = [];
                    foreach ($r['sources'] as $source) {
                        $gid = (string) ($source['group_id'] ?? '');
                        if ($gid === '') {
                            $gid = 'row-'.count($groupedSources);
                        }
                        $groupedSources[$gid][] = $source;
                    }
                @endphp
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left border">
                        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="p-2 border-b">Publisher</th>
                                <th class="p-2 border-b">Domain</th>
                                <th class="p-2 border-b">Tier</th>
                                <th class="p-2 border-b">Date</th>
                                <th class="p-2 border-b">Source</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($groupedSources as $gid => $groupRows)
                                @if(count($groupRows) > 1)
                                    <tr class="bg-gray-100 text-xs text-gray-600">
                                        <td colspan="5" class="p-2 border-b">
                                            <span class="font-semibold">Story group {{ $gid }}</span> — {{ count($groupRows) }} linked copies of the same story; alternates are duplicates/syndication and not independent confirmation. Every link is listed below.
                                        </td>
                                    </tr>
                                @endif
                                @foreach($groupRows as $source)
                                    <tr class="border-b align-top">
                                        <td class="p-2">
                                            {{ $source['publisher'] !== '' ? $source['publisher'] : 'Publisher not identified' }}
                                            @if(!empty($source['source_id']))<span class="text-xs text-gray-400">{{ $source['source_id'] }}</span>@endif
                                            @if(count($groupRows) > 1)
                                                @if($source['is_group_primary'] ?? true)
                                                    <span class="ml-1 text-xs px-1 rounded bg-emerald-100 text-emerald-800">Primary</span>
                                                @else
                                                    <span class="ml-1 text-xs px-1 rounded bg-amber-100 text-amber-800">Duplicate copy</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td class="p-2 text-gray-600">{{ $source['publisherDomain'] ?: '—' }}</td>
                                        <td class="p-2 font-semibold">{{ $source['tierLabel'] }}</td>
                                        <td class="p-2 whitespace-nowrap">
                                            @if($source['date'])
                                                {{ \Carbon\Carbon::parse($source['date'])->format('d/m/Y') }}
                                            @else
                                                <span class="text-amber-700 font-medium">Date not stated</span>
                                            @endif
                                        </td>
                                        <td class="p-2">
                                            <a href="{{ $source['linkUrl'] ?: $source['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline font-medium">{{ $source['title'] ?: $source['url'] }}</a>
                                            @if($source['snippet'])<div class="text-xs text-gray-600 mt-1">{{ $source['snippet'] }}</div>@endif
                                            <div class="text-xs text-gray-400 mt-1">via {{ $source['engine'] }}</div>
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500">No matching sources were kept for this question.</p>
            @endif

            @if(!empty($r['undated_sources']))
                <div class="mt-4 bg-amber-50 border border-amber-200 rounded-md p-4">
                    <h4 class="font-semibold text-sm mb-1">Date not stated ({{ count($r['undated_sources']) }})</h4>
                    <p class="text-xs text-amber-800 mb-3">
                        These Local news / Unverified results carry no publication date. They are kept visible as leads only:
                        they cannot confirm the searched date, are not counted as evidence or confidence, and cannot be selected for approval.
                    </p>
                    <div class="space-y-2">
                        @foreach($r['undated_sources'] as $source)
                            <div class="bg-white border rounded p-2 text-sm">
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-gray-500">
                                    <span class="font-medium text-gray-700">{{ $source['publisher'] !== '' ? $source['publisher'] : 'Publisher not identified' }}</span>
                                    <span>{{ $source['publisherDomain'] ?: '—' }}</span>
                                    <span class="font-semibold">{{ $source['tierLabel'] }}</span>
                                    <span class="text-amber-700 font-medium">Date not stated</span>
                                </div>
                                <a href="{{ $source['linkUrl'] ?: $source['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline font-medium">{{ $source['title'] ?: $source['url'] }}</a>
                                @if($source['snippet'])<div class="text-xs text-gray-600 mt-1">{{ $source['snippet'] }}</div>@endif
                                <div class="text-xs text-gray-400 mt-1">via {{ $source['engine'] }}</div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if(!empty($result['report_token']) && !empty($r['sources']))
                @php
                    $approval = $result['approval'] ?? [];
                    $candidateAirports = $approval['candidate_airports'] ?? [];
                    $suggestedAirports = $approval['suggested_airports'] ?? ($r['suggested_scope']['airports'] ?? []);
                    $suggestedScope = $r['suggested_scope']['scope'] ?? 'airport';
                    if (!in_array($suggestedScope, ['airport', 'multiple_airports', 'country'], true)) {
                        $suggestedScope = 'airport';
                    }
                    $countryForScope = $approval['country_name'] ?? ($r['country_region']['country'] ?? null);
                    $askedFirst = $r['asked_about'][0] ?? '';
                    $defaultEventType = match ($askedFirst) {
                        'strike' => 'airline_strike',
                        'atc' => 'atc_strike',
                        'weather' => 'weather',
                        'closure' => 'airport_closure',
                        'security' => 'drone_incident',
                        'political' => 'political_instability',
                        'technical' => 'power_outage',
                        default => 'disruption',
                    };
                    $commonEventTypes = ['airline_strike', 'airport_closure', 'atc_strike', 'weather', 'drone_incident', 'power_outage', 'cyberattack', 'political_instability', 'security_incident', 'disruption'];
                    $selectedAirportsOld = old('airports', $suggestedAirports);
                    $selectedAirportsOld = is_array($selectedAirportsOld) ? array_map('strval', $selectedAirportsOld) : [];
                    $selectedScopeOld = old('scope', $suggestedScope);
                    $defaultPrimaryUrl = $r['sources'][0]['url'] ?? '';
                    foreach ($r['sources'] as $sourceRow) {
                        if (!empty($sourceRow['is_group_primary'])) {
                            $defaultPrimaryUrl = $sourceRow['url'] ?? $defaultPrimaryUrl;
                            break;
                        }
                    }
                    $selectedSourceOld = old('source_url', $defaultPrimaryUrl);
                    $datesFromSources = (bool) ($r['date_range']['dates_from_sources'] ?? false);
                    $approvalGroups = [];
                    foreach ($r['sources'] as $sourceRow) {
                        $gid = (string) ($sourceRow['group_id'] ?? '');
                        if ($gid === '') {
                            $gid = 'row-'.count($approvalGroups);
                        }
                        $approvalGroups[$gid][] = $sourceRow;
                    }
                @endphp

                <div id="approve-eoc" class="border-t mt-6 pt-6">
                    <h4 class="font-bold text-lg mb-1">Review and add to EoC</h4>
                    <p class="text-xs text-gray-500 mb-4">
                        Human approval only — nothing is saved until you submit this form. Check the linked sources,
                        edit the details, choose the scope and dates, then confirm. The stored grade and verified
                        status are re-derived server-side from the selected source's publisher; any tier or domain
                        sent by the browser is ignored.
                    </p>

                    <form method="POST" action="{{ route('search.live.approve') }}" class="grid gap-4">
                        @csrf
                        <input type="hidden" name="report_token" value="{{ $result['report_token'] }}">

                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block">
                                <span class="block text-xs font-medium text-gray-500 mb-1">Event type *</span>
                                <input type="text" name="event_type" value="{{ old('event_type', $defaultEventType) }}" required maxlength="100" list="live-eoc-types" class="w-full px-3 py-2 border rounded">
                                <datalist id="live-eoc-types">
                                    @foreach($commonEventTypes as $type)
                                        <option value="{{ $type }}">
                                    @endforeach
                                </datalist>
                            </label>
                            <div class="text-xs text-gray-500 flex items-end pb-2">
                                Suggested scope: <span class="font-semibold ml-1">{{ $r['suggested_scope']['label'] }}</span>
                            </div>
                        </div>

                        <label class="block">
                            <span class="block text-xs font-medium text-gray-500 mb-1">Description *</span>
                            <textarea name="description" rows="4" required maxlength="5000" class="w-full px-3 py-2 border rounded">{{ old('description', $r['summary']) }}</textarea>
                        </label>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <label class="block">
                                <span class="block text-xs font-medium text-gray-500 mb-1">Event start date *</span>
                                <input type="date" name="start_date" value="{{ old('start_date', $r['suggested_scope']['date_from'] ?? '') }}" required class="w-full px-3 py-2 border rounded">
                                @if($datesFromSources)
                                    <span class="block text-xs text-amber-700 mt-1">Prefilled from source publication dates — replace with the reviewed event date.</span>
                                @endif
                            </label>
                            <label class="block">
                                <span class="block text-xs font-medium text-gray-500 mb-1">Event end date</span>
                                <input type="date" name="end_date" value="{{ old('end_date', $r['suggested_scope']['date_to'] ?? '') }}" class="w-full px-3 py-2 border rounded">
                                @if($datesFromSources)
                                    <span class="block text-xs text-amber-700 mt-1">Prefilled from source publication dates — replace with the reviewed event date.</span>
                                @endif
                            </label>
                        </div>
                        @if($datesFromSources)
                            <div class="bg-amber-50 border border-amber-200 rounded-md p-3 text-xs text-amber-900">
                                <p class="font-semibold mb-1">Check the dates before approving</p>
                                <p>The prefilled dates above come from source publication dates, not confirmed event dates. Replace them with the event dates you verified in the linked sources, then confirm the date checkbox below.</p>
                            </div>
                        @endif
                        @if(!empty($r['suggested_scope']['date_mismatch_warning']))
                            <div class="bg-amber-50 border border-amber-200 rounded-md p-3 text-xs text-amber-900 mb-2">
                                <p class="font-semibold mb-1">Date mismatch warning</p>
                                <p>{{ $r['suggested_scope']['date_mismatch_warning'] }}</p>
                            </div>
                        @endif

                        <fieldset>
                            <legend class="block text-xs font-medium text-gray-500 mb-1">Primary source *</legend>
                            <div class="grid gap-2">
                                @foreach($approvalGroups as $gid => $groupRows)
                                    @if(count($groupRows) > 1)
                                        <p class="text-xs font-medium text-gray-600">Story group {{ $gid }} — one story; selecting an alternate uses that copy's own publisher grade.</p>
                                    @endif
                                    @foreach($groupRows as $source)
                                        <label class="flex items-start gap-2 text-sm border rounded p-2 cursor-pointer">
                                            <input type="radio" name="source_url" value="{{ $source['url'] }}" required @checked($selectedSourceOld === $source['url']) class="mt-1">
                                            <span>
                                                <span class="font-medium">{{ $source['title'] ?: $source['url'] }}</span>
                                                @if(count($groupRows) > 1)
                                                    <span class="ml-1 text-xs px-1 rounded {{ ($source['is_group_primary'] ?? true) ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">{{ ($source['is_group_primary'] ?? true) ? 'Primary source' : 'Duplicate / syndicated copy' }}</span>
                                                @endif
                                                <span class="block text-xs text-gray-500">
                                                    {{ $source['publisher'] !== '' ? $source['publisher'] : 'Publisher not identified' }}
                                                    · {{ $source['publisherDomain'] ?: '—' }}
                                                    · <span class="font-semibold">{{ $source['tierLabel'] }}</span>
                                                    @if($source['date']) · {{ \Carbon\Carbon::parse($source['date'])->format('d/m/Y') }}@endif
                                                </span>
                                            </span>
                                        </label>
                                    @endforeach
                                @endforeach
                            </div>
                            <p class="text-xs text-gray-500 mt-1">Only the primary report sources above (including alternates in a story group) can be selected for approval.</p>
                        </fieldset>

                        <fieldset>
                            <legend class="block text-xs font-medium text-gray-500 mb-1">Scope *</legend>
                            <div class="flex flex-wrap gap-4 text-sm">
                                <label class="flex items-center gap-2">
                                    <input type="radio" name="scope" value="airport" @checked($selectedScopeOld === 'airport')> One airport
                                </label>
                                <label class="flex items-center gap-2">
                                    <input type="radio" name="scope" value="multiple_airports" @checked($selectedScopeOld === 'multiple_airports')> Multiple airports
                                </label>
                                <label class="flex items-center gap-2">
                                    <input type="radio" name="scope" value="country" @checked($selectedScopeOld === 'country')> Whole country @if($countryForScope) — {{ $countryForScope }}@endif
                                </label>
                            </div>
                            <p class="text-xs text-gray-500 mt-1">
                                One airport: check exactly one airport. Multiple airports: check at least two (only the checked airports are covered).
                                Whole country: covers every airport in {{ $countryForScope ?: 'the report country' }}; checked airports are recorded as the affected list.
                            </p>

                            <div class="mt-3">
                                <p class="text-xs font-medium text-gray-500 mb-1">Affected airports</p>
                                @if(!empty($candidateAirports))
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        @foreach($candidateAirports as $airportOption)
                                            <label class="flex items-center gap-2 text-sm">
                                                <input type="checkbox" name="airports[]" value="{{ $airportOption['iata'] }}" @checked(in_array($airportOption['iata'], $selectedAirportsOld, true))>
                                                <span>
                                                    {{ $airportOption['iata'] }} — {{ $airportOption['name'] }}
                                                    @if(!empty($airportOption['is_probe_only']))
                                                        <span class="text-xs text-amber-600">(probe context only)</span>
                                                    @elseif(!empty($airportOption['is_primary_supported']))
                                                        <span class="text-xs text-green-600">(primary sources)</span>
                                                    @endif
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="text-xs text-gray-500">No specific airport is listed in the reviewed report; only whole-country scope can be approved.</p>
                                @endif
                            </div>

                            <div class="bg-amber-50 border border-amber-200 rounded-md p-3 mt-3 text-sm text-amber-900">
                                <p class="font-semibold mb-1">Country scope warning</p>
                                <p class="mb-2">Choosing "Whole country" records a country-wide event covering all airports in {{ $countryForScope ?: 'the report country' }}. Only choose it when the reviewed sources support nationwide impact.</p>
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" name="country_scope_ack" value="1" @checked(old('country_scope_ack')) class="mt-0.5">
                                    <span>I understand that whole-country scope covers all airports in {{ $countryForScope ?: 'the report country' }} and confirm the reviewed sources support it.</span>
                                </label>
                            </div>
                        </fieldset>

                        <label class="flex items-start gap-2 text-sm font-medium bg-gray-50 border border-gray-200 rounded-md p-3">
                            <input type="checkbox" name="dates_confirmed" value="accepted" required @checked(old('dates_confirmed') === 'accepted') class="mt-0.5">
                            <span>I confirm the event start/end dates above are the event dates I reviewed — not merely source publication dates.</span>
                        </label>

                        <label class="flex items-start gap-2 text-sm font-medium bg-gray-50 border border-gray-200 rounded-md p-3">
                            <input type="checkbox" name="reviewed" value="1" required @checked(old('reviewed')) class="mt-0.5">
                            <span>I reviewed the linked sources.</span>
                        </label>

                        <div>
                            <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded">Approve and Add to EoC Database</button>
                        </div>
                    </form>
                </div>
            @endif
        </section>

        @if($r['probe']['searched'])
            <section class="bg-white p-6 rounded shadow mb-6">
                <h3 class="font-bold text-lg mb-1">Other airports / country-wide check — {{ $r['probe']['country'] }}</h3>
                <p class="text-xs text-gray-500 mb-3">{{ $r['probe']['note'] }} {{ $r['probe']['reason'] }}</p>
                @if(!empty($r['probe']['results']))
                    <ul class="space-y-2 text-sm">
                        @foreach($r['probe']['results'] as $probeSource)
                            <li class="border-t pt-2">
                                <a href="{{ $probeSource['linkUrl'] ?: $probeSource['url'] }}" target="_blank" rel="noopener" class="text-blue-700 hover:underline font-medium">{{ $probeSource['title'] ?: $probeSource['url'] }}</a>
                                <div class="text-xs text-gray-500 mt-1">
                                    {{ $probeSource['publisher'] !== '' ? $probeSource['publisher'] : 'Publisher not identified' }} · {{ $probeSource['publisherDomain'] ?: '—' }} · <span class="font-semibold">{{ $probeSource['tierLabel'] }}</span>@if($probeSource['date']) · {{ \Carbon\Carbon::parse($probeSource['date'])->format('d/m/Y') }}@endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-gray-500">The probe returned no additional source-backed airports or nationwide coverage.</p>
                @endif
            </section>
        @endif

        <section class="mb-6">
            <h3 class="font-bold text-lg mb-3">In our EoC database (existing records only)</h3>
            @forelse($result['localEvents'] as $event)
                <article class="bg-white p-4 rounded shadow mb-2">
                    <p class="font-semibold">{{ $event['start_label'] }}@if($event['end_label'] && $event['end_label'] !== $event['start_label']) – {{ $event['end_label'] }} @endif · {{ $event['event_type'] }} · {{ $event['scope'] }} · {{ ($event['grade'] ?? '') === 'official_record' ? 'Official Record' : (($event['grade'] ?? '') === 'reputable_reporting' ? 'Reputable Reporting' : 'Unverified Lead') }}</p>
                    <p class="text-sm text-gray-700 mt-1">{{ $event['description'] }}</p>
                    @if($event['source_url'])
                        <p class="text-xs mt-1"><a href="{{ $event['source_url'] }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">Source: {{ $event['source_name'] ?? $event['source_url'] }}</a></p>
                    @endif
                </article>
            @empty
                <p class="text-gray-500 text-sm">No EoC event recorded locally for this search.</p>
            @endforelse
        </section>

        @if(!empty($result['engineErrors']))
            <details class="text-sm text-gray-600 mb-6">
                <summary class="cursor-pointer">Sources that could not be searched ({{ count($result['engineErrors']) }})</summary>
                <ul class="list-disc ml-5 mt-2">
                    @foreach($result['engineErrors'] as $engine => $message)
                        <li>{{ $engine }}: {{ $message }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    @elseif($result && empty($result['question']))
        @php
            $a = $result['analysis'];
            $reviewDateLabel = !empty($result['date']) ? ' on '.\Carbon\Carbon::parse($result['date'])->format('j F Y') : '';
            $reviewQuestion = ($result['countryMode'] ?? false)
                ? 'Were there nationwide disruptions in '.($result['countryName'] ?? 'this country').$reviewDateLabel.'?'
                : 'Did '.$result['airportCode'].' airport have a disruption'.$reviewDateLabel.'?';
            $reviewUrl = route('search.live', ['q' => $reviewQuestion]).'#approve-eoc';
        @endphp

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
                        {{ $result['filteredOutCount'] }} candidate(s) removed.
                        @if(!empty($result['filteredOutReasons']))
                            @php
                                $reasonText = collect($result['filteredOutReasons'])->map(function($count, $reason) {
                                    $labels = [
                                        'wrong_location' => 'wrong location or unrelated airport',
                                        'date_out_of_range' => 'date out of range',
                                        'no_event_category' => 'no aviation event category',
                                        'no_location_match' => 'no location match',
                                        'event_type_mismatch' => 'event type mismatch',
                                        'low_relevance' => 'low relevance score',
                                        'too_old' => 'too old for dated search',
                                    ];
                                    $label = $labels[$reason] ?? $reason;
                                    return $count > 1 ? $label . " (×{$count})" : $label;
                                })->implode(', ');
                            @endphp
                            : {{ $reasonText }}
                        @else
                            not accepted (non-English script, missing publisher info, or other relevance criteria).
                        @endif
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
                        @if($item['displayOnly'] ?? false)
                            <span class="text-xs text-amber-700 font-medium ml-2">{{ __(\App\Services\Search\DisplayOnlySources::BraveLimitation) }}</span>
                        @endif
                    </p>
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $item['engine'] }} · {{ $item['source'] }}@if(!empty($item['tierLabel'])) · <span class="font-semibold">{{ $item['tierLabel'] }}</span> @endif @if(!empty($item['date'])) · {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }} @else · <span class="text-amber-700 font-medium">Date not stated</span> @endif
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
                            <input type="hidden" name="search_date" value="{{ $result['date'] ?? '' }}">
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
                <p class="text-gray-500 text-sm">No live results from Google News for this search.</p>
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
                            @if($item['displayOnly'] ?? false)
                                <span class="text-xs text-amber-700 font-medium ml-2">{{ __(\App\Services\Search\DisplayOnlySources::BraveLimitation) }}</span>
                            @endif
                        </p>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ $item['engine'] }} · {{ $item['source'] }} · <span class="font-semibold">Unverified</span> @if(!empty($item['date'])) · {{ \Carbon\Carbon::parse($item['date'])->format('d/m/Y') }} @else · <span class="text-amber-700 font-medium">Date not stated</span> @endif
                        </p>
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
                                <input type="hidden" name="search_date" value="{{ $result['date'] ?? '' }}">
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
