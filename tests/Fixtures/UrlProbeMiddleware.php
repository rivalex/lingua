<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test-only `web` group middleware, as a host appends one: it builds a URL to a
 * localized route before the route runs and reports it in a response header.
 */
final class UrlProbeMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $probe = app()->getLocale().'|'.route('about', [], false);

        $response = $next($request);
        $response->headers->set('X-Url-Probe', $probe);

        return $response;
    }
}
