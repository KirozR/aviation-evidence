<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Aviation Evidence</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>try{var t=localStorage.getItem('aviation-theme');if(t==='dark'||(!t&&window.matchMedia('(prefers-color-scheme: dark)').matches)){document.documentElement.classList.add('dark');}}catch(e){}</script>
    <style>
        body{background:linear-gradient(160deg,#dbeafe 0%,#eaf3ff 45%,#f3f4f6 100%)}
        html.dark body{background-color:#0f172a !important;background-image:none !important}
        html.dark .bg-white{background-color:#1e293b !important}
        html.dark h1{color:#e2e8f0}
        html.dark label,html.dark span{color:#cbd5e1 !important}
        html.dark input{background-color:#0f172a;color:#e2e8f0;border-color:#334155}
    </style>
</head>
<body class="bg-gray-100 min-h-screen flex items-center justify-center">
    <div class="max-w-md w-full bg-white rounded-2xl shadow-xl border border-gray-100 p-8 mx-4">
        <span class="mx-auto mb-4 w-12 h-12 rounded-2xl bg-blue-600 text-white shadow flex items-center justify-center" aria-hidden="true">
            <svg xmlns="http://www.w3.org/2000/svg" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 11 13"/><path stroke-linecap="round" stroke-linejoin="round" d="M22 2 15 22l-4-9-9-4 20-7z"/></svg>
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
</body>
</html>
