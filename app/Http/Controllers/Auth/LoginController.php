<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Sign-in and sign-out: username and password only; the office is the user's own. Only an active account of an active
 * office signs in; a pending or disabled one is told why. A wrong username or password gets the same answer.
 */
class LoginController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        // The office is the user's own: nobody types its code (2026-12-24). A username is one person's in the whole system.
        $data = $request->validate(['username' => ['required', 'string', 'max:30'], 'password' => ['required', 'string']]);
        $username = Str::lower(trim($data['username']));
        $key = $username.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['username' => __('auth_pages.login.throttled', ['seconds' => RateLimiter::availableIn($key)])]);
        }

        $before = Auth::id();   // someone may be signed in here already (another tab)
        // Accounts older than that rule may share a username in two offices: the password tells them apart, and when it can't, nobody signs in.
        $same = User::where('username', $username)->get();
        $mine = $same->count() > 1 ? $same->filter(fn (User $u) => Hash::check($data['password'], $u->password)) : $same;
        if (! Auth::attempt(['id' => $mine->count() === 1 ? $mine->first()->id : 0, 'password' => $data['password']], $request->boolean('remember'))) {
            RateLimiter::hit($key);
            throw ValidationException::withMessages(['username' => __('auth_pages.login.failed')]);
        }
        RateLimiter::clear($key);

        /** @var User $user */
        $user = Auth::user();
        $office = $user->office;
        if ($office && ! $office->isActive()) {
            Auth::logout();
            throw ValidationException::withMessages(['username' => $office->closedMessage()]);
        }
        if (! $user->isActive()) {
            Auth::logout();
            throw ValidationException::withMessages(['username' => __("auth_pages.login.{$user->status}")]);
        }
        if ($before !== null && $before !== $user->id) {
            $request->session()->flush();   // nothing of the first user's stays in the second's session
            Auth::login($user, $request->boolean('remember'));
        }
        $request->session()->regenerate();
        $user->timestamps = false;
        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
