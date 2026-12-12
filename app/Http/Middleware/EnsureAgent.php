<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ($request->user()->hasRole('Agent') || $request->user()->isAdmin())) {
            return $next($request);
        }
        return redirect()->route('dashboard')->with('error', 'Unauthorized.');
    }
}
