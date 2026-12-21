<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Logs out an account that was deactivated while it was signed in */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if ($user && ! $user->active && $user->username !== 'admin') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson()) {
                return response()->json(['message' => 'Account disattivato.'], 401);
            }
            return redirect()->route('login')
                ->withErrors(['username' => 'Account disattivato. Contattare l\'amministratore.']);
        }

        return $next($request);
    }
}
