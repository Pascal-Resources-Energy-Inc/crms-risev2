<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;

class EnsureAccountIsActive
{
    public function handle($request, Closure $next)
    {
        $user = $request->user();
        if (!$user || !$user->isInactive()) {
            return $next($request);
        }

        Auth::logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $message = 'Your account is inactive. Contact your administrator.';
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'code' => 'account_inactive',
                'message' => $message,
                'user_id' => $user->id,
                'offline_login' => null,
                'csrf_token' => csrf_token(),
            ], 403);
        }

        return redirect()->guest(route('login'))
            ->withErrors(['email' => $message])
            ->with('inactive_user_id', $user->id);
    }
}
