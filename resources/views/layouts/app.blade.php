<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>try{var t=localStorage.getItem('aviation-theme');if(t==='dark'||(!t&&window.matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('dark');}}catch(e){}</script>
    <style>
        /* Design tokens — see DESIGN.md (Stitch design-md skill) */
        body{background:linear-gradient(180deg,#dbeafe 0%,#eaf3ff 180px,#f3f4f6 420px)}
        html.dark body{background-color:#0f172a !important;background-image:none !important;color:#e2e8f0}
        html.dark .bg-white{background-color:#1e293b !important}
        html.dark .bg-gray-50,html.dark .bg-gray-100{background-color:#1e293b !important}
        html.dark .text-gray-800,html.dark .text-gray-700,html.dark .text-gray-600{color:#e2e8f0 !important}
        html.dark .text-gray-500,html.dark .text-gray-400{color:#94a3b8 !important}
        html.dark input,html.dark select,html.dark textarea{background-color:#0f172a;color:#e2e8f0;border-color:#334155}
        html.dark .border-gray-200,html.dark .border-gray-300{border-color:#334155 !important}
        html.dark .bg-blue-50{background-color:#172554 !important}
        html.dark .bg-green-50{background-color:#052e16 !important}
        html.dark .bg-red-50{background-color:#450a0a !important}
        html.dark .text-blue-800,html.dark .text-blue-700{color:#93c5fd !important}
        html.dark .text-green-800,html.dark .text-green-600{color:#86efac !important}
        html.dark .text-red-700,html.dark .text-red-600{color:#fca5a5 !important}
        html.dark .text-blue-600{color:#60a5fa !important}
        .ae-hero-primary{background-color:#00c389;color:#052e22}
        .ae-hero-primary:hover{background-color:#2bd69f}
        html.dark .ae-hero-primary{background-color:#00c389 !important;color:#052e22 !important}

        /* Interactive polish (DESIGN.md §4): whisper-soft lift on cards,
           smooth state changes on controls, visible keyboard focus. */
        a, button, input, select, textarea { transition: color .2s ease, background-color .2s ease, border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
        .ae-card { transition: transform .2s ease, box-shadow .2s ease, border-color .2s ease; }
        .ae-card:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(15,43,70,.12); }
        html.dark .ae-card:hover { box-shadow: 0 8px 24px rgba(0,0,0,.45); }
        a:focus-visible, button:focus-visible, input:focus-visible, select:focus-visible, textarea:focus-visible {
            outline: 2px solid #2563eb; outline-offset: 2px;
        }
        .ae-nav-link { border-radius: 9999px; padding: .4rem .85rem; color: #cbd5e1; white-space: nowrap; }
        .ae-nav-link:hover { background-color: rgba(255,255,255,.12); color: #fff; }
        .ae-nav-link.active { background-color: rgba(255,255,255,.18); color: #fff; font-weight: 600; }

        /* Motion & logos (DESIGN.md §8) */
        @keyframes ae-float { 0%,100% { transform: translateY(0) rotate(12deg); } 50% { transform: translateY(-8px) rotate(12deg); } }
        .ae-float { animation: ae-float 5s ease-in-out infinite; }
        @keyframes ae-dash { to { stroke-dashoffset: -22; } }
        .ae-route-path { animation: ae-dash 1.2s linear infinite; }
        @keyframes ae-marquee { to { transform: translateX(-50%); } }
        .ae-marquee { display: flex; width: max-content; animation: ae-marquee 36s linear infinite; }
        .ae-marquee-wrap { overflow: hidden; -webkit-mask-image: linear-gradient(90deg, transparent, #000 8%, #000 92%, transparent); mask-image: linear-gradient(90deg, transparent, #000 8%, #000 92%, transparent); }
        .ae-marquee-wrap:hover .ae-marquee, .ae-marquee-wrap:focus-within .ae-marquee { animation-play-state: paused; }
        .ae-reveal { opacity: 0; transform: translateY(14px); transition: opacity .5s ease, transform .5s ease; }
        .ae-reveal.in { opacity: 1; transform: none; }
        .ae-plane { transition: transform .35s ease; display: inline-block; }
        .ae-brand:hover .ae-plane { transform: translate(3px,-3px) rotate(10deg) scale(1.08); }
        .ae-live-dot { position: relative; }
        .ae-live-dot::after { content: ""; position: absolute; inset: -4px; border-radius: 9999px; border: 2px solid rgba(0,195,137,.7); animation: ae-ping 1.8s cubic-bezier(0,0,.2,1) infinite; }
        @keyframes ae-ping { 0% { transform: scale(.6); opacity: 1; } 80%,100% { transform: scale(1.5); opacity: 0; } }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; transition-duration: .01ms !important; }
            .ae-reveal { opacity: 1 !important; transform: none !important; }
        }
    </style>
</head>
<body class="bg-gray-100 min-h-screen antialiased">
    <nav class="sticky top-0 z-40 shadow-md" style="background-color:#0f2b46">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 py-3 flex items-center justify-between gap-4">
            <a href="{{ route('dashboard') }}" class="ae-brand flex items-center gap-3 shrink-0">
                <span class="w-9 h-9 rounded-xl bg-gradient-to-br from-blue-500 to-blue-700 shadow flex items-center justify-center text-white" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" class="ae-plane w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
                </span>
                <span class="leading-tight">
                    <span class="block text-white font-bold text-lg">Aviation Evidence</span>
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
                <button id="theme-toggle" type="button" class="px-3 py-1.5 rounded-full border border-white/30 text-slate-200 hover:bg-white/10 hover:text-white">Dark</button>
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
            function sync() { if (b) b.textContent = document.documentElement.classList.contains('dark') ? 'Light' : 'Dark'; }
            sync();
            if (b) b.addEventListener('click', function () {
                var d = document.documentElement.classList.toggle('dark');
                try { localStorage.setItem('aviation-theme', d ? 'dark' : 'light'); } catch (e) {}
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
