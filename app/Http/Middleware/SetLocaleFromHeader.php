<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API messages in the language the client asks for (`Accept-Language: ar` or `en`); without the header, the default
 * (APP_LOCALE: Arabic, BK-30). Laravel's validation messages with Arabic field names (lang/ar/validation.php). Messages are not part
 * of the API contract; the response shapes don't change.
 */
class SetLocaleFromHeader
{
    /** The configured locale, kept at boot before any request changes it (setLocale also rewrites config('app.locale')). */
    private static ?string $default = null;

    public static function rememberDefault(string $locale): void
    {
        self::$default = $locale;
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Set on every request, so one request's choice never carries over to the next in the same process.
        app()->setLocale(self::localeOf($request));

        return $next($request);
    }

    /** The language the request asks for (for answers given before this middleware runs: the rate limits' 429). */
    public static function localeOf(Request $request): string
    {
        self::$default ??= config('app.locale');
        if (! $request->headers->has('Accept-Language')) {
            return self::$default;
        }
        // The first one the client prefers of the two; a header naming neither keeps the default.
        $other = self::$default === 'ar' ? 'en' : 'ar';

        return $request->getPreferredLanguage([self::$default, $other]) ?? self::$default;
    }
}
