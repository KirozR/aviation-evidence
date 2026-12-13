<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>try{var t=localStorage.getItem('aviation-theme');if(t==='dark'||(!t&&window.matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('dark');}}catch(e){}</script>
    <style>
        html.dark body{background-color:#0f172a !important;color:#e2e8f0}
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
    </style>
</head>
<body class="bg-gray-100 min-h-screen">
    <nav class="bg-white shadow-sm px-6 py-4 flex items-center justify-between">
        <a href="{{ route('dashboard') }}" class="text-xl font-bold text-gray-800">Aviation Evidence</a>
        <div class="flex items-center gap-4 text-sm text-gray-600">
            <span>{{ auth()->user()->name }}</span>
            <button id="theme-toggle" type="button" class="text-gray-600 hover:text-gray-800">Dark</button>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="text-red-600">Logout</button>
            </form>
        </div>
    </nav>
    <main class="max-w-6xl mx-auto mt-8 px-6">
        @yield('content')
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
