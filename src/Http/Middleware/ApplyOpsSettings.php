<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Settings\SettingsOverlay;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global: the Settings page's stored values over the config at the start of
 * every request (SettingsOverlay; a memo check on most requests).
 */
final class ApplyOpsSettings
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        SettingsOverlay::apply(app());

        return $next($request);
    }
}
