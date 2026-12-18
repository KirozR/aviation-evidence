<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Aviation Evidence</title>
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
<body class="min-h-screen flex items-center justify-center relative">
    <button id="theme-toggle" type="button" aria-label="Toggle dark mode" aria-pressed="false" class="absolute top-4 right-4 z-20 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border text-sm" style="border-color:var(--ae-border-2);color:var(--ae-text)">
        <svg id="theme-icon-moon" xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z"/></svg>
        <svg id="theme-icon-sun" xmlns="http://www.w3.org/2000/svg" class="hidden w-4 h-4" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path stroke-linecap="round" d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
        <span id="theme-toggle-label">Dark</span>
    </button>
    <div class="max-w-md w-full ae-surface rounded-2xl shadow-xl border border-gray-100 p-8 mx-4">
        <span class="mx-auto mb-4 w-12 h-12 rounded-2xl bg-blue-600 text-white shadow flex items-center justify-center" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" width="24" height="24" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
        </span>
        <h1 class="text-2xl font-bold text-center">Aviation Evidence</h1>
        <p class="text-center text-sm text-gray-500 mb-6 mt-1">Sign in to your evidence workspace</p>
        <form method="POST" action="{{ route('login') }}">
            @csrf
            <div class="mb-4">
                <label for="email" class="block text-sm font-medium text-gray-700 mb-1">Email</label>
                <input type="email" name="email" id="email" value="{{ old('email') }}" required autofocus
                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500">
                @error('email')
                    <p class="text-red-500 text-sm mt-1">{{ $message }}</p>
                @enderror
            </div>
            <div class="mb-4">
                <label for="password" class="block text-sm font-medium text-gray-700 mb-1">Password</label>
                <input type="password" name="password" id="password" required
                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500">
            </div>
            <div class="mb-6">
                <label class="flex items-center">
                    <input type="checkbox" name="remember" class="mr-2">
                    <span class="text-sm text-gray-600">Remember me</span>
                </label>
            </div>
            <button type="submit" class="w-full bg-blue-600 text-white py-2.5 px-4 rounded-full hover:bg-blue-700 font-semibold shadow">
                Sign In
            </button>
        </form>
    </div>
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
