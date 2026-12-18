<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script>
        // Theme init (before CSS, no flash): localStorage "theme", else OS.
        // Migrates the legacy "aviation-theme" key once.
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
<body class="ae-home-hero min-h-screen relative overflow-hidden">
    {{-- Sky decorations (DESIGN.md §7): contour rings, glows, dotted flight path --}}
    <svg class="absolute -top-32 -right-32 w-[520px] h-[520px] opacity-25 pointer-events-none" width="520" height="520" viewBox="0 0 420 420" fill="none" aria-hidden="true">
        <circle cx="210" cy="210" r="60" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="110" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="160" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="205" stroke="white" stroke-width="1"/>
    </svg>
    <div class="ae-glow absolute -left-24 bottom-0 w-96 h-96 rounded-full blur-3xl pointer-events-none" style="background:rgba(0,195,137,.30)" aria-hidden="true"></div>
    <div class="ae-glow absolute right-1/4 top-24 w-72 h-72 rounded-full blur-3xl pointer-events-none" style="background:rgba(56,189,248,.35)" aria-hidden="true"></div>
    <div class="ae-cloud absolute left-[8%] top-[18%] w-56 h-16 rounded-full bg-white/10 blur-xl pointer-events-none" aria-hidden="true"></div>
    <div class="ae-cloud ae-cloud-slow absolute right-[12%] top-[62%] w-72 h-20 rounded-full bg-white/10 blur-xl pointer-events-none" aria-hidden="true"></div>
    <svg class="absolute bottom-24 left-0 w-full opacity-50 pointer-events-none" width="1200" height="120" viewBox="0 0 1200 120" fill="none" aria-hidden="true" preserveAspectRatio="none">
        <path class="ae-route-path" d="M-10 95 C 300 10, 650 130, 1210 35" stroke="white" stroke-width="2" stroke-dasharray="1 10" stroke-linecap="round"/>
    </svg>

    <button id="theme-toggle" type="button" aria-label="Toggle dark mode" aria-pressed="false" class="absolute top-4 right-4 z-20 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-white/30 text-slate-200 hover:bg-white/10 hover:text-white text-sm">
        <svg id="theme-icon-moon" xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z"/></svg>
        <svg id="theme-icon-sun" xmlns="http://www.w3.org/2000/svg" class="hidden w-4 h-4" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path stroke-linecap="round" d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
        <span id="theme-toggle-label">Dark</span>
    </button>

    <main class="relative z-10 min-h-screen flex flex-col items-center justify-center px-6 py-16 text-center">
        <span class="ae-float ae-icon-tile inline-flex w-14 h-14 rounded-2xl shadow-lg items-center justify-center mb-6" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-7 h-7" width="28" height="28" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
        </span>
        <p class="text-[11px] sm:text-xs font-semibold uppercase tracking-[0.25em] text-sky-200 mb-3">EC261 · UK261 evidence platform</p>
        <h1 class="text-4xl sm:text-5xl font-bold mb-4">Aviation Evidence</h1>
        <p class="text-sky-100 text-lg max-w-xl mb-8">Disruption research, claim assessment, and legal evidence platform.</p>
        <a href="{{ route('login') }}" class="ae-hero-primary inline-flex items-center gap-2 py-3 px-8 rounded-full shadow-lg font-semibold text-lg hover:-translate-y-0.5">
            Sign In
            <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14m-6-6 6 6-6 6"/></svg>
        </a>
        <div class="flex flex-wrap justify-center gap-2 mt-10 text-xs sm:text-sm">
            <span class="px-4 py-2 rounded-full bg-white/10 border border-white/15 backdrop-blur">Verified EoC database</span>
            <span class="px-4 py-2 rounded-full bg-white/10 border border-white/15 backdrop-blur">Live airport event search</span>
            <span class="px-4 py-2 rounded-full bg-white/10 border border-white/15 backdrop-blur">EC261 / UK261 court decisions</span>
        </div>
        <p class="text-sky-300 text-xs mt-10">Human decides · system recommends — free sources only</p>
    </main>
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
</body>
</html>
