<?php

declare(strict_types=1);

namespace Rivalex\Lingua\Routing;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Rivalex\Lingua\Lingua;
use Rivalex\Lingua\Locales\LocaleRegistry;
use Rivalex\Lingua\Support\InstalledLocales;

/**
 * Registers the routes of a `Route::lingua()` group.
 *
 * Every route declared in the callback is kept under the `{locale}` prefix (the
 * localized variant) and gets an unprefixed twin that the localizing middleware
 * redirects or serves. Both carry a `lingua` key in their action, which is also
 * what keeps the key inside a route cache.
 */
final class LocalizedRouteRegistrar
{
    /**
     * Slugs handed out by `slug()` while a group callback runs, as [slug => translation key].
     * Null outside a `Route::lingua()` callback.
     *
     * @var array<string, string>|null
     */
    private ?array $pending = null;

    public function __construct(
        private readonly LocaleRegistry $registry,
        private readonly Container $container,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The default locale's slug of a translation key. Inside a `Route::lingua()` callback the
     * slug is remembered, so the route that uses it gets one variant per translated slug.
     */
    public function slug(string $key): string
    {
        try {
            $slug = self::clean(Lingua::getTranslation($key, Lingua::getDefaultLocale()));
        } catch (QueryException) {
            // No table or no database yet (fresh migrate, package discovery): no slug, like a missing translation.
            $slug = '';
        }

        $slug = $slug === '' ? $key : $slug;

        if ($this->pending !== null) {
            $this->pending[$slug] = $key;
        }

        return $slug;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function register(Router $router, array $attributes, Closure|string $routes): void
    {
        // The variants are added with the outer group stack still active, and the locale must be
        // the first path segment: an outer prefix or name prefix would be applied twice.
        $outerGroup = $router->hasGroupStack() ? (array) last($router->getGroupStack()) : [];

        if (trim((string) ($outerGroup['prefix'] ?? ''), '/') !== '' || (string) ($outerGroup['as'] ?? '') !== '') {
            throw new InvalidArgumentException(
                'Route::lingua() cannot be nested in a group with a prefix or a name prefix: pass them in its attributes array.'
            );
        }

        $known = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $known[spl_object_id($route)] = true;
        }

        $outer = $this->pending;
        $this->pending = [];

        try {
            $router->group($this->groupAttributes($attributes), $routes);
            $pending = $this->pending;
        } finally {
            $this->pending = $outer;
        }

        $added = array_filter(
            $router->getRoutes()->getRoutes(),
            static fn (Route $route): bool => ! isset($known[spl_object_id($route)]),
        );

        foreach ($added as $route) {
            $route->setAction([...$route->getAction(), 'lingua' => ['variant' => 'localized']]);
        }

        $translated = $this->translatedSlugs($added, $attributes, $pending);

        foreach ($added as $route) {
            $this->addUnprefixedVariant($router, $route);
        }

        $followers = [];

        foreach ($translated as $variant) {
            foreach ($variant['slugs'] as $locale => $uri) {
                $followers[spl_object_id($variant['route'])][] = $this->addVariant($router, $variant['route'], $locale.'/'.$uri, ['variant' => 'slug', 'locale' => $locale], '.lingua-'.$locale);
            }
        }

        if ($followers !== []) {
            $this->placeAfterTheirRoute($router, $followers);
        }

        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }

    /**
     * Stores `lingua.slugs` on every route whose URI is a recorded slug and returns the routes
     * that need slug variants.
     *
     * @param  array<int, Route>  $added
     * @param  array<string, mixed>  $attributes
     * @param  array<string, string>  $pending
     * @return list<array{route: Route, slugs: array<string, string>}>
     */
    private function translatedSlugs(array $added, array $attributes, array $pending): array
    {
        if ($pending === []) {
            return [];
        }

        $prefix = is_string($attributes['prefix'] ?? null) ? trim($attributes['prefix'], '/') : '';
        $translated = [];

        foreach ($added as $route) {
            $relative = self::withoutLocaleSegment($route->uri());

            if ($prefix !== '') {
                if (! str_starts_with($relative, $prefix.'/')) {
                    continue;
                }

                $relative = substr($relative, strlen($prefix) + 1);
            }

            $key = $pending[$relative] ?? null;

            if ($key === null) {
                continue;
            }

            $slugs = $this->slugsFor($key, $relative, $prefix);

            if ($slugs === []) {
                continue;
            }

            $route->setAction([...$route->getAction(), 'lingua' => ['variant' => 'localized', 'slugs' => $slugs]]);
            $translated[] = ['route' => $route, 'slugs' => $slugs];
        }

        return $translated;
    }

    /**
     * The URI, relative to the locale segment, of every installed locale whose translation of
     * the key differs from the default slug. A translation with other `{parameter}` names is
     * skipped: the default slug serves that locale.
     *
     * @return array<string, string>
     */
    private function slugsFor(string $key, string $default, string $prefix): array
    {
        try {
            $translations = Lingua::getTranslations($key);
        } catch (QueryException) {
            return [];
        }

        $expected = $this->parameterNames($default);
        $slugs = [];

        foreach ($this->container->make(InstalledLocales::class)->codes() as $locale) {
            $slug = self::clean((string) ($translations[$locale] ?? ''));

            if ($slug === '' || $slug === $default) {
                continue;
            }

            if ($this->parameterNames($slug) !== $expected) {
                $this->logger->warning('[Lingua] Translated route slug skipped: its parameters differ from the default slug.', [
                    'key' => $key,
                    'locale' => $locale,
                ]);

                continue;
            }

            $slugs[$locale] = $prefix === '' ? $slug : $prefix.'/'.$slug;
        }

        return $slugs;
    }

    /**
     * @return list<string>
     */
    private function parameterNames(string $uri): array
    {
        preg_match_all('/\{(\w+)\??\}/', $uri, $matches);

        return $matches[1];
    }

    /**
     * A variant URI without its leading `{locale}` segment.
     */
    public static function withoutLocaleSegment(string $uri): string
    {
        return (string) preg_replace('#^\{locale\}/?#', '', $uri);
    }

    private static function clean(string $slug): string
    {
        return trim($slug, " \t\n\r\0\x0B/");
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function groupAttributes(array $attributes): array
    {
        $prefix = '{locale}';

        if (is_string($attributes['prefix'] ?? null) && trim($attributes['prefix'], '/') !== '') {
            $prefix .= '/'.trim($attributes['prefix'], '/');
        }

        return [
            ...$attributes,
            'prefix' => $prefix,
            'where' => [...Arr::wrap($attributes['where'] ?? []), 'locale' => $this->localePattern()],
            'middleware' => [...Arr::wrap($attributes['middleware'] ?? []), 'lingua.localized'],
        ];
    }

    /**
     * Every code of the bundled dataset, as one alternation. Not the installed codes:
     * whether a locale is installed is decided per request, so a language added later
     * works with a route cache.
     */
    private function localePattern(): string
    {
        return implode('|', array_map(
            static fn (string $code): string => preg_quote($code),
            $this->registry->availableCodes(),
        ));
    }

    private function addUnprefixedVariant(Router $router, Route $route): void
    {
        $uri = self::withoutLocaleSegment($route->uri());
        $lingua = ['variant' => 'unprefixed', ...Arr::only((array) $route->getAction('lingua'), ['slugs'])];

        $this->addVariant($router, $route, $uri, $lingua, '.lingua-unprefixed');
    }

    /**
     * Moves every slug variant right after the localized route it comes from.
     *
     * The variants are added once the whole group is registered, so a catch-all declared later
     * in the group (`{locale}/{page}`) would match `/it/corsi` before them. Laravel matches routes
     * in the order they were added and cannot insert one, so the collection is rebuilt with the
     * same routes in the right order. `Router::setRoutes()` rebinds `routes`, which also hands the
     * new collection to the URL generator.
     *
     * @param  array<int, list<Route>>  $followers  slug variants keyed by the object id of their route
     */
    private function placeAfterTheirRoute(Router $router, array $followers): void
    {
        $current = $router->getRoutes();

        if (! $current instanceof RouteCollection) {
            return;
        }

        $moved = [];

        foreach ($followers as $variants) {
            foreach ($variants as $variant) {
                $moved[spl_object_id($variant)] = true;
            }
        }

        $ordered = new RouteCollection;

        foreach ($current->getRoutes() as $route) {
            if (isset($moved[spl_object_id($route)])) {
                continue;
            }

            $ordered->add($route);

            foreach ($followers[spl_object_id($route)] ?? [] as $variant) {
                $ordered->add($variant);
            }
        }

        $router->setRoutes($ordered);
    }

    /**
     * @param  array<string, mixed>  $lingua
     */
    private function addVariant(Router $router, Route $route, string $uri, array $lingua, string $nameSuffix): Route
    {
        $action = Arr::except($route->getAction(), ['prefix', 'as', 'where']);

        // A repeated name would make route('<name>') resolve to the variant added last.
        $name = $route->getName();

        if ($name !== null) {
            $action['as'] = $name.$nameSuffix;
        }

        $where = Arr::except(Arr::wrap($route->getAction('where') ?? []), 'locale');

        if ($where !== []) {
            $action['where'] = $where;
        }

        $action['lingua'] = $lingua;

        $variant = $router->addRoute($route->methods(), $uri === '' ? '/' : $uri, $action);

        // Route::view() and Route::redirect() keep their view or destination in the defaults.
        $variant->setDefaults($route->defaults);

        $wheres = Arr::except($route->wheres, 'locale');

        if ($wheres !== []) {
            $variant->where($wheres);
        }

        return $variant;
    }
}
