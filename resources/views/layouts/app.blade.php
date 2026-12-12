<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 min-h-screen">
    <nav class="bg-white shadow-sm px-6 py-4 flex items-center justify-between">
        <a href="{{ route('dashboard') }}" class="text-xl font-bold text-gray-800">Aviation Evidence</a>
        <div class="flex items-center gap-4 text-sm text-gray-600">
            <span>{{ auth()->user()->name }}</span>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="text-red-600">Logout</button>
            </form>
        </div>
    </nav>
    <main class="max-w-6xl mx-auto mt-8 px-6">
        @yield('content')
    </main>
</body>
</html>
