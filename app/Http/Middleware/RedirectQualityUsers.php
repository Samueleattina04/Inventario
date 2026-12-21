<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** "Qualità" users only see the quality section: keep them out of the operator (scanner) pages */
class RedirectQualityUsers
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->isQuality()) {
            if ($request->expectsJson() || $request->isMethod('post')) {
                abort(403);
            }
            return redirect()->route('quality.index');
        }
        return $next($request);
    }
}
