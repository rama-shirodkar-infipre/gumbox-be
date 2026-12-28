<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->status !== 'ACTIVE') {
            return response()->json(['error' => ['code' => 'ACCOUNT_UNAVAILABLE', 'message' => 'Account unavailable.']], 401);
        }
        return $next($request);
    }
}
