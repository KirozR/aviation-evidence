@extends('layouts.app')

@section('content')
    <section class="rounded-2xl shadow-lg px-6 py-8 sm:px-10 sm:py-10 mb-8 text-white" style="background:linear-gradient(135deg,#0f2b46 0%,#1d4ed8 100%)">
        <p class="text-[11px] sm:text-xs font-semibold uppercase tracking-[0.2em] text-sky-200 mb-3">EC261 · UK261 claim assessment</p>
        <h2 class="text-2xl sm:text-3xl font-bold leading-tight mb-3">Assess every claim with evidence you can cite.</h2>
        <p class="text-sky-100 text-sm sm:text-base max-w-2xl mb-6">Search the verified extraordinary-circumstances database, run a live source check for any airport, then decide — the system recommends, you decide.</p>
        <div class="flex flex-wrap gap-3">
            <a href="{{ route('search.live') }}" class="ae-hero-primary inline-flex items-center gap-2 bg-white text-blue-800 font-semibold px-5 py-2.5 rounded-lg shadow hover:bg-sky-50">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8z"/></svg>
                Live Event Search
            </a>
            <a href="{{ route('eoc.index') }}" class="inline-flex items-center gap-2 border border-white/50 text-white font-semibold px-5 py-2.5 rounded-lg hover:bg-white/10">
                Search EoC Events
            </a>
        </div>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-8">
            <div class="rounded-xl bg-white/10 px-4 py-3">
                <p class="text-2xl font-bold">{{ $eocTotal ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">EoC events recorded</p>
            </div>
            <div class="rounded-xl bg-white/10 px-4 py-3">
                <p class="text-2xl font-bold">{{ $openClaims ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Open claims</p>
            </div>
            <div class="rounded-xl bg-white/10 px-4 py-3">
                <p class="text-2xl font-bold">{{ $trustedDomains ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Trusted sources learned</p>
            </div>
            <div class="rounded-xl bg-white/10 px-4 py-3">
                <p class="text-2xl font-bold">{{ $courtDecisions ?? 0 }}</p>
                <p class="text-xs text-sky-200 uppercase tracking-wide">Court decisions</p>
            </div>
        </div>
    </section>

    <h2 class="text-2xl font-bold mb-6">Dashboard</h2>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <a href="{{ route('eoc.index') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-6 border-l-4 border-red-500 group">
            <span class="inline-flex w-10 h-10 rounded-lg bg-red-50 text-red-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l2.5 2.5"/><circle cx="12" cy="12" r="9"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">EOC Events</h3>
            <p class="text-gray-600 text-sm mb-3">Search all recorded extraordinary-circumstance events by airport, airline, country, type or date.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Open database →</span>
        </a>
        <a href="{{ route('search.airline') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-6 group">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Airline Strikes</h3>
            <p class="text-gray-600 text-sm mb-3">Search by airline name and date for strikes and disruptions.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Search airline →</span>
        </a>
        <a href="{{ route('claims.index') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-6 group">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Claims</h3>
            <p class="text-gray-600 text-sm mb-3">Import, assess, and track EC261/UK261 claims.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Open claims queue →</span>
        </a>
        <a href="{{ route('search.cases') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-6 group">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path stroke-linecap="round" stroke-linejoin="round" d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Court Decisions</h3>
            <p class="text-gray-600 text-sm mb-3">Landmark EC261/UK261 judgments and the principles for extraordinary circumstances.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Read judgments →</span>
        </a>
        <a href="{{ route('search.live') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-6 border-l-4 border-blue-500 group">
            <span class="inline-flex w-10 h-10 rounded-lg bg-blue-50 text-blue-600 items-center justify-center mb-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2 3 14h7l-1 8 10-12h-7l1-8z"/></svg>
            </span>
            <h3 class="font-semibold text-lg mb-2">Live Event Search</h3>
            <p class="text-gray-600 text-sm mb-3">Search live news and web sources for any airport, with an analytical report of affected airports and scope.</p>
            <span class="text-sm font-medium text-blue-600 group-hover:underline">Search live sources →</span>
        </a>
    </div>

    @if(auth()->user()->isAdmin())
    <div class="mt-8">
        <h3 class="text-lg font-semibold mb-4">Admin Panel</h3>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <a href="{{ route('admin.users') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Manage Users</p>
            </a>
            <a href="{{ route('admin.audit') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Audit Log</p>
            </a>
            <a href="{{ route('admin.settings') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-4">
                <p class="font-medium">Settings</p>
            </a>
            <a href="{{ route('data.coverage') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-4 border-l-4 border-indigo-500">
                <p class="font-medium">Data Coverage Gaps</p>
            </a>
            <a href="{{ route('admin.eoc.import') }}" class="ae-card bg-white rounded-xl border border-gray-200 shadow p-4 border-l-4 border-emerald-500">
                <p class="font-medium">Import EoC Data (CSV)</p>
            </a>
        </div>
    </div>
    @endif

    <div class="mt-8 mb-8">
        <h3 class="text-lg font-semibold mb-4">Latest EoC Events <span class="text-sm font-normal text-gray-500">({{ $eocTotal ?? 0 }} recorded in total)</span> <a href="{{ route('eoc.index') }}" class="text-sm text-blue-600 hover:underline font-normal">View all events →</a></h3>
        <div class="bg-white rounded-xl border border-gray-200 shadow px-5">
            @forelse($latestEocEvents ?? [] as $event)
                <article class="ae-card py-4 border-b border-gray-200 last:border-0 hover:bg-gray-50 rounded-lg px-3 -mx-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-sm font-medium">{{ $event->start_date->format('d/m/Y') }}@if($event->end_date && $event->end_date->ne($event->start_date)) – {{ $event->end_date->format('d/m/Y') }} @endif</p>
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
