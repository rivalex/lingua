<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Arr;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Rivalex\Lingua\Routing\LocaleNegotiator;
use Rivalex\Lingua\Routing\LocalizedPathFormatter;
use Rivalex\Lingua\Routing\LocalizedRequest;
use Rivalex\Lingua\Support\InstalledLocales;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the locale of a request from the URL of a `Route::lingua()` route.
 *
 * The URL always wins over the session. A route without the `lingua` action key
 * passes through untouched.
 */
final class LocalizeFromRoute
{
    public function __construct(
        private readonly InstalledLocales $installed,
        private readonly LocalizedRequest $localizedRequest,
        private readonly LocaleNegotiator $negotiator,
        private readonly ConfigRepository $config,
        private readonly Application $app,
        private readonly UrlGenerator $url,
        private readonly LocalizedPathFormatter $formatter,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $lingua = $route?->getAction('lingua');

        if ($route === null || ! is_array($lingua)) {
            return $next($request);
        }

        $variant = $lingua['variant'] ?? null;
        // A Livewire update replays the page request: it is never redirected.
        $livewire = $this->app->make(HandleRequests::class)->isLivewireRoute();
        $safe = ! $livewire && in_array($request->method(), ['GET', 'HEAD'], true);
        $hideDefault = (bool) $this->config->get('lingua.routes.localized.hide_default_locale', false);
        $default = $this->installed->default() ?? (string) $this->config->get('lingua.default_locale', 'en');

        if ($variant === 'unprefixed') {
            if ($hideDefault) {
                $locale = $default;
            } else {
                $locale = $this->negotiator->negotiate($request);

                if ($safe) {
                    // Straight to the locale's own slug when it has one: one hop, not two.
                    $slugs = $lingua['slugs'] ?? null;
                    $target = is_array($slugs) && is_string($slugs[$locale] ?? null)
                        ? $this->translatedTarget($request, $route, $locale, $slugs[$locale])
                        : $this->localizedTarget($request, $locale);

                    // The target depends on the session cookie and on Accept-Language: a shared
                    // cache must not hand one visitor's redirect to another.
                    return redirect()->to($target, 302)->setVary(['Accept-Language', 'Cookie'], false);
                }
            }
        } else {
            $segment = $lingua['locale'] ?? $route->parameter('locale');
            $locale = $this->resolveInstalled(is_string($segment) ? $segment : '');

            if ($hideDefault && $safe && $locale === $default) {
                return redirect()->to($this->unprefixedTarget($request), 301);
            }

            $slugs = $lingua['slugs'] ?? null;

            if ($variant === 'localized' && $safe && is_array($slugs) && is_string($slugs[$locale] ?? null)) {
                return redirect()->to($this->translatedTarget($request, $route, $locale, $slugs[$locale]), 301);
            }
        }

        $this->serve($request, $locale, $default, $livewire);

        $route->forgetParameter('locale');

        return $next($request);
    }

    /**
     * The installed language for a URL segment, or a 404. An unknown installed list
     * (no table, no database) lets the segment through, as the dataset already
     * constrains it.
     */
    private function resolveInstalled(string $segment): string
    {
        if ($this->installed->codes() === []) {
            return $segment;
        }

        $info = $this->installed->info($segment);

        abort_if($info === null, 404);

        return $info->code;
    }

    private function serve(Request $request, string $locale, string $default, bool $livewire): void
    {
        $this->app->setFallbackLocale($default);
        $this->app->setLocale($locale);

        // A Livewire update replays an older page: a background poll from a tab left on /it would
        // put `it` back into the session after the visitor chose another language elsewhere.
        if (! $livewire && $request->hasSession()) {
            $variable = (string) $this->config->get('lingua.session_variable', 'locale');

            // Write the session only on change: a put() marks it dirty and forces a save.
            if ($request->session()->get($variable) !== $locale) {
                $request->session()->put($variable, $locale);
            }
        }

        $this->url->defaults(['locale' => $locale]);

        $route = $request->route();

        if ($route !== null) {
            $this->localizedRequest->set($route, $locale, $request->path(), $this->pageQuery($request, $livewire));
        }
    }

    /**
     * The query string of the page. A Livewire update carries none of its own: it is
     * read from the Referer header, only when the referer path is the page path.
     */
    private function pageQuery(Request $request, bool $livewire): ?string
    {
        if (! $livewire) {
            return $request->getQueryString();
        }

        $referer = $request->headers->get('referer');

        if (! is_string($referer)) {
            return null;
        }

        $parts = parse_url($referer);
        $path = trim(is_array($parts) ? ($parts['path'] ?? '') : '', '/');
        $query = is_array($parts) ? ($parts['query'] ?? null) : null;

        if ($path !== trim($request->path(), '/') || ! is_string($query) || $query === '') {
            return null;
        }

        return $query;
    }

    private function localizedTarget(Request $request, string $locale): string
    {
        $path = $request->path();

        return $this->withQuery($this->url->to($locale.($path === '/' ? '' : '/'.$path)), $request);
    }

    private function unprefixedTarget(Request $request): string
    {
        $rest = explode('/', $request->path(), 2)[1] ?? '';

        // The remainder is request input: UrlGenerator::to() returns it unchanged when it looks
        // like an absolute URL (//host, https://host, mailto:), which would redirect to another
        // host. Append it to the app root instead, so it can only ever be a path.
        $root = rtrim($this->url->to('/'), '/');

        return $this->withQuery($root.'/'.ltrim($rest, '/'), $request);
    }

    /**
     * The same page under the locale's own slug. Built from the route's slug and its matched
     * parameters, never from the request path, and appended to the app root, so a parameter
     * value (a catch-all can hold `https://host` or `//host`) can only ever be a path.
     */
    private function translatedTarget(Request $request, Route $route, string $locale, string $uri): string
    {
        $parameters = Arr::except($route->originalParameters(), 'locale');
        $path = '/'.$locale.'/'.$this->formatter->fill($uri, $parameters);

        return $this->withQuery(rtrim($this->url->to('/'), '/').'/'.ltrim($path, '/'), $request);
    }

    private function withQuery(string $url, Request $request): string
    {
        $query = $request->getQueryString();

        return $query === null || $query === '' ? $url : $url.'?'.$query;
    }
}
