<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        .ae-hero-primary{background-color:#00c389;color:#052e22}
        .ae-hero-primary:hover{background-color:#2bd69f}
        a, button { transition: background-color .2s ease, transform .2s ease, color .2s ease; }
        @keyframes ae-float { 0%,100% { transform: translateY(0); } 50% { transform: translateY(-6px); } }
        .ae-float { animation: ae-float 5s ease-in-out infinite; }
        @keyframes ae-dash { to { stroke-dashoffset: -22; } }
        .ae-route-path { animation: ae-dash 1.2s linear infinite; }
        @keyframes ae-drift { from { transform: translateX(-26px); } to { transform: translateX(26px); } }
        .ae-cloud { animation: ae-drift 16s ease-in-out infinite alternate; }
        .ae-cloud-slow { animation-duration: 24s; }
        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after { animation-duration: .01ms !important; animation-iteration-count: 1 !important; transition-duration: .01ms !important; }
        }
    </style>
</head>
<body class="min-h-screen relative overflow-hidden text-white" style="background:linear-gradient(160deg,#0f2b46 0%,#123e6b 45%,#1d6fdc 100%)">
    {{-- Sky decorations (DESIGN.md §7): contour rings, glows, dotted flight path --}}
    <svg class="absolute -top-32 -right-32 w-[520px] h-[520px] opacity-25 pointer-events-none" viewBox="0 0 420 420" fill="none" aria-hidden="true">
        <circle cx="210" cy="210" r="60" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="110" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="160" stroke="white" stroke-width="1"/>
        <circle cx="210" cy="210" r="205" stroke="white" stroke-width="1"/>
    </svg>
    <div class="absolute -left-24 bottom-0 w-96 h-96 rounded-full blur-3xl pointer-events-none" style="background:rgba(0,195,137,.30)" aria-hidden="true"></div>
    <div class="absolute right-1/4 top-24 w-72 h-72 rounded-full blur-3xl pointer-events-none" style="background:rgba(56,189,248,.35)" aria-hidden="true"></div>
    <div class="ae-cloud absolute left-[8%] top-[18%] w-56 h-16 rounded-full bg-white/10 blur-xl pointer-events-none" aria-hidden="true"></div>
    <div class="ae-cloud ae-cloud-slow absolute right-[12%] top-[62%] w-72 h-20 rounded-full bg-white/10 blur-xl pointer-events-none" aria-hidden="true"></div>
    <svg class="absolute bottom-24 left-0 w-full opacity-50 pointer-events-none" viewBox="0 0 1200 120" fill="none" aria-hidden="true" preserveAspectRatio="none">
        <path class="ae-route-path" d="M-10 95 C 300 10, 650 130, 1210 35" stroke="white" stroke-width="2" stroke-dasharray="1 10" stroke-linecap="round"/>
    </svg>

    <main class="relative z-10 min-h-screen flex flex-col items-center justify-center px-6 py-16 text-center">
        <span class="ae-float inline-flex w-14 h-14 rounded-2xl bg-gradient-to-br from-blue-500 to-blue-700 shadow-lg items-center justify-center mb-6" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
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
</body>
</html>
