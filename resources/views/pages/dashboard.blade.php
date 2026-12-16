@extends('layouts.app')

@section('content')
    <section class="ae-hero relative overflow-hidden rounded-3xl shadow-xl px-6 py-10 sm:px-10 sm:py-12 mb-8 text-white">
        {{-- Sky decorations (DESIGN.md §7): contour rings, ambient glows, dotted flight path --}}
        <svg class="absolute -top-28 -right-28 w-[420px] h-[420px] opacity-25 pointer-events-none" width="420" height="420" viewBox="0 0 420 420" fill="none" aria-hidden="true">
            <circle cx="210" cy="210" r="60" stroke="white" stroke-width="1"/>
            <circle cx="210" cy="210" r="110" stroke="white" stroke-width="1"/>
            <circle cx="210" cy="210" r="160" stroke="white" stroke-width="1"/>
            <circle cx="210" cy="210" r="205" stroke="white" stroke-width="1"/>
        </svg>
        <div class="ae-glow absolute -left-20 top-10 w-64 h-64 rounded-full blur-3xl pointer-events-none" style="background:rgba(56,189,248,.35)" aria-hidden="true"></div>
        <div class="ae-glow absolute -bottom-24 right-24 w-80 h-80 rounded-full blur-3xl pointer-events-none" style="background:rgba(0,195,137,.35)" aria-hidden="true"></div>
        <svg class="absolute bottom-4 left-0 w-full opacity-50 pointer-events-none" width="1200" height="120" viewBox="0 0 1200 120" fill="none" aria-hidden="true" preserveAspectRatio="none">
            <path class="ae-route-path" d="M-10 95 C 300 10, 650 130, 1210 35" stroke="white" stroke-width="2" stroke-dasharray="1 10" stroke-linecap="round"/>
        </svg>
        <svg class="ae-float absolute right-14 bottom-10 w-7 h-7 pointer-events-none" style="color:#2bd69f" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
        <div class="relative z-10">
        <p class="text-[11px] sm:text-xs font-semibold uppercase tracking-[0.2em] text-sky-200 mb-3">EC261 · UK261 claim assessment</p>
        <h2 class="text-2xl sm:text-4xl font-bold leading-tight mb-3">Assess every claim with evidence you can cite.</h2>
        <p class="text-sky-100 text-sm sm:text-base max-w-2xl mb-7">Search the verified extraordinary-circumstances database, run a live source check for any airport, then decide — the system recommends, you decide.</p>
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('search.live') }}" class="ae-hero-primary inline-flex items-center gap-2 font-semibold px-6 py-3 rounded-full shadow-lg hover:-translate-y-0.5">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8z"/></svg>
                Live Event Search
            </a>
            <a href="{{ route('eoc.index') }}" class="inline-flex items-center gap-2 border border-white/60 text-white font-semibold px-6 py-3 rounded-full hover:bg-white/10 hover:-translate-y-0.5">
                Search EoC Events
            </a>
        </div>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-8">
            <div class="rounded-2xl bg-white/10 border border-white/15 backdrop-blur px-5 py-4">
                <p class="text-2xl font-bold" data-count="{{ $eocTotal ?? 0 }}">{{ $eocTotal ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">EoC events recorded</p>
            </div>
            <div class="rounded-2xl bg-white/10 border border-white/15 backdrop-blur px-5 py-4">
                <p class="text-2xl font-bold" data-count="{{ $openClaims ?? 0 }}">{{ $openClaims ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Open claims</p>
            </div>
            <div class="rounded-2xl bg-white/10 border border-white/15 backdrop-blur px-5 py-4">
                <p class="text-2xl font-bold" data-count="{{ $trustedDomains ?? 0 }}">{{ $trustedDomains ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Trusted sources learned</p>
            </div>
            <div class="rounded-2xl bg-white/10 border border-white/15 backdrop-blur px-5 py-4">
                <p class="text-2xl font-bold" data-count="{{ $courtDecisions ?? 0 }}">{{ $courtDecisions ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Court decisions</p>
            </div>
        </div>
        </div>
    </section>

    @if(!empty($topSources) && $topSources->isNotEmpty())
    <section class="ae-reveal mb-8" aria-label="Trusted sources behind our evidence">
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-gray-500 mb-3">Trusted sources behind our evidence — learned from verified links</p>
        <div class="ae-marquee-wrap rounded-2xl">
            <div class="ae-marquee py-1">
                @foreach([0, 1] as $copy)
                <div class="flex gap-3 pr-3 shrink-0" @if($copy) aria-hidden="true" @endif>
                    @foreach($topSources as $domain => $count)
                        @php $palette = ['#33526e','#3d5a4a','#6b5636','#6e3a3a','#4a4460','#595959','#2f5d6e','#555560']; $color = $palette[abs(crc32($domain)) % count($palette)]; @endphp
                        <span class="inline-flex items-center gap-2.5 bg-white border border-gray-200 rounded-full pl-1.5 pr-4 py-1.5 shadow-sm shrink-0">
                            <span class="w-7 h-7 rounded-full text-xs font-bold flex items-center justify-center" style="background-color:{{ $color }};color:#ededee">{{ strtoupper(substr($domain, 0, 1)) }}</span>
                            <span class="text-sm font-medium text-gray-700">{{ $domain }}</span>
                            <span class="text-[11px] text-gray-400">{{ $count }} events</span>
                        </span>
                    @endforeach
                </div>
                @endforeach
            </div>
        </div>
    </section>
    @endif

    <h2 class="text-2xl font-bold mb-6">Dashboard</h2>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <a href="{{ route('eoc.index') }}" class="ae-card ae-reveal ae-surface rounded-xl border border-gray-200 shadow p-6 border-l-4 border-red-500 group">
            <span class="inline-flex w-10 h-10 rounded-xl bg-gradient-to-br from-red-500 to-rose-400 text-white shadow items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l2.5 2.5"/><circle cx="12" cy="12" r="9"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">EOC Events</h3>
            <p class="text-gray-600 text-sm mb-3">Search all recorded extraordinary-circumstance events by airport, airline, country, type or date.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Open database →</span>
        </a>
        <a href="{{ route('search.airline') }}" class="ae-card ae-reveal ae-surface rounded-xl border border-gray-200 shadow p-6 group" style="transition-delay:60ms">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Airline Strikes</h3>
            <p class="text-gray-600 text-sm mb-3">Search by airline name and date for strikes and disruptions.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Search airline →</span>
        </a>
        <a href="{{ route('claims.index') }}" class="ae-card ae-reveal ae-surface rounded-xl border border-gray-200 shadow p-6 group" style="transition-delay:120ms">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Claims</h3>
            <p class="text-gray-600 text-sm mb-3">Import, assess, and track EC261/UK261 claims.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Open claims queue →</span>
        </a>
        <a href="{{ route('search.cases') }}" class="ae-card ae-reveal ae-surface rounded-xl border border-gray-200 shadow p-6 group" style="transition-delay:180ms">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path stroke-linecap="round" stroke-linejoin="round" d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Court Decisions</h3>
            <p class="text-gray-600 text-sm mb-3">Landmark EC261/UK261 judgments and the principles for extraordinary circumstances.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Read judgments →</span>
        </a>
        <a href="{{ route('search.live') }}" class="ae-card ae-reveal ae-surface rounded-xl border border-gray-200 shadow p-6 border-l-4 border-blue-500 group" style="transition-delay:240ms">
            <span class="inline-flex w-10 h-10 rounded-xl bg-gradient-to-br from-emerald-400 to-teal-500 text-white shadow items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Live Event Search</h3>
            <p class="text-gray-600 text-sm mb-3">Search live news and web sources for any airport, with an analytical report of affected airports and scope.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Search live sources →</span>
        </a>
    </div>

    @if(auth()->user()->isAdmin())
    <div class="mt-8 ae-reveal">
        <h3 class="text-lg font-semibold mb-4">Admin Panel</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <a href="{{ route('admin.users') }}" class="ae-card ae-surface rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Manage Users</p>
            </a>
            <a href="{{ route('admin.audit') }}" class="ae-card ae-surface rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Audit Log</p>
            </a>
            <a href="{{ route('admin.settings') }}" class="ae-card ae-surface rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Settings</p>
            </a>
            <a href="{{ route('data.coverage') }}" class="ae-card ae-surface rounded-xl border border-gray-200 shadow p-4 border-l-4 border-indigo-500">
                <p class="font-medium">Data Coverage Gaps</p>
            </a>
            <a href="{{ route('admin.eoc.import') }}" class="ae-card ae-surface rounded-xl border border-gray-200 shadow p-4 border-l-4 border-emerald-500">
                <p class="font-medium">Import EoC Data (CSV)</p>
            </a>
        </div>
    </div>
    @endif

    <div class="mt-8 mb-8 ae-reveal">
        <h3 class="text-lg font-semibold mb-4">Latest EoC Events <span class="text-sm font-normal text-gray-500">({{ $eocTotal ?? 0 }} recorded in total)</span> <a href="{{ route('eoc.index') }}" class="text-sm text-blue-600 hover:underline font-normal">View all events →</a></h3>
        <div class="ae-surface rounded-xl border border-gray-200 shadow px-5">
            @forelse($latestEocEvents ?? [] as $event)
                <article class="ae-card py-4 border-b border-gray-200 last:border-0 hover:bg-gray-50 rounded-lg px-3 -mx-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-sm font-medium text-gray-800">{{ $event->start_date->format('d/m/Y') }}@if($event->end_date && $event->end_date->ne($event->start_date)) – {{ $event->end_date->format('d/m/Y') }} @endif</p>
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-gray-100 text-gray-700">{{ $event->event_type }}</span>
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-medium bg-gray-100 text-gray-700">{{ $event->scope }}</span>
                        @if($event->is_verified)
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-green-100 text-green-800">✓ Verified</span>
                        @endif
                    </div>
                    <p class="text-sm text-gray-600 mt-1.5">{{ \Illuminate\Support\Str::limit($event->description, 160) }}</p>
                    <p class="text-xs text-gray-500 mt-1">
                        {{ $event->airport?->iata_code ?? $event->airline?->iata_code ?? $event->country?->name ?? '—' }}
                        @if($event->source_url)· <a href="{{ $event->source_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ $event->source_name ?? 'Source' }}</a> @endif
                    </p>
                </article>
            @empty
                <p class="text-sm text-gray-500 py-4">No EoC events recorded yet. Use Live Event Search or EoC CSV import to add verified events.</p>
            @endforelse
        </div>
    </div>
@endsection
