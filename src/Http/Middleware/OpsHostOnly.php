<?php

declare(strict_types=1);

namespace LaravelAwsOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use LaravelAwsOps\Filament\ConsolePanelProvider;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * On the console's host (ops.console.domain) only the console answers:
 * every other path is a 404, although the host app boots all its routes
 * there. Global middleware, pushed only while the console is on and a
 * domain is set; it runs before routing and sees only host and path. The
 * bare host (/) redirects to the panel. Other hosts pass untouched.
 */
class OpsHostOnly
{
    /**
     * Paths the console host serves: the panel and Horizon ({path},
     * {path}/…), the MFA challenge ({path}-mfa, …), the health check, and
     * Livewire's endpoints, which the pages and the sign-in form post to.
     *
     * @return list<string>
     */
    public static function allowedPaths(): array
    {
        $path = ConsolePanelProvider::path();
        $livewire = ltrim(EndpointResolver::prefix(), '/');

        return [$path, $path.'/*', $path.'-mfa', $path.'-mfa/*', 'up', $livewire.'/*'];
    }

    public function handle(Request $request, Closure $next): Response
    {
        $domain = ConsolePanelProvider::domain();

        if ($domain === null || strcasecmp($request->getHost(), $domain) !== 0) {
            return $next($request);
        }

        if ($request->path() === '/' && $request->isMethod('GET')) {
            return redirect('/'.ConsolePanelProvider::path());
        }

        abort_unless($request->is(...self::allowedPaths()), 404);

        return $next($request);
    }
}
