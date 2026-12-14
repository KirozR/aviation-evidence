<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>try{var t=localStorage.getItem('aviation-theme');if(t==='dark'||(!t&&window.matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('dark');}}catch(e){}</script>
    <style>
        html.dark body{background-color:#0f172a !important;color:#e2e8f0}
        html.dark .bg-white{background-color:#1e293b !important}
        html.dark .bg-gray-50,html.dark .bg-gray-100{background-color:#1e293b !important}
        html.dark .text-gray-800,html.dark .text-gray-700,html.dark .text-gray-600{color:#e2e8f0 !important}
        html.dark .text-gray-500,html.dark .text-gray-400{color:#94a3b8 !important}
        html.dark input,html.dark select,html.dark textarea{background-color:#0f172a;color:#e2e8f0;border-color:#334155}
    </style>
</head>
<body class="bg-gray-100 min-h-screen">
    <nav class="bg-white shadow-sm px-6 py-4 flex items-center justify-between">
        <h1 class="text-xl font-bold text-gray-800">Aviation Evidence</h1>
        <div class="flex items-center gap-4">
            <span class="text-sm text-gray-600">{{ auth()->user()->name }} ({{ auth()->user()->role }})</span>
            <button id="theme-toggle" type="button" class="text-sm text-gray-600 hover:text-gray-800">Dark</button>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="text-sm text-red-600 hover:text-red-800">Logout</button>
            </form>
        </div>
    </nav>
    <main class="max-w-6xl mx-auto mt-8 px-6">
        <h2 class="text-2xl font-bold mb-6">Dashboard</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <a href="{{ route('eoc.index') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition border-l-4 border-red-500">
                <h3 class="font-semibold text-lg mb-2">EOC Events</h3>
                <p class="text-gray-600 text-sm">Search all recorded extraordinary-circumstance events by airport, airline, country, type or date.</p>
            </a>
            <a href="{{ route('search.airline') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition">
                <h3 class="font-semibold text-lg mb-2">Airline Strikes</h3>
                <p class="text-gray-600 text-sm">Search by airline name and date for strikes and disruptions.</p>
            </a>
            <a href="{{ route('claims.index') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition">
                <h3 class="font-semibold text-lg mb-2">Claims</h3>
                <p class="text-gray-600 text-sm">Import, assess, and track EC261/UK261 claims.</p>
            </a>
            <a href="{{ route('search.cases') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition">
                <h3 class="font-semibold text-lg mb-2">Court Decisions</h3>
                <p class="text-gray-600 text-sm">Landmark EC261/UK261 judgments and the principles for extraordinary circumstances.</p>
            </a>
            <a href="{{ route('search.live') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition border-l-4 border-blue-500">
                <h3 class="font-semibold text-lg mb-2">Live Event Search</h3>
                <p class="text-gray-600 text-sm">Search live news and web sources for any airport, with an analytical report of affected airports and scope.</p>
            </a>
        </div>
        @if(auth()->user()->isAdmin())
        <div class="mt-8">
            <h3 class="text-lg font-semibold mb-4">Admin Panel</h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <a href="{{ route('admin.users') }}" class="bg-white rounded-lg shadow p-4 hover:shadow-md transition">
                    <p class="font-medium">Manage Users</p>
                </a>
                <a href="{{ route('admin.audit') }}" class="bg-white rounded-lg shadow p-4 hover:shadow-md transition">
                    <p class="font-medium">Audit Log</p>
                </a>
                <a href="{{ route('admin.settings') }}" class="bg-white rounded-lg shadow p-4 hover:shadow-md transition">
                    <p class="font-medium">Settings</p>
                </a>
                <a href="{{ route('data.coverage') }}" class="bg-white rounded-lg shadow p-4 hover:shadow-md transition border-l-4 border-indigo-500">
                    <p class="font-medium">Data Coverage Gaps</p>
                </a>
                <a href="{{ route('admin.eoc.import') }}" class="bg-white rounded-lg shadow p-4 hover:shadow-md transition border-l-4 border-emerald-500">
                    <p class="font-medium">Import EoC Data (CSV)</p>
                </a>
            </div>
        </div>
        @endif

        <div class="mt-8 mb-8">
            <h3 class="text-lg font-semibold mb-4">Latest EoC Events <span class="text-sm font-normal text-gray-500">({{ $eocTotal ?? 0 }} recorded in total)</span> <a href="{{ route('eoc.index') }}" class="text-sm text-blue-600 hover:underline font-normal">View all events →</a></h3>
            <div class="bg-white rounded-lg shadow p-4">
                @forelse($latestEocEvents ?? [] as $event)
                    <div class="py-3 border-b border-gray-200 last:border-0">
                        <p class="text-sm font-medium">{{ $event->start_date->format('d/m/Y') }}@if($event->end_date && $event->end_date->ne($event->start_date)) – {{ $event->end_date->format('d/m/Y') }} @endif · {{ $event->event_type }} · {{ $event->scope }}</p>
                        <p class="text-sm text-gray-600 mt-1">{{ \Illuminate\Support\Str::limit($event->description, 160) }}</p>
                        <p class="text-xs text-gray-500 mt-1">
                            {{ $event->airport?->iata_code ?? $event->airline?->iata_code ?? $event->country?->name ?? '—' }}
                            @if($event->source_url)· <a href="{{ $event->source_url }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ $event->source_name ?? 'Source' }}</a> @endif
                        </p>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No EoC events recorded yet. Use Live Event Search or EoC CSV import to add verified events.</p>
                @endforelse
            </div>
        </div>
    </main>
    <script>
        (function () {
            var b = document.getElementById('theme-toggle');
            function sync() { if (b) b.textContent = document.documentElement.classList.contains('dark') ? 'Light' : 'Dark'; }
            sync();
            if (b) b.addEventListener('click', function () {
                var d = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('aviation-theme', d ? 'dark' : 'light'); } catch (e) {}
                sync();
            });
        })();
    </script>
</body>
</html>
