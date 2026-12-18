<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script>
        // Theme init (must run before CSS loads to avoid a flash of the
        // wrong theme): stored choice in localStorage "theme", else the
        // OS preference. Migrates the legacy "aviation-theme" key once.
        (function () {
            try {
                var stored = localStorage.getItem('theme');
                if (stored === null && localStorage.getItem('aviation-theme') !== null) {
                    stored = localStorage.getItem('aviation-theme');
                    localStorage.setItem('theme', stored);
                }
                var dark = stored ? stored === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (dark) { document.documentElement.classList.add('dark'); }
            } catch (e) {}
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen antialiased">
    <nav class="ae-nav sticky top-0 z-40 shadow-md">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-4">
            <a href="{{ route('dashboard') }}" class="ae-brand flex items-center gap-3 shrink-0">
                <span class="ae-icon-tile w-9 h-9 rounded-xl shadow flex items-center justify-center text-white" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" class="ae-plane w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
                </span>
                <span class="leading-tight">
                    <span class="block text-slate-200 font-bold text-lg">Aviation Evidence</span>
                    <span class="hidden sm:block text-[11px] uppercase tracking-widest text-slate-300">EC261 · UK261 evidence platform</span>
                </span>
            </a>

            @auth
            <div class="hidden md:flex items-center gap-1 text-sm overflow-x-auto">
                <a href="{{ route('dashboard') }}" class="ae-nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}">Dashboard</a>
                <a href="{{ route('claims.index') }}" class="ae-nav-link {{ request()->routeIs('claims.*') ? 'active' : '' }}">Claims</a>
                <a href="{{ route('eoc.index') }}" class="ae-nav-link {{ request()->routeIs('eoc.index') ? 'active' : '' }}">EOC Events</a>
                <a href="{{ route('search.live') }}" class="ae-nav-link inline-flex items-center gap-2 {{ request()->routeIs('search.live') ? 'active' : '' }}"><span class="ae-live-dot w-2 h-2 rounded-full bg-emerald-400 inline-block"></span>Live Search</a>
                <a href="{{ route('search.cases') }}" class="ae-nav-link {{ request()->routeIs('search.cases') ? 'active' : '' }}">Court Cases</a>
            </div>
            @endauth

            <div class="flex items-center gap-2 sm:gap-3 text-sm shrink-0">
                @auth
                    <span class="hidden lg:block text-slate-300">{{ auth()->user()->name }} <span class="text-slate-400">({{ auth()->user()->role }})</span></span>
                @endauth
                <button id="theme-toggle" type="button" aria-label="Toggle dark mode" aria-pressed="false" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-white/30 text-slate-200 hover:bg-white/10 hover:text-white">
                    <svg id="theme-icon-moon" xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z"/></svg>
                    <svg id="theme-icon-sun" xmlns="http://www.w3.org/2000/svg" class="hidden w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path stroke-linecap="round" d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
                    <span id="theme-toggle-label">Dark</span>
                </button>
                @auth
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="px-3 py-1.5 rounded-full text-red-300 hover:bg-red-500/20 hover:text-red-200">Logout</button>
                </form>
                @endauth
            </div>
        </div>
        @auth
        <div class="md:hidden px-4 pb-3 flex gap-1 text-sm overflow-x-auto">
            <a href="{{ route('dashboard') }}" class="ae-nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}">Dashboard</a>
            <a href="{{ route('claims.index') }}" class="ae-nav-link {{ request()->routeIs('claims.*') ? 'active' : '' }}">Claims</a>
            <a href="{{ route('eoc.index') }}" class="ae-nav-link {{ request()->routeIs('eoc.index') ? 'active' : '' }}">EOC Events</a>
            <a href="{{ route('search.live') }}" class="ae-nav-link {{ request()->routeIs('search.live') ? 'active' : '' }}">Live Search</a>
            <a href="{{ route('search.cases') }}" class="ae-nav-link {{ request()->routeIs('search.cases') ? 'active' : '' }}">Court Cases</a>
        </div>
        @endauth
    </nav>

    <main class="max-w-6xl mx-auto mt-8 px-4 sm:px-6">
        @yield('content')
    </main>

    <footer class="max-w-6xl mx-auto px-4 sm:px-6 mt-12 mb-8">
        <p class="text-xs text-gray-500 text-center">Human decides · system recommends — free sources only · every EoC event carries its source</p>
    </footer>

    <script>
        (function () {
            var b = document.getElementById('theme-toggle');
            var moon = document.getElementById('theme-icon-moon');
            var sun = document.getElementById('theme-icon-sun');
            var label = document.getElementById('theme-toggle-label');
            function sync() {
                if (!b) return;
                var dark = document.documentElement.classList.contains('dark');
                b.setAttribute('aria-pressed', dark ? 'true' : 'false');
                if (label) label.textContent = dark ? 'Light' : 'Dark';
                if (moon) moon.classList.toggle('hidden', dark);
                if (sun) sun.classList.toggle('hidden', !dark);
            }
            sync();
            if (b) b.addEventListener('click', function () {
                var dark = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
                sync();
            });
        })();
    </script>
    <script>
        // Motion enhancements (DESIGN.md §8): scroll reveals + stat count-ups.
        // Fully disabled under prefers-reduced-motion; no-JS keeps final states.
        (function () {
            var reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (reduced) { return; }

            var reveal = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('in');
                        reveal.unobserve(entry.target);
                    }
                });
            }, { threshold: 0.12 });
            document.querySelectorAll('.ae-reveal').forEach(function (el) { reveal.observe(el); });

            document.querySelectorAll('[data-count]').forEach(function (el) {
                var target = parseInt(el.getAttribute('data-count'), 10) || 0;
                var duration = 900, start = null;
                function step(ts) {
                    if (!start) start = ts;
                    var p = Math.min((ts - start) / duration, 1);
                    var eased = 1 - Math.pow(1 - p, 3);
                    el.textContent = Math.round(target * eased).toLocaleString();
                    if (p < 1) requestAnimationFrame(step);
                }
                requestAnimationFrame(step);
            });
        })();
    </script>
</body>
</html>
