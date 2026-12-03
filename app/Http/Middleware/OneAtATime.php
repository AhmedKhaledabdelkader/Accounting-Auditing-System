<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * One request at a time on the same thing (BK-44: a button pressed twice read the statements twice; two sign-offs, an
 * approval and a version could cross). The lock is the route and its parameters (the report, the client, the step), held
 * while the request runs; a second one meanwhile gets 409 and is told to wait, and nothing of it is done.
 */
class OneAtATime
{
    /** The longest a request may hold the lock (seconds): a crash never leaves it held for longer. */
    private const HOLD = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $key = 'one-at-a-time:'.($route?->getName() ?? $request->path()).':'.implode(':', array_map(fn ($p) => $p instanceof \Illuminate\Database\Eloquent\Model ? (string) $p->getKey() : (string) $p, $route?->parameters() ?? []));
        $lock = Cache::lock(sha1($key), self::HOLD);
        if (! $lock->get()) {
            // The pages' forms go back with the message; the API answers 409.
            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => __('security.busy')], 409)
                : back()->withErrors(['busy' => __('security.busy')]);
        }
        try {
            return $next($request);
        } finally {
            $lock->release();
        }
    }
}
