<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A signed-in user whose account is pending or disabled, or whose office is off or past its access, is signed out (pages) or refused (API). */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $office = $user?->office_id !== null ? $user->office : null;
        $closed = $office !== null && ! $office->isActive();
        if ($user && (! $user->isActive() || $closed)) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['code' => $closed ? 'office_closed' : 'account_inactive', 'message' => $closed ? $office->closedMessage() : __('auth_pages.inactive')], 403);
            }
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['username' => $closed ? $office->closedMessage() : __("auth_pages.login.{$user->status}")]);
        }

        return $next($request);
    }
}
