<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Quality section: role "Qualità" and admins */
class QualityMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();
        if (! $user || ! ($user->isQuality() || $user->isAdmin())) {
            abort(403);
        }
        return $next($request);
    }
}
