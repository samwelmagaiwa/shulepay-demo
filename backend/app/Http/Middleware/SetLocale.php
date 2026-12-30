<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;

/**
 * Applies the language the app is currently showing to everything the API renders —
 * receipts, statements, payslips and every other PDF, enum labels, validation messages.
 *
 * The SPA keeps the user's choice in the browser and sends it as `X-Locale` on every
 * request. Anything else (a missing or unknown value, a script calling the API) keeps
 * the application's configured default.
 */
class SetLocale
{
    public const SUPPORTED = ['en', 'sw'];

    public function handle(Request $request, Closure $next): mixed
    {
        $locale = strtolower((string) ($request->header('X-Locale') ?: $request->query('lang')));

        if (in_array($locale, self::SUPPORTED, true)) {
            App::setLocale($locale);
            // Month and day names in dates (translatedFormat) follow the same language.
            Carbon::setLocale($locale);
        }

        return $next($request);
    }
}
