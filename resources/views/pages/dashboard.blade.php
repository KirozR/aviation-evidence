<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 min-h-screen">
    <nav class="bg-white shadow-sm px-6 py-4 flex items-center justify-between">
        <h1 class="text-xl font-bold text-gray-800">Aviation Evidence</h1>
        <div class="flex items-center gap-4">
            <span class="text-sm text-gray-600">{{ auth()->user()->name }} ({{ auth()->user()->role }})</span>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="text-sm text-red-600 hover:text-red-800">Logout</button>
            </form>
        </div>
    </nav>
    <main class="max-w-6xl mx-auto mt-8 px-6">
        <h2 class="text-2xl font-bold mb-6">Dashboard</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <a href="{{ route('search.airport') }}" class="bg-white rounded-lg shadow p-6 hover:shadow-md transition">
                <h3 class="font-semibold text-lg mb-2">Airport Disruptions</h3>
                <p class="text-gray-600 text-sm">Search by IATA code or country and date. Check if an event affected other airports.</p>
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
            </div>
        </div>
        @endif
    </main>
</body>
</html>
