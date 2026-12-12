<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->user()->hasRole('Admin')) {
            return $next($request);
        }
        return redirect()->route('dashboard')->with('error', 'Unauthorized.');
    }
}
